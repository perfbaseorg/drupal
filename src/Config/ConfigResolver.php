<?php

namespace Perfbase\Drupal\Config;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Site\Settings;
use Perfbase\SDK\FeatureFlags;

/**
 * Resolves module configuration from defaults, saved config, and settings.php.
 *
 * @phpstan-type FilterList array<int, string>
 * @phpstan-type StatusCodeList array<int, int>
 * @phpstan-type FilterTree array{
 *   http: FilterList,
 *   console: FilterList,
 *   cron: FilterList,
 *   queue: FilterList
 * }
 * @phpstan-type SendingConfig array{
 *   mode: string,
 *   every_minutes: int,
 *   max_megabytes: float,
 *   max_age_hours: float,
 *   file: array{path: string}
 * }
 * @phpstan-type PerfbaseConfig array{
 *   enabled: bool,
 *   debug: bool,
 *   log_errors: bool,
 *   api_key: string,
 *   api_url: string,
 *   timeout: int,
 *   proxy: string,
 *   flags: int,
 *   sample_rate: float,
 *   profile_http_status_codes: StatusCodeList,
 *   exclude_admin_routes: bool,
 *   profile_http: bool,
 *   profile_console: bool,
 *   profile_cron: bool,
 *   profile_queue: bool,
 *   environment: string,
 *   app_version: string,
 *   include: FilterTree,
 *   exclude: FilterTree,
 *   sending: SendingConfig
 * }
 */
class ConfigResolver {
  /**
   * The `flags` value shipped in config/install before 1.3.0.
   *
   * It predates the extension's current flag set: it sets reserved bits that
   * never had any effect and leaves out HTTP, cache, mail, file and process
   * tracking. Sites that never changed it are moved to the SDK defaults.
   */
  public const LEGACY_DEFAULT_FLAGS = 8145;

  /**
   * The `flags` value shipped in config/install up to 1.5.1.
   *
   * It takes the list of running programs, which is opt-in now, and has no
   * `TrackHost`, the description of the server.
   */
  public const PREVIOUS_DEFAULT_FLAGS = 16775265;

  private const DEFAULT_API_URL = 'https://ingress.perfbase.cloud';

  private const DEFAULT_TIMEOUT = 10;

  public const DEFAULT_SENDING = [
    'mode' => 'sync',
    'every_minutes' => 1,
    'max_megabytes' => 100,
    'max_age_hours' => 24,
    'file' => ['path' => ''],
  ];

  /**
   * @var array<string, mixed>
   */
  private const DEFAULTS = [
    'enabled' => FALSE,
    'debug' => FALSE,
    'log_errors' => TRUE,
    'api_key' => '',
    'api_url' => self::DEFAULT_API_URL,
    'timeout' => self::DEFAULT_TIMEOUT,
    'proxy' => '',
    'flags' => FeatureFlags::DefaultFlags,
    'sample_rate' => 0.1,
    'exclude_admin_routes' => TRUE,
    'profile_http' => TRUE,
    'profile_console' => FALSE,
    'profile_cron' => TRUE,
    'profile_queue' => TRUE,
    'environment' => '',
    'app_version' => '',
    'include' => [
      'http' => ['*'],
      'console' => ['*'],
      'cron' => ['*'],
      'queue' => ['*'],
    ],
    'exclude' => [
      'http' => [],
      'console' => [],
      'cron' => [],
      'queue' => [],
    ],
    'sending' => self::DEFAULT_SENDING,
  ];

  private ConfigFactoryInterface $configFactory;

  /**
   * @var array<string, mixed>|null */
  private ?array $settingsOverrides;

  /**
   * @param array<string, mixed>|null $settingsOverrides
   */
  public function __construct(ConfigFactoryInterface $configFactory, ?array $settingsOverrides = NULL) {
    $this->configFactory = $configFactory;
    $this->settingsOverrides = $settingsOverrides;
  }

  /**
   * @return PerfbaseConfig
   */
  public function getConfig(): array {
    $savedConfig = $this->readSavedConfig();
    $settingsOverrides = $this->getSettingsOverrides();
    $config = array_replace_recursive(
      self::DEFAULTS,
      $savedConfig,
      $settingsOverrides
    );

    return [
      'enabled' => $this->toBool($config['enabled'] ?? self::DEFAULTS['enabled']),
      'debug' => $this->toBool($config['debug'] ?? self::DEFAULTS['debug']),
      'log_errors' => $this->toBool($config['log_errors'] ?? self::DEFAULTS['log_errors']),
      'api_key' => $this->toString($config['api_key'] ?? self::DEFAULTS['api_key']),
      'api_url' => $this->toString($config['api_url'] ?? self::DEFAULTS['api_url']),
      'timeout' => $this->toInt($config['timeout'] ?? NULL, self::DEFAULT_TIMEOUT),
      'proxy' => $this->toString($config['proxy'] ?? self::DEFAULTS['proxy']),
      'flags' => $this->toInt($config['flags'] ?? NULL, FeatureFlags::DefaultFlags),
      'sample_rate' => $this->toFloat($config['sample_rate'] ?? self::DEFAULTS['sample_rate']),
      'profile_http_status_codes' => $this->resolveHttpStatusCodes($savedConfig, $settingsOverrides),
      'exclude_admin_routes' => $this->toBool($config['exclude_admin_routes'] ?? self::DEFAULTS['exclude_admin_routes']),
      'profile_http' => $this->toBool($config['profile_http'] ?? self::DEFAULTS['profile_http']),
      'profile_console' => $this->toBool($config['profile_console'] ?? self::DEFAULTS['profile_console']),
      'profile_cron' => $this->toBool($config['profile_cron'] ?? self::DEFAULTS['profile_cron']),
      'profile_queue' => $this->toBool($config['profile_queue'] ?? self::DEFAULTS['profile_queue']),
      'environment' => $this->toString($config['environment'] ?? self::DEFAULTS['environment']),
      'app_version' => $this->toString($config['app_version'] ?? self::DEFAULTS['app_version']),
      'include' => $this->normalizeFilterTree($config['include'] ?? self::DEFAULTS['include'], self::DEFAULTS['include']),
      'exclude' => $this->normalizeFilterTree($config['exclude'] ?? self::DEFAULTS['exclude'], self::DEFAULTS['exclude']),
      'sending' => $this->resolveSending($config['sending'] ?? NULL),
    ];
  }

  /**
   * Options for \Perfbase\SDK\Config::fromArray(), which is type-strict.
   *
   * Values from settings.php or environment variables often arrive as strings
   * ("10", ""), so each option is normalised and invalid values fall back to
   * the defaults instead of disabling profiling.
   *
   * @return array{api_key: string, api_url: string, proxy: string|null, timeout: int, flags: int}
   */
  public function getSdkConfig(): array {
    $config = $this->getConfig();

    $apiUrl = trim($config['api_url']);
    $proxy = trim($config['proxy']);
    $timeout = $config['timeout'];
    $flags = $config['flags'];

    return [
      'api_key' => trim($config['api_key']),
      'api_url' => $apiUrl === '' ? self::DEFAULT_API_URL : $apiUrl,
      'proxy' => $proxy === '' ? NULL : $proxy,
      'timeout' => $timeout > 0 ? $timeout : self::DEFAULT_TIMEOUT,
      'flags' => $flags >= 0 ? $flags & FeatureFlags::ValidFlagsMask : FeatureFlags::DefaultFlags,
    ];
  }

  /**
   * Maps a value shipped as the default before to the SDK defaults.
   */
  public static function migrateLegacyFlags(int $flags): int {
    return in_array($flags, [self::LEGACY_DEFAULT_FLAGS, self::PREVIOUS_DEFAULT_FLAGS], TRUE)
      ? FeatureFlags::DefaultFlags
      : $flags;
  }

  /**
   * @param array<string, mixed>|null $config
   */
  public function isEnabled(?array $config = NULL): bool {
    $resolved = $config ?: $this->getConfig();

    return !empty($resolved['enabled']) && !empty($resolved['api_key']);
  }

  /**
   * @return array<string, mixed>
   */
  private function readSavedConfig(): array {
    $config = $this->configFactory->get('perfbase.settings');
    $saved = [];

    $scalarKeys = [
      'enabled',
      'debug',
      'log_errors',
      'api_key',
      'api_url',
      'timeout',
      'proxy',
      'flags',
      'sample_rate',
      'exclude_admin_routes',
      'profile_http',
      'profile_console',
      'profile_cron',
      'profile_queue',
      'environment',
      'app_version',
    ];

    foreach ($scalarKeys as $key) {
      $value = $config->get($key);
      if ($value !== NULL) {
        $saved[$key] = $value;
      }
    }

    $statusCodes = $config->get('profile_http_status_codes');
    if ($statusCodes !== NULL) {
      $saved['profile_http_status_codes'] = $statusCodes;
    }

    $sending = $config->get('sending');
    if (is_array($sending)) {
      $saved['sending'] = $sending;
    }

    $include = $this->normalizeFilterTree($config->get('include'), self::DEFAULTS['include']);
    if (!empty($include)) {
      $saved['include'] = $include;
    }

    $exclude = $this->normalizeFilterTree($config->get('exclude'), self::DEFAULTS['exclude']);
    if (!empty($exclude)) {
      $saved['exclude'] = $exclude;
    }

    return $saved;
  }

  /**
   * @param mixed $value
   *
   * @return SendingConfig
   */
  private function resolveSending($value): array {
    $sending = is_array($value) ? $value : [];
    // NULL here means "cron does not send", so only a missing key is 1.
    $every = array_key_exists('every_minutes', $sending) ? $sending['every_minutes'] : 1;
    $megabytes = $this->toFloat($sending['max_megabytes'] ?? NULL);
    $hours = $this->toFloat($sending['max_age_hours'] ?? NULL);
    $mode = $sending['mode'] ?? NULL;
    $file = $sending['file'] ?? NULL;

    return [
      'mode' => is_string($mode) && trim($mode) !== '' ? trim($mode) : ($mode === NULL || $mode === '' ? 'sync' : 'unknown'),
      'every_minutes' => $every === NULL ? 0 : max(0, $this->toInt($every, 1)),
      'max_megabytes' => $megabytes > 0 ? $megabytes : 100.0,
      'max_age_hours' => $hours > 0 ? $hours : 24.0,
      'file' => ['path' => trim($this->toString(is_array($file) ? ($file['path'] ?? '') : ''))],
    ];
  }

  /**
   * @param mixed $value
   * @param FilterTree $fallback
   *
   * @return FilterTree
   */
  private function normalizeFilterTree($value, array $fallback): array {
    if (!is_array($value)) {
      return $fallback;
    }

    return [
      'http' => $this->normalizeStringList($value['http'] ?? $fallback['http']),
      'console' => $this->normalizeStringList($value['console'] ?? $fallback['console']),
      'cron' => $this->normalizeStringList($value['cron'] ?? $fallback['cron']),
      'queue' => $this->normalizeStringList($value['queue'] ?? $fallback['queue']),
    ];
  }

  /**
   * Overrides supplied by settings.php, as written there.
   *
   * Values here always win over saved config, so nothing should persist them
   * into it.
   *
   * @return array<string, mixed>
   */
  public function getSettingsOverrides(): array {
    if ($this->settingsOverrides !== NULL) {
      return $this->settingsOverrides;
    }

    $overrides = Settings::get('perfbase', []);

    return is_array($overrides) ? $overrides : [];
  }

  /**
   * @param mixed $value
   *
   * @return FilterList
   */
  private function normalizeStringList($value): array {
    if (!is_array($value)) {
      return [];
    }

    $normalized = [];

    foreach ($value as $item) {
      if (is_string($item)) {
        $normalized[] = $item;
        continue;
      }

      if (is_int($item) || is_float($item)) {
        $normalized[] = (string) $item;
      }
    }

    return $normalized;
  }

  /**
   * @param array<string, mixed> $savedConfig
   * @param array<string, mixed> $settingsOverrides
   *
   * @return StatusCodeList
   */
  private function resolveHttpStatusCodes(array $savedConfig, array $settingsOverrides): array {
    $default = $this->defaultHttpStatusCodes();

    if (array_key_exists('profile_http_status_codes', $settingsOverrides)) {
      return $this->normalizeStatusCodeList($settingsOverrides['profile_http_status_codes'], $default);
    }

    if (array_key_exists('profile_http_status_codes', $savedConfig)) {
      return $this->normalizeStatusCodeList($savedConfig['profile_http_status_codes'], $default);
    }

    return $default;
  }

  /**
   * @param mixed $value
   * @param StatusCodeList $fallback
   *
   * @return StatusCodeList
   */
  private function normalizeStatusCodeList($value, array $fallback): array {
    if (!is_array($value)) {
      return $fallback;
    }

    $normalized = [];

    foreach ($value as $item) {
      if (is_int($item) && $item >= 100 && $item <= 599) {
        $normalized[] = $item;
        continue;
      }

      if (is_string($item) && ctype_digit($item)) {
        $statusCode = (int) $item;
        if ($statusCode >= 100 && $statusCode <= 599) {
          $normalized[] = $statusCode;
        }
      }
    }

    return array_values(array_unique($normalized));
  }

  /**
   * @return StatusCodeList
   */
  private function defaultHttpStatusCodes(): array {
    /** @var StatusCodeList $statusCodes */
    $statusCodes = array_merge(range(200, 299), range(500, 599));

    return $statusCodes;
  }

  /**
   * @param mixed $value
   */
  private function toBool($value): bool {
    if (is_bool($value)) {
      return $value;
    }

    if (is_int($value) || is_float($value)) {
      return $value !== 0;
    }

    if (!is_string($value)) {
      return FALSE;
    }

    return in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'on'], TRUE);
  }

  /**
   * @param mixed $value
   */
  private function toInt($value, int $default): int {
    if (is_int($value)) {
      return $value;
    }

    if (is_string($value) && preg_match('/^\s*-?\d+\s*$/', $value) === 1) {
      return (int) trim($value);
    }

    if (is_float($value) && floor($value) === $value) {
      return (int) $value;
    }

    return $default;
  }

  /**
   * @param mixed $value
   */
  private function toFloat($value): float {
    if (is_float($value)) {
      return $value;
    }

    if (is_int($value)) {
      return (float) $value;
    }

    if (is_numeric($value)) {
      return (float) $value;
    }

    return 0.0;
  }

  /**
   * @param mixed $value
   */
  private function toString($value): string {
    if (is_string($value)) {
      return $value;
    }

    if (is_int($value) || is_float($value)) {
      return (string) $value;
    }

    return '';
  }

}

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
 *   exclude: FilterTree
 * }
 */
class ConfigResolver {
  /**
   * @var array<string, mixed>
   */
  private const DEFAULTS = [
    'enabled' => FALSE,
    'debug' => FALSE,
    'log_errors' => TRUE,
    'api_key' => '',
    'api_url' => 'https://ingress.perfbase.cloud',
    'timeout' => 10,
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
      'timeout' => $this->toInt($config['timeout'] ?? self::DEFAULTS['timeout']),
      'proxy' => $this->toString($config['proxy'] ?? self::DEFAULTS['proxy']),
      'flags' => $this->toInt($config['flags'] ?? self::DEFAULTS['flags']),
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
    ];
  }

  /**
   * @return array<string, mixed>
   */
  public function getSdkConfig(): array {
    $config = $this->getConfig();

    return [
      'api_key' => $config['api_key'],
      'api_url' => $config['api_url'],
      'proxy' => $config['proxy'] === '' ? NULL : $config['proxy'],
      'timeout' => $config['timeout'],
      'flags' => $config['flags'],
    ];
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
   * @return array<string, mixed>
   */
  private function getSettingsOverrides(): array {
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
  private function toInt($value): int {
    if (is_int($value)) {
      return $value;
    }

    if (is_numeric($value)) {
      return (int) $value;
    }

    return 0;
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

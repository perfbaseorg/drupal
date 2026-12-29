<?php

namespace Perfbase\Drupal\Buffer;

use Drupal\Component\Uuid\Php as Uuid;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Site\Settings;
use Perfbase\Drupal\Config\ConfigResolver;

/**
 * Chooses where finished traces wait, and stores them there.
 *
 * @phpstan-import-type PerfbaseConfig from \Perfbase\Drupal\Config\ConfigResolver
 */
class Buffering {

  /**
   * When each message was last logged by this process.
   *
   * @var array<string, int>
   */
  private array $logged = [];

  private ConfigResolver $configResolver;

  private Connection $database;

  private CacheBackendInterface $cache;

  private LoggerChannelFactoryInterface $loggerFactory;

  private string $appRoot;

  private string $sitePath;

  public function __construct(
    ConfigResolver $configResolver,
    Connection $database,
    CacheBackendInterface $cache,
    LoggerChannelFactoryInterface $loggerFactory,
    string $appRoot,
    string $sitePath,
  ) {
    $this->configResolver = $configResolver;
    $this->database = $database;
    $this->cache = $cache;
    $this->loggerFactory = $loggerFactory;
    $this->appRoot = rtrim($appRoot, '/');
    $this->sitePath = $sitePath;
  }

  /**
   * The store of the configured mode, or NULL when traces are sent at once.
   *
   * A mode that cannot be used is reported, and behaves like `sync`.
   */
  public function buffer(): ?TraceBuffer {
    $config = $this->configResolver->getConfig();
    $mode = $config['sending']['mode'];

    if ($mode === 'database') {
      return new DatabaseBuffer($this->database);
    }

    $problem = $this->problem();
    if ($problem === NULL) {
      return $mode === 'file' ? new FileBuffer($this->filePath()) : NULL;
    }

    if ($config['debug']) {
      throw new \RuntimeException($problem);
    }
    $this->logOnce('mode', $problem);

    return NULL;
  }

  /**
   * Why the configured mode cannot be used, or NULL when it can.
   */
  public function problem(?string $mode = NULL): ?string {
    $mode ??= $this->configResolver->getConfig()['sending']['mode'];

    if ($mode === 'file') {
      return $this->fileProblem();
    }

    if ($mode === 'database' || $mode === 'sync' || $mode === '') {
      return NULL;
    }

    return 'unknown sending mode, using sync. Use sync, database or file.';
  }

  /**
   * The folder of the `file` mode, or '' when there is none.
   */
  public function filePath(): string {
    $path = $this->configResolver->getConfig()['sending']['file']['path'];

    if ($path === '') {
      $private = $this->setting('file_private_path');
      if ($private === '') {
        return '';
      }
      $path = rtrim($private, '/') . '/perfbase';
    }

    return $this->absolute($path);
  }

  /**
   * Stores one trace. A full buffer drops it, and a failure stays here.
   */
  public function store(TraceBuffer $buffer, string $payload, string $extensionVersion, int $wireVersion): void {
    $config = $this->configResolver->getConfig();

    try {
      if ($this->cachedBytes($buffer) + strlen($payload) > $config['sending']['max_megabytes'] * 1048576) {
        $this->logOnce('full', 'the trace buffer is full, new traces are dropped. Is perfbase:sync running?');
        return;
      }

      $buffer->write([
        'id' => (new Uuid())->generate(),
        'w' => $wireVersion,
        'v' => $extensionVersion,
        't' => gmdate('Y-m-d\TH:i:s\Z'),
      ], $payload);
    }
    catch (\Throwable $exception) {
      // The class only: a database error quotes the whole trace.
      $message = sprintf('a trace could not be stored (%s).', get_class($exception));
      if ($config['debug']) {
        throw new \RuntimeException($message);
      }
      $this->log($message);
    }
  }

  /**
   * Adds up the size again, so that requests see what was just sent.
   */
  public function renewCachedBytes(TraceBuffer $buffer): void {
    try {
      $this->cacheBytes($buffer, $buffer->bytes());
    }
    catch (\Throwable $exception) {
      // The cache only saves time.
    }
  }

  public function log(string $message): void {
    if (!$this->configResolver->getConfig()['log_errors']) {
      return;
    }

    try {
      $this->loggerFactory->get('perfbase')->warning('Perfbase: @message', ['@message' => $message]);
    }
    catch (\Throwable $exception) {
      // A log that is down must not matter.
    }
  }

  /**
   * Logs a message once an hour at most.
   */
  private function logOnce(string $key, string $message): void {
    $now = time();
    if ($now - ($this->logged[$key] ?? 0) < 3600) {
      return;
    }
    $this->logged[$key] = $now;

    try {
      $item = $this->cache->get('perfbase:logged:' . $key);
      if (is_object($item) && is_int($item->data) && $now - $item->data < 3600) {
        return;
      }
      $this->cache->set('perfbase:logged:' . $key, $now, $now + 3600);
    }
    catch (\Throwable $exception) {
      // Without a cache, once per process.
    }

    $this->log($message);
  }

  /**
   * The size of the buffer, added up about every 10 seconds.
   */
  private function cachedBytes(TraceBuffer $buffer): int {
    try {
      $item = $this->cache->get($this->bytesKey($buffer));
      // Its own time: Drupal's cache expires against the start of the request,
      // which a long-running worker never leaves.
      if (is_object($item) && is_array($item->data)) {
        [$at, $bytes] = $item->data;
        if (is_int($at) && is_int($bytes) && time() - $at < 10) {
          return $bytes;
        }
      }
    }
    catch (\Throwable $exception) {
      return $buffer->bytes();
    }

    $bytes = $buffer->bytes();
    try {
      $this->cacheBytes($buffer, $bytes);
    }
    catch (\Throwable $exception) {
      // The cache only saves time.
    }

    return $bytes;
  }

  private function cacheBytes(TraceBuffer $buffer, int $bytes): void {
    $this->cache->set($this->bytesKey($buffer), [time(), $bytes], time() + 3600);
  }

  private function bytesKey(TraceBuffer $buffer): string {
    return 'perfbase:bytes:' . hash('sha256', $buffer->id());
  }

  private function setting(string $name): string {
    $value = Settings::get($name);

    return is_string($value) ? $value : '';
  }

  private function fileProblem(): ?string {
    $path = $this->filePath();

    if ($path === '') {
      return "the file mode needs a folder outside the web folder: set \$settings['file_private_path'] or \$settings['perfbase']['sending']['file']['path'] in settings.php. Using sync.";
    }

    if (str_contains($path, '://')) {
      return 'the trace folder must be a plain path, not a stream. Using sync.';
    }

    $public = $this->setting('file_public_path') ?: $this->sitePath . '/files';
    $folders = [$this->appRoot, $this->absolute($public)];

    // As written and as the disk has it: a symlink can lead in or out.
    foreach ($folders as $folder) {
      if (
        $this->isInside($this->resolve($path, FALSE), $this->resolve($folder, FALSE))
        || $this->isInside($this->resolve($path, TRUE), $this->resolve($folder, TRUE))
      ) {
        return sprintf('the trace folder %s is inside the web folder. Choose one outside it. Using sync.', $path);
      }
    }

    return NULL;
  }

  /**
   * Relative paths start at the web folder, as Drupal's own do.
   */
  private function absolute(string $path): string {
    if (str_contains($path, '://') || str_starts_with($path, '/') || preg_match('#^[A-Za-z]:#', $path) === 1) {
      return $path;
    }

    return $this->appRoot . '/' . $path;
  }

  /**
   * The path without `.` and `..`, and with symlinks followed if asked.
   */
  private function resolve(string $path, bool $links): string {
    $resolved = '';
    foreach (explode('/', $path) as $segment) {
      if ($segment === '' || $segment === '.') {
        continue;
      }
      if ($segment === '..') {
        $resolved = str_contains($resolved, '/') ? substr($resolved, 0, (int) strrpos($resolved, '/')) : '';
        continue;
      }
      $resolved .= '/' . $segment;
      if ($links && file_exists($resolved)) {
        $resolved = rtrim(realpath($resolved) ?: $resolved, '/');
      }
    }

    return $resolved;
  }

  private function isInside(string $path, string $folder): bool {
    return $path === $folder || str_starts_with($path, $folder . '/');
  }

}

<?php

namespace Perfbase\Drupal\Lifecycle;

use Perfbase\Drupal\Config\ConfigResolver;
use Perfbase\Drupal\Runtime\PerfbaseFactoryInterface;
use Perfbase\Drupal\Runtime\TraceKeeperInterface;
use Perfbase\Drupal\Support\ErrorHandler;
use Perfbase\SDK\Perfbase;
use Perfbase\SDK\SubmitResult;

/**
 * Base lifecycle wrapper shared by each Drupal execution context.
 *
 * @phpstan-import-type PerfbaseConfig from \Perfbase\Drupal\Config\ConfigResolver
 */
abstract class AbstractDrupalProfiler {
  private PerfbaseFactoryInterface $factory;

  protected ConfigResolver $configResolver;

  protected ErrorHandler $errorHandler;

  /**
   * @var PerfbaseConfig
   */
  protected array $config;

  /**
   * @var array<string, string> */
  protected array $attributes = [];

  protected string $spanName;

  protected bool $started = FALSE;

  protected ?Perfbase $perfbase = NULL;

  /**
   * Lifecycle that currently owns the trace of each shared SDK client.
   *
   * Drupal nests its execution contexts: automated cron runs during an HTTP
   * request's kernel.terminate, and cron processes queue items. The SDK client
   * holds a single trace, so a nested lifecycle that started its own span
   * would submit (and reset) the outer trace's data under its own attributes
   * and leave the outer lifecycle with nothing to submit. Only the outermost
   * lifecycle traces; nested work is recorded as part of that trace.
   *
   * Keyed by the client's object id. The owner keeps a reference to the
   * client, so the id cannot be reused while the entry exists.
   *
   * @var array<int, AbstractDrupalProfiler>
   */
  private static array $traceOwners = [];

  /**
   * The traces of capture() while it runs.
   *
   * @var list<string>|null
   */
  private static ?array $captured = NULL;

  public function __construct(
    string $spanName,
    PerfbaseFactoryInterface $factory,
    ConfigResolver $configResolver,
    ErrorHandler $errorHandler,
  ) {
    $this->spanName = $spanName;
    $this->factory = $factory;
    $this->configResolver = $configResolver;
    $this->errorHandler = $errorHandler;
    $this->config = $configResolver->getConfig();
  }

  /**
   * Runs something and returns its traces instead of sending them.
   *
   * Nothing is left out by the sample rate.
   *
   * @return list<string>
   *
   * @internal
   */
  public static function capture(callable $run): array {
    self::$captured = [];

    try {
      $run();

      return self::$captured ?? [];
    }
    finally {
      self::$captured = NULL;
    }
  }

  /**
   * Whether capture() is running.
   */
  protected static function isCapturing(): bool {
    return self::$captured !== NULL;
  }

  /**
   *
   */
  public function startProfiling(): void {
    if ($this->started) {
      return;
    }

    $claimed = NULL;

    try {
      $perfbase = $this->getPerfbase();
      if ($perfbase === NULL) {
        return;
      }

      if (isset(self::$traceOwners[spl_object_id($perfbase)])) {
        return;
      }

      if ((!self::isCapturing() && !$this->passesSampleRateCheck()) || !$this->shouldProfile()) {
        return;
      }

      $claimed = $perfbase;
      $perfbase->startTraceSpan($this->spanName);
      $this->started = TRUE;
      self::$traceOwners[spl_object_id($perfbase)] = $this;
      $this->setDefaultAttributes();
    }
    catch (\Throwable $exception) {
      // A half-started trace is dropped: debug mode rethrows out of here, so
      // nothing would ever stop it.
      if ($claimed !== NULL) {
        $this->finishTrace($claimed, TRUE);
      }

      $this->errorHandler->handle($exception, $this->config, 'start');
    }
  }

  /**
   *
   */
  public function stopProfiling(): void {
    $perfbase = $this->perfbase;
    if (!$this->started || $perfbase === NULL) {
      return;
    }

    // The SDK resets itself only after a successful delivery.
    $delivered = FALSE;

    try {
      $this->beforeStop();

      foreach ($this->attributes as $key => $value) {
        $perfbase->setAttribute($key, $value);
      }

      if (!$perfbase->stopTraceSpan($this->spanName) || !$this->shouldSubmitTrace()) {
        return;
      }

      if (self::$captured !== NULL) {
        if ($this->factory instanceof TraceKeeperInterface) {
          self::$captured[] = $this->factory->take($perfbase)['payload'];
          // take() left the extension empty.
          $delivered = TRUE;
        }
        return;
      }

      // The `database` and `file` sending modes keep the trace for later.
      if ($this->factory instanceof TraceKeeperInterface && $this->factory->keep($perfbase)) {
        $delivered = TRUE;
        return;
      }

      $result = $perfbase->submitTrace();
      $delivered = $result->isSuccess();

      if (!$delivered) {
        $this->handleSubmitFailure($result);
      }
    }
    catch (\Throwable $exception) {
      $this->errorHandler->handle($exception, $this->config, 'stop');
    }
    finally {
      $this->finishTrace($perfbase, !$delivered);
    }
  }

  /**
   * Gives up ownership of the trace and, unless delivered, discards its data.
   *
   * Without this, the calls and attributes of one job would be part of the
   * next trace of a long-running process.
   */
  private function finishTrace(Perfbase $perfbase, bool $discard): void {
    $this->started = FALSE;
    if ((self::$traceOwners[spl_object_id($perfbase)] ?? NULL) === $this) {
      unset(self::$traceOwners[spl_object_id($perfbase)]);
    }

    if (!$discard) {
      return;
    }

    try {
      $perfbase->reset();
    }
    catch (\Throwable $exception) {
      // Nothing else to clean up, and the original failure must not be lost.
    }
  }

  /**
   *
   */
  public function setAttribute(string $key, string $value): void {
    $this->attributes[$key] = $value;
  }

  /**
   * @param array<string, string> $attributes
   */
  public function setAttributes(array $attributes): void {
    foreach ($attributes as $key => $value) {
      $this->setAttribute($key, (string) $value);
    }
  }

  /**
   *
   */
  public function setException(\Throwable $exception): void {
    // The class name only: messages can hold personal data and secrets.
    $this->setAttribute('exception', get_debug_type($exception));
  }

  /**
   *
   */
  public function setExitCode(int $exitCode): void {
    $this->setAttribute('exit_code', (string) $exitCode);
  }

  /**
   *
   */
  public function getSpanName(): string {
    return $this->spanName;
  }

  /**
   *
   */
  public function wasStarted(): bool {
    return $this->started;
  }

  /**
   *
   */
  protected function setDefaultAttributes(): void {
    $hostname = gethostname();

    $this->setAttributes([
      'hostname' => is_string($hostname) ? $hostname : '',
      'php_version' => phpversion() ?: '',
    ]);
  }

  /**
   *
   */
  protected function passesSampleRateCheck(): bool {
    $sampleRate = $this->config['sample_rate'] ?? 0.1;

    if (!is_numeric($sampleRate)) {
      return FALSE;
    }

    $sampleRate = (float) $sampleRate;

    if ($sampleRate <= 0.0) {
      return FALSE;
    }

    if ($sampleRate >= 1.0) {
      return TRUE;
    }

    return (mt_rand() / mt_getrandmax()) <= $sampleRate;
  }

  /**
   *
   */
  protected function isProfilerAvailable(): bool {
    $perfbase = $this->getPerfbase();

    return $perfbase !== NULL && $perfbase->isExtensionAvailable();
  }

  /**
   *
   */
  protected function getEnvironment(): string {
    return $this->config['environment'];
  }

  /**
   *
   */
  protected function getAppVersion(): string {
    return $this->config['app_version'];
  }

  /**
   *
   */
  protected function getPerfbase(): ?Perfbase {
    if ($this->perfbase instanceof Perfbase) {
      return $this->perfbase;
    }

    $this->perfbase = $this->factory->getClient();

    return $this->perfbase;
  }

  /**
   *
   */
  private function handleSubmitFailure(SubmitResult $result): void {
    $this->errorHandler->handle(
          new \RuntimeException(sprintf(
              'Trace submission failed (%s): %s',
              $result->getStatus(),
              $result->getMessage()
          )),
          $this->config,
          'submit'
      );
  }

  /**
   * Hook for refreshing attributes that are only known when the work ends.
   */
  protected function beforeStop(): void {
  }

  /**
   *
   */
  abstract protected function shouldProfile(): bool;

  /**
   *
   */
  protected function shouldSubmitTrace(): bool {
    return TRUE;
  }

}

<?php

namespace Perfbase\Drupal\Lifecycle;

use Perfbase\Drupal\Config\ConfigResolver;
use Perfbase\Drupal\Runtime\PerfbaseFactoryInterface;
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
   *
   */
  public function startProfiling(): void {
    if ($this->started) {
      return;
    }

    try {
      $perfbase = $this->getPerfbase();
      if ($perfbase === NULL) {
        return;
      }

      if (isset(self::$traceOwners[spl_object_id($perfbase)])) {
        return;
      }

      if (!$this->passesSampleRateCheck() || !$this->shouldProfile()) {
        return;
      }

      $perfbase->startTraceSpan($this->spanName);
      $this->started = TRUE;
      self::$traceOwners[spl_object_id($perfbase)] = $this;
      $this->setDefaultAttributes();
    }
    catch (\Throwable $exception) {
      $this->errorHandler->handle($exception, $this->config, 'start');
    }
  }

  /**
   *
   */
  public function stopProfiling(): void {
    if (!$this->started) {
      return;
    }

    $perfbase = NULL;
    $submitted = FALSE;

    try {
      $perfbase = $this->getPerfbase();
      if ($perfbase === NULL) {
        return;
      }

      $this->beforeStop();

      foreach ($this->attributes as $key => $value) {
        $perfbase->setAttribute($key, $value);
      }

      if (!$perfbase->stopTraceSpan($this->spanName)) {
        return;
      }

      if (!$this->shouldSubmitTrace()) {
        $perfbase->reset();
        $submitted = TRUE;
        return;
      }

      $result = $perfbase->submitTrace();
      $submitted = TRUE;

      if (!$result->isSuccess()) {
        // The SDK keeps trace data after a failed delivery. Discard it so it
        // does not leak into the next trace of a long-running process
        // (drush queue:run, cron processing many queue items).
        $perfbase->reset();
        $this->handleSubmitFailure($result);
      }
    }
    catch (\Throwable $exception) {
      if ($perfbase !== NULL && !$submitted) {
        try {
          $perfbase->reset();
        }
        catch (\Throwable $resetException) {
          // Nothing else to clean up; report the original failure below.
        }
      }

      $this->errorHandler->handle($exception, $this->config, 'stop');
    }
    finally {
      $this->started = FALSE;
      if ($perfbase !== NULL && (self::$traceOwners[spl_object_id($perfbase)] ?? NULL) === $this) {
        unset(self::$traceOwners[spl_object_id($perfbase)]);
      }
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
  public function setException(string $message): void {
    $this->setAttribute('exception', $message);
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

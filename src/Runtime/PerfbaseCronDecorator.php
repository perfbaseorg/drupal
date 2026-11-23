<?php

namespace Perfbase\Drupal\Runtime;

use Drupal\Core\CronInterface;
use Perfbase\Drupal\Config\ConfigResolver;
use Perfbase\Drupal\Lifecycle\CronLifecycle;
use Perfbase\Drupal\Support\ErrorHandler;

/**
 *
 */
class PerfbaseCronDecorator implements CronInterface {
  private CronInterface $inner;

  private PerfbaseFactoryInterface $factory;

  private ConfigResolver $configResolver;

  private ErrorHandler $errorHandler;

  public function __construct(
    CronInterface $inner,
    PerfbaseFactoryInterface $factory,
    ConfigResolver $configResolver,
    ErrorHandler $errorHandler,
  ) {
    $this->inner = $inner;
    $this->factory = $factory;
    $this->configResolver = $configResolver;
    $this->errorHandler = $errorHandler;
  }

  /**
   * @return mixed
   */
  public function run() {
    $lifecycle = new CronLifecycle(
          'cron.run',
          $this->factory,
          $this->configResolver,
          $this->errorHandler
      );

    $lifecycle->startProfiling();

    try {
      $result = $this->inner->run();
    }
    catch (\Throwable $exception) {
      $this->finishAfterFailure($lifecycle, $exception);
      throw $exception;
    }

    $lifecycle->stopProfiling();

    return $result;
  }

  /**
   * Records the failure and finishes the trace without masking the exception.
   *
   * The original exception must reach the caller unchanged; a profiling
   * error (rethrown in debug mode) must never replace it.
   */
  private function finishAfterFailure(CronLifecycle $lifecycle, \Throwable $exception): void {
    try {
      $lifecycle->setException($exception->getMessage());
      $lifecycle->stopProfiling();
    }
    catch (\Throwable $profilingException) {
      // Ignored: the application's exception takes precedence.
    }
  }

}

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
      return $this->inner->run();
    }
    catch (\Throwable $exception) {
      $lifecycle->setException($exception->getMessage());
      throw $exception;
    } finally {
      $lifecycle->stopProfiling();
    }
  }

}

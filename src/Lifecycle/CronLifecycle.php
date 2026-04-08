<?php

namespace Perfbase\Drupal\Lifecycle;

use Perfbase\Drupal\Config\ConfigResolver;
use Perfbase\Drupal\Runtime\PerfbaseFactoryInterface;
use Perfbase\Drupal\Support\ErrorHandler;
use Perfbase\Drupal\Support\FilterMatcher;
use Perfbase\Drupal\Support\SpanNaming;

/**
 *
 */
class CronLifecycle extends AbstractDrupalProfiler {
  private string $taskName;

  public function __construct(
    string $taskName,
    PerfbaseFactoryInterface $factory,
    ConfigResolver $configResolver,
    ErrorHandler $errorHandler,
  ) {
    $this->taskName = $taskName;

    parent::__construct(
          SpanNaming::forCron($taskName),
          $factory,
          $configResolver,
          $errorHandler
      );
  }

  /**
   *
   */
  protected function shouldProfile(): bool {
    if (!$this->configResolver->isEnabled($this->config)) {
      return FALSE;
    }

    if (empty($this->config['profile_cron']) || !$this->isProfilerAvailable()) {
      return FALSE;
    }

    return FilterMatcher::passesFilters(
          [$this->taskName],
          is_array($this->config['include']) ? $this->config['include'] : [],
          is_array($this->config['exclude']) ? $this->config['exclude'] : [],
          'cron'
      );
  }

  /**
   *
   */
  protected function setDefaultAttributes(): void {
    parent::setDefaultAttributes();

    $this->setAttributes([
      'source' => 'cron',
      'action' => $this->taskName,
      'environment' => $this->getEnvironment(),
      'app_version' => $this->getAppVersion(),
    ]);
  }

}

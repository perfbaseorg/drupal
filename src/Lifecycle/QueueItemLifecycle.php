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
class QueueItemLifecycle extends AbstractDrupalProfiler {
  private string $pluginId;

  public function __construct(
    string $pluginId,
    PerfbaseFactoryInterface $factory,
    ConfigResolver $configResolver,
    ErrorHandler $errorHandler,
  ) {
    $this->pluginId = $pluginId;

    parent::__construct(
          SpanNaming::forQueue($pluginId),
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

    if (empty($this->config['profile_queue']) || !$this->isProfilerAvailable()) {
      return FALSE;
    }

    return FilterMatcher::passesFilters(
          [$this->pluginId],
          is_array($this->config['include']) ? $this->config['include'] : [],
          is_array($this->config['exclude']) ? $this->config['exclude'] : [],
          'queue'
      );
  }

  /**
   *
   */
  protected function setDefaultAttributes(): void {
    parent::setDefaultAttributes();

    $this->setAttributes([
      'source' => 'queue',
      'action' => $this->pluginId,
      'environment' => $this->getEnvironment(),
      'app_version' => $this->getAppVersion(),
      'queue' => $this->pluginId,
    ]);
  }

}

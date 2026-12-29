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
class ConsoleCommandLifecycle extends AbstractDrupalProfiler {
  private string $commandName;

  public function __construct(
    string $commandName,
    PerfbaseFactoryInterface $factory,
    ConfigResolver $configResolver,
    ErrorHandler $errorHandler,
  ) {
    $this->commandName = $commandName;

    parent::__construct(
          SpanNaming::forConsole($commandName),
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

    // `perfbase:show --run` asks for this command: nothing is sent, so the
    // switch for console profiling does not apply.
    if ((empty($this->config['profile_console']) && !self::isCapturing()) || !$this->isProfilerAvailable()) {
      return FALSE;
    }

    // Profiled, the sending would make a new trace to send each time.
    if (str_starts_with($this->commandName, 'perfbase:')) {
      return FALSE;
    }

    return FilterMatcher::passesFilters(
          [$this->commandName],
          is_array($this->config['include']) ? $this->config['include'] : [],
          is_array($this->config['exclude']) ? $this->config['exclude'] : [],
          'console'
      );
  }

  /**
   *
   */
  protected function setDefaultAttributes(): void {
    parent::setDefaultAttributes();

    $this->setAttributes([
      'source' => 'console',
      'action' => $this->commandName,
      'environment' => $this->getEnvironment(),
      'app_version' => $this->getAppVersion(),
      'drupal.command' => $this->commandName,
    ]);
  }

}

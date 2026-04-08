<?php

namespace Perfbase\Drupal\Runtime;

use Perfbase\Drupal\Config\ConfigResolver;
use Perfbase\Drupal\Support\ErrorHandler;
use Perfbase\SDK\Config;
use Perfbase\SDK\Perfbase;

/**
 *
 */
class PerfbaseFactory implements PerfbaseFactoryInterface {
  private ConfigResolver $configResolver;

  private ErrorHandler $errorHandler;

  private ?Perfbase $client = NULL;

  private bool $attempted = FALSE;

  public function __construct(ConfigResolver $configResolver, ErrorHandler $errorHandler) {
    $this->configResolver = $configResolver;
    $this->errorHandler = $errorHandler;
  }

  /**
   *
   */
  public function getClient(): ?Perfbase {
    if ($this->attempted) {
      return $this->client;
    }

    $this->attempted = TRUE;
    $config = $this->configResolver->getConfig();

    if (!$this->configResolver->isEnabled($config)) {
      return NULL;
    }

    try {
      $this->client = $this->instantiateClient($this->configResolver->getSdkConfig());
    }
    catch (\Throwable $exception) {
      $this->errorHandler->handle($exception, $config, 'factory');
      $this->client = NULL;
    }

    return $this->client;
  }

  /**
   * @param array<string, mixed> $sdkConfig
   */
  protected function instantiateClient(array $sdkConfig): Perfbase {
    return new Perfbase(Config::fromArray($sdkConfig));
  }

}

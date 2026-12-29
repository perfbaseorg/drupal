<?php

namespace Perfbase\Drupal\Runtime;

use Perfbase\Drupal\Buffer\Buffering;
use Perfbase\Drupal\Config\ConfigResolver;
use Perfbase\Drupal\Support\ErrorHandler;
use Perfbase\SDK\Config;
use Perfbase\SDK\Extension\ExtensionInterface;
use Perfbase\SDK\Extension\PerfbaseExtension;
use Perfbase\SDK\Perfbase;

/**
 *
 */
class PerfbaseFactory implements PerfbaseFactoryInterface, TraceKeeperInterface {
  private ConfigResolver $configResolver;

  private ErrorHandler $errorHandler;

  private ?Perfbase $client = NULL;

  private bool $attempted = FALSE;

  private ?Buffering $buffering;

  public function __construct(ConfigResolver $configResolver, ErrorHandler $errorHandler, ?Buffering $buffering = NULL) {
    $this->configResolver = $configResolver;
    $this->errorHandler = $errorHandler;
    $this->buffering = $buffering;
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

  public function keep(Perfbase $client): bool {
    $buffer = $this->buffering?->buffer();
    if ($this->buffering === NULL || $buffer === NULL) {
      return FALSE;
    }

    $trace = $this->take($client);
    $this->buffering->store($buffer, $trace['payload'], $trace['version'], $trace['wire']);

    return TRUE;
  }

  public function take(Perfbase $client): array {
    $extension = $this->extension();
    try {
      // As submitTrace() does, so that both ways record the same.
      $client->setAttribute('feature_flags', (string) $extension->getFlags());
      $payload = $client->getTraceData();
      $version = $extension->getVersion();
      $wireVersion = $extension->getWireVersion();
    }
    finally {
      $client->reset();
    }

    if ($payload === '' || $version === '' || $wireVersion <= 0) {
      throw new \RuntimeException('Extension returned no usable trace');
    }

    return ['payload' => $payload, 'version' => $version, 'wire' => $wireVersion];
  }

  /**
   * The extension that the client records with.
   */
  protected function extension(): ExtensionInterface {
    return new PerfbaseExtension();
  }

  /**
   * @param array<string, mixed> $sdkConfig
   */
  protected function instantiateClient(array $sdkConfig): Perfbase {
    return new Perfbase(Config::fromArray($sdkConfig));
  }

}

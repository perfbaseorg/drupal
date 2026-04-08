<?php

namespace Perfbase\Drupal\Queue;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Queue\QueueWorkerInterface;
use Drupal\Core\Queue\QueueWorkerManagerInterface;
use Drupal\Core\Plugin\DefaultPluginManager;
use Perfbase\Drupal\Config\ConfigResolver;
use Perfbase\Drupal\Runtime\PerfbaseFactoryInterface;
use Perfbase\Drupal\Support\ErrorHandler;

/**
 *
 */
class PerfbaseQueueWorkerManagerDecorator implements QueueWorkerManagerInterface {
  private QueueWorkerManagerInterface $inner;

  private PerfbaseFactoryInterface $factory;

  private ConfigResolver $configResolver;

  private ErrorHandler $errorHandler;

  public function __construct(
    QueueWorkerManagerInterface $inner,
    PerfbaseFactoryInterface $factory,
    ConfigResolver $configResolver,
    ErrorHandler $errorHandler,
  ) {
    $this->inner = $inner;
    $this->factory = $factory;
    $this->configResolver = $configResolver;
    $this->errorHandler = $errorHandler;
    $this->setCacheBackend($inner, 'queue_plugins');
  }

  /**
   * @param string $plugin_id
   * @param array<string, mixed> $configuration
   * @return mixed
   */
  public function createInstance($plugin_id, array $configuration = []) {
    $instance = $this->inner->createInstance($plugin_id, $configuration);

    if (!$instance instanceof QueueWorkerInterface) {
      return $instance;
    }

    return new ProfiledQueueWorker(
          $instance,
          (string) $plugin_id,
          $this->factory,
          $this->configResolver,
          $this->errorHandler
      );
  }

  /**
   * @return array<string, mixed>
   */
  public function getDefinitions(): array {
    return $this->inner->getDefinitions();
  }

  /**
   * @param string $plugin_id
   * @param bool $exception_on_invalid
   *
   * @return array<string, mixed>|null
   */
  public function getDefinition($plugin_id, $exception_on_invalid = TRUE) {
    $definition = $this->inner->getDefinition($plugin_id, $exception_on_invalid);

    if ($definition === NULL) {
      return NULL;
    }

    if (!is_array($definition)) {
      throw new \UnexpectedValueException('Queue worker definitions must be arrays.');
    }

    $normalized = [];

    foreach ($definition as $key => $value) {
      $normalized[(string) $key] = $value;
    }

    return $normalized;
  }

  /**
   * @param string $plugin_id
   */
  public function hasDefinition($plugin_id): bool {
    return $this->inner->hasDefinition($plugin_id);
  }

  /**
   * @param array<string, mixed> $options
   * @return mixed
   */
  public function getInstance(array $options) {
    return $this->inner->getInstance($options);
  }

  /**
   * @param array<int, mixed> $arguments
   * @return mixed
   */
  public function __call(string $name, array $arguments) {
    return $this->inner->{$name}(...$arguments);
  }

  private function setCacheBackend(QueueWorkerManagerInterface $manager, string $cacheKey): void {
    if (!$manager instanceof DefaultPluginManager) {
      return;
    }

    $cacheState = $this->extractCacheState($manager, $cacheKey);
    if ($cacheState === NULL) {
      return;
    }

    $manager->setCacheBackend(
      $cacheState['cache_backend'],
      $cacheState['cache_key'],
      $cacheState['cache_tags']
    );
  }

  /**
   * @return array{
   *   cache_backend: \Drupal\Core\Cache\CacheBackendInterface,
   *   cache_key: string,
   *   cache_tags: array<int, string>
   * }|null
   */
  private function extractCacheState(DefaultPluginManager $manager, string $defaultCacheKey): ?array {
    $reflection = new \ReflectionObject($manager);

    $cacheBackend = $this->readProperty($reflection, $manager, 'cacheBackend');
    if (!$cacheBackend instanceof CacheBackendInterface) {
      return NULL;
    }

    $cacheKey = $this->readProperty($reflection, $manager, 'cacheKey');
    if (!is_string($cacheKey) || $cacheKey === '') {
      $cacheKey = $defaultCacheKey;
    }

    $cacheTags = $this->readProperty($reflection, $manager, 'cacheTags');
    $normalizedTags = [];
    if (is_array($cacheTags)) {
      foreach ($cacheTags as $tag) {
        if (is_string($tag)) {
          $normalizedTags[] = $tag;
        }
      }
    }

    return [
      'cache_backend' => $cacheBackend,
      'cache_key' => $cacheKey,
      'cache_tags' => $normalizedTags,
    ];
  }

  /**
   * @return mixed
   */
  private function readProperty(\ReflectionObject $reflection, object $object, string $property) {
    $current = $reflection;

    while ($current instanceof \ReflectionClass) {
      if ($current->hasProperty($property)) {
        $propertyReflection = $current->getProperty($property);
        $propertyReflection->setAccessible(TRUE);
        return $propertyReflection->getValue($object);
      }

      $current = $current->getParentClass();
    }

    return NULL;
  }

}

<?php

namespace Perfbase\Drupal\Tests\Unit;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Perfbase\SDK\Perfbase;
use Drupal\Core\Queue\QueueWorkerInterface;
use Perfbase\Drupal\Config\ConfigResolver;
use Perfbase\Drupal\Queue\PerfbaseQueueWorkerManager;
use Perfbase\Drupal\Queue\ProfiledQueueWorker;
use Perfbase\Drupal\Runtime\PerfbaseFactory;
use Perfbase\Drupal\Support\ErrorHandler;
use Perfbase\Drupal\Tests\Bootstrap\ArrayConfigFactory;
use Perfbase\Drupal\Tests\Bootstrap\DummyQueueWorker;
use Perfbase\Drupal\Tests\Bootstrap\FakePerfbaseFactory;
use Perfbase\Drupal\Tests\Bootstrap\TestPerfbase;
use PHPUnit\Framework\TestCase;

/**
 *
 */
class PerfbaseFactoryAndQueueTest extends TestCase {

  /**
   *
   */
  private function enabledResolver(): ConfigResolver {
    return new ConfigResolver(new ArrayConfigFactory(), [
      'enabled' => TRUE,
      'api_key' => 'token',
    ]);
  }

  /**
   *
   */
  public function testFactoryCachesClientInstance(): void {
    $expected = new TestPerfbase();

    $factory = new class($this->enabledResolver(), new ErrorHandler(), $expected) extends PerfbaseFactory {
      private TestPerfbase $testClient;

      public function __construct(ConfigResolver $resolver, ErrorHandler $errorHandler, TestPerfbase $testClient) {
        parent::__construct($resolver, $errorHandler);
        $this->testClient = $testClient;
      }

      /**
       *
       */
      protected function instantiateClient(array $sdkConfig): Perfbase {
        return $this->testClient;
      }

    };

    $this->assertSame($expected, $factory->getClient());
    $this->assertSame($expected, $factory->getClient());
  }

  /**
   *
   */
  public function testFactoryReturnsNullWhenDisabled(): void {
    $factory = new class(new ConfigResolver(new ArrayConfigFactory()), new ErrorHandler()) extends PerfbaseFactory {

      /**
       *
       */
      protected function instantiateClient(array $sdkConfig): Perfbase {
        throw new \RuntimeException('should not be called');
      }

    };

    $this->assertNull($factory->getClient());
  }

  /**
   *
   */
  public function testProfiledQueueWorkerProxiesMetadataAndExtraCalls(): void {
    $perfbase = new TestPerfbase();
    $inner = new class extends DummyQueueWorker {

      /**
       *
       */
      public function getPluginId(): string {
        return 'email:send';
      }

      /**
       *
       */
      public function getPluginDefinition(): array {
        return ['id' => 'email:send'];
      }

      /**
       *
       */
      public function extra(): string {
        return 'extra';
      }

    };

    $worker = new ProfiledQueueWorker(
          $inner,
          'email:send',
          new FakePerfbaseFactory($perfbase),
          new ConfigResolver(new ArrayConfigFactory(), [
            'enabled' => TRUE,
            'api_key' => 'token',
            'sample_rate' => 1.0,
            'profile_queue' => TRUE,
            'include' => ['queue' => ['*']],
            'exclude' => ['queue' => []],
          ]),
          new ErrorHandler()
      );

    $worker->processItem(['id' => 1]);

    $this->assertSame('email:send', $worker->getPluginId());
    $this->assertSame(['id' => 'email:send'], $worker->getPluginDefinition());
    $this->assertSame('email', $worker->getBaseId());
    $this->assertSame('send', $worker->getDerivativeId());
    $this->assertSame('extra', $worker->extra());
  }

  /**
   *
   */
  public function testQueueWorkerManagerWrapsQueueWorkers(): void {
    $manager = new class(
      new \ArrayIterator([]),
      $this->createStub(CacheBackendInterface::class),
      $this->createStub(ModuleHandlerInterface::class),
      new FakePerfbaseFactory(new TestPerfbase()),
      $this->enabledResolver(),
      new ErrorHandler()
    ) extends PerfbaseQueueWorkerManager {

      /**
       * @param mixed $instance
       *
       * @return mixed
       */
      public function publicWrapInstance($instance, string $pluginId) {
        return $this->wrapInstance($instance, $pluginId);
      }

    };

    $worker = new class implements QueueWorkerInterface {

      /**
       *
       */
      public function getPluginId(): string {
        return 'worker';
      }

      /**
       * @return array<string, mixed>
       */
      public function getPluginDefinition(): array {
        return ['id' => 'worker'];
      }

      /**
       *
       */
      public function processItem($data): void {
      }

      /**
       *
       */
      public function extra(string $value): string {
        return strtoupper($value);
      }

    };

    $wrapped = $manager->publicWrapInstance($worker, 'worker');

    $this->assertInstanceOf(ProfiledQueueWorker::class, $wrapped);
    $this->assertSame('VALUE', $wrapped->extra('value'));
  }

  /**
   *
   */
  public function testQueueWorkerManagerUsesInheritedGetDefinitionImplementation(): void {
    $method = new \ReflectionMethod(PerfbaseQueueWorkerManager::class, 'getDefinition');

    $this->assertNotSame(PerfbaseQueueWorkerManager::class, $method->getDeclaringClass()->getName());
  }

}

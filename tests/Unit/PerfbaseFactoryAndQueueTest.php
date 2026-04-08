<?php

namespace Perfbase\Drupal\Tests\Unit;

use Perfbase\SDK\Perfbase;
use Drupal\Core\Queue\QueueWorkerManagerInterface;
use Drupal\Core\Queue\QueueWorkerInterface;
use Perfbase\Drupal\Config\ConfigResolver;
use Perfbase\Drupal\Queue\PerfbaseQueueWorkerManagerDecorator;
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
  public function testQueueManagerDecoratorProxiesManagerMethods(): void {
    $inner = new class implements QueueWorkerManagerInterface {

      /**
       *
       */
      public function createInstance($plugin_id, array $configuration = []) {
        return new class implements QueueWorkerInterface {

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

        };
      }

      /**
       *
       */
      public function getDefinitions(): array {
        return ['worker' => ['id' => 'worker']];
      }

      /**
       *
       */
      public function getDefinition($plugin_id, $exception_on_invalid = TRUE): array {
        return ['id' => $plugin_id, 'strict' => $exception_on_invalid];
      }

      /**
       *
       */
      public function hasDefinition($plugin_id): bool {
        return $plugin_id === 'worker';
      }

      /**
       *
       */
      public function getInstance(array $options) {
        return $options;
      }

      /**
       *
       */
      public function extra(string $value): string {
        return strtoupper($value);
      }

    };

    $decorator = new PerfbaseQueueWorkerManagerDecorator(
          $inner,
          new FakePerfbaseFactory(new TestPerfbase()),
          $this->enabledResolver(),
          new ErrorHandler()
      );

    $this->assertInstanceOf(ProfiledQueueWorker::class, $decorator->createInstance('worker'));
    $this->assertSame(['worker' => ['id' => 'worker']], $decorator->getDefinitions());
    $this->assertSame(['id' => 'worker', 'strict' => TRUE], $decorator->getDefinition('worker'));
    $this->assertTrue($decorator->hasDefinition('worker'));
    $this->assertSame(['id' => 1], $decorator->getInstance(['id' => 1]));
    $this->assertSame('VALUE', $decorator->extra('value'));
  }

  /**
   *
   */
  public function testQueueManagerDecoratorPreservesNullForMissingDefinitionWhenExceptionsDisabled(): void {
    $inner = new class implements QueueWorkerManagerInterface {

      /**
       *
       */
      public function createInstance($plugin_id, array $configuration = []) {
        return new DummyQueueWorker();
      }

      /**
       *
       */
      public function getDefinitions(): array {
        return [];
      }

      /**
       *
       */
      public function getDefinition($plugin_id, $exception_on_invalid = TRUE) {
        return $exception_on_invalid ? ['id' => $plugin_id] : NULL;
      }

      /**
       *
       */
      public function hasDefinition($plugin_id): bool {
        return FALSE;
      }

      /**
       *
       */
      public function getInstance(array $options) {
        return $options;
      }

    };

    $decorator = new PerfbaseQueueWorkerManagerDecorator(
      $inner,
      new FakePerfbaseFactory(new TestPerfbase()),
      $this->enabledResolver(),
      new ErrorHandler()
    );

    $this->assertNull($decorator->getDefinition('missing', FALSE));
  }

}

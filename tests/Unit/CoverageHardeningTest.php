<?php

namespace Perfbase\Drupal\Tests\Unit;

use Perfbase\SDK\Perfbase;
use Perfbase\Drupal\Runtime\PerfbaseCronDecorator;
use Drupal\Core\CronInterface;
use Perfbase\Drupal\Config\ConfigResolver;
use Perfbase\Drupal\EventSubscriber\ConsoleLifecycleSubscriber;
use Perfbase\Drupal\EventSubscriber\HttpLifecycleSubscriber;
use Perfbase\Drupal\Lifecycle\AbstractDrupalProfiler;
use Perfbase\Drupal\Runtime\ActiveLifecycleRegistry;
use Perfbase\Drupal\Runtime\PerfbaseFactory;
use Perfbase\Drupal\Runtime\PerfbaseFactoryInterface;
use Perfbase\Drupal\Support\ErrorHandler;
use Perfbase\Drupal\Support\FilterMatcher;
use Perfbase\Drupal\Support\SpanNaming;
use Perfbase\Drupal\Tests\Bootstrap\ArrayConfigFactory;
use Perfbase\Drupal\Tests\Bootstrap\FakePerfbaseFactory;
use Perfbase\Drupal\Tests\Bootstrap\TestPerfbase;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Perfbase\SDK\SubmitResult;

/**
 *
 */
class CoverageHardeningTest extends TestCase {

  /**
   *
   */
  private function resolver(array $overrides = []): ConfigResolver {
    return new ConfigResolver(new ArrayConfigFactory(), array_replace_recursive([
      'enabled' => TRUE,
      'api_key' => 'token',
      'sample_rate' => 1.0,
      'profile_http' => TRUE,
      'profile_console' => TRUE,
      'profile_cron' => TRUE,
      'profile_queue' => TRUE,
      'include' => [
        'http' => ['*'],
        'console' => ['*'],
        'cron' => ['*'],
        'queue' => ['*'],
      ],
      'exclude' => [
        'http' => [],
        'console' => [],
        'cron' => [],
        'queue' => [],
      ],
      'environment' => 'test',
      'app_version' => '1.0.0',
    ], $overrides));
  }

  /**
   *
   */
  private function kernel(): HttpKernelInterface {
    return new class implements HttpKernelInterface {

      /**
       *
       */
      public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = TRUE): Response {
        return new Response();
      }

    };
  }

  /**
   *
   */
  public function testErrorHandlerProductionLoggingPathDoesNotThrow(): void {
    $handler = new ErrorHandler();
    $handler->handle(new \RuntimeException('logged'), ['debug' => FALSE, 'log_errors' => TRUE], 'coverage');

    $this->addToAssertionCount(1);
  }

  /**
   *
   */
  public function testSpanNamingHelperMethodsCoverFallbackPaths(): void {
    $request = Request::create(
          'https://example.test/orders/1234?token=secret',
          'POST',
          [],
          [],
          [],
          ['HTTP_HOST' => 'example.test', 'HTTPS' => 'on']
      );
    $request->attributes->set('_route', 'orders.view');

    $components = SpanNaming::httpFilterComponents($request);

    $this->assertContains('POST orders.view', $components);
    $this->assertSame('cli', SpanNaming::forConsole('cache:rebuild'));
    $this->assertSame('cron', SpanNaming::forCron('cron.run'));
    $this->assertSame('cron', SpanNaming::forCron('custom'));
    $this->assertSame('queue', SpanNaming::forQueue('worker.alpha'));
  }

  /**
   *
   */
  public function testFilterMatcherRejectsEmptyIncludeList(): void {
    $this->assertFalse(FilterMatcher::passesFilters(['foo'], [], [], 'http'));
  }

  /**
   *
   */
  public function testPerfbaseFactoryHandlesInstantiationFailureAndCachesNull(): void {
    $captured = [];
    $handler = new class($captured) extends ErrorHandler {
      /** @var array<int, string> */
      public array $contexts = [];

      public function __construct(array &$captured) {
        $this->contexts = &$captured;
      }

      /**
       *
       */
      public function handle(\Throwable $exception, array $config, string $context = ''): void {
        $this->contexts[] = $context . ':' . $exception->getMessage();
      }

    };

    $factory = new class($this->resolver(), $handler) extends PerfbaseFactory {

      /**
       *
       */
      protected function instantiateClient(array $sdkConfig): Perfbase {
        throw new \RuntimeException('factory failed');
      }

    };

    $this->assertNull($factory->getClient());
    $this->assertNull($factory->getClient());
    $this->assertSame(['factory:factory failed'], $captured);
  }

  /**
   *
   */
  public function testAbstractProfilerHandlesSubmitFailureAndExposesHelpers(): void {
    $perfbase = new TestPerfbase();
    $perfbase->submitResult = SubmitResult::retryableFailure(503, 'temporary failure');

    $captured = [];
    $handler = new class($captured) extends ErrorHandler {
      /** @var array<int, string> */
      public array $messages = [];

      public function __construct(array &$messages) {
        $this->messages = &$messages;
      }

      /**
       *
       */
      public function handle(\Throwable $exception, array $config, string $context = ''): void {
        $this->messages[] = $context . ':' . $exception->getMessage();
      }

    };

    $lifecycle = new class(
            'test.span',
            new FakePerfbaseFactory($perfbase),
            $this->resolver(),
            $handler
        ) extends AbstractDrupalProfiler {

      /**
       *
       */
      protected function shouldProfile(): bool {
        return TRUE;
      }

      /**
       *
       */
      public function exposeEnvironment(): string {
        return $this->getEnvironment();
      }

      /**
       *
       */
      public function exposeAppVersion(): string {
        return $this->getAppVersion();
      }

      /**
       *
       */
      public function exposeProfilerAvailable(): bool {
        return $this->isProfilerAvailable();
      }

    };

    $this->assertSame('test.span', $lifecycle->getSpanName());
    $this->assertFalse($lifecycle->wasStarted());
    $this->assertSame('test', $lifecycle->exposeEnvironment());
    $this->assertSame('1.0.0', $lifecycle->exposeAppVersion());
    $this->assertTrue($lifecycle->exposeProfilerAvailable());

    $lifecycle->startProfiling();
    $lifecycle->setException(new \RuntimeException('boom'));
    $lifecycle->setExitCode(12);
    $lifecycle->stopProfiling();

    $this->assertSame(\RuntimeException::class, $perfbase->attributes['exception']);
    $this->assertSame('12', $perfbase->attributes['exit_code']);
    $this->assertSame(['submit:Trace submission failed (retryable_failure): temporary failure'], $captured);
    $this->assertFalse($lifecycle->wasStarted());
  }

  /**
   *
   */
  public function testAbstractProfilerCanDropTraceWithoutSubmitting(): void {
    $perfbase = new TestPerfbase();

    $lifecycle = new class(
            'test.drop',
            new FakePerfbaseFactory($perfbase),
            $this->resolver(),
            new ErrorHandler()
        ) extends AbstractDrupalProfiler {

      /**
       *
       */
      protected function shouldProfile(): bool {
        return TRUE;
      }

      /**
       *
       */
      protected function shouldSubmitTrace(): bool {
        return FALSE;
      }

    };

    $lifecycle->startProfiling();
    $lifecycle->stopProfiling();

    $this->assertSame(0, $perfbase->submitCalls);
    $this->assertSame(1, $perfbase->resetCalls);
    $this->assertFalse($lifecycle->wasStarted());
  }

  /**
   *
   */
  public function testAbstractProfilerNoopsWhenFactoryReturnsNullOrSamplingFails(): void {
    $lifecycle = new class(
            'null.span',
            new class implements PerfbaseFactoryInterface {

                /**
                 *
                 */
public function getClient(): ?Perfbase {
                    return NULL;
}

            },
            $this->resolver(),
            new ErrorHandler()
        ) extends AbstractDrupalProfiler {

      /**
       *
       */
      protected function shouldProfile(): bool {
        return TRUE;
      }

    };

    $lifecycle->startProfiling();
    $this->assertFalse($lifecycle->wasStarted());

    $perfbase = new TestPerfbase();
    $samplingLifecycle = new class(
            'sample.zero',
            new FakePerfbaseFactory($perfbase),
            $this->resolver(['sample_rate' => 0.0]),
            new ErrorHandler()
        ) extends AbstractDrupalProfiler {

      /**
       *
       */
      protected function shouldProfile(): bool {
        return TRUE;
      }

    };

    $samplingLifecycle->startProfiling();
    $this->assertSame([], $perfbase->started);
  }

  /**
   *
   */
  public function testHttpSubscriberIgnoresSubRequests(): void {
    $perfbase = new TestPerfbase();
    $subscriber = new HttpLifecycleSubscriber(
          new FakePerfbaseFactory($perfbase),
          $this->resolver(),
          new ErrorHandler(),
          new ActiveLifecycleRegistry()
      );

    $request = Request::create('https://example.test/sub', 'GET');
    $subscriber->onRequest(new RequestEvent($this->kernel(), $request, HttpKernelInterface::SUB_REQUEST));

    $this->assertSame([], $perfbase->started);
  }

  /**
   *
   */
  public function testConsoleSubscriberFallsBackToInputArgumentAndUnknown(): void {
    $perfbase = new TestPerfbase();
    $subscriber = new ConsoleLifecycleSubscriber(
          new FakePerfbaseFactory($perfbase),
          $this->resolver(),
          new ErrorHandler(),
          new ActiveLifecycleRegistry()
      );

    $output = new NullOutput();
    $subscriber->onCommand(new ConsoleCommandEvent(NULL, new ArrayInput(['queue:work']), $output));
    $this->assertSame(['cli'], $perfbase->started);

    $subscriber = new ConsoleLifecycleSubscriber(
          new FakePerfbaseFactory($perfbase = new TestPerfbase()),
          $this->resolver(),
          new ErrorHandler(),
          new ActiveLifecycleRegistry()
      );
    $subscriber->onCommand(new ConsoleCommandEvent(NULL, new ArrayInput([]), $output));
    $this->assertSame(['cli'], $perfbase->started);
  }

  /**
   *
   */
  public function testCronDecoratorCapturesExceptionAndStillStopsProfiling(): void {
    $perfbase = new TestPerfbase();
    $decorator = new PerfbaseCronDecorator(
          new class implements CronInterface {

              /**
               *
               */
            public function run() {
                  throw new \RuntimeException('cron failed');
            }

          },
          new FakePerfbaseFactory($perfbase),
          $this->resolver(),
          new ErrorHandler()
      );

    try {
      $decorator->run();
      $this->fail('Expected exception was not thrown.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('cron failed', $exception->getMessage());
    }

    $this->assertSame(\RuntimeException::class, $perfbase->attributes['exception']);
    $this->assertSame(['cron'], $perfbase->stopped);
  }

}

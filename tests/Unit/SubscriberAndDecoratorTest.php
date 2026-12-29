<?php

namespace Perfbase\Drupal\Tests\Unit;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\CronInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Perfbase\Drupal\Config\ConfigResolver;
use Perfbase\Drupal\EventSubscriber\ConsoleLifecycleSubscriber;
use Perfbase\Drupal\EventSubscriber\HttpLifecycleSubscriber;
use Perfbase\Drupal\Queue\PerfbaseQueueWorkerManager;
use Perfbase\Drupal\Queue\ProfiledQueueWorker;
use Perfbase\Drupal\Runtime\ActiveLifecycleRegistry;
use Perfbase\Drupal\Runtime\PerfbaseCronDecorator;
use Perfbase\Drupal\Support\ErrorHandler;
use Perfbase\Drupal\Tests\Bootstrap\ArrayConfigFactory;
use Perfbase\Drupal\Tests\Bootstrap\DummyQueueWorker;
use Perfbase\Drupal\Tests\Bootstrap\FakePerfbaseFactory;
use Perfbase\Drupal\Tests\Bootstrap\TestPerfbase;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Event\ConsoleErrorEvent;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 *
 */
class SubscriberAndDecoratorTest extends TestCase {

  /**
   *
   */
  private function resolver(): ConfigResolver {
    return new ConfigResolver(new ArrayConfigFactory(), [
      'enabled' => TRUE,
      'api_key' => 'token',
      'sample_rate' => 1.0,
      'profile_console' => TRUE,
      'profile_http' => TRUE,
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
    ]);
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
  private function makeRequest(string $method, string $path): Request {
    return Request::create(
          'https://example.test' . $path,
          $method,
          [],
          [],
          [],
          [
            'HTTP_HOST' => 'example.test',
            'HTTPS' => 'on',
          ]
      );
  }

  /**
   *
   */
  public function testHttpSubscriberRunsFullLifecycle(): void {
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    $_SERVER['HTTP_USER_AGENT'] = 'PHPUnit';

    $perfbase = new TestPerfbase();
    $subscriber = new HttpLifecycleSubscriber(
          new FakePerfbaseFactory($perfbase),
          $this->resolver(),
          new ErrorHandler(),
          new ActiveLifecycleRegistry()
      );

    $request = $this->makeRequest('POST', '/batch/123');
    $kernel = $this->kernel();
    $subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
    $subscriber->onException(new ExceptionEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new \RuntimeException('fail')));
    $subscriber->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new Response('', 500)));
    $subscriber->onTerminate(new TerminateEvent($kernel, $request, new Response('', 500)));

    $this->assertSame(\RuntimeException::class, $perfbase->attributes['exception']);
    $this->assertSame('500', $perfbase->attributes['http_status_code']);
    $this->assertSame(1, $perfbase->submitCalls);
    $this->assertSame(0, $perfbase->resetCalls);
  }

  /**
   *
   */
  public function testConsoleSubscriberTracksErrorAndExitCode(): void {
    $perfbase = new TestPerfbase();
    $subscriber = new ConsoleLifecycleSubscriber(
          new FakePerfbaseFactory($perfbase),
          $this->resolver(),
          new ErrorHandler(),
          new ActiveLifecycleRegistry()
      );

    $command = new Command('cache:rebuild');
    $input = new ArrayInput(['cache:rebuild']);
    $output = new NullOutput();

    $subscriber->onCommand(new ConsoleCommandEvent($command, $input, $output));
    $subscriber->onError(new ConsoleErrorEvent($input, $output, new \RuntimeException('boom'), $command));
    $subscriber->onTerminate(new ConsoleTerminateEvent($command, $input, $output, 1));

    $this->assertSame(\RuntimeException::class, $perfbase->attributes['exception']);
    $this->assertSame('1', $perfbase->attributes['exit_code']);
  }

  /**
   *
   */
  public function testCronDecoratorProfilesAndPreservesReturnValue(): void {
    $perfbase = new TestPerfbase();
    $cron = new class implements CronInterface {

      /**
       *
       */
      public function run() {
        return 'done';
      }

    };

    $decorator = new PerfbaseCronDecorator(
          $cron,
          new FakePerfbaseFactory($perfbase),
          $this->resolver(),
          new ErrorHandler()
      );

    $this->assertSame('done', $decorator->run());
    $this->assertSame('cron.run', $perfbase->attributes['action']);
  }

  /**
   *
   */
  public function testQueueManagerWrapsWorkers(): void {
    $perfbase = new TestPerfbase();
    $manager = new class(
      new \ArrayIterator([]),
      $this->createStub(CacheBackendInterface::class),
      $this->createStub(ModuleHandlerInterface::class),
      new FakePerfbaseFactory($perfbase),
      $this->resolver(),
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

    $worker = $manager->publicWrapInstance(new DummyQueueWorker(), 'test_worker');

    $this->assertInstanceOf(ProfiledQueueWorker::class, $worker);

    $worker->processItem(['id' => 1]);

    $this->assertSame('test_worker', $perfbase->attributes['action']);
  }

}

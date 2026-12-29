<?php

namespace Perfbase\Drupal\Tests\Unit;

use Drupal\Core\CronInterface;
use Drupal\Core\Queue\QueueWorkerInterface;
use Perfbase\Drupal\Config\ConfigResolver;
use Perfbase\Drupal\EventSubscriber\ConsoleLifecycleSubscriber;
use Perfbase\Drupal\EventSubscriber\HttpLifecycleSubscriber;
use Perfbase\Drupal\Queue\ProfiledQueueWorker;
use Perfbase\Drupal\Runtime\ActiveLifecycleRegistry;
use Perfbase\Drupal\Runtime\PerfbaseCronDecorator;
use Perfbase\Drupal\Support\ErrorHandler;
use Perfbase\Drupal\Tests\Bootstrap\ArrayConfigFactory;
use Perfbase\Drupal\Tests\Bootstrap\CollectingExtension;
use Perfbase\Drupal\Tests\Bootstrap\FakePerfbaseFactory;
use Perfbase\Drupal\Tests\Bootstrap\ScriptedHttpClient;
use Perfbase\SDK\Config;
use Perfbase\SDK\Http\ApiClient;
use Perfbase\SDK\Perfbase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Event\ConsoleErrorEvent;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * What one trace collects must never reach the next one.
 *
 * Uses the real SDK client with a fake extension and HTTP client.
 */
class TraceIsolationTest extends TestCase {
  private const MESSAGE = 'No account for markerA1@example.test, token tok_markerB2abc';

  private CollectingExtension $extension;

  private ScriptedHttpClient $http;

  private FakePerfbaseFactory $factory;

  private ConfigResolver $resolver;

  /**
   *
   */
  protected function setUp(): void {
    $this->extension = new CollectingExtension();
    $this->http = new ScriptedHttpClient();
    $config = Config::fromArray(['api_key' => 'token']);
    $this->factory = new FakePerfbaseFactory(new Perfbase($config, $this->extension, new ApiClient($config, $this->http)));
    $this->resolver = new ConfigResolver(new ArrayConfigFactory(), [
      'enabled' => TRUE,
      'api_key' => 'token',
      'sample_rate' => 1.0,
      'log_errors' => FALSE,
      'profile_http' => TRUE,
      'profile_console' => TRUE,
      'profile_cron' => TRUE,
      'profile_queue' => TRUE,
    ]);
  }

  /**
   * @return array<string, array{int|\Throwable|string}>
   */
  public static function firstUploadFailures(): array {
    return [
      'refused' => [429],
      'throws' => [new \RuntimeException('connection lost')],
      'attribute throws' => ['attribute'],
      'span does not stop' => ['stop'],
    ];
  }

  /**
   * The annotation is for PHPUnit 9.6, the attribute for PHPUnit 12.
   *
   * @param int|\Throwable|string $failure
   *
   * @dataProvider firstUploadFailures
   */
  #[DataProvider('firstUploadFailures')]
  public function testSecondTraceHoldsOnlyItsOwnData($failure): void {
    if ($failure === 'attribute') {
      $this->extension->throwOnAttribute = 'hostname';
    }
    elseif ($failure === 'stop') {
      // The application reset the shared client while the job was running.
      $this->http->responses = [];
    }
    else {
      $this->http->responses = [$failure];
    }

    $this->queueJob('first', function () use ($failure): void {
      $this->extension->call('first_call');
      if ($failure === 'stop') {
        $client = $this->factory->getClient();
        $client->reset();
        $this->extension->call('after_reset_call');
      }
    });

    $this->assertSame([], $this->extension->calls);
    $this->assertSame([], $this->extension->attributes);

    $this->extension->throwOnAttribute = NULL;
    $this->queueJob('second', function (): void {
      $this->extension->call('second_call');
    });

    $sent = $this->http->traces[count($this->http->traces) - 1];
    $this->assertSame(['second_call'], $sent['calls']);
    $this->assertSame('second', $sent['attributes']['queue']);
  }

  /**
   *
   */
  public function testExceptionAttributeIsTheClassNameOnly(): void {
    $error = new \DomainException(self::MESSAGE);
    $throw = function () use ($error): void {
      throw $error;
    };

    try {
      $this->queueJob('failing', $throw);
    }
    catch (\DomainException $exception) {
      // Expected.
    }

    $cron = new PerfbaseCronDecorator(
      new class($error) implements CronInterface {

        public function __construct(private \Throwable $error) {
        }

        /**
         *
         */
        public function run() {
          throw $this->error;
        }

      },
      $this->factory,
      $this->resolver,
      new ErrorHandler()
    );
    try {
      $cron->run();
    }
    catch (\DomainException $exception) {
      // Expected.
    }

    $http = new HttpLifecycleSubscriber($this->factory, $this->resolver, new ErrorHandler(), new ActiveLifecycleRegistry());
    $request = Request::create('https://example.test/node/1');
    $kernel = $this->createStub(HttpKernelInterface::class);
    $http->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
    $http->onException(new ExceptionEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $error));
    $http->onTerminate(new TerminateEvent($kernel, $request, new Response('', 500)));

    $console = $this->consoleSubscriber();
    [$command, $input, $output] = $this->command('cache:rebuild');
    $console->onCommand(new ConsoleCommandEvent($command, $input, $output));
    $console->onError(new ConsoleErrorEvent($input, $output, $error, $command));
    $console->onTerminate(new ConsoleTerminateEvent($command, $input, $output, 1));

    $this->assertCount(4, $this->http->traces);
    foreach ($this->http->traces as $trace) {
      $this->assertSame(\DomainException::class, $trace['attributes']['exception']);
      $everything = (string) json_encode($trace);
      $this->assertStringNotContainsString('markerA1', $everything);
      $this->assertStringNotContainsString('markerB2', $everything);
    }
  }

  /**
   *
   */
  public function testNestedConsoleCommandLeavesTheOuterTraceRunning(): void {
    $console = $this->consoleSubscriber();
    [$outer, $outerInput, $output] = $this->command('outer:command');
    [$inner, $innerInput] = $this->command('inner:command');

    $console->onCommand(new ConsoleCommandEvent($outer, $outerInput, $output));
    $this->extension->call('outer_before');
    $console->onCommand(new ConsoleCommandEvent($inner, $innerInput, $output));
    $this->extension->call('inner_call');
    $console->onTerminate(new ConsoleTerminateEvent($inner, $innerInput, $output, 0));
    $this->assertSame([], $this->http->traces);
    $this->extension->call('outer_after');
    $console->onTerminate(new ConsoleTerminateEvent($outer, $outerInput, $output, 0));

    $this->assertCount(1, $this->http->traces);
    $this->assertSame(['outer_before', 'inner_call', 'outer_after'], $this->http->traces[0]['calls']);
    $this->assertSame('outer:command', $this->http->traces[0]['attributes']['action']);
    $this->assertSame([], $this->extension->calls);
  }

  /**
   *
   */
  private function queueJob(string $pluginId, \Closure $work): void {
    $inner = new class($work) implements QueueWorkerInterface {

      public function __construct(private \Closure $work) {
      }

      /**
       *
       */
      public function processItem($data): void {
        ($this->work)();
      }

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
        return [];
      }

    };

    (new ProfiledQueueWorker($inner, $pluginId, $this->factory, $this->resolver, new ErrorHandler()))->processItem([]);
  }

  /**
   *
   */
  private function consoleSubscriber(): ConsoleLifecycleSubscriber {
    return new ConsoleLifecycleSubscriber($this->factory, $this->resolver, new ErrorHandler(), new ActiveLifecycleRegistry());
  }

  /**
   * @return array{Command, ArrayInput, NullOutput}
   */
  private function command(string $name): array {
    return [new Command($name), new ArrayInput([]), new NullOutput()];
  }

}

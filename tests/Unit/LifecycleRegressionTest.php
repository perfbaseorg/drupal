<?php

namespace Perfbase\Drupal\Tests\Unit;

use Drupal\Core\CronInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\Core\Session\UserSession;
use Perfbase\Drupal\Config\ConfigResolver;
use Perfbase\Drupal\EventSubscriber\HttpLifecycleSubscriber;
use Perfbase\Drupal\Lifecycle\HttpRequestLifecycle;
use Perfbase\Drupal\Lifecycle\QueueItemLifecycle;
use Perfbase\Drupal\Queue\ProfiledQueueWorker;
use Perfbase\Drupal\Runtime\ActiveLifecycleRegistry;
use Perfbase\Drupal\Runtime\PerfbaseCronDecorator;
use Perfbase\Drupal\Support\ErrorHandler;
use Perfbase\Drupal\Tests\Bootstrap\ArrayConfigFactory;
use Perfbase\Drupal\Tests\Bootstrap\DummyQueueWorker;
use Perfbase\Drupal\Tests\Bootstrap\FakePerfbaseFactory;
use Perfbase\Drupal\Tests\Bootstrap\TestPerfbase;
use Perfbase\Drupal\Tests\Bootstrap\ThrowingQueueWorker;
use Perfbase\SDK\Config;
use Perfbase\SDK\Exception\PerfbaseException;
use Perfbase\SDK\FeatureFlags;
use Perfbase\SDK\SubmitResult;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Route;

/**
 * Regression tests for lifecycle, privacy and configuration fixes.
 */
class LifecycleRegressionTest extends TestCase {

  /**
   * @param array<string, mixed> $overrides
   */
  private function resolver(array $overrides = []): ConfigResolver {
    return new ConfigResolver(new ArrayConfigFactory(), array_replace([
      'enabled' => TRUE,
      'api_key' => 'token',
      'sample_rate' => 1.0,
      'log_errors' => FALSE,
      'profile_http' => TRUE,
      'profile_cron' => TRUE,
      'profile_queue' => TRUE,
    ], $overrides));
  }

  /**
   *
   */
  private function request(string $uri): Request {
    return Request::create('https://example.test' . $uri, 'GET', [], [], [], [
      'HTTP_HOST' => 'example.test',
      'HTTPS' => 'on',
    ]);
  }

  /**
   *
   */
  private function lifecycle(Request $request, TestPerfbase $perfbase, ?ConfigResolver $resolver = NULL, $currentUser = NULL): HttpRequestLifecycle {
    return new HttpRequestLifecycle(
      $request,
      new FakePerfbaseFactory($perfbase),
      $resolver ?? $this->resolver(),
      new ErrorHandler(),
      $currentUser
    );
  }

  /**
   *
   */
  public function testHttpUrlKeepsQueryStringAndRedactsCredentials(): void {
    $perfbase = new TestPerfbase();
    $lifecycle = $this->lifecycle($this->request('/ajax?method=example&token=secret'), $perfbase);

    $lifecycle->startProfiling();
    $lifecycle->stopProfiling();

    $this->assertSame('https://example.test/ajax?method=example&token=REDACTED', $perfbase->attributes['http_url']);
    $this->assertSame('GET /ajax', $perfbase->attributes['action']);
  }

  /**
   *
   */
  public function testOneTimeLoginHashIsNotRecorded(): void {
    $perfbase = new TestPerfbase();
    $request = $this->request('/user/reset/5/1700000000/Zx9_secret-Hash/login');
    $lifecycle = $this->lifecycle($request, $perfbase);

    $lifecycle->startProfiling();
    $lifecycle->stopProfiling();

    $this->assertSame('https://example.test/user/reset/5/1700000000/REDACTED/login', $perfbase->attributes['http_url']);
    $this->assertStringNotContainsString('secret', $perfbase->attributes['action']);
  }

  /**
   *
   */
  public function testAdminRouteMatchedAfterProfilingStartsIsNotSubmitted(): void {
    $perfbase = new TestPerfbase();
    $request = $this->request('/admin/content');
    $lifecycle = $this->lifecycle($request, $perfbase);

    // kernel.request at priority 1000 runs before the router.
    $lifecycle->startProfiling();
    $request->attributes->set('_route', 'system.admin_content');
    $request->attributes->set('_route_object', new Route('/admin/content', [], [], ['_admin_route' => TRUE]));
    $lifecycle->setResponse(new Response('', 200));
    $lifecycle->stopProfiling();

    $this->assertSame(0, $perfbase->submitCalls);
    $this->assertSame(1, $perfbase->resetCalls);
  }

  /**
   *
   */
  public function testRouteNameIncludeFiltersApplyOnceTheRouteIsKnown(): void {
    $resolver = $this->resolver(['include' => ['http' => ['entity.node.canonical']]]);

    $matching = new TestPerfbase();
    $request = $this->request('/node/7');
    $lifecycle = $this->lifecycle($request, $matching, $resolver);
    $lifecycle->startProfiling();
    $request->attributes->set('_route', 'entity.node.canonical');
    $request->attributes->set('_route_object', new Route('/node/{node}'));
    $lifecycle->stopProfiling();

    $this->assertSame(1, $matching->submitCalls);
    $this->assertSame('GET /node/{node}', $matching->attributes['action']);
    $this->assertSame('entity.node.canonical', $matching->attributes['drupal.route_name']);

    $other = new TestPerfbase();
    $request = $this->request('/user/7');
    $lifecycle = $this->lifecycle($request, $other, $resolver);
    $lifecycle->startProfiling();
    $request->attributes->set('_route', 'entity.user.canonical');
    $lifecycle->stopProfiling();

    $this->assertSame(0, $other->submitCalls);
    $this->assertSame(1, $other->resetCalls);
  }

  /**
   *
   */
  public function testUserIdComesFromTheCurrentUser(): void {
    $authenticated = new TestPerfbase();
    $subscriber = new HttpLifecycleSubscriber(
      new FakePerfbaseFactory($authenticated),
      $this->resolver(),
      new ErrorHandler(),
      new ActiveLifecycleRegistry(),
      new UserSession(['uid' => 42])
    );
    $kernel = $this->createStub(HttpKernelInterface::class);
    $request = $this->request('/node/1');
    $subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
    $subscriber->onTerminate(new TerminateEvent($kernel, $request, new Response()));

    $this->assertSame('42', $authenticated->attributes['user_id']);

    $anonymous = new TestPerfbase();
    $lifecycle = $this->lifecycle($this->request('/node/1'), $anonymous, NULL, new AnonymousUserSession());
    $lifecycle->startProfiling();
    $lifecycle->stopProfiling();

    $this->assertArrayNotHasKey('user_id', $anonymous->attributes);
  }

  /**
   *
   */
  public function testSubmitTraceExceptionIsContainedAndTraceStateDiscarded(): void {
    $perfbase = new TestPerfbase();
    $perfbase->submitException = new PerfbaseException('Extension returned empty trace data');
    $lifecycle = $this->lifecycle($this->request('/node/1'), $perfbase);

    $lifecycle->startProfiling();
    $lifecycle->stopProfiling();

    $this->assertSame(1, $perfbase->submitCalls);
    $this->assertSame(1, $perfbase->resetCalls);
    $this->assertFalse($lifecycle->wasStarted());

    // The next trace on the same client still starts.
    $next = new QueueItemLifecycle('worker', new FakePerfbaseFactory($perfbase), $this->resolver(), new ErrorHandler());
    $next->startProfiling();
    $this->assertTrue($next->wasStarted());
    $next->stopProfiling();
  }

  /**
   *
   */
  public function testFailedDeliveryDiscardsTraceState(): void {
    $perfbase = new TestPerfbase();
    $perfbase->submitResult = SubmitResult::retryableFailure(503, 'unavailable');
    $lifecycle = new QueueItemLifecycle('worker', new FakePerfbaseFactory($perfbase), $this->resolver(), new ErrorHandler());

    $lifecycle->startProfiling();
    $lifecycle->stopProfiling();

    $this->assertSame(1, $perfbase->submitCalls);
    $this->assertSame(1, $perfbase->resetCalls);
  }

  /**
   *
   */
  public function testNestedLifecyclesDoNotHijackTheOuterTrace(): void {
    $perfbase = new TestPerfbase();
    $factory = new FakePerfbaseFactory($perfbase);
    $resolver = $this->resolver();
    $worker = new ProfiledQueueWorker(new DummyQueueWorker(), 'nested_worker', $factory, $resolver, new ErrorHandler());

    $cron = new PerfbaseCronDecorator(
      new class($worker) implements CronInterface {

        public function __construct(private ProfiledQueueWorker $worker) {
        }

        /**
         *
         */
        public function run() {
          $this->worker->processItem(['id' => 1]);
          $this->worker->processItem(['id' => 2]);
          return TRUE;
        }

      },
      $factory,
      $resolver,
      new ErrorHandler()
    );

    $this->assertTrue($cron->run());
    $this->assertSame(['cron'], $perfbase->started);
    $this->assertSame(1, $perfbase->submitCalls);
    $this->assertSame('cron.run', $perfbase->attributes['action']);
    $this->assertSame('cron', $perfbase->attributes['source']);

    // Once the outer trace is finished, queue items trace on their own again.
    $worker->processItem(['id' => 3]);
    $this->assertSame(['cron', 'queue'], $perfbase->started);
    $this->assertSame(2, $perfbase->submitCalls);
  }

  /**
   *
   */
  public function testAutomatedCronDuringHttpTerminateIsPartOfTheRequestTrace(): void {
    $perfbase = new TestPerfbase();
    $factory = new FakePerfbaseFactory($perfbase);
    $resolver = $this->resolver();
    $lifecycle = new HttpRequestLifecycle($this->request('/node/1'), $factory, $resolver, new ErrorHandler());
    $cron = new PerfbaseCronDecorator(
      new class implements CronInterface {

        /**
         *
         */
        public function run() {
          return TRUE;
        }

      },
      $factory,
      $resolver,
      new ErrorHandler()
    );

    $lifecycle->startProfiling();
    $cron->run();
    $lifecycle->setResponse(new Response('', 200));
    $lifecycle->stopProfiling();

    $this->assertSame(['http'], $perfbase->started);
    $this->assertSame(1, $perfbase->submitCalls);
    $this->assertSame('http', $perfbase->attributes['source']);
  }

  /**
   *
   */
  public function testQueueWorkerRethrowsTheJobExceptionWhenProfilingFailsInDebugMode(): void {
    $perfbase = new TestPerfbase();
    $perfbase->submitException = new PerfbaseException('Extension returned empty trace data');
    $worker = new ProfiledQueueWorker(
      new ThrowingQueueWorker(),
      'throwing.worker',
      new FakePerfbaseFactory($perfbase),
      $this->resolver(['debug' => TRUE]),
      new ErrorHandler()
    );

    try {
      $worker->processItem([]);
      $this->fail('The job exception was swallowed.');
    }
    catch (\Throwable $exception) {
      $this->assertInstanceOf(\RuntimeException::class, $exception);
      $this->assertSame('queue failed', $exception->getMessage());
    }

    $this->assertSame(\RuntimeException::class, $perfbase->attributes['exception']);
  }

  /**
   *
   */
  public function testCronRethrowsTheCronExceptionWhenProfilingFailsInDebugMode(): void {
    $perfbase = new TestPerfbase();
    $perfbase->submitException = new PerfbaseException('Extension returned empty trace data');
    $cron = new PerfbaseCronDecorator(
      new class implements CronInterface {

        /**
         *
         */
        public function run() {
          throw new \LogicException('cron failed');
        }

      },
      new FakePerfbaseFactory($perfbase),
      $this->resolver(['debug' => TRUE]),
      new ErrorHandler()
    );

    $this->expectException(\LogicException::class);
    $this->expectExceptionMessage('cron failed');
    $cron->run();
  }

  /**
   *
   */
  public function testStringConfigValuesProduceValidSdkConfig(): void {
    $resolver = new ConfigResolver(new ArrayConfigFactory(), [
      'enabled' => '1',
      'api_key' => ' key ',
      'api_url' => '',
      'proxy' => '  ',
      'timeout' => '12',
      'flags' => (string) FeatureFlags::TrackPdo,
    ]);

    $sdkConfig = $resolver->getSdkConfig();
    $config = Config::fromArray($sdkConfig);

    $this->assertSame(12, $config->getTimeout());
    $this->assertSame(FeatureFlags::TrackPdo, $config->getFlags());
    $this->assertNull($config->getProxy());
    $this->assertSame('https://ingress.perfbase.cloud', $config->getApiUrl());
    $this->assertSame('key', $config->getApiKey());

    $fallback = new ConfigResolver(new ArrayConfigFactory(), [
      'api_key' => 'key',
      'timeout' => '',
      'flags' => 'all',
    ]);
    $config = Config::fromArray($fallback->getSdkConfig());

    $this->assertSame(10, $config->getTimeout());
    $this->assertSame(FeatureFlags::DefaultFlags, $config->getFlags());
  }

  /**
   *
   */
  public function testShippedDefaultFlagsMatchTheSdkDefaults(): void {
    $install = file_get_contents(__DIR__ . '/../../config/install/perfbase.settings.yml');
    $this->assertIsString($install);
    $this->assertMatchesRegularExpression('/^flags: ' . FeatureFlags::DefaultFlags . '$/m', $install);

    $this->assertSame(FeatureFlags::DefaultFlags, ConfigResolver::migrateLegacyFlags(ConfigResolver::LEGACY_DEFAULT_FLAGS));
    $this->assertSame(FeatureFlags::TrackPdo, ConfigResolver::migrateLegacyFlags(FeatureFlags::TrackPdo));
    $this->assertSame(0, ConfigResolver::migrateLegacyFlags(0));
  }

  /**
   * The process list is opt-in, the description of the server has its own flag.
   */
  public function testPreviousDefaultFlagsAreMovedToTheNewOnes(): void {
    $install = (string) file_get_contents(__DIR__ . '/../../config/install/perfbase.settings.yml');
    $this->assertMatchesRegularExpression('/^flags: 33028193$/m', $install);

    $this->assertSame(33028193, ConfigResolver::migrateLegacyFlags(16775265));
    $this->assertSame(33028193, ConfigResolver::migrateLegacyFlags(8145));
    // Any other choice is the site's own.
    $this->assertSame(16775265 ^ 1, ConfigResolver::migrateLegacyFlags(16775265 ^ 1));
  }

}

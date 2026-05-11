<?php

namespace Perfbase\Drupal\Tests\Unit;

use Perfbase\Drupal\Config\ConfigResolver;
use Perfbase\Drupal\Lifecycle\ConsoleCommandLifecycle;
use Perfbase\Drupal\Lifecycle\CronLifecycle;
use Perfbase\Drupal\Lifecycle\HttpRequestLifecycle;
use Perfbase\Drupal\Lifecycle\QueueItemLifecycle;
use Perfbase\Drupal\Support\ErrorHandler;
use Perfbase\Drupal\Tests\Bootstrap\ArrayConfigFactory;
use Perfbase\Drupal\Tests\Bootstrap\FakePerfbaseFactory;
use Perfbase\Drupal\Tests\Bootstrap\TestPerfbase;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 *
 */
class LifecycleTest extends TestCase {

  /**
   * @return array<string, mixed>
   */
  private function configOverrides(): array {
    return [
      'enabled' => TRUE,
      'api_key' => 'token',
      'sample_rate' => 1.0,
      'profile_http_status_codes' => array_merge(range(200, 299), range(500, 599)),
      'profile_console' => TRUE,
      'profile_http' => TRUE,
      'profile_cron' => TRUE,
      'profile_queue' => TRUE,
      'environment' => 'test',
      'app_version' => '1.2.3',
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
    ];
  }

  /**
   *
   */
  private function resolver(): ConfigResolver {
    return new ConfigResolver(new ArrayConfigFactory(), $this->configOverrides());
  }

  /**
   * @param array<string, mixed> $attributes
   */
  private function makeRequest(string $method, string $path, array $attributes = []): Request {
    $request = Request::create(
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

    foreach ($attributes as $key => $value) {
      $request->attributes->set($key, $value);
    }

    return $request;
  }

  /**
   *
   */
  public function testHttpLifecycleProfilesAndSetsAttributes(): void {
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    $_SERVER['HTTP_USER_AGENT'] = 'PHPUnit';

    $perfbase = new TestPerfbase();
    $request = $this->makeRequest('GET', '/admin/reports');
    $lifecycle = new HttpRequestLifecycle(
          $request,
          new FakePerfbaseFactory($perfbase),
          $this->resolver(),
          new ErrorHandler()
      );

    $lifecycle->startProfiling();
    $lifecycle->setResponse(new Response('', 204));
    $lifecycle->stopProfiling();

    $this->assertSame(['http'], $perfbase->started);
    $this->assertSame(['http'], $perfbase->stopped);
    $this->assertSame('GET /admin/reports', $perfbase->attributes['action']);
    $this->assertSame('204', $perfbase->attributes['http_status_code']);
    $this->assertSame('test', $perfbase->attributes['environment']);
    $this->assertSame(1, $perfbase->submitCalls);
    $this->assertSame(0, $perfbase->resetCalls);
  }

  /**
   *
   */
  public function testHttpLifecycleSkipsSubmittingForDisallowedStatusCodeByDefault(): void {
    $perfbase = new TestPerfbase();
    $request = $this->makeRequest('GET', '/missing');
    $lifecycle = new HttpRequestLifecycle(
          $request,
          new FakePerfbaseFactory($perfbase),
          $this->resolver(),
          new ErrorHandler()
      );

    $lifecycle->startProfiling();
    $lifecycle->setResponse(new Response('', 404));
    $lifecycle->stopProfiling();

    $this->assertSame(['http'], $perfbase->started);
    $this->assertSame(['http'], $perfbase->stopped);
    $this->assertSame('404', $perfbase->attributes['http_status_code']);
    $this->assertSame(0, $perfbase->submitCalls);
    $this->assertSame(1, $perfbase->resetCalls);
  }

  /**
   *
   */
  public function testHttpLifecycleSubmitsWhenCustomStatusCodeIsAllowed(): void {
    $perfbase = new TestPerfbase();
    $request = $this->makeRequest('GET', '/missing');
    $resolver = new ConfigResolver(new ArrayConfigFactory(), array_replace_recursive(
      $this->configOverrides(),
      ['profile_http_status_codes' => [200, 404]]
    ));
    $lifecycle = new HttpRequestLifecycle(
          $request,
          new FakePerfbaseFactory($perfbase),
          $resolver,
          new ErrorHandler()
      );

    $lifecycle->startProfiling();
    $lifecycle->setResponse(new Response('', 404));
    $lifecycle->stopProfiling();

    $this->assertSame(1, $perfbase->submitCalls);
    $this->assertSame(0, $perfbase->resetCalls);
  }

  /**
   *
   */
  public function testConsoleLifecycleProfiles(): void {
    $perfbase = new TestPerfbase();
    $lifecycle = new ConsoleCommandLifecycle(
          'cache:rebuild',
          new FakePerfbaseFactory($perfbase),
          $this->resolver(),
          new ErrorHandler()
      );

    $lifecycle->startProfiling();
    $lifecycle->setExitCode(0);
    $lifecycle->stopProfiling();

    $this->assertSame('cache:rebuild', $perfbase->attributes['action']);
    $this->assertSame('0', $perfbase->attributes['exit_code']);
  }

  /**
   *
   */
  public function testCronLifecycleProfiles(): void {
    $perfbase = new TestPerfbase();
    $lifecycle = new CronLifecycle(
          'cron.run',
          new FakePerfbaseFactory($perfbase),
          $this->resolver(),
          new ErrorHandler()
      );

    $lifecycle->startProfiling();
    $lifecycle->stopProfiling();

    $this->assertSame('cron.run', $perfbase->attributes['action']);
    $this->assertSame('cron', $perfbase->attributes['source']);
  }

  /**
   *
   */
  public function testQueueLifecycleProfiles(): void {
    $perfbase = new TestPerfbase();
    $lifecycle = new QueueItemLifecycle(
          'test_worker',
          new FakePerfbaseFactory($perfbase),
          $this->resolver(),
          new ErrorHandler()
      );

    $lifecycle->startProfiling();
    $lifecycle->stopProfiling();

    $this->assertSame('test_worker', $perfbase->attributes['action']);
    $this->assertSame('queue', $perfbase->attributes['source']);
  }

}

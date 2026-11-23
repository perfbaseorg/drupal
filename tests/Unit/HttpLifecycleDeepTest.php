<?php

namespace Perfbase\Drupal\Tests\Unit;

use Perfbase\Drupal\Config\ConfigResolver;
use Perfbase\Drupal\Lifecycle\HttpRequestLifecycle;
use Perfbase\Drupal\Support\ErrorHandler;
use Perfbase\Drupal\Tests\Bootstrap\ArrayConfigFactory;
use Perfbase\Drupal\Tests\Bootstrap\FakePerfbaseFactory;
use Perfbase\Drupal\Tests\Bootstrap\TestPerfbase;
use Drupal\Core\Session\UserSession;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Route;

/**
 *
 */
class HttpLifecycleDeepTest extends TestCase {

  /**
   * @param array<string, mixed> $overrides
   */
  private function resolver(array $overrides = []): ConfigResolver {
    return new ConfigResolver(new ArrayConfigFactory(), array_replace_recursive([
      'enabled' => TRUE,
      'api_key' => 'token',
      'sample_rate' => 1.0,
      'exclude_admin_routes' => TRUE,
      'profile_http' => TRUE,
      'include' => ['http' => ['*']],
      'exclude' => ['http' => []],
      'environment' => 'testing',
      'app_version' => '9.9.9',
    ], $overrides));
  }

  /**
   *
   */
  private function makeRequest(): Request {
    $request = Request::create(
          'https://example.test/node/42',
          'GET',
          [],
          [],
          [],
          [
            'HTTP_HOST' => 'example.test',
            'HTTPS' => 'on',
          ]
      );
    $request->attributes->set('_route', 'entity.node.canonical');

    return $request;
  }

  /**
   *
   */
  public function testExposedShouldProfileAndDefaultAttributes(): void {
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    $_SERVER['HTTP_USER_AGENT'] = 'PHPUnit';

    $perfbase = new TestPerfbase();
    $lifecycle = new class(
            $this->makeRequest(),
            new FakePerfbaseFactory($perfbase),
            $this->resolver(),
            new ErrorHandler(),
            new UserSession(['uid' => 42])
        ) extends HttpRequestLifecycle {

      /**
       *
       */
      public function shouldProfilePublic(): bool {
        return $this->shouldProfile();
      }

      /**
       * @return array<string, string>
       */
      public function defaultAttributesPublic(): array {
        $this->setDefaultAttributes();
        return $this->attributes;
      }

    };

    $this->assertTrue($lifecycle->shouldProfilePublic());
    $attributes = $lifecycle->defaultAttributesPublic();

    $this->assertSame('http', $attributes['source']);
    $this->assertSame('GET entity.node.canonical', $attributes['action']);
    $this->assertSame('testing', $attributes['environment']);
    $this->assertSame('9.9.9', $attributes['app_version']);
    $this->assertSame('GET', $attributes['http_method']);
    $this->assertSame('https://example.test/node/42', $attributes['http_url']);
    $this->assertSame('127.0.0.1', $attributes['user_ip']);
    $this->assertSame('PHPUnit', $attributes['user_agent']);
    $this->assertSame('entity.node.canonical', $attributes['drupal.route_name']);
    $this->assertSame('42', $attributes['user_id']);
  }

  /**
   *
   */
  public function testShouldProfileRejectsDisabledAndUnavailableCases(): void {
    $request = $this->makeRequest();

    $disabledLifecycle = new class(
            $request,
            new FakePerfbaseFactory(new TestPerfbase()),
            $this->resolver(['profile_http' => FALSE]),
            new ErrorHandler()
        ) extends HttpRequestLifecycle {

      /**
       *
       */
      public function shouldProfilePublic(): bool {
        return $this->shouldProfile();
      }

    };

    $this->assertFalse($disabledLifecycle->shouldProfilePublic());

    $perfbase = new TestPerfbase();
    $perfbase->extensionAvailable = FALSE;
    $unavailableLifecycle = new class(
            $request,
            new FakePerfbaseFactory($perfbase),
            $this->resolver(),
            new ErrorHandler()
        ) extends HttpRequestLifecycle {

      /**
       *
       */
      public function shouldProfilePublic(): bool {
        return $this->shouldProfile();
      }

    };

    $this->assertFalse($unavailableLifecycle->shouldProfilePublic());
  }

  /**
   *
   */
  public function testShouldProfileRejectsAdminRoutesByDefault(): void {
    $request = $this->makeRequest();
    $request->attributes->set('_route_object', new Route('/admin/content', [], [], ['_admin_route' => TRUE]));

    $lifecycle = new class(
            $request,
            new FakePerfbaseFactory(new TestPerfbase()),
            $this->resolver(),
            new ErrorHandler()
        ) extends HttpRequestLifecycle {

      /**
       *
       */
      public function shouldProfilePublic(): bool {
        return $this->shouldProfile();
      }

    };

    $this->assertFalse($lifecycle->shouldProfilePublic());
  }

  /**
   *
   */
  public function testShouldProfileAllowsAdminRoutesWhenExclusionDisabled(): void {
    $request = $this->makeRequest();
    $request->attributes->set('_route_object', new Route('/admin/content', [], [], ['_admin_route' => TRUE]));

    $lifecycle = new class(
            $request,
            new FakePerfbaseFactory(new TestPerfbase()),
            $this->resolver(['exclude_admin_routes' => FALSE]),
            new ErrorHandler()
        ) extends HttpRequestLifecycle {

      /**
       *
       */
      public function shouldProfilePublic(): bool {
        return $this->shouldProfile();
      }

    };

    $this->assertTrue($lifecycle->shouldProfilePublic());
  }

}

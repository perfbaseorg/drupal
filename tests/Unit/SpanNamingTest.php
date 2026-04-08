<?php

namespace Perfbase\Drupal\Tests\Unit;

use Perfbase\Drupal\Support\SpanNaming;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 *
 */
class SpanNamingTest extends TestCase {

  /**
   *
   */
  public function testHttpNamingPrefersRoutePath(): void {
    $routeObject = new class {

      /**
       *
       */
      public function getPath(): string {
        return '/node/{node}';
      }

    };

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
    $request->attributes->set('_route_object', $routeObject);

    $this->assertSame('GET /node/{node}', SpanNaming::actionForHttp($request));
    $this->assertSame('http.GET./node/{node}', SpanNaming::forHttp($request));
    $this->assertSame('https://example.test/node/42', SpanNaming::httpUrl($request));
  }

  /**
   *
   */
  public function testNormalizePathRedactsHighCardinalitySegments(): void {
    $this->assertSame('/user/{id}', SpanNaming::normalizePath('/user/123'));
    $this->assertSame('/trace/{uuid}', SpanNaming::normalizePath('/trace/123e4567-e89b-12d3-a456-426614174000'));
    $this->assertSame('/build/{id}', SpanNaming::normalizePath('/build/abcdefabcdefabcdef'));
  }

}

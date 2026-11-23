<?php

namespace Perfbase\Drupal\Support;

use Perfbase\SDK\Utils\UrlSanitizer;
use Symfony\Component\HttpFoundation\Request;

/**
 *
 */
class SpanNaming {

  /**
   *
   */
  public static function forHttp(Request $request): string {
    return 'http';
  }

  /**
   *
   */
  public static function actionForHttp(Request $request): string {
    return strtoupper($request->getMethod()) . ' ' . self::resolveHttpIdentifier($request);
  }

  /**
   * Full request URL, including the query string.
   *
   * The query string often identifies the operation, so it is kept;
   * credential-looking parameter values are redacted by the SDK. The hash of
   * a one-time login link lives in the path and is redacted here.
   */
  public static function httpUrl(Request $request): string {
    $path = $request->getPathInfo();
    $url = $request->getSchemeAndHttpHost()
      . $request->getBaseUrl()
      . self::redactSensitivePath($path === '' ? '/' : $path);

    $query = $request->getQueryString();
    if ($query !== NULL && $query !== '') {
      $url .= '?' . $query;
    }

    return UrlSanitizer::sanitize($url);
  }

  /**
   * Redacts credentials that Drupal carries in the path.
   *
   * One-time login (password reset) links look like
   * /user/reset/{uid}/{timestamp}/{hash}[/login]; the hash logs the user in.
   */
  public static function redactSensitivePath(string $path): string {
    return preg_replace(
      '#^(/user/reset/[^/]+/[^/]+/)[^/]+#',
      '${1}' . UrlSanitizer::REDACTED,
      $path
    ) ?? $path;
  }

  /**
   * @return array<int, string>
   */
  public static function httpFilterComponents(Request $request): array {
    $method = strtoupper($request->getMethod());
    $path = $request->getPathInfo();
    $normalizedPath = self::normalizePath($path);
    $identifier = self::resolveHttpIdentifier($request);
    $components = [
      $method . ' ' . $identifier,
      $identifier,
      $path,
      $normalizedPath,
    ];

    $routeName = $request->attributes->get('_route');
    if (is_string($routeName) && $routeName !== '') {
      $components[] = $routeName;
      $components[] = $method . ' ' . $routeName;
    }

    return array_values(array_unique($components));
  }

  /**
   *
   */
  public static function forConsole(string $commandName): string {
    return 'cli';
  }

  /**
   *
   */
  public static function forCron(string $taskName = 'cron.run'): string {
    return 'cron';
  }

  /**
   *
   */
  public static function forQueue(string $pluginId): string {
    return 'queue';
  }

  /**
   *
   */
  public static function resolveHttpIdentifier(Request $request): string {
    $routeObject = $request->attributes->get('_route_object');
    if (is_object($routeObject) && method_exists($routeObject, 'getPath')) {
      $path = $routeObject->getPath();
      if (is_string($path) && $path !== '') {
        return $path;
      }
    }

    $routeName = $request->attributes->get('_route');
    if (is_string($routeName) && $routeName !== '') {
      return $routeName;
    }

    return self::normalizePath($request->getPathInfo());
  }

  /**
   *
   */
  public static function normalizePath(string $path): string {
    $path = '/' . trim(self::redactSensitivePath('/' . ltrim($path, '/')), '/');
    if ($path === '//') {
      $path = '/';
    }

    $segments = explode('/', trim($path, '/'));
    if (empty($segments[0])) {
      return '/';
    }

    $normalized = [];
    foreach ($segments as $segment) {
      if ($segment === '') {
        continue;
      }

      if (preg_match('/^\d+$/', $segment)) {
        $normalized[] = '{id}';
        continue;
      }

      if (preg_match('/^[0-9a-f]{8}-[0-9a-f-]{27}$/i', $segment)) {
        $normalized[] = '{uuid}';
        continue;
      }

      if (preg_match('/^[0-9a-f]{16,}$/i', $segment)) {
        $normalized[] = '{id}';
        continue;
      }

      $normalized[] = $segment;
    }

    return '/' . implode('/', $normalized);
  }

}

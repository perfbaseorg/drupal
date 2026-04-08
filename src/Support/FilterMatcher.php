<?php

namespace Perfbase\Drupal\Support;

/**
 * Shared include/exclude filter matching for module lifecycles.
 */
class FilterMatcher {

  /**
   * @param array<int, string> $components
   * @param array<int, string> $filters
   */
  public static function matches(array $components, array $filters): bool {
    foreach ($filters as $filter) {
      if ($filter === '*' || $filter === '.*') {
        return TRUE;
      }

      if (preg_match('/^\/.*\/$/', $filter)) {
        foreach ($components as $component) {
          if (@preg_match($filter, $component) === 1) {
            return TRUE;
          }
        }

        continue;
      }

      foreach ($components as $component) {
        if (preg_match(self::globToRegex($filter), $component) === 1) {
          return TRUE;
        }
      }
    }

    return FALSE;
  }

  /**
   * @param array<int, string> $components
   * @param array<string, array<int, string>> $include
   * @param array<string, array<int, string>> $exclude
   */
  public static function passesFilters(array $components, array $include, array $exclude, string $key): bool {
    $includes = $include[$key] ?? [];

    if (empty($includes) || !self::matches($components, $includes)) {
      return FALSE;
    }

    $excludes = $exclude[$key] ?? [];

    return empty($excludes) || !self::matches($components, $excludes);
  }

  private static function globToRegex(string $pattern): string {
    return '/^' . str_replace(['\\*', '\\?'], ['.*', '.'], preg_quote($pattern, '/')) . '$/';
  }

}

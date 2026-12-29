<?php

/**
 * @file
 * Stands in for the extension's function: the test double writes JSON.
 *
 * In the namespace of the caller, because the SDK's stubs already declare a
 * global perfbase_decode() in the tests.
 */

namespace Perfbase\Drupal\Buffer;

/**
 * Lets a test be an extension that cannot decode.
 */
function function_exists(string $name): bool {
  return $name === 'perfbase_decode'
    ? empty($GLOBALS['perfbase_no_decoder'])
    : \function_exists($name);
}

/**
 * @return array<string, mixed>|false
 *   The trace.
 */
function perfbase_decode(string $trace) {
  $decoded = json_decode($trace, TRUE);

  return is_array($decoded) ? $decoded : FALSE;
}

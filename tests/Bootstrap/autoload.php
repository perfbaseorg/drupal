<?php

/**
 * @file
 */

$vendorAutoload = __DIR__ . '/../../vendor/autoload.php';
if (file_exists($vendorAutoload)) {
  require_once $vendorAutoload;
}

require_once __DIR__ . '/../Stubs/FrameworkStubs.php';

$sdkStubs = dirname(__DIR__, 2) . '/../lib-php-sdk/perfbase_extension_stubs.php';
if (file_exists($sdkStubs)) {
  require_once $sdkStubs;
}

spl_autoload_register(static function (string $class): void {
    $prefixes = [
      'Perfbase\\Drupal\\Tests\\' => dirname(__DIR__) . '/',
      'Perfbase\\Drupal\\' => dirname(__DIR__, 2) . '/src/',
      'Drupal\\perfbase\\Command\\' => dirname(__DIR__, 2) . '/src/Command/',
      'Drupal\\perfbase\\Drush\\' => dirname(__DIR__, 2) . '/src/Drush/',
      'Perfbase\\SDK\\' => dirname(__DIR__, 3) . '/lib-php-sdk/src/',
    ];

    foreach ($prefixes as $prefix => $baseDir) {
      if (strpos($class, $prefix) !== 0) {
          continue;
      }

        $relative = substr($class, strlen($prefix));
        $path = $baseDir . str_replace('\\', '/', $relative) . '.php';

      if (file_exists($path)) {
          require_once $path;
      }
    }
});

require_once __DIR__ . '/TestDoubles.php';

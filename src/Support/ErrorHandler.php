<?php

namespace Perfbase\Drupal\Support;

/**
 *
 */
class ErrorHandler {

  /**
   * @param array<string, mixed> $config
   */
  public function handle(\Throwable $exception, array $config, string $context = ''): void {
    if (!empty($config['debug'])) {
      throw $exception;
    }

    if (($config['log_errors'] ?? TRUE) === FALSE) {
      return;
    }

    error_log(sprintf(
          'Perfbase Drupal error in %s: %s',
          $context ?: 'unknown',
          $exception->getMessage()
      ));
  }

}

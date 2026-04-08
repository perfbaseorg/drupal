<?php

namespace Perfbase\Drupal\Tests\Unit;

use Perfbase\Drupal\Support\ErrorHandler;
use PHPUnit\Framework\TestCase;

/**
 *
 */
class ErrorHandlerTest extends TestCase {

  /**
   *
   */
  public function testDebugModeRethrows(): void {
    $handler = new ErrorHandler();

    $this->expectException(\RuntimeException::class);
    $handler->handle(new \RuntimeException('boom'), ['debug' => TRUE, 'log_errors' => FALSE], 'test');
  }

  /**
   *
   */
  public function testProductionModeSilencesWhenLoggingDisabled(): void {
    $handler = new ErrorHandler();

    $this->expectNotToPerformAssertions();
    $handler->handle(new \RuntimeException('boom'), ['debug' => FALSE, 'log_errors' => FALSE], 'test');
  }

}

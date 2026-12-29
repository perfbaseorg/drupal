<?php

declare(strict_types=1);

namespace Perfbase\Drupal\Tests\Buffer;

use PHPUnit\Framework\TestCase;

/**
 * What only a real Drush would otherwise show.
 */
final class WiringTest extends TestCase {

  public function testNoDrushCommandIsWhereDrushLooksUnderTheComposerPrefix(): void {
    $this->assertDirectoryDoesNotExist(dirname(__DIR__, 2) . '/src/Drush/Commands');
  }

}

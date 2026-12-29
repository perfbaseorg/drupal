<?php

declare(strict_types=1);

namespace Perfbase\Drupal\Tests\Unit;

use Perfbase\Drupal\Queue\PerfbaseQueueWorkerManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * What only a real Drupal container would otherwise show.
 */
final class QueueWorkerManagerWiringTest extends TestCase {

  public function testQueueWorkerManagerGetsAsManyArgumentsAsItTakes(): void {
    $services = Yaml::parseFile(dirname(__DIR__, 2) . '/perfbase.services.yml')['services'];
    $own = $services['plugin.manager.queue_worker']['arguments'];

    // default_plugin_manager hands over three, and a child's come after them.
    $this->assertSame(
      (new \ReflectionMethod(PerfbaseQueueWorkerManager::class, '__construct'))->getNumberOfParameters(),
      3 + count($own)
    );
    $this->assertNotContains('@container.namespaces', $own);
  }

}

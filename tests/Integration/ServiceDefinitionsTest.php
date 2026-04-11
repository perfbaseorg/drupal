<?php

namespace Perfbase\Drupal\Tests\Integration;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 *
 */
class ServiceDefinitionsTest extends TestCase {

  /**
   * @return array<string, mixed>
   */
  private function loadYaml(string $path): array {
    $data = Yaml::parseFile($path);

    return is_array($data) ? $data : [];
  }

  /**
   *
   */
  public function testPerfbaseServicesDeclareExpectedDecoratorsAndSubscribers(): void {
    $services = $this->loadYaml(__DIR__ . '/../../perfbase.services.yml');
    $definitions = $services['services'] ?? [];

    if (!is_array($definitions)) {
      $this->fail('perfbase.services.yml must define a services array.');
    }

    $httpSubscriber = is_array($definitions['perfbase.http_subscriber'] ?? NULL) ? $definitions['perfbase.http_subscriber'] : [];
    $consoleSubscriber = is_array($definitions['perfbase.console_subscriber'] ?? NULL) ? $definitions['perfbase.console_subscriber'] : [];
    $cronDecorator = is_array($definitions['perfbase.cron'] ?? NULL) ? $definitions['perfbase.cron'] : [];
    $queueWorkerManager = is_array($definitions['plugin.manager.queue_worker'] ?? NULL) ? $definitions['plugin.manager.queue_worker'] : [];

    $this->assertSame(
          'Perfbase\Drupal\EventSubscriber\HttpLifecycleSubscriber',
          $httpSubscriber['class'] ?? NULL
      );
    $this->assertSame(
          'Perfbase\Drupal\EventSubscriber\ConsoleLifecycleSubscriber',
          $consoleSubscriber['class'] ?? NULL
      );
    $this->assertSame('cron', $cronDecorator['decorates'] ?? NULL);
    $this->assertSame('Perfbase\Drupal\Queue\PerfbaseQueueWorkerManager', $queueWorkerManager['class'] ?? NULL);
    $this->assertSame('default_plugin_manager', $queueWorkerManager['parent'] ?? NULL);
  }

  /**
   *
   */
  public function testRoutingAndInfoFilesExposeModuleConfigurationEntryPoint(): void {
    $routing = $this->loadYaml(__DIR__ . '/../../perfbase.routing.yml');
    $info = $this->loadYaml(__DIR__ . '/../../perfbase.info.yml');
    $settingsRoute = $routing['perfbase.settings'] ?? [];

    if (!is_array($settingsRoute)) {
      $settingsRoute = [];
    }

    $routeDefaults = $settingsRoute['defaults'] ?? [];
    if (!is_array($routeDefaults)) {
      $routeDefaults = [];
    }

    $this->assertSame('/admin/config/development/perfbase', $settingsRoute['path'] ?? NULL);
    $this->assertSame('\Perfbase\Drupal\Form\PerfbaseSettingsForm', $routeDefaults['_form'] ?? NULL);
    $this->assertSame('Perfbase', $info['name'] ?? NULL);
    $this->assertSame('perfbase.settings', $info['configure'] ?? NULL);
  }

}

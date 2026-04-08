<?php

namespace Perfbase\Drupal\Tests\Integration;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\TypedConfigManagerInterface;
use Perfbase\Drupal\Config\ConfigResolver;
use Perfbase\Drupal\Form\PerfbaseSettingsForm;
use Perfbase\Drupal\Tests\Bootstrap\ArrayConfigFactory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 *
 */
class FormFactoryIntegrationTest extends TestCase {

  /**
   *
   */
  public function testSettingsFormCanBeCreatedFromContainer(): void {
    $container = new ContainerBuilder();
    $configFactory = new ArrayConfigFactory();
    $resolver = new ConfigResolver($configFactory, []);
    $typedConfig = $this->createMock(TypedConfigManagerInterface::class);

    $container->set('perfbase.config_resolver', $resolver);
    $container->set('config.factory', $configFactory);
    $container->set('config.typed', $typedConfig);

    $form = PerfbaseSettingsForm::create($container);

    $this->assertInstanceOf(PerfbaseSettingsForm::class, $form);
  }

  /**
   *
   */
  public function testSettingsFormCreateRejectsWrongContainerServices(): void {
    $container = new ContainerBuilder();
    $container->set('perfbase.config_resolver', new \stdClass());
    $container->set('config.factory', $this->createMock(ConfigFactoryInterface::class));
    $container->set('config.typed', $this->createMock(TypedConfigManagerInterface::class));

    $this->expectException(\RuntimeException::class);
    PerfbaseSettingsForm::create($container);
  }

}

<?php

namespace Perfbase\Drupal\Tests\Unit;

use Drupal\Core\Config\TypedConfigManagerInterface;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Perfbase\Drupal\Config\ConfigResolver;
use Perfbase\Drupal\Form\PerfbaseSettingsForm;
use Perfbase\Drupal\Tests\Bootstrap\ArrayConfigFactory;
use Perfbase\Drupal\Tests\Bootstrap\TestFormState;
use PHPUnit\Framework\TestCase;

/**
 *
 */
class PerfbaseSettingsFormTest extends TestCase {

  /**
   *
   */
  protected function setUp(): void {
    parent::setUp();

    $container = new ContainerBuilder();
    $container->set('string_translation', new class implements TranslationInterface {

        /**
         *
         */
      public function translate($string, array $args = [], array $options = []) {
              return new TranslatableMarkup($string, $args, $options);
      }

        /**
         *
         */
      public function translateString(TranslatableMarkup $translated_string) {
                return (string) $translated_string;
      }

              /**
               *
               */
      public function formatPlural($count, $singular, $plural, array $args = [], array $options = []) {
                $text = $count === 1 ? $singular : str_replace('@count', (string) $count, $plural);

                return new TranslatableMarkup($text, $args, $options);
      }

    });
    $container->set('messenger', new class implements MessengerInterface {

        /**
         *
         */
      public function addMessage($message, $type = self::TYPE_STATUS, $repeat = FALSE) {
              return $this;
      }

        /**
         *
         */
      public function addStatus($message, $repeat = FALSE) {
                return $this;
      }

              /**
               *
               */
      public function addError($message, $repeat = FALSE) {
                return $this;
      }

              /**
               *
               */
      public function addWarning($message, $repeat = FALSE) {
                return $this;
      }

              /**
               *
               */
      public function all() {
                return [];
      }

              /**
               *
               */
      public function messagesByType($type) {
                return [];
      }

              /**
               *
               */
      public function deleteAll() {
                return [];
      }

              /**
               *
               */
      public function deleteByType($type) {
                return [];
      }

    });

    \Drupal::setContainer($container);
  }

  /**
   *
   */
  public function testBuildFormUsesResolvedConfig(): void {
    $configFactory = new ArrayConfigFactory([
      'perfbase.settings' => [
        'enabled' => TRUE,
        'api_key' => 'stored-token',
        'profile_console' => TRUE,
        'include' => [
          'http' => ['admin/*'],
          'console' => ['cache:*'],
          'cron' => ['cron.run'],
          'queue' => ['queue.*'],
        ],
      ],
    ]);

    $form = new PerfbaseSettingsForm(
          new ConfigResolver($configFactory, []),
          $configFactory,
          $this->createMock(TypedConfigManagerInterface::class)
      );

    $built = $form->buildForm([], new TestFormState([]));

    $this->assertTrue($built['enabled']['#default_value']);
    $this->assertSame('stored-token', $built['api_key']['#default_value']);
    $this->assertTrue($built['profile_console']['#default_value']);
    $this->assertSame("admin/*", $built['include_http']['#default_value']);
    $this->assertSame("cache:*", $built['include_console']['#default_value']);
  }

  /**
   *
   */
  public function testSubmitFormPersistsScalarAndFilterValues(): void {
    $configFactory = new ArrayConfigFactory();
    $form = new PerfbaseSettingsForm(
          new ConfigResolver($configFactory, []),
          $configFactory,
          $this->createMock(TypedConfigManagerInterface::class)
      );

    $formState = new TestFormState([
      'enabled' => TRUE,
      'debug' => FALSE,
      'log_errors' => TRUE,
      'api_key' => 'new-token',
      'api_url' => 'https://receiver.example.test',
      'timeout' => 15,
      'proxy' => 'http://proxy.example.test:8080',
      'flags' => 99,
      'sample_rate' => 0.4,
      'environment' => 'staging',
      'app_version' => '2026.04.07',
      'profile_http' => TRUE,
      'profile_console' => TRUE,
      'profile_cron' => FALSE,
      'profile_queue' => TRUE,
      'include_http' => "admin/*\nuser/*",
      'include_console' => "cache:*\nqueue:*",
      'include_cron' => "cron.run",
      'include_queue' => "worker.alpha\nworker.beta",
      'exclude_http' => "healthz",
      'exclude_console' => "list",
      'exclude_cron' => "",
      'exclude_queue' => "worker.skip",
    ]);

    $builtForm = [];
    $form->submitForm($builtForm, $formState);

    $saved = $configFactory->getEditable('perfbase.settings');

    $this->assertTrue($saved->get('enabled'));
    $this->assertSame('new-token', $saved->get('api_key'));
    $this->assertSame('https://receiver.example.test', $saved->get('api_url'));
    $this->assertSame(15, $saved->get('timeout'));
    $this->assertSame(0.4, $saved->get('sample_rate'));
    $this->assertSame(['admin/*', 'user/*'], $saved->get('include')['http']);
    $this->assertSame(['worker.alpha', 'worker.beta'], $saved->get('include')['queue']);
    $this->assertSame(['healthz'], $saved->get('exclude')['http']);
    $this->assertSame([], $saved->get('exclude')['cron']);
  }

}

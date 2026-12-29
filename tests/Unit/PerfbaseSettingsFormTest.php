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
use Perfbase\SDK\FeatureFlags;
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

      /**
       * Drupal 12 added this to the interface. Drupal 10 and 11 do not
       * declare it, and an extra method on the double is harmless there.
       */
      public function selectPluralForm(int|float $count, string $string, ?string $langcode = NULL): string {
        // A translated string carries its plural forms separated by
        // PoItem::DELIMITER.
        $forms = explode("\0", $string);

        if ($count == 1 || count($forms) === 1) {
          return $forms[0];
        }

        return $forms[1] ?? $forms[0];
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
        'exclude_admin_routes' => FALSE,
        'profile_http_status_codes' => [200, 404],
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
          $this->createStub(TypedConfigManagerInterface::class)
      );

    $built = $form->buildForm([], new TestFormState([]));

    $this->assertTrue($built['enabled']['#default_value']);
    $this->assertSame('stored-token', $built['api_key']['#default_value']);
    $this->assertTrue($built['profile_console']['#default_value']);
    $this->assertFalse($built['exclude_admin_routes']['#default_value']);
    $this->assertSame('200, 404', $built['profile_http_status_codes']['#default_value']);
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
          $this->createStub(TypedConfigManagerInterface::class)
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
      'exclude_admin_routes' => FALSE,
      'profile_http_status_codes' => "200-204, 404\n422",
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
    $this->assertSame(99, $saved->get('flags'));
    $this->assertSame(0.4, $saved->get('sample_rate'));
    $this->assertFalse($saved->get('exclude_admin_routes'));
    $this->assertSame([200, 201, 202, 203, 204, 404, 422], $saved->get('profile_http_status_codes'));
    $this->assertSame(['admin/*', 'user/*'], $saved->get('include')['http']);
    $this->assertSame(['worker.alpha', 'worker.beta'], $saved->get('include')['queue']);
    $this->assertSame(['healthz'], $saved->get('exclude')['http']);
    $this->assertSame([], $saved->get('exclude')['cron']);
  }

  /**
   *
   */
  public function testValidateFormRejectsTimeoutBelowOne(): void {
    $configFactory = new ArrayConfigFactory();
    $form = new PerfbaseSettingsForm(
      new ConfigResolver($configFactory, []),
      $configFactory,
      $this->createStub(TypedConfigManagerInterface::class)
    );

    $formState = new TestFormState([
      'timeout' => 0,
      'flags' => 0,
      'sample_rate' => 0.1,
    ]);
    $builtForm = [];

    $form->validateForm($builtForm, $formState);

    $this->assertArrayHasKey('timeout', $formState->getErrors());
  }

  /**
   *
   */
  public function testValidateFormRejectsSampleRateOutsideRange(): void {
    $configFactory = new ArrayConfigFactory();
    $form = new PerfbaseSettingsForm(
      new ConfigResolver($configFactory, []),
      $configFactory,
      $this->createStub(TypedConfigManagerInterface::class)
    );

    $formState = new TestFormState([
      'timeout' => 10,
      'flags' => 0,
      'sample_rate' => 1.5,
    ]);
    $builtForm = [];

    $form->validateForm($builtForm, $formState);

    $this->assertArrayHasKey('sample_rate', $formState->getErrors());
  }

  /**
   *
   */
  public function testFlagsFieldOffersOnlyFlagsTheExtensionHonours(): void {
    $configFactory = new ArrayConfigFactory();
    $form = new PerfbaseSettingsForm(
      new ConfigResolver($configFactory, ['flags' => FeatureFlags::TrackPdo | FeatureFlags::TrackHttp | FeatureFlags::TrackSessions]),
      $configFactory,
      $this->createStub(TypedConfigManagerInterface::class)
    );

    $built = $form->buildForm([], new TestFormState([]));
    $options = array_keys($built['flags']['#options']);

    $this->assertSame('checkboxes', $built['flags']['#type']);
    $this->assertCount(19, $options);
    $this->assertSame(0, array_reduce($options, static fn (int $carry, int $flag): int => $carry | $flag, 0) & FeatureFlags::DeprecatedFlagsMask);
    $this->assertContains(FeatureFlags::TrackStreams, $options);
    $this->assertContains(FeatureFlags::TrackHost, $options);
    $this->assertSame([FeatureFlags::TrackPdo, FeatureFlags::TrackHttp], array_values(array_intersect($options, $built['flags']['#default_value'])));
    $this->assertNotContains(FeatureFlags::TrackSessions, $built['flags']['#default_value']);
  }

  /**
   *
   */
  public function testSubmitFormCombinesCheckedFlags(): void {
    $configFactory = new ArrayConfigFactory();
    $form = new PerfbaseSettingsForm(
      new ConfigResolver($configFactory, []),
      $configFactory,
      $this->createStub(TypedConfigManagerInterface::class)
    );

    $formState = new TestFormState([
      'flags' => [
        FeatureFlags::TrackPdo => FeatureFlags::TrackPdo,
        FeatureFlags::TrackCaches => FeatureFlags::TrackCaches,
        FeatureFlags::TrackCpuTime => 0,
        1 << 30 => 1 << 30,
      ],
    ]);
    $builtForm = [];
    $form->submitForm($builtForm, $formState);

    $this->assertSame(FeatureFlags::TrackPdo | FeatureFlags::TrackCaches, $configFactory->getEditable('perfbase.settings')->get('flags'));
  }

  /**
   *
   */
  public function testValidateFormRejectsInvalidHttpStatusCodes(): void {
    $configFactory = new ArrayConfigFactory();
    $form = new PerfbaseSettingsForm(
      new ConfigResolver($configFactory, []),
      $configFactory,
      $this->createStub(TypedConfigManagerInterface::class)
    );

    $formState = new TestFormState([
      'timeout' => 10,
      'flags' => 0,
      'sample_rate' => 0.1,
      'profile_http_status_codes' => '99, nope, 600, 500-400',
    ]);
    $builtForm = [];

    $form->validateForm($builtForm, $formState);

    $this->assertArrayHasKey('profile_http_status_codes', $formState->getErrors());
  }

  /**
   *
   */
  public function testValidateFormRejectsInvalidRegexFiltersAcrossContexts(): void {
    $configFactory = new ArrayConfigFactory();
    $form = new PerfbaseSettingsForm(
      new ConfigResolver($configFactory, []),
      $configFactory,
      $this->createStub(TypedConfigManagerInterface::class)
    );

    $fields = [
      'include_http',
      'include_console',
      'include_cron',
      'include_queue',
      'exclude_http',
      'exclude_console',
      'exclude_cron',
      'exclude_queue',
    ];

    foreach ($fields as $field) {
      $formState = new TestFormState([
        'timeout' => 10,
        'flags' => 0,
        'sample_rate' => 0.1,
        $field => '/[unterminated/',
      ]);
      $builtForm = [];

      $formState->clearErrors();
      $form->validateForm($builtForm, $formState);

      $this->assertArrayHasKey($field, $formState->getErrors(), $field);
    }
  }

  /**
   *
   */
  public function testSavingTheUntouchedFormKeepsSettingsPhpSecretsOutOfConfig(): void {
    $overrides = ['api_key' => 'settings-token'];
    $configFactory = new ArrayConfigFactory([
      'perfbase.settings' => [
        'api_key' => 'stored-token',
      ],
    ]);
    $form = new PerfbaseSettingsForm(
      new ConfigResolver($configFactory, $overrides),
      $configFactory,
      $this->createStub(TypedConfigManagerInterface::class)
    );

    $built = $form->buildForm([], new TestFormState([]));

    // A browser submits the values the form displays.
    $submitted = [];
    foreach ($built as $name => $element) {
      if (is_string($name) && is_array($element) && array_key_exists('#default_value', $element)) {
        $submitted[$name] = $element['#default_value'];
      }
    }
    $form->submitForm($built, new TestFormState($submitted));

    $saved = $configFactory->getEditable('perfbase.settings')->get('api_key');

    $this->assertSame('stored-token', $saved);
  }

  /**
   *
   */
  public function testBuildFormLocksAndHidesValuesOverriddenInSettingsPhp(): void {
    $overrides = [
      'api_key' => 'settings-token',
      'proxy' => 'http://user:pass@proxy.example.test:8080',
      'timeout' => 30,
      'include' => ['console' => ['cache:*']],
    ];
    $configFactory = new ArrayConfigFactory();
    $form = new PerfbaseSettingsForm(
      new ConfigResolver($configFactory, $overrides),
      $configFactory,
      $this->createStub(TypedConfigManagerInterface::class)
    );

    $built = $form->buildForm([], new TestFormState([]));

    foreach (['api_key', 'proxy', 'timeout', 'include_console'] as $name) {
      $this->assertTrue($built[$name]['#disabled'], $name);
    }

    // A secret that lives in settings.php is not sent to the browser.
    $this->assertSame('', $built['api_key']['#default_value']);
    $this->assertSame('', $built['proxy']['#default_value']);

    foreach (['api_url', 'sample_rate', 'include_http', 'exclude_console'] as $name) {
      $this->assertArrayNotHasKey('#disabled', $built[$name], $name);
    }
  }

  /**
   *
   */
  public function testSubmitFormLeavesOverriddenValuesAsStored(): void {
    $overrides = [
      'api_key' => 'settings-token',
      'sample_rate' => 0.25,
      'include' => ['http' => ['GET /settings-only']],
    ];
    $configFactory = new ArrayConfigFactory([
      'perfbase.settings' => [
        'api_key' => 'stored-token',
        'sample_rate' => 0.75,
        'include' => [
          'http' => ['stored/*'],
          'console' => ['stored-console/*'],
        ],
      ],
    ]);
    $form = new PerfbaseSettingsForm(
      new ConfigResolver($configFactory, $overrides),
      $configFactory,
      $this->createStub(TypedConfigManagerInterface::class)
    );

    $formState = new TestFormState([
      'api_key' => 'crafted-token',
      'timeout' => 15,
      'sample_rate' => 0.9,
      'include_http' => 'crafted/*',
      'include_console' => 'console/*',
    ]);
    $builtForm = [];

    $form->submitForm($builtForm, $formState);

    $saved = $configFactory->getEditable('perfbase.settings');

    $this->assertSame('stored-token', $saved->get('api_key'));
    $this->assertSame(0.75, $saved->get('sample_rate'));
    $this->assertSame(['stored/*'], $saved->get('include')['http']);
    $this->assertSame(['console/*'], $saved->get('include')['console']);
    $this->assertSame(15, $saved->get('timeout'));
  }

  /**
   *
   */
  public function testValidateFormIgnoresValuesOverriddenInSettingsPhp(): void {
    $overrides = [
      'timeout' => 30,
      'profile_http_status_codes' => [200],
      'include' => ['http' => ['/[unterminated/']],
    ];
    $configFactory = new ArrayConfigFactory();
    $form = new PerfbaseSettingsForm(
      new ConfigResolver($configFactory, $overrides),
      $configFactory,
      $this->createStub(TypedConfigManagerInterface::class)
    );

    // A disabled element is not submitted, so no value arrives for it.
    $formState = new TestFormState([
      'timeout' => NULL,
      'sample_rate' => 0.1,
      'profile_http_status_codes' => NULL,
      'include_http' => NULL,
    ]);
    $builtForm = [];

    $form->validateForm($builtForm, $formState);

    $this->assertSame([], $formState->getErrors());
  }

  /**
   *
   */
  public function testValidateFormRejectsEndpointsTheSdkWouldReject(): void {
    $configFactory = new ArrayConfigFactory();
    $form = new PerfbaseSettingsForm(
      new ConfigResolver($configFactory, []),
      $configFactory,
      $this->createStub(TypedConfigManagerInterface::class)
    );

    $rejected = [
      'api_url' => ['http://receiver.example.test', 'receiver.example.test', 'ftp://receiver.example.test'],
      'proxy' => ['proxy.example.test:8080', 'socks4://proxy.example.test:1080', 'not a url'],
    ];

    foreach ($rejected as $field => $values) {
      foreach ($values as $value) {
        $formState = new TestFormState([
          'timeout' => 10,
          'sample_rate' => 0.1,
          'api_url' => $field === 'api_url' ? $value : 'https://receiver.example.test',
          'proxy' => $field === 'proxy' ? $value : '',
        ]);
        $builtForm = [];

        $form->validateForm($builtForm, $formState);

        $this->assertArrayHasKey($field, $formState->getErrors(), $field . ': ' . $value);
      }
    }
  }

  /**
   *
   */
  public function testValidateFormAcceptsEndpointsTheSdkAccepts(): void {
    $configFactory = new ArrayConfigFactory();
    $form = new PerfbaseSettingsForm(
      new ConfigResolver($configFactory, []),
      $configFactory,
      $this->createStub(TypedConfigManagerInterface::class)
    );

    $accepted = [
      ['', ''],
      ['https://receiver.example.test', ''],
      ['', 'http://proxy.example.test:8080'],
      ['', 'socks5h://user:pass@proxy.example.test:1080'],
    ];

    foreach ($accepted as [$apiUrl, $proxy]) {
      $formState = new TestFormState([
        'timeout' => 10,
        'sample_rate' => 0.1,
        'api_url' => $apiUrl,
        'proxy' => $proxy,
      ]);
      $builtForm = [];

      $form->validateForm($builtForm, $formState);

      $this->assertSame([], $formState->getErrors(), $apiUrl . ' ' . $proxy);
    }
  }

}

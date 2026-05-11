<?php

namespace Perfbase\Drupal\Tests\Unit;

use Drupal\Core\Site\Settings;
use Perfbase\Drupal\Config\ConfigResolver;
use Perfbase\Drupal\Tests\Bootstrap\ArrayConfigFactory;
use PHPUnit\Framework\TestCase;

/**
 *
 */
class ConfigResolverTest extends TestCase {

  /**
   *
   */
  public function testSettingsOverridesBeatStoredConfig(): void {
    $resolver = new ConfigResolver(
          new ArrayConfigFactory([
            'perfbase.settings' => [
              'enabled' => FALSE,
              'api_key' => 'stored-key',
              'sample_rate' => 0.1,
              'include' => ['http' => ['stored/*']],
            ],
          ]),
          [
            'enabled' => TRUE,
            'api_key' => 'override-key',
            'sample_rate' => 0.5,
            'profile_http_status_codes' => [200, 404],
            'include' => ['http' => ['override/*']],
          ]
      );

    $config = $resolver->getConfig();

    $this->assertTrue($config['enabled']);
    $this->assertSame('override-key', $config['api_key']);
    $this->assertSame(0.5, $config['sample_rate']);
    $this->assertSame([200, 404], $config['profile_http_status_codes']);
    $this->assertSame(['override/*'], $config['include']['http']);
  }

  /**
   *
   */
  public function testDefaultProfileHttpStatusCodesExclude404(): void {
    $resolver = new ConfigResolver(new ArrayConfigFactory());

    $config = $resolver->getConfig();

    $this->assertTrue($config['exclude_admin_routes']);
    $this->assertContains(200, $config['profile_http_status_codes']);
    $this->assertContains(299, $config['profile_http_status_codes']);
    $this->assertContains(500, $config['profile_http_status_codes']);
    $this->assertContains(599, $config['profile_http_status_codes']);
    $this->assertNotContains(404, $config['profile_http_status_codes']);
  }

  /**
   *
   */
  public function testExcludeAdminRoutesCanBeDisabled(): void {
    $resolver = new ConfigResolver(
          new ArrayConfigFactory([
            'perfbase.settings' => [
              'exclude_admin_routes' => TRUE,
            ],
          ]),
          [
            'exclude_admin_routes' => FALSE,
          ]
      );

    $config = $resolver->getConfig();

    $this->assertFalse($config['exclude_admin_routes']);
  }

  /**
   *
   */
  public function testProfileHttpStatusCodesCanBeOverriddenToEmptyArray(): void {
    $resolver = new ConfigResolver(
          new ArrayConfigFactory([
            'perfbase.settings' => [
              'profile_http_status_codes' => [200, 201, 202],
            ],
          ]),
          [
            'profile_http_status_codes' => [],
          ]
      );

    $config = $resolver->getConfig();

    $this->assertSame([], $config['profile_http_status_codes']);
  }

  /**
   *
   */
  public function testSdkConfigContainsSdkFieldsOnly(): void {
    $resolver = new ConfigResolver(
          new ArrayConfigFactory([
            'perfbase.settings' => [
              'api_key' => 'token',
              'api_url' => 'https://receiver.example.test',
              'proxy' => '',
              'timeout' => 12,
              'flags' => 123,
            ],
          ])
      );

    $sdkConfig = $resolver->getSdkConfig();

    $this->assertSame([
      'api_key' => 'token',
      'api_url' => 'https://receiver.example.test',
      'proxy' => NULL,
      'timeout' => 12,
      'flags' => 123,
    ], $sdkConfig);
  }

  /**
   *
   */
  public function testReadsSettingsPhpOverridesWhenInjectedOverridesAreAbsent(): void {
    $root = sys_get_temp_dir() . '/perfbase-drupal-' . uniqid('', TRUE);
    $sitePath = 'sites/default';
    mkdir($root . '/' . $sitePath, 0777, TRUE);
    file_put_contents($root . '/' . $sitePath . '/settings.php', <<<'PHP'
<?php
$settings['perfbase'] = [
    'enabled' => true,
    'api_key' => 'from-settings',
    'sample_rate' => 0.75,
];
PHP
      );

    $classLoader = NULL;
    Settings::initialize($root, $sitePath, $classLoader);

    $resolver = new ConfigResolver(new ArrayConfigFactory());
    $config = $resolver->getConfig();

    $this->assertTrue($resolver->isEnabled($config));
    $this->assertSame('from-settings', $config['api_key']);
    $this->assertSame(0.75, $config['sample_rate']);
  }

}

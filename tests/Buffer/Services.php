<?php

namespace Perfbase\Drupal\Tests\Buffer;

use Drupal\Component\Datetime\Time;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Cache\MemoryBackend;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Database;
use Drupal\Core\KeyValueStore\KeyValueMemoryFactory;
use Drupal\Core\Lock\NullLockBackend;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\State\State;
use Drupal\Core\State\StateInterface;
use GuzzleHttp\ClientInterface;
use Perfbase\Drupal\Buffer\Buffering;
use Perfbase\Drupal\Buffer\DatabaseBuffer;
use Perfbase\Drupal\Buffer\Sender;
use Perfbase\Drupal\Config\ConfigResolver;
use Perfbase\Drupal\Tests\Bootstrap\ArrayConfigFactory;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;

/**
 * The module's services on real Drupal core classes, without a booted site.
 */
final class Services {

  /**
   * Connection settings, or NULL when no server is given for the backend.
   *
   * @return array<string, mixed>|null
   */
  public static function connectionInfo(string $backend, string $directory): ?array {
    if ($backend === 'sqlite') {
      $info = ['database' => $directory . '/database.sqlite'];
    }
    else {
      $host = getenv('PERFBASE_TEST_' . strtoupper($backend) . '_HOST');
      if (!$host) {
        return NULL;
      }
      $info = [
        'host' => $host,
        'database' => 'perfbase',
        'username' => 'perfbase',
        'password' => 'perfbase',
      ];
    }

    return $info + [
      'driver' => $backend,
      'namespace' => "Drupal\\$backend\\Driver\\Database\\$backend",
      'prefix' => '',
    ];
  }

  /**
   * A new connection through Drupal's database layer.
   *
   * @param array<string, mixed> $info
   */
  public static function connect(array $info): Connection {
    self::loadDrivers();
    $key = 'perfbase_' . bin2hex(random_bytes(4));
    Database::addConnectionInfo($key, 'default', $info);

    return Database::getConnection('default', $key);
  }

  /**
   * The table as hook_schema() defines it.
   */
  public static function createTable(Connection $database): void {
    require_once __DIR__ . '/../../perfbase.install';
    $schema = $database->schema();
    $schema->dropTable(DatabaseBuffer::TABLE);
    $schema->createTable(DatabaseBuffer::TABLE, perfbase_schema()[DatabaseBuffer::TABLE]);
  }

  public static function cache(): CacheBackendInterface {
    return new MemoryBackend(new Time());
  }

  public static function state(): StateInterface {
    return new State(new KeyValueMemoryFactory(), self::cache(), new NullLockBackend());
  }

  public static function logger(): LoggerChannelFactoryInterface {
    return new class() extends AbstractLogger implements LoggerChannelFactoryInterface {
      /**
       * @var array<int, string> */
      public array $lines = [];

      public function get($channel) {
        return $this;
      }

      public function addLogger(LoggerInterface $logger, $priority = 0) {
      }

      public function log($level, string|\Stringable $message, array $context = []): void {
        $this->lines[] = strtr((string) $message, $context);
      }

    };
  }

  /**
   * @param array<string, mixed> $saved
   *   Saved configuration, as config/install has it.
   */
  public static function resolver(array $saved): ConfigResolver {
    return new ConfigResolver(new ArrayConfigFactory(['perfbase.settings' => $saved]), []);
  }

  public static function sender(Buffering $buffering, ConfigResolver $resolver, ClientInterface $client, ?StateInterface $state = NULL): Sender {
    return new Sender($buffering, $resolver, $client, $state ?? self::state());
  }

  /**
   * The database drivers of Drupal core are modules, so Composer has no path.
   */
  private static function loadDrivers(): void {
    static $loaded = FALSE;
    if ($loaded) {
      return;
    }
    $loaded = TRUE;

    $core = dirname((string) (new \ReflectionClass(Connection::class))->getFileName(), 5);
    spl_autoload_register(static function (string $class) use ($core): void {
      if (preg_match('/^Drupal\\\\(mysql|pgsql|sqlite)\\\\(.+)$/', $class, $match) === 1) {
        $file = $core . '/modules/' . $match[1] . '/src/' . str_replace('\\', '/', $match[2]) . '.php';
        if (is_file($file)) {
          require_once $file;
        }
      }
    });
  }

}

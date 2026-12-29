<?php

namespace Perfbase\Drupal\Tests\Buffer;

use Composer\InstalledVersions;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Queue\QueueWorkerInterface;
use Drupal\Core\Site\Settings;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Perfbase\Drupal\Buffer\Buffering;
use Perfbase\Drupal\Buffer\Sender;
use Perfbase\Drupal\Buffer\TraceBuffer;
use Perfbase\Drupal\Config\ConfigResolver;
use Perfbase\Drupal\Queue\ProfiledQueueWorker;
use Perfbase\Drupal\Runtime\PerfbaseFactory;
use Perfbase\Drupal\Support\ErrorHandler;
use Perfbase\Drupal\Tests\Bootstrap\CollectingExtension;
use Perfbase\Drupal\Tests\Bootstrap\ScriptedHttpClient;
use Perfbase\SDK\Config;
use Perfbase\SDK\Extension\ExtensionInterface;
use Perfbase\SDK\Http\ApiClient;
use Perfbase\SDK\Perfbase;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

/**
 * A site in a temporary folder: web/ is the web root, private/ is outside it.
 */
abstract class BufferTestCase extends TestCase {

  protected string $directory;

  protected ?Connection $database = NULL;

  protected CollectingExtension $extension;

  protected ScriptedHttpClient $sdkHttp;

  protected ConfigResolver $resolver;

  protected Buffering $buffering;

  protected Sender $sender;

  /**
   * @var object&object{lines: array<int, string>} */
  protected object $logger;

  protected ?CacheBackendInterface $cache = NULL;

  /**
   * Saved configuration.
   *
   * @var array<string, mixed>
   */
  protected array $saved = [];

  /**
   * @var array<int, array<int, array{header: array<string, mixed>, payload: string}>> */
  protected array $requests = [];

  /**
   * @var array<int, array<string, mixed>> */
  protected array $requestOptions = [];

  /**
   * @var array<int, \Psr\Http\Message\RequestInterface> */
  protected array $sentRequests = [];

  /**
   * Answers a request of the sender. NULL: every trace is accepted.
   *
   * @var (\Closure(array<int, array{header: array<string, mixed>, payload: string}>): mixed)|null
   */
  protected ?\Closure $ingest = NULL;

  private string $errorLog = '';

  protected function setUp(): void {
    $this->directory = sys_get_temp_dir() . '/perfbase-test-' . bin2hex(random_bytes(6));
    mkdir($this->directory . '/web/sites/default/files', 0755, TRUE);
    mkdir($this->directory . '/private', 0755);
    $this->errorLog = (string) ini_set('error_log', $this->directory . '/php-error.log');
    $this->saved = [
      'enabled' => TRUE,
      'api_key' => 'test-key',
      'api_url' => 'https://ingest.test',
      'sample_rate' => 1.0,
      'timeout' => 5,
      'sending' => ['mode' => 'database'],
    ];
    $this->settings($this->directory . '/private');
    $this->database = $this->openDatabase('sqlite');
    $this->build();
  }

  protected function tearDown(): void {
    ini_set('error_log', $this->errorLog);
    self::remove($this->directory);
  }

  protected function settings(string $private, ?string $public = NULL): void {
    new Settings(['file_private_path' => $private] + ($public === NULL ? [] : ['file_public_path' => $public]));
  }

  protected function openDatabase(string $backend): Connection {
    $info = Services::connectionInfo($backend, $this->directory);
    if ($info === NULL) {
      $this->markTestSkipped("No $backend server given.");
    }
    $database = Services::connect($info);
    Services::createTable($database);

    return $database;
  }

  /**
   * Builds the services again, after a change of configuration.
   */
  protected function build(): void {
    $this->resolver = Services::resolver($this->saved);
    $this->logger ??= Services::logger();
    $this->cache ??= Services::cache();
    $this->buffering = new Buffering($this->resolver, $this->database, $this->cache, $this->logger, $this->directory . '/web', 'sites/default');

    $handler = function (RequestInterface $request, array $options) {
      $this->sentRequests[] = $request;
      $this->requestOptions[] = $options;
      $body = (string) $request->getBody();
      $this->requests[] = $traces = self::parseBatch($body);
      $answer = $this->ingest === NULL ? self::accept($traces) : ($this->ingest)($traces);

      return $answer instanceof \Throwable ? Create::rejectionFor($answer) : Create::promiseFor($answer);
    };
    $this->sender = Services::sender($this->buffering, $this->resolver, new Client(['handler' => HandlerStack::create($handler)]));

    $this->extension ??= new CollectingExtension();
    $this->sdkHttp ??= new ScriptedHttpClient();
  }

  /**
   * Drush 15 has no base class for commands; there, `dr` has ours.
   */
  protected function requireOlderDrush(): void {
    if (version_compare((string) InstalledVersions::getVersion('drush/drush'), '15', '>=')) {
      $this->markTestSkipped('Drush 15 runs the commands of dr, tested on their own.');
    }
  }

  /**
   * @param array<string, mixed> $sending
   */
  protected function useMode(string $mode, array $sending = []): void {
    $this->saved['sending'] = ['mode' => $mode] + $sending;
    $this->build();
  }

  protected function buffer(): TraceBuffer {
    $buffer = $this->buffering->buffer();
    $this->assertNotNull($buffer);

    return $buffer;
  }

  protected function factory(): PerfbaseFactory {
    $config = Config::fromArray(['api_key' => 'test-key']);
    $client = new Perfbase($config, $this->extension, new ApiClient($config, $this->sdkHttp));

    return new class($this->resolver, new ErrorHandler(), $this->buffering, $client, $this->extension) extends PerfbaseFactory {

      public function __construct(
        ConfigResolver $resolver,
        ErrorHandler $errorHandler,
        Buffering $buffering,
        private Perfbase $testClient,
        private ExtensionInterface $testExtension,
      ) {
        parent::__construct($resolver, $errorHandler, $buffering);
      }

      protected function instantiateClient(array $sdkConfig): Perfbase {
        return $this->testClient;
      }

      protected function extension(): ExtensionInterface {
        return $this->testExtension;
      }

    };
  }

  /**
   * One queue item, profiled as the module does it.
   */
  protected function runJob(string $plugin, string $call, ?\Throwable $exception = NULL): void {
    $worker = new class($this->extension, $call, $exception) implements QueueWorkerInterface {

      public function __construct(private CollectingExtension $extension, private string $call, private ?\Throwable $exception) {
      }

      public function processItem($data): void {
        $this->extension->call($this->call);
        if ($this->exception !== NULL) {
          throw $this->exception;
        }
      }

      public function getPluginId(): string {
        return 'test';
      }

      /**
       * @return array<string, mixed>
       */
      public function getPluginDefinition(): array {
        return [];
      }

    };

    $profiled = new ProfiledQueueWorker($worker, $plugin, $this->factory(), $this->resolver, new ErrorHandler());
    try {
      $profiled->processItem(NULL);
    }
    catch (\Throwable $thrown) {
      $this->assertSame($exception, $thrown);
    }
  }

  /**
   * Everything waiting, oldest first, without keeping it claimed.
   *
   * @return array<int, array{key: int|string, id: string, w: int, v: string, t: string, payload: string}>
   */
  protected function waiting(): array {
    $buffer = $this->buffer();
    $traces = [];
    while (($batch = $buffer->claim('looking')) !== NULL) {
      $traces = array_merge($traces, $batch['traces']);
    }
    $buffer->release('looking');

    return $traces;
  }

  protected function seedTraces(int $count, ?\Closure $payload = NULL): void {
    $buffer = $this->buffer();
    for ($i = 0; $i < $count; $i++) {
      $this->buffering->store($buffer, $payload === NULL ? "trace-$i" : $payload($i), '1.0.0', 1);
    }
    $this->assertSame($count, $buffer->count());
  }

  /**
   * @return array<int, string>
   */
  protected function files(): array {
    return glob($this->directory . '/private/perfbase/*.trace*') ?: [];
  }

  /**
   * Everything logged, through Drupal and through PHP.
   */
  protected function logText(): string {
    $log = $this->directory . '/php-error.log';

    return implode("\n", $this->logger->lines) . (is_file($log) ? (string) file_get_contents($log) : '');
  }

  /**
   * The answer of an ingest. A NULL status leaves the trace out.
   *
   * @param array<int, array{header: array<string, mixed>, payload: string}> $traces
   */
  protected static function accept(array $traces, ?\Closure $status = NULL): Response {
    $results = [];
    foreach ($traces as $trace) {
      $code = $status === NULL ? 202 : $status($trace);
      if ($code !== NULL) {
        $results[] = ['id' => $trace['header']['id'], 'status' => $code];
      }
    }

    return new Response(200, [], (string) json_encode(['results' => $results]));
  }

  /**
   * The request body, read back.
   *
   * @return array<int, array{header: array<string, mixed>, payload: string}>
   */
  public static function parseBatch(string $body): array {
    self::assertSame('PBB1', substr($body, 0, 4));
    $offset = 4;
    $next = function () use ($body, &$offset): string {
      $length = (int) (unpack('N', substr($body, $offset, 4)) ?: [1 => 0])[1];
      $part = substr($body, $offset + 4, $length);
      self::assertSame($length, strlen($part));
      $offset += 4 + $length;

      return $part;
    };

    $traces = [];
    while ($offset < strlen($body)) {
      $traces[] = ['header' => (array) json_decode($next(), TRUE), 'payload' => $next()];
    }

    return $traces;
  }

  /**
   * @return array<string, array{string}>
   */
  public static function stores(): array {
    return ['database' => ['database'], 'file' => ['file']];
  }

  /**
   * @return array<string, array{string}>
   */
  public static function modes(): array {
    return ['sync' => ['sync']] + self::stores();
  }

  /**
   * @return array<string, array{string}>
   */
  public static function databases(): array {
    return ['sqlite' => ['sqlite'], 'mysql' => ['mysql'], 'pgsql' => ['pgsql']];
  }

  private static function remove(string $path): void {
    if (is_link($path) || is_file($path)) {
      @unlink($path);
    }
    elseif (is_dir($path)) {
      @chmod($path, 0700);
      foreach (array_diff((array) scandir($path), ['.', '..']) as $name) {
        self::remove($path . '/' . $name);
      }
      @rmdir($path);
    }
  }

}

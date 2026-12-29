<?php

namespace Perfbase\Drupal\Tests\Buffer;

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The sender in real processes against a real HTTPS server.
 *
 * SQLite and files always. For MySQL and PostgreSQL set
 * PERFBASE_TEST_MYSQL_HOST / PERFBASE_TEST_PGSQL_HOST (database `perfbase`,
 * user `perfbase`, password `perfbase`). Needs the `openssl` command.
 */
class BufferProcessTest extends BufferTestCase {

  /**
   * @var array<int, resource> */
  private array $processes = [];

  private string $backend = '';

  private int $port = 0;

  /**
   * @return array<string, array{string}>
   */
  public static function backends(): array {
    return self::databases() + ['file' => ['file']];
  }

  protected function tearDown(): void {
    foreach ($this->processes as $process) {
      if (is_resource($process)) {
        proc_terminate($process, 9);
        proc_close($process);
      }
    }
    parent::tearDown();
  }

  /**
   * @dataProvider backends
   */
  #[DataProvider('backends')]
  public function testBytesArriveAsStored(string $backend): void {
    $this->useBackend($backend);
    $payloads = [random_bytes(10), "\0\n\r" . random_bytes(300000), 'PBB1'];
    foreach ($payloads as $payload) {
      $this->buffering->store($this->buffer(), $payload, '1.2.3', 7);
      usleep(2000);
    }
    $this->startIngest();

    $this->assertSame(0, $this->finish($this->startSender('key-one')), $this->processOutput());

    $requests = $this->requests();
    $this->assertCount(1, $requests);
    $this->assertSame('PBB1', $requests[0]['magic']);
    $this->assertSame('POST /v1/submit HTTP/1.1', $requests[0]['line']);
    $this->assertSame('Bearer key-one', $requests[0]['authorization']);
    $this->assertSame('application/vnd.perfbase.batch', $requests[0]['type']);
    $this->assertSame(array_map('sha1', $payloads), array_column($requests[0]['traces'], 'sha1'));
    $header = $requests[0]['traces'][0]['header'];
    $this->assertSame(['id', 'w', 'v', 't'], array_keys($header));
    $this->assertSame([7, '1.2.3'], [$header['w'], $header['v']]);
    $this->assertSame(0, $this->buffer()->count());
  }

  /**
   * @dataProvider backends
   */
  #[DataProvider('backends')]
  public function testTwoRunsAtOnceNeverSendTwice(string $backend): void {
    $this->useBackend($backend);
    $this->seedMany(1500);
    $this->startIngest();
    file_put_contents($this->directory . '/ingest/delay', '100');
    $gate = $this->directory . '/go';
    $first = $this->startSender('key-one', $gate);
    $second = $this->startSender('key-two', $gate);
    $this->waitFor(fn (): bool => count(glob($gate . '-*') ?: []) === 2);
    touch($gate);

    $this->assertSame(0, $this->finish($first), $this->processOutput());
    $this->assertSame(0, $this->finish($second), $this->processOutput());

    $ids = [];
    $senders = [];
    foreach ($this->requests() as $request) {
      $senders[$request['authorization']] = TRUE;
      foreach ($request['traces'] as $trace) {
        $ids[] = $trace['header']['id'];
      }
    }
    $this->assertCount(2, $senders, 'Both runs must have sent something.');
    $this->assertCount(1500, $ids);
    $this->assertCount(1500, array_unique($ids));
    $this->assertSame(0, $this->buffer()->count());
  }

  /**
   * @dataProvider backends
   */
  #[DataProvider('backends')]
  public function testKilledRunLosesNothing(string $backend): void {
    $this->useBackend($backend);
    $this->seedMany(150);
    $this->startIngest();
    file_put_contents($this->directory . '/ingest/delay', '60000');

    $victim = $this->startSender('key-one');
    $this->waitFor(fn (): bool => $this->requests() !== []);
    proc_terminate($victim, 9);
    $this->finish($victim);

    $this->assertSame(150, $this->buffer()->count());

    // A fresh server, as the old one is still waiting.
    proc_terminate($this->processes[0], 9);
    unlink($this->directory . '/ingest/delay');
    $this->startIngest();

    // The claim of the dead run still holds: only the other 50 are free.
    $this->assertSame(0, $this->finish($this->startSender('key-two')), $this->processOutput());
    $this->assertSame(100, $this->buffer()->count());

    if ($backend === 'file') {
      foreach (glob($this->directory . '/private/perfbase/*.claim-*') ?: [] as $file) {
        rename($file, (string) preg_replace('/claim-\d+-/', 'claim-' . (time() - 1) . '-', $file));
      }
    }
    else {
      $this->database->update('perfbase_traces')->fields(['claimed_until' => time() - 1])->execute();
    }

    $this->assertSame(0, $this->finish($this->startSender('key-three')), $this->processOutput());
    $this->assertSame(0, $this->buffer()->count());
  }

  /**
   * @dataProvider backends
   */
  #[DataProvider('backends')]
  public function testIngestThatIsAwayKeepsEverything(string $backend): void {
    $this->useBackend($backend);
    $this->buffering->store($this->buffer(), 'trace', '1.0.0', 1);
    // Nothing listens there.
    $this->port = $this->freePort();
    $this->certificate();

    $this->assertSame(1, $this->finish($this->startSender('key-one')), $this->processOutput());

    $this->assertStringContainsString('no answer from the ingest', $this->processOutput());
    $this->assertSame(['trace'], array_column($this->waiting(), 'payload'));
  }

  /**
   * A process of its own, so that only sending is measured.
   *
   * @dataProvider backends
   */
  #[DataProvider('backends')]
  public function testFullRequestHoldsEachPayloadOnce(string $backend): void {
    $this->useBackend($backend);
    $this->seedMany(100, fn (): string => random_bytes(160 * 1024));
    $this->startIngest();

    $this->assertSame(0, $this->finish($this->startSender('key-one')), $this->processOutput());

    $this->assertCount(100, $this->requests()[0]['traces']);
    $this->assertSame(1, preg_match('/peak=(\d+)/', $this->processOutput(), $match), $this->processOutput());
    if (getenv('PERFBASE_TEST_SHOW_PEAK')) {
      fwrite(STDERR, sprintf("\n%s: peak %.1f MB\n", $backend, $match[1] / 1048576));
    }
    // 16 MB of payloads, held once: the body goes to disk as it is built.
    $this->assertLessThan(36 * 1048576, (int) $match[1]);
  }

  private function useBackend(string $backend): void {
    $this->backend = $backend;
    if ($backend === 'file') {
      $this->useMode('file');
      return;
    }
    $this->database = $this->openDatabase($backend);
    $this->build();
  }

  /**
   * In one transaction, as a commit for each row is slow on a busy machine.
   */
  private function seedMany(int $count, ?\Closure $payload = NULL): void {
    $transaction = $this->backend === 'file' ? NULL : $this->database->startTransaction();
    $this->seedTraces($count, $payload);
    unset($transaction);
  }

  private function freePort(): int {
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $this->assertNotFalse($socket);
    $port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, FALSE), ':'), 1);
    fclose($socket);

    return $port;
  }

  private function certificate(): string {
    $pem = $this->directory . '/ingest.pem';
    if (!is_file($pem)) {
      $key = $this->directory . '/ingest.key';
      exec(sprintf(
        'openssl req -x509 -newkey rsa:2048 -nodes -days 2 -subj /CN=127.0.0.1 -addext subjectAltName=IP:127.0.0.1 -keyout %s -out %s 2>&1',
        escapeshellarg($key),
        escapeshellarg($pem)
      ), $lines, $code);
      $this->assertSame(0, $code, implode("\n", $lines));
    }

    return $pem;
  }

  private function startIngest(): void {
    $folder = $this->directory . '/ingest';
    if (!is_dir($folder)) {
      mkdir($folder, 0700);
    }
    $certificate = $this->certificate();
    $this->port = $this->freePort();
    $this->processes[0] = $this->start(
      [
        PHP_BINARY,
        '-d',
        'memory_limit=256M',
        __DIR__ . '/fixtures/ingest.php',
        (string) $this->port,
        $folder,
        $certificate,
        $this->directory . '/ingest.key',
      ],
      [],
      'ingest'
    );
    $this->waitFor(fn (): bool => str_contains((string) @file_get_contents($this->directory . '/ingest.log'), 'listening on ' . $this->port));
  }

  /**
   * @return resource
   */
  private function startSender(string $apiKey, string $gate = '') {
    $run = [
      'saved' => ['api_key' => $apiKey, 'api_url' => "https://127.0.0.1:$this->port"] + $this->saved,
      'database' => Services::connectionInfo($this->backend === 'file' ? 'sqlite' : $this->backend, $this->directory),
      'directory' => $this->directory,
      'certificate' => $this->certificate(),
      'gate' => $gate,
    ];

    return $this->processes[] = $this->start(
      [PHP_BINARY, '-d', 'memory_limit=128M', __DIR__ . '/fixtures/worker.php'],
      ['PERFBASE_WORKER' => (string) json_encode($run)],
      $apiKey
    );
  }

  /**
   * @param array<int, string> $command
   * @param array<string, string> $environment
   *
   * @return resource
   */
  private function start(array $command, array $environment, string $name) {
    $output = ['file', $this->directory . "/$name.log", 'a'];
    $process = proc_open($command, [1 => $output, 2 => $output], $pipes, NULL, $environment + getenv());
    $this->assertIsResource($process);

    return $process;
  }

  /**
   * @param resource $process
   */
  private function finish($process): int {
    $code = -1;
    $this->waitFor(function () use ($process, &$code): bool {
      $status = proc_get_status($process);
      $code = $status['exitcode'];

      return !$status['running'];
    });

    return $code;
  }

  private function waitFor(\Closure $condition): void {
    $until = microtime(TRUE) + 120;
    while (!$condition()) {
      if (microtime(TRUE) > $until) {
        $this->fail('Timed out. ' . substr($this->processOutput(), -2000));
      }
      usleep(20000);
    }
  }

  private function processOutput(): string {
    $output = '';
    foreach (glob($this->directory . '/*.log') ?: [] as $log) {
      $output .= file_get_contents($log);
    }

    return $output;
  }

  /**
   * @return array<int, array<string, mixed>>
   */
  private function requests(): array {
    clearstatcache();
    $requests = [];
    foreach (glob($this->directory . '/ingest/request-*.json') ?: [] as $file) {
      $request = json_decode((string) file_get_contents($file), TRUE);
      if (is_array($request)) {
        $requests[] = $request;
      }
    }

    return $requests;
  }

}

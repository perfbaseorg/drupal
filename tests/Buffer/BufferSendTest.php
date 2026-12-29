<?php

namespace Perfbase\Drupal\Tests\Buffer;

use Drupal\perfbase\Command\ClearCommand;
use Drupal\perfbase\Command\SyncCommand;
use Drupal\perfbase\Drush\PerfbaseCommands;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Perfbase\Drupal\Buffer\CommandRunner;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestInterface;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Sending in bulk, against a scripted ingest.
 */
class BufferSendTest extends BufferTestCase {

  /**
   * @dataProvider stores
   */
  #[DataProvider('stores')]
  public function testSendsOldestFirstInHundreds(string $mode): void {
    $this->useMode($mode);
    $this->seedTraces(250);

    $this->assertSame(['sent' => 250, 'error' => NULL], $this->sender->send($this->buffer()));

    $this->assertSame([100, 100, 50], array_map('count', $this->requests));
    $payloads = array_column(array_merge(...$this->requests), 'payload');
    $this->assertSame('trace-0', $payloads[0]);
    $this->assertSame('trace-249', $payloads[249]);
    $this->assertSame(['id', 'w', 'v', 't'], array_keys($this->requests[0][0]['header']));
    $this->assertSame(0, $this->buffer()->count());
    $request = $this->sentRequests[0];
    $this->assertSame('https://ingest.test/v1/submit', (string) $request->getUri());
    $this->assertSame('POST', $request->getMethod());
    $this->assertSame('Bearer test-key', $request->getHeaderLine('Authorization'));
    $this->assertSame('application/vnd.perfbase.batch', $request->getHeaderLine('Content-Type'));
  }

  /**
   * The ingest limits the whole body, not the payloads in it.
   *
   * @dataProvider stores
   */
  #[DataProvider('stores')]
  public function testRequestStaysWithinSixteenMegabytes(string $mode): void {
    // The fake keeps every request and this test reads each back.
    ini_set('memory_limit', '512M');
    $this->useMode($mode);
    // 96 bytes under 16 MB together, so only the framing takes them over.
    $this->seedTraces(16, fn (int $i): string => str_repeat(chr(65 + $i), 1048570));

    $this->assertSame(['sent' => 16, 'error' => NULL], $this->sender->send($this->buffer()));

    $this->assertSame([15, 1], array_map('count', $this->requests));
    foreach ($this->sentRequests as $request) {
      $this->assertLessThanOrEqual(16777216, $request->getBody()->getSize());
    }
  }

  /**
   * @dataProvider stores
   */
  #[DataProvider('stores')]
  public function testTraceTooLargeForAnyRequestDoesNotBlockTheOthers(string $mode): void {
    // The fake keeps every request and this test reads each back.
    ini_set('memory_limit', '512M');
    $this->useMode($mode);
    // Fits the limit alone, not with the framing around it.
    $this->seedTraces(1, fn (): string => str_repeat('x', 16 * 1048576 - 50));
    usleep(2000);
    $this->buffering->store($this->buffer(), 'second', '1.0.0', 1);
    $this->ingest = function (array $traces) {
      $request = end($this->sentRequests);

      return $request->getBody()->getSize() > 16777216 ? new Response(413) : self::accept($traces);
    };

    $this->assertSame(['sent' => 1, 'error' => NULL], $this->sender->send($this->buffer()));

    $this->assertSame([1, 1], array_map('count', $this->requests));
    $this->assertSame(0, $this->buffer()->count());
    $this->assertMatchesRegularExpression('/refused trace [0-9a-f-]{36} \(413\), it is deleted/', $this->logText());
  }

  public function testUploadHasSixtySecondsAndTimeoutIsForConnecting(): void {
    $this->seedTraces(1);
    $this->sender->send($this->buffer());

    $this->assertSame(60, $this->requestOptions[0]['timeout']);
    $this->assertSame(5, $this->requestOptions[0]['connect_timeout']);
    $this->assertFalse($this->requestOptions[0]['allow_redirects']);
    $this->assertArrayNotHasKey('proxy', $this->requestOptions[0]);

    $this->saved['proxy'] = 'http://proxy.test:8080';
    $this->build();
    $this->seedTraces(1);
    $this->sender->send($this->buffer());
    $this->assertSame('http://proxy.test:8080', $this->requestOptions[1]['proxy']);
  }

  /**
   * @dataProvider stores
   */
  #[DataProvider('stores')]
  public function testEachTraceIsKeptOrDeletedByItsAnswer(string $mode): void {
    $this->useMode($mode);
    $this->seedTraces(8);
    // In order of the traces; NULL means the answer does not name it.
    $statuses = [202, 400, 413, 415, 422, 429, 503, NULL];
    $this->ingest = fn (array $traces) => self::accept($traces, fn (array $trace): ?int => $statuses[(int) substr($trace['payload'], 6)]);

    $this->assertSame(['sent' => 1, 'error' => NULL], $this->sender->send($this->buffer()));

    $this->assertSame(['trace-5', 'trace-6', 'trace-7'], array_column($this->waiting(), 'payload'));
    $this->assertCount(4, $this->logger->lines);
    $this->assertStringNotContainsString('trace-1', $this->logText());
  }

  /**
   * @return array<string, array{string, int}>
   */
  public static function outages(): array {
    $cases = [];
    foreach (['database', 'file'] as $mode) {
      $statuses = [
        'no answer' => 0,
        'server error' => 500,
        'month full' => 429,
        'key refused' => 401,
        'forbidden' => 403,
        'redirect' => 301,
      ];
      foreach ($statuses as $name => $status) {
        $cases["$mode, $name"] = [$mode, $status];
      }
    }

    return $cases;
  }

  /**
   * @dataProvider outages
   */
  #[DataProvider('outages')]
  public function testRequestThatFailsKeepsEverythingAndStops(string $mode, int $status): void {
    $this->useMode($mode);
    $this->seedTraces(150);
    $this->ingest = fn () => $status === 0
      ? new ConnectException('Connection refused', new Request('POST', 'https://ingest.test'))
      : new Response($status, ['Location' => 'https://elsewhere.test'], 'markerE5');

    $result = $this->sender->send($this->buffer());

    $this->assertSame(0, $result['sent']);
    $this->assertNotNull($result['error']);
    $this->assertCount(1, $this->requests);
    $this->assertCount(150, $this->waiting());
    $this->assertCount(1, $this->logger->lines);
    $this->assertStringNotContainsString('markerE5', $this->logText());
  }

  public function testAnswerThatTakesNoTraceStopsTheRun(): void {
    $this->seedTraces(150);
    $this->ingest = fn (array $traces) => self::accept($traces, fn (): int => 429);

    $this->assertSame('the ingest took no trace, they are kept.', $this->sender->send($this->buffer())['error']);
    $this->assertCount(1, $this->requests);
    $this->assertCount(150, $this->waiting());
  }

  public function testAnswerWithoutResultsKeepsEverything(): void {
    $this->seedTraces(2);
    $this->ingest = fn () => new Response(200, [], '<html>hello</html>');

    $this->assertNotNull($this->sender->send($this->buffer())['error']);
    $this->assertCount(2, $this->waiting());
  }

  /**
   * @dataProvider stores
   */
  #[DataProvider('stores')]
  public function testOldTracesAreDeletedUnsent(string $mode): void {
    $this->useMode($mode, ['max_age_hours' => 1]);
    $this->seedTraces(3);

    if ($mode === 'database') {
      $this->database->update('perfbase_traces')->fields(['created_at' => gmdate('Y-m-d\TH:i:s\Z', time() - 7200)])->condition('id', 2, '<=')->execute();
    }
    else {
      foreach (array_slice($this->files(), 0, 2) as $file) {
        rename($file, dirname($file) . '/' . (time() - 7200) . '000000' . substr(basename($file), 16));
      }
    }

    $this->assertSame(1, $this->sender->send($this->buffer())['sent']);

    $this->assertSame(['trace-2'], array_column($this->requests[0], 'payload'));
    $this->assertStringContainsString('deleted 2 traces', $this->logger->lines[0]);
    $this->assertSame(0, $this->buffer()->count());
  }

  public function testDamagedRowsAreRemovedAndTheOthersSent(): void {
    $this->seedTraces(4);
    foreach ([1 => ['payload' => ''], 2 => ['size' => 999], 3 => ['wire_version' => 0]] as $id => $damage) {
      $this->database->update('perfbase_traces')->fields($damage)->condition('id', $id)->execute();
    }

    $this->assertNull($this->sender->send($this->buffer())['error']);

    $this->assertSame(['trace-3'], array_column($this->requests[0], 'payload'));
    $this->assertStringContainsString('removed 3 damaged', $this->logger->lines[0]);
    $this->assertSame(0, $this->buffer()->count());
  }

  public function testDamagedFilesAreRemovedAndTheOthersSent(): void {
    $this->useMode('file');
    $this->seedTraces(4);
    $files = $this->files();
    file_put_contents($files[0], '');
    file_put_contents($files[1], "not json\nabc");
    file_put_contents($files[2], substr((string) file_get_contents($files[2]), 0, -2));

    $this->assertNull($this->sender->send($this->buffer())['error']);

    $this->assertSame(['trace-3'], array_column($this->requests[0], 'payload'));
    $this->assertStringContainsString('removed 3 damaged', $this->logger->lines[0]);
    $this->assertSame([], $this->files());
  }

  /**
   * @dataProvider stores
   */
  #[DataProvider('stores')]
  public function testClaimOfDeadRunRunsOut(string $mode): void {
    $this->useMode($mode);
    $this->seedTraces(2);
    $this->buffer()->claim('dead');

    $this->sender->send($this->buffer());
    $this->assertSame([], $this->requests);

    if ($mode === 'database') {
      $until = (int) $this->database->query('SELECT MAX(claimed_until) FROM {perfbase_traces}')->fetchField();
      $this->assertEqualsWithDelta(time() + 120, $until, 5);
      $this->database->update('perfbase_traces')->fields(['claimed_until' => time() - 1])->execute();
    }
    else {
      foreach ($this->files() as $file) {
        rename($file, (string) preg_replace('/claim-\d+-/', 'claim-' . (time() - 1) . '-', $file));
      }
    }

    $this->assertSame(2, $this->sender->send($this->buffer())['sent']);
    $this->assertSame(0, $this->buffer()->count());
  }

  public function testNoRequestIsStartedAfterRunTime(): void {
    $this->seedTraces(250);
    $this->ingest = function (array $traces) {
      sleep(2);

      return self::accept($traces);
    };

    $this->assertSame(['sent' => 100, 'error' => NULL], $this->sender->send($this->buffer(), 1));
    $this->assertCount(150, $this->waiting());
  }

  /**
   * @return array<string, array{array<string, mixed>, string}>
   */
  public static function unusableSettings(): array {
    return [
      'no key' => [['api_key' => ''], 'no API key'],
      'not HTTPS' => [['api_url' => 'http://ingest.test'], 'HTTPS'],
    ];
  }

  /**
   * @param array<string, mixed> $settings
   *
   * @dataProvider unusableSettings
   */
  #[DataProvider('unusableSettings')]
  public function testSettingsThatCannotSendKeepTheTraces(array $settings, string $reason): void {
    $this->seedTraces(2);
    $this->saved = $settings + $this->saved;
    $this->build();

    $this->assertStringContainsString($reason, (string) $this->sender->send($this->buffer())['error']);
    $this->assertSame([], $this->requests);
    $this->assertCount(2, $this->waiting());
  }

  public function testSenderThatFailsInsideKeepsTheTraces(): void {
    $this->seedTraces(2);
    $buffer = $this->buffer();
    $this->database->schema()->dropTable('perfbase_traces');

    $result = $this->sender->send($buffer);

    $this->assertStringContainsString('sending failed (', (string) $result['error']);
    $this->assertStringNotContainsString('SELECT', $this->logText());
  }

  /**
   * @dataProvider stores
   */
  #[DataProvider('stores')]
  public function testCronSendsWhenItIsDue(string $mode): void {
    $this->useMode($mode, ['every_minutes' => 5]);
    $state = Services::state();
    $sender = fn () => Services::sender($this->buffering, $this->resolver, new Client([
      'handler' => function (RequestInterface $request) {
        $this->requests[] = self::parseBatch((string) $request->getBody());

        return Create::promiseFor(self::accept(end($this->requests)));
      },
    ]), $state);

    $this->seedTraces(1);
    $sender()->cron();
    $this->seedTraces(1);
    $sender()->cron();
    $this->assertCount(1, $this->requests);

    // Half a minute early counts as due: cron does not start on the second.
    $key = 'perfbase.last_send.' . hash('sha256', $this->buffer()->id());
    $state->set($key, time() - 272);
    $sender()->cron();
    $this->assertCount(2, $this->requests);
    $this->assertSame(0, $this->buffer()->count());
  }

  public function testCronSendsNothingWhenTurnedOffOrInSync(): void {
    $this->seedTraces(1);
    $this->useMode('database', ['every_minutes' => 0]);
    $this->sender->cron();
    $this->useMode('sync');
    $this->sender->cron();

    $this->assertSame([], $this->requests);
    $this->useMode('database');
    $this->assertCount(1, $this->waiting());
  }

  /**
   * @dataProvider stores
   */
  #[DataProvider('stores')]
  public function testTraceWithUnreadableHeaderIsDropped(string $mode): void {
    $this->useMode($mode);
    $this->seedTraces(2);
    $this->buffering->store($this->buffer(), 'long', str_repeat('9', 2000), 1);
    $bad = 1;
    if ($mode === 'database') {
      // Not UTF-8, so no JSON can be made of it. A file cannot hold this and
      // still be read.
      $this->buffering->store($this->buffer(), 'bytes', '1.0.0', 1);
      $this->database->update('perfbase_traces')->fields(['extension_version' => "1.0\xff"])
        ->condition('payload', 'bytes')->execute();
      $bad++;
    }
    // As the real ingest: a header over 1 KB fails the request, one that is
    // not JSON its trace.
    $this->ingest = static function (array $traces): Response {
      foreach ($traces as $trace) {
        if (strlen((string) json_encode($trace['header'])) > 1024) {
          return new Response(400, [], 'Bad Request: Invalid batch');
        }
      }
      $results = array_map(static fn (array $trace): array => $trace['header'] === []
        ? ['id' => '', 'status' => 400]
        : ['id' => $trace['header']['id'], 'status' => 202], $traces);

      return new Response(200, [], (string) json_encode(['results' => $results]));
    };

    $this->assertNull($this->sender->send($this->buffer())['error']);

    $this->assertSame(['trace-0', 'trace-1'], array_column($this->requests[0], 'payload'));
    $this->assertSame(0, $this->buffer()->count());
    $this->assertSame(["Perfbase: removed $bad damaged traces."], $this->logger->lines);
  }

  public function testUnreadableFolderAdviceReachesOperator(): void {
    if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
      $this->markTestSkipped('root can read every folder.');
    }
    $this->useMode('file');
    $this->buffering->store($this->buffer(), 'secretPayload', '1.0.0', 1);
    $sync = new CommandTester(new SyncCommand(new CommandRunner($this->buffering, $this->sender)));
    chmod($this->directory . '/private/perfbase', 0);

    try {
      foreach ([[], ['--dry-run' => TRUE]] as $input) {
        $this->logger->lines = [];
        $this->assertSame(1, $sync->execute($input));

        foreach ([$sync->getDisplay(), implode('', $this->logger->lines)] as $shown) {
          $this->assertStringContainsString('Send as the user of your web server.', $shown);
          $this->assertStringNotContainsString('secretPayload', $shown);
        }
      }
    }
    finally {
      chmod($this->directory . '/private/perfbase', 0700);
    }
  }

  /**
   * @dataProvider stores
   */
  #[DataProvider('stores')]
  public function testDrushCommands(string $mode): void {
    $this->requireOlderDrush();
    $this->useMode($mode);
    $this->seedTraces(3);
    $output = new BufferedOutput();
    $command = function () use ($output): PerfbaseCommands {
      $command = new PerfbaseCommands(new CommandRunner($this->buffering, $this->sender));
      $command->setInput(new ArrayInput([]));
      $command->setOutput($output);

      return $command;
    };

    $this->assertSame(0, $command()->sync(['dry-run' => TRUE]));
    $this->assertStringContainsString('3 traces waiting (', $output->fetch());
    $this->assertSame([], $this->requests);

    $this->assertSame(0, $command()->sync(['dry-run' => FALSE]));
    $this->assertStringContainsString('Sent 3 traces.', $output->fetch());

    $this->seedTraces(2);
    $this->ingest = fn () => new Response(500);
    $this->assertSame(1, $command()->sync(['dry-run' => FALSE]));
    $this->assertStringContainsString('the ingest answered 500', $output->fetch());

    $this->assertSame(0, $command()->clear(['force' => TRUE]));
    $this->assertStringContainsString('Deleted 2 traces.', $output->fetch());
    $this->assertSame(0, $command()->clear(['force' => FALSE]));
    $this->assertSame(0, $this->buffer()->count());

    $this->useMode('sync');
    $this->assertSame(0, $command()->sync(['dry-run' => FALSE]));
    $this->assertStringContainsString('nothing is buffered', $output->fetch());
  }

  /**
   * The commands of `dr`, on Drupal 11.5 and newer.
   *
   * @dataProvider stores
   */
  #[DataProvider('stores')]
  public function testConsoleCommands(string $mode): void {
    $this->useMode($mode);
    $this->seedTraces(2);
    $runner = new CommandRunner($this->buffering, $this->sender);
    $sync = new CommandTester(new SyncCommand($runner));
    $clear = new CommandTester(new ClearCommand($runner));

    $this->assertSame(0, $sync->execute(['--dry-run' => TRUE]));
    $this->assertStringContainsString('2 traces waiting (', $sync->getDisplay());
    $this->assertSame([], $this->requests);

    // No answer to the question keeps them.
    $this->assertSame(0, $clear->execute([], ['interactive' => FALSE]));
    $this->assertSame(2, $this->buffer()->count());
    $clear->setInputs(['yes']);
    $this->assertSame(0, $clear->execute([]));
    $this->assertStringContainsString('Delete 2 waiting traces unsent?', $clear->getDisplay());
    $this->assertStringContainsString('Deleted 2 traces.', $clear->getDisplay());

    $this->seedTraces(1);
    $this->assertSame(0, $sync->execute([]));
    $this->assertStringContainsString('Sent 1 traces.', $sync->getDisplay());

    $this->useMode('file', ['file' => ['path' => $this->directory . '/web/traces']]);
    $sync = new CommandTester(new SyncCommand(new CommandRunner($this->buffering, $this->sender)));
    $this->assertSame(1, $sync->execute([]));
    $this->assertStringContainsString('inside the web folder', $sync->getDisplay());
  }

}

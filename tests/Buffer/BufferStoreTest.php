<?php

namespace Perfbase\Drupal\Tests\Buffer;

use Drupal\Component\Datetime\Time;
use Drupal\Core\Cache\MemoryBackend;
use Drupal\Core\Config\TypedConfigManagerInterface;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\StringTranslation\TranslationInterface;
use Perfbase\Drupal\Config\ConfigResolver;
use Perfbase\Drupal\Form\PerfbaseSettingsForm;
use Perfbase\Drupal\Tests\Bootstrap\ArrayConfigFactory;
use Perfbase\Drupal\Tests\Bootstrap\TestFormState;
use Perfbase\Drupal\Buffer\FileBuffer;
use Perfbase\Drupal\Lifecycle\ConsoleCommandLifecycle;
use Perfbase\Drupal\Support\ErrorHandler;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Keeping a finished trace, inside a request, job or cron run.
 */
class BufferStoreTest extends BufferTestCase {

  private const MESSAGE = 'No account for markerA1@example.test, token tok_markerB2abc';

  /**
   * @dataProvider stores
   */
  #[DataProvider('stores')]
  public function testFinishedTraceIsStoredAndNotSent(string $mode): void {
    $this->useMode($mode);
    $this->runJob('first', 'firstCall');

    $this->assertSame([], $this->sdkHttp->traces);
    $this->assertSame([], $this->extension->calls);
    $this->assertSame([], $this->requests);

    $traces = $this->waiting();
    $this->assertCount(1, $traces);
    $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $traces[0]['id']);
    $this->assertSame(1, $traces[0]['w']);
    $this->assertSame('0.1.0', $traces[0]['v']);
    $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $traces[0]['t']);
    $data = json_decode($traces[0]['payload'], TRUE);
    $this->assertSame(['firstCall'], $data['calls']);
    $this->assertSame('0', $data['attributes']['feature_flags']);
    $this->assertSame('first', $data['attributes']['action']);
  }

  public function testSyncSendsAtOnceAndKeepsNothing(): void {
    unset($this->saved['sending']);
    $this->build();
    $this->runJob('first', 'firstCall');

    $this->assertCount(1, $this->sdkHttp->traces);
    $this->assertSame('0', $this->sdkHttp->traces[0]['attributes']['feature_flags']);
    $this->assertNull($this->buffering->buffer());
    $this->assertSame(0, (int) $this->database->select('perfbase_traces', 't')->countQuery()->execute()->fetchField());
    $this->assertDirectoryDoesNotExist($this->directory . '/private/perfbase');
    $this->assertSame('', $this->logText());
  }

  public function testSettingsWithoutTheNewOnesGetTheDefaults(): void {
    unset($this->saved['sending']);
    $this->build();

    $this->assertSame([
      'mode' => 'sync',
      'every_minutes' => 1,
      'max_megabytes' => 100.0,
      'max_age_hours' => 24.0,
      'file' => ['path' => ''],
    ], $this->resolver->getConfig()['sending']);
  }

  public function testSettingsAreRead(): void {
    $read = function (mixed $every, mixed $megabytes): array {
      $this->useMode('database', ['every_minutes' => $every, 'max_megabytes' => $megabytes]);
      $sending = $this->resolver->getConfig()['sending'];

      return [$sending['every_minutes'], $sending['max_megabytes']];
    };

    $this->assertSame([0, 100.0], $read(NULL, -1));
    $this->assertSame([0, 100.0], $read(0, 'much'));
    $this->assertSame([5, 2.5], $read('5', '2.5'));
  }

  public function testUnknownModeActsAsSyncAndIsReportedOnce(): void {
    $this->useMode('redis');
    $this->runJob('first', 'firstCall');
    $this->runJob('second', 'secondCall');
    // Another request of the same site.
    $this->build();
    $this->runJob('third', 'thirdCall');

    $this->assertCount(3, $this->sdkHttp->traces);
    $this->assertSame(1, substr_count($this->logText(), 'unknown sending mode'));
  }

  /**
   * @dataProvider modes
   */
  #[DataProvider('modes')]
  public function testSecondJobHoldsNothingOfTheFirst(string $mode): void {
    $this->useMode($mode);
    $this->runJob('first', 'firstCall', new \RuntimeException('boom'));
    $this->runJob('second', 'secondCall');

    $second = $mode === 'sync' ? $this->sdkHttp->traces[1] : json_decode($this->waiting()[1]['payload'], TRUE);

    $this->assertSame(['secondCall'], $second['calls']);
    $this->assertArrayNotHasKey('exception', $second['attributes']);
    $this->assertSame([], $this->extension->calls);
  }

  /**
   * @dataProvider modes
   */
  #[DataProvider('modes')]
  public function testPersonalDataOfAnExceptionIsInNoTraceAndNoLog(string $mode): void {
    $this->useMode($mode);
    $this->sdkHttp->responses = [429];
    $this->runJob('failing', 'call', new \RuntimeException(self::MESSAGE));

    $stored = $mode === 'sync' ? (string) json_encode($this->sdkHttp->traces) : $this->waiting()[0]['payload'];
    $this->assertStringContainsString('RuntimeException', $stored);
    foreach ([$stored, $this->logText()] as $text) {
      $this->assertStringNotContainsString('markerA1', $text);
      $this->assertStringNotContainsString('markerB2', $text);
    }
  }

  /**
   * @dataProvider stores
   */
  #[DataProvider('stores')]
  public function testStorageThatFailsNeitherBreaksTheAppNorLogsTheTrace(string $mode): void {
    $this->useMode($mode);
    if ($mode === 'database') {
      $this->database->schema()->dropTable('perfbase_traces');
    }
    else {
      // The folder cannot be made: a file has its name.
      file_put_contents($this->directory . '/private/perfbase', '');
    }

    $this->runJob('first', 'markerC3Call');

    $this->assertCount(1, $this->logger->lines);
    $this->assertStringContainsString('a trace could not be stored', $this->logger->lines[0]);
    $this->assertStringNotContainsString('markerC3', $this->logText());
    $this->assertSame([], $this->extension->calls);
  }

  public function testDebugModeThrowsWithoutTheTrace(): void {
    $this->saved['debug'] = TRUE;
    $this->build();
    $this->database->schema()->dropTable('perfbase_traces');

    try {
      $this->runJob('first', 'markerC3Call');
      $this->fail('Debug mode rethrows.');
    }
    catch (\RuntimeException $exception) {
      $this->assertStringContainsString('could not be stored', $exception->getMessage());
      $this->assertStringNotContainsString('"calls"', $exception->getMessage());
      $this->assertNull($exception->getPrevious());
    }
    $this->assertSame([], $this->extension->calls);
  }

  /**
   * @dataProvider databases
   */
  #[DataProvider('databases')]
  public function testStoringInsideTheApplicationsTransaction(string $backend): void {
    $this->database = $this->openDatabase($backend);
    $this->build();
    $this->database->schema()->dropTable('app_rows');
    $this->database->schema()->createTable('app_rows', ['fields' => ['n' => ['type' => 'int', 'not null' => TRUE]]]);
    $count = fn (): int => (int) $this->database->select('app_rows', 'a')->countQuery()->execute()->fetchField();

    $transaction = $this->database->startTransaction();
    $this->runJob('first', 'call');
    unset($transaction);
    $this->assertSame(1, $this->buffer()->count());
    $this->assertFalse($this->database->inTransaction());
    // Bytes, not text: they must come back as they went in.
    $this->buffering->store($this->buffer(), "\0\x01\xff'\\", '1.0.0', 1);
    $this->assertSame("\0\x01\xff'\\", $this->waiting()[1]['payload']);

    // A failed insert must leave the application's transaction usable.
    $this->database->schema()->dropTable('perfbase_traces');
    $this->cache = NULL;
    $this->build();
    $transaction = $this->database->startTransaction();
    $this->database->insert('app_rows')->fields(['n' => 1])->execute();
    $this->runJob('second', 'call');
    $this->database->insert('app_rows')->fields(['n' => 2])->execute();
    $this->assertSame(2, $count());
    unset($transaction);

    $this->assertSame(2, $count());
    $this->assertStringContainsString('could not be stored', $this->logText());
    $this->database->schema()->dropTable('app_rows');
  }

  /**
   * @dataProvider stores
   */
  #[DataProvider('stores')]
  public function testFullBufferDropsTheTraceAndLogsOnce(string $mode): void {
    $this->useMode($mode, ['max_megabytes' => 0.00001]);
    $this->runJob('one', 'call');
    $this->runJob('two', 'call');
    $this->build();
    $this->runJob('three', 'call');

    $this->assertSame(0, $this->buffer()->count());
    $this->assertSame(1, substr_count($this->logText(), 'buffer is full'));
    $this->assertSame([], $this->sdkHttp->traces);
  }

  public function testSizeIsNotAddedUpForEveryTrace(): void {
    $this->useMode('database', ['max_megabytes' => 1]);
    $this->runJob('one', 'call');
    // Far over the limit, unseen until the size is added up again.
    $this->database->update('perfbase_traces')->fields(['size' => 5000000])->execute();

    $this->runJob('two', 'call');
    $this->assertSame(2, $this->buffer()->count());

    $this->buffering->renewCachedBytes($this->buffer());
    $this->runJob('three', 'call');
    $this->assertSame(2, $this->buffer()->count());
  }

  /**
   * @dataProvider stores
   */
  #[DataProvider('stores')]
  public function testCacheThatIsDownDoesNotMatter(string $mode): void {
    $this->cache = new class(new Time()) extends MemoryBackend {

      public function get($cid, $allow_invalid = FALSE) {
        throw new \RuntimeException('cache down');
      }

      public function set($cid, $data, $expire = -1, array $tags = []) {
        throw new \RuntimeException('cache down');
      }

    };
    $this->useMode($mode);
    $this->runJob('one', 'call');
    $this->assertSame(1, $this->buffer()->count());

    $this->useMode($mode, ['max_megabytes' => 0.00001]);
    $this->runJob('two', 'call');
    $this->assertSame(1, $this->buffer()->count());
    $this->assertSame(1, substr_count($this->logText(), 'buffer is full'));
  }

  public function testOnlyTheOwnerCanReadTheFiles(): void {
    $this->useMode('file');
    $mask = umask(0);
    try {
      $this->runJob('one', 'call');
    }
    finally {
      umask($mask);
    }

    $folder = $this->directory . '/private/perfbase';
    $this->assertSame(0700, fileperms($folder) & 0777);
    $this->assertSame(0600, fileperms($this->files()[0]) & 0777);
    $this->assertFileExists($folder . '/.gitignore');
    $this->assertSame([], glob($folder . '/*.tmp'));
  }

  /**
   * Folders the file mode must refuse, relative to the site's folder.
   *
   * @return array<string, array{string, string}>
   */
  public static function refusedFolders(): array {
    return [
      'no private folder' => ['', ''],
      'private folder in the web folder' => ['sites/default/files/private', ''],
      'the web folder itself' => ['', '.'],
      'under the web folder' => ['', '{dir}/web/traces'],
      'back into the web folder' => ['', '{dir}/private/../web/traces'],
      'a link into the web folder' => ['', '{dir}/link-in/traces'],
      'a link out of the web folder' => ['', '{dir}/web/link-out/traces'],
      'the public files, wherever they are' => ['', '{dir}/shared/traces'],
      'a stream' => ['', 'private://traces'],
    ];
  }

  /**
   * @dataProvider refusedFolders
   */
  #[DataProvider('refusedFolders')]
  public function testFolderThatTheWebServerCouldServeIsRefused(string $private, string $path): void {
    mkdir($this->directory . '/shared');
    symlink($this->directory . '/web/sites', $this->directory . '/link-in');
    symlink($this->directory . '/private', $this->directory . '/web/link-out');
    symlink($this->directory . '/shared', $this->directory . '/web/public');
    $this->settings($private, 'public');
    $this->useMode('file', ['file' => ['path' => str_replace('{dir}', $this->directory, $path)]]);

    $this->runJob('one', 'call');
    $this->build();
    $this->runJob('two', 'call');

    // Sent at once, as in sync, and said once.
    $this->assertNull($this->buffering->buffer());
    $this->assertCount(2, $this->sdkHttp->traces);
    $this->assertNotNull($this->buffering->problem());
    $this->assertSame(1, substr_count($this->logText(), 'Using sync'));
    $this->assertSame([], glob($this->directory . '/*/traces/*.trace'));
  }

  public function testFoldersOutsideTheWebFolderAreUsed(): void {
    // As Drupal reads it: relative to the web folder.
    $this->settings('../private');
    $this->useMode('file');
    $this->assertNull($this->buffering->problem());
    $this->runJob('one', 'call');
    $this->assertCount(1, $this->files());

    $this->useMode('file', ['file' => ['path' => $this->directory . '/own']]);
    $this->runJob('two', 'call');
    $this->assertCount(1, glob($this->directory . '/own/*.trace') ?: []);
    // A folder whose name only starts like the web folder.
    $this->useMode('file', ['file' => ['path' => $this->directory . '/web-traces']]);
    $this->assertNull($this->buffering->problem());
  }

  /**
   * PERFBASE_TEST_SMALL_DISK is a file system of a few hundred kB.
   *
   * @dataProvider stores
   */
  #[DataProvider('stores')]
  public function testFullDisk(string $mode): void {
    $disk = (string) getenv('PERFBASE_TEST_SMALL_DISK');
    if ($disk === '') {
      $this->markTestSkipped('No small disk given.');
    }
    $folder = $disk . '/' . bin2hex(random_bytes(4));
    mkdir($folder);
    if ($mode === 'database') {
      $info = Services::connectionInfo('sqlite', $folder);
      $this->database = Services::connect($info);
      Services::createTable($this->database);
    }
    $this->useMode($mode, ['file' => ['path' => $folder . '/traces']]);

    try {
      $this->extension->attributes['filler'] = str_repeat('markerD4', 200000);
      $this->runJob('one', 'call');

      $this->assertStringContainsString('could not be stored', $this->logText());
      $this->assertStringNotContainsString('markerD4', $this->logText());
      $this->assertSame(0, $this->buffer()->count());
      $this->assertSame([], glob($folder . '/traces/*.tmp'));
    }
    finally {
      array_map('unlink', glob($folder . '/traces/{,.}[!.]*', GLOB_BRACE) ?: []);
      @rmdir($folder . '/traces');
      array_map('unlink', glob($folder . '/*') ?: []);
      rmdir($folder);
    }
  }

  public function testOnlyItsOwnFilesAreEverDeleted(): void {
    $folder = $this->directory . '/shared';
    mkdir($folder);
    $others = ['notes.tmp', 'report.txt', '.gitignore'];
    foreach ($others as $name) {
      file_put_contents($folder . '/' . $name, 'theirs');
      touch($folder . '/' . $name, time() - 7200);
    }
    $this->useMode('file', ['file' => ['path' => $folder]]);
    $this->runJob('one', 'call');
    // Left behind by a process that was killed while writing.
    $left = $folder . '/01234567-89ab-4cde-8f01-23456789abcd.tmp';
    file_put_contents($left, 'half');
    touch($left, time() - 7200);

    $this->buffer()->expire(0);
    $this->assertFileDoesNotExist($left);
    $this->buffer()->clear();
    (new FileBuffer($folder))->remove();

    foreach ($others as $name) {
      $this->assertStringEqualsFile($folder . '/' . $name, 'theirs');
    }
    $this->assertSame([], glob($folder . '/*.trace'));
  }

  public function testSettingsFormStoresTheChoiceAndRefusesAnUnusableFolder(): void {
    $factory = new ArrayConfigFactory(['perfbase.settings' => []]);
    $overrides = ['sending' => ['max_age_hours' => 2]];
    $resolver = new ConfigResolver($factory, $overrides);
    $form = new PerfbaseSettingsForm($resolver, $factory, $this->createStub(TypedConfigManagerInterface::class), $this->buffering);
    $form->setStringTranslation($this->createStub(TranslationInterface::class));
    $messenger = $this->createStub(MessengerInterface::class);
    $form->setMessenger($messenger);

    $empty = [];
    $form->submitForm($empty, new TestFormState([
      'sending_mode' => 'file',
      'sending_every_minutes' => '5',
      'sending_max_megabytes' => '50',
      // Set in settings.php: never copied into configuration.
      'sending_max_age_hours' => '7',
    ]));
    $this->assertSame([
      'mode' => 'file',
      'every_minutes' => 5,
      'max_megabytes' => 50,
      'max_age_hours' => 24,
      'file' => ['path' => ''],
    ], $factory->get('perfbase.settings')->get('sending'));

    $validate = function () use ($form): array {
      $state = new TestFormState(['sending_mode' => 'file', 'api_url' => '', 'timeout' => 10, 'sample_rate' => 0.5]);
      $empty = [];
      $form->validateForm($empty, $state);

      return array_keys($state->getErrors());
    };
    $this->assertSame([], $validate());
    $this->settings('sites/default/files/private');
    $this->assertSame(['sending_mode'], $validate());
  }

  public function testOwnCommandsAreNeverProfiled(): void {
    $this->saved['profile_console'] = TRUE;
    $this->build();

    foreach (['perfbase:sync' => FALSE, 'perfbase:clear' => FALSE, 'cache:rebuild' => TRUE] as $command => $profiled) {
      $lifecycle = new ConsoleCommandLifecycle($command, $this->factory(), $this->resolver, new ErrorHandler());
      $lifecycle->startProfiling();
      $this->assertSame($profiled, $lifecycle->wasStarted(), $command);
      $lifecycle->stopProfiling();
    }
    $this->assertSame(1, $this->buffer()->count());
  }

}

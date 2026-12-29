<?php

namespace Perfbase\Drupal\Tests\Buffer;

use Drupal\perfbase\Command\ShowCommand;
use Drupal\perfbase\Drush\PerfbaseCommands;
use Perfbase\Drupal\Buffer\CommandRunner;
use Perfbase\Drupal\EventSubscriber\ConsoleLifecycleSubscriber;
use Perfbase\Drupal\Runtime\ActiveLifecycleRegistry;
use Perfbase\Drupal\Support\ErrorHandler;
use Perfbase\Drupal\Support\TraceText;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * Tests perfbase:show in a console that fires its events, as `dr` does.
 */
class ShowCommandTest extends BufferTestCase {

  /**
   * Runs a console command.
   *
   * @param string $name
   *   The command.
   * @param array<string, string> $options
   *   Its options.
   *
   * @return array{int, string}
   *   The exit code and the output.
   */
  private function console(string $name, array $options = []): array {
    require_once __DIR__ . '/fixtures/decode.php';

    $dispatcher = new EventDispatcher();
    $dispatcher->addSubscriber(new ConsoleLifecycleSubscriber($this->factory(), $this->resolver, new ErrorHandler(), new ActiveLifecycleRegistry()));
    $application = new Application();
    $application->setDispatcher($dispatcher);
    $application->setAutoExit(FALSE);

    $extension = $this->extension;
    $import = new Command('orders:import');
    $import->addOption('limit', NULL, InputOption::VALUE_REQUIRED);
    $import->setCode(static function (InputInterface $input, OutputInterface $output) use ($extension): int {
      $extension->call('import of ' . $input->getOption('limit'));
      $output->writeln('imported');

      return 3;
    });
    $failing = new Command('orders:fail');
    $failing->setCode(static function () use ($extension): int {
      $extension->call('call before the failure');
      throw new \RuntimeException('import failed');
    });
    $application->addCommands([new ShowCommand(new CommandRunner($this->buffering, $this->sender)), $import, $failing]);

    $output = new BufferedOutput();
    $status = $application->run(new ArrayInput(['command' => $name] + $options), $output);

    return [$status, $output->fetch()];
  }

  /**
   * Runs perfbase:show.
   *
   * @param array<string, string> $options
   *   Its options.
   *
   * @return array{int, string}
   *   The exit code and the output.
   */
  private function show(array $options = []): array {
    return $this->console('perfbase:show', $options);
  }

  /**
   * @dataProvider modes
   */
  #[DataProvider('modes')]
  public function testRunsCommandAndPrintsItsTraceUnsent(string $mode): void {
    // Neither the sample rate nor the switch for console profiling applies.
    $this->saved['sample_rate'] = 0.0;
    $this->saved['profile_console'] = FALSE;
    $this->useMode($mode);

    [$status, $text] = $this->show(['--run' => 'orders:import --limit=5']);

    $this->assertSame(3, $status, 'The status of the command itself');
    $this->assertStringContainsString("imported\n", $text);
    $this->assertStringContainsString('calls: import of 5', $text);
    $this->assertStringContainsString('  action: orders:import', $text);
    $this->assertStringNotContainsString('action: perfbase:show', $text);
    $this->assertSame([], $this->sdkHttp->traces, 'Nothing is sent');
    if ($mode !== 'sync') {
      $this->assertSame(0, $this->buffer()->count(), 'Nothing is kept');
    }
    $this->assertSame([], $this->extension->calls, 'Nothing is left for the next trace');
  }

  public function testCommandThatIsLeftOutIsNamedAsSuch(): void {
    $this->saved['exclude'] = ['console' => ['orders:*']];
    $this->build();

    [$status, $text] = $this->show(['--run' => 'orders:import']);

    $this->assertSame(1, $status);
    $this->assertStringContainsString('Nothing was recorded', $text);
  }

  public function testCommandThatThrowsStillPrintsItsTrace(): void {
    $this->saved['profile_console'] = TRUE;
    $this->useMode('sync');

    [$status, $text] = $this->show(['--run' => 'orders:fail']);

    $this->assertNotSame(0, $status);
    $this->assertStringContainsString('calls: call before the failure', $text);
    $this->assertStringContainsString('  exception: RuntimeException', $text);
    $this->assertStringContainsString('import failed', $text);
    $this->assertSame([], $this->sdkHttp->traces);

    $this->console('orders:import');
    $this->assertCount(1, $this->sdkHttp->traces, 'The next trace is sent as usual');
  }

  public function testTracesAreSentAgainAfterwards(): void {
    $this->useMode('sync');
    $this->show(['--run' => 'orders:import']);
    $this->runJob('next', 'call of the next job');

    $this->assertCount(1, $this->sdkHttp->traces);
    $this->assertSame(['call of the next job'], $this->sdkHttp->traces[0]['calls']);
  }

  /**
   * @dataProvider stores
   */
  #[DataProvider('stores')]
  public function testPrintsTheNewestWaitingTraceAndLeavesIt(string $mode): void {
    $this->useMode($mode);
    $this->assertStringContainsString('No trace is waiting', $this->show()[1]);

    $this->runJob('first', 'older call');
    usleep(2000);
    $this->runJob('second', 'newer call');

    [$status, $text] = $this->show();
    $this->assertSame(0, $status);
    $this->assertStringContainsString('newer call', $text);
    $this->assertStringNotContainsString('older call', $text);
    $this->assertSame(2, $this->buffer()->count());
    $this->assertCount(2, $this->waiting(), 'Neither claimed nor damaged');
  }

  /**
   * Drush prints the same, through the same code.
   *
   * @dataProvider stores
   */
  #[DataProvider('stores')]
  public function testDrushPrintsTheNewestWaitingTrace(string $mode): void {
    $this->requireOlderDrush();
    $this->useMode($mode);
    $this->runJob('second', 'newer call');

    $output = new BufferedOutput();
    $drush = new PerfbaseCommands(new CommandRunner($this->buffering, $this->sender));
    $drush->setInput(new ArrayInput([]));
    $drush->setOutput($output);
    $this->assertSame(0, $drush->show());
    $this->assertStringContainsString('newer call', $output->fetch());
  }

  /**
   * @dataProvider databases
   */
  #[DataProvider('databases')]
  public function testTheNewestRowIsFoundOnEveryDatabase(string $backend): void {
    $this->database = $this->openDatabase($backend);
    $this->build();
    $this->buffering->store($this->buffer(), (string) json_encode(['calls' => ['older call']]), '1.0.0', 1);
    $this->buffering->store($this->buffer(), (string) json_encode(['calls' => ['newer call']]), '1.0.0', 1);

    $this->assertSame("calls: newer call\n", $this->show()[1]);
  }

  public function testNothingWaitsWhenTracesAreSentAtOnce(): void {
    $this->useMode('sync');

    [$status, $text] = $this->show();

    $this->assertSame(1, $status);
    $this->assertStringContainsString('sending.mode', $text);
    $this->assertStringContainsString('--run=', $text);
  }

  public function testExtensionThatCannotDecodeIsNamed(): void {
    $GLOBALS['perfbase_no_decoder'] = TRUE;
    try {
      [$status, $text] = $this->show(['--run' => 'orders:import']);
    }
    finally {
      unset($GLOBALS['perfbase_no_decoder']);
    }

    $this->assertSame(1, $status);
    $this->assertStringContainsString('Update it', $text);
    $this->assertStringNotContainsString('imported', $text);
  }

  public function testTraceOfTheInstalledExtensionReadsAsText(): void {
    if (!extension_loaded('perfbase') || !function_exists('perfbase_decode')) {
      $this->markTestSkipped('Needs an extension that can decode');
    }

    perfbase_enable('real', 0);
    usleep(2000);
    perfbase_disable('real');
    $trace = perfbase_decode((string) perfbase_get_data());
    perfbase_reset();
    $this->assertIsArray($trace);

    $text = '';
    foreach (TraceText::lines($trace) as $line) {
      $text .= $line . "\n";
    }
    $this->assertStringContainsString('calls of "real":', $text);
    $this->assertStringContainsString('usleep', $text);
  }

  public function testTraceReadsAsText(): void {
    $lines = [];
    foreach (TraceText::lines([
      'formatVersion' => 2,
      'attributes' => ['action' => "GET /\e[31mx", 'empty' => ''],
      'exceptions' => ['count' => 1, 'samples' => [['class' => 'A', 'handled' => FALSE, 'line' => NULL]]],
      'histogram' => ['timeMs' => [0, 25]],
      'processes' => [],
      'spans' => ['http' => [
        ['name' => 'main', 'depth' => 0],
        [
          'name' => 'PDO::query', 'depth' => 1, 'callCount' => 2, 'totalWallTime' => 1500,
          'details' => ['query' => 'SELECT <info>?</info>'],
          'numbers' => ['rows' => ['count' => 2, 'sum' => 7]],
          'callSite' => ['file' => '/app/a.php', 'line' => 3],
        ],
      ]],
    ]) as $line) {
      $lines[] = $line;
    }

    $this->assertSame([
      'formatVersion: 2',
      'attributes:',
      '  action: GET / [31mx',
      '  empty: ',
      'exceptions:',
      '  count: 1',
      '  samples:',
      '    0:',
      '      class: A',
      '      handled: no',
      '      line: none',
      'histogram:',
      '  timeMs: 0, 25',
      'processes:',
      '',
      'calls of "http":',
      '  main',
      '    PDO::query  2 x  1.500 ms',
      '        file: /app/a.php',
      '        line: 3',
      '        query: SELECT <info>?</info>',
      '        rows:',
      '          count: 2',
      '          sum: 7',
    ], $lines);
  }

}

<?php

namespace Perfbase\Drupal\Buffer;

use Perfbase\Drupal\Lifecycle\AbstractDrupalProfiler;
use Perfbase\Drupal\Support\TraceText;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * What perfbase:sync, clear and show do, for `dr` and for Drush.
 */
class CommandRunner {

  private Buffering $buffering;

  private Sender $sender;

  public function __construct(Buffering $buffering, Sender $sender) {
    $this->buffering = $buffering;
    $this->sender = $sender;
  }

  /**
   * Sends what is waiting. Returns the exit code.
   */
  public function sync(bool $dryRun, OutputInterface $output): int {
    $buffer = $this->buffering->buffer();
    if ($buffer === NULL) {
      return $this->nothingIsBuffered($output);
    }

    if ($dryRun) {
      try {
        $output->writeln(sprintf('%d traces waiting (%d bytes).', $buffer->count(), $buffer->bytes()));
      }
      catch (BufferException $exception) {
        return $this->failed($exception, $output);
      }
      return 0;
    }

    ['sent' => $sent, 'error' => $error] = $this->sender->send($buffer);
    if ($error !== NULL) {
      $output->writeln('<error>Perfbase: ' . $error . '</error>');
      return 1;
    }

    $output->writeln(sprintf('Sent %d traces.', $sent));

    return 0;
  }

  /**
   * Deletes what is waiting. Returns the exit code.
   *
   * @param bool $force
   *   Do not ask first.
   * @param \Closure(string): bool $confirm
   *   Asks the question.
   * @param \Symfony\Component\Console\Output\OutputInterface $output
   *   Where to answer.
   */
  public function clear(bool $force, \Closure $confirm, OutputInterface $output): int {
    $buffer = $this->buffering->buffer();
    if ($buffer === NULL) {
      return $this->nothingIsBuffered($output);
    }

    try {
      $waiting = $buffer->count();
    }
    catch (BufferException $exception) {
      return $this->failed($exception, $output);
    }
    if ($waiting === 0 || (!$force && !$confirm("Delete $waiting waiting traces unsent?"))) {
      $output->writeln('Nothing was deleted.');
      return 0;
    }

    $output->writeln(sprintf('Deleted %d traces.', $buffer->clear()));
    $this->buffering->renewCachedBytes($buffer);

    return 0;
  }

  /**
   * Prints a trace and sends nothing. Returns the exit code.
   *
   * @param (\Closure(): int)|null $run
   *   Runs the command to profile; NULL for the newest waiting trace.
   * @param \Symfony\Component\Console\Output\OutputInterface $output
   *   Where to print.
   */
  public function show(?\Closure $run, OutputInterface $output): int {
    if (!function_exists('perfbase_decode')) {
      $output->writeln('<error>The installed Perfbase extension cannot print traces. Update it, then try again.</error>');
      return 1;
    }

    return $run === NULL ? $this->showNewest($output) : $this->showRun($run, $output);
  }

  /**
   * @param \Closure(): int $run
   *   Runs the command to profile.
   * @param \Symfony\Component\Console\Output\OutputInterface $output
   *   Where to print.
   */
  private function showRun(\Closure $run, OutputInterface $output): int {
    $status = 0;
    $failure = NULL;
    $traces = AbstractDrupalProfiler::capture(static function () use ($run, &$status, &$failure): void {
      try {
        $status = $run();
      }
      catch (\Throwable $exception) {
        // Thrown again below, once the trace of the failed run is printed.
        $failure = $exception;
      }
    });

    if ($traces === [] && $failure === NULL) {
      $output->writeln('<error>Nothing was recorded. See "enabled", "include" and "exclude" in the Perfbase settings.</error>');
      return 1;
    }

    $printed = $this->printTraces($traces, $output);
    if ($failure !== NULL) {
      throw $failure;
    }

    return $printed ? $status : 1;
  }

  private function showNewest(OutputInterface $output): int {
    $buffer = $this->buffering->buffer();
    if ($buffer === NULL) {
      $problem = $this->buffering->problem();
      $output->writeln('<error>' . ($problem !== NULL
        ? 'Perfbase: ' . $problem
        : 'Traces are sent at once, so none is waiting. Set sending.mode to "database" or "file" to keep them, or on Drupal 11.5 and newer name a command: vendor/bin/dr perfbase:show --run="..."') . '</error>');
      return 1;
    }

    try {
      $newest = $buffer->newest();
    }
    catch (\Throwable $exception) {
      $message = sprintf('the waiting traces could not be read (%s).', TraceBuffer::reason($exception));
      $this->buffering->log($message);
      $output->writeln('<error>Perfbase: ' . $message . '</error>');
      return 1;
    }

    if ($newest === NULL) {
      $output->writeln('No trace is waiting.');
      return 0;
    }

    return $this->printTraces([$newest], $output) ? 0 : 1;
  }

  /**
   * @param list<string> $traces
   *   The traces as the extension made them.
   * @param \Symfony\Component\Console\Output\OutputInterface $output
   *   Where to print.
   */
  private function printTraces(array $traces, OutputInterface $output): bool {
    foreach ($traces as $payload) {
      $trace = perfbase_decode($payload);
      if ($trace === FALSE) {
        $output->writeln('<error>The trace is damaged.</error>');
        return FALSE;
      }
      foreach (TraceText::lines($trace) as $line) {
        // Raw: a trace may hold what looks like a colour tag.
        $output->writeln($line, OutputInterface::OUTPUT_RAW);
      }
    }

    return TRUE;
  }

  private function failed(BufferException $exception, OutputInterface $output): int {
    $this->buffering->log($exception->getMessage());
    $output->writeln('<error>Perfbase: ' . $exception->getMessage() . '</error>');

    return 1;
  }

  private function nothingIsBuffered(OutputInterface $output): int {
    $problem = $this->buffering->problem();
    if ($problem !== NULL) {
      $output->writeln('<error>Perfbase: ' . $problem . '</error>');
      return 1;
    }

    $output->writeln('Traces are sent at once (sending mode "sync"), nothing is buffered.');

    return 0;
  }

}

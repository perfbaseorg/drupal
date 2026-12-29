<?php

namespace Perfbase\Drupal\Buffer;

use Symfony\Component\Console\Output\OutputInterface;

/**
 * What perfbase:sync and perfbase:clear do, for `dr` and for Drush.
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

<?php

namespace Drupal\perfbase\Command;

use Perfbase\Drupal\Buffer\CommandRunner;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * `dr perfbase:clear`, on Drupal 11.5 and newer.
 */
#[AsCommand(name: 'perfbase:clear', description: 'Delete the buffered traces without sending them.')]
final class ClearCommand extends Command {

  private CommandRunner $runner;

  public function __construct(CommandRunner $runner) {
    parent::__construct();
    $this->runner = $runner;
  }

  protected function configure(): void {
    $this->addOption('force', NULL, InputOption::VALUE_NONE, 'Do not ask first.');
  }

  protected function execute(InputInterface $input, OutputInterface $output): int {
    $style = new SymfonyStyle($input, $output);

    return $this->runner->clear(
      (bool) $input->getOption('force'),
      static fn (string $question): bool => (bool) $style->confirm($question, FALSE),
      $output
    );
  }

}

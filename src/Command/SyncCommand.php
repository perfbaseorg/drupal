<?php

namespace Drupal\perfbase\Command;

use Perfbase\Drupal\Buffer\CommandRunner;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `dr perfbase:sync`, on Drupal 11.5 and newer.
 */
#[AsCommand(name: 'perfbase:sync', description: 'Send the buffered traces to Perfbase.')]
final class SyncCommand extends Command {

  private CommandRunner $runner;

  public function __construct(CommandRunner $runner) {
    parent::__construct();
    $this->runner = $runner;
  }

  protected function configure(): void {
    $this->addOption('dry-run', NULL, InputOption::VALUE_NONE, 'Show what is waiting and send nothing.');
  }

  protected function execute(InputInterface $input, OutputInterface $output): int {
    return $this->runner->sync((bool) $input->getOption('dry-run'), $output);
  }

}

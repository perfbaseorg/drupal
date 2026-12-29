<?php

namespace Drupal\perfbase\Command;

use Perfbase\Drupal\Buffer\CommandRunner;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Input\StringInput;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `dr perfbase:show`, on Drupal 11.5 and newer.
 */
#[AsCommand(name: 'perfbase:show', description: 'Print what a trace holds, without sending it.')]
final class ShowCommand extends Command {

  private CommandRunner $runner;

  public function __construct(CommandRunner $runner) {
    parent::__construct();
    $this->runner = $runner;
  }

  protected function configure(): void {
    $this->addOption('run', NULL, InputOption::VALUE_REQUIRED, 'Run this command, print its trace and send nothing.');
  }

  protected function execute(InputInterface $input, OutputInterface $output): int {
    $command = $input->getOption('run');
    if (!is_string($command) || $command === '') {
      return $this->runner->show(NULL, $output);
    }

    // As `dr` runs it, with its console events, which is where it is profiled.
    return $this->runner->show(function () use ($command, $input, $output): int {
      $application = $this->getApplication() ?? throw new \LogicException('perfbase:show has no console application.');
      $run = new StringInput($command);
      $run->setInteractive($input->isInteractive() && !$run->hasParameterOption(['--no-interaction', '-n'], TRUE));

      return $application->doRun($run, $output);
    }, $output);
  }

}

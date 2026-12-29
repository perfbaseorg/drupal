<?php

namespace Drupal\perfbase\Drush;

use Drush\Attributes as CLI;
use Drush\Commands\DrushCommands;
use Perfbase\Drupal\Buffer\CommandRunner;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * `drush perfbase:sync`, `perfbase:clear` and `perfbase:show`, Drush 12 and 13.
 *
 * Drush 15 has no commands of its own kind: see src/Command.
 *
 * Not in src/Drush/Commands on purpose: Drush also looks there under every
 * Composer PSR-4 prefix, would expect Perfbase\Drupal\Drush\Commands, and
 * would then fail on every one of its commands.
 */
final class PerfbaseCommands extends DrushCommands {

  private CommandRunner $runner;

  public function __construct(CommandRunner $runner) {
    parent::__construct();
    $this->runner = $runner;
  }

  public static function create(ContainerInterface $container): self {
    $runner = $container->get('perfbase.command_runner');
    if (!$runner instanceof CommandRunner) {
      throw new \RuntimeException('Perfbase services are not available. Run drush updatedb.');
    }

    return new self($runner);
  }

  /**
   * Sends the buffered traces to Perfbase.
   *
   * @param array<string, mixed> $options
   *   The options of the command line.
   */
  #[CLI\Command(name: 'perfbase:sync')]
  #[CLI\Option(name: 'dry-run', description: 'Show what is waiting and send nothing.')]
  #[CLI\Usage(name: 'drush perfbase:sync', description: 'Send what is waiting.')]
  public function sync(array $options = ['dry-run' => FALSE]): int {
    return $this->runner->sync((bool) $options['dry-run'], $this->output());
  }

  /**
   * Prints the newest waiting trace and sends nothing.
   *
   * No `--run` here: Drush commands are not profiled, see `dr perfbase:show`.
   */
  #[CLI\Command(name: 'perfbase:show')]
  #[CLI\Usage(name: 'drush perfbase:show', description: 'Print the newest waiting trace.')]
  public function show(): int {
    return $this->runner->show(NULL, $this->output());
  }

  /**
   * Deletes the buffered traces without sending them.
   *
   * @param array<string, mixed> $options
   *   The options of the command line.
   */
  #[CLI\Command(name: 'perfbase:clear')]
  #[CLI\Option(name: 'force', description: 'Do not ask first.')]
  #[CLI\Usage(name: 'drush perfbase:clear --force', description: 'Delete what is waiting.')]
  public function clear(array $options = ['force' => FALSE]): int {
    return $this->runner->clear(
      (bool) $options['force'],
      fn (string $question): bool => (bool) $this->io()->confirm($question, FALSE),
      $this->output()
    );
  }

}

<?php

namespace Perfbase\Drupal\Runtime;

use Perfbase\SDK\Perfbase;

/**
 * Keeps a finished trace to be sent later.
 */
interface TraceKeeperInterface {

  /**
   * Takes the finished trace from the client and stores it.
   *
   * @return bool
   *   FALSE when traces are sent at once: the trace is left as it was.
   */
  public function keep(Perfbase $client): bool;

}

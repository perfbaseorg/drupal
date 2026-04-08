<?php

namespace Perfbase\Drupal\Runtime;

use Perfbase\SDK\Perfbase;

/**
 *
 */
interface PerfbaseFactoryInterface {

  /**
   *
   */
  public function getClient(): ?Perfbase;

}

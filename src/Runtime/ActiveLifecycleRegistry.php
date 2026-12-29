<?php

namespace Perfbase\Drupal\Runtime;

use Perfbase\Drupal\Lifecycle\AbstractDrupalProfiler;

/**
 *
 */
class ActiveLifecycleRegistry {
  /**
   * Stacks per key: a console command can run another one inside itself.
   *
   * @var array<string, list<AbstractDrupalProfiler>>
   */
  private array $lifecycles = [];

  /**
   *
   */
  public function put(string $key, AbstractDrupalProfiler $lifecycle): void {
    $this->lifecycles[$key][] = $lifecycle;
  }

  /**
   * The innermost lifecycle of the key.
   */
  public function get(string $key): ?AbstractDrupalProfiler {
    $stack = $this->lifecycles[$key] ?? [];

    return $stack === [] ? NULL : $stack[count($stack) - 1];
  }

  /**
   *
   */
  public function pull(string $key): ?AbstractDrupalProfiler {
    $lifecycle = $this->get($key);
    if ($lifecycle !== NULL) {
      array_pop($this->lifecycles[$key]);
    }

    return $lifecycle;
  }

}

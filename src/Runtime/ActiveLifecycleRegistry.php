<?php

namespace Perfbase\Drupal\Runtime;

use Perfbase\Drupal\Lifecycle\AbstractDrupalProfiler;

/**
 *
 */
class ActiveLifecycleRegistry {
  /**
   * @var array<string, AbstractDrupalProfiler> */
  private array $lifecycles = [];

  /**
   *
   */
  public function put(string $key, AbstractDrupalProfiler $lifecycle): void {
    $this->lifecycles[$key] = $lifecycle;
  }

  /**
   *
   */
  public function get(string $key): ?AbstractDrupalProfiler {
    return $this->lifecycles[$key] ?? NULL;
  }

  /**
   *
   */
  public function pull(string $key): ?AbstractDrupalProfiler {
    $lifecycle = $this->get($key);
    unset($this->lifecycles[$key]);

    return $lifecycle;
  }

}

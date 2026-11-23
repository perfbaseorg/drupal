<?php

/**
 * @file
 * Post update functions for the Perfbase module.
 */

use Perfbase\Drupal\Config\ConfigResolver;

/**
 * Replace the legacy default feature flags with the current SDK defaults.
 */
function perfbase_post_update_refresh_default_flags(): void {
  $config = \Drupal::configFactory()->getEditable('perfbase.settings');
  $flags = $config->get('flags');

  if (!is_int($flags) && !(is_string($flags) && ctype_digit($flags))) {
    return;
  }

  $migrated = ConfigResolver::migrateLegacyFlags((int) $flags);
  if ($migrated !== (int) $flags) {
    $config->set('flags', $migrated)->save();
  }
}

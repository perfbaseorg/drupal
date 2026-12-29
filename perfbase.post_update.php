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

/**
 * Move sites that kept the default flags to the new defaults.
 *
 * The list of running programs is no longer recorded unless it is asked for,
 * and the description of the server has a flag of its own.
 */
function perfbase_post_update_default_flags_without_process_list(): void {
  perfbase_post_update_refresh_default_flags();
}

# Changelog

All notable changes to `perfbase/drupal` will be documented in this file.

## 1.6.1 (2026-12-29)

- Supports Drupal 12. With Drush 15, which Drupal 12 needs, use the commands of `dr`: `vendor/bin/dr perfbase:sync`.

## 1.6.0 (2026-12-29)

- Traces can be kept and sent in bulk: set `sending.mode` to `database` or `file`. `sync` stays the default. Run `drush updatedb` after updating.
- New commands `perfbase:sync` and `perfbase:clear`, for `dr` (Drupal 11.5 and newer) and Drush 12 or 13. In the two new modes, cron also sends what is waiting.
- New command `perfbase:show` prints what a trace holds without sending it.
- The list of running programs is no longer recorded by default, and the description of the server has its own flag, `TrackHost`, which is on. A site that kept the old default (`16775265`) gets the new one (`33028193`) with `drush updatedb`; any other value is kept. Requires `perfbase/php-sdk` 1.11.
- New settings `sending.mode`, `sending.every_minutes`, `sending.max_megabytes`, `sending.max_age_hours` and `sending.file.path`.

### Fixed

- The queue worker manager was given the parent service's three arguments twice, so installing the module ended in a `TypeError`.

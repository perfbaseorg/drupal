# Changelog

All notable changes to `perfbase/drupal` will be documented in this file.

## Unreleased

- Traces can be kept and sent in bulk: set `sending.mode` to `database` or `file`. `sync` stays the default. Run `drush updatedb` after updating.
- New commands `perfbase:sync` and `perfbase:clear`, for `dr` (Drupal 11.5 and newer) and Drush 12 or 13. In the two new modes, cron also sends what is waiting.
- New command `perfbase:show` prints what a trace holds without sending it.
- New settings `sending.mode`, `sending.every_minutes`, `sending.max_megabytes`, `sending.max_age_hours` and `sending.file.path`.

### Fixed

- The queue worker manager was given the parent service's three arguments twice, so installing the module ended in a `TypeError`.

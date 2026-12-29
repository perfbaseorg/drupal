# Changelog

All notable changes to `perfbase/drupal` will be documented in this file.

## Unreleased

### Fixed

- The queue worker manager was given the parent service's three arguments twice, so installing the module ended in a `TypeError`.

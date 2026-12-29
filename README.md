<p align="center">
  <a href="https://perfbase.com">
    <img src="https://cdn.perfbase.com/img/logo-full.svg" alt="Perfbase" width="300">
  </a>
</p>

<h3 align="center">Perfbase for Drupal</h3>
<p align="center">
  Drupal integration for <a href="https://perfbase.com">Perfbase</a>.
</p>

<p align="center">
  <a href="https://packagist.org/packages/perfbase/drupal"><img src="https://img.shields.io/packagist/v/perfbase/drupal" alt="Packagist Version"></a>
  <a href="https://github.com/perfbaseorg/drupal/blob/main/LICENSE.txt"><img src="https://img.shields.io/packagist/l/perfbase/drupal" alt="License"></a>
  <a href="https://github.com/perfbaseorg/drupal/actions/workflows/ci.yml"><img src="https://img.shields.io/github/actions/workflow/status/perfbaseorg/drupal/ci.yml?branch=main" alt="CI"></a>
  <img src="https://img.shields.io/badge/php-8.1%2B-blue" alt="PHP Version">
  <img src="https://img.shields.io/badge/drupal-10.3--11.x-blue" alt="Drupal Version">
</p>

This module is a thin adapter over [`perfbase/php-sdk`](https://packagist.org/packages/perfbase/php-sdk). It connects Drupal runtime lifecycles to the Perfbase profiler and ingestion API. The SDK and the extension record the trace; the module decides when it is sent (see [Sending](#sending)).

## What It Supports

This module currently profiles:

- HTTP requests
- Drupal cron runs
- Core Queue API worker execution
- Symfony console commands dispatched through Drupal's event dispatcher (see [Console](#console) for the Drush caveat)

This module does not currently add dedicated support for:

- Messenger workers
- Batch API execution
- Install/update hook specific instrumentation
- Drupal-specific render/entity/cache enrichment beyond what the Perfbase extension already captures

## Requirements

- PHP `>=8.1 <8.7` (Drupal 11 itself requires PHP 8.3+, Drupal 12 PHP 8.5+)
- Drupal `^10.3 || ^11.0 || ^12.0`
- Composer
- Perfbase PHP extension installed and enabled
- A valid Perfbase API key

## Installation

Install the module with Composer:

```bash
composer require perfbase/drupal
```

Enable the module:

```bash
drush en perfbase
```

Or enable it through the Drupal admin UI.

When you update the module, run `drush updatedb`.

## Configuration

The module stores runtime configuration in Drupal config as `perfbase.settings`.

Configuration is resolved in this order:

1. module defaults
2. saved Drupal config
3. `settings.php` overrides

That resolution logic is implemented in [`src/Config/ConfigResolver.php`](./src/Config/ConfigResolver.php).

### Admin UI

The settings form is available at:

```text
/admin/config/development/perfbase
```

The form is implemented in [`src/Form/PerfbaseSettingsForm.php`](./src/Form/PerfbaseSettingsForm.php).

### Minimum Required Settings

At minimum, production installs should set:

- `enabled: true`
- `api_key: <your Perfbase API key>`

Recommended starting values:

- `sample_rate: 0.1`
- `profile_http: true`
- `exclude_admin_routes: true`
- `profile_console: false`
- `profile_cron: true`
- `profile_queue: true`
- `debug: false`
- `log_errors: true`

### `settings.php` Overrides

Use `settings.php` for deployment-time overrides that should win over saved config:

```php
$settings['perfbase'] = [
  'enabled' => TRUE,
  'api_key' => 'pb_live_xxxxx',
  'api_url' => 'https://ingress.perfbase.cloud',
  'sample_rate' => 0.10,
  'exclude_admin_routes' => TRUE,
  'profile_http_status_codes' => [...range(200, 299), ...range(500, 599)],
  'profile_http' => TRUE,
  'profile_console' => FALSE,
  'profile_cron' => TRUE,
  'profile_queue' => TRUE,
  'environment' => 'production',
  'app_version' => '2026.04.08',
];
```

Values set here always win over saved config. The settings form shows them as disabled and leaves them untouched when it saves, so an API key kept in `settings.php` is never copied into stored configuration or into a config export. Remove the override to edit a value through the form.

### Configuration Reference

| Key | Type | Default | Notes |
|---|---|---:|---|
| `enabled` | bool | `false` | Module is effectively disabled until this is `true` and `api_key` is non-empty |
| `debug` | bool | `false` | Re-throws profiler exceptions instead of failing open |
| `log_errors` | bool | `true` | Logs profiler/runtime failures when not in debug mode |
| `api_key` | string | `''` | Required for submission |
| `api_url` | string | `https://ingress.perfbase.cloud` | Override for self-hosted or non-default receiver endpoints |
| `timeout` | int | `10` | Submission timeout in seconds; invalid or non-positive values fall back to `10` |
| `proxy` | string | `''` | Optional outbound proxy URL (`http`, `https`, `socks5`, `socks5h`) |
| `flags` | int | `FeatureFlags::DefaultFlags` (`33028193`) | Perfbase feature flags bitmask; see [Feature Flags](#feature-flags) |
| `sample_rate` | float | `0.1` | Value from `0.0` to `1.0` |
| `exclude_admin_routes` | bool | `true` | Drop traces for routes with Drupal's `_admin_route` option (`/admin/*` paths and entity edit forms) |
| `profile_http_status_codes` | int[] | `200-299, 500-599` | Only HTTP responses with these status codes are submitted; add `404` if you want to keep not-found traces |
| `profile_http` | bool | `true` | Enables HTTP request profiling |
| `profile_console` | bool | `false` | Enables console / Drush profiling |
| `profile_cron` | bool | `true` | Enables cron profiling |
| `profile_queue` | bool | `true` | Enables core Queue API profiling |
| `environment` | string | `''` | Optional environment label |
| `app_version` | string | `''` | Optional application version label |
| `include` | map | `*` per context | Include filters for `http`, `console`, `cron`, and `queue` |
| `exclude` | map | empty per context | Exclude filters for `http`, `console`, `cron`, and `queue` |
| `sending.mode` | string | `sync` | `sync`, `database` or `file`; see [Sending](#sending) |
| `sending.every_minutes` | int | `1` | How much time must pass before cron sends again; `0`: cron sends nothing |
| `sending.max_megabytes` | int | `100` | Largest buffer |
| `sending.max_age_hours` | int | `24` | Oldest trace that is still sent |
| `sending.file.path` | string | `<private files>/perfbase` | Folder of the `file` mode; not in the settings form |

Persisted defaults are defined in [`config/install/perfbase.settings.yml`](./config/install/perfbase.settings.yml), and runtime fallbacks are resolved in [`src/Config/ConfigResolver.php`](./src/Config/ConfigResolver.php).

Values from `settings.php` may be strings (for example read from environment variables): `timeout` and `flags` accept integer strings, and an empty `api_url` or `proxy` falls back to the default / no proxy.

### Feature Flags

`flags` is passed to the SDK and the Perfbase extension. The admin form shows one checkbox per flag. The default is the SDK's `FeatureFlags::DefaultFlags`: every feature except per-function CPU time, memory allocation tracking and the list of running programs.

| Flag | Notes |
|---|---|
| `UsePreciseClock` | Opt-in. High-resolution wall timing on hosts without a fast default clock |
| `TrackCpuTime` | Opt-in. Per-function CPU time (adds a syscall per call) |
| `TrackMemoryAllocation` | Per-function memory allocation |
| `TrackExceptions`, `TrackErrors` | Exception throws and PHP errors/warnings |
| `TrackMagicMethods` | Magic method call counts |
| `TrackFileCompilation`, `TrackOpcache` | `include`/`require` compilation and OPcache statistics |
| `TrackPdo`, `TrackMongodb`, `TrackElasticsearch` | Database and search queries |
| `TrackCaches` | Redis and Memcached |
| `TrackHttp` | Outbound HTTP (cURL, Guzzle) |
| `TrackMail`, `TrackFileOperations`, `TrackStreams`, `TrackProc` | Mail, file I/O, stream errors (PHP 8.6+) and process execution |
| `TrackProcessList` | Opt-in. The names of the programs running on the server |
| `TrackHost` | A description of the server: host name, kernel, processors, memory and disks |

A mask of `0`, or one containing only the opt-in flags, means "every feature except the opt-in flags" plus any opt-in flags set. Any mask containing a regular flag enables exactly those features. Sites still on a default shipped before (`8145` or `16775265`) are moved to the current default by the module's post-updates (`drush updatedb`); any other value is kept.

## Sending

| Mode | What happens | Choose it when |
|---|---|---|
| `sync` (default) | Each trace is sent when its request, cron run, queue item or command ends | You want no setup and can spare the upload time |
| `database` | The trace is saved as one row in `perfbase_traces`, and sent later in bulk | Requests should wait for one database insert, not for an upload, or you have several web servers |
| `file` | The trace is saved as one file, and sent later in bulk | Requests should wait for one local file write only, and you want no database writes |

Choose the mode on the settings form, or in `settings.php`:

```php
$settings['perfbase']['sending']['mode'] = 'database';
```

### Sending what is waiting

Drupal's cron sends the waiting traces. Cron has to run often for that: the automated cron of a new site runs every three hours, and only when somebody visits. Add a line to the crontab of the web server's user:

```cron
# Drupal 11.5 and newer:
* * * * * cd /var/www/example && vendor/bin/dr perfbase:sync --quiet
# Older Drupal, with Drush 12 or 13:
* * * * * cd /var/www/example && vendor/bin/drush perfbase:sync --quiet
```

Running Drupal's cron every minute does it too. If you run `perfbase:sync` yourself, set `sending.every_minutes` to `0` so that cron leaves the sending to you.

- `perfbase:sync --dry-run` shows how much is waiting.
- `perfbase:show` prints the newest waiting trace. See [Show what is sent](#show-what-is-sent).
- `perfbase:clear` deletes what is waiting. It asks first; `--force` does not.
- Before you go back to `sync`, run `perfbase:sync`: in that mode nothing that waits is sent.

Both commands run with Drupal's `dr` (11.5 and newer) or with Drush 12 or 13. Without either, cron still sends.

### The `file` mode

The traces go to `perfbase/` in Drupal's private files folder. Set one up if the site has none:

```php
$settings['file_private_path'] = '../private';
```

Or name a folder of its own with `$settings['perfbase']['sending']['file']['path']`. The folder must be outside the web folder. A folder inside it (also a private files folder under `sites/default/files`) is refused: the log says so, and traces are sent as in `sync`.

- Only the owner can read the folder, so run cron and Drush as the user of your web server.
- With several web servers, each has its own files: each one needs its own crontab line. Drupal's cron runs on one server only and sends that server's files.
- Sites of a multisite must not share a folder. The default is per site.

### Limits

- Buffer full (100 MB): new traces are dropped, with at most one log line per hour. The size is checked about every 10 seconds, so it can run slightly over.
- Trace older than 24 hours: deleted unsent, and the number is logged.
- Ingest unreachable, key refused or monthly limit reached: everything waits for the next run.
- A trace the ingest will never accept (too large or malformed): deleted and logged.
- One upload may take 60 seconds; `timeout` only limits how long connecting may take.
- `perfbase:sync` starts no new upload after 50 seconds, cron after 30. A run that is killed loses nothing; its traces are free again after 2 minutes. A trace the ingest had already accepted may then be sent twice.
- A trace that cannot be saved (database or disk full) is lost and logged. The request is not affected.
- In the `database` mode, a trace saved inside a transaction that is rolled back is gone too.

With `profile_cron` on, a cron run that sends is itself a cron trace, which the next run sends. The `perfbase:` commands are never profiled. `submitTrace()`, when your own code calls it on the SDK client, always sends at once.

## Show what is sent

`perfbase:show` prints a trace in readable form and sends nothing: its attributes, calls, queries, messages and server details.

```bash
vendor/bin/dr perfbase:show --run="cache:rebuild"   # run a command and print its trace (Drupal 11.5 and newer)
vendor/bin/dr perfbase:show                         # the newest trace that waits (database or file)
vendor/bin/drush perfbase:show                      # the same, with Drush 12 or 13
```

`--run` really runs the command. It ignores the sample rate and `profile_console`, but not your `include` and `exclude` lists. It takes `dr` commands only, as Drush commands are not profiled. It needs an extension that has `perfbase_decode()`.

## Filtering

Each supported context has `include` and `exclude` filters:

- `http`
- `console`
- `cron`
- `queue`

Supported filter forms:

- `*` or `.*` for match-all
- `/regex/` expressions
- shell-style glob patterns

Example:

```yaml
include:
  http:
    - 'GET /admin/*'
  console:
    - 'cache:*'
  cron:
    - 'cron.run'
  queue:
    - 'my_worker'

exclude:
  http:
    - 'GET /healthz'
  console:
    - 'list'
```

Matching is implemented in [`src/Support/FilterMatcher.php`](./src/Support/FilterMatcher.php).

## Lifecycle Wiring

### HTTP

HTTP profiling is wired through Symfony kernel events:

- `kernel.request`
- `kernel.response`
- `kernel.exception`
- `kernel.terminate`

The trace starts on `kernel.request` (priority 1000), before routing. Route-based decisions are applied when the request terminates: the admin-route exclusion, include filters (which may name routes), and the status-code allowlist all decide whether the trace is submitted or discarded. Exclude filters that already match the request path skip profiling up front.

Implementation:

- [`src/EventSubscriber/HttpLifecycleSubscriber.php`](./src/EventSubscriber/HttpLifecycleSubscriber.php)
- [`src/Lifecycle/HttpRequestLifecycle.php`](./src/Lifecycle/HttpRequestLifecycle.php)

### Console

Console command profiling subscribes to Symfony console events on Drupal's event dispatcher:

- `console.command`
- `console.error`
- `console.terminate`

Drush dispatches console events through its own event dispatcher, not Drupal's, so Drush commands are not traced as console commands even with `profile_console: true`. Cron and queue work started from Drush (`drush cron`, `drush queue:run`) is still traced by the cron and queue integrations.

Implementation:

- [`src/EventSubscriber/ConsoleLifecycleSubscriber.php`](./src/EventSubscriber/ConsoleLifecycleSubscriber.php)
- [`src/Lifecycle/ConsoleCommandLifecycle.php`](./src/Lifecycle/ConsoleCommandLifecycle.php)

### Cron

Cron profiling is implemented by decorating Drupal’s `cron` service and wrapping `run()`.

Implementation:

- [`src/Runtime/PerfbaseCronDecorator.php`](./src/Runtime/PerfbaseCronDecorator.php)
- [`src/Lifecycle/CronLifecycle.php`](./src/Lifecycle/CronLifecycle.php)

### Queue

Queue profiling is implemented by replacing `plugin.manager.queue_worker` with a Perfbase-aware queue worker manager and wrapping worker instances returned by `createInstance()`.

Implementation:

- [`src/Queue/PerfbaseQueueWorkerManager.php`](./src/Queue/PerfbaseQueueWorkerManager.php)
- [`src/Queue/ProfiledQueueWorker.php`](./src/Queue/ProfiledQueueWorker.php)
- [`src/Lifecycle/QueueItemLifecycle.php`](./src/Lifecycle/QueueItemLifecycle.php)

Queue item exceptions (including `SuspendQueueException` and `RequeueException`) are rethrown unchanged, even in debug mode.

### Nested Contexts

Drupal nests these contexts: automated cron runs during an HTTP request's `kernel.terminate`, and cron processes queue items. Only the outermost context traces; nested work is recorded as part of its trace. For example, queue items processed by `drush cron` are part of the cron trace, while `drush queue:run` produces one trace per queue item.

## Naming and Attributes

The module keeps span names and `action` values low-cardinality. Span names are fixed by lifecycle (`http`, `cli`, `cron`, and `queue`; earlier releases named the console span `artisan`), while the `action` attribute carries the route, command, cron task, or queue worker identity:

- HTTP action is `METHOD route-path` (for example `GET /node/{node}`), falling back to the route name or a normalized path with numeric and UUID segments replaced
- console action uses the command name
- cron action is `cron.run`
- queue action uses the queue worker plugin ID

`http_url` is the full request URL including the query string, passed through the SDK's `UrlSanitizer`: values of credential-looking parameters (`token`, `password`, `api_key`, `signature`, `nonce`, session IDs, `email`, and similar) are replaced with `REDACTED`, and user info and fragments are dropped. The hash in one-time login links (`/user/reset/{uid}/{timestamp}/{hash}`) is also redacted. `action` never contains the query string.

Common attributes include:

- `source`
- `action`
- `environment`
- `app_version`
- `hostname`
- `php_version`

HTTP requests also attach:

- `http_method`
- `http_url`
- `http_status_code`
- `user_ip`
- `user_agent`
- `user_id` for authenticated users (from Drupal's `current_user`)
- `drupal.route_name` when available

Queue traces also attach `queue` (the worker plugin ID); console traces attach `exit_code` and `drupal.command`. Any trace whose work threw attaches `exception` (the class name only, never the message).

By default, traces for Drupal admin routes are discarded. You can disable that with `exclude_admin_routes: false` if you want admin traffic included.

By default, only responses in the configured `profile_http_status_codes` allowlist are submitted. The runtime default is `200-299` plus `500-599`, so 404s are dropped unless you add them explicitly.

Naming logic is implemented in [`src/Support/SpanNaming.php`](./src/Support/SpanNaming.php).

## Runtime Behavior

- The module is fail-open in production mode: profiling and submission errors (including `PerfbaseException` from `submitTrace()`) are caught and never change the response or the application's exception.
- A trace that is filtered out or broken by a profiling error is discarded, so nothing of it reaches the next trace of a long-running process. With `sync` sending, a trace that could not be sent is discarded too; see [Sending](#sending) to keep it and try again.
- Profiling errors are logged when `log_errors` is enabled.
- Debug mode rethrows exceptions so integration issues are visible during development.
- With `sync`, submission goes through the shared SDK. Recording always uses the installed Perfbase PHP extension.

Shared runtime services:

- [`src/Runtime/PerfbaseFactory.php`](./src/Runtime/PerfbaseFactory.php)
- [`src/Runtime/ActiveLifecycleRegistry.php`](./src/Runtime/ActiveLifecycleRegistry.php)
- [`src/Support/ErrorHandler.php`](./src/Support/ErrorHandler.php)

## Production Notes

- Use `settings.php` for API keys and deployment-controlled overrides.
- Keep `debug` disabled in production.
- Start with a conservative `sample_rate` and increase as needed.
- Exclude health checks, noisy admin paths, or high-volume commands if they are not useful to retain.
- If you use a custom receiver, set `api_url` explicitly.

## Validation

Current package validation includes:

- PHPUnit
- PHPStan level 9 with Drupal-aware analysis
- PHPCS with Drupal coding standards
- GitHub Actions on Drupal `10.x` with PHP `8.1`, and Drupal `11.x` with PHP `8.3`, `8.5` and `8.6`
- Non-blocking GitHub Actions rows for the upcoming Drupal `11.5` (PHP `8.3`) and Drupal `12.0` (PHP `8.5` and `8.6`) pre-releases. A failing pre-release row does not fail the workflow.

The current suite focuses on unit coverage plus fixture-backed wiring checks. It is not yet a full booted-Drupal kernel test suite. The buffering tests (`tests/Buffer`) use Drupal's own database, cache and state classes on SQLite; set `PERFBASE_TEST_MYSQL_HOST` or `PERFBASE_TEST_PGSQL_HOST` (database, user and password `perfbase`) to run them against those servers too, and `PERFBASE_TEST_SMALL_DISK` to a file system of a few hundred kB for the full-disk tests. Passing against a pre-release does not by itself declare support for it: the `drupal/core` constraint and `core_version_requirement` are widened only once a release has been checked on a real site.

## Development

Install dependencies:

```bash
composer install
```

Run the full validation stack:

```bash
composer run lint
```

Run individual checks:

```bash
composer run test
composer run phpstan
composer run phpcs
XDEBUG_MODE=coverage vendor/bin/phpunit -c phpunit.xml --coverage-text
```

This package keeps Drupal scaffold output for fixture-based validation under [`tests/fixtures/drupal/web`](./tests/fixtures/drupal/web).

## Documentation

Full documentation is available at [perfbase.com/docs](https://perfbase.com/docs).

- **Docs**: [perfbase.com/docs](https://perfbase.com/docs)
- **Issues**: [github.com/perfbaseorg/drupal/issues](https://github.com/perfbaseorg/drupal/issues)
- **Support**: [support@perfbase.com](mailto:support@perfbase.com)

## License

Apache-2.0. See [LICENSE.txt](LICENSE.txt).

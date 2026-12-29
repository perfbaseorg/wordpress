<p align="center">
  <a href="https://perfbase.com">
    <img src="https://cdn.perfbase.com/img/logo-full.svg" alt="Perfbase" width="300">
  </a>
</p>

<h3 align="center">Perfbase for WordPress</h3>
<p align="center">
  WordPress integration for <a href="https://perfbase.com">Perfbase</a>.
</p>

<p align="center">
  <a href="https://packagist.org/packages/perfbase/wordpress"><img src="https://img.shields.io/packagist/v/perfbase/wordpress" alt="Packagist Version"></a>
  <a href="https://github.com/perfbaseorg/wordpress/blob/main/LICENSE.txt"><img src="https://img.shields.io/packagist/l/perfbase/wordpress" alt="License"></a>
  <a href="https://github.com/perfbaseorg/wordpress/actions/workflows/tests.yml"><img src="https://img.shields.io/github/actions/workflow/status/perfbaseorg/wordpress/tests.yml?branch=main" alt="CI"></a>
  <img src="https://img.shields.io/badge/php-7.4%2B-blue" alt="PHP Version">
  <img src="https://img.shields.io/badge/wordpress-5.3%2B-blue" alt="WordPress Version">
</p>

This plugin is a thin adapter over [`perfbase/php-sdk`](https://packagist.org/packages/perfbase/php-sdk). It detects the current WordPress execution context, starts and stops trace spans through the shared SDK, and adds WordPress-specific metadata along the way.

## What it profiles

- Standard HTTP requests
- WordPress admin requests when enabled
- AJAX requests
- WordPress cron runs
- WP-CLI commands
- Additional WordPress metadata through hook-based attribute collection

## Requirements

- PHP `>=7.4 <8.7`
- WordPress `5.3+` (tested up to 7.1)
- `ext-curl`
- `ext-json`
- `ext-perfbase`

## Installation

### Composer-managed WordPress installs

```bash
composer require perfbase/wordpress:^1.0
```

This is the best fit for Bedrock-style or otherwise Composer-managed WordPress projects.

### WordPress.org, GitHub Releases, or classic WordPress installs

Install the plugin from WordPress.org when available, or upload the `perfbase-<version>.zip` asset from GitHub Releases through the WordPress admin plugin installer.

Do not use GitHub's automatically generated "Source code" archives for a classic WordPress install. Those archives are source snapshots for developers and do not include production Composer dependencies.

For manual source installation:

1. Copy or download this package into `wp-content/plugins/perfbase`
2. Run `composer install --no-dev --optimize-autoloader` inside the plugin directory if you are installing from source
3. Activate the plugin in the WordPress admin

### Install the Perfbase extension

The plugin depends on the native Perfbase PHP extension. Installing that extension requires shell/server access and permission to copy a native extension into PHP's extension directory and add an ini file. Perfbase for WordPress is intended for advanced or server-managed WordPress environments. Many shared hosting and restricted managed WordPress environments do not support custom PHP extensions; in those environments the plugin can be installed, but profiling will not run until the extension is available.

Automated installer for supported server environments:

```bash
bash -c "$(curl -fsSL https://cdn.perfbase.com/install.sh)"
```

The installer performs the same download, checksum, copy, ini-file, and verification steps automatically.

Manual extension installation with `wget`:

Find the PHP major/minor version and CPU architecture:

```bash
php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION.PHP_EOL;'
uname -m
```

Use `amd64` for `x86_64`, and `arm64` for `aarch64` or Apple Silicon. Choose the URL pattern for your server:

Debian/Ubuntu and most glibc Linux distributions:

```bash
wget https://cdn.perfbase.com/extension/latest/perfbase-8.3-linux-amd64-gnu-release.so
wget https://cdn.perfbase.com/extension/latest/perfbase-8.3-linux-amd64-gnu-release.so.sha256sum.txt
sha256sum -c perfbase-8.3-linux-amd64-gnu-release.so.sha256sum.txt
```

Alpine Linux:

```bash
wget https://cdn.perfbase.com/extension/latest/perfbase-8.3-linux-amd64-musl-release.so
wget https://cdn.perfbase.com/extension/latest/perfbase-8.3-linux-amd64-musl-release.so.sha256sum.txt
sha256sum -c perfbase-8.3-linux-amd64-musl-release.so.sha256sum.txt
```

macOS:

```bash
wget https://cdn.perfbase.com/extension/latest/perfbase-8.3-darwin-arm64-release.dylib
wget https://cdn.perfbase.com/extension/latest/perfbase-8.3-darwin-arm64-release.dylib.sha256sum.txt
sha256sum -c perfbase-8.3-darwin-arm64-release.dylib.sha256sum.txt
```

Replace `8.3` with your PHP major/minor version and replace `amd64` with `arm64` when using ARM64 Linux.

Find PHP's extension directory and loaded ini scan directories:

```bash
php -i | grep '^extension_dir'
php --ini
```

Copy the extension binary into PHP's extension directory, then create `perfbase.ini` in one of the loaded ini scan directories:

```ini
extension=perfbase.ext
```

Replace `perfbase.ext` with the downloaded filename, such as `perfbase.so` or `perfbase.dylib`.

Restart PHP-FPM, Apache, Nginx Unit, or any long-lived PHP worker after installing the extension, then verify it:

```bash
php -m | grep perfbase
```

For a specific pinned build instead of the mutable latest build, replace `/extension/latest/` with a versioned path such as `/extension/v123/`.

## Quick start

1. Activate the plugin
2. Go to `Settings -> Perfbase`
3. Add your Perfbase API key
4. Enable profiling
5. Start with a sample rate like `0.1`

If you prefer configuration in code, define the supported constants in `wp-config.php`:

```php
define('PERFBASE_ENABLED', true);
define('PERFBASE_API_KEY', 'your-api-key-here');
define('PERFBASE_SAMPLE_RATE', 0.1);
define('PERFBASE_API_URL', 'https://ingress.perfbase.cloud');
define('PERFBASE_TIMEOUT', 10);
define('PERFBASE_PROXY', '');
// define('PERFBASE_FLAGS', 51200); // optional integer mask (see Feature flags); omit for the defaults
define('PERFBASE_PROFILE_HTTP_STATUS_CODES', '200-299,500-599');
define('PERFBASE_DEBUG', false);
define('PERFBASE_LOG_ERRORS', true);

// Sending (see "Sending" below)
define('PERFBASE_SENDING', 'sync');          // sync, database or file
define('PERFBASE_SENDING_EVERY', 1);         // minutes; 0 = run "wp perfbase sync" yourself
define('PERFBASE_BUFFER_MAX_MB', 100);
define('PERFBASE_BUFFER_MAX_HOURS', 24);
// define('PERFBASE_BUFFER_PATH', '/var/lib/my-site/perfbase'); // needed for "file"

// Trace metadata helpers
define('PERFBASE_ENVIRONMENT', 'production');
define('PERFBASE_APP_VERSION', '1.0.0');
```

## Configuration model

Configuration priority is:

1. Defaults from `ConfigManager`
2. Saved WordPress options (`perfbase_settings`)
3. `wp-config.php` constants for the supported core keys

### Core settings

| Setting | Default | Purpose |
| --- | --- | --- |
| `enabled` | `false` | Global on/off switch |
| `debug` | `false` | Surface profiling failures instead of failing open |
| `log_errors` | `true` | Log profiling failures when debug is off |
| `api_key` | `''` | Perfbase API key |
| `api_url` | `https://ingress.perfbase.cloud` | Receiver base URL |
| `sample_rate` | `0.1` | Sampling rate between `0.0` and `1.0` |
| `timeout` | `10` | Submission timeout in seconds |
| `proxy` | `''` | Optional outbound proxy |
| `sending_mode` | `sync` | `sync`, `database` or `file`, see [Sending](#sending) |
| `sending_every_minutes` | `1` | Minutes between WP-Cron sending runs; `0` for none |
| `buffer_max_megabytes` | `100` | Largest buffer |
| `buffer_max_age_hours` | `24` | Oldest trace that is still sent |
| `buffer_path` | `''` | Folder for `file`, outside the web folder |
| `flags` | `FeatureFlags::DefaultFlags` | Perfbase extension flags |
| `profile_http_status_codes` | `array_merge(range(200, 299), range(500, 599))` | HTTP response codes that should be submitted |

### Context toggles

| Setting | Default | Notes |
| --- | --- | --- |
| `profile_admin` | `false` | Skip admin by default |
| `profile_ajax` | `true` | AJAX requests are profiled by default |
| `profile_cron` | `true` | Cron requests are profiled by default |
| `profile_cli` | `false` | WP-CLI support exists but is off by default |

### Filtering

The runtime filter model uses nested context filters:

```php
[
    'include' => [
        'http' => ['*'],
        'ajax' => ['*'],
        'cron' => ['*'],
        'cli' => ['*'],
    ],
    'exclude' => [
        'http' => [
            '/wp-content/uploads/*',
            '/favicon.ico',
        ],
        'ajax' => [],
        'cron' => [],
        'cli' => [],
    ],
    'exclude_user_agents' => [
        'bot',
        'crawler',
        'spider',
    ],
]
```

`http`, `ajax`, `cron`, and `cli` all support:

- `*` and `.*` wildcard matching
- glob-style patterns through `fnmatch()`
- regex patterns like `/^POST \/wp-admin/`

### Admin UI vs runtime filters

The admin page covers the common operational settings:

- API key
- enable profiling
- sample rate
- API URL
- timeout
- proxy
- profile admin
- profile AJAX
- profile cron
- profile WP-CLI
- HTTP status codes to submit
- feature flags
- HTTP include patterns
- HTTP exclude patterns
- excluded user agents
- sending mode, trace folder and buffer limits

The admin UI writes the same nested `include` / `exclude` structure used by the runtime. It currently exposes the HTTP filter lists directly and preserves any existing AJAX, cron, and CLI filter arrays already present in saved config.

The HTTP status code setting accepts comma-separated values or ranges such as `200-299, 500-599, 404`. The default is `200-299, 500-599`. Leave it empty if you want to drop all HTTP trace submissions.

## Sending

| Sending mode | What happens | Choose it when |
| --- | --- | --- |
| `sync` (default) | Each trace is uploaded when its page load, AJAX call, cron run or command ends | You want no setup and can spare the upload time |
| `database` | The trace is saved as one row; rows are sent together later | Page loads should wait for one database insert, not for an upload, or you have several web servers |
| `file` | The trace is saved as one file; files are sent together later | Page loads should wait for one local file write, and you want as few database writes as possible |

Choose the mode under `Settings -> Perfbase -> Sending`, or with `PERFBASE_SENDING` in `wp-config.php`. Constants win over the settings page.

For `database`, nothing else is needed: the plugin creates its table (`wp_perfbase_traces`, with your table prefix) and removes it when you delete the plugin. If the database user may not create tables, traces are sent at once and the reason is logged.

For `file`, give a folder **outside the web folder**, such as `/var/lib/my-site/perfbase`, as `PERFBASE_BUFFER_PATH` or on the settings page. A folder that a web server could serve is refused, and traces are sent at once until you change it. The plugin makes a folder `site-<id>` inside it that only its owner can read, so give each WordPress install its own folder, and run `wp` as the same user as your web server.

### When saved traces are sent

The plugin adds a WP-Cron event that runs every minute. **WP-Cron runs only when somebody visits the site.** On a quiet site, or to send on time, add a real cron job:

```bash
* * * * * cd /var/www/my-site && wp perfbase sync --quiet
```

If you do, `define('PERFBASE_SENDING_EVERY', 0);` turns the WP-Cron event off.

- **Several web servers with `file`:** each server has its own files, and WP-Cron runs on only one server at a time. Add the cron job on every server.
- **Multisite:** every site has its own settings, table and folder. For a real cron job, run each site: `wp site list --field=url | xargs -I{} wp perfbase sync --url={} --quiet`

WP-CLI commands:

- `wp perfbase sync` sends what is waiting. It exits with `1` when sending failed.
- `wp perfbase sync --dry-run` shows how much is waiting and sends nothing.
- `wp perfbase clear` deletes what is waiting, table and files. It asks first; `--yes` does not.

- `wp perfbase show` prints what a trace holds, see "Show what is sent".

Neither sending nor these commands are profiled.

### Limits

- Buffer full (100 MB): new traces are dropped, with at most one log line per hour. The size is checked about every 10 seconds, so it can run slightly over.
- Trace older than 24 hours: deleted unsent at the next run, and the number is logged.
- Ingest unreachable, key refused or monthly limit reached: everything waits for the next run.
- A trace the ingest will never accept (too large or malformed): deleted and logged.
- Profiling turned off, or no API key: nothing is sent, and what is waiting stays.
- Before you go back to `sync`, run `wp perfbase sync`: traces still waiting are not sent after the change. `wp perfbase clear` deletes them.

## Show what is sent

`wp perfbase show` prints a trace in readable form and sends nothing: its attributes, calls, queries, messages and server details.

```bash
wp perfbase show --run="post list"                  # run a command and print its trace
wp perfbase show                                    # the newest trace that waits (database or file)
```

`--run` really runs the command. It ignores the sample rate, but not `profile_cli` (which must be on) or your `include` and `exclude` lists. It needs an extension that has `perfbase_decode()`.

## Feature flags

The plugin passes SDK feature flags straight through to the Perfbase extension.

The admin UI offers every flag the extension honours: `UsePreciseClock`, `TrackCpuTime`, `TrackMemoryAllocation`, `TrackOpcache`, `TrackExceptions`, `TrackErrors`, `TrackMagicMethods`, `TrackPdo`, `TrackMongodb`, `TrackElasticsearch`, `TrackCaches`, `TrackHttp`, `TrackMail`, `TrackFileCompilation`, `TrackFileOperations`, `TrackStreams` (PHP 8.6+), `TrackProc`, `TrackProcessList` and `TrackHost`. `TrackHost` describes the server: host name, kernel, processors, memory and disks. See the [PHP SDK README](https://github.com/perfbaseorg/php-sdk#available-feature-flags) for details.

- The default is the SDK's `DefaultFlags`: everything except `TrackCpuTime`, `TrackMemoryAllocation` and `TrackProcessList`.
- `0` (nothing checked) uses the extension default: everything except `UsePreciseClock`, `TrackCpuTime` and `TrackProcessList`.
- Any other combination enables exactly the flags selected.

`wp-config.php` runs before the plugin's autoloader, so `PERFBASE_FLAGS` must be an integer there, not a `FeatureFlags::` expression:

```php
// TrackPdo (1 << 11) | TrackCaches (1 << 14) | TrackHttp (1 << 15)
define('PERFBASE_FLAGS', 51200);
```

## How it works

The plugin creates one lifecycle object per request context:

- `HttpRequestLifecycle`
- `AjaxRequestLifecycle`
- `CronLifecycle`
- `CliLifecycle`

At a high level:

1. The plugin boots on `plugins_loaded`
2. It loads config and attempts to create the shared SDK client
3. On `init`, it detects the current context and starts the appropriate lifecycle
4. During the request, lightweight hooks add WordPress-specific attributes
5. On shutdown, HTTP requests are only submitted if their status code is in `profile_http_status_codes`
6. On `shutdown`, the lifecycle stops the span and submits the trace, or saves it for later sending (see [Sending](#sending))

The plugin also adds context through WordPress hooks such as:

- outbound HTTP hooks
- theme and plugin lifecycle hooks
- user, post, comment, REST API, and WooCommerce hooks when available

Cache profiling itself is handled by the native Perfbase extension via feature flags rather than by WordPress cache hooks.

Perfbase can send:

- function call trees, function names, source file paths and line numbers, timing, CPU, memory, and host resource metrics
- host operating system, kernel, hostname, CPU architecture, CPU details, disk capacity details, memory usage, CPU usage, disk I/O, and network I/O samples
- capped process-list snapshots when enabled, containing process ID, executable basename, OS user, CPU usage, memory usage, and process runtime, without command-line arguments
- additional native trace metadata: normalized SQL with literal values replaced by placeholders, and query type; database DSN driver/host/port/database name with credentials and other parameters masked; MongoDB or Elasticsearch query/filter structure with every value masked; Redis or Memcached keys and fields; outbound HTTP URLs with user credentials, query strings and fragments removed; HTTP method/status/timing/byte-count metadata; file paths (credentials and query strings removed) and file operation metadata; mail recipient domain and subject length; the program name and command length of shell/process calls; AWS operation names; OPcache statistics; PHP error or exception samples with stack traces removed and credential-like values masked; compiled file paths; and magic method counts. Function argument values are not captured. These fields depend on enabled extension features, loaded PHP libraries, and which code paths run during the trace
- WordPress request metadata such as action name, HTTP method, request URL including its query string, with the values of credential-looking parameters (such as tokens, passwords, API keys, signatures, nonces, session IDs, email addresses, and password-reset keys and logins) replaced by `REDACTED`, HTTP status code, user IP address, user agent, logged-in user ID when available, hostname, environment, application version, PHP version, WordPress version, and Perfbase plugin version
- WordPress context metadata such as AJAX action, REST route, admin page, post/page identifiers, post type/status, taxonomy context, template and theme information, conditional page type flags, plugin lifecycle context, and WooCommerce page, cart, product, or order context when available
- operational summaries such as memory usage, database query count and timing summaries when available, and sanitized outbound HTTP request metadata when HTTP tracking is enabled

Perfbase does not collect:

- source code
- request bodies, full POST payloads (`$_POST`), arbitrary form fields, or uploaded file contents
- cookie values (`$_COOKIE`) or PHP session data (`$_SESSION`)
- authorization header values
- passwords, API keys, nonces, or session IDs from WordPress request, cookie, or session data
- command-line arguments for process-list snapshots

Feature flags control which of the extra native trace metadata listed under "Perfbase can send" is collected. Review enabled Perfbase extension feature flags before profiling sensitive workloads, especially flags that capture errors, exceptions, database/cache/HTTP/file metadata, mail metadata, process metadata, OPcache metadata, or host resource metadata.

## Request metadata

The plugin keeps action names low-cardinality and redacts sensitive query parameters.

### Core trace attributes

- `action` in the format `GET /path`
- `user_id` when logged in
- `user_ip`
- `user_agent`
- `hostname`
- `environment`
- `app_version`
- `php_version`
- `http_method`
- `http_url`
- `http_status_code`

### WordPress-specific attributes

- `wordpress.version`
- `perfbase.version`
- `wordpress.ajax_action`
- `wordpress.rest_route`
- `wordpress.admin_page`
- template, theme, post, taxonomy, and conditional-tag attributes when available

`http_url` for the inbound WordPress request keeps its query string, because custom endpoints are often identified by it (`?method=example`). Values of credential-looking parameters (`token`, `password`, `api_key`, `signature`, `_wpnonce`, session IDs, `email`, and the password-reset `key` / `login`) are replaced with `REDACTED` by `Perfbase\SDK\Utils\UrlSanitizer`. `action` never includes the query string, and important WordPress query parameters are also broken out into dedicated attributes. Outbound URLs recorded by the extension have their query strings removed.

### Data Perfbase does not collect

Perfbase does not collect:

- source code
- request bodies, full POST payloads (`$_POST`), arbitrary form fields, or uploaded file contents
- cookie values (`$_COOKIE`) or PHP session data (`$_SESSION`)
- authorization header values
- passwords, API keys, nonces, or session IDs from WordPress request, cookie, or session data
- command-line arguments for process-list snapshots

Database metadata added by the WordPress plugin is limited to aggregate query counts and timing information when available. Outbound URLs recorded by the extension have credentials, query strings and fragments removed. The native profiler may capture additional context depending on enabled Perfbase extension feature flags and application code.

## Buffered traces and privacy

With `database` or `file`, traces, with the data listed above, stay on your server until they are sent. They are deleted once sent, or unsent after `buffer_max_age_hours` at the next sending run.

## Example production setup

For a typical production site:

```php
define('PERFBASE_ENABLED', true);
define('PERFBASE_API_KEY', getenv('PERFBASE_API_KEY'));
define('PERFBASE_SAMPLE_RATE', 0.02);
define('PERFBASE_TIMEOUT', 5);
// TrackPdo | TrackCaches | TrackHttp — integers, because wp-config.php
// loads before the plugin's autoloader.
define('PERFBASE_FLAGS', 51200);
```

That gives you low overhead while still capturing a useful stream of production traces.

## Troubleshooting

### The plugin says the extension is unavailable

Check that the extension is loaded:

```bash
php -m | grep perfbase
php --ini
```

If the extension is missing, repeat the manual extension installation steps above or run the automated installer on a supported server:

```bash
bash -c "$(curl -fsSL https://cdn.perfbase.com/install.sh)"
```

### No traces are appearing

With `database` or `file`, run `wp perfbase sync`: it says what stops the sending.

Check these first:

- profiling is enabled
- the API key is present
- the extension is loaded
- the current request type is allowed by your profile toggles
- your sample rate is not set too low
- the request is not blocked by filters or excluded user-agent rules

### High overhead

To reduce overhead:

- lower `sample_rate`
- save traces and send them later (see [Sending](#sending))
- leave `TrackCpuTime`, `TrackMemoryAllocation` and `TrackProcessList` off
- disable other feature flags you do not need
- avoid profiling admin traffic unless you need it
- narrow your include filters

## Development

Useful commands:

```bash
composer test
composer phpstan
composer phpcs:syntax
composer phpcs
composer lint
```

The repository includes unit, integration, and functional tests. `composer phpcs` is the focused WordPress security gate for release checks; use `composer phpcs:syntax` for the lightweight PHP syntax-only check.

## Documentation

Full documentation is available at [perfbase.com/docs](https://perfbase.com/docs).

- **Docs**: [perfbase.com/docs](https://perfbase.com/docs)
- **Issues**: [github.com/perfbaseorg/wordpress/issues](https://github.com/perfbaseorg/wordpress/issues)
- **Support**: [support@perfbase.com](mailto:support@perfbase.com)

## Release packaging

Build the installable release ZIP from a clean checkout by passing the tag or release version:

```bash
bin/build-release-zip v1.2.3
```

The generated ZIP is written to `dist/perfbase-<version>.zip` and includes production Composer dependencies only. Use this same ZIP for GitHub Releases and WordPress.org distribution.

Release checklist:

1. Run `composer test`, `composer phpstan`, `composer phpcs:syntax`, and `composer phpcs`.
2. Tag the release as `v<version>`, for example `v1.2.3`.
3. Push the tag. GitHub Actions builds, verifies, and uploads the installable ZIP to the GitHub Release.
4. Use the same generated package contents for WordPress.org SVN.

To reproduce the tagged package locally:

```bash
bin/build-release-zip v1.2.3
bin/verify-release-zip dist/perfbase-1.2.3.zip v1.2.3
```

`bin/build-wporg-zip` remains available as a compatibility wrapper around `bin/build-release-zip`.

## License

GPL-2.0-or-later. See [LICENSE.txt](LICENSE.txt).

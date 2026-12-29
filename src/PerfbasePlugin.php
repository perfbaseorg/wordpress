<?php
/**
 * Main Perfbase Plugin Class
 *
 * @package Perfbase\WordPress
 */

namespace Perfbase\WordPress;

if (!defined('ABSPATH')) {
    exit;
}

use Perfbase\SDK\Config;
use Perfbase\SDK\Extension\ExtensionInterface;
use Perfbase\SDK\Extension\PerfbaseExtension;
use Perfbase\SDK\FeatureFlags;
use Perfbase\SDK\Perfbase;
use Perfbase\WordPress\Buffer\Sending;
use Perfbase\WordPress\Cli\PerfbaseCommand;
use Perfbase\WordPress\Helpers\ConfigManager;
use Perfbase\WordPress\Helpers\RequestContext;
use Perfbase\WordPress\Lifecycle\AbstractWordPressProfiler;
use Perfbase\WordPress\Lifecycle\AjaxRequestLifecycle;
use Perfbase\WordPress\Lifecycle\CliLifecycle;
use Perfbase\WordPress\Lifecycle\CronLifecycle;
use Perfbase\WordPress\Lifecycle\HttpRequestLifecycle;
use Perfbase\WordPress\Support\ErrorHandler;

/**
 * Main plugin class that orchestrates WordPress integration.
 *
 * This class is the thin adapter layer — it creates lifecycle instances
 * for each request context and delegates profiling to them.
 */
class PerfbasePlugin {
    use ErrorHandler;

    /**
     * Plugin version
     */
    public const VERSION = PERFBASE_PLUGIN_VERSION;

    /**
     * Perfbase SDK instance
     *
     * @var Perfbase|null
     */
    private $perfbase;

    /**
     * Plugin configuration
     *
     * @var array<string, mixed>
     */
    private $config = [];

    /**
     * The active lifecycle instance for the current request.
     *
     * @var AbstractWordPressProfiler|null
     */
    private $active_lifecycle;

    /**
     * Admin interface handler
     *
     * @var PerfbaseAdmin|null
     */
    private $admin;

    /**
     * Profiler instance (WordPress hook-based attribute collection)
     *
     * @var PerfbaseProfiler|null
     */
    private $profiler;

    /**
     * Configuration manager
     *
     * @var ConfigManager
     */
    private $config_manager;

    /**
     * Request context helper
     *
     * @var RequestContext
     */
    private $request_context;

    private ExtensionInterface $extension;

    /**
     * Constructor with dependency injection
     *
     * @param ConfigManager|null $config_manager
     * @param RequestContext|null $request_context
     * @param ExtensionInterface|null $extension
     */
    public function __construct(
        ?ConfigManager $config_manager = null,
        ?RequestContext $request_context = null,
        ?ExtensionInterface $extension = null
    ) {
        $this->config_manager = $config_manager ?? new ConfigManager();
        $this->request_context = $request_context ?? new RequestContext();
        $this->extension = $extension ?? new PerfbaseExtension();
    }

    /**
     * Initialize the plugin
     *
     * @return void
     */
    public function init(): void
    {
        $this->load_config();
        $this->init_admin();
        $this->init_sending();

        if (!$this->is_enabled()) {
            return;
        }

        $this->init_perfbase_sdk();
        $this->init_profiler();
        $this->register_hooks();
    }

    /**
     * Load plugin configuration
     *
     * @return void
     */
    private function load_config(): void
    {
        $this->config = $this->config_manager->getConfig();
    }

    /**
     * Check if profiling is enabled
     *
     * @return bool
     */
    private function is_enabled(): bool
    {
        return $this->config_manager->isEnabled($this->config);
    }

    /**
     * Initialize the Perfbase SDK.
     *
     * Degrades gracefully if the extension is unavailable.
     *
     * @return void
     */
    private function init_perfbase_sdk(): void
    {
        try {
            $config = Config::fromArray([
                'api_key' => $this->config['api_key'],
                'api_url' => $this->config['api_url'],
                'flags' => (int) $this->config['flags'],
                'timeout' => (int) $this->config['timeout'],
                'proxy' => $this->config['proxy'] ?: null,
            ]);

            $this->perfbase = new Perfbase($config, $this->extension);
        } catch (\Exception $e) {
            // $this->perfbase remains null — lifecycle classes check for it.
            $this->handleProfilingError($e, $this->config, 'sdk_init');
        }
    }

    /**
     * Buffered sending: the WP-Cron event and the WP-CLI commands.
     *
     * @return void
     */
    private function init_sending(): void
    {
        $sending = new Sending($this);
        $sending->register();

        if (defined('WP_CLI') && WP_CLI && class_exists('WP_CLI')) {
            \WP_CLI::add_command('perfbase', new PerfbaseCommand($this, $sending));
        }
    }

    /**
     * Drop the trace of the current request: it will be neither sent nor stored.
     *
     * @return void
     */
    public function discard_trace(): void
    {
        if ($this->active_lifecycle) {
            $this->active_lifecycle->discard();
            $this->active_lifecycle = null;
        }
    }

    /**
     * Profile a command that `wp perfbase show` is about to run, in place of
     * the request's own trace. on_shutdown() finishes it, also when the command
     * ends the process.
     *
     * @internal
     * @return void
     */
    public function record_command(CliLifecycle $lifecycle): void
    {
        $this->discard_trace();

        $lifecycle->record();
        $lifecycle->setExtension($this->extension);
        $lifecycle->startProfiling();
        $this->active_lifecycle = $lifecycle;
    }

    /**
     * Initialize admin interface
     *
     * @return void
     */
    private function init_admin(): void
    {
        if (is_admin()) {
            $this->admin = new PerfbaseAdmin($this);
        }
    }

    /**
     * Initialize profiler (WordPress hook-based attribute collection)
     *
     * @return void
     */
    private function init_profiler(): void
    {
        $this->profiler = new PerfbaseProfiler($this);
    }

    /**
     * Register WordPress hooks for profiling lifecycle.
     *
     * Context detection happens in on_init() — we register one entry point
     * and detect AJAX/cron/CLI there, rather than relying on wildcard hooks
     * that WordPress does not support.
     *
     * @return void
     */
    private function register_hooks(): void
    {
        // Single entry point — detects context and creates the right lifecycle
        add_action('init', [$this, 'on_init'], -999);
        add_action('template_redirect', [$this, 'on_template_redirect']);
        add_action('shutdown', [$this, 'on_shutdown'], 999);

        // Attribute collection hooks (lightweight, set directly on SDK)
        add_filter('pre_http_request', [$this, 'on_http_request'], 10, 3);
    }

    // ------------------------------------------------------------------
    // Hook handlers — create and manage lifecycle instances
    // ------------------------------------------------------------------

    /**
     * Main profiling entry point (init hook, priority -999).
     *
     * Detects the request context and creates the appropriate lifecycle.
     * WordPress doesn't support wildcard hook registration, so we detect
     * AJAX/cron/CLI here rather than registering separate hooks.
     *
     * @return void
     */
    public function on_init(): void
    {
        $lifecycle = $this->createLifecycleForContext();
        if ($lifecycle === null) {
            return;
        }

        $lifecycle->setExtension($this->extension);
        $lifecycle->startProfiling();
        $this->active_lifecycle = $lifecycle;
    }

    /**
     * Add WordPress template/theme context (template_redirect hook).
     *
     * @return void
     */
    public function on_template_redirect(): void
    {
        if ($this->active_lifecycle instanceof HttpRequestLifecycle) {
            $this->active_lifecycle->addWordPressContext();
        }
    }

    /**
     * Finish profiling and submit (shutdown hook, priority 999).
     *
     * @return void
     */
    public function on_shutdown(): void
    {
        if (!$this->active_lifecycle) {
            return;
        }

        try {
            if (method_exists($this->active_lifecycle, 'addFinalAttributes')) {
                $this->active_lifecycle->addFinalAttributes();
            }

            $this->active_lifecycle->stopProfiling();
        } catch (\Throwable $e) {
            // stopProfiling() may not have been reached.
            $this->active_lifecycle->discard();
            $this->handleProfilingError($e, $this->config, 'shutdown');
        }

        $this->active_lifecycle = null;
    }

    /**
     * Detect the current WordPress context and create the appropriate lifecycle.
     *
     * @return AbstractWordPressProfiler|null Null when the context is not profiled
     */
    private function createLifecycleForContext(): ?AbstractWordPressProfiler
    {
        if (defined('WP_CLI') && WP_CLI && empty($this->config['profile_cli'])) {
            return null;
        }

        // A cron run for sending alone would leave a new trace to send, every time.
        if (
            ((defined('DOING_CRON') && DOING_CRON) || (defined('WP_CLI') && WP_CLI && $this->isCliCronRun()))
            && Sending::onlySendingIsDue()
        ) {
            return null;
        }

        // AJAX requests (detected via DOING_AJAX constant)
        if (defined('DOING_AJAX') && DOING_AJAX && !empty($this->config['profile_ajax'])) {
            return new AjaxRequestLifecycle($this->getAjaxActionName(), $this, $this->request_context);
        }

        // Cron requests (detected via DOING_CRON constant)
        if (defined('DOING_CRON') && DOING_CRON && !empty($this->config['profile_cron'])) {
            return new CronLifecycle($this);
        }

        // WP-CLI requests (detected via WP_CLI constant)
        if (defined('WP_CLI') && WP_CLI && !empty($this->config['profile_cli'])) {
            return new CliLifecycle($this->getCliCommandName(), $this);
        }

        // A cron or AJAX run whose toggle is off is not an ordinary page view
        // either: handing it to the HTTP lifecycle would profile it regardless.
        if ((defined('DOING_CRON') && DOING_CRON) || (defined('DOING_AJAX') && DOING_AJAX)) {
            return null;
        }

        // Default: standard HTTP request
        return new HttpRequestLifecycle($this, $this->request_context);
    }

    /**
     * Read the AJAX action name for low-cardinality trace grouping.
     *
     * @return string
     */
    private function getAjaxActionName(): string
    {
        // Read POST first, then GET — never $_REQUEST (which also folds in
        // $_COOKIE). The action label is read-only trace metadata and is
        // sanitized via sanitize_key() below.
        // phpcs:disable WordPress.Security.NonceVerification.Missing,WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only trace label, sanitized below.
        if (isset($_POST['action']) && is_scalar($_POST['action'])) {
            $action = wp_unslash((string) $_POST['action']);
        } elseif (isset($_GET['action']) && is_scalar($_GET['action'])) {
            $action = wp_unslash((string) $_GET['action']);
        } else {
            $action = 'unknown';
        }
        // phpcs:enable WordPress.Security.NonceVerification.Missing,WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

        return sanitize_key((string) $action) ?: 'unknown';
    }

    /**
     * Whether this is `wp cron ...`, also with options before the command.
     *
     * @return bool
     */
    private function isCliCronRun(): bool
    {
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Only compared with a fixed word.
        $arguments = isset($_SERVER['argv']) && is_array($_SERVER['argv']) ? $_SERVER['argv'] : [];

        return in_array('cron', $arguments, true);
    }

    /**
     * Read the WP-CLI command name for trace grouping.
     *
     * @return string
     */
    private function getCliCommandName(): string
    {
        if (!isset($_SERVER['argv'][1]) || !is_scalar($_SERVER['argv'][1])) {
            return 'unknown';
        }

        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized immediately below after unslashing.
        $command = wp_unslash((string) $_SERVER['argv'][1]);
        $command = sanitize_text_field($command);

        return $command !== '' ? substr($command, 0, 128) : 'unknown';
    }

    // ------------------------------------------------------------------
    // Attribute collection hooks (lightweight — set on SDK directly)
    // ------------------------------------------------------------------

    /**
     * Profile HTTP request.
     *
     * @param mixed $preempt
     * @param mixed $args
     * @param string $url
     * @return mixed
     */
    public function on_http_request($preempt, $args, string $url)
    {
        if ($this->perfbase && $this->isFeatureEnabled(FeatureFlags::TrackHttp)) {
            $sanitizedUrl = $this->sanitizeExternalUrl($url);
            if ($sanitizedUrl !== null) {
                $this->perfbase->setAttribute('http.external_request', $sanitizedUrl);
            }
        }
        return $preempt;
    }

    /**
     * Whether a regular (non opt-in) feature is active under the configured mask.
     *
     * Mirrors the extension: a mask with no regular flags (0, or only the
     * opt-in UsePreciseClock / TrackCpuTime / TrackProcessList) means the default feature set,
     * which contains every regular flag; otherwise the mask is exact.
     *
     * @param int $flag
     * @return bool
     */
    private function isFeatureEnabled(int $flag): bool
    {
        $flags = (int) ($this->config['flags'] ?? 0);
        $optIn = FeatureFlags::UsePreciseClock | FeatureFlags::TrackCpuTime | FeatureFlags::TrackProcessList;
        $regularFlags = $flags & ~$optIn;

        return $regularFlags === 0 || ($flags & $flag) !== 0;
    }

    /**
     * Sanitize an outbound URL to scheme + host + path only.
     *
     * @param string $url
     * @return string|null
     */
    private function sanitizeExternalUrl(string $url): ?string
    {
        $parts = wp_parse_url($url);
        if (!is_array($parts) || empty($parts['host'])) {
            return null;
        }

        $scheme = isset($parts['scheme']) && is_string($parts['scheme']) ? $parts['scheme'] : 'http';
        $host = is_string($parts['host']) ? $parts['host'] : '';
        $path = isset($parts['path']) && is_string($parts['path']) ? $parts['path'] : '/';

        if ($host === '') {
            return null;
        }

        $sanitized = sprintf('%s://%s%s', $scheme, $host, $path);

        if (isset($parts['port']) && is_int($parts['port'])) {
            $sanitized = sprintf('%s://%s:%d%s', $scheme, $host, $parts['port'], $path);
        }

        return $sanitized;
    }

    // ------------------------------------------------------------------
    // Getters and setters
    // ------------------------------------------------------------------

    /**
     * Get plugin configuration
     *
     * @return array<string, mixed>
     */
    public function get_config(): array
    {
        return $this->config;
    }

    /**
     * Get Perfbase SDK instance
     *
     * @return Perfbase|null
     */
    public function get_perfbase(): ?Perfbase
    {
        return $this->perfbase;
    }

    /**
     * Get the active lifecycle instance (for testing).
     *
     * @return AbstractWordPressProfiler|null
     */
    public function get_active_lifecycle(): ?AbstractWordPressProfiler
    {
        return $this->active_lifecycle;
    }

    /**
     * Update plugin configuration
     *
     * @param array<string, mixed> $new_config
     * @return bool
     */
    public function update_config(array $new_config): bool
    {
        $this->config = array_merge($this->config, $new_config);
        return $this->config_manager->updateConfig($this->config);
    }
}

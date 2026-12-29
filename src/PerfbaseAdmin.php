<?php
/**
 * Perfbase Admin Interface
 *
 * @package Perfbase\WordPress
 */

namespace Perfbase\WordPress;

if (!defined('ABSPATH')) {
    exit;
}

use Perfbase\SDK\FeatureFlags;
use Perfbase\WordPress\Buffer\FileBuffer;
use Perfbase\WordPress\Buffer\TraceBuffer;
use Perfbase\WordPress\Helpers\ConfigManager;

/**
 * Admin interface for Perfbase plugin
 */
class PerfbaseAdmin {

    /**
     * Plugin instance
     *
     * @var PerfbasePlugin
     */
    private $plugin;

    /**
     * Constructor
     *
     * @param PerfbasePlugin $plugin
     */
    public function __construct(PerfbasePlugin $plugin) {
        $this->plugin = $plugin;
        $this->init();
    }

    /**
     * Initialize admin interface
     *
     * @return void
     */
    private function init() {
        add_action('admin_menu', [$this, 'add_admin_menu']);
        add_action('admin_init', [$this, 'register_settings']);
        add_action('admin_init', [$this, 'register_privacy_policy_content']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_admin_scripts']);
        add_filter('plugin_action_links_' . plugin_basename(PERFBASE_PLUGIN_FILE), [$this, 'add_plugin_action_links']);
    }

    /**
     * Register suggested privacy policy text with WordPress.
     *
     * @return void
     */
    public function register_privacy_policy_content() {
        if (!function_exists('wp_add_privacy_policy_content')) {
            return;
        }

        $config = $this->plugin->get_config();
        $api_url = !empty($config['api_url']) ? (string) $config['api_url'] : 'https://ingress.perfbase.cloud';

        $content = sprintf(
            /* translators: %s: configured Perfbase API endpoint URL. */
            __(
                'Perfbase is an external application performance monitoring service. When a Perfbase API key is configured and profiling is enabled, this site may send profiling traces to the configured Perfbase API endpoint, currently %s. Perfbase can send function call trees, function names, source file paths and line numbers, timing, memory, CPU and host resource metrics, runtime error or exception context, inbound WordPress request URLs without query strings, user IP address, user agent, logged-in user ID when available, hostname, environment, application version, PHP version, HTTP method, HTTP status code, and WordPress request context metadata. Depending on enabled extension features, loaded PHP libraries, and which code paths run during the trace, traces may also include normalized SQL query text, database connection metadata, MongoDB or Elasticsearch query/filter summaries, Redis or Memcached keys and fields, HTTP URL or URI metadata that may include query strings, file paths, mail recipient and subject metadata, shell/process command strings, AWS operation names, OPcache and JIT statistics, PHP error or exception samples, compiled file paths, magic method counts, process-list snapshots, and truncated function argument values if argument capture is separately configured. Perfbase does not collect source code, request bodies, full POST payloads or arbitrary form fields, uploaded file contents, cookie values, PHP session data, authorization header values, passwords, API keys, nonces, or session IDs from WordPress request, cookie, or session data, or command-line arguments for process-list snapshots. Administrators should review enabled feature flags before profiling sensitive workloads. Perfbase does not submit profiling traces when the API key is missing or profiling is disabled.',
                'perfbase'
            ),
            '<code>' . esc_url($api_url) . '</code>'
        );

        if (TraceBuffer::mode($config) !== 'sync') {
            $content .= "\n\n" . sprintf(
                /* translators: %d: number of hours. */
                __('Traces are first kept on this server, in its database or in a folder outside the web folder, and are deleted once sent. Traces older than %d hours are deleted without being sent.', 'perfbase'),
                (int) ($config['buffer_max_age_hours'] ?? 24)
            );
        }

        wp_add_privacy_policy_content(
            __('Perfbase', 'perfbase'),
            wp_kses_post(wpautop($content))
        );
    }

    /**
     * Add admin menu
     *
     * @return void
     */
    public function add_admin_menu() {
        add_options_page(
            __('Perfbase Settings', 'perfbase'),
            __('Perfbase', 'perfbase'),
            'manage_options',
            'perfbase-settings',
            [$this, 'render_settings_page']
        );
    }

    /**
     * Register settings
     *
     * @return void
     */
    public function register_settings() {
        register_setting('perfbase_settings', 'perfbase_settings', [
            'sanitize_callback' => [$this, 'sanitize_settings'],
        ]);

        // General settings section
        add_settings_section(
            'perfbase_general',
            __('General Settings', 'perfbase'),
            [$this, 'render_general_section'],
            'perfbase-settings'
        );

        // API Configuration
        add_settings_field(
            'api_key',
            __('API Key', 'perfbase'),
            [$this, 'render_api_key_field'],
            'perfbase-settings',
            'perfbase_general'
        );

        add_settings_field(
            'enabled',
            __('Enable Profiling', 'perfbase'),
            [$this, 'render_enabled_field'],
            'perfbase-settings',
            'perfbase_general'
        );

        add_settings_field(
            'sample_rate',
            __('Sample Rate', 'perfbase'),
            [$this, 'render_sample_rate_field'],
            'perfbase-settings',
            'perfbase_general'
        );

        // Advanced settings section
        add_settings_section(
            'perfbase_advanced',
            __('Advanced Settings', 'perfbase'),
            [$this, 'render_advanced_section'],
            'perfbase-settings'
        );

        add_settings_field(
            'api_url',
            __('API URL', 'perfbase'),
            [$this, 'render_api_url_field'],
            'perfbase-settings',
            'perfbase_advanced'
        );

        add_settings_field(
            'timeout',
            __('Timeout (seconds)', 'perfbase'),
            [$this, 'render_timeout_field'],
            'perfbase-settings',
            'perfbase_advanced'
        );

        add_settings_field(
            'proxy',
            __('Proxy Server', 'perfbase'),
            [$this, 'render_proxy_field'],
            'perfbase-settings',
            'perfbase_advanced'
        );

        add_settings_section(
            'perfbase_sending',
            __('Sending', 'perfbase'),
            '__return_false',
            'perfbase-settings'
        );
        foreach ($this->sendingFields() as $key => $field) {
            add_settings_field($key, $field['label'], $field['render'], 'perfbase-settings', 'perfbase_sending');
        }

        // Profiling options section
        add_settings_section(
            'perfbase_profiling',
            __('Profiling Options', 'perfbase'),
            [$this, 'render_profiling_section'],
            'perfbase-settings'
        );

        add_settings_field(
            'profile_admin',
            __('Profile Admin Area', 'perfbase'),
            [$this, 'render_profile_admin_field'],
            'perfbase-settings',
            'perfbase_profiling'
        );

        add_settings_field(
            'profile_ajax',
            __('Profile AJAX Requests', 'perfbase'),
            [$this, 'render_profile_ajax_field'],
            'perfbase-settings',
            'perfbase_profiling'
        );

        add_settings_field(
            'profile_cron',
            __('Profile Cron Jobs', 'perfbase'),
            [$this, 'render_profile_cron_field'],
            'perfbase-settings',
            'perfbase_profiling'
        );

        add_settings_field(
            'profile_cli',
            __('Profile WP-CLI Commands', 'perfbase'),
            [$this, 'render_profile_cli_field'],
            'perfbase-settings',
            'perfbase_profiling'
        );

        add_settings_field(
            'profile_http_status_codes',
            __('Profile HTTP Status Codes', 'perfbase'),
            [$this, 'render_profile_http_status_codes_field'],
            'perfbase-settings',
            'perfbase_profiling'
        );

        add_settings_field(
            'flags',
            __('Feature Flags', 'perfbase'),
            [$this, 'render_flags_field'],
            'perfbase-settings',
            'perfbase_profiling'
        );

        // Exclusions section
        add_settings_section(
            'perfbase_exclusions',
            __('Exclusions', 'perfbase'),
            [$this, 'render_exclusions_section'],
            'perfbase-settings'
        );

        add_settings_field(
            'include_http',
            __('Included HTTP Paths', 'perfbase'),
            [$this, 'render_include_http_field'],
            'perfbase-settings',
            'perfbase_exclusions'
        );

        add_settings_field(
            'exclude_http',
            __('Excluded HTTP Paths', 'perfbase'),
            [$this, 'render_exclude_http_field'],
            'perfbase-settings',
            'perfbase_exclusions'
        );

        add_settings_field(
            'exclude_user_agents',
            __('Excluded User Agents', 'perfbase'),
            [$this, 'render_exclude_user_agents_field'],
            'perfbase-settings',
            'perfbase_exclusions'
        );
    }

    /**
     * Enqueue admin scripts
     *
     * @param string $hook
     * @return void
     */
    public function enqueue_admin_scripts($hook) {
        if ($hook !== 'settings_page_perfbase-settings') {
            return;
        }

        wp_enqueue_style(
            'perfbase-admin',
            PERFBASE_PLUGIN_URL . 'assets/admin.css',
            [],
            PERFBASE_PLUGIN_VERSION
        );

        wp_enqueue_script(
            'perfbase-admin',
            PERFBASE_PLUGIN_URL . 'assets/admin.js',
            ['jquery'],
            PERFBASE_PLUGIN_VERSION,
            true
        );
    }

    /**
     * Add plugin action links
     *
     * @param array $links
     * @return array
     */
    public function add_plugin_action_links($links) {
        $settings_link = sprintf(
            '<a href="%s">%s</a>',
            admin_url('options-general.php?page=perfbase-settings'),
            __('Settings', 'perfbase')
        );

        array_unshift($links, $settings_link);
        return $links;
    }

    /**
     * Render settings page
     *
     * @return void
     */
    public function render_settings_page() {
        if (!current_user_can('manage_options')) {
            return;
        }

        $config = $this->plugin->get_config();
        $perfbase = $this->plugin->get_perfbase();
        $extension_available = $perfbase ? $perfbase->isExtensionAvailable() : false;
        $extension_version = $extension_available ? $this->get_extension_version() : null;
        $extension_available = $extension_available && $extension_version !== null;
        $extension_label = $this->format_extension_status($extension_available, $extension_version);
        $status = $this->get_status_details($config, $extension_available);
        $sample_rate = isset($config['sample_rate']) ? (float) $config['sample_rate'] : 0.1;
        $sample_percentage = (int) round(max(0.0, min(1.0, $sample_rate)) * 100);

        ?>
        <div class="wrap perfbase-admin-page">
            <form action="options.php" method="post" class="perfbase-settings-form">
                <?php settings_fields('perfbase_settings'); ?>

                <div class="perfbase-hero">
                    <div class="perfbase-brand">
                        <img
                            class="perfbase-logo-image"
                            src="<?php echo esc_url(PERFBASE_PLUGIN_URL . 'assets/logo-full.svg'); ?>"
                            alt="<?php esc_attr_e('Perfbase', 'perfbase'); ?>"
                        />
                        <div>
                            <h1><?php esc_html_e('WordPress Settings', 'perfbase'); ?></h1>
                            <p><?php esc_html_e('Configure Perfbase profiling for this site.', 'perfbase'); ?></p>
                        </div>
                    </div>
                    <div class="perfbase-hero-actions">
                        <?php $this->render_status_badge($status['tone'], $status['label']); ?>
                        <button
                            type="button"
                            class="button perfbase-advanced-toggle"
                            aria-expanded="false"
                            aria-controls="perfbase-advanced-options"
                            data-show-label="<?php echo esc_attr(__('Show advanced options', 'perfbase')); ?>"
                            data-hide-label="<?php echo esc_attr(__('Hide advanced options', 'perfbase')); ?>"
                        >
                            <?php esc_html_e('Show advanced options', 'perfbase'); ?>
                        </button>
                        <button type="submit" class="button button-primary perfbase-save-button">
                            <?php esc_html_e('Save Changes', 'perfbase'); ?>
                        </button>
                    </div>
                </div>

                <hr class="wp-header-end" />

                <div class="perfbase-notice-slot" aria-live="polite"></div>

                <div class="perfbase-summary" aria-label="<?php echo esc_attr(__('Perfbase status summary', 'perfbase')); ?>">
                    <div class="perfbase-summary-item">
                        <span><?php esc_html_e('Profiling', 'perfbase'); ?></span>
                        <strong><?php echo esc_html($status['label']); ?></strong>
                    </div>
                    <div class="perfbase-summary-item">
                        <span><?php esc_html_e('Sample rate', 'perfbase'); ?></span>
                        <strong><?php echo esc_html(sprintf('%d%%', $sample_percentage)); ?></strong>
                    </div>
                    <div class="perfbase-summary-item">
                        <span><?php esc_html_e('Extension', 'perfbase'); ?></span>
                        <strong><?php echo esc_html($extension_label); ?></strong>
                    </div>
                    <div class="perfbase-summary-item">
                        <span><?php esc_html_e('Plugin version', 'perfbase'); ?></span>
                        <strong><?php echo esc_html(PERFBASE_PLUGIN_VERSION); ?></strong>
                    </div>
                </div>

                <?php if (!$extension_available): ?>
                <div class="notice notice-warning">
                    <p>
                        <strong><?php esc_html_e('Warning:', 'perfbase'); ?></strong>
                        <?php esc_html_e('The Perfbase PHP extension is not installed or not available. Profiling will not work without it.', 'perfbase'); ?>
                    </p>
                </div>
                <?php endif; ?>

                <div class="perfbase-card-grid perfbase-primary-grid">
                    <section class="perfbase-card perfbase-card-connection">
                        <?php $this->render_card_header(__('Connection', 'perfbase'), __('Connect this site to the Perfbase ingest endpoint.', 'perfbase')); ?>
                        <div class="perfbase-field-grid">
                            <?php $this->render_setting_field('perfbase-api-key', __('API Key', 'perfbase'), [$this, 'render_api_key_field'], 'perfbase-field-wide'); ?>
                        </div>
                    </section>

                    <section class="perfbase-card perfbase-card-basic-profiling">
                        <?php $this->render_card_header(__('Profiling', 'perfbase'), __('Control whether this site sends request traces.', 'perfbase')); ?>
                        <div class="perfbase-field-grid">
                            <?php $this->render_setting_field('perfbase-enabled', __('Enable Profiling', 'perfbase'), [$this, 'render_enabled_field']); ?>
                            <?php $this->render_setting_field('perfbase-sample-rate', __('Sample Rate', 'perfbase'), [$this, 'render_sample_rate_field']); ?>
                        </div>
                    </section>

                    <section class="perfbase-card perfbase-card-full perfbase-card-sending">
                        <?php $this->render_card_header(__('Sending', 'perfbase'), __('Choose when traces leave this server.', 'perfbase')); ?>
                        <div class="perfbase-field-grid">
                            <?php foreach ($this->sendingFields() as $key => $field) : ?>
                                <?php $this->render_setting_field('perfbase-' . str_replace('_', '-', $key), $field['label'], $field['render'], $field['class']); ?>
                            <?php endforeach; ?>
                        </div>
                        <?php $this->render_sending_status($config); ?>
                    </section>

                </div>

                <div id="perfbase-advanced-options" class="perfbase-advanced-options">
                    <div class="perfbase-advanced-heading">
                        <h2><?php esc_html_e('Advanced Options', 'perfbase'); ?></h2>
                        <p><?php esc_html_e('Fine-tune collection, filtering, and runtime diagnostics.', 'perfbase'); ?></p>
                    </div>

                    <div class="perfbase-card-grid">
                        <section class="perfbase-card perfbase-card-connection-advanced">
                            <?php $this->render_card_header(__('Connection Details', 'perfbase'), __('Override the ingest endpoint or network transport.', 'perfbase')); ?>
                            <div class="perfbase-field-grid">
                                <?php $this->render_setting_field('perfbase-api-url', __('API URL', 'perfbase'), [$this, 'render_api_url_field']); ?>
                                <?php $this->render_setting_field('perfbase-timeout', __('Timeout', 'perfbase'), [$this, 'render_timeout_field']); ?>
                                <?php $this->render_setting_field('perfbase-proxy', __('Proxy Server', 'perfbase'), [$this, 'render_proxy_field'], 'perfbase-field-wide'); ?>
                            </div>
                        </section>

                        <section class="perfbase-card perfbase-card-sampling">
                            <?php $this->render_card_header(__('Status Filtering', 'perfbase'), __('Limit which HTTP responses are submitted.', 'perfbase')); ?>
                            <div class="perfbase-field-grid">
                                <?php $this->render_setting_field('perfbase-http-status-codes', __('HTTP Status Codes', 'perfbase'), [$this, 'render_profile_http_status_codes_field'], 'perfbase-field-wide'); ?>
                            </div>
                        </section>

                        <section class="perfbase-card perfbase-profiling-card">
                            <?php $this->render_card_header(__('Profiling Coverage', 'perfbase'), __('Choose which WordPress execution contexts can be profiled.', 'perfbase')); ?>
                            <div class="perfbase-toggle-grid">
                                <?php $this->render_setting_field('perfbase-profile-admin', __('Admin Area', 'perfbase'), [$this, 'render_profile_admin_field']); ?>
                                <?php $this->render_setting_field('perfbase-profile-ajax', __('AJAX Requests', 'perfbase'), [$this, 'render_profile_ajax_field']); ?>
                                <?php $this->render_setting_field('perfbase-profile-cron', __('Cron Jobs', 'perfbase'), [$this, 'render_profile_cron_field']); ?>
                                <?php $this->render_setting_field('perfbase-profile-cli', __('WP-CLI Commands', 'perfbase'), [$this, 'render_profile_cli_field']); ?>
                            </div>
                        </section>

                        <section class="perfbase-card perfbase-card-full perfbase-flags">
                            <?php $this->render_card_header(__('Feature Flags', 'perfbase'), __('Select the profiler capabilities to enable during collection.', 'perfbase')); ?>
                            <?php $this->render_flags_field(); ?>
                        </section>

                        <section class="perfbase-card perfbase-card-full">
                            <?php $this->render_card_header(__('Exclusions', 'perfbase'), __('Keep noisy or low-value traffic out of profiling.', 'perfbase')); ?>
                            <div class="perfbase-textarea-grid">
                                <?php $this->render_setting_field('perfbase-include-http', __('Included HTTP Paths', 'perfbase'), [$this, 'render_include_http_field']); ?>
                                <?php $this->render_setting_field('perfbase-exclude-http', __('Excluded HTTP Paths', 'perfbase'), [$this, 'render_exclude_http_field']); ?>
                                <?php $this->render_setting_field('perfbase-exclude-user-agents', __('Excluded User Agents', 'perfbase'), [$this, 'render_exclude_user_agents_field'], 'perfbase-field-wide'); ?>
                            </div>
                        </section>

                        <section class="perfbase-card perfbase-card-full perfbase-system-card">
                            <?php $this->render_card_header(__('System', 'perfbase'), __('Current plugin and runtime health.', 'perfbase')); ?>
                            <div class="perfbase-system-grid">
                                <?php $this->render_system_item(__('Plugin Version', 'perfbase'), PERFBASE_PLUGIN_VERSION); ?>
                                <?php $this->render_system_item(__('PHP Version', 'perfbase'), PHP_VERSION); ?>
                                <?php $this->render_system_item(__('WordPress Version', 'perfbase'), (string) get_bloginfo('version')); ?>
                                <?php $this->render_system_item(__('Perfbase Extension', 'perfbase'), $extension_label, $extension_available ? 'success' : 'error'); ?>
                                <?php $this->render_system_item(__('Profiling Status', 'perfbase'), $status['label'], $status['tone']); ?>
                            </div>
                        </section>
                    </div>
                </div>

                <div class="perfbase-sticky-save" aria-hidden="true">
                    <span><?php esc_html_e('Unsaved changes', 'perfbase'); ?></span>
                    <button type="submit" class="button button-primary perfbase-save-button">
                        <?php esc_html_e('Save Changes', 'perfbase'); ?>
                    </button>
                </div>
            </form>
        </div>
        <?php
    }

    /**
     * The fields of the Sending card.
     *
     * @return array<string, array{label: string, render: callable, class: string}>
     */
    private function sendingFields(): array
    {
        return [
            'sending_mode' => [
                'label' => __('Sending mode', 'perfbase'),
                'render' => [$this, 'render_sending_mode_field'],
                'class' => 'perfbase-field-wide',
            ],
            'buffer_path' => [
                'label' => __('Trace folder (files only)', 'perfbase'),
                'render' => [$this, 'render_buffer_path_field'],
                'class' => 'perfbase-field-wide',
            ],
            'sending_every_minutes' => [
                'label' => __('Send every (minutes)', 'perfbase'),
                'render' => function () {
                    $this->render_number_field('sending_every_minutes', 'perfbase-sending-every-minutes', 0, __('0 turns the WP-Cron event off; then run "wp perfbase sync" yourself.', 'perfbase'));
                },
                'class' => '',
            ],
            'buffer_max_megabytes' => [
                'label' => __('Largest buffer (MB)', 'perfbase'),
                'render' => function () {
                    $this->render_number_field('buffer_max_megabytes', 'perfbase-buffer-max-megabytes', 1, __('When it is full, new traces are dropped.', 'perfbase'));
                },
                'class' => '',
            ],
            'buffer_max_age_hours' => [
                'label' => __('Keep unsent traces (hours)', 'perfbase'),
                'render' => function () {
                    $this->render_number_field('buffer_max_age_hours', 'perfbase-buffer-max-age-hours', 1, __('Older traces are deleted without being sent.', 'perfbase'));
                },
                'class' => '',
            ],
        ];
    }

    /**
     * @return void
     */
    public function render_sending_mode_field() {
        $current = TraceBuffer::mode($this->plugin->get_config());
        $modes = [
            'sync' => __('Send each trace at once', 'perfbase'),
            'database' => __('Save in the database, send in bulk', 'perfbase'),
            'file' => __('Save in files, send in bulk', 'perfbase'),
        ];

        echo '<select id="perfbase-sending-mode" name="perfbase_settings[sending_mode]" class="perfbase-input">';
        foreach ($modes as $mode => $label) {
            echo '<option value="' . esc_attr($mode) . '"' . ($mode === $current ? ' selected="selected"' : '') . '>' . esc_html($label) . '</option>';
        }
        echo '</select>';
        echo '<p class="description">';
        esc_html_e('At once: each page load or job waits while its trace is uploaded. Nothing to set up. Database or files: the trace is saved on this server, which is quicker, and WP-Cron sends the saved traces together.', 'perfbase');
        echo '</p>';
    }

    /**
     * @return void
     */
    public function render_buffer_path_field() {
        $config = $this->plugin->get_config();
        echo '<input id="perfbase-buffer-path" type="text" name="perfbase_settings[buffer_path]" value="' . esc_attr((string) ($config['buffer_path'] ?? '')) . '" class="regular-text perfbase-input" />';
        echo '<p class="description">';
        esc_html_e('A full path outside the web folder, so that nobody can download the traces. Example: /var/lib/my-site/perfbase', 'perfbase');
        echo '</p>';
    }

    /**
     * @return void
     */
    private function render_number_field(string $key, string $id, int $minimum, string $description) {
        $config = $this->plugin->get_config();
        echo '<input id="' . esc_attr($id) . '" type="number" name="perfbase_settings[' . esc_attr($key) . ']" value="' . esc_attr((string) ($config[$key] ?? '')) . '" min="' . esc_attr((string) $minimum) . '" step="1" class="small-text perfbase-input" />';
        echo '<p class="description">' . esc_html($description) . '</p>';
    }

    /**
     * What is wrong with the chosen mode, or what is waiting to be sent.
     *
     * @param array<string, mixed> $config
     * @return void
     */
    private function render_sending_status(array $config): void
    {
        $problem = TraceBuffer::problem($config);

        if ($problem !== null) {
            echo '<div class="notice notice-warning inline"><p>' . esc_html(ucfirst($problem)) . '</p></div>';
            return;
        }

        $buffer = TraceBuffer::make($config);
        if ($buffer === null) {
            return;
        }

        try {
            $waiting = $buffer->count();
        } catch (\Throwable $e) {
            return;
        }

        echo '<p class="description">';
        echo esc_html(sprintf(
            /* translators: %d: number of traces. */
            __('Traces waiting to be sent: %d.', 'perfbase'),
            $waiting
        ));
        echo ' ';
        esc_html_e('WP-Cron runs only when somebody visits the site. A real cron job sends on time: see the plugin readme.', 'perfbase');
        echo '</p>';
    }

    /**
     * Render a settings card header.
     *
     * @param string $title
     * @param string $description
     * @return void
     */
    private function render_card_header(string $title, string $description): void
    {
        ?>
        <div class="perfbase-card-header">
            <h2><?php echo esc_html($title); ?></h2>
            <p><?php echo esc_html($description); ?></p>
        </div>
        <?php
    }

    /**
     * Render one labeled settings control.
     *
     * @param string $field_id
     * @param string $label
     * @param callable $callback
     * @param string $class
     * @return void
     */
    private function render_setting_field(string $field_id, string $label, callable $callback, string $class = ''): void
    {
        $classes = trim('perfbase-field ' . $class);
        ?>
        <div class="<?php echo esc_attr($classes); ?>">
            <label class="perfbase-field-label" for="<?php echo esc_attr($field_id); ?>"><?php echo esc_html($label); ?></label>
            <div class="perfbase-field-control">
                <?php call_user_func($callback); ?>
            </div>
        </div>
        <?php
    }

    /**
     * Render a small status badge.
     *
     * @param string $tone
     * @param string $label
     * @return void
     */
    private function render_status_badge(string $tone, string $label): void
    {
        printf(
            '<span class="perfbase-badge perfbase-badge-%s">%s</span>',
            esc_attr($tone),
            esc_html($label)
        );
    }

    /**
     * Render one system detail row.
     *
     * @param string $label
     * @param string $value
     * @param string|null $tone
     * @return void
     */
    private function render_system_item(string $label, string $value, ?string $tone = null): void
    {
        ?>
        <div class="perfbase-system-item">
            <span><?php echo esc_html($label); ?></span>
            <?php if ($tone): ?>
                <?php $this->render_status_badge($tone, $value); ?>
            <?php else: ?>
                <strong><?php echo esc_html($value); ?></strong>
            <?php endif; ?>
        </div>
        <?php
    }

    /**
     * Get a high-level profiling status for the admin header.
     *
     * @param array<string, mixed> $config
     * @param bool $extension_available
     * @return array{tone: string, label: string}
     */
    private function get_status_details(array $config, bool $extension_available): array
    {
        if (empty($config['enabled'])) {
            return [
                'tone' => 'neutral',
                'label' => __('Disabled', 'perfbase'),
            ];
        }

        if (empty($config['api_key'])) {
            return [
                'tone' => 'warning',
                'label' => __('Needs API key', 'perfbase'),
            ];
        }

        if (!$extension_available) {
            return [
                'tone' => 'warning',
                'label' => __('Extension missing', 'perfbase'),
            ];
        }

        return [
            'tone' => 'success',
            'label' => __('Active', 'perfbase'),
        ];
    }

    /**
     * Get the installed Perfbase extension version when available.
     *
     * @return string|null
     */
    private function get_extension_version(): ?string
    {
        try {
            $version = sanitize_text_field((string) \perfbase_version());
        } catch (\Throwable $exception) {
            return null;
        }

        return $version !== '' ? $version : null;
    }

    /**
     * Format the extension status for compact admin display.
     *
     * @param bool $extension_available
     * @param string|null $extension_version
     * @return string
     */
    private function format_extension_status(bool $extension_available, ?string $extension_version): string
    {
        if (!$extension_available) {
            return __('Not Available', 'perfbase');
        }

        if ($extension_version) {
            return sprintf(
                /* translators: %s: installed Perfbase PHP extension version. */
                __('Available (v%s)', 'perfbase'),
                $extension_version
            );
        }

        return __('Not Available', 'perfbase');
    }

    /**
     * Render general section
     *
     * @return void
     */
    public function render_general_section() {
	        echo '<p>' . esc_html__('Configure basic Perfbase settings.', 'perfbase') . '</p>';
    }

    /**
     * Render advanced section
     *
     * @return void
     */
    public function render_advanced_section() {
	        echo '<p>' . esc_html__('Advanced configuration options.', 'perfbase') . '</p>';
    }

    /**
     * Render profiling section
     *
     * @return void
     */
    public function render_profiling_section() {
	        echo '<p>' . esc_html__('Configure what should be profiled.', 'perfbase') . '</p>';
    }

    /**
     * Render exclusions section
     *
     * @return void
     */
    public function render_exclusions_section() {
	        echo '<p>' . esc_html__('Configure what should be excluded from profiling.', 'perfbase') . '</p>';
    }

    /**
     * Render API key field
     *
     * @return void
     */
    public function render_api_key_field() {
        $config = $this->plugin->get_config();
        $hasStored = !empty($config['api_key']);
        ?>
        <input id="perfbase-api-key" type="password" name="perfbase_settings[api_key]" value="" autocomplete="off" data-has-stored="<?php echo $hasStored ? '1' : '0'; ?>" placeholder="<?php echo $hasStored ? '••••••••' : ''; ?>" class="regular-text perfbase-input" />
        <div class="perfbase-api-key-feedback" aria-live="polite"></div>
        <p class="description">
            <?php if ($hasStored) : ?>
                <?php esc_html_e('Stored. Leave blank to keep the existing value, or enter a new one to replace it.', 'perfbase'); ?>
            <?php else : ?>
                <?php esc_html_e('Your Perfbase API key. You can find this in your Perfbase project settings.', 'perfbase'); ?>
            <?php endif; ?>
        </p>
        <?php
    }

    /**
     * Render enabled field
     *
     * @return void
     */
    public function render_enabled_field() {
        $config = $this->plugin->get_config();
        $checked = !empty($config['enabled']);
        ?>
        <input id="perfbase-enabled" type="checkbox" name="perfbase_settings[enabled]" value="1" class="perfbase-toggle-input"<?php if ($checked) : ?> checked="checked"<?php endif; ?> />
        <p class="description">
            <?php esc_html_e('Enable or disable Perfbase profiling.', 'perfbase'); ?>
        </p>
        <?php
    }

    /**
     * Render sample rate field
     *
     * @return void
     */
    public function render_sample_rate_field() {
        $config = $this->plugin->get_config();
        $value = $config['sample_rate'] ?? 0.1;
        ?>
        <input id="perfbase-sample-rate" type="number" name="perfbase_settings[sample_rate]" value="<?php echo esc_attr($value); ?>"
               min="0" max="1" step="0.01" class="small-text perfbase-input" />
        <div class="perfbase-sample-rate-feedback" aria-live="polite"></div>
        <p class="description">
            <?php esc_html_e('Percentage of requests to profile (0.0 = none, 1.0 = all).', 'perfbase'); ?>
        </p>
        <?php
    }

    /**
     * Render API URL field
     *
     * @return void
     */
    public function render_api_url_field() {
        $config = $this->plugin->get_config();
        $value = $config['api_url'] ?? 'https://ingress.perfbase.cloud';
        ?>
        <input id="perfbase-api-url" type="url" name="perfbase_settings[api_url]" value="<?php echo esc_attr($value); ?>" class="regular-text perfbase-input" />
        <p class="description">
            <?php esc_html_e('Perfbase API endpoint URL.', 'perfbase'); ?>
        </p>
        <?php
    }

    /**
     * Render timeout field
     *
     * @return void
     */
    public function render_timeout_field() {
        $config = $this->plugin->get_config();
        $value = $config['timeout'] ?? 10;
        ?>
        <input id="perfbase-timeout" type="number" name="perfbase_settings[timeout]" value="<?php echo esc_attr($value); ?>"
               min="1" max="60" class="small-text perfbase-input" />
        <p class="description">
            <?php esc_html_e('API request timeout in seconds.', 'perfbase'); ?>
        </p>
        <?php
    }

    /**
     * Render proxy field
     *
     * @return void
     */
    public function render_proxy_field() {
        $config = $this->plugin->get_config();
        $hasStored = !empty($config['proxy']);
        ?>
        <input id="perfbase-proxy" type="text" name="perfbase_settings[proxy]" value="" autocomplete="off" data-has-stored="<?php echo $hasStored ? '1' : '0'; ?>" placeholder="<?php echo $hasStored ? '••••••••' : ''; ?>" class="regular-text perfbase-input" />
        <p class="description">
            <?php if ($hasStored) : ?>
                <?php esc_html_e('Stored. Leave blank to keep the existing value, or enter a new one to replace it.', 'perfbase'); ?>
            <?php else : ?>
                <?php esc_html_e('Proxy server URL (optional). Format: http://username:password@proxy.example.com:8080', 'perfbase'); ?>
            <?php endif; ?>
        </p>
        <?php
    }

    /**
     * Render profile admin field
     *
     * @return void
     */
    public function render_profile_admin_field() {
        $config = $this->plugin->get_config();
        $checked = !empty($config['profile_admin']);
        ?>
        <input id="perfbase-profile-admin" type="checkbox" name="perfbase_settings[profile_admin]" value="1"<?php if ($checked) : ?> checked="checked"<?php endif; ?> />
        <p class="description">
            <?php esc_html_e('Profile requests in the WordPress admin area.', 'perfbase'); ?>
        </p>
        <?php
    }

    /**
     * Render profile AJAX field
     *
     * @return void
     */
    public function render_profile_ajax_field() {
        $config = $this->plugin->get_config();
        $checked = !empty($config['profile_ajax']);
        ?>
        <input id="perfbase-profile-ajax" type="checkbox" name="perfbase_settings[profile_ajax]" value="1"<?php if ($checked) : ?> checked="checked"<?php endif; ?> />
        <p class="description">
            <?php esc_html_e('Profile AJAX requests.', 'perfbase'); ?>
        </p>
        <?php
    }

    /**
     * Render profile cron field
     *
     * @return void
     */
    public function render_profile_cron_field() {
        $config = $this->plugin->get_config();
        $checked = !empty($config['profile_cron']);
        ?>
        <input id="perfbase-profile-cron" type="checkbox" name="perfbase_settings[profile_cron]" value="1"<?php if ($checked) : ?> checked="checked"<?php endif; ?> />
        <p class="description">
            <?php esc_html_e('Profile WordPress cron jobs.', 'perfbase'); ?>
        </p>
        <?php
    }

    /**
     * Render profile CLI field
     *
     * @return void
     */
    public function render_profile_cli_field() {
        $config = $this->plugin->get_config();
        $checked = !empty($config['profile_cli']);
        ?>
        <input id="perfbase-profile-cli" type="checkbox" name="perfbase_settings[profile_cli]" value="1"<?php if ($checked) : ?> checked="checked"<?php endif; ?> />
        <p class="description">
            <?php esc_html_e('Profile WP-CLI command execution.', 'perfbase'); ?>
        </p>
        <?php
    }

    /**
     * Render profile HTTP status codes field
     *
     * @return void
     */
    public function render_profile_http_status_codes_field() {
        $config = $this->plugin->get_config();
        $statusCodes = ConfigManager::normalizeHttpStatusCodes(
            $config['profile_http_status_codes'] ?? ConfigManager::getDefaultHttpStatusCodes(),
            ConfigManager::getDefaultHttpStatusCodes()
        );
        $value = $this->formatHttpStatusCodes($statusCodes);
        ?>
        <input id="perfbase-http-status-codes" type="text" name="perfbase_settings[profile_http_status_codes]" value="<?php echo esc_attr($value); ?>" class="regular-text perfbase-input" />
        <p class="description">
            <?php esc_html_e('Comma-separated HTTP status codes or ranges to submit. Example: 200-299, 404. Leave empty to drop all HTTP submissions.', 'perfbase'); ?>
        </p>
        <?php
    }

    /**
     * Render flags field
     *
     * @return void
     */
    public function render_flags_field() {
        $config = $this->plugin->get_config();
        $current_flags = (int) ($config['flags'] ?? FeatureFlags::DefaultFlags);

        // Only flags the extension honours. The SDK's deprecated constants
        // (TrackWallTime, TrackArguments, TrackFileDefinitions, TrackSessions,
        // TrackSerialization, TrackRegex) map to reserved bits and do nothing.
        $flag_groups = [
            __('Timing and runtime', 'perfbase') => [
                FeatureFlags::UsePreciseClock => __('Use Precise Clock', 'perfbase'),
                FeatureFlags::TrackCpuTime => __('Track CPU Time', 'perfbase'),
                FeatureFlags::TrackMemoryAllocation => __('Track Memory Allocation', 'perfbase'),
                FeatureFlags::TrackOpcache => __('Track OPcache Stats', 'perfbase'),
                FeatureFlags::TrackHost => __('Track Server Details', 'perfbase'),
            ],
            __('Application behavior', 'perfbase') => [
                FeatureFlags::TrackExceptions => __('Track Exceptions', 'perfbase'),
                FeatureFlags::TrackErrors => __('Track PHP Errors', 'perfbase'),
                FeatureFlags::TrackMagicMethods => __('Track Magic Methods', 'perfbase'),
            ],
            __('Integrations', 'perfbase') => [
                FeatureFlags::TrackPdo => __('Track Database Operations', 'perfbase'),
                FeatureFlags::TrackMongodb => __('Track MongoDB Operations', 'perfbase'),
                FeatureFlags::TrackElasticsearch => __('Track Elasticsearch Operations', 'perfbase'),
                FeatureFlags::TrackCaches => __('Track Cache Operations', 'perfbase'),
                FeatureFlags::TrackHttp => __('Track HTTP Requests', 'perfbase'),
                FeatureFlags::TrackMail => __('Track Mail Operations', 'perfbase'),
            ],
            __('Files and processes', 'perfbase') => [
                FeatureFlags::TrackFileCompilation => __('Track File Compilation', 'perfbase'),
                FeatureFlags::TrackFileOperations => __('Track File Operations', 'perfbase'),
                FeatureFlags::TrackStreams => __('Track Stream Errors (PHP 8.6+)', 'perfbase'),
                FeatureFlags::TrackProc => __('Track Process Execution', 'perfbase'),
                FeatureFlags::TrackProcessList => __('Track Process List', 'perfbase'),
            ],
        ];

        echo '<div class="perfbase-flags-toolbar">';
        echo '<span class="perfbase-flags-count" aria-live="polite"></span>';
        echo '</div>';
        echo '<div class="perfbase-flag-groups">';
        foreach ($flag_groups as $group_label => $flags) {
            echo '<fieldset class="perfbase-flag-group">';
            echo '<legend>' . esc_html($group_label) . '</legend>';
            foreach ($flags as $flag => $label) {
                $checked = ($current_flags & $flag) !== 0;
                echo '<label class="perfbase-check-row">';
                echo '<input type="checkbox" name="perfbase_settings[flags][]" value="' . esc_attr($flag) . '"' . ($checked ? ' checked="checked"' : '') . ' />';
                echo '<span>' . esc_html($label) . '</span>';
                echo '</label>';
            }
            echo '</fieldset>';
        }
        echo '</div>';

        echo '<p class="description">';
        esc_html_e('Some capabilities may increase profiling overhead on busy sites. CPU time and memory tracking cost the most. Server Details describes the server: host name, kernel, processors, memory and disks.', 'perfbase');
        echo '</p>';
        echo '<p class="description">';
        esc_html_e('Leaving every box unchecked uses the extension default: everything except Precise Clock, CPU Time and Process List.', 'perfbase');
        echo '</p>';
    }

    /**
     * Render excluded paths field
     *
     * @return void
     */
    public function render_include_http_field() {
        $config = $this->plugin->get_config();
        $include = isset($config['include']['http']) && is_array($config['include']['http'])
            ? $config['include']['http']
            : ['*'];
        $value = implode("\n", $include);
        ?>
        <textarea id="perfbase-include-http" name="perfbase_settings[include_http]" rows="5" class="large-text perfbase-textarea"><?php echo esc_textarea($value); ?></textarea>
        <p class="description">
            <?php esc_html_e('Enter one HTTP include pattern per line. Use * to include everything.', 'perfbase'); ?>
        </p>
        <?php
    }

    /**
     * Render excluded HTTP paths/patterns field.
     *
     * @return void
     */
    public function render_exclude_http_field() {
        $config = $this->plugin->get_config();
        $exclude = isset($config['exclude']['http']) && is_array($config['exclude']['http'])
            ? $config['exclude']['http']
            : [];
        $value = implode("\n", $exclude);
        ?>
        <textarea id="perfbase-exclude-http" name="perfbase_settings[exclude_http]" rows="5" class="large-text perfbase-textarea"><?php echo esc_textarea($value); ?></textarea>
        <p class="description">
            <?php esc_html_e('Enter one HTTP exclude pattern per line. Matching requests will not be profiled.', 'perfbase'); ?>
        </p>
        <?php
    }

    /**
     * Render excluded user agents field
     *
     * @return void
     */
    public function render_exclude_user_agents_field() {
        $config = $this->plugin->get_config();
        $value = implode("\n", $config['exclude_user_agents'] ?? []);
        ?>
        <textarea id="perfbase-exclude-user-agents" name="perfbase_settings[exclude_user_agents]" rows="3" class="large-text perfbase-textarea"><?php echo esc_textarea($value); ?></textarea>
        <p class="description">
            <?php esc_html_e('Enter one user agent pattern per line. Requests from matching user agents will not be profiled.', 'perfbase'); ?>
        </p>
        <?php
    }

    /**
     * Sanitize settings
     *
     * @param array $input
     * @return array
     */
    public function sanitize_settings($input) {
        $sanitized = [];
        $existing = $this->plugin->get_config();

        // Basic fields
        $sanitized['enabled'] = !empty($input['enabled']);

        // Sensitive fields: keep existing value when submitted blank, so the
        // masked admin form does not require the user to retype each save.
        $submittedApiKey = sanitize_text_field((string) ($input['api_key'] ?? ''));
        $sanitized['api_key'] = ($submittedApiKey === '' && !empty($existing['api_key']))
            ? (string) $existing['api_key']
            : $submittedApiKey;

        $sanitized['api_url'] = esc_url_raw($input['api_url'] ?? 'https://ingress.perfbase.cloud');
        $sanitized['sample_rate'] = max(0, min(1, (float) ($input['sample_rate'] ?? 0.1)));
        $sanitized['timeout'] = max(1, min(60, (int) ($input['timeout'] ?? 10)));

        $submittedProxy = sanitize_text_field((string) ($input['proxy'] ?? ''));
        $sanitized['proxy'] = ($submittedProxy === '' && !empty($existing['proxy']))
            ? (string) $existing['proxy']
            : $submittedProxy;

        // Profiling options
        $sanitized['profile_admin'] = !empty($input['profile_admin']);
        $sanitized['profile_ajax'] = !empty($input['profile_ajax']);
        $sanitized['profile_cron'] = !empty($input['profile_cron']);
        $sanitized['profile_cli'] = !empty($input['profile_cli']);
        if (array_key_exists('profile_http_status_codes', $input)) {
            $sanitized['profile_http_status_codes'] = ConfigManager::normalizeHttpStatusCodes(
                $input['profile_http_status_codes'],
                []
            );
        } else {
            $sanitized['profile_http_status_codes'] = ConfigManager::normalizeHttpStatusCodes(
                $existing['profile_http_status_codes'] ?? ConfigManager::getDefaultHttpStatusCodes(),
                ConfigManager::getDefaultHttpStatusCodes()
            );
        }

        // Flags
        $flags = 0;
        if (!empty($input['flags']) && is_array($input['flags'])) {
            foreach ($input['flags'] as $flag) {
                $flags |= (((int) $flag) & FeatureFlags::ValidFlagsMask);
            }
        }
        $sanitized['flags'] = $flags & FeatureFlags::ValidFlagsMask;
        $sanitized['flags_version'] = ConfigManager::FLAGS_VERSION;

        $sanitized += $this->sanitizeSendingSettings((array) $input, $existing);

        $sanitized['include'] = $this->sanitizeContextFilters(
            is_array($existing['include'] ?? null) ? $existing['include'] : [],
            'http',
            $input['include_http'] ?? null,
            ['*']
        );
        // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- This is a plugin config key, not a WP_Query argument.
        $sanitized['exclude'] = $this->sanitizeContextFilters(
            is_array($existing['exclude'] ?? null) ? $existing['exclude'] : [],
            'http',
            $input['exclude_http'] ?? ($input['excluded_paths'] ?? null),
            []
        );
        $sanitized['exclude_user_agents'] = $this->sanitizeLineList(
            $input['exclude_user_agents'] ?? ($input['excluded_user_agents'] ?? null)
        );

        return $sanitized;
    }

    /**
     * The settings of buffered sending. A field that was not submitted keeps its value.
     *
     * @param array<string, mixed> $input
     * @param array<string, mixed> $existing
     * @return array<string, mixed>
     */
    private function sanitizeSendingSettings(array $input, array $existing): array
    {
        $value = static function (string $key, $default) use ($input, $existing) {
            return array_key_exists($key, $input) ? $input[$key] : ($existing[$key] ?? $default);
        };

        $mode = (string) $value('sending_mode', 'sync');
        $mode = in_array($mode, ['database', 'file'], true) ? $mode : 'sync';
        $path = trim(sanitize_text_field((string) $value('buffer_path', '')));

        if ($mode === 'file') {
            $problem = FileBuffer::pathProblem($path);
            if ($problem !== null) {
                add_settings_error('perfbase_settings', 'perfbase_buffer_path', 'Perfbase: ' . ucfirst($problem) . ' ' . __('Traces are sent at once until then.', 'perfbase'));
                $mode = 'sync';
            }
        }

        return [
            'sending_mode' => $mode,
            'buffer_path' => $path,
            'sending_every_minutes' => max(0, (int) $value('sending_every_minutes', 1)),
            'buffer_max_megabytes' => max(1, (int) $value('buffer_max_megabytes', 100)),
            'buffer_max_age_hours' => max(1, (int) $value('buffer_max_age_hours', 24)),
        ];
    }

    /**
     * Format HTTP status codes for display in the admin UI.
     *
     * @param array<int, int> $statusCodes
     * @return string
     */
    private function formatHttpStatusCodes(array $statusCodes): string
    {
        $statusCodes = ConfigManager::normalizeHttpStatusCodes($statusCodes, []);
        if (empty($statusCodes)) {
            return '';
        }

        $ranges = [];
        $rangeStart = $statusCodes[0];
        $previous = $statusCodes[0];

        for ($i = 1, $count = count($statusCodes); $i < $count; $i++) {
            $current = $statusCodes[$i];

            if ($current === $previous + 1) {
                $previous = $current;
                continue;
            }

            $ranges[] = $rangeStart === $previous
                ? (string) $rangeStart
                : sprintf('%d-%d', $rangeStart, $previous);

            $rangeStart = $current;
            $previous = $current;
        }

        $ranges[] = $rangeStart === $previous
            ? (string) $rangeStart
            : sprintf('%d-%d', $rangeStart, $previous);

        return implode(', ', $ranges);
    }

    /**
     * Sanitize per-context filter arrays while preserving untouched contexts.
     *
     * @param array<string, mixed> $existing
     * @param string $contextKey
     * @param mixed $inputValue
     * @param array<int, string> $default
     * @return array<string, array<int, string>>
     */
    private function sanitizeContextFilters(array $existing, string $contextKey, $inputValue, array $default): array
    {
        $filters = [];

        foreach (['http', 'ajax', 'cron', 'cli'] as $key) {
            if (isset($existing[$key]) && is_array($existing[$key])) {
                $filters[$key] = array_values(array_filter($existing[$key], 'is_string'));
            } else {
                $filters[$key] = $key === $contextKey ? $default : [];
            }
        }

        $sanitizedInput = $this->sanitizeLineList($inputValue);
        $filters[$contextKey] = !empty($sanitizedInput) ? $sanitizedInput : $default;

        return $filters;
    }

    /**
     * Sanitize textarea line input into a string list.
     *
     * @param mixed $value
     * @return array<int, string>
     */
    private function sanitizeLineList($value): array
    {
        if (!is_string($value) || $value === '') {
            return [];
        }

        $lines = preg_split('/\r\n|\r|\n/', $value);
        if (!is_array($lines)) {
            return [];
        }

        $sanitized = [];
        foreach ($lines as $line) {
            $line = trim((string) $line);
            if ($line !== '') {
                $sanitized[] = sanitize_text_field($line);
            }
        }

        return $sanitized;
    }
}

<?php

namespace Perfbase\WordPress\Buffer;

if (!defined('ABSPATH')) {
    exit;
}

use Perfbase\WordPress\Helpers\ConfigManager;
use Perfbase\WordPress\PerfbasePlugin;

/**
 * Buffered sending as WordPress sees it: the WP-Cron event, the runs, and what
 * is removed when a site or the plugin goes.
 */
class Sending
{
    public const CRON_HOOK = 'perfbase_send_traces';

    private const SCHEDULE = 'perfbase_sending';

    private PerfbasePlugin $plugin;

    public function __construct(PerfbasePlugin $plugin)
    {
        $this->plugin = $plugin;
    }

    /**
     * Registered even when profiling is off, so that the event can be removed.
     */
    public function register(): void
    {
        add_filter('cron_schedules', [$this, 'addSchedule']);
        add_action(self::CRON_HOOK, [$this, 'onCron']);
        // Before profiling starts, so that creating the table is in no trace.
        add_action('init', [$this, 'maintain'], -1000);
        add_filter('wpmu_drop_tables', [$this, 'addTableToDrop'], 10, 2);
        add_action('wp_uninitialize_site', [$this, 'removeSiteFiles']);
    }

    /**
     * @param array<string, array<string, mixed>> $schedules
     * @return array<string, array<string, mixed>>
     */
    public function addSchedule($schedules): array
    {
        $minutes = $this->minutes();

        if ($minutes > 0) {
            $schedules[self::SCHEDULE] = [
                'interval' => $minutes * 60,
                // Not translated: this filter can run before translations may be loaded.
                'display' => 'Perfbase sending',
            ];
        }

        return $schedules;
    }

    /**
     * Create the table when the mode asks for it, and keep the cron event in
     * step with the settings.
     */
    public function maintain(): void
    {
        try {
            $config = $this->plugin->get_config();
            $mode = TraceBuffer::mode($config);

            if ($mode === 'database') {
                DatabaseBuffer::ready();
            }

            $wanted = $mode !== 'sync' && $this->minutes() > 0 && $this->maySend($config)
                && TraceBuffer::problem($config) === null;

            if (!$wanted) {
                if (wp_next_scheduled(self::CRON_HOOK)) {
                    wp_clear_scheduled_hook(self::CRON_HOOK);
                }
                return;
            }

            $event = wp_get_scheduled_event(self::CRON_HOOK);

            if ($event && (int) ($event->interval ?? 0) !== $this->minutes() * 60) {
                wp_clear_scheduled_hook(self::CRON_HOOK);
                $event = false;
            }

            if (!$event) {
                wp_schedule_event(time(), self::SCHEDULE, self::CRON_HOOK);
            }
        } catch (\Throwable $e) {
            TraceBuffer::log($this->plugin->get_config(), sprintf('sending could not be set up (%s).', get_class($e)));
        }
    }

    public function onCron(): void
    {
        // A profiled cron request: send after its trace is finished, so that sending is in no trace.
        if ($this->plugin->get_active_lifecycle() !== null) {
            add_action('shutdown', [$this, 'send'], 1000);
            return;
        }

        $this->send();
    }

    /**
     * @return array{sent: int, error: string|null}
     */
    public function send(): array
    {
        $config = $this->plugin->get_config();
        $buffer = TraceBuffer::make($config);

        if ($buffer === null || !$this->maySend($config)) {
            return ['sent' => 0, 'error' => null];
        }

        // A run takes up to 50 seconds plus one upload of 60, and holds up to 16 MB of traces.
        if (function_exists('set_time_limit')) {
            @set_time_limit(180); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- A bulk upload outlasts the usual limit.
        }
        wp_raise_memory_limit('perfbase');

        return (new Sender($buffer, $config))->run();
    }

    /**
     * Nothing leaves the site while profiling is off or there is no API key.
     *
     * @param array<string, mixed> $config
     */
    public function maySend(array $config): bool
    {
        return !empty($config['enabled']) && !empty($config['api_key']);
    }

    private function minutes(): int
    {
        return max(0, (int) ($this->plugin->get_config()['sending_every_minutes'] ?? 1));
    }

    /**
     * Whether everything WP-Cron is about to run is our own sending: such a run
     * is not worth a trace of its own, every minute.
     */
    public static function onlySendingIsDue(): bool
    {
        if (!function_exists('wp_get_ready_cron_jobs')) {
            return false;
        }

        $hooks = [];
        foreach (wp_get_ready_cron_jobs() as $due) {
            $hooks += $due;
        }

        return array_keys($hooks) === [self::CRON_HOOK];
    }

    /**
     * @param array<int, string> $tables
     * @param int $blogId
     * @return array<int, string>
     */
    public function addTableToDrop($tables, $blogId): array
    {
        global $wpdb;

        $tables[] = $wpdb->get_blog_prefix((int) $blogId) . 'perfbase_traces';

        return $tables;
    }

    /**
     * @param \WP_Site $site
     */
    public function removeSiteFiles($site): void
    {
        switch_to_blog((int) $site->blog_id);
        try {
            self::removeFiles();
        } finally {
            restore_current_blog();
        }
    }

    /** Remove everything buffering made on the current site. */
    public static function uninstallSite(): void
    {
        wp_clear_scheduled_hook(self::CRON_HOOK);
        self::removeFiles();
        DatabaseBuffer::drop();
        delete_transient('perfbase_table_failed');
        delete_transient('perfbase_logged_problem');
        delete_transient('perfbase_logged_full');
        delete_transient('perfbase_bytes_database');
    }

    private static function removeFiles(): void
    {
        $config = (new ConfigManager())->getConfig();

        if (FileBuffer::pathProblem((string) ($config['buffer_path'] ?? '')) === null) {
            $buffer = new FileBuffer($config);
            delete_transient('perfbase_bytes_' . md5($buffer->directory() . gethostname()));
            $buffer->remove();
        }
    }
}

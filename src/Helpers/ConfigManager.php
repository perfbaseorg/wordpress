<?php

namespace Perfbase\WordPress\Helpers;

if (!defined('ABSPATH')) {
    exit;
}

use Perfbase\SDK\FeatureFlags;

/**
 * Handles WordPress configuration management for Perfbase
 */
class ConfigManager
{
    /** Marks settings saved since the default flags changed. */
    public const FLAGS_VERSION = 2;

    /** DefaultFlags before the list of running programs became opt-in. */
    private const PREVIOUS_DEFAULT_FLAGS = 16775265;

    /**
     * Get the default HTTP status codes that should be submitted.
     *
     * @return array<int, int>
     */
    public static function getDefaultHttpStatusCodes(): array
    {
        return array_merge(range(200, 299), range(500, 599));
    }

    /**
     * Get plugin configuration from WordPress options
     *
     * @return array
     */
    public function getConfig(): array
    {
        $defaults = $this->getDefaultConfig();
        $saved_settings = get_option('perfbase_settings', []);

        if (!is_array($saved_settings)) {
            $saved_settings = [];
        }

        // wp_parse_args merges saved settings over defaults
        $config = wp_parse_args($saved_settings, $defaults);

        $config = $this->migrateLegacyConfig($config);

        // wp-config.php constants override everything (highest priority)
        $config = $this->applyConstants($config);
        $config['profile_http_status_codes'] = self::normalizeHttpStatusCodes(
            $config['profile_http_status_codes'] ?? self::getDefaultHttpStatusCodes(),
            $defaults['profile_http_status_codes']
        );

        // Normalise scalar values regardless of source (options, constants,
        // legacy data) so out-of-range values can never reach the SDK.
        return self::normalizeConfigValues($config);
    }

    /**
     * Normalise config scalar values into a safe canonical shape.
     *
     * Applied after both the WordPress options and wp-config.php constants
     * are merged, so values from any source are clamped/cast identically.
     *
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    public static function normalizeConfigValues(array $config): array
    {
        $config['enabled']    = !empty($config['enabled']);
        $config['debug']      = !empty($config['debug']);
        $config['log_errors'] = !empty($config['log_errors']);

        foreach (['profile_admin', 'profile_ajax', 'profile_cron', 'profile_cli'] as $key) {
            if (array_key_exists($key, $config)) {
                $config[$key] = !empty($config[$key]);
            }
        }

        $sampleRate = isset($config['sample_rate']) && is_numeric($config['sample_rate'])
            ? (float) $config['sample_rate']
            : 0.1;
        $config['sample_rate'] = max(0.0, min(1.0, $sampleRate));

        $timeout = isset($config['timeout']) && is_numeric($config['timeout'])
            ? (int) $config['timeout']
            : 10;
        $config['timeout'] = max(1, min(60, $timeout));

        $flags = isset($config['flags']) && is_numeric($config['flags'])
            ? (int) $config['flags']
            : FeatureFlags::DefaultFlags;
        $config['flags'] = $flags & FeatureFlags::ValidFlagsMask;

        $apiUrl = isset($config['api_url']) && is_string($config['api_url'])
            ? esc_url_raw($config['api_url'])
            : '';
        $config['api_url'] = $apiUrl !== '' ? $apiUrl : 'https://ingress.perfbase.cloud';

        $config['api_key'] = isset($config['api_key']) && is_scalar($config['api_key'])
            ? sanitize_text_field((string) $config['api_key'])
            : '';

        $config['proxy'] = isset($config['proxy']) && is_scalar($config['proxy'])
            ? sanitize_text_field((string) $config['proxy'])
            : '';

        return self::normalizeSendingValues($config);
    }

    /**
     * The settings of buffered sending.
     *
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    private static function normalizeSendingValues(array $config): array
    {
        $mode = $config['sending_mode'] ?? '';
        $mode = is_string($mode) ? strtolower(trim($mode)) : 'unknown';
        $config['sending_mode'] = $mode === '' ? 'sync' : $mode;

        // null or 0: the developer runs the sending.
        $minutes = array_key_exists('sending_every_minutes', $config) ? $config['sending_every_minutes'] : 1;
        $config['sending_every_minutes'] = is_numeric($minutes) ? max(0, (int) $minutes) : 0;

        foreach (['buffer_max_megabytes' => 100, 'buffer_max_age_hours' => 24] as $key => $default) {
            $value = $config[$key] ?? $default;
            $config[$key] = is_numeric($value) && $value > 0 ? (int) ceil((float) $value) : $default;
        }

        $path = $config['buffer_path'] ?? '';
        $config['buffer_path'] = is_string($path) ? trim(str_replace("\0", '', $path)) : '';

        return $config;
    }

    /**
     * Normalize configured HTTP status codes into a unique ascending integer list.
     *
     * Supports arrays, comma/newline-separated strings, and ranges like 200-299.
     *
     * @param mixed $value
     * @param array<int, int> $fallback
     * @return array<int, int>
     */
    public static function normalizeHttpStatusCodes($value, array $fallback = []): array
    {
        if ($value === null) {
            return $fallback;
        }

        if (is_array($value)) {
            $tokens = $value;
        } elseif (is_int($value)) {
            $tokens = [$value];
        } elseif (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed === '') {
                return [];
            }

            $trimmed = trim($trimmed, '[]');
            $tokens = preg_split('/[\r\n,]+/', $trimmed);
            if (!is_array($tokens)) {
                return $fallback;
            }
        } else {
            return $fallback;
        }

        $statusCodes = [];

        foreach ($tokens as $token) {
            if (is_int($token)) {
                if ($token >= 100 && $token <= 599) {
                    $statusCodes[] = $token;
                }
                continue;
            }

            if (!is_string($token)) {
                continue;
            }

            $token = trim($token);
            if ($token === '') {
                continue;
            }

            if (preg_match('/^(\d{3})\s*-\s*(\d{3})$/', $token, $matches) === 1) {
                $start = (int) $matches[1];
                $end = (int) $matches[2];

                if ($start >= 100 && $end <= 599 && $start <= $end) {
                    foreach (range($start, $end) as $statusCode) {
                        $statusCodes[] = $statusCode;
                    }
                }

                continue;
            }

            if (ctype_digit($token)) {
                $statusCode = (int) $token;
                if ($statusCode >= 100 && $statusCode <= 599) {
                    $statusCodes[] = $statusCode;
                }
            }
        }

        $statusCodes = array_values(array_unique($statusCodes));
        sort($statusCodes);

        return $statusCodes;
    }

    /**
     * Apply wp-config.php constants over the merged config.
     *
     * Constants take highest priority: defaults < WordPress options < constants.
     *
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    private function applyConstants(array $config): array
    {
        $constantMap = [
            'PERFBASE_ENABLED'     => 'enabled',
            'PERFBASE_DEBUG'       => 'debug',
            'PERFBASE_LOG_ERRORS'  => 'log_errors',
            'PERFBASE_API_KEY'     => 'api_key',
            'PERFBASE_API_URL'     => 'api_url',
            'PERFBASE_SAMPLE_RATE' => 'sample_rate',
            'PERFBASE_FLAGS'       => 'flags',
            'PERFBASE_TIMEOUT'     => 'timeout',
            'PERFBASE_PROXY'       => 'proxy',
            'PERFBASE_SENDING'     => 'sending_mode',
            'PERFBASE_SENDING_EVERY' => 'sending_every_minutes',
            'PERFBASE_BUFFER_MAX_MB' => 'buffer_max_megabytes',
            'PERFBASE_BUFFER_MAX_HOURS' => 'buffer_max_age_hours',
            'PERFBASE_BUFFER_PATH' => 'buffer_path',
            'PERFBASE_PROFILE_HTTP_STATUS_CODES' => 'profile_http_status_codes',
        ];

        foreach ($constantMap as $constant => $key) {
            if (defined($constant)) {
                $config[$key] = constant($constant);
            }
        }

        return $config;
    }

    /**
     * Migrate legacy saved config keys into the canonical runtime shape.
     *
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    private function migrateLegacyConfig(array $config): array
    {
        // A stored copy of the previous default follows the new one. Settings saved
        // since carry `flags_version`, and keep that number as a choice of their own.
        if (
            empty($config['flags_version'])
            && is_numeric($config['flags'] ?? null)
            && (int) $config['flags'] === self::PREVIOUS_DEFAULT_FLAGS
        ) {
            $config['flags'] = FeatureFlags::DefaultFlags;
        }

        $include = isset($config['include']) && is_array($config['include'])
            ? $config['include']
            : [];
        $exclude = isset($config['exclude']) && is_array($config['exclude'])
            ? $config['exclude']
            : [];

        foreach (['http', 'ajax', 'cron', 'cli'] as $context) {
            if (!isset($include[$context]) || !is_array($include[$context])) {
                $include[$context] = $this->getDefaultConfig()['include'][$context];
            }

            if (!isset($exclude[$context]) || !is_array($exclude[$context])) {
                $exclude[$context] = $this->getDefaultConfig()['exclude'][$context];
            }
        }

        if (!empty($config['excluded_paths']) && is_array($config['excluded_paths'])) {
            foreach ($config['excluded_paths'] as $path) {
                if (is_string($path) && $path !== '' && !in_array($path, $exclude['http'], true)) {
                    $exclude['http'][] = $path;
                }
            }
        }

        $config['include'] = $include;
        // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- This is a plugin config key, not a WP_Query argument.
        $config['exclude'] = $exclude;

        return $config;
    }

    /**
     * Update plugin configuration
     *
     * @param array $config
     * @return bool
     */
    public function updateConfig(array $config): bool
    {
        $config['flags_version'] = self::FLAGS_VERSION;

        return update_option('perfbase_settings', $config);
    }

    /**
     * Get default configuration values
     *
     * @return array
     */
    public function getDefaultConfig(): array
    {
        return [
            'enabled' => false,
            'debug' => false,
            'log_errors' => true,
            'api_key' => '',
            'api_url' => 'https://ingress.perfbase.cloud',
            'sample_rate' => 0.1,
            'flags' => FeatureFlags::DefaultFlags,
            'timeout' => 10,
            'proxy' => '',
            'sending_mode' => 'sync',
            'sending_every_minutes' => 1,
            'buffer_max_megabytes' => 100,
            'buffer_max_age_hours' => 24,
            'buffer_path' => '',
            'profile_http_status_codes' => self::getDefaultHttpStatusCodes(),
            'profile_admin' => false,
            'profile_ajax' => true,
            'profile_cron' => true,
            'profile_cli' => false,
            'include' => [
                'http' => ['*'],
                'ajax' => ['*'],
                'cron' => ['*'],
                'cli' => ['*'],
            ],
            // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- This is a plugin config key, not a WP_Query argument.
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
            ]
        ];
    }

    /**
     * Check if profiling is enabled
     *
     * @param array $config
     * @return bool
     */
    public function isEnabled(array $config): bool
    {
        return (bool) $config['enabled'] && !empty($config['api_key']);
    }

    /**
     * Validate configuration
     *
     * @param array $config
     * @return array Array of validation errors (empty if valid)
     */
    public function validateConfig(array $config): array
    {
        $errors = [];

        if (empty($config['api_key'])) {
            $errors['api_key'] = 'API key is required';
        }

        if (!filter_var($config['api_url'] ?? '', FILTER_VALIDATE_URL)) {
            $errors['api_url'] = 'Invalid API URL';
        }

        $sample_rate = (float) ($config['sample_rate'] ?? 0);
        if ($sample_rate < 0 || $sample_rate > 1) {
            $errors['sample_rate'] = 'Sample rate must be between 0.0 and 1.0';
        }

        $timeout = (int) ($config['timeout'] ?? 0);
        if ($timeout <= 0) {
            $errors['timeout'] = 'Timeout must be greater than 0';
        }

        $flags = (int) ($config['flags'] ?? 0);
        if ($flags < 0 || ($flags & ~FeatureFlags::ValidFlagsMask) !== 0) {
            $errors['flags'] = 'Invalid flags value';
        }

        return $errors;
    }
}

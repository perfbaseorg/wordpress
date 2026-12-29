<?php

namespace Perfbase\WordPress\Buffer;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Finished traces that wait to be sent in bulk.
 *
 * A trace is an array with `key` (how the store finds it again), `id`, `w`
 * (wire version), `v` (extension version), `t` (created at) and `payload`.
 */
abstract class TraceBuffer
{
    /** A claim that is not finished within this time is free again. */
    public const CLAIM_SECONDS = 120;

    public const BATCH_TRACES = 100;

    /** The ingest's limit on the whole body of a request. */
    public const BATCH_BYTES = 16777216;

    /** `PBB1`, before the first trace. */
    protected const BODY_BYTES = 4;

    /** The ingest refuses the whole request over a longer header. */
    private const HEADER_BYTES = 1024;

    /** Around each payload: two lengths of 4 bytes and the header. */
    private const FRAME_BYTES = self::HEADER_BYTES + 8;

    /** @var array<string, int> When each message was last logged by this process. */
    private static array $loggedAt = [];

    /** @var array<string, mixed> The plugin's settings. */
    protected array $config;

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(array $config)
    {
        $this->config = $config;
    }

    /**
     * The chosen mode, `sync` for anything unknown.
     *
     * @param array<string, mixed> $config
     */
    public static function mode(array $config): string
    {
        $mode = $config['sending_mode'] ?? 'sync';

        return $mode === 'database' || $mode === 'file' ? $mode : 'sync';
    }

    /**
     * Why the chosen mode cannot be used, or null when it can.
     *
     * @param array<string, mixed> $config
     */
    public static function problem(array $config): ?string
    {
        $mode = $config['sending_mode'] ?? 'sync';

        if (!in_array($mode, ['sync', 'database', 'file', '', null], true)) {
            return 'unknown sending mode, using sync. Use sync, database or file.';
        }

        if ($mode === 'file') {
            $problem = FileBuffer::pathProblem((string) ($config['buffer_path'] ?? ''));

            return $problem === null ? null : $problem . ' Using sync.';
        }

        if ($mode === 'database' && !DatabaseBuffer::ready()) {
            return 'the table for waiting traces could not be created, using sync. '
                . 'Does the database user have the CREATE privilege?';
        }

        return null;
    }

    /**
     * The store of the chosen mode, or null when traces are sent at once.
     *
     * @param array<string, mixed> $config
     */
    public static function make(array $config): ?self
    {
        $mode = self::mode($config);
        $problem = self::problem($config);

        if ($problem !== null) {
            self::logOnceAnHour($config, 'problem', $problem);
            return null;
        }

        if ($mode === 'database') {
            return new DatabaseBuffer($config);
        }

        return $mode === 'file' ? new FileBuffer($config) : null;
    }

    /**
     * Keep a trace for later. A full buffer drops it.
     */
    public function store(string $payload, string $extensionVersion, int $wireVersion): void
    {
        try {
            $limit = self::limit($this->config, 'buffer_max_megabytes', 100) * 1048576;

            if ($this->cachedBytes() + strlen($payload) > $limit) {
                self::logOnceAnHour(
                    $this->config,
                    'full',
                    'the trace buffer is full, new traces are dropped. Is sending running?'
                );
                return;
            }

            $this->write([
                'id' => wp_generate_uuid4(),
                'w' => $wireVersion,
                'v' => $extensionVersion,
                't' => gmdate('Y-m-d\TH:i:s\Z'),
            ], $payload);
        } catch (\Throwable $e) {
            $this->storingFailed();

            if (!empty($this->config['debug'])) {
                throw $e;
            }

            self::log($this->config, sprintf('a trace could not be stored (%s).', self::reason($e)));
        }
    }

    /**
     * The header of a trace in a request, or null when the ingest could never read it.
     *
     * @param array<string, mixed> $trace
     */
    public static function header(array $trace): ?string
    {
        // Not wp_json_encode(): it changes bytes that are not UTF-8, and the ingest would answer to another name.
        // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
        $header = json_encode(['id' => $trace['id'], 'w' => $trace['w'], 'v' => $trace['v'], 't' => $trace['t']]);

        return $header === false || strlen($header) > self::HEADER_BYTES ? null : $header;
    }

    /**
     * What may be said about a failure: any other message could quote a whole trace.
     */
    public static function reason(\Throwable $exception): string
    {
        return $exception instanceof BufferException ? $exception->getMessage() : get_class($exception);
    }

    /** Chance to repair the store after a trace could not be kept. */
    protected function storingFailed(): void
    {
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function maxAgeSeconds(array $config): int
    {
        return (int) (self::limit($config, 'buffer_max_age_hours', 24) * 3600);
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function log(array $config, string $message): void
    {
        if ($config['log_errors'] ?? true) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Optional site-owner diagnostics controlled by the log_errors setting.
            error_log('Perfbase: ' . $message);
        }
    }

    /** Add up the size again, so that requests see what was just sent. */
    public function renewCachedBytes(): void
    {
        try {
            set_transient($this->bytesKey(), $this->bytes(), 10);
        } catch (\Throwable $e) {
            // The cache only saves time.
            unset($e);
        }
    }

    private function cachedBytes(): int
    {
        $cached = get_transient($this->bytesKey());

        if ($cached !== false) {
            return (int) $cached;
        }

        $bytes = $this->bytes();
        set_transient($this->bytesKey(), $bytes, 10);

        return $bytes;
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function logOnceAnHour(array $config, string $topic, string $message): void
    {
        if (time() - (self::$loggedAt[$topic] ?? 0) < 3600) {
            return;
        }
        self::$loggedAt[$topic] = time();

        // The transient holds it back across requests.
        if (get_transient('perfbase_logged_' . $topic) !== false) {
            return;
        }
        set_transient('perfbase_logged_' . $topic, 1, 3600);

        self::log($config, $message);
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function limit(array $config, string $key, int $default): float
    {
        $value = $config[$key] ?? $default;

        return is_numeric($value) && $value > 0 ? (float) $value : $default;
    }

    /** What a trace adds to the body of a request, at most. */
    protected static function bytesInRequest(int $payloadBytes): int
    {
        return $payloadBytes + self::FRAME_BYTES;
    }

    /** The name of the cached size. */
    abstract protected function bytesKey(): string;

    /**
     * @param array{id: string, w: int, v: string, t: string} $header
     */
    abstract protected function write(array $header, string $payload): void;

    abstract public function count(): int;

    abstract public function bytes(): int;

    /** The payload of the trace that came last, which stays where it is. */
    abstract public function newest(): ?string;

    /**
     * Claim the oldest free traces for one request. Damaged ones are removed.
     *
     * @return array{traces: array<int, array<string, mixed>>, damaged: int}|null Null when nothing is free
     */
    abstract public function claim(string $token): ?array;

    /** Free again whatever is still claimed with this token. */
    abstract public function release(string $token): void;

    /** @param array<int, int|string> $keys */
    abstract public function delete(array $keys): void;

    /** Delete unclaimed traces older than the given time, return how many. */
    abstract public function expire(int $before): int;

    abstract public function clear(): int;
}

<?php

namespace Perfbase\WordPress\Buffer;

if (!defined('ABSPATH')) {
    exit;
}

// The table name comes from $wpdb->prefix and a constant; every value is passed through prepare().
// phpcs:disable WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders

/**
 * One row per trace, in a table of each site. Every step is a single statement:
 * no transaction and no lock is held while a trace is sent.
 */
class DatabaseBuffer extends TraceBuffer
{
    /** Set when the table exists. Raise the value when the table changes. */
    public const VERSION_OPTION = 'perfbase_buffer_table';

    private const VERSION = '1';

    /** How much payload is fetched at once: MySQL holds a whole result in memory. */
    private const FETCH_BYTES = 2097152;

    public static function table(): string
    {
        global $wpdb;

        return $wpdb->prefix . 'perfbase_traces';
    }

    /**
     * Whether the table is there, creating it the first time. A failure is
     * not tried again for an hour.
     */
    public static function ready(): bool
    {
        if (get_option(self::VERSION_OPTION) === self::VERSION) {
            return true;
        }

        if (get_transient('perfbase_table_failed') !== false) {
            return false;
        }

        if (self::install()) {
            return true;
        }

        set_transient('perfbase_table_failed', 1, 3600);

        return false;
    }

    public static function install(): bool
    {
        global $wpdb;

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $table = self::table();
        // dbDelta() reads this text itself: one column per line, two spaces after PRIMARY KEY.
        $sql = "CREATE TABLE $table (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  uuid char(36) NOT NULL,
  payload longtext NOT NULL,
  extension_version varchar(64) NOT NULL,
  wire_version smallint(5) unsigned NOT NULL,
  created_at bigint(20) unsigned NOT NULL,
  size int(10) unsigned NOT NULL,
  claim varchar(32) DEFAULT NULL,
  claimed_until bigint(20) unsigned DEFAULT NULL,
  PRIMARY KEY  (id),
  KEY pending (created_at,id),
  KEY claim (claim)
) " . $wpdb->get_charset_collate() . ';';

        $suppressed = $wpdb->suppress_errors(true);
        try {
            dbDelta($sql);
            $exists = self::exists();
        } finally {
            $wpdb->suppress_errors($suppressed);
        }

        if ($exists) {
            update_option(self::VERSION_OPTION, self::VERSION);
        }

        return $exists;
    }

    public static function exists(): bool
    {
        global $wpdb;

        $table = self::table();

        return $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) === $table;
    }

    public static function drop(): void
    {
        global $wpdb;

        $wpdb->query('DROP TABLE IF EXISTS ' . self::table());
        delete_option(self::VERSION_OPTION);
    }

    protected function write(array $header, string $payload): void
    {
        global $wpdb;

        try {
            $this->run($wpdb->prepare(
                'INSERT INTO ' . self::table()
                . ' (uuid, payload, extension_version, wire_version, created_at, size)'
                . ' VALUES (%s, %s, %s, %d, %d, %d)',
                $header['id'],
                // Text, because wpdb refuses bytes that are not valid in the column's character set.
                base64_encode($payload),
                $header['v'],
                $header['w'],
                // A number: the SQLite drop-in rewrites text that looks like a date.
                (int) strtotime($header['t']),
                strlen($payload)
            ));
        } finally {
            // wpdb keeps the last statement, and this one holds the trace.
            $wpdb->flush();
        }
    }

    protected function storingFailed(): void
    {
        // A copied or restored site may have the option and not the table.
        if (!self::exists()) {
            delete_option(self::VERSION_OPTION);
        }
    }

    protected function bytesKey(): string
    {
        return 'perfbase_bytes_database';
    }

    public function count(): int
    {
        $rows = $this->rows('SELECT COUNT(*) AS total FROM ' . self::table());

        return (int) ($rows[0]['total'] ?? 0);
    }

    public function bytes(): int
    {
        $rows = $this->rows('SELECT SUM(size) AS total FROM ' . self::table());

        return (int) ($rows[0]['total'] ?? 0);
    }

    public function newest(): ?string
    {
        global $wpdb;

        $table = self::table();
        // The id first: MySQL cannot sort rows that carry large payloads.
        $last = $this->rows("SELECT id FROM $table ORDER BY created_at DESC, id DESC LIMIT 1");

        if ($last === []) {
            return null;
        }

        $rows = $this->rows($wpdb->prepare("SELECT payload FROM $table WHERE id = %d", (int) $last[0]['id']));
        $payload = $rows === [] ? false : base64_decode((string) $rows[0]['payload'], true);
        $wpdb->flush();

        return $payload === false ? null : $payload;
    }

    public function claim(string $token): ?array
    {
        global $wpdb;

        $table = self::table();
        $now = time();
        $free = $wpdb->prepare('(claim IS NULL OR claimed_until <= %d)', $now);
        $candidates = $this->rows(
            "SELECT id, size FROM $table WHERE $free ORDER BY created_at, id LIMIT " . self::BATCH_TRACES
        );

        if ($candidates === []) {
            return null;
        }

        $ids = [];
        $bytes = self::BODY_BYTES;
        $groups = [];
        $group = 0;
        $groupBytes = 0;
        foreach ($candidates as $row) {
            $size = (int) $row['size'];
            $bytes += self::bytesInRequest($size);
            if ($ids !== [] && $bytes > self::BATCH_BYTES) {
                break;
            }

            if ($groupBytes > 0 && $groupBytes + $size > self::FETCH_BYTES) {
                $group++;
                $groupBytes = 0;
            }
            $groupBytes += $size;
            $ids[] = $groups[$group][] = (int) $row['id'];
        }

        // The condition is checked again on each row, so another run cannot claim it too.
        $this->run(
            $wpdb->prepare("UPDATE $table SET claim = %s, claimed_until = %d", $token, $now + self::CLAIM_SECONDS)
            . ' WHERE id IN (' . implode(',', $ids) . ") AND $free"
        );

        $traces = [];
        $damaged = [];
        foreach ($groups as $group) {
            $rows = $this->rows(
                "SELECT * FROM $table WHERE id IN (" . implode(',', $group) . ')'
                . $wpdb->prepare(' AND claim = %s ORDER BY created_at, id', $token)
            );
            $wpdb->flush();

            // Each row is dropped once decoded, so no payload is held as text and bytes.
            while (($row = array_shift($rows)) !== null) {
                $payload = base64_decode((string) $row['payload'], true);

                $trace = [
                    'key' => (int) $row['id'],
                    'id' => (string) $row['uuid'],
                    'w' => (int) $row['wire_version'],
                    'v' => (string) $row['extension_version'],
                    't' => gmdate('Y-m-d\TH:i:s\Z', (int) $row['created_at']),
                    'payload' => $payload,
                ];

                if (
                    $payload === false
                    || $payload === ''
                    || strlen($payload) !== (int) $row['size']
                    || $trace['id'] === ''
                    || $trace['v'] === ''
                    || $trace['w'] <= 0
                    || self::header($trace) === null
                ) {
                    $damaged[] = $trace['key'];
                    continue;
                }

                $traces[] = $trace;
            }
        }

        $this->delete($damaged);

        return ['traces' => $traces, 'damaged' => count($damaged)];
    }

    public function release(string $token): void
    {
        global $wpdb;

        $this->run($wpdb->prepare(
            'UPDATE ' . self::table() . ' SET claim = NULL, claimed_until = NULL WHERE claim = %s',
            $token
        ));
    }

    public function delete(array $keys): void
    {
        if ($keys !== []) {
            $this->run('DELETE FROM ' . self::table() . ' WHERE id IN (' . implode(',', array_map('intval', $keys)) . ')');
        }
    }

    public function expire(int $before): int
    {
        global $wpdb;

        return $this->run($wpdb->prepare(
            'DELETE FROM ' . self::table() . ' WHERE (claim IS NULL OR claimed_until <= %d) AND created_at < %d',
            time(),
            $before
        ));
    }

    public function clear(): int
    {
        return $this->run('DELETE FROM ' . self::table());
    }

    /**
     * Run a statement and return the number of rows it changed. wpdb must not
     * report a failure itself: it writes the whole statement, trace included,
     * to the error log.
     */
    private function run(string $sql): int
    {
        global $wpdb;

        $suppressed = $wpdb->suppress_errors(true);
        try {
            $result = $wpdb->query($sql);
        } finally {
            $wpdb->suppress_errors($suppressed);
        }

        if ($result === false) {
            throw new BufferException('The database refused a statement');
        }

        return (int) $result;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function rows(string $sql): array
    {
        global $wpdb;

        $suppressed = $wpdb->suppress_errors(true);
        try {
            $rows = $wpdb->get_results($sql, 'ARRAY_A');
            $failed = $wpdb->last_error !== '' || !is_array($rows);
        } finally {
            $wpdb->suppress_errors($suppressed);
        }

        if ($failed) {
            throw new BufferException('The database refused a statement');
        }

        return $rows;
    }
}

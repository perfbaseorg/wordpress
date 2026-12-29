<?php

namespace Perfbase\WordPress\Cli;

if (!defined('ABSPATH')) {
    exit;
}

use Perfbase\WordPress\Buffer\DatabaseBuffer;
use Perfbase\WordPress\Buffer\FileBuffer;
use Perfbase\WordPress\Buffer\Sending;
use Perfbase\WordPress\Buffer\TraceBuffer;
use Perfbase\WordPress\PerfbasePlugin;

/**
 * Sends or deletes the traces Perfbase has buffered.
 */
class PerfbaseCommand
{
    private PerfbasePlugin $plugin;

    private Sending $sending;

    public function __construct(PerfbasePlugin $plugin, Sending $sending)
    {
        $this->plugin = $plugin;
        $this->sending = $sending;
    }

    /**
     * Send the buffered traces to Perfbase.
     *
     * ## OPTIONS
     *
     * [--dry-run]
     * : Show what is waiting and send nothing.
     *
     * ## EXAMPLES
     *
     *     wp perfbase sync
     *
     * @param array<int, string> $args
     * @param array<string, mixed> $options
     */
    public function sync($args, $options): void
    {
        // These commands are never profiled: each run would leave a new trace to send.
        $this->plugin->discard_trace();

        $config = $this->plugin->get_config();
        $problem = TraceBuffer::problem($config);

        if ($problem !== null) {
            \WP_CLI::error('Perfbase: ' . $problem);
        }

        $buffer = TraceBuffer::make($config);

        if ($buffer === null) {
            \WP_CLI::log('Traces are sent at once (sending mode "sync"), nothing is buffered.');
            return;
        }

        if (!empty($options['dry-run'])) {
            try {
                \WP_CLI::log(sprintf('%d traces waiting (%d bytes).', $buffer->count(), $buffer->bytes()));
            } catch (\Throwable $e) {
                $this->fail($config, $e);
            }
            return;
        }

        if (!$this->sending->maySend($config)) {
            \WP_CLI::log('Profiling is off or there is no API key: nothing was sent.');
            return;
        }

        $result = $this->sending->send();

        if ($result['error'] !== null) {
            \WP_CLI::error('Perfbase: ' . $result['error']);
        }

        \WP_CLI::log(sprintf('Sent %d traces.', $result['sent']));
    }

    /**
     * Delete the buffered traces without sending them.
     *
     * Clears the table and the trace folder, whichever mode is chosen now.
     *
     * ## OPTIONS
     *
     * [--yes]
     * : Do not ask first.
     *
     * @param array<int, string> $args
     * @param array<string, mixed> $options
     */
    public function clear($args, $options): void
    {
        $this->plugin->discard_trace();

        $config = $this->plugin->get_config();
        $buffers = [];

        if (DatabaseBuffer::exists()) {
            $buffers[] = new DatabaseBuffer($config);
        }
        if (FileBuffer::pathProblem((string) ($config['buffer_path'] ?? '')) === null) {
            $buffers[] = new FileBuffer($config);
        }

        $waiting = 0;
        try {
            foreach ($buffers as $buffer) {
                $waiting += $buffer->count();
            }
        } catch (\Throwable $e) {
            $this->fail($config, $e);
        }

        if ($waiting === 0) {
            \WP_CLI::log('Nothing is waiting.');
            return;
        }

        \WP_CLI::confirm(sprintf('Delete %d waiting traces unsent?', $waiting), $options);

        $deleted = 0;
        foreach ($buffers as $buffer) {
            $deleted += $buffer->clear();
            $buffer->renewCachedBytes();
        }

        \WP_CLI::log(sprintf('Deleted %d traces.', $deleted));
    }

    /**
     * @param array<string, mixed> $config
     */
    private function fail(array $config, \Throwable $e): void
    {
        $message = sprintf('the buffer cannot be read (%s).', TraceBuffer::reason($e));
        TraceBuffer::log($config, $message);
        \WP_CLI::error('Perfbase: ' . $message);
    }
}

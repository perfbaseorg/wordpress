<?php

namespace Perfbase\WordPress\Cli;

if (!defined('ABSPATH')) {
    exit;
}

use Perfbase\WordPress\Buffer\DatabaseBuffer;
use Perfbase\WordPress\Buffer\FileBuffer;
use Perfbase\WordPress\Buffer\Sending;
use Perfbase\WordPress\Buffer\TraceBuffer;
use Perfbase\WordPress\Lifecycle\CliLifecycle;
use Perfbase\WordPress\PerfbasePlugin;
use Perfbase\WordPress\Support\TraceText;

/**
 * Sends, prints or deletes Perfbase traces.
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
     * Print what a trace holds, without sending it.
     *
     * Without --run, the newest trace that waits to be sent.
     *
     * ## OPTIONS
     *
     * [--run=<command>]
     * : Run this WP-CLI command, print its trace and send nothing.
     *
     * ## EXAMPLES
     *
     *     wp perfbase show
     *     wp perfbase show --run="post list"
     *
     * @param array<int, string> $args
     * @param array<string, mixed> $options
     */
    public function show($args, $options): void
    {
        $this->plugin->discard_trace();

        if (!function_exists('perfbase_decode')) {
            \WP_CLI::error('The installed Perfbase extension cannot print traces. Update it, then try again.');
        }

        if (isset($options['run'])) {
            $this->showRun((string) $options['run']);
            return;
        }

        $this->showNewest();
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

    private function showNewest(): void
    {
        $config = $this->plugin->get_config();
        $problem = TraceBuffer::problem($config);

        if ($problem !== null) {
            \WP_CLI::error('Perfbase: ' . $problem);
        }

        $buffer = TraceBuffer::make($config);

        if ($buffer === null) {
            \WP_CLI::error('Traces are sent at once, so none is waiting. Name a command: wp perfbase show --run="..."');
        }

        try {
            $newest = $buffer->newest();
        } catch (\Throwable $e) {
            $this->fail($config, $e);
            return;
        }

        if ($newest === null) {
            \WP_CLI::log('No trace is waiting.');
            return;
        }

        if (!$this->printTraces([$newest])) {
            \WP_CLI::halt(1);
        }
    }

    /**
     * Run a command in this process and print its trace.
     */
    private function showRun(string $line): void
    {
        $typed = self::split($line);
        // With or without the `wp` in front.
        if (($typed[0] ?? '') === 'wp') {
            array_shift($typed);
        }
        list($words, $named) = \WP_CLI::get_configurator()->parse_args($typed);

        if ($words === []) {
            \WP_CLI::error('Name a command: wp perfbase show --run="..."');
        }

        $found = \WP_CLI::get_runner()->find_command_to_run($words);
        if (is_string($found)) {
            \WP_CLI::error($found);
        }

        $lifecycle = new CliLifecycle(substr(sanitize_text_field((string) $words[0]), 0, 128), $this->plugin);
        $this->plugin->record_command($lifecycle);

        $printed = null;
        $print = function () use ($lifecycle, &$printed): bool {
            if ($printed === null) {
                $this->plugin->on_shutdown();
                $traces = $lifecycle->recorded();
                $printed = $this->printTraces($traces) && $traces !== [];

                if ($traces === []) {
                    \WP_CLI::warning(
                        'Nothing was recorded. Profiling needs to be on, with an API key, and WP-CLI commands '
                        . 'profiled ("profile_cli") and not left out by the include and exclude lists.'
                    );
                }
            }

            return $printed;
        };

        // For a command that ends the process: its status stays, and WordPress
        // has finished the trace by the time this runs.
        register_shutdown_function($print);

        try {
            // Not runcommand(): older WP-CLI leaves the quotes in --name="two words".
            \WP_CLI::get_runner()->run_command($words, $named, ['back_compat_conversions' => true]);
        } finally {
            $succeeded = $print();
        }

        if (!$succeeded) {
            \WP_CLI::halt(1);
        }
    }

    /**
     * The words of a command line, with quotes as a shell reads them.
     *
     * @return array<int, string>
     */
    private static function split(string $line): array
    {
        preg_match_all('/(?:[^\s"\']+|"[^"]*"|\'[^\']*\')+/', $line, $matches);

        return array_map(static function (string $word): string {
            return (string) preg_replace('/"([^"]*)"|\'([^\']*)\'/', '$1$2', $word);
        }, $matches[0]);
    }

    /**
     * @param array<int, string> $traces
     */
    private function printTraces(array $traces): bool
    {
        foreach ($traces as $payload) {
            $trace = perfbase_decode($payload);
            if ($trace === false) {
                \WP_CLI::warning('The trace is damaged.');
                return false;
            }

            // line() leaves colour tags as they are, and TraceText takes out control characters.
            foreach (TraceText::lines($trace) as $text) {
                \WP_CLI::line($text);
            }
        }

        return true;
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

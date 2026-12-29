<?php

namespace Perfbase\WordPress\Tests\Buffer;

use Perfbase\WordPress\Buffer\DatabaseBuffer;
use Perfbase\WordPress\Buffer\Sending;
use Perfbase\WordPress\Buffer\TraceBuffer;
use Perfbase\WordPress\Lifecycle\CliLifecycle;
use Perfbase\WordPress\PerfbasePlugin;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once __DIR__ . '/FakeExtension.php';

/**
 * A real WordPress, a real database, and a small ingest in its own process.
 */
abstract class BufferTestCase extends TestCase
{
    /** @var array<string, \WP_Hook>|null The hooks as WordPress loaded them. */
    private static ?array $hooks = null;

    protected string $directory;

    protected string $log;

    protected FakeExtension $extension;

    protected PerfbasePlugin $plugin;

    /** @var array<string, resource> */
    private array $processes = [];

    private string $errorLog = '';

    protected function setUp(): void
    {
        global $wp_filter, $wpdb;

        if (self::$hooks === null) {
            self::$hooks = [];
            foreach ($wp_filter as $name => $hook) {
                self::$hooks[$name] = clone $hook;
            }
        }
        $wp_filter = [];
        foreach (self::$hooks as $name => $hook) {
            $wp_filter[$name] = clone $hook;
        }

        $this->directory = sys_get_temp_dir() . '/perfbase-test-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/ingest', 0700, true);
        $this->log = $this->directory . '/error.log';
        touch($this->log);
        $this->errorLog = (string) ini_set('error_log', $this->log);

        $this->resetSite();
        putenv('PERFBASE_TEST_INGEST');
        $wpdb->suppress_errors(false);
    }

    protected function tearDown(): void
    {
        foreach (array_keys($this->processes) as $name) {
            $this->stop($name);
        }
        putenv('PERFBASE_TEST_INGEST');
        ini_set('error_log', $this->errorLog);
        exec('rm -rf ' . escapeshellarg($this->directory));
    }

    protected function resetSite(): void
    {
        global $wpdb;

        DatabaseBuffer::drop();
        delete_option('perfbase_settings');
        wp_clear_scheduled_hook(Sending::CRON_HOOK);
        $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient%perfbase%'");
        wp_cache_flush();

        // TraceBuffer remembers within one process what it already logged.
        $logged = new \ReflectionProperty(TraceBuffer::class, 'loggedAt');
        $logged->setAccessible(true);
        $logged->setValue(null, []);
    }

    /**
     * Save settings and start the plugin with them, as a new request would.
     *
     * @param array<string, mixed> $settings
     */
    protected function configure(array $settings = []): PerfbasePlugin
    {
        $settings += [
            'enabled' => true,
            'api_key' => 'test-key',
            'api_url' => 'https://ingest.test',
            'sample_rate' => 1.0,
            'timeout' => 5,
            'profile_cli' => true,
            'sending_mode' => 'database',
            'buffer_path' => $this->directory . '/buffer',
        ];
        update_option('perfbase_settings', $settings);

        $this->extension = new FakeExtension();
        $this->plugin = new PerfbasePlugin(null, null, $this->extension);
        $this->plugin->init();

        return $this->plugin;
    }

    /** One profiled unit of work, from start to stop. */
    protected function trace(string $name = 'first', ?callable $during = null): void
    {
        $lifecycle = new CliLifecycle($name, $this->plugin);
        $lifecycle->setExtension($this->extension);
        $lifecycle->startProfiling();
        if ($during !== null) {
            $during($lifecycle);
        }
        $lifecycle->stopProfiling();
    }

    protected function buffer(): TraceBuffer
    {
        $buffer = TraceBuffer::make($this->plugin->get_config());
        $this->assertNotNull($buffer, 'No buffer: ' . $this->logged());

        return $buffer;
    }

    /**
     * Everything waiting, oldest first, without keeping it claimed.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function waiting(): array
    {
        $buffer = $this->buffer();
        $traces = [];
        while (($batch = $buffer->claim('looking')) !== null) {
            $traces = array_merge($traces, $batch['traces']);
        }
        $buffer->release('looking');

        return $traces;
    }

    /** @return array{sent: int, error: string|null} */
    protected function send(): array
    {
        return (new Sending($this->plugin))->send();
    }

    protected function logged(): string
    {
        clearstatcache();

        return (string) file_get_contents($this->log);
    }

    /** @return array<string, array{string}> */
    public static function stores(): array
    {
        return ['database' => ['database'], 'file' => ['file']];
    }

    /** @return array<string, array{string}> */
    public static function modes(): array
    {
        return ['sync' => ['sync']] + self::stores();
    }

    // ------------------------------------------------------------------
    // The ingest and other processes
    // ------------------------------------------------------------------

    protected function startIngest(): string
    {
        $port = $this->freePort();
        $this->start(
            'ingest',
            [PHP_BINARY, '-d', 'post_max_size=0', '-d', 'memory_limit=256M', '-S', "127.0.0.1:$port", __DIR__ . '/wp/ingest.php'],
            ['INGEST_DIR' => $this->directory . '/ingest']
        );
        $this->waitForPort($port);
        putenv("PERFBASE_TEST_INGEST=http://127.0.0.1:$port");

        return "http://127.0.0.1:$port";
    }

    /** What the ingest says: a status, or `status` and `statuses` per trace. */
    protected function ingestAnswers($answer): void
    {
        file_put_contents($this->directory . '/ingest/answer', json_encode($answer));
    }

    /** @return array<int, array<string, mixed>> */
    protected function requests(): array
    {
        clearstatcache();
        $requests = [];
        $files = glob($this->directory . '/ingest/request-*.json') ?: [];
        sort($files);
        foreach ($files as $file) {
            $requests[] = json_decode((string) file_get_contents($file), true);
        }

        return $requests;
    }

    /** @return array<int, string> */
    protected function sentHashes(): array
    {
        $hashes = [];
        foreach ($this->requests() as $request) {
            $hashes = array_merge($hashes, array_column($request['traces'], 'sha1'));
        }

        return $hashes;
    }

    protected function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);

        return $port;
    }

    protected function waitForPort(int $port): void
    {
        $this->waitFor(static function () use ($port): bool {
            $socket = @fsockopen('127.0.0.1', $port);

            return $socket !== false && fclose($socket);
        });
    }

    /**
     * @param array<int, string> $command
     * @param array<string, string> $environment
     */
    protected function start(string $name, array $command, array $environment = []): void
    {
        $output = ['file', $this->directory . "/$name.log", 'a'];
        $process = proc_open($command, [1 => $output, 2 => $output], $pipes, getenv('PERFBASE_SITE'), $environment + getenv());
        if (!is_resource($process)) {
            throw new RuntimeException('Cannot start a process');
        }
        $this->processes[$name] = $process;
    }

    /** A process running sending as WP-Cron would, with a gate to start several at once. */
    protected function startSender(string $name, string $apiKey, string $gate = '', array $php = []): void
    {
        $this->start(
            $name,
            array_merge([PHP_BINARY], $php, [__DIR__ . '/wp/sender.php']),
            ['PERFBASE_SENDER_KEY' => $apiKey, 'PERFBASE_SENDER_GATE' => $gate]
        );
    }

    protected function finish(string $name): int
    {
        $code = -1;
        $this->waitFor(function () use ($name, &$code): bool {
            $status = proc_get_status($this->processes[$name]);
            $code = $status['exitcode'];

            return !$status['running'];
        });
        proc_close($this->processes[$name]);
        unset($this->processes[$name]);

        return $code;
    }

    /** By the process's own handle, so only what this test started. */
    protected function stop(string $name): void
    {
        if (isset($this->processes[$name])) {
            proc_terminate($this->processes[$name], 9);
            proc_close($this->processes[$name]);
            unset($this->processes[$name]);
        }
    }

    /** @param array<int, string> $arguments */
    protected function wp(array $arguments, string $input = '', array $environment = []): array
    {
        $cli = (string) getenv('PERFBASE_WP_CLI');
        if ($cli === '') {
            $this->markTestSkipped('No WP-CLI given.');
        }
        $command = array_merge([PHP_BINARY, $cli, '--path=' . getenv('PERFBASE_SITE'), '--allow-root', '--no-color'], $arguments);
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $environment + ['PERFBASE_HOME' => 'http://example.test'] + getenv());
        fwrite($pipes[0], $input);
        fclose($pipes[0]);
        $output = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);

        return [proc_close($process), $output];
    }

    protected function output(string $name): string
    {
        clearstatcache();

        return (string) @file_get_contents($this->directory . "/$name.log");
    }

    protected function waitFor(callable $condition): void
    {
        $until = microtime(true) + 120;
        while (!$condition()) {
            if (microtime(true) > $until) {
                $logs = $this->logged();
                foreach (glob($this->directory . '/*.log') ?: [] as $log) {
                    $logs .= "\n$log: " . substr((string) file_get_contents($log), -1500);
                }
                $this->fail('Timed out. ' . substr($logs, -3000));
            }
            usleep(20000);
        }
    }
}

<?php

namespace Perfbase\WordPress\Tests\Buffer;

use Perfbase\WordPress\Buffer\Sending;

/**
 * The test site served by a web server, and WP-CLI, as a visitor and an
 * administrator use them.
 */
class SiteTest extends BufferTestCase
{
    private string $site = '';

    protected function setUp(): void
    {
        if (getenv('PERFBASE_MULTISITE')) {
            $this->markTestSkipped('Single site.');
        }
        parent::setUp();
    }

    /** @param array<string, string> $environment */
    private function startSite(array $environment = [], array $php = []): void
    {
        $port = $this->freePort();
        $this->site = "http://127.0.0.1:$port";
        $this->start(
            'site',
            array_merge([PHP_BINARY], $php, ['-S', "127.0.0.1:$port", '-t', (string) getenv('PERFBASE_SITE')]),
            $environment + ['PERFBASE_HOME' => $this->site]
        );
        $this->waitForPort($port);
    }

    private function visit(string $path): string
    {
        $body = @file_get_contents($this->site . $path, false, stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 90]]));
        $this->assertStringContainsString(' 200 ', $http_response_header[0] ?? '', $this->output('site') . $this->logged());

        return (string) $body;
    }

    private function quietCron(): void
    {
        // Only our own event may be due: what WordPress itself schedules is put an hour ahead.
        wp_cache_flush();
        $hooks = ['wp_version_check', 'wp_update_plugins', 'wp_update_themes', 'recovery_mode_clean_expired_keys', 'wp_privacy_delete_old_export_files'];
        foreach (_get_cron_array() as $due) {
            $hooks = array_merge($hooks, array_keys($due));
        }
        foreach (array_unique($hooks) as $hook) {
            wp_clear_scheduled_hook($hook);
            if ($hook !== Sending::CRON_HOOK) {
                wp_schedule_event(time() + 3600, 'daily', $hook);
            }
        }
    }

    /** @dataProvider stores */
    public function testAPageViewIsStoredAndWpCronSendsIt(string $mode): void
    {
        $this->startIngest();
        $this->configure(['sending_mode' => $mode]);
        $this->startSite();
        $this->quietCron();

        $this->visit('/?visited=first&token=jane-secret');

        $this->assertSame([], $this->requests());
        wp_cache_flush();
        $this->assertNotFalse(wp_next_scheduled(Sending::CRON_HOOK), 'The visit scheduled the event.');
        $this->assertCount(1, $this->waiting());
        $this->quietCron();
        wp_schedule_event(time() - 5, 'hourly', Sending::CRON_HOOK);

        $this->visit('/wp-cron.php');

        $this->assertCount(1, $this->requests(), $this->output('site') . $this->logged());
        $traces = $this->requests()[0]['traces'];
        $this->assertCount(1, $traces, 'The cron run that only sends left no trace.');
        $payload = (string) base64_decode($traces[0]['payload']);
        $this->assertStringContainsString('visited=first', $payload);
        $this->assertStringNotContainsString('jane-secret', $payload);
        $this->assertSame(0, $this->buffer()->count());
    }

    public function testACronRunWithOtherWorkIsProfiledAndSendingIsNotPartOfIt(): void
    {
        $this->startIngest();
        $this->configure();
        $this->buffer()->store('earlier', '1.0.0', 1);
        $this->startSite();
        $this->quietCron();
        wp_clear_scheduled_hook('wp_version_check');
        wp_schedule_event(time() - 20, 'hourly', 'wp_version_check');
        wp_schedule_event(time() - 5, 'hourly', Sending::CRON_HOOK);

        $this->visit('/wp-cron.php');

        $traces = $this->requests()[0]['traces'] ?? [];
        $this->assertCount(2, $traces, $this->output('site') . $this->logged());
        $cron = json_decode((string) base64_decode($traces[1]['payload']), true);
        $this->assertSame('cron', $cron['a']['source']);
        $this->assertStringNotContainsString('ingest.test', (string) json_encode($cron));
    }

    // ------------------------------------------------------------------
    // WP-CLI
    // ------------------------------------------------------------------

    /** @param array<int, string> $arguments */
    private function wp(array $arguments, string $input = ''): array
    {
        $cli = (string) getenv('PERFBASE_WP_CLI');
        if ($cli === '') {
            $this->markTestSkipped('No WP-CLI given.');
        }
        $command = array_merge([PHP_BINARY, $cli, '--path=' . getenv('PERFBASE_SITE'), '--allow-root', '--no-color'], $arguments);
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['PERFBASE_HOME' => 'http://example.test'] + getenv());
        fwrite($pipes[0], $input);
        fclose($pipes[0]);
        $output = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);

        return [proc_close($process), $output];
    }

    /** @dataProvider stores */
    public function testTheCommandsSendShowAndClear(string $mode): void
    {
        $this->startIngest();
        $this->configure(['sending_mode' => $mode]);
        $this->buffer()->store('one', '1.0.0', 1);
        $this->buffer()->store('two', '1.0.0', 1);

        [$code, $output] = $this->wp(['perfbase', 'sync', '--dry-run']);
        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('2 traces waiting', $output);
        $this->assertSame([], $this->requests());

        $this->ingestAnswers(503);
        [$code, $output] = $this->wp(['perfbase', 'sync']);
        $this->assertSame(1, $code, $output);
        $this->assertStringContainsString('the ingest answered 503', $output);

        $this->ingestAnswers(200);
        [$code, $output] = $this->wp(['perfbase', 'sync']);
        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('Sent 2 traces.', $output);
        wp_cache_flush();
        $this->assertSame(0, $this->buffer()->count(), 'The commands left no trace of their own.');

        [$code, $output] = $this->wp(['perfbase', 'sync']);
        $this->assertSame([0, true], [$code, strpos($output, 'Sent 0 traces.') !== false], $output);

        $this->buffer()->store('three', '1.0.0', 1);
        [$code, $output] = $this->wp(['perfbase', 'clear'], "n\n");
        $this->assertStringContainsString('Delete 1 waiting traces unsent?', $output);
        $this->assertSame(1, $this->buffer()->count());

        [$code, $output] = $this->wp(['perfbase', 'clear', '--yes']);
        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('Deleted 1 traces.', $output);
        $this->assertSame(0, $this->buffer()->count());

        [$code, $output] = $this->wp(['perfbase', 'clear']);
        $this->assertStringContainsString('Nothing is waiting.', $output);
    }

    public function testTheAdviceOfAFolderThatCannotBeReadReachesTheOperator(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root can read every folder.');
        }
        $this->configure(['sending_mode' => 'file']);
        $this->buffer()->store('secretPayload', '1.0.0', 1);
        $folder = $this->directory . '/buffer/site-1';
        chmod($folder, 0);

        try {
            $shown = [(string) $this->send()['error'], $this->logged()];
            foreach ([['sync'], ['sync', '--dry-run'], ['clear', '--yes']] as $command) {
                [$code, $output] = $this->wp(array_merge(['perfbase'], $command));
                $this->assertSame(1, $code, $output);
                $shown[] = $output;
            }

            foreach ($shown as $text) {
                $this->assertStringContainsString('Run `wp perfbase sync` as the user of your site.', $text);
                $this->assertStringNotContainsString('secretPayload', $text);
            }
        } finally {
            chmod($folder, 0700);
        }
    }

    public function testTheCommandsExplainWhyNothingIsSent(): void
    {
        $this->configure(['sending_mode' => 'sync']);
        [$code, $output] = $this->wp(['perfbase', 'sync']);
        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('nothing is buffered', $output);

        $this->configure(['sending_mode' => 'file', 'buffer_path' => '']);
        [$code, $output] = $this->wp(['perfbase', 'sync']);
        $this->assertSame(1, $code, $output);
        $this->assertStringContainsString('PERFBASE_BUFFER_PATH', $output);

        $this->configure(['enabled' => false]);
        [$code, $output] = $this->wp(['perfbase', 'sync']);
        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('nothing was sent', $output);
    }

    /** `wp cron event run`, as many real cron jobs call it, leaves no trace when only sending is due. */
    public function testWpCronRunThroughTheCommandLineSends(): void
    {
        $this->startIngest();
        $this->configure();
        $this->buffer()->store('one', '1.0.0', 1);
        $this->quietCron();
        wp_schedule_event(time() - 5, 'hourly', Sending::CRON_HOOK);

        [$code, $output] = $this->wp(['cron', 'event', 'run', '--due-now']);

        $this->assertSame(0, $code, $output . $this->logged());
        $this->assertSame([sha1('one')], $this->sentHashes(), $output);
        wp_cache_flush();
        $this->assertSame(0, $this->buffer()->count());
    }

    // ------------------------------------------------------------------
    // The real extension
    // ------------------------------------------------------------------

    /**
     * Two page views in one web server process, traced by ext-perfbase itself.
     *
     * @dataProvider stores
     */
    public function testTracesOfTheRealExtensionAreStoredAndSent(string $mode): void
    {
        $extension = (string) getenv('PERFBASE_REAL_EXTENSION_SO');
        if ($extension === '') {
            $this->markTestSkipped('No ext-perfbase given.');
        }
        $this->startIngest();
        file_put_contents($this->directory . '/ingest/keep-body', '1');
        $this->configure(['sending_mode' => $mode]);
        $this->startSite(['PERFBASE_REAL_EXTENSION' => '1'], ['-d', "extension=$extension"]);
        $this->quietCron();

        $this->visit('/?visit=alpha');
        $this->visit('/?visit=beta');
        $this->quietCron();
        wp_schedule_event(time() - 5, 'hourly', Sending::CRON_HOOK);
        $this->visit('/wp-cron.php');

        $traces = $this->requests()[0]['traces'] ?? [];
        $this->assertCount(2, $traces, $this->output('site') . $this->logged());
        $raw = [];
        foreach (glob($this->directory . '/ingest/*.bin') ?: [] as $file) {
            $raw[] = $file;
        }
        $this->assertCount(1, $raw);
        $body = (string) file_get_contents($raw[0]);
        $payloads = [];
        for ($offset = 4; $offset < strlen($body);) {
            $offset += 4 + unpack('N', substr($body, $offset, 4))[1];
            $length = unpack('N', substr($body, $offset, 4))[1];
            $payloads[] = substr($body, $offset + 4, $length);
            $offset += 4 + $length;
        }
        foreach (['alpha' => 'beta', 'beta' => 'alpha'] as $own => $other) {
            $found = array_values(array_filter($payloads, static function (string $payload) use ($own): bool {
                return strpos((string) brotli_uncompress($payload), "visit=$own") !== false;
            }));
            $this->assertCount(1, $found);
            $trace = msgpack_unpack((string) brotli_uncompress($found[0]));
            $this->assertArrayHasKey('feature_flags', $trace['a']);
            // The call trees, under `tb` in newer builds of the extension.
            $this->assertNotEmpty($trace['tb'] ?? $trace['t'] ?? []);
            $this->assertStringNotContainsString("visit=$other", (string) brotli_uncompress($found[0]));
        }
    }
}

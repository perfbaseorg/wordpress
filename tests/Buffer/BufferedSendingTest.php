<?php

namespace Perfbase\WordPress\Tests\Buffer;

use Perfbase\SDK\Config;
use Perfbase\SDK\Http\ApiClient;
use Perfbase\SDK\Http\HttpClientInterface;
use Perfbase\SDK\Perfbase;
use Perfbase\SDK\SubmitResult;
use Perfbase\WordPress\Buffer\DatabaseBuffer;
use Perfbase\WordPress\Buffer\FileBuffer;
use Perfbase\WordPress\Buffer\Sending;
use Perfbase\WordPress\Buffer\TraceBuffer;
use Perfbase\WordPress\PerfbaseAdmin;

/**
 * Storing, limits, sending, settings and clean-up, on one site.
 */
class BufferedSendingTest extends BufferTestCase
{
    protected function setUp(): void
    {
        if (getenv('PERFBASE_MULTISITE')) {
            $this->markTestSkipped('Single site.');
        }
        parent::setUp();
    }

    // ------------------------------------------------------------------
    // Sending at once stays as it was
    // ------------------------------------------------------------------

    public function testSyncSendsThroughTheSdkAsBeforeAndStoresNothing(): void
    {
        $this->configure(['sending_mode' => 'sync']);
        $http = new class () implements HttpClientInterface {
            /** @var array<int, array<string, mixed>> */
            public array $posts = [];

            public function post(string $uri, array $options = []): SubmitResult
            {
                $this->posts[] = [$uri, $options];

                return SubmitResult::success(202);
            }
        };
        $config = Config::new('test-key', 0, 'https://ingest.test', null, 5);
        $property = new \ReflectionProperty($this->plugin, 'perfbase');
        $property->setAccessible(true);
        $property->setValue($this->plugin, new Perfbase($config, $this->extension, new ApiClient($config, $http)));

        $this->trace();
        do_action('init');

        $this->assertCount(1, $http->posts);
        $this->assertSame('/v1/submit', $http->posts[0][0]);
        $this->assertSame('application/octet-stream', $http->posts[0][1]['headers']['Content-Type']);
        $this->assertFalse(DatabaseBuffer::exists());
        $this->assertDirectoryDoesNotExist($this->directory . '/buffer');
        $this->assertFalse(wp_next_scheduled(Sending::CRON_HOOK));
        $this->assertSame('', $this->logged());
    }

    public function testSettingsFromBeforeThisVersionKeepWorking(): void
    {
        update_option('perfbase_settings', ['enabled' => true, 'api_key' => 'test-key', 'sample_rate' => 1.0]);
        $this->plugin = new \Perfbase\WordPress\PerfbasePlugin(null, null, new FakeExtension());
        $this->plugin->init();
        $config = $this->plugin->get_config();

        $this->assertSame('sync', $config['sending_mode']);
        $this->assertSame([1, 100, 24, ''], [$config['sending_every_minutes'], $config['buffer_max_megabytes'], $config['buffer_max_age_hours'], $config['buffer_path']]);
        $this->assertNull(TraceBuffer::make($config));
        $this->assertSame('', $this->logged());
    }

    public function testAnUnknownModeIsReportedOnceAndSendsAtOnce(): void
    {
        $this->configure(['sending_mode' => 'redis']);

        $this->assertNull(TraceBuffer::make($this->plugin->get_config()));
        $this->assertNull(TraceBuffer::make($this->plugin->get_config()));

        $this->assertSame(1, substr_count($this->logged(), 'unknown sending mode, using sync'));
    }

    // ------------------------------------------------------------------
    // Storing
    // ------------------------------------------------------------------

    /** @dataProvider stores */
    public function testAFinishedTraceIsStoredAndNotSent(string $mode): void
    {
        $this->startIngest();
        $this->configure(['sending_mode' => $mode, 'flags' => 2048]);

        $this->trace();

        $this->assertSame([], $this->requests());
        $this->assertSame([], $this->extension->spans, 'The extension must be cleared.');
        $waiting = $this->waiting();
        $this->assertCount(1, $waiting);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/', $waiting[0]['id']);
        $this->assertSame([1, '1.0.152'], [$waiting[0]['w'], $waiting[0]['v']]);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $waiting[0]['t']);
        // As the SDK's submitTrace() records it.
        $this->assertSame('2048', json_decode($waiting[0]['payload'], true)['a']['feature_flags']);
    }

    /** @dataProvider modes */
    public function testTheSecondTraceHoldsNothingOfTheFirst(string $mode): void
    {
        // In sync the SDK really uploads, to an address where nothing listens.
        $this->configure(['sending_mode' => $mode, 'api_url' => 'https://127.0.0.1:' . $this->freePort()]);

        $this->trace('first-command', function ($lifecycle): void {
            $lifecycle->setAttribute('only.first', 'first-secret');
        });
        $this->assertSame([], $this->extension->spans);
        $this->assertSame([], $this->extension->attributes);
        $this->trace('second-command');
        $this->assertSame([], $this->extension->attributes);

        if ($mode === 'sync') {
            return;
        }
        $payloads = array_column($this->waiting(), 'payload');
        $this->assertCount(2, $payloads);
        $second = array_values(array_filter($payloads, function (string $payload): bool {
            return strpos($payload, 'second-command') !== false;
        }));
        $this->assertCount(1, $second);
        $this->assertStringNotContainsString('first', $second[0]);
    }

    /** @dataProvider stores */
    public function testAFullBufferDropsNewTracesAndSaysSoOnce(string $mode): void
    {
        $this->configure(['sending_mode' => $mode, 'buffer_max_megabytes' => 1]);
        $buffer = $this->buffer();

        $buffer->store(str_repeat('a', 700000), '1.0.0', 1);
        delete_transient($this->bytesKey($buffer));
        $buffer->store(str_repeat('b', 700000), '1.0.0', 1);
        $buffer->store(str_repeat('c', 700000), '1.0.0', 1);
        // A new request: nothing remembered but the transients.
        $logged = new \ReflectionProperty(TraceBuffer::class, 'loggedAt');
        $logged->setAccessible(true);
        $logged->setValue(null, []);
        $buffer->store(str_repeat('d', 700000), '1.0.0', 1);

        $this->assertSame(1, $buffer->count());
        $this->assertSame(1, substr_count($this->logged(), 'the trace buffer is full'));
    }

    private function bytesKey(TraceBuffer $buffer): string
    {
        $method = new \ReflectionMethod($buffer, 'bytesKey');
        $method->setAccessible(true);

        return (string) $method->invoke($buffer);
    }

    /** @dataProvider stores */
    public function testADamagedTraceIsRemovedAndTheOthersAreSent(string $mode): void
    {
        global $wpdb;

        $this->startIngest();
        $this->configure(['sending_mode' => $mode]);
        foreach (['one', 'two', 'three'] as $payload) {
            $this->buffer()->store($payload, '1.0.0', 1);
            usleep(2000);
        }

        if ($mode === 'database') {
            $wpdb->query('UPDATE ' . DatabaseBuffer::table() . " SET payload = '%%%' ORDER BY id LIMIT 1");
        } else {
            $files = glob($this->directory . '/buffer/site-1/*.trace');
            sort($files);
            file_put_contents($files[0], '{"cut');
        }

        $this->assertSame(['sent' => 2, 'error' => null], $this->send());

        $this->assertEqualsCanonicalizing([sha1('two'), sha1('three')], $this->sentHashes());
        $this->assertSame(0, $this->buffer()->count());
        $this->assertStringContainsString('removed 1 damaged traces', $this->logged());
    }

    /** @dataProvider stores */
    public function testATraceWithAHeaderTheIngestCannotReadIsDropped(string $mode): void
    {
        global $wpdb;

        if ($mode === 'database' && !getenv('PERFBASE_SQLITE')) {
            $this->markTestSkipped('MySQL cuts the columns to their length, so only SQLite can hold such a header.');
        }
        $this->startIngest();
        $this->configure(['sending_mode' => $mode]);
        $this->buffer()->store('one', '1.0.0', 1);
        $this->buffer()->store('two', '1.0.0', 1);
        $this->buffer()->store('long', str_repeat('9', 2000), 1);
        $bad = 1;
        if ($mode === 'database') {
            // Not UTF-8, so no JSON can be made of it. A file cannot hold this and still be read.
            $this->buffer()->store('bytes', '1.0.0', 1);
            $wpdb->query('UPDATE ' . DatabaseBuffer::table() . " SET extension_version = x'312eff'"
                . " WHERE payload = '" . base64_encode('bytes') . "'");
            $bad++;
        }
        $this->assertSame(['sent' => 2, 'error' => null], $this->send());

        $this->assertEqualsCanonicalizing([sha1('one'), sha1('two')], $this->sentHashes());
        $this->assertSame(0, $this->buffer()->count());
        $this->assertStringContainsString("removed $bad damaged traces", $this->logged());
        $this->assertStringNotContainsString('refused', $this->logged());
    }

    /** @dataProvider stores */
    public function testTracesThatAreTooOldAreDeletedUnsent(string $mode): void
    {
        global $wpdb;

        $this->startIngest();
        $this->configure(['sending_mode' => $mode, 'buffer_max_age_hours' => 2]);
        $this->buffer()->store('old', '1.0.0', 1);
        if ($mode === 'database') {
            $wpdb->query($wpdb->prepare('UPDATE ' . DatabaseBuffer::table() . ' SET created_at = %d', time() - 7300));
        } else {
            $file = glob($this->directory . '/buffer/site-1/*.trace')[0];
            rename($file, preg_replace('/\d{16}-/', number_format((time() - 7300) * 1000000, 0, '', '') . '-', $file));
        }
        $this->buffer()->store('new', '1.0.0', 1);

        $this->assertSame(['sent' => 1, 'error' => null], $this->send());

        $this->assertSame([sha1('new')], $this->sentHashes());
        $this->assertStringContainsString('deleted 1 traces that were too old', $this->logged());
    }

    // ------------------------------------------------------------------
    // What the ingest answers
    // ------------------------------------------------------------------

    /** @return array<string, array{string, int}> */
    public static function failures(): array
    {
        $cases = [];
        foreach (['database', 'file'] as $mode) {
            foreach (['key refused' => 401, 'forbidden' => 403, 'month full' => 429, 'server error' => 500, 'down' => 503, 'redirect' => 302, 'too large' => 413] as $name => $status) {
                $cases["$mode, $name"] = [$mode, $status];
            }
        }

        return $cases;
    }

    /** @dataProvider failures */
    public function testARequestThatFailsKeepsEverythingAndStopsTheRun(string $mode, int $status): void
    {
        $this->startIngest();
        $this->configure(['sending_mode' => $mode]);
        $this->ingestAnswers($status);
        $this->buffer()->store('one', '1.0.0', 1);
        $this->buffer()->store('two', '1.0.0', 1);

        $result = $this->send();

        $this->assertSame("the ingest answered $status, the traces are kept.", $result['error']);
        $this->assertCount(1, $this->requests());
        $this->assertCount(2, $this->waiting(), 'Kept, and free for the next run.');
        $this->assertStringContainsString("Perfbase: the ingest answered $status", $this->logged());
        $this->assertStringNotContainsString('jane.doe', $this->logged());
    }

    /** @dataProvider stores */
    public function testAnIngestThatIsAwayKeepsEverything(string $mode): void
    {
        $this->configure(['sending_mode' => $mode]);
        putenv('PERFBASE_TEST_INGEST=http://127.0.0.1:' . $this->freePort());
        $this->buffer()->store('one', '1.0.0', 1);

        $this->assertSame('no answer from the ingest, the traces are kept.', $this->send()['error']);

        $this->assertSame(['one'], array_column($this->waiting(), 'payload'));
    }

    /** @dataProvider stores */
    public function testEachTraceGoesByItsOwnAnswer(string $mode): void
    {
        $this->startIngest();
        $this->configure(['sending_mode' => $mode]);
        foreach (['accepted', 'broken', 'too-large', 'wrong-type', 'unusable', 'month-full', 'error', 'unnamed'] as $payload) {
            $this->buffer()->store($payload, '1.0.0', 1);
            usleep(2000);
        }
        if ($mode === 'database') {
            // Created within one second: the order of the rows decides.
            $this->assertSame('accepted', $this->waiting()[0]['payload']);
        }
        $this->ingestAnswers(['statuses' => [202, 400, 413, 415, 422, 429, 500, 0]]);

        $result = $this->send();

        $this->assertSame(1, $result['sent']);
        $this->assertSame(['month-full', 'error', 'unnamed'], array_column($this->waiting(), 'payload'));
        $this->assertSame(4, substr_count($this->logged(), 'the ingest refused trace'));
        $this->assertStringNotContainsString('jane.doe', $this->logged());
    }

    /** @dataProvider stores */
    public function testARequestHoldsAtMostAHundredTraces(string $mode): void
    {
        $this->startIngest();
        $this->configure(['sending_mode' => $mode]);
        for ($i = 0; $i < 205; $i++) {
            $this->buffer()->store("trace-$i", '1.0.0', 1);
        }

        $this->assertSame(['sent' => 205, 'error' => null], $this->send());

        $this->assertSame([100, 100, 5], array_map(function (array $request): int {
            return count($request['traces']);
        }, $this->requests()));
        $this->assertCount(205, array_unique($this->sentHashes()));
    }

    /** @dataProvider stores */
    public function testNothingLeavesTheSiteWhileProfilingIsOffOrTheKeyIsMissing(string $mode): void
    {
        $this->startIngest();
        $this->configure(['sending_mode' => $mode]);
        $this->buffer()->store('one', '1.0.0', 1);

        foreach ([['enabled' => false], ['api_key' => '']] as $settings) {
            $this->configure(['sending_mode' => $mode] + $settings);
            (new Sending($this->plugin))->maintain();
            $this->assertSame(['sent' => 0, 'error' => null], $this->send());
            $this->assertFalse(wp_next_scheduled(Sending::CRON_HOOK));
        }

        $this->assertSame([], $this->requests());
    }

    /** @dataProvider stores */
    public function testAnApiUrlWithoutHttpsSendsNothing(string $mode): void
    {
        $this->startIngest();
        $this->configure(['sending_mode' => $mode, 'api_url' => 'http://ingest.test']);
        $this->buffer()->store('one', '1.0.0', 1);

        $this->assertNotNull($this->send()['error']);

        $this->assertSame([], $this->requests());
        $this->assertSame(1, $this->buffer()->count());
    }

    /** @dataProvider stores */
    public function testTheProxyAndTheConnectTimeoutOfThePluginApplyToTheUploadOnly(string $mode): void
    {
        $proxy = $this->startIngest();
        putenv('PERFBASE_TEST_INGEST');
        // A proxy is asked for the whole address, over plain http here.
        add_action('http_api_curl', static function ($handle, $args, $url): void {
            if (strpos($url, 'https://ingest.test') === 0) {
                curl_setopt($handle, CURLOPT_URL, 'http://ingest.test' . substr($url, strlen('https://ingest.test')));
            }
        }, 20, 3);
        $this->configure(['sending_mode' => $mode, 'proxy' => $proxy]);
        $this->buffer()->store('one', '1.0.0', 1);
        $seen = [];
        add_action('http_api_curl', static function () use (&$seen): void {
            $seen[] = true;
        }, 5);

        $this->assertSame(['sent' => 1, 'error' => null], $this->send());

        $this->assertSame('http://ingest.test/v1/submit', $this->requests()[0]['path']);
        $this->assertCount(1, $seen);
    }

    // ------------------------------------------------------------------
    // When storing fails
    // ------------------------------------------------------------------

    public function testAFailedInsertIsLoggedWithoutTheTraceAndLeavesTheSiteUsable(): void
    {
        global $wpdb;

        $this->configure();
        $this->buffer();
        $this->assertTrue(DatabaseBuffer::install());
        $wpdb->query('DROP TABLE ' . DatabaseBuffer::table());
        $buffer = new DatabaseBuffer($this->plugin->get_config());
        // As a developer's site has it: wpdb would print and log the statement.
        $wpdb->show_errors(true);
        $secret = 'jane.doe@example.com 4111111111111111';

        ob_start();
        $wpdb->query('START TRANSACTION');
        $buffer->store($secret, '1.0.0', 1);
        $this->assertSame('1', $wpdb->get_var('SELECT 1'));
        $wpdb->query('COMMIT');
        $printed = (string) ob_get_clean();
        $wpdb->show_errors(false);

        $this->assertSame('', $printed);
        $this->assertStringContainsString('a trace could not be stored (The database refused a statement)', $this->logged());
        $this->assertStringNotContainsString('jane.doe', $this->logged());
        $this->assertStringNotContainsString(base64_encode($secret), $this->logged());
        $this->assertStringNotContainsString('INSERT', $this->logged());
        // The next request creates the missing table again.
        $this->assertFalse(get_option(DatabaseBuffer::VERSION_OPTION));
        $this->buffer()->store('again', '1.0.0', 1);
        $this->assertSame(1, $this->buffer()->count());
    }

    public function testATraceLargerThanTheDatabaseTakesIsDroppedAndNothingElseBreaks(): void
    {
        global $wpdb;

        if (getenv('PERFBASE_SQLITE')) {
            $this->markTestSkipped('max_allowed_packet is MySQL\'s.');
        }
        $this->configure(['buffer_max_megabytes' => 500]);
        $this->assertTrue(DatabaseBuffer::install());
        $limit = (int) $wpdb->get_var('SELECT @@GLOBAL.max_allowed_packet');
        $wpdb->query('SET GLOBAL max_allowed_packet = 1048576');
        try {
            // A new connection takes the smaller limit.
            $wpdb->close();
            $wpdb->db_connect();
            $secret = str_repeat('jane.doe@example.com ', 80000);

            $this->buffer()->store($secret, '1.0.0', 1);

            $this->assertSame('1', $wpdb->get_var('SELECT 1'));
            $this->assertSame(0, $this->buffer()->count());
            $this->assertStringContainsString('a trace could not be stored', $this->logged());
            $this->assertStringNotContainsString('jane.doe', $this->logged());
            $this->assertNotFalse(get_option(DatabaseBuffer::VERSION_OPTION), 'The table is there.');
        } finally {
            $wpdb->query("SET GLOBAL max_allowed_packet = $limit");
            $wpdb->close();
            $wpdb->db_connect();
        }
    }

    public function testATableThatCannotBeCreatedSendsAtOnceAndIsNotTriedForAnHour(): void
    {
        $attempts = 0;
        // As for a database user without CREATE.
        $break = static function (string $query) use (&$attempts): string {
            if (strpos($query, 'CREATE TABLE') === 0) {
                $attempts++;
                return 'CREATE NOTHING';
            }
            return $query;
        };
        add_filter('query', $break);
        $this->configure();

        $this->assertNull(TraceBuffer::make($this->plugin->get_config()));
        $this->assertNull(TraceBuffer::make($this->plugin->get_config()));

        $this->assertSame(1, $attempts);
        $this->assertSame(1, substr_count($this->logged(), 'could not be created, using sync'));
        (new Sending($this->plugin))->maintain();
        $this->assertFalse(wp_next_scheduled(Sending::CRON_HOOK));
    }

    public function testADiskThatIsFullLosesTheTraceAndNothingElse(): void
    {
        $disk = (string) getenv('PERFBASE_SMALL_DISK');
        if ($disk === '') {
            $this->markTestSkipped('No small disk given.');
        }
        $this->configure(['sending_mode' => 'file', 'buffer_path' => $disk]);
        $buffer = $this->buffer();
        $buffer->store('fits', '1.0.0', 1);

        $buffer->store(str_repeat('jane.doe@example.com ', 20000), '1.0.0', 1);

        $this->assertSame(1, $buffer->count());
        $this->assertSame([], glob($disk . '/site-1/*.tmp'), 'No half file is left.');
        $this->assertStringContainsString('a trace could not be stored', $this->logged());
        $this->assertStringNotContainsString('jane.doe', $this->logged());
        $buffer->remove();
    }

    public function testAFolderThatCannotBeWrittenLosesTheTraceOnly(): void
    {
        file_put_contents($this->directory . '/buffer', 'a file, not a folder');
        $this->configure(['sending_mode' => 'file']);

        $this->trace();

        $this->assertStringContainsString('a trace could not be stored', $this->logged());
        $this->assertSame([], $this->extension->spans);
    }

    public function testInDebugModeAFailureToStoreIsThrown(): void
    {
        file_put_contents($this->directory . '/buffer', 'a file');
        $this->configure(['sending_mode' => 'file', 'debug' => true]);

        $this->expectException(\RuntimeException::class);
        $this->buffer()->store('trace', '1.0.0', 1);
    }

    // ------------------------------------------------------------------
    // Files
    // ------------------------------------------------------------------

    public function testFilesAreForTheirOwnerOnly(): void
    {
        $this->configure(['sending_mode' => 'file']);
        $umask = umask(0);
        try {
            $this->buffer()->store('trace', '1.0.0', 1);
        } finally {
            umask($umask);
        }

        clearstatcache();
        $this->assertSame(0700, fileperms($this->directory . '/buffer/site-1') & 0777);
        $this->assertSame(0700, fileperms($this->directory . '/buffer') & 0777);
        $this->assertSame(0600, fileperms(glob($this->directory . '/buffer/site-1/*.trace')[0]) & 0777);
    }

    /** @return array<string, array{string}> */
    public static function refusedFolders(): array
    {
        return [
            'none' => [''],
            'relative' => ['wp-content/perfbase'],
            'stream' => ['s3://bucket/traces'],
            'dots' => ['/var/lib/../www'],
            'WordPress' => ['{ABSPATH}perfbase'],
            'WordPress itself' => ['{ABSPATH}'],
            'content' => ['{CONTENT}/perfbase'],
            'uploads' => ['{CONTENT}/uploads/traces'],
            'doubled slashes' => ['{CONTENT}//./perfbase/'],
            'a link into the web folder' => ['{LINK}/perfbase'],
            'the document root' => ['{DOCROOT}/perfbase'],
        ];
    }

    /** @dataProvider refusedFolders */
    public function testAFolderThatTheWebServerCouldServeIsRefused(string $folder): void
    {
        symlink(rtrim(ABSPATH, '/'), $this->directory . '/link');
        $_SERVER['DOCUMENT_ROOT'] = '/srv/public';
        $folder = str_replace(
            ['{ABSPATH}', '{CONTENT}', '{LINK}', '{DOCROOT}'],
            [ABSPATH, WP_CONTENT_DIR, $this->directory . '/link', '/srv/public'],
            $folder
        );

        $this->assertNotNull(FileBuffer::pathProblem($folder), $folder);

        $this->configure(['sending_mode' => 'file', 'buffer_path' => $folder]);
        $this->assertNull(TraceBuffer::make($this->plugin->get_config()));
        $this->assertStringContainsString('Using sync', $this->logged());
        unset($_SERVER['DOCUMENT_ROOT']);
    }

    public function testAFolderOutsideTheWebFolderIsTaken(): void
    {
        $_SERVER['DOCUMENT_ROOT'] = '';
        $this->assertNull(FileBuffer::pathProblem($this->directory . '/not/yet/there'));
        $this->assertNull(FileBuffer::pathProblem(rtrim(ABSPATH, '/') . '-private'), 'A name that only starts alike.');
        unset($_SERVER['DOCUMENT_ROOT']);
    }

    public function testTheParentOfWordPressIsRefusedWhenItServesTheSite(): void
    {
        $parent = dirname(rtrim(ABSPATH, '/'));
        $this->assertNull(FileBuffer::pathProblem($parent . '/perfbase-private-' . bin2hex(random_bytes(3))));
        $this->assertFileDoesNotExist($parent . '/index.php');
        file_put_contents($parent . '/index.php', "<?php require __DIR__ . '/wordpress/wp-blog-header.php';");
        try {
            $this->assertNotNull(FileBuffer::pathProblem($parent . '/perfbase-private'));
        } finally {
            unlink($parent . '/index.php');
        }
    }

    // ------------------------------------------------------------------
    // Settings page
    // ------------------------------------------------------------------

    private function admin(): PerfbaseAdmin
    {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        require_once ABSPATH . 'wp-admin/includes/template.php';

        return new PerfbaseAdmin($this->plugin);
    }

    public function testTheSettingsPageSavesTheSendingSettings(): void
    {
        $this->configure(['sending_mode' => 'sync']);

        $saved = $this->admin()->sanitize_settings([
            'enabled' => '1', 'sending_mode' => 'file', 'buffer_path' => $this->directory . '/buffer',
            'sending_every_minutes' => '5', 'buffer_max_megabytes' => '20', 'buffer_max_age_hours' => '6',
        ]);

        $this->assertSame(['file', $this->directory . '/buffer', 5, 20, 6], [
            $saved['sending_mode'], $saved['buffer_path'], $saved['sending_every_minutes'],
            $saved['buffer_max_megabytes'], $saved['buffer_max_age_hours'],
        ]);
    }

    public function testTheSettingsPageKeepsWhatWasNotSubmittedAndRefusesNonsense(): void
    {
        $this->configure(['sending_mode' => 'database', 'buffer_max_age_hours' => 6]);
        $admin = $this->admin();

        $this->assertSame('database', $admin->sanitize_settings([])['sending_mode']);
        $this->assertSame(6, $admin->sanitize_settings([])['buffer_max_age_hours']);
        $saved = $admin->sanitize_settings(['sending_mode' => 'ftp', 'sending_every_minutes' => '', 'buffer_max_megabytes' => '-4']);
        $this->assertSame(['sync', 0, 1], [$saved['sending_mode'], $saved['sending_every_minutes'], $saved['buffer_max_megabytes']]);
    }

    public function testTheSettingsPageRefusesAFolderInsideTheWebFolderAndSendsAtOnce(): void
    {
        global $wp_settings_errors;
        $wp_settings_errors = [];
        $this->configure(['sending_mode' => 'sync']);

        $saved = $this->admin()->sanitize_settings(['sending_mode' => 'file', 'buffer_path' => WP_CONTENT_DIR . '/traces']);

        $this->assertSame('sync', $saved['sending_mode']);
        $this->assertSame(WP_CONTENT_DIR . '/traces', $saved['buffer_path']);
        $this->assertStringContainsString('inside the web folder', $wp_settings_errors[0]['message']);
    }

    /** @dataProvider modes */
    public function testTheSettingsPageShowsTheChoiceAndWhatWaits(string $mode): void
    {
        wp_set_current_user(1);
        $this->configure(['sending_mode' => $mode]);
        if ($mode !== 'sync') {
            $this->buffer()->store('one', '1.0.0', 1);
        }
        $admin = $this->admin();

        ob_start();
        $admin->render_settings_page();
        $page = (string) ob_get_clean();

        $this->assertStringContainsString('<option value="' . $mode . '" selected="selected">', $page);
        foreach (['sending_mode', 'buffer_path', 'sending_every_minutes', 'buffer_max_megabytes', 'buffer_max_age_hours'] as $field) {
            $this->assertStringContainsString("perfbase_settings[$field]", $page);
        }
        $this->assertSame($mode !== 'sync', strpos($page, 'Traces waiting to be sent: 1.') !== false);
        if (getenv('PERFBASE_KEEP_PAGE')) {
            file_put_contents(getenv('PERFBASE_KEEP_PAGE') . "-$mode.html", $page);
        }
    }

    // ------------------------------------------------------------------
    // WP-Cron
    // ------------------------------------------------------------------

    /** @dataProvider stores */
    public function testTheCronEventFollowsTheSettings(string $mode): void
    {
        $this->configure(['sending_mode' => $mode]);
        do_action('init');
        $event = wp_get_scheduled_event(Sending::CRON_HOOK);
        $this->assertSame(60, $event->interval);
        $this->assertSame($mode === 'database', DatabaseBuffer::exists(), 'Created when the mode is on.');

        $this->configure(['sending_mode' => $mode, 'sending_every_minutes' => 5]);
        (new Sending($this->plugin))->maintain();
        $this->assertSame(300, wp_get_scheduled_event(Sending::CRON_HOOK)->interval);
        $this->assertSame(300, wp_get_schedules()['perfbase_sending']['interval']);

        foreach ([['sending_every_minutes' => 0], ['sending_mode' => 'sync']] as $off) {
            wp_schedule_event(time() + 60, 'hourly', Sending::CRON_HOOK);
            $this->configure($off + ['sending_mode' => $mode]);
            (new Sending($this->plugin))->maintain();
            $this->assertFalse(wp_next_scheduled(Sending::CRON_HOOK));
        }
    }

    public function testDeactivatingThePluginRemovesTheCronEvent(): void
    {
        $this->configure();
        do_action('init');
        $this->assertNotFalse(wp_next_scheduled(Sending::CRON_HOOK));

        do_action('deactivate_' . plugin_basename(PERFBASE_PLUGIN_FILE), false);

        $this->assertFalse(wp_next_scheduled(Sending::CRON_HOOK));
    }

    public function testACronRunOfSendingAloneIsRecognised(): void
    {
        // WordPress's own events differ by version: start from none.
        foreach (_get_cron_array() as $due) {
            foreach (array_keys($due) as $hook) {
                wp_unschedule_hook($hook);
            }
        }
        $this->assertFalse(Sending::onlySendingIsDue());
        wp_schedule_event(time() - 10, 'hourly', Sending::CRON_HOOK);
        $this->assertTrue(Sending::onlySendingIsDue());

        wp_schedule_single_event(time() - 10, 'something_else');
        $this->assertFalse(Sending::onlySendingIsDue());
        wp_clear_scheduled_hook('something_else');
    }

    public function testSendingInAProfiledCronRequestWaitsForTheTraceToBeFinished(): void
    {
        $this->startIngest();
        $this->configure();
        $this->buffer()->store('earlier', '1.0.0', 1);
        $this->plugin->on_init();
        $this->assertNotNull($this->plugin->get_active_lifecycle());

        do_action(Sending::CRON_HOOK);
        $this->assertSame([], $this->requests(), 'Not inside the profiled work.');

        // It would close PHPUnit's own output buffer.
        remove_action('shutdown', 'wp_ob_end_flush_all', 1);
        do_action('shutdown');
        $this->assertCount(1, $this->requests());
        $this->assertCount(2, $this->requests()[0]['traces'], 'The earlier trace and the finished one.');
        $this->assertStringNotContainsString('ingest.test', (string) base64_decode($this->requests()[0]['traces'][1]['payload']));
    }

    // ------------------------------------------------------------------
    // Uninstall
    // ------------------------------------------------------------------

    /** @dataProvider stores */
    public function testUninstallRemovesEverything(string $mode): void
    {
        $this->configure(['sending_mode' => $mode]);
        $this->buffer()->store('one', '1.0.0', 1);
        do_action('init');

        defined('WP_UNINSTALL_PLUGIN') || define('WP_UNINSTALL_PLUGIN', 'perfbase/perfbase.php');
        require dirname(__DIR__, 2) . '/uninstall.php';

        $this->assertFalse(DatabaseBuffer::exists());
        $this->assertFalse(get_option(DatabaseBuffer::VERSION_OPTION));
        $this->assertFalse(get_option('perfbase_settings'));
        $this->assertFalse(wp_next_scheduled(Sending::CRON_HOOK));
        $this->assertDirectoryDoesNotExist($this->directory . '/buffer/site-1');
    }

    public function testTheTableCanBeInstalledAgainWithoutLoss(): void
    {
        $this->configure();
        $this->buffer()->store('kept', '1.0.0', 1);

        delete_option(DatabaseBuffer::VERSION_OPTION);

        $this->assertSame(['kept'], array_column($this->waiting(), 'payload'));
        $this->assertSame('', $this->logged());
    }
}

<?php

namespace Perfbase\WordPress\Tests\Buffer;

use Perfbase\WordPress\Buffer\DatabaseBuffer;

/**
 * Sending in real processes against a real HTTP server.
 */
class BufferProcessTest extends BufferTestCase
{
    protected function setUp(): void
    {
        if (getenv('PERFBASE_MULTISITE')) {
            $this->markTestSkipped('Single site.');
        }
        parent::setUp();
    }

    /** One transaction, as a commit for each row is slow. */
    private function seed(int $count, ?callable $payload = null): void
    {
        global $wpdb;

        $wpdb->query('START TRANSACTION');
        for ($i = 0; $i < $count; $i++) {
            $this->buffer()->store($payload === null ? "trace-$i" : $payload(), '1.0.0', 1);
        }
        $wpdb->query('COMMIT');
        $this->assertSame($count, $this->buffer()->count());
    }

    /** @dataProvider stores */
    public function testBytesArriveAsStored(string $mode): void
    {
        $this->startIngest();
        $this->configure(['sending_mode' => $mode]);
        $payloads = [random_bytes(10), "\0\n\r" . random_bytes(300000), 'PBB1'];
        foreach ($payloads as $payload) {
            $this->buffer()->store($payload, '1.2.3', 7);
        }

        $this->startSender('one', 'key-one');
        $this->assertSame(0, $this->finish('one'), $this->output('one'));

        $request = $this->requests()[0];
        $this->assertSame(['PBB1', 'POST', '/v1/submit', 'Bearer key-one', 'application/vnd.perfbase.batch'], [
            $request['magic'], $request['method'], $request['path'], $request['authorization'], $request['type'],
        ]);
        $this->assertEqualsCanonicalizing(array_map('sha1', $payloads), array_column($request['traces'], 'sha1'));
        $header = $request['traces'][0]['header'];
        $this->assertSame(['id', 'w', 'v', 't'], array_keys($header));
        $this->assertSame([7, '1.2.3'], [$header['w'], $header['v']]);
        $this->assertSame(0, $this->buffer()->count());
    }

    /** @dataProvider stores */
    public function testTwoRunsAtOnceNeverSendATraceTwice(string $mode): void
    {
        $this->startIngest();
        $this->configure(['sending_mode' => $mode]);
        $this->seed(1500);
        // One server process, so it takes one request at a time; the runs still overlap.
        file_put_contents($this->directory . '/ingest/delay', '100');
        $gate = $this->directory . '/go';
        $this->startSender('one', 'key-one', $gate);
        $this->startSender('two', 'key-two', $gate);
        $this->waitFor(function () use ($gate): bool {
            return count(glob($gate . '-*') ?: []) === 2;
        });
        touch($gate);

        $this->assertSame(0, $this->finish('one'), $this->logged());
        $this->assertSame(0, $this->finish('two'), $this->logged());

        $ids = [];
        $senders = [];
        foreach ($this->requests() as $request) {
            $senders[$request['authorization']] = true;
            foreach ($request['traces'] as $trace) {
                $ids[] = $trace['header']['id'];
            }
        }
        $this->assertCount(2, $senders, 'Both runs must have sent something.');
        $this->assertCount(1500, $ids);
        $this->assertCount(1500, array_unique($ids));
        $this->assertSame(0, $this->buffer()->count());
    }

    /** @dataProvider stores */
    public function testARunKilledWhileSendingLosesNothing(string $mode): void
    {
        global $wpdb;

        $this->startIngest();
        $this->configure(['sending_mode' => $mode]);
        $this->seed(150);
        file_put_contents($this->directory . '/ingest/delay', '30000');

        $this->startSender('victim', 'key-one');
        $this->waitFor(function (): bool {
            return $this->requests() !== [];
        });
        $this->stop('victim');
        $this->assertSame(150, $this->buffer()->count());

        // A fresh server, as the old one is still waiting.
        $this->stop('ingest');
        unlink($this->directory . '/ingest/delay');
        $this->startIngest();

        // The claim of the dead run still holds: only the other 50 are free.
        $this->startSender('two', 'key-two');
        $this->assertSame(0, $this->finish('two'), $this->output('two'));
        $this->assertSame(100, $this->buffer()->count());

        if ($mode === 'file') {
            foreach (glob($this->directory . '/buffer/site-1/*.claim-*') ?: [] as $file) {
                rename($file, preg_replace('/claim-\d+-/', 'claim-' . (time() - 1) . '-', $file));
            }
        } else {
            $wpdb->query($wpdb->prepare('UPDATE ' . DatabaseBuffer::table() . ' SET claimed_until = %d WHERE claim IS NOT NULL', time() - 1));
        }

        $this->startSender('three', 'key-three');
        $this->assertSame(0, $this->finish('three'), $this->output('three'));
        $this->assertSame(0, $this->buffer()->count());
    }

    /** @dataProvider stores */
    public function testSendingAFullRequestHoldsEachPayloadOnce(string $mode): void
    {
        $this->startIngest();
        $this->configure(['sending_mode' => $mode]);
        $this->seed(100, function (): string {
            return random_bytes(160 * 1024);
        });

        $this->startSender('one', 'key-one');
        $this->assertSame(0, $this->finish('one'), $this->output('one'));

        $this->assertCount(100, $this->requests()[0]['traces']);
        $this->assertSame(1, preg_match('/peak=(\d+)/', $this->output('one'), $match));
        fwrite(STDERR, sprintf("\n%s: 16 MB request, peak %.1f MB above the loaded site\n", $mode, $match[1] / 1048576));
        // 16 MB of payloads, held once, and the string wp_remote_post() takes.
        $this->assertLessThan(36 * 1048576, (int) $match[1]);
    }

    /**
     * The ingest limits the whole body, not the payloads in it.
     *
     * @dataProvider stores
     */
    public function testTheFramingCountsTowardsTheSizeOfARequest(string $mode): void
    {
        $this->startIngest();
        $this->configure(['sending_mode' => $mode]);
        // 96 bytes under 16 MB together, so only the framing takes them over.
        $payloads = [];
        for ($i = 0; $i < 16; $i++) {
            $payloads[] = random_bytes(1048570);
            $this->buffer()->store($payloads[$i], '1.0.0', 1);
        }

        $this->startSender('one', 'key-one', '', ['-d', 'memory_limit=128M']);
        $this->assertSame(0, $this->finish('one'), $this->output('one'));

        $this->assertCount(2, $this->requests());
        foreach ($this->requests() as $request) {
            $this->assertLessThanOrEqual(16 * 1048576, $request['length']);
        }
        $this->assertEqualsCanonicalizing(array_map('sha1', $payloads), $this->sentHashes());
        $this->assertSame(0, $this->buffer()->count());
    }

    /** @dataProvider stores */
    public function testATraceTooLargeForAnyRequestDoesNotBlockTheOthers(string $mode): void
    {
        global $wpdb;

        $this->startIngest();
        $this->configure(['sending_mode' => $mode]);
        // MariaDB takes 16 MB in one statement by default: too little to hold such a row.
        $limit = (int) $wpdb->get_var('SELECT @@GLOBAL.max_allowed_packet');
        $wpdb->query('SET GLOBAL max_allowed_packet = 67108864');
        $wpdb->close();
        $wpdb->db_connect();
        // Fits the limit alone, not with the framing around it.
        $this->buffer()->store(str_repeat('x', 16 * 1048576 - 50), '1.0.0', 1);
        usleep(1100000);
        $this->buffer()->store('second', '1.0.0', 1);
        $this->buffer()->store('third', '1.0.0', 1);

        $this->startSender('one', 'key-one', '', ['-d', 'memory_limit=128M']);
        $this->assertSame(0, $this->finish('one'), $this->output('one'));

        $this->assertEqualsCanonicalizing([sha1('second'), sha1('third')], $this->sentHashes());
        $this->assertSame(0, $this->buffer()->count(), $this->output('one'));
        $this->assertMatchesRegularExpression('/Perfbase: the ingest refused trace [0-9a-f-]{36} \(413\), it is deleted\./', $this->output('one'));
        $wpdb->query("SET GLOBAL max_allowed_packet = $limit");
    }

    /**
     * What WordPress gives a request: 40 MB by default. Sending raises it, as it must.
     *
     * @dataProvider stores
     */
    public function testAFullRequestIsSentByASiteWithLittleMemory(string $mode): void
    {
        $this->startIngest();
        $this->configure(['sending_mode' => $mode]);
        $this->seed(100, function (): string {
            return random_bytes(160 * 1024);
        });

        // The SQLite drop-in alone needs more than a plain WordPress is given.
        $limit = getenv('PERFBASE_SQLITE') ? '96M' : '40M';
        $this->startSender('one', 'key-one', '', ['-d', "memory_limit=$limit"]);
        $this->assertSame(0, $this->finish('one'), $this->output('one'));

        $this->assertSame(0, $this->buffer()->count());
    }

    public function testADatabaseThatRefusesDuringSendingFailsTheRunAndKeepsTheTraces(): void
    {
        $this->startIngest();
        $this->configure();
        $this->seed(3);
        // Every UPDATE, so also the claim, is refused.
        $break = static function (string $query): string {
            return strpos($query, 'UPDATE ' . DatabaseBuffer::table()) === 0 ? 'UPDATE NOTHING' : $query;
        };
        add_filter('query', $break);

        $result = $this->send();

        remove_filter('query', $break);
        $this->assertSame('sending failed (The database refused a statement), the traces are kept.', $result['error']);
        $this->assertSame([], $this->requests());
        $this->assertSame(3, $this->buffer()->count());
        $this->assertStringNotContainsString('UPDATE', $this->logged());
    }
}

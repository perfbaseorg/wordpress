<?php

namespace Perfbase\WordPress\Tests\Buffer;

/**
 * `wp perfbase show`, run by the real WP-CLI.
 */
class ShowCommandTest extends BufferTestCase
{
    /**
     * @param array<int, string> $arguments
     * @param array<string, string> $environment
     * @return array{int, string}
     */
    private function show(array $arguments = [], array $environment = []): array
    {
        return $this->wp(array_merge(['perfbase', 'show'], $arguments), '', $environment);
    }

    private function waitingCount(): int
    {
        wp_cache_flush();

        return $this->buffer()->count();
    }

    /** @dataProvider modes */
    public function testRunsACommandAndPrintsItsTraceUnsent(string $mode): void
    {
        $this->startIngest();
        $this->configure(['sending_mode' => $mode, 'sample_rate' => 0.0]);

        [$code, $output] = $this->show(['--run=demo import --limit=5']);

        $this->assertSame(0, $code, $output . $this->logged());
        $this->assertStringContainsString("imported\n", $output);
        $this->assertStringContainsString('  work: import of 5', $output);
        $this->assertStringContainsString('  action: demo', $output);
        $this->assertSame(1, substr_count($output, 'cli.command: '), 'show itself is not recorded');
        $this->assertSame([], $this->requests(), 'Nothing is sent');
        if ($mode !== 'sync') {
            $this->assertSame(0, $this->waitingCount(), 'Nothing is kept');
        }
    }

    public function testTheLineMayStartWithWpAndKeepsAQuotedValueTogether(): void
    {
        $this->configure();

        foreach (['wp demo import --limit="5 or 6"', "demo import '--limit=5 or 6'"] as $line) {
            [$code, $output] = $this->show(["--run=$line"]);

            $this->assertSame(0, $code, $output);
            $this->assertStringContainsString("  work: import of 5 or 6\n", $output);
        }
    }

    public function testTheTextIsNeitherColouredNorLetToSteerTheTerminal(): void
    {
        $this->configure();

        [$code, $output] = $this->show(['--run=demo import']);

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('  text: %Rred%n <info>tag</info>  [31mescape', $output);
        $this->assertStringNotContainsString("\x1b", $output);
    }

    /** @return array<string, array{string, int}> */
    public static function endings(): array
    {
        return ['halt' => ['halt', 3], 'error' => ['error', 1], 'exit' => ['exit', 4]];
    }

    /** @dataProvider endings */
    public function testEndsWithTheStatusOfTheCommandAndStillPrintsItsTrace(string $then, int $status): void
    {
        $this->startIngest();
        $this->configure();

        [$code, $output] = $this->show(["--run=demo import --then=$then"]);

        $this->assertSame($status, $code, $output . $this->logged());
        $this->assertSame(1, substr_count($output, '  work: import of all'), $output);
        $this->assertSame([], $this->requests());
        $this->assertSame(0, $this->waitingCount());
    }

    public function testACommandThatThrowsIsPrintedAndLeavesNothingBehind(): void
    {
        $this->startIngest();
        $this->configure();

        [$code, $output] = $this->show(['--run=demo import --then=throw']);

        $this->assertNotSame(0, $code, $output);
        $this->assertStringContainsString('the import broke', $output . $this->logged());
        $this->assertStringContainsString('  work: import of all', $output);
        $this->assertSame([], $this->requests());
        $this->assertSame(0, $this->waitingCount());
    }

    public function testTracesAreKeptAgainAfterwards(): void
    {
        $this->configure();
        $this->show(['--run=demo import']);

        [$code, $output] = $this->wp(['demo', 'import', '--limit=7']);

        $this->assertSame(0, $code, $output);
        $this->assertSame(1, $this->waitingCount());
        $trace = json_decode($this->waiting()[0]['payload'], true);
        $this->assertSame('import of 7', $trace['a']['work']);
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function leftOut(): array
    {
        return [
            'exclude list' => [['exclude' => ['cli' => ['demo*']]]],
            'include list' => [['include' => ['cli' => ['other*']]]],
            'commands not profiled' => [['profile_cli' => false]],
            'profiling off' => [['enabled' => false]],
        ];
    }

    /**
     * @param array<string, mixed> $settings
     * @dataProvider leftOut
     */
    public function testACommandThatIsNotProfiledIsNamedAsSuch(array $settings): void
    {
        $this->configure($settings);

        [$code, $output] = $this->show(['--run=demo import']);

        $this->assertSame(1, $code, $output);
        $this->assertStringContainsString('Nothing was recorded', $output);
        $this->assertStringNotContainsString('  work: ', $output);
    }

    public function testAnUnknownCommandIsNamedAndNothingIsPrinted(): void
    {
        $this->configure();

        [$code, $output] = $this->show(['--run=demo export']);

        $this->assertSame(1, $code, $output);
        $this->assertStringContainsString("'export' is not a registered subcommand of 'demo'", $output);
        $this->assertStringNotContainsString('cli.command: ', $output);
    }

    /** @dataProvider stores */
    public function testPrintsTheNewestWaitingTraceAndLeavesIt(string $mode): void
    {
        $this->startIngest();
        $this->configure(['sending_mode' => $mode]);
        [$code, $output] = $this->show();
        $this->assertSame([0, true], [$code, strpos($output, 'No trace is waiting.') !== false], $output);

        $this->buffer()->store('{"a":{"name":"older"}}', '1.0.0', 1);
        usleep(2000);
        $this->buffer()->store('{"a":{"name":"newer"}}', '1.0.0', 1);

        [$code, $output] = $this->show();

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('  name: newer', $output);
        $this->assertStringNotContainsString('older', $output);
        $this->assertSame([], $this->requests());
        $this->assertSame(2, $this->waitingCount());
        $this->assertCount(2, $this->waiting(), 'Unclaimed and undamaged');
    }

    public function testTheNewestOfLargeTraces(): void
    {
        $this->configure();
        foreach (['a', 'b', 'c'] as $letter) {
            $this->buffer()->store(str_repeat($letter, 3 * 1048576), '1.0.0', 1);
        }

        $this->assertSame(str_repeat('c', 3 * 1048576), $this->buffer()->newest());
        $this->assertSame(3, $this->buffer()->count());
    }

    public function testADamagedTraceIsNamed(): void
    {
        $this->configure();
        $this->buffer()->store('not a trace', '1.0.0', 1);

        [$code, $output] = $this->show();

        $this->assertSame(1, $code, $output);
        $this->assertStringContainsString('The trace is damaged.', $output);
    }

    public function testNothingWaitsWhenTracesAreSentAtOnce(): void
    {
        $this->configure(['sending_mode' => 'sync']);

        [$code, $output] = $this->show();

        $this->assertSame(1, $code, $output);
        $this->assertStringContainsString('--run=', $output);
    }

    public function testAnExtensionThatCannotDecodeIsNamedBeforeAnythingRuns(): void
    {
        $this->configure();

        [$code, $output] = $this->show(['--run=demo import'], ['PERFBASE_TEST_OLD_EXTENSION' => '1']);

        $this->assertSame(1, $code, $output);
        $this->assertStringContainsString('cannot print traces', $output);
        $this->assertStringNotContainsString('imported', $output);
    }
}

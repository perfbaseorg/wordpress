<?php

namespace Perfbase\WordPress\Tests\Unit\Lifecycle;

use Mockery;
use Perfbase\SDK\Config;
use Perfbase\SDK\Extension\ExtensionInterface;
use Perfbase\SDK\Http\ApiClient;
use Perfbase\SDK\Http\HttpClientInterface;
use Perfbase\SDK\Perfbase;
use Perfbase\SDK\SubmitResult;
use Perfbase\WordPress\Helpers\RequestContext;
use Perfbase\WordPress\Lifecycle\CronLifecycle;
use Perfbase\WordPress\PerfbasePlugin;
use Perfbase\WordPress\Tests\Helpers\BaseWordPressTest;
use Perfbase\WordPress\Tests\Helpers\TestData;

/**
 * Keeps collecting until reset(), as the native extension does.
 */
class CollectingExtension implements ExtensionInterface
{
    /** @var array<int, string> */
    public array $calls = [];

    /** @var array<string, string> */
    public array $attributes = [];

    public ?string $failingAttribute = null;

    public function isAvailable(): bool
    {
        return true;
    }

    public function startSpan(string $spanName, int $flags, array $attributes = []): void
    {
    }

    public function stopSpan(string $spanName): void
    {
    }

    public function getSpanData(string $spanName = ''): string
    {
        return (string) json_encode(['calls' => $this->calls, 'attributes' => $this->attributes]);
    }

    public function getVersion(): string
    {
        return '1.0.0';
    }

    public function getWireVersion(): int
    {
        return 1;
    }

    public function getFlags(): int
    {
        return 0;
    }

    public function setAttribute(string $key, string $value): void
    {
        if ($key === $this->failingAttribute) {
            throw new \RuntimeException('Attribute refused');
        }

        $this->attributes[$key] = $value;
    }

    public function reset(): void
    {
        $this->calls = [];
        $this->attributes = [];
    }
}

/**
 * Answers each upload with the next queued result, or throws it.
 */
class QueuedHttpClient implements HttpClientInterface
{
    /** @var array<int, SubmitResult|\Throwable> */
    public array $responses = [];

    /** @var array<int, array{calls: array<int, string>, attributes: array<string, string>}> */
    public array $traces = [];

    public function post(string $uri, array $options = []): SubmitResult
    {
        $this->traces[] = json_decode($options['body'], true);
        $response = array_shift($this->responses) ?? SubmitResult::success(202);

        if ($response instanceof \Throwable) {
            throw $response;
        }

        return $response;
    }
}

class TraceCleanupTest extends BaseWordPressTest
{
    private const PERSONAL_MESSAGE = 'No user markerA1@example.test with token tok_markerB2abc';

    private CollectingExtension $extension;

    private QueuedHttpClient $http;

    /** @var PerfbasePlugin&\Mockery\MockInterface */
    private $plugin;

    protected function setUp(): void
    {
        parent::setUp();

        $config = Config::fromArray(['api_key' => 'test-api-key']);
        $this->extension = new CollectingExtension();
        $this->http = new QueuedHttpClient();

        $this->plugin = Mockery::mock(PerfbasePlugin::class);
        $this->plugin->shouldReceive('get_perfbase')->andReturn(
            new Perfbase($config, $this->extension, new ApiClient($config, $this->http))
        );
        $this->plugin->shouldReceive('get_config')->andReturn(
            array_merge(TestData::getValidConfig(), [
                'sample_rate' => 1.0,
                'profile_cron' => true,
                'include' => ['cron' => ['*']],
                'exclude' => [],
                'debug' => false,
                'log_errors' => false,
            ])
        );
    }

    private function runJob(string $name): void
    {
        $lifecycle = new CronLifecycle($this->plugin);
        $lifecycle->startProfiling();
        $this->extension->calls[] = "call_of_{$name}";
        $lifecycle->setAttribute("job.{$name}", 'yes');
        $lifecycle->stopProfiling();
    }

    private function assertSecondTraceHoldsOnlyItsOwnData(): void
    {
        $this->assertCount(2, $this->http->traces);
        $this->assertSame(['call_of_second'], $this->http->traces[1]['calls']);
        $this->assertArrayHasKey('job.second', $this->http->traces[1]['attributes']);
        $this->assertArrayNotHasKey('job.first', $this->http->traces[1]['attributes']);
    }

    private function assertExtensionIsEmpty(): void
    {
        $this->assertSame([], $this->extension->calls);
        $this->assertSame([], $this->extension->attributes);
    }

    public function testRefusedUploadDoesNotReachTheNextTrace(): void
    {
        $this->http->responses = [SubmitResult::retryableFailure(429, 'Too Many Requests')];

        $this->runJob('first');
        $this->runJob('second');

        $this->assertSecondTraceHoldsOnlyItsOwnData();
        $this->assertExtensionIsEmpty();
    }

    public function testThrowingUploadDoesNotReachTheNextTrace(): void
    {
        $this->http->responses = [new \RuntimeException('Connection lost')];

        $this->runJob('first');
        $this->runJob('second');

        $this->assertSecondTraceHoldsOnlyItsOwnData();
        $this->assertExtensionIsEmpty();
    }

    public function testExceptionMessageNeverBecomesAnAttribute(): void
    {
        $this->http->responses = [new \RuntimeException(self::PERSONAL_MESSAGE)];

        $this->runJob('first');
        $this->runJob('second');

        $this->assertCount(2, $this->http->traces);
        foreach ($this->http->traces as $trace) {
            $this->assertStringNotContainsString('markerA1', (string) json_encode($trace));
            $this->assertStringNotContainsString('tok_markerB2', (string) json_encode($trace));
            $this->assertArrayNotHasKey('exception', $trace['attributes']);
        }
    }

    public function testThrowingAttributeClearsTheStartedTrace(): void
    {
        $this->extension->failingAttribute = 'job.first';

        $this->runJob('first');

        $this->assertSame([], $this->http->traces);
        $this->assertExtensionIsEmpty();
    }

    public function testFailureBeforeStoppingClearsTheStartedTrace(): void
    {
        $context = Mockery::mock(RequestContext::class);
        $context->shouldReceive('getFinalAttributes')->andThrow(new \RuntimeException('No status'));

        $lifecycle = new class ('ajax_action', $this->plugin, $context) extends \Perfbase\WordPress\Lifecycle\AjaxRequestLifecycle {
            protected function shouldProfile(): bool
            {
                return true;
            }
        };
        $lifecycle->startProfiling();
        $this->extension->calls[] = 'call_of_first';

        $plugin = new PerfbasePlugin();
        $property = new \ReflectionProperty($plugin, 'active_lifecycle');
        if (PHP_VERSION_ID < 80100) {
            $property->setAccessible(true);
        }
        $property->setValue($plugin, $lifecycle);
        $plugin->on_shutdown();

        $this->assertExtensionIsEmpty();
    }

    public function testLifecycleThatNeverStartedLeavesTheExtensionAlone(): void
    {
        $this->extension->calls[] = 'call_of_other_code';

        (new CronLifecycle($this->plugin))->stopProfiling();

        $this->assertSame(['call_of_other_code'], $this->extension->calls);
        $this->extension->reset();
    }
}

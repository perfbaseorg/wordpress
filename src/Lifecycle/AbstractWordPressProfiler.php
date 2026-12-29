<?php

namespace Perfbase\WordPress\Lifecycle;

if (!defined('ABSPATH')) {
    exit;
}

use Perfbase\SDK\Exception\PerfbaseException;
use Perfbase\SDK\Extension\ExtensionInterface;
use Perfbase\SDK\Extension\PerfbaseExtension;
use Perfbase\SDK\Perfbase;
use Perfbase\WordPress\Buffer\TraceBuffer;
use Perfbase\WordPress\Helpers\ConfigManager;
use Perfbase\WordPress\PerfbasePlugin;
use Perfbase\WordPress\Support\ErrorHandler;

/**
 * Base lifecycle class for WordPress trace profiling.
 *
 * WordPress adaptation of the Laravel AbstractProfiler pattern.
 * Each concrete class represents one request context (HTTP, AJAX, cron, CLI)
 * with its own shouldProfile() logic and attributes.
 */
abstract class AbstractWordPressProfiler
{
    use ErrorHandler;

    /** @var Perfbase|null */
    protected ?Perfbase $perfbase;

    /** @var array<string, string> */
    protected array $attributes = [];

    /** @var string */
    protected string $spanName;

    /** @var array<string, mixed> */
    protected array $config;

    protected ?int $httpStatusCode = null;

    /**
     * Whether the extension holds a trace of this lifecycle. A lifecycle that
     * never started must not reset the extension, which other code may use.
     */
    private bool $ownsTrace = false;

    private ?ExtensionInterface $extension = null;

    /** Whether the trace is only read, for `wp perfbase show`. */
    private bool $recording = false;

    /** @var array<int, string> */
    private array $recorded = [];

    /**
     * @param string $spanName
     * @param PerfbasePlugin $plugin
     */
    public function __construct(string $spanName, PerfbasePlugin $plugin)
    {
        $this->spanName = $spanName;
        $this->perfbase = $plugin->get_perfbase();
        $this->config = $plugin->get_config();
    }

    /**
     * Start profiling if conditions are met.
     *
     * @return void
     */
    public function startProfiling(): void
    {
        if (!$this->perfbase) {
            return;
        }

        try {
            if (!$this->perfbase->isExtensionAvailable()) {
                return;
            }

            // A command that is run to see its trace is always recorded.
            if ((!$this->recording && !$this->passesSampleRateCheck()) || !$this->shouldProfile()) {
                return;
            }

            $this->ownsTrace = true;
            $this->perfbase->startTraceSpan($this->spanName);
            $this->setDefaultAttributes();
        } catch (\Throwable $e) {
            $this->handleProfilingError($e, $this->config, 'start');
        }
    }

    /**
     * Stop profiling and submit the trace.
     *
     * @return void
     */
    public function stopProfiling(): void
    {
        if (!$this->perfbase) {
            return;
        }

        try {
            // Apply accumulated attributes
            foreach ($this->attributes as $key => $value) {
                $this->perfbase->setAttribute($key, $value);
            }

            if (!$this->perfbase->stopTraceSpan($this->spanName)) {
                return;
            }

            $this->ownsTrace = true;

            if (!$this->shouldSubmitTrace()) {
                return;
            }

            if ($this->recording) {
                $this->recorded[] = $this->takeTrace()['payload'];
                return;
            }

            $buffer = TraceBuffer::make($this->config);
            if ($buffer !== null) {
                $this->bufferTrace($buffer);
                return;
            }

            $result = $this->perfbase->submitTrace();

            if (!$result->isSuccess()) {
                $this->handleProfilingError(
                    new PerfbaseException(sprintf(
                        'Trace submission failed (%s): %s',
                        $result->getStatus(),
                        $result->getMessage()
                    )),
                    $this->config,
                    'submit'
                );
            }
        } catch (\Throwable $e) {
            $this->handleProfilingError($e, $this->config, 'stop');
        } finally {
            // The SDK keeps the trace after a failed upload.
            $this->discard();
        }
    }

    /**
     * The extension the trace is read from when it is buffered.
     */
    public function setExtension(ExtensionInterface $extension): void
    {
        $this->extension = $extension;
    }

    /**
     * Keep the trace of this lifecycle to be read: it is neither sent nor stored.
     */
    public function record(): void
    {
        $this->recording = true;
    }

    /**
     * @return array<int, string> The traces of a recording lifecycle
     */
    public function recorded(): array
    {
        return $this->recorded;
    }

    /**
     * Take the finished trace from the extension and keep it for later sending.
     */
    private function bufferTrace(TraceBuffer $buffer): void
    {
        $trace = $this->takeTrace();
        $buffer->store($trace['payload'], $trace['version'], $trace['wire']);
    }

    /**
     * Read the finished trace and clear it from the extension.
     *
     * @return array{payload: string, version: string, wire: int}
     */
    private function takeTrace(): array
    {
        if (!$this->perfbase) {
            throw new PerfbaseException('Extension returned no usable trace');
        }

        $extension = $this->extension ?? new PerfbaseExtension();

        // As submitTrace() does, so that both ways record the same.
        $this->perfbase->setAttribute('feature_flags', (string) $extension->getFlags());
        $payload = $this->perfbase->getTraceData();
        $version = $extension->getVersion();
        $wireVersion = $extension->getWireVersion();
        // Cleared before it is stored, and again by discard() if reading failed.
        $this->discard();

        if ($payload === '' || $version === '' || $wireVersion <= 0) {
            throw new PerfbaseException('Extension returned no usable trace');
        }

        return ['payload' => $payload, 'version' => $version, 'wire' => $wireVersion];
    }

    /**
     * Clear this lifecycle's trace from the extension, whether it was sent or not.
     *
     * @return void
     */
    public function discard(): void
    {
        if (!$this->perfbase || !$this->ownsTrace) {
            return;
        }

        $this->ownsTrace = false;

        try {
            $this->perfbase->reset();
        } catch (\Throwable $e) {
            $this->handleProfilingError($e, $this->config, 'reset');
        }
    }

    /**
     * Set an attribute for the current trace.
     *
     * @param string $key
     * @param string $value
     * @return void
     */
    public function setAttribute(string $key, string $value): void
    {
        $this->attributes[$key] = $value;
    }

    /**
     * Set multiple attributes at once.
     *
     * @param array<string, string> $attributes
     * @return void
     */
    public function setAttributes(array $attributes): void
    {
        foreach ($attributes as $key => $value) {
            $this->setAttribute($key, (string) $value);
        }
    }

    /**
     * Set final request attributes and capture the response code for submission filtering.
     *
     * @param array<string, mixed> $attributes
     * @return void
     */
    protected function setFinalAttributes(array $attributes): void
    {
        if (isset($attributes['http_status_code']) && ctype_digit((string) $attributes['http_status_code'])) {
            $this->httpStatusCode = (int) $attributes['http_status_code'];
        }

        $this->setAttributes($attributes);
    }

    /**
     * Set default attributes common to all WordPress contexts.
     *
     * Subclasses should call parent and add context-specific attributes.
     *
     * @return void
     */
    protected function setDefaultAttributes(): void
    {
        $hostname = gethostname();

        $this->setAttributes([
            'hostname' => is_string($hostname) ? $hostname : '',
            'php_version' => phpversion() ?: '',
            'perfbase.package' => 'wordpress',
            'perfbase.version' => PERFBASE_PLUGIN_VERSION,
        ]);
    }

    /**
     * Check if the sample rate allows this request to be profiled.
     *
     * @return bool
     */
    protected function passesSampleRateCheck(): bool
    {
        $sampleRate = $this->config['sample_rate'] ?? 0.1;

        if (!is_numeric($sampleRate) || $sampleRate < 0 || $sampleRate > 1) {
            return false;
        }

        if ((float) $sampleRate >= 1.0) {
            return true;
        }

        if ((float) $sampleRate <= 0.0) {
            return false;
        }

        return (wp_rand(0, 1000000) / 1000000) <= (float) $sampleRate;
    }

    /**
     * Get the span name.
     *
     * @return string
     */
    public function getSpanName(): string
    {
        return $this->spanName;
    }

    /**
     * Determine if the current context should be profiled.
     *
     * @return bool
     */
    abstract protected function shouldProfile(): bool;

    /**
     * Determine if the current trace should be submitted after it stops.
     *
     * @return bool
     */
    protected function shouldSubmitTrace(): bool
    {
        if ($this->httpStatusCode === null) {
            return true;
        }

        $allowedStatusCodes = ConfigManager::normalizeHttpStatusCodes(
            $this->config['profile_http_status_codes'] ?? ConfigManager::getDefaultHttpStatusCodes(),
            ConfigManager::getDefaultHttpStatusCodes()
        );

        return in_array($this->httpStatusCode, $allowedStatusCodes, true);
    }
}

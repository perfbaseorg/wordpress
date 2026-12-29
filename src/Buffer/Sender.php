<?php

namespace Perfbase\WordPress\Buffer;

if (!defined('ABSPATH')) {
    exit;
}

use Perfbase\SDK\Config;
use RuntimeException;

// php://temp is a memory stream, not a file.
// phpcs:disable WordPress.WP.AlternativeFunctions

/**
 * Sends what waits in a buffer, many traces in one request.
 */
class Sender
{
    private const RUN_SECONDS = 50;

    /** A request holds up to 16 MB. With the run above it stays within the claim. */
    private const UPLOAD_SECONDS = 60;

    /** The ingest will never take such a trace, so it is not kept. */
    private const REFUSED = [400, 413, 415, 422];

    private TraceBuffer $buffer;

    /** @var array<string, mixed> */
    private array $config;

    private int $sent = 0;

    /**
     * @param array<string, mixed> $config The plugin's settings
     */
    public function __construct(TraceBuffer $buffer, array $config)
    {
        $this->buffer = $buffer;
        $this->config = $config;
    }

    /**
     * @return array{sent: int, error: string|null} The traces the ingest accepted, and why the run failed
     */
    public function run(): array
    {
        $this->sent = 0;

        try {
            $error = $this->send();
        } catch (\Throwable $e) {
            // The class only: a message could quote a trace.
            $error = sprintf('sending failed (%s), the traces are kept.', get_class($e));
        }

        if ($error !== null) {
            TraceBuffer::log($this->config, $error);
        }

        return ['sent' => $this->sent, 'error' => $error];
    }

    private function send(): ?string
    {
        // The same checks as for sending at once: an API key, over HTTPS only.
        $sdk = Config::fromArray([
            'api_key' => $this->config['api_key'],
            'api_url' => $this->config['api_url'],
            'timeout' => (int) $this->config['timeout'],
            'proxy' => $this->config['proxy'] ?: null,
        ]);

        $started = time();
        // Letters and digits: the token is part of a file name. (wp_generate_password() can be filtered.)
        $token = bin2hex(random_bytes(16));

        $expired = $this->buffer->expire(time() - TraceBuffer::maxAgeSeconds($this->config));
        if ($expired > 0) {
            TraceBuffer::log($this->config, sprintf('deleted %d traces that were too old to send.', $expired));
        }

        try {
            while (time() - $started < self::RUN_SECONDS && ($batch = $this->buffer->claim($token)) !== null) {
                if ($batch['damaged'] > 0) {
                    TraceBuffer::log($this->config, sprintf('removed %d damaged traces.', $batch['damaged']));
                }

                // Move, do not copy: sendBatch() frees each payload as it goes.
                $traces = $batch['traces'];
                unset($batch);

                if ($traces === []) {
                    continue;
                }

                $error = $this->sendBatch($sdk, $traces);
                if ($error !== null) {
                    return $error;
                }
            }
        } finally {
            // What was not accepted waits for the next run.
            $this->buffer->release($token);
            $this->buffer->renewCachedBytes();
        }

        return null;
    }

    /**
     * @param array<int, array<string, mixed>> $traces
     * @return string|null Why the run has to stop, null to go on
     */
    private function sendBatch(Config $sdk, array &$traces): ?string
    {
        $response = $this->post($sdk, $this->body($traces));

        if (is_wp_error($response)) {
            return 'no answer from the ingest, the traces are kept.';
        }

        $status = (int) wp_remote_retrieve_response_code($response);
        $answer = $status === 200 ? json_decode(wp_remote_retrieve_body($response), true) : null;
        $results = is_array($answer) ? ($answer['results'] ?? null) : null;

        // A trace too large even on its own can never be sent, and would block the rest.
        if ($status === 413 && count($traces) === 1) {
            $results = [['id' => array_values($traces)[0]['id'], 'status' => 413]];
        }

        if (!is_array($results)) {
            return sprintf('the ingest answered %d, the traces are kept.', $status);
        }

        $statuses = array_column($results, 'status', 'id');
        $accepted = [];
        $refused = [];

        foreach ($traces as $trace) {
            $answered = $statuses[$trace['id']] ?? null;

            if ($answered === 202) {
                $accepted[] = $trace['key'];
            } elseif (in_array($answered, self::REFUSED, true)) {
                $refused[] = $trace['key'];
                TraceBuffer::log(
                    $this->config,
                    sprintf('the ingest refused trace %s (%d), it is deleted.', $trace['id'], $answered)
                );
            }
        }

        $this->buffer->delete(array_merge($accepted, $refused));
        $this->sent += count($accepted);

        // Nothing got through: more requests would only get the same answer.
        if ($accepted === [] && $refused === []) {
            return 'the ingest took no trace, they are kept.';
        }

        return null;
    }

    /**
     * @return array<string, mixed>|\WP_Error
     */
    private function post(Config $sdk, string $body)
    {
        $url = rtrim($sdk->getApiUrl(), '/') . '/v1/submit';

        // wp_remote_post() has one timeout and the site's proxy. The plugin's own apply to this request only.
        $options = static function ($handle, $args, $requested) use ($sdk, $url): void {
            if ($requested !== $url) {
                return;
            }
            curl_setopt($handle, CURLOPT_CONNECTTIMEOUT, $sdk->getTimeout());
            if ($sdk->getProxy() !== null) {
                curl_setopt($handle, CURLOPT_PROXY, $sdk->getProxy());
            }
        };

        add_action('http_api_curl', $options, 10, 3);
        try {
            return wp_remote_post($url, [
                'timeout' => self::UPLOAD_SECONDS,
                'redirection' => 0,
                'headers' => [
                    'Authorization' => 'Bearer ' . $sdk->getApiKey(),
                    'Content-Type' => 'application/vnd.perfbase.batch',
                    'Accept' => 'application/json',
                ],
                'body' => $body,
            ]);
        } finally {
            remove_action('http_api_curl', $options, 10);
        }
    }

    /**
     * The request body. It is built in a stream that goes to disk beyond 2 MB,
     * and each payload is let go once written, so it is never held twice.
     * (wp_remote_post() takes a string only.)
     *
     * @param array<int, array<string, mixed>> $traces
     */
    private function body(array &$traces): string
    {
        $stream = fopen('php://temp', 'w+b');
        if ($stream === false) {
            throw new RuntimeException('No room to build the request');
        }

        $write = static function (string $bytes) use ($stream): void {
            if (@fwrite($stream, $bytes) !== strlen($bytes)) {
                throw new RuntimeException('No room to build the request');
            }
        };

        try {
            $write('PBB1');
            foreach ($traces as $i => $trace) {
                $header = (string) wp_json_encode([
                    'id' => $trace['id'],
                    'w' => $trace['w'],
                    'v' => $trace['v'],
                    't' => $trace['t'],
                ]);
                $write(pack('N', strlen($header)) . $header . pack('N', strlen($trace['payload'])));
                $write($trace['payload']);
                unset($traces[$i]['payload'], $trace);
            }
            rewind($stream);

            return (string) stream_get_contents($stream);
        } finally {
            fclose($stream);
        }
    }
}

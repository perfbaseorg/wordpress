<?php

namespace Perfbase\WordPress\Tests\Buffer;

use Perfbase\SDK\Extension\ExtensionInterface;

/**
 * Stands in for ext-perfbase. The trace it returns is the JSON of everything
 * recorded since the last reset, so a test can see what a trace holds.
 */
class FakeExtension implements ExtensionInterface
{
    /** @var array<int, string> */
    public array $spans = [];

    /** @var array<string, string> */
    public array $attributes = [];

    public int $resets = 0;

    private int $flags = 0;

    public function isAvailable(): bool
    {
        return true;
    }

    public function startSpan(string $spanName, int $flags, array $attributes = []): void
    {
        $this->flags = $flags;
        $this->spans[] = $spanName;
        $this->attributes = $attributes + $this->attributes;
    }

    public function stopSpan(string $spanName): void
    {
    }

    public function getSpanData(string $spanName = ''): string
    {
        return $this->spans === [] ? '' : (string) json_encode(['s' => $this->spans, 'a' => $this->attributes]);
    }

    public function setAttribute(string $key, string $value): void
    {
        $this->attributes[$key] = $value;
    }

    public function reset(): void
    {
        $this->resets++;
        $this->spans = [];
        $this->attributes = [];
    }

    public function getVersion(): string
    {
        return '1.0.152';
    }

    public function getWireVersion(): int
    {
        return 1;
    }

    public function getFlags(): int
    {
        return $this->flags;
    }
}

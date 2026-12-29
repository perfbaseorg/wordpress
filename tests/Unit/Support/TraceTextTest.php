<?php

namespace Perfbase\WordPress\Tests\Unit\Support;

use Perfbase\WordPress\Support\TraceText;
use PHPUnit\Framework\TestCase;

class TraceTextTest extends TestCase
{
    public function testATraceOfTheInstalledExtensionReadsAsText(): void
    {
        if (!extension_loaded('perfbase') || !function_exists('perfbase_decode')) {
            $this->markTestSkipped('Needs an extension that can decode');
        }

        perfbase_enable('real', 0);
        usleep(2000);
        perfbase_disable('real');
        $trace = perfbase_decode((string) perfbase_get_data());
        perfbase_reset();
        $this->assertIsArray($trace);

        $text = '';
        foreach (TraceText::lines($trace) as $line) {
            $text .= $line . "\n";
        }
        $this->assertStringContainsString('calls of "real":', $text);
        $this->assertStringContainsString('usleep', $text);
    }
}

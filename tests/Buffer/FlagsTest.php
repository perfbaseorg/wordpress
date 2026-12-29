<?php

namespace Perfbase\WordPress\Tests\Buffer;

use Perfbase\SDK\FeatureFlags;
use Perfbase\WordPress\PerfbaseAdmin;

/**
 * The SDK's default flags, and what a site stored before they changed.
 */
class FlagsTest extends BufferTestCase
{
    private const PREVIOUS_DEFAULT = 16775265;

    private const DEFAULT = 33028193;

    /** @param array<string, mixed> $settings */
    private function flags(array $settings = []): int
    {
        return $this->configure($settings)->get_config()['flags'];
    }

    /** As a save of the settings page: what the form sends, through its sanitizer. */
    private function save(int $flags): int
    {
        $admin = new PerfbaseAdmin($this->configure());
        $chosen = [];
        for ($bit = 0; $bit < 32; $bit++) {
            if ($flags & (1 << $bit)) {
                $chosen[] = (string) (1 << $bit);
            }
        }
        update_option('perfbase_settings', $admin->sanitize_settings(['flags' => $chosen]));

        $plugin = new \Perfbase\WordPress\PerfbasePlugin(null, null, new FakeExtension());
        $plugin->init();

        return $plugin->get_config()['flags'];
    }

    public function testTheDefaultFlagsLeaveTheListOfRunningProgramsOutAndDescribeTheServer(): void
    {
        $flags = $this->flags();

        $this->assertSame(self::DEFAULT, $flags);
        $this->assertSame(0, $flags & FeatureFlags::TrackProcessList);
    }

    public function testASiteThatStoredThePreviousDefaultGetsTheNewOne(): void
    {
        $this->assertSame(self::DEFAULT, $this->flags(['flags' => self::PREVIOUS_DEFAULT]));
        $this->assertSame(self::DEFAULT, $this->flags(['flags' => (string) self::PREVIOUS_DEFAULT]));
    }

    public function testASiteThatChoseSomethingElseKeepsIt(): void
    {
        foreach ([0, 2048, self::PREVIOUS_DEFAULT - 1, self::PREVIOUS_DEFAULT | FeatureFlags::TrackCpuTime] as $flags) {
            $this->assertSame($flags, $this->flags(['flags' => $flags]));
        }
    }

    public function testTheSameNumberChosenNowIsKept(): void
    {
        // The list of running programs on and the server off makes the old number.
        $this->assertSame(self::PREVIOUS_DEFAULT, $this->save(self::PREVIOUS_DEFAULT));
    }

    public function testTheSettingsPageOffersToDescribeTheServer(): void
    {
        $admin = new PerfbaseAdmin($this->configure());

        ob_start();
        $admin->render_flags_field();
        $page = (string) ob_get_clean();

        $this->assertStringContainsString('value="' . FeatureFlags::TrackHost . '" checked="checked"', $page);
        $this->assertStringContainsString('value="' . FeatureFlags::TrackProcessList . '" />', $page);
        $this->assertStringContainsString('Track Server Details', $page);
        $this->assertStringContainsString('host name, kernel, processors, memory and disks', $page);
    }

    public function testAskingForTheListOfRunningProgramsAloneKeepsTheDefaultSet(): void
    {
        $plugin = $this->configure(['flags' => FeatureFlags::TrackProcessList]);

        $plugin->on_http_request(false, [], 'https://api.example.test/orders');

        $this->assertSame('https://api.example.test/orders', $this->extension->attributes['http.external_request'] ?? null);
    }
}

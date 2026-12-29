<?php

namespace Perfbase\WordPress\Tests\Buffer;

use Perfbase\WordPress\Buffer\DatabaseBuffer;
use Perfbase\WordPress\Buffer\Sending;

/**
 * A network: each site has its own settings, table and folder.
 *
 *     PERFBASE_MULTISITE=1 composer test:wordpress
 */
class MultisiteTest extends BufferTestCase
{
    private int $second = 0;

    protected function setUp(): void
    {
        if (!getenv('PERFBASE_MULTISITE')) {
            $this->markTestSkipped('Needs a network.');
        }
        parent::setUp();
        foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $id) {
            if ((int) $id !== 1) {
                wp_delete_site((int) $id);
            }
        }
        $id = wp_insert_site(['domain' => 'example.test', 'path' => '/' . bin2hex(random_bytes(4)) . '/', 'user_id' => 1]);
        $this->assertIsInt($id, is_wp_error($id) ? $id->get_error_message() : '');
        $this->second = $id;
    }

    private function onSecondSite(callable $run): void
    {
        switch_to_blog($this->second);
        try {
            $this->resetSite();
            $run();
        } finally {
            restore_current_blog();
        }
    }

    /** @dataProvider stores */
    public function testEachSiteKeepsAndSendsItsOwnTraces(string $mode): void
    {
        global $wpdb;

        $this->startIngest();
        $this->configure(['sending_mode' => $mode, 'api_key' => 'key-one']);
        $this->buffer()->store('of-site-one', '1.0.0', 1);
        $first = $this->plugin;

        $this->onSecondSite(function () use ($mode, $wpdb): void {
            $this->configure(['sending_mode' => $mode, 'api_key' => 'key-two']);
            $this->buffer()->store('of-site-two', '1.0.0', 1);
            $this->assertSame(1, $this->buffer()->count());
            if ($mode === 'database') {
                $this->assertSame("ms_{$this->second}_perfbase_traces", DatabaseBuffer::table());
            } else {
                $this->assertDirectoryExists($this->directory . "/buffer/site-{$this->second}");
            }
            $this->send();
        });

        $this->assertSame([sha1('of-site-two')], $this->sentHashes());
        $this->assertSame('Bearer key-two', $this->requests()[0]['authorization']);
        $this->plugin = $first;
        $this->assertSame(1, $this->buffer()->count());
    }

    /** @dataProvider stores */
    public function testDeletingASiteRemovesItsTraces(string $mode): void
    {
        $this->configure(['sending_mode' => $mode]);
        $this->onSecondSite(function () use ($mode): void {
            $this->configure(['sending_mode' => $mode]);
            $this->buffer()->store('of-site-two', '1.0.0', 1);
        });

        wp_delete_site($this->second);

        global $wpdb;
        $this->assertNull($wpdb->get_var("SHOW TABLES LIKE 'ms\\_{$this->second}\\_perfbase%'"));
        $this->assertDirectoryDoesNotExist($this->directory . "/buffer/site-{$this->second}");
    }

    /** @dataProvider stores */
    public function testUninstallAndNetworkDeactivationCoverEverySite(string $mode): void
    {
        $this->configure(['sending_mode' => $mode]);
        $this->buffer()->store('of-site-one', '1.0.0', 1);
        do_action('init');
        $this->onSecondSite(function () use ($mode): void {
            $this->configure(['sending_mode' => $mode]);
            $this->buffer()->store('of-site-two', '1.0.0', 1);
            wp_schedule_event(time() + 60, 'hourly', Sending::CRON_HOOK);
        });

        do_action('deactivate_' . plugin_basename(PERFBASE_PLUGIN_FILE), true);

        $this->assertFalse(wp_next_scheduled(Sending::CRON_HOOK));
        $this->onSecondSiteUnchanged(function (): void {
            $this->assertFalse(wp_next_scheduled(Sending::CRON_HOOK));
        });

        defined('WP_UNINSTALL_PLUGIN') || define('WP_UNINSTALL_PLUGIN', 'perfbase/perfbase.php');
        require dirname(__DIR__, 2) . '/uninstall.php';

        foreach ([1, $this->second] as $site) {
            switch_to_blog($site);
            $this->assertFalse(DatabaseBuffer::exists(), "Site $site");
            $this->assertFalse(get_option('perfbase_settings'), "Site $site");
            restore_current_blog();
            $this->assertDirectoryDoesNotExist($this->directory . "/buffer/site-$site");
        }
    }

    private function onSecondSiteUnchanged(callable $run): void
    {
        switch_to_blog($this->second);
        try {
            $run();
        } finally {
            restore_current_blog();
        }
    }
}

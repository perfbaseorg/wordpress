<?php
/**
 * Perfbase uninstall handler.
 *
 * Removes plugin options and buffered traces on uninstall. Multisite-aware: iterates every
 * sub-site so an API key stored on a sub-site is not left behind in the
 * database after the plugin is deleted.
 *
 * @package Perfbase\WordPress
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

// The traces that still wait to be sent: the table, the files and the cron event.
if (file_exists(__DIR__ . '/vendor/autoload.php')) {
    require_once __DIR__ . '/vendor/autoload.php';
}

$perfbase_uninstall_site = static function (): void {
    if (class_exists(\Perfbase\WordPress\Buffer\Sending::class)) {
        // Before the options go: the trace folder is one of them.
        \Perfbase\WordPress\Buffer\Sending::uninstallSite();
    }
    delete_option('perfbase_settings');
};

if (function_exists('is_multisite') && is_multisite()) {
    $perfbase_site_ids = function_exists('get_sites') ? get_sites(['fields' => 'ids', 'number' => 0]) : [];
    foreach ((array) $perfbase_site_ids as $perfbase_blog_id) {
        switch_to_blog((int) $perfbase_blog_id);
        $perfbase_uninstall_site();
        restore_current_blog();
    }
    if (function_exists('delete_site_option')) {
        delete_site_option('perfbase_settings');
    }
} else {
    $perfbase_uninstall_site();
}

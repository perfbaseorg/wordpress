<?php
/*
 * The wp-config.php of the test sites. The test runner copies it into a copy of
 * WordPress; everything comes from environment variables.
 */

define('DB_NAME', getenv('PERFBASE_DB_NAME') ?: 'perfbase');
define('DB_USER', getenv('PERFBASE_DB_USER') ?: 'root');
define('DB_PASSWORD', (string) getenv('PERFBASE_DB_PASSWORD'));
define('DB_HOST', getenv('PERFBASE_DB_HOST') ?: '127.0.0.1');
define('DB_CHARSET', 'utf8mb4');
define('DB_COLLATE', '');

foreach (['AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT'] as $perfbase_key) {
    define($perfbase_key, 'test-' . $perfbase_key);
}

$table_prefix = getenv('PERFBASE_DB_PREFIX') ?: 'wp_';

define('WP_HOME', getenv('PERFBASE_HOME') ?: 'http://example.test');
define('WP_SITEURL', WP_HOME);
define('WP_HTTP_BLOCK_EXTERNAL', true);
define('WP_ACCESSIBLE_HOSTS', 'ingest.test');
define('AUTOMATIC_UPDATER_DISABLED', true);
// The tests decide when WP-Cron runs.
define('DISABLE_WP_CRON', true);
define('WP_DEBUG', false);

if (getenv('PERFBASE_MULTISITE')) {
    define('WP_ALLOW_MULTISITE', true);
    if (!getenv('PERFBASE_INSTALLING')) {
        define('MULTISITE', true);
        define('SUBDOMAIN_INSTALL', false);
        define('DOMAIN_CURRENT_SITE', 'example.test');
        define('PATH_CURRENT_SITE', '/');
        define('SITE_ID_CURRENT_SITE', 1);
        define('BLOG_ID_CURRENT_SITE', 1);
    }
}

if (!defined('ABSPATH')) {
    define('ABSPATH', __DIR__ . '/');
}

require_once ABSPATH . 'wp-settings.php';

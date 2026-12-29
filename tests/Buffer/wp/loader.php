<?php
/*
 * The must-use plugin of the test sites: loads Perfbase from the repository,
 * with a stand-in for the extension, and lets https://ingest.test reach the
 * test ingest.
 */

if (getenv('PERFBASE_INSTALLING')) {
    return;
}

$perfbase_repository = getenv('PERFBASE_REPOSITORY');

require_once $perfbase_repository . '/vendor/autoload.php';
require_once $perfbase_repository . '/tests/Buffer/FakeExtension.php';
require_once $perfbase_repository . '/perfbase.php';

// As an extension that can print traces, unless a test wants an older one.
if (!getenv('PERFBASE_TEST_OLD_EXTENSION')) {
    require_once $perfbase_repository . '/tests/Buffer/wp/decode.php';
}

if (defined('WP_CLI') && WP_CLI) {
    require_once $perfbase_repository . '/tests/Buffer/wp/commands.php';
}

remove_action('plugins_loaded', 'perfbase_init');

if (!getenv('PERFBASE_WITHOUT_PLUGIN')) {
    add_action('plugins_loaded', static function (): void {
        $extension = getenv('PERFBASE_REAL_EXTENSION') ? null : new \Perfbase\WordPress\Tests\Buffer\FakeExtension();
        $GLOBALS['perfbase_test_extension'] = $extension;
        $GLOBALS['perfbase_test_plugin'] = new \Perfbase\WordPress\PerfbasePlugin(null, null, $extension);
        $GLOBALS['perfbase_test_plugin']->init();
    });
}

// The plugin, like the SDK, only takes https; the test ingest speaks plain http.
add_action('http_api_curl', static function ($handle, $args, $url): void {
    $ingest = getenv('PERFBASE_TEST_INGEST');
    if ($ingest && strpos($url, 'https://ingest.test') === 0) {
        curl_setopt($handle, CURLOPT_URL, $ingest . substr($url, strlen('https://ingest.test')));
    }
}, 20, 3);

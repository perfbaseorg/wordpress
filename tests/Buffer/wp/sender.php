<?php
/*
 * A second process for the tests: loads the test site and runs sending as the
 * WP-Cron event does. Prints what was logged, the result and the peak memory.
 */

ini_set('error_log', 'php://stderr');
$_SERVER['HTTP_HOST'] = 'example.test';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/';

putenv('PERFBASE_WITHOUT_PLUGIN=1');
require getenv('PERFBASE_SITE') . '/wp-config.php';

$settings = get_option('perfbase_settings');
if (getenv('PERFBASE_SENDER_KEY')) {
    $settings['api_key'] = getenv('PERFBASE_SENDER_KEY');
}
add_filter('pre_option_perfbase_settings', static function () use ($settings) {
    return $settings;
});
$plugin = new Perfbase\WordPress\PerfbasePlugin();
$plugin->init();

// Loading takes long enough for one run to finish before the next has begun.
$gate = getenv('PERFBASE_SENDER_GATE');
if ($gate) {
    touch($gate . '-' . getmypid());
    for ($i = 0; $i < 12000 && !file_exists($gate); $i++) {
        usleep(10000);
        clearstatcache();
    }
}

$before = memory_get_usage();
$result = (new Perfbase\WordPress\Buffer\Sending($plugin))->send();
echo 'sent=' . $result['sent'] . "\n";
echo 'peak=' . (memory_get_peak_usage() - $before) . "\n";
exit($result['error'] === null ? 0 : 1);

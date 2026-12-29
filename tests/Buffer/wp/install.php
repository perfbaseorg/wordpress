<?php
/*
 * Installs a test site into an empty database: php install.php <core> [--multisite]
 */

putenv('PERFBASE_INSTALLING=1');
define('WP_INSTALLING', true);
$_SERVER['HTTP_HOST'] = 'example.test';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/';

require $argv[1] . '/wp-config.php';
require_once ABSPATH . 'wp-admin/includes/upgrade.php';

if (!function_exists('wp_mail')) {
    function wp_mail()
    {
        return true;
    }
}

wp_install('Perfbase test', 'admin', 'admin@example.test', true, '', 'test-password');

if (in_array('--multisite', $argv, true)) {
    require_once ABSPATH . 'wp-admin/includes/network.php';
    foreach ($wpdb->tables('ms_global') as $table => $name) {
        $wpdb->$table = $name;
    }
    install_network();
    $result = populate_network(1, 'example.test', 'admin@example.test', 'Network', '/', false);
    if (is_wp_error($result) && $result->get_error_code() !== 'no_wildcard_dns') {
        fwrite(STDERR, $result->get_error_message() . "\n");
        exit(1);
    }
}

echo "installed\n";

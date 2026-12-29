<?php
/*
 * Loads a real WordPress against a real, empty MySQL database.
 *
 * PERFBASE_WP_CORE      an unpacked WordPress (required)
 * PERFBASE_DB_HOST      and PERFBASE_DB_USER / _PASSWORD / _NAME: the user must
 *                       be able to create tables
 * PERFBASE_SQLITE       the folder of the "SQLite Database Integration" plugin,
 *                       to run on SQLite instead of MySQL
 * PERFBASE_MULTISITE=1  runs MultisiteTest against a network
 * PERFBASE_WP_CLI       wp-cli's php/boot-fs.php, for the tests of the commands
 * PERFBASE_SMALL_DISK   a file system of about 64 kB, for the disk-full test
 * PERFBASE_REAL_EXTENSION_SO=perfbase  for the test with the real extension
 *
 * Every table with the prefix of the run is dropped first.
 *
 *     composer test:wordpress
 */

$core = (string) getenv('PERFBASE_WP_CORE');
if (!is_file($core . '/wp-settings.php')) {
    fwrite(STDERR, "Set PERFBASE_WP_CORE to an unpacked WordPress.\n");
    exit(1);
}

$repository = dirname(__DIR__, 2);
$site = sys_get_temp_dir() . '/perfbase-wordpress-' . bin2hex(random_bytes(5));

// A copy of WordPress with our wp-config.php and loader, for PHPUnit, the web server and WP-CLI alike.
(static function (string $from, string $to) use (&$copy): void {
    $copy = static function (string $from, string $to) use (&$copy): void {
        mkdir($to, 0755, true);
        foreach (array_diff((array) scandir($from), ['.', '..', 'wp-content', 'wp-config.php']) as $name) {
            is_dir("$from/$name") ? $copy("$from/$name", "$to/$name") : copy("$from/$name", "$to/$name");
        }
    };
    $copy($from, $to);
})($core, $site);
mkdir($site . '/wp-content/mu-plugins', 0755, true);
mkdir($site . '/wp-content/plugins', 0755, true);
mkdir($site . '/wp-content/themes/blank', 0755, true);
file_put_contents($site . '/wp-content/themes/blank/style.css', "/*\nTheme Name: blank\n*/\n");
file_put_contents($site . '/wp-content/themes/blank/index.php', "<?php echo '<p>page</p>'; wp_footer();\n");
copy($repository . '/tests/Buffer/wp/wp-config.php', $site . '/wp-config.php');
copy($repository . '/tests/Buffer/wp/loader.php', $site . '/wp-content/mu-plugins/loader.php');

$prefix = getenv('PERFBASE_MULTISITE') ? 'ms_' : 'wp_';
putenv('PERFBASE_DB_PREFIX=' . $prefix);
putenv('PERFBASE_REPOSITORY=' . $repository);
putenv('PERFBASE_SITE=' . $site);

$sqlite = (string) getenv('PERFBASE_SQLITE');
if ($sqlite !== '') {
    // As the plugin installs itself: its folder, and a db.php that points at it.
    $copy($sqlite, $site . '/wp-content/plugins/sqlite-database-integration');
    file_put_contents($site . '/wp-content/db.php', str_replace(
        ['{SQLITE_IMPLEMENTATION_FOLDER_PATH}', '{SQLITE_PLUGIN}'],
        [$site . '/wp-content/plugins/sqlite-database-integration', 'sqlite-database-integration/load.php'],
        (string) file_get_contents($sqlite . '/db.copy')
    ));
} else {
    $database = mysqli_connect(
        getenv('PERFBASE_DB_HOST') ?: '127.0.0.1',
        getenv('PERFBASE_DB_USER') ?: 'root',
        (string) getenv('PERFBASE_DB_PASSWORD'),
        getenv('PERFBASE_DB_NAME') ?: 'perfbase'
    );
    foreach ($database->query("SHOW TABLES LIKE '" . str_replace('_', '\\_', $prefix) . "%'")->fetch_all() as $row) {
        $database->query('DROP TABLE `' . $row[0] . '`');
    }
    $database->close();
}

passthru(
    escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($repository . '/tests/Buffer/wp/install.php') . ' '
    . escapeshellarg($site) . (getenv('PERFBASE_MULTISITE') ? ' --multisite' : ''),
    $status
);
if ($status !== 0) {
    exit($status);
}
if (getenv('PERFBASE_MULTISITE')) {
    // The theme and a second site are set up by the test itself.
    $_SERVER['HTTP_HOST'] = 'example.test';
}

$_SERVER['HTTP_HOST'] = 'example.test';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';

require $repository . '/vendor/autoload.php';

// WordPress expects to be loaded outside any function.
global $wpdb, $table_prefix, $wp_version, $wp, $wp_query, $wp_the_query, $wp_rewrite, $wp_object_cache, $wp_embed,
    $wp_widget_factory, $wp_roles, $wp_locale, $wp_locale_switcher, $current_site, $current_blog, $blog_id, $site_id,
    $wp_filter, $wp_actions, $wp_current_filter, $wp_plugin_paths, $wp_theme_directories, $_wp_submenu_nopriv;

require $site . '/wp-config.php';

update_option('template', 'blank');
update_option('stylesheet', 'blank');

require __DIR__ . '/BufferTestCase.php';

register_shutdown_function(static function () use ($site): void {
    exec('rm -rf ' . escapeshellarg($site));
});

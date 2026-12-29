<?php
/*
 * Commands of the test site, for `wp perfbase show --run`.
 */

/** Records into the trace what it did: `wp demo import [--limit=<n>] [--then=<how>]`. */
WP_CLI::add_command('demo import', static function (array $args, array $options): void {
    $extension = $GLOBALS['perfbase_test_extension'];
    $extension->setAttribute('work', 'import of ' . ($options['limit'] ?? 'all'));
    // Colour tags and escape codes, as a traced value may hold them.
    $extension->setAttribute('text', "%Rred%n <info>tag</info> \x1b[31mescape");
    WP_CLI::line('imported');

    switch ($options['then'] ?? '') {
        case 'halt':
            WP_CLI::halt(3);
            break;
        case 'error':
            WP_CLI::error('the import failed');
            break;
        case 'exit':
            exit(4);
        case 'throw':
            throw new Error('the import broke');
    }
});

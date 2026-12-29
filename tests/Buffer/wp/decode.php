<?php

/*
 * Stands in for the extension's function: the test double writes JSON. In the
 * namespace of the caller, so that it also counts where the real one is there.
 */

namespace Perfbase\WordPress\Cli;

/** A test can be an extension that cannot decode. */
function function_exists(string $name): bool
{
    return $name === 'perfbase_decode'
        ? getenv('PERFBASE_TEST_OLD_EXTENSION') === false
        : \function_exists($name);
}

/** @return array<string, mixed>|false */
function perfbase_decode(string $trace)
{
    $decoded = json_decode($trace, true);

    return is_array($decoded) ? $decoded : false;
}

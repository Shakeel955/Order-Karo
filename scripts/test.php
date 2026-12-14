<?php
declare(strict_types=1);

/**
 * Runs the automated test suite (tests/run.php) in its own process so the
 * test database settings cannot leak into anything else.
 *
 *   php scripts/test.php
 */

$command = [PHP_BINARY, dirname(__DIR__) . '/tests/run.php', ...array_slice($argv, 1)];
$process = proc_open($command, [STDIN, STDOUT, STDERR], $pipes);
if (!is_resource($process)) {
    fwrite(STDERR, "Could not start the test runner.\n");
    exit(1);
}
exit(proc_close($process));

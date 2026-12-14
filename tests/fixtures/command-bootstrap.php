<?php

declare(strict_types=1);

// Like a suite that resets its database from the bootstrap, before any case.
require getcwd() . '/vendor/autoload.php';
exec(escapeshellarg(PHP_BINARY) . ' -n -r ' . escapeshellarg('usleep(1100000);') . ' command_canary', $output, $status);
if ($status !== 0) {
    throw new RuntimeException('Bootstrap command failed');
}

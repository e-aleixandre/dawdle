<?php

declare(strict_types=1);

// A coordinator with a synchronization point for deterministic crash testing.
$dir = getenv('DAWDLE_SPOOL_DIR');
if (!$dir || (fileperms($dir) & 0777) !== 0700 || getenv('DAWDLE_SERIAL_DEPTH') !== false) {
    throw new RuntimeException('Expected a private spool shared by every worker');
}
$helper = proc_open([PHP_BINARY, '-r', 'exit(extension_loaded("dawdle") ? 0 : 1);'], [], $pipes);
if (proc_close($helper) !== 0 || count(scandir($dir)) !== 2) {
    throw new RuntimeException('Helper or coordinator produced a trace');
}
$workers = [];
for ($i = 0; $i < 4; ++$i) {
    $proc = proc_open([PHP_BINARY, 'vendor/bin/phpunit', '--no-configuration', '--do-not-cache-result',
        __DIR__ . '/ConcurrentTest.php'], [['pipe', 'r'], ['pipe', 'w'], STDERR], $pipes);
    $workers[] = [$proc, ...$pipes];
}
foreach ($workers as [, , $out]) {
    stream_set_timeout($out, 10);
    while (($line = fgets($out)) !== "ready\n") {
        if ($line === false) {
            throw new RuntimeException('Worker did not enter the test');
        }
    }
}
$traces = glob("$dir/*.trace");
if (count($traces) !== count($workers)) {
    throw new RuntimeException('One trace per active worker expected');
}
foreach ($traces as $trace) {
    if ((fileperms($trace) & 0777) !== 0600 || file_get_contents($trace) !== "W\t2\n") {
        throw new RuntimeException('Expected a private trace with only its header');
    }
}
foreach ($workers as $i => [$proc, $in, $out]) {
    $kill = $i === 0 && in_array('--kill', $argv, true);
    if ($kill) {
        proc_terminate($proc, 9);
    } else {
        fwrite($in, "go\n");
    }
    fclose($in);
    stream_get_contents($out);
    fclose($out);
    if (proc_close($proc) !== 0 && !$kill) {
        throw new RuntimeException('Worker failed');
    }
}
// Deliberately return success even when a worker died. The trace must catch it.

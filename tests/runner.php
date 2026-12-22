<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/report.php';
require dirname(__DIR__) . '/src/aggregate.php';
require dirname(__DIR__) . '/src/runner.php';

use function Dawdle\{outliveInterrupts, phpunitConfiguration, profilerWarning, usesWorkers, waitRunner};

function expect(bool $ok, string $test): void
{
    if (!$ok) {
        fwrite(STDERR, "FAIL: $test\n");
        exit(1);
    }
}

$dir = sys_get_temp_dir() . '/dawdle-runner-' . getmypid();
mkdir("$dir/conf", 0700, true);
$cwd = getcwd();
chdir($dir);
try {
    // Configuration resolution follows PHPUnit: explicit file or directory, then defaults in order.
    expect(phpunitConfiguration(['phpunit']) === null, 'no configuration');
    file_put_contents('phpunit.xml.dist', '<phpunit/>');
    expect(phpunitConfiguration(['phpunit']) === './phpunit.xml.dist', 'last default');
    file_put_contents('phpunit.dist.xml', '<phpunit/>');
    expect(phpunitConfiguration(['phpunit']) === './phpunit.dist.xml', 'default order');
    expect(phpunitConfiguration(['phpunit', '--no-configuration']) === null, '--no-configuration');
    expect(phpunitConfiguration(['phpunit', '-c', 'conf']) === null, 'empty directory');
    file_put_contents('conf/phpunit.xml', '<phpunit processIsolation="True"/>');
    expect(phpunitConfiguration(['phpunit', '-c', 'conf']) === 'conf/phpunit.xml', 'directory');
    expect(phpunitConfiguration(['phpunit', '--configuration=x.xml']) === 'x.xml', '--configuration=');
    expect(phpunitConfiguration(['phpunit', '--', '-c', 'conf']) === './phpunit.dist.xml', 'after --');

    // Only the root attribute counts; malformed XML or another value is serial.
    expect(usesWorkers(['phpunit', '-c', 'conf']), 'configured isolation');
    expect(usesWorkers(['artisan', 'test', '--', '-c', 'conf']), 'artisan passes -- options to PHPUnit');
    expect(!usesWorkers(['phpunit']), 'serial default');
    $root = "<?xml version=\"1.0\"?>\n<!-- <phpunit processIsolation=\"false\"> -->\n<!DOCTYPE phpunit>\n"
        . "<phpunit colors='true'\n  bootstrap=\"a>b.php\" processIsolation = 'TRUE'>";
    file_put_contents('conf/phpunit.xml', $root);
    expect(usesWorkers(['phpunit', '-c', 'conf']), 'declarations, comments, quotes and spacing');
    foreach (['<phpunit processIsolation="false"/>', '<phpunit><php processIsolation="true"/></phpunit>',
        '<phpunit noProcessIsolation="true"/>', "<phpunit bootstrap=\"x processIsolation='true'\"/>", '<!-- <phpunit processIsolation="true"/> --><phpunit/>',
        '<phpunit processIsolation=" true"/>', '<phpunit'] as $xml) {
        file_put_contents('conf/phpunit.xml', $xml);
        expect(!usesWorkers(['phpunit', '-c', 'conf']), "not isolated: $xml");
    }
} finally {
    chdir($cwd);
    array_map('unlink', [...glob("$dir/conf/*"), ...glob("$dir/*.*")]);
    rmdir("$dir/conf");
    rmdir($dir);
}

// Outside blocks sum across processes; the slowest wait keeps its own site and packages, or none.
$report = static fn(int $wait, ?string $site): array => ['totals' => ['tests' => 1, 'invalid_tests' => 0, 'wall_ns' => 1,
    'layers_ns' => ['other' => 1], 'clipped_tests' => 0, 'db_without_pdo_tests' => 0], 'files' => [], 'findings' => new Dawdle\Findings(),
    'slowest' => [], 'excluded' => [], 'outside' => ['wall_ns' => $wait, 'max_wait_ns' => $wait]
    + ($site !== null ? ['max_wait_site' => $site, 'max_wait_packages' => ['symfony/process']] : [])];
$aggregate = new Dawdle\Aggregate();
$aggregate->append($report(5, 'a.php:1'));
$aggregate->append($report(3, 'b.php:1'));
$outside = $aggregate->summary(0)['outside'];
expect($outside['wall_ns'] === 8 && $outside['max_wait_ns'] === 5 && $outside['max_wait_site'] === 'a.php:1'
    && $outside['max_wait_packages'] === ['symfony/process'], 'outside sum');
$aggregate->append($report(9, null));
$outside = $aggregate->summary(0)['outside'];
expect(!isset($outside['max_wait_site']) && !isset($outside['max_wait_packages']), 'site belongs to the slowest wait');

// Active profiler warnings must give working disable instructions, including the leading colon for pcov.
$xdebug = profilerWarning(['Xdebug']);
expect(str_contains($xdebug, 'Xdebug is active') && str_contains($xdebug, 'XDEBUG_MODE=off'), 'Xdebug warning gives XDEBUG_MODE=off');
$pcov = profilerWarning(['pcov']);
expect(
    str_contains($pcov, 'pcov is active')
        && str_contains($pcov, 'pcov.enabled=0')
        && str_contains($pcov, 'PHP_INI_SCAN_DIR=:/')
        && str_contains($pcov, 'leading colon'),
    'pcov warning gives PHP_INI_SCAN_DIR with leading colon'
);
$both = profilerWarning(['Xdebug', 'pcov']);
expect(
    str_contains($both, 'Xdebug and pcov are active')
        && str_contains($both, 'XDEBUG_MODE=off')
        && str_contains($both, 'PHP_INI_SCAN_DIR=:/')
        && str_contains($both, 'leading colon'),
    'combined warning covers both Xdebug and pcov'
);
echo "OK: profiler warnings\n";

// A runner may end before Dawdle waits for it. SIGCHLD says it has, without reaping it.
outliveInterrupts();
if (function_exists('pcntl_waitpid')) {
    foreach (['exit 0' => 0, 'exit 7' => 7, 'kill -TERM $$' => SIGTERM, 'kill -KILL $$' => SIGKILL] as $script => $status) {
        $ended = false;
        pcntl_signal(SIGCHLD, static function () use (&$ended): void {
            $ended = true;
        });
        outliveInterrupts();
        $child = proc_open(['sh', '-c', $script], [], $pipes);
        for ($tries = 0; !$ended && $tries < 10000; $tries++) {
            usleep(1000);
            pcntl_signal_dispatch();
        }
        expect($ended, "runner ended: $script");
        pcntl_signal(SIGCHLD, SIG_DFL);
        expect(waitRunner($child) === $status, "status of an ended runner: $script");
        expect(pcntl_signal_get_handler(SIGINT) === SIG_DFL && pcntl_signal_get_handler(SIGTERM) === SIG_DFL,
            "default signals after an ended runner: $script");
    }
    expect(waitRunner(proc_open(['sh', '-c', 'sleep 0.2; exit 7'], [], $pipes)) === 7, 'status of a running runner');
} else {
    echo "SKIP: the controller PHP has no pcntl; waiting for an ended runner not tested\n";
}
echo "OK: runner configuration, outside aggregation and runner status\n";

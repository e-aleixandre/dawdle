<?php
declare(strict_types=1);

require __DIR__ . '/reader.php';

$header = "T\t1000\t0\t6\t5\t6\t0\t0\tTest.php\tTest\ttestRun\t\n";
$tail = RUNTIME_ROW . "G\tCase\t1\t500\t1000\nG\tExecute\t6\t500\t500\n.\nEND\n";
$x = "X\t0\t6\t6\t6\t500\t\t\n";
$f = tempnam(sys_get_temp_dir(), 'dawdle-');
try {
    foreach (['reads' => $x, 'clipped' => $x, 'writes' => "X\t0\t6\t6\t0\t500\t\t\n"] as $name => $row) {
        $h = $name === 'clipped' ? str_replace("1000\t0", "1000\t1", $header) : $header;
        file_put_contents($f, $h . $row . $tail);
        // Factory reads are subject to --min-ms like any signal; 0 includes 500 ns.
        $r = analyze($f, 0.0);
        if (($name === 'reads') !== isset($r['signals']['factory_repeated_reads']) || $r['totals']['layers_ns']['pdo'] !== 500) {
            throw new RuntimeException($name);
        }
        if ($name === 'reads' && analyze($f)['signals'] !== []) {
            throw new RuntimeException('default min_ms must hide 500 ns');
        }
    }
    foreach (['', $x . $x, "X\t0\n", "X\t0\t6\t3\t6\t500\t\t\n", "X\t2\t6\t6\t6\t500\t\t\n", "X\t0\t6\t6\tx\t500\t\t\n"] as $bad) {
        file_put_contents($f, $header . $bad . $tail);
        try {
            analyze($f);
        } catch (RuntimeException) {
            continue;
        }
        throw new RuntimeException('Invalid context accepted');
    }

    $base = $header . "X\t0\t0\t0\t0\t0\t\t\n";
    $read = "R\tbody\t6\t6\t500\t\n";
    $lazy = "L\t500\tTest.php:9\nG\tLazyLoad\t6\t0\t500\n";
    $profile = "F\t2\t2\t3\t600\t500\nC\tRootFactory\t2\t0\t600\nC\tChildFactory\t0\t2\t400\n";
    $trace = $base . $read . $lazy . $profile . $tail;
    file_put_contents($f, $trace);
    $leads = analyze($f, 0.0005)['signals'];
    if (!isset($leads['body_repeated_reads'], $leads['lazy_loading'], $leads['factory_cascade']) || isset($leads['body_repeated_reads'][0]['first_site'])
        || analyze($f, 0.000501)['signals'] !== []) {
        throw new RuntimeException('Scoped leads must respect min_ms and missing sites');
    }
    file_put_contents($f, str_replace("1000\t0", "1000\t1", $trace));
    if (analyze($f, 0.0)['signals'] !== []) {
        throw new RuntimeException('Clipped case produced scoped leads');
    }
    foreach ([$read . $read, "R\tsetup\t6\t6\t500\t\n", "R\tbody\t7\t6\t500\t\n", "R\tbody\t6\t6\t501\t\n", "L\t500\t\n",
        $profile . $profile, $profile . "C\tRootFactory\t1\t1\t500\n", "F\t1\t1\t2\t500\t0\n", str_replace("F\t2", "F\t4", $profile)] as $bad) {
        file_put_contents($f, $base . $bad . $tail);
        try {
            analyze($f);
        } catch (RuntimeException) {
            continue;
        }
        throw new RuntimeException('Invalid scoped lead accepted');
    }
} finally {
    unlink($f);
}
echo "OK: scoped reads, repeated writes, lazy loads, cascades, clipping and invalid context\n";

<?php
declare(strict_types=1);

require __DIR__ . '/reader.php';

$header = "T\t1000\t0\t6\t5\t6\t0\t0\tTest.php\tTest\ttestRun\t\n";
$tail = "G\tCase\t1\t500\t1000\nG\tExecute\t6\t500\t500\n.\nEND\n";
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
} finally {
    unlink($f);
}
echo "OK: factory reads, repeated writes, clipping and invalid context\n";

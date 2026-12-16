<?php
declare(strict_types=1);

require __DIR__ . '/reader.php';

$header = "T\t1000\t0\t6\t5\t6\t0\t0\tTest.php\tTest\ttestRun\t\t\n";
$tail = RUNTIME_ROW . "G\tCase\t1\t500\t1000\nG\tExecute\t6\t500\t500\n.\nEND\n";
$x = "X\t0\t6\t6\t6\t500\t\t\t0\t0\t\t\t0\t0\n";
$f = tempnam(sys_get_temp_dir(), 'dawdle-');
try {
    foreach (['reads' => $x, 'clipped' => $x, 'writes' => "X\t0\t6\t6\t0\t500\t\t\t0\t0\t\t\t0\t0\n"] as $name => $row) {
        $h = $name === 'clipped' ? str_replace("1000\t0", "1000\t1", $header) : $header;
        file_put_contents($f, $h . $row . $tail);
        // Six factory reads are below the count that is always reported: --min-ms applies; 0 includes 500 ns.
        $r = analyze($f, 0.0);
        $reads = found($r, 'repeated_reads');
        if (($name === 'reads') !== ($reads !== [] && $reads[0]['scope'] === 'factory' && $reads[0]['peak_select_count'] === 6)
            || $r['totals']['layers_ns']['pdo'] !== 500) {
            throw new RuntimeException($name);
        }
        if ($name === 'reads' && found(analyze($f), 'repeated_reads') !== []) {
            throw new RuntimeException('default min_ms must hide 500 ns');
        }
    }
    foreach (['', $x . $x, "X\t0\n", "X\t0\t6\t6\t6\t500\t\t\n", "X\t0\t6\t3\t6\t500\t\t\t0\t0\t\t\t0\t0\n",
        "X\t2\t6\t6\t6\t500\t\t\t0\t0\t\t\t0\t0\n", "X\t0\t6\t6\tx\t500\t\t\t0\t0\t\t\t0\t0\n"] as $bad) {
        file_put_contents($f, $header . $bad . $tail);
        try {
            analyze($f);
        } catch (RuntimeException) {
            continue;
        }
        throw new RuntimeException('Invalid context accepted');
    }

    $base = $header . "X\t0\t0\t0\t0\t0\t\t\t0\t0\t\t\t0\t0\n";
    $read = "R\tbody\t6\t6\t500\t\t\n";
    $lazy = "L\t500\tTest.php:9\tlaravel/framework\nG\tLazyLoad\t6\t0\t500\n";
    $profile = "F\t2\t2\t3\t600\t500\t0\nC\tRootFactory\t2\t0\t600\t0\t500\nC\tChildFactory\t0\t2\t400\t400\t0\n";
    $trace = $base . $read . $lazy . $profile . $tail;
    file_put_contents($f, $trace);
    $r = analyze($f, 0.0005);
    $reads = found($r, 'repeated_reads');
    $lazy = found($r, 'lazy_loading');
    $cascade = found($r, 'factory_cascade');
    $diagnosed = ['repeated_reads', 'lazy_loading', 'factory_cascade'];
    $above = static fn(array $report): array => array_values(array_intersect(array_column($report['findings'], 'kind'), $diagnosed));
    if (count($reads) !== 1 || $reads[0]['scope'] !== 'body' || isset($reads[0]['site']) || $lazy[0]['site'] !== 'Test.php:9'
        || $lazy[0]['packages'] !== ['laravel/framework'] || $lazy[0]['framework'] !== 'laravel' || $cascade[0]['factory'] !== 'RootFactory'
        || $above(analyze($f, 0.000501)) !== []) {
        throw new RuntimeException('Scoped leads must respect min_ms and missing sites');
    }
    // Each bounded table only silences the findings that depend on it.
    foreach ([1 => ['lazy_loading', 'factory_cascade'], 2 => $diagnosed, 4 => ['repeated_reads', 'lazy_loading'],
        7 => ['lazy_loading']] as $bits => $kept) {
        file_put_contents($f, str_replace("1000\t0", "1000\t$bits", $trace));
        $r = analyze($f, 0.0);
        $kinds = $above($r);
        sort($kinds);
        sort($kept);
        if ($kinds !== $kept || $r['totals']['clipped_tests'] !== 1 || count($r['totals']['clipped_limits']) !== substr_count(decbin($bits), '1')) {
            throw new RuntimeException("Clipped tables $bits silenced unrelated findings");
        }
    }
    file_put_contents($f, str_replace("1000\t0", "1000\t16", $trace));
    try {
        analyze($f);
        throw new LogicException('Unknown clipped table accepted');
    } catch (RuntimeException) {
    }
    foreach ([$read . $read, "R\tsetup\t6\t6\t500\t\t\n", "R\tbody\t7\t6\t500\t\t\n", "R\tbody\t6\t6\t501\t\t\n",
        "R\tbody\t6\t6\t500\t\n", "L\t500\t\n",
        $profile . $profile, $profile . "C\tRootFactory\t1\t1\t500\t500\t0\n", "F\t1\t1\t2\t500\t0\t0\n", str_replace("F\t2", "F\t4", $profile),
        str_replace("500\t0\n", "500\t1\n", $profile),
        // Class cascades: a pre-W2 row, more than the class's own time, a child that roots nothing, a total they do not reach.
        str_replace("\t500\nC", "\nC", $profile), str_replace("600\t0\t500\n", "600\t0\t601\n", $profile),
        str_replace("400\t400\t0\n", "400\t400\t1\n", $profile), str_replace("600\t0\t500\n", "600\t0\t499\n", $profile)] as $bad) {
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

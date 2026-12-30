<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** Waits WAIT_MS while three child processes use CHILD_MS of CPU each: the wait and the CPU overlap. */
final class ParallelChildrenTest extends TestCase
{
    public function testWaitsWhileChildrenCompute(): void
    {
        $code = '$until = 1000 * (int) getenv("CHILD_MS"); do { for ($i = 0; $i < 10000; ++$i) { sqrt($i); } $u = getrusage(); }'
            . ' while (1e6 * $u["ru_utime.tv_sec"] + $u["ru_utime.tv_usec"] + $u["ru_stime.tv_usec"] < $until);';
        $children = [];
        for ($i = 0; $i < 3; ++$i) {
            $children[] = proc_open([PHP_BINARY, '-n', '-r', $code], [], $pipes);
        }
        usleep(1000 * (int) getenv('WAIT_MS'));
        self::assertSame([0, 0, 0], array_map(proc_close(...), $children));
    }
}

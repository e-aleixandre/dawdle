<?php

declare(strict_types=1);

namespace Dawdle\Tests;

use PHPUnit\Framework\TestCase;

/** Work is measured in CPU time, so a loaded host makes these tests longer but not heavier. */
final class CpuTest extends TestCase
{
    private const BURN = <<<'PHP'
        do {
            for ($i = 0; $i < 10000; ++$i) {
                sqrt($i);
            }
            $u = getrusage();
        } while (1e6 * ($u['ru_utime.tv_sec'] + $u['ru_stime.tv_sec']) + $u['ru_utime.tv_usec'] + $u['ru_stime.tv_usec'] < $until);
        PHP;

    public function testComputes(): void
    {
        self::burn();
        self::assertTrue(true);
    }

    public function testWaits(): void
    {
        usleep(300_000);
        self::assertTrue(true);
    }

    public function testChildComputes(): void
    {
        $child = proc_open([PHP_BINARY, '-n', '-r', '$until = 200000;' . self::BURN], [], $pipes);
        self::assertSame(0, proc_close($child));
    }

    public function testComputesAndWaits(): void
    {
        self::burn();
        usleep(300_000);
        self::assertTrue(true);
    }

    /** 200 ms of this process's CPU. */
    private static function burn(): void
    {
        $u = getrusage();
        $until = 200_000 + 1e6 * ($u['ru_utime.tv_sec'] + $u['ru_stime.tv_sec']) + $u['ru_utime.tv_usec'] + $u['ru_stime.tv_usec'];
        eval(self::BURN);
    }
}

<?php

declare(strict_types=1);

namespace Dawdle\Tests;

use PDO;
use PHPUnit\Framework\TestCase;

final class RuntimeTest extends TestCase
{
    private static string $cache = '';
    private string $scratch = '';

    protected function tearDown(): void
    {
        $this->scratch = '';
    }

    public function testFixedDelay(): void
    {
        usleep(1000);
        self::assertTrue(true);
    }

    public function testPollDatabase(): void
    {
        $db = new PDO('sqlite::memory:');
        usleep(500);
        for ($i = 0; $i < 5; ++$i) {
            self::assertSame(1, $db->query('SELECT 1')->fetchColumn());
        }
        usleep(500);
    }

    public function testWaitForProcess(): void
    {
        $process = proc_open([PHP_BINARY, '-n', '-r', 'exit(0);', 'command_canary'], [], $pipes);
        usleep(500);
        self::assertSame(0, proc_close($process));
    }

    public function testPollChildren(): void
    {
        $children = [];
        for ($i = 0; $i < 3; ++$i) {
            $children[] = proc_open([PHP_BINARY, '-n', '-r', 'usleep(50000);'], [], $pipes);
        }
        do {
            usleep(10_000);
            $running = array_filter($children, static fn($child): bool => proc_get_status($child)['running']);
        } while ($running);
        foreach ($children as $child) {
            proc_close($child);
        }
        self::assertCount(3, $children);
    }

    public function testRetainedAfterTeardown(): void
    {
        self::$cache = str_repeat('x', 5 << 20);
        self::assertNotEmpty(self::$cache);
    }

    public function testReleasedInTeardown(): void
    {
        self::$cache = '';
        $this->scratch = str_repeat('y', 8 << 20);
        self::assertNotEmpty($this->scratch);
    }

    public function testLowYield(): void
    {
        for ($i = 0; $i < 10; ++$i) {
            gc_collect_cycles();
        }
        self::assertTrue(true);
    }

    public function testCollectedCycles(): void
    {
        for ($i = 0; $i < 200; ++$i) {
            $cycle = new \stdClass();
            $cycle->self = $cycle;
            unset($cycle);
        }
        self::assertGreaterThanOrEqual(200, gc_collect_cycles());
    }
}

<?php

declare(strict_types=1);

namespace Dawdle\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RetentionTest extends TestCase
{
    private static array $cache = [];

    /** PHPUnit 9 reads the annotation; 10 and later read the attribute.
     * @dataProvider cases
     */
    #[DataProvider('cases')]
    public function testSmallAllocation(int $key): void
    {
        self::$cache[$key] = str_repeat('a', 2 << 20);
        self::assertNotEmpty(self::$cache[$key]);
    }

    /** Suites often collect cycles between tests: the collector's time is what the retained memory costs here. */
    protected function tearDown(): void
    {
        gc_collect_cycles();
    }

    public static function cases(): iterable
    {
        foreach (range(1, 10) as $key) {
            yield [$key];
        }
    }

    public static function tearDownAfterClass(): void
    {
        self::$cache = [];
    }
}

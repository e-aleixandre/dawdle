<?php

declare(strict_types=1);

namespace Dawdle\Tests\DatasetChurn;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Every row pays the same setUp, whatever the data set holds. */
final class ChurnTest extends TestCase
{
    private string $world = '';

    protected function setUp(): void
    {
        $this->world = self::work(10_000_000);
    }

    /** CPU work for a fixed time, not a fixed count: the ratios hold on fast and slow machines alike. */
    private static function work(int $ns): string
    {
        $hash = 'seed';
        $until = hrtime(true) + $ns;
        while (hrtime(true) < $until) {
            $hash = md5($hash);
        }

        return $hash;
    }

    /** @return list<array{int}> */
    public static function rows(): array
    {
        return array_map(static fn(int $row): array => [$row], range(1, 12));
    }

    /** @return list<array{int}> */
    public static function fewRows(): array
    {
        return array_map(static fn(int $row): array => [$row], range(1, 9));
    }

    /** Twelve rows that check a value: a setUp the body never reads is most of their time. */
    #[DataProvider('rows')]
    public function testRowsRepeatTheSetUp(int $row): void
    {
        self::assertGreaterThan(0, $row);
        self::assertNotSame('', $this->world);
    }

    /** One row short of a data set: the same setUp, no finding. */
    #[DataProvider('fewRows')]
    public function testNineRowsAreNotADataSet(int $row): void
    {
        self::assertGreaterThan(0, $row);
    }

    /** Twelve rows whose own work dwarfs the setUp: nothing to report. */
    #[DataProvider('rows')]
    public function testRowsWithHeavyBodies(int $row): void
    {
        self::assertNotSame('', self::work(60_000_000));
        self::assertGreaterThan(0, $row);
    }
}

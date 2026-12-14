<?php

declare(strict_types=1);

namespace Dawdle\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Six fetches of one SELECT next to a single read that costs about as much as
 * all of them: repeated_reads must time the six, including the first four and
 * their fetches, and leave the single read out.
 */
final class RepeatedReadTimeTest extends TestCase
{
    /** Reads are recognized by their leading keyword, so the CTE goes in a subquery. */
    private const ROWS = 'SELECT x FROM (WITH RECURSIVE n(x) AS (SELECT 1 UNION ALL SELECT x + 1 FROM n WHERE x < %d) SELECT x FROM n)';

    public function testRepeatedFetchesBesideOneHeavyRead(): void
    {
        $db = new \PDO('sqlite::memory:');
        // Prepared each time, as ORMs do: a repeat is a new prepare of the same SQL.
        for ($i = 0; $i < 6; ++$i) {
            $rows = $db->prepare(sprintf(self::ROWS, 20000));
            self::assertTrue($rows->execute());
            self::assertCount(20000, $rows->fetchAll(\PDO::FETCH_COLUMN));
        }
        $single = $db->query(sprintf(self::ROWS, 120000));
        self::assertNotFalse($single);
        self::assertCount(120000, $single->fetchAll(\PDO::FETCH_COLUMN));
    }
}

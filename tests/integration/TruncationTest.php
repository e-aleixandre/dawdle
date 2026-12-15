<?php

declare(strict_types=1);

namespace Dawdle\Tests;

use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Orchestra\Testbench\TestCase;

/** DatabaseTruncation resets the database before each test: its statements are the reset's own, never a manual reset. */
final class TruncationTest extends TestCase
{
    use DatabaseTruncation;

    protected function getEnvironmentSetUp($app): void
    {
        $app['config']->set('database.default', 'sqlite');
        $app['config']->set('database.connections.sqlite', ['driver' => 'sqlite', 'database' => ':memory:']);
    }

    /** Runs inside the reset, so its statements are reset time, as a slow server's truncations would be. */
    protected function beforeTruncatingDatabase(): void
    {
        self::assertTrue(DB::statement('CREATE TABLE IF NOT EXISTS reset_control (id INTEGER)'));
        $rows = DB::selectOne('SELECT count(*) AS n FROM (WITH RECURSIVE n(x) AS (SELECT 1 UNION ALL SELECT x + 1 FROM n WHERE x < 300000) SELECT x FROM n)');
        self::assertSame(300000, $rows->n);
    }

    public function testTraitOwnsCleanup(): void
    {
        self::assertSame(1, DB::selectOne('SELECT 1 AS n')->n);
    }

    public function testEachTestTruncates(): void
    {
        self::assertSame(2, DB::selectOne('SELECT 2 AS n')->n);
    }

    public function testAgain(): void
    {
        self::assertSame(3, DB::selectOne('SELECT 3 AS n')->n);
    }
}

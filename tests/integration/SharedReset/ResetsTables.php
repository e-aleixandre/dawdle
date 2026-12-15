<?php

declare(strict_types=1);

namespace Dawdle\Tests\SharedReset;

use Illuminate\Support\Facades\DB;
use Orchestra\Testbench\TestCase;

/** A base class whose tearDown rebuilds a table by hand for every test of the directory. */
abstract class ResetsTables extends TestCase
{
    protected function getEnvironmentSetUp($app): void
    {
        $app['config']->set('database.default', 'sqlite');
        $app['config']->set('database.connections.sqlite', ['driver' => 'sqlite', 'database' => ':memory:']);
    }

    // SQLite has no TRUNCATE: dropping and refilling the table is the same manual reset, slow enough to rank.
    protected function tearDown(): void // site: reset
    {
        DB::statement('DROP TABLE IF EXISTS ledger');
        DB::statement('CREATE TABLE ledger AS WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n LIMIT 100000)'
            . ' SELECT i AS id, hex(randomblob(16)) AS entry FROM n');
        parent::tearDown();
    }
}

<?php

declare(strict_types=1);

namespace Dawdle\Tests\Diagnostics;

use Dawdle\Tests\Support\SqliteLock;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Orchestra\Testbench\TestCase;

require_once __DIR__ . '/Support/SqliteLock.php';

final class LaravelDiagnosticsTest extends TestCase
{
    private ?SqliteLock $lock = null;

    protected function getEnvironmentSetUp($app): void
    {
        $this->lock = new SqliteLock();
        $app['config']->set('database.default', 'sqlite');
        // Only the lock matters here. Without fsync, a busy shared disk cannot turn DDL into a slow statement.
        $app['config']->set('database.connections.sqlite', ['driver' => 'sqlite', 'database' => $this->lock->path, 'synchronous' => 'off']);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        $this->lock = null;
    }

    public function testQueryLogEnabledRecordsManualDdl(): void
    {
        $this->lock->release();
        DB::enableQueryLog();
        $this->runDdl();
        self::assertCount(3, DB::getQueryLog());
    }

    public function testQueryLogDisabledRecordsNothing(): void
    {
        $this->lock->release();
        DB::disableQueryLog();
        $this->runDdl();
        self::assertSame([], DB::getQueryLog());
        self::assertSame([], DB::select("SELECT name FROM sqlite_master WHERE name = 'notes'"));
    }

    public function testControlWithoutDdl(): void
    {
        $this->lock->release();
        DB::enableQueryLog();
        self::assertNotNull(DB::selectOne('SELECT ? AS value', ['private_parameter_canary']));
        self::assertCount(1, DB::getQueryLog());
    }

    public function testBlockedWriteTimesOut(): void
    {
        DB::statement(SqliteLock::BUSY_TIMEOUT);
        $this->expectException(QueryException::class);
        DB::statement('BEGIN IMMEDIATE');
    }

    public function testWriteWithoutContention(): void
    {
        DB::statement(SqliteLock::BUSY_TIMEOUT);
        $this->lock->release();
        self::assertTrue(DB::statement('BEGIN IMMEDIATE'));
    }

    private function runDdl(): void
    {
        // Whichever call wins the timing sample, both cases have the same application site.
        foreach ([
            ['statement', 'CREATE TABLE notes (id INTEGER PRIMARY KEY, body TEXT)'],
            ['statement', 'ALTER TABLE notes ADD COLUMN extra TEXT'],
            ['unprepared', 'DROP TABLE notes'],
        ] as [$method, $sql]) {
            DB::$method($sql); // site: ddl
        }
    }
}

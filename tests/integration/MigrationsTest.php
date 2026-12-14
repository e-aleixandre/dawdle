<?php

declare(strict_types=1);

namespace Dawdle\Tests;

use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Orchestra\Testbench\TestCase;

final class MigrationsTest extends TestCase
{
    use DatabaseMigrations;

    protected function getEnvironmentSetUp($app): void
    {
        $app['config']->set('database.default', 'sqlite');
        $app['config']->set('database.connections.sqlite', ['driver' => 'sqlite', 'database' => ':memory:']);
    }

    /** Statements and a command run by the reset itself, like a schema dump loaded with the database client. */
    protected function beforeRefreshingDatabase(): void
    {
        self::assertTrue(DB::statement('CREATE TABLE reset_control (id INTEGER)'));
        $process = proc_open([PHP_BINARY, '-n', '-r', 'usleep(20000);'], [], $pipes);
        self::assertIsResource($process);
        self::assertSame(0, proc_close($process));
    }

    public function testTraitOwnsCleanup(): void
    {
        self::assertSame('sqlite', DB::getDriverName());
    }
}

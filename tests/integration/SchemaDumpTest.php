<?php

declare(strict_types=1);

namespace Dawdle\Tests;

use Illuminate\Support\Facades\DB;
use Orchestra\Testbench\TestCase;

/** A fresh database loads the schema dump before it runs the remaining migrations. */
final class SchemaDumpTest extends TestCase
{
    protected function getEnvironmentSetUp($app): void
    {
        $app['config']->set('database.default', 'sqlite');
        $app['config']->set('database.connections.sqlite', ['driver' => 'sqlite', 'database' => ':memory:']);
    }

    public function testMigrateLoadsTheDump(): void
    {
        $this->artisan('migrate', ['--schema-path' => __DIR__ . '/Support/schema.sql'])->assertSuccessful();
        self::assertSame(0, DB::table('schema_control')->count());
    }
}

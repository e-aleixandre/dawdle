<?php

declare(strict_types=1);

namespace Dawdle\Tests;

use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Orchestra\Testbench\TestCase;

final class TruncationTest extends TestCase
{
    use DatabaseTruncation;

    protected function getEnvironmentSetUp($app): void
    {
        $app['config']->set('database.default', 'sqlite');
        $app['config']->set('database.connections.sqlite', ['driver' => 'sqlite', 'database' => ':memory:']);
    }

    protected function beforeTruncatingDatabase(): void
    {
        self::assertTrue(DB::statement('CREATE TABLE reset_control (id INTEGER)'));
    }

    public function testTraitOwnsCleanup(): void
    {
        self::assertSame(1, DB::selectOne('SELECT 1 AS n')->n);
    }
}

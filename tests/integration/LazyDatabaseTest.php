<?php

declare(strict_types=1);

namespace Dawdle\Tests;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Orchestra\Testbench\TestCase;

final class LazyRow extends Model
{
}

final class LazyRows extends Factory
{
    protected $model = LazyRow::class;

    public function definition(): array
    {
        return ['n' => DB::selectOne('SELECT 1 AS n')->n];
    }
}

/** The deferred database reset fires inside the factory, not in scenario construction. */
final class LazyDatabaseTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function getEnvironmentSetUp($app): void
    {
        $app['config']->set('database.default', 'sqlite');
        $app['config']->set('database.connections.sqlite', ['driver' => 'sqlite', 'database' => ':memory:']);
    }

    protected function beforeRefreshingDatabase(): void
    {
        DB::statement('CREATE TABLE reset_control (id INTEGER)');
        // Identical reads issued by the deferred reset must not count as factory reads.
        for ($i = 0; $i < 6; $i++) {
            DB::selectOne('SELECT 1 AS n');
        }
    }

    public function testDeferredResetInsideFactory(): void
    {
        self::assertSame(1, LazyRows::new()->make()->n);
    }
}

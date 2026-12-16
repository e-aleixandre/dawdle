<?php

declare(strict_types=1);

namespace Dawdle\Tests;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Orchestra\Testbench\TestCase;

final class Row extends Model
{
    public $timestamps = false;
    protected $table = 'samples';
}

final class Rows extends Factory
{
    protected $model = Row::class;
    public bool $read = false;

    public function definition(): array
    {
        if ($this->read) {
            DB::select('SELECT 1 /* private_sql_canary */');
        }

        return [
            'n' => $this->faker->numberBetween(1, 9),
            'digest' => Hash::make('private_password_canary', ['rounds' => 4]),
        ];
    }
}

/** Laravel 12 on Testbench: factories, hashing, Faker, Mockery and an HTTP request. */
final class EcosystemTest extends TestCase
{
    use DatabaseTransactions;

    protected function getEnvironmentSetUp($app): void
    {
        $app['config']->set('database.default', 'sqlite');
        $app['config']->set('database.connections.sqlite', ['driver' => 'sqlite', 'database' => ':memory:']);
        $app['config']->set('hashing.driver', 'bcrypt');
    }

    public function testReadsWithinFactory(): void
    {
        DB::statement('CREATE TABLE samples (id INTEGER PRIMARY KEY, n INTEGER, digest TEXT)');
        $factory = Rows::new()->count(6);
        $factory->read = true;
        $factory->create();
        // The same template outside the factory must not raise the factory-scoped peak.
        DB::select('SELECT 1 /* private_sql_canary */');

        self::assertSame(6, Row::query()->count());
        self::assertTrue(Hash::check('private_password_canary', Row::first()->digest));

        $mock = \Mockery::mock(\Countable::class);
        $mock->shouldReceive('count')->once()->andReturn(3);
        self::assertSame(3, count($mock));

        $this->app['router']->get('/observer', fn () => 'ok');
        $this->get('/observer')->assertOk();
    }

    public function testRepeatedWritesOnly(): void
    {
        DB::statement('CREATE TABLE samples (id INTEGER PRIMARY KEY, n INTEGER, digest TEXT)');
        Rows::new()->count(6)->create();

        self::assertSame(6, Row::query()->count());
        // Rounds read from the environment, as config/hashing.php does, are a string.
        self::assertNotEmpty(Hash::make('private_password_canary', ['rounds' => '4']));

        $row = Rows::new()->state(fn () => ['digest' => Hash::driver('argon2id')->make(
            'private_argon_canary',
            ['memory' => 1024, 'time' => 2, 'threads' => 1],
        )])->make();

        self::assertTrue(password_verify('private_argon_canary', $row->digest));
    }
}

<?php

declare(strict_types=1);

namespace Dawdle\Tests\Cascade;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Orchestra\Testbench\TestCase;

final class Country extends Model
{
    public $timestamps = false;
    protected $table = 'countries';
}

final class City extends Model
{
    public $timestamps = false;
    protected $table = 'cities';
}

final class Street extends Model
{
    public $timestamps = false;
    protected $table = 'streets';
}

final class CountryFactory extends Factory
{
    protected $model = Country::class;

    public function definition(): array
    {
        return ['name' => 'c'];
    }
}

final class CityFactory extends Factory
{
    protected $model = City::class;

    public function definition(): array
    {
        return ['country_id' => CountryFactory::new()];
    }
}

final class StreetFactory extends Factory
{
    protected $model = Street::class;

    public function definition(): array
    {
        return ['city_id' => CityFactory::new()];
    }
}

/** Three nested factory levels persisted to sqlite, versus a flat batch. */
final class LaravelCascadeTest extends TestCase
{
    /** @var list<string> */
    private array $inserts = [];

    protected function getEnvironmentSetUp($app): void
    {
        $app['config']->set('database.default', 'sqlite');
        $app['config']->set('database.connections.sqlite', ['driver' => 'sqlite', 'database' => ':memory:']);
    }

    protected function setUp(): void
    {
        parent::setUp();
        DB::statement('CREATE TABLE countries (id INTEGER PRIMARY KEY, name TEXT)');
        DB::statement('CREATE TABLE cities (id INTEGER PRIMARY KEY, country_id INTEGER)');
        DB::statement('CREATE TABLE streets (id INTEGER PRIMARY KEY, city_id INTEGER)');
        DB::listen(function ($q): void {
            if (preg_match('/^insert into "(\w+)"/', $q->sql, $m)) {
                $this->inserts[] = $m[1];
            }
        });
    }

    public function testThreeLevelCascadeInsertsParentsFirst(): void
    {
        $street = StreetFactory::new()->create();

        self::assertSame(['countries', 'cities', 'streets'], $this->inserts);
        self::assertSame(1, (int) $street->city_id);
        self::assertSame(1, City::query()->findOrFail($street->city_id)->country_id);
        self::assertSame(1, Country::query()->count());
    }

    public function testCascadeRepeatsPerRow(): void
    {
        StreetFactory::new()->count(3)->create();

        self::assertSame(3, Country::query()->count());
        self::assertSame(9, count($this->inserts));
    }

    public function testRepeatedChildren(): void
    {
        // An unrelated flat build, slower than the cascade, neither adds to its exposure nor becomes its root.
        CountryFactory::new()->state(function (): array {
            usleep(50_000);
            return [];
        })->create();
        CityFactory::new()->count(3)->create();

        self::assertSame(4, Country::query()->count());
        self::assertSame(3, City::query()->count());
    }

    public function testFlatBatchWithoutCascade(): void
    {
        CountryFactory::new()->count(3)->create();

        self::assertSame(['countries', 'countries', 'countries'], $this->inserts);
        self::assertSame(0, City::query()->count());
    }

    public function testExplicitParentsSuppressCascade(): void
    {
        $country = CountryFactory::new()->create();
        $city = CityFactory::new()->create(['country_id' => $country->id]);
        StreetFactory::new()->count(3)->create(['city_id' => $city->id]);

        self::assertSame(['countries', 'cities', 'streets', 'streets', 'streets'], $this->inserts);
    }
}

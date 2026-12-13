<?php

declare(strict_types=1);

namespace Dawdle\Tests\FoundryCascade;

use PHPUnit\Framework\TestCase;
use Zenstruck\Foundry\Configuration;
use Zenstruck\Foundry\ObjectFactory;
use Zenstruck\Foundry\Persistence\PersistentObjectFactory;
use Zenstruck\Foundry\Test\UnitTestConfig;

final class Country
{
    public static int $built = 0;
    public string $name = '';
}

final class City
{
    public static int $built = 0;
    public ?Country $country = null;
}

final class Street
{
    public static int $built = 0;
    public ?City $city = null;
}

/** @extends ObjectFactory<Country> */
final class CountryFactory extends ObjectFactory
{
    public static function class(): string
    {
        return Country::class;
    }

    protected function defaults(): array|callable
    {
        Country::$built++;

        return ['name' => 'c'];
    }
}

/** @extends ObjectFactory<City> */
final class CityFactory extends ObjectFactory
{
    public static function class(): string
    {
        return City::class;
    }

    protected function defaults(): array|callable
    {
        City::$built++;

        return ['country' => CountryFactory::new()];
    }
}

/** @extends PersistentObjectFactory<Street> */
final class StreetFactory extends PersistentObjectFactory
{
    public static function class(): string
    {
        return Street::class;
    }

    protected function defaults(): array|callable
    {
        Street::$built++;

        return ['city' => CityFactory::new()];
    }
}

/** Three nested Foundry object-factory levels, versus a flat batch. */
final class FoundryCascadeTest extends TestCase
{
    protected function setUp(): void
    {
        Country::$built = City::$built = Street::$built = 0;
        Configuration::boot(UnitTestConfig::build());
    }

    protected function tearDown(): void
    {
        Configuration::shutdown();
    }

    public function testThreeLevelCascade(): void
    {
        $street = StreetFactory::new()->withoutPersisting()->create();

        self::assertSame('c', $street->city->country->name);
        self::assertSame([1, 1, 1], [Street::$built, City::$built, Country::$built]);
    }

    public function testCascadeRepeatsPerObject(): void
    {
        $streets = StreetFactory::new()->withoutPersisting()->many(3)->create();

        self::assertCount(3, $streets);
        self::assertNotSame($streets[0]->city, $streets[1]->city);
        self::assertSame([3, 3, 3], [Street::$built, City::$built, Country::$built]);
    }

    public function testFlatBatchWithoutCascade(): void
    {
        $countries = CountryFactory::new()->many(3)->create();

        self::assertCount(3, $countries);
        self::assertSame([0, 0, 3], [Street::$built, City::$built, Country::$built]);
    }
}

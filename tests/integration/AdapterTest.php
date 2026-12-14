<?php

declare(strict_types=1);

namespace Dawdle\Tests;

use Dawdle\Tests\Support\OrmConfig;
use Doctrine\Common\DataFixtures\FixtureInterface;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\Persistence\ObjectManager;
use Nelmio\Alice\Loader\NativeLoader;
use PHPUnit\Framework\TestCase;
use Zenstruck\Foundry\Configuration;
use Zenstruck\Foundry\ObjectFactory;
use Zenstruck\Foundry\Test\UnitTestConfig;

require_once __DIR__ . '/Support/OrmConfig.php';

final class Item
{
    public string $name = '';
}

/** @extends ObjectFactory<Item> */
final class ItemFactory extends ObjectFactory
{
    public static function class(): string
    {
        return Item::class;
    }

    protected function defaults(): array|callable
    {
        return ['name' => 'fixture'];
    }
}

final class InitialRows implements FixtureInterface
{
    public function load(ObjectManager $manager): void
    {
        $manager->getConnection()->executeStatement('INSERT INTO sample (id) VALUES (10)');
    }
}

/** Fixture adapters: Foundry, Alice and Doctrine Data Fixtures. */
final class AdapterTest extends TestCase
{
    public function testFoundry(): void
    {
        Configuration::boot(UnitTestConfig::build());
        try {
            self::assertSame('fixture', ItemFactory::new()->create()->name);
        } finally {
            Configuration::shutdown();
        }
    }

    public function testAlice(): void
    {
        $items = (new NativeLoader())->loadData([Item::class => ['item' => ['name' => 'fixture']]]);

        self::assertSame('fixture', $items->getObjects()['item']->name);
    }

    public function testDoctrineFixtures(): void
    {
        $em = new EntityManager(
            DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]),
            OrmConfig::attributes(__DIR__ . '/Support'),
        );
        $db = $em->getConnection();
        $db->executeStatement('CREATE TABLE sample (id INTEGER PRIMARY KEY)');

        (new InitialRows())->load($em);

        self::assertSame(10, (int) $db->fetchOne('SELECT id FROM sample'));
    }
}

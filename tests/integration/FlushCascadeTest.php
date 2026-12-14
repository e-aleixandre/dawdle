<?php

declare(strict_types=1);

namespace Dawdle\Tests\FlushCascade;

use Dawdle\Tests\Support\OrmConfig;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping as ORM;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;
use Zenstruck\Foundry\Configuration;
use Zenstruck\Foundry\ObjectFactory;
use Zenstruck\Foundry\Test\UnitTestConfig;

require_once __DIR__ . '/Support/OrmConfig.php';

#[ORM\Entity, ORM\Table(name: 'profiles')]
class Profile
{
    #[ORM\Id, ORM\Column(type: 'integer'), ORM\GeneratedValue]
    public ?int $id = null;
}

#[ORM\Entity, ORM\Table(name: 'accounts')]
class Account
{
    #[ORM\Id, ORM\Column(type: 'integer'), ORM\GeneratedValue]
    public ?int $id = null;

    #[ORM\OneToOne]
    public ?Profile $profile = null;
}

/** Saves each object as soon as it is built, like a persistent factory that flushes per creation. */
final class Store
{
    public static EntityManager $em;

    public static function save(object $object): void
    {
        self::$em->persist($object);
        self::$em->flush();
    }
}

/** @extends ObjectFactory<Profile> */
final class ProfileFactory extends ObjectFactory
{
    public static function class(): string
    {
        return Profile::class;
    }

    protected function defaults(): array|callable
    {
        return [];
    }

    protected function initialize(): static
    {
        return $this->afterInstantiate(Store::save(...));
    }
}

/** @extends ObjectFactory<Account> */
final class AccountFactory extends ObjectFactory
{
    public static function class(): string
    {
        return Account::class;
    }

    protected function defaults(): array|callable
    {
        return ['profile' => ProfileFactory::new()];
    }

    protected function initialize(): static
    {
        return $this->afterInstantiate(Store::save(...));
    }
}

/**
 * A Foundry cascade whose cost is the flushes: each of 300 accounts builds its
 * own profile, 1:1, and both flush a unit of work that keeps growing.
 */
final class FlushCascadeTest extends TestCase
{
    protected function setUp(): void
    {
        Store::$em = new EntityManager(
            DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]),
            OrmConfig::attributes(__DIR__),
        );
        (new SchemaTool(Store::$em))->createSchema([
            Store::$em->getClassMetadata(Profile::class),
            Store::$em->getClassMetadata(Account::class),
        ]);
        Configuration::boot(UnitTestConfig::build());
    }

    protected function tearDown(): void
    {
        Configuration::shutdown();
    }

    public function testFlushPerCreation(): void
    {
        $accounts = AccountFactory::new()->many(300)->create();

        self::assertCount(300, $accounts);
        self::assertNotSame($accounts[0]->profile, $accounts[1]->profile);
        self::assertSame(300, Store::$em->getRepository(Profile::class)->count([]));
    }
}

<?php

declare(strict_types=1);

namespace Dawdle\Tests\FoundryFactoryLoop;

use Dawdle\Tests\Support\OrmConfig;
use Dawdle\Tests\Support\Sample;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;
use Zenstruck\Foundry\Configuration;
use Zenstruck\Foundry\ObjectFactory;
use Zenstruck\Foundry\Test\UnitTestConfig;

require_once __DIR__ . '/Support/OrmConfig.php';
require_once __DIR__ . '/Support/Sample.php';

/** @extends ObjectFactory<Sample> */
final class SampleFactory extends ObjectFactory
{
    public static function class(): string
    {
        return Sample::class;
    }

    protected function defaults(): array|callable
    {
        return [];
    }
}

/** Foundry fans many() out to one top-level build per object, each saved through Doctrine. */
final class FoundryFactoryLoopTest extends TestCase
{
    private EntityManager $em;

    protected function setUp(): void
    {
        $this->em = new EntityManager(
            DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]),
            OrmConfig::attributes(__DIR__),
        );
        (new SchemaTool($this->em))->createSchema([$this->em->getClassMetadata(Sample::class)]);
        Configuration::boot(UnitTestConfig::build());
    }

    protected function tearDown(): void
    {
        Configuration::shutdown();
    }

    public function testManyFlatCreates(): void
    {
        $factory = SampleFactory::new()->afterInstantiate(function (Sample $sample): void {
            $this->em->persist($sample);
            $this->em->flush();
        });
        self::assertCount(25, $factory->many(25)->create());
        self::assertSame(25, $this->em->getRepository(Sample::class)->count([]));
    }

    public function testFewCreates(): void
    {
        self::assertCount(5, SampleFactory::new()->many(5)->create());
    }
}

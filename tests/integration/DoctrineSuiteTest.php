<?php

declare(strict_types=1);

namespace Dawdle\Tests;

use Dawdle\Tests\Support\OrmConfig;
use Dawdle\Tests\Support\Sample;
use Doctrine\Common\DataFixtures\FixtureInterface;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ObjectManager;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/OrmConfig.php';
require_once __DIR__ . '/Support/Sample.php';

/**
 * Suite semantics on real Doctrine:
 * - repeated_fixture_world: all five cases run the same fixture in setUp; the first three bodies are trivial.
 * - heavy_identity_map: testFlushesKeepManagedEntities flushes seven times over 1000 managed entities (no clear),
 *   testFlushesAfterClear is the control (nothing managed to scan).
 */
final class DoctrineSuiteTest extends TestCase
{
    private EntityManager $em;

    protected function setUp(): void
    {
        $this->em = new EntityManager(
            DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]),
            OrmConfig::attributes(__DIR__ . '/Support'),
        );
        (new SchemaTool($this->em))->createSchema([$this->em->getClassMetadata(Sample::class)]);

        (new class implements FixtureInterface {
            public function load(ObjectManager $manager): void
            {
                // Model a slow fixture source so setup dominates even with a cold repository or a busy host.
                usleep(120_000);
                for ($i = 0; $i < 1000; ++$i) {
                    $manager->persist(new Sample());
                }
                $manager->flush();
            }
        })->load($this->em);
    }

    public function testFirstFixtureCase(): void
    {
        self::assertSame(1000, $this->em->getRepository(Sample::class)->count([]));
    }

    public function testSecondFixtureCase(): void
    {
        self::assertNotNull($this->em->find(Sample::class, 1));
    }

    public function testThirdFixtureCase(): void
    {
        self::assertSame('sample', $this->em->find(Sample::class, 2)?->value);
    }

    public function testFlushesKeepManagedEntities(): void
    {
        $this->flushSevenTimes();
    }

    public function testFlushesAfterClear(): void
    {
        $this->em->clear();
        $this->flushSevenTimes();
    }

    private function flushSevenTimes(): void
    {
        for ($i = 0; $i < 7; ++$i) {
            $this->em->flush();
        }
        self::assertTrue($this->em->isOpen());
    }
}

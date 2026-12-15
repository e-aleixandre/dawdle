<?php

declare(strict_types=1);

namespace Dawdle\Tests\DoctrineReset;

use Dawdle\Tests\Support\OrmConfig;
use Dawdle\Tests\Support\Reset\Row;
use Doctrine\Common\DataFixtures\Purger\ORMPurger;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\Migrations\Configuration\Configuration as MigrationsConfiguration;
use Doctrine\Migrations\Configuration\Connection\ExistingConnection;
use Doctrine\Migrations\Configuration\Migration\ExistingConfiguration;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\Metadata\Storage\TableMetadataStorageConfiguration;
use Doctrine\Migrations\MigratorConfiguration;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\HttpKernel\KernelInterface;
use Zenstruck\Foundry\Configuration;
use Zenstruck\Foundry\FactoryRegistry;
use Zenstruck\Foundry\FakerAdapter;
use Zenstruck\Foundry\Object\Instantiator;
use Zenstruck\Foundry\ORM\ResetDatabase\DamaDatabaseResetter;
use Zenstruck\Foundry\ORM\ResetDatabase\OrmResetter;
use Zenstruck\Foundry\Persistence\PersistenceManager;
use Zenstruck\Foundry\Persistence\ResetDatabase\ResetDatabaseManager;
use Zenstruck\Foundry\StoryRegistry;

require_once __DIR__ . '/Support/OrmConfig.php';
require_once __DIR__ . '/Support/Reset/Row.php';

final class Version20260101000000 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE notes (id INTEGER PRIMARY KEY)');
        $this->addSql('CREATE INDEX notes_id ON notes (id)');
    }
}

/** Never booted: Foundry only hands it to the resetters. */
final class ResetKernel extends Kernel
{
    public function registerBundles(): iterable
    {
        return [];
    }

    public function registerContainerConfiguration(LoaderInterface $loader): void
    {
    }
}

/** Rebuilds the schema as Foundry's schema mode does, without the console application it runs. */
final class SchemaResetter implements OrmResetter
{
    public function __construct(private readonly EntityManager $em)
    {
    }

    public function resetBeforeFirstTest(KernelInterface $kernel): void
    {
        $this->resetBeforeEachTest($kernel);
    }

    public function resetBeforeEachTest(KernelInterface $kernel): void
    {
        $tool = new SchemaTool($this->em);
        $classes = [$this->em->getClassMetadata(Row::class)];
        $tool->dropSchema($classes);
        $tool->createSchema($classes);
    }
}

/**
 * Doctrine and Foundry resets own their statements, as Laravel's do: their
 * DDL is database_reset, never manual schema work. The control changes the
 * schema by hand.
 */
final class DoctrineResetTest extends TestCase
{
    private EntityManager $em;

    protected function setUp(): void
    {
        $this->em = new EntityManager(
            DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]),
            OrmConfig::attributes(__DIR__ . '/Support/Reset'),
        );
    }

    public function testSchemaToolRebuild(): void
    {
        $tool = new SchemaTool($this->em);
        $classes = [$this->em->getClassMetadata(Row::class)];
        $tool->createSchema($classes);
        $tool->dropSchema($classes);
        $tool->updateSchema($classes);
        $this->em->persist(new Row());
        $this->em->flush();
        self::assertSame(1, $this->rows());
    }

    public function testPurgeBeforeFixtures(): void
    {
        (new SchemaTool($this->em))->createSchema([$this->em->getClassMetadata(Row::class)]);
        $this->em->persist(new Row());
        $this->em->flush();
        $purger = new ORMPurger($this->em);
        $purger->setPurgeMode(ORMPurger::PURGE_MODE_TRUNCATE);
        $purger->purge();
        self::assertSame(0, $this->rows());
    }

    public function testMigrations(): void
    {
        $configuration = new MigrationsConfiguration();
        $configuration->addMigrationClass(Version20260101000000::class);
        $configuration->setMetadataStorageConfiguration(new TableMetadataStorageConfiguration());
        $dependencies = DependencyFactory::fromConnection(new ExistingConfiguration($configuration),
            new ExistingConnection($this->em->getConnection()));
        $dependencies->getMetadataStorage()->ensureInitialized();
        $plan = $dependencies->getMigrationPlanCalculator()
            ->getPlanUntilVersion($dependencies->getVersionAliasResolver()->resolveVersionAlias('latest'));
        $dependencies->getMigrator()->migrate($plan, new MigratorConfiguration());
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM notes'));
    }

    public function testFoundryResetBeforeEachTest(): void
    {
        // Foundry's own ORM resetter, as it decorates the others when DAMA is installed; with DAMA off it hands the reset on.
        $resetter = new DamaDatabaseResetter(new SchemaResetter($this->em), sys_get_temp_dir());
        $resets = new ResetDatabaseManager([], [$resetter]);
        Configuration::boot(new Configuration(new FactoryRegistry([]), new FakerAdapter(\Faker\Factory::create()),
            Instantiator::withConstructor(), new StoryRegistry([]), new PersistenceManager([], $resets)));
        try {
            ResetDatabaseManager::resetBeforeEachTest(new ResetKernel('test', false));
        } finally {
            Configuration::shutdown();
        }
        self::assertSame(0, $this->rows());
    }

    public function testManualDdl(): void
    {
        $db = $this->em->getConnection();
        $db->executeStatement('CREATE TABLE reset_row (id INTEGER PRIMARY KEY)');
        self::assertSame(0, $this->rows());
    }

    private function rows(): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM reset_row');
    }
}

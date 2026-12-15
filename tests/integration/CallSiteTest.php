<?php

declare(strict_types=1);

namespace Dawdle\Tests\CallSite;

use Dawdle\Tests\Support\OrmConfig;
use Dawdle\Tests\Support\CountingMiddleware;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping as ORM;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/OrmConfig.php';
require_once __DIR__ . '/Support/CountingMiddleware.php';

#[ORM\Entity, ORM\Table(name: 'folders')]
class Folder
{
    #[ORM\Id, ORM\Column(type: 'integer')]
    public int $id;

    #[ORM\OneToMany(mappedBy: 'folder', targetEntity: Note::class)]
    public Collection $notes;
}

#[ORM\Entity, ORM\Table(name: 'notes')]
class Note
{
    #[ORM\Id, ORM\Column(type: 'integer')]
    public int $id;

    #[ORM\ManyToOne(inversedBy: 'notes')]
    public Folder $folder;
}

/** Application code with an N+1: one query per id. */
final class Catalog
{
    public function __construct(private Connection $db)
    {
    }

    /** @return list<mixed> */
    public function names(int $count): array
    {
        $names = [];
        for ($id = 1; $id <= $count; ++$id) {
            $names[] = $this->db->fetchOne('SELECT ? AS name', [$id]); // site: reads
        }
        return $names;
    }
}

/** A case names the line that took its time: not its first call, nor the DBAL middleware that carried it. */
final class CallSiteTest extends TestCase
{
    public function testSleepAtTheCostliestLine(): void
    {
        // The first and longest single call, but not the line with most of the time.
        usleep(20_000);
        for ($i = 0; $i < 30; ++$i) {
            usleep(5_000); // site: sleep
        }
        self::assertSame(30, $i);
    }

    public function testBoundaryAtItsSlowestCall(): void
    {
        // The first calls are fast; the site is the slow one after them.
        $fast = hash_pbkdf2('sha256', 'secret', 'salt', 1);
        $slow = hash_pbkdf2('sha256', 'secret', 'salt', 200_000); // site: kdf
        // As slow again: similar calls keep the site that came first.
        $again = hash_pbkdf2('sha256', 'secret', 'salt', 200_000);
        exec('true');
        exec('sleep 0.2'); // site: process
        self::assertSame($slow, $again);
        self::assertNotSame($fast, $slow);
    }

    public function testLazyLoadAtTheCostliestLine(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $db->executeStatement('CREATE TABLE folders (id INTEGER PRIMARY KEY)');
        $db->executeStatement('CREATE TABLE notes (id INTEGER PRIMARY KEY, folder_id INTEGER)');
        for ($i = 1; $i <= 200; ++$i) {
            $db->insert('folders', ['id' => $i]);
            $db->insert('notes', ['id' => $i, 'folder_id' => $i]);
        }
        $em = new EntityManager($db, OrmConfig::attributes(__DIR__));
        $folders = $em->getRepository(Folder::class)->findAll();

        self::assertCount(1, $folders[0]->notes);
        $notes = 0;
        foreach ($folders as $folder) {
            $notes += $folder->notes->count(); // site: lazy
        }
        self::assertSame(200, $notes);
    }

    public function testReadsThroughAnApplicationMiddleware(): void
    {
        $config = new Configuration();
        $config->setMiddlewares([new CountingMiddleware()]);
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config);
        CountingMiddleware::$statements = 0;

        self::assertCount(12, (new Catalog($db))->names(12));
        self::assertSame(12, CountingMiddleware::$statements);
    }
}

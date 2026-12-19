<?php

declare(strict_types=1);

namespace Dawdle\Tests;

use Dawdle\Tests\Support\OrmConfig;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping as ORM;
use PHPUnit\Framework\TestCase;
use Symfony\Component\PropertyAccess\PropertyAccess;

require_once __DIR__ . '/Support/OrmConfig.php';

#[ORM\Entity, ORM\Table(name: 'shelves')]
class Shelf
{
    #[ORM\Id, ORM\Column(type: 'integer')]
    public int $id;

    #[ORM\Column]
    public string $name;

    public function getName(): string
    {
        return $this->name;
    }

    #[ORM\OneToMany(mappedBy: 'shelf', targetEntity: Book::class)]
    public Collection $books;
}

#[ORM\Entity, ORM\Table(name: 'books')]
class Book
{
    #[ORM\Id, ORM\Column(type: 'integer')]
    public int $id;

    #[ORM\ManyToOne(inversedBy: 'books')]
    public Shelf $shelf;
}

final class DoctrineReadsTest extends TestCase
{
    private EntityManager $em;

    protected function setUp(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->em = new EntityManager($db, OrmConfig::attributes(__DIR__));
        $db->executeStatement('CREATE TABLE shelves (id INTEGER PRIMARY KEY, name TEXT)');
        $db->executeStatement('CREATE TABLE books (id INTEGER PRIMARY KEY, shelf_id INTEGER)');
        for ($i = 1; $i <= 6; ++$i) {
            $db->insert('shelves', ['id' => $i, 'name' => 'private_parameter_canary']);
            $db->insert('books', ['id' => $i, 'shelf_id' => $i]);
        }
    }

    public function testCollections(): void
    {
        $this->checkShelves('SELECT s FROM ' . Shelf::class . ' s');
    }

    public function testJoinFetchCollections(): void
    {
        $this->checkShelves('SELECT s, b FROM ' . Shelf::class . ' s JOIN s.books b');
    }

    private function checkShelves(string $dql): void
    {
        $shelves = $this->em->createQuery($dql)->getResult();
        self::assertCount(6, $shelves);
        foreach ($shelves as $shelf) {
            // Reading again must not register another load.
            self::assertSame(1, $shelf->books->count());
            self::assertSame(1, $shelf->books->count());
        }
    }

    public function testProxies(): void
    {
        $this->checkBooks('SELECT b FROM ' . Book::class . ' b');
    }

    public function testProxyGetter(): void
    {
        // ORM 3 always uses ghosts (native on PHP 8.4+); ORM 2 uses traditional proxies here.
        $books = $this->em->createQuery('SELECT b FROM ' . Book::class . ' b')->getResult();
        foreach ($books as $book) {
            self::assertSame('private_parameter_canary', $book->shelf->getName()); // site: getter
        }
    }

    public function testGetterThroughPropertyAccess(): void
    {
        $reader = PropertyAccess::createPropertyAccessor();
        $books = $this->em->createQuery('SELECT b FROM ' . Book::class . ' b')->getResult();
        foreach ($books as $book) {
            self::assertSame('private_parameter_canary', $reader->getValue($book->shelf, 'name')); // site: accessor
        }
    }

    public function testJoinFetchProxies(): void
    {
        $this->checkBooks('SELECT b, s FROM ' . Book::class . ' b JOIN b.shelf s');
    }

    public function testOrdinaryFindIsNotProxyInitialization(): void
    {
        self::assertSame(1, $this->em->find(Shelf::class, 1)->id);
    }

    private function checkBooks(string $dql): void
    {
        $books = $this->em->createQuery($dql)->getResult();
        self::assertCount(6, $books);
        foreach ($books as $book) {
            self::assertSame('private_parameter_canary', $book->shelf->name); // site: direct
        }
    }
}

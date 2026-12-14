<?php

declare(strict_types=1);

namespace Dawdle\Tests;

use Cake\Database\Connection;
use Cake\Database\Driver\Sqlite;
use Cake\Datasource\ConnectionManager;
use Cake\Datasource\Exception\RecordNotFoundException;
use Cake\ORM\Table;
use Cake\TestSuite\Fixture\TestFixture;
use Cake\TestSuite\Fixture\TransactionStrategy;
use PHPUnit\Framework\TestCase;

final class NotesTable extends Table
{
    public function initialize(array $config): void
    {
        $this->setTable('notes');
        $this->setPrimaryKey('id');
    }
}

final class NotesFixture extends TestFixture
{
    public string $table = 'notes';
    public array $records = [['title' => 'fixture']];
}

/** CakePHP ORM 5 against a real in-memory SQLite database. */
final class CakeOrmTest extends TestCase
{
    private Connection $connection;
    private NotesTable $notes;

    protected function setUp(): void
    {
        $this->connection = new Connection(['driver' => Sqlite::class, 'database' => ':memory:']);
        $this->connection->execute('CREATE TABLE notes (id INTEGER PRIMARY KEY AUTOINCREMENT, title VARCHAR(255) NOT NULL)');
        $this->notes = new NotesTable(['connection' => $this->connection]);
    }

    public function testInsertThenRead(): void
    {
        $saved = $this->notes->save($this->notes->newEntity(['title' => 'first']));
        self::assertNotFalse($saved);
        self::assertSame(1, $saved->id);

        $this->notes->save($this->notes->newEntity(['title' => 'second']));

        $titles = $this->notes->find()->orderBy(['id' => 'ASC'])->all()->extract('title')->toList();
        self::assertSame(['first', 'second'], $titles);
        self::assertSame('second', $this->notes->get(2)->title);
        self::assertSame(2, $this->notes->find()->count());
    }

    public function testMissingRowIsNotFound(): void
    {
        $this->notes->save($this->notes->newEntity(['title' => 'only']));

        $this->expectException(RecordNotFoundException::class);
        $this->notes->get(999);
    }

    /** What Cake's own TestCase does around each case with $fixtures. */
    public function testFixtureStrategyLoadsRecords(): void
    {
        ConnectionManager::setConfig('test', $this->connection);
        $strategy = new TransactionStrategy();
        $strategy->setupTest([NotesFixture::class]);
        try {
            self::assertSame(['fixture'], $this->notes->find()->all()->extract('title')->toList());
        } finally {
            $strategy->teardownTest();
            ConnectionManager::drop('test');
        }
        self::assertSame(0, $this->notes->find()->count());
    }
}

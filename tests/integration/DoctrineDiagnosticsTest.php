<?php

declare(strict_types=1);

namespace Dawdle\Tests;

use Dawdle\Tests\Support\SqliteLock;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\Logging\Middleware;
use Doctrine\DBAL\ParameterType;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Bridge\Doctrine\Middleware\Debug\Middleware as DebugMiddleware;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Profiler\FileProfilerStorage;
use Symfony\Component\HttpKernel\Profiler\Profile;
use Symfony\Component\HttpKernel\Profiler\Profiler;

require_once __DIR__ . '/Support/SqliteLock.php';

final class DoctrineDiagnosticsTest extends TestCase
{
    private string $profiles;

    protected function setUp(): void
    {
        $this->profiles = sys_get_temp_dir() . '/dawdle-profiles-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        if (is_dir($this->profiles)) {
            rmdir($this->profiles);
        }
    }

    public function testProfilerEnabledCollects(): void
    {
        self::assertInstanceOf(Profile::class, $this->profiler(true)->collect(new Request(), new Response()));
    }

    public function testProfilerDisabledSkipsCollection(): void
    {
        self::assertNull($this->profiler(false)->collect(new Request(), new Response()));
    }

    public function testLoggingMiddlewareWrapsConnection(): void
    {
        $config = (new Configuration())->setMiddlewares([new Middleware(new NullLogger())]);
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config);
        self::assertSame(1, $db->fetchOne('SELECT 1'));
        self::assertSame(2, $db->fetchOne('SELECT ?', [2], [ParameterType::INTEGER]));
    }

    public function testDebugMiddlewareCollectsQueries(): void
    {
        $holder = new DebugDataHolder();
        $config = (new Configuration())->setMiddlewares([new DebugMiddleware($holder, null)]);
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config);
        $db->fetchOne('SELECT 1');
        $db->fetchOne('SELECT ?', ['private_parameter_canary']);
        self::assertCount(2, $holder->getData()['default']);
    }

    public function testPlainConnectionIsNotWrapped(): void
    {
        self::assertSame(1, $this->memory()->fetchOne('SELECT 1'));
    }

    public function testManualDdl(): void
    {
        $db = $this->memory();
        $db->executeStatement(" \t\nCrEaTe TABLE notes (id INTEGER PRIMARY KEY, body TEXT) /* sql_canary */");
        $db->executeStatement('ALTER TABLE notes ADD COLUMN extra TEXT');
        $db->prepare('CREATE INDEX notes_body ON notes (body)')->executeStatement();
        $db->prepare('DROP INDEX notes_body')->executeStatement();
        $db->executeStatement('DROP TABLE notes');
        self::assertSame([], $db->createSchemaManager()->listTableNames());
    }

    public function testPreparedDdlWithoutExecuteIsNotRun(): void
    {
        $db = $this->memory();
        $db->prepare('CREATE TABLE never_run (id INTEGER)');
        self::assertSame([], $db->createSchemaManager()->listTableNames());
    }

    public function testManualTruncateAttempt(): void
    {
        // SQLite rejects TRUNCATE; the observer measures attempts, including errors.
        $db = new \PDO('sqlite::memory:');
        $this->expectException(\PDOException::class);
        $db->exec("\tTrUnCaTe TABLE notes /* sql_canary */");
    }

    public function testIndentedStatements(): void
    {
        $db = new \PDO('sqlite::memory:');
        $indent = str_repeat(' ', 128);
        $db->exec($indent . 'SAVEPOINT sample');
        for ($i = 0; $i < 5; ++$i) {
            self::assertSame(1, $db->query($indent . 'SELECT 1')->fetchColumn());
        }
        $db->exec($indent . 'RELEASE SAVEPOINT sample');
    }

    public function testControlWithoutDdl(): void
    {
        $db = $this->memory();
        self::assertSame(1, $db->fetchOne('SELECT 1'));
        self::assertSame(1, $db->prepare('SELECT 1')->executeQuery()->fetchOne());
    }

    public function testManualDdlWithChild(): void
    {
        $this->memory()->executeStatement('CREATE TABLE notes (id INTEGER)');
        $process = proc_open([PHP_BINARY, '-n', '-r', 'exit(0);'], [], $pipes);
        self::assertIsResource($process);
        self::assertSame(0, proc_close($process));
    }

    public function testBlockedWriteTimesOut(): void
    {
        $lock = new SqliteLock();
        $db = $this->file($lock);
        $this->expectException(LockWaitTimeoutException::class);
        $db->executeStatement('BEGIN IMMEDIATE');
    }

    public function testRepeatedReadsBesideBlockedDdl(): void
    {
        $lock = new SqliteLock();
        $db = $this->file($lock);
        for ($i = 0; $i < 5; ++$i) {
            self::assertSame(1, $db->fetchOne('SELECT 1'));
        }
        // Schema work waits like any write, but it is a schema change, not a stalled query.
        $this->expectException(LockWaitTimeoutException::class);
        $db->executeStatement('CREATE TABLE blocked (id INTEGER)');
    }

    public function testWriteWithoutContention(): void
    {
        $lock = new SqliteLock();
        $db = $this->file($lock);
        $lock->release();
        self::assertSame(0, $db->executeStatement('BEGIN IMMEDIATE'));
    }

    private function profiler(bool $enabled): Profiler
    {
        return new Profiler(new FileProfilerStorage('file:' . $this->profiles), null, $enabled);
    }

    private function memory(): Connection
    {
        return DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    }

    private function file(SqliteLock $lock): Connection
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $lock->path]);
        $db->executeStatement(SqliteLock::BUSY_TIMEOUT);

        return $db;
    }
}

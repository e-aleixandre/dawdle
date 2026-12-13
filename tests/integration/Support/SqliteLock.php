<?php

declare(strict_types=1);

namespace Dawdle\Tests\Support;

use PDO;

/**
 * A SQLite file whose write lock is held by a second connection, so that any
 * other writer fails once its busy timeout expires.
 */
final class SqliteLock
{
    public const BUSY_TIMEOUT = 'PRAGMA busy_timeout = 300';

    public readonly string $path;
    private ?PDO $holder;

    public function __construct(bool $exclusive = false)
    {
        $this->path = tempnam(sys_get_temp_dir(), 'dawdle-lock-');
        $this->holder = new PDO('sqlite:' . $this->path);
        $this->holder->exec($exclusive ? 'BEGIN EXCLUSIVE' : 'BEGIN IMMEDIATE');
    }

    public function release(): void
    {
        $this->holder?->exec('ROLLBACK');
        $this->holder = null;
    }

    public function __destruct()
    {
        $this->release();
        if (is_file($this->path)) {
            unlink($this->path);
        }
    }
}

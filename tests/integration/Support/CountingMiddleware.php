<?php

declare(strict_types=1);

namespace Dawdle\Tests\Support;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;

/** A test-suite DBAL middleware that counts the statements it carries, as projects add for query budgets. */
final class CountingMiddleware implements Middleware
{
    public static int $statements = 0;

    public function wrap(Driver $driver): Driver
    {
        return new class ($driver) extends AbstractDriverMiddleware {
            public function connect(array $params): Connection
            {
                return new CountingConnection(parent::connect($params));
            }
        };
    }
}

final class CountingConnection extends AbstractConnectionMiddleware
{
    public function prepare(string $sql): Statement
    {
        ++CountingMiddleware::$statements;
        return parent::prepare($sql);
    }

    public function query(string $sql): Result
    {
        ++CountingMiddleware::$statements;
        return parent::query($sql);
    }
}

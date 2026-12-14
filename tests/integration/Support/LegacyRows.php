<?php

declare(strict_types=1);

namespace Dawdle\Tests\Support\DataFixtures;

use Doctrine\DBAL\Connection;

/** A project fixture known only by its namespace: no fixture library interface. */
final class LegacyRows
{
    public function load(Connection $db): void
    {
        $db->insert('sample', ['id' => 1]);
    }
}

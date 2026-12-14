<?php

declare(strict_types=1);

namespace Dawdle\Tests;

use Dawdle\Tests\Support\OrmConfig;
use Dawdle\Tests\Support\Sample;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/OrmConfig.php';
require_once __DIR__ . '/Support/Sample.php';

/**
 * Doctrine ORM 2.20 + SQLite + PHPUnit 9.
 *
 * One dataset keeps every persisted entity managed (growing identity map),
 * the other clears the manager after each flush (flat control).
 */
final class ObservationTest extends TestCase
{
    /** PHPUnit 9 reads the annotation; 10 and later read the attribute.
     * @dataProvider modes
     */
    #[DataProvider('modes')]
    public function testVisits(bool $release): void
    {
        $config = OrmConfig::attributes(__DIR__ . '/Support');
        $em = new EntityManager(
            DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]),
            $config,
        );
        $db = $em->getConnection();
        $db->executeStatement('CREATE TABLE sample (id INTEGER PRIMARY KEY AUTOINCREMENT, value VARCHAR(255) NOT NULL)');

        for ($i = 0; $i < 40; $i++) {
            $em->persist(new Sample());
            $em->flush();
            if ($release) {
                $em->clear();
            }
        }

        self::assertSame(40, (int) $db->fetchOne('SELECT COUNT(*) FROM sample /* private_sql_canary */'));
        usleep(12000);
        gc_collect_cycles();
    }

    public static function modes(): array
    {
        return ['private_dataset_canary' => [false], 'flat' => [true]];
    }
}

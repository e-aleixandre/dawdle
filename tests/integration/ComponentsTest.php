<?php

declare(strict_types=1);

namespace Dawdle\Tests;

use Dawdle\Tests\Support\DataFixtures\LegacyRows;
use Dawdle\Tests\Support\OrmConfig;
use Dawdle\Tests\Support\Sample;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Normalizer\PropertyNormalizer;
use Symfony\Component\Serializer\Serializer;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Validation;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

require_once __DIR__ . '/Support/OrmConfig.php';
require_once __DIR__ . '/Support/Sample.php';
require_once __DIR__ . '/Support/LegacyRows.php';

final class Ping
{
    public function __construct(public string $text = 'ping')
    {
    }
}

/** Listeners that change an entity during flush must recompute its change set. */
final class StampOnFlush
{
    public function onFlush(OnFlushEventArgs $args): void
    {
        $em = $args->getObjectManager();
        $uow = $em->getUnitOfWork();
        foreach ($uow->getScheduledEntityInsertions() as $entity) {
            if ($entity instanceof Sample) {
                $entity->value .= ' (stamped)';
                $uow->recomputeSingleEntityChangeSet($em->getClassMetadata(Sample::class), $entity);
            }
        }
    }
}

/** One real call through each Symfony component, Twig and Doctrine hook not exercised elsewhere. */
final class ComponentsTest extends TestCase
{
    public function testTwigRenders(): void
    {
        $twig = new Environment(new ArrayLoader(['hello' => 'Hello {{ name }}']));

        self::assertSame('Hello Dawdle', $twig->render('hello', ['name' => 'Dawdle']));
    }

    public function testValidatorValidates(): void
    {
        self::assertCount(1, Validation::createValidator()->validate('', new NotBlank()));
    }

    public function testSerializerRoundTrips(): void
    {
        $serializer = new Serializer([new PropertyNormalizer()], [new JsonEncoder()]);
        $json = $serializer->serialize(new Ping(), 'json');

        self::assertSame('{"text":"ping"}', $json);
        self::assertEquals(new Ping(), $serializer->deserialize($json, Ping::class, 'json'));
    }

    public function testMessengerDispatches(): void
    {
        $handled = [];
        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([
            Ping::class => [static function (Ping $ping) use (&$handled): void { $handled[] = $ping->text; }],
        ]))]);
        $bus->dispatch(new Ping());

        self::assertSame(['ping'], $handled);
    }

    public function testListenerRecomputesChangeSet(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $em = new EntityManager($db, OrmConfig::attributes(__DIR__ . '/Support'));
        $db->executeStatement('CREATE TABLE sample (id INTEGER PRIMARY KEY, value TEXT NOT NULL)');
        $em->getEventManager()->addEventListener([Events::onFlush], new StampOnFlush());

        $em->persist(new Sample());
        $em->flush();

        self::assertSame('sample (stamped)', $db->fetchOne('SELECT value FROM sample'));
    }

    public function testProjectFixtureByConvention(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $db->executeStatement('CREATE TABLE sample (id INTEGER PRIMARY KEY)');

        (new LegacyRows())->load($db);

        self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM sample'));
    }
}

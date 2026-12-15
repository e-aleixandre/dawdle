<?php

declare(strict_types=1);

namespace Dawdle\Tests;

use Dawdle\Tests\Support\Fixtures\SuspendingLoader;
use Fiber;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/Fixtures/SuspendingLoader.php';

final class Helper
{
    public function setUp(): void
    {
        usleep(1000);
    }

    public function tearDown(): void
    {
        usleep(1000);
    }
}

final class RecoveryTest extends TestCase
{
    /** Declared here: PHPUnit 10 and later skip the empty hooks of TestCase itself. */
    protected function setUp(): void
    {
    }

    protected function tearDown(): void
    {
    }

    public function testBefore(): void
    {
        $helper = new Helper();
        $helper->setUp();
        $helper->tearDown();
        self::assertTrue(true);
    }

    /** More fibers suspended inside observed calls than Dawdle tracks at once. */
    public function testTooManyFibers(): void
    {
        $fibers = [];
        for ($i = 0; $i < 17; $i++) {
            $fibers[$i] = new Fiber(static fn() => (new SuspendingLoader())->load());
            $fibers[$i]->start();
        }
        foreach ($fibers as $fiber) {
            $fiber->resume();
        }
        self::assertCount(17, $fibers);
    }

    public function testAfter(): void
    {
        usleep(2000);
        self::assertTrue(true);
    }
}

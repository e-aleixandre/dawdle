<?php

declare(strict_types=1);

namespace Dawdle\Tests;

use Fiber;
use PHPUnit\Framework\TestCase;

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

    public function testFiber(): void
    {
        $fiber = new Fiber(static function (): void {
            usleep(1000);
            Fiber::suspend();
            usleep(1000);
        });
        $fiber->start();
        usleep(1000);
        $fiber->resume();
        self::assertTrue($fiber->isTerminated());
    }

    public function testAfter(): void
    {
        usleep(2000);
        self::assertTrue(true);
    }
}

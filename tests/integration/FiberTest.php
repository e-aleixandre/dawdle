<?php

declare(strict_types=1);

namespace Dawdle\Tests;

use Dawdle\Tests\Support\Fixtures\SuspendingLoader;
use Fiber;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once __DIR__ . '/Support/Fixtures/SuspendingLoader.php';

/** Fibers that switch during setUp, the body and tearDown, nest, throw and outlive their test. */
final class FiberTest extends TestCase
{
    private static ?Fiber $survivor = null;
    private Fiber $pending;

    protected function setUp(): void
    {
        $this->pending = new Fiber(static function (): void {
            usleep(1000);
            Fiber::suspend();
            usleep(1000);
        });
        $this->pending->start();
    }

    protected function tearDown(): void
    {
        $this->pending->resume();
    }

    public function testSequentialFibers(): void
    {
        foreach ([1, 2] as $round) {
            $fiber = new Fiber(static function (): void {
                usleep(1000);
                Fiber::suspend();
                usleep(1000);
            });
            $fiber->start();
            usleep(1000);
            $fiber->resume();
            self::assertTrue($fiber->isTerminated(), "round $round");
        }
    }

    // While the loader waits suspended, the 200 ms sleep belongs to this body, not to the loader.
    public function testSuspendInsideObservedCall(): void
    {
        $fiber = new Fiber(static fn() => (new SuspendingLoader())->load(2000, 1000));
        $fiber->start();
        usleep(200000);
        $fiber->resume();
        self::assertTrue($fiber->isTerminated());
    }

    public function testNestedFibers(): void
    {
        $inner = new Fiber(static function (): void {
            (new SuspendingLoader())->load(1000, 1000);
        });
        $outer = new Fiber(static function () use ($inner): void {
            $inner->start();
            usleep(1000);
            Fiber::suspend();
            usleep(1000);
        });
        $outer->start();
        // The inner fiber was started by the outer one, and now resumes from the body.
        $inner->resume();
        $outer->resume();
        self::assertTrue($inner->isTerminated() && $outer->isTerminated());
    }

    public function testFiberThrows(): void
    {
        $fiber = new Fiber(static function (): void {
            (new SuspendingLoader())->load(1000);
            throw new RuntimeException('expected');
        });
        $fiber->start();
        try {
            $fiber->resume();
            self::fail('The fiber should throw');
        } catch (RuntimeException $e) {
            self::assertSame('expected', $e->getMessage());
        }
    }

    // Destroying a suspended fiber unwinds it: the loader call ends inside this case.
    public function testAbandonedFiber(): void
    {
        $fiber = new Fiber(static fn() => (new SuspendingLoader())->load(1000, 1000));
        $fiber->start();
        unset($fiber);
        self::assertTrue(true);
    }

    public function testFiberOutlivesTest(): void
    {
        self::$survivor = new Fiber(static fn() => (new SuspendingLoader())->load(1000, 1000));
        self::$survivor->start();
        self::assertTrue(self::$survivor->isSuspended());
    }

    // The loader call opened in the previous case ends here, without belonging to this one.
    public function testResumesSurvivor(): void
    {
        self::$survivor?->resume();
        usleep(1000);
        self::assertTrue(self::$survivor?->isTerminated());
    }
}

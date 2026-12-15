<?php

declare(strict_types=1);

namespace Dawdle\Tests\LazyFiber;

use Fiber;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Orchestra\Testbench\TestCase;

final class Owner extends Model
{
}

/** Resolving the relation runs the work the test assigns to this pet: Eloquent loads it lazily. */
final class Pet extends Model
{
    /** @var array<int, \Closure(): void> */
    public static array $loading = [];

    public function owner(): BelongsTo
    {
        (self::$loading[$this->id])();
        return $this->belongsTo(Owner::class);
    }
}

/** A lazy load in a fiber that suspends inside another lazy load and ends after it: their overlap is lazy time once. */
final class LazyFiberTest extends TestCase
{
    protected function getEnvironmentSetUp($app): void
    {
        $app['config']->set('database.default', 'sqlite');
        $app['config']->set('database.connections.sqlite', ['driver' => 'sqlite', 'database' => ':memory:']);
    }

    public function testOverlappingLazyLoads(): void
    {
        $outer = new Pet();
        $outer->id = 1;
        $inner = new Pet();
        $inner->id = 2;
        $fiber = new Fiber(static fn() => $inner->owner);
        Pet::$loading = [
            1 => static fn() => $fiber->start(),
            2 => static function (): void {
                usleep(40_000);
                Fiber::suspend();
                usleep(40_000);
            },
        ];
        self::assertNull($outer->owner);
        $fiber->resume();
        self::assertTrue($fiber->isTerminated());
        self::assertNull($fiber->getReturn());
    }
}

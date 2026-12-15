<?php

declare(strict_types=1);

namespace Dawdle\Tests\Support\Fixtures;

use Fiber;

/** An observed call (a fixture loader by namespace convention) that suspends its fiber halfway. */
final class SuspendingLoader
{
    public function load(int $before = 0, int $after = 0): void
    {
        usleep($before);
        Fiber::suspend();
        usleep($after);
    }
}

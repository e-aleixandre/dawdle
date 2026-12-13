<?php

declare(strict_types=1);

namespace Dawdle\Tests;

use PHPUnit\Framework\TestCase;

final class DepthTest extends TestCase
{
    private int $remaining = 0;

    protected function setUp(): void
    {
        // Recurse in an observed method without depending on a framework adapter.
        if ($this->remaining > 0) {
            --$this->remaining;
            $this->setUp();
        }
    }

    public function testExceedsObserverLimit(): void
    {
        $this->remaining = 2050;
        $this->setUp();
        self::assertSame(0, $this->remaining);
    }

    public function testRecovered(): void
    {
        usleep(1000);
        self::assertTrue(true);
    }
}

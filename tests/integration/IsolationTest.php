<?php

declare(strict_types=1);

namespace Dawdle\Tests;

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class IsolationTest extends TestCase
{
    #[RunInSeparateProcess]
    public function testIsolated(): void
    {
        self::assertTrue(true);
    }

    public function testInProcess(): void
    {
        self::assertTrue(true);
    }
}

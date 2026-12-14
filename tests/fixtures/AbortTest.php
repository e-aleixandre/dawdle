<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class AbortTest extends TestCase
{
    public function testCompletes(): void
    {
        self::assertTrue(true);
    }

    public function testExits(): void
    {
        exit(0);
    }
}

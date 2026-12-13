<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class BetaTest extends TestCase
{
    public function testBetaPasses(): void
    {
        usleep(200000);
        self::assertTrue(true);
    }

    public function testBetaFails(): void
    {
        self::fail('Intentional negative control');
    }
}

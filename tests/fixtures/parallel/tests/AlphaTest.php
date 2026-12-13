<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class AlphaTest extends TestCase
{
    public function testAlphaPasses(): void
    {
        usleep(200000);
        self::assertTrue(true);
    }

    public function testAlphaFails(): void
    {
        self::fail('Intentional negative control');
    }
}

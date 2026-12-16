<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class SuiteTest extends TestCase
{
    public function testFirst(): void
    {
        usleep(2000);
        self::assertTrue(true);
    }

    public function testSecond(): void
    {
        self::assertTrue(true);
    }
}

<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class ConcurrentTest extends TestCase
{
    public function testRendezvous(): void
    {
        // Bypass PHPUnit's output buffer. Wait for every worker inside a real case.
        fwrite(STDOUT, "ready\n");
        self::assertSame("go\n", fgets(STDIN));
    }

    public function testSleep(): void
    {
        usleep(1000);
        self::assertTrue(true);
    }
}

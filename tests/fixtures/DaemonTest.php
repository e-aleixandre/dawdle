<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class DaemonTest extends TestCase
{
    public function testForksADaemon(): void
    {
        $pid = pcntl_fork();
        if ($pid === 0) {
            // The child shares the trace descriptor and outlives the runner.
            sleep(5);
            posix_kill(getmypid(), 9);
        }
        self::assertGreaterThan(0, $pid);
    }
}

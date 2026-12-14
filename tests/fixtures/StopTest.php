<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** The runner dies in the third case, the way a CI timeout or the OOM killer stops it. */
final class StopTest extends TestCase
{
    public function testFirst(): void
    {
        self::assertTrue(true);
    }

    public function testSecond(): void
    {
        usleep(1000);
        self::assertTrue(true);
    }

    public function testStops(): void
    {
        $signal = (int) getenv('STOP_SIGNAL');
        if ($signal) {
            posix_kill(getmypid(), $signal);
        }
        $ready = getenv('STOP_READY');
        if ($ready) {
            // Hand our PID to the test, then wait for its signal.
            file_put_contents("$ready.tmp", (string) getmypid());
            rename("$ready.tmp", $ready);
            sleep(30);
        }
        self::fail('Expected the runner to stop');
    }
}

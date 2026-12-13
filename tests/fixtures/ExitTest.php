<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class ExitTest extends TestCase
{
    public function testExitStatus(): void
    {
        self::assertNotSame('1', getenv('DAWDLE_NEGATIVE'), 'Intentional negative control');
    }
}

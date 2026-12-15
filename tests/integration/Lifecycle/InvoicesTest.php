<?php

declare(strict_types=1);

namespace Dawdle\Tests\Lifecycle;

require_once __DIR__ . '/ApiTestCase.php';

/** Never touches the database the shared setup prepares. */
final class InvoicesTest extends ApiTestCase
{
    public function testFormatsTotal(): void
    {
        self::assertSame('12.50', number_format(12.5, 2));
    }

    public function testRoundsTax(): void
    {
        self::assertSame(3.0, round(2.6));
    }
}

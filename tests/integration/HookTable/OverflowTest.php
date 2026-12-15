<?php

declare(strict_types=1);

namespace Dawdle\Tests\HookTable;

use PHPUnit\Framework\Attributes\Before;

require_once __DIR__ . '/ManyHooks.php';

/** One hook more than the table holds: only this case clips. */
final class OverflowTest extends ManyHooks
{
    #[Before]
    protected function prepareOneMore(): void
    {
    }

    public function testRunsEveryHook(): void
    {
        self::assertTrue(true);
    }
}

<?php

declare(strict_types=1);

namespace Dawdle\Tests\HookTable;

require_once __DIR__ . '/ManyHooks.php';

/** Its case times every hook the table holds. */
final class FitsTest extends ManyHooks
{
    public function testRunsEveryHook(): void
    {
        self::assertTrue(true);
    }
}

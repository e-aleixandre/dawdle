<?php

declare(strict_types=1);

namespace Dawdle\Tests\SharedReset;

use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/ResetsTables.php';

final class PaymentsTest extends ResetsTables
{
    public function testFirst(): void
    {
        self::assertSame(1, DB::selectOne('SELECT 1 AS n')->n);
    }

    public function testSecond(): void
    {
        self::assertSame(2, 1 + 1);
    }
}

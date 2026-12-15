<?php

declare(strict_types=1);

namespace Dawdle\Tests\Lifecycle;

use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/ApiTestCase.php';

/** Reads what the shared setup seeds. Its own setUp is this file's, not shared. */
final class OrdersTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        usleep(1000);
    }

    public function testListsCatalog(): void
    {
        self::assertSame(50, DB::table('catalog')->count());
    }

    public function testFindsItem(): void
    {
        self::assertSame('item 0', DB::table('catalog')->where('id', 1)->value('name'));
    }
}

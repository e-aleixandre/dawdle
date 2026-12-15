<?php

declare(strict_types=1);

namespace Dawdle\Tests\Lifecycle;

use Illuminate\Support\Facades\DB;

/** Testbench calls setUp{Trait} and, through beforeApplicationDestroyed, tearDown{Trait} for every test that uses it. */
trait SeedsCatalog
{
    public function setUpSeedsCatalog(): void // site: seed
    {
        DB::statement('CREATE TABLE catalog (id INTEGER PRIMARY KEY, name TEXT)');
        for ($i = 0; $i < 50; $i++) {
            DB::table('catalog')->insert(['name' => "item $i"]);
        }
    }

    public function tearDownSeedsCatalog(): void // site: unseed
    {
        DB::table('catalog')->delete();
        usleep(3000);
    }
}

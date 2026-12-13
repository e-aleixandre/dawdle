<?php

declare(strict_types=1);

namespace Dawdle\Tests\Reads;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use Orchestra\Testbench\TestCase;

final class Ref extends Model
{
}

final class Thing extends Model
{
    public function ref(): BelongsTo
    {
        return $this->belongsTo(Ref::class);
    }
}

final class LaravelReadsTest extends TestCase
{
    private int $queries = 0;

    protected function getEnvironmentSetUp($app): void
    {
        $app['config']->set('database.default', 'sqlite');
        $app['config']->set('database.connections.sqlite', ['driver' => 'sqlite', 'database' => ':memory:']);
    }

    protected function setUp(): void
    {
        parent::setUp();
        DB::statement('CREATE TABLE refs (id INTEGER PRIMARY KEY)');
        DB::statement('CREATE TABLE things (id INTEGER PRIMARY KEY, ref_id INTEGER)');
        for ($i = 1; $i <= 6; $i++) {
            DB::table('refs')->insert(['id' => $i]);
            DB::table('things')->insert(['id' => $i, 'ref_id' => $i]);
            Ref::findOrFail($i); // Same template in setup must not contribute.
        }
        DB::listen(function (): void {
            ++$this->queries;
        });
        $router = $this->app['router'];
        $router->get('/lazy', fn () => Thing::all()->map(fn ($t) => $t->ref->id)->all());
        $router->get('/eager', fn () => Thing::with('ref')->get()->map(fn ($t) => $t->ref->id)->all());
        $router->get('/one/{id}', fn ($id) => Ref::findOrFail($id)->id);
        $router->get('/three', fn () => array_map(fn ($id) => Ref::findOrFail($id)->id, [1, 2, 3]));
    }

    public function testLazyRequest(): void
    {
        $this->get('/lazy')->assertOk()->assertExactJson([1, 2, 3, 4, 5, 6]);
        self::assertSame(7, $this->queries);
    }

    public function testEagerRequest(): void
    {
        $this->get('/eager')->assertOk()->assertExactJson([1, 2, 3, 4, 5, 6]);
        self::assertSame(2, $this->queries);
    }

    public function testBodyAndRequestDoNotPool(): void
    {
        foreach ([4, 5, 6] as $id) {
            Ref::findOrFail($id);
        }
        $this->get('/three')->assertOk();
        self::assertSame(6, $this->queries);
    }

    public function testSeparateRequestsDoNotPool(): void
    {
        for ($i = 1; $i <= 6; $i++) {
            $this->get("/one/$i")->assertOk();
        }
        self::assertSame(6, $this->queries);
    }
}

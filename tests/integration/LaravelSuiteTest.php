<?php

declare(strict_types=1);

namespace Dawdle\Tests\Suite;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase;

final class Widget extends Model
{
    use HasFactory;

    protected $guarded = [];
    public $timestamps = false;

    protected static function newFactory(): Factory
    {
        return new class extends Factory {
            protected $model = Widget::class;

            public function definition(): array
            {
                return ['name' => 'widget'];
            }
        };
    }
}

/**
 * Suite semantics on a real Laravel app (Testbench boots it before every case):
 * - repeated_fixture_world: three cases build the same Eloquent factory rows in setUp.
 * - laravel_boot: testBootOnly has no SQL or request; testBootThenSql runs real SQL; testBootThenHttp a real request.
 */
final class LaravelSuiteTest extends TestCase
{
    protected function getEnvironmentSetUp($app): void
    {
        $app['config']->set('database.default', 'sqlite');
        $app['config']->set('database.connections.sqlite', ['driver' => 'sqlite', 'database' => ':memory:']);
    }

    protected function setUp(): void
    {
        parent::setUp();
        if (!str_starts_with($this->name(), 'testFixture')) {
            return;
        }
        Schema::create('widgets', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });
        // Large enough to stay most of each case next to Testbench's boot and teardown on a busy host.
        Widget::factory()->count(1000)->create();
    }

    public function testBootOnly(): void
    {
        self::assertTrue($this->app->isBooted());
    }

    public function testBootThenSql(): void
    {
        self::assertSame(1, DB::selectOne('SELECT 1 AS one')->one);
    }

    public function testBootThenHttp(): void
    {
        $this->app['router']->get('/ping', fn () => 'pong');
        $this->get('/ping')->assertOk();
    }

    public function testFixtureCount(): void
    {
        self::assertSame(1000, Widget::max('id'));
    }

    public function testFixtureFirstCase(): void
    {
        self::assertSame(1000, Widget::count());
    }

    public function testFixtureSecondCase(): void
    {
        self::assertNotNull(Widget::find(1));
    }

    public function testFixtureThirdCase(): void
    {
        self::assertSame('widget', Widget::find(2)->name);
    }
}

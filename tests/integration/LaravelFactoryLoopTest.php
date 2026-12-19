<?php

declare(strict_types=1);

namespace Dawdle\Tests\FactoryLoop;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Orchestra\Testbench\TestCase;

final class Tag extends Model
{
    public $timestamps = false;
    protected $table = 'tags';
}

final class Label extends Model
{
    public $timestamps = false;
    protected $table = 'labels';
}

final class TagFactory extends Factory
{
    protected $model = Tag::class;

    public function definition(): array
    {
        return ['name' => 't'];
    }
}

final class LabelFactory extends Factory
{
    protected $model = Label::class;

    public function definition(): array
    {
        return ['tag_id' => TagFactory::new()];
    }
}

/** Separate factory calls in a loop, against one batch, a short loop and a loop that cascades. */
final class LaravelFactoryLoopTest extends TestCase
{
    protected function getEnvironmentSetUp($app): void
    {
        $app['config']->set('database.default', 'sqlite');
        $app['config']->set('database.connections.sqlite', ['driver' => 'sqlite', 'database' => ':memory:']);
    }

    protected function setUp(): void
    {
        parent::setUp();
        DB::statement('CREATE TABLE tags (id INTEGER PRIMARY KEY, name TEXT)');
        DB::statement('CREATE TABLE labels (id INTEGER PRIMARY KEY, tag_id INTEGER)');
    }

    public function testLoopOfCreates(): void
    {
        for ($i = 0; $i < 25; ++$i) {
            TagFactory::new()->create();
        }

        self::assertSame(25, Tag::query()->count());
    }

    public function testOneBatch(): void
    {
        TagFactory::new()->count(25)->create();

        self::assertSame(25, Tag::query()->count());
    }

    public function testShortLoop(): void
    {
        for ($i = 0; $i < 19; ++$i) {
            TagFactory::new()->create();
        }

        self::assertSame(19, Tag::query()->count());
    }

    public function testLoopThatCascades(): void
    {
        for ($i = 0; $i < 25; ++$i) {
            LabelFactory::new()->create();
        }

        self::assertSame(25, Tag::query()->count());
        self::assertSame(25, Label::query()->count());
    }
}

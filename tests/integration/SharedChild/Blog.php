<?php

declare(strict_types=1);

namespace Dawdle\Tests\SharedChild;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Orchestra\Testbench\TestCase;

final class User extends Model
{
    public $timestamps = false;
    protected $table = 'users';
}

final class Post extends Model
{
    public $timestamps = false;
    protected $table = 'posts';
}

final class Comment extends Model
{
    public $timestamps = false;
    protected $table = 'comments';
}

final class UserFactory extends Factory
{
    protected $model = User::class;

    public function definition(): array
    {
        return ['name' => 'u'];
    }
}

/** Two unrelated roots that each create their own author. */
final class PostFactory extends Factory
{
    protected $model = Post::class;

    public function definition(): array
    {
        return ['user_id' => UserFactory::new()];
    }
}

final class CommentFactory extends Factory
{
    protected $model = Comment::class;

    public function definition(): array
    {
        return ['user_id' => UserFactory::new()];
    }
}

abstract class BlogTestCase extends TestCase
{
    protected function getEnvironmentSetUp($app): void
    {
        $app['config']->set('database.default', 'sqlite');
        $app['config']->set('database.connections.sqlite', ['driver' => 'sqlite', 'database' => ':memory:']);
    }

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['users (id INTEGER PRIMARY KEY, name TEXT)', 'posts (id INTEGER PRIMARY KEY, user_id INTEGER)',
            'comments (id INTEGER PRIMARY KEY, user_id INTEGER)'] as $table) {
            DB::statement("CREATE TABLE $table");
        }
    }
}

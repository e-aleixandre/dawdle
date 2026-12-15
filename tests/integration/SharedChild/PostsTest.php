<?php

declare(strict_types=1);

namespace Dawdle\Tests\SharedChild;

require_once __DIR__ . '/Blog.php';

final class PostsTest extends BlogTestCase
{
    public function testPostsHaveAuthors(): void
    {
        PostFactory::new()->count(3)->create();
        self::assertSame(3, User::query()->count());
    }
}

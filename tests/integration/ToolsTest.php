<?php

declare(strict_types=1);

namespace Dawdle\Tests;

use PHPUnit\Framework\TestCase;
use Prophecy\Prophet;
use Symfony\Component\PasswordHasher\Hasher\NativePasswordHasher;

/** Test doubles (Prophecy) and password hashing (Symfony PasswordHasher). */
final class ToolsTest extends TestCase
{
    public function testDoublesAndPasswords(): void
    {
        $prophet = new Prophet();
        $double = $prophet->prophesize(\Countable::class);
        $double->count()->willReturn(3)->shouldBeCalledOnce();

        self::assertSame(3, count($double->reveal()));
        $prophet->checkPredictions();

        $hasher = new NativePasswordHasher(cost: 4, algorithm: PASSWORD_BCRYPT);

        self::assertTrue($hasher->verify($hasher->hash('private_password_canary'), 'private_password_canary'));
    }
}

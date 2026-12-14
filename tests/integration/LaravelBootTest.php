<?php

declare(strict_types=1);

namespace Dawdle\Tests;

use Dawdle\Tests\Support\LaravelApp;

require_once __DIR__ . '/Support/LaravelApp.php';

/** Neither config nor routes are cached: every later boot loads both from their files. */
final class LaravelBootTest extends LaravelApp
{
}

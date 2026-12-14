<?php

declare(strict_types=1);

namespace Dawdle\Tests;

use Dawdle\Tests\Support\LaravelApp;
use Illuminate\Foundation\Testing\WithCachedConfig;
use Illuminate\Foundation\Testing\WithCachedRoutes;

require_once __DIR__ . '/Support/LaravelApp.php';

/** Config and routes are cached per process: only the first boot loads their files. */
final class LaravelCachedBootTest extends LaravelApp
{
    use WithCachedConfig;
    use WithCachedRoutes;
}

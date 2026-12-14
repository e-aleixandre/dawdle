<?php

declare(strict_types=1);

namespace Dawdle\Tests;

use Dawdle\Tests\Support\LaravelApp;
use Illuminate\Foundation\Testing\WithCachedConfig;

require_once __DIR__ . '/Support/LaravelApp.php';

/** Config is cached per process; routes still load from their file at every boot. */
final class LaravelCachedConfigTest extends LaravelApp
{
    use WithCachedConfig;
}

<?php

declare(strict_types=1);

use Dawdle\Tests\Support\ScanningProvider;
use Illuminate\Foundation\Application;

// A minimal Laravel 11+ skeleton: Laravel's own LoadConfiguration and route provider load its files.
$app = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(api: __DIR__ . '/../routes/api.php')
    ->withProviders([ScanningProvider::class])
    ->withMiddleware(static function (): void {
    })
    ->withExceptions(static function (): void {
    })
    ->create();

// The package and service manifests are written outside the checkout.
$cache = getenv('DAWDLE_LARAVEL_CACHE');
$app->useBootstrapPath($cache);
$app->useStoragePath($cache);

return $app;

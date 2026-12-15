<?php

declare(strict_types=1);

namespace Dawdle\Tests\Lifecycle;

use Orchestra\Testbench\TestCase;

require_once __DIR__ . '/SeedsCatalog.php';

/** A base class every test file of this directory extends: its hooks run for all of them. */
abstract class ApiTestCase extends TestCase
{
    use SeedsCatalog;

    protected function getEnvironmentSetUp($app): void
    {
        $app['config']->set('database.default', 'sqlite');
        $app['config']->set('database.connections.sqlite', ['driver' => 'sqlite', 'database' => ':memory:']);
    }

    protected function setUp(): void // site: base
    {
        parent::setUp();
        // Work in the hook's own code, besides what the framework does for it.
        for ($i = 0, $key = ''; $i < 20000; $i++) {
            $key = md5($key . $i);
        }
        $this->app['config']->set('app.key', $key);
    }

    // Only passes through: what Testbench does when it tears down is not this hook's time.
    protected function tearDown(): void // site: passthrough
    {
        parent::tearDown();
    }
}

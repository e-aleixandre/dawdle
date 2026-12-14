<?php

declare(strict_types=1);

namespace Dawdle\Tests\Support;

use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\ServiceProvider;
use PHPUnit\Framework\Attributes\DataProvider;

const BOOTS = 20;

/** Application code that scans a directory while the application boots. */
final class ScanningProvider extends ServiceProvider
{
    public function boot(): void
    {
        glob(__DIR__ . '/*.php'); // site: provider scan
    }
}

/**
 * Tests on a real Laravel application, created by Laravel's own TestCase from
 * tests/fixtures/laravel-app as a project's tests/TestCase.php would.
 */
abstract class LaravelApp extends TestCase
{
    private static string $cache = '';

    public static function setUpBeforeClass(): void
    {
        $tmp = realpath(sys_get_temp_dir());
        self::$cache = "$tmp/dawdle-laravel-app-" . bin2hex(random_bytes(6));
        mkdir(self::$cache . '/cache', 0700, true);
        putenv('DAWDLE_LARAVEL_CACHE=' . self::$cache);
        $_ENV['APP_BASE_PATH'] = dirname(__DIR__, 2) . '/fixtures/laravel-app';
    }

    public static function tearDownAfterClass(): void
    {
        $paths = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::$cache, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($paths as $path) {
            $path->isDir() ? rmdir($path->getPathname()) : unlink($path->getPathname());
        }
        rmdir(self::$cache);
    }

    /** Like a project's tests/CreatesApplication.php: application code around Laravel's boot. */
    public function createApplication()
    {
        return parent::createApplication();
    }

    /** Enough boots that booting outweighs loading the classes once. @return list<array{int}> */
    public static function boots(): array
    {
        return array_map(static fn(int $boot): array => [$boot], range(1, BOOTS));
    }

    /** One boot per case, each serving a route from the route file. */
    #[DataProvider('boots')]
    public function testServesRoute(int $boot): void
    {
        $this->get('/api/ping')->assertOk()->assertSee('pong');
        self::assertGreaterThan(0, $boot);
    }
}

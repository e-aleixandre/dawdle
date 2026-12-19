<?php

declare(strict_types=1);

namespace Dawdle\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\PasswordHasher\Hasher\NativePasswordHasher;

require_once __DIR__ . '/Support/src/cache/ContainerBuilder.php';
require_once __DIR__ . '/Support/src/cache/ServiceContainer.php';

final class SampleKernel extends Kernel
{
    public function __construct(private readonly string $dir)
    {
        parent::__construct('test', true);
    }

    public function registerBundles(): iterable
    {
        return [];
    }

    public function registerContainerConfiguration(LoaderInterface $loader): void
    {
        $loader->load(static function (ContainerBuilder $container): void {
            $container->setParameter('dawdle.sample', 'ok');
            // A public service is dumped to its own factory file, which the container loads on first use.
            $container->register('dawdle.list', \ArrayObject::class)->setPublic(true);
            $container->register('dawdle.hasher', NativePasswordHasher::class)->setPublic(true)
                ->setArguments([null, null, 4, PASSWORD_BCRYPT])->addMethodCall('hash', ['test']);
        });
    }

    public function getProjectDir(): string
    {
        return $this->dir;
    }

    public function getCacheDir(): string
    {
        return $this->dir . '/cache/test';
    }

    public function getLogDir(): string
    {
        return $this->dir . '/log';
    }
}

/** Real Symfony 6.4 kernel lifecycles with and without application activity. */
final class KernelTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $tmp = realpath(sys_get_temp_dir());
        self::assertNotFalse($tmp);
        $this->dir = $tmp . '/dawdle-kernel-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700, true);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    public function testBootsContainerWithColdCache(): void
    {
        $kernel = new SampleKernel($this->dir);
        $kernel->boot();
        try {
            self::assertSame('ok', $kernel->getContainer()->getParameter('dawdle.sample'));
            self::assertSame([], $kernel->getBundles());
            self::assertInstanceOf(\ArrayObject::class, $kernel->getContainer()->get('dawdle.list'));
        } finally {
            $kernel->shutdown();
        }
    }

    public function testRebootsKernelFiveTimes(): void
    {
        for ($i = 0; $i < 5; ++$i) {
            $kernel = new SampleKernel($this->dir);
            $kernel->boot();
            self::assertSame('ok', $kernel->getContainer()->getParameter('dawdle.sample'));
            $kernel->shutdown();
        }
    }

    public function testBootThenSql(): void
    {
        $kernel = new SampleKernel($this->dir);
        $kernel->boot();
        $hasher = Support\ContainerBuilder::hasher($kernel->getContainer());
        self::assertInstanceOf(NativePasswordHasher::class, $hasher);
        // Generated files beside the dumped container are not all named get*Service.php.
        $directory = dirname((new \ReflectionClass($kernel->getContainer()))->getFileName());
        $proxy = $directory . '/proxy-classes.php';
        (new Filesystem())->dumpFile($proxy, '<?php usleep(1000);');
        Support\ServiceContainer::loadProxies($proxy);
        $pdo = new \PDO('sqlite::memory:');
        self::assertSame(1, $pdo->query('SELECT 1')->fetchColumn());
        $kernel->shutdown();
    }

    public function testWithoutBootDoesNotInitializeContainer(): void
    {
        $kernel = new SampleKernel($this->dir);

        self::assertSame('test', $kernel->getEnvironment());
        self::assertDirectoryDoesNotExist($this->dir . '/cache/test');
    }
}

<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class ClassicTest extends TestCase
{
    public function testClassicPasses(): void
    {
        self::assertTrue(true);
    }

    public function testClassicFails(): void
    {
        self::fail('Intentional negative control');
    }

    public function testGrandchildIsClean(): void
    {
        // The runner child profiles itself, and removed Dawdle's variables
        // before PHP copied the environment into the superglobals.
        $dawdle = static fn (array $names): array => array_values(array_filter($names, static fn ($name) => str_starts_with((string) $name, 'DAWDLE_')));
        self::assertTrue(extension_loaded('dawdle'), 'Expected the runner child to load Dawdle');
        self::assertSame([], $dawdle([...array_keys(getenv()), ...array_keys($_ENV), ...array_keys($_SERVER)]), 'Runner kept Dawdle variables');

        $code = <<<'PHP'
            echo json_encode([
                'extension' => extension_loaded('dawdle'),
                'inherited' => array_values(array_filter(array_keys(getenv()), fn ($name) => str_starts_with($name, 'DAWDLE_'))),
                'PHP_INI_SCAN_DIR' => getenv('PHP_INI_SCAN_DIR'),
                'precision' => ini_get('precision'),
            ], JSON_THROW_ON_ERROR);
            PHP;
        $child = proc_open([PHP_BINARY, '-r', $code], [STDIN, ['pipe', 'w'], STDERR], $pipes);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        self::assertSame(0, proc_close($child), 'Grandchild PHP probe failed');
        $state = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        self::assertFalse($state['extension'], 'Grandchild loaded the Dawdle extension');
        self::assertSame([], $state['inherited'], 'Grandchild inherited Dawdle environment variables');
        self::assertSame(getenv('EXPECTED_SCAN'), $state['PHP_INI_SCAN_DIR'], 'Grandchild PHP_INI_SCAN_DIR');
        self::assertSame('13', $state['precision'], 'Grandchild ini precision');
    }
}

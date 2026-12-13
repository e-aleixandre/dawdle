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
        // PHP can reuse FD 3 after exec (e.g. /dev/urandom on macOS). Compare
        // the writer's identity, closing our duplicate before spawning the child.
        $writer = fopen('php://fd/3', 'w');
        $pipe = fstat($writer);
        fclose($writer);
        self::assertSame(0010000, $pipe['mode'] & 0170000, 'Expected the Dawdle pipe on FD 3');

        $code = <<<'PHP'
            $fd = @fopen('php://fd/3', 'w');
            $stat = $fd ? fstat($fd) : null;
            $vars = ['DAWDLE_PIPE', 'DAWDLE_MODULE', 'DAWDLE_PIPE_ID', 'DAWDLE_ORIGINAL_SCAN'];
            echo json_encode([
                'extension' => extension_loaded('dawdle'),
                'inherited' => array_filter($vars, fn ($name) => getenv($name) !== false),
                'PHP_INI_SCAN_DIR' => getenv('PHP_INI_SCAN_DIR'),
                'precision' => ini_get('precision'),
                'fd3' => $stat ? [$stat['dev'], $stat['ino']] : null,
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
        self::assertNotSame([$pipe['dev'], $pipe['ino']], $state['fd3'], 'Grandchild inherited Dawdle pipe on FD 3');
    }
}

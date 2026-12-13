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
        // Retain the application's own ini scan path, not Dawdle's temporary one.
        $code = <<<'PHP'
            exit(extension_loaded('dawdle') || getenv('DAWDLE_PIPE') !== false
                || getenv('DAWDLE_MODULE') !== false || getenv('DAWDLE_PIPE_ID') !== false
                || getenv('PHP_INI_SCAN_DIR') !== getenv('EXPECTED_SCAN')
                || ini_get('precision') !== '13' || @fopen('php://fd/3', 'w') ? 3 : 0);
            PHP;
        $child = proc_open([PHP_BINARY, '-r', $code], [STDIN, STDOUT, STDERR], $pipes);
        self::assertSame(0, proc_close($child), 'Grandchild PHP inherited Dawdle state');
    }
}

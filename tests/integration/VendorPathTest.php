<?php

declare(strict_types=1);

namespace Dawdle\Tests;

use Acme\Sleeper\Sleeper;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../fixtures/vendor/bin/.tool/nap.php';
require_once __DIR__ . '/../fixtures/vendor/acme/sleeper/src/Sleeper.php';

final class VendorPathTest extends TestCase
{
    public function testPackageBetweenTestAndTool(): void
    {
        Sleeper::nap();
        self::assertTrue(true);
    }

    public function testApplicationCallerAfterVendorOnlyCall(): void
    {
        Sleeper::deep(80);
        Sleeper::nap(); // The site of this case.
        self::assertTrue(true);
    }

    public function testToolWithoutPackage(): void
    {
        dawdle_tool_nap();
        self::assertTrue(true);
    }
}

<?php

declare(strict_types=1);

// One TestCase::run outside any runner: a trace appears only in an accepted spool.
require $argv[1];

$case = new class ('testNothing') extends PHPUnit\Framework\TestCase {
    public function testNothing(): void
    {
        self::assertTrue(true);
    }
};
$case->run();
echo getenv('DAWDLE_SPOOL_DIR') === false ? "hidden\n" : "visible\n";

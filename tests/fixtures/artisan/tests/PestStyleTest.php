<?php

declare(strict_types=1);

it('runs a Pest dataset', function (int $n): void {
    // Parallel workers start from the shared vendor's real path, so only the serial run can check this.
    if (getenv('TEST_TOKEN') === false) {
        expect(\Pest\TestSuite::getInstance()->rootPath)->toBe(dirname(__DIR__));
    }
    expect($n)->toBeGreaterThan(0);
})->with([1, 2]);

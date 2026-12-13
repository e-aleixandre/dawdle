<?php

declare(strict_types=1);

it('runs a Pest dataset', function (int $n): void {
    expect(\Pest\TestSuite::getInstance()->rootPath)->toBe(dirname(__DIR__));
    usleep(200000);
    expect($n)->toBeGreaterThan(0);
})->with([1, 2]);

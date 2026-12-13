<?php

declare(strict_types=1);

it('runs a Pest dataset', function (int $n): void {
    expect($n)->toBeGreaterThan(0);
})->with([1, 2]);

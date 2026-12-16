<?php

declare(strict_types=1);

beforeEach(function (): void {
    // 50 ms of CPU in setup, so scheduler jitter cannot bring a row's overhead below its share.
    $hash = 'seed';
    $until = hrtime(true) + 50_000_000;
    while (hrtime(true) < $until) {
        $hash = md5($hash);
    }
    $this->world = $hash;
});

it('repeats the setup for every row', function (int $row): void {
    expect($row)->toBeGreaterThan(0)->and($this->world)->not->toBe('');
})->with(range(1, 12));

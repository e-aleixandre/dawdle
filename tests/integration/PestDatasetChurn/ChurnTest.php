<?php

declare(strict_types=1);

beforeEach(function (): void {
    // Leave room for cold expectations and scheduling delays in the body, even on a shared runner.
    $hash = 'seed';
    $until = hrtime(true) + 150_000_000;
    while (hrtime(true) < $until) {
        $hash = md5($hash);
    }
    $this->world = $hash;
});

it('repeats the setup for every row', function (int $row): void {
    expect($row)->toBeGreaterThan(0)->and($this->world)->not->toBe('');
})->with(range(1, 12));

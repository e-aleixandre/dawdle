<?php

declare(strict_types=1);

beforeEach(function (): void {
    $hash = 'seed';
    for ($i = 0; $i < 20_000; $i++) {
        $hash = md5($hash);
    }
    $this->world = $hash;
});

it('repeats the setup for every row', function (int $row): void {
    expect($row)->toBeGreaterThan(0)->and($this->world)->not->toBe('');
})->with(range(1, 12));

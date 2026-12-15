<?php

declare(strict_types=1);

it('needs no database', function (): void {
    expect(array_sum([1, 2]))->toBe(3);
});

it('needs none either', function (): void {
    expect(strtoupper('a'))->toBe('A');
});

<?php

declare(strict_types=1);

it('counts the items the shared hook added', function (): void {
    expect((int) Cart::$pdo->query('SELECT COUNT(*) FROM cart')->fetchColumn())->toBe(20);
});

it('reads one item', function (): void {
    expect(Cart::$pdo->query('SELECT name FROM cart WHERE id = 1')->fetchColumn())->toBe('item');
});

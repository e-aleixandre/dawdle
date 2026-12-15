<?php

declare(strict_types=1);

/** The database the PestLifecycle hooks prepare for each test. */
final class Cart
{
    public static ?PDO $pdo = null;
}

// Hooks for every file of one directory, as projects declare them in tests/Pest.php.
uses()->beforeEach(function (): void { // site: before
    Cart::$pdo = new PDO('sqlite::memory:');
    Cart::$pdo->exec('CREATE TABLE cart (id INTEGER PRIMARY KEY, name TEXT)');
    for ($i = 0; $i < 20; $i++) {
        Cart::$pdo->exec("INSERT INTO cart (name) VALUES ('item')");
    }
})->afterEach(function (): void { // site: after
    usleep(2000);
    Cart::$pdo = null;
})->in('PestLifecycle');

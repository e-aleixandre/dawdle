<?php

declare(strict_types=1);

/*
 * Pest 3 file-style tests. Run with `vendor/bin/pest PestFileTest.php`.
 * Names deliberately avoid sensitive markers: only SQL text, dataset labels
 * and passwords carry them, and the report must not echo any of those.
 */

function sampleDatabase(): PDO
{
    $pdo = new PDO('sqlite::memory:');
    $pdo->exec('CREATE TABLE sample (id INTEGER PRIMARY KEY, value TEXT)');

    return $pdo;
}

it('writes and reads a row through PDO', function (): void {
    $pdo = sampleDatabase();
    $pdo->exec("INSERT INTO sample (value) VALUES ('stored')");
    $value = $pdo->query('SELECT value FROM sample /* private_sql_canary */')->fetchColumn();

    expect($value)->toBe('stored');
});

it('hashes and verifies a password once', function (): void {
    $hash = password_hash('private_password_canary', PASSWORD_BCRYPT, ['cost' => 4]);

    expect(password_verify('private_password_canary', $hash))->toBeTrue();
});

it('runs once per dataset entry', function (int $rows): void {
    $pdo = sampleDatabase();
    for ($i = 0; $i < $rows; $i++) {
        $pdo->exec("INSERT INTO sample (value) VALUES ('row')");
    }

    expect((int) $pdo->query('SELECT COUNT(*) FROM sample')->fetchColumn())->toBe($rows);
})->with([
    'private_dataset_canary' => [2],
    'plain' => [1],
]);

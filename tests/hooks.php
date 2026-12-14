<?php
declare(strict_types=1);

/**
 * Every group the extension observes must have fired in at least one report of
 * one fixture generation, so that a framework renaming a hooked method fails
 * CI instead of emptying a layer in silence.
 *
 * Usage: php hooks.php <probe.h> <report-dir>
 */

/** Not tied to a framework name: Other is time with no observed frame open, and the
 * rest are buckets of the password_hash() hook picked by its algorithm argument, a
 * hook that Bcrypt and FactoryArgon already prove fires. */
const DERIVED = [
    'Other' => 'time with no observed frame open',
    'Argon' => 'password_hash() with Argon2 outside factories',
    'PasswordHash' => 'password_hash() with an algorithm Dawdle does not name',
    'FactoryHash' => 'the same, inside a model factory',
];

[, $header, $dir] = $argv + [null, '', ''];
if (!preg_match('~#define GROUPS\(X\)((?:[^\n]*\\\\\n)*[^\n]*)~', (string) @file_get_contents($header), $m)
    || !preg_match_all('~X\((\w+)\)~', $m[1], $groups)) {
    fwrite(STDERR, "hooks: no GROUPS list in $header\n");
    exit(2);
}
$reports = glob("$dir/*.json") ?: [];
if (!$reports) {
    fwrite(STDERR, "hooks: no reports in $dir\n");
    exit(2);
}

$fired = [];
foreach ($reports as $path) {
    $report = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    foreach ([$report['totals']['events'] ?? [], $report['outside']['events'] ?? []] as $events) {
        foreach ($events as $group => $event) {
            if ($event['calls'] > 0) {
                $fired[$group] = true;
            }
        }
    }
}

$unknown = array_diff(array_keys(DERIVED), $groups[1]);
$missing = array_diff($groups[1], array_keys($fired), array_keys(DERIVED));
if ($unknown || $missing) {
    fwrite(STDERR, ($unknown ? 'hooks: DERIVED names no group: ' . implode(', ', $unknown) . "\n" : '')
        . ($missing ? 'hooks: never fired in ' . count($reports) . ' reports: ' . implode(', ', $missing) . "\n" : ''));
    exit(1);
}
printf("OK: %d hook groups fired across %d reports\n", count($groups[1]) - count(DERIVED), count($reports));

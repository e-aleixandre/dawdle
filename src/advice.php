<?php

declare(strict_types=1);

namespace Dawdle;

/** Hooked events that show a framework or library is in use. */
const FRAMEWORK_EVENTS = [
    'laravel' => ['AppRefresh', 'AppBootstrap', 'AppBoot', 'ConfigReload', 'RouteReload', 'EloquentModel', 'EloquentBuilder',
        'LazyLoad', 'Factory', 'FactoryItem', 'LaravelHash', 'LazyRefresh', 'RefreshDatabase', 'DatabaseMigrations', 'DatabaseTruncation',
        'DatabaseTransactions', 'MigrateFresh', 'Migrate', 'Rollback', 'SchemaLoad', 'Connection', 'QueryEvent', 'LaravelQueryLog', 'Blade', 'Bus'],
    'symfony' => ['Kernel', 'InitContainer', 'Compile', 'BuildContainer', 'Hasher', 'Validator', 'Serializer', 'Messenger', 'SymfonyProfiler'],
    'doctrine' => ['Managed', 'Scan', 'Insert', 'Recompute', 'Write', 'Flush', 'Clear', 'Read', 'Hydrate', 'Metadata', 'DBAL',
        'DoctrineLazyLoad', 'DoctrineDebug', 'DoctrineLogger', 'DataFixtures', 'SchemaTool', 'OrmPurge', 'DoctrineMigrate'],
    'foundry' => ['Foundry', 'FoundryReset'],
    'cakephp' => ['CakeTable', 'CakeQuery', 'CakeConnection', 'CakeFixture'],
];

/** For each question a recipe depends on, the events of a case that answer it, in order of preference. */
const STACKS = [
    'app' => ['laravel' => ['AppRefresh', 'AppBootstrap', 'AppBoot'], 'symfony' => ['Kernel', 'InitContainer']],
    'orm' => ['laravel' => ['EloquentModel', 'EloquentBuilder', 'LazyLoad'],
        'doctrine' => ['Read', 'Hydrate', 'Write', 'Flush', 'Managed', 'Metadata', 'DoctrineLazyLoad']],
    'factories' => ['laravel' => ['Factory', 'FactoryItem'], 'foundry' => ['Foundry']],
    'hasher' => ['laravel' => ['LaravelHash'], 'symfony' => ['Hasher']],
    'reset' => ['laravel' => ['AppRefresh', 'LazyRefresh', 'RefreshDatabase', 'DatabaseTransactions'],
        'symfony' => ['Kernel', 'InitContainer', 'Foundry'], 'doctrine' => ['Managed', 'Flush']],
];

/** The layers whose time each finding kind can account for, whichever framework the cases use. */
const FINDING_LAYERS = [
    'sleep' => ['sleep'], 'outbound_http' => ['outbound_http'], 'slow_sql' => ['pdo'], 'repeated_reads' => ['pdo'],
    'destructive_db_reset' => ['pdo'], 'lazy_loading' => ['eloquent', 'orm'], 'factory_cascade' => ['factory', 'foundry'],
    'factory_loop' => ['factory', 'foundry'], 'password_hashing' => ['hasher'], 'growing_managed_set' => ['managed', 'scan_other'],
    'heavy_identity_map' => ['managed', 'scan_other'],
    'repeated_fixture_world' => ['setup', 'factory', 'foundry', 'eloquent', 'orm', 'pdo'],
    'over_booted_test' => ['laravel_app', 'kernel', 'database_reset'], 'kernel_reboot_churn' => ['laravel_app', 'kernel'],
    'profiler_in_test' => ['profiler'], 'gc_thrashing' => ['gc'], 'explicit_gc' => ['gc'], 'memory_retention' => ['gc'],
];

const FACTORY_HASH_HINT = ' Check password_hashing first: its time can overlap these builds.';

/** Packages that carry HTTP for another client: the client is the next package out. */
const TRANSPORTS = ['guzzlehttp/guzzle', 'guzzlehttp/psr7', 'guzzlehttp/promises'];

/** Where to start on a layer that no finding explains. */
const LAYER_HINTS = [
    'other' => 'The time is in code Dawdle does not classify: application code, assertions or unhooked libraries. '
        . 'Start with the top file; a call-graph profiler such as SPX or Excimer shows what runs there.',
    'body' => "The time is in the test methods' own code. Start with the slowest cases of the top file.",
    'setup' => 'The time is in setUp() code itself. Check what each test rebuilds before it starts.',
    'teardown' => 'The time is in tearDown() code itself. Check what each test cleans up.',
    'kernel' => 'The Symfony kernel boots and shuts down for each test, with no container compiled during the cases. Avoid extra '
        . 'bootKernel() calls, and check what bundles and services do when the container initializes.',
    'autoload' => 'Classes load and compile during the cases. Optimize the autoloader (composer dump-autoload '
        . '--classmap-authoritative); OPcache only helps a CLI run with opcache.file_cache.',
    'managed' => 'Doctrine computes change sets here. Check how many managed entities each flush() scans.',
    'twig' => 'Templates compile and render here. Check that the Twig cache survives between tests.',
];

/** A reset statement, or a parametrized row's reset, this slow on average depends on the database server more than on the tests. */
const SLOW_RESET_STATEMENT_NS = 10_000_000;

/** Database reset time at stake from which the server's write durability is worth checking first. */
const DURABLE_RESET_NS = 5_000_000_000;

/** Config and route reloads lead the Laravel boot advice from this share of the boot layer and this time. */
const MATERIAL_RELOAD_SHARE = .15;
const MATERIAL_RELOAD_NS = 100_000_000;

/** On average at most this many cases per test process: each process compiles the classes it loads again. */
const CASES_PER_PROCESS = 2;

const DURABILITY = "This cost can depend heavily on the database server's fsync and durability settings: compare with the "
    . 'database on tmpfs, or with real CI times, before changing the tests.';

/** Layers that share a hint. */
const LAYER_FAMILIES = [
    'pdo' => 'sql', 'dbal' => 'sql', 'connection' => 'sql', 'orm' => 'sql', 'eloquent' => 'sql', 'cake_orm' => 'sql', 'cake_db' => 'sql',
    'factory' => 'fixtures', 'foundry' => 'fixtures', 'alice' => 'fixtures', 'data_fixtures' => 'fixtures',
    'fixture_convention' => 'fixtures', 'faker' => 'fixtures', 'cake_fixtures' => 'fixtures',
];

const FAMILY_HINTS = [
    'sql' => 'SQL and ORM work spread over many statements, without a slow or repeated pattern. '
        . 'Compare sql_ops by file, starting with the top file.',
    'fixtures' => 'Building fixtures takes this time. Check how many rows each test creates, starting with the top file.',
];

/** Laravel's own database reset events. */
const LARAVEL_RESETS = ['LazyRefresh', 'RefreshDatabase', 'DatabaseMigrations', 'DatabaseTruncation', 'DatabaseTransactions',
    'MigrateFresh', 'Migrate', 'Rollback', 'SchemaLoad'];

/** What rebuilds the database outside Laravel: Foundry's reset first, since it runs the others.
 * @param array<string, mixed> $events
 */
function doctrineResetHint(array $events): string
{
    $times = static fn(string $event): int => $events[$event]['calls'] ?? 0;
    $rollback = 'then roll back each test\'s data (dama/doctrine-test-bundle does it for Doctrine).';
    return match (true) {
        $times('FoundryReset') > 0 => "Foundry's ResetDatabase rebuilds the database here. Install dama/doctrine-test-bundle so "
            . 'Foundry builds the schema once and each test rolls back its changes.',
        $times('DoctrineMigrate') > 0 => sprintf('Doctrine Migrations ran %d time(s) during the cases. Migrate once before the '
            . 'run, %s', $times('DoctrineMigrate'), $rollback),
        $times('SchemaTool') > 0 => sprintf("Doctrine's SchemaTool created or dropped the schema %d time(s) during the cases. "
            . 'Create it once, in the test bootstrap or setUpBeforeClass(), %s', $times('SchemaTool'), $rollback),
        $times('OrmPurge') > 0 => sprintf("Doctrine's fixture purger emptied the tables %d time(s) during the cases. Load the "
            . 'fixtures once, %s', $times('OrmPurge'), $rollback),
        default => 'The database is reset here. Check how often the schema is rebuilt.',
    };
}

/** The framework a recipe should target, from the events of one case.
 * @param array<string, mixed> $events
 */
function stack(string $question, array $events): string
{
    foreach (STACKS[$question] as $framework => $markers) {
        foreach ($markers as $event) {
            if (isset($events[$event])) {
                return $framework;
            }
        }
    }
    return 'generic';
}

/** Pick the text for a framework, or the generic one.
 * @param array<string, string> $texts
 */
function pick(array $texts, string $framework): string
{
    return $texts[$framework] ?? $texts['generic'];
}

/** Process isolation, or as many workers as cases: few cases share what a process compiles and caches in memory. */
function fewCasesPerProcess(int $tests, int $processes): bool
{
    return $processes > 1 && $tests >= 2 && CASES_PER_PROCESS * $processes >= $tests;
}

/** The next step for a finding, specific to the framework its cases use.
 * @param array<string, mixed> $f
 * @param array<string, mixed> $events Events of the whole run.
 * @param ?string $project The profiled project's directory; null when its packages are unknown, as in a merge.
 * @param int $tests Valid cases of the whole run.
 * @param int $processes Test processes that ran them.
 * @param ?int $profilerCases Valid cases collecting Symfony profiles; unknown with older shards.
 */
function advice(array $f, array $events, ?string $project = null, int $tests = 0, int $processes = 1, ?int $profilerCases = null): string
{
    $fw = $f['framework'];
    return match ($f['kind']) {
        'sleep' => sleepAdvice($f),
        'outbound_http' => httpAdvice($f),
        'slow_sql' => 'One SQL call took at least 250 ms. Run the slow file alone first to rule out state or table-statistics '
            . 'changes from earlier tests, then run EXPLAIN on the statement at the site, and check locks and busy timeouts; '
            . 'slowness alone does not prove a lock.',
        'repeated_reads' => readsAdvice($f),
        'lazy_loading' => pick([
            'laravel' => 'Relations load one at a time. Eager load them with with() or load(); Model::preventLazyLoading() in tests finds the rest.',
            'doctrine' => 'Collections or proxies initialize one at a time. Fetch them with a join (JOIN FETCH, addSelect) where this code needs them.',
            'generic' => 'Related records load one at a time. Load them together where this code needs them.',
        ], $fw),
        'factory_cascade' => cascadeAdvice($f),
        'factory_loop' => "A case makes up to {$f['max_builds']} separate factory builds without children. " . pick([
            'laravel' => 'Use make() or raw() for in-memory data. Only if the test persists rows and needs no model events, '
                . 'casts or relations, consider a bulk insert: Model::insert(Model::factory()->count($n)->raw()).',
            'foundry' => 'Create only the objects the assertions need. If each build flushes, flush once after the batch '
                . 'or use flush_after() for Foundry-managed persistence.',
            'generic' => 'Create only the records the assertions need, and insert them together.',
        ], $fw),
        'password_hashing' => hashingAdvice($f),
        'destructive_db_reset' => resetAdvice($f) . resetCost($f),
        'growing_managed_set' => 'Every flush() scans a growing set of managed entities. Flush in batches and clear() the '
            . 'EntityManager between them, then check the test still verifies the same thing.',
        'heavy_identity_map' => 'Repeated flush() calls rescan a large unit of work. Remove redundant flushes, or clear() '
            . 'the entities the test no longer needs.',
        'repeated_fixture_world' => nestedSleep($f, 'this setup') . (($f['processes'] ?? 0) >= $f['cases']
            ? 'Several cases build the same setup, each in its own process, so it cannot be built once for all of them. '
                . 'Make the setup itself cheaper.'
            : 'Several cases build the same setup. ' . worldAdvice($fw) . (!empty($f['has_subprocesses']) ? ' Child processes may need committed data.' : '')),
        'over_booted_test' => 'These tests boot the application or reset the database, but run no SQL, request or process. ' . pick([
            'laravel' => 'If they need no container, extend PHPUnit\Framework\TestCase instead of Tests\TestCase.',
            'symfony' => 'If they need no container, extend PHPUnit\Framework\TestCase instead of KernelTestCase.',
            'generic' => 'If they need no framework, extend PHPUnit\Framework\TestCase.',
        ], $fw),
        // A cold cache builds once in each process that runs these cases: more builds mean the cached container is invalidated.
        'kernel_reboot_churn' => ($f['container_builds'] ?? 0) > max(1, min($processes, $f['cases'] ?? 1))
            ? 'The kernel boots several times per test, and its container is built again. ' . containerHint($f['container_builds'], $f['container_build_ns'] ?? 0)
            : pick([
            'symfony' => 'The kernel boots several times per test. Call $client->disableReboot() when requests can share a kernel.',
            'laravel' => 'The application is created several times per test. Avoid refreshApplication() or createApplication() inside a test.',
            'generic' => 'The application boots several times per test. Reuse it within the test where requests allow.',
        ], $fw),
        'profiler_in_test' => profilerAdvice($f['collectors'] ?? [], $profilerCases !== null && 2 * $profilerCases < $tests),
        'explicit_gc' => explicitGcAdvice($f),
        'gc_thrashing' => mostlyRequestedGc($f)
            ? requestedGcAdvice($f)
            : 'The cycle collector runs often for little gain. Look for large object graphs that stay alive '
            . 'between cases (static caches, registries); do not disable GC.',
        'memory_retention' => 'The file retains memory across cases. Check static caches and references that survive tearDown() '
            . 'before suspecting a leak.',
        'shared_lifecycle' => lifecycleAdvice($f, $events),
        'dataset_churn' => datasetAdvice($f),
        'hotspot' => hotspotAdvice($f, $events, $project, fewCasesPerProcess($tests, $processes)),
        default => '',
    };
}

/**
 * Test settings only reach the hashes the framework's hasher computes. A
 * password_hash() call that reaches no hasher package was made directly at
 * the site, and the settings that are already in place may not reach it.
 * An observed work factor says whether the settings apply: bcrypt's time
 * doubles with each step of cost, and 4 is its lowest.
 * @param array<string, mixed> $f
 */
function hashingAdvice(array $f): string
{
    $cost = $f['max_cost'] ?? 0;
    $observed = ($cost ? "Observed bcrypt cost $cost in tests" . ($cost > 4 ? sprintf(' (cost 4 is ~%dx faster)', 2 ** ($cost - 4)) : '') . '. ' : '')
        . (isset($f['max_time_cost']) ? "Observed Argon2 time_cost {$f['max_time_cost']} in tests. " : '');
    $factory = $f['framework'] === 'laravel' && ($f['scope'] ?? '') === 'factory'
        ? " Hash the factory's password once: static::\$password ??= Hash::make('password')." : '';
    $hashers = ['laravel' => ['laravel/framework', 'illuminate/hashing'], 'symfony' => ['symfony/password-hasher']][$f['framework']] ?? null;
    if ($hashers !== null && isset($f['site']) && !array_intersect($hashers, $f['packages'] ?? [])) {
        return $observed . 'password_hash() runs at the site without the framework\'s hasher, so its test settings do not apply to it. '
            . 'Make the cost configurable there and use the lowest one in tests (cost 4 for bcrypt); never lower production settings.';
    }
    if ($cost === 4 && !isset($f['max_time_cost'])) {
        return $observed . 'That is already the lowest: the time is in how many passwords the tests hash.'
            . ($factory ?: ' Hash each fixed test password once and reuse the hash.');
    }
    return $observed . pick([
        'laravel' => 'Use the lowest hashing cost in tests: <env name="BCRYPT_ROUNDS" value="4"/> in phpunit.xml '
            . '(or lower the Argon settings in config/hashing.php). If it is already set, check that config/hashing.php '
            . "reads it (env('BCRYPT_ROUNDS')): a fixed rounds value ignores it." . $factory,
        'symfony' => 'Use the lowest hashing cost in tests: under when@test in config/packages/security.yaml, set the '
            . 'password hasher to algorithm: auto, cost: 4, time_cost: 3, memory_cost: 10. If it already is, the time is in how '
            . 'many hashes the tests compute, or in hashers configured outside security.yaml.',
        'generic' => 'Use the lowest hashing cost in the test environment, for example password_hash() with cost 4. '
            . 'Never lower production settings.',
    ], $f['framework']);
}

/** Points to the sleep finding when sleep is most of a finding's time.
 * @param array<string, mixed> $f
 */
function nestedSleep(array $f, string $where): string
{
    return 2 * ($f['nested_sleep_ns'] ?? 0) >= $f['exposed_ns'] ? "Mostly sleep inside $where: see the sleep finding. " : '';
}

/**
 * A hook that many test files run, from a base class, a trait or tests/Pest.php.
 * @param array<string, mixed> $f
 * @param array<string, mixed> $events Events of the whole run.
 */
function lifecycleAdvice(array $f, array $events): string
{
    $mostly = nestedSleep($f, 'this hook')
        . (2 * ($f['nested_reset_ns'] ?? 0) >= $f['exposed_ns']
            ? 'Mostly schema resets or truncations inside this hook: see the destructive_db_reset finding. ' : '')
        . (2 * ($f['nested_hash_ns'] ?? 0) >= $f['exposed_ns'] ? 'Mostly password hashing inside this hook: see the password_hashing finding. ' : '');
    $runs = sprintf('%d cases in %d files run this %s hook', $f['cases'], $f['files'], $f['scope']);
    if ($f['scope'] === 'teardown') {
        $rollback = array_filter(['RefreshDatabase', 'LazyRefresh', 'DatabaseTransactions'],
            static fn(string $event): bool => ($events[$event]['calls'] ?? 0) > 0);
        return $mostly . "$runs. " . ($rollback
            ? 'The suite already resets the database for each test (RefreshDatabase or DatabaseTransactions): check whether this '
                . 'cleanup repeats that reset, or should only clean state the reset does not cover, such as files, caches or queues.'
            : 'Clean up only what each test changed, or roll back a transaction per test instead of deleting data.');
    }
    $unused = $f['unused_db_cases'] ?? 0;
    $narrow = preg_match('~(?:^|/)Pest\.php:\d+$~D', $f['site'])
        ? 'apply it only to the directories whose tests need it (->in() in tests/Pest.php), or move it into those files.'
        : 'move it into the tests that need it, through a trait or a narrower base class.';
    return $mostly . $runs . ($unused
        ? sprintf('; in %d of those cases it runs SQL and the test itself then runs no SQL, request or process. %s', $unused, ucfirst($narrow))
        : ". If only some of them need what it prepares, $narrow Data the tests only read can be built once.");
}

/**
 * A parametrized test whose rows mostly rebuild the app, reset the database or run hooks. Rows
 * that touch nothing outside PHP may not need the framework base class; rows that send requests
 * can often check their rules directly, leaving one functional test through the endpoint.
 * @param array<string, mixed> $f
 */
function datasetAdvice(array $f): string
{
    $share = $f['wall_ns'] > 0 ? (int) round(100 * $f['exposed_ns'] / $f['wall_ns']) : 0;
    $repeats = $f['framework'] === 'generic' ? 'setUp() and tearDown()' : 'application boot, database reset, setUp() and tearDown()';
    $lead = sprintf('This test runs %d rows and spends %d%% of their time on work each row repeats: %s. ', $f['cases'], $share, $repeats);
    // A reset this slow per row depends on the server's durability as much as on the rows.
    $reset = $f['database_reset_ns'] ?? 0;
    if (2 * $reset >= $f['exposed_ns'] && $reset >= SLOW_RESET_STATEMENT_NS * $f['cases']) {
        $lead .= 'At least half of it is the database reset. ' . DURABILITY . ' ';
    }
    $once = 'Rows that only read, and change no state between them, can be asserted together in one test.';
    if (($f['body_requests'] ?? 0) === 0 && ($f['body_sql_ops'] ?? 0) === 0 && ($f['body_other_cases'] ?? 0) === 0) {
        return $lead . 'The rows run no SQL or request: ' . pick([
            'laravel' => 'if they use no container or facades, extend PHPUnit\Framework\TestCase instead of Tests\TestCase.',
            'symfony' => 'if they use no container services, extend PHPUnit\Framework\TestCase instead of KernelTestCase or WebTestCase.',
            'generic' => 'build in setUpBeforeClass() what they only read, or extend PHPUnit\Framework\TestCase if a framework base class is not needed.',
        ], $f['framework']);
    }
    if (($f['body_requests'] ?? 0) === 0) {
        return $lead . $once . ' Data they only read can be built once.';
    }
    return $lead . pick([
        'laravel' => 'If the rows only check input rules, run them against Validator::make() without an HTTP request or database per row, '
            . 'and keep one functional test of the endpoint. ',
        'symfony' => 'If the rows only check input rules, run them against ValidatorInterface without a kernel boot or database per row, '
            . 'and keep one functional test of the endpoint. ',
        'generic' => 'If the rows only check input rules, validate them without a request or database per row, and keep one '
            . 'functional test of the endpoint. ',
    ], $f['framework']) . $once;
}

/** A cascade that mostly flushes gains little from creating fewer related objects.
 * @param array<string, mixed> $f
 */
function cascadeAdvice(array $f): string
{
    if (2 * ($f['nested_scan_ns'] ?? 0) >= $f['exposed_ns']) {
        return 'Most of this time is Doctrine flush scans inside these builds; growing_managed_set or the managed layer shows them. ' . pick([
            'foundry' => "Flush once for the whole set: wrap the builds in Foundry's flush_after().",
            'generic' => 'Flush once after the builds instead of once per object.',
        ], $f['framework']);
    }
    if (($f['scope'] ?? null) === 'child') {
        $built = "{$f['factory']} is built for other factories in {$f['cases']} cases across {$f['files']} files.";
        return "$built Unless the test needs separate ones, " . pick([
            'laravel' => 'create it once per test and share it with recycle(), or pass it with for() to the factories that need it.',
            'foundry' => 'create it once and pass it to the factories that need it as an attribute, or build it in a Story.',
            'generic' => 'create it once and pass it to the factories that need it.',
        ], $f['framework']);
    }
    return pick([
        'laravel' => "Each {$f['factory']} build also creates its related models. Pass shared parents with for() or recycle(), or create them once per test.",
        'foundry' => "Each {$f['factory']} build also creates related objects. Pass already created objects as attributes, or build the shared part once in a Story.",
        'generic' => "Each {$f['factory']} build also creates related records. Create the shared ones once and pass them in.",
    ], $f['framework']);
}

/** Data built once must survive the per-test rollback of dama/doctrine-test-bundle, which Symfony suites often use. */
function worldAdvice(string $framework): string
{
    $once = static fn(string $kept): string => "If they only read it, build it once: with dama/doctrine-test-bundle, $kept "
        . '(data from setUpBeforeClass() escapes its rollback and leaks into other classes); without it, in setUpBeforeClass() '
        . 'if nothing resets the database between tests.';
    return pick([
        'laravel' => 'If they only read it, seed it once: with RefreshDatabase, protected bool $seed = true seeds during the one-time migration.',
        'foundry' => $once('as a Foundry Story in global_state'),
        'symfony' => $once('in the test bootstrap, before the first test'),
        'generic' => 'If they only read it, build it once in setUpBeforeClass().',
    ], $framework);
}

/**
 * Schema work in setUp() or tearDown() is a reset the test chooses; in the body, the code under test does it.
 * A rolled-back transaction can stand in for truncation, never for CREATE, ALTER or DROP: on MySQL and MariaDB
 * each of them commits, which also ends a transaction already open, such as DAMA's.
 * @param array<string, mixed> $f
 */
function resetAdvice(array $f): string
{
    if ($f['scope'] === 'body') {
        return 'The test body changes the schema or truncates tables, and no rolled-back '
            . 'transaction undoes that: MySQL and MariaDB commit at each such statement. Where tests only need the '
            . 'resulting schema, create it once before them.';
    }
    if (!empty($f['has_subprocesses'])) {
        return 'Tables are rebuilt or truncated, and child processes may need committed data: a rolled-back transaction '
            . 'would hide it from them. Narrow the cleanup to the tables the test writes.';
    }
    // The statements ran through DAMA's connection, so it is installed and they bypass its transaction.
    $dama = in_array('dama/doctrine-test-bundle', $f['packages'] ?? [], true);
    // Without the counts, as in a shard from an older report, do not assume only data is reset.
    if (!isset($f['truncate_ops']) || ($f['ddl_ops'] ?? 0) > 0) {
        return 'Tests change the schema in setUp() or tearDown() (CREATE, ALTER or DROP). Create the schema once before the '
            . 'tests, then roll back each test\'s data changes'
            . ($f['framework'] === 'laravel' ? ' (RefreshDatabase does both: it migrates once per process)' : '')
            . '. On MySQL and MariaDB a transaction cannot stand in for the schema changes themselves: each one commits'
            . ($dama ? ', ending the transaction dama/doctrine-test-bundle opened for the test.' : '.');
    }
    return pick([
        'laravel' => 'Tests truncate tables. RefreshDatabase migrates once per process and rolls back a transaction after each '
            . 'test; DatabaseTruncation and TRUNCATE in setUp() redo the work every test.',
        'symfony' => $dama
            ? 'Tests truncate tables although dama/doctrine-test-bundle already rolls back each test. Check whether each test '
                . 'needs the statements at this site; on MySQL and MariaDB, TRUNCATE also commits its transaction.'
            : 'Tests truncate tables. Rolling back a transaction per test instead (dama/doctrine-test-bundle does it for '
                . "Doctrine) makes the truncation unnecessary; keep TRUNCATE out of that transaction, since MySQL and MariaDB "
                . "commit at it. Foundry's ResetDatabase resets the schema only once.",
        'doctrine' => 'Tests truncate tables. Create the schema once, then wrap each test in a transaction instead '
            . '(beginTransaction() in setUp(), rollBack() in tearDown()) where the code under test allows it.',
        'generic' => 'Tests truncate tables. Roll back a transaction per test instead, where the code under test allows it.',
    ], $f['framework']);
}

/**
 * What the reset statements themselves cost: TRUNCATE rebuilds a table whatever
 * it holds, and slow statements on average point at the server's durability.
 * @param array<string, mixed> $f
 */
function resetCost(array $f): string
{
    $ddl = $f['ddl_ops'] ?? 0;
    $truncates = $f['truncate_ops'] ?? 0;
    $cost = '';
    if ($ddl === 0 && $truncates > 0) {
        $cost .= ' On MySQL, MariaDB and PostgreSQL, TRUNCATE rebuilds a table even when it is empty: on small tables, '
            . 'DELETE, or skipping the tables that are already empty, is much cheaper.';
    }
    if ($ddl + $truncates > 0 && $f['exposed_ns'] / ($ddl + $truncates) >= SLOW_RESET_STATEMENT_NS) {
        $cost .= ' ' . DURABILITY;
    }
    return $cost;
}

/** Whether code asked for at least half of a finding's garbage collection.
 * @param array<string, mixed> $f
 */
function mostlyRequestedGc(array $f): bool
{
    return $f['kind'] !== 'explicit_gc' && 2 * ($f['explicit_gc_ns'] ?? 0) >= $f['exposed_ns'];
}

/** @param array<string, mixed> $f */
function requestedGcAdvice(array $f): string
{
    return 'Code asks for most of these collections with gc_collect_cycles()' . (2 * ($f['nested_explicit_gc_ns'] ?? 0) >= $f['explicit_gc_ns']
        ? ': see the explicit_gc findings.'
        : ', from many places: each one takes too little to be listed, or a test has more than Dawdle tells apart. '
            . 'Search the tests and their packages for gc_collect_cycles().');
}

/**
 * A collection that code asks for says nothing about memory: it runs whether there is garbage or not.
 * @param array<string, mixed> $f
 */
function explicitGcAdvice(array $f): string
{
    $cost = sprintf('Code asks PHP to collect garbage here with gc_collect_cycles(): %s, %.1f ms on average. That is not a sign of leaked memory. ',
        quantity($f['calls'], 'call'), $f['exposed_ns'] / $f['calls'] / 1e6);
    return $cost . match (true) {
        ($f['packages'] ?? []) === ['symfony/framework-bundle'] => 'Symfony does it on purpose each time a test shuts its kernel down, so that services '
            . 'in reference cycles are destroyed then. Symfony 8.2 and later only do it when enough garbage may have piled up. In any version, tests '
            . 'that need no container can extend PHPUnit\Framework\TestCase instead of KernelTestCase.',
        isset($f['packages']) => "{$f['packages'][0]} decides when: check whether a newer version or one of its options does it less often.",
        default => 'If a test checks what gets destroyed, keep it. If it runs for every test, check which ones need it.',
    };
}

/** @param array<string, mixed> $f */
function sleepAdvice(array $f): string
{
    $package = responsiblePackage($f['packages'] ?? []);
    $inside = $package !== null ? " inside $package" : '';
    // A clock can only be faked where the sleep itself is called.
    $clock = match ($f['packages'][0] ?? null) {
        'laravel/framework' => 'laravel',
        'symfony/clock' => 'symfony',
        null => $f['framework'],
        default => null,
    };
    return match (true) {
        $f['pattern'] === 'http_retry' => "A client library backs off between failing HTTP attempts$inside. Find the failing "
            . 'request (an unreachable host, missing credentials or a cloud metadata lookup) and configure or fake it for tests.',
        ($f['spawns_in_case'] ?? 0) > 0 && $f['pattern'] === 'polling' => 'The case starts '
            . ($f['spawns_in_case'] === 1 ? 'a child process' : "up to {$f['spawns_in_case']} child processes") . ' and polls: '
            . 'if it waits for them, the wait lasts as long as they run. Profile what they do, or start fewer.',
        $f['pattern'] === 'polling' => 'The case waits in a loop for something to happen. Wait on the condition itself, or '
            . 'shorten the interval in tests; a fake clock can break the wait.',
        $clock === null => "The sleep runs$inside. Find the option that makes it wait (a retry, timeout or back-off) "
            . 'and turn it down for tests.',
        default => pick([
            'laravel' => 'Call the delay through Illuminate\Support\Sleep and use Sleep::fake() in the test, so it does not wait.',
            'symfony' => 'Sleep through an injected Symfony\Component\Clock\ClockInterface; with MockClock in tests, sleep() returns at once.',
            'generic' => 'Make the delay injectable (a clock or a sleeper service) and skip it in tests.',
        ], $clock),
    };
}

/**
 * The package to configure: the innermost one that is not only carrying
 * HTTP for another, since retry delays and transfers happen in the transport.
 * @param list<string> $packages Innermost first.
 */
function responsiblePackage(array $packages): ?string
{
    return array_values(array_diff($packages, TRANSPORTS))[0] ?? $packages[0] ?? null;
}

/** @param array<string, mixed> $f */
function httpAdvice(array $f): string
{
    $client = responsiblePackage($f['packages'] ?? []);
    $retries = 2 * ($f['retry_sleep_ns'] ?? 0) >= $f['exposed_ns'] ? 'Mostly back-off between failing attempts: find why the requests fail first. ' : '';
    return $retries . match (true) {
        $client === 'laravel/framework' => 'Fake the transport with Http::fake(), and call Http::preventStrayRequests() to catch the rest.',
        $client === 'symfony/http-client' => 'Use MockHttpClient in the test environment (framework.http_client.mock_response_factory).',
        in_array($client, TRANSPORTS, true) => 'Give the client a Guzzle MockHandler in tests.',
        $client === null => 'The test makes live HTTP requests. Stub the transport in the test environment.',
        default => "The requests start inside $client. Configure or replace that client for tests.",
    };
}

/** @param array<string, mixed> $f */
function readsAdvice(array $f): string
{
    if ($f['scope'] === 'factory') {
        return 'Factories repeat the same SELECT. ' . pick([
            'laravel' => 'Pass existing models with for() or recycle() instead of building or looking up each parent.',
            'foundry' => 'Create shared objects once and pass them to the factories, or build them in a Story.',
            'generic' => 'Build shared rows once and pass them in.',
        ], $f['framework']);
    }
    $where = $f['scope'] === 'request' ? 'one request' : 'one test body';
    // Statements match by their text: a prepared one is the same whatever values it binds.
    $peak = "The same SELECT is prepared or sent up to {$f['peak_select_count']} times in $where, maybe with different values. ";
    if ($f['scope'] === 'body' && !empty($f['polling_cases'])) {
        return $peak . 'Polling sleeps also occur in the affected tests. Check whether the reads wait for a state change '
            . 'before batching them; a readiness signal may replace the loop.';
    }
    return $peak . 'If the values change, load the rows in one query; if they repeat and nothing changes the result in between, reuse the first one.' . pick([
        'laravel' => ' If it loads a relation, eager load it with with() or load(); Model::preventLazyLoading() in tests finds lazy loads.',
        'doctrine' => ' If it loads an association, fetch it with a join (JOIN FETCH, addSelect).',
        'generic' => '',
    ], $f['framework']) . ($f['scope'] === 'body' ? ' A loop in the test itself can repeat them on purpose.' : '');
}

/** @param list<string> $collectors */
function profilerAdvice(array $collectors, bool $minority): string
{
    $steps = [];
    if (in_array('SymfonyProfiler', $collectors, true)) {
        $steps[] = $minority
            ? 'Symfony collection was observed in a minority of cases. Check for explicit $client->enableProfiler() calls '
                . 'and keep them where tests read the profile.'
            : 'If the profiler collects for every test, set framework.profiler.collect: false under when@test; '
                . 'tests that read it call $client->enableProfiler().';
    }
    if (in_array('DoctrineDebug', $collectors, true)) {
        $steps[] = "Before setting doctrine.dbal.profiling: false under when@test, check that no test reads getCollector('db'): "
            . 'with profiling off it records no queries, so query-budget assertions would pass without checking anything.';
    }
    if (in_array('DoctrineLogger', $collectors, true)) {
        $steps[] = 'Turn off DBAL logging for tests (doctrine.dbal.logging: false under when@test).';
    }
    if (in_array('LaravelQueryLog', $collectors, true)) {
        $steps[] = 'The query log is on: leave DB::enableQueryLog() out of tests that do not read it.';
    }
    return 'Debug collection runs during tests. ' . implode(' ', $steps);
}

/**
 * A cold cache builds a kernel's container once; builds beyond that mean the
 * cached one was invalidated or not found, which warming the cache does not fix.
 */
function containerHint(int $builds, int $ns): string
{
    $s = $ns / 1e9;
    return match (true) {
        $builds === 0 => sprintf('Containers were compiled during the cases (%.3f s), with no kernel container build '
            . 'recorded. Check for tests that compile a ContainerBuilder themselves.', $s),
        $builds === 1 => sprintf('Symfony built the kernel container once during the cases (%.3f s): the test cache was '
            . 'cold. Warm it before the run (bin/console cache:warmup --env=test).', $s),
        default => sprintf('Symfony built the kernel container %d times during the cases (%.3f s). A cold cache builds once '
            . 'per environment, debug setting and cache directory; more builds mean the cached container is invalidated or '
            . 'not reused between boots, and cache:warmup does not stop that. Check first: in debug mode (kernel.debug), a '
            . 'change to any file the container tracks, such as a test writing into src/ or config/, invalidates it; a '
            . 'kernel.cache_dir or environment that changes between boots builds a new one; and so can a tool that writes, '
            . 'touches or rewrites tracked files during the run.', $builds, $s),
    };
}

/**
 * Laravel boot: config and routes that load from their files again after a
 * process's first boot are the part a per-process cache removes. The caching
 * traits lead only when that part is a material share of the boot.
 * @param array<string, mixed> $events
 * @param ?string $project The profiled project's directory, to leave out traits its Laravel lacks.
 */
function laravelBootHint(array $events, int $bootNs, ?string $project): string
{
    $boot = 'Laravel creates and boots the application for every test.';
    $providers = 'Start with what service providers do in register() and boot().';
    $rest = 'Tests that need no container can extend PHPUnit\Framework\TestCase.';
    $reloads = array_filter(['config' => 'ConfigReload', 'routes' => 'RouteReload'],
        static fn(string $event): bool => ($events[$event]['calls'] ?? 0) > 0);
    if (!$reloads) {
        return "$boot $providers $rest";
    }
    $ns = array_sum(array_map(static fn(string $event): int => $events[$event]['inclusive_ns'], $reloads));
    $reload = sprintf('It loads %s from files again at later boots (%.3f s).', implode(' and ', array_keys($reloads)), $ns / 1e9);
    $traits = array_intersect_key(['config' => 'WithCachedConfig', 'routes' => 'WithCachedRoutes'], $reloads);
    $laravel = $project !== null ? "$project/vendor/laravel/framework" : null;
    $installed = $laravel !== null && is_dir($laravel);
    if ($installed) {
        $traits = array_filter($traits, static fn(string $trait): bool
            => is_file("$laravel/src/Illuminate/Foundation/Testing/$trait.php"));
    }
    if ($traits) {
        $one = count($traits) === 1;
        $tip = sprintf('the %s testing %s %s once per process.', implode(' and ', $traits), $one ? 'trait loads' : 'traits load',
            implode(' and ', array_keys($traits)));
        $reload .= $installed ? ' ' . ucfirst($tip) : sprintf(' If your Laravel version has %s, %s', $one ? 'it' : 'them', $tip);
    }
    if ($traits && $ns >= MATERIAL_RELOAD_SHARE * $bootNs && $ns >= MATERIAL_RELOAD_NS) {
        return "$boot $reload Also check what service providers do in register() and boot(). $rest";
    }
    return "$boot $providers $reload $rest";
}

/**
 * A located call without a diagnosis, or a layer no finding explains.
 * @param array<string, mixed> $f
 * @param array<string, mixed> $events
 * @param ?string $project The profiled project's directory; null when unknown.
 * @param bool $isolated Few cases ran in each test process.
 */
function hotspotAdvice(array $f, array $events, ?string $project = null, bool $isolated = false): string
{
    $layer = $f['layer'];
    if (mostlyRequestedGc($f)) {
        return requestedGcAdvice($f);
    }
    if (isset($f['top_files'])) {
        $migrating = $events['DatabaseMigrations']['calls'] ?? 0;
        $truncating = $events['DatabaseTruncation']['calls'] ?? 0;
        $fresh = $events['MigrateFresh']['calls'] ?? 0;
        // Laravel already loads a schema dump when it migrates: schema:dump has nothing left to shorten.
        $dumped = ($events['SchemaLoad']['calls'] ?? 0) > 0;
        $compiling = ($events['Compile']['inclusive_ns'] ?? 0) + ($events['BuildContainer']['inclusive_ns'] ?? 0);
        $collections = $events['GC']['calls'] ?? 0;
        $kernels = $events['InitContainer']['calls'] ?? $events['Kernel']['calls'] ?? 0;
        $hint = match (true) {
            $layer === 'database_reset' && $migrating > 0 => "$migrating case(s) use DatabaseMigrations, which runs every migration "
                . 'before each test. RefreshDatabase migrates once per process and rolls back each test'
                . ($dumped ? '.' : '; php artisan schema:dump also shortens migrations.'),
            // A transaction cannot stand in for truncation when tests read committed data from another connection or rely on restarted ids.
            $layer === 'database_reset' && $truncating > 0 => "DatabaseTruncation ran $truncating time(s), once before each test "
                . 'that uses it: it truncates every table, and seeds again when $seed is set. RefreshDatabase or DatabaseTransactions '
                . 'roll back a transaction instead, but only suit tests that need no data committed for other connections or '
                . 'processes and no ids restarting after TRUNCATE (AUTO_INCREMENT): check both before switching.',
            $layer === 'database_reset' && $fresh > 0 => "Laravel rebuilt the database $fresh time(s) with migrate:fresh, which "
                . 'drops every table and migrates again. Once per process or worker is expected: check what makes one '
                . 'rebuild more often' . ($dumped ? '.' : '; php artisan schema:dump shortens each rebuild.'),
            $layer === 'database_reset' && array_intersect_key($events, array_flip(LARAVEL_RESETS)) !== [] => 'Laravel resets the '
                . 'database here. Check how often migrations run' . ($dumped ? '.' : '; php artisan schema:dump shortens them.'),
            $layer === 'database_reset' => doctrineResetHint($events),
            $layer === 'kernel' && $compiling > 0 => containerHint($events['BuildContainer']['calls'] ?? 0, $compiling),
            $layer === 'laravel_app' => laravelBootHint($events, $f['exposed_ns'], $project),
            $layer === 'autoload' && $isolated => 'Classes load and compile again in each test process, and each one runs only one '
                . "or two cases on average (process isolation, or a worker per case): OPcache's memory starts empty in each. "
                . 'Keep compiled code on disk across processes with opcache.enable_cli=1 and opcache.file_cache set to a '
                . 'directory, with opcache.validate_timestamps on if tests write PHP files. An authoritative classmap only '
                . 'shortens finding the files.',
            $layer === 'gc' && $collections > 0 && 2 * $kernels >= $collections => 'Symfony starts a kernel at least once for '
                . 'every two cycle collections: many of them can follow a kernel shutdown (ensureKernelShutdown() between '
                . 'tests), which releases a whole container. Boot the kernel only in tests that need it; do not disable GC.',
            default => LAYER_HINTS[$layer] ?? FAMILY_HINTS[LAYER_FAMILIES[$layer] ?? ''] ?? 'Start with the top file and its slowest cases.',
        };
        if ($layer === 'database_reset' && $f['exposed_ns'] >= DURABLE_RESET_NS) {
            $hint .= ' ' . DURABILITY;
        }
        return 'No specific cause found. ' . $hint;
    }
    return nestedSleep($f, 'these calls') . match ($layer) {
        'redis' => 'Prefer an isolated key prefix and targeted deletes over FLUSHDB or KEYS, and check round trips at the site.',
        'crypto_kdf' => 'Keys are generated or derived at the site. Use precomputed test keys or cheaper parameters in tests.',
        'mailer' => pick([
            'laravel' => 'Messages are built and sent here. If the tests do not check them, Mail::fake() skips both.',
            'symfony' => 'Messages are built and sent here. If delivery is not under test, set MAILER_DSN=null://null in .env.test; '
                . 'with a null transport already set, the time is in building the messages.',
            'generic' => 'Messages are built and sent here. If delivery is not under test, use a null transport in tests.',
        ], $f['framework']),
        'blade' => 'Views render here, usually for a response the test requests. Start with the views of the slowest example.',
        'bus' => 'Jobs dispatched here run inline, so the test waits for their work. Start with the job of the slowest example; '
            . 'Bus::fake() or Queue::fake() only suits tests that do not check what the job does.',
        'filesystem_scan' => isset($f['site'])
            ? 'Directories are scanned here. Build the file list once per suite instead of per test.'
            : 'No application caller was found. Check for repeated framework boots, cache invalidation or bundle discovery on each request.',
        'process' => match (true) {
            !array_sum(array_column($f['examples'] ?? [], 'spawns')) => 'The case waits here without starting a child process: for one started '
                . 'earlier, a socket or another stream. Check what the wait is for.',
            in_array('laravel/framework', $f['packages'] ?? [], true) => 'The case starts or waits for a command. If the command is not under '
                . 'test, use Process::fake().',
            default => 'The case starts or waits for a child process. Reuse a long-lived process, or replace the command in tests.',
        },
        default => 'Start with the site and the slowest example.',
    };
}

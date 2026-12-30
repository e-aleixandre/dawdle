/* Which calls are observed and as what. Zend asks once per function and
 * caches the answer, negative ones included, so only known functions get a
 * begin/end pair and every other call runs at full speed. */
#ifdef HAVE_CONFIG_H
#include "config.h"
#endif
#include "probe.h"
#include "Zend/zend_attributes.h"
#include <ctype.h>

#define BEGIN(x)                                                                                             \
    static void begin_##x(zend_execute_data *e)                                                              \
    {                                                                                                        \
        probe_enter(x, e);                                                                                   \
    }
GROUPS(BEGIN)
#undef BEGIN
#define BEGIN_REF(x) begin_##x,
/* A begin handler only receives the frame, so each group needs its own. */
static const zend_observer_fcall_begin_handler group_begin[GROUP_COUNT] = {GROUPS(BEGIN_REF)};
#undef BEGIN_REF

/* Run the hook only from PHPUnit's own dispatch: a test can also call its
 * hook methods by hand. Newer PHPUnit dispatches via ReflectionMethod::invoke. */
static void test_hook(zend_execute_data *e)
{
    zend_execute_data *caller = e->prev_execute_data;
    if (caller && caller->func && caller->func->type == ZEND_INTERNAL_FUNCTION)
        caller = caller->prev_execute_data;
    if (!caller || !caller->func || !caller->func->common.scope || !caller->func->common.function_name)
        return;
    zend_class_entry *ce = caller->func->common.scope;
    zend_string *invoker = caller->func->common.function_name;
    if (!(zend_string_equals_literal(ce->name, "PHPUnit\\Framework\\TestCase") &&
          zend_string_equals_literal(invoker, "invokeHookMethods")) &&
        !(zend_string_equals_literal(ce->name, "PHPUnit\\Framework\\TestCase\\HookMethodInvoker") &&
          zend_string_equals_literal(invoker, "invokeMethodLevel")))
        return;
    zend_execute_data *phase = caller->prev_execute_data;
    if (!phase || !phase->func || phase->func->common.scope != ce || !phase->func->common.function_name)
        return;
    zend_string *name = phase->func->common.function_name;
    if (zend_string_equals_literal(name, "invokeBeforeTestHookMethods") ||
        zend_string_equals_literal(name, "invokeBeforeTest"))
        probe_enter(Setup, e);
    else if (zend_string_equals_literal(name, "invokeAfterTestHookMethods") ||
             zend_string_equals_literal(name, "invokeAfterTest"))
        probe_enter(Teardown, e);
}

/* Pairs with begin handlers that may decline to open a frame. */
static void conditional_end(zend_execute_data *e, zval *value)
{
    if (!probe_case.running || probe_top_frame(e))
        probe_leave(e, value);
}

/* The application's own setUp and tearDown hooks: the phase methods still
 * open their phase, and every hook also times itself (see evidence_hook). */
static void hook_begin(zend_execute_data *e)
{
    probe_hook(e, HOOK_OWN);
}

static void hook_end(zend_execute_data *e, zval *value)
{
    (void)value;
    probe_hook(e, HOOK_END);
}

static void setup_hook(zend_execute_data *e)
{
    probe_enter(Setup, e);
    probe_hook(e, HOOK_OWN);
}

static void teardown_hook(zend_execute_data *e)
{
    probe_enter(Teardown, e);
    probe_hook(e, HOOK_OWN);
}

static void phase_hook_end(zend_execute_data *e, zval *value)
{
    probe_hook(e, HOOK_END);
    probe_leave(e, value);
}

static void closure_hook(zend_execute_data *e)
{
    probe_hook(e, HOOK_CLOSURE);
}

/* A framework's setUp or tearDown, such as Laravel's: what it does on its own is not the subclass's hook. */
static void framework_setup(zend_execute_data *e)
{
    probe_enter(Setup, e);
    probe_hook(e, HOOK_FRAMEWORK);
}

static void framework_teardown(zend_execute_data *e)
{
    probe_enter(Teardown, e);
    probe_hook(e, HOOK_FRAMEWORK);
}

static void framework_attribute(zend_execute_data *e)
{
    test_hook(e);
    probe_hook(e, HOOK_FRAMEWORK);
}

static void attribute_hook(zend_execute_data *e)
{
    test_hook(e);
    probe_hook(e, HOOK_OWN);
}

static void attribute_hook_end(zend_execute_data *e, zval *value)
{
    probe_hook(e, HOOK_END);
    conditional_end(e, value);
}

static void isolation_parent(zend_execute_data *e)
{
    (void)e;
    probe_park_case();
}

/* stream_select() waits on child pipes, sockets or HTTP responses. Only
 * streams that PHP's http and https wrappers opened are known to be HTTP. */
static int only_http_streams(zend_execute_data *e)
{
    int found = 0;
    for (uint32_t i = 1; i <= 3 && i <= ZEND_CALL_NUM_ARGS(e); i++) {
        zval *streams = ZEND_CALL_ARG(e, i), *z;
        ZVAL_DEREF(streams);
        if (Z_TYPE_P(streams) != IS_ARRAY)
            continue;
        ZEND_HASH_FOREACH_VAL(Z_ARRVAL_P(streams), z)
        {
            ZVAL_DEREF(z);
            const php_stream *s = Z_TYPE_P(z) == IS_RESOURCE
                                      ? zend_fetch_resource2(Z_RES_P(z), NULL, php_file_le_stream(), php_file_le_pstream())
                                      : NULL;
            if (!s || !s->wrapper || strcmp(s->wrapper->wops->label, "http"))
                return 0;
            found = 1;
        }
        ZEND_HASH_FOREACH_END();
    }
    return found;
}

static void stream_select(zend_execute_data *e)
{
    probe_enter(only_http_streams(e) ? HttpWait : Poll, e);
}

/* Synchronous commands launch a child but retain their historical Wait timing. */
static void command(zend_execute_data *e)
{
    probe_count_command();
    probe_enter(Wait, e);
}

/* Both methods run even with collection disabled. The flag can change during
 * the call, so pair the end with the actual frame rather than rereading it. */
static void collector_begin(zend_execute_data *e)
{
    if (!probe_timing())
        return;
    int laravel = zend_string_equals_literal(e->func->common.function_name, "logQuery");
    zval *flag = declared_property(e, laravel ? "loggingQueries" : "enabled");
    if (flag && Z_TYPE_P(flag) == IS_TRUE)
        probe_enter(laravel ? LaravelQueryLog : SymfonyProfiler, e);
}

/* Dispatch happens even with logging off. Do not charge its listeners to the log. */
static void query_event(zend_execute_data *e)
{
    if (probe_timing() && probe_case.time.active[LaravelQueryLog])
        probe_enter(QueryEvent, e);
}

static void entity(zend_execute_data *e)
{
    if (probe_timing())
        probe_enter(evidence_scan_visit(e), e);
}

static void hashing(zend_execute_data *e)
{
    if (probe_timing())
        probe_enter(evidence_hashing_group(e), e);
}

/* ORM 2.20 calls loadById both for ordinary finds and from proxy initializers.
 * Zend caches the observer per function, so inspect the caller on each call. */
static int proxy_load(zend_execute_data *e)
{
    zend_execute_data *p = e->prev_execute_data;
    return p && p->func && p->func->common.scope &&
           zend_string_equals_literal(p->func->common.scope->name, "Doctrine\\ORM\\Proxy\\ProxyFactory");
}

static void proxy_begin(zend_execute_data *e)
{
    if (proxy_load(e))
        probe_enter(DoctrineLazyLoad, e);
}

static void proxy_end(zend_execute_data *e, zval *value)
{
    if (proxy_load(e))
        probe_leave(e, value);
}

/* A framework's own directory scans while it boots (config files, discovery,
 * container resources) are boot work, not scans the application chose. */
static void scan_begin(zend_execute_data *e)
{
    if (!evidence_boot_work(e))
        probe_enter(FilesystemScan, e);
}

/* Laravel loads config and routes from their files unless they are cached.
 * The first application a process bootstraps always loads them; loading them
 * again in a later bootstrap is what a per-process cache would avoid. */
static unsigned bootstraps;

static void bootstrap_begin(zend_execute_data *e)
{
    ++bootstraps;
    probe_enter(AppBootstrap, e);
}

/* first: the bootstrap during which this process first loaded these files (the
 * first one when that load came before any), 0 until then. */
static void reload_begin(zend_execute_data *e, unsigned *first, int group)
{
    if (!*first)
        *first = bootstraps ? bootstraps : 1;
    if (bootstraps > *first)
        probe_enter(group, e);
}

static void config_begin(zend_execute_data *e)
{
    static unsigned first;
    reload_begin(e, &first, ConfigReload);
}

static void routes_begin(zend_execute_data *e)
{
    static unsigned first;
    reload_begin(e, &first, RouteReload);
}

/* new mysqli() without arguments only initializes the object, as mysqli_init()
 * does: a later real_connect() is the connection. */
static int mysqli_init_only(const zend_execute_data *e)
{
    const zend_class_entry *ce = e->func->common.scope;
    return ce && !ZEND_CALL_NUM_ARGS(e) && zend_string_equals_literal(ce->name, "mysqli") &&
           zend_string_equals_literal(e->func->common.function_name, "__construct");
}

static void connect_begin(zend_execute_data *e)
{
    if (!mysqli_init_only(e))
        probe_enter(Connect, e);
}

/* A connection that opened names its driver in the report. Without
 * exceptions, mysqli_connect() and real_connect() return false on failure. */
static void connect_end(zend_execute_data *e, zval *value)
{
    if (mysqli_init_only(e))
        return;
    if (!EG(exception) && !(value && Z_TYPE_P(value) == IS_FALSE))
        evidence_driver(e);
    probe_leave(e, value);
}

static void prepare_end(zend_execute_data *e, zval *value)
{
    evidence_statement(e, value);
    probe_leave(e, value);
}

/* A mysqli statement created without a prepare we time: only remember what it holds. */
static void statement_end(zend_execute_data *e, zval *value)
{
    evidence_statement(e, value);
}

/* new mysqli_stmt($link, $sql) prepares $sql as mysqli::prepare() does;
 * without SQL it only initializes the statement, as stmt_init() does. */
static int stmt_construct_prepares(const zend_execute_data *e)
{
    return ZEND_CALL_NUM_ARGS(e) >= 2 && Z_TYPE_P(ZEND_CALL_ARG(e, 2)) != IS_NULL;
}

static void stmt_construct_begin(zend_execute_data *e)
{
    if (stmt_construct_prepares(e))
        probe_enter(Prepare, e);
}

static void stmt_construct_end(zend_execute_data *e, zval *value)
{
    if (stmt_construct_prepares(e))
        prepare_end(e, value);
    else
        statement_end(e, value);
}

enum {
    SCOPE_PREFIX = 1,      /* scope is a namespace or class-name prefix */
    NAME_PREFIX = 2,       /* name is a method or function name prefix */
    NOT_MAGIC = 4,         /* any method except those starting with '_' */
    INTERNAL_CLASS = 8,    /* the scope is declared by an extension */
    INTERNAL_FUNCTION = 16 /* the function is declared by an extension */
};

/* Begin/end pairs beyond a plain group frame, numbered after the groups. */
enum special {
    RUN = GROUP_COUNT, ISOLATION_PARENT, COMMAND, HASHING, ENTITY, PROXY_LOAD, QUERY_EVENT, COLLECTOR,
    SCAN, STREAM_SELECT, BOOTSTRAP, CONFIG_FILES, ROUTE_FILES, CONNECT, PREPARE_STATEMENT, NEW_STATEMENT, STMT_CONSTRUCT
};
static const zend_observer_fcall_handlers specials[] = {
    [RUN - GROUP_COUNT] = {probe_run, probe_leave},
    [ISOLATION_PARENT - GROUP_COUNT] = {isolation_parent, NULL},
    [COMMAND - GROUP_COUNT] = {command, probe_leave},
    [HASHING - GROUP_COUNT] = {hashing, probe_leave},
    [ENTITY - GROUP_COUNT] = {entity, probe_leave},
    [PROXY_LOAD - GROUP_COUNT] = {proxy_begin, proxy_end},
    [QUERY_EVENT - GROUP_COUNT] = {query_event, conditional_end},
    [COLLECTOR - GROUP_COUNT] = {collector_begin, conditional_end},
    [SCAN - GROUP_COUNT] = {scan_begin, conditional_end},
    [STREAM_SELECT - GROUP_COUNT] = {stream_select, probe_leave},
    [BOOTSTRAP - GROUP_COUNT] = {bootstrap_begin, probe_leave},
    [CONFIG_FILES - GROUP_COUNT] = {config_begin, conditional_end},
    [ROUTE_FILES - GROUP_COUNT] = {routes_begin, conditional_end},
    [CONNECT - GROUP_COUNT] = {connect_begin, connect_end},
    [PREPARE_STATEMENT - GROUP_COUNT] = {begin_Prepare, prepare_end},
    [NEW_STATEMENT - GROUP_COUNT] = {NULL, statement_end},
    [STMT_CONSTRUCT - GROUP_COUNT] = {stmt_construct_begin, stmt_construct_end},
};

struct rule {
    const char *scope; /* Declaring class; NULL in the function table. */
    const char *name;  /* NULL: every method of the scope. */
    unsigned flags;
    int observe; /* A group, or an enum special. */
};

/* Functions without a class. */
static const struct rule functions[] = {
    {NULL, "sleep", 0, Sleep},
    {NULL, "usleep", 0, Sleep},
    {NULL, "time_nanosleep", 0, Sleep},
    {NULL, "time_sleep_until", 0, Sleep},
    {NULL, "stream_select", INTERNAL_FUNCTION, STREAM_SELECT},
    {NULL, "proc_get_status", 0, Poll},
    {NULL, "curl_multi_select", INTERNAL_FUNCTION, HttpWait},
    {NULL, "proc_open", 0, Spawn},
    {NULL, "exec", 0, COMMAND},
    {NULL, "shell_exec", 0, COMMAND},
    {NULL, "system", 0, COMMAND},
    {NULL, "passthru", 0, COMMAND},
    {NULL, "proc_close", 0, Wait},
    {NULL, "pcntl_waitpid", 0, Wait},
    {NULL, "curl_exec", INTERNAL_FUNCTION, OutboundHttp},
    {NULL, "curl_multi_exec", INTERNAL_FUNCTION, OutboundHttp},
    {NULL, "openssl_pkey_new", INTERNAL_FUNCTION, CryptoKdf},
    {NULL, "hash_pbkdf2", INTERNAL_FUNCTION, CryptoKdf},
    {NULL, "sodium_crypto_pwhash", INTERNAL_FUNCTION, CryptoKdf},
    {NULL, "scandir", INTERNAL_FUNCTION, SCAN},
    {NULL, "glob", INTERNAL_FUNCTION, SCAN},
    {NULL, "password_hash", 0, HASHING},
    {NULL, "password_verify", 0, PasswordVerify},
    /* mysqli's procedural API, in the same groups as its methods. */
    {NULL, "mysqli_connect", INTERNAL_FUNCTION, CONNECT},
    {NULL, "mysqli_real_connect", INTERNAL_FUNCTION, CONNECT},
    {NULL, "mysqli_query", INTERNAL_FUNCTION, Direct},
    {NULL, "mysqli_real_query", INTERNAL_FUNCTION, Direct},
    {NULL, "mysqli_multi_query", INTERNAL_FUNCTION, Direct},
    {NULL, "mysqli_execute_query", INTERNAL_FUNCTION, Direct},
    {NULL, "mysqli_prepare", INTERNAL_FUNCTION, PREPARE_STATEMENT},
    {NULL, "mysqli_stmt_prepare", INTERNAL_FUNCTION, PREPARE_STATEMENT},
    {NULL, "mysqli_stmt_init", INTERNAL_FUNCTION, NEW_STATEMENT},
    {NULL, "mysqli_stmt_execute", INTERNAL_FUNCTION, Execute},
    {NULL, "mysqli_execute", INTERNAL_FUNCTION, Execute},
    /* Results: rows, results that multi_query and async queries leave for later, and their wait. */
    {NULL, "mysqli_stmt_fetch", INTERNAL_FUNCTION, Fetch},
    {NULL, "mysqli_stmt_get_result", INTERNAL_FUNCTION, Fetch},
    {NULL, "mysqli_stmt_store_result", INTERNAL_FUNCTION, Fetch},
    {NULL, "mysqli_fetch_assoc", INTERNAL_FUNCTION, Fetch},
    {NULL, "mysqli_fetch_row", INTERNAL_FUNCTION, Fetch},
    {NULL, "mysqli_fetch_array", INTERNAL_FUNCTION, Fetch},
    {NULL, "mysqli_fetch_object", INTERNAL_FUNCTION, Fetch},
    {NULL, "mysqli_fetch_all", INTERNAL_FUNCTION, Fetch},
    {NULL, "mysqli_fetch_column", INTERNAL_FUNCTION, Fetch},
    {NULL, "mysqli_store_result", INTERNAL_FUNCTION, Fetch},
    {NULL, "mysqli_use_result", INTERNAL_FUNCTION, Fetch},
    {NULL, "mysqli_next_result", INTERNAL_FUNCTION, Fetch},
    {NULL, "mysqli_reap_async_query", INTERNAL_FUNCTION, Fetch},
    {NULL, "mysqli_poll", INTERNAL_FUNCTION, Fetch},
    {NULL, "mysqli_begin_transaction", INTERNAL_FUNCTION, Transaction},
    {NULL, "mysqli_commit", INTERNAL_FUNCTION, Transaction},
    {NULL, "mysqli_rollback", INTERNAL_FUNCTION, Transaction},
    {NULL, "mysqli_savepoint", INTERNAL_FUNCTION, Transaction},
    {NULL, "mysqli_release_savepoint", INTERNAL_FUNCTION, Transaction},
};

/* Laravel testing traits keep their source file, but the scope is the consuming class. */
static const struct {
    const char *name, *file;
    int group;
} traits[] = {
    {"refreshDatabase", "/Foundation/Testing/LazilyRefreshDatabase.php", LazyRefresh},
    {"refreshDatabase", "/Foundation/Testing/RefreshDatabase.php", RefreshDatabase},
    {"baseRefreshDatabase", "/Foundation/Testing/RefreshDatabase.php", RefreshDatabase},
    {"truncateDatabaseTables", "/Foundation/Testing/DatabaseTruncation.php", DatabaseTruncation},
    {"runDatabaseMigrations", "/Foundation/Testing/DatabaseMigrations.php", DatabaseMigrations},
    {"call", "/Foundation/Testing/Concerns/MakesHttpRequests.php", Request},
    {"beginDatabaseTransaction", "/Foundation/Testing/DatabaseTransactions.php", DatabaseTransactions},
    {"beginDatabaseTransaction", "/Foundation/Testing/RefreshDatabase.php", DatabaseTransactions},
};

/* Methods by declaring class. The first matching row wins; rows of one
 * scope are grouped by library, and their order matters only within a scope
 * and its prefixes. */
static const struct rule methods[] = {
    /* PHPUnit */
    {"PHPUnit\\Framework\\SeparateProcessTestRunner", "run", 0, ISOLATION_PARENT},
    {"PHPUnit\\Framework\\TestRunner\\SeparateProcessTestRunner", "run", 0, ISOLATION_PARENT}, /* PHPUnit 13 */
    {"PHPUnit\\Framework\\TestRunner", "runInSeparateProcess", 0, ISOLATION_PARENT},
    {"PHPUnit\\Util\\PHP\\AbstractPhpProcess", "runTestJob", 0, ISOLATION_PARENT},
    {"PHPUnit\\Framework\\TestCase", "run", 0, RUN},
    {"PHPUnit\\Framework\\TestCase", "runTest", 0, Body},

    /* PDO */
    {"PDO", "prepare", 0, Prepare},
    {"PDO", "query", 0, Direct},
    {"PDO", "exec", 0, Direct},
    {"PDO", "commit", 0, Transaction},
    {"PDO", "rollBack", 0, Transaction},
    {"PDO", "beginTransaction", 0, Transaction},
    {"PDO", "__construct", 0, CONNECT},
    {"PDO", "connect", 0, CONNECT},
    {"PDOStatement", "execute", 0, Execute},
    {"PDOStatement", "fetch", NAME_PREFIX, Fetch},

    /* mysqli: its statements count in the same groups as PDO's. */
    {"mysqli", "__construct", INTERNAL_CLASS, CONNECT},
    {"mysqli", "connect", INTERNAL_CLASS, CONNECT},
    {"mysqli", "real_connect", INTERNAL_CLASS, CONNECT},
    {"mysqli", "query", INTERNAL_CLASS, Direct},
    {"mysqli", "real_query", INTERNAL_CLASS, Direct},
    {"mysqli", "multi_query", INTERNAL_CLASS, Direct},
    {"mysqli", "execute_query", INTERNAL_CLASS, Direct},
    {"mysqli", "prepare", INTERNAL_CLASS, PREPARE_STATEMENT},
    {"mysqli", "stmt_init", INTERNAL_CLASS, NEW_STATEMENT},
    {"mysqli", "store_result", INTERNAL_CLASS, Fetch},
    {"mysqli", "use_result", INTERNAL_CLASS, Fetch},
    {"mysqli", "next_result", INTERNAL_CLASS, Fetch},
    {"mysqli", "reap_async_query", INTERNAL_CLASS, Fetch},
    {"mysqli", "poll", INTERNAL_CLASS, Fetch},
    {"mysqli", "begin_transaction", INTERNAL_CLASS, Transaction},
    {"mysqli", "commit", INTERNAL_CLASS, Transaction},
    {"mysqli", "rollback", INTERNAL_CLASS, Transaction},
    {"mysqli", "savepoint", INTERNAL_CLASS, Transaction},
    {"mysqli", "release_savepoint", INTERNAL_CLASS, Transaction},
    {"mysqli_stmt", "__construct", INTERNAL_CLASS, STMT_CONSTRUCT},
    {"mysqli_stmt", "prepare", INTERNAL_CLASS, PREPARE_STATEMENT},
    {"mysqli_stmt", "execute", INTERNAL_CLASS, Execute},
    {"mysqli_stmt", "fetch", INTERNAL_CLASS, Fetch},
    {"mysqli_stmt", "get_result", INTERNAL_CLASS, Fetch},
    {"mysqli_stmt", "store_result", INTERNAL_CLASS, Fetch},
    {"mysqli_result", "fetch_assoc", INTERNAL_CLASS, Fetch},
    {"mysqli_result", "fetch_row", INTERNAL_CLASS, Fetch},
    {"mysqli_result", "fetch_array", INTERNAL_CLASS, Fetch},
    {"mysqli_result", "fetch_object", INTERNAL_CLASS, Fetch},
    {"mysqli_result", "fetch_all", INTERNAL_CLASS, Fetch},
    {"mysqli_result", "fetch_column", INTERNAL_CLASS, Fetch},

    /* Doctrine resets: they own the statements they run. */
    {"Doctrine\\ORM\\Tools\\SchemaTool", "createSchema", 0, SchemaTool},
    {"Doctrine\\ORM\\Tools\\SchemaTool", "dropSchema", 0, SchemaTool},
    {"Doctrine\\ORM\\Tools\\SchemaTool", "dropDatabase", 0, SchemaTool},
    {"Doctrine\\ORM\\Tools\\SchemaTool", "updateSchema", 0, SchemaTool},
    {"Doctrine\\Common\\DataFixtures\\Purger\\ORMPurger", "purge", 0, OrmPurge},
    {"Doctrine\\Migrations\\DbalMigrator", "migrate", 0, DoctrineMigrate},
    {"Doctrine\\Migrations\\Metadata\\Storage\\TableMetadataStorage", "ensureInitialized", 0, DoctrineMigrate},

    /* Doctrine. initialize() is also called for already hydrated JOIN FETCH results. */
    {"Doctrine\\ORM\\PersistentCollection", "doInitialize", 0, DoctrineLazyLoad},
    {"Doctrine\\ORM\\Persisters\\Entity\\BasicEntityPersister", "loadById", 0, PROXY_LOAD},
    {"Doctrine\\ORM\\UnitOfWork", "computeChangeSets", 0, Scan},
    {"Doctrine\\ORM\\UnitOfWork", "computeChangeSet", 0, ENTITY},
    {"Doctrine\\ORM\\UnitOfWork", "recomputeSingleEntityChangeSet", 0, Recompute},
    {"Doctrine\\ORM\\UnitOfWork", "createEntity", 0, Hydrate},
    {"Doctrine\\ORM\\UnitOfWork", "commit", 0, Write},
    {"Doctrine\\ORM\\EntityManager", "flush", 0, Flush},
    {"Doctrine\\ORM\\EntityManager", "persist", 0, Write},
    {"Doctrine\\ORM\\EntityManager", "remove", 0, Write},
    {"Doctrine\\ORM\\EntityManager", "clear", 0, Clear},
    {"Doctrine\\ORM\\EntityManager", "find", 0, Read},
    {"Doctrine\\ORM\\EntityManager", "refresh", 0, Read},
    {"Doctrine\\ORM\\Internal\\Hydration\\", "hydrateAll", SCOPE_PREFIX, Hydrate},
    {"Doctrine\\ORM\\Internal\\Hydration\\", "hydrateRowData", SCOPE_PREFIX, Hydrate},
    {"Doctrine\\", "loadMetadata", SCOPE_PREFIX, Metadata},
    {"Doctrine\\", "doLoadMetadata", SCOPE_PREFIX, Metadata},
    {"Doctrine\\", "getAllMetadata", SCOPE_PREFIX, Metadata},
    {"Doctrine\\", "getProxy", SCOPE_PREFIX, Metadata},
    {"Doctrine\\ORM\\", "execute", SCOPE_PREFIX, Read},
    {"Doctrine\\ORM\\", "load", SCOPE_PREFIX, Read},
    {"Doctrine\\ORM\\", "loadAll", SCOPE_PREFIX, Read},
    {"Doctrine\\ORM\\", "parse", SCOPE_PREFIX, Read},
    {"Doctrine\\ORM\\", "loadCollection", SCOPE_PREFIX, Read},
    {"Doctrine\\DBAL\\Logging\\Connection", "query", 0, DoctrineLogger},
    {"Doctrine\\DBAL\\Logging\\Connection", "exec", 0, DoctrineLogger},
    {"Doctrine\\DBAL\\Logging\\Statement", "execute", 0, DoctrineLogger},
    {"Doctrine\\DBAL\\", "executeQuery", SCOPE_PREFIX, DBAL},
    {"Doctrine\\DBAL\\", "executeStatement", SCOPE_PREFIX, DBAL},
    {"Doctrine\\DBAL\\", "execute", SCOPE_PREFIX, DBAL},
    {"Doctrine\\DBAL\\", "prepare", SCOPE_PREFIX, DBAL},
    {"Doctrine\\Common\\DataFixtures\\", NULL, SCOPE_PREFIX, DataFixtures},

    /* Fixture and factory libraries */
    {"Fidry\\AliceDataFixtures\\", NULL, SCOPE_PREFIX, Alice},
    {"Nelmio\\Alice\\", NULL, SCOPE_PREFIX, Alice},
    {"Hautelook\\AliceBundle\\", NULL, SCOPE_PREFIX, Alice},
    /* Foundry 2's resetters, behind both its ResetDatabase trait and attribute; global stories are fixtures. */
    {"Zenstruck\\Foundry\\ORM\\ResetDatabase\\", "resetBefore", SCOPE_PREFIX | NAME_PREFIX, FoundryReset},
    {"Zenstruck\\Foundry\\Mongo\\MongoSchemaResetter", "resetBefore", NAME_PREFIX, FoundryReset},
    {"Zenstruck\\Foundry\\", "create", SCOPE_PREFIX, Foundry},
    {"Zenstruck\\Foundry\\", "createOne", SCOPE_PREFIX, Foundry},
    {"Zenstruck\\Foundry\\", "createMany", SCOPE_PREFIX, Foundry},
    {"Zenstruck\\Foundry\\", "flushAfter", SCOPE_PREFIX, Foundry},
    {"Zenstruck\\Foundry\\", "save", SCOPE_PREFIX, Foundry},
    /* Magic formatters go through format(); the Generator's own methods delegate to Faker\Core. */
    {"Faker\\Generator", "format", 0, Faker},
    {"Faker\\Provider\\", NULL, SCOPE_PREFIX | NOT_MAGIC, Faker},
    {"Faker\\Core\\", NULL, SCOPE_PREFIX | NOT_MAGIC, Faker},

    /* Mocks */
    {"Mockery\\Container", "mock", 0, MockCreate},
    {"Mockery\\Container", "mockery_verify", 0, MockVerify},
    {"Mockery\\Expectation", "__construct", 0, MockExpect},
    {"Mockery\\Expectation", "verify", 0, MockCheck},
    {"Prophecy\\Prophet", "prophesize", 0, ProphecyCreate},
    {"Prophecy\\Prophet", "checkPredictions", 0, ProphecyVerify},
    {"Prophecy\\Prophecy\\MethodProphecy", "should", 0, ProphecyExpect},
    {"Prophecy\\Prophecy\\MethodProphecy", "shouldHave", 0, ProphecyExpect},

    /* Laravel */
    {"Illuminate\\Http\\Client\\PendingRequest", "send", 0, HttpClient},
    {"Illuminate\\Redis\\Connections\\Connection", "command", 0, Redis},
    {"Illuminate\\Mail\\Mailer", "sendSymfonyMessage", 0, Mailer},
    {"Illuminate\\View\\Engines\\CompilerEngine", "get", 0, Blade},
    {"Illuminate\\View\\Compilers\\BladeCompiler", "compile", 0, Blade},
    {"Illuminate\\View\\Compilers\\BladeCompiler", "compileString", 0, Blade},
    {"Illuminate\\View\\Compilers\\BladeCompiler", "render", 0, Blade},
    {"Illuminate\\Bus\\Dispatcher", "dispatchSync", 0, Bus},
    {"Illuminate\\Bus\\Dispatcher", "dispatchNow", 0, Bus},
    {"Illuminate\\Queue\\SyncQueue", "executeJob", 0, Bus},
    {"Illuminate\\", "refreshApplication", SCOPE_PREFIX, AppRefresh},
    {"Orchestra\\Testbench\\", "refreshApplication", SCOPE_PREFIX, AppRefresh},
    {"Laravel\\BrowserKitTesting\\", "refreshApplication", SCOPE_PREFIX, AppRefresh},
    {"Laravel\\BrowserKitTesting\\", "call", SCOPE_PREFIX, Request},
    {"Illuminate\\Foundation\\Application", "boot", 0, AppBoot},
    {"Illuminate\\Foundation\\Application", "bootstrapWith", 0, BOOTSTRAP},
    {"Illuminate\\Foundation\\Bootstrap\\LoadConfiguration", "loadConfigurationFiles", 0, CONFIG_FILES},
    {"Illuminate\\Foundation\\Support\\Providers\\RouteServiceProvider", "loadRoutes", 0, ROUTE_FILES},
    {"Illuminate\\Database\\Console\\Migrations\\FreshCommand", "handle", 0, MigrateFresh},
    {"Illuminate\\Database\\Console\\Migrations\\MigrateCommand", "handle", 0, Migrate},
    {"Illuminate\\Database\\Console\\Migrations\\RollbackCommand", "handle", 0, Rollback},
    {"Illuminate\\Database\\Schema\\", "load", SCOPE_PREFIX, SchemaLoad},
    {"Illuminate\\Database\\Connection", "run", 0, Connection},
    {"Illuminate\\Database\\Connection", "event", 0, QUERY_EVENT},
    {"Illuminate\\Database\\Connection", "logQuery", 0, COLLECTOR},
    {"Illuminate\\Database\\Eloquent\\Model", "save", 0, EloquentModel},
    {"Illuminate\\Database\\Eloquent\\Model", "delete", 0, EloquentModel},
    {"Illuminate\\Database\\Eloquent\\Model", "refresh", 0, EloquentModel},
    {"Illuminate\\Database\\Eloquent\\Model", "newFromBuilder", 0, EloquentModel},
    {"Illuminate\\Database\\Eloquent\\Model", "getRelationshipFromMethod", 0, LazyLoad},
    {"Illuminate\\Database\\Eloquent\\Builder", "get", 0, EloquentBuilder},
    {"Illuminate\\Database\\Eloquent\\Builder", "create", 0, EloquentBuilder},
    {"Illuminate\\Database\\Eloquent\\Builder", "update", 0, EloquentBuilder},
    {"Illuminate\\Database\\Eloquent\\Builder", "delete", 0, EloquentBuilder},
    {"Illuminate\\Database\\Eloquent\\Builder", "firstOrCreate", 0, EloquentBuilder},
    {"Illuminate\\Database\\Eloquent\\Factories\\Factory", "create", 0, Factory},
    {"Illuminate\\Database\\Eloquent\\Factories\\Factory", "make", 0, Factory},
    {"Illuminate\\Database\\Eloquent\\Factories\\Factory", "raw", 0, Factory},
    {"Illuminate\\Database\\Eloquent\\Factories\\Factory", "makeInstance", 0, FactoryItem},
    {"Illuminate\\Hashing\\", "make", SCOPE_PREFIX, LaravelHash},
    {"Illuminate\\Hashing\\", "check", SCOPE_PREFIX, LaravelHash},

    /* CakePHP */
    {"Cake\\ORM\\Table", "get", 0, CakeTable},
    {"Cake\\ORM\\Table", "find", 0, CakeTable},
    {"Cake\\ORM\\Table", "save", 0, CakeTable},
    {"Cake\\ORM\\Table", "delete", 0, CakeTable},
    {"Cake\\ORM\\Table", "loadInto", 0, CakeTable},
    {"Cake\\ORM\\Table", "newEntity", 0, CakeTable},
    {"Cake\\ORM\\Query\\SelectQuery", "all", 0, CakeQuery},
    {"Cake\\Database\\Connection", "execute", 0, CakeConnection},
    {"Cake\\Database\\Connection", "run", 0, CakeConnection},
    {"Cake\\TestSuite\\Fixture\\", "setupTest", SCOPE_PREFIX, CakeFixture},
    {"Cake\\TestSuite\\Fixture\\", "teardownTest", SCOPE_PREFIX, CakeFixture},

    /* Symfony. Compiled containers are named Container<hash>. */
    {"Container", "load", SCOPE_PREFIX, Container},
    {"Symfony\\Bridge\\Doctrine\\Middleware\\Debug\\DebugDataHolder", "addQuery", 0, DoctrineDebug},
    {"Symfony\\Component\\HttpKernel\\Profiler\\Profiler", "collect", 0, COLLECTOR},
    {"Symfony\\Component\\HttpKernel\\Profiler\\Profiler", "saveProfile", 0, SymfonyProfiler},
    {"Symfony\\Component\\Finder\\Finder", "getIterator", 0, SCAN},
    {"Symfony\\Component\\Finder\\Finder", "count", 0, SCAN},
    {"Symfony\\Component\\HttpClient\\CurlHttpClient", "request", 0, HttpClient},
    {"Symfony\\Component\\HttpClient\\NativeHttpClient", "request", 0, HttpClient},
    {"Symfony\\Component\\HttpClient\\Response\\NativeResponse", "open", 0, OutboundHttp},
    /* Observe delivery, not a Mailer::send that only enqueues via Messenger. */
    {"Symfony\\Component\\Mailer\\Transport\\AbstractTransport", "send", 0, Mailer},
    {"Symfony\\Component\\HttpKernel\\Kernel", "boot", 0, Kernel},
    {"Symfony\\Component\\HttpKernel\\Kernel", "shutdown", 0, Kernel},
    {"Symfony\\Component\\HttpKernel\\Kernel", "preBoot", 0, Kernel},
    {"Symfony\\Component\\HttpKernel\\Kernel", "reboot", 0, Kernel},
    {"Symfony\\Component\\HttpKernel\\Kernel", "initializeContainer", 0, InitContainer},
    {"Symfony\\Component\\HttpKernel\\Kernel", "buildContainer", 0, BuildContainer},
    {"Symfony\\Component\\HttpKernel\\Kernel", "dumpContainer", 0, Compile},
    {"Symfony\\Component\\DependencyInjection\\ContainerBuilder", "compile", 0, Compile},
    {"Symfony\\Component\\BrowserKit\\AbstractBrowser", "request", 0, Request},
    {"Symfony\\Component\\BrowserKit\\Client", "request", 0, Request},
    {"Symfony\\Component\\Process\\Process", "wait", 0, Wait},
    {"Symfony\\Component\\PasswordHasher\\", NULL, SCOPE_PREFIX, Hasher},
    {"Symfony\\Component\\Validator\\", "validate", SCOPE_PREFIX, Validator},
    {"Symfony\\Component\\Serializer\\", "serialize", SCOPE_PREFIX, Serializer},
    {"Symfony\\Component\\Serializer\\", "deserialize", SCOPE_PREFIX, Serializer},
    {"Symfony\\Component\\Serializer\\", "normalize", SCOPE_PREFIX, Serializer},
    {"Symfony\\Component\\Messenger\\", "dispatch", SCOPE_PREFIX, Messenger},
    {"Twig\\", "render", SCOPE_PREFIX, Twig},
    {"Twig\\", "display", SCOPE_PREFIX, Twig},
    {"Twig\\", "loadTemplate", SCOPE_PREFIX, Twig},
    {"Composer\\Autoload\\ClassLoader", "loadClass", 0, Autoload},

    /* Infrastructure */
    {"GuzzleHttp\\Client", "send", 0, HttpClient},
    {"GuzzleHttp\\Client", "transfer", 0, HttpClient},
    {"GuzzleHttp\\Handler\\StreamHandler", "__invoke", 0, OutboundHttp},
    {"Predis\\Client", "executeCommand", 0, Redis},
    {"Predis\\Client", "executeRaw", 0, Redis},
    {"Redis", NULL, INTERNAL_CLASS | NOT_MAGIC, Redis},
    {"RecursiveDirectoryIterator", "__construct", 0, SCAN},
    {"RecursiveDirectoryIterator", "getChildren", 0, SCAN},
    {"FilesystemIterator", "rewind", 0, SCAN},
};

#define METHOD_RULES (sizeof methods / sizeof *methods)

/* Rows by the first byte of their scope, in table order. */
static uint16_t by_letter[METHOD_RULES];
static uint16_t letter_start[257];

void hooks_index(void)
{
    uint16_t next[256];
    for (size_t i = 0; i < METHOD_RULES; ++i)
        ++letter_start[(unsigned char)methods[i].scope[0] + 1];
    for (unsigned c = 1; c <= 256; ++c)
        letter_start[c] += letter_start[c - 1];
    for (unsigned c = 0; c < 256; ++c)
        next[c] = letter_start[c];
    for (size_t i = 0; i < METHOD_RULES; ++i)
        by_letter[next[(unsigned char)methods[i].scope[0]]++] = (uint16_t)i;
}

static int text_matches(const char *pattern, int prefix, zend_string *s)
{
    size_t n = strlen(pattern);
    return prefix ? !strncmp(ZSTR_VAL(s), pattern, n) : zend_string_equals_cstr(s, pattern, n);
}

static int rule_matches(const struct rule *r, zend_function *f)
{
    zend_class_entry *ce = f->common.scope;
    if (r->scope && !text_matches(r->scope, r->flags & SCOPE_PREFIX, ce->name))
        return 0;
    if (r->name && !text_matches(r->name, r->flags & NAME_PREFIX, f->common.function_name))
        return 0;
    if ((r->flags & NOT_MAGIC) && ZSTR_VAL(f->common.function_name)[0] == '_')
        return 0;
    if ((r->flags & INTERNAL_CLASS) && ce->type != ZEND_INTERNAL_CLASS)
        return 0;
    if ((r->flags & INTERNAL_FUNCTION) && f->type != ZEND_INTERNAL_FUNCTION)
        return 0;
    return 1;
}

static zend_observer_fcall_handlers handlers(const struct rule *r)
{
    if (r->observe >= GROUP_COUNT)
        return specials[r->observe - GROUP_COUNT];
    return (zend_observer_fcall_handlers){group_begin[r->observe], probe_leave};
}

static int is_named(zend_function *f, const char *name)
{
    return zend_string_equals_cstr(f->common.function_name, name, strlen(name));
}

static int testing_trait(zend_function *f, const char *suffix)
{
    if (f->type != ZEND_USER_FUNCTION)
        return 0;
    zend_string *path = f->op_array.filename;
    size_t len = strlen(suffix);
    return ZSTR_LEN(path) >= len && !strcmp(ZSTR_VAL(path) + ZSTR_LEN(path) - len, suffix);
}

static int implements_fixture(zend_class_entry *ce)
{
    if (!(ce->ce_flags & ZEND_ACC_LINKED))
        return 0;
    for (uint32_t j = 0; j < ce->num_interfaces; j++)
        if (zend_string_equals_literal(ce->interfaces[j]->name, "Doctrine\\Common\\DataFixtures\\FixtureInterface"))
            return 1;
    return 0;
}

static int is_test_case(zend_class_entry *ce)
{
    for (; ce; ce = ce->parent)
        if (zend_string_equals_literal(ce->name, "PHPUnit\\Framework\\TestCase"))
            return 1;
    return 0;
}

/* Code of the application's tests: a test case's method or closure declared
 * in a source file outside vendor code, never generated or eval'd. A trait's
 * method keeps the trait's file; a closure that Pest binds to a test, such as
 * a beforeEach hook, takes the test's class. */
static int own_test_code(zend_function *f)
{
    if (f->type != ZEND_USER_FUNCTION || !is_test_case(f->common.scope))
        return 0;
    const char *path = ZSTR_VAL(f->op_array.filename);
    return !vendor_path(path) && !strstr(path, "eval()") && !strstr(path, "://");
}

/* setUpDatabase, not setUploadedFile. */
static int has_prefix(zend_function *f, const char *prefix)
{
    const char *name = ZSTR_VAL(f->common.function_name);
    size_t n = strlen(prefix);
    return !strncmp(name, prefix, n) && (!name[n] || isupper((unsigned char)name[n]));
}

static int has_attribute(zend_function *f, const char *lowercase_name)
{
    return f->common.attributes && zend_get_attribute_str(f->common.attributes, lowercase_name, strlen(lowercase_name));
}

/* Rules that depend on more than the declaring class and method name. They
 * run first, in this order. Returns 0 when no rule claims the method. */
static int structural(zend_function *f, zend_observer_fcall_handlers *out)
{
    zend_class_entry *ce = f->common.scope;
    /* Check the declaring class hierarchy, not the first calling object
     * (which could be an unrelated helper). Other classes' setUp is not ours. */
    if (is_named(f, "setUp") || is_named(f, "tearDown")) {
        int setup = is_named(f, "setUp");
        *out = (zend_observer_fcall_handlers){NULL, NULL};
        if (own_test_code(f))
            *out = (zend_observer_fcall_handlers){setup ? setup_hook : teardown_hook, phase_hook_end};
        else if (is_test_case(ce))
            *out = (zend_observer_fcall_handlers){setup ? framework_setup : framework_teardown, phase_hook_end};
        return 1;
    }
    if (has_attribute(f, "phpunit\\framework\\attributes\\before") ||
        has_attribute(f, "phpunit\\framework\\attributes\\after")) {
        *out = (zend_observer_fcall_handlers){own_test_code(f) ? attribute_hook : framework_attribute, attribute_hook_end};
        return 1;
    }
    /* Helpers such as Laravel's setUp{Trait} and tearDown{Trait} methods. */
    if ((has_prefix(f, "setUp") || has_prefix(f, "tearDown")) && own_test_code(f)) {
        *out = (zend_observer_fcall_handlers){hook_begin, hook_end};
        return 1;
    }
    for (size_t i = 0; i < sizeof traits / sizeof *traits; ++i)
        if (is_named(f, traits[i].name) && testing_trait(f, traits[i].file)) {
            *out = (zend_observer_fcall_handlers){group_begin[traits[i].group], probe_leave};
            return 1;
        }
    if (is_named(f, "load")) {
        static const char library[] = "Doctrine\\Common\\DataFixtures\\";
        const char *c = ZSTR_VAL(ce->name);
        if (implements_fixture(ce)) {
            *out = (zend_observer_fcall_handlers){begin_DataFixtures, probe_leave};
            return 1;
        }
        /* Project fixtures by namespace convention, without a known library. */
        if (strncmp(c, library, sizeof library - 1) &&
            (strstr(c, "\\DataFixtures\\") || strstr(c, "\\Fixtures\\"))) {
            *out = (zend_observer_fcall_handlers){begin_FixtureConvention, probe_leave};
            return 1;
        }
    }
    return 0;
}

zend_observer_fcall_handlers hooks_for(zend_execute_data *e)
{
    zend_observer_fcall_handlers none = {NULL, NULL}, found;
    zend_function *f = e->func;
    if (!probe_observing() || !f->common.function_name || (f->common.fn_flags & ZEND_ACC_GENERATOR))
        return none;
    /* Closures bound to a test are hooks, such as Pest's beforeEach and afterEach. */
    if ((f->common.fn_flags & ZEND_ACC_CLOSURE) && own_test_code(f))
        return (zend_observer_fcall_handlers){closure_hook, hook_end};
    zend_class_entry *ce = f->common.scope;
    if (!ce || !*ZSTR_VAL(ce->name)) {
        for (size_t i = 0; i < sizeof functions / sizeof *functions; ++i)
            if (rule_matches(&functions[i], f))
                return handlers(&functions[i]);
        return none;
    }
    if (structural(f, &found))
        return found;
    unsigned char letter = (unsigned char)ZSTR_VAL(ce->name)[0];
    for (unsigned i = letter_start[letter]; i < letter_start[letter + 1]; ++i)
        if (rule_matches(&methods[by_letter[i]], f))
            return handlers(&methods[by_letter[i]]);
    return none;
}

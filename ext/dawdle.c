/* Selective wall-clock observer for a single PHP CLI request (Linux/macOS, main thread only). */
#ifdef HAVE_CONFIG_H
#include "config.h"
#endif
#include "php_dawdle.h"
#include "SAPI.h"
#include "php_ini.h"
#include "ext/standard/info.h"
#include <limits.h>
#include <errno.h>
#include "Zend/zend_observer.h"
#include "Zend/zend_attributes.h"
#include "Zend/zend_gc.h"
#include "Zend/zend_alloc.h"
#include <time.h>
#include <stdint.h>
#include <unistd.h>
#include <sys/stat.h>
#include <fcntl.h>

/* clang-format off */
#define GROUPS(X) X(Case) X(Setup) X(Body) X(Teardown) X(Scan) X(Insert) \
    X(Managed) X(Recompute) X(Write) X(Flush) X(Clear) X(Read) \
    X(Hydrate) X(Metadata) X(DBAL) X(Prepare) X(Execute) X(Direct) \
    X(Connect) X(Fetch) X(Transaction) X(Kernel) X(InitContainer) X(Container) \
    X(Compile) X(Request) X(Foundry) X(Alice) X(DataFixtures) X(FixtureConvention) \
    X(Sleep) X(Poll) X(Spawn) X(Wait) X(GC) X(AppRefresh) \
    X(AppBootstrap) X(AppBoot) X(LazyRefresh) X(RefreshDatabase) X(DatabaseMigrations) X(DatabaseTransactions) \
    X(MigrateFresh) X(Migrate) X(Rollback) X(Connection) X(EloquentModel) X(EloquentBuilder) \
    X(LazyLoad) X(Factory) X(FactoryItem) X(LaravelHash) X(Bcrypt) X(Argon) \
    X(PasswordHash) X(PasswordVerify) X(FactoryBcrypt) X(FactoryArgon) X(FactoryHash) X(MockCreate) \
    X(MockExpect) X(MockVerify) X(MockCheck) X(ProphecyCreate) X(ProphecyExpect) X(ProphecyVerify) \
    X(Faker) X(CakeTable) X(CakeQuery) X(CakeConnection) X(CakeFixture) X(Hasher) \
    X(Twig) X(Validator) X(Serializer) X(Messenger) X(Autoload) X(DoctrineLazyLoad) \
    X(SymfonyProfiler) X(DoctrineDebug) X(DoctrineLogger) X(LaravelQueryLog) X(QueryEvent) X(DatabaseTruncation) \
    X(HttpClient) X(OutboundHttp) X(Redis) X(CryptoKdf) X(Mailer) X(Blade) X(Bus) X(FilesystemScan) X(Other)
/* clang-format on */
#define ID(x) x,
enum group { GROUPS(ID) COUNT };
#define NAME(x) #x,
static const char *names[] = {GROUPS(NAME)};
typedef int64_t ns;
#define MAX_DEPTH 2048
#define MAX_SCANS 32768
#define HANDLES (1u << 18)
#define SQL_SLOTS 4096
#define REPEATED_READS 5
#define STALL_NS 250000000
#define MAX_FACTORIES 64
#define OUTSIDE_DEPTH 256
/* Multi-cURL clients sleep up to 500 us when curl_multi_select fails. Longer
 * library sleeps between transport calls are back-off, not pump waits. */
#define RETRY_SLEEP_NS 1000000
#define BOUNDARIES (FilesystemScan - OutboundHttp + 1)

/* Only these contiguous groups carry a call site. Initialize on first use, not per case. */
static char sites[BOUNDARIES][1024];
static inline int boundary(int g)
{
    return g >= OutboundHttp && g <= FilesystemScan;
}

static struct factory_stats {
    zend_class_entry *ce;
    unsigned top, nested, active;
    ns inclusive;
} factories[MAX_FACTORIES];
static struct {
    zend_execute_data *frame;
    int group;
    int factory;
    ns start, self;
    int destructive;
} stack[MAX_DEPTH];
static struct {
    uint32_t visits, repeated;
    ns self;
} scans[MAX_SCANS];
static struct {
    uint32_t epoch;
    uintptr_t address;
} seen[HANDLES];
static struct {
    uint64_t hash;
    uint32_t count, factory_count, generation, body_reads, request_reads, request_id;
} templates[SQL_SLOTS];
static unsigned depth, active[COUNT], nscan, epoch, visits, repeated, sql_count, duplicate, sql_max;
static ns exclusive[COUNT], inclusive[COUNT], calls[COUNT], prior, start, scan_base, in_setup, in_http;
static int in_test, clipped;
static const char *invalid; /* Reason for excluding the current case, never the suite. */
static pid_t owner;
/* Only the main CLI thread gets a transport. Other threads must never touch case state. */
ZEND_TLS int trace_fd = -1;
ZEND_TLS int spool_fd = -1;
static int spooling;
static uint32_t generation;
static char file[1024], label[512], method[256];

struct reads {
    unsigned ops, peak, slot;
    ns pdo;
    char site[1024];
};
static struct {
    size_t memory_start, peak_start;
    uint64_t collected;
    ns max_sleep;
    int64_t sql_at_sleep;
    unsigned sql_between_sleeps, commands;
    char sleep_site[1024], process_site[1024];
    unsigned ddl, truncates, stalls;
    ns reset_pdo, max_sql_op, stalled_sql;
    char reset_site[1024], stall_site[1024];
    unsigned setup_ops, setup_flushes, setup_builds, setup_loads;
    ns scenario;
    unsigned pest, factory_ops, factory_peak, factory_select_peak;
    ns factory_pdo;
    char hash_site[1024], factory_hash_site[1024];
    unsigned request_id;
    struct reads body, request, worst_request;
    ns lazy;
    char lazy_site[1024];
    unsigned classes, top, nested, factory_depth, max_depth, cascade;
    ns factory_ns, cascade_ns;
    unsigned redis_sweeps;
    int curl_multi;
    ns curl_wait;
    ns boundary_sleep[BOUNDARIES];
    unsigned retry_sleeps, pending_sleeps;
    ns retry_sleep, pending_sleep;
} context;

/* Observed work outside TestCase::run: bootstrap, class-level hooks between
 * cases and shutdown. One account per process, written before the footer. */
static struct {
    struct {
        zend_execute_data *frame;
        int group;
        ns start;
    } stack[OUTSIDE_DEPTH];
    unsigned depth, active[COUNT], commands;
    int seen_case;
    ns calls[COUNT], exclusive[COUNT], inclusive[COUNT];
    ns prior, wall, before_first, last_end, max_wait;
    char wait_site[1024], pending_site[1024];
} outside;
/* An isolation parent's run frame while its child executes the case. */
static zend_execute_data *parked;
static int (*old_gc)(void);

static inline ns now(void)
{
    struct timespec v;
    clock_gettime(CLOCK_MONOTONIC, &v);
    return (ns)v.tv_sec * 1000000000 + v.tv_nsec;
}
/* One short write per case, no stdio locks, and no inherited FILE buffer
 * to double-flush after a fork. Large scan runs spill in bounded chunks. */
static char buffer[16384];
static size_t used;
static void drain(void)
{
    size_t pos = 0;
    while (pos < used) {
        ssize_t n = write(trace_fd, buffer + pos, used - pos);
        if (n < 0 && errno == EINTR)
            continue;
        if (n <= 0) {
            /* An incomplete transport is not a recoverable case error. */
            close(trace_fd);
            trace_fd = -1;
            break;
        }
        pos += (size_t)n;
    }
    used = 0;
}

static inline void byte(char c)
{
    if (used == sizeof buffer)
        drain();
    buffer[used++] = c;
}

static void field(const char *s)
{
    byte('\t');
    for (; *s; ++s)
        byte((unsigned char)*s < 32 || *s == 127 ? '?' : *s);
}

static void number(uint64_t value)
{
    char digits[20];
    unsigned n = 0;
    do {
        digits[n++] = (char)('0' + value % 10);
    } while ((value /= 10) != 0);
    byte('\t');
    while (n)
        byte(digits[--n]);
}

static void write_reads(const char *scope, const struct reads *r)
{
    if (r->peak < REPEATED_READS)
        return;
    byte('R');
    field(scope);
    number(r->peak);
    number(r->ops);
    number(r->pdo);
    field(r->site);
    byte('\n');
}

static void write_measurements(void)
{
    byte('M');
    number(context.memory_start);
    number(zend_memory_usage(0));
    number(context.peak_start);
    number(zend_memory_peak_usage(0));
    number(context.collected);
    number(context.max_sleep);
    number(context.sql_between_sleeps);
    number(context.commands);
    field(context.process_site);
    byte('\n');
    if (context.setup_ops || context.setup_flushes || context.setup_builds || context.setup_loads) {
        byte('A');
        number(context.setup_ops);
        number(context.setup_flushes);
        number(context.setup_builds);
        number(context.setup_loads);
        number(context.scenario);
        byte('\n');
    }
    if (context.max_sql_op || context.ddl || context.truncates) {
        byte('D');
        number(context.max_sql_op);
        number(context.stalls);
        number(context.stalled_sql);
        number(context.ddl);
        number(context.truncates);
        number(context.reset_pdo);
        field(context.stall_site);
        field(context.reset_site);
        byte('\n');
    }
}

static void write_profiles(void)
{
    write_reads("request", &context.worst_request);
    write_reads("body", &context.body);
    if (context.lazy) {
        byte('L');
        number(context.lazy);
        field(context.lazy_site);
        byte('\n');
    }
    if (context.top) {
        byte('F');
        number(context.top);
        number(context.nested);
        number(context.max_depth);
        number(context.factory_ns);
        number(context.cascade_ns);
        byte('\n');
        for (unsigned i = 0; !clipped && context.nested && i < context.classes; ++i) {
            struct factory_stats *s = &factories[i];
            byte('C');
            field(s->ce ? ZSTR_VAL(s->ce->name) : "<anonymous>");
            number(s->top);
            number(s->nested);
            number(s->inclusive);
            byte('\n');
        }
    }
}

static void group_row(int i, ns n, ns self, ns all)
{
    byte('G');
    field(names[i]);
    number(n);
    number(self);
    number(all);
}

static void write_case(ns elapsed)
{
    byte('T');
    number(elapsed);
    number(clipped);
    number(sql_count);
    number(duplicate);
    number(sql_max);
    number(in_setup);
    number(in_http);
    field(file);
    field(label);
    field(method);
    field(context.sleep_site);
    byte('\n');
    byte('X');
    number(context.pest);
    number(context.factory_ops);
    number(context.factory_peak);
    number(context.factory_select_peak);
    number(context.factory_pdo);
    field(context.hash_site);
    field(context.factory_hash_site);
    byte('\n');
    write_measurements();
    write_profiles();
    for (int i = 0; i < COUNT; i++)
        if (calls[i] || exclusive[i]) {
            group_row(i, calls[i], exclusive[i], inclusive[i]);
            if (boundary(i)) {
                field(sites[i - OutboundHttp]);
                number(context.boundary_sleep[i - OutboundHttp]);
            }
            if (i == Redis)
                number(context.redis_sweeps);
            if (i == OutboundHttp) {
                number(context.curl_wait);
                number(context.retry_sleeps);
                number(context.retry_sleep);
            }
            byte('\n');
        }
    for (unsigned i = 0; i < nscan; i++) {
        byte('S');
        number(scans[i].visits);
        number(scans[i].repeated);
        number(scans[i].self);
        byte('\n');
    }
    byte('.');
    byte('\n');
    drain();
}

static void write_outside(ns t)
{
    byte('O');
    number(outside.wall);
    number(outside.before_first);
    number(outside.seen_case ? t - outside.last_end : 0);
    number(outside.commands);
    number(outside.max_wait);
    field(outside.wait_site);
    byte('\n');
    for (int i = 0; i < COUNT; i++)
        if (outside.calls[i] || outside.exclusive[i]) {
            group_row(i, outside.calls[i], outside.exclusive[i], outside.inclusive[i]);
            byte('\n');
        }
    byte('.');
    byte('\n');
}
/* The first query inside a factory can trigger an unrelated lazy schema reset. */
static inline int resetting(void)
{
    return active[RefreshDatabase] || active[DatabaseMigrations] || active[DatabaseTruncation] ||
           active[MigrateFresh] || active[Migrate] || active[Rollback];
}

/* A tiny fixture should not inherit the cost of starting the application. */
static inline int building_scenario(void)
{
    return active[Setup] && !active[Kernel] && !active[Compile] && !active[AppRefresh] &&
           !active[AppBootstrap] && !active[AppBoot] && !active[LazyRefresh] &&
           !active[DatabaseTransactions] && !resetting();
}

static inline int factory_work(void)
{
    return active[Factory] && !resetting();
}

static inline struct reads *app_scope(void)
{
    if (!active[Body] || active[Setup] || active[Teardown] || active[Factory] || active[Foundry] ||
        active[Alice] || active[DataFixtures] || active[FixtureConvention] || active[CakeFixture] ||
        active[LazyRefresh] || active[DatabaseTransactions] || resetting())
        return NULL;
    return active[Request] ? &context.request : &context.body;
}

static void first_site(zend_execute_data *e, char *site, size_t size)
{
    zend_execute_data *p = e->prev_execute_data;
    for (int i = 0; !site[0] && p && i < 64; i++, p = p->prev_execute_data) {
        if (!p->func || p->func->type != ZEND_USER_FUNCTION || !p->opline)
            continue;
        const char *path = ZSTR_VAL(p->func->op_array.filename);
        if (!strstr(path, "/vendor/") && !strstr(path, "eval()") && !strstr(path, "/__CG__") &&
            !strstr(path, "://"))
            snprintf(site, size, "%s:%u", path, p->opline->lineno);
    }
}

static void app_read(zend_execute_data *e, struct reads *r, unsigned slot)
{
    unsigned hits;
    if (r == &context.request) {
        if (templates[slot].request_id != context.request_id) {
            templates[slot].request_id = context.request_id;
            templates[slot].request_reads = 0;
        }
        hits = ++templates[slot].request_reads;
    } else
        hits = ++templates[slot].body_reads;
    if (hits <= r->peak)
        return;
    r->peak = hits;
    /* Walk callers only once a template becomes a lead, not for each prepare. */
    if (hits >= REPEATED_READS && (hits == REPEATED_READS || r->slot != slot)) {
        r->slot = slot;
        r->site[0] = 0;
        first_site(e, r->site, sizeof r->site);
    }
}

/* Read declared storage only, without invoking property hooks or user code. */
static zval *declared_property(zend_execute_data *e, const char *name)
{
    if (Z_TYPE(e->This) != IS_OBJECT)
        return NULL;
    zend_property_info *pi = zend_hash_str_find_ptr(&e->func->common.scope->properties_info, name, strlen(name));
    if (!pi || (pi->flags & ZEND_ACC_STATIC) || pi->offset < OBJ_PROP_TO_OFFSET(0))
        return NULL;
#if PHP_VERSION_ID >= 80400
    if ((pi->flags & ZEND_ACC_VIRTUAL) || pi->offset == ZEND_VIRTUAL_PROPERTY_OFFSET)
        return NULL;
#endif
    return OBJ_PROP(Z_OBJ(e->This), pi->offset);
}

/* Bound prefix work even on malformed or heavily indented statements. */
static const char *sql_prefix(zval *z)
{
    if (!z || Z_TYPE_P(z) != IS_STRING)
        return "";
    const char *q = Z_STRVAL_P(z);
    for (unsigned i = 0; i < 64 && (*q == ' ' || *q == '\t' || *q == '\n' || *q == '\r'); ++i)
        ++q;
    return q;
}

static inline int keyword(const char *q, const char *word)
{
    size_t n = strlen(word);
    return !strncasecmp(q, word, n) && q[n] && strchr(" \r\n\t", q[n]);
}

/* Store only bounded, in-process equality tags. Never export SQL or its hashes. */
static void sql_template(zend_execute_data *e, zend_string *query, int select)
{
    uint64_t hash = ZSTR_HASH(query);
    sql_count++;
    for (unsigned p = 0; p < SQL_SLOTS; p++) {
        unsigned slot = (hash + p) % SQL_SLOTS;
        if (templates[slot].generation != generation) {
            templates[slot].generation = generation;
            templates[slot].count = 0;
            templates[slot].factory_count = 0;
            templates[slot].body_reads = templates[slot].request_id = 0;
            templates[slot].hash = hash;
        } else if (templates[slot].hash != hash)
            continue;
        unsigned n = ++templates[slot].count;
        if (n > 1)
            duplicate++;
        if (n > sql_max)
            sql_max = n;
        if (factory_work()) {
            unsigned hits = ++templates[slot].factory_count;
            if (hits > context.factory_peak)
                context.factory_peak = hits;
            if (select && hits > context.factory_select_peak)
                context.factory_select_peak = hits;
        } else if (select) {
            struct reads *r = app_scope();
            if (r)
                app_read(e, r, slot);
        }
        return;
    }
    clipped = 1;
}

static int manual_reset(zend_execute_data *e, const char *q)
{
    if (resetting() || active[LazyRefresh])
        return 0;
    if (keyword(q, "TRUNCATE"))
        context.truncates++;
    else if (keyword(q, "DROP") || keyword(q, "CREATE") || keyword(q, "ALTER"))
        context.ddl++;
    else
        return 0;
    first_site(e, context.reset_site, sizeof context.reset_site);
    return 1;
}

/* Prepare counts templates, not executions. At execute, inspect only the
 * declared queryString prefix, not bound values or driver-expanded SQL. */
static int sql_begin(int g, zend_execute_data *e)
{
    zval *z = NULL;
    if (g == Execute)
        z = declared_property(e, "queryString");
    else if (ZEND_CALL_NUM_ARGS(e))
        z = ZEND_CALL_ARG(e, 1);
    const char *q = sql_prefix(z);
    if (g != Execute && z && Z_TYPE_P(z) == IS_STRING) {
        /* Preserve the original template/savepoint semantics beyond the DDL prefix. */
        const char *sql = q + strspn(q, " \r\n\t");
        if (g == Direct && (!strncasecmp(sql, "SAVEPOINT ", 10) || !strncasecmp(sql, "RELEASE SAVEPOINT ", 18) ||
                            !strncasecmp(sql, "ROLLBACK TO ", 12)))
            return Transaction;
        sql_template(e, Z_STR_P(z), keyword(sql, "SELECT"));
    }
    if (g == Prepare)
        return g;
    stack[depth].destructive = manual_reset(e, q);
    if (factory_work())
        context.factory_ops++;
    else {
        struct reads *r = app_scope();
        if (r)
            r->ops++;
    }
    return g;
}

static void sql_end(zend_execute_data *e)
{
    /* Do not mistake time in observed callbacks (e.g. a SQLite UDF) for a lock. */
    ns op = stack[depth].self;
    if (op > context.max_sql_op)
        context.max_sql_op = op;
    if (op >= STALL_NS) {
        context.stalls++;
        context.stalled_sql += op;
        first_site(e, context.stall_site, sizeof context.stall_site);
    }
    if (stack[depth].destructive)
        context.reset_pdo += op;
}

static inline void tick(ns t)
{
    int g = stack[depth - 1].group;
    ns d = t - prior;
    exclusive[g] += d;
    prior = t;
    /* PDO groups form a contiguous block in GROUPS. */
    if (g >= Prepare && g <= Transaction) {
        stack[depth - 1].self += d;
        if (factory_work())
            context.factory_pdo += d;
        else {
            struct reads *r = app_scope();
            if (r)
                r->pdo += d;
        }
    }
    if (active[Setup]) {
        in_setup += d;
        if (building_scenario())
            context.scenario += d;
    }
    if (active[Request])
        in_http += d;
}

/* Outside cases, time with no observed frame open belongs to Other. */
static void outside_tick(ns t)
{
    ns d = t - outside.prior;
    outside.exclusive[outside.depth ? outside.stack[outside.depth - 1].group : Other] += d;
    outside.wall += d;
    outside.prior = t;
}

static void outside_pop(ns t)
{
    int g = outside.stack[--outside.depth].group;
    ns elapsed = t - outside.stack[outside.depth].start;
    if (!--outside.active[g]) {
        outside.inclusive[g] += elapsed;
        /* The slowest outermost wait names its non-vendor caller. */
        if (g == Wait && elapsed > outside.max_wait) {
            outside.max_wait = elapsed;
            memcpy(outside.wait_site, outside.pending_site, sizeof outside.wait_site);
        }
    }
}

static void outside_enter(int g, zend_execute_data *e)
{
    if (parked)
        return;
    ns t = now();
    outside_tick(t);
    /* Deeper calls stay charged to their observed ancestor. */
    if (outside.depth == OUTSIDE_DEPTH)
        return;
    if (g == Wait && !outside.active[Wait]) {
        outside.pending_site[0] = 0;
        first_site(e, outside.pending_site, sizeof outside.pending_site);
    }
    outside.stack[outside.depth].frame = e;
    outside.stack[outside.depth].group = g;
    outside.stack[outside.depth++].start = t;
    if (!boundary(g) || !outside.active[g])
        ++outside.calls[g];
    ++outside.active[g];
}

static inline void outside_resume(ns t)
{
    outside.prior = outside.last_end = t;
}

/* Frames left open by fibers or unwinding are matched, never popped blindly. */
static void outside_leave(zend_execute_data *e)
{
    if (parked) {
        if (parked == e) {
            parked = NULL;
            outside_resume(now());
        }
        return;
    }
    if (!outside.depth || outside.stack[outside.depth - 1].frame != e)
        return;
    ns t = now();
    outside_tick(t);
    outside_pop(t);
}

static void outside_close(ns t)
{
    outside_tick(t);
    while (outside.depth)
        outside_pop(t);
}

/* A case or the shutdown ends the interval, so no outside frame spans a case. */
static void outside_pause(ns t)
{
    outside_close(t);
    if (!outside.seen_case)
        outside.before_first = outside.wall;
}

static void exclude_case(void)
{
    if (owner == getpid()) {
        byte('I');
        field(invalid);
        field(file);
        field(method);
        byte('\n');
        drain();
    }
    depth = in_test = 0;
    invalid = NULL;
    outside_resume(now());
}

static void switch_fiber(zend_fiber_context *from, zend_fiber_context *to)
{
    (void)from;
    (void)to;
    if (trace_fd >= 0 && in_test && !invalid)
        invalid = "fiber";
    /* Frames of a suspended fiber would otherwise absorb the following time. */
    if ((trace_fd >= 0 || spool_fd >= 0) && !in_test && !parked && outside.depth)
        outside_close(now());
}

static void begin_case(zend_execute_data *e, ns t)
{
    outside_pause(t);
    outside.seen_case = 1;
    memset(active, 0, sizeof active);
    memset(calls, 0, sizeof calls);
    memset(inclusive, 0, sizeof inclusive);
    memset(exclusive, 0, sizeof exclusive);
    /* Treat stale SQL slots as empty. Only clear the table on wraparound. */
    if (++generation == 0) {
        memset(templates, 0, sizeof templates);
        generation = 1;
    }
    memset(&context, 0, sizeof context);
    nscan = sql_count = duplicate = sql_max = clipped = 0;
    epoch++;
    in_setup = in_http = 0;
    context.memory_start = zend_memory_usage(0);
    context.peak_start = zend_memory_peak_usage(0);
    zend_class_entry *ce = Z_OBJCE(e->This);
    snprintf(file, sizeof file, "%s", ZSTR_VAL(ce->info.user.filename));
    snprintf(label, sizeof label, "%s", ZSTR_VAL(ce->name));
    strcpy(method, "?");
    /* Pest 2/3 generate a class via eval. Read only the literal static default,
       not user-defined accessors, printable test descriptions or dataset values. */
    if (!strncmp(label, "P\\", 2)) {
        zend_property_info *pi =
            zend_hash_str_find_ptr(&ce->properties_info, "__filename", sizeof("__filename") - 1);
        if (pi && (pi->flags & ZEND_ACC_STATIC) && pi->offset < (uint32_t)ce->default_static_members_count) {
            zval *path = &ce->default_static_members_table[pi->offset];
            if (Z_TYPE_P(path) == IS_STRING) {
                snprintf(file, sizeof file, "%s", Z_STRVAL_P(path));
                context.pest = 1;
            }
        }
    }
    /* The method is a declared property on PHPUnit's base. Avoid invoking magic methods. */
    const char *properties[] = {"methodName", "name"};
    for (int i = 0; i < 2; i++) {
        zval *value = declared_property(e, properties[i]);
        if (value && Z_TYPE_P(value) == IS_STRING) {
            snprintf(method, sizeof method, "%s", Z_STRVAL_P(value));
            break;
        }
    }
    start = prior = t;
    in_test = 1;
}

static int persistent_foundry(zend_string *name)
{
    return zend_string_equals_literal(name, "Zenstruck\\Foundry\\Persistence\\PersistentObjectFactory") ||
           zend_string_equals_literal(name, "Zenstruck\\Foundry\\Persistence\\PersistentProxyObjectFactory");
}

/* Count logical builds without changing the existing Factory/Foundry events.
 * Laravel delegates create -> make and re-enters with state applied. Foundry
 * collections fan out to individual creates; persistent layers call parent. */
static int factory_begin(int g, zend_execute_data *e)
{
    if (Z_TYPE(e->This) != IS_OBJECT)
        return -1;
    zend_function *f = e->func;
    zend_function *caller = e->prev_execute_data ? e->prev_execute_data->func : NULL;
    if (g == Foundry) {
        zend_string *base = f->common.scope->name;
        if (!zend_string_equals_literal(f->common.function_name, "create") ||
            !(zend_string_equals_literal(base, "Zenstruck\\Foundry\\ObjectFactory") || persistent_foundry(base)))
            return -1;
    }
    if (caller && caller->common.scope && caller->common.function_name) {
        zend_string *name = caller->common.function_name;
        if (g == Factory && caller->common.scope == f->common.scope &&
            (zend_string_equals_literal(name, "create") || zend_string_equals_literal(name, "make")))
            return -1;
        if (g == Foundry && persistent_foundry(caller->common.scope->name) &&
            (zend_string_equals_literal(name, "doCreate") || zend_string_equals_literal(name, "create")))
            return -1;
    }

    /* Preserve depth, counts and timing even when class attribution clips. */
    if (context.factory_depth) {
        ++context.nested;
        context.cascade = 1;
    } else {
        ++context.top;
        context.cascade = 0;
    }
    if (++context.factory_depth > context.max_depth)
        context.max_depth = context.factory_depth;

    /* Class entries live for the request. Never send generated class names,
     * which can contain paths, source positions and embedded nulls. */
    zend_class_entry *ce = Z_OBJCE(e->This);
    if ((ce->ce_flags & ZEND_ACC_ANON_CLASS) || ce->type != ZEND_USER_CLASS ||
        strstr(ZSTR_VAL(ce->info.user.filename), "eval()"))
        ce = NULL;
    unsigned i = 0;
    while (i < context.classes && factories[i].ce != ce)
        ++i;
    if (i == context.classes) {
        if (i == MAX_FACTORIES || (ce && ZSTR_LEN(ce->name) > 255)) {
            clipped = 1;
            return MAX_FACTORIES;
        }
        factories[i] = (struct factory_stats){.ce = ce};
        ++context.classes;
    }
    if (context.factory_depth > 1)
        ++factories[i].nested;
    else
        ++factories[i].top;
    ++factories[i].active;
    return (int)i;
}

static void factory_end(int i, ns elapsed)
{
    if (i != MAX_FACTORIES && !--factories[i].active)
        factories[i].inclusive += elapsed;
    if (!--context.factory_depth) {
        context.factory_ns += elapsed;
        if (context.cascade)
            context.cascade_ns += elapsed;
    }
}

/* Compare only command identifiers. Never call getId() or unpack a command payload. */
static int redis_sweep(zend_execute_data *e)
{
    zend_string *name = e->func->common.function_name;
    if (e->func->type == ZEND_USER_FUNCTION && ZEND_CALL_NUM_ARGS(e)) {
        zval *arg = ZEND_CALL_ARG(e, 1);
        if (zend_string_equals_literal(name, "executeCommand") && Z_TYPE_P(arg) == IS_OBJECT) {
            zend_string *ce = Z_OBJCE_P(arg)->name;
            return zend_string_equals_literal(ce, "Predis\\Command\\Redis\\FLUSHALL") ||
                   zend_string_equals_literal(ce, "Predis\\Command\\Redis\\FLUSHDB") ||
                   zend_string_equals_literal(ce, "Predis\\Command\\Redis\\KEYS");
        }
        if (zend_string_equals_literal(name, "command") && Z_TYPE_P(arg) == IS_STRING)
            name = Z_STR_P(arg);
    }
    return zend_string_equals_literal_ci(name, "flushall") || zend_string_equals_literal_ci(name, "flushdb") ||
           zend_string_equals_literal_ci(name, "keys");
}

/* Count the outer operation once when frameworks delegate to another hook of the same kind. */
static void boundary_begin(int g, zend_execute_data *e)
{
    if (!calls[g]) {
        char *site = sites[g - OutboundHttp];
        *site = 0;
        first_site(e, site, sizeof sites[0]);
    }
    if (g == Redis)
        context.redis_sweeps += redis_sweep(e);
    if (g == OutboundHttp) {
        if (zend_string_equals_literal(e->func->common.function_name, "curl_multi_exec"))
            context.curl_multi = 1;
        /* The next attempt confirms that the preceding back-off was a retry. */
        context.retry_sleep += context.pending_sleep;
        context.retry_sleeps += context.pending_sleeps;
        context.pending_sleep = context.pending_sleeps = 0;
    }
    ++calls[g];
}

/* Sleep wrappers and locks also live in vendor code, so only an HTTP client
 * on the stack makes a sleep back-off. The walk is bounded and runs only for
 * sleeps that already follow a transport call. */
static int http_client_frame(zend_execute_data *e)
{
    static const char *const clients[] = {"GuzzleHttp\\", "Symfony\\Component\\HttpClient\\", "Aws\\",
                                          "Illuminate\\Http\\Client\\"};
    for (int n = 0; e && n < 32; e = e->prev_execute_data, ++n) {
        zend_class_entry *ce = e->func ? e->func->common.scope : NULL;
        for (size_t i = 0; ce && i < sizeof clients / sizeof *clients; ++i)
            if (!strncmp(ZSTR_VAL(ce->name), clients[i], strlen(clients[i])))
                return 1;
    }
    return 0;
}

/* A test sleeping between two requests is deliberate. An HTTP client
 * backing off between transport calls is a retry candidate until the next
 * attempt starts; a final back-off before giving up does not count. */
static void sleep_end(zend_execute_data *e, ns elapsed)
{
    if (elapsed > context.max_sleep)
        context.max_sleep = elapsed;
    for (int b = 0; b < BOUNDARIES; ++b)
        if (active[OutboundHttp + b])
            context.boundary_sleep[b] += elapsed;
    if (calls[OutboundHttp] && !active[OutboundHttp] && elapsed >= RETRY_SLEEP_NS && http_client_frame(e)) {
        context.pending_sleep += elapsed;
        ++context.pending_sleeps;
    }
}

static void enter(int g, zend_execute_data *e)
{
    if (invalid || (trace_fd < 0 && spool_fd < 0))
        return;
    if (!in_test && g != Case) {
        outside_enter(g, e);
        return;
    }
    if (trace_fd < 0)
        return;
    if (depth >= MAX_DEPTH) {
        invalid = "depth";
        return;
    }
    if (!in_test && (Z_TYPE(e->This) != IS_OBJECT || Z_OBJCE(e->This)->type != ZEND_USER_CLASS))
        return;
    ns t = now();
    if (!in_test)
        begin_case(e, t);
    else {
        tick(t);
        if (g == Case)
            g = Other;
    }
    if (g == Scan && !active[Scan]) {
        visits = repeated = 0;
        scan_base = exclusive[Managed];
        epoch++;
    }
    stack[depth].destructive = 0;
    if (g == Direct || g == Prepare || g == Execute)
        g = sql_begin(g, e);
    if (building_scenario()) {
        if (g == Direct || g == Execute)
            context.setup_ops++;
        if (g == Flush)
            context.setup_flushes++;
        if (g == FactoryItem || (g == Foundry && !active[Foundry]))
            context.setup_builds++;
        if ((g == Alice || g == DataFixtures || g == FixtureConvention) && !active[g])
            context.setup_loads++;
    }
    if (g == Request && !active[Request]) {
        ++context.request_id;
        memset(&context.request, 0, sizeof context.request);
    }
    if (g == LazyLoad || g == DoctrineLazyLoad)
        first_site(e, context.lazy_site, sizeof context.lazy_site);
    if (g == Factory || g == Foundry)
        stack[depth].factory = factory_begin(g, e);
    if (g == Sleep) {
        first_site(e, context.sleep_site, sizeof context.sleep_site);
        int64_t ops = calls[Execute] + calls[Direct];
        if (calls[Sleep] && ops != context.sql_at_sleep)
            context.sql_between_sleeps = 1;
        context.sql_at_sleep = ops;
    }
    if (g == Spawn || g == Wait || g == Poll)
        first_site(e, context.process_site, sizeof context.process_site);
    stack[depth].self = 0;
    stack[depth].frame = e;
    stack[depth].group = g;
    stack[depth++].start = t;
    if (!boundary(g))
        ++calls[g];
    else if (!active[g])
        boundary_begin(g, e);
    active[g]++;
}

static void leave(zend_execute_data *e, zval *value)
{
    (void)value;
    if (trace_fd < 0 && spool_fd < 0)
        return;
    if (!in_test) {
        outside_leave(e);
        return;
    }
    if (trace_fd < 0)
        return;
    /* The outer run frame remains our synchronization point even after overflow
     * or a suspended frame. Never pop an unrelated frame to repair a mismatch. */
    if (!invalid && (!depth || stack[depth - 1].frame != e))
        invalid = "stack";
    if (invalid) {
        if (stack[0].frame == e)
            exclude_case();
        return;
    }
    ns t = now();
    tick(t);
    int g = stack[--depth].group;
    ns elapsed = t - stack[depth].start;
    if (!--active[g])
        inclusive[g] += elapsed;
    if (g == Prepare || g == Direct || g == Execute || g == Transaction)
        sql_end(e);
    if (g == Sleep)
        sleep_end(e, elapsed);
    /* Multi-cURL waits between exec calls. Keep the existing Poll layer intact. */
    if (g == Poll && context.curl_multi && !active[OutboundHttp] &&
        zend_string_equals_literal(e->func->common.function_name, "curl_multi_select"))
        context.curl_wait += elapsed;
    if ((g == LazyLoad || g == DoctrineLazyLoad) && !active[LazyLoad] && !active[DoctrineLazyLoad])
        context.lazy += elapsed;
    if ((g == Factory || g == Foundry) && stack[depth].factory >= 0)
        factory_end(stack[depth].factory, elapsed);
    /* Do not pool unrelated HTTP calls or charge them to the winning request. */
    if (g == Request && !active[Request] && context.request.peak >= REPEATED_READS &&
        context.request.pdo > context.worst_request.pdo)
        context.worst_request = context.request;
    if (g == Scan && !active[g]) {
        if (nscan >= MAX_SCANS)
            clipped = 1;
        else {
            scans[nscan].visits = visits;
            scans[nscan].repeated = repeated;
            scans[nscan++].self = exclusive[Managed] - scan_base;
        }
    }
    if (g == Case) {
        if (owner == getpid())
            write_case(t - start);
        in_test = 0;
        /* Leave the trace write out of both accounts. */
        outside_resume(now());
    }
}
#define CALLBACK(x)                                                                                          \
    static inline ZEND_ATTRIBUTE_UNUSED void b##x(zend_execute_data *e)                                      \
    {                                                                                                        \
        enter(x, e);                                                                                         \
    }
GROUPS(CALLBACK)

/* The directory is pinned at startup. Create nothing for PHP helpers or the
 * coordinator. PID reuse is harmless: never append to an earlier worker. */
static void open_worker(void)
{
    char name[64];
    owner = getpid();
    for (unsigned i = 0; i < 1024; ++i) {
        snprintf(name, sizeof name, "%ld-%u.trace", (long)owner, i);
        trace_fd = openat(spool_fd, name, O_CREAT | O_EXCL | O_WRONLY | O_CLOEXEC, 0600);
        if (trace_fd >= 0 || errno != EEXIST)
            break;
    }
    close(spool_fd);
    spool_fd = -1;
    if (trace_fd < 0) {
        fprintf(stderr, "Dawdle: cannot create worker trace.\n");
        return;
    }
    byte('W');
    number(1); /* Private framing version; case records and END match the pipe. */
    byte('\n');
    drain();
}

static void worker_case(zend_execute_data *e)
{
    if (spool_fd >= 0)
        open_worker();
    enter(Case, e);
}

/* Observe the actual handoff, not configuration flags: XML, attributes and
 * CLI options all reach this point. Only the child executes the test. */
static void isolation_parent(zend_execute_data *e)
{
    (void)e;
    if (trace_fd < 0 || !in_test || invalid)
        return;
    if (spooling) {
        parked = stack[0].frame;
        depth = in_test = 0;
    } else
        invalid = "process_isolation";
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
        enter(DoctrineLazyLoad, e);
}

static void proxy_end(zend_execute_data *e, zval *value)
{
    if (proxy_load(e))
        leave(e, value);
}

/* Synchronous commands launch a child but retain their historical Wait timing. */
static void command(zend_execute_data *e)
{
    if (trace_fd < 0 && spool_fd < 0)
        return;
    if (!in_test) {
        if (!parked)
            ++outside.commands;
    } else if (trace_fd >= 0 && !invalid)
        ++context.commands;
    enter(Wait, e);
}

/* Both methods run even with collection disabled. The flag can change during
 * the call, so pair the end with the actual frame rather than rereading it. */
static void collector_begin(zend_execute_data *e)
{
    if (trace_fd < 0 || !in_test || invalid)
        return;
    int laravel = zend_string_equals_literal(e->func->common.function_name, "logQuery");
    zval *flag = declared_property(e, laravel ? "loggingQueries" : "enabled");
    if (flag && Z_TYPE_P(flag) == IS_TRUE)
        enter(laravel ? LaravelQueryLog : SymfonyProfiler, e);
}

/* Dispatch happens even with logging off. Do not charge its listeners to the log. */
static void query_event(zend_execute_data *e)
{
    if (trace_fd >= 0 && in_test && active[LaravelQueryLog])
        enter(QueryEvent, e);
}

static void conditional_end(zend_execute_data *e, zval *value)
{
    if (!in_test || (trace_fd >= 0 && depth && stack[depth - 1].frame == e))
        leave(e, value);
}

static void entity(zend_execute_data *e)
{
    if (trace_fd < 0 || !in_test || invalid)
        return;
    zend_execute_data *p = e->prev_execute_data;
    if (active[Scan] && p && p->func && p->func->common.function_name &&
        zend_string_equals_literal(p->func->common.function_name, "computeChangeSets")) {
        visits++;
        if (ZEND_CALL_NUM_ARGS(e) >= 2 && Z_TYPE_P(ZEND_CALL_ARG(e, 2)) == IS_OBJECT) {
            zend_object *o = Z_OBJ_P(ZEND_CALL_ARG(e, 2));
            unsigned h = o->handle;
            if (h < HANDLES) {
                if (seen[h].epoch == epoch - 1 && seen[h].address == (uintptr_t)o)
                    repeated++;
                seen[h].epoch = epoch;
                seen[h].address = (uintptr_t)o;
            } else
                clipped = 1;
        } else
            clipped = 1;
        enter(Managed, e);
    } else
        enter(active[Scan] ? Insert : Recompute, e);
}
/* Classify only the algorithm token, never inspect plaintext, salt or options. */
static void hashing(zend_execute_data *e)
{
    if (trace_fd < 0 || !in_test || invalid)
        return;
    int factory = factory_work();
    int group = factory ? FactoryHash : PasswordHash;
    if (ZEND_CALL_NUM_ARGS(e) >= 2) {
        zval *algo = ZEND_CALL_ARG(e, 2);
        if (Z_TYPE_P(algo) == IS_STRING) {
            if (zend_string_equals_literal(Z_STR_P(algo), "2y"))
                group = factory ? FactoryBcrypt : Bcrypt;
            else if (zend_string_equals_literal(Z_STR_P(algo), "argon2i") ||
                     zend_string_equals_literal(Z_STR_P(algo), "argon2id"))
                group = factory ? FactoryArgon : Argon;
        }
    }
    char *site = factory ? context.factory_hash_site : context.hash_site;
    first_site(e, site, sizeof context.hash_site);
    enter(group, e);
}
/* Imported traits keep their source filename, but the scope is the consuming class. */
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
    if (!ce || !(ce->ce_flags & ZEND_ACC_LINKED))
        return 0;
    for (uint32_t j = 0; j < ce->num_interfaces; j++)
        if (zend_string_equals_literal(ce->interfaces[j]->name,
                                       "Doctrine\\Common\\DataFixtures\\FixtureInterface"))
            return 1;
    return 0;
}
#define IS(x) zend_string_equals_literal(f->common.function_name, x)
#define CL(x) zend_string_equals_literal(ce->name, x)
#define PRE(x) !strncmp(c, x, sizeof(x) - 1)
#define MATCH(x) return (zend_observer_fcall_handlers){b##x, leave}
#define NIL return (zend_observer_fcall_handlers){NULL, NULL}

/* Zend caches observers per method, but a test can also call its hooks by hand.
 * Classify the actual PHPUnit dispatch, not the attribute or method name alone. */
static void test_hook(zend_execute_data *e)
{
    zend_execute_data *caller = e->prev_execute_data;
    /* Newer PHPUnit versions dispatch through ReflectionMethod::invoke. */
    if (caller && caller->func && caller->func->type == ZEND_INTERNAL_FUNCTION)
        caller = caller->prev_execute_data;
    if (!caller || !caller->func || !caller->func->common.scope || !caller->func->common.function_name)
        return;
    zend_function *f = caller->func;
    zend_class_entry *ce = f->common.scope;
    if (!(CL("PHPUnit\\Framework\\TestCase") && IS("invokeHookMethods")) &&
        !(CL("PHPUnit\\Framework\\TestCase\\HookMethodInvoker") && IS("invokeMethodLevel")))
        return;
    zend_execute_data *phase = caller->prev_execute_data;
    if (!phase || !phase->func || phase->func->common.scope != ce || !phase->func->common.function_name)
        return;
    f = phase->func;
    if (IS("invokeBeforeTestHookMethods") || IS("invokeBeforeTest"))
        enter(Setup, e);
    else if (IS("invokeAfterTestHookMethods") || IS("invokeAfterTest"))
        enter(Teardown, e);
}

static zend_observer_fcall_handlers init(zend_execute_data *e)
{
    zend_function *f = e->func;
    if ((trace_fd < 0 && spool_fd < 0) || !f->common.function_name || (f->common.fn_flags & ZEND_ACC_GENERATOR))
        NIL;
    zend_class_entry *ce = f->common.scope;
    const char *n = ZSTR_VAL(f->common.function_name), *c = ce ? ZSTR_VAL(ce->name) : "";
    if (!*c) {
        if (IS("sleep") || IS("usleep") || IS("time_nanosleep") || IS("time_sleep_until"))
            MATCH(Sleep);
        if (IS("stream_select") || IS("proc_get_status") || IS("curl_multi_select"))
            MATCH(Poll);
        if (IS("proc_open"))
            MATCH(Spawn);
        if (IS("exec") || IS("shell_exec") || IS("system") || IS("passthru"))
            return (zend_observer_fcall_handlers){command, leave};
        if (IS("proc_close") || IS("pcntl_waitpid"))
            MATCH(Wait);
        if (f->type == ZEND_INTERNAL_FUNCTION) {
            if (IS("curl_exec") || IS("curl_multi_exec"))
                MATCH(OutboundHttp);
            if (IS("openssl_pkey_new") || IS("hash_pbkdf2") || IS("sodium_crypto_pwhash"))
                MATCH(CryptoKdf);
            if (IS("scandir") || IS("glob"))
                MATCH(FilesystemScan);
        }
        if (IS("password_hash"))
            return (zend_observer_fcall_handlers){hashing, leave};
        if (IS("password_verify"))
            MATCH(PasswordVerify);
        NIL;
    }
    /* Zend caches matches per function. Check the declaring class hierarchy,
     * not the first calling object (which could be an unrelated helper). */
    if (IS("setUp") || IS("tearDown")) {
        for (zend_class_entry *base = ce; base; base = base->parent) {
            if (zend_string_equals_literal(base->name, "PHPUnit\\Framework\\TestCase")) {
                if (IS("setUp"))
                    MATCH(Setup);
                MATCH(Teardown);
            }
        }
        NIL;
    }
    if (f->common.attributes &&
        (zend_get_attribute_str(f->common.attributes, ZEND_STRL("phpunit\\framework\\attributes\\before")) ||
         zend_get_attribute_str(f->common.attributes, ZEND_STRL("phpunit\\framework\\attributes\\after"))))
        return (zend_observer_fcall_handlers){test_hook, conditional_end};
    if (IS("refreshDatabase") && testing_trait(f, "/Foundation/Testing/LazilyRefreshDatabase.php"))
        MATCH(LazyRefresh);
    if ((IS("refreshDatabase") || IS("baseRefreshDatabase")) &&
        testing_trait(f, "/Foundation/Testing/RefreshDatabase.php"))
        MATCH(RefreshDatabase);
    if (IS("truncateDatabaseTables") && testing_trait(f, "/Foundation/Testing/DatabaseTruncation.php"))
        MATCH(DatabaseTruncation);
    if (IS("runDatabaseMigrations") && testing_trait(f, "/Foundation/Testing/DatabaseMigrations.php"))
        MATCH(DatabaseMigrations);
    if (IS("call") && testing_trait(f, "/Foundation/Testing/Concerns/MakesHttpRequests.php"))
        MATCH(Request);
    if (IS("beginDatabaseTransaction") && (testing_trait(f, "/Foundation/Testing/DatabaseTransactions.php") ||
                                           testing_trait(f, "/Foundation/Testing/RefreshDatabase.php")))
        MATCH(DatabaseTransactions);
    if (IS("load") && implements_fixture(ce))
        MATCH(DataFixtures);
    if (IS("load") && !PRE("Doctrine\\Common\\DataFixtures\\") &&
        (strstr(c, "\\DataFixtures\\") || strstr(c, "\\Fixtures\\")))
        MATCH(FixtureConvention);
    /* Zend caches even negative matches. A broad default callback would run
       for every function call; only known methods receive a begin/end pair. */
    switch (*c) {
        case 'G':
            if (CL("GuzzleHttp\\Client") && (IS("send") || IS("transfer")))
                MATCH(HttpClient);
            if (CL("GuzzleHttp\\Handler\\StreamHandler") && IS("__invoke"))
                MATCH(OutboundHttp);
            break;
        case 'R':
            if (CL("RecursiveDirectoryIterator") && (IS("__construct") || IS("getChildren")))
                MATCH(FilesystemScan);
            if (CL("Redis") && ce->type == ZEND_INTERNAL_CLASS && *n != '_')
                MATCH(Redis);
            break;
        case 'P':
            if (CL("Predis\\Client") && (IS("executeCommand") || IS("executeRaw")))
                MATCH(Redis);
            if (CL("Prophecy\\Prophet")) {
                if (IS("prophesize"))
                    MATCH(ProphecyCreate);
                if (IS("checkPredictions"))
                    MATCH(ProphecyVerify);
            }
            if (CL("Prophecy\\Prophecy\\MethodProphecy") && (IS("should") || IS("shouldHave")))
                MATCH(ProphecyExpect);
            if ((IS("run") && CL("PHPUnit\\Framework\\SeparateProcessTestRunner")) ||
                (IS("runInSeparateProcess") && CL("PHPUnit\\Framework\\TestRunner")) ||
                (IS("runTestJob") && CL("PHPUnit\\Util\\PHP\\AbstractPhpProcess")))
                return (zend_observer_fcall_handlers){isolation_parent, NULL};
            if (CL("PHPUnit\\Framework\\TestCase")) {
                if (IS("run"))
                    return (zend_observer_fcall_handlers){spool_fd >= 0 ? worker_case : bCase, leave};
                if (IS("runTest"))
                    MATCH(Body);
            }
            if (CL("PDO")) {
                if (IS("prepare"))
                    MATCH(Prepare);
                if (IS("query") || IS("exec"))
                    MATCH(Direct);
                if (IS("commit") || IS("rollBack") || IS("beginTransaction"))
                    MATCH(Transaction);
                if (IS("__construct") || IS("connect"))
                    MATCH(Connect);
            }
            if (CL("PDOStatement")) {
                if (IS("execute"))
                    MATCH(Execute);
                if (!strncmp(n, "fetch", 5))
                    MATCH(Fetch);
            }
            break;
        case 'I':
        case 'O':
        case 'L':
            if (PRE("Illuminate\\") || PRE("Orchestra\\Testbench\\") || PRE("Laravel\\BrowserKitTesting\\")) {
                if (CL("Illuminate\\Http\\Client\\PendingRequest") && IS("send"))
                    MATCH(HttpClient);
                if (CL("Illuminate\\Redis\\Connections\\Connection") && IS("command"))
                    MATCH(Redis);
                if (CL("Illuminate\\Mail\\Mailer") && IS("sendSymfonyMessage"))
                    MATCH(Mailer);
                if (CL("Illuminate\\View\\Engines\\CompilerEngine") && IS("get"))
                    MATCH(Blade);
                if (CL("Illuminate\\View\\Compilers\\BladeCompiler") &&
                    (IS("compile") || IS("compileString") || IS("render")))
                    MATCH(Blade);
                if (CL("Illuminate\\Bus\\Dispatcher") && (IS("dispatchSync") || IS("dispatchNow")))
                    MATCH(Bus);
                if (CL("Illuminate\\Queue\\SyncQueue") && IS("executeJob"))
                    MATCH(Bus);
                if (IS("refreshApplication"))
                    MATCH(AppRefresh);
                if (IS("call") && PRE("Laravel\\BrowserKitTesting\\"))
                    MATCH(Request);
                if (CL("Illuminate\\Foundation\\Application")) {
                    if (IS("boot"))
                        MATCH(AppBoot);
                    if (IS("bootstrapWith"))
                        MATCH(AppBootstrap);
                }
                if (IS("handle")) {
                    if (CL("Illuminate\\Database\\Console\\Migrations\\FreshCommand"))
                        MATCH(MigrateFresh);
                    if (CL("Illuminate\\Database\\Console\\Migrations\\MigrateCommand"))
                        MATCH(Migrate);
                    if (CL("Illuminate\\Database\\Console\\Migrations\\RollbackCommand"))
                        MATCH(Rollback);
                }
                if (CL("Illuminate\\Database\\Connection")) {
                    if (IS("run"))
                        MATCH(Connection);
                    if (IS("event"))
                        return (zend_observer_fcall_handlers){query_event, conditional_end};
                    if (IS("logQuery"))
                        return (zend_observer_fcall_handlers){collector_begin, conditional_end};
                }
                if (CL("Illuminate\\Database\\Eloquent\\Model")) {
                    if (IS("save") || IS("delete") || IS("refresh") || IS("newFromBuilder"))
                        MATCH(EloquentModel);
                    if (IS("getRelationshipFromMethod"))
                        MATCH(LazyLoad);
                }
                if (CL("Illuminate\\Database\\Eloquent\\Builder") &&
                    (IS("get") || IS("create") || IS("update") || IS("delete") || IS("firstOrCreate")))
                    MATCH(EloquentBuilder);
                if (CL("Illuminate\\Database\\Eloquent\\Factories\\Factory")) {
                    if (IS("create") || IS("make") || IS("raw"))
                        MATCH(Factory);
                    if (IS("makeInstance"))
                        MATCH(FactoryItem);
                }
                if (PRE("Illuminate\\Hashing\\") && (IS("make") || IS("check")))
                    MATCH(LaravelHash);
            }
            break;
        case 'D':
            /* initialize() is also called for already hydrated JOIN FETCH results. */
            if (CL("Doctrine\\ORM\\PersistentCollection") && IS("doInitialize"))
                MATCH(DoctrineLazyLoad);
            if (CL("Doctrine\\ORM\\Persisters\\Entity\\BasicEntityPersister") && IS("loadById"))
                return (zend_observer_fcall_handlers){proxy_begin, proxy_end};
            if (CL("Doctrine\\ORM\\UnitOfWork")) {
                if (IS("computeChangeSets"))
                    MATCH(Scan);
                if (IS("computeChangeSet"))
                    return (zend_observer_fcall_handlers){entity, leave};
                if (IS("recomputeSingleEntityChangeSet"))
                    MATCH(Recompute);
                if (IS("createEntity"))
                    MATCH(Hydrate);
                if (IS("commit"))
                    MATCH(Write);
            }
            if (CL("Doctrine\\ORM\\EntityManager")) {
                if (IS("flush"))
                    MATCH(Flush);
                if (IS("persist") || IS("remove"))
                    MATCH(Write);
                if (IS("clear"))
                    MATCH(Clear);
                if (IS("find") || IS("refresh"))
                    MATCH(Read);
            }
            if (PRE("Doctrine\\ORM\\Internal\\Hydration\\") && (IS("hydrateAll") || IS("hydrateRowData")))
                MATCH(Hydrate);
            if (PRE("Doctrine\\") &&
                (IS("loadMetadata") || IS("doLoadMetadata") || IS("getAllMetadata") || IS("getProxy")))
                MATCH(Metadata);
            if (PRE("Doctrine\\ORM\\") &&
                (IS("execute") || IS("load") || IS("loadAll") || IS("parse") || IS("loadCollection")))
                MATCH(Read);
            if ((CL("Doctrine\\DBAL\\Logging\\Connection") && (IS("query") || IS("exec"))) ||
                (CL("Doctrine\\DBAL\\Logging\\Statement") && IS("execute")))
                MATCH(DoctrineLogger);
            if (PRE("Doctrine\\DBAL\\") &&
                (IS("executeQuery") || IS("executeStatement") || IS("execute") || IS("prepare")))
                MATCH(DBAL);
            if (PRE("Doctrine\\Common\\DataFixtures\\"))
                MATCH(DataFixtures);
            break;
        case 'M':
            if (CL("Mockery\\Container")) {
                if (IS("mock"))
                    MATCH(MockCreate);
                if (IS("mockery_verify"))
                    MATCH(MockVerify);
            }
            if (CL("Mockery\\Expectation")) {
                if (IS("__construct"))
                    MATCH(MockExpect);
                if (IS("verify"))
                    MATCH(MockCheck);
            }
            break;
        case 'F':
            if (CL("FilesystemIterator") && IS("rewind"))
                MATCH(FilesystemScan);
            if (CL("Faker\\Generator") &&
                (IS("format") || IS("numberBetween") || !strncmp(n, "random", 6) || IS("mimeType") ||
                 IS("fileExtension") || IS("filePath") || !strncmp(n, "blood", 5) || IS("ean13") ||
                 IS("ean8") || IS("isbn10") || IS("isbn13") || IS("semver")))
                MATCH(Faker);
            if (PRE("Fidry\\AliceDataFixtures\\"))
                MATCH(Alice);
            break;
        case 'H':
        case 'N':
            if (PRE("Nelmio\\Alice\\") || PRE("Hautelook\\AliceBundle\\"))
                MATCH(Alice);
            break;
        case 'Z':
            if (PRE("Zenstruck\\Foundry\\") &&
                (IS("create") || IS("createOne") || IS("createMany") || IS("flushAfter") || IS("save")))
                MATCH(Foundry);
            break;
        case 'C':
            if (CL("Cake\\ORM\\Table") &&
                (IS("get") || IS("find") || IS("save") || IS("delete") || IS("loadInto") || IS("newEntity")))
                MATCH(CakeTable);
            if (CL("Cake\\ORM\\Query\\SelectQuery") && IS("all"))
                MATCH(CakeQuery);
            if (CL("Cake\\Database\\Connection") && (IS("execute") || IS("run")))
                MATCH(CakeConnection);
            if (PRE("Cake\\TestSuite\\Fixture\\") && (IS("setupTest") || IS("teardownTest")))
                MATCH(CakeFixture);
            if (PRE("Container") && IS("load"))
                MATCH(Container);
            if (CL("Composer\\Autoload\\ClassLoader") && IS("loadClass"))
                MATCH(Autoload);
            break;
        case 'S':
            if (CL("Symfony\\Bridge\\Doctrine\\Middleware\\Debug\\DebugDataHolder") && IS("addQuery"))
                MATCH(DoctrineDebug);
            if (CL("Symfony\\Component\\HttpKernel\\Profiler\\Profiler")) {
                if (IS("collect"))
                    return (zend_observer_fcall_handlers){collector_begin, conditional_end};
                if (IS("saveProfile"))
                    MATCH(SymfonyProfiler);
            }
            if (CL("Symfony\\Component\\Finder\\Finder") && (IS("getIterator") || IS("count")))
                MATCH(FilesystemScan);
            if (IS("request") && (CL("Symfony\\Component\\HttpClient\\CurlHttpClient") ||
                                  CL("Symfony\\Component\\HttpClient\\NativeHttpClient")))
                MATCH(HttpClient);
            if (CL("Symfony\\Component\\HttpClient\\Response\\NativeResponse") && IS("open"))
                MATCH(OutboundHttp);
            /* Observe delivery, not a Mailer::send that only enqueues via Messenger. */
            if (CL("Symfony\\Component\\Mailer\\Transport\\AbstractTransport") && IS("send"))
                MATCH(Mailer);
            if (CL("Symfony\\Component\\HttpKernel\\Kernel")) {
                if (IS("boot") || IS("shutdown") || IS("preBoot") || IS("reboot"))
                    MATCH(Kernel);
                if (IS("initializeContainer"))
                    MATCH(InitContainer);
                if (IS("buildContainer") || IS("dumpContainer"))
                    MATCH(Compile);
            }
            if (CL("Symfony\\Component\\DependencyInjection\\ContainerBuilder") && IS("compile"))
                MATCH(Compile);
            if ((CL("Symfony\\Component\\BrowserKit\\AbstractBrowser") ||
                 CL("Symfony\\Component\\BrowserKit\\Client")) &&
                IS("request"))
                MATCH(Request);
            if (CL("Symfony\\Component\\Process\\Process") && IS("wait"))
                MATCH(Wait);
            if (PRE("Symfony\\Component\\PasswordHasher\\"))
                MATCH(Hasher);
            if (PRE("Symfony\\Component\\Validator\\") && IS("validate"))
                MATCH(Validator);
            if (PRE("Symfony\\Component\\Serializer\\") &&
                (IS("serialize") || IS("deserialize") || IS("normalize")))
                MATCH(Serializer);
            if (PRE("Symfony\\Component\\Messenger\\") && IS("dispatch"))
                MATCH(Messenger);
            break;
        case 'T':
            if (PRE("Twig\\") && (IS("render") || IS("display") || IS("loadTemplate")))
                MATCH(Twig);
            break;
    }
    NIL;
}

static int collect(void)
{
    enter(GC, NULL);
    int n = old_gc();
    if (trace_fd >= 0 && in_test && !invalid && n > 0)
        context.collected += (unsigned)n;
    leave(NULL, NULL);
    return n;
}

/* Collision starts [PHP_BINARY, runner, ...] via Symfony Process. Keep the
 * writer close-on-exec for everything else, including bootstrap helpers.
 * Artisan never installs case observers or writes a footer. */
ZEND_TLS int relay_fd = -1;
ZEND_TLS zend_execute_data *handoff;

static void before_spawn(zend_execute_data *e)
{
    if (relay_fd < 0 || handoff || getpid() != owner || !ZEND_CALL_NUM_ARGS(e))
        return;
    zval *command = ZEND_CALL_ARG(e, 1);
    if (Z_TYPE_P(command) != IS_ARRAY)
        return;
    zval *php = zend_hash_index_find(Z_ARRVAL_P(command), 0);
    zval *script = zend_hash_index_find(Z_ARRVAL_P(command), 1);
    if (!php || Z_TYPE_P(php) != IS_STRING || !PG(php_binary) || strcmp(Z_STRVAL_P(php), PG(php_binary)) ||
        !script || Z_TYPE_P(script) != IS_STRING)
        return;
    if ((zend_string_equals_literal(Z_STR_P(script), "vendor/phpunit/phpunit/phpunit") ||
         zend_string_equals_literal(Z_STR_P(script), "vendor/pestphp/pest/bin/pest")) &&
        fcntl(relay_fd, F_SETFD, 0) == 0)
        handoff = e;
}

static void after_spawn(zend_execute_data *e, zval *value)
{
    (void)value;
    if (handoff == e) {
        close(relay_fd);
        relay_fd = -1;
        handoff = NULL;
    }
}

static zend_observer_fcall_handlers relay(zend_execute_data *e)
{
    zend_function *f = e->func;
    if (!f->common.scope && f->common.function_name && IS("proc_open"))
        return (zend_observer_fcall_handlers){before_spawn, after_spawn};
    NIL;
}

/* A helper can have its own pipe at the same descriptor number. Match the
 * original writer, not merely its number, before touching any child FD. */
static int artisan_endpoint(int fd, int parent)
{
    struct stat status;
    char id[64] = "";
    if (fd >= 3 && fstat(fd, &status) == 0 && S_ISFIFO(status.st_mode))
        snprintf(id, sizeof id, "%llu:%llu", (unsigned long long)status.st_dev, (unsigned long long)status.st_ino);
    if (parent)
        return *id && setenv("DAWDLE_PIPE_ID", id, 1) == 0;

    const char *expected = getenv("DAWDLE_PIPE_ID");
    int match = *id && expected && !strcmp(id, expected);
    /* Restore the scan list before PHP populates $_SERVER and $_ENV. */
    const char *original = getenv("DAWDLE_ORIGINAL_SCAN");
    if (original)
        setenv("PHP_INI_SCAN_DIR", original, 1);
    else
        unsetenv("PHP_INI_SCAN_DIR");
    unsetenv("DAWDLE_ORIGINAL_SCAN");
    unsetenv("DAWDLE_MODULE");
    unsetenv("DAWDLE_PIPE_ID");
    unsetenv("DAWDLE_PIPE");
    return match;
}

static void connect_pipe(const char *pipe)
{
    if (!*pipe || pipe[strspn(pipe, "0123456789")])
        return;
    long fd = strtol(pipe, NULL, 10);
    if (fd < 3 || fd > INT_MAX)
        return;
    zend_long artisan = 0;
    struct stat status;
    if (getenv("DAWDLE_MODULE")) {
        cfg_get_long("dawdle.artisan", &artisan);
        if (!artisan_endpoint((int)fd, artisan != 0))
            return;
    } else if (fstat((int)fd, &status) != 0 || !S_ISFIFO(status.st_mode))
        return;
    int flags = fcntl((int)fd, F_GETFL);
    if (flags < 0 || (flags & O_ACCMODE) != O_WRONLY || fcntl((int)fd, F_SETFD, FD_CLOEXEC) < 0)
        return;
    if (artisan) {
        relay_fd = (int)fd;
        zend_observer_fcall_register(relay);
        return;
    }
    trace_fd = (int)fd;
    unsetenv("DAWDLE_PIPE");
}

static int private_spool(const char *path)
{
    int fd = open(path, O_RDONLY | O_DIRECTORY | O_NOFOLLOW | O_CLOEXEC);
    if (fd < 0)
        return -1;
    struct stat status;
    if (fstat(fd, &status) == 0 && status.st_uid == geteuid() && (status.st_mode & 0777) == 0700) {
        const char *expected = getenv("DAWDLE_SPOOL_ID");
        char id[64];
        snprintf(id, sizeof id, "%llu:%llu", (unsigned long long)status.st_dev, (unsigned long long)status.st_ino);
        if (expected ? !strcmp(id, expected) : !getenv("DAWDLE_MODULE"))
            return fd;
    }
    close(fd);
    return -1;
}

/* A stray env variable must not prevent an unrelated PHP CLI from starting. */
PHP_MINIT_FUNCTION(dawdle)
{
    (void)type;
    (void)module_number;
    if (strcmp(sapi_module.name, "cli"))
        return SUCCESS;
    const char *pipe = getenv("DAWDLE_PIPE");
    const char *spool = getenv("DAWDLE_SPOOL_DIR");
    owner = getpid();
    if (pipe)
        connect_pipe(pipe);
    else if (spool && *spool) {
        spool_fd = private_spool(spool);
        spooling = spool_fd >= 0;
    }
    if (trace_fd < 0 && spool_fd < 0)
        return SUCCESS;
    outside_resume(now());
    zend_observer_fcall_register(init);
    zend_observer_fiber_switch_register(switch_fiber);
    old_gc = gc_collect_cycles;
    gc_collect_cycles = collect;
    return SUCCESS;
}

PHP_MSHUTDOWN_FUNCTION(dawdle)
{
    (void)type;
    (void)module_number;
    if (gc_collect_cycles == collect)
        gc_collect_cycles = old_gc;
    return SUCCESS;
}

PHP_RSHUTDOWN_FUNCTION(dawdle)
{
    (void)type;
    (void)module_number;
    if (spool_fd >= 0) {
        close(spool_fd);
        spool_fd = -1;
    }
    if (relay_fd >= 0) {
        close(relay_fd);
        relay_fd = -1;
    }
    if (trace_fd >= 0) {
        if (getpid() == owner) {
            if (in_test) {
                if (!invalid)
                    invalid = "aborted";
                exclude_case();
            }
            ns t = now();
            if (parked) {
                parked = NULL;
                outside_resume(t);
            }
            outside_pause(t);
            write_outside(t);
            byte('E');
            byte('N');
            byte('D');
            byte('\n');
            drain();
        }
        if (trace_fd >= 0)
            close(trace_fd);
        trace_fd = -1;
    }
    return SUCCESS;
}

PHP_MINFO_FUNCTION(dawdle)
{
    (void)zend_module;
    php_info_print_table_start();
    php_info_print_table_row(2, "Dawdle version", PHP_DAWDLE_VERSION);
    php_info_print_table_row(2, "Profiler", trace_fd < 0 ? "inactive (use the Dawdle CLI)" : "active");
    php_info_print_table_end();
}
zend_module_entry dawdle_module_entry = {STANDARD_MODULE_HEADER,
                                         "dawdle",
                                         NULL,
                                         PHP_MINIT(dawdle),
                                         PHP_MSHUTDOWN(dawdle),
                                         NULL,
                                         PHP_RSHUTDOWN(dawdle),
                                         PHP_MINFO(dawdle),
                                         PHP_DAWDLE_VERSION,
                                         STANDARD_MODULE_PROPERTIES};
#ifdef COMPILE_DL_DAWDLE
ZEND_GET_MODULE(dawdle)
#endif

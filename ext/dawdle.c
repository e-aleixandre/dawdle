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
#include "Zend/zend_gc.h"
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
    X(Twig) X(Validator) X(Serializer) X(Messenger) X(Autoload) X(DoctrineLazyLoad) X(HttpClient) \
    X(OutboundHttp) X(Redis) X(CryptoKdf) X(Mailer) X(Blade) X(Bus) X(FilesystemScan) X(Other)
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
#define MAX_FACTORIES 64

/* Only these contiguous groups carry a call site. Initialize on first use, not per case. */
static char sites[FilesystemScan - OutboundHttp + 1][1024];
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
    ns start;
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
/* Only the main CLI thread gets a pipe. Other threads must never touch case state. */
ZEND_TLS int trace_fd = -1;
static uint32_t generation;
static char file[1024], label[512], method[256], sleep_file[1024];

struct reads {
    unsigned ops, peak, slot;
    ns pdo;
    char site[1024];
};
static struct {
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
} context;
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
    field(sleep_file);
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
    for (int i = 0; i < COUNT; i++)
        if (calls[i] || exclusive[i]) {
            byte('G');
            field(names[i]);
            number(calls[i]);
            number(exclusive[i]);
            number(inclusive[i]);
            if (boundary(i))
                field(sites[i - OutboundHttp]);
            if (i == Redis)
                number(context.redis_sweeps);
            if (i == OutboundHttp)
                number(context.curl_wait);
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
/* The first query inside a factory can trigger an unrelated lazy schema reset. */
static inline int resetting(void)
{
    return active[RefreshDatabase] || active[DatabaseMigrations] || active[MigrateFresh] || active[Migrate] ||
           active[Rollback];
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
/* Store only bounded, in-process equality tags. Never export SQL or its hashes. */
static void sql(zend_execute_data *e)
{
    if (!ZEND_CALL_NUM_ARGS(e))
        return;
    zval *z = ZEND_CALL_ARG(e, 1);
    if (Z_TYPE_P(z) != IS_STRING)
        return;
    uint64_t hash = ZSTR_HASH(Z_STR_P(z));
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
        const char *q = Z_STRVAL_P(z);
        q += strspn(q, " \r\n\t");
        int select = !strncasecmp(q, "SELECT", 6) && q[6] && strchr(" \r\n\t", q[6]);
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

static inline void tick(ns t)
{
    int g = stack[depth - 1].group;
    ns d = t - prior;
    exclusive[g] += d;
    prior = t;
    /* PDO groups form a contiguous block in GROUPS. */
    if (g >= Prepare && g <= Transaction) {
        if (factory_work())
            context.factory_pdo += d;
        else {
            struct reads *r = app_scope();
            if (r)
                r->pdo += d;
        }
    }
    if (active[Setup])
        in_setup += d;
    if (active[Request])
        in_http += d;
}

/* Read declared storage only, without invoking property hooks or user code. */
static zval *test_property(zend_execute_data *e, const char *name)
{
    zend_property_info *pi = zend_hash_str_find_ptr(&e->func->common.scope->properties_info, name, strlen(name));
    if (!pi || (pi->flags & ZEND_ACC_STATIC) || pi->offset < OBJ_PROP_TO_OFFSET(0))
        return NULL;
#if PHP_VERSION_ID >= 80400
    if ((pi->flags & ZEND_ACC_VIRTUAL) || pi->offset == ZEND_VIRTUAL_PROPERTY_OFFSET)
        return NULL;
#endif
    return OBJ_PROP(Z_OBJ(e->This), pi->offset);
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
}

static void switch_fiber(zend_fiber_context *from, zend_fiber_context *to)
{
    (void)from;
    (void)to;
    if (trace_fd >= 0 && in_test && !invalid)
        invalid = "fiber";
}

static void begin_case(zend_execute_data *e, ns t)
{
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
    sleep_file[0] = 0;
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
        zval *value = test_property(e, properties[i]);
        if (value && Z_TYPE_P(value) == IS_STRING) {
            snprintf(method, sizeof method, "%s", Z_STRVAL_P(value));
            break;
        }
    }
    zval *isolated = test_property(e, "runTestInSeparateProcess");
    zval *isolated_class = test_property(e, "runClassInSeparateProcess");
    if ((isolated && Z_TYPE_P(isolated) == IS_TRUE) || (isolated_class && Z_TYPE_P(isolated_class) == IS_TRUE))
        invalid = "process_isolation";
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
    if (g == OutboundHttp && zend_string_equals_literal(e->func->common.function_name, "curl_multi_exec"))
        context.curl_multi = 1;
    ++calls[g];
}

static void enter(int g, zend_execute_data *e)
{
    if (trace_fd < 0 || (!in_test && g != Case) || invalid)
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
    if (g == Direct || g == Prepare)
        sql(e);
    if (g == Direct || g == Execute) {
        if (factory_work())
            context.factory_ops++;
        else {
            struct reads *r = app_scope();
            if (r)
                r->ops++;
        }
    }
    if (g == Request && !active[Request]) {
        ++context.request_id;
        memset(&context.request, 0, sizeof context.request);
    }
    if (g == LazyLoad || g == DoctrineLazyLoad)
        first_site(e, context.lazy_site, sizeof context.lazy_site);
    if (g == Factory || g == Foundry)
        stack[depth].factory = factory_begin(g, e);
    if (g == Sleep && !sleep_file[0]) {
        zend_execute_data *p = e->prev_execute_data;
        if (p && p->func && p->func->type == ZEND_USER_FUNCTION && p->opline) {
            snprintf(sleep_file, sizeof sleep_file, "%s:%u", ZSTR_VAL(p->func->op_array.filename),
                     p->opline->lineno);
        }
    }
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
    if (trace_fd < 0 || !in_test)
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
    if (!--active[g])
        inclusive[g] += t - stack[depth].start;
    /* Multi-cURL waits between exec calls. Keep the existing Poll layer intact. */
    if (g == Poll && context.curl_multi && !active[OutboundHttp] &&
        zend_string_equals_literal(e->func->common.function_name, "curl_multi_select"))
        context.curl_wait += t - stack[depth].start;
    if ((g == LazyLoad || g == DoctrineLazyLoad) && !active[LazyLoad] && !active[DoctrineLazyLoad])
        context.lazy += t - stack[depth].start;
    if ((g == Factory || g == Foundry) && stack[depth].factory >= 0)
        factory_end(stack[depth].factory, t - stack[depth].start);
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
    }
}
#define CALLBACK(x)                                                                                          \
    static inline ZEND_ATTRIBUTE_UNUSED void b##x(zend_execute_data *e)                                      \
    {                                                                                                        \
        enter(x, e);                                                                                         \
    }
GROUPS(CALLBACK)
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

static void statement(zend_execute_data *e)
{
    if (trace_fd < 0 || !in_test || invalid)
        return;
    int group = Direct;
    if (ZEND_CALL_NUM_ARGS(e) && Z_TYPE_P(ZEND_CALL_ARG(e, 1)) == IS_STRING) {
        const char *q = Z_STRVAL_P(ZEND_CALL_ARG(e, 1));
        while (*q == ' ' || *q == '\t' || *q == '\n')
            ++q;
        if (!strncasecmp(q, "SAVEPOINT ", 10) || !strncasecmp(q, "RELEASE SAVEPOINT ", 18) ||
            !strncasecmp(q, "ROLLBACK TO ", 12))
            group = Transaction;
    }
    enter(group, e);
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

static zend_observer_fcall_handlers init(zend_execute_data *e)
{
    zend_function *f = e->func;
    if (trace_fd < 0 || !f->common.function_name || (f->common.fn_flags & ZEND_ACC_GENERATOR))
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
        if (IS("proc_close") || IS("exec") || IS("shell_exec") || IS("system") || IS("passthru") ||
            IS("pcntl_waitpid"))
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
    if (IS("refreshDatabase") && testing_trait(f, "/Foundation/Testing/LazilyRefreshDatabase.php"))
        MATCH(LazyRefresh);
    if ((IS("refreshDatabase") || IS("baseRefreshDatabase")) &&
        testing_trait(f, "/Foundation/Testing/RefreshDatabase.php"))
        MATCH(RefreshDatabase);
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
            if (CL("PHPUnit\\Framework\\TestCase")) {
                if (IS("run"))
                    MATCH(Case);
                if (IS("runTest"))
                    MATCH(Body);
            }
            if (CL("PDO")) {
                if (IS("prepare"))
                    MATCH(Prepare);
                if (IS("query") || IS("exec"))
                    return (zend_observer_fcall_handlers){statement, leave};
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
                if (CL("Illuminate\\Database\\Connection") && IS("run"))
                    MATCH(Connection);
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

/* Validate the controller endpoint before installing any hooks. A stray env
 * variable must not prevent an otherwise unrelated PHP CLI from starting. */
PHP_MINIT_FUNCTION(dawdle)
{
    (void)type;
    (void)module_number;
    const char *pipe = getenv("DAWDLE_PIPE");
    if (!pipe || strcmp(sapi_module.name, "cli") || !*pipe || pipe[strspn(pipe, "0123456789")])
        return SUCCESS;
    long fd = strtol(pipe, NULL, 10);
    if (fd < 3 || fd > INT_MAX)
        return SUCCESS;
    zend_long artisan = 0;
    struct stat status;
    if (getenv("DAWDLE_MODULE")) {
        cfg_get_long("dawdle.artisan", &artisan);
        if (!artisan_endpoint((int)fd, artisan != 0))
            return SUCCESS;
    } else if (fstat((int)fd, &status) != 0 || !S_ISFIFO(status.st_mode))
        return SUCCESS;
    int flags = fcntl((int)fd, F_GETFL);
    if (flags < 0 || (flags & O_ACCMODE) != O_WRONLY || fcntl((int)fd, F_SETFD, FD_CLOEXEC) < 0)
        return SUCCESS;
    owner = getpid();
    if (artisan) {
        relay_fd = (int)fd;
        zend_observer_fcall_register(relay);
        return SUCCESS;
    }
    trace_fd = (int)fd;
    unsetenv("DAWDLE_PIPE");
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

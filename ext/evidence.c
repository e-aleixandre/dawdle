/* Evidence a case collects beyond its group times: SQL templates and reads,
 * schema resets and stalls, factories, sleeps and HTTP retries, boundary
 * call sites, lazy loads, password hashing and Doctrine change-set scans.
 * Everything is bounded and cleared when a case begins. */
#ifdef HAVE_CONFIG_H
#include "config.h"
#endif
#include "probe.h"
#include "Zend/zend_alloc.h"
#include "ext/standard/php_password.h"
#include <ctype.h>
#include <unistd.h>

struct evidence probe_evidence;
struct sql_table probe_sql;
struct scans probe_scans;
struct factory_class probe_factories[MAX_FACTORIES];
/* Cleared on a boundary's first call in each case, not when the case begins. */
static struct slowest boundary_sites[BOUNDARIES];

/* Sleeps, outermost lazy loads and requested garbage collections add up by
 * application caller, so a case names the line that took its time, not its
 * first call. Callers past the table's end are not attributed. */
#define MAX_TIMED_SITES 32
struct timed_sites {
    unsigned count;
    struct {
        const zend_string *file; /* Compared by address only; at worst two callers merge. NULL: vendor code only. */
        uint32_t line;
        unsigned calls;
        ns time;
        struct site site;
    } rows[MAX_TIMED_SITES];
};
static struct timed_sites sleep_sites, lazy_sites, gc_sites;
static struct slowest stream_site;

#define ACTIVE(g) probe_case.time.active[g]

/* The working directory at startup: a project checked out below a vendor
 * directory, such as a package under development, is not vendor code. */
static char cwd[MAXPATHLEN];
static size_t cwd_len;

void evidence_start(void)
{
    cwd_len = getcwd(cwd, sizeof cwd) ? strlen(cwd) : 0;
}

/* Ignore vendor and cache directories above the checkout itself. */
static const char *project_path(const char *path)
{
    return cwd_len && !strncmp(path, cwd, cwd_len) && path[cwd_len] == '/' ? path + cwd_len : path;
}

int vendor_path(const char *path)
{
    return strstr(project_path(path), "/vendor/") != NULL;
}

/* Starting the application or resetting the database: framework work that
 * the boot and reset layers report, never a fixture's or a hook's. */
static inline int framework_work(void)
{
    return ACTIVE(Kernel) || ACTIVE(Compile) || ACTIVE(BuildContainer) || ACTIVE(AppRefresh) || ACTIVE(AppBootstrap) ||
           ACTIVE(AppBoot) || ACTIVE(LazyRefresh) || ACTIVE(DatabaseTransactions) || resetting();
}

/* A tiny fixture should not inherit the cost of starting the application. */
static inline int building_scenario(void)
{
    return ACTIVE(Setup) && !framework_work();
}

/* The innermost open lifecycle hook that accrues time and statements now, or NULL. */
static inline struct lifecycle_hook *current_hook(void)
{
    const struct evidence *ev = &probe_evidence;
    int h = ev->lifecycle.depth ? ev->lifecycle.open[ev->lifecycle.depth - 1].hook : -1;
    return h >= 0 && !framework_work() ? &probe_evidence.lifecycle.hooks[h] : NULL;
}

/* The first query inside a factory can trigger an unrelated lazy schema reset. */
static inline int factory_work(void)
{
    return ACTIVE(Factory) && !resetting();
}

/* Reads made by the application under test, not by fixtures or resets. */
static inline struct reads *app_scope(void)
{
    if (!ACTIVE(Body) || ACTIVE(Setup) || ACTIVE(Teardown) || ACTIVE(Factory) || ACTIVE(Foundry) || ACTIVE(Alice) ||
        ACTIVE(DataFixtures) || ACTIVE(FixtureConvention) || ACTIVE(CakeFixture) || ACTIVE(LazyRefresh) ||
        ACTIVE(DatabaseTransactions) || resetting())
        return NULL;
    return ACTIVE(Request) ? &probe_evidence.reads.request : &probe_evidence.reads.body;
}

void evidence_reset(void)
{
    /* Treat stale SQL slots as empty. Only clear the table on wraparound. */
    if (++probe_sql.generation == 0) {
        memset(probe_sql.slots, 0, sizeof probe_sql.slots);
        probe_sql.generation = 1;
    }
    probe_sql.calls = probe_sql.distinct = probe_sql.repeats = probe_sql.peak = 0;
    probe_scans.count = 0;
    probe_scans.epoch++;
    sleep_sites.count = lazy_sites.count = gc_sites.count = 0;
    stream_site = (struct slowest){0};
    memset(&probe_evidence, 0, sizeof probe_evidence);
    probe_evidence.memory.start = zend_memory_usage(0);
    probe_evidence.memory.peak_start = zend_memory_peak_usage(0);
}

/* One half of a Composer package name: lowercase letters, digits and
 * "_.-", starting with a letter or digit. Hidden tool directories such as
 * vendor/bin/.phpunit are not packages. */
static int package_segment(const char *s, size_t n)
{
    if (!n || !isalnum((unsigned char)*s))
        return 0;
    for (size_t i = 0; i < n; i++)
        if (isupper((unsigned char)s[i]) || (!isalnum((unsigned char)s[i]) && !strchr("_.-", s[i])))
            return 0;
    return 1;
}

/* The Composer package of a vendor path: the two segments after its last
 * "/vendor/". Returns the name's length, 0 if the path names no package. */
static size_t vendor_package(const char *path, const char **name)
{
    const char *p = NULL;
    for (const char *q = strstr(path, "/vendor/"); q; q = strstr(q + 1, "/vendor/"))
        p = q + strlen("/vendor/");
    const char *slash = p ? strchr(p, '/') : NULL;
    const char *end = slash ? strchr(slash + 1, '/') : NULL;
    if (!end || !package_segment(p, (size_t)(slash - p)) || !package_segment(slash + 1, (size_t)(end - slash - 1)))
        return 0;
    *name = p;
    return (size_t)(end - p);
}

/* Append a word to a space-separated list once; a word that no longer fits is dropped, not cut. */
static void add_word(char *list, size_t size, const char *name, size_t n)
{
    for (const char *t = list; *t;) {
        size_t len = strcspn(t, " ");
        if (len == n && !strncmp(t, name, n))
            return;
        t += len + (t[len] == ' ');
    }
    size_t used = strlen(list);
    if (used + (used > 0) + n >= size)
        return;
    if (used)
        list[used++] = ' ';
    memcpy(list + used, name, n);
    list[used + n] = 0;
}

/* A DBAL driver, connection or statement, such as an application's driver
 * middleware, only carries SQL to the database: it is never the SQL's site. */
static int dbal_transport(const zend_class_entry *ce)
{
    if (!ce || !(ce->ce_flags & ZEND_ACC_LINKED))
        return 0;
    for (uint32_t i = 0; i < ce->num_interfaces; i++) {
        const zend_string *name = ce->interfaces[i]->name;
        if (zend_string_equals_literal_ci(name, "Doctrine\\DBAL\\Driver") ||
            zend_string_equals_literal_ci(name, "Doctrine\\DBAL\\Driver\\Connection") ||
            zend_string_equals_literal_ci(name, "Doctrine\\DBAL\\Driver\\Statement"))
            return 1;
    }
    return 0;
}

/* Symfony dumps services and proxies together under Container<hash>/.
 * A filename alone cannot distinguish a dump from application code. */
static int generated_cache(const char *path)
{
    const char *cache = strstr(path, "/cache/");
    if (!cache)
        return 0;
    if (strstr(path, "/var/cache/"))
        return 1;
    for (const char *p = strstr(cache, "/Container"); p; p = strstr(p + 1, "/Container")) {
        const char *id = p + strlen("/Container");
        const char *end = id;
        while (isalnum((unsigned char)*end))
            ++end;
        if (end - id >= 6 && *end == '/')
            return 1;
    }
    return 0;
}

/* A frame of PHP code with a real source file; generated and eval'd code have none. */
static const char *source_path(const zend_execute_data *p)
{
    if (!p->func || p->func->type != ZEND_USER_FUNCTION || !p->opline)
        return NULL;
    const char *path = ZSTR_VAL(p->func->op_array.filename);
    const char *local = project_path(path);
    return strstr(path, "eval()") || strstr(local, "/__CG__") || strstr(path, "://") || generated_cache(local) ? NULL : path;
}

/* For both native and VarExporter ghosts, ProxyFactory's initializer takes
 * the object first. Only step past a method on that very object: an external
 * property read, even from another entity of the same class, is the site. */
static int ghost_method(zend_execute_data *e, const zend_execute_data *caller)
{
    if (Z_TYPE(caller->This) != IS_OBJECT || !zend_string_equals_literal(e->func->common.function_name, "loadById"))
        return 0;
    zend_execute_data *init = e->prev_execute_data;
    zval *object = ZEND_CALL_NUM_ARGS(init) ? ZEND_CALL_ARG(init, 1) : NULL;
    return object && Z_TYPE_P(object) == IS_OBJECT && Z_OBJ_P(object) == Z_OBJ(caller->This);
}

enum caller_mode { CALLER_APP, CALLER_SQL, CALLER_LAZY };

/* Resolve the site and its package chain together, including vendor frames
 * between a ghost's getter and its caller. Keep the getter as a fallback. */
static zend_execute_data *app_caller(zend_execute_data *e, char *packages, enum caller_mode mode)
{
    zend_execute_data *getter = NULL;
    size_t before_getter = 0;
    packages[0] = 0;
    zend_execute_data *p = e->prev_execute_data;
    for (int i = 0; p && i < 64; i++, p = p->prev_execute_data) {
        const char *path = source_path(p), *name;
        if (!path)
            continue;
        if (vendor_path(path)) {
            size_t n = vendor_package(path, &name);
            if (n)
                add_word(packages, PACKAGES_SIZE, name, n);
            continue;
        }
        if (mode == CALLER_SQL && dbal_transport(p->func->common.scope))
            continue;
        if (mode == CALLER_LAZY && !getter && ghost_method(e, p)) {
            getter = p;
            before_getter = strlen(packages);
            continue;
        }
        return p;
    }
    if (getter)
        packages[before_getter] = 0;
    return getter;
}

static void site_line(struct site *site, const zend_execute_data *p)
{
    site->where[0] = 0;
    if (p)
        snprintf(site->where, sizeof site->where, "%s:%u", ZSTR_VAL(p->func->op_array.filename), p->opline->lineno);
}

/* Where a call came from. Without an application caller, only its packages. */
static void locate(zend_execute_data *e, struct site *site, int skip_transport)
{
    site_line(site, app_caller(e, site->packages, skip_transport ? CALLER_SQL : CALLER_APP));
}

/* Locate a call unless an application caller is already known. A call made
 * entirely inside vendor code keeps only its packages until a later call
 * finds one. */
void first_site(zend_execute_data *e, struct site *site)
{
    if (!site->where[0])
        locate(e, site, 0);
}

/* A later call takes the site only when it took twice as long, and at least a
 * millisecond more: calls of similar cost keep one site in every case instead
 * of the one that timing noise made slowest, so their cases stay one finding. */
#define SLOWER 2
#define SLOWER_BY_NS 1000000

/* Called as a call ends, while its callers are still on the stack. Only a call
 * that could take the place walks them: a much slower one, or any while no
 * call has reached application code yet. */
static void slowest_site(zend_execute_data *e, struct slowest *s, ns elapsed, int skip_transport)
{
    int app = s->site.where[0] != 0;
    int slower = elapsed >= SLOWER * s->elapsed && elapsed >= s->elapsed + SLOWER_BY_NS;
    if (app && !slower)
        return;
    struct site found;
    locate(e, &found, skip_transport);
    int found_app = found.where[0] != 0;
    if (found_app > app || (found_app == app && (slower || !s->elapsed))) {
        s->elapsed = elapsed;
        s->site = found;
    }
}

/* The row of a call's application caller, located on its first call; -1 when the table is full. */
static int timed_site(struct timed_sites *t, zend_execute_data *e)
{
    char packages[PACKAGES_SIZE];
    zend_execute_data *p = app_caller(e, packages, t == &lazy_sites ? CALLER_LAZY : CALLER_APP);
    const zend_string *file = p ? p->func->op_array.filename : NULL;
    uint32_t line = p ? p->opline->lineno : 0;
    for (unsigned i = 0; i < t->count; i++)
        if (t->rows[i].file == file && t->rows[i].line == line &&
            /* Who asks for a collection can be a library: keep each one apart. */
            (t != &gc_sites || !strcmp(t->rows[i].site.packages, packages)))
            return (int)i;
    if (t->count == MAX_TIMED_SITES)
        return -1;
    t->rows[t->count].file = file;
    t->rows[t->count].line = line;
    t->rows[t->count].time = t->rows[t->count].calls = 0;
    struct site *site = &t->rows[t->count].site;
    memcpy(site->packages, packages, strlen(packages) + 1);
    site_line(site, p);
    return (int)t->count++;
}

/* The caller with most time; a vendor-only row only when no call reached the application. */
static const struct site *costliest(const struct timed_sites *t)
{
    static const struct site none;
    const struct site *best = &none;
    int app = 0;
    ns most = -1;
    for (unsigned i = 0; i < t->count; i++) {
        int own = t->rows[i].file != NULL;
        if (own > app || (own == app && t->rows[i].time > most)) {
            best = &t->rows[i].site;
            app = own;
            most = t->rows[i].time;
        }
    }
    return best;
}

const struct site *evidence_sleep_site(void)
{
    return costliest(&sleep_sites);
}

const struct site *evidence_lazy_site(void)
{
    return costliest(&lazy_sites);
}

const struct site *evidence_gc_caller(unsigned row, unsigned *calls, ns *time)
{
    if (row >= gc_sites.count)
        return NULL;
    *calls = gc_sites.rows[row].calls;
    *time = gc_sites.rows[row].time;
    return &gc_sites.rows[row].site;
}

/* Read declared storage only, without invoking property hooks or user code.
 * Ancestors are searched too, so a private property declared by one is found
 * whichever inherited entries the engine keeps in the class's own table. */
zval *declared_property(zend_execute_data *e, const char *name)
{
    if (Z_TYPE(e->This) != IS_OBJECT)
        return NULL;
    zend_property_info *pi = NULL;
    for (zend_class_entry *ce = e->func->common.scope; ce && !pi; ce = ce->parent)
        pi = zend_hash_str_find_ptr(&ce->properties_info, name, strlen(name));
    if (!pi || (pi->flags & ZEND_ACC_STATIC) || pi->offset < OBJ_PROP_TO_OFFSET(0))
        return NULL;
#if PHP_VERSION_ID >= 80400
    if ((pi->flags & ZEND_ACC_VIRTUAL) || pi->offset == ZEND_VIRTUAL_PROPERTY_OFFSET)
        return NULL;
#endif
    return OBJ_PROP(Z_OBJ(e->This), pi->offset);
}

/* A template's reads in this scope: a new request starts them at zero. */
static struct template_reads *scoped(const struct reads *r, unsigned slot)
{
    struct sql_slot *s = &probe_sql.slots[slot];
    if (r != &probe_evidence.reads.request)
        return &s->body;
    if (s->request_id != probe_evidence.reads.request_id) {
        s->request_id = probe_evidence.reads.request_id;
        s->request = (struct template_reads){0};
    }
    return &s->request;
}

static void app_read(zend_execute_data *e, struct reads *r, unsigned slot)
{
    struct template_reads *t = scoped(r, slot);
    unsigned hits = ++t->count;
    /* From now on the template is a repeated read, and so are its earlier calls. */
    if (hits == REPEATED_READS)
        r->pdo += t->time;
    if (hits <= r->peak)
        return;
    r->peak = hits;
    /* Walk callers only once a template becomes a lead, not for each prepare. */
    if (hits >= REPEATED_READS && (hits == REPEATED_READS || r->slot != slot)) {
        r->slot = slot;
        locate(e, &r->site, 1);
    }
}

/* The PDO time of one statement call counts for its template's reads. */
static void read_time(struct reads *r, unsigned slot, ns op)
{
    struct template_reads *t = scoped(r, slot);
    t->time += op;
    if (t->count >= REPEATED_READS)
        r->pdo += op;
}

/* The slot of a template: its own, a new one when insert is set, or -1. The
 * table is at most half full, so every probe ends. */
static int template_slot(uint64_t hash, int insert)
{
    struct sql_table *t = &probe_sql;
    for (unsigned slot = hash % SQL_SLOTS;; slot = (slot + 1) % SQL_SLOTS) {
        struct sql_slot *s = &t->slots[slot];
        if (s->generation == t->generation) {
            if (s->hash == hash)
                return (int)slot;
            continue;
        }
        if (!insert)
            return -1;
        if (t->distinct == MAX_SQL_TEMPLATES) {
            probe_case.clipped |= CLIP_SQL;
            return -1;
        }
        ++t->distinct;
        *s = (struct sql_slot){.hash = hash, .generation = t->generation};
        return (int)slot;
    }
}

/* The template of a prepared statement, from its declared query string. */
static int statement_slot(zval *query)
{
    return query && Z_TYPE_P(query) == IS_STRING ? template_slot(ZSTR_HASH(Z_STR_P(query)), 0) : -1;
}

/* Store only bounded, in-process equality tags. Never export SQL or its hashes. */
static int sql_template(zend_execute_data *e, zend_string *query, int select)
{
    struct sql_table *t = &probe_sql;
    t->calls++;
    int slot = template_slot(ZSTR_HASH(query), 1);
    if (slot < 0)
        return slot;
    struct sql_slot *s = &t->slots[slot];
    unsigned n = ++s->count;
    if (n > 1)
        t->repeats++;
    if (n > t->peak)
        t->peak = n;
    if (factory_work()) {
        unsigned hits = ++s->factory_count;
        if (hits > probe_evidence.factory.peak)
            probe_evidence.factory.peak = hits;
        if (select && hits > probe_evidence.factory.select_peak)
            probe_evidence.factory.select_peak = hits;
    } else if (select) {
        struct reads *r = app_scope();
        if (r)
            app_read(e, r, (unsigned)slot);
    }
    return slot;
}

/* A statement after its leading blanks, or NULL for no statement. Bound
 * prefix work even on malformed or heavily indented statements. */
static const char *sql_prefix(zval *z)
{
    if (!z || Z_TYPE_P(z) != IS_STRING)
        return NULL;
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

/* What a statement does to the schema, from its first keyword. */
enum statement { PLAIN, TRUNCATE, SCHEMA };

static enum statement statement_kind(const char *q)
{
    if (!q)
        return PLAIN;
    if (keyword(q, "TRUNCATE"))
        return TRUNCATE;
    if (keyword(q, "DROP") || keyword(q, "CREATE") || keyword(q, "ALTER"))
        return SCHEMA;
    return PLAIN;
}

/* Schema work issued by hand, outside a framework reset. */
static int manual_reset(enum statement kind)
{
    struct evidence *ev = &probe_evidence;
    if (kind == PLAIN || resetting() || ACTIVE(LazyRefresh))
        return 0;
    if (kind == TRUNCATE)
        ev->sql.truncates++;
    else
        ev->sql.ddl++;
    return 1;
}

/* mysqli statements, unlike PDO's, declare no query string to read at execute:
 * each one's template and kind are kept by object handle when it is prepared.
 * Every new statement passes through a prepare, the constructor or stmt_init,
 * which overwrite its row, so a reused handle never inherits a template; a
 * row taken by another handle only loses one. */
#define MAX_STATEMENTS 4096
static struct {
    uint32_t handle; /* 0: free. The engine never hands out handle 0. */
    enum statement kind;
    uint64_t hash;
} statements[MAX_STATEMENTS];

/* The statement of a mysqli_stmt call: $this, or the procedural function's first argument. */
static zend_object *mysqli_statement(zend_execute_data *e)
{
    if (Z_TYPE(e->This) == IS_OBJECT)
        return Z_OBJ(e->This);
    zval *arg = ZEND_CALL_NUM_ARGS(e) ? ZEND_CALL_ARG(e, 1) : NULL;
    return arg && Z_TYPE_P(arg) == IS_OBJECT ? Z_OBJ_P(arg) : NULL;
}

static inline int pdo_call(const zend_execute_data *e)
{
    const zend_class_entry *ce = e->func->common.scope;
    return ce && !strncmp(ZSTR_VAL(ce->name), "PDO", 3);
}

/* A mysqli_stmt method, or a procedural function on a statement: mysqli_stmt_*
 * and mysqli_execute, the alias of mysqli_stmt_execute. */
static inline int mysqli_stmt_call(const zend_execute_data *e)
{
    const zend_class_entry *ce = e->func->common.scope;
    const zend_string *name = e->func->common.function_name;
    return ce ? zend_string_equals_literal(ce->name, "mysqli_stmt")
              : !strncmp(ZSTR_VAL(name), "mysqli_stmt_", strlen("mysqli_stmt_")) ||
                    zend_string_equals_literal(name, "mysqli_execute");
}

/* The SQL argument of a statement call: mysqli's procedural functions and
 * the mysqli_stmt constructor take the link first. */
static zval *sql_argument(zend_execute_data *e)
{
    const zend_function *fn = e->func;
    uint32_t n = !fn->common.scope || zend_string_equals_literal(fn->common.function_name, "__construct") ? 2 : 1;
    return ZEND_CALL_NUM_ARGS(e) >= n ? ZEND_CALL_ARG(e, n) : NULL;
}

/* The template slot of a statement being executed or fetched, and its kind,
 * from its declared queryString (PDO) or from its prepare (mysqli). Results
 * read with mysqli_result have no known template. */
static int statement_template(zend_execute_data *e, enum statement *kind)
{
    *kind = PLAIN;
    if (pdo_call(e)) {
        zval *query = declared_property(e, "queryString");
        *kind = statement_kind(sql_prefix(query));
        return statement_slot(query);
    }
    const zend_object *o = mysqli_stmt_call(e) ? mysqli_statement(e) : NULL;
    if (!o || statements[o->handle % MAX_STATEMENTS].handle != o->handle)
        return -1;
    *kind = statements[o->handle % MAX_STATEMENTS].kind;
    return template_slot(statements[o->handle % MAX_STATEMENTS].hash, 0);
}

/* A mysqli prepare, mysqli_stmt::__construct or stmt_init returned: the
 * statement it filled (the one it returns, or $this or the first argument of
 * the mysqli_stmt calls) now holds that SQL, or none if the call failed. */
void evidence_statement(zend_execute_data *e, zval *value)
{
    if (!probe_observing())
        return;
    zend_object *o = value && Z_TYPE_P(value) == IS_OBJECT ? Z_OBJ_P(value) : NULL;
    if (!o && mysqli_stmt_call(e))
        o = mysqli_statement(e);
    if (!o)
        return;
    zval *sql = sql_argument(e);
    int ok = !EG(exception) && !(value && Z_TYPE_P(value) == IS_FALSE) && sql && Z_TYPE_P(sql) == IS_STRING;
    unsigned row = o->handle % MAX_STATEMENTS;
    if (ok) {
        statements[row].handle = o->handle;
        statements[row].kind = statement_kind(sql_prefix(sql));
        statements[row].hash = ZSTR_HASH(Z_STR_P(sql));
    } else if (statements[row].handle == o->handle)
        statements[row].handle = 0;
}

/* Database drivers this process connected with, as words such as mysql or mysqli. */
static char drivers[128];

const char *evidence_drivers(void)
{
    return drivers;
}

/* A PDO DSN's driver is its scheme before the colon: never the rest, which
 * holds hosts, files and credentials. A uri: DSN only names where the real one
 * is, and a name without a colon is a php.ini alias: neither names a driver. */
static void dsn_driver(const zval *dsn)
{
    if (!dsn || Z_TYPE_P(dsn) != IS_STRING)
        return;
    const char *s = Z_STRVAL_P(dsn);
    char name[16];
    size_t n = 0, len = Z_STRLEN_P(dsn);
    while (n < len && n < sizeof name && (isalnum((unsigned char)s[n]) || s[n] == '_')) {
        name[n] = (char)tolower((unsigned char)s[n]);
        ++n;
    }
    if (n && n < len && s[n] == ':' && !(n == 3 && !memcmp(name, "uri", 3)))
        add_word(drivers, sizeof drivers, name, n);
}

void evidence_driver(zend_execute_data *e)
{
    if (!probe_observing())
        return;
    if (pdo_call(e))
        dsn_driver(ZEND_CALL_NUM_ARGS(e) ? ZEND_CALL_ARG(e, 1) : NULL);
    else
        add_word(drivers, sizeof drivers, "mysqli", strlen("mysqli"));
}

/* Prepare counts templates, not executions. At execute, inspect only the
 * prepared statement's prefix, not bound values or driver-expanded SQL. */
static int sql_begin(int g, zend_execute_data *e, struct case_frame *f)
{
    enum statement kind;
    /* A statement names its driver too, whichever way its connection was opened. */
    if (!pdo_call(e))
        add_word(drivers, sizeof drivers, "mysqli", strlen("mysqli"));
    if (g == Execute)
        f->slot = statement_template(e, &kind);
    else {
        zval *z = sql_argument(e);
        const char *q = sql_prefix(z);
        kind = statement_kind(q);
        if (q) {
            /* Preserve the original template/savepoint semantics beyond the DDL prefix. */
            const char *sql = q + strspn(q, " \r\n\t");
            if (g == Direct && (!strncasecmp(sql, "SAVEPOINT ", 10) || !strncasecmp(sql, "RELEASE SAVEPOINT ", 18) ||
                                !strncasecmp(sql, "ROLLBACK TO ", 12)))
                return Transaction;
            f->slot = sql_template(e, Z_STR_P(z), keyword(sql, "SELECT"));
        }
        if (g == Prepare)
            return g;
    }
    f->destructive = manual_reset(kind);
    struct lifecycle_hook *hook = current_hook();
    if (hook)
        hook->ops++;
    if (ACTIVE(Body))
        probe_evidence.body_io++;
    if (factory_work())
        probe_evidence.factory.ops++;
    else {
        struct reads *r = app_scope();
        if (r)
            r->ops++;
    }
    return g;
}

static void sql_end(const struct case_frame *f, zend_execute_data *e)
{
    struct evidence *ev = &probe_evidence;
    /* Do not mistake time in observed callbacks (e.g. a SQLite UDF) for a lock. */
    ns op = f->self;
    /* Schema work is slow by nature: it is a reset, never a stall. */
    if (f->destructive) {
        ev->sql.reset_pdo += op;
        if (ACTIVE(Body))
            ev->sql.reset_body += op;
        slowest_site(e, &ev->sql.reset_site, op, 1);
        return;
    }
    if (resetting())
        return;
    if (op > ev->sql.max_op)
        ev->sql.max_op = op;
    if (op >= STALL_NS) {
        ev->sql.stalls++;
        ev->sql.stalled += op;
        slowest_site(e, &ev->sql.stall_site, op, 1);
    }
}

static int persistent_foundry(zend_string *name)
{
    return zend_string_equals_literal(name, "Zenstruck\\Foundry\\Persistence\\PersistentObjectFactory") ||
           zend_string_equals_literal(name, "Zenstruck\\Foundry\\Persistence\\PersistentProxyObjectFactory");
}

/* Count logical builds without changing the existing Factory/Foundry events.
 * Laravel delegates create -> make and re-enters with state applied. Foundry
 * collections fan out to individual creates; persistent layers call parent.
 * Returns the class slot, MAX_FACTORIES when clipped, -1 for a delegation. */
static int factory_begin(int g, zend_execute_data *e)
{
    struct evidence *ev = &probe_evidence;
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
    if (ev->factory.depth) {
        ++ev->factory.nested;
        ev->factory.cascade = 1;
    } else {
        ++ev->factory.top;
        ev->factory.cascade = 0;
    }
    if (++ev->factory.depth > ev->factory.max_depth)
        ev->factory.max_depth = ev->factory.depth;

    /* Class entries live for the request. Never send generated class names,
     * which can contain paths, source positions and embedded nulls. */
    zend_class_entry *ce = Z_OBJCE(e->This);
    if ((ce->ce_flags & ZEND_ACC_ANON_CLASS) || ce->type != ZEND_USER_CLASS ||
        strstr(ZSTR_VAL(ce->info.user.filename), "eval()"))
        ce = NULL;
    unsigned i = 0;
    while (i < ev->factory.classes && probe_factories[i].ce != ce)
        ++i;
    if (i == ev->factory.classes) {
        if (i == MAX_FACTORIES || (ce && ZSTR_LEN(ce->name) > 255)) {
            probe_case.clipped |= CLIP_FACTORIES;
            return MAX_FACTORIES;
        }
        probe_factories[i] = (struct factory_class){.ce = ce};
        ++ev->factory.classes;
    }
    if (ev->factory.depth > 1)
        ++probe_factories[i].nested;
    else
        ++probe_factories[i].top;
    ++probe_factories[i].active;
    return (int)i;
}

static void factory_end(int i, ns elapsed)
{
    struct evidence *ev = &probe_evidence;
    if (i != MAX_FACTORIES && !--probe_factories[i].active) {
        probe_factories[i].inclusive += elapsed;
        if (ev->factory.depth > 1)
            probe_factories[i].nested_ns += elapsed;
    }
    if (!--ev->factory.depth) {
        ev->factory.inclusive += elapsed;
        if (ev->factory.cascade) {
            ev->factory.cascade_ns += elapsed;
            ev->factory.cascade_scan += ev->factory.root_scan;
            if (i != MAX_FACTORIES)
                probe_factories[i].cascade_ns += elapsed;
        }
        ev->factory.root_scan = 0;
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

static inline int is_hashing(int g)
{
    return g == Hasher || g == LaravelHash || g == Bcrypt || g == Argon || g == PasswordHash || g == PasswordVerify ||
           g == FactoryBcrypt || g == FactoryArgon || g == FactoryHash;
}

static inline int is_boot(int g)
{
    return g == AppRefresh || g == AppBootstrap || g == AppBoot || g == Kernel || g == InitContainer || g == Compile ||
           g == BuildContainer;
}

/* The innermost open frame of a framework boot, in a case or outside one. */
static const zend_execute_data *boot_frame(void)
{
    if (probe_case.running) {
        for (unsigned i = probe_case.depth; i-- > 0;)
            if (is_boot(probe_case.stack[i].group))
                return probe_case.stack[i].frame;
        return NULL;
    }
    for (unsigned i = probe_outside.depth; i-- > 0;)
        if (is_boot(probe_outside.stack[i].group))
            return probe_outside.stack[i].frame;
    return NULL;
}

/* Laravel's console and HTTP kernels finish booting after bootstrapWith()
 * returns: deferred providers, then command discovery. */
static int laravel_kernel_bootstrap(const zend_execute_data *p)
{
    const zend_function *f = p->func;
    if (!f || !f->common.scope || !f->common.function_name ||
        !zend_string_equals_literal(f->common.function_name, "bootstrap"))
        return 0;
    const zend_string *c = f->common.scope->name;
    return zend_string_equals_literal(c, "Illuminate\\Foundation\\Console\\Kernel") ||
           zend_string_equals_literal(c, "Illuminate\\Foundation\\Http\\Kernel");
}

/* A call the framework makes on its own while it boots: only vendor code lies
 * between it and the boot. Its time is the boot's, wherever the boot was called
 * from; a call from application code inside the boot, such as a service
 * provider, keeps its own account and site. */
int evidence_boot_work(zend_execute_data *e)
{
    const zend_execute_data *boot = boot_frame();
    for (const zend_execute_data *p = e->prev_execute_data; p; p = p->prev_execute_data) {
        if (p == boot || laravel_kernel_bootstrap(p))
            return 1;
        const char *path = source_path(p);
        if (path && !vendor_path(path))
            return 0;
    }
    return 0;
}

/* The outermost call of a boundary, before it is counted. Its site is located when it ends. */
void evidence_boundary(int g, zend_execute_data *e)
{
    struct evidence *ev = &probe_evidence;
    if (!probe_case.time.calls[g])
        boundary_sites[g - FIRST_BOUNDARY] = (struct slowest){0};
    if (g == Redis)
        ev->redis_sweeps += redis_sweep(e);
    if (g == OutboundHttp) {
        /* The next attempt confirms that the preceding back-off was a retry. */
        ev->http.retry_sleep += ev->http.pending_sleep;
        ev->http.retry_sleeps += ev->http.pending_sleeps;
        ev->http.pending_sleep = ev->http.pending_sleeps = 0;
    }
}

const struct site *evidence_boundary_site(int g)
{
    return &boundary_sites[g - FIRST_BOUNDARY].site;
}

const struct site *evidence_stream_site(void)
{
    return &stream_site.site;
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

static void sleep_begin(void)
{
    struct evidence *ev = &probe_evidence;
    int64_t ops = probe_case.time.calls[Execute] + probe_case.time.calls[Direct];
    if (probe_case.time.calls[Sleep] && ops != ev->sleep.sql_at_last)
        ev->sleep.sql_between = 1;
    ev->sleep.sql_at_last = ops;
}

/* A test sleeping between two requests is deliberate. An HTTP client
 * backing off between transport calls is a retry candidate until the next
 * attempt starts; a final back-off before giving up does not count. */
static void sleep_end(zend_execute_data *e, ns elapsed)
{
    struct evidence *ev = &probe_evidence;
    if (elapsed > ev->sleep.max)
        ev->sleep.max = elapsed;
    for (int b = 0; b < BOUNDARIES; ++b)
        if (ACTIVE(FIRST_BOUNDARY + b))
            ev->boundary_sleep[b] += elapsed;
    if (probe_case.time.calls[OutboundHttp] && !ACTIVE(OutboundHttp) && elapsed >= RETRY_SLEEP_NS &&
        http_client_frame(e)) {
        ev->http.pending_sleep += elapsed;
        ++ev->http.pending_sleeps;
    }
}

/* Fixture work while a scenario is being built, before the body runs. */
static void setup_work(int g)
{
    struct evidence *ev = &probe_evidence;
    if (g == Direct || g == Execute)
        ev->setup.ops++;
    if (g == Flush)
        ev->setup.flushes++;
    if (g == FactoryItem || (g == Foundry && !ACTIVE(Foundry)))
        ev->setup.builds++;
    if ((g == Alice || g == DataFixtures || g == FixtureConvention) && !ACTIVE(g))
        ev->setup.loads++;
}

/* A flush's change-set scan: the scan itself, the entities it visits and the
 * inserts it computes. Only an open scan accrues time in these groups. */
static ns scan_time(void)
{
    const ns *x = probe_case.time.exclusive;
    return x[Scan] + x[Managed] + x[Insert];
}

/* A frame opens. Returns its group: a savepoint sent as a query is a Transaction. */
int evidence_enter(int g, zend_execute_data *e, struct case_frame *f)
{
    struct evidence *ev = &probe_evidence;
    if (g == Scan && !ACTIVE(Scan)) {
        probe_scans.visits = probe_scans.repeated = 0;
        probe_scans.base = scan_time();
        probe_scans.epoch++;
    }
    f->destructive = 0;
    f->slot = f->site = -1;
    if (g == Direct || g == Prepare || g == Execute)
        g = sql_begin(g, e, f);
    else if (g == Fetch) {
        enum statement kind;
        f->slot = statement_template(e, &kind);
    }
    if (building_scenario())
        setup_work(g);
    switch (g) {
        case Spawn:
        case Wait:
            if (ACTIVE(Body))
                ++ev->body_io;
            break;
        case Request:
            if (!ACTIVE(Request)) {
                if (ACTIVE(Body))
                    ++ev->body_io;
                ++ev->reads.request_id;
                memset(&ev->reads.request, 0, sizeof ev->reads.request);
            }
            break;
        case LazyLoad:
        case DoctrineLazyLoad:
            if (!ACTIVE(LazyLoad) && !ACTIVE(DoctrineLazyLoad))
                f->site = timed_site(&lazy_sites, e);
            break;
        case Factory:
        case Foundry:
            f->factory = factory_begin(g, e);
            break;
        case Sleep:
            f->site = timed_site(&sleep_sites, e);
            sleep_begin();
            break;
        case GC:
            if (e && (f->site = timed_site(&gc_sites, e)) < 0)
                probe_case.clipped |= CLIP_GC;
            break;
    }
    return g;
}

/* Time passes in the innermost open frame. */
void evidence_tick(const struct case_frame *top, ns d)
{
    int g = top->group;
    if (is_pdo(g) && factory_work())
        probe_evidence.factory.pdo += d;
    /* A flush's change-set scan: the scan itself and the entities it visits. */
    if ((g == Scan || g == Managed || g == Insert) && probe_evidence.factory.depth)
        probe_evidence.factory.root_scan += d;
    if (building_scenario()) {
        probe_evidence.setup.scenario += d;
        if (g == Sleep)
            probe_evidence.setup.sleep += d;
    }
    struct lifecycle_hook *hook = current_hook();
    if (hook) {
        hook->net += d;
        if (g == Setup || g == Teardown)
            hook->own += d;
        else if (g == Sleep)
            hook->sleep += d;
        else if (is_hashing(g))
            hook->hash += d;
        /* Tick by tick, so a fiber suspended inside the statement splits it between hooks like net. */
        else if (top->destructive)
            hook->reset += d;
    }
}

/* Hooks only time the setup and teardown of a case; called with the same hook
 * elsewhere, as a test calling a setUp helper from its body, they are not hooks. */
int evidence_hook_changes(zend_execute_data *e, enum hook_call call)
{
    const struct evidence *ev = &probe_evidence;
    unsigned depth = ev->lifecycle.depth;
    if (call == HOOK_END)
        return depth && ev->lifecycle.open[depth - 1].frame == e;
    /* A closure inside one of the application's hooks, such as a callback, is part of that hook. */
    if (call == HOOK_CLOSURE && depth && ev->lifecycle.open[depth - 1].hook >= 0)
        return 0;
    return (ACTIVE(Setup) || ACTIVE(Teardown)) && depth < HOOK_DEPTH;
}

/* A hook is its declaration: a trait's method keeps the trait's file, and every
 * instance of a closure its line. A framework's setUp or tearDown, and a hook
 * past the table, still hide their time from the hooks around them. */
void evidence_hook(zend_execute_data *e, enum hook_call call)
{
    struct evidence *ev = &probe_evidence;
    if (call == HOOK_END) {
        --ev->lifecycle.depth;
        return;
    }
    if (call == HOOK_FRAMEWORK) {
        ev->lifecycle.open[ev->lifecycle.depth].frame = e;
        ev->lifecycle.open[ev->lifecycle.depth++].hook = -1;
        return;
    }
    const zend_string *file = e->func->op_array.filename;
    uint32_t line = e->func->op_array.line_start;
    int teardown = !ACTIVE(Setup);
    unsigned h = 0;
    while (h < ev->lifecycle.count && (ev->lifecycle.hooks[h].file != file || ev->lifecycle.hooks[h].line != line ||
                                       ev->lifecycle.hooks[h].teardown != teardown))
        ++h;
    if (h == ev->lifecycle.count) {
        if (h == MAX_LIFECYCLE_HOOKS)
            probe_case.clipped |= CLIP_HOOKS;
        else
            ev->lifecycle.hooks[ev->lifecycle.count++] =
                (struct lifecycle_hook){.file = file, .line = line, .teardown = teardown};
    }
    ev->lifecycle.open[ev->lifecycle.depth].frame = e;
    ev->lifecycle.open[ev->lifecycle.depth++].hook = h < MAX_LIFECYCLE_HOOKS ? (int)h : -1;
}

/* A frame closes, after its group's inclusive time is settled. */
void evidence_leave(const struct case_frame *f, zend_execute_data *e, ns elapsed)
{
    struct evidence *ev = &probe_evidence;
    int g = f->group;
    if (g == Prepare || g == Direct || g == Execute || g == Transaction)
        sql_end(f, e);
    if (f->slot >= 0) {
        struct reads *r = app_scope();
        if (r)
            read_time(r, (unsigned)f->slot, f->self);
    }
    if (g == Sleep)
        sleep_end(e, elapsed);
    if (is_boundary(g) && !ACTIVE(g))
        slowest_site(e, &boundary_sites[g - FIRST_BOUNDARY], elapsed, 0);
    /* A reset's own commands are not the application's processes. */
    if ((g == Spawn || g == Wait || g == Poll) && !resetting())
        slowest_site(e, &ev->process.site, elapsed, 0);
    /* Waiting for a response happens between transport calls: a wait inside one is already its time. */
    if (g == HttpWait && !ACTIVE(OutboundHttp)) {
        if (zend_string_equals_literal(e->func->common.function_name, "curl_multi_select"))
            ev->http.multi_wait += elapsed;
        else {
            /* Any client can own these streams, so the wait keeps its own caller. */
            ev->http.stream_wait += elapsed;
            slowest_site(e, &stream_site, elapsed, 0);
        }
    }
    /* Destructors that a collection runs keep their own layers. */
    if (g == GC && e) {
        ++ev->requested_gc.calls;
        ev->requested_gc.time += f->self;
    }
    if (f->site >= 0) {
        struct timed_sites *t = g == Sleep ? &sleep_sites : g == GC ? &gc_sites : &lazy_sites;
        ++t->rows[f->site].calls;
        t->rows[f->site].time += g == GC ? f->self : elapsed;
    }
    if ((g == Factory || g == Foundry) && f->factory >= 0)
        factory_end(f->factory, elapsed);
    /* Do not pool unrelated HTTP calls or charge them to the winning request. */
    if (g == Request && !ACTIVE(Request) && ev->reads.request.peak >= REPEATED_READS &&
        ev->reads.request.pdo > ev->reads.worst_request.pdo)
        ev->reads.worst_request = ev->reads.request;
    if (g == Scan && !ACTIVE(Scan)) {
        struct scans *s = &probe_scans;
        if (s->count >= MAX_SCANS)
            probe_case.clipped |= CLIP_SCANS;
        else {
            s->runs[s->count].visits = s->visits;
            s->runs[s->count].repeated = s->repeated;
            s->runs[s->count++].self = scan_time() - s->base;
        }
    }
}

/* computeChangeSet: an entity visited by a flush's scan, or an insert or
 * recompute outside it. Entities repeat when the previous scan saw them. */
int evidence_scan_visit(zend_execute_data *e)
{
    struct scans *s = &probe_scans;
    zend_execute_data *p = e->prev_execute_data;
    if (!ACTIVE(Scan) || !p || !p->func || !p->func->common.function_name ||
        !zend_string_equals_literal(p->func->common.function_name, "computeChangeSets"))
        return ACTIVE(Scan) ? Insert : Recompute;
    s->visits++;
    if (ZEND_CALL_NUM_ARGS(e) >= 2 && Z_TYPE_P(ZEND_CALL_ARG(e, 2)) == IS_OBJECT) {
        zend_object *o = Z_OBJ_P(ZEND_CALL_ARG(e, 2));
        unsigned h = o->handle;
        if (h < MAX_HANDLES) {
            if (s->seen[h].epoch == s->epoch - 1 && s->seen[h].address == (uintptr_t)o)
                s->repeated++;
            s->seen[h].epoch = s->epoch;
            s->seen[h].address = (uintptr_t)o;
        } else
            probe_case.clipped |= CLIP_SCANS;
    } else
        probe_case.clipped |= CLIP_SCANS;
    return Managed;
}

/* A work factor from password_hash()'s $options, never from the password or
 * a salt: the named option within the range PHP accepts, as an integer or a
 * string that is one, such as a value read from the environment. The default
 * when there are no options or none by that name, 0 for anything else. */
static unsigned hashing_option(zend_execute_data *e, const char *name, zend_long low, zend_long high, unsigned fallback)
{
    const zval *options = ZEND_CALL_NUM_ARGS(e) >= 3 ? ZEND_CALL_ARG(e, 3) : NULL;
    if (options && Z_TYPE_P(options) != IS_ARRAY)
        return 0;
    const zval *value = options ? zend_hash_str_find_deref(Z_ARRVAL_P(options), name, strlen(name)) : NULL;
    zend_long n;
    if (!value)
        return fallback;
    if (Z_TYPE_P(value) == IS_LONG)
        n = Z_LVAL_P(value);
    else if (Z_TYPE_P(value) != IS_STRING || is_numeric_string(Z_STRVAL_P(value), Z_STRLEN_P(value), &n, NULL, false) != IS_LONG)
        return 0;
    return n >= low && n <= high ? (unsigned)n : 0;
}

static inline void keep_max(unsigned *peak, unsigned value)
{
    if (value > *peak)
        *peak = value;
}

/* Classify only the algorithm token, never inspect plaintext or salt. Of the
 * options, read only the work factor: bcrypt's cost, with this PHP's default
 * when none is given, and Argon2's time_cost only when given. */
int evidence_hashing_group(zend_execute_data *e)
{
    int factory = factory_work();
    struct hashing_scope *scope = factory ? &probe_evidence.hashing.factory : &probe_evidence.hashing.app;
    int group = factory ? FactoryHash : PasswordHash;
    if (ZEND_CALL_NUM_ARGS(e) >= 2) {
        zval *algo = ZEND_CALL_ARG(e, 2);
        if (Z_TYPE_P(algo) == IS_STRING) {
            if (zend_string_equals_literal(Z_STR_P(algo), "2y")) {
                group = factory ? FactoryBcrypt : Bcrypt;
                keep_max(&scope->cost, hashing_option(e, "cost", 4, 31, PHP_PASSWORD_BCRYPT_COST));
            } else if (zend_string_equals_literal(Z_STR_P(algo), "argon2i") ||
                       zend_string_equals_literal(Z_STR_P(algo), "argon2id")) {
                group = factory ? FactoryArgon : Argon;
                keep_max(&scope->time_cost, hashing_option(e, "time_cost", 1, UINT32_MAX, 0));
            }
        }
    }
    first_site(e, &scope->site);
    return group;
}

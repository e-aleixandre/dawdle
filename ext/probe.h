/* Internal interface of the case profiler: groups, per-case state and the
 * entry points shared by the hooks, the accounting and the trace records. */
#ifndef DAWDLE_PROBE_H
#define DAWDLE_PROBE_H

#include "php.h"
#include "Zend/zend_observer.h"
#include <stdint.h>

/* PHP loads modules with RTLD_GLOBAL: never interpose on another module's symbols. */
#pragma GCC visibility push(hidden)

typedef int64_t ns;

/* Every observed kind of work. Names are the trace's event names. The SQL
 * groups (Prepare..Transaction, for PDO and mysqli alike) and the boundary
 * groups (OutboundHttp..FilesystemScan) are ranges, so their order is checked below. */
/* clang-format off */
#define GROUPS(X) X(Case) X(Setup) X(Body) X(Teardown) X(Scan) X(Insert) \
    X(Managed) X(Recompute) X(Write) X(Flush) X(Clear) X(Read) \
    X(Hydrate) X(Metadata) X(DBAL) X(Prepare) X(Execute) X(Direct) \
    X(Connect) X(Fetch) X(Transaction) X(Kernel) X(InitContainer) X(Container) \
    X(Compile) X(BuildContainer) X(Request) X(Foundry) X(Alice) X(DataFixtures) X(FixtureConvention) \
    X(Sleep) X(Poll) X(HttpWait) X(Spawn) X(Wait) X(GC) X(AppRefresh) \
    X(AppBootstrap) X(AppBoot) X(ConfigReload) X(RouteReload) X(LazyRefresh) X(RefreshDatabase) \
    X(DatabaseMigrations) X(DatabaseTransactions) \
    X(MigrateFresh) X(Migrate) X(Rollback) X(SchemaLoad) X(SchemaTool) X(OrmPurge) X(DoctrineMigrate) X(FoundryReset) \
    X(Connection) X(EloquentModel) X(EloquentBuilder) \
    X(LazyLoad) X(Factory) X(FactoryItem) X(LaravelHash) X(Bcrypt) X(Argon) \
    X(PasswordHash) X(PasswordVerify) X(FactoryBcrypt) X(FactoryArgon) X(FactoryHash) X(MockCreate) \
    X(MockExpect) X(MockVerify) X(MockCheck) X(ProphecyCreate) X(ProphecyExpect) X(ProphecyVerify) \
    X(Faker) X(CakeTable) X(CakeQuery) X(CakeConnection) X(CakeFixture) X(Hasher) \
    X(Twig) X(Validator) X(Serializer) X(Messenger) X(Autoload) X(DoctrineLazyLoad) \
    X(SymfonyProfiler) X(DoctrineDebug) X(DoctrineLogger) X(LaravelQueryLog) X(QueryEvent) X(DatabaseTruncation) \
    X(HttpClient) X(OutboundHttp) X(Redis) X(CryptoKdf) X(Mailer) X(Blade) X(Bus) X(FilesystemScan) X(Other)
/* clang-format on */
#define GROUP_ID(x) x,
enum group { GROUPS(GROUP_ID) GROUP_COUNT };
#undef GROUP_ID

#define FIRST_PDO Prepare
#define LAST_PDO Transaction
#define FIRST_BOUNDARY OutboundHttp
#define LAST_BOUNDARY FilesystemScan
#define BOUNDARIES (LAST_BOUNDARY - FIRST_BOUNDARY + 1)
_Static_assert(Execute == FIRST_PDO + 1 && Direct == FIRST_PDO + 2 && Connect == FIRST_PDO + 3 &&
                   Fetch == FIRST_PDO + 4 && LAST_PDO == FIRST_PDO + 5,
               "PDO groups must stay contiguous");
_Static_assert(Redis == FIRST_BOUNDARY + 1 && CryptoKdf == FIRST_BOUNDARY + 2 && Mailer == FIRST_BOUNDARY + 3 &&
                   Blade == FIRST_BOUNDARY + 4 && Bus == FIRST_BOUNDARY + 5 && LAST_BOUNDARY == FIRST_BOUNDARY + 6,
               "Boundary groups must stay contiguous");

extern const char *const group_names[GROUP_COUNT];

#define MAX_DEPTH 2048
#define OUTSIDE_DEPTH 256
#define MAX_SCANS 32768
#define MAX_HANDLES (1u << 18)
/* Distinct statements tracked per case. Twice as many slots keep the table
 * at most half full, so every lookup ends quickly at a free slot. */
#define MAX_SQL_TEMPLATES 4096
#define SQL_SLOTS (2 * MAX_SQL_TEMPLATES)
#define MAX_FACTORIES 64
#define REPEATED_READS 5
#define STALL_NS 250000000
/* Multi-cURL clients sleep up to 500 us when curl_multi_select fails. Longer
 * library sleeps between transport calls are back-off, not pump waits. */
#define RETRY_SLEEP_NS 1000000
/* Distinct setUp and tearDown hooks timed per case, and how deeply they nest. */
#define MAX_LIFECYCLE_HOOKS 64
#define HOOK_DEPTH 16
#define SITE_SIZE 1024
#define PACKAGES_SIZE 256

static inline int is_pdo(int g)
{
    return g >= FIRST_PDO && g <= LAST_PDO;
}

/* A boundary counts and locates only its outermost call. */
static inline int is_boundary(int g)
{
    return g >= FIRST_BOUNDARY && g <= LAST_BOUNDARY;
}

/* Calls, exclusive and inclusive time per group. Calls stay ns-wide like the trace fields.
 * A group's inclusive time is the time any of its frames spent on the running
 * stack; opened is when the current stretch began, read only while active. */
struct accounts {
    unsigned active[GROUP_COUNT];
    ns calls[GROUP_COUNT], exclusive[GROUP_COUNT], inclusive[GROUP_COUNT], opened[GROUP_COUNT];
};

struct case_frame {
    zend_execute_data *frame;
    int group;
    int factory;     /* Factory/Foundry: slot in probe_factories, -1 when not a logical build. */
    int destructive; /* A schema reset statement, charged to reset_pdo. */
    int slot;        /* PDO statement frames: the SQL template slot, -1 when unknown. */
    int site;        /* Sleep, outermost lazy-load and requested GC frames: their caller's timed row, -1 when untracked. */
    ns start, self;  /* self: exclusive time, kept for PDO and GC frames. */
};

/* The bounded tables a case can overflow. Counts that depend on a full table
 * are lower bounds; the others stay exact. */
enum clip {
    CLIP_SQL = 1,      /* MAX_SQL_TEMPLATES distinct statements */
    CLIP_SCANS = 2,    /* MAX_SCANS change-set scans, or entity handles from MAX_HANDLES */
    CLIP_FACTORIES = 4, /* MAX_FACTORIES factory classes, or a class name over 255 bytes */
    CLIP_HOOKS = 8,     /* MAX_LIFECYCLE_HOOKS lifecycle hooks */
    CLIP_GC = 16        /* MAX_TIMED_SITES callers of gc_collect_cycles() */
};

/* CPU time of this process, all its threads included, and of the children it
 * waited for, with theirs. A negative process time means that they could not be read. */
struct cpu_time {
    ns process, children;
};

/* The TestCase::run invocation being timed. */
struct test_case {
    int running;
    const char *invalid; /* Reason for excluding this case, never the suite. */
    unsigned clipped;    /* enum clip bits of the tables that overflowed. */
    unsigned depth;
    struct case_frame stack[MAX_DEPTH];
    struct accounts time;
    ns start, prior, in_setup, in_http;
    struct cpu_time cpu; /* As the case began; once it ends, what it used. */
    ns lazy_opened; /* When the current stretch of lazy loading began, read only while one is active. */
    char file[1024], label[512], method[256];
};

/* Where a call came from: the nearest application caller (file:line) and the
 * Composer packages it went through to get there, innermost first. */
struct site {
    char where[SITE_SIZE];
    char packages[PACKAGES_SIZE];
};

/* The site of the slowest call of a kind (see slowest_site); a call that reaches
 * application code wins over any call made entirely inside vendor code. */
struct slowest {
    ns elapsed;
    struct site site;
};

/* Repeated SELECTs within one scope: the body, or one HTTP request. pdo is
 * the time of the templates read at least REPEATED_READS times there. */
struct reads {
    unsigned ops, peak, slot;
    ns pdo;
    struct site site;
};

/* Reads of one template in one scope, and their PDO time. */
struct template_reads {
    uint32_t count;
    ns time;
};

/* In-process equality tags of SQL templates. Never SQL text or exported hashes. */
struct sql_slot {
    uint64_t hash;
    uint32_t count, factory_count, generation, request_id;
    struct template_reads body, request;
};

struct sql_table {
    uint32_t generation; /* Slots of an older generation are free. */
    unsigned calls, distinct, repeats, peak;
    struct sql_slot slots[SQL_SLOTS];
};

/* Doctrine change-set scans: visits per scan, entities seen in the previous one
 * and the whole time of each outermost scan. */
struct scans {
    unsigned count, visits, repeated;
    uint32_t epoch;
    ns base;
    struct {
        uint32_t visits, repeated;
        ns self;
    } runs[MAX_SCANS];
    struct {
        uint32_t epoch;
        uintptr_t address;
    } seen[MAX_HANDLES];
};

/* A setUp or tearDown hook of the application's tests, by its declaration.
 * Its times are net: while it is the innermost hook open, outside framework
 * boots and database resets. own is the part in the hook's own code (the
 * setup or teardown layer); sleep, hash and reset are its sleeps, password
 * hashing and destructive schema statements (the manual reset). */
struct lifecycle_hook {
    const zend_string *file; /* Compared by address only; at worst two hooks merge. */
    uint32_t line;
    int teardown;
    unsigned ops; /* SQL statements it ran. */
    ns net, own, sleep, hash, reset;
};

/* Password hashing in one scope of a case: the site of its first call and the
 * highest work factor its calls used, bcrypt's cost and Argon2's time_cost
 * (0: none known). */
struct hashing_scope {
    struct site site;
    unsigned cost, time_cost;
};

/* A factory class's builds in a case: inclusive is the time of its outermost
 * builds, nested_ns the part of it built for another factory, and cascade_ns
 * the time of its top-level builds that built other factories. */
struct factory_class {
    zend_class_entry *ce;
    unsigned top, nested, active;
    ns inclusive, nested_ns, cascade_ns;
};

/* What a case collects beyond its group times, cleared when it begins. */
struct evidence {
    int pest;
    struct {
        size_t start, peak_start;
        uint64_t collected;
    } memory;
    struct {
        ns max;
        int64_t sql_at_last;
        unsigned sql_between;
    } sleep;
    struct {
        unsigned commands;
        struct slowest site;
    } process;
    struct {
        unsigned ddl, truncates, stalls;
        ns reset_pdo, reset_body, max_op, stalled;
        struct slowest reset_site, stall_site;
    } sql;
    struct {
        unsigned ops, flushes, builds, loads;
        ns scenario, sleep;
    } setup;
    struct {
        unsigned ops, peak, select_peak;
        ns pdo;
        unsigned classes, top, nested, depth, max_depth, cascade;
        ns inclusive, cascade_ns;
        /* Flush scans inside the open root build, and inside roots with children. */
        ns root_scan, cascade_scan;
    } factory;
    struct {
        struct hashing_scope app, factory;
    } hashing;
    struct {
        unsigned request_id;
        struct reads body, request, worst_request;
    } reads;
    struct {
        unsigned depth, count;
        struct {
            zend_execute_data *frame;
            int hook; /* Row in hooks, -1 past the table. */
        } open[HOOK_DEPTH];
        struct lifecycle_hook hooks[MAX_LIFECYCLE_HOOKS];
    } lifecycle;
    unsigned body_io; /* SQL statements, requests and processes in the test body. */
    ns lazy_ns; /* Time any lazy load was on the running stack: overlapping fibers count once. */
    ns boundary_sleep[BOUNDARIES];
    unsigned redis_sweeps;
    struct {
        ns multi_wait, stream_wait;
        unsigned retry_sleeps, pending_sleeps;
        ns retry_sleep, pending_sleep;
    } http;
    struct {
        unsigned calls;
        ns time;
        uint64_t collected;
    } requested_gc; /* Every gc_collect_cycles() call, also past the table of callers. */
};

/* Work observed in one process outside TestCase::run: bootstrap, class-level
 * hooks between cases and shutdown. Written once, before the footer. */
struct outside {
    struct {
        zend_execute_data *frame;
        int group;
        ns start;
    } stack[OUTSIDE_DEPTH];
    unsigned depth, commands;
    int seen_case;
    struct accounts time;
    ns prior, wall, before_first, last_end, max_wait;
    struct site wait_site, pending_site;
};

extern struct test_case probe_case;
extern struct outside probe_outside;

/* Database resets of Laravel, Doctrine and Foundry: they own the statements and commands they run. */
#define RESET_GROUPS(X)                                                                                          \
    X(RefreshDatabase) X(DatabaseMigrations) X(DatabaseTruncation) X(MigrateFresh) X(Migrate) X(Rollback)        \
    X(SchemaTool) X(OrmPurge) X(DoctrineMigrate) X(FoundryReset)
#define RESET_CASE(name) case name:
#define RESET_ACTIVE(name) || probe_case.time.active[name]

static inline int is_reset(int g)
{
    switch (g) {
        RESET_GROUPS(RESET_CASE)
        return 1;
    }
    return 0;
}

static inline int resetting(void)
{
    return 0 RESET_GROUPS(RESET_ACTIVE);
}
#undef RESET_CASE
#undef RESET_ACTIVE
extern struct evidence probe_evidence;
extern struct sql_table probe_sql;
extern struct scans probe_scans;
extern struct factory_class probe_factories[MAX_FACTORIES];

/* Accounting (probe.c). */
void probe_start(void);
void probe_stop(void);
/* Close the account of this process at request shutdown. */
void probe_finish(void);
/* Observation is on: this process joined the spool and its trace is usable. */
int probe_observing(void);
/* A case is being timed and still counts. */
int probe_timing(void);
/* The innermost open case frame is e: a conditional begin did open it. */
int probe_top_frame(zend_execute_data *e);
void probe_enter(int group, zend_execute_data *e);
void probe_leave(zend_execute_data *e, zval *value);
void probe_run(zend_execute_data *e);
void probe_park_case(void);
void probe_count_command(void);
/* What a lifecycle call does to the open hooks (see evidence_hook). */
enum hook_call {
    HOOK_END,      /* A hook or a framework's setUp or tearDown returns. */
    HOOK_OWN,      /* A hook method of the application's tests. */
    HOOK_CLOSURE,  /* A closure bound to a test: a hook unless one of the application's is already open. */
    HOOK_FRAMEWORK /* A framework's setUp or tearDown: its time is no application hook's. */
};
void probe_hook(zend_execute_data *e, enum hook_call call);

/* Evidence (evidence.c), called by the accounting for each case frame. */
void evidence_start(void);
void evidence_reset(void);
int evidence_enter(int group, zend_execute_data *e, struct case_frame *f);
void evidence_boundary(int group, zend_execute_data *e);
void evidence_tick(const struct case_frame *top, ns elapsed);
void evidence_leave(const struct case_frame *f, zend_execute_data *e, ns elapsed);
/* Whether a lifecycle hook beginning or ending changes the open hooks, which
 * evidence_hook then does once the time before it is accounted. */
int evidence_hook_changes(zend_execute_data *e, enum hook_call call);
void evidence_hook(zend_execute_data *e, enum hook_call call);
int vendor_path(const char *path);
int evidence_scan_visit(zend_execute_data *e);
int evidence_hashing_group(zend_execute_data *e);
int evidence_boot_work(zend_execute_data *e);
const struct site *evidence_boundary_site(int group);
/* The caller of the slowest stream_select() on HTTP responses. */
const struct site *evidence_stream_site(void);
const struct site *evidence_sleep_site(void);
const struct site *evidence_lazy_site(void);
/* Calls and time of each caller that asked for garbage collection, by row; NULL past the last one. */
const struct site *evidence_gc_caller(unsigned row, unsigned *calls, ns *time);
void first_site(zend_execute_data *e, struct site *site);
/* A mysqli statement was prepared, created or initialized (see evidence.c). */
void evidence_statement(zend_execute_data *e, zval *value);
/* A PDO or mysqli connection opened: remember its driver. */
void evidence_driver(zend_execute_data *e);
/* The drivers this process connected with, space-separated. */
const char *evidence_drivers(void);
zval *declared_property(zend_execute_data *e, const char *name);

/* Trace records (records.c). */
void record_case(ns elapsed);
void record_exclusion(const char *reason);
void record_outside(ns now);
void record_footer(void);

/* Observer registration (hooks.c). */
void hooks_index(void);
zend_observer_fcall_handlers hooks_for(zend_execute_data *e);

#pragma GCC visibility pop

#endif

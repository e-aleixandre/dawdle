/* Accounting: who owns each nanosecond. Inside TestCase::run, time goes to
 * the innermost observed frame running in the case; outside it, to the
 * innermost observed frame of the process account. A case that cannot be
 * timed soundly (fibers beyond the tracked bounds, unmatched frames, process
 * isolation, exit) is excluded with a reason instead of being reported with
 * wrong numbers. */
#ifdef HAVE_CONFIG_H
#include "config.h"
#endif
#include "probe.h"
#include "trace.h"
#include "Zend/zend_exceptions.h"
#include "Zend/zend_fibers.h"
#include "Zend/zend_gc.h"
#include <sys/resource.h>
#include <time.h>

#define GROUP_NAME(x) #x,
const char *const group_names[GROUP_COUNT] = {GROUPS(GROUP_NAME)};
#undef GROUP_NAME

struct test_case probe_case;
struct outside probe_outside;
/* An isolation parent's run frame while its child executes the case. */
static zend_execute_data *parked;
static int (*previous_gc)(void);

/* Fibers run on one thread and switch only into a fiber (start, resume) or
 * back to the context that resumed it (suspend, return, throw). So the case's
 * stack is a stack of segments: the frames of the context the case started
 * in, then those of each fiber running above it. A suspended fiber's frames
 * leave the stack until it resumes, so the stack, the active groups and the
 * time always describe what runs. Past these bounds the case is excluded. */
#define MAX_FIBERS 16
#define FIBER_FRAMES 128
static struct {
    zend_fiber_context *root; /* Where TestCase::run started. */
    unsigned running;
    struct {
        zend_fiber_context *context;
        unsigned base; /* The stack depth its frames start at. */
    } chain[MAX_FIBERS];
    /* Suspended fibers with observed frames open; a free slot has no context. */
    struct {
        zend_fiber_context *context;
        unsigned frames;
        ns since;
        struct case_frame stack[FIBER_FRAMES];
    } suspended[MAX_FIBERS];
} fibers;

static inline ns now(void)
{
    struct timespec v;
    clock_gettime(CLOCK_MONOTONIC, &v);
    return (ns)v.tv_sec * 1000000000 + v.tv_nsec;
}

static inline ns timeval_ns(struct timeval v)
{
    return (ns)v.tv_sec * 1000000000 + (ns)v.tv_usec * 1000;
}

/* Reading CPU time is a system call, about ten times the cost of now(): read
 * it at both ends of a case, never at every frame. */
static struct cpu_time cpu_now(void)
{
    struct timespec v;
    struct rusage children;
    if (clock_gettime(CLOCK_PROCESS_CPUTIME_ID, &v) || getrusage(RUSAGE_CHILDREN, &children))
        return (struct cpu_time){-1, -1};
    return (struct cpu_time){(ns)v.tv_sec * 1000000000 + v.tv_nsec,
                             timeval_ns(children.ru_utime) + timeval_ns(children.ru_stime)};
}

int probe_observing(void)
{
    return !trace_off();
}

int probe_timing(void)
{
    return trace_writing() && probe_case.running && !probe_case.invalid;
}

int probe_top_frame(zend_execute_data *e)
{
    const struct test_case *c = &probe_case;
    return trace_writing() && c->depth && c->stack[c->depth - 1].frame == e;
}

/* Outside cases, time with no observed frame open belongs to Other. */
static void outside_tick(ns t)
{
    struct outside *o = &probe_outside;
    ns d = t - o->prior;
    o->time.exclusive[o->depth ? o->stack[o->depth - 1].group : Other] += d;
    o->wall += d;
    o->prior = t;
}

static void outside_pop(ns t)
{
    struct outside *o = &probe_outside;
    int g = o->stack[--o->depth].group;
    ns elapsed = t - o->stack[o->depth].start;
    if (!--o->time.active[g]) {
        o->time.inclusive[g] += elapsed;
        /* The slowest outermost wait names its non-vendor caller. */
        if (g == Wait && elapsed > o->max_wait) {
            o->max_wait = elapsed;
            o->wait_site = o->pending_site;
        }
    }
}

static void outside_enter(int g, zend_execute_data *e)
{
    struct outside *o = &probe_outside;
    if (parked)
        return;
    ns t = now();
    outside_tick(t);
    /* Deeper calls stay charged to their observed ancestor. */
    if (o->depth == OUTSIDE_DEPTH)
        return;
    if (g == Wait && !o->time.active[Wait]) {
        o->pending_site = (struct site){0};
        first_site(e, &o->pending_site);
    }
    o->stack[o->depth].frame = e;
    o->stack[o->depth].group = g;
    o->stack[o->depth++].start = t;
    if (!is_boundary(g) || !o->time.active[g])
        ++o->time.calls[g];
    ++o->time.active[g];
}

static inline void outside_resume(ns t)
{
    probe_outside.prior = probe_outside.last_end = t;
}

/* Frames left open by fibers or unwinding are matched, never popped blindly. */
static void outside_leave(zend_execute_data *e)
{
    struct outside *o = &probe_outside;
    if (parked) {
        if (parked == e) {
            parked = NULL;
            outside_resume(now());
        }
        return;
    }
    if (!o->depth || o->stack[o->depth - 1].frame != e)
        return;
    ns t = now();
    outside_tick(t);
    outside_pop(t);
}

static void outside_close(ns t)
{
    outside_tick(t);
    while (probe_outside.depth)
        outside_pop(t);
}

/* A case or the shutdown ends the interval, so no outside frame spans a case. */
static void outside_pause(ns t)
{
    outside_close(t);
    if (!probe_outside.seen_case)
        probe_outside.before_first = probe_outside.wall;
}

/* Name the case from declared state only: no magic methods or accessors. */
static void name_case(zend_execute_data *e)
{
    struct test_case *c = &probe_case;
    zend_class_entry *ce = Z_OBJCE(e->This);
    snprintf(c->file, sizeof c->file, "%s", ZSTR_VAL(ce->info.user.filename));
    snprintf(c->label, sizeof c->label, "%s", ZSTR_VAL(ce->name));
    strcpy(c->method, "?");
    /* Pest 2/3 generate a class via eval. Read only the literal static default,
       not user-defined accessors, printable test descriptions or dataset values. */
    if (!strncmp(c->label, "P\\", 2)) {
        zend_property_info *pi = zend_hash_str_find_ptr(&ce->properties_info, "__filename", sizeof("__filename") - 1);
        if (pi && (pi->flags & ZEND_ACC_STATIC) && pi->offset < (uint32_t)ce->default_static_members_count) {
            zval *path = &ce->default_static_members_table[pi->offset];
            if (Z_TYPE_P(path) == IS_STRING) {
                snprintf(c->file, sizeof c->file, "%s", Z_STRVAL_P(path));
                probe_evidence.pest = 1;
            }
        }
    }
    /* The method is a declared property on PHPUnit's base. */
    const char *properties[] = {"methodName", "name"};
    for (int i = 0; i < 2; i++) {
        zval *value = declared_property(e, properties[i]);
        if (value && Z_TYPE_P(value) == IS_STRING) {
            snprintf(c->method, sizeof c->method, "%s", Z_STRVAL_P(value));
            break;
        }
    }
}

static void begin_case(zend_execute_data *e, ns t)
{
    struct test_case *c = &probe_case;
    c->cpu = cpu_now();
    outside_pause(t);
    probe_outside.seen_case = 1;
    memset(&c->time, 0, sizeof c->time);
    c->clipped = 0;
    c->in_setup = c->in_http = 0;
    fibers.root = EG(current_fiber_context);
    fibers.running = 0;
    for (unsigned i = 0; i < MAX_FIBERS; i++)
        fibers.suspended[i].context = NULL;
    evidence_reset();
    name_case(e);
    c->start = c->prior = t;
    c->running = 1;
}

static void exclude_case(void)
{
    struct test_case *c = &probe_case;
    record_exclusion(c->invalid);
    c->depth = c->running = 0;
    c->invalid = NULL;
    outside_resume(now());
}

static void end_case(ns t)
{
    struct test_case *c = &probe_case;
    /* exit() unwinds the run frame like a return; a fatal error closes it at shutdown. */
    if ((EG(exception) && zend_is_unwind_exit(EG(exception))) || (EG(flags) & EG_FLAGS_IN_SHUTDOWN)) {
        c->invalid = "aborted";
        exclude_case();
        return;
    }
    struct cpu_time cpu = cpu_now();
    if (c->cpu.process >= 0 && cpu.process >= 0)
        c->cpu = (struct cpu_time){cpu.process - c->cpu.process, cpu.children - c->cpu.children};
    else
        c->cpu.process = -1;
    record_case(t - c->start);
    c->running = 0;
    /* Leave the trace write out of both accounts. */
    outside_resume(now());
}

/* The statements and commands a database reset runs (Laravel, Doctrine or
 * Foundry) are the reset's own work: charge them to the innermost reset, not
 * to the application's SQL or processes. */
static int owner(const struct test_case *c, int g)
{
    if (!(is_pdo(g) || g == Spawn || g == Wait || g == Poll) || !resetting())
        return g;
    for (unsigned i = c->depth; i-- > 0;)
        if (is_reset(c->stack[i].group))
            return c->stack[i].group;
    return g;
}

static inline void tick(ns t)
{
    struct test_case *c = &probe_case;
    struct case_frame *top = &c->stack[c->depth - 1];
    ns d = t - c->prior;
    c->time.exclusive[owner(c, top->group)] += d;
    c->prior = t;
    if (is_pdo(top->group) || top->group == GC)
        top->self += d;
    if (c->time.active[Setup])
        c->in_setup += d;
    if (c->time.active[Request])
        c->in_http += d;
    evidence_tick(top, d);
}

/* Lazy loads of either kind count once while any is on the running stack:
 * frames of a fiber can overlap those of the context that resumed it. */
static inline int lazy_loading(const struct test_case *c)
{
    return c->time.active[LazyLoad] || c->time.active[DoctrineLazyLoad];
}

static inline int is_lazy(int g)
{
    return g == LazyLoad || g == DoctrineLazyLoad;
}

/* Call before a frame of group g becomes active. */
static inline void lazy_open(struct test_case *c, int g, ns t)
{
    if (is_lazy(g) && !lazy_loading(c))
        c->lazy_opened = t;
}

/* Call after a frame of group g stops being active. */
static inline void lazy_close(const struct test_case *c, int g, ns t)
{
    if (is_lazy(g) && !lazy_loading(c))
        probe_evidence.lazy_ns += t - c->lazy_opened;
}

void probe_enter(int g, zend_execute_data *e)
{
    struct test_case *c = &probe_case;
    /* trace_off() is per thread: in a ZTS build, a thread that does not trace
     * returns before it reads the tracing thread's case. */
    if (trace_off() || c->invalid)
        return;
    if (!c->running && g != Case) {
        outside_enter(g, e);
        return;
    }
    if (!trace_writing())
        return;
    if (c->depth >= MAX_DEPTH) {
        c->invalid = "depth";
        return;
    }
    if (!c->running && (Z_TYPE(e->This) != IS_OBJECT || Z_OBJCE(e->This)->type != ZEND_USER_CLASS))
        return;
    ns t = now();
    if (!c->running)
        begin_case(e, t);
    else {
        tick(t);
        /* A test run from inside another test is ordinary work of the outer case. */
        if (g == Case)
            g = Other;
    }
    struct case_frame *f = &c->stack[c->depth];
    g = evidence_enter(g, e, f);
    f->self = 0;
    f->frame = e;
    f->group = g;
    f->start = t;
    c->depth++;
    if (!is_boundary(g))
        ++c->time.calls[g];
    else if (!c->time.active[g]) {
        evidence_boundary(g, e);
        ++c->time.calls[g];
    }
    lazy_open(c, g, t);
    if (!c->time.active[g]++)
        c->time.opened[g] = t;
}

void probe_leave(zend_execute_data *e, zval *value)
{
    struct test_case *c = &probe_case;
    (void)value;
    if (trace_off())
        return;
    if (!c->running) {
        outside_leave(e);
        return;
    }
    if (!trace_writing())
        return;
    /* A fiber returning from a frame it opened before this case tracked it. */
    if (!c->invalid && fibers.running && c->depth == fibers.chain[fibers.running - 1].base)
        return;
    /* The outer run frame remains our synchronization point even after overflow
     * or a suspended frame. Never pop an unrelated frame to repair a mismatch. */
    if (!c->invalid && (!c->depth || c->stack[c->depth - 1].frame != e))
        c->invalid = "stack";
    if (c->invalid) {
        if (c->stack[0].frame == e)
            exclude_case();
        return;
    }
    ns t = now();
    tick(t);
    const struct case_frame *f = &c->stack[--c->depth];
    ns elapsed = t - f->start;
    if (!--c->time.active[f->group])
        c->time.inclusive[f->group] += t - c->time.opened[f->group];
    lazy_close(c, f->group, t);
    evidence_leave(f, e, elapsed);
    if (f->group == Case)
        end_case(t);
}

void probe_run(zend_execute_data *e)
{
    trace_open();
    probe_enter(Case, e);
}

/* Observe the actual handoff, not configuration flags: XML, attributes and
 * CLI options all reach this point. Only the child executes the test. A parent
 * that hands off its first case before writing anything leaves no trace. */
void probe_park_case(void)
{
    struct test_case *c = &probe_case;
    if (!probe_timing())
        return;
    if (trace_workers()) {
        parked = c->stack[0].frame;
        c->depth = c->running = 0;
        trace_discard();
    } else
        c->invalid = "process_isolation";
}

void probe_count_command(void)
{
    if (trace_off())
        return;
    if (!probe_case.running) {
        if (!parked)
            ++probe_outside.commands;
    } else if (probe_timing())
        ++probe_evidence.process.commands;
}

/* Factory builds and change-set scans keep counters that assume their frames
 * nest in time, so a fiber cannot suspend inside one. */
static int suspendable(const struct case_frame *f)
{
    return f->group != Scan && !((f->group == Factory || f->group == Foundry) && f->factory >= 0);
}

/* The running fiber goes back to the context that resumed it: its frames
 * leave the stack, and their groups stop being active, until it resumes. */
static void fiber_leave(zend_fiber_context *from, ns t)
{
    struct test_case *c = &probe_case;
    unsigned base = fibers.chain[--fibers.running].base, n = c->depth - base, slot = 0;
    if (!n)
        return;
    /* The engine ends the frames of a finished fiber before this switch,
     * unless a fatal error bailed out of it: the process is ending. */
    if (from->status == ZEND_FIBER_STATUS_DEAD) {
        c->invalid = "aborted";
        return;
    }
    while (slot < MAX_FIBERS && fibers.suspended[slot].context)
        ++slot;
    if (slot == MAX_FIBERS || n > FIBER_FRAMES) {
        c->invalid = "fiber";
        return;
    }
    for (unsigned i = base; i < c->depth; i++)
        if (!suspendable(&c->stack[i])) {
            c->invalid = "fiber";
            return;
        }
    for (unsigned i = base; i < c->depth; i++) {
        int g = c->stack[i].group;
        if (!--c->time.active[g])
            c->time.inclusive[g] += t - c->time.opened[g];
        lazy_close(c, g, t);
    }
    memcpy(fibers.suspended[slot].stack, &c->stack[base], n * sizeof *c->stack);
    fibers.suspended[slot].context = from;
    fibers.suspended[slot].frames = n;
    fibers.suspended[slot].since = t;
    c->depth = base;
}

/* A fiber starts or resumes above the running one, with the frames it left open. */
static void fiber_enter(zend_fiber_context *to, ns t)
{
    struct test_case *c = &probe_case;
    if (fibers.running == MAX_FIBERS) {
        c->invalid = "fiber";
        return;
    }
    fibers.chain[fibers.running].context = to;
    fibers.chain[fibers.running++].base = c->depth;
    for (unsigned slot = 0; slot < MAX_FIBERS; slot++) {
        if (fibers.suspended[slot].context != to)
            continue;
        unsigned n = fibers.suspended[slot].frames;
        if (c->depth + n > MAX_DEPTH) {
            c->invalid = "depth";
            return;
        }
        memcpy(&c->stack[c->depth], fibers.suspended[slot].stack, n * sizeof *c->stack);
        fibers.suspended[slot].context = NULL;
        for (unsigned i = c->depth; i < c->depth + n; i++) {
            struct case_frame *f = &c->stack[i];
            /* A frame's elapsed time is its time on the stack, not its wall span. */
            f->start += t - fibers.suspended[slot].since;
            lazy_open(c, f->group, t);
            if (!c->time.active[f->group]++)
                c->time.opened[f->group] = t;
        }
        c->depth += n;
        return;
    }
}

static void switch_fiber(zend_fiber_context *from, zend_fiber_context *to)
{
    struct test_case *c = &probe_case;
    if (probe_timing()) {
        unsigned n = fibers.running;
        zend_fiber_context *top = n ? fibers.chain[n - 1].context : fibers.root;
        tick(now());
        /* A case started inside a fiber could suspend with it. */
        if (from != top || fibers.root != EG(main_fiber_context))
            c->invalid = "fiber";
        else if (n && to == (n > 1 ? fibers.chain[n - 2].context : fibers.root))
            fiber_leave(from, c->prior);
        else
            fiber_enter(to, c->prior);
        return;
    }
    /* Frames of a suspended fiber would otherwise absorb the following time. */
    if (!trace_off() && !c->running && !parked && probe_outside.depth)
        outside_close(now());
}

/* A context address can be reused by the next fiber. */
static void destroy_fiber(zend_fiber_context *context)
{
    if (trace_off())
        return;
    for (unsigned slot = 0; slot < MAX_FIBERS; slot++)
        if (fibers.suspended[slot].context == context)
            fibers.suspended[slot].context = NULL;
}

/* Hooks are followed in the case's own context only, never inside a fiber. */
void probe_hook(zend_execute_data *e, enum hook_call call)
{
    if (!probe_timing() || fibers.running || !evidence_hook_changes(e, call))
        return;
    tick(now());
    evidence_hook(e, call);
}

/* The frame of gc_collect_cycles() when PHP code called it; NULL when the
 * engine collects on its own, whatever function is running then. */
static zend_execute_data *requested_gc(void)
{
    zend_execute_data *e = EG(current_execute_data);
    return e && e->func && e->func->type == ZEND_INTERNAL_FUNCTION && !e->func->common.scope &&
                   e->func->common.function_name &&
                   zend_string_equals_literal(e->func->common.function_name, "gc_collect_cycles")
               ? e
               : NULL;
}

static int collect(void)
{
    zend_execute_data *e = requested_gc();
    probe_enter(GC, e);
    int n = previous_gc();
    if (probe_timing() && n > 0) {
        probe_evidence.memory.collected += (unsigned)n;
        if (e)
            probe_evidence.requested_gc.collected += (unsigned)n;
    }
    probe_leave(e, NULL);
    return n;
}

void probe_start(void)
{
    evidence_start();
    outside_resume(now());
    zend_observer_fiber_switch_register(switch_fiber);
    zend_observer_fiber_destroy_register(destroy_fiber);
    previous_gc = gc_collect_cycles;
    gc_collect_cycles = collect;
}

void probe_stop(void)
{
    if (gc_collect_cycles == collect)
        gc_collect_cycles = previous_gc;
}

void probe_finish(void)
{
    struct test_case *c = &probe_case;
    if (!trace_owned())
        return;
    if (c->running) {
        if (!c->invalid)
            c->invalid = "aborted";
        exclude_case();
    }
    ns t = now();
    if (parked) {
        parked = NULL;
        outside_resume(t);
    }
    outside_pause(t);
    record_outside(t);
    record_footer();
}

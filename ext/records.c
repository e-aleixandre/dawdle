/* Trace records: the private line format the analyzer (src/report.php,
 * readTrace) parses by position. Change both sides together. */
#ifdef HAVE_CONFIG_H
#include "config.h"
#endif
#include "probe.h"
#include "trace.h"
#include "Zend/zend_alloc.h"

/* A site is two fields: the application caller and its vendor packages. */
static void site_fields(const struct site *s)
{
    trace_text(s->where);
    trace_text(s->packages);
}

static void hashing_fields(const struct hashing_scope *h)
{
    site_fields(&h->site);
    trace_number(h->cost);
    trace_number(h->time_cost);
}

static void reads_row(const char *scope, const struct reads *r)
{
    if (r->peak < REPEATED_READS)
        return;
    trace_tag('R');
    trace_text(scope);
    trace_number(r->peak);
    trace_number(r->ops);
    trace_number((uint64_t)r->pdo);
    site_fields(&r->site);
    trace_end_line();
}

static void measurement_rows(void)
{
    const struct evidence *ev = &probe_evidence;
    trace_tag('M');
    trace_number(ev->memory.start);
    trace_number(zend_memory_usage(0));
    trace_number(ev->memory.peak_start);
    trace_number(zend_memory_peak_usage(0));
    trace_number(ev->memory.collected);
    trace_number((uint64_t)ev->sleep.max);
    trace_number(ev->sleep.sql_between);
    trace_number(ev->process.commands);
    site_fields(&ev->process.site.site);
    if (probe_case.cpu.process >= 0) {
        trace_number((uint64_t)probe_case.cpu.process);
        trace_number((uint64_t)probe_case.cpu.children);
    }
    trace_end_line();
    if (ev->setup.ops || ev->setup.flushes || ev->setup.builds || ev->setup.loads) {
        trace_tag('A');
        trace_number(ev->setup.ops);
        trace_number(ev->setup.flushes);
        trace_number(ev->setup.builds);
        trace_number(ev->setup.loads);
        trace_number((uint64_t)ev->setup.scenario);
        trace_number((uint64_t)ev->setup.sleep);
        trace_end_line();
    }
    if (ev->sql.max_op || ev->sql.ddl || ev->sql.truncates) {
        trace_tag('D');
        trace_number((uint64_t)ev->sql.max_op);
        trace_number(ev->sql.stalls);
        trace_number((uint64_t)ev->sql.stalled);
        trace_number(ev->sql.ddl);
        trace_number(ev->sql.truncates);
        trace_number((uint64_t)ev->sql.reset_pdo);
        trace_number((uint64_t)ev->sql.reset_body);
        site_fields(&ev->sql.stall_site.site);
        site_fields(&ev->sql.reset_site.site);
        trace_end_line();
    }
}

/* The collections that code asked for: all of them, then one row per caller. */
static void gc_rows(void)
{
    unsigned calls;
    ns time;
    const struct site *caller;
    if (!probe_evidence.requested_gc.calls)
        return;
    trace_tag('Q');
    trace_number(probe_evidence.requested_gc.calls);
    trace_number((uint64_t)probe_evidence.requested_gc.time);
    trace_number(probe_evidence.requested_gc.collected);
    trace_end_line();
    for (unsigned i = 0; (caller = evidence_gc_caller(i, &calls, &time)); ++i) {
        trace_tag('Q');
        trace_number(calls);
        trace_number((uint64_t)time);
        site_fields(caller);
        trace_end_line();
    }
}

static void profile_rows(void)
{
    const struct evidence *ev = &probe_evidence;
    reads_row("request", &ev->reads.worst_request);
    reads_row("body", &ev->reads.body);
    if (ev->lazy_ns) {
        trace_tag('L');
        trace_number((uint64_t)ev->lazy_ns);
        site_fields(evidence_lazy_site());
        trace_end_line();
    }
    if (!ev->factory.top)
        return;
    trace_tag('F');
    trace_number(ev->factory.top);
    trace_number(ev->factory.nested);
    trace_number(ev->factory.max_depth);
    trace_number((uint64_t)ev->factory.inclusive);
    trace_number((uint64_t)ev->factory.cascade_ns);
    trace_number((uint64_t)ev->factory.cascade_scan);
    trace_end_line();
    /* Per-class rows only explain a cascade, and only when complete. */
    for (unsigned i = 0; !(probe_case.clipped & CLIP_FACTORIES) && ev->factory.nested && i < ev->factory.classes; ++i) {
        const struct factory_class *c = &probe_factories[i];
        trace_tag('C');
        trace_text(c->ce ? ZSTR_VAL(c->ce->name) : "<anonymous>");
        trace_number(c->top);
        trace_number(c->nested);
        trace_number((uint64_t)c->inclusive);
        trace_number((uint64_t)c->nested_ns);
        trace_number((uint64_t)c->cascade_ns);
        trace_end_line();
    }
}

/* Lifecycle hooks with net time; only with every hook in the table, like factory classes. */
static void lifecycle_rows(void)
{
    const struct evidence *ev = &probe_evidence;
    for (unsigned i = 0; !(probe_case.clipped & CLIP_HOOKS) && i < ev->lifecycle.count; ++i) {
        const struct lifecycle_hook *h = &ev->lifecycle.hooks[i];
        char site[SITE_SIZE];
        if (!h->net)
            continue;
        snprintf(site, sizeof site, "%s:%u", ZSTR_VAL(h->file), h->line);
        trace_tag('H');
        trace_text(h->teardown ? "teardown" : "setup");
        trace_text(site);
        trace_number((uint64_t)h->net);
        trace_number((uint64_t)h->own);
        trace_number((uint64_t)h->sleep);
        trace_number((uint64_t)h->hash);
        trace_number((uint64_t)h->reset);
        trace_number(h->ops);
        /* Statements a setup ran for a body that touched no database, request or process. */
        trace_number(!h->teardown && h->ops && !ev->body_io);
        trace_end_line();
    }
}

static void group_row(int g, const struct accounts *a)
{
    trace_tag('G');
    trace_text(group_names[g]);
    trace_number((uint64_t)a->calls[g]);
    trace_number((uint64_t)a->exclusive[g]);
    trace_number((uint64_t)a->inclusive[g]);
}

/* Boundary groups carry their slowest call's caller, nested sleep and own evidence. */
static void boundary_fields(int g)
{
    const struct evidence *ev = &probe_evidence;
    site_fields(evidence_boundary_site(g));
    trace_number((uint64_t)ev->boundary_sleep[g - FIRST_BOUNDARY]);
    if (g == Redis)
        trace_number(ev->redis_sweeps);
    if (g == OutboundHttp) {
        trace_number((uint64_t)ev->http.multi_wait);
        trace_number(ev->http.retry_sleeps);
        trace_number((uint64_t)ev->http.retry_sleep);
    }
}

void record_case(ns elapsed)
{
    if (!trace_owned())
        return;
    const struct test_case *c = &probe_case;
    const struct evidence *ev = &probe_evidence;
    trace_tag('T');
    trace_number((uint64_t)elapsed);
    trace_number((uint64_t)c->clipped);
    trace_number(probe_sql.calls);
    trace_number(probe_sql.repeats);
    trace_number(probe_sql.peak);
    trace_number((uint64_t)c->in_setup);
    trace_number((uint64_t)c->in_http);
    trace_text(c->file);
    trace_text(c->label);
    trace_text(c->method);
    site_fields(evidence_sleep_site());
    trace_end_line();
    trace_tag('X');
    trace_number((uint64_t)ev->pest);
    trace_number(ev->factory.ops);
    trace_number(ev->factory.peak);
    trace_number(ev->factory.select_peak);
    trace_number((uint64_t)ev->factory.pdo);
    hashing_fields(&ev->hashing.app);
    hashing_fields(&ev->hashing.factory);
    trace_end_line();
    measurement_rows();
    gc_rows();
    profile_rows();
    lifecycle_rows();
    for (int g = 0; g < GROUP_COUNT; g++) {
        if (!c->time.calls[g] && !c->time.exclusive[g])
            continue;
        group_row(g, &c->time);
        if (is_boundary(g))
            boundary_fields(g);
        if (g == HttpWait) {
            site_fields(evidence_stream_site());
            trace_number((uint64_t)probe_evidence.http.stream_wait);
        }
        trace_end_line();
    }
    for (unsigned i = 0; i < probe_scans.count; i++) {
        trace_tag('S');
        trace_number(probe_scans.runs[i].visits);
        trace_number(probe_scans.runs[i].repeated);
        trace_number((uint64_t)probe_scans.runs[i].self);
        trace_end_line();
    }
    trace_tag('.');
    trace_end_line();
    trace_flush();
}

void record_exclusion(const char *reason)
{
    if (!trace_owned())
        return;
    trace_tag('I');
    trace_text(reason);
    trace_text(probe_case.file);
    trace_text(probe_case.method);
    trace_end_line();
    trace_flush();
}

void record_outside(ns now)
{
    if (!trace_owned())
        return;
    const struct outside *o = &probe_outside;
    trace_tag('O');
    trace_number((uint64_t)o->wall);
    trace_number((uint64_t)o->before_first);
    trace_number((uint64_t)(o->seen_case ? now - o->last_end : 0));
    trace_number(o->commands);
    trace_number((uint64_t)o->max_wait);
    site_fields(&o->wait_site);
    trace_text(evidence_drivers());
    trace_end_line();
    for (int g = 0; g < GROUP_COUNT; g++) {
        if (o->time.calls[g] || o->time.exclusive[g]) {
            group_row(g, &o->time);
            trace_end_line();
        }
    }
    trace_tag('.');
    trace_end_line();
}

void record_footer(void)
{
    if (!trace_owned())
        return;
    trace_tag('E');
    trace_tag('N');
    trace_tag('D');
    trace_end_line();
    trace_flush();
}

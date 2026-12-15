/* Transport: the controller creates a private spool directory (0700) and
 * passes its path and dev:ino identity. Each process that runs a case creates
 * its own file (0600) there and appends every case as it ends. Nothing else
 * is shared: no pipe a descendant could hold open, no file another process
 * writes to. */
#ifdef HAVE_CONFIG_H
#include "config.h"
#endif
#include "php.h"
#include "trace.h"
#include <errno.h>
#include <fcntl.h>
#include <sys/stat.h>
#include <unistd.h>

/* Only the main CLI thread joins the spool; other threads see both closed. */
ZEND_TLS int spool_fd = -1;
ZEND_TLS int trace_fd = -1;

static struct {
    pid_t owner; /* A forked copy inherits the descriptor but never writes. */
    int workers;
    int bare; /* The trace holds only its header: it can still be discarded. */
    size_t used;
    char buffer[16384];
    char name[64];
} trace;

/* Accept only the directory the controller created for this run. */
static int pin_spool(const char *path)
{
    const char *expected = getenv("DAWDLE_SPOOL_ID");
    int fd = expected ? open(path, O_RDONLY | O_DIRECTORY | O_NOFOLLOW | O_CLOEXEC) : -1;
    if (fd < 0)
        return -1;
    struct stat status;
    char id[64];
    if (fstat(fd, &status) == 0 && status.st_uid == geteuid() && (status.st_mode & 0777) == 0700) {
        snprintf(id, sizeof id, "%llu:%llu", (unsigned long long)status.st_dev, (unsigned long long)status.st_ino);
        if (!strcmp(id, expected))
            return fd;
    }
    close(fd);
    return -1;
}

/* Children of the serial runner start clean: no module, no spool, the
 * user's own ini scan list. */
static void release_children(void)
{
    if (getenv("DAWDLE_MODULE")) {
        const char *scan = getenv("DAWDLE_ORIGINAL_SCAN");
        if (scan)
            setenv("PHP_INI_SCAN_DIR", scan, 1);
        else
            unsetenv("PHP_INI_SCAN_DIR");
    }
    static const char *const variables[] = {"DAWDLE_MODULE", "DAWDLE_ORIGINAL_SCAN", "DAWDLE_SPOOL_DIR",
                                            "DAWDLE_SPOOL_ID", "DAWDLE_SERIAL_DEPTH"};
    for (size_t i = 0; i < sizeof variables / sizeof *variables; ++i)
        unsetenv(variables[i]);
}

/* Without DAWDLE_SERIAL_DEPTH every descendant may run cases (workers,
 * isolated children). With it, only one process does: depth 0 is a runner
 * started directly, depth 1 the child `php artisan test` starts. A stray variable never stops PHP. */
int trace_join(void)
{
    const char *dir = getenv("DAWDLE_SPOOL_DIR");
    const char *depth = getenv("DAWDLE_SERIAL_DEPTH");
    trace.owner = getpid();
    if (!dir || !*dir)
        return 0;
    if (!depth) {
        spool_fd = pin_spool(dir);
        trace.workers = spool_fd >= 0;
        return trace.workers;
    }
    if (!strcmp(depth, "1")) {
        setenv("DAWDLE_SERIAL_DEPTH", "0", 1);
        return 0;
    }
    if (strcmp(depth, "0"))
        return 0;
    spool_fd = pin_spool(dir);
    release_children();
    return spool_fd >= 0;
}

int trace_workers(void)
{
    return trace.workers;
}

int trace_off(void)
{
    return trace_fd < 0 && spool_fd < 0;
}

int trace_writing(void)
{
    return trace_fd >= 0;
}

int trace_owned(void)
{
    return trace_fd >= 0 && trace.owner == getpid();
}

/* The directory is pinned at startup. Create nothing for PHP helpers or the
 * coordinator. PID reuse is harmless: never append to an earlier process's trace.
 * The spool stays open until the first record, so a trace that never gets one
 * can be discarded. */
void trace_open(void)
{
    if (spool_fd < 0 || trace_fd >= 0)
        return;
    trace.owner = getpid();
    for (unsigned i = 0; i < 1024; ++i) {
        snprintf(trace.name, sizeof trace.name, "%ld-%u.trace", (long)trace.owner, i);
        trace_fd = openat(spool_fd, trace.name, O_CREAT | O_EXCL | O_WRONLY | O_CLOEXEC, 0600);
        if (trace_fd >= 0 || errno != EEXIST)
            break;
    }
    if (trace_fd < 0) {
        close(spool_fd);
        spool_fd = -1;
        fprintf(stderr, "Dawdle: cannot create the trace file; check TMPDIR.\n");
        return;
    }
    trace_tag('W');
    trace_number(1); /* Private framing version. */
    trace_end_line();
    trace_flush();
    if (trace_fd < 0) {
        /* The header did not reach the disk: give up, as for a trace that cannot be created. */
        close(spool_fd);
        spool_fd = -1;
        return;
    }
    trace.bare = 1;
}

/* An isolation parent that hands off its first case would otherwise leave a
 * trace without cases, counted as a stopped process if a signal ends it. */
void trace_discard(void)
{
    if (!trace.bare || !trace_owned())
        return;
    close(trace_fd);
    trace_fd = -1;
    trace.bare = 0;
    unlinkat(spool_fd, trace.name, 0);
}

void trace_close(void)
{
    if (spool_fd >= 0)
        close(spool_fd);
    if (trace_fd >= 0)
        close(trace_fd);
    spool_fd = trace_fd = -1;
}

/* Plain write(2), no stdio: no locks, and no inherited FILE buffer for a
 * forked copy to flush twice. Large records spill in bounded chunks. */
void trace_flush(void)
{
    size_t pos = 0;
    while (pos < trace.used && trace_fd >= 0) {
        ssize_t n = write(trace_fd, trace.buffer + pos, trace.used - pos);
        if (n < 0 && errno == EINTR)
            continue;
        if (n <= 0) {
            /* A partly written trace cannot be repaired; the reader drops its last record. */
            fprintf(stderr, "Dawdle: cannot write the trace; check free space in TMPDIR. The report will be partial.\n");
            close(trace_fd);
            trace_fd = -1;
            break;
        }
        pos += (size_t)n;
    }
    trace.used = 0;
}

static inline void put(char c)
{
    if (trace.used == sizeof trace.buffer)
        trace_flush();
    trace.buffer[trace.used++] = c;
}

void trace_tag(char tag)
{
    if (trace.bare) {
        trace.bare = 0;
        close(spool_fd);
        spool_fd = -1;
    }
    put(tag);
}

void trace_text(const char *text)
{
    put('\t');
    for (; *text; ++text)
        put((unsigned char)*text < 32 || *text == 127 ? '?' : *text);
}

void trace_number(uint64_t value)
{
    char digits[20];
    unsigned n = 0;
    do {
        digits[n++] = (char)('0' + value % 10);
    } while ((value /= 10) != 0);
    put('\t');
    while (n)
        put(digits[--n]);
}

void trace_end_line(void)
{
    put('\n');
}

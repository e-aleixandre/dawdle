/* Transport: one private trace file per test process in the controller's spool. */
#ifndef DAWDLE_TRACE_H
#define DAWDLE_TRACE_H

#include <stdint.h>

#pragma GCC visibility push(hidden)

/* Decide this process's role from the controller's environment. Call from
 * MINIT, before PHP copies the environment into $_ENV and $_SERVER. Returns
 * whether this process may run profiled cases. */
int trace_join(void);
/* Isolated children load the module and write their own traces. */
int trace_workers(void);
/* Neither a pinned spool nor an open trace: nothing can be written. */
int trace_off(void);
/* This process's trace is open, whether or not it created it. */
int trace_writing(void);
/* The trace is open and belongs to this process, not to a forked copy. */
int trace_owned(void);
/* Create this process's trace in the pinned spool on its first case. */
void trace_open(void);
/* Remove the trace while it holds only its header; a later case creates it again. */
void trace_discard(void);
void trace_close(void);

/* Records are lines of tab-separated fields; control bytes become '?'. */
void trace_tag(char tag);
void trace_text(const char *text);
void trace_number(uint64_t value);
void trace_end_line(void);
/* Push buffered records to the file. Called at the end of every case, so a
 * killed process loses at most the case it was running. */
void trace_flush(void);

#pragma GCC visibility pop

#endif

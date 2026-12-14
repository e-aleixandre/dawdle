/* Selective wall-clock observer for a single PHP CLI request (Linux/macOS, main thread only).
 *
 *   hooks.c     which calls are observed, and as which group
 *   probe.c     time accounting per case and outside cases
 *   evidence.c  what a case collects beyond its group times
 *   records.c   the trace lines the analyzer reads
 *   trace.c     the private spool file each test process writes
 */
#ifdef HAVE_CONFIG_H
#include "config.h"
#endif
#include "php_dawdle.h"
#include "SAPI.h"
#include "ext/standard/info.h"
#include "probe.h"
#include "trace.h"

/* A stray env variable must not prevent an unrelated PHP CLI from starting. */
PHP_MINIT_FUNCTION(dawdle)
{
    (void)type;
    (void)module_number;
    if (strcmp(sapi_module.name, "cli") || !trace_join())
        return SUCCESS;
    hooks_index();
    probe_start();
    zend_observer_fcall_register(hooks_for);
    return SUCCESS;
}

PHP_MSHUTDOWN_FUNCTION(dawdle)
{
    (void)type;
    (void)module_number;
    probe_stop();
    return SUCCESS;
}

PHP_RSHUTDOWN_FUNCTION(dawdle)
{
    (void)type;
    (void)module_number;
    probe_finish();
    trace_close();
    return SUCCESS;
}

PHP_MINFO_FUNCTION(dawdle)
{
    (void)zend_module;
    php_info_print_table_start();
    php_info_print_table_row(2, "Dawdle version", PHP_DAWDLE_VERSION);
    php_info_print_table_row(2, "Profiler", trace_off() ? "inactive (use the Dawdle CLI)" : "active");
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

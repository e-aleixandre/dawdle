#ifndef PHP_DAWDLE_H
#define PHP_DAWDLE_H

#include "php.h"

#define PHP_DAWDLE_VERSION "0.10.0"
extern zend_module_entry dawdle_module_entry;
#define phpext_dawdle_ptr &dawdle_module_entry

#if PHP_VERSION_ID < 80200 || PHP_VERSION_ID >= 80700 || (defined(ZTS) && PHP_VERSION_ID < 80600) || SIZEOF_ZEND_LONG != 8
#error Dawdle requires a 64-bit PHP 8.2-8.6 CLI build (ZTS only on PHP 8.6)
#endif

#endif

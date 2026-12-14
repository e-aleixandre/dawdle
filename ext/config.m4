PHP_ARG_ENABLE([dawdle], [whether to enable Dawdle],
  [AS_HELP_STRING([--enable-dawdle], [Build the Dawdle test profiler])], [no])

if test "$PHP_DAWDLE" != "no"; then
  AC_CHECK_FUNCS([clock_gettime], [], [AC_MSG_ERROR([Dawdle needs clock_gettime])])
  dnl Let PHP/libtool choose the native module format (Mach-O bundle on Darwin).
  PHP_NEW_EXTENSION([dawdle], [dawdle.c evidence.c hooks.c probe.c records.c trace.c], [$ext_shared])
fi

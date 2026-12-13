PHP_ARG_ENABLE([dawdle], [whether to enable Dawdle],
  [AS_HELP_STRING([--enable-dawdle], [Build the Dawdle test profiler])], [no])

if test "$PHP_DAWDLE" != "no"; then
  PHP_NEW_EXTENSION([dawdle], [dawdle.c], [$ext_shared])
fi

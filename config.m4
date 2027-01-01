PHP_ARG_ENABLE([xid], [whether to enable XID support],
  [AS_HELP_STRING([--enable-xid], [Enable XID support])], [yes])

if test "$PHP_XID" != "no"; then
  AC_CHECK_HEADERS([stdatomic.h unistd.h], [], [AC_MSG_ERROR([xid requires C11 atomics and POSIX])])
  case $host_os in
    darwin*)
      XID_SHARED_LIBADD="-framework IOKit -framework CoreFoundation"
      PHP_SUBST([XID_SHARED_LIBADD])
      ;;
  esac
  PHP_NEW_EXTENSION([xid], [xid.c], [$ext_shared])
fi

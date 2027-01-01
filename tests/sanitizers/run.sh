#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "$0")/../.."
# Use the matching PHP source bundled with the image. Keep all generated
# files inside the disposable container, including run-tests.php artifacts.
docker run --rm -i --network none -v "$PWD:/src:ro" php:8.4-cli bash -eu -o pipefail <<'SH'
export LC_ALL=C
docker-php-source extract
cd /usr/src/php

# PHP's function sanitizer probe can select a Clang-only flag with GCC.
# Disable PIE so that the address sanitizer has a stable shadow mapping.
export CC=gcc CFLAGS="-O0 -g1 -fno-omit-frame-pointer -fno-pie" LDFLAGS=-no-pie
php_cv_ubsan_no_function=no ./configure --disable-all --disable-cgi --disable-phpdbg \
    --without-pcre-jit --enable-debug --enable-address-sanitizer --enable-undefined-sanitizer \
    > /tmp/configure.log 2>&1 || { tail -n 40 /tmp/configure.log; exit 1; }
make -j4 EXTRA_LDFLAGS_PROGRAM=-no-pie sapi/cli/php > /tmp/build.log 2>&1 || {
    tail -n 40 /tmp/build.log
    exit 1
}
gcc -O1 -g -fno-omit-frame-pointer -fPIC -shared -fsanitize=address,undefined \
    -fno-sanitize-recover=all -DCOMPILE_DL_XID -DZEND_TRACK_ARENA_ALLOC \
    -I. -Imain -IZend -ITSRM -Iext -Iext/date/lib /src/xid.c -o /tmp/xid.so

export ASAN_OPTIONS=detect_leaks=1:halt_on_error=1 UBSAN_OPTIONS=halt_on_error=1:print_stacktrace=1
export USE_ZEND_ALLOC=0 TEST_PHP_EXECUTABLE="$PWD/sapi/cli/php" REPORT_EXIT_STATUS=1
"$TEST_PHP_EXECUTABLE" -n -v
"$TEST_PHP_EXECUTABLE" -n -d extension=/tmp/xid.so /src/tests/sanitizers/lifetime.php

# The minimal CLI has no SQLite development dependency. The full PHP matrix
# runs the PDO round trip separately.
cp -r /src/tests/cli /tmp/tests
rm /tmp/tests/005-pdo.phpt
tests=(/tmp/tests/*.phpt)
php -n run-tests.php --asan -n -q --offline --no-color --show-diff -d extension=/tmp/xid.so \
    "${tests[@]}" </dev/null | tee /tmp/phpt.log
grep -Eq "^Tests passed +: +${#tests[@]} " /tmp/phpt.log
SH

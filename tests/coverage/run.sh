#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "$0")/../.."
mkdir -p "$1"
report=$(realpath "$1")
docker run --rm --network none -v "$PWD:/src:ro" -v "$report:/report" -w /tmp/xid \
    php:8.4-cli sh -ec '
    export LC_ALL=C
    cp /src/xid.c /src/php_xid.h /src/xid_core.h /src/xid_machine.h .
    cp -r /src/tests/cli tests
    cc -O0 -g --coverage -fPIC -DCOMPILE_DL_XID -c $(php-config --includes) xid.c
    cc --coverage -shared xid.o -o xid.so
    php -n -d extension="$PWD/xid.so" --ri xid
    REPORT_EXIT_STATUS=1 php -n /usr/local/lib/php/build/run-tests.php -n -q -d extension="$PWD/xid.so" --show-diff tests
    docker-php-ext-install -j2 pcntl > pcntl.log 2>&1 || { cat pcntl.log; exit 1; }
    php -d extension="$PWD/xid.so" tests/fork.php

    cc -shared --coverage -fPIC $(php-config --includes) xid.o /src/tests/coverage/fixtures.c \
        -Wl,--wrap=fopen,--wrap=getpid,--wrap=gethostname,--wrap=php_random_bytes \
        -Wl,--wrap=mmap,--wrap=madvise -o fixture.so
    for source in machine uuid hostname random empty-host error long contender \
        container-machine container-uuid container-host; do
        php -n -d extension="$PWD/fixture.so" /src/tests/coverage/fixtures.php "$source"
    done
    FIXTURE_FAIL_MMAP=1 php -n -d extension="$PWD/fixture.so" /src/tests/coverage/fixtures.php mmap
    FIXTURE_FAIL_MADVISE=1 php -n -d extension="$PWD/fixture.so" /src/tests/coverage/fixtures.php madvise
    gcov -b xid.gcno > summary
    grep -A 5 "^File .xid[.]c.$" summary
    cp xid.c.gcov xid_machine.h.gcov /report
    gcov -b -j xid.gcno >/dev/null
    cp xid.gcov.json.gz /report
'
python3 tests/coverage/coverage.py "$report"
python3 tests/coverage/coverage.py "$report" xid_machine.h

#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "$0")/../.."
version=${1:?Usage: tests/cli/run.sh PHP_VERSION}
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
CGO_ENABLED=0 GOOS=linux GOWORK=off go -C tests/reference build -mod=readonly -o "$work/oracle" .

docker run --rm --network none -e XID_PHP_STRESS_IDS="${XID_PHP_STRESS_IDS:-10000}" -v "$PWD:/src:ro" -v "$work:/tools:ro" \
    -w /tmp/xid "php:$version-cli" sh -ec '
        cat /etc/os-release
        . /etc/os-release
        test "$ID" = debian
        cp /src/config.m4 /src/xid.c /src/php_xid.h /src/xid_core.h /src/xid_machine.h .
        cp -r /src/tests/cli tests
        (phpize && ./configure --enable-xid && make -j2) > build.log 2>&1 || {
            cat build.log
            exit 1
        }
        ext="$PWD/modules/xid.so"
        php -n -d extension="$ext" --ri xid
        NO_INTERACTION=1 REPORT_EXIT_STATUS=1 make test TESTS="-q --show-diff tests" > test.log 2>&1 || {
            cat test.log
            exit 1
        }
        cat test.log
        if grep -Eq "^(SKIP|WARN|BORK)|Tests (skipped|warned) +: +[1-9]" test.log; then exit 1; fi
        /tools/oracle > vectors
        /tools/oracle mutations > mutations
        php -n -d extension="$ext" tests/interop.php "$PWD" "$1" /tools/oracle
        /tools/oracle verify < php-ids

        php -n -d extension="$ext" -d memory_limit=32M tests/stress.php "$XID_PHP_STRESS_IDS"

        if [ "$1" = 8.4 ]; then
            # Exercise the optimized codec once per Debian architecture,
            # including NEON on the real ARM64 runner.
            cc -std=c11 -O2 -I/src /src/tests/native/fuzz.c -o fuzz
            ./fuzz 1000000
            docker-php-ext-install -j2 pcntl > pcntl.log 2>&1 || { cat pcntl.log; exit 1; }
            php -d extension="$ext" tests/fork.php
        fi
        php -n -d extension="$ext" /src/bench/cli.php
    ' sh "$version"

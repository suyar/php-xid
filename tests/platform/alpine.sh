#!/usr/bin/env bash
# One Alpine/musl image provides both PHP CLI and FPM for a matrix entry.
set -euo pipefail
cd "$(dirname "$0")/../.."
version=${1:?Usage: tests/platform/alpine.sh PHP_VERSION}
[[ $version =~ ^8\.[2-6]$ ]] || exit 2
mounts=()
if [[ -n ${XID_BASELINE_DIR:-} ]]; then
    mounts+=(-v "$(cd "$XID_BASELINE_DIR" && pwd):/baseline:ro")
fi
if [[ -n ${XID_REFERENCE_DIR:-} ]]; then
    mounts+=(-v "$(cd "$XID_REFERENCE_DIR" && pwd):/reference:ro")
fi
report=${XID_REPORT_DIR:-reports}
mkdir -p "$report"
report=$(cd "$report" && pwd)
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT

# Static Go binaries run unchanged inside the musl container.
export CGO_ENABLED=0 GOOS=linux GOWORK=off
go -C tests/reference build -mod=readonly -o "$work/oracle" .
go -C tests/reference build -mod=readonly -o "$work/go-xid" ../../bench/compare/main.go

# Use Docker affinity instead of relying on the BusyBox version of taskset.
allowed=$(awk '/^Cpus_allowed_list:/ {print $2}' /proc/self/status)
cpu=${allowed%%[-,]*}
docker run --rm --cpuset-cpus "$cpu" -e XID_PHP_STRESS_IDS="${XID_PHP_STRESS_IDS:-10000}" \
    -v "$PWD:/src:ro" "${mounts[@]}" -v "$work:/tools:ro" -v "$report:/reports" \
    -w /tmp/xid "php:$version-fpm-alpine" sh -ec '
        cat /etc/os-release | tee /reports/os-release
        . /etc/os-release
        test "$ID" = alpine
        test "$(awk "/^Cpus_allowed_list:/ {print \$2}" /proc/self/status)" = "$2"
        # All build dependencies are in main. Avoid fetching unrelated indexes.
        grep -E "/main/?$" /etc/apk/repositories > /tmp/xid-repositories
        apk --repositories-file /tmp/xid-repositories add --no-cache $PHPIZE_DEPS linux-headers
        apk info -v musl
        php -v
        php-fpm -v

        build_extension() (
            mkdir "$2"
            cd "$2"
            cp "$1/config.m4" "$1/xid.c" "$1/php_xid.h" "$1/xid_core.h" .
            if [ -f "$1/xid_machine.h" ]; then cp "$1/xid_machine.h" .; fi
            (phpize && ./configure --enable-xid && make -j2) > build.log 2>&1 || {
                cat build.log >&2
                exit 1
            }
        )
        build_extension /src current
        if [ -d /baseline ]; then
            build_extension /baseline previous
            previous="$PWD/previous/modules/xid.so"
        fi
        if [ -d /reference ]; then
            build_extension /reference reference
            reference="$PWD/reference/modules/xid.so"
        fi
        ext="$PWD/current/modules/xid.so"
        php -n -d extension="$ext" --ri xid
        (
            cd current
            cp -r /src/tests/cli tests
            NO_INTERACTION=1 REPORT_EXIT_STATUS=1 make test TESTS="-q --show-diff tests" > /reports/phpt.log 2>&1 || {
                cat /reports/phpt.log
                exit 1
            }
            cat /reports/phpt.log
            expected=$(find tests -name "*.phpt" | wc -l | tr -d " ")
            grep -Eq "^Tests passed +: +$expected " /reports/phpt.log
        )

        /tools/oracle > vectors
        /tools/oracle mutations > mutations
        php -n -d extension="$ext" /src/tests/cli/interop.php "$PWD" "$1" /tools/oracle
        /tools/oracle verify < php-ids
        php -n -d extension="$ext" -d memory_limit=32M /src/tests/cli/stress.php "$XID_PHP_STRESS_IDS"

        # Verify PID resets across two forks whether musl exposes MADV_WIPEONFORK or not.
        if ! php -m | grep -ixq pcntl; then
            docker-php-ext-install -j2 pcntl > pcntl.log 2>&1 || { cat pcntl.log; exit 1; }
        fi
        php -d extension="$ext" /src/tests/cli/fork.php
        php -n -d extension="$ext" /src/bench/cli.php > /reports/cli.json
        cat /reports/cli.json
        php -n -d display_errors=stderr -d extension="$ext" /src/bench/compare/main.php \
            "$1" /tools/go-xid "$2" --full "$ext" "${previous:-}" "${reference:-}" > /reports/compare.json

        cp /src/tests/fpm/worker.php /src/tests/cli/identity.inc /tools/oracle /tmp/xid/
        cp /src/tests/bench.inc /tmp/bench.inc
        chmod 644 /tmp/xid/worker.php /tmp/xid/identity.inc /tmp/bench.inc
        chmod 755 /tmp/xid/oracle
        php-fpm -D -y /src/tests/fpm/fpm.conf -d extension="$ext" \
            -d opcache.enable=1 -d opcache.file_update_protection=0 -d opcache.jit=disable
        trap "kill -QUIT \$(cat /tmp/xid-fpm.pid)" EXIT
        php -n /src/tests/fpm/client.php "$1" > /reports/fpm.log || { cat /reports/fpm.log; exit 1; }
        cat /reports/fpm.log
        grep "^{" /reports/fpm.log > /reports/fpm.json
    ' sh "$version" "$cpu"

python3 bench/compare/summary.py "$report/compare.json"

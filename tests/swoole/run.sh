#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "$0")/../.."
php=${1:?Usage: tests/swoole/run.sh PHP_VERSION SWOOLE_VERSION [nts|zts] [--paired]}
swoole=${2:?Missing Swoole version}
mode=${3:-}
if [[ "$mode" == nts ]]; then mode=""; fi
if [[ ! "$php" =~ ^[0-9]+\.[0-9]+$ || ! "$swoole" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]]; then
    echo "Expected PHP major.minor and Swoole major.minor.patch" >&2
    exit 2
fi
if [[ -n "$mode" && "$mode" != zts ]]; then
    echo "Invalid thread mode: $mode" >&2
    exit 2
fi
if [[ $# -gt 4 || ($# -eq 4 && $4 != --paired) ]]; then
    echo "Expected optional --paired after thread mode" >&2
    exit 2
fi

mounts=()
if [[ "$mode" == zts ]]; then
    work=$(mktemp -d)
    trap 'rm -rf "$work"' EXIT
    GOWORK=off CGO_ENABLED=0 GOOS=linux go -C tests/reference build -mod=readonly \
        -o "$work/go-parallel" ../../bench/resources/parallel.go
    mounts=(-v "$work:/tools:ro")
fi

# The official Swoole image includes the matching PHP headers and phpize.
docker run --rm --network none --entrypoint sh -e XID_CONTAINER_MODE="${XID_CONTAINER_MODE:-0}" \
    -v "$PWD:/src:ro" "${mounts[@]}" -w /tmp/xid \
    "phpswoole/swoole:$swoole-php$php${mode:+-zts}" -ec '
    cp /src/config.m4 /src/xid.c /src/php_xid.h /src/xid_core.h /src/xid_machine.h .
    (phpize && ./configure --enable-xid && make -j2) > build.log 2>&1 || {
        cat build.log >&2
        exit 1
    }

    printf "extension=%s/modules/xid.so\nopcache.enable_cli=1\nopcache.jit=disable\n" "$PWD" > /tmp/xid.ini
    export PHP_INI_SCAN_DIR=:/tmp
    tests=/src/tests/swoole
    if [ "$4" = --paired ]; then export XID_CONTAINER_MODE=0; fi
    if [ "$3" = zts ]; then
        exec timeout 120 php "$tests/threads.php" "$1" "$2" /tools/go-parallel "$4"
    fi
    php "$tests/server.php" 9501 > server.log 2>&1 &
    master=$!
    second=
    if [ "$4" = --paired ]; then
        XID_CONTAINER_MODE=1 php "$tests/server.php" 9502 > server-container.log 2>&1 &
        second=$!
    fi
    trap "kill -TERM $master $second 2>/dev/null || true" EXIT
    timeout 60 php "$tests/client.php" "$1" "$2" "$master" "$second" || {
        cat server*.log >&2
        exit 1
    }
' sh "$php" "$swoole" "$mode" "${4:-}"

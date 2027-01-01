#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "$0")/../.."
php=${1:?Usage: tests/swoole/run.sh PHP_VERSION SWOOLE_VERSION [nts|zts]}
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

# The official Swoole image includes the matching PHP headers and phpize.
docker run --rm --network none --entrypoint sh -v "$PWD:/src:ro" -w /tmp/xid \
    "phpswoole/swoole:$swoole-php$php${mode:+-zts}" -ec '
    cp /src/config.m4 /src/xid.c /src/php_xid.h /src/xid_core.h .
    (phpize && ./configure --enable-xid && make -j2) > build.log 2>&1 || {
        cat build.log >&2
        exit 1
    }

    printf "extension=%s/modules/xid.so\nopcache.enable_cli=1\nopcache.jit=disable\n" "$PWD" > /tmp/xid.ini
    export PHP_INI_SCAN_DIR=:/tmp
    tests=/src/tests/swoole
    if [ "$3" = zts ]; then
        exec timeout 30 php "$tests/threads.php" "$1" "$2"
    fi
    php "$tests/server.php" > server.log 2>&1 &
    master=$!
    trap "kill -TERM $master 2>/dev/null || true" EXIT
    timeout 45 php "$tests/client.php" "$1" "$2" "$master" || {
        cat server.log >&2
        exit 1
    }
' sh "$php" "$swoole" "$mode"

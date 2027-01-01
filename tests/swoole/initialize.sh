#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "$0")/../.."
php=${1:?Usage: tests/swoole/initialize.sh PHP_VERSION SWOOLE_VERSION}
swoole=${2:?Missing Swoole version}
[[ $# == 2 && $php =~ ^[0-9]+\.[0-9]+$ && $swoole =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || exit 2

# Only this module intercepts host discovery. Keep it out of the benchmarks.
docker run --rm --network none --entrypoint sh -e XID_CONTAINER_MODE=1 -v "$PWD:/src:ro" \
    -w /src "phpswoole/swoole:$swoole-php$php-zts" -ec '
    cc -O2 -fPIC -shared -DCOMPILE_DL_XID $(php-config --includes) xid.c \
        tests/swoole/hostname.c -Wl,--wrap=gethostname -o /tmp/xid.so
    echo "extension=/tmp/xid.so" > /tmp/xid.ini
    export PHP_INI_SCAN_DIR=:/tmp
    for failures in 0 1; do
        export FIXTURE_FAIL_HOST_ONCE=$failures
        expected=$((1 + failures))
        for round in 1 2 3 4 5; do
            if ! timeout -k 2 10 php tests/swoole/initialize.php "$1" "$2" 2>/tmp/probe.log ||
                    [ "$(grep -cx xid_gethostname /tmp/probe.log)" != "$expected" ] ||
                    grep -qvx xid_gethostname /tmp/probe.log; then
                echo "Round $round failed (expected hostname calls=$expected)" >&2
                cat /tmp/probe.log >&2
                exit 1
            fi
        done
        echo "PASS 5 ZTS starts with 4 threads each (injected failures=$failures, hostname calls=$expected)"
    done
' sh "$php" "$swoole"

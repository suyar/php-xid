#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "$0")/../.."
if [[ ! ${1:-} =~ ^8\.[2-6]$ || $# -gt 2 || ( $# = 2 && $2 != --smoke ) ]]; then
    echo "Usage: bench/compare/run.sh PHP_VERSION [--smoke]" >&2
    exit 2
fi

work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
# Use the same pinned module and checksums as the interoperability tests.
GOWORK=off CGO_ENABLED=0 GOOS=linux go -C tests/reference build -mod=readonly \
    -o "$work/go-xid" ../../bench/compare/main.go

docker run --rm --network none -v "$PWD:/src:ro" -v "$work:/compare:ro" \
    -w /tmp/xid "php:$1-cli" sh -ec '
        cp /src/config.m4 /src/xid.c /src/php_xid.h /src/xid_core.h .
        (phpize && ./configure --enable-xid && make -j2) > build.log 2>&1 || {
            cat build.log >&2
            exit 1
        }
        # The Go child inherits the same one-CPU affinity as PHP.
        allowed=$(awk "/^Cpus_allowed_list:/ {print \$2}" /proc/self/status)
        cpu=${allowed%%[-,]*}
        exec taskset -c "$cpu" php -n -d display_errors=stderr -d extension="$PWD/modules/xid.so" \
            /src/bench/compare/main.php "$1" /compare/go-xid "$cpu" "$2"
    ' sh "$1" "${2:-}" > "$work/compare.json"

python3 bench/compare/summary.py "$work/compare.json" >&2
cat "$work/compare.json"

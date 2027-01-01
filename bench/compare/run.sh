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

mounts=()
if [[ -n ${XID_BASELINE_DIR:-} ]]; then
    mounts+=(-v "$(cd "$XID_BASELINE_DIR" && pwd):/baseline:ro")
fi
if [[ -n ${XID_REFERENCE_DIR:-} ]]; then
    mounts+=(-v "$(cd "$XID_REFERENCE_DIR" && pwd):/reference:ro")
fi
docker run --rm --network none -v "$PWD:/src:ro" -v "$work:/compare:ro" "${mounts[@]}" \
    -w /tmp/xid "php:$1-cli" sh -ec '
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
        # All children inherit the same one-CPU affinity as PHP.
        allowed=$(awk "/^Cpus_allowed_list:/ {print \$2}" /proc/self/status)
        cpu=${allowed%%[-,]*}
        exec taskset -c "$cpu" php -n -d display_errors=stderr -d extension="$PWD/current/modules/xid.so" \
            /src/bench/compare/main.php "$1" /compare/go-xid "$cpu" "$2" "$PWD/current/modules/xid.so" "${previous:-}" "${reference:-}"
    ' sh "$1" "${2:---full}" > "$work/compare.json"

python3 bench/compare/summary.py "$work/compare.json" >&2
cat "$work/compare.json"

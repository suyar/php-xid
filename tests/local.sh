#!/usr/bin/env bash
# Build the current tree and compare it with the same Git revisions as CI.
set -euo pipefail
cd "$(dirname "$0")/.."
platform=${1:-debian}
case "$platform" in
    native|debian|alpine) ;;
    *) echo "Usage: tests/local.sh [native|debian|alpine] [8.2 ... 8.6]" >&2; exit 2 ;;
esac
if (( $# )); then shift; fi
if (( ! $# )); then set -- 8.4; fi
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
# A source archive can still run against Go without a Git history.
checkout_source() {
    local dest=$1 rev=$2
    if git cat-file -e "$rev^{commit}" 2>/dev/null; then
        mkdir "$dest"
        git archive "$rev" config.m4 xid.c xid_core.h php_xid.h | tar -x -C "$dest"
        echo "$dest"
    else
        echo "Skipping comparison with missing Git revision $rev" >&2
    fi
}
if [[ -z ${XID_BASELINE_DIR+x} ]]; then
    XID_BASELINE_DIR=$(checkout_source "$work/baseline" c0adead09de61f0f8db9ebbab769f726b850db86)
fi
if [[ -z ${XID_REFERENCE_DIR+x} ]]; then
    XID_REFERENCE_DIR=$(checkout_source "$work/reference" 44194154ca542f76f3d168a8fbe5c92c752b5fc5)
fi
export XID_BASELINE_DIR XID_REFERENCE_DIR
base=${XID_REPORT_DIR:-reports/local}
for version in "$@"; do
    [[ $version =~ ^8\.[2-6]$ ]] || { echo "Unsupported PHP $version" >&2; exit 2; }
    export XID_REPORT_DIR="$base/$platform-$version"
    mkdir -p "$XID_REPORT_DIR"
    echo "Testing PHP $version on $platform in $XID_REPORT_DIR"
    case "$platform" in
        native) tests/platform/run.sh "$version" ;;
        alpine) tests/platform/alpine.sh "$version" ;;
        debian)
            tests/cli/run.sh "$version" 2>&1 | tee "$XID_REPORT_DIR/cli.log"
            grep '^{' "$XID_REPORT_DIR/cli.log" > "$XID_REPORT_DIR/cli.json"
            tests/fpm/run.sh "$version" 2>&1 | tee "$XID_REPORT_DIR/fpm.log"
            grep '^{' "$XID_REPORT_DIR/fpm.log" > "$XID_REPORT_DIR/fpm.json"
            bench/compare/run.sh "$version" > "$XID_REPORT_DIR/compare.json"
            ;;
    esac
done

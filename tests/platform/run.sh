#!/usr/bin/env bash
# Test an installed PHP toolchain directly on macOS and Ubuntu runners.
set -euo pipefail
cd "$(dirname "$0")/../.."
version=${1:?Expected PHP version}
root=$PWD
mkdir -p reports
if [[ $(uname) == Linux ]]; then
    cat /etc/os-release | tee reports/os-release
    . /etc/os-release
    test "$ID" = ubuntu
fi
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
go -C tests/reference build -mod=readonly -o "$work/oracle" .
"$work/oracle" > "$work/vectors"
"$work/oracle" mutations > "$work/mutations"
build_extension() (
    src=$1
    mkdir "$2"
    cd "$2"
    cp "$src"/{config.m4,xid.c,php_xid.h,xid_core.h} .
    phpize
    ./configure --enable-xid --with-php-config="$(command -v php-config)"
    make -j2
)
build_extension "$root" "$work/current"
cp -r tests/cli "$work/current/tests"
(
    cd "$work/current"
    # make test redirects extension_dir to modules/. Ubuntu ships PDO and
    # pdo_sqlite as shared modules in PHP's own extension directory.
    export TEST_PHP_EXECUTABLE="$(command -v php)" REPORT_EXIT_STATUS=1
    php -n run-tests.php -n -q --offline --show-diff -d extension="$PWD/modules/xid.so" tests |
        tee "$root/reports/phpt.log"
    expected=$(find tests -name '*.phpt' | wc -l | tr -d ' ')
    grep -Eq "^Tests passed +: +$expected " "$root/reports/phpt.log"
)
ext="$work/current/modules/xid.so"
php -d extension="$ext" --ri xid
php -d extension="$ext" tests/cli/interop.php "$work" "$version"
"$work/oracle" verify < "$work/php-ids"
php -n -d extension="$ext" bench/cli.php | tee reports/cli.json
if [[ $(uname) == Linux && -n ${RUNNER_TEMP:-} ]]; then
    cp "$ext" "$RUNNER_TEMP/xid.so"
fi
set -- "$version" --extension "$ext"
if [[ -n ${XID_BASELINE_DIR:-} ]]; then
    build_extension "$(cd "$XID_BASELINE_DIR" && pwd)" "$work/previous"
    set -- "$@" --baseline "$work/previous/modules/xid.so"
fi
python3 bench/compare/run.py "$@" > reports/compare.json

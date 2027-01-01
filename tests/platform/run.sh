#!/usr/bin/env bash
# Use the PHP toolchain on PATH, e.g. PATH=/usr/local/php84/bin:$PATH tests/platform/run.sh 8.4
set -euo pipefail
cd "$(dirname "$0")/../.."
version=${1:?Expected PHP version}
root=$PWD
for tool in php php-config phpize autoconf make go python3; do
    command -v "$tool" >/dev/null || { echo "Missing dependency on PATH: $tool" >&2; exit 1; }
done
if [[ $(php -n -r 'echo PHP_VERSION;') != "$version".* || $(php-config --version) != "$version".* ]]; then
    echo "Expected PHP $version. Put its php, php-config and phpize first on PATH." >&2
    exit 1
fi
report=${XID_REPORT_DIR:-reports}
mkdir -p "$report"
report=$(cd "$report" && pwd)
if [[ $(uname) == Linux ]]; then
    tee "$report/os-release" < /etc/os-release
    . /etc/os-release
    if [[ ${GITHUB_ACTIONS:-} == true ]]; then
        test "$ID" = ubuntu
    fi
fi
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
go -C tests/reference build -mod=readonly -o "$work/oracle" .
"$work/oracle" > "$work/vectors"
"$work/oracle" mutations > "$work/mutations"
build_extension() (
    src=$(cd "$1" && pwd)
    mkdir "$2"
    cd "$2"
    cp "$src"/{config.m4,xid.c,php_xid.h,xid_core.h} .
    if [[ -f "$src/xid_machine.h" ]]; then cp "$src/xid_machine.h" .; fi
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
        tee "$report/phpt.log"
    expected=$(find tests -name '*.phpt' | wc -l | tr -d ' ')
    grep -Eq "^Tests passed +: +$expected " "$report/phpt.log"
)
ext="$work/current/modules/xid.so"
php -n -d extension="$ext" --ri xid
php -n -d extension="$ext" tests/cli/interop.php "$work" "$version" "$work/oracle"
"$work/oracle" verify < "$work/php-ids"
php -n -d extension="$ext" bench/cli.php | tee "$report/cli.json"
if [[ $(uname) == Linux && -n ${RUNNER_TEMP:-} ]]; then
    cp "$ext" "$RUNNER_TEMP/xid.so"
fi
set -- "$version" --extension "$ext"
if [[ -n ${XID_BASELINE_DIR:-} ]]; then
    build_extension "$XID_BASELINE_DIR" "$work/previous"
    set -- "$@" --baseline "$work/previous/modules/xid.so"
fi
if [[ -n ${XID_REFERENCE_DIR:-} ]]; then
    build_extension "$XID_REFERENCE_DIR" "$work/reference"
    set -- "$@" --reference "$work/reference/modules/xid.so"
fi
python3 bench/compare/run.py "$@" > "$report/compare.json"

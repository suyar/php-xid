#!/usr/bin/env bash
# Test an installed PHP toolchain directly, without Docker (macOS runners).
set -euo pipefail
cd "$(dirname "$0")/../.."
version=${1:?Expected PHP version}
root=$PWD
mkdir -p reports
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
go -C tests/reference build -mod=readonly -o "$work/oracle" .
"$work/oracle" > "$work/vectors"
"$work/oracle" mutations > "$work/mutations"
cp config.m4 xid.c php_xid.h xid_core.h "$work/"
cp -r tests/cli "$work/tests"
(
    cd "$work"
    phpize
    ./configure --enable-xid --with-php-config="$(command -v php-config)"
    make -j2
    NO_INTERACTION=1 REPORT_EXIT_STATUS=1 make test TESTS="-q --show-diff tests" | tee "$root/reports/phpt.log"
    expected=$(find tests -name '*.phpt' | wc -l | tr -d ' ')
    grep -Eq "^Tests passed +: +$expected " "$root/reports/phpt.log"
)
ext="$work/modules/xid.so"
php -d extension="$ext" --ri xid
php -d extension="$ext" tests/cli/interop.php "$work" "$version"
"$work/oracle" verify < "$work/php-ids"
php -n -d extension="$ext" bench/cli.php | tee reports/cli.json
python3 bench/compare/run.py "$version" --extension "$ext" > reports/compare.json

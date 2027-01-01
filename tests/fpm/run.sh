#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "$0")/../.."
version=${1:?Usage: tests/fpm/run.sh PHP_VERSION}
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
CGO_ENABLED=0 GOOS=linux GOWORK=off go -C tests/reference build -mod=readonly -o "$work/oracle" .
docker run --rm --network none -v "$PWD:/src:ro" -v "$work:/tools:ro" -w /tmp/xid "php:$version-fpm" sh -ec '
    cat /etc/os-release
    . /etc/os-release
    test "$ID" = debian
    cp /src/config.m4 /src/xid.c /src/php_xid.h /src/xid_core.h /src/xid_machine.h .
    (phpize && ./configure --enable-xid && make -j2) > build.log 2>&1 || {
        cat build.log
        exit 1
    }

    # Only the isolated FPM process loads xid. Its clients run ordinary PHP CLI.
    cp /src/tests/fpm/worker.php /src/tests/cli/identity.inc /tools/oracle /tmp/xid/
    cp /src/tests/bench.inc /tmp/bench.inc
    chmod 644 /tmp/xid/worker.php /tmp/xid/identity.inc /tmp/bench.inc
    chmod 755 /tmp/xid/oracle
    php-fpm -D -y /src/tests/fpm/fpm.conf -d extension="$PWD/modules/xid.so" \
        -d opcache.enable=1 -d opcache.file_update_protection=0 -d opcache.jit=disable
    trap "kill -QUIT \$(cat /tmp/xid-fpm.pid)" EXIT
    php -n /src/tests/fpm/client.php "$1"
' sh "$version"

#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "$0")/../.."
version=${1:?Usage: tests/pie/run.sh PHP_VERSION}
phar=$(mktemp)
trap 'rm -f "$phar"' EXIT
curl -fsSL --retry 3 -o "$phar" https://github.com/php/pie/releases/download/1.6.4/pie.phar
echo "16e87b4e3870dc3045690afaf0b6833dab4af23b418cebd121aedb96ffe1946d  $phar" | sha256sum -c -

# Build in clean containers so the named install cannot reuse the local install.
for mode in local named; do
    docker run --rm --network none -e COMPOSER_ROOT_VERSION=dev-main \
        -v "$PWD:/src:ro" -v "$phar:/tmp/pie.phar:ro" -w /tmp/xid "php:$version-cli" sh -ec '
            cp /src/composer.json /src/config.m4 /src/xid.c /src/php_xid.h /src/xid_core.h /src/xid_machine.h .
            if [ "$2" = local ]; then
                php /tmp/pie.phar install --no-interaction -j2
            else
                cd /tmp
                php /tmp/pie.phar repository:add path /tmp/xid
                php /tmp/pie.phar install --no-interaction -j2 "suyar/php-xid:*@dev"
            fi
            php --ri xid
            php /src/tests/pie/check.php "$1"
        ' sh "$version" "$mode"
done

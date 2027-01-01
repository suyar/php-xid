#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "$0")/../.."
phpstan=/src/vendor/bin/phpstan
mount=()
if [[ $# -gt 0 ]]; then
    phpstan=/tmp/phpstan.phar
    mount=(-v "$(realpath "$1"):$phpstan:ro")
elif [[ ! -f vendor/bin/phpstan ]]; then
    echo 'Run composer install first or pass a standalone PHPStan PHAR as the first argument.' >&2
    exit 1
fi

docker run --rm --network none -v "$PWD:/src:ro" "${mount[@]}" -w /src php:8.4-cli sh -ec '
    cc -O2 -shared -fPIC -DCOMPILE_DL_XID $(php-config --includes) xid.c -o /tmp/xid.so
    php -n tests/static/signatures.php stub > /tmp/stub.json
    php -n -d extension=/tmp/xid.so tests/static/signatures.php native > /tmp/native.json
    diff -u /tmp/stub.json /tmp/native.json
    echo "Xid stub matches the native extension"
    php "$1" analyse -c phpstan.neon.dist --memory-limit=512M --no-progress
' sh "$phpstan"

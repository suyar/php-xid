#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "$0")"
version=${1:?Usage: tests/probe/run-apcu.sh PHP_VERSION [--bench]}
shift

curl -fsSL --retry 2 https://pecl.php.net/get/apcu-5.2.0.tgz |
    docker run --rm -i --network none -v "$PWD:/probe:ro" -w /tmp "php:$version-cli" \
        sh -ec '
            cat > apcu.tgz
            echo "3ee4330c8405c30f2befa8af0824d634cd8a08abf0393f999a56d2e44069281b  apcu.tgz" | sha256sum -c -
            tar xzf apcu.tgz
            cd apcu-5.2.0
            phpize
            ./configure --enable-apcu --quiet
            make -s -j2
            exec php -n -d extension="$PWD/modules/apcu.so" -d apc.enable_cli=1 /probe/apcu.php "$@"
        ' sh "$@"

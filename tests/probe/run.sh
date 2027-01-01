#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "$0")"
version=${1:?Usage: tests/probe/run.sh PHP_VERSION [--bench]}

go -C ../reference run -mod=readonly . |
    docker run --rm -i --network none -v "$PWD:/probe:ro" -w /probe "php:$version-cli" \
        sh -ec '
            cc -O2 -fPIC -shared $(php-config --includes) encode.c -o /tmp/xid_probe.so
            exec php -n -d extension=/tmp/xid_probe.so check.php "$@"
        ' sh "$@"

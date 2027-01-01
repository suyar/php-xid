#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "$0")/../.."
version=${1:?Usage: tests/pie/run.sh PHP_VERSION}
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
phar="$work/pie.phar"
curl -fsSL --retry 3 -o "$phar" https://github.com/php/pie/releases/download/1.6.4/pie.phar
echo "16e87b4e3870dc3045690afaf0b6833dab4af23b418cebd121aedb96ffe1946d  $phar" | sha256sum -c -

# Use the full source archive, including any new headers or build files. In
# local development, include tracked changes that have yet to be committed.
expected=$(awk -F'"' '/^#define PHP_XID_VERSION / {print $2}' php_xid.h)
test -n "$expected"
if git diff --quiet HEAD --; then
    git archive --format=tar.gz HEAD > "$work/source.tar.gz"
else
    git ls-files -z | tar -czf "$work/source.tar.gz" --null -T -
fi

# Each installation has a separate PHP configuration and no network.
for mode in local named; do
    docker run --rm --network none -e COMPOSER_ROOT_VERSION=dev-main \
        -v "$work:/tools:ro" -w /tmp/xid "php:$version-cli" sh -ec '
            tar -xzf /tools/source.tar.gz
            if [ "$2" = local ]; then
                php /tools/pie.phar install --no-interaction -j2
            else
                cd /tmp
                php /tools/pie.phar repository:add path /tmp/xid
                php /tools/pie.phar install --no-interaction -j2 "suyar/php-xid:*@dev"
            fi
            php --ri xid
            php /tmp/xid/tests/pie/check.php "$1" "$3"
        ' sh "$version" "$mode" "$expected"
done

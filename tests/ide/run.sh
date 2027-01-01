#!/usr/bin/env bash
# Use a separate application to exercise the actual Composer package layout.
set -euo pipefail
cd "$(dirname "$0")/../.."
root=$PWD
version=$(awk -F'"' '/^#define PHP_XID_VERSION / {print $2}' php_xid.h)
mode=${1:-local}
stan=$(realpath "${2:-vendor/bin/phpstan}")
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
composer validate --strict stubs/composer.json
mkdir -p "$work/app/src"
cd "$work/app"
cat >composer.json <<JSON
{
  "name": "example/xid-ide",
  "type": "project",
  "require-dev": {"suyar/php-xid-stubs": "$version"}
}
JSON
if [[ "$mode" == local ]]; then
    cp -R "$root/stubs" "$work/stubs"
    composer config repositories.xid '{"type":"path","url":"../stubs","options":{"symlink":false,"versions":{"suyar/php-xid-stubs":"'"$version"'"}}}'
    composer config repositories.packagist.org false
elif [[ "$mode" != public ]]; then
    echo 'Usage: tests/ide/run.sh [local|public] [PHPSTAN_PATH]' >&2
    exit 2
fi
composer install --no-plugins --no-scripts --no-progress --no-interaction --prefer-dist --classmap-authoritative
cmp "$root/stubs/xid.stub.php" vendor/suyar/php-xid-stubs/xid.stub.php
php -n -r '
    $loader = require "vendor/autoload.php";
    if ($loader->findFile("Xid\\Id") || class_exists("Xid\\Id")) {
        throw new LogicException("The IDE package must not supply a runtime class");
    }
'
cp "$root/tests/static/types.php" src/
cat >phpstan.neon <<'NEON'
includes:
    - vendor/suyar/php-xid-stubs/extension.neon
parameters:
    level: 9
    paths: [src]
NEON
php "$stan" analyse --no-progress --memory-limit=512M
npm install --ignore-scripts --no-save --no-package-lock --no-audit --no-fund --prefix "$work/tools" \
    intelephense@1.18.5 vscode-jsonrpc@8.2.0
NODE_PATH="$work/tools/node_modules" node "$root/tests/ide/intelephense.mjs" "$PWD"
composer install --no-dev --no-scripts --no-plugins --no-interaction --no-progress
test ! -e vendor/suyar/php-xid-stubs

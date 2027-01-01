#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "$0")/../.."
version=${1:?Usage: tests/containers/run.sh PHP_VERSION}
[[ $version =~ ^8\.[2-6]$ ]] || exit 2
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT

# All replicas see the same synthetic machine ID, including its trailing LF.
printf '0123456789abcdef0123456789abcdef\n' > "$work/machine-id"
docker run --rm --network none -v "$PWD:/src:ro" -v "$work:/work" -w /src "php:$version-cli" sh -ec '
    cc -O2 -fPIC -shared -DCOMPILE_DL_XID $(php-config --includes) xid.c -o /work/xid.so
' >&2
cp tests/containers/worker.php "$work/"
python3 tests/containers/verify.py "$version" "$work"

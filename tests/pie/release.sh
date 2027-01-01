#!/usr/bin/env bash
set -euo pipefail

if [[ $# != 3 || ! $1 =~ ^8\.[2-6]$ || ! $2 =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]]; then
    echo 'Usage: tests/pie/release.sh PHP_MINOR XID_VERSION SOURCE.tar.gz|public' >&2
    exit 2
fi
php=$1
version=$2
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
here=$(dirname "$0")
"$here/download.sh" "$work/pie.phar"
cp "$here/check.php" "$work/"

# Public containers receive only the installer and the smoke test. They have
# no checkout, Composer configuration, credentials or persistent vendor cache.
network=()
mode=public
if [[ $3 != public ]]; then
    mode=archive
    network=(--network none)
    cp -- "$3" "$work/source.tar.gz"
    # Expose the exact release archive as a stable Composer distribution.
    python3 - "$work" "$version" <<'PY'
import json
import sys
import tarfile
from pathlib import Path

root, tag = Path(sys.argv[1]), "v" + sys.argv[2]
with tarfile.open(root / "source.tar.gz") as archive:
    # Locate the extension manifest next to its header, ignoring the nested IDE package.
    [header] = [m for m in archive if m.isfile() and Path(m.name).name == "php_xid.h"]
    manifest = Path(header.name).with_name("composer.json")
    package = json.load(archive.extractfile(str(manifest)))
package["version"] = tag
package["dist"] = {"type": "tar", "url": "file:///tools/source.tar.gz"}
(root / "packages.json").write_text(json.dumps({"packages": {package["name"]: {tag: package}}}))
PY
fi

# Test an exact version and the usual unversioned install in separate new
# containers so a previously enabled extension cannot mask failure.
for package in "suyar/php-xid:$version" suyar/php-xid; do
    echo "PIE $mode install of $package on PHP $php"
    docker run --rm "${network[@]}" -v "$work:/tools:ro" -w /tmp "php:$php-cli" sh -euc '
        php -r "exit((int) extension_loaded(\"xid\"));"
        if [ "$1" = archive ]; then
            php /tools/pie.phar repository:add composer file:///tools
        else
            export DEBIAN_FRONTEND=noninteractive
            apt-get update -qq -o Acquire::Retries=3
            apt-get install -qqy --no-install-recommends -o Acquire::Retries=3 libtool unzip
            php /tools/pie.phar repository:list
        fi
        php /tools/pie.phar install --no-interaction --no-cache -j2 "$2"
        php --ri xid
        php /tools/check.php "$3" "$4"
    ' sh "$mode" "$package" "$php" "$version"
done

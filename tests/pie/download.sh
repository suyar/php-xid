#!/usr/bin/env bash
set -euo pipefail

phar=${1:?Usage: tests/pie/download.sh OUTPUT_PHAR}
curl -fsSL --retry 3 -o "$phar" https://github.com/php/pie/releases/download/1.6.4/pie.phar
echo "16e87b4e3870dc3045690afaf0b6833dab4af23b418cebd121aedb96ffe1946d  $phar" | sha256sum -c -

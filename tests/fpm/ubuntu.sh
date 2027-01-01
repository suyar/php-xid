#!/usr/bin/env bash
# Native Ubuntu runner. Use setup-php's FPM without starting a system service.
set -euo pipefail
version=${1:?Usage: tests/fpm/ubuntu.sh PHP_VERSION /path/to/xid.so}
ext=$(realpath -e "${2:?Missing compiled xid.so}")
cd "$(dirname "$0")"
work=$(mktemp -d /tmp/xid-fpm.XXXXXXXX)
master=
cleanup() {
    if [[ -n $master ]]; then
        kill -QUIT "$master" 2>/dev/null || true
        wait "$master" || true
    fi
    rm -rf -- "$work"
}
trap cleanup EXIT

fpm="/usr/sbin/php-fpm$version"
if [[ ! -x $fpm ]]; then
    # Some runner images have only the CLI and development packages cached.
    (
        cd "$work"
        apt-get -o Acquire::Retries=3 download "php$version-fpm" || {
            sudo apt-get -o Acquire::Retries=3 update
            apt-get -o Acquire::Retries=3 download "php$version-fpm"
        }
        dpkg-deb --extract php"$version"-fpm_*.deb package
    )
    fpm="$work/package$fpm"
fi

# Keep the same pool and FastCGI tests as Docker. Relocate sockets, pid and
# script paths together and run the workers as the unprivileged runner user.
mkdir "$work/xid"
go -C ../reference build -mod=readonly -o "$work/xid/oracle" .
cp worker.php ../cli/identity.inc "$work/xid/"
cp ../bench.inc "$work/"
sed "s|/tmp/|$work/|g" client.php > "$work/xid/client.php"
sed -e "s|/tmp/|$work/|g" -e '/^user = /d' -e '/^group = /d' fpm.conf > "$work/fpm.conf"

options=(-n -d "extension=$ext" -d opcache.enable=1 -d opcache.file_update_protection=0 -d opcache.jit=disable)
opcache="$(php-config --extension-dir)/opcache.so"
if [[ -f $opcache ]]; then
    options+=(-d "zend_extension=$opcache")
fi
"$fpm" -F -O -y "$work/fpm.conf" "${options[@]}" &
master=$!
for _ in {1..200}; do
    kill -0 "$master" 2>/dev/null || break
    if [[ -S $work/single.sock && -S $work/container.sock && -S $work/multi.sock && -S $work/recycle.sock ]]; then
        php -n "$work/xid/client.php" "$version"
        exit 0
    fi
    sleep 0.05
done
echo "PHP $version FPM failed to start" >&2
exit 1

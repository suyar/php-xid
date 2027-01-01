#!/usr/bin/env bash
# Exercise the real Git synchronization without touching GitHub or any existing tag.
set -euo pipefail
unset GITHUB_OUTPUT
sync=$(realpath "$(dirname "$0")/sync-stubs.sh")
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
export GIT_AUTHOR_NAME=CI GIT_AUTHOR_EMAIL=ci@example.invalid
export GIT_COMMITTER_NAME=$GIT_AUTHOR_NAME GIT_COMMITTER_EMAIL=$GIT_AUTHOR_EMAIL
remote="$work/remote.git"
git init -q --bare -b main "$remote"
git init -q -b main "$work/extension"
cd "$work/extension"
mkdir stubs
echo 'stub example' > stubs/xid.stub.php
echo 'extension only' > xid.c
release() {
    echo "#define PHP_XID_VERSION \"$1\"" > php_xid.h
    git add .
    git commit -qm "Release $1"
    git tag "v$1"
}
target() {
    git --git-dir="$remote" rev-parse "$1"
}
reject() {
    if "$sync" publish "$1" "$remote" >"$work/log" 2>&1; then
        echo "Unexpected success publishing $1" >&2
        exit 1
    fi
}

release 1.0.0
"$sync" preview v1.0.0 "$remote"
test -z "$(git ls-remote "$remote")"
"$sync" publish v1.0.0 "$remote"
first=$(target v1.0.0)
test "$(target 'v1.0.0^{tree}')" = "$(git rev-parse HEAD:stubs)"
test "$(target main)" = "$first"

# A new extension version must get a tag even when declarations have not changed.
release 1.0.1
"$sync" publish v1.0.1 "$remote"
test "$(target v1.0.1)" = "$first"
echo 'next API' >> stubs/xid.stub.php
release 1.1.0
reject v1.0.1
"$sync" publish v1.1.0 "$remote"
new=$(target main)
test "$new" = "$(target v1.1.0)"
test "$(target 'v1.1.0^{tree}')" = "$(git rev-parse HEAD:stubs)"
test "$(target main^)" = "$first"

# Retrying the original version leaves the newer main branch in place.
git checkout -q --detach v1.0.0
"$sync" publish v1.0.0 "$remote"
test "$(target main)" = "$new"
git checkout -q main
release 1.1.1
git --git-dir="$remote" tag v1.1.1 "$first"
reject v1.1.1
grep -q 'Refusing to change existing stubs tag' "$work/log"
test "$(target v1.1.1)" = "$first"

# A divergent destination must reject the entire atomic push, including the tag.
echo 'incompatible API' > stubs/xid.stub.php
release 2.0.0
other=$(git --git-dir="$remote" commit-tree "$new^{tree}" -p "$new" -m 'Independent change')
git --git-dir="$remote" update-ref refs/heads/main "$other" "$new"
reject v2.0.0
test "$(target main)" = "$other"
test -z "$(git ls-remote "$remote" refs/tags/v2.0.0)"
echo 'PASS stubs preview, releases, retries, tag conflict and atomic rollback'

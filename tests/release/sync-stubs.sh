#!/usr/bin/env bash
# Run in a full source checkout. A split retains history and uses only the stubs tree.
set -euo pipefail
mode=${1:?Usage: sync-stubs.sh preview|publish TAG REMOTE}
tag=${2:?Missing tag}
remote=${3:?Missing Git remote}
[[ "$mode" == preview || "$mode" == publish ]]
[[ "$tag" =~ ^v[0-9]+\.[0-9]+\.[0-9]+$ ]]
test "$tag" = "v$(awk -F'"' '/^#define PHP_XID_VERSION / {print $2}' php_xid.h)"
test "$(git rev-parse --is-shallow-repository)" = false

split=$(git subtree split --prefix=stubs HEAD)
test "$(git rev-parse "$split^{tree}")" = "$(git rev-parse HEAD:stubs)"
ref="refs/tags/$tag"
if [[ "$mode" == preview ]]; then
    # Exercise receive-pack authentication without changing any remote ref.
    git push --dry-run --atomic "$remote" "$split:refs/heads/main" "$split:refs/tags/preview-$tag"
else
    test "$(git rev-parse "refs/tags/$tag^{commit}")" = "$(git rev-parse HEAD)"
    current=$(git ls-remote --refs "$remote" "$ref" | cut -f1)
    if [[ -n "$current" ]]; then
        if [[ "$current" != "$split" ]]; then
            echo "Refusing to change existing stubs tag $tag ($current != $split)" >&2
            exit 1
        fi
        # Retrying an older release must never move the current branch backwards.
        echo "Stubs $tag already points to $split"
    else
        git push --atomic "$remote" "$split:refs/heads/main" "$split:$ref"
    fi
    test "$(git ls-remote --refs "$remote" "$ref" | cut -f1)" = "$split"
fi
echo "Stubs $tag at $split ($mode)"
if [[ -n "${GITHUB_OUTPUT:-}" ]]; then
    echo "sha=$split" >> "$GITHUB_OUTPUT"
fi

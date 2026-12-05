#!/bin/bash
# SPDX-License-Identifier: CC0-1.0
# vendor.sh DEST HOST... - copy the loader and the named hosts of this repository into DEST (e.g. a test kit's render/hwfx),
# so the consumer builds and tests by itself. DEST/HWFX-VERSION records the commit, DEST/HWFX-SHA256SUMS the hash of each file
# at that commit. Only committed, tracked content is copied (it refuses while those paths have changes). DEST is replaced.
set -euo pipefail
REPO=$(cd "$(dirname "$0")/.." && pwd)
[ $# -ge 2 ] || { echo "usage: $0 DEST HOST..." >&2; exit 2; }
DEST=$(mkdir -p "$1" && cd "$1" && pwd); shift
paths=(lib LICENSE README.md tools/vendor-check.sh)
for h in "$@"; do
  [ -f "$REPO/hosts/$h/manifest.json" ] || { echo "no host $h" >&2; exit 1; }
  paths+=("hosts/$h")
done
# only committed content is vendored, so the copy always equals one upstream commit (no drift)
git -C "$REPO" diff --quiet HEAD -- "${paths[@]}" && [ -z "$(git -C "$REPO" status --porcelain -- "${paths[@]}")" ] || { echo "uncommitted changes in ${paths[*]}: commit first" >&2; exit 1; }
rm -rf "$DEST"; mkdir -p "$DEST"
(cd "$REPO" && git ls-files -z -- "${paths[@]}" | xargs -0 cp -a --parents -t "$DEST/")
n=$(cd "$REPO" && git ls-files -- "${paths[@]}" | wc -l)
[ "$n" -gt 0 ] || { echo "nothing tracked to copy (commit first)" >&2; exit 1; }
git -C "$REPO" log -1 --format='%h %cs' >"$DEST/HWFX-VERSION"
# the sha256 of every copied file as the upstream commit has it: a consumer test checks its copy against this list, and
# against the upstream repository when that is at hand (tools/vendor-check.sh)
(cd "$REPO" && git ls-files -z -- "${paths[@]}" | while IFS= read -r -d '' f; do printf '%s  %s\n' "$(git show "HEAD:$f" | sha256sum | cut -d' ' -f1)" "$f"; done) >"$DEST/HWFX-SHA256SUMS"
echo "hwfx $(tr '\n' ' ' <"$DEST/HWFX-VERSION")($n files) copied to $DEST"

#!/bin/bash
# SPDX-License-Identifier: CC0-1.0
# vendor.sh DEST HOST... - copy the loader and the named hosts of this repository into DEST (e.g. a test kit's render/hwfx),
# so the consumer builds and tests by itself. DEST/HWFX-VERSION records the commit (and "modified" for uncommitted files).
# Only what git tracks is copied. DEST is replaced.
set -euo pipefail
REPO=$(cd "$(dirname "$0")/.." && pwd)
[ $# -ge 2 ] || { echo "usage: $0 DEST HOST..." >&2; exit 2; }
DEST=$(mkdir -p "$1" && cd "$1" && pwd); shift
paths=(lib LICENSE README.md)
for h in "$@"; do
  [ -f "$REPO/hosts/$h/manifest.json" ] || { echo "no host $h" >&2; exit 1; }
  paths+=("hosts/$h")
done
rm -rf "$DEST"; mkdir -p "$DEST"
(cd "$REPO" && git ls-files -z -- "${paths[@]}" | xargs -0 cp -a --parents -t "$DEST/")
n=$(cd "$REPO" && git ls-files -- "${paths[@]}" | wc -l)
[ "$n" -gt 0 ] || { echo "nothing tracked to copy (commit first)" >&2; exit 1; }
git -C "$REPO" log -1 --format='%h %cs' >"$DEST/HWFX-VERSION"
git -C "$REPO" diff --quiet HEAD -- "${paths[@]}" || echo "modified" >>"$DEST/HWFX-VERSION"
echo "hwfx $(tr '\n' ' ' <"$DEST/HWFX-VERSION")($n files) copied to $DEST"

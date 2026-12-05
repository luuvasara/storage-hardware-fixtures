#!/bin/bash
# SPDX-License-Identifier: CC0-1.0
# tests/python-oldest.sh [IMAGE...] - lib/hwfx.py and tools/capture.py under older Python 3 releases (Docker images,
# default python:3.6-slim and python:3.8-slim) build the same trees and write the same bytes as the PHP versions did in
# tests/run.sh (run that first: it leaves the PHP results in tests/.work). Needs Docker; not part of run.sh.
set -uo pipefail
export LC_ALL=C
cd "$(dirname "$0")/.." || exit 2
REPO=$(pwd)
[ -d tests/.work/loaders ] && [ -d tests/.work/same ] || { echo "FAIL python-oldest: run tests/run.sh first"; exit 1; }
[ $# -gt 0 ] || set -- python:3.6-slim python:3.8-slim
fail=0
for img in "$@"; do
  tag=${img//[:\/]/-}; O="tests/.work/oldest-$tag"; rm -rf "$O"; mkdir -p "$O"
  docker run --rm --network none --user "$(id -u):$(id -g)" -e SOURCE_DATE_EPOCH=1764892800 -e LC_ALL=C.UTF-8 -v "$REPO:$REPO" -w "$REPO" "$img" sh -c '
    O=$1; python3 --version
    for h in hosts/*/; do id=$(basename "$h"); python3 lib/hwfx.py load "$h" "$O/load-$id" || echo "load $id rc=$?"; done
    for r in tests/.work/same/root-*; do id=${r##*/root-}; python3 tools/capture.py "$O/cap-$id" --root "$r" --no-commands --id "$id" || echo "capture $id rc=$?"; done
    python3 tools/capture.py "$O/cap-planted" --root tests/.work/anonymise/root --from tests/.work/anonymise/from || echo "capture planted rc=$?"
  ' sh "$O" >"$O/log.txt" 2>&1; rc=$?
  ver=$(grep -m1 '^Python ' "$O/log.txt"); [ -n "$ver" ] || ver="$img (no version line)"
  if [ $rc != 0 ] || grep -q 'rc=' "$O/log.txt"; then echo "FAIL $img: $(tr '\n' ' ' <"$O/log.txt" | head -c 400)"; fail=1; continue; fi
  for d in tests/.work/loaders/*-all-php; do
    id=$(basename "$d" -all-php)
    diff -r --no-dereference "$d" "$O/load-$id" >/dev/null && echo "ok   $ver: hwfx.py builds the same tree as hwfx.php: $id" || { echo "FAIL $ver: hwfx.py tree differs: $id"; fail=1; }
  done
  for d in tests/.work/same/*-anon-php; do
    id=$(basename "$d" -anon-php)
    diff -r "$d" "$O/cap-$id" >/dev/null && echo "ok   $ver: capture.py writes the same bytes as capture.php: $id" || { echo "FAIL $ver: capture.py output differs: $id"; fail=1; }
  done
  diff -r tests/.work/same/planted-php "$O/cap-planted" >/dev/null && echo "ok   $ver: capture.py writes the same bytes as capture.php: planted tree" || { echo "FAIL $ver: planted output differs"; fail=1; }
done
exit $fail

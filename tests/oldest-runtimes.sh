#!/bin/bash
# SPDX-License-Identifier: CC0-1.0
# tests/oldest-runtimes.sh [IMAGE...] - the loaders and captures under the oldest runtimes they support (Docker images,
# default python:3.6-slim, python:3.8-slim, php:7.2-cli (loader only: the capture needs 7.4) and php:7.4-cli) build the
# same trees and write the same bytes as tests/run.sh did with the current PHP (run that first: it leaves its results in
# tests/.work). A php: image also runs tests/anonymise-test.php (the encoding cases). Needs Docker; not part of run.sh.
set -uo pipefail
export LC_ALL=C
cd "$(dirname "$0")/.." || exit 2
REPO=$(pwd)
[ -d tests/.work/loaders ] && [ -d tests/.work/same ] || { echo "FAIL oldest-runtimes: run tests/run.sh first"; exit 1; }
[ $# -gt 0 ] || set -- python:3.6-slim python:3.8-slim php:7.2-cli php:7.4-cli
fail=0
for img in "$@"; do
  tag=${img//[:\/]/-}; O="tests/.work/oldest-$tag"; rm -rf "$O"; mkdir -p "$O"
  case "$img" in php:7.2*) cap=0 ;; *) cap=1 ;; esac
  docker run --rm --network none --user "$(id -u):$(id -g)" -e SOURCE_DATE_EPOCH=1764892800 -e LC_ALL=C.UTF-8 -v "$REPO:$REPO" -w "$REPO" "$img" sh -c '
    O=$1; CAPOK=$2
    if command -v php >/dev/null; then
      php --version | head -1
      load() { php -r "require \"lib/hwfx.php\"; hwfx_load(\$argv[1], \$argv[2]);" "$1" "$2"; }
      capture() { php tools/capture.php "$@"; }
    else
      python3 --version
      load() { python3 lib/hwfx.py load "$1" "$2"; }
      capture() { python3 tools/capture.py "$@"; }
    fi
    for h in hosts/*/; do id=$(basename "$h"); load "$h" "$O/load-$id" || echo "load $id rc=$?"; done
    [ "$CAPOK" = 1 ] || exit 0
    for r in tests/.work/same/root-*; do id=${r##*/root-}; capture "$O/cap-$id" --root "$r" --no-commands --id "$id" || echo "capture $id rc=$?"; done
    capture "$O/cap-planted" --root tests/.work/anonymise/root --from tests/.work/anonymise/from || echo "capture planted rc=$?"
  ' sh "$O" "$cap" >"$O/log.txt" 2>&1; rc=$?
  ver=$(grep -m1 -E '^(Python|PHP) ' "$O/log.txt" | cut -d' ' -f1-2); [ -n "$ver" ] || ver="$img (no version line)"
  if [ $rc != 0 ] || grep -q 'rc=' "$O/log.txt"; then echo "FAIL $img: $(tr '\n' ' ' <"$O/log.txt" | head -c 400)"; fail=1; continue; fi
  for d in tests/.work/loaders/*-all-php; do
    id=$(basename "$d" -all-php)
    diff -r --no-dereference "$d" "$O/load-$id" >/dev/null && echo "ok   $ver: the loader builds the same tree as hwfx.php did in run.sh: $id" || { echo "FAIL $ver: loader tree differs: $id"; fail=1; }
  done
  [ $cap = 1 ] || { echo "skip $ver: no capture (it needs PHP 7.4)"; continue; }
  for d in tests/.work/same/*-anon-php; do
    id=$(basename "$d" -anon-php)
    diff -r "$d" "$O/cap-$id" >/dev/null && echo "ok   $ver: the capture writes the same bytes as capture.php did in run.sh: $id" || { echo "FAIL $ver: capture output differs: $id"; fail=1; }
  done
  diff -r tests/.work/same/planted-php "$O/cap-planted" >/dev/null && echo "ok   $ver: the capture writes the same bytes as capture.php did in run.sh: planted tree" || { echo "FAIL $ver: planted output differs"; fail=1; }
done
exit $fail

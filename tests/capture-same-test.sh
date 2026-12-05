#!/bin/bash
# SPDX-License-Identifier: CC0-1.0
# tests/capture-same-test.sh - tools/capture.php and tools/capture.py write the same bytes from the same input: every
# host loaded into a tree and captured with and without anonymisation, and the planted tree of tests/anonymise-test.php
# (every identifier form, the encoding cases, nvme id-ctrl, dmidecode, a smartctl JSON with floats, empty objects and
# number keys) with its --from files; also the same exit code and no output for each HWFX_CAPTURE_SKIP_REDACT control.
# Control: one changed byte in one output must be found. Run tests/anonymise-test.php first (run.sh does).
set -uo pipefail
export LC_ALL=C SOURCE_DATE_EPOCH=1764892800   # 2025-12-05: the manifest date is part of the output
cd "$(dirname "$0")/.." || exit 2
W=tests/.work/same; rm -rf "$W"; mkdir -p "$W"
fail=0
both() {   # both NAME ARGS...: run each capture into $W/NAME-php and $W/NAME-py, compare exit code and bytes
  local n=$1; shift
  php tools/capture.php "$W/$n-php" "$@" >"$W/$n-php.err" 2>&1; local a=$?
  python3 tools/capture.py "$W/$n-py" "$@" >"$W/$n-py.err" 2>&1; local b=$?
  if [ $a != $b ]; then echo "FAIL same: $n: exit $a (php) and $b (python): $(head -c 300 "$W/$n-py.err")"; fail=1; return; fi
  if [ $a != 0 ]; then
    if [ -e "$W/$n-php" ] || [ -e "$W/$n-py" ]; then echo "FAIL same: $n: exit $a but an output directory was written"; fail=1; else echo "ok   same: $n: both refuse with exit $a and write nothing"; fi
    return
  fi
  if diff -r --no-dereference "$W/$n-php" "$W/$n-py" >"$W/$n.diff"; then echo "ok   same: $n: $(find "$W/$n-php" -type f | wc -l) files, the same bytes"
  else echo "FAIL same: $n: $(head -c 400 "$W/$n.diff")"; fail=1; fi
}
for m in hosts/*/manifest.json; do
  h=$(dirname "$m"); id=$(basename "$h"); r="$W/root-$id"
  php -r 'require "lib/hwfx.php"; hwfx_load($argv[1], $argv[2]);' "$h" "$r" || { echo "FAIL load $id"; fail=1; continue; }
  both "$id-anon" --root "$r" --no-commands --id "$id"
  both "$id-keep" --root "$r" --no-commands --keep-ids
done
A=tests/.work/anonymise
if [ -d "$A/root" ] && [ -d "$A/from" ]; then
  both planted --root "$A/root" --from "$A/from"
  both planted-keep --root "$A/root" --from "$A/from" --keep-ids
  for k in serial wwn uuid label dmi nvme encodings token-only; do HWFX_CAPTURE_SKIP_REDACT=$k both "planted-skip-$k" --root "$A/root" --from "$A/from"; done
else echo "FAIL same: no planted tree in $A (run tests/anonymise-test.php first)"; fail=1; fi
# usage errors are the same too
both bad-id --root "$A/root" --no-commands --id 'a b'
both no-root --root "$W/does-not-exist" --no-commands
# control: the comparison finds one changed byte
c="$W/control"; cp -a "$W/planted-py" "$c"; f=$(find "$c" -name '*.json' -path '*smartctl*' | head -1); sed -i '0,/[0-9]/s//X/' "$f"
diff -r --no-dereference "$W/planted-php" "$c" >/dev/null && { echo "FAIL control: a changed byte was not found"; fail=1; } || echo "ok   control: a changed byte makes the outputs differ"
exit $fail

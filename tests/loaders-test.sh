#!/bin/bash
# SPDX-License-Identifier: CC0-1.0
# tests/loaders-test.sh - lib/hwfx.php and lib/hwfx.py build the same tree from every host: the same directories, files
# (byte for byte) and symlinks (same targets), for every layer and for each layer alone. Control: one changed byte in
# the Python tree, and one extra link, must be found by the same comparison.
set -uo pipefail
export LC_ALL=C
cd "$(dirname "$0")/.." || exit 2
command -v python3 >/dev/null || { echo "FAIL loaders: python3 not installed"; exit 1; }
W=tests/.work/loaders; rm -rf "$W"; mkdir -p "$W"
fail=0
# a listing that shows type, path and link target of every entry, then a byte comparison that does not follow links
same() { diff <(cd "$1" && find . -printf '%y %p %l\n' | sort) <(cd "$2" && find . -printf '%y %p %l\n' | sort) >/dev/null && diff -r --no-dereference "$1" "$2" >/dev/null; }
for m in hosts/*/manifest.json; do
  h=$(dirname "$m"); id=$(basename "$h")
  layers=$(php -r 'require "lib/hwfx.php"; $l = ["hardware" => 1]; foreach (hwfx_manifest($argv[1])["files"] as $e) if (isset($e["mount"])) $l[$e["layer"] ?? "hardware"] = 1; echo implode(" ", array_keys($l));' "$h")
  for lay in all $layers; do
    a="$W/$id-$lay-php"; b="$W/$id-$lay-py"
    if [ "$lay" = all ]; then
      php -r 'require "lib/hwfx.php"; hwfx_load($argv[1], $argv[2]);' "$h" "$a"; rc1=$?
      python3 lib/hwfx.py load "$h" "$b"; rc2=$?
    else
      php -r 'require "lib/hwfx.php"; hwfx_load($argv[1], $argv[2], ["layers" => [$argv[3]]]);' "$h" "$a" "$lay"; rc1=$?
      python3 lib/hwfx.py load "$h" "$b" --layers "$lay"; rc2=$?
    fi
    n=$(cd "$a" 2>/dev/null && find . | wc -l)
    if [ $rc1 = 0 ] && [ $rc2 = 0 ] && [ "$n" -gt 1 ] && same "$a" "$b"; then echo "ok   loaders build the same tree: $id, layer $lay ($n entries)"
    else echo "FAIL loaders differ: $id, layer $lay (php rc=$rc1, python rc=$rc2)"; fail=1; fi
  done
done
# controls: the comparison finds a changed byte and an added link
c="$W/control"; cp -a "$W/sata-hba-nvme-all-py" "$c"
f=$(find "$c/sys" -type f -name size | head -1); printf '1\n' >"$f"
same "$W/sata-hba-nvme-all-php" "$c" && { echo "FAIL control: a changed file was not found"; fail=1; } || echo "ok   control: a changed file makes the trees differ"
rm -rf "$c"; cp -a "$W/sata-hba-nvme-all-py" "$c"; ln -s ../x "$c/sys/extra-link"
same "$W/sata-hba-nvme-all-php" "$c" && { echo "FAIL control: an added link was not found"; fail=1; } || echo "ok   control: an added link makes the trees differ"
rm -rf "$c"; cp -a "$W/sata-hba-nvme-all-py" "$c"; l=$(find "$c/dev" -type l | head -1); t=$(readlink "$l"); rm "$l"; ln -s "$t/x" "$l"
same "$W/sata-hba-nvme-all-php" "$c" && { echo "FAIL control: a changed link target was not found"; fail=1; } || echo "ok   control: a changed link target makes the trees differ"
exit $fail

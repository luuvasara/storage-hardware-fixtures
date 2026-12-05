#!/bin/bash
# SPDX-License-Identifier: CC0-1.0
# tests/umockdev-test.sh - every host's sysfs.umockdev loads in umockdev itself (umockdev-run), and inside that test bed
# each disk of lsblk.json is in /sys/block with the same size. Skipped (exit 0, says so) when umockdev-run is not installed.
# Control: the same file with a "#" comment line in front must be refused by umockdev-run.
set -uo pipefail
export LC_ALL=C   # one collation for sort and comm
cd "$(dirname "$0")/.." || exit 2
command -v umockdev-run >/dev/null || { echo "skip umockdev: umockdev-run not installed"; exit 0; }
fail=0
for m in hosts/*/manifest.json; do
  h=$(dirname "$m"); id=$(basename "$h")
  want=$(php -r 'require "lib/hwfx.php"; foreach (hwfx_json($argv[1], "lsblk")["blockdevices"] as $b) if ($b["type"] === "disk") echo $b["kname"], " ", $b["size"] / 512, "\n";' "$h" | sort)
  got=$(umockdev-run --device "$h/sysfs.umockdev" -- sh -c 'for d in $(ls /sys/block); do echo "$d $(cat /sys/block/$d/size)"; done' 2>&1 | sort); rc=$?
  if [ $rc = 0 ] && [ -n "$want" ] && [ "$(comm -23 <(echo "$want") <(echo "$got"))" = "" ]; then echo "ok   umockdev loads $id: $(wc -l <<<"$want") disks in /sys/block with their sizes"
  else echo "FAIL umockdev $id: rc=$rc; missing: $(comm -23 <(echo "$want") <(echo "$got") | head -3 | tr '\n' ';') $(head -c 300 <<<"$got")"; fail=1; fi
done
T=$(mktemp); { echo '# a comment'; cat hosts/unraid-nvme-mini/sysfs.umockdev; } >"$T"
if umockdev-run --device "$T" -- true >/dev/null 2>&1; then echo "FAIL control: umockdev-run took a file with a comment line"; fail=1; else echo "ok   control: umockdev-run refuses a file with a comment line in front"; fi
rm -f "$T"
exit $fail

#!/bin/bash
# SPDX-License-Identifier: CC0-1.0
# tests/run.sh - everything: lint (PHP 7.2 syntax is what php -l of this PHP checks), manifests, example hosts rebuild
# byte-for-byte from their generators, load, round trip, capture anonymisation.
set -uo pipefail
cd "$(dirname "$0")/.." || exit 2
fail=0; ok() { echo "ok   $*"; }; bad() { echo "FAIL $*"; fail=1; }
for f in lib/*.php tools/*.php tools/examples/*.php tests/*.php; do php -l "$f" >/dev/null || bad "php -l $f"; done; ok "php -l"
bash -n tools/vendor.sh && bash -n tests/run.sh && ok "bash -n"
for m in hosts/*/manifest.json; do
  php -r 'require "lib/hwfx.php"; $m = hwfx_manifest(dirname($argv[1])); exit(($m["id"] ?? "") === basename(dirname($argv[1])) && in_array($m["source"] ?? "", ["example", "captured"], true) ? 0 : 1);' "$m" \
    && ok "manifest $(basename "$(dirname "$m")")" || bad "manifest $m"
done
W=tests/.work/regen; rm -rf "$W"; mkdir -p "$W"
for g in tools/examples/*.php; do php "$g" "$W" >/dev/null || bad "generator $g"; done
diff -r hosts "$W" >/dev/null && ok "example hosts are what their generators write" || bad "hosts differ from their generators: $(diff -rq hosts "$W" | head -3)"
php tests/roundtrip.php || fail=1
HWFX_RT_NEGATIVE=1 php tests/roundtrip.php >/dev/null && bad "round trip control: a changed tree passed" || ok "round trip control: a changed tree fails"
php tests/hostile-test.php || fail=1
php tests/capture-test.php || fail=1
php tests/anonymise-test.php || fail=1
[ $fail = 0 ] && echo "ALL PASSED" || echo FAILED
exit $fail

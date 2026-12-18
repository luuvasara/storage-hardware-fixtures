#!/bin/bash
# SPDX-License-Identifier: CC0-1.0
# tests/run.sh - everything: lint (php -l, python3 -m py_compile, bash -n), manifests (loader and schema), example hosts
# rebuild byte-for-byte from their generators, both loaders (same trees, hostile hosts), both captures (round trip,
# anonymisation, the same bytes from the same input), vendoring. Needs php and python3; umockdev-run when installed.
set -uo pipefail
cd "$(dirname "$0")/.." || exit 2
fail=0; ok() { echo "ok   $*"; }; bad() { echo "FAIL $*"; fail=1; }
for f in lib/*.php tools/*.php tools/examples/*.php tests/*.php; do php -l "$f" >/dev/null || bad "php -l $f"; done; ok "php -l"
for f in lib/*.py tools/*.py; do python3 -c 'import ast,sys; ast.parse(open(sys.argv[1]).read(), sys.argv[1])' "$f" || bad "python3 parse $f"; done; ok "python3 parses lib/*.py tools/*.py"
for f in tools/*.sh tests/*.sh; do bash -n "$f" || bad "bash -n $f"; done; ok "bash -n"
for m in hosts/*/manifest.json; do
  php -r 'require "lib/hwfx.php"; $m = hwfx_manifest(dirname($argv[1])); exit(($m["id"] ?? "") === basename(dirname($argv[1])) && in_array($m["source"] ?? "", ["example", "captured"], true) ? 0 : 1);' "$m" \
    && python3 lib/hwfx.py manifest "$(dirname "$m")" >/dev/null \
    && ok "manifest $(basename "$(dirname "$m")") (both loaders)" || bad "manifest $m"
done
out=$(bash tests/hosts-regen.sh hosts) && ok "example hosts are what their generators write" || bad "hosts differ from their generators: $out"
bash tests/hosts-regen-test.sh || fail=1
bash tests/loaders-test.sh || fail=1
for L in php py; do HWFX_LOADER=$L php tests/hostile-test.php || fail=1; done
php tests/udev-test.php || fail=1
bash tests/umockdev-test.sh || fail=1
for C in php py; do
  HWFX_CAPTURE=$C php tests/roundtrip.php || fail=1
  HWFX_CAPTURE=$C HWFX_RT_NEGATIVE=1 php tests/roundtrip.php >/dev/null && bad "round trip control ($C): a changed tree passed" || ok "round trip control ($C): a changed tree fails"
  HWFX_CAPTURE=$C php tests/capture-test.php || fail=1
  HWFX_CAPTURE=$C php tests/anonymise-test.php || fail=1
done
bash tests/capture-same-test.sh || fail=1
bash tests/schema-test.sh || fail=1
bash tests/vendor-guard-test.sh || fail=1
for C in php py; do HWFX_CAPTURE=$C php tests/capture-edge-test.php || fail=1; done
for C in php py; do HWFX_CAPTURE=$C php tests/anon-gaps-test.php || fail=1; done
php tests/hostgen-test.php || fail=1
# vendoring: a copy equals the commit (hash list and upstream), a changed file and an added file are found
if git diff --quiet HEAD && [ -z "$(git status --porcelain -- lib hosts schema LICENSE README.md)" ]; then
  V=tests/.work/vendor; rm -rf "$V"
  tools/vendor.sh "$V" nvme-mini >/dev/null && tools/vendor-check.sh "$V" . >/dev/null && ok "vendor: the copy equals the commit" || bad "vendor copy"
  echo x >>"$V/lib/hwfx.php"; tools/vendor-check.sh "$V" . >/dev/null && bad "vendor-check missed a changed file" || ok "vendor-check: a changed file is drift"
  tools/vendor.sh "$V" nvme-mini >/dev/null; touch "$V/lib/extra.php"; tools/vendor-check.sh "$V" >/dev/null && bad "vendor-check missed an added file" || ok "vendor-check: an added file is drift"
else echo "skip vendor checks (uncommitted changes; vendor.sh refuses them)"; fi
[ $fail = 0 ] && echo "ALL PASSED" || echo FAILED
exit $fail

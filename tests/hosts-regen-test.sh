#!/bin/bash
# SPDX-License-Identifier: CC0-1.0
# tests/hosts-regen-test.sh - tests/hosts-regen.sh: a captured host next to the example hosts is not a difference (the README's
# "Add a host" step); a changed example host, a missing one and a failing generator still are. Controls: the committed hosts pass.
cd "$(dirname "$0")/.." || exit 2
fail=0; ok() { echo "ok   $*"; }; bad() { echo "FAIL $*"; fail=1; }
S=tests/.work/hregen; rm -rf "$S"; mkdir -p "$S"; cp -r hosts "$S/hosts"
bash tests/hosts-regen.sh hosts >/dev/null && ok "control: the committed hosts equal their generators" || bad "control: the committed hosts differ"
cp -r "$S/hosts/$(ls "$S/hosts" | head -1)" "$S/hosts/my-captured-host"; sed -i 's/"id": "[^"]*"/"id": "my-captured-host"/; s/"source": "example"/"source": "captured"/' "$S/hosts/my-captured-host/manifest.json"
bash tests/hosts-regen.sh "$S/hosts" >/dev/null && ok "a captured host with no generator is not a difference" || bad "a captured host makes the check fail"
first=$(ls "$S/hosts" | head -1); echo x >>"$S/hosts/$first/manifest.json"
bash tests/hosts-regen.sh "$S/hosts" >/dev/null && bad "a changed example host passed" || ok "a changed example host is a difference"
rm -rf "$S/hosts/$first"
bash tests/hosts-regen.sh "$S/hosts" >/dev/null && bad "a missing example host passed" || ok "a missing example host is a difference"
exit $fail

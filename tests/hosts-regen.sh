#!/bin/bash
# SPDX-License-Identifier: CC0-1.0
# tests/hosts-regen.sh HOSTSDIR - every example host in HOSTSDIR equals what its generator (tools/examples/*.php) writes, byte for
# byte. Only the hosts that have a generator are compared: a captured host, added by a contributor, has none and is not a difference.
# Prints the differing files and exits 1 on a difference, 2 when a generator fails or writes nothing.
set -uo pipefail
cd "$(dirname "$0")/.." || exit 2
H=${1:?usage: tests/hosts-regen.sh HOSTSDIR}; W=$(mktemp -d "${TMPDIR:-/tmp}/hwfx-regen.XXXXXX") || exit 2; trap 'rm -rf "$W"' EXIT
rc=0
for g in tools/examples/*.php; do
  php "$g" "$W" >/dev/null || { echo "generator $g failed" >&2; exit 2; }
done
set -- "$W"/*/; [ -d "$1" ] || { echo "no generator wrote a host" >&2; exit 2; }
for d in "$W"/*/; do
  id=$(basename "$d")
  diff -r "$H/$id" "$d" >/dev/null 2>&1 || { echo "differs: $id: $(diff -rq "$H/$id" "$d" 2>&1 | head -3 | tr '\n' ' ')"; rc=1; }
done
exit $rc

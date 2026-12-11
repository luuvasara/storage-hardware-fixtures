#!/bin/bash
# SPDX-License-Identifier: CC0-1.0
# tests/vendor-guard-test.sh - tools/vendor.sh replaces DEST, so it must refuse every DEST that is not a new or empty
# directory or a previous vendored copy (one that holds HWFX-VERSION): "", ".", "..", "/", the repository, a parent of it,
# $HOME, any of them written with a trailing slash, "/." or through a symlink, and a directory of someone else's files.
# Each case runs in a throwaway copy of this tree (tests/.work/vguard/kit/repo, committed there) next to sentinel files;
# a refused run must exit non-zero and leave every sentinel. "/" runs with an rm and cp that only log (nothing real is
# removed or written). Controls: a new directory, an empty one and a previous copy are accepted.
set -uo pipefail
cd "$(dirname "$0")/.." || exit 2
SRC=$(pwd -P); fail=0
ok() { echo "ok   $*"; }; bad() { echo "FAIL $*"; fail=1; }
W=$SRC/tests/.work/vguard; K=$W/kit
mk() {   # a fresh layout: K/repo (this tree, committed), K/important.txt, K/render/a, K/other/notes.txt, K/userdir/keep.txt
  rm -rf "$K"; mkdir -p "$K/repo" "$K/render" "$K/other" "$K/userdir"
  (cd "$SRC" && git ls-files -z -co --exclude-standard | xargs -0 cp -a --parents -t "$K/repo/") || return 1
  echo keep >"$K/important.txt"; echo keep >"$K/render/a"; echo mine >"$K/other/notes.txt"; echo keep >"$K/userdir/keep.txt"
  (cd "$K/repo" && git init -q . && git add . && git -c user.name=t -c user.email=t@localhost commit -qm snap) || return 1
  ln -s "$K/repo" "$K/link-repo"; ln -s "$K" "$K/link-parent"; ln -s / "$K/link-root"; ln -s "$K/other" "$K/link-other"
}
sentinels() { for f in "$K/repo/.git/HEAD" "$K/repo/lib/hwfx.php" "$K/repo/tools/vendor.sh" "$K/repo/hosts/nvme-mini/manifest.json" "$K/important.txt" "$K/render/a" "$K/other/notes.txt" "$K/userdir/keep.txt"; do [ -e "$f" ] || { echo "missing ${f#$K/}"; return 1; }; done; }
refuse() {   # refuse DESCRIPTION DEST-AS-GIVEN [CWD-relative-to-K]
  local what=$1 dest=$2 cwd=${3:-repo} out rc
  mk || { bad "setup for $what"; return; }
  [ -z "${MARKED:-}" ] || { echo x >"$K/HWFX-VERSION"; echo x >"$K/repo/HWFX-VERSION"; }   # looks like a previous copy: only the repository/parent guard can refuse
  out=$(cd "$K/$cwd" && HOME=$K/userdir timeout 60 "$K/repo/tools/vendor.sh" "$dest" nvme-mini 2>&1); rc=$?
  if [ $rc != 0 ] && gone=$(sentinels) ; then ok "refused: $what (rc $rc)"; else bad "$what: rc=$rc ${gone:-}; $(echo "$out" | head -c 200 | tr '\n' ' ')"; fi
}
refuse 'empty DEST'                          ''
refuse 'DEST=.'                              '.'
refuse 'DEST=./'                             './'
refuse 'DEST=/. style: ./.'                  './.'
refuse 'DEST=..'                             '..'
refuse 'DEST=../'                            '../'
refuse 'DEST=../repo/..'                     '../repo/..'
refuse 'the repository by absolute path'     "$K/repo"
refuse 'the repository, trailing slash'      "$K/repo/"
refuse 'the repository, trailing /.'         "$K/repo/."
refuse 'the parent of the repository'        "$K"
refuse 'a symlink to the repository'         "$K/link-repo"
refuse 'a symlink to the parent'             "$K/link-parent"
MARKED=1 refuse 'the repository when it holds HWFX-VERSION'  "$K/repo"
MARKED=1 refuse 'the parent of the repository when it holds HWFX-VERSION' "$K"
MARKED=1 refuse 'a symlink to the parent when it holds HWFX-VERSION' "$K/link-parent"
refuse 'a directory of someone else s files' "$K/other"
refuse 'a symlink to such a directory'       "$K/link-other"
refuse 'a directory inside the repository'   'hosts'
refuse '$HOME'                               "$K/userdir"
# "/": rm and cp are logged, never run
mk && { mkdir -p "$W/shim"; for c in rm cp; do printf '#!/bin/sh\nfor a in "$@"; do echo "$a"; done >>"%s/shim.log"\nexit 0\n' "$W" >"$W/shim/$c"; chmod +x "$W/shim/$c"; done
  : >"$W/shim.log"; out=$(cd "$K/repo" && HOME=$K/userdir PATH=$W/shim:$PATH timeout 60 tools/vendor.sh / nvme-mini 2>&1); rc=$?
  if [ $rc != 0 ] && ! grep -qx '/' "$W/shim.log"; then ok "refused: DEST=/ (rc $rc, rm never got /)"; else bad "DEST=/: rc=$rc, rm/cp got: $(tr '\n' ' ' <"$W/shim.log" | head -c 150)"; fi
  : >"$W/shim.log"; out=$(cd "$K/repo" && HOME=$K/userdir PATH=$W/shim:$PATH timeout 60 tools/vendor.sh /// nvme-mini 2>&1); rc=$?
  if [ $rc != 0 ] && ! grep -qx '/' "$W/shim.log"; then ok "refused: DEST=/// (rc $rc)"; else bad "DEST=///: rc=$rc, rm/cp got: $(tr '\n' ' ' <"$W/shim.log" | head -c 150)"; fi
}
# accepted: a new directory, an empty one, a symlink to a previous copy, a re-vendor into a previous copy
mk; (cd "$K/repo" && tools/vendor.sh ../render/hwfx nvme-mini >/dev/null 2>&1) && tools/vendor-check.sh "$K/render/hwfx" "$K/repo" >/dev/null 2>&1 && [ -e "$K/render/a" ] && ok "a new directory is vendored into" || bad "a new directory was refused"
read -r v _ <"$K/render/hwfx/HWFX-VERSION"; [[ $v =~ ^[0-9a-f]{40}$ ]] && ok "HWFX-VERSION names the commit in full (a short id can become ambiguous upstream)" || bad "HWFX-VERSION starts with '$v', not a full commit id"
mkdir -p "$K/empty"; (cd "$K/repo" && tools/vendor.sh ../empty nvme-mini >/dev/null 2>&1) && [ -s "$K/empty/HWFX-VERSION" ] && ok "an empty directory is vendored into" || bad "an empty directory was refused"
echo extra >"$K/render/hwfx/lib/extra.php"; (cd "$K/repo" && tools/vendor.sh ../render/hwfx nvme-mini >/dev/null 2>&1) && [ ! -e "$K/render/hwfx/lib/extra.php" ] && ok "a previous copy is replaced (re-vendor)" || bad "a previous copy was refused or not replaced"
ln -s "$K/render/hwfx" "$K/link-copy"; (cd "$K/repo" && tools/vendor.sh ../link-copy nvme-mini >/dev/null 2>&1) && [ -s "$K/render/hwfx/HWFX-VERSION" ] && ok "a symlink to a previous copy is replaced through the link" || bad "a symlink to a previous copy was refused"
[ $fail = 0 ] && echo "vendor guard: ALL PASSED"
exit $fail

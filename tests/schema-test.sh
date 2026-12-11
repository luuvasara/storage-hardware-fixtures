#!/bin/bash
# SPDX-License-Identifier: CC0-1.0
# tests/schema-test.sh - every host's manifest.json, and the manifests both captures write, are valid against
# schema/manifest.schema.json (tools/validate-manifest.py, and the "jsonschema" package too when it is installed).
# Controls: broken manifests (each one rule broken) must be refused by both validators.
set -uo pipefail
export LC_ALL=C
cd "$(dirname "$0")/.." || exit 2
W=tests/.work/schema; rm -rf "$W"; mkdir -p "$W"
fail=0
JS=0; python3 -c 'import jsonschema' 2>"$W/jsonschema.err" && JS=1
[ $JS = 1 ] && echo "ok   jsonschema package found: checking with it too" || echo "skip jsonschema package: not installed ($(head -c 120 "$W/jsonschema.err")); tools/validate-manifest.py only"
js() { python3 - "$1" <<'PY'
import json, sys, jsonschema
s = json.load(open('schema/manifest.schema.json'))
jsonschema.Draft202012Validator.check_schema(s)
errs = list(jsonschema.Draft202012Validator(s).iter_errors(json.load(open(sys.argv[1]))))
print('; '.join(e.message[:120] for e in errs[:3]))
sys.exit(1 if errs else 0)
PY
}
good=(hosts/*/manifest.json)
for f in tests/.work/same/*-php/manifest.json tests/.work/same/*-py/manifest.json; do [ -f "$f" ] && good+=("$f"); done
[ ${#good[@]} -gt 4 ] || echo "note: no capture output in tests/.work/same (run tests/capture-same-test.sh first): checking the hosts only"
for f in "${good[@]}"; do
  out=$(python3 tools/validate-manifest.py "$f"); rc=$?
  echo "$out"; [ $rc = 0 ] || fail=1
  if [ $JS = 1 ]; then m=$(js "$f") && echo "ok   jsonschema: $f" || { echo "FAIL jsonschema: $f: $m"; fail=1; }; fi
done
# controls: one broken rule each, on a valid manifest
base=hosts/sata-hba-nvme/manifest.json
i=0
while IFS='|' read -r what expr; do
  i=$((i + 1)); f="$W/bad-$i.json"
  python3 -c 'import json,sys; m=json.load(open(sys.argv[1])); exec(sys.argv[2]); json.dump(m, open(sys.argv[3], "w"))' "$base" "$expr" "$f" || { echo "FAIL control $what: could not build"; fail=1; continue; }
  python3 tools/validate-manifest.py "$f" >/dev/null; rc=$?
  r2=1; [ $JS = 1 ] && { js "$f" >/dev/null; r2=$?; }
  if [ $rc = 1 ] && [ $r2 = 1 ]; then echo "ok   control refused: $what"; else echo "FAIL control accepted: $what (validate-manifest rc=$rc, jsonschema rc=$r2)"; fail=1; fi
done <<'EOF'
format version 1|m['format_version'] = 1
old format name|m['format'] = 'unraid-hardware-fixtures'
version as a string|m['format_version'] = '2'
unknown top-level field|m['extra'] = 1
no files|m['files'] = []
id with a slash|m['id'] = 'a/b'
source not example or captured|m['source'] = 'made-up'
path with ..|m['files'][0]['path'] = '../x'
path absolute|m['files'][0]['path'] = '/etc/passwd'
path with a . segment|m['files'][0]['path'] = 'a/./b'
mount relative|m['files'][-1]['mount'] = 'var/x'
mount with ..|m['files'][-1]['mount'] = '/var/../x'
platform file without platform|del m['files'][-1]['platform']
platform on a host file|m['files'][0]['platform'] = 'unraid'
platform file in the hardware layer|m['files'][-1]['layer'] = 'hardware'
host file in a platform layer|m['files'][0]['layer'] = 'unraid-state'
unknown file field|m['files'][0]['size'] = 1
file without kind|del m['files'][0]['kind']
platforms not unique|m['platforms'] = ['unraid', 'unraid']
tools a non-empty list|m['tools'] = ['lsblk']
EOF
# control: the unchanged base passes the same pipeline
python3 -c 'import json,sys; m=json.load(open(sys.argv[1])); json.dump(m, open(sys.argv[2], "w"))' "$base" "$W/base.json"
python3 tools/validate-manifest.py "$W/base.json" >/dev/null && echo "ok   control: the unchanged base passes" || { echo "FAIL control: the unchanged base is refused"; fail=1; }
# the validator stops (exit 2) at a schema keyword it does not support wherever it stands, also in a property the manifest does not have
# (a minLength added to an optional field must not make every manifest without that field pass unchecked)
python3 - "$W" <<'PY'
import json, sys
s = json.load(open('schema/manifest.schema.json'))
for name, edit in (('unused-property', lambda s: s['properties'].__setitem__('notes', {'type': 'string', 'minLength': 5})),
                   ('unused-def', lambda s: s['$defs'].__setitem__('spare', {'type': 'string', 'maxLength': 3})),
                   ('anyOf-branch', lambda s: s['properties']['tools']['anyOf'].append({'type': 'string', 'format': 'uri'})),
                   ('used-property', lambda s: s['properties']['description'].__setitem__('minLength', 5))):
    t = json.loads(json.dumps(s)); edit(t); json.dump(t, open('%s/schema-%s.json' % (sys.argv[1], name), 'w'))
PY
for n in unused-property unused-def anyOf-branch used-property; do
  python3 tools/validate-manifest.py --schema "$W/schema-$n.json" "$base" >/dev/null 2>"$W/schema-$n.err"; rc=$?
  [ $rc = 2 ] && echo "ok   an unsupported keyword ($n) stops the validator (exit 2)" || { echo "FAIL an unsupported keyword ($n): exit $rc, want 2"; fail=1; }
done
python3 tools/validate-manifest.py --schema schema/manifest.schema.json "$base" >/dev/null && echo "ok   control: the shipped schema uses only supported keywords" || { echo "FAIL control: the shipped schema is refused"; fail=1; }
exit $fail

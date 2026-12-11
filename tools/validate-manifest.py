#!/usr/bin/env python3
# SPDX-License-Identifier: CC0-1.0
"""validate-manifest.py [--schema FILE] MANIFEST...

Checks each manifest.json against schema/manifest.schema.json with a small JSON Schema validator (standard library only,
the subset of draft 2020-12 the schema uses). A keyword it does not know makes it stop (exit 2) instead of passing
silently. Exit 0 = every manifest is valid, 1 = at least one is not (each error printed with its JSON pointer).
When the "jsonschema" package is installed, tests/run.sh also checks the same files with it.
"""
import json
import os
import re
import sys

KNOWN = {'$schema', '$id', '$defs', 'title', 'description', 'type', 'const', 'enum', 'required', 'properties',
         'additionalProperties', 'items', 'minItems', 'maxItems', 'uniqueItems', 'pattern', 'anyOf', 'not', 'if', 'then',
         'else', '$ref'}
TYPES = {'object': lambda v: isinstance(v, dict), 'array': lambda v: isinstance(v, list),
         'string': lambda v: isinstance(v, str), 'null': lambda v: v is None, 'boolean': lambda v: isinstance(v, bool),
         'integer': lambda v: isinstance(v, int) and not isinstance(v, bool),
         'number': lambda v: isinstance(v, (int, float)) and not isinstance(v, bool)}


class SchemaError(Exception):
    pass


def _eq(a, b):
    """JSON equality: 1 == 1.0, but true != 1"""
    if isinstance(a, bool) or isinstance(b, bool):
        return type(a) is type(b) and a == b
    return a == b if not (isinstance(a, (list, dict)) or isinstance(b, (list, dict))) else json.dumps(a, sort_keys=True) == json.dumps(b, sort_keys=True)


def check_keywords(s, path=''):
    """Stop (SchemaError) at a keyword this validator does not know in ANY schema node, also in one that no manifest reaches"""
    if isinstance(s, list):
        for i, x in enumerate(s):
            check_keywords(x, '%s/%d' % (path, i))
        return
    if not isinstance(s, dict):
        return
    unknown = set(s) - KNOWN
    if unknown:
        raise SchemaError('unsupported keyword(s) %s at %s' % (sorted(unknown), path or '/'))
    for k, x in s.items():
        if k in ('properties', '$defs') and isinstance(x, dict):
            for name, sub in x.items():
                check_keywords(sub, '%s/%s/%s' % (path, k, name))
        elif k in ('items', 'additionalProperties', 'not', 'if', 'then', 'else', 'anyOf'):
            check_keywords(x, '%s/%s' % (path, k))


def validate(v, s, root, path='') -> list:
    if s is True:
        return []
    if s is False:
        return ['%s: not allowed' % (path or '/')]
    unknown = set(s) - KNOWN
    if unknown:
        raise SchemaError('unsupported keyword(s) %s at %s' % (sorted(unknown), path or '/'))
    errs = []
    at = path or '/'
    if '$ref' in s:
        ref = s['$ref']
        if not ref.startswith('#/'):
            raise SchemaError('only local $ref: %s' % ref)
        t = root
        for part in ref[2:].split('/'):
            t = t[part.replace('~1', '/').replace('~0', '~')]
        errs += validate(v, t, root, path)
    if 'type' in s:
        ts = s['type'] if isinstance(s['type'], list) else [s['type']]
        if not any(TYPES[t](v) for t in ts):
            return errs + ['%s: is %s, want %s' % (at, type(v).__name__, '/'.join(ts))]
    if 'const' in s and not _eq(v, s['const']):
        errs.append('%s: must be %s' % (at, json.dumps(s['const'])))
    if 'enum' in s and not any(_eq(v, x) for x in s['enum']):
        errs.append('%s: must be one of %s' % (at, json.dumps(s['enum'])))
    if isinstance(v, str) and 'pattern' in s and not re.search(s['pattern'], v):
        errs.append('%s: %s does not match %s' % (at, json.dumps(v), s['pattern']))
    if isinstance(v, dict):
        for k in s.get('required', []):
            if k not in v:
                errs.append('%s: %s is required' % (at, k))
        props = s.get('properties', {})
        for k, x in v.items():
            if k in props:
                errs += validate(x, props[k], root, '%s/%s' % (path, k))
            elif 'additionalProperties' in s:
                ap = s['additionalProperties']
                if ap is False:
                    errs.append('%s: %s is not a known field' % (at, k))
                else:
                    errs += validate(x, ap, root, '%s/%s' % (path, k))
    if isinstance(v, list):
        if 'minItems' in s and len(v) < s['minItems']:
            errs.append('%s: fewer than %d items' % (at, s['minItems']))
        if 'maxItems' in s and len(v) > s['maxItems']:
            errs.append('%s: more than %d items' % (at, s['maxItems']))
        if s.get('uniqueItems'):
            seen = [json.dumps(x, sort_keys=True) for x in v]
            if len(seen) != len(set(seen)):
                errs.append('%s: items are not unique' % at)
        if 'items' in s:
            for i, x in enumerate(v):
                errs += validate(x, s['items'], root, '%s/%d' % (path, i))
    if 'anyOf' in s and not any(not validate(v, x, root, path) for x in s['anyOf']):
        errs.append('%s: matches none of anyOf' % at)
    if 'not' in s and not validate(v, s['not'], root, path):
        errs.append('%s: matches what "not" forbids' % at)
    if 'if' in s:
        branch = 'then' if not validate(v, s['if'], root, path) else 'else'
        if branch in s:
            errs += validate(v, s[branch], root, path)
    return errs


def main(argv) -> int:
    schema = os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', 'schema', 'manifest.schema.json')
    if argv[:1] == ['--schema']:
        schema, argv = argv[1], argv[2:]
    if not argv:
        sys.stderr.write('usage: validate-manifest.py [--schema FILE] MANIFEST...\n')
        return 2
    with open(schema, 'rb') as fh:
        s = json.loads(fh.read().decode('utf-8'))
    try:
        check_keywords(s)
    except SchemaError as e:
        sys.stderr.write('validate-manifest.py: %s\n' % e)
        return 2
    rc = 0
    for f in argv:
        try:
            with open(f, 'rb') as fh:
                v = json.loads(fh.read().decode('utf-8'))
        except (OSError, ValueError) as e:
            print('FAIL %s: not readable JSON: %s' % (f, e))
            rc = 1
            continue
        try:
            errs = validate(v, s, s)
        except SchemaError as e:
            sys.stderr.write('validate-manifest.py: %s\n' % e)
            return 2
        if errs:
            rc = 1
            print('FAIL %s: %s' % (f, '; '.join(errs[:6])))
        else:
            print('ok   %s: valid against %s' % (f, os.path.relpath(schema)))
    return rc


if __name__ == '__main__':
    sys.exit(main(sys.argv[1:]))

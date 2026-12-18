#!/usr/bin/env python3
# SPDX-License-Identifier: CC0-1.0
"""capture.py OUT-DIR [--id NAME] [--root DIR] [--no-commands] [--smart] [--probe] [--keep-ids] [--from DIR]

Records the storage hardware of THIS Linux host into OUT-DIR in the format of this repository (manifest.json + files),
read-only, then anonymises it and verifies the result, failing closed (exit 3, nothing written). The same capture as
tools/capture.php, step for step, for hosts that have Python 3 and no PHP: on the same input both write the same bytes
(tests/capture-same-test.sh). What it records, what it replaces and what it refuses is described in tools/capture.php
and README.md; the options are the same. Python 3.6+, standard library only.

Short or generic LABELS (disk, cache, data ...) are replaced and searched for only where a label stands: the label / partlabel
values of lsblk.json, udev ID_FS_LABEL / ID_PART_ENTRY_NAME / MD_NAME / MD_DEVNAME lines, blkid LABEL / PART_ENTRY_NAME lines,
by-label / by-partlabel / md links; the same word elsewhere is a field name or value ("type": "disk"). File names and manifest entries are checked too; a JSON
report that does not decode is exit 3.

Content is handled as bytes and every pattern is a bytes pattern, as PHP's PCRE works on bytes; where PHP has a quirk
that changes the output (json_encode of floats and of empty arrays, array keys that are decimal numbers), it is
reproduced on purpose and marked "as PHP".
"""
import calendar
import glob as globmod
import hashlib
import json
import math
import os
import re
import subprocess
import sys
import time
import typing

WS = b' \t\n\r\0\x0b'          # PHP trim()


def err(msg: str) -> None:
    sys.stderr.write(msg)


def die(msg: str, rc: int) -> 'typing.NoReturn':
    err(msg)
    sys.exit(rc)


# ---------------------------------------------------------------------------------------------------------------------
# PHP semantics the output depends on

INT_KEY = re.compile(r'^(0|-?[1-9][0-9]*)\Z')


def php_key(k):
    """an array key as PHP stores it: a decimal integer string within int64 becomes an int"""
    if isinstance(k, str) and INT_KEY.match(k):
        i = int(k)
        if -2 ** 63 <= i < 2 ** 63:
            return i
    return k


def bkey_is_int(b: bytes) -> bool:
    """a bytes key that PHP would store as an int (it is then never === a string)"""
    if not re.match(rb'^(0|-?[1-9][0-9]*)\Z', b):
        return False
    return -2 ** 63 <= int(b) < 2 ** 63


class PArr(dict):
    """a PHP array from json_decode(..., true): ordered, keys normalised as PHP does"""


def _depth(v, d=0):
    if isinstance(v, PArr):
        if d + 1 > 512:
            return False
        return all(_depth(x, d + 1) for x in v.values())
    return True


def _has_surrogate(v):
    if isinstance(v, str):
        return any(0xd800 <= ord(c) <= 0xdfff for c in v)
    if isinstance(v, PArr):
        return any(_has_surrogate(k) or _has_surrogate(x) for k, x in v.items())
    return False


def _parse_int(s):
    i = int(s)
    return i if -2 ** 63 <= i < 2 ** 63 else float(s)   # as PHP: an integer out of range becomes a float


def _no_const(c):
    raise ValueError(c)


def json_decode(b: bytes):
    """json_decode($b, true): PArr for objects and lists, None on any error (as PHP returns null)"""
    try:
        s = b.decode('utf-8')
        v = json.loads(s, object_pairs_hook=lambda pairs: PArr((php_key(k), x) for k, x in pairs),
                       parse_int=_parse_int, parse_constant=_no_const)
    except (ValueError, UnicodeDecodeError, RecursionError):
        return None

    def conv(x):
        if isinstance(x, list):
            return PArr((i, conv(y)) for i, y in enumerate(x))
        if isinstance(x, PArr):
            for k in list(x.keys()):
                x[k] = conv(x[k])
        return x
    v = conv(v)
    if not _depth(v) or _has_surrogate(v):
        return None
    return v


def php_float(x: float) -> str:
    """json_encode of a float with serialize_precision -1 (shortest digits, %.17G-style switch to exponent)"""
    if x == 0:
        return '-0' if math.copysign(1, x) < 0 else '0'
    r = repr(abs(x))
    m = re.match(r'^(\d+)(?:\.(\d+))?(?:e([+-]\d+))?$', r)
    if m is None:
        raise ValueError(r)
    ip, fp, ex = m.group(1), m.group(2) or '', int(m.group(3) or 0)
    digits = (ip + fp).lstrip('0')
    lead = len(ip + fp) - len((ip + fp).lstrip('0'))
    decpt = len(ip) + ex - lead
    digits = digits.rstrip('0') or '0'
    sign = '-' if x < 0 else ''
    if decpt < -3 or decpt > 17:
        mant = digits[0] + '.' + (digits[1:] or '0')
        e = decpt - 1
        return '%s%se%s%d' % (sign, mant, '+' if e >= 0 else '-', abs(e))
    if decpt <= 0:
        return sign + '0.' + '0' * (-decpt) + digits
    if decpt >= len(digits):
        return sign + digits + '0' * (decpt - len(digits))
    return sign + digits[:decpt] + '.' + digits[decpt:]


def _json_str(s: str, slashes: bool = False, unicode: bool = False) -> str:
    out = []
    for c in s:
        o = ord(c)
        if c == '"':
            out.append('\\"')
        elif c == '\\':
            out.append('\\\\')
        elif c == '/' and slashes:
            out.append('\\/')
        elif c in '\b\f\n\r\t':
            out.append({'\b': '\\b', '\f': '\\f', '\n': '\\n', '\r': '\\r', '\t': '\\t'}[c])
        elif o < 0x20:
            out.append('\\u%04x' % o)
        elif o < 0x80:
            out.append(c)
        elif unicode and o not in (0x2028, 0x2029):
            out.append(c)
        elif o >= 0x10000:
            o -= 0x10000
            out.append('\\u%04x\\u%04x' % (0xd800 + (o >> 10), 0xdc00 + (o & 0x3ff)))
        else:
            out.append('\\u%04x' % o)
    return '"' + ''.join(out) + '"'


class EncodeError(ValueError):
    pass


def json_encode_pretty(v, ind: str = '') -> str:
    """json_encode($v, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) of PArr/dict/list/scalars; EncodeError where PHP
    returns false (INF/NAN, a string that is not UTF-8)"""
    if v is None:
        return 'null'
    if v is True:
        return 'true'
    if v is False:
        return 'false'
    if isinstance(v, int):
        return str(v)
    if isinstance(v, float):
        if math.isinf(v) or math.isnan(v):
            raise EncodeError('inf')
        return php_float(v)
    if isinstance(v, bytes):
        try:
            v = v.decode('utf-8')
        except UnicodeDecodeError:
            raise EncodeError('utf8')
    if isinstance(v, str):
        if _has_surrogate(v):
            raise EncodeError('utf8')
        return _json_str(v)
    if isinstance(v, (list, tuple)):
        v = PArr(enumerate(v))
    if isinstance(v, dict):
        if not v:
            return '[]'
        keys = list(v.keys())
        inner = ind + '    '
        if keys == list(range(len(keys))):
            return '[\n' + ',\n'.join(inner + json_encode_pretty(x, inner) for x in v.values()) + '\n' + ind + ']'
        return '{\n' + ',\n'.join(inner + _json_str(str(k)) + ': ' + json_encode_pretty(x, inner) for k, x in v.items()) \
            + '\n' + ind + '}'
    raise EncodeError(type(v).__name__)


def php_json_str(b: bytes, slashes_escaped: bool, unicode_escaped: bool) -> bytes:
    """substr(json_encode($b [flags]), 1, -1): b"" when PHP's json_encode refuses the value (not UTF-8)"""
    try:
        s = b.decode('utf-8')
    except UnicodeDecodeError:
        return b''
    return _json_str(s, slashes=slashes_escaped, unicode=not unicode_escaped)[1:-1].encode('utf-8')


def is_scalar(v) -> bool:
    return isinstance(v, (bool, int, float, str))


def php_str(v) -> bytes:
    """(string)$v"""
    if v is None or v is False:
        return b''
    if v is True:
        return b'1'
    if isinstance(v, int):
        return str(v).encode()
    if isinstance(v, float):
        if v == int(v) and abs(v) < 1e15:
            return str(int(v)).encode()
        return repr(v).encode()
    if isinstance(v, dict):
        return b'Array'
    return v.encode('utf-8', 'surrogatepass') if isinstance(v, str) else v


def php_intval(v) -> int:
    """(int)$v for the values a JSON document holds"""
    if v is None or v is False:
        return 0
    if v is True:
        return 1
    if isinstance(v, int):
        return v
    if isinstance(v, float):
        if math.isinf(v) or math.isnan(v):
            return 0
        i = int(v) % 2 ** 64
        return i - 2 ** 64 if i >= 2 ** 63 else i
    if isinstance(v, str):
        m = re.match(r'^[ \t\n\r\v\f]*([+-]?(\d+(\.\d*)?|\.\d+)([eE][+-]?\d+)?)', v)
        if not m:
            return 0
        if m.group(3) is not None or m.group(4) is not None or m.group(2).startswith('.'):
            return php_intval(float(m.group(1)))
        i = int(m.group(1))
        return max(-2 ** 63, min(2 ** 63 - 1, i))
    return 1 if v else 0


def php_hex(v, width: int = 0) -> bytes:
    """sprintf('%0<width>x', $v) / dechex((int)$v)"""
    return ('%0*x' % (width, php_intval(v) % 2 ** 64)).encode()


def isset(a, *keys) -> bool:
    return isinstance(a, dict) and all(a.get(k) is not None for k in keys)


def ksort_key(k):
    """PHP 8 ksort order for string keys (numeric ones compare as numbers)"""
    return (0, int(k), '') if isinstance(k, str) and INT_KEY.match(k) and -2 ** 63 <= int(k) < 2 ** 63 else (1, 0, os.fsencode(k))


def php_ksort(d: dict) -> list:
    import functools

    def cmp(a, b):
        ia, ib = ksort_key(a), ksort_key(b)
        if ia[0] == 0 and ib[0] == 0:
            return (ia[1] > ib[1]) - (ia[1] < ib[1])
        sa = str(ia[1]).encode() if ia[0] == 0 else ia[2]
        sb = str(ib[1]).encode() if ib[0] == 0 else ib[2]
        return (sa > sb) - (sa < sb)
    return sorted(d.keys(), key=functools.cmp_to_key(cmp))


def fread(p: str, n: int = -1):
    """@file_get_contents: bytes, or None on any error"""
    try:
        with open(p, 'rb') as fh:
            return fh.read() if n < 0 else fh.read(n)
    except (OSError, ValueError):
        return None


def realpath(p: str):
    return os.path.realpath(p) if os.path.exists(p) else None


def scandir(p: str) -> list:
    try:
        return sorted((x for x in os.listdir(p)), key=os.fsencode)
    except OSError:
        return []


def glob(pattern: str, onlydir: bool = False) -> list:
    r = sorted(globmod.glob(pattern), key=os.fsencode)
    return [x for x in r if os.path.isdir(x)] if onlydir else r


def fs(b: bytes) -> str:
    return os.fsdecode(b)


def fb(s: str) -> bytes:
    return os.fsencode(s)


# ---------------------------------------------------------------------------------------------------------------------
# options

def main(argv: list) -> int:
    o = {'id': None, 'root': '', 'from': '', 'cmd': True, 'smart': False, 'probe': False, 'anon': True}
    out = None
    i = 0
    while i < len(argv):
        a = argv[i]
        if a in ('--id', '--root', '--from'):
            # the operand of an option that needs one: missing or empty is a usage error (an empty --root would silently capture the live host)
            if i + 1 >= len(argv) or argv[i + 1] == '':
                die('%s needs an operand\n' % a, 2)
            i += 1
        if a == '--id':
            o['id'] = argv[i]
        elif a == '--root':
            o['root'] = argv[i].rstrip('/')
        elif a == '--no-commands':
            o['cmd'] = False
        elif a == '--smart':
            o['smart'] = True
        elif a == '--probe':
            o['probe'] = True
        elif a == '--keep-ids':
            o['anon'] = False
        elif a == '--from':
            o['from'] = argv[i].rstrip('/')
            o['cmd'] = False
        elif out is None and a != '' and a[0] != '-':
            out = a
        else:
            die('unknown argument %s\n' % a, 2)
        i += 1
    if out is None:
        die('usage: capture.py OUT-DIR [--id NAME] [--root DIR] [--no-commands] [--smart] [--probe] [--keep-ids] [--from DIR]\n', 2)
    if o['id'] is not None and not re.match(r'^[A-Za-z0-9_.-]{1,64}$', o['id']):
        die('--id: letters, digits, ".", "_" and "-" only\n', 2)
    if os.path.exists(out) or os.path.islink(out):
        die('%s exists; give a new directory\n' % out, 2)
    if o['root'] != '':
        rr = realpath(o['root'])
        if rr is None:
            die('no directory %s\n' % o['root'], 2)
        o['root'] = rr.rstrip('/')
    return capture(o, out)


# ---------------------------------------------------------------------------------------------------------------------
# sysfs records

# attributes never recorded: binary or large (config space, ROMs), volatile (power, statistics), or identifying
CAP_SKIP = re.compile(
    r'^(config|rom|resource\d*(_wc)?|vpd|vpd_pg\w+|inquiry|wwid|uevent|subsystem|remove|rescan|reset|power(/.*)?|trace/.*|integrity/.*|mq/.*|stat|inflight|'
    r'msi_irqs/.*|label|product_serial|product_uuid|nguid|eui|uuid|hostnqn|hostid|subsysnqn|sas_address|wwn|port_name|node_name|board_serial|chassis_serial|board_asset_tag|chassis_asset_tag|modalias|unique_id|'
    r'queue/(iosched|iostats|wbt_lat_usec|io_poll\w*)|holders/.*|slaves/.*|bdi/.*|events\w*|ext_range|range|capability|hidden|cid|fua|io_\w+)$', re.ASCII)
CAP_DEPTH = 2


def cap_attrs(d: str, pre: str = '', depth: int = 0):
    a, lk = {}, {}
    for e in scandir(d):
        p = d + '/' + e
        nm = pre + e
        if os.path.islink(p):
            if e in ('driver', 'device') or re.match(r'^(holders|slaves)/', nm):
                lk[nm] = os.readlink(p)
            continue
        if os.path.isdir(p):
            if e in ('holders', 'slaves'):
                for h in scandir(p):
                    if h[0] != '.' and os.path.islink(p + '/' + h):
                        lk[nm + '/' + h] = os.readlink(p + '/' + h)
                continue
            if depth >= CAP_DEPTH or os.path.exists(p + '/uevent'):
                continue
            sa, sl = cap_attrs(p, nm + '/', depth + 1)
            for k, v in sa.items():
                a.setdefault(k, v)
            for k, v in sl.items():
                lk.setdefault(k, v)
            continue
        if CAP_SKIP.match(nm) or not os.access(p, os.R_OK):
            continue
        v = fread(p, 4096)
        if v is None:
            continue
        a[nm] = v
    return a, lk


def cap_uevent(d: str) -> dict:
    e = {}
    for line in (fread(d + '/uevent') or b'').split(b'\n'):
        if b'=' in line:
            k, v = line.split(b'=', 1)
            e[fs(k)] = v
    try:
        sub = os.readlink(d + '/subsystem')
        e2 = {'SUBSYSTEM': fb(os.path.basename(sub))}
        for k, v in e.items():
            if k != 'SUBSYSTEM':
                e2[k] = v
        e = e2
    except OSError:
        pass
    return e


def cap_udev(R: str, devnum: str) -> dict:
    e = {}
    for line in (fread('%s/run/udev/data/b%s' % (R, devnum)) or b'').split(b'\n'):
        if line.startswith(b'E:') and b'=' in line:
            k, v = line[2:].split(b'=', 1)
            e[fs(k)] = v
    return e


def run(argv: list):
    """(stdout when the command exited 0 else None, b"rc=N stderr", the exit status, its stdout)"""
    try:
        p = subprocess.run(argv, stdin=subprocess.DEVNULL, stdout=subprocess.PIPE, stderr=subprocess.PIPE)
    except OSError:
        return None, b'cannot start', -1, b''
    return (p.stdout if p.returncode == 0 else None), b'rc=%d ' % p.returncode + p.stderr.strip(WS), p.returncode, p.stdout


# ---------------------------------------------------------------------------------------------------------------------

def capture(o: dict, out: str) -> int:
    R = o['root']
    S = R + '/sys'
    devs = {}

    def record(real: str) -> None:
        p = real[len(S):]
        if p in devs or not p.startswith('/devices/'):
            return
        a, lk = cap_attrs(real)
        e = cap_uevent(real)
        d = {'E': e, 'A': a, 'L': lk, 'N': None, 'S': []}
        if 'DEVNAME' in e:
            d['N'] = re.sub(rb'^/dev/', b'', e['DEVNAME'], count=1)
            if 'dev' in a:
                for k, v in cap_udev(R, fs(a['dev'].strip(WS))).items():
                    d['E'].setdefault(k, v)
            for s in d['E'].get('DEVLINKS', b'').split(b' '):
                if s.startswith(b'/dev/'):
                    d['S'].append(s[5:])
        devs[p] = d

    def ancestors(real: str) -> None:
        d = real
        while len(d) > len(S + '/devices'):
            if os.path.exists(d + '/uevent') and os.path.islink(d + '/subsystem'):
                record(d)
            d = os.path.dirname(d)

    ctls = {}
    for b in scandir(S + '/block'):
        if b[0] == '.':
            continue
        real = realpath(S + '/block/' + b)
        if real is None:
            continue
        ancestors(real)
        for part in glob(globmod.escape(real) + '/' + globmod.escape(b) + '*', onlydir=True):
            record(part)
        m = re.match(r'^(.*?/[0-9a-f]{4}:[0-9a-f]{2}:[0-9a-f]{2}\.[0-7])/ata\d+/', real)
        if m:
            ctls[m.group(1)] = True
    for c in ctls:   # every port of a recorded AHCI controller, also the empty ones
        ce = globmod.escape(c)
        for x in glob(ce + '/ata*/ata_port/ata*') + glob(ce + '/ata*/link*/ata_link/link*') + glob(ce + '/ata*/host*/scsi_host/host*'):
            record(x)
    for pd in scandir(S + '/bus/pci/devices'):   # every storage controller (PCI class 01), also one with no drive
        x = realpath(S + '/bus/pci/devices/' + pd)
        if x and (fread(x + '/class') or b'').strip(WS).startswith(b'0x01'):
            ancestors(x)
    for p in list(devs.keys()):
        if devs[p]['E'].get('DEVTYPE') == b'scsi_host':
            for x in glob(globmod.escape(S + p) + '/scsi_host/host*'):
                record(x)
    x = realpath(S + '/class/dmi/id')
    if x:
        record(x)

    devs = {k: devs[k] for k in sorted(devs, key=os.fsencode)}
    um = b''
    for p, d in devs.items():
        um += (b'' if um == b'' else b'\n') + b'P: ' + fb(p) + b'\n'
        if d['N'] is not None:
            um += b'N: ' + d['N'] + b'\n'
        for s in d['S']:
            um += b'S: ' + s + b'\n'
        for k, v in d['E'].items():
            um += b'E: ' + fb(k) + b'=' + v + b'\n'
        for k in php_ksort(d['A']):
            v = d['A'][k]
            try:
                v.decode('utf-8')
                text = b'\0' not in v
            except UnicodeDecodeError:
                text = False
            um += (b'A: ' + fb(k) + b'=' + v.replace(b'\\', b'\\\\').replace(b'\n', b'\\n') + b'\n') if text \
                else (b'H: ' + fb(k) + b'=' + v.hex().encode() + b'\n')
        for k in php_ksort(d['L']):
            um += b'L: ' + fb(k) + b'=' + fb(d['L'][k]) + b'\n'

    files = {'sysfs.umockdev': [um, {'kind': 'umockdev', 'layer': 'hardware', 'command': 'tools/capture.php or tools/capture.py (umockdev-record format)'}]}
    warn = []
    if o['cmd']:
        for f, kind, argv in [('lsblk.json', 'lsblk', ['lsblk', '--json', '--output-all', '--bytes']), ('lspci.txt', 'lspci', ['lspci', '-nn', '-vmm', '-D'])]:
            t, e, _, _ = run(argv)
            if t is None:
                warn.append(' '.join(argv).encode() + b': ' + e)
                continue
            files[f] = [t, {'kind': kind, 'layer': 'hardware', 'command': ' '.join(argv)}]
        if o['smart']:
            for b in scandir(S + '/block'):
                if not re.match(r'^(sd[a-z]+|nvme\d+n\d+)$', b):
                    continue
                # smartctl's exit status is a bit mask (smartctl(8), EXIT STATUS): bit 0 = command line did not parse, bit 1 = device open failed,
                # no IDENTIFY data, or low-power mode (-n standby); bits 3-7 only report the drive's health (failing, prefail, error logs). A
                # report with valid JSON and none of bits 0-1 is kept; bit 2 (a SMART command failed) is kept with a warning.
                _, e, rc, t = run(['smartctl', '--json=o', '-x', '-n', 'standby', '/dev/' + b])
                if not isinstance(json_decode(t), PArr) or rc & 3:
                    warn.append(b'smartctl /dev/' + fb(b) + b': ' + e + b' (exit status bit 0 = command line, bit 1 = could not open or no identify data: run as root, or the drive is in standby and was skipped on purpose)')
                    continue
                if rc & 4:
                    warn.append(b'smartctl /dev/' + fb(b) + b': ' + e + b' (exit status bit 2: a SMART command failed, the report may be incomplete)')
                files['smartctl/%s.json' % b] = [t, {'kind': 'smartctl', 'layer': 'hardware', 'device': b, 'command': 'smartctl --json=o -x -n standby /dev/' + b}]
        for c in scandir(S + '/class/nvme'):
            if not re.match(r'^nvme\d+$', c):
                continue
            t, e, _, _ = run(['nvme', 'id-ctrl', '-o', 'json', '/dev/' + c])
            if t is None:
                warn.append(b'nvme id-ctrl /dev/' + fb(c) + b': ' + e)
                continue
            files['nvme/%s.id-ctrl.json' % c] = [t, {'kind': 'nvme-id-ctrl', 'layer': 'hardware', 'device': c, 'command': 'nvme id-ctrl -o json /dev/' + c}]
        t, e, _, _ = run(['dmidecode', '-t', '0', '-t', '1', '-t', '2'])
        if t is not None:
            files['dmidecode.txt'] = [t, {'kind': 'dmidecode', 'layer': 'hardware', 'command': 'dmidecode -t 0 -t 1 -t 2'}]
        else:
            warn.append(b'dmidecode: ' + e)
        if o['probe']:
            nodes = ['/dev/' + fs(d['N']) for d in devs.values() if d['N'] is not None and re.match(rb'^(sd|nvme)', d['N'])]
            # one call per node: blkid -p stops at the first device without a signature (exit status 2) and the records before it go with it
            t = b''
            for n in nodes:
                _, e, rc, so = run(['blkid', '-p', '-o', 'export', n])
                if rc == 0:
                    t += so
                elif rc != 2:
                    warn.append(b'blkid ' + fb(n) + b': ' + e)
            if t != b'':
                files['blkid.export'] = [t, {'kind': 'blkid', 'layer': 'hardware', 'command': 'blkid -p -o export <node>'}]
            else:
                warn.append(b'blkid: no device with a signature')
    F = o['from']
    if F != '':
        for f, kind in [('lsblk.json', 'lsblk'), ('lspci.txt', 'lspci'), ('blkid.export', 'blkid')]:
            if os.path.isfile(F + '/' + f):
                files[f] = [fread(F + '/' + f) or b'', {'kind': kind, 'layer': 'hardware', 'command': 'from ' + f}]
        for f in glob(globmod.escape(F) + '/smartctl/*.json'):
            bn = os.path.basename(f)
            if re.match(r'^[A-Za-z0-9_.:-]+$', bn):
                files['smartctl/' + bn] = [fread(f) or b'', {'kind': 'smartctl', 'layer': 'hardware', 'device': bn[:-5] if bn.endswith('.json') else bn, 'command': 'from smartctl/' + bn}]
        for f in glob(globmod.escape(F) + '/nvme/*.id-ctrl.json'):
            bn = os.path.basename(f)
            if re.match(r'^[A-Za-z0-9_.:-]+$', bn):
                files['nvme/' + bn] = [fread(f) or b'', {'kind': 'nvme-id-ctrl', 'layer': 'hardware', 'device': bn[:-len('.id-ctrl.json')], 'command': 'from nvme/' + bn}]
        if os.path.isfile(F + '/dmidecode.txt'):
            files['dmidecode.txt'] = [fread(F + '/dmidecode.txt') or b'', {'kind': 'dmidecode', 'layer': 'hardware', 'command': 'from dmidecode.txt'}]
    # platform layers: files of one NAS system, under platforms/<name>/ (Unraid's emhttpd state files)
    for f in ('disks.ini', 'devs.ini'):
        p = '%s/var/local/emhttp/%s' % (R, f)
        if os.access(p, os.R_OK):
            files['platforms/unraid/' + f] = [fread(p) or b'', {'kind': 'unraid-state', 'layer': 'unraid-state', 'platform': 'unraid', 'mount': '/var/local/emhttp/' + f, 'command': 'copy of /var/local/emhttp/' + f}]
    for f in glob(globmod.escape(R + '/var/local/emhttp/smart') + '/*'):
        bn = os.path.basename(f)
        if os.path.isfile(f) and re.match(r'^[A-Za-z0-9_.-]+$', bn):
            files['platforms/unraid/smart/' + bn] = [fread(f) or b'', {'kind': 'unraid-smart', 'layer': 'unraid-state', 'platform': 'unraid', 'mount': '/var/local/emhttp/smart/' + bn, 'command': 'copy of /var/local/emhttp/smart/' + bn}]

    # ---- anonymisation (see tools/capture.php for the description of each step) ----
    secrets = {}   # key => {'v': bytes, 'shape': 'hex'|'text', 'kind': str, 'h': bytes, 'like': bytes}

    def hex_of(v: bytes):
        x = v.strip(WS).lower()
        x = re.sub(rb'^(0x|naa\.|eui\.|wwn-0x|wwn-)', b'', x, count=1)
        x = re.sub(rb'[\s:\-]', b'', x)
        return x if re.match(rb'^[0-9a-f]{8,32}$', x) and not re.match(rb'^0+$', x) else None

    JUNK = re.compile(rb'^(0+|none|null|n/a|unknown|default string|to be filled by o\.e\.m\.|unraid|not specified|not settable|not present|not applicable|(system|base board|chassis) serial number|0123456789|123456789)$', re.I)

    def add(v, kind: str, text: bool = False, like=None, md: bool = False) -> None:
        v = php_str(v).strip(WS)
        # a serial may be as short as three characters (shorter ones are not identifying); other values need four
        if len(v) < (3 if kind == 'serial' else 4) or JUNK.match(v):
            return
        h = None if text else hex_of(v)
        # one byte repeated (01-01-01-01-01-01-01-01, ff...ff): a vendor's fill value, not identifying
        if h is not None and re.match(rb'^([0-9a-f]{2})\1+$', h):
            return
        if h is not None:
            secrets[b'h:' + h] = {'v': v, 'shape': 'hex', 'kind': kind, 'h': h}
        else:
            k = b't:' + v.lower()
            s = {'v': v, 'shape': 'text', 'kind': kind}
            if like is not None:
                s['like'] = like
            # an md array name "<host>:<name>" (the host that CREATED the array); once seen as one, it stays one
            if md or secrets.get(k, {}).get('md'):
                s['md'] = True
            secrets[k] = s

    def add_all_hex(s: bytes, kind: str) -> None:
        for m in re.finditer(rb'[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}|(?<![0-9a-z])(?:0x)?[0-9a-f]{12,32}(?![0-9a-z])', s, re.I):
            add(m.group(0), kind)

    ID_ATTRS = [('serial', 'serial'), ('wwid', 'wwn'), ('wwn', 'wwn'), ('sas_address', 'wwn'), ('port_name', 'wwn'), ('node_name', 'wwn'),
                ('nguid', 'wwn'), ('eui', 'wwn'), ('uuid', 'uuid'), ('hostid', 'nvme'), ('hostnqn', 'nvme'), ('subsysnqn', 'nvme'), ('dm/uuid', 'uuid'),
                ('vpd_pg80', 'serial'), ('serial_number', 'serial')]   # serial_number: PCI Device Serial Number capability, "ab-cd-..." (root only)
    for p, d in devs.items():
        for a, kind in ID_ATTRS:
            v = d['A'].get(a)
            if v is None:
                v = fread(S + p + '/' + a, 4096)
            if v is None or v.strip(WS) == b'':
                continue
            v = v.strip(WS)
            if a == 'serial':
                # a USB root hub's serial is its host controller's name (kernel rh_string(): hcd->self.bus_name), its parent here
                if v != os.fsencode(os.path.basename(os.path.dirname(p))):
                    add(v, 'serial', True)
                continue
            if a == 'serial_number':
                add(v, 'serial')
                continue
            if a == 'vpd_pg80':
                raw = d['A'].get(a)
                if raw is None:
                    raw = fread(S + p + '/' + a, 4096) or b''
                if len(raw) > 4 and raw[1] == 0x80:
                    ln = int.from_bytes(raw[2:4], 'big')
                    add(raw[4:4 + ln].strip(b' \0'), 'serial', True)
                continue
            if a == 'wwid' and v.lower().startswith(b't10.'):
                add_all_hex(v, kind)
                continue
            if a in ('hostnqn', 'subsysnqn', 'dm/uuid'):
                add_all_hex(v, kind)
                continue
            if a in ('eui', 'nguid'):
                add(v.replace(b' ', b''), kind)
                continue
            add(v, kind)

    def udev_decode(v: bytes) -> bytes:
        return re.sub(rb'\\x([0-9a-f]{2})', lambda m: bytes([int(m.group(1), 16)]), v, flags=re.I)

    for d in devs.values():
        for k, v in d['E'].items():
            # the file system label of an md member is the array's name, "<host>:<name>" (mdadm(8), --homehost)
            md = d['E'].get('ID_FS_TYPE') == b'linux_raid_member' and k.startswith('ID_FS_LABEL')
            if re.match(r'^ID_(FS_LABEL|PART_ENTRY_NAME)$', k) and d['E'].get(k + '_ENC') is not None:
                add(v, 'label', True, udev_decode(d['E'][k + '_ENC']), md)
                continue
            if re.search(r'_ENC$', k):
                v = udev_decode(v)
            if re.match(r'^ID_(SERIAL_SHORT|SCSI_SERIAL|NVME_SERIAL)$', k):
                add(v, 'serial', True)
            elif re.match(r'^ID_(WWN|WWN_WITH_EXTENSION|WWN_VENDOR_EXTENSION|SAS_ADDRESS|NVME_EUI64|NVME_NGUID)$', k):
                add(v, 'wwn')
            elif re.match(r'^(ID_(FS_UUID|FS_UUID_ENC|FS_UUID_SUB|FS_UUID_SUB_ENC|PART_TABLE_UUID|PART_ENTRY_UUID|NVME_UUID)|MD_UUID|MD_DEV_UUID)$', k):
                add(v, 'uuid')
            elif re.match(r'^ID_(FS_LABEL|FS_LABEL_ENC|PART_ENTRY_NAME|PART_ENTRY_NAME_ENC)$', k):
                add(v, 'label', True, None, md)
            elif re.match(r'^MD_(NAME|DEVNAME)$', k):   # md arrays and members: labels, an md name where they hold a host part
                add(v, 'label', True, None, b':' in v)
            elif re.match(r'^(ID_PATH|ID_PATH_TAG)$', k):
                for m in re.finditer(rb'(?:sas|fc|wwn)-(?:0x)?([0-9a-f]{12,16})', v, re.I):
                    add(m.group(1), 'wwn')

    def walk(lst) -> None:
        if not isinstance(lst, PArr):
            return
        for b in lst.values():
            if not isinstance(b, PArr):
                continue
            if isset(b, 'serial'):
                add(b['serial'], 'serial', True)
            if isset(b, 'wwn'):
                add(b['wwn'], 'wwn')
            for k in ('uuid', 'ptuuid', 'partuuid'):
                if isset(b, k):
                    add(b[k], 'uuid')
            for k in ('label', 'partlabel'):
                if isset(b, k):
                    add(b[k], 'label', True, None, k == 'label' and php_str(b.get('fstype')) == b'linux_raid_member')
            for k in ('id', 'id-link'):
                if isset(b, k):
                    add_all_hex(php_str(b[k]), 'wwn')
            walk(b.get('children'))
    lj = json_decode(files['lsblk.json'][0]) if 'lsblk.json' in files else None
    walk(lj.get('blockdevices') if isinstance(lj, PArr) else None)
    # one record per device, separated by a blank line; its LABEL comes before its TYPE
    for rec in re.split(rb'\n\s*\n', files['blkid.export'][0] if 'blkid.export' in files else b''):
        rmd = re.search(rb'^TYPE=linux_raid_member$', rec, re.M) is not None
        for line in rec.split(b'\n'):
            m = re.match(rb'^([A-Z_]+)=(.*)$', line)
            if not m:
                continue
            if re.match(rb'^(UUID|UUID_SUB|PTUUID|PART_ENTRY_UUID)$', m.group(1)):
                add(m.group(2), 'uuid')
            elif re.match(rb'^(LABEL|LABEL_FATBOOT|PART_ENTRY_NAME)$', m.group(1)):
                add(re.sub(rb'\\(.)', rb'\1', m.group(2), flags=re.S), 'label', True, None, m.group(1) == b'LABEL' and rmd)

    SMART_RES = [(rb'Serial [Nn]umber:\s*(\S+)', 0, 'serial', True), (rb'LU WWN Device Id:\s*([0-9a-f]+ [0-9a-f]+ [0-9a-f]+)', re.I, 'wwn', False),
                 (rb'Logical Unit id:\s*(\S+)', re.I, 'wwn', False), (rb'IEEE EUI-64:\s*([0-9a-f]+ [0-9a-f]+)', re.I, 'wwn', False), (rb'NGUID:\s*(\S+)', re.I, 'wwn', False),
                 (rb'SAS address\s*=\s*(\S+)', re.I, 'wwn', False), (rb'WWN:\s*(\S+)', re.I, 'wwn', False)]

    def smart_text(t: bytes) -> None:
        for rx, fl, kind, text in SMART_RES:
            for m in re.finditer(rx, t, fl):
                add(m.group(1), kind, text)

    def smart_json(j, addf) -> None:
        if not isinstance(j, PArr):
            return
        for k, v in j.items():
            if k == 'serial_number' and is_scalar(v):
                addf(php_str(v), 'serial', True)
            elif k == 'wwn' and isset(v, 'naa', 'oui', 'id'):
                addf(php_hex(v['naa']) + php_hex(v['oui'], 6) + php_hex(v['id'], 9), 'wwn')
            elif k == 'eui64' and isset(v, 'oui', 'ext_id'):
                addf(php_hex(v['oui'], 6) + php_hex(v['ext_id'], 10), 'wwn')
            elif is_scalar(v) and re.match(rb'^(logical_unit_id|nguid|.*sas_address.*)$', php_str(k)):
                addf(php_str(v), 'wwn')
            elif isinstance(v, PArr):
                smart_json(v, addf)

    def nvme_json(j) -> None:
        if not isinstance(j, PArr):
            return
        for k, v in j.items():
            if isinstance(v, PArr):
                nvme_json(v)
                continue
            if not isinstance(v, str):
                continue
            ks = php_str(k)
            if re.match(rb'^(sn|serial.*)$', ks, re.I):
                add(v, 'serial', True)
            elif re.search(rb'nqn', ks, re.I):
                add_all_hex(php_str(v), 'nvme')
            elif re.search(rb'(uuid|guid|eui)', ks, re.I):
                add(v, 'wwn')

    def dmi_text(t: bytes) -> None:
        for m in re.finditer(rb'^\s*(Serial Number|UUID|Asset Tag):[ \t]*(.*)$', t, re.M):
            add(m.group(2), 'uuid' if m.group(1) == b'UUID' else 'dmi', m.group(1) != b'UUID')

    undecodable = []
    for f, (t, e) in files.items():
        kind = e.get('kind', '')
        # a JSON report that does not decode (cut off, or text under a .json name) cannot be searched for identifiers: it is never copied
        if kind in ('nvme-id-ctrl', 'smartctl', 'lsblk') and not isinstance(json_decode(t), PArr):
            undecodable.append(f)
            continue
        if kind == 'nvme-id-ctrl':
            nvme_json(json_decode(t))
        if kind == 'dmidecode':
            dmi_text(t)
        if kind == 'smartctl':
            j = json_decode(t)
            smart_json(j, add)
            so = j.get('smartctl') if isinstance(j, PArr) else None
            so = so.get('output') if isinstance(so, PArr) else None
            smart_text(b'\n'.join(php_str(x) for x in so.values() if isinstance(x, str)) if isinstance(so, PArr) else b'')
        if kind == 'unraid-smart':
            smart_text(t)
        if kind == 'unraid-state':
            for line in t.split(b'\n'):
                m = re.match(rb'^id="(.+)_([^_"]+)"$', line)
                if m:
                    add(m.group(2), 'serial', True)
    if undecodable and o['anon']:
        die('not readable as JSON, so no identifier in it can be found; nothing written:\n  ' + '\n  '.join(undecodable) + '\n', 3)
    host = (fread(R + '/proc/sys/kernel/hostname') or b'').strip(WS)
    if host in (b'', b'0'):   # as PHP's ?: ("0" is false there)
        host = fb(os.uname().nodename) if R == '' else b''
    # a system's default name is not an identifier (Unraid "Tower", TrueNAS "truenas", OpenMediaVault, Proxmox "pve")
    if host != b'' and host.lower() not in (b'tower', b'localhost', b'truenas', b'openmediavault', b'pve'):
        add(host, 'hostname', True)

    # 1b. stand-ins and the forms of each hex identifier
    skip = [x for x in os.environ.get('HWFX_CAPTURE_SKIP_REDACT', '').split(',') if x != '']

    def forms(h: bytes) -> list:
        pairs = [h[i:i + 2] for i in range(0, len(h), 2)]
        f = [h, b'0x' + h, b':'.join(pairs), b' '.join(pairs), b'-'.join(pairs)]
        if len(h) == 16:
            f += [h[0:1] + b' ' + h[1:7] + b' ' + h[7:], h[0:6] + b' ' + h[6:]]
        if len(h) == 32:   # UUID; mdadm's 8:8:8:8
            f += [h[0:8] + b'-' + h[8:12] + b'-' + h[12:16] + b'-' + h[16:20] + b'-' + h[20:], b':'.join(h[i:i + 8] for i in range(0, 32, 8))]
        if len(h) == 8:
            f.append(h[0:4] + b'-' + h[4:])
        al = []
        for x in f:
            al += [x, x.upper()]
            if x.startswith(b'0x'):
                al.append(b'0x' + x[2:].upper())
        return al

    hex_map, text_map, stand_in, exceptions = {}, {}, {}, {}

    def text_forms(v: bytes) -> list:
        ua, uw = b'', b''
        for c in v:
            cb = bytes([c])
            ua += cb if re.match(rb'[A-Za-z0-9]', cb) else b'\\x%02x' % c
            uw += b'\\x%02x' % c if re.match(rb'[\s/\\]', cb) else cb
        bs = b''.join(b'\\' + bytes([c]) if c in b' \\"\'$`' else bytes([c]) for c in v)
        return [v, ua, uw, re.sub(rb'\s', b'_', v), bs, php_json_str(v, True, True), php_json_str(v, False, False), v.hex().encode()]

    GENERIC = [b'cache', b'tank', b'data', b'disk', b'pool', b'boot', b'backup', b'media', b'flash', b'array', b'parity', b'nvme', b'ssd', b'hdd', b'unraid', b'storage', b'system']

    def norm_text(v: bytes) -> bytes:
        return re.sub(rb'[\s:.\-_\\]', b'', v).lower()
    models = []
    for d in devs.values():
        for a in ('product_name', 'product_version', 'product_family', 'board_name', 'sys_vendor', 'model'):
            if a in d['A']:
                models.append(norm_text(d['A'][a]))

    def alnum(v: bytes) -> bytes:
        return re.sub(rb'[^A-Za-z0-9]', b'', v).lower()

    def char_len(v: bytes) -> int:
        x = re.sub(rb'[\x00-\x2f\x3a-\x40\x5b-\x60\x7b-\x7f]', b'', v)
        return len(re.findall(rb'[\x00-\x7f\xc0-\xff]', x))

    def is_exception(v: bytes) -> bool:
        n = norm_text(v)
        if char_len(v) < 6 or v.lower() in GENERIC:
            return True
        return any(m != b'' and n in m for m in models)

    def text_stand_in(s):   # the placeholder host, "label" + 6 hex, or "EX" + hex of about its length
        seed = hashlib.sha256(b'hwfx|' + s['kind'].encode() + b'|' + s.get('like', s['v']).lower()).hexdigest().encode()
        return b'host-example' if s['kind'] == 'hostname' else (b'label' + seed[:6] if s['kind'] == 'label' else b'EX' + seed[:max(4, min(12, len(s['v']) - 2))].upper())

    for key, s in secrets.items():
        if s['kind'] in skip:
            continue
        seed = hashlib.sha256(b'hwfx|' + s['kind'].encode() + b'|' + s.get('like', s['v']).lower()).hexdigest().encode()
        if s['shape'] == 'hex':
            h = s['h']
            n = (seed * 2)[:len(h)]
            if s['kind'] == 'wwn' and len(h) == 16:
                n = h[0:1] + b'000000' + n[7:]
            stand_in[h] = n
            fh, fn = forms(h), forms(n)
            for i, x in enumerate(fh):
                hex_map[x] = fn[i]
        else:
            sv = text_stand_in(s)
            # an md array name "<host>:<name>": the host part becomes the stand-in host; the name part is kept, unless the name is an
            # identifier of its own (a label, a partition name, an assembled array's MD_DEVNAME): then it is that one's stand-in
            if s.get('md') and s['v'].find(b':') > 0:
                name = s['v'][s['v'].find(b':') + 1:]
                ns = secrets.get(b't:' + name.lower())
                sv = b'host-example:' + (text_stand_in(ns) if ns is not None and not ns.get('md') and ns['kind'] not in skip else name)
            tf, tsv = text_forms(s['v']), text_forms(sv)
            for i, form in enumerate(tf):
                if form != b'' and (i == 0 or 'encodings' not in skip):
                    text_map[form] = tsv[i]
            if is_exception(s['v']) or 'token-only' in skip:
                exceptions[s['v']] = s['kind']
    by_len = lambda kv: -len(kv[0])   # noqa: E731 - stable, longest first (PHP 8 sorts are stable)
    hex_map = dict(sorted(hex_map.items(), key=by_len))
    text_sub, text_tok, text_tok_l = {}, {}, {}
    for frm, to in text_map.items():
        # as PHP: a key of decimal digits is an int there, and in_array(..., true) never finds it among strings; the last exception that has the form decides
        v = None
        if not bkey_is_int(frm):
            for x in exceptions:
                if frm in text_forms(x):
                    v = x
        (text_sub if v is None else text_tok_l if exceptions[v] == 'label' else text_tok)[frm] = to
    text_sub = dict(sorted(text_sub.items(), key=by_len))
    text_tok = dict(sorted(text_tok.items(), key=by_len))
    text_tok_l = dict(sorted(text_tok_l.items(), key=by_len))
    text_re = re.compile(b'(' + b'|'.join(re.escape(x) for x in text_sub) + b')', re.I) if text_sub else None
    tok_re = re.compile(rb'(?<![A-Za-z0-9])(' + b'|'.join(re.escape(x) for x in text_tok) + rb')(?![A-Za-z0-9])', re.I) if text_tok else None
    tok_re_l = re.compile(rb'(?<![A-Za-z0-9])(' + b'|'.join(re.escape(x) for x in text_tok_l) + rb')(?![A-Za-z0-9])', re.I) if text_tok_l else None
    text_sub_lc = {k.lower(): v for k, v in text_sub.items()}
    text_tok_lc = {k.lower(): v for k, v in text_tok.items()}
    text_tok_l_lc = {k.lower(): v for k, v in text_tok_l.items()}
    # A short or generic LABEL ("disk", "label", "cache") is replaced, and searched for, only where a label stands: the value of a
    # label or partlabel field of lsblk's JSON, udev's ID_FS_LABEL / ID_PART_ENTRY_NAME lines (and their _ENC forms) and MD_NAME /
    # MD_DEVNAME lines, blkid's LABEL / LABEL_FATBOOT / PART_ENTRY_NAME lines, the by-label / by-partlabel device links and the md links
    # (/dev/md/<name>, by-id/md-name-<name>). Anywhere else the same word is a field name or
    # an ordinary value (lsblk's "type": "disk") and replacing it would corrupt the file. Group 2 of each pattern is the value.
    label_fields = [re.compile(rb'("(?:label|partlabel)"\s*:\s*")((?:[^"\\]|\\.)*)(")'), re.compile(rb'^(E: (?:ID_(?:FS_LABEL|PART_ENTRY_NAME)(?:_ENC)?|MD_NAME|MD_DEVNAME)=)(.*)()$', re.M),
                    re.compile(rb'^((?:LABEL|LABEL_FATBOOT|PART_ENTRY_NAME)=)(.*)()$', re.M), re.compile(rb'(/by-(?:part)?label/)(\S*)()'),
                    re.compile(rb'(md-name-|/dev/md/|^S: md/)(\S*)()', re.M)]
    # a MAC is exactly six bytes, never six bytes of a longer run; a longer run that is not a stand-in is refused below
    mac_re = re.compile(rb'(?<!\b[0-9a-f]{2}[:-])\b(?:[0-9a-f]{2}[:-]){5}[0-9a-f]{2}\b(?![:-][0-9a-f]{2}\b)', re.I)
    long_hex_re = re.compile(rb'\b(?:[0-9a-f]{2}[:-]){6,}[0-9a-f]{2}\b', re.I)
    ip_re = re.compile(rb'\b(?:(?:25[0-5]|2[0-4]\d|1?\d?\d)\.){3}(?:25[0-5]|2[0-4]\d|1?\d?\d)\b')
    hex_re = re.compile(b'|'.join(re.escape(x) for x in hex_map)) if hex_map else None

    def rewrite_smart(j):
        if not isinstance(j, PArr):
            return j
        for k in list(j.keys()):
            v = j[k]
            if k == 'wwn' and isset(v, 'naa', 'oui', 'id'):
                h = php_hex(v['naa']) + php_hex(v['oui'], 6) + php_hex(v['id'], 9)
                if h in stand_in:
                    n = stand_in[h]
                    nv = PArr([('naa', int(n[0:1], 16)), ('oui', int(n[1:7], 16)), ('id', int(n[7:], 16))])
                    for kk, vv in v.items():
                        if kk not in nv:
                            nv[kk] = vv
                    j[k] = nv
            elif k == 'eui64' and isset(v, 'oui', 'ext_id'):
                h = php_hex(v['oui'], 6) + php_hex(v['ext_id'], 10)
                if h in stand_in:
                    n = stand_in[h]
                    nv = PArr([('oui', int(n[0:6], 16)), ('ext_id', int(n[6:], 16))])
                    for kk, vv in v.items():
                        if kk not in nv:
                            nv[kk] = vv
                    j[k] = nv
            elif isinstance(v, PArr):
                j[k] = rewrite_smart(v)
        return j

    if o['anon']:
        for f in files:
            t, e = files[f]
            if e.get('kind', '') == 'smartctl':
                j = json_decode(t)
                if isinstance(j, PArr):
                    try:
                        t = json_encode_pretty(rewrite_smart(j)).encode('utf-8') + b'\n'
                    except EncodeError:
                        pass
            if hex_re:
                t = hex_re.sub(lambda m: hex_map[m.group(0)], t)
            if text_re:
                t = text_re.sub(lambda m: text_sub_lc[m.group(1).lower()], t)
            if tok_re:
                t = tok_re.sub(lambda m: text_tok_lc[m.group(1).lower()], t)
            if tok_re_l:
                for pat in label_fields:
                    t = pat.sub(lambda m: m.group(1) + tok_re_l.sub(lambda k: text_tok_l_lc[k.group(1).lower()], m.group(2)) + m.group(3), t)
            t = mac_re.sub(b'02:00:00:00:00:00', t)
            t = ip_re.sub(b'192.0.2.1', t)
            files[f][0] = t

    # 2. verify, fail closed: no collected identifier may be left in any file, in any form
    left = []
    if o['anon']:
        for f, (t, e) in files.items():
            corpus = t + b'\n' + udev_decode(t) + b'\n' + re.sub(rb'\\(.)', rb'\1', t, flags=re.S) + b'\n'
            j = json_decode(t)
            if isinstance(j, PArr):
                def leaves(x):
                    for y in x.values():
                        if isinstance(y, PArr):
                            yield from leaves(y)
                        else:
                            yield y
                for y in leaves(j):
                    if isinstance(y, str):
                        corpus += y.encode('utf-8') + b'\n'
            for m in re.finditer(rb'^H: [^=]+=([0-9a-fA-F]+)$', t, re.M):
                x = m.group(1)
                corpus += bytes.fromhex(fs(b'0' + x if len(x) % 2 else x)) + b'\n'
            if e.get('kind', '') == 'smartctl':
                nums = []
                smart_json(j, lambda v, kind, text=False, like=None: nums.append(v))
                corpus += b'\n'.join(nums) + b'\n'
            labels = b''   # the label fields of the file, as plain text, for the short and generic labels
            for pat in label_fields:
                for m in pat.finditer(t):
                    x = m.group(2)
                    try:
                        d = json.loads(b'"' + x + b'"').encode('utf-8')
                    except (ValueError, UnicodeError):
                        d = b''
                    labels += x + b'\n' + udev_decode(x) + b'\n' + re.sub(rb'\\(.)', rb'\1', x, flags=re.S) + b'\n' + d + b'\n'
            nrm = norm_text(corpus)
            an_c = alnum(corpus)
            for s in secrets.values():
                if s['shape'] == 'hex':
                    hit = s['h'] in nrm
                elif s['v'] in exceptions and is_exception(s['v']):
                    hit = re.search(rb'(?<![A-Za-z0-9])' + re.escape(s['v']) + rb'(?![A-Za-z0-9])', labels if exceptions[s['v']] == 'label' else corpus, re.I) is not None
                else:
                    an = alnum(s['v'])
                    hit = norm_text(s['v']) in nrm or (len(an) >= 6 and an in an_c)
                if hit:
                    left.append('%s: a %s identifier' % (f, s['kind']))
            if mac_re.search(t.replace(b'02:00:00:00:00:00', b'')):
                left.append('%s: a MAC address' % f)
            for x in long_hex_re.findall(t):
                x = re.sub(rb'[:-]', b'', x).lower()
                if x not in stand_in.values() and not re.match(rb'^([0-9a-f]{2})\1+$', x):
                    left.append('%s: a run of more than six hex bytes that no rule replaced' % f)
    # the names of the files and their manifest entries (device, command, mount) are published too: an identifier in one of them (a file named
    # after a serial) is as much a leak as one in a file (short and generic values are left out: they are whole-token words, not names)
    if o['anon']:
        meta = b''
        for f, (t, e) in files.items():
            meta += fb(f) + b'\n' + b'\n'.join(fb(x) for x in e.values() if isinstance(x, str)) + b'\n'
        mnorm = norm_text(meta)
        for s in secrets.values():
            if s['shape'] == 'text' and s['v'] in exceptions:
                continue
            if (s['h'] in mnorm) if s['shape'] == 'hex' else (norm_text(s['v']) in mnorm):
                left.append('a file name or manifest entry: a %s identifier' % s['kind'])
    if left:
        die('anonymisation incomplete, nothing written:\n  ' + '\n  '.join(dict.fromkeys(left)) + '\n', 3)

    counts = {}
    for s in secrets.values():
        counts[s['kind']] = counts.get(s['kind'], 0) + 1
    osr = {}
    for line in (fread(R + '/etc/os-release') or b'').split(b'\n'):
        m = re.match(rb'^([A-Z_]+)=("?)(.*)\2$', line)
        if m:
            osr[m.group(1)] = m.group(3)
    if os.path.isfile(R + '/etc/unraid-version'):
        m = re.search(rb'version="([^"]+)"', fread(R + '/etc/unraid-version') or b'')
        osn, osv = b'Unraid', (m.group(1) if m else None)
    else:
        osn, osv = osr.get(b'NAME', b'Linux'), osr.get(b'VERSION_ID')
    platforms = {}
    for t, e in files.values():
        if 'platform' in e:
            platforms[e['platform']] = True

    def ascii_(s: bytes) -> str:
        return re.sub(rb'[^\x20-\x7e]', b'?', s).decode('ascii')
    sde = os.environ.get('SOURCE_DATE_EPOCH')
    when = int(sde) if sde is not None and re.match(r'^[0-9]+\Z', sde) else int(time.time())
    kernel = ascii_((fread(R + '/proc/sys/kernel/osrelease') or b'').strip(WS))
    m = PArr()
    m['format'] = 'hwfx'
    m['format_version'] = 2
    m['id'] = o['id'] if o['id'] is not None else 'captured-host'
    m['description'] = 'TODO: one line on what this host shows'
    m['source'] = 'captured'
    m['written'] = time.strftime('%Y-%m-%d', time.gmtime(when))
    m['os'] = PArr([('name', ascii_(osn)), ('version', None if osv is None else ascii_(osv)), ('kernel', kernel if kernel not in ('', '0') else None)])
    m['tools'] = PArr()
    if o['anon']:
        tok = ['%s: %d characters, short, generic or a model name: replaced and checked as a whole token only' % (k, len(v)) for v, k in exceptions.items()]
        m['anonymised'] = PArr([('replaced', PArr(counts)), ('mac', 'replaced by 02:00:00:00:00:00'), ('ipv4', 'replaced by 192.0.2.1'),
                                ('dmi', 'sysfs: serials, UUID and asset tags not read; dmidecode.txt: replaced' if 'dmidecode.txt' in files else 'serials, UUID and asset tags not read'),
                                ('token_only', tok)])
    else:
        m['anonymised'] = 'no (--keep-ids)'
    m['warnings'] = [ascii_(w) for w in warn]
    m['platforms'] = list(platforms.keys())
    m['files'] = []
    if o['cmd']:
        for k, argv in [('lsblk', ['lsblk', '--version']), ('smartctl', ['smartctl', '--version']), ('nvme', ['nvme', 'version']), ('dmidecode', ['dmidecode', '--version'])]:
            t, _, _, _ = run(argv)
            if t is not None:
                first = t.strip(WS).lstrip(b'\n').split(b'\n')[0] if t.strip(WS) != b'' else b''
                m['tools'][k] = ascii_(first)
    for f, (t, e) in files.items():
        m['files'].append(PArr([('path', f)] + list(e.items())))
    try:
        mj = json_encode_pretty(m)
    except EncodeError as x:
        die('cannot encode the manifest: %s; nothing written\n' % x, 2)

    def wfail(what: str) -> 'typing.NoReturn':
        die('cannot write %s (the output directory is incomplete)\n' % what, 2)
    try:
        os.makedirs(out, 0o755)
    except OSError:
        wfail(out)
    for f, (t, e) in files.items():
        dn = os.path.dirname(out + '/' + f)
        try:
            if not os.path.isdir(dn):
                os.makedirs(dn, 0o755)
            with open(out + '/' + f, 'wb') as fh:
                fh.write(t)
        except OSError:
            wfail(out + '/' + f)
    try:
        with open(out + '/manifest.json', 'wb') as fh:
            fh.write(mj.encode('utf-8') + b'\n')
    except OSError:
        wfail(out + '/manifest.json')
    err('wrote %s: %d files, %d sysfs records, %d identifiers replaced%s%s\n' % (
        out, len(files), len(devs), len(secrets),
        (', %d short or generic ones as whole tokens only (listed in the manifest)' % len(exceptions)) if exceptions else '',
        ('; warnings:\n  ' + '\n  '.join(ascii_(w) for w in warn)) if warn else ''))
    return 0


if __name__ == '__main__':
    sys.exit(main(sys.argv[1:]))

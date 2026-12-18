<?php
/* SPDX-License-Identifier: CC0-1.0
 * capture.php OUT-DIR [--id NAME] [--root DIR] [--no-commands] [--smart] [--probe] [--keep-ids] [--from DIR]
 * Records the storage hardware of THIS Linux host into OUT-DIR in the format of this repository (manifest.json + files),
 * read-only. tools/capture.py is the same capture in Python (for hosts without PHP); on the same input both write the
 * same bytes (tests/capture-same-test.sh). This one is for hosts with PHP and no Python, such as Unraid.
 *   sysfs.umockdev   every block device and its parents, the ata ports/links/SCSI hosts of their controllers, DMI, and
 *                    udev's database entries of the nodes (umockdev text format, written here because umockdev-record is
 *                    not on every host)
 *   lsblk.json       lsblk --json --output-all --bytes
 *   lspci.txt        lspci -nn -vmm -D
 *   nvme/<ctrl>.id-ctrl.json  nvme id-ctrl -o json /dev/<ctrl> (when nvme-cli is installed)
 *   dmidecode.txt    dmidecode -t 0 -t 1 -t 2 (firmware, system, board; when dmidecode is installed and runs, as root)
 *   smartctl/<dev>.json  smartctl --json=o -x -n standby (only with --smart; drives in standby are skipped, never woken)
 *   blkid.export     blkid -p -o export (only with --probe: it READS every device, which spins up sleeping drives)
 *   platforms/unraid/  /var/local/emhttp/disks.ini, devs.ini and smart/* when present (Unraid's own state files)
 * Then it anonymises every file the same way: drive serials, PCI Device Serial Numbers (sysfs serial_number), WWNs, file
 * system / partition / table / md UUIDs, the host name, the host part of md array names ("<host>:<name>" becomes
 * "host-example:<name>"; the host is the one that created the array; a name that is a label of its own gets that stand-in),
 * dmidecode's serials, UUIDs and asset tags (sysfs DMI serials are not read at all), MAC and IPv4 addresses. A value found in
 * any source is replaced in every file with the same stand-in. Not identifiers, so kept: a value of one repeated byte (a
 * vendor's fill value, 01-01-01-01-01-01-01-01) and a USB root hub's serial (the name of its host controller, "0000:00:14.0").
 * Afterwards each original value is searched for again, and every run of more than six separated hex bytes must be a
 * stand-in: one left anywhere = exit 3, and nothing is written. Review the result before sharing it; the manifest says what was
 * replaced. SOURCE_DATE_EPOCH, when set, gives the manifest's "written" date (UTC).
 * --root DIR reads DIR/sys, DIR/dev, DIR/var instead of / (to re-capture a fixture tree); --no-commands runs no command;
 * --keep-ids skips anonymisation (only for tests on trees that hold no real data); --from DIR takes lsblk.json, lspci.txt,
 * blkid.export, dmidecode.txt, smartctl/*.json and nvme/*.id-ctrl.json from DIR instead of running the commands (implies
 * --no-commands).
 * Short or generic LABELS (disk, cache, data ...) are replaced and searched for only where a label stands - the label / partlabel
 * values of lsblk.json, udev ID_FS_LABEL / ID_PART_ENTRY_NAME / MD_NAME / MD_DEVNAME lines, blkid LABEL / PART_ENTRY_NAME lines,
 * by-label / by-partlabel / md links - because the same word elsewhere is a field name or value ("type": "disk"). Other short or generic values are whole tokens.
 * File names and manifest entries are checked too; a JSON report that does not decode, or a pattern that fails, is exit 3.
 * Needs PHP 7.4+ (proc_open with an argument list). Writes only OUT-DIR. */

$o = ['id' => null, 'root' => '', 'from' => '', 'cmd' => true, 'smart' => false, 'probe' => false, 'anon' => true];
$args = array_slice($argv, 1); $out = null;
/* the operand of an option that needs one: missing or empty is a usage error (an empty --root would silently capture the live host) */
$operand = function (string $opt) use (&$i, $args): string { $v = $args[$i + 1] ?? ''; if ($v === '') { fwrite(STDERR, "$opt needs an operand\n"); exit(2); } $i++; return $v; };
for ($i = 0; $i < count($args); $i++) {
  switch ($args[$i]) {
    case '--id': $o['id'] = $operand('--id'); break;
    case '--root': $o['root'] = rtrim($operand('--root'), '/'); break;
    case '--no-commands': $o['cmd'] = false; break;
    case '--smart': $o['smart'] = true; break;
    case '--probe': $o['probe'] = true; break;
    case '--keep-ids': $o['anon'] = false; break;
    case '--from': $o['from'] = rtrim($operand('--from'), '/'); $o['cmd'] = false; break;
    default: if ($out === null && $args[$i] !== '' && $args[$i][0] !== '-') $out = $args[$i]; else { fwrite(STDERR, "unknown argument {$args[$i]}\n"); exit(2); }
  }
}
if ($out === null) { fwrite(STDERR, "usage: capture.php OUT-DIR [--id NAME] [--root DIR] [--no-commands] [--smart] [--probe] [--keep-ids] [--from DIR]\n"); exit(2); }
if ($o['id'] !== null && !preg_match('/^[A-Za-z0-9_.-]{1,64}$/', $o['id'])) { fwrite(STDERR, "--id: letters, digits, \".\", \"_\" and \"-\" only\n"); exit(2); }
if (file_exists($out)) { fwrite(STDERR, "$out exists; give a new directory\n"); exit(2); }
if ($o['root'] !== '') { $rr = realpath($o['root']); if ($rr === false) { fwrite(STDERR, "no directory {$o['root']}\n"); exit(2); } $o['root'] = rtrim($rr, '/'); }
$R = $o['root'];
$S = "$R/sys";

/* attributes never recorded: binary or large (config space, ROMs), volatile (power, statistics), or identifying (VPD pages
 * hold serials and WWNs; DMI serials, UUID and asset tags) */
const CAP_SKIP = '#^(config|rom|resource\d*(_wc)?|vpd|vpd_pg\w+|inquiry|wwid|uevent|subsystem|remove|rescan|reset|power(/.*)?|trace/.*|integrity/.*|mq/.*|stat|inflight|'
  . 'msi_irqs/.*|label|product_serial|product_uuid|nguid|eui|uuid|hostnqn|hostid|subsysnqn|sas_address|wwn|port_name|node_name|board_serial|chassis_serial|board_asset_tag|chassis_asset_tag|modalias|unique_id|'
  . 'queue/(iosched|iostats|wbt_lat_usec|io_poll\w*)|holders/.*|slaves/.*|bdi/.*|events\w*|ext_range|range|capability|hidden|cid|fua|io_\w+)$#';
const CAP_DEPTH = 2;

function cap_attrs(string $dir, string $pre = '', int $depth = 0): array {
  $a = []; $l = [];
  foreach (@scandir($dir) ?: [] as $e) {
    if ($e === '.' || $e === '..') continue;
    $p = "$dir/$e"; $name = $pre . $e;
    if (is_link($p)) { if (in_array($e, ['driver', 'device'], true) || preg_match('#^(holders|slaves)/#', $name)) $l[$name] = readlink($p); continue; }
    if (is_dir($p)) {
      if (in_array($e, ['holders', 'slaves'], true)) { foreach (@scandir($p) ?: [] as $h) if ($h[0] !== '.' && is_link("$p/$h")) $l["$name/$h"] = readlink("$p/$h"); continue; }
      if ($depth >= CAP_DEPTH || file_exists("$p/uevent")) continue;   // a subdirectory that is a device has its own record
      [$sa, $sl] = cap_attrs($p, "$name/", $depth + 1); $a += $sa; $l += $sl; continue;
    }
    if (preg_match(CAP_SKIP, $name) || !is_readable($p)) continue;
    $v = @file_get_contents($p, false, null, 0, 4096);
    if ($v === false) continue;   // EACCES, "no such device": umockdev-record drops these the same way
    $a[$name] = $v;
  }
  return [$a, $l];
}

function cap_uevent(string $dir): array {
  $e = [];
  foreach (explode("\n", (string)@file_get_contents("$dir/uevent")) as $line) if (strpos($line, '=') !== false) { [$k, $v] = explode('=', $line, 2); $e[$k] = $v; }
  $sub = @readlink("$dir/subsystem");
  if ($sub !== false) $e = ['SUBSYSTEM' => basename($sub)] + $e;
  return $e;
}

/* udev properties of a device node, from udev's database (/run/udev/data/b<maj>:<min>, "E:" lines) */
function cap_udev(string $R, string $devnum): array {
  $e = [];
  foreach (explode("\n", (string)@file_get_contents("$R/run/udev/data/b$devnum")) as $line) if (strpos($line, 'E:') === 0 && strpos($line, '=') !== false) { [$k, $v] = explode('=', substr($line, 2), 2); $e[$k] = $v; }
  return $e;
}

$devs = [];   // sysfs path (/devices/...) => record
$record = function (string $real) use (&$devs, $S, $R) {
  $p = substr($real, strlen($S));
  if (isset($devs[$p]) || strpos($p, '/devices/') !== 0) return;
  [$a, $l] = cap_attrs($real);
  $e = cap_uevent($real);
  $d = ['E' => $e, 'A' => $a, 'L' => $l, 'N' => null, 'S' => []];
  if (isset($e['DEVNAME'])) {
    $d['N'] = preg_replace('#^/dev/#', '', $e['DEVNAME']);
    if (isset($a['dev'])) $d['E'] += cap_udev($R, trim($a['dev']));
    foreach (explode(' ', $d['E']['DEVLINKS'] ?? '') as $s) if (strpos($s, '/dev/') === 0) $d['S'][] = substr($s, 5);
  }
  $devs[$p] = $d;
};
$ancestors = function (string $real) use ($record, $S) {   // the device and every parent that has uevent + subsystem, as umockdev-record does
  for ($d = $real; strlen($d) > strlen("$S/devices"); $d = dirname($d)) if (file_exists("$d/uevent") && is_link("$d/subsystem")) $record($d);
};
$ctls = [];
foreach (@scandir("$S/block") ?: [] as $b) {
  if ($b[0] === '.') continue;
  $real = realpath("$S/block/$b"); if ($real === false) continue;
  $ancestors($real);
  foreach (glob("$real/$b*", GLOB_ONLYDIR) ?: [] as $part) $record($part);
  if (preg_match('#^(.*?/[0-9a-f]{4}:[0-9a-f]{2}:[0-9a-f]{2}\.[0-7])/ata\d+/#', $real, $m)) $ctls[$m[1]] = true;
}
foreach (array_keys($ctls) as $c) {   // every port of a recorded AHCI controller, also the empty ones
  foreach (glob("$c/ata*/{ata_port/ata*,link*/ata_link/link*,host*/scsi_host/host*}", GLOB_BRACE) ?: [] as $x) $record($x);
}
foreach (@scandir("$S/bus/pci/devices") ?: [] as $pd) {   // every storage controller (PCI class 01), also one with no drive
  $x = realpath("$S/bus/pci/devices/$pd");
  if ($x && strpos(trim((string)@file_get_contents("$x/class")), '0x01') === 0) $ancestors($x);
}
foreach (array_keys($devs) as $p) if (($devs[$p]['E']['DEVTYPE'] ?? '') === 'scsi_host') foreach (glob("$S$p/scsi_host/host*") ?: [] as $x) $record($x);
foreach ([realpath("$S/class/dmi/id")] as $x) if ($x) $record($x);

ksort($devs);
$um = '';   // no comment line: umockdev's parser wants "P:" first; the manifest says what wrote the file
foreach ($devs as $p => $d) {
  $um .= ($um === '' ? '' : "\n") . "P: $p\n";
  if ($d['N'] !== null) $um .= "N: {$d['N']}\n";
  foreach ($d['S'] as $s) $um .= "S: $s\n";
  foreach ($d['E'] as $k => $v) $um .= "E: $k=$v\n";
  ksort($d['A']); foreach ($d['A'] as $k => $v) $um .= (strpos($v, "\0") === false && preg_match('//u', $v)) ? "A: $k=" . addcslashes($v, "\\\n") . "\n" : "H: $k=" . bin2hex($v) . "\n";
  ksort($d['L']); foreach ($d['L'] as $k => $v) $um .= "L: $k=$v\n";
}

$files = ['sysfs.umockdev' => [$um, ['kind' => 'umockdev', 'layer' => 'hardware', 'command' => 'tools/capture.php or tools/capture.py (umockdev-record format)']]];
/* run a command: [its stdout when it exited 0 (else null), "rc=N stderr", the exit status, its stdout]. Both pipes are read together
 * (a command that fills its stderr pipe before it closes stdout would otherwise block for ever). */
$run = function (array $argv) { $p = @proc_open($argv, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp);
  if (!is_resource($p)) return [null, 'cannot start', -1, ''];
  $buf = [1 => '', 2 => '']; $open = [1 => $pp[1], 2 => $pp[2]];
  foreach ($open as $st) stream_set_blocking($st, false);
  while ($open) {
    $r = array_values($open); $w = $x = null;
    if (stream_select($r, $w, $x, 5) === false) break;
    foreach ($r as $st) { $k = array_search($st, $open, true); $d = fread($st, 65536); if ($d !== false && $d !== '') $buf[$k] .= $d; if (feof($st)) { fclose($st); unset($open[$k]); } }
  }
  foreach ($open as $st) fclose($st);
  $rc = proc_close($p);
  return [$rc === 0 ? $buf[1] : null, "rc=$rc " . trim($buf[2]), $rc, $buf[1]]; };
$warn = [];
if ($o['cmd']) {
  foreach ([['lsblk.json', 'lsblk', ['lsblk', '--json', '--output-all', '--bytes']], ['lspci.txt', 'lspci', ['lspci', '-nn', '-vmm', '-D']]] as [$f, $kind, $argv]) {
    [$t, $err] = $run($argv);
    if ($t === null) { $warn[] = implode(' ', $argv) . ": $err"; continue; }
    $files[$f] = [$t, ['kind' => $kind, 'layer' => 'hardware', 'command' => implode(' ', $argv)]];
  }
  if ($o['smart']) foreach (@scandir("$S/block") ?: [] as $b) {
    if (!preg_match('/^(sd[a-z]+|nvme\d+n\d+)$/', $b)) continue;
    // smartctl's exit status is a bit mask (smartctl(8), EXIT STATUS): bit 0 = command line did not parse, bit 1 = device open failed,
    // no IDENTIFY data, or low-power mode (-n standby); bits 3-7 only report the drive's health (failing, prefail, error logs). A
    // report with valid JSON and none of bits 0-1 is kept; bit 2 (a SMART command failed) is kept with a warning.
    [, $err, $rc, $t] = $run(['smartctl', '--json=o', '-x', '-n', 'standby', "/dev/$b"]);
    if (!is_array(json_decode($t, true)) || ($rc & 3)) { $warn[] = "smartctl /dev/$b: $err (exit status bit 0 = command line, bit 1 = could not open or no identify data: run as root, or the drive is in standby and was skipped on purpose)"; continue; }
    if ($rc & 4) $warn[] = "smartctl /dev/$b: $err (exit status bit 2: a SMART command failed, the report may be incomplete)";
    $files["smartctl/$b.json"] = [$t, ['kind' => 'smartctl', 'layer' => 'hardware', 'device' => $b, 'command' => "smartctl --json=o -x -n standby /dev/$b"]];
  }
  foreach (@scandir("$S/class/nvme") ?: [] as $c) {   // the controller's identify data (serial, NQN, FGUID are replaced below)
    if (!preg_match('/^nvme\d+$/', $c)) continue;
    [$t, $err] = $run(['nvme', 'id-ctrl', '-o', 'json', "/dev/$c"]);
    if ($t === null) { $warn[] = "nvme id-ctrl /dev/$c: $err"; continue; }
    $files["nvme/$c.id-ctrl.json"] = [$t, ['kind' => 'nvme-id-ctrl', 'layer' => 'hardware', 'device' => $c, 'command' => "nvme id-ctrl -o json /dev/$c"]];
  }
  [$t, $err] = $run(['dmidecode', '-t', '0', '-t', '1', '-t', '2']);
  if ($t !== null) $files['dmidecode.txt'] = [$t, ['kind' => 'dmidecode', 'layer' => 'hardware', 'command' => 'dmidecode -t 0 -t 1 -t 2']]; else $warn[] = "dmidecode: $err";
  if ($o['probe']) {
    $nodes = []; foreach ($devs as $d) if ($d['N'] !== null && preg_match('#^(sd|nvme)#', $d['N'])) $nodes[] = "/dev/{$d['N']}";
    // one call per node: blkid -p stops at the first device without a signature (exit status 2) and the records before it go with it
    $t = ''; foreach ($nodes as $n) { [, $err, $rc, $so] = $run(['blkid', '-p', '-o', 'export', $n]); if ($rc === 0) $t .= $so; elseif ($rc !== 2) $warn[] = "blkid $n: $err"; }
    if ($t !== '') $files['blkid.export'] = [$t, ['kind' => 'blkid', 'layer' => 'hardware', 'command' => 'blkid -p -o export <node>']]; else $warn[] = 'blkid: no device with a signature';
  }
}
if ($o['from'] !== '') {   // command output made earlier (or elsewhere), anonymised like a fresh capture: lsblk.json, lspci.txt, blkid.export, smartctl/*.json
  foreach (['lsblk.json' => 'lsblk', 'lspci.txt' => 'lspci', 'blkid.export' => 'blkid'] as $f => $kind)
    if (is_file("{$o['from']}/$f")) $files[$f] = [file_get_contents("{$o['from']}/$f"), ['kind' => $kind, 'layer' => 'hardware', 'command' => "from $f"]];
  // only plain names: they become paths and manifest entries
  foreach (glob("{$o['from']}/smartctl/*.json") ?: [] as $f) if (preg_match('/^[A-Za-z0-9_.:-]+$/', basename($f)))
    $files['smartctl/' . basename($f)] = [file_get_contents($f), ['kind' => 'smartctl', 'layer' => 'hardware', 'device' => basename($f, '.json'), 'command' => 'from smartctl/' . basename($f)]];
  foreach (glob("{$o['from']}/nvme/*.id-ctrl.json") ?: [] as $f) if (preg_match('/^[A-Za-z0-9_.:-]+$/', basename($f)))
    $files['nvme/' . basename($f)] = [file_get_contents($f), ['kind' => 'nvme-id-ctrl', 'layer' => 'hardware', 'device' => basename($f, '.id-ctrl.json'), 'command' => 'from nvme/' . basename($f)]];
  if (is_file("{$o['from']}/dmidecode.txt")) $files['dmidecode.txt'] = [file_get_contents("{$o['from']}/dmidecode.txt"), ['kind' => 'dmidecode', 'layer' => 'hardware', 'command' => 'from dmidecode.txt']];
}
/* platform layers: files of one NAS system, under platforms/<name>/ (Unraid's emhttpd state files) */
foreach (['disks.ini', 'devs.ini'] as $f) if (is_readable("$R/var/local/emhttp/$f"))
  $files["platforms/unraid/$f"] = [file_get_contents("$R/var/local/emhttp/$f"), ['kind' => 'unraid-state', 'layer' => 'unraid-state', 'platform' => 'unraid', 'mount' => "/var/local/emhttp/$f", 'command' => "copy of /var/local/emhttp/$f"]];
foreach (glob("$R/var/local/emhttp/smart/*") ?: [] as $f) if (is_file($f) && preg_match('/^[A-Za-z0-9_.-]+$/', basename($f)))
  $files['platforms/unraid/smart/' . basename($f)] = [file_get_contents($f), ['kind' => 'unraid-smart', 'layer' => 'unraid-state', 'platform' => 'unraid', 'mount' => '/var/local/emhttp/smart/' . basename($f), 'command' => 'copy of /var/local/emhttp/smart/' . basename($f)]];

/* ---- anonymisation ----
 * 1. collect every identifier from every source (also attributes that are not recorded), as one of two shapes:
 *    hex  (WWN, SAS address, EUI-64, NGUID, UUID, FAT volume id): kept as canonical lowercase hex, every printed form of it
 *         (bare, 0x, naa., eui., the 3 of scsi-3 links, colon/space/dash separated, smartctl's "5 000c50 0bbbbbbb2" and
 *         "002538 5b71b23456", UUID 8-4-4-4-12) is replaced by the same form of one stand-in;
 *    text (serials, labels, partition names, the host name): replaced case-insensitively where it stands as a token.
 *    smartctl's JSON objects that hold a WWN or EUI-64 as numbers (naa/oui/id, oui/ext_id) are rewritten from the stand-in.
 * 2. verify on the result, fail closed: every hex identifier is searched in each file with separators and case removed
 *    (and smartctl's number objects rebuilt to hex), every text identifier as a token; one hit = exit 3, nothing written.
 * HWFX_CAPTURE_SKIP_REDACT=<kind> leaves one kind unreplaced (serial, wwn, uuid, label, nvme, hostname), "encodings" replaces
 * text values only in their raw form, "token-only" replaces every text value only as a whole token: test controls that
 * prove step 2 catches what step 1 missed. */
$secrets = [];   // key => ['v' => original, 'shape' => hex|text, 'kind' => ..., 'h' => canonical hex]
$hexOf = function (string $v): ?string {   // canonical hex of an identifier written in any of its forms, or null
  $x = strtolower(trim($v));
  $x = preg_replace('/^(0x|naa\.|eui\.|wwn-0x|wwn-)/', '', $x);
  $x = preg_replace('/[\s:\-]/', '', $x);
  return preg_match('/^[0-9a-f]{8,32}$/', $x) && !preg_match('/^0+$/', $x) ? $x : null;
};
$add = function ($v, string $kind, bool $text = false, ?string $like = null, bool $md = false) use (&$secrets, $hexOf) {   // $like: share that value's stand-in
  $v = trim((string)$v);
  // a serial may be as short as three characters (shorter ones are not identifying); other values need four
  if (strlen($v) < ($kind === 'serial' ? 3 : 4) || preg_match('/^(0+|none|null|n\/a|unknown|default string|to be filled by o\.e\.m\.|unraid|not specified|not settable|not present|not applicable|(system|base board|chassis) serial number|0123456789|123456789)$/i', $v)) return;
  $h = $text ? null : $hexOf($v);
  // one byte repeated (01-01-01-01-01-01-01-01, ff...ff) is a vendor's fill value, the same on every unit: not identifying, and
  // replacing it would rewrite every run of that byte in hex content
  if ($h !== null && preg_match('/^([0-9a-f]{2})\1+$/', $h)) return;
  if ($h !== null) { $secrets["h:$h"] = ['v' => $v, 'shape' => 'hex', 'kind' => $kind, 'h' => $h]; return; }
  // $md: an md array name "<host>:<name>" (the host that CREATED the array, which need not be this one); once seen as one, it stays one
  $k = 't:' . strtolower($v);
  $secrets[$k] = ['v' => $v, 'shape' => 'text', 'kind' => $kind] + ($like !== null ? ['like' => $like] : []) + ($md || !empty($secrets[$k]['md']) ? ['md' => true] : []);
};
$addAllHex = function (string $s, string $kind) use ($add) {   // every UUID and every long hex run inside a longer string
  preg_match_all('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}|(?<![0-9a-z])(?:0x)?[0-9a-f]{12,32}(?![0-9a-z])/i', $s, $m);
  foreach ($m[0] as $x) $add($x, $kind);
};
// sysfs: recorded and unrecorded identifying attributes of every recorded device
const CAP_ID_ATTRS = ['serial' => 'serial', 'wwid' => 'wwn', 'wwn' => 'wwn', 'sas_address' => 'wwn', 'port_name' => 'wwn', 'node_name' => 'wwn',
  'nguid' => 'wwn', 'eui' => 'wwn', 'uuid' => 'uuid', 'hostid' => 'nvme', 'hostnqn' => 'nvme', 'subsysnqn' => 'nvme', 'dm/uuid' => 'uuid',
  'vpd_pg80' => 'serial',   // SATA and SAS drives have no "serial" attribute: the kernel gives the serial in VPD page 0x80
  'serial_number' => 'serial'];   // PCI functions with the Device Serial Number capability: 8 bytes as "ab-cd-...", readable by root only
foreach ($devs as $p => $d) foreach (CAP_ID_ATTRS as $a => $kind) {
  $v = $d['A'][$a] ?? @file_get_contents("$S$p/$a", false, null, 0, 4096);
  if ($v === false || trim($v) === '') continue;
  $v = trim($v);
  // a USB root hub's serial is the name of its host controller (the kernel's rh_string() gives hcd->self.bus_name, the
  // controller's device name, "0000:00:14.0"), which is its parent here and part of every path below it: not an identifier
  if ($a === 'serial') { if ($v !== basename(dirname($p))) $add($v, 'serial', true); continue; }
  if ($a === 'serial_number') { $add($v, 'serial'); continue; }   // hex: every printed form of it is replaced, the dashed one too
  if ($a === 'vpd_pg80') {   // binary: page code 0x80, 2-byte length, the serial (blanks and NULs around it)
    $raw = $d['A'][$a] ?? @file_get_contents("$S$p/$a", false, null, 0, 4096);
    if (strlen($raw) > 4 && ord($raw[1]) === 0x80) $add(trim(substr($raw, 4, unpack('n', substr($raw, 2, 2))[1]), " \0"), 'serial', true);
    continue;
  }
  if ($a === 'wwid' && stripos($v, 't10.') === 0) { $addAllHex($v, $kind); continue; }   // t10 ids carry model + serial; the serial comes from "serial"
  if (in_array($a, ['hostnqn', 'subsysnqn', 'dm/uuid'], true)) { $addAllHex($v, $kind); continue; }
  if ($a === 'eui' || $a === 'nguid') { $add(str_replace(' ', '', $v), $kind); continue; }
  $add($v, $kind);
}
// udev properties (E: lines; DEVLINKS and ID_SERIAL are composites of these, checked in step 2)
$udevDecode = function (string $v): string { return preg_replace_callback('/\\\\x([0-9a-f]{2})/i', function ($m) { return chr(hexdec($m[1])); }, $v); };
foreach ($devs as $d) foreach ($d['E'] as $k => $v) {
  // the file system label of an md member is the array's name, "<host>:<name>" (mdadm(8), --homehost)
  $md = ($d['E']['ID_FS_TYPE'] ?? '') === 'linux_raid_member' && strpos($k, 'ID_FS_LABEL') === 0;
  // the plain form (blanks as "_", characters udev cannot keep dropped) is a secret too, with the stand-in of the decoded _ENC value
  if (preg_match('/^ID_(FS_LABEL|PART_ENTRY_NAME)$/', $k) && isset($d['E']["{$k}_ENC"])) { $add($v, 'label', true, $udevDecode($d['E']["{$k}_ENC"]), $md); continue; }
  if (preg_match('/_ENC$/', $k)) $v = $udevDecode($v);
  if (preg_match('/^ID_(SERIAL_SHORT|SCSI_SERIAL|NVME_SERIAL)$/', $k)) $add($v, 'serial', true);
  elseif (preg_match('/^ID_(WWN|WWN_WITH_EXTENSION|WWN_VENDOR_EXTENSION|SAS_ADDRESS|NVME_EUI64|NVME_NGUID)$/', $k)) $add($v, 'wwn');
  elseif (preg_match('/^(ID_(FS_UUID|FS_UUID_ENC|FS_UUID_SUB|FS_UUID_SUB_ENC|PART_TABLE_UUID|PART_ENTRY_UUID|NVME_UUID)|MD_UUID|MD_DEV_UUID)$/', $k)) $add($v, 'uuid');
  elseif (preg_match('/^ID_(FS_LABEL|FS_LABEL_ENC|PART_ENTRY_NAME|PART_ENTRY_NAME_ENC)$/', $k)) $add($v, 'label', true, null, $md);
  // md arrays and their members (mdadm --examine/--detail --export): MD_NAME is "<host>:<name>" (or a bare name), MD_DEVNAME the
  // name under /dev/md/; both are labels, an md name where they hold a host part
  elseif (preg_match('/^MD_(NAME|DEVNAME)$/', $k)) $add($v, 'label', true, null, strpos($v, ':') !== false);
  elseif (preg_match('/^(ID_PATH|ID_PATH_TAG)$/', $k) && preg_match_all('/(?:sas|fc|wwn)-(?:0x)?([0-9a-f]{12,16})/i', $v, $m)) foreach ($m[1] as $x) $add($x, 'wwn');
}
// lsblk
$walk = function ($list) use (&$walk, $add, $addAllHex) {
  foreach ($list ?? [] as $b) {
    if (isset($b['serial'])) $add($b['serial'], 'serial', true);
    if (isset($b['wwn'])) $add($b['wwn'], 'wwn');
    foreach (['uuid', 'ptuuid', 'partuuid'] as $k) if (isset($b[$k])) $add($b[$k], 'uuid');
    foreach (['label', 'partlabel'] as $k) if (isset($b[$k])) $add($b[$k], 'label', true, null, $k === 'label' && ($b['fstype'] ?? '') === 'linux_raid_member');
    foreach (['id', 'id-link'] as $k) if (isset($b[$k])) $addAllHex((string)$b[$k], 'wwn');
    $walk($b['children'] ?? []);
  }
};
$walk(json_decode($files['lsblk.json'][0] ?? '', true)['blockdevices'] ?? []);
// blkid export
// one record per device, separated by a blank line; its LABEL comes before its TYPE
foreach (preg_split('/\n\s*\n/', $files['blkid.export'][0] ?? '') as $rec) foreach (explode("\n", $rec) as $line) {
  if (!preg_match('/^([A-Z_]+)=(.*)$/', $line, $m)) continue;
  if (preg_match('/^(UUID|UUID_SUB|PTUUID|PART_ENTRY_UUID)$/', $m[1])) $add($m[2], 'uuid');
  elseif (preg_match('/^(LABEL|LABEL_FATBOOT|PART_ENTRY_NAME)$/', $m[1])) $add(preg_replace('/\\\\(.)/s', '$1', $m[2]), 'label', true, null, $m[1] === 'LABEL' && preg_match('/^TYPE=linux_raid_member$/m', $rec));
}
// smartctl: JSON fields, number objects, and the same values in the text lines (smartctl.output, Unraid's smart files)
$smartText = function (string $t) use ($add) {
  foreach ([['/Serial [Nn]umber:\s*(\S+)/', 'serial', true], ['/LU WWN Device Id:\s*([0-9a-f]+ [0-9a-f]+ [0-9a-f]+)/i', 'wwn', false],
            ['/Logical Unit id:\s*(\S+)/i', 'wwn', false], ['/IEEE EUI-64:\s*([0-9a-f]+ [0-9a-f]+)/i', 'wwn', false], ['/NGUID:\s*(\S+)/i', 'wwn', false],
            ['/SAS address\s*=\s*(\S+)/i', 'wwn', false], ['/WWN:\s*(\S+)/i', 'wwn', false]] as [$re, $kind, $text])
    if (preg_match_all($re, $t, $m)) foreach ($m[1] as $v) $add($v, $kind, $text);
};
$smartJson = function ($j, callable $add) use (&$smartJson) {
  if (!is_array($j)) return;
  foreach ($j as $k => $v) {
    if ($k === 'serial_number' && is_scalar($v)) $add((string)$v, 'serial', true);
    elseif ($k === 'wwn' && is_array($v) && isset($v['naa'], $v['oui'], $v['id'])) $add(dechex((int)$v['naa']) . sprintf('%06x', $v['oui']) . sprintf('%09x', $v['id']), 'wwn');
    elseif ($k === 'eui64' && is_array($v) && isset($v['oui'], $v['ext_id'])) $add(sprintf('%06x', $v['oui']) . sprintf('%010x', $v['ext_id']), 'wwn');
    elseif (is_scalar($v) && preg_match('/^(logical_unit_id|nguid|.*sas_address.*)$/', (string)$k)) $add((string)$v, 'wwn');
    elseif (is_array($v)) $smartJson($v, $add);
  }
};
// nvme id-ctrl JSON: the serial ("sn"), NQNs (serial or UUID inside), FGUID; any key that names a serial, uuid, guid or eui
$nvmeJson = function ($j) use (&$nvmeJson, $add, $addAllHex) {
  if (!is_array($j)) return;
  foreach ($j as $k => $v) {
    if (is_array($v)) { $nvmeJson($v); continue; }
    if (!is_string($v)) continue;
    if (preg_match('/^(sn|serial.*)$/i', (string)$k)) $add($v, 'serial', true);
    elseif (preg_match('/nqn/i', (string)$k)) $addAllHex($v, 'nvme');
    elseif (preg_match('/(uuid|guid|eui)/i', (string)$k)) $add($v, 'wwn');
  }
};
// dmidecode: serial numbers, UUIDs and asset tags (types 0-2; also the chassis lines if a longer dump is given)
$dmiText = function (string $t) use ($add) {
  if (preg_match_all('/^\s*(Serial Number|UUID|Asset Tag):[ \t]*(.*)$/m', $t, $m, PREG_SET_ORDER))
    foreach ($m as $x) $add($x[2], $x[1] === 'UUID' ? 'uuid' : 'dmi', $x[1] !== 'UUID');
};
$undecodable = [];
foreach ($files as $f => [$t, $e]) {
  // a JSON report that does not decode (cut off, or text under a .json name) cannot be searched for identifiers: it is never copied
  if (in_array($e['kind'] ?? '', ['nvme-id-ctrl', 'smartctl', 'lsblk'], true) && !is_array(json_decode($t, true))) { $undecodable[] = $f; continue; }
  if (($e['kind'] ?? '') === 'nvme-id-ctrl') $nvmeJson(json_decode($t, true));
  if (($e['kind'] ?? '') === 'dmidecode') $dmiText($t);
  if (($e['kind'] ?? '') === 'smartctl') { $j = json_decode($t, true); $smartJson($j, $add); $out_ = $j['smartctl']['output'] ?? null; $smartText(is_array($out_) ? implode("\n", array_filter($out_, 'is_string')) : ''); }
  if (($e['kind'] ?? '') === 'unraid-smart') $smartText($t);
  if (($e['kind'] ?? '') === 'unraid-state') foreach (explode("\n", $t) as $line) if (preg_match('/^id="(.+)_([^_"]+)"$/', $line, $m)) $add($m[2], 'serial', true);
}
if ($undecodable && $o['anon']) { fwrite(STDERR, "not readable as JSON, so no identifier in it can be found; nothing written:\n  " . implode("\n  ", $undecodable) . "\n"); exit(3); }
$host = trim((string)@file_get_contents("$R/proc/sys/kernel/hostname")) ?: ($R === '' ? php_uname('n') : '');
// a system's default name is not an identifier (Unraid "Tower", TrueNAS "truenas", OpenMediaVault, Proxmox "pve")
if ($host !== '' && !in_array(strtolower($host), ['tower', 'localhost', 'truenas', 'openmediavault', 'pve'], true)) $add($host, 'hostname', true);

/* 1b. stand-ins and the forms of each hex identifier */
$skip = array_filter(explode(',', (string)getenv('HWFX_CAPTURE_SKIP_REDACT')));
$forms = function (string $h): array {
  $f = [$h, '0x' . $h, implode(':', str_split($h, 2)), implode(' ', str_split($h, 2)), implode('-', str_split($h, 2))];
  if (strlen($h) === 16) { $f[] = $h[0] . ' ' . substr($h, 1, 6) . ' ' . substr($h, 7); $f[] = substr($h, 0, 6) . ' ' . substr($h, 6); }
  if (strlen($h) === 32) { $f[] = substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-' . substr($h, 12, 4) . '-' . substr($h, 16, 4) . '-' . substr($h, 20); $f[] = implode(':', str_split($h, 8)); }   // UUID; mdadm's 8:8:8:8
  if (strlen($h) === 8) $f[] = substr($h, 0, 4) . '-' . substr($h, 4);
  $all = [];
  foreach ($f as $x) { $all[] = $x; $all[] = strtoupper($x); if (strpos($x, '0x') === 0) $all[] = '0x' . strtoupper(substr($x, 2)); }
  return $all;
};
$hexMap = []; $textMap = []; $standIn = []; $exceptions = [];
/* every encoding a text value is printed in: raw, udev \xNN (everything but letters and digits, and only blanks and slashes),
 * whitespace as "_" (udev's ID_FS_LABEL), blkid's backslash escape, JSON escape (with and without \uXXXX), hex (H: lines) */
$textForms = function (string $v): array {
  $udevAll = ''; $udevWs = '';
  foreach (str_split($v) as $c) { $udevAll .= preg_match('/[A-Za-z0-9]/', $c) ? $c : sprintf('\\x%02x', ord($c)); $udevWs .= preg_match('#[\s/\\\\]#', $c) ? sprintf('\\x%02x', ord($c)) : $c; }
  // json_encode refuses a value that is not UTF-8: that form is "" (PHP 7 substr() of false is false, PHP 8 gives "")
  $js = function (int $flags) use ($v): string { $e = json_encode($v, $flags); return $e === false ? '' : substr($e, 1, -1); };
  return [$v, $udevAll, $udevWs, preg_replace('/\s/', '_', $v), addcslashes($v, " \\\"'$`"), $js(0), $js(JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), bin2hex($v)];
};
/* short or generic values are replaced and checked only where they stand as a whole token (a substring rule would hit
 * ordinary words); they are listed in the manifest */
const CAP_GENERIC = ['cache', 'tank', 'data', 'disk', 'pool', 'boot', 'backup', 'media', 'flash', 'array', 'parity', 'nvme', 'ssd', 'hdd', 'unraid', 'storage', 'system'];
// byte-wise (no /u: binary H: content is not UTF-8, and a /u pattern would return null on it and so pass everything)
$normText = function (string $v): string { $r = preg_replace('/[\s:.\-_\\\\]/', '', $v); if ($r === null) { fwrite(STDERR, "verification failed to normalise content\n"); exit(3); } return strtolower($r); };
/* hardware model names (DMI, drive models): a host name like "thinkpad-x270" is the model's name, not an identifier of the
 * machine, so it too is handled as a whole token */
$models = [];
foreach ($devs as $d) foreach (['product_name', 'product_version', 'product_family', 'board_name', 'sys_vendor', 'model'] as $a) if (isset($d['A'][$a])) $models[] = $normText($d['A'][$a]);
$alnum = function (string $v): string { return strtolower((string)preg_replace('/[^A-Za-z0-9]/', '', $v)); };
/* length in characters after removing only ASCII punctuation, blanks and underscores, so "\u{c4}\u{e4}kk\u{f6}nen" counts 8, not 5:
 * the bytes that start a UTF-8 character (the same count with or without mbstring, and in tools/capture.py) */
$charLen = function (string $v): int {
  $x = (string)preg_replace('/[\x00-\x2f\x3a-\x40\x5b-\x60\x7b-\x7f]/', '', $v);
  return (int)preg_match_all('/[\x00-\x7f\xc0-\xff]/', $x);
};
$isException = function (string $v) use ($normText, $charLen, $models): bool {
  $n = $normText($v);
  if ($charLen($v) < 6 || in_array(strtolower($v), CAP_GENERIC, true)) return true;
  foreach ($models as $m) if ($m !== '' && strpos($m, $n) !== false) return true;
  return false;
};
// the stand-in of a text identifier: the placeholder host, "label" + 6 hex, or "EX" + hex of about its length
$textStandIn = function (array $s) {
  $seed = hash('sha256', "hwfx|{$s['kind']}|" . strtolower($s['like'] ?? $s['v']));
  return $s['kind'] === 'hostname' ? 'host-example' : ($s['kind'] === 'label' ? 'label' . substr($seed, 0, 6) : 'EX' . strtoupper(substr($seed, 0, max(4, min(12, strlen($s['v']) - 2)))));
};
foreach ($secrets as $key => $s) {
  if (in_array($s['kind'], $skip, true)) continue;
  $seed = hash('sha256', "hwfx|{$s['kind']}|" . strtolower($s['like'] ?? $s['v']));
  if ($s['shape'] === 'hex') {
    $h = $s['h'];
    $n = substr(str_repeat($seed, 2), 0, strlen($h));
    if ($s['kind'] === 'wwn' && strlen($h) === 16) $n = $h[0] . '000000' . substr($n, 7);   // keep the NAA digit, zero the vendor OUI
    $standIn[$h] = $n;
    $fh = $forms($h); $fn = $forms($n);
    foreach ($fh as $i => $x) $hexMap[$x] = $fn[$i];
  } else {
    $sv = $textStandIn($s);
    // an md array name "<host>:<name>": the host part becomes the stand-in host; the name part is kept ("0", "vol1"), unless the
    // name is an identifier of its own (a label, a partition name, an assembled array's MD_DEVNAME): then it is that one's stand-in,
    // the same in every place the name stands
    if (!empty($s['md']) && ($c = strpos($s['v'], ':')) !== false && $c > 0) {
      $ns = $secrets['t:' . strtolower(substr($s['v'], $c + 1))] ?? null;
      $sv = 'host-example:' . ($ns !== null && empty($ns['md']) && !in_array($ns['kind'], $skip, true) ? $textStandIn($ns) : substr($s['v'], $c + 1));
    }
    // a form that does not exist ("" : json_encode refuses a value that is not UTF-8) is not searched for
    foreach ($textForms($s['v']) as $i => $form) if ($form !== '' && ($i === 0 || !in_array('encodings', $skip, true))) $textMap[$form] = $textForms($sv)[$i];
    if ($isException($s['v']) || in_array('token-only', $skip, true)) $exceptions[$s['v']] = $s['kind'];
  }
}
uksort($hexMap, function ($a, $b) { return strlen($b) - strlen($a); });
// substring replacement, longest first, case-insensitive; exceptions only as whole tokens
$textSub = []; $textTok = []; $textTokL = [];
foreach ($textMap as $from => $to) { $v = null; foreach ($exceptions as $x => $_) if (in_array($from, $textForms($x), true)) $v = $x; if ($v === null) $textSub[$from] = $to; elseif ($exceptions[$v] === 'label') $textTokL[$from] = $to; else $textTok[$from] = $to; }
$byLen = function ($a, $b) { return strlen($b) - strlen($a); };
uksort($textSub, $byLen); uksort($textTok, $byLen); uksort($textTokL, $byLen);
$textRe = $textSub ? '/(' . implode('|', array_map(function ($x) { return preg_quote($x, '/'); }, array_keys($textSub))) . ')/i' : null;
$tokRe = $textTok ? '/(?<![A-Za-z0-9])(' . implode('|', array_map(function ($x) { return preg_quote($x, '/'); }, array_keys($textTok))) . ')(?![A-Za-z0-9])/i' : null;
$tokReL = $textTokL ? '/(?<![A-Za-z0-9])(' . implode('|', array_map(function ($x) { return preg_quote($x, '/'); }, array_keys($textTokL))) . ')(?![A-Za-z0-9])/i' : null;
$lcMap = function (array $m) { $o = []; foreach ($m as $k => $v) $o[strtolower($k)] = $v; return $o; };
$textSubLc = $lcMap($textSub); $textTokLc = $lcMap($textTok); $textTokLLc = $lcMap($textTokL);
/* A short or generic LABEL ("disk", "label", "cache") is replaced, and searched for, only where a label stands: the value of a
 * label or partlabel field of lsblk's JSON, udev's ID_FS_LABEL / ID_PART_ENTRY_NAME lines (and their _ENC forms) and MD_NAME /
 * MD_DEVNAME lines, blkid's LABEL / LABEL_FATBOOT / PART_ENTRY_NAME lines, the by-label / by-partlabel device links and the md links
 * (/dev/md/<name>, by-id/md-name-<name>). Anywhere else the same word is a field name or
 * an ordinary value (lsblk's "type": "disk") and replacing it would corrupt the file. Group 2 of each pattern is the value. */
const CAP_LABEL_FIELDS = ['/("(?:label|partlabel)"\s*:\s*")((?:[^"\\\\]|\\\\.)*)(")/', '/^(E: (?:ID_(?:FS_LABEL|PART_ENTRY_NAME)(?:_ENC)?|MD_NAME|MD_DEVNAME)=)(.*)()$/m',
  '/^((?:LABEL|LABEL_FATBOOT|PART_ENTRY_NAME)=)(.*)()$/m', '#(/by-(?:part)?label/)(\\S*)()#', '#(md-name-|/dev/md/|^S: md/)(\\S*)()#m'];
// a failed pattern (too large, backtrack limit) must never become an empty or half replaced file
$must = function ($r) { if ($r === null) { fwrite(STDERR, "a pattern failed (too many identifiers for one regular expression?); nothing written\n"); exit(3); } return $r; };
/* a MAC is exactly six bytes: never six bytes of a longer run (a PCI Device Serial Number "ab-cd-ef-01-23-45-67-89", replaced
 * above by its own stand-in, would lose it); a longer run that is not a stand-in is refused below */
$macRe = '/(?<!\b[0-9a-f]{2}[:-])\b(?:[0-9a-f]{2}[:-]){5}[0-9a-f]{2}\b(?![:-][0-9a-f]{2}\b)/i';
$longHexRe = '/\b(?:[0-9a-f]{2}[:-]){6,}[0-9a-f]{2}\b/i';
$ipRe = '/\b(?:(?:25[0-5]|2[0-4]\d|1?\d?\d)\.){3}(?:25[0-5]|2[0-4]\d|1?\d?\d)\b/';
$rewriteSmart = function ($j) use (&$rewriteSmart, $standIn) {   // the number objects, from the stand-in hex
  if (!is_array($j)) return $j;
  foreach ($j as $k => $v) {
    if ($k === 'wwn' && is_array($v) && isset($v['naa'], $v['oui'], $v['id'])) { $h = dechex((int)$v['naa']) . sprintf('%06x', $v['oui']) . sprintf('%09x', $v['id']);
      if (isset($standIn[$h])) { $n = $standIn[$h]; $j[$k] = ['naa' => hexdec($n[0]), 'oui' => hexdec(substr($n, 1, 6)), 'id' => hexdec(substr($n, 7))] + $v; } }
    elseif ($k === 'eui64' && is_array($v) && isset($v['oui'], $v['ext_id'])) { $h = sprintf('%06x', $v['oui']) . sprintf('%010x', $v['ext_id']);
      if (isset($standIn[$h])) { $n = $standIn[$h]; $j[$k] = ['oui' => hexdec(substr($n, 0, 6)), 'ext_id' => hexdec(substr($n, 6))] + $v; } }
    elseif (is_array($v)) $j[$k] = $rewriteSmart($v);
  }
  return $j;
};
if ($o['anon']) foreach ($files as $f => [$t, $e]) {
  if (($e['kind'] ?? '') === 'smartctl' && is_array($j = json_decode($t, true)) && ($enc = json_encode($rewriteSmart($j), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) !== false) $t = "$enc\n";
  $t = strtr($t, $hexMap);
  if ($textRe) $t = $must(preg_replace_callback($textRe, function ($m) use ($textSubLc) { return $textSubLc[strtolower($m[1])]; }, $t));
  if ($tokRe) $t = $must(preg_replace_callback($tokRe, function ($m) use ($textTokLc) { return $textTokLc[strtolower($m[1])]; }, $t));
  if ($tokReL) foreach (CAP_LABEL_FIELDS as $pat) $t = $must(preg_replace_callback($pat, function ($m) use ($tokReL, $textTokLLc, $must) {
    return $m[1] . $must(preg_replace_callback($tokReL, function ($k) use ($textTokLLc) { return $textTokLLc[strtolower($k[1])]; }, $m[2])) . $m[3]; }, $t));
  $t = $must(preg_replace($macRe, '02:00:00:00:00:00', $t));
  $t = $must(preg_replace($ipRe, '192.0.2.1', $t));
  $files[$f][0] = $t;
}
/* 2. verify, fail closed: no collected identifier may be left in any file, in any form */
$left = [];
if ($o['anon']) foreach ($files as $f => [$t, $e]) {
  // the content decoded every way it can be encoded: raw, JSON strings, udev \xNN, backslash escapes, H: hex
  $corpus = $t . "\n" . $udevDecode($t) . "\n" . preg_replace('/\\\\(.)/s', '$1', $t) . "\n";
  $j = json_decode($t, true);
  if (is_array($j)) array_walk_recursive($j, function ($v) use (&$corpus) { if (is_string($v)) $corpus .= "$v\n"; });
  if (preg_match_all('/^H: [^=]+=([0-9a-fA-F]+)$/m', $t, $hm)) foreach ($hm[1] as $x) $corpus .= (string)@hex2bin(strlen($x) % 2 ? "0$x" : $x) . "\n";
  if (($e['kind'] ?? '') === 'smartctl') { $nums = []; $smartJson($j, function ($v, $kind) use (&$nums) { $nums[] = $v; }); $corpus .= implode("\n", $nums) . "\n"; }
  $labels = '';   // the label fields of the file, as plain text, for the short and generic labels
  foreach (CAP_LABEL_FIELDS as $pat) if (preg_match_all($pat, $t, $lm)) foreach ($lm[2] as $x) { $d = json_decode("\"$x\""); $labels .= $x . "\n" . $udevDecode($x) . "\n" . preg_replace('/\\\\(.)/s', '$1', $x) . "\n" . (is_string($d) ? $d : '') . "\n"; }
  $norm = $normText($corpus);
  $alnumCorpus = $alnum($corpus);   // backstop: only letters and digits on both sides (udev drops and replaces characters)
  foreach ($secrets as $s) {
    if ($s['shape'] === 'hex') $hit = strpos($norm, $s['h']) !== false;
    elseif (isset($exceptions[$s['v']]) && $isException($s['v'])) {
      $r = preg_match('/(?<![A-Za-z0-9])' . preg_quote($s['v'], '/') . '(?![A-Za-z0-9])/i', $exceptions[$s['v']] === 'label' ? $labels : $corpus);
      if ($r === false) $left[] = "$f: could not be searched for a {$s['kind']} identifier"; $hit = $r === 1;
    }
    // the ASCII-letters-and-digits backstop only where that leaves enough to search for; never instead of the main check
    else $hit = strpos($norm, $normText($s['v'])) !== false || strlen($an = $alnum($s['v'])) >= 6 && strpos($alnumCorpus, $an) !== false;
    if ($hit) $left[] = "$f: a {$s['kind']} identifier";
  }
  if (preg_match($macRe, str_replace('02:00:00:00:00:00', '', $t))) $left[] = "$f: a MAC address";
  // more than six separated bytes: one of the stand-ins, or a fill value (one byte repeated), or an identifier no rule collected
  if (preg_match_all($longHexRe, $t, $lh)) foreach ($lh[0] as $x) { $x = strtolower(preg_replace('/[:-]/', '', $x));
    if (!in_array($x, $standIn, true) && !preg_match('/^([0-9a-f]{2})\1+$/', $x)) $left[] = "$f: a run of more than six hex bytes that no rule replaced"; }
}
/* the names of the files and their manifest entries (device, command, mount) are published too: an identifier in one of them (a file named
 * after a serial) is as much a leak as one in a file (short and generic values are left out: they are whole-token words, not names) */
if ($o['anon']) {
  $meta = ''; foreach ($files as $f => [$t, $e]) $meta .= "$f\n" . implode("\n", array_filter($e, 'is_string')) . "\n";
  $mnorm = $normText($meta);
  foreach ($secrets as $s) {
    if ($s['shape'] === 'text' && isset($exceptions[$s['v']])) continue;
    if ($s['shape'] === 'hex' ? strpos($mnorm, $s['h']) !== false : strpos($mnorm, $normText($s['v'])) !== false) $left[] = "a file name or manifest entry: a {$s['kind']} identifier";
  }
}
if ($left) { fwrite(STDERR, "anonymisation incomplete, nothing written:\n  " . implode("\n  ", array_unique($left)) . "\n"); exit(3); }

$counts = array_count_values(array_column($secrets, 'kind'));
/* the OS: Unraid's version file, else os-release (NAME, VERSION_ID), else "Linux" */
$osr = []; foreach (explode("\n", (string)@file_get_contents("$R/etc/os-release")) as $l) if (preg_match('/^([A-Z_]+)=("?)(.*)\2$/', $l, $mm)) $osr[$mm[1]] = $mm[3];
$os = is_file("$R/etc/unraid-version") ? ['Unraid', preg_match('/version="([^"]+)"/', (string)@file_get_contents("$R/etc/unraid-version"), $mm) ? $mm[1] : null]
  : [$osr['NAME'] ?? 'Linux', $osr['VERSION_ID'] ?? null];
$platforms = []; foreach ($files as [$t, $e]) if (isset($e['platform'])) $platforms[$e['platform']] = true;
$ascii = function (string $s): string { return (string)preg_replace('/[^\x20-\x7e]/', '?', $s); };   // stderr text in the manifest: printable ASCII
$sde = getenv('SOURCE_DATE_EPOCH');
$m = ['format' => 'hwfx', 'format_version' => 2, 'id' => $o['id'] ?? 'captured-host', 'description' => 'TODO: one line on what this host shows',
  'source' => 'captured', 'written' => gmdate('Y-m-d', $sde !== false && ctype_digit($sde) ? (int)$sde : time()),
  'os' => ['name' => $ascii($os[0]), 'version' => $os[1] === null ? null : $ascii($os[1]), 'kernel' => $ascii(trim((string)@file_get_contents("$R/proc/sys/kernel/osrelease"))) ?: null],
  'tools' => [], 'anonymised' => $o['anon'] ? ['replaced' => $counts, 'mac' => 'replaced by 02:00:00:00:00:00', 'ipv4' => 'replaced by 192.0.2.1',
    'dmi' => isset($files['dmidecode.txt']) ? 'sysfs: serials, UUID and asset tags not read; dmidecode.txt: replaced' : 'serials, UUID and asset tags not read',
    'token_only' => array_values(array_map(function ($v, $k) { return "$k: " . strlen($v) . ' characters, short, generic or a model name: replaced and checked as a whole token only'; }, array_keys($exceptions), $exceptions))] : 'no (--keep-ids)',
  'warnings' => array_map($ascii, $warn), 'platforms' => array_keys($platforms), 'files' => []];
if ($o['cmd']) foreach (['lsblk' => ['lsblk', '--version'], 'smartctl' => ['smartctl', '--version'], 'nvme' => ['nvme', 'version'], 'dmidecode' => ['dmidecode', '--version']] as $k => $argv) { [$t] = $run($argv); if ($t !== null) $m['tools'][$k] = $ascii((string)strtok(trim($t), "\n")); }
foreach ($files as $f => [$t, $e]) $m['files'][] = ['path' => $f] + $e;
$mj = json_encode($m, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
if ($mj === false) { fwrite(STDERR, "cannot encode the manifest: " . json_last_error_msg() . "; nothing written\n"); exit(2); }
$wfail = function ($what) { fwrite(STDERR, "cannot write $what (the output directory is incomplete)\n"); exit(2); };
if (!@mkdir($out, 0755, true)) $wfail($out);
foreach ($files as $f => [$t, $e]) { if (!is_dir(dirname("$out/$f")) && !@mkdir(dirname("$out/$f"), 0755, true)) $wfail(dirname("$out/$f")); if (file_put_contents("$out/$f", $t) === false) $wfail("$out/$f"); }
if (file_put_contents("$out/manifest.json", "$mj\n") === false) $wfail("$out/manifest.json");
fwrite(STDERR, "wrote $out: " . count($files) . " files, " . count($devs) . " sysfs records, " . count($secrets) . " identifiers replaced" . ($exceptions ? ', ' . count($exceptions) . ' short or generic ones as whole tokens only (listed in the manifest)' : '') . ($warn ? "; warnings:\n  " . implode("\n  ", $warn) : '') . "\n");

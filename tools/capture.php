<?php
/* SPDX-License-Identifier: CC0-1.0
 * capture.php OUT-DIR [--id NAME] [--root DIR] [--no-commands] [--smart] [--probe] [--keep-ids]
 * Records the storage hardware of THIS host into OUT-DIR in the format of this repository (manifest.json + files), read-only:
 *   sysfs.umockdev   every block device and its parents, the ata ports/links/SCSI hosts of their controllers, DMI
 *                    (umockdev text format, written here because umockdev-record is not on Unraid)
 *   lsblk.json       lsblk --json --output-all --bytes
 *   lspci.txt        lspci -nn -vmm -D
 *   smartctl/<dev>.json  smartctl --json=o -x -n standby (only with --smart; drives in standby are skipped, never woken)
 *   blkid.export     blkid -p -o export (only with --probe: it READS every device, which spins up sleeping drives)
 *   unraid/          /var/local/emhttp/disks.ini, devs.ini and smart/* when present (Unraid's own state files)
 * Then it anonymises every file the same way: drive serials, WWNs, file system / partition / table UUIDs, the host name,
 * DMI serials and asset tags (not read at all), MAC and IPv4 addresses. A value found in any source is replaced in every
 * file with the same stand-in. Afterwards each original value is searched for again: one left anywhere = exit 3, and
 * OUT-DIR is removed. Review the result before sharing it; the manifest says what was replaced.
 * --root DIR reads DIR/sys, DIR/dev, DIR/var instead of / (to re-capture a fixture tree); --no-commands runs no command;
 * --keep-ids skips anonymisation (only for tests on trees that hold no real data).
 * Needs PHP 7.2+ (Unraid 6.7 and later have it). Writes only OUT-DIR. */

$o = ['id' => null, 'root' => '', 'cmd' => true, 'smart' => false, 'probe' => false, 'anon' => true];
$args = array_slice($argv, 1); $out = null;
for ($i = 0; $i < count($args); $i++) {
  switch ($args[$i]) {
    case '--id': $o['id'] = $args[++$i] ?? ''; break;
    case '--root': $o['root'] = rtrim($args[++$i] ?? '', '/'); break;
    case '--no-commands': $o['cmd'] = false; break;
    case '--smart': $o['smart'] = true; break;
    case '--probe': $o['probe'] = true; break;
    case '--keep-ids': $o['anon'] = false; break;
    default: if ($out === null && $args[$i] !== '' && $args[$i][0] !== '-') $out = $args[$i]; else { fwrite(STDERR, "unknown argument {$args[$i]}\n"); exit(2); }
  }
}
if ($out === null) { fwrite(STDERR, "usage: capture.php OUT-DIR [--id NAME] [--root DIR] [--no-commands] [--smart] [--probe] [--keep-ids]\n"); exit(2); }
if (file_exists($out)) { fwrite(STDERR, "$out exists; give a new directory\n"); exit(2); }
$R = $o['root'];
$S = "$R/sys";

/* attributes never recorded: binary or large (config space, ROMs), volatile (power, statistics), or identifying (VPD pages
 * hold serials and WWNs; DMI serials, UUID and asset tags) */
const CAP_SKIP = '#^(config|rom|resource\d*(_wc)?|vpd|vpd_pg\w+|inquiry|wwid|uevent|subsystem|remove|rescan|reset|power(/.*)?|trace/.*|integrity/.*|mq/.*|stat|inflight|'
  . 'msi_irqs/.*|label|product_serial|product_uuid|board_serial|chassis_serial|board_asset_tag|chassis_asset_tag|modalias|unique_id|'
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
$um = "# umockdev text format (https://github.com/martinpitt/umockdev), written by tools/capture.php\n";
foreach ($devs as $p => $d) {
  $um .= "\nP: $p\n";
  if ($d['N'] !== null) $um .= "N: {$d['N']}\n";
  foreach ($d['S'] as $s) $um .= "S: $s\n";
  foreach ($d['E'] as $k => $v) $um .= "E: $k=$v\n";
  ksort($d['A']); foreach ($d['A'] as $k => $v) $um .= (strpos($v, "\0") === false && preg_match('//u', $v)) ? "A: $k=" . addcslashes($v, "\\\n") . "\n" : "H: $k=" . bin2hex($v) . "\n";
  ksort($d['L']); foreach ($d['L'] as $k => $v) $um .= "L: $k=$v\n";
}

$files = ['sysfs.umockdev' => [$um, ['kind' => 'umockdev', 'layer' => 'hardware', 'command' => 'tools/capture.php (umockdev-record format)']]];
$run = function (array $argv) { $p = @proc_open($argv, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp);
  if (!is_resource($p)) return [null, 'cannot start']; $so = stream_get_contents($pp[1]); $se = stream_get_contents($pp[2]); fclose($pp[1]); fclose($pp[2]); $rc = proc_close($p);
  return [$rc === 0 ? $so : null, "rc=$rc " . trim($se)]; };
$warn = [];
if ($o['cmd']) {
  foreach ([['lsblk.json', 'lsblk', ['lsblk', '--json', '--output-all', '--bytes']], ['lspci.txt', 'lspci', ['lspci', '-nn', '-vmm', '-D']]] as [$f, $kind, $argv]) {
    [$t, $err] = $run($argv);
    if ($t === null) { $warn[] = implode(' ', $argv) . ": $err"; continue; }
    $files[$f] = [$t, ['kind' => $kind, 'layer' => 'hardware', 'command' => implode(' ', $argv)]];
  }
  if ($o['smart']) foreach (@scandir("$S/block") ?: [] as $b) {
    if (!preg_match('/^(sd[a-z]+|nvme\d+n\d+)$/', $b)) continue;
    [$t, $err] = $run(['smartctl', '--json=o', '-x', '-n', 'standby', "/dev/$b"]);
    $j = json_decode((string)$t, true);
    if ($t === null && !is_array($j)) { $warn[] = "smartctl /dev/$b: $err (2 = could not open: run as root, or the drive is in standby and was skipped on purpose)"; continue; }
    $files["smartctl/$b.json"] = [$t, ['kind' => 'smartctl', 'layer' => 'hardware', 'device' => $b, 'command' => "smartctl --json=o -x -n standby /dev/$b"]];
  }
  if ($o['probe']) {
    $nodes = []; foreach ($devs as $d) if ($d['N'] !== null && preg_match('#^(sd|nvme)#', $d['N'])) $nodes[] = "/dev/{$d['N']}";
    [$t, $err] = $run(array_merge(['blkid', '-p', '-o', 'export'], $nodes));
    if ($t !== null) $files['blkid.export'] = [$t, ['kind' => 'blkid', 'layer' => 'hardware', 'command' => 'blkid -p -o export <nodes>']]; else $warn[] = "blkid: $err";
  }
}
foreach (['disks.ini', 'devs.ini'] as $f) if (is_readable("$R/var/local/emhttp/$f"))
  $files["unraid/$f"] = [file_get_contents("$R/var/local/emhttp/$f"), ['kind' => 'unraid-state', 'layer' => 'unraid-state', 'mount' => "/var/local/emhttp/$f", 'command' => "copy of /var/local/emhttp/$f"]];
foreach (glob("$R/var/local/emhttp/smart/*") ?: [] as $f) if (is_file($f) && preg_match('/^[A-Za-z0-9_.-]+$/', basename($f)))
  $files['unraid/smart/' . basename($f)] = [file_get_contents($f), ['kind' => 'unraid-smart', 'layer' => 'unraid-state', 'mount' => '/var/local/emhttp/smart/' . basename($f), 'command' => 'copy of /var/local/emhttp/smart/' . basename($f)]];

/* ---- anonymisation: collect every identifying value, map each to a stand-in, replace everywhere, then verify ---- */
$secrets = [];   // original => kind
$add = function ($v, string $kind) use (&$secrets) { $v = trim((string)$v); if (strlen($v) >= 4 && !preg_match('/^(0+|none|null|n\/a|unknown|default string|to be filled by o\.e\.m\.)$/i', $v)) $secrets[$v] = $kind; };
foreach ($devs as $d) {
  foreach (['serial' => 'serial', 'wwid' => 'serial'] as $k => $kind) if (isset($d['A'][$k])) $add($d['A'][$k], $kind);
  foreach ($d['E'] as $k => $v) {
    if (preg_match('/^ID_(SERIAL_SHORT|SCSI_SERIAL|WWN|WWN_WITH_EXTENSION|FS_UUID|FS_UUID_ENC|FS_UUID_SUB|FS_UUID_SUB_ENC|PART_TABLE_UUID|PART_ENTRY_UUID|FS_LABEL|FS_LABEL_ENC)$/', $k)) $add($v, strpos($k, 'LABEL') ? 'label' : (strpos($k, 'WWN') ? 'wwn' : (strpos($k, 'SERIAL') ? 'serial' : 'uuid')));
  }
}
$lsj = json_decode($files['lsblk.json'][0] ?? '', true);
$walk = function ($list) use (&$walk, $add) { foreach ($list ?? [] as $b) { foreach (['serial' => 'serial', 'wwn' => 'wwn', 'uuid' => 'uuid', 'ptuuid' => 'uuid', 'partuuid' => 'uuid', 'label' => 'label', 'partlabel' => 'label'] as $k => $kind) if (isset($b[$k])) $add($b[$k], $kind); $walk($b['children'] ?? []); } };
$walk($lsj['blockdevices'] ?? []);
foreach ($files as $f => [$t, $e]) if (($e['kind'] ?? '') === 'unraid-state') foreach (explode("\n", $t) as $line) if (preg_match('/^id="(.+)_([^_"]+)"$/', $line, $m)) $add($m[2], 'serial');
$host = trim((string)@file_get_contents("$R/proc/sys/kernel/hostname")) ?: ($R === '' ? php_uname('n') : '');
if ($host !== '' && strtolower($host) !== 'tower') $secrets[$host] = 'hostname';   // "Tower" is Unraid's default name
$labelsKeep = ['UNRAID'];   // the Unraid flash label is the same on every server
foreach ($labelsKeep as $k) unset($secrets[$k]);
$map = [];
foreach ($secrets as $v => $kind) {
  $h = strtoupper(substr(hash('sha256', "hwfx|$kind|$v"), 0, 12));
  switch ($kind) {
    case 'uuid': $map[$v] = preg_match('/^[0-9a-f-]{36}$/i', $v) ? substr($h, 0, 8) . '-0000-4000-8000-' . strtolower(substr(hash('sha256', $v), 0, 12)) : substr(strtolower($h), 0, strlen($v)); $map[$v] = strtolower($map[$v]); break;
    case 'wwn': $map[$v] = (stripos($v, '0x') === 0 ? '0x' : '') . '5000000' . strtolower(substr(hash('sha256', $v), 0, max(1, strlen(preg_replace('/^0x/i', '', $v)) - 7))); break;
    case 'hostname': $map[$v] = 'host-example'; break;
    case 'label': $map[$v] = 'label' . substr(strtolower($h), 0, 4); break;
    default: $map[$v] = 'EX' . substr($h, 0, max(4, min(10, strlen($v) - 2)));
  }
}
uksort($map, function ($a, $b) { return strlen($b) - strlen($a); });   // longest first: a serial inside a longer id goes with it
$macRe = '/\b(?:[0-9a-f]{2}[:-]){5}[0-9a-f]{2}\b/i';
$ipRe = '/\b(?:(?:25[0-5]|2[0-4]\d|1?\d?\d)\.){3}(?:25[0-5]|2[0-4]\d|1?\d?\d)\b/';
if ($o['anon']) foreach ($files as $f => [$t, $e]) {
  $t = strtr($t, $map);
  $t = preg_replace($macRe, '02:00:00:00:00:00', $t);
  $t = preg_replace($ipRe, '192.0.2.1', $t);
  $files[$f][0] = $t;
}
/* verify, fail closed: no original value may remain anywhere */
$left = [];
if ($o['anon']) foreach ($files as $f => [$t, $e]) {
  foreach ($map as $v => $_) if (stripos($t, $v) !== false) $left[] = "$f: a " . $secrets[$v] . ' value';
  if (preg_match($macRe, preg_replace('/02:00:00:00:00:00/', '', $t))) $left[] = "$f: a MAC address";
}
if ($left) { fwrite(STDERR, "anonymisation incomplete, nothing written:\n  " . implode("\n  ", array_unique($left)) . "\n"); exit(3); }

$counts = array_count_values($secrets);
$m = ['format' => 'unraid-hardware-fixtures', 'format_version' => 1, 'id' => $o['id'] ?? 'captured-host', 'description' => 'TODO: one line on what this host shows',
  'source' => 'captured', 'written' => date('Y-m-d'),
  'os' => ['name' => is_file("$R/etc/unraid-version") ? 'Unraid' : 'Linux', 'version' => preg_match('/version="([^"]+)"/', (string)@file_get_contents("$R/etc/unraid-version"), $mm) ? $mm[1] : null,
           'kernel' => trim((string)@file_get_contents("$R/proc/sys/kernel/osrelease")) ?: null],
  'tools' => [], 'anonymised' => $o['anon'] ? ['replaced' => $counts, 'mac' => 'replaced by 02:00:00:00:00:00', 'ipv4' => 'replaced by 192.0.2.1', 'dmi' => 'serials, UUID and asset tags not read'] : 'no (--keep-ids)',
  'warnings' => $warn, 'files' => []];
if ($o['cmd']) foreach (['lsblk' => ['lsblk', '--version'], 'smartctl' => ['smartctl', '--version']] as $k => $argv) { [$t] = $run($argv); if ($t !== null) $m['tools'][$k] = strtok(trim($t), "\n"); }
mkdir($out, 0755, true);
foreach ($files as $f => [$t, $e]) { @mkdir(dirname("$out/$f"), 0755, true); file_put_contents("$out/$f", $t); $m['files'][] = ['path' => $f] + $e; }
file_put_contents("$out/manifest.json", json_encode($m, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
fwrite(STDERR, "wrote $out: " . count($files) . " files, " . count($devs) . " sysfs records, " . count($map) . " values replaced" . ($warn ? "; warnings:\n  " . implode("\n  ", $warn) : '') . "\n");

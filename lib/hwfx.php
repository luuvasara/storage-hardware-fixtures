<?php
/* SPDX-License-Identifier: CC0-1.0
 * hwfx.php - load a host of unraid-hardware-fixtures into a directory that looks like that host's / (sys, dev, and the
 * files the manifest gives a "mount" path), for code that takes a root prefix (DRIVEMAP_ROOT and the like).
 *
 *   require 'lib/hwfx.php';
 *   $m = hwfx_load('hosts/jbod-16bay', '/tmp/root');                       // every layer
 *   $m = hwfx_load('hosts/jbod-16bay', '/tmp/root', ['layers' => ['hardware']]);
 *   $j = hwfx_json('hosts/jbod-16bay', 'lsblk');                           // a file of the host by its kind
 *
 * sys/ is built from the host's umockdev recording (the text format of umockdev-record, https://github.com/martinpitt/umockdev):
 *   P: device path under /sys      A: attribute=value (C escapes)  H: attribute=hex bytes   L: link=target
 *   E: udev property               N: device node under /dev       S: link to the node, under /dev
 * Besides the device directories, the loader makes what the kernel would: /sys/block/<disk>, /sys/bus/<bus>/devices/<dev>,
 * /sys/class/<class>/<dev> and the "subsystem" view of each, and /dev nodes (empty files) with their S: links.
 * Nothing outside $root is written; files already in $root stay unless the host has the same path. PHP 7.2+ (the oldest PHP of Unraid 6.7). */

const HWFX_FORMAT = 1;
const HWFX_BUSES = ['pci', 'usb', 'scsi', 'nvme-subsystem', 'platform', 'virtio', 'acpi'];

function hwfx_manifest(string $host): array {
  $f = "$host/manifest.json";
  $m = json_decode((string)@file_get_contents($f), true);
  if (!is_array($m)) throw new RuntimeException("hwfx: no readable manifest at $f");
  if (($m['format'] ?? null) !== 'unraid-hardware-fixtures' || (int)($m['format_version'] ?? 0) !== HWFX_FORMAT)
    throw new RuntimeException("hwfx: $f is not format unraid-hardware-fixtures version " . HWFX_FORMAT);
  foreach ($m['files'] ?? [] as $i => $e) {
    $p = (string)($e['path'] ?? '');
    if ($p === '' || strpos($p, '..') !== false || $p[0] === '/') throw new RuntimeException("hwfx: $f: files[$i] has a bad path");
    if (!is_file("$host/$p")) throw new RuntimeException("hwfx: $f: files[$i] $p is missing");
  }
  return $m;
}

/* the files of a kind ("umockdev", "lsblk", "blkid", "smartctl", "unraid-state", ...), as manifest entries */
function hwfx_files(string $host, string $kind): array {
  return array_values(array_filter(hwfx_manifest($host)['files'] ?? [], function ($e) use ($kind) { return ($e['kind'] ?? '') === $kind; }));
}

function hwfx_text(string $host, string $kind): string {
  $f = hwfx_files($host, $kind);
  if (count($f) !== 1) throw new RuntimeException("hwfx: $host has " . count($f) . " files of kind $kind, want 1");
  return (string)file_get_contents("$host/{$f[0]['path']}");
}

function hwfx_json(string $host, string $kind): array {
  $j = json_decode(hwfx_text($host, $kind), true);
  if (!is_array($j)) throw new RuntimeException("hwfx: $host: the $kind file is not JSON");
  return $j;
}

/* blkid -p -o export output: [DEVNAME => [KEY => value]] */
function hwfx_blkid(string $host): array {
  $out = [];
  foreach (preg_split('/\n\s*\n/', trim(hwfx_text($host, 'blkid'))) as $blk) {
    $r = [];
    foreach (explode("\n", $blk) as $l) if (strpos($l, '=') !== false) { [$k, $v] = explode('=', $l, 2); $r[$k] = $v; }
    if (isset($r['DEVNAME'])) { $d = $r['DEVNAME']; unset($r['DEVNAME']); $out[$d] = $r; }
  }
  return $out;
}

/* umockdev text -> [path => ['A' => [name => bytes], 'L' => [name => target], 'E' => [k => v], 'N' => node|null, 'S' => [links]]]
 * Records of the same path (a parent recorded with each child) are merged. */
function hwfx_parse_umockdev(string $text): array {
  $devs = []; $cur = null;
  foreach (explode("\n", $text) as $n => $line) {
    $line = rtrim($line, "\r");
    if ($line === '' || $line[0] === '#') { if ($line === '') $cur = null; continue; }
    if (strlen($line) < 3 || $line[1] !== ':' || $line[2] !== ' ') throw new RuntimeException('hwfx: umockdev line ' . ($n + 1) . ': no "X: " prefix');
    $t = $line[0]; $v = substr($line, 3);
    if ($t === 'P') {
      if (strpos($v, '/devices/') !== 0 || strpos($v, '..') !== false) throw new RuntimeException('hwfx: umockdev line ' . ($n + 1) . ": bad path $v");
      $cur = $v; $devs[$cur] = $devs[$cur] ?? ['A' => [], 'L' => [], 'E' => [], 'N' => null, 'S' => []];
      continue;
    }
    if ($cur === null) throw new RuntimeException('hwfx: umockdev line ' . ($n + 1) . ': no P: line before it');
    switch ($t) {
      case 'A': case 'H': case 'L': case 'E':
        $eq = strpos($v, '=');
        if ($eq === false) throw new RuntimeException('hwfx: umockdev line ' . ($n + 1) . ': no "="');
        $k = substr($v, 0, $eq); $val = substr($v, $eq + 1);
        if ($k === '' || strpos($k, '..') !== false || $k[0] === '/') throw new RuntimeException('hwfx: umockdev line ' . ($n + 1) . ": bad name $k");
        if ($t === 'A') $devs[$cur]['A'][$k] = stripcslashes($val);
        elseif ($t === 'H') $devs[$cur]['A'][$k] = (string)hex2bin(preg_replace('/\s+/', '', $val));
        elseif ($t === 'L') $devs[$cur]['L'][$k] = $val;
        else $devs[$cur]['E'][$k] = $val;
        break;
      case 'N': $devs[$cur]['N'] = explode('=', $v, 2)[0]; break;
      case 'S': $devs[$cur]['S'][] = $v; break;
      default: throw new RuntimeException('hwfx: umockdev line ' . ($n + 1) . ": unknown type $t");
    }
  }
  return $devs;
}

function hwfx_put(string $f, string $v): void {
  if (!is_dir(dirname($f)) && !@mkdir(dirname($f), 0755, true) && !is_dir(dirname($f))) throw new RuntimeException("hwfx: cannot create " . dirname($f));
  if (file_put_contents($f, $v) === false) throw new RuntimeException("hwfx: cannot write $f");
}

function hwfx_link(string $target, string $link): void {
  if (is_link($link)) return;
  if (!is_dir(dirname($link))) mkdir(dirname($link), 0755, true);
  if (!symlink($target, $link)) throw new RuntimeException("hwfx: cannot link $link");
}

/* relative path from directory $from to $to (both absolute, under the same root) */
function hwfx_rel(string $from, string $to): string {
  $a = explode('/', trim($from, '/')); $b = explode('/', trim($to, '/'));
  while ($a && $b && $a[0] === $b[0]) { array_shift($a); array_shift($b); }
  return str_repeat('../', count($a)) . implode('/', $b);
}

function hwfx_build_sys(array $devs, string $root): void {
  foreach ($devs as $p => $d) {
    $dir = "$root/sys$p";
    if (!is_dir($dir)) mkdir($dir, 0755, true);
    foreach ($d['A'] as $k => $v) hwfx_put("$dir/$k", substr($v, -1) === "\n" ? $v : "$v\n");
    foreach ($d['L'] as $k => $t) hwfx_link($t, "$dir/$k");
    // uevent as the kernel writes it: no SUBSYSTEM line (that is the "subsystem" link), DEVNAME without /dev/
    $ue = '';
    foreach ($d['E'] as $k => $v) if ($k !== 'SUBSYSTEM') $ue .= "$k=" . ($k === 'DEVNAME' && strpos($v, '/dev/') === 0 ? substr($v, 5) : $v) . "\n";
    if ($d['E']) hwfx_put("$dir/uevent", $ue);
    $sub = $d['E']['SUBSYSTEM'] ?? '';
    $name = basename($p);
    if ($sub !== '') hwfx_link(hwfx_rel($dir, "$root/sys/" . (in_array($sub, HWFX_BUSES, true) ? "bus/$sub" : "class/$sub")), "$dir/subsystem");
    if ($sub === 'block') {
      if (($d['E']['DEVTYPE'] ?? '') === 'disk') hwfx_link(hwfx_rel("$root/sys/block", $dir), "$root/sys/block/$name");
      hwfx_link(hwfx_rel("$root/sys/class/block", $dir), "$root/sys/class/block/$name");
    } elseif ($sub !== '' && in_array($sub, HWFX_BUSES, true)) {
      hwfx_link(hwfx_rel("$root/sys/bus/$sub/devices", $dir), "$root/sys/bus/$sub/devices/$name");
    } elseif ($sub !== '') {
      hwfx_link(hwfx_rel("$root/sys/class/$sub", $dir), "$root/sys/class/$sub/$name");
    }
    if (isset($d['L']['driver'])) { $drv = realpath($dir . '/' . dirname($d['L']['driver'])) ?: null; if ($drv === null) @mkdir(dirname("$dir/{$d['L']['driver']}"), 0755, true); @mkdir("$dir/{$d['L']['driver']}", 0755, true); }
  }
}

function hwfx_build_dev(array $devs, string $root): void {
  foreach ($devs as $p => $d) {
    if ($d['N'] === null) continue;
    $node = "$root/dev/{$d['N']}";
    if (!is_file($node)) hwfx_put($node, '');
    foreach ($d['S'] as $s) hwfx_link(hwfx_rel(dirname("$root/dev/$s"), $node), "$root/dev/$s");
  }
}

/* hwfx_load(host dir, root dir, ['layers' => [...]]): returns the manifest. Layers: "hardware" (sys, dev) and the layer
 * names of the manifest's files that have a "mount" path (e.g. "unraid-state"); default: every layer. */
function hwfx_load(string $host, string $root, array $opt = []): array {
  $m = hwfx_manifest($host);
  if (file_exists($root) && !is_dir($root)) throw new RuntimeException("hwfx: $root is not a directory");
  if (!is_dir($root)) mkdir($root, 0755, true);
  $layers = $opt['layers'] ?? null;
  $want = function (string $l) use ($layers) { return $layers === null || in_array($l, $layers, true); };
  if ($want('hardware')) {
    $devs = [];
    foreach (hwfx_files($host, 'umockdev') as $e) $devs = array_replace_recursive($devs, hwfx_parse_umockdev((string)file_get_contents("$host/{$e['path']}")));
    ksort($devs);   // parents before children
    hwfx_build_sys($devs, $root);
    hwfx_build_dev($devs, $root);
  }
  foreach ($m['files'] as $e) {
    if (!isset($e['mount']) || !$want((string)($e['layer'] ?? 'hardware'))) continue;
    $to = (string)$e['mount'];
    if ($to === '' || $to[0] !== '/' || strpos($to, '..') !== false) throw new RuntimeException("hwfx: bad mount $to");
    hwfx_put("$root$to", (string)file_get_contents("$host/{$e['path']}"));
  }
  return $m;
}

<?php
/* SPDX-License-Identifier: CC0-1.0
 * The loader treats a host as untrusted input (hosts come from contributors): every path in the manifest and the umockdev
 * file must stay below the root, link targets must be relative and resolve inside the root, SUBSYSTEM is one name, and no
 * write, mkdir or symlink goes through a symlink. Each case is a small host; it must be refused (an exception) and nothing
 * may appear outside the root. Control: a clean host of the same shape loads. Run: php tests/hostile-test.php */
require __DIR__ . '/../lib/hwfx.php';
$fail = 0; $is = function ($what, $ok) use (&$fail) { echo ($ok ? 'ok   ' : 'FAIL ') . "$what\n"; if (!$ok) $fail = 1; };
$W = __DIR__ . '/.work/hostile'; exec('rm -rf ' . escapeshellarg($W)); mkdir($W, 0755, true);
$mk = function (string $name, string $um, array $extraFiles = [], array $entries = []) use ($W) {
  $h = "$W/$name/host"; mkdir($h, 0755, true);
  file_put_contents("$h/sysfs.umockdev", $um);
  foreach ($extraFiles as $p => $c) { @mkdir(dirname("$h/$p"), 0755, true); file_put_contents("$h/$p", $c); }
  file_put_contents("$h/manifest.json", json_encode(['format' => 'unraid-hardware-fixtures', 'format_version' => 1, 'id' => $name, 'source' => 'example',
    'files' => array_merge([['path' => 'sysfs.umockdev', 'kind' => 'umockdev', 'layer' => 'hardware']], $entries)]));
  return $h;
};
$outside = function (string $name) use ($W) {   // anything created next to root/ and host/ (the attacker's targets) is an escape
  $n = 0; foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$W/$name", FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $f) {
    $rel = substr($f->getPathname(), strlen("$W/$name/"));
    if (strpos($rel, 'root/') !== 0 && $rel !== 'root' && strpos($rel, 'host') !== 0 && strpos($rel, 'outside') !== 0) $n++;
  }
  return $n + (is_dir("$W/$name/outside") ? count(array_diff(scandir("$W/$name/outside"), ['.', '..', 'keep'])) : 0);
};
$ok = "P: /devices/pci0000:00/0000:00:17.0\nE: SUBSYSTEM=pci\nA: vendor=0x8086\nL: driver=../../../bus/pci/drivers/ahci\n";
$cases = [
  'manifest path ..' => [$ok, [], [['path' => '../x', 'kind' => 'x']]],
  'manifest path segment ..' => [$ok, ['a/b' => 'x'], [['path' => 'a/../../x', 'kind' => 'x']]],
  'mount with ..' => [$ok, ['f' => 'pwned'], [['path' => 'f', 'kind' => 'x', 'layer' => 'hardware', 'mount' => '/../escaped-mount']]],
  'mount relative' => [$ok, ['f' => 'pwned'], [['path' => 'f', 'kind' => 'x', 'layer' => 'hardware', 'mount' => 'escaped-mount']]],
  'P: with ..' => ["P: /devices/../../escaped-p\nE: SUBSYSTEM=pci\nA: x=1\n"],
  'A: name ..' => ["P: /devices/a\nE: SUBSYSTEM=pci\nA: ../../../../escaped-a=1\n"],
  'A: name absolute' => ["P: /devices/a\nE: SUBSYSTEM=pci\nA: /tmp/escaped-abs=1\n"],
  'H: name ..' => ["P: /devices/a\nE: SUBSYSTEM=pci\nH: ../../../../escaped-h=00\n"],
  'L: name ..' => ["P: /devices/a\nE: SUBSYSTEM=pci\nL: ../../../../escaped-l=../b\n"],
  'L: absolute target' => ["P: /devices/a\nE: SUBSYSTEM=pci\nL: x=/etc\n"],
  'L: target outside root' => ["P: /devices/a\nE: SUBSYSTEM=pci\nL: x=../../../../outside\n"],
  'L: target outside, then written through' => ["P: /devices/a\nE: SUBSYSTEM=pci\nL: x=../../../../outside\n\nP: /devices/a/x/y\nE: SUBSYSTEM=pci\nA: z=pwned\n"],
  'L: .. after a name' => ["P: /devices/a\nE: SUBSYSTEM=pci\nL: x=../b/../../../..\n"],
  'N: with ..' => ["P: /devices/a\nE: SUBSYSTEM=block\nN: ../escaped-n\n"],
  'S: with ..' => ["P: /devices/a\nE: SUBSYSTEM=block\nN: sda\nS: ../../escaped-s\n"],
  'S: absolute' => ["P: /devices/a\nE: SUBSYSTEM=block\nN: sda\nS: /escaped-s\n"],
  'SUBSYSTEM with /' => ["P: /devices/a\nE: SUBSYSTEM=../../../escaped-sub\nA: x=1\n"],
  'SUBSYSTEM ..' => ["P: /devices/a\nE: SUBSYSTEM=..\nA: x=1\n"],
  'A: over an L: of the same device' => ["P: /devices/a\nE: SUBSYSTEM=pci\nL: x=../b\n\nP: /devices/b\nE: SUBSYSTEM=pci\n\nP: /devices/a\nA: x=pwned\n"],
];
foreach ($cases as $name => $c) {
  $key = preg_replace('/\W+/', '-', $name);
  $h = $mk($key, $c[0], $c[1] ?? [], $c[2] ?? []);
  mkdir("$W/$key/outside"); touch("$W/$key/outside/keep");
  $thrown = false;
  try { hwfx_load($h, "$W/$key/root"); } catch (Throwable $e) { $thrown = true; }
  $esc = $outside($key);
  $is("refused: $name" . ($thrown ? '' : ' (loaded!)') . ($esc ? " ($esc paths written outside the root)" : ''), $thrown && $esc === 0);
}
// a symlink planted in the root before loading: nothing may be written through it
$h = $mk('planted', $ok); mkdir("$W/planted/outside"); mkdir("$W/planted/root");
symlink("$W/planted/outside", "$W/planted/root/sys");
$thrown = false; try { hwfx_load($h, "$W/planted/root"); } catch (Throwable $e) { $thrown = true; }
$is('refused: a symlink already in the root is not written through', $thrown && count(scandir("$W/planted/outside")) === 2);
// a host whose subdirectory is a symlink to elsewhere: the file read through it must be refused
$h = $mk('symparent', $ok, [], []); mkdir("$W/symparent/outside"); file_put_contents("$W/symparent/outside/secret", "outside data\n");
symlink("$W/symparent/outside", "$h/unraid");
$m = json_decode(file_get_contents("$h/manifest.json"), true); $m['files'][] = ['path' => 'unraid/secret', 'kind' => 'unraid-state', 'layer' => 'unraid-state', 'mount' => '/var/x'];
file_put_contents("$h/manifest.json", json_encode($m));
$thrown = false; try { hwfx_load($h, "$W/symparent/root"); } catch (Throwable $e) { $thrown = true; }
$is('refused: a host file reached through a symlinked parent directory', $thrown && !file_exists("$W/symparent/root/var/x"));
$thrown = false; try { hwfx_files($h, 'unraid-state'); hwfx_text($h, 'unraid-state'); } catch (Throwable $e) { $thrown = true; }
$is('refused: hwfx_text through a symlinked parent directory', $thrown);
// manifest.json itself a symlink to a file outside the host
$h = $mk('symmanifest', $ok); mkdir("$W/symmanifest/outside"); rename("$h/manifest.json", "$W/symmanifest/outside/manifest.json"); symlink("$W/symmanifest/outside/manifest.json", "$h/manifest.json");
$thrown = false; try { hwfx_manifest($h); } catch (Throwable $e) { $thrown = true; }
$is('refused: manifest.json that is a symlink to outside the host', $thrown);
// control: the clean host loads
$h = $mk('clean', $ok);
$thrown = null; try { hwfx_load($h, "$W/clean/root"); } catch (Throwable $e) { $thrown = $e->getMessage(); }
$is('control: a clean host loads' . ($thrown ? ": $thrown" : ''), $thrown === null && is_file("$W/clean/root/sys/devices/pci0000:00/0000:00:17.0/vendor"));
exit($fail);

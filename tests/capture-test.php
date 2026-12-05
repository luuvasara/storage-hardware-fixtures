<?php
/* SPDX-License-Identifier: CC0-1.0
 * Anonymisation of tools/capture.php on a loaded example host (its serials, WWNs and UUIDs stand in for real ones): with
 * anonymisation no original value may be left in any file, a MAC planted in a recorded attribute is replaced, the same
 * serial gets the same stand-in everywhere. Control: with --keep-ids the same search must find the values (so the check
 * can fail). Run: php tests/capture-test.php */
require __DIR__ . '/../lib/hwfx.php';
/* HWFX_CAPTURE=py runs tools/capture.py instead of tools/capture.php (the same cases, the same expectations) */
$CAP = getenv('HWFX_CAPTURE') === 'py' ? 'python3 ' . escapeshellarg(__DIR__ . '/../tools/capture.py') : 'php ' . escapeshellarg(__DIR__ . '/../tools/capture.php');
echo 'capture: ' . (getenv('HWFX_CAPTURE') === 'py' ? 'tools/capture.py' : 'tools/capture.php') . "\n";
$fail = 0; $is = function ($what, $ok) use (&$fail) { echo ($ok ? 'ok   ' : 'FAIL ') . "$what\n"; if (!$ok) $fail = 1; };
$W = __DIR__ . '/.work/capture'; exec('rm -rf ' . escapeshellarg($W));
$host = __DIR__ . '/../hosts/16bay-sata-jbod';
hwfx_load($host, "$W/root");
file_put_contents(realpath("$W/root/sys/block/sdl/device") . '/vendor', "ATA 00:11:22:33:44:55\n");   // a MAC where none belongs
$orig = [];
$walk = function ($l) use (&$walk, &$orig) { foreach ($l as $b) { foreach (['serial', 'uuid', 'ptuuid'] as $k) if (!empty($b[$k])) $orig[] = $b[$k]; $walk($b['children'] ?? []); } };
$walk(hwfx_json($host, 'lsblk')['blockdevices']);
foreach (hwfx_blkid($host) as $f) foreach (['UUID', 'UUID_SUB'] as $k) if (!empty($f[$k])) $orig[] = $f[$k];
$orig = array_values(array_unique($orig));
$cap = function ($dir, $extra) use ($W, $CAP) { exec("$CAP $W/$dir --root $W/root --no-commands $extra 2>&1", $o, $rc); return $rc; };
$found = function ($dir) use ($W, $orig) { $all = ''; foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$W/$dir", FilesystemIterator::SKIP_DOTS)) as $f) $all .= file_get_contents($f); $n = 0; foreach ($orig as $v) if (stripos($all, $v) !== false) $n++; return [$n, $all]; };
$is('capture with anonymisation exits 0', $cap('anon', '') === 0);
[$n, $all] = $found('anon');
$is('no original serial or UUID left (' . count($orig) . ' values searched)', count($orig) > 10 && $n === 0);
$is('the planted MAC is replaced', strpos($all, '00:11:22:33:44:55') === false && strpos($all, '02:00:00:00:00:00') !== false);
preg_match_all('/^A: serial=(\S+)/m', file_get_contents("$W/anon/sysfs.umockdev"), $m1);
preg_match_all('#^S: disk/by-id/ata-\S+_(EX[0-9A-F]+)$#m', file_get_contents("$W/anon/sysfs.umockdev"), $m2);
$is('stand-ins are consistent: every by-id link carries a stand-in serial', count($m2[1]) === 12 && count(array_unique($m2[1])) === 12);
$is('control: --keep-ids leaves the values, so the search above can fail', $cap('keep', '--keep-ids') === 0 && $found('keep')[0] > 10);
// a relative --root reads the same tree (it is made absolute before sysfs paths are cut from it)
$rel = substr("$W/root", strlen(getcwd()) + 1);
if (strpos("$W/root", getcwd() . '/') === 0) { exec("$CAP $W/relroot --root " . escapeshellarg($rel) . ' --no-commands --keep-ids 2>&1', $o, $rc);
  $is('a relative --root gives the same sysfs.umockdev as an absolute one', $rc === 0 && $cap('absroot', '--keep-ids') === 0 && file_get_contents("$W/relroot/sysfs.umockdev") === file_get_contents("$W/absroot/sysfs.umockdev") && filesize("$W/relroot/sysfs.umockdev") > 1000); }
else $is('relative --root: run from the repository (cwd is not above the work dir)', false);
$m = json_decode(file_get_contents("$W/anon/manifest.json"), true);
$is('manifest says what was replaced', ($m['anonymised']['replaced']['serial'] ?? 0) === 12 && $m['source'] === 'captured');
exit($fail);

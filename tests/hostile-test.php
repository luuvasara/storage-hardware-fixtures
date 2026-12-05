<?php
/* SPDX-License-Identifier: CC0-1.0
 * The loader treats a host as untrusted input (hosts come from contributors): every path in the manifest and the umockdev
 * file must stay below the root, link targets must be relative and resolve inside the root, SUBSYSTEM is one name, and no
 * write, mkdir or symlink goes through a symlink. Each case is a small host; it must be refused (an exception) and nothing
 * may appear outside the root. Control: a clean host of the same shape loads. Run: php tests/hostile-test.php
 * HWFX_LOADER=py runs every case against lib/hwfx.py instead (its command line; refused = exit 1). */
require __DIR__ . '/../lib/hwfx.php';
$py = getenv('HWFX_LOADER') === 'py';
/* load, manifest, text: throw when the loader refuses (PHP: the exception; Python: exit 1 with "hwfx: ...") */
$pyrun = function (array $a) { exec('python3 ' . escapeshellarg(__DIR__ . '/../lib/hwfx.py') . ' ' . implode(' ', array_map('escapeshellarg', $a)) . ' 2>&1', $o, $rc);
  if ($rc === 1 && strpos(implode("\n", $o), 'hwfx: ') !== false) throw new RuntimeException(implode(' ', $o)); if ($rc !== 0) { echo 'FAIL hwfx.py rc=' . $rc . ' ' . implode(' ', $o) . "\n"; exit(1); } };
$load = function ($h, $r) use ($py, $pyrun) { if ($py) $pyrun(['load', $h, $r]); else hwfx_load($h, $r); };
$manifest = function ($h) use ($py, $pyrun) { if ($py) $pyrun(['manifest', $h]); else hwfx_manifest($h); };
$text = function ($h, $k) use ($py, $pyrun) { if ($py) $pyrun(['text', $h, $k]); else hwfx_text($h, $k); };
echo 'loader: ' . ($py ? 'lib/hwfx.py' : 'lib/hwfx.php') . "\n";
$fail = 0; $is = function ($what, $ok) use (&$fail) { echo ($ok ? 'ok   ' : 'FAIL ') . "$what\n"; if (!$ok) $fail = 1; };
$W = __DIR__ . '/.work/hostile'; exec('rm -rf ' . escapeshellarg($W)); mkdir($W, 0755, true);
$mk = function (string $name, string $um, array $extraFiles = [], array $entries = []) use ($W) {
  $h = "$W/$name/host"; mkdir($h, 0755, true);
  file_put_contents("$h/sysfs.umockdev", $um);
  foreach ($extraFiles as $p => $c) { @mkdir(dirname("$h/$p"), 0755, true); file_put_contents("$h/$p", $c); }
  file_put_contents("$h/manifest.json", json_encode(['format' => 'hwfx', 'format_version' => 2, 'id' => $name, 'source' => 'example',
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
  'platform file without a platform' => [$ok, ['platforms/unraid/f' => 'x'], [['path' => 'platforms/unraid/f', 'kind' => 'x', 'layer' => 'unraid-state', 'mount' => '/var/x']]],
  'platform name not the directory' => [$ok, ['platforms/unraid/f' => 'x'], [['path' => 'platforms/unraid/f', 'kind' => 'x', 'layer' => 'unraid-state', 'platform' => 'truenas', 'mount' => '/var/x']]],
  'platform file in the hardware layer' => [$ok, ['platforms/unraid/f' => 'x'], [['path' => 'platforms/unraid/f', 'kind' => 'x', 'layer' => 'hardware', 'platform' => 'unraid', 'mount' => '/var/x']]],
  'platform on a host file' => [$ok, ['f' => 'x'], [['path' => 'f', 'kind' => 'x', 'layer' => 'unraid-state', 'platform' => 'unraid', 'mount' => '/var/x']]],
  'H: odd hex' => ["P: /devices/a\nE: SUBSYSTEM=pci\nH: x=abc\n"],
  'H: not hex' => ["P: /devices/a\nE: SUBSYSTEM=pci\nH: x=zz\n"],
  'line without prefix' => ["P: /devices/a\nE: SUBSYSTEM=pci\nA:x=1\n"],
  'A: before P:' => ["A: x=1\nP: /devices/a\n"],
  'unknown line type' => ["P: /devices/a\nQ: x=1\n"],
  'A: over an L: of the same device' => ["P: /devices/a\nE: SUBSYSTEM=pci\nL: x=../b\n\nP: /devices/b\nE: SUBSYSTEM=pci\n\nP: /devices/a\nA: x=pwned\n"],
];
foreach ($cases as $name => $c) {
  $key = preg_replace('/\W+/', '-', $name);
  $h = $mk($key, $c[0], $c[1] ?? [], $c[2] ?? []);
  mkdir("$W/$key/outside"); touch("$W/$key/outside/keep");
  $thrown = false;
  try { $load($h, "$W/$key/root"); } catch (Throwable $e) { $thrown = true; }
  $esc = $outside($key);
  $is("refused: $name" . ($thrown ? '' : ' (loaded!)') . ($esc ? " ($esc paths written outside the root)" : ''), $thrown && $esc === 0);
}
// a symlink planted in the root before loading: nothing may be written through it
$h = $mk('planted', $ok); mkdir("$W/planted/outside"); mkdir("$W/planted/root");
symlink("$W/planted/outside", "$W/planted/root/sys");
$thrown = false; try { $load($h, "$W/planted/root"); } catch (Throwable $e) { $thrown = true; }
$is('refused: a symlink already in the root is not written through', $thrown && count(scandir("$W/planted/outside")) === 2);
// a host whose subdirectory is a symlink to elsewhere: the file read through it must be refused
$h = $mk('symparent', $ok, [], []); mkdir("$W/symparent/outside"); file_put_contents("$W/symparent/outside/secret", "outside data\n");
mkdir("$h/platforms"); symlink("$W/symparent/outside", "$h/platforms/unraid");
$m = json_decode(file_get_contents("$h/manifest.json"), true); $m['files'][] = ['path' => 'platforms/unraid/secret', 'kind' => 'unraid-state', 'layer' => 'unraid-state', 'platform' => 'unraid', 'mount' => '/var/x'];
file_put_contents("$h/manifest.json", json_encode($m));
$thrown = false; try { $load($h, "$W/symparent/root"); } catch (Throwable $e) { $thrown = true; }
$is('refused: a host file reached through a symlinked parent directory', $thrown && !file_exists("$W/symparent/root/var/x"));
$thrown = false; try { $text($h, 'unraid-state'); } catch (Throwable $e) { $thrown = true; }
$is('refused: hwfx_text through a symlinked parent directory', $thrown);
// manifest.json itself a symlink to a file outside the host
$h = $mk('symmanifest', $ok); mkdir("$W/symmanifest/outside"); rename("$h/manifest.json", "$W/symmanifest/outside/manifest.json"); symlink("$W/symmanifest/outside/manifest.json", "$h/manifest.json");
$thrown = false; try { $manifest($h); } catch (Throwable $e) { $thrown = true; }
$is('refused: manifest.json that is a symlink to outside the host', $thrown);
// malformed manifests: every one refused with the loader's own error (never a crash or a stack trace), by manifest(),
// text() and json() alike
$json = function ($h, $k) use ($py, $pyrun) { if ($py) $pyrun(['json', $h, $k]); else hwfx_json($h, $k); };
$good = ['format' => 'hwfx', 'format_version' => 2, 'id' => 'm', 'source' => 'example', 'files' => [['path' => 'sysfs.umockdev', 'kind' => 'umockdev', 'layer' => 'hardware'], ['path' => 'x.json', 'kind' => 'lsblk', 'layer' => 'hardware']]];
$mal = [
  'not JSON' => '{"format": "hwfx",', 'invalid UTF-8' => "{\"format\": \"hwfx\xff\"}", 'NaN literal' => '{"format": NaN}', 'a JSON list' => '[1, 2]', 'a JSON string' => '"hwfx"',
  'empty file' => '', 'no format' => ['format' => null], 'old format' => ['format' => 'unraid-hardware-fixtures', 'format_version' => 1],
  'version as a string' => ['format_version' => '2'], 'version 2.0' => '2.0', 'version 3' => ['format_version' => 3], 'no files' => ['files' => null], 'files a string' => ['files' => 'sysfs.umockdev'],
  'entry a string' => ['files' => ['sysfs.umockdev']], 'entry without path' => ['files' => [['kind' => 'umockdev']]], 'path a list' => ['files' => [['path' => ['a'], 'kind' => 'x']]],
  'empty mount' => ['files' => [['path' => 'sysfs.umockdev', 'kind' => 'umockdev', 'mount' => '']]], 'mount "/"' => ['files' => [['path' => 'sysfs.umockdev', 'kind' => 'umockdev', 'mount' => '/']]],
  'layer with a slash' => ['files' => [['path' => 'sysfs.umockdev', 'kind' => 'umockdev', 'layer' => 'a/b']]], 'listed file missing' => ['files' => [['path' => 'nothere', 'kind' => 'x']]],
];
foreach ($mal as $name => $c) {
  $key = 'mal-' . preg_replace('/\W+/', '-', $name); $h = "$W/$key/host"; mkdir($h, 0755, true);
  file_put_contents("$h/sysfs.umockdev", $ok); file_put_contents("$h/x.json", "{}");
  if ($c === '2.0') $raw = str_replace('"format_version":2', '"format_version":2.0', json_encode($good)); else $raw = is_array($c) ? json_encode(array_filter($c + $good, function ($v) { return $v !== null; })) : $c;
  file_put_contents("$h/manifest.json", $raw);
  $r = [];
  foreach (['manifest' => function () use ($manifest, $h) { $manifest($h); }, 'text' => function () use ($text, $h) { $text($h, 'lsblk'); }, 'json' => function () use ($json, $h) { $json($h, 'lsblk'); },
            'load' => function () use ($load, $h, $W, $key) { $load($h, "$W/$key/root"); }] as $fn => $call) {
    try { $call(); $r[] = "$fn loaded"; } catch (RuntimeException $e) { if (strpos($e->getMessage(), 'hwfx: ') === false) $r[] = "$fn: " . $e->getMessage(); } catch (Throwable $e) { $r[] = "$fn crashed: " . get_class($e); }
  }
  $is("refused with the loader's error: manifest $name" . ($r ? ' (' . implode('; ', $r) . ')' : ''), !$r);
}
$h = "$W/mal-control/host"; mkdir($h, 0755, true); file_put_contents("$h/sysfs.umockdev", $ok); file_put_contents("$h/x.json", "{}"); file_put_contents("$h/manifest.json", json_encode($good));
$thrown = null; try { $manifest($h); $text($h, 'lsblk'); $json($h, 'lsblk'); $load($h, "$W/mal-control/root"); } catch (Throwable $e) { $thrown = $e->getMessage(); }
$is('control: the manifest the malformed ones are made from loads' . ($thrown ? ": $thrown" : ''), $thrown === null);
// files of a kind: none, two, and one that is not JSON
$h = "$W/kinds/host"; mkdir($h, 0755, true); file_put_contents("$h/sysfs.umockdev", $ok); file_put_contents("$h/a", 'not json'); file_put_contents("$h/b", '{}');
file_put_contents("$h/manifest.json", json_encode(['files' => [['path' => 'sysfs.umockdev', 'kind' => 'umockdev', 'layer' => 'hardware'], ['path' => 'a', 'kind' => 'lsblk'], ['path' => 'a', 'kind' => 'two'], ['path' => 'b', 'kind' => 'two']]] + $good));
foreach ([['none', function () use ($text, $h) { $text($h, 'nothing'); }], ['two', function () use ($text, $h) { $text($h, 'two'); }], ['not JSON', function () use ($json, $h) { $json($h, 'lsblk'); }]] as [$what, $call]) {
  $thrown = false; try { $call(); } catch (RuntimeException $e) { $thrown = strpos($e->getMessage(), 'hwfx: ') !== false; }
  $is("refused: a kind with $what", $thrown);
}
$thrown = null; try { $text($h, 'lsblk'); } catch (Throwable $e) { $thrown = $e->getMessage(); }
$is('control: the same host gives the one file of a kind' . ($thrown ? ": $thrown" : ''), $thrown === null);
// control: the clean host loads
$h = $mk('clean', $ok);
$thrown = null; try { $load($h, "$W/clean/root"); } catch (Throwable $e) { $thrown = $e->getMessage(); }
$is('control: a clean host loads' . ($thrown ? ": $thrown" : ''), $thrown === null && is_file("$W/clean/root/sys/devices/pci0000:00/0000:00:17.0/vendor"));
exit($fail);

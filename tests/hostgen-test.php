<?php
/* SPDX-License-Identifier: CC0-1.0
 * tests/hostgen-test.php - tools/hostgen.php (the example host generators) when a write fails part-way: it must say so (an
 * exception, so the generator's "wrote ..." line is not reached) and the previous fixture must still be there, complete.
 * The failure is a path that cannot be created (an extra file below a path that is itself a file); that fails the same way
 * for any user, root included. Control: the same generator without the clash replaces the old fixture.
 * Run: php tests/hostgen-test.php */
chdir(__DIR__ . '/..');
require 'tools/hostgen.php';
$fail = 0; $is = function ($what, $ok, $detail = '') use (&$fail) { echo ($ok ? 'ok   ' : 'FAIL ') . $what . ($ok ? '' : ($detail === '' ? '' : " [$detail]")) . "\n"; if (!$ok) $fail = 1; };
$W = realpath('tests') . '/.work/hostgen'; exec('rm -rf ' . escapeshellarg($W)); mkdir("$W/hosts/h1", 0755, true);
file_put_contents("$W/hosts/h1/manifest.json", "{\"old\": \"fixture\"}\n"); file_put_contents("$W/hosts/h1/sysfs.umockdev", "P: /devices/old\n");
$gen = function (bool $clash) {
  $h = new HostGen(); $h->dev('/devices/virtual/dmi/id', 'dmi', ['sys_vendor' => 'Example Systems']);
  $h->file('platforms/x/a', "a\n", ['kind' => 'unraid-state', 'layer' => 'x-state']);
  if ($clash) $h->file('platforms/x/a/b', "b\n", ['kind' => 'unraid-state', 'layer' => 'x-state']);   // "a" is a file, so a/b cannot be written
  return $h;
};
$m = ['id' => 'h1', 'source' => 'example'];
$threw = null; try { $gen(true)->write("$W/hosts/h1", $m); } catch (Throwable $t) { $threw = $t; }
$is('a write that fails throws (the generator does not go on to say "wrote")', $threw !== null, 'no exception');
$is('the previous fixture is still there, complete', trim((string)@file_get_contents("$W/hosts/h1/manifest.json")) === '{"old": "fixture"}' && is_file("$W/hosts/h1/sysfs.umockdev"));
$is('no half written directory is left next to it', array_values(array_diff(scandir("$W/hosts"), ['.', '..'])) === ['h1'], implode(',', scandir("$W/hosts")));
$threw = null; try { $gen(false)->write("$W/hosts/h1", $m); } catch (Throwable $t) { $threw = $t; }
$mf = json_decode((string)@file_get_contents("$W/hosts/h1/manifest.json"), true);
$is('control: the same generator without the clash replaces the old fixture', $threw === null && ($mf['id'] ?? '') === 'h1' && !isset($mf['old']) && is_file("$W/hosts/h1/platforms/x/a"), $threw ? $threw->getMessage() : '');
$is('control: nothing but the host is left in hosts/', array_values(array_diff(scandir("$W/hosts"), ['.', '..'])) === ['h1']);
exit($fail);

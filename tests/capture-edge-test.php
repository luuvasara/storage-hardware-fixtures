<?php
/* SPDX-License-Identifier: CC0-1.0
 * tests/capture-edge-test.php - tools/capture.php and tools/capture.py where a capture can end up wrong or incomplete, or
 * let an identifier through: input that cannot be checked (a JSON file cut off, an identifier in a file name), a serial of
 * three characters, labels that are also field names or values in the files (label, disk), more identifiers than one
 * pattern holds, smartctl exiting with a status that only reports the drive's health, blkid stopping at a device without a
 * signature, a command that fills its stderr pipe, an option without its operand.
 * Every case that must refuse expects exit 3 (or 2) and no output directory; every case has a control that must pass
 * (a complete file, a short file name, a long label) so the check can fail. Commands are fakes in tests/.work/edge/bin;
 * nothing on the host is read. Run: php tests/capture-edge-test.php   (HWFX_CAPTURE=py for tools/capture.py) */
chdir(__DIR__ . '/..');
$py = getenv('HWFX_CAPTURE') === 'py';
$tool = $py ? trim((string)shell_exec('command -v python3')) . ' tools/capture.py' : PHP_BINARY . ' tools/capture.php';
echo 'capture: ' . ($py ? 'tools/capture.py' : 'tools/capture.php') . "\n";
$fail = 0; $is = function ($what, $ok, $detail = '') use (&$fail) { echo ($ok ? 'ok   ' : 'FAIL ') . $what . ($ok ? '' : ($detail === '' ? '' : " [$detail]")) . "\n"; if (!$ok) $fail = 1; };
$W = realpath('tests') . '/.work/edge'; exec('rm -rf ' . escapeshellarg($W)); mkdir("$W/bin", 0755, true); mkdir("$W/empty/sys", 0755, true);
$TO = trim((string)shell_exec('command -v timeout')); $ENV = trim((string)shell_exec('command -v env'));
/* capture NAME ARGS [ENV...]: the tool into $W/NAME with the fake commands first on PATH; [exit code, its output] */
$cap = function ($name, $args, $env = [], $limit = 60) use ($tool, $W, $TO, $ENV) {
  $e = ''; foreach (array_merge(['PATH' => "$W/bin", 'SOURCE_DATE_EPOCH' => '1764892800', 'LC_ALL' => 'C.UTF-8'], $env) as $k => $v) $e .= ' ' . escapeshellarg("$k=$v");
  exec(($TO !== '' ? "$TO $limit " : '') . "$ENV -i$e $tool " . escapeshellarg("$W/$name") . " $args 2>&1", $o, $rc);
  return [$rc, implode("\n", $o)];
};
$text = function ($dir) { $all = ''; if (is_dir($dir)) foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $f) $all .= $f->getPathname() . "\n" . file_get_contents($f) . "\n"; return $all; };
$put = function ($f, $c) { @mkdir(dirname($f), 0755, true); file_put_contents($f, $c); };
$E = "$W/empty";
foreach (['lsblk', 'lspci', 'nvme', 'dmidecode', 'smartctl', 'blkid'] as $c) $put("$W/bin/$c", "#!/bin/sh\nexit 127\n");   // absent: every command fails unless a case replaces it
foreach (glob("$W/bin/*") as $f) chmod($f, 0755);
$fake = function ($c, $body) use ($W, $put) { $put("$W/bin/$c", "#!/bin/sh\n$body\n"); chmod("$W/bin/$c", 0755); };

// ---- F9: input that cannot be read as JSON cannot be checked for identifiers: stop, never copy it
$SN = 'S4EWNX0M123456'; $SER = 'WD-WX12D1234567';
$good = ['nvme/nvme0.id-ctrl.json' => json_encode(['vid' => 5197, 'sn' => $SN, 'mn' => 'Example NVMe 1TB']) . "\n",
  'smartctl/sda.json' => json_encode(['serial_number' => $SER, 'model_name' => 'X']) . "\n",
  'lsblk.json' => json_encode(['blockdevices' => [['name' => 'sda', 'serial' => $SER]]]) . "\n"];
foreach ($good as $f => $c) {
  $d = "$W/in9-" . strtr($f, '/.', '--'); $put("$d/$f", substr($c, 0, (int)(strlen($c) * 0.8)));   // cut off inside the file
  [$rc, $out] = $cap('f9-' . strtr($f, '/.', '--'), "--root $E --from $d");
  $is("F9 $f cut off: refused with exit 3 and nothing written", $rc === 3 && !file_exists("$W/f9-" . strtr($f, '/.', '--')), "rc=$rc " . substr($out, 0, 150));
  $put("$d/$f", $c); [$rc] = $cap('f9c-' . strtr($f, '/.', '--'), "--root $E --from $d");
  $t = $text("$W/f9c-" . strtr($f, '/.', '--'));
  $is("F9 control, $f complete: exit 0, no serial left", $rc === 0 && strpos($t, $SN) === false && strpos($t, $SER) === false, "rc=$rc");
}
$d = "$W/in9-text"; $put("$d/nvme/nvme0.id-ctrl.json", "sn       : $SN\nmn       : Example\n");   // nvme-cli's text output under the JSON name
[$rc] = $cap('f9-text', "--root $E --from $d");
$is('F9 nvme text output under a .json name: refused (exit 3)', $rc === 3 && !file_exists("$W/f9-text"), "rc=$rc");
$put("$d/nvme/nvme0.id-ctrl.json", "sn       : $SN\n"); [$rc] = $cap('f9-keep', "--root $E --from $d --keep-ids");
$is('F9 control: --keep-ids (no anonymisation promised) still takes the file', $rc === 0 && strpos($text("$W/f9-keep"), $SN) !== false, "rc=$rc");

// ---- F11: an identifier in the name of an imported file ends up in its path and in the manifest
$d = "$W/in11"; $put("$d/smartctl/$SER.json", $good['smartctl/sda.json']);
[$rc, $out] = $cap('f11', "--root $E --from $d");
$is('F11 smartctl file named after the serial: refused (exit 3), nothing written', $rc === 3 && !file_exists("$W/f11"), "rc=$rc " . substr($out, 0, 150));
$d = "$W/in11n"; $put("$d/nvme/$SN.id-ctrl.json", $good['nvme/nvme0.id-ctrl.json']);
[$rc] = $cap('f11n', "--root $E --from $d");
$is('F11 nvme file named after the serial: refused (exit 3), nothing written', $rc === 3 && !file_exists("$W/f11n"), "rc=$rc");
$d = "$W/in11c"; $put("$d/smartctl/sda.json", $good['smartctl/sda.json']);
[$rc] = $cap('f11c', "--root $E --from $d"); $t = $text("$W/f11c");
$is('F11 control: the same content under the name sda.json: exit 0, serial nowhere, path kept', $rc === 0 && strpos($t, $SER) === false && is_file("$W/f11c/smartctl/sda.json"), "rc=$rc");

// ---- F4: a serial of three characters is a serial too
$d = "$W/in4"; $put("$d/nvme/nvme0.id-ctrl.json", json_encode(['vid' => 5197, 'sn' => 'A17', 'mn' => 'Example NVMe 1TB']) . "\n");
[$rc] = $cap('f4', "--root $E --from $d"); $t = $text("$W/f4");
$is('F4 nvme sn "A17" is replaced', $rc === 0 && !preg_match('/\bA17\b/', $t), "rc=$rc");
[$rc] = $cap('f4k', "--root $E --from $d --keep-ids");
$is('F4 control: --keep-ids leaves it (the search can fail)', $rc === 0 && preg_match('/\bA17\b/', $text("$W/f4k")) === 1);
$R4 = "$W/root4"; $dv = "$R4/sys/devices/pci0000:00/0000:00:01.0/nvme/nvme0"; $put("$dv/serial", "A17\n"); $put("$dv/uevent", "DEVNAME=nvme0\n"); mkdir("$R4/sys/block", 0755, true);
symlink('../../../../../class/nvme', "$dv/subsystem"); symlink($dv, "$R4/sys/block/nvme0");
[$rc] = $cap('f4s', "--root $R4 --no-commands"); $t = $text("$W/f4s");
$is('F4 sysfs serial attribute "A17" is replaced', $rc === 0 && !preg_match('/\bA17\b/', $t) && strpos($t, 'P: /devices/pci0000:00/0000:00:01.0/nvme/nvme0') !== false, "rc=$rc");
$put("$dv/serial", "AB\n"); [$rc] = $cap('f4t', "--root $R4 --no-commands");
$is('F4 control: a serial of two characters is not an identifier and does not break the capture', $rc === 0);

// ---- F3: a short or generic label is replaced as the value of a label field, not wherever the word stands
foreach (['label', 'disk', 'cache', 'type'] as $lab) {
  $d = "$W/in3-$lab"; $ls = ['blockdevices' => [['name' => 'sda', 'type' => 'disk', 'label' => $lab, 'fstype' => 'ext4', 'serial' => 'EXSERIAL001', 'children' => [['name' => 'sda1', 'type' => 'part', 'label' => null, 'partlabel' => $lab]]]]];
  $put("$d/lsblk.json", json_encode($ls, JSON_PRETTY_PRINT) . "\n"); $put("$d/blkid.export", "DEVNAME=/dev/sda1\nLABEL=$lab\nTYPE=ext4\nUSAGE=filesystem\nPART_ENTRY_TYPE=disk\n\n");
  [$rc, $out] = $cap("f3-$lab", "--root $E --from $d"); $o = json_decode((string)@file_get_contents("$W/f3-$lab/lsblk.json"), true);
  $b = $o['blockdevices'][0] ?? []; $k = $b['children'][0] ?? [];
  $same = $rc === 0 && array_keys($b) === array_keys($ls['blockdevices'][0]) && array_keys($k) === array_keys($ls['blockdevices'][0]['children'][0]) && ($b['type'] ?? '') === 'disk' && ($k['type'] ?? '') === 'part' && ($b['fstype'] ?? '') === 'ext4';
  $is("F3 label \"$lab\": field names and the type/fstype values are kept", $same, "rc=$rc " . substr($out, 0, 100) . ' ' . json_encode($b));
  $is("F3 label \"$lab\": the label and partlabel values are replaced", $rc === 0 && ($b['label'] ?? $lab) !== $lab && ($k['partlabel'] ?? $lab) !== $lab, json_encode([$b['label'] ?? null, $k['partlabel'] ?? null]));
  $bk = (string)@file_get_contents("$W/f3-$lab/blkid.export");
  $is("F3 label \"$lab\": blkid LABEL= replaced, TYPE=ext4 and PART_ENTRY_TYPE=disk kept", $rc === 0 && !preg_match("/^LABEL=" . preg_quote($lab, '/') . '$/m', $bk) && strpos($bk, "TYPE=ext4\n") !== false && strpos($bk, "PART_ENTRY_TYPE=disk\n") !== false, str_replace("\n", '|', $bk));
}
$d = "$W/in3-long"; $put("$d/lsblk.json", json_encode(['blockdevices' => [['name' => 'sda', 'type' => 'disk', 'label' => 'MediaVault7', 'serial' => 'EXSERIAL001']]]) . "\n");
[$rc] = $cap('f3-long', "--root $E --from $d");
$is('F3 control: a long label is replaced as before', $rc === 0 && strpos($text("$W/f3-long"), 'MediaVault7') === false);

// ---- F2: more text identifiers than one regular expression holds: complete or refused, never an empty file with exit 0
$d = "$W/in2"; $b = []; for ($i = 0; $i < 1200; $i++) $b[] = ['name' => "sd$i", 'type' => 'disk', 'serial' => sprintf('EXSERIAL%06d', $i * 7919 % 999983), 'label' => sprintf('Lbl-%05d-xyz', $i)];
$put("$d/lsblk.json", json_encode(['blockdevices' => $b]));
[$rc, $out] = $cap('f2', "--root $E --from $d"); $t = (string)@file_get_contents("$W/f2/lsblk.json");
$is('F2 1200 drives: exit 3 with nothing written, or a complete anonymised file', ($rc === 3 && !file_exists("$W/f2")) || ($rc === 0 && strlen($t) > 50000 && strpos($t, 'EXSERIAL') === false), "rc=$rc size=" . strlen($t) . ' ' . substr($out, 0, 120));
$b = array_slice($b, 0, 100); $put("$d/lsblk.json", json_encode(['blockdevices' => $b]));
[$rc] = $cap('f2c', "--root $E --from $d"); $t = (string)@file_get_contents("$W/f2c/lsblk.json");
$is('F2 control: 100 drives are anonymised completely', $rc === 0 && strlen($t) > 5000 && strpos($t, 'EXSERIAL') === false, "rc=$rc");

// ---- the fake sysfs of a drive for the command cases
$R5 = "$W/root5"; $blk = "$R5/sys/devices/pci0000:00/0000:00:1f.2/ata1/host0/target0:0:0/0:0:0:0/block"; mkdir("$R5/sys/block", 0755, true);
foreach (['sda', 'sdb'] as $n) { $put("$blk/$n/uevent", "DEVNAME=$n\nDEVTYPE=disk\n"); symlink('../../../../../../../../class/block', "$blk/$n/subsystem"); symlink("$blk/$n", "$R5/sys/block/$n"); }

// ---- F5: smartctl's exit status is a bit mask; bits 3-7 report health, the JSON is complete
$fake('smartctl', "[ \"\$1\" = --version ] && { echo 'smartctl 7.4 (fake)'; exit 0; }\necho '{\"serial_number\":\"$SER\",\"model_name\":\"X\",\"smartctl\":{\"exit_status\":'\"\$FAKE_RC\"'}}'\nexit \$FAKE_RC");
foreach ([0 => true, 4 => true, 8 => true, 16 => true, 64 => true, 128 => true, 192 => true, 1 => false, 2 => false] as $code => $kept) {
  [$rc, $out] = $cap("f5-$code", "--root $R5 --smart", ['FAKE_RC' => (string)$code]);
  $has = is_file("$W/f5-$code/smartctl/sda.json");
  if ($code === 4) $is('F5 smartctl exit status 4 (bit 2): kept, and the manifest says the report may be incomplete', strpos($text("$W/f5-4"), 'bit 2') !== false, substr($out, 0, 120));
  $is("F5 smartctl exit status $code: report " . ($kept ? 'kept' : 'skipped with a warning'), $rc === 0 && $has === $kept && ($kept || strpos($out, 'smartctl /dev/sda') !== false) && strpos($text("$W/f5-$code"), $SER) === false, "rc=$rc has=" . var_export($has, true) . ' ' . substr($out, 0, 120));
}

// ---- F10: blkid -p stops at a device without a signature (util-linux 2.41): every device is probed on its own
$fake('blkid', 'rc=0; for n in "$@"; do case $n in /dev/sda) printf "DEVNAME=/dev/sda\nTYPE=ext4\nUSAGE=filesystem\n\n";; /dev/sdb) rc=2; break;; esac; done; exit $rc');
[$rc, $out] = $cap('f10', "--root $R5 --probe"); $bk = (string)@file_get_contents("$W/f10/blkid.export");
$is('F10 sdb has no signature: the record of sda is still captured', $rc === 0 && strpos($bk, 'DEVNAME=/dev/sda') !== false, "rc=$rc " . substr($out, 0, 120));
$fake('blkid', 'for n in "$@"; do case $n in /dev/sda) printf "DEVNAME=/dev/sda\nTYPE=ext4\n\n";; /dev/sdb) echo "probe failed" >&2; exit 1;; esac; done');
[$rc, $out] = $cap('f10w', "--root $R5 --probe"); $bk = (string)@file_get_contents("$W/f10w/blkid.export");
$is('F10 a real failure (exit status 1) of one device is warned about and the others are kept', $rc === 0 && strpos($bk, 'DEVNAME=/dev/sda') !== false && strpos($out . $text("$W/f10w"), 'blkid /dev/sdb') !== false, "rc=$rc " . substr($out, 0, 120));
$fake('blkid', 'for n in "$@"; do case $n in /dev/sda|/dev/sdb) printf "DEVNAME=$n\nTYPE=ext4\n\n";; esac; done; exit 0');
[$rc] = $cap('f10c', "--root $R5 --probe"); $bk = (string)@file_get_contents("$W/f10c/blkid.export");
$is('F10 control: both devices with a signature give both records', $rc === 0 && strpos($bk, 'DEVNAME=/dev/sda') !== false && strpos($bk, 'DEVNAME=/dev/sdb') !== false, "rc=$rc");

// ---- F1: a command that writes more than a pipe holds to stderr before it closes stdout
$fake('lsblk', 'i=0; while [ $i -lt 4000 ]; do echo "warning: 0123456789012345678901234567890123456789012345678" >&2; i=$((i+1)); done; echo "{\"blockdevices\":[]}"');
[$rc, $out] = $cap('f1', "--root $E", [], 30);
$is('F1 200 KB on stderr before stdout closes: the capture finishes (not killed by the 30 s limit)', $rc === 0 && is_file("$W/f1/lsblk.json"), "rc=$rc " . substr($out, 0, 100));
$fake('lsblk', 'echo "{\"blockdevices\":[]}"'); [$rc] = $cap('f1c', "--root $E", [], 30);
$is('F1 control: the same command with no stderr output works', $rc === 0 && is_file("$W/f1c/lsblk.json"), "rc=$rc");

// ---- F7: an option that needs an operand and has none
foreach (['--root', '--from', '--id'] as $opt) {
  [$rc, $out] = $cap("f7" . ltrim($opt, '-'), "--no-commands $opt");
  $is("F7 $opt without its operand: exit 2, nothing written", $rc === 2 && !file_exists("$W/f7" . ltrim($opt, '-')), "rc=$rc " . substr($out, 0, 100));
}
foreach (['--root', '--id'] as $opt) {
  [$rc, $out] = $cap("f7e" . ltrim($opt, '-'), "--no-commands $opt ''");
  $is("F7 $opt with an empty operand: exit 2, nothing written", $rc === 2 && !file_exists("$W/f7e" . ltrim($opt, '-')), "rc=$rc " . substr($out, 0, 100));
}
[$rc] = $cap('f7c', "--no-commands --root $E --id x"); $is('F7 control: the options with their operands work', $rc === 0, "rc=$rc");
exit($fail);

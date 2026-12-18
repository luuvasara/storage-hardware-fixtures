<?php
/* SPDX-License-Identifier: CC0-1.0
 * tests/anon-gaps-test.php - identifiers a real NAS showed that the anonymisation of tools/capture.php and tools/capture.py
 * did not handle, each planted alone into a fresh copy of hosts/sata-hba-nvme (all values here are invented):
 *   dsn      a PCI Device Serial Number (sysfs serial_number, 8 dash-separated bytes): replaced in the same format, whole
 *   fill     a serial_number of one repeated byte (01-01-...): a vendor's fill value, kept as it is
 *   roothub  a USB root hub whose serial is its controller's name (0000:00:14.0): kept, and the capture does not refuse;
 *            the USB stick below it keeps having its own serial replaced
 *   md       an md member: udev ID_FS_LABEL(_ENC), MD_NAME, MD_UUID, MD_DEV_UUID, lsblk label/fstype, blkid LABEL/TYPE;
 *            "<host>:<name>" becomes "host-example:<name>", the md UUIDs are replaced in mdadm's 8:8:8:8 form
 *   mdarray  the assembled array md127: MD_NAME, MD_DEVNAME, md-name-/md-uuid-/md/ links
 *   mac      a MAC address is still replaced (the MAC rule no longer touches six bytes of a longer run)
 *   longrun  a run of eight separated bytes that no rule collects: refused (exit 3, nothing written)
 * Each case checks the output itself, and every check can fail: against the captures before this change the dsn, fill,
 * roothub, md and longrun checks fail (the DSN lost six bytes to the MAC rule and kept two, the fill value too, the root
 * hub's serial rewrote every path below its controller, the md member was refused (MD_UUID in mdadm's 8:8:8:8 form was
 * left) and MD_DEV_UUID was not collected at all, the run of eight bytes passed).
 * Run: php tests/anon-gaps-test.php   (HWFX_CAPTURE=py for tools/capture.py) */
require __DIR__ . '/../lib/hwfx.php';
$py = getenv('HWFX_CAPTURE') === 'py';
$CAP = $py ? 'python3 ' . escapeshellarg(__DIR__ . '/../tools/capture.py') : 'php ' . escapeshellarg(__DIR__ . '/../tools/capture.php');
echo 'capture: ' . ($py ? 'tools/capture.py' : 'tools/capture.php') . "\n";
$fail = 0; $is = function ($what, $ok, $detail = '') use (&$fail) { echo ($ok ? 'ok   ' : 'FAIL ') . $what . ($ok || $detail === '' ? '' : " [$detail]") . "\n"; if (!$ok) $fail = 1; };
$W = __DIR__ . '/.work/anon-gaps'; exec('rm -rf ' . escapeshellarg($W));
$host = __DIR__ . '/../hosts/sata-hba-nvme';
$put = function ($f, $v) { @mkdir(dirname($f), 0755, true); file_put_contents($f, $v); };
/* a fresh tree per case: [root, the AHCI controller's sysfs dir, the SAS HBA's sysfs dir] */
$tree = function ($name) use ($W, $host) {
  $R = "$W/$name/root"; hwfx_load($host, $R);
  preg_match('#^(.*/[0-9a-f]{4}:[0-9a-f]{2}:[0-9a-f]{2}\.[0-7])/#', realpath("$R/sys/block/sdc"), $m);
  return [$R, "$R/sys/devices/pci0000:00/0000:00:17.0", $m[1]];
};
$cap = function ($name, $args) use ($W, $CAP) { exec("SOURCE_DATE_EPOCH=1766016000 $CAP " . escapeshellarg("$W/$name/out") . " $args 2>&1", $o, $rc); return [$rc, implode("\n", $o)]; };
$um = function ($name) use ($W) { return (string)@file_get_contents("$W/$name/out/sysfs.umockdev"); };
// every file of an output, with separators and case removed (the way the capture's own check compares)
$norm = function ($name) use ($W) { $a = ''; if (is_dir("$W/$name/out")) foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$W/$name/out", FilesystemIterator::SKIP_DOTS)) as $f) $a .= file_get_contents($f) . "\n";
  return strtolower((string)preg_replace('/[\s:.\-_\\\\]/', '', $a)); };
// gone = there is an output and the value is not in it (no output is never "gone": that would pass a refused capture)
$gone = function ($name, $v) use ($norm, $W) { return is_file("$W/$name/out/manifest.json") && strpos($norm($name), strtolower((string)preg_replace('/[\s:.\-_\\\\]/', '', $v))) === false; };
// the record of one sysfs path in a umockdev text
$rec = function ($text, $path) { $p = strpos($text, "P: $path\n"); if ($p === false) return ''; $e = strpos($text, "\n\n", $p); return substr($text, $p, $e === false ? null : $e - $p); };

// ---- dsn: the PCI Device Serial Number of the AHCI controller
$DSN = 'c4-7d-2e-91-0b-38-5a-f6';
[$R, $ahci] = $tree('dsn'); $put("$ahci/serial_number", "$DSN\n");
[$rc, $out] = $cap('dsn', "--root $R --no-commands");
$r = $rec($um('dsn'), '/devices/pci0000:00/0000:00:17.0');
$is('dsn: capture exits 0', $rc === 0, $out);
$is('dsn: serial_number is 8 dash-separated bytes again (format and length kept)', (bool)preg_match('/^A: serial_number=([0-9a-f]{2}-){7}[0-9a-f]{2}\\\\n$/m', $r), $r);
$is('dsn: the planted value is gone, whole and by its last two bytes', $gone('dsn', $DSN) && strpos($r, substr($DSN, -5)) === false);
[$rc] = $cap('dsn-keep', "--root $R --no-commands --keep-ids");
$is('dsn control: with --keep-ids the value is there (so the search can fail)', $rc === 0 && !$gone('dsn-keep', $DSN));

// ---- fill: one repeated byte on the SAS HBA
[$R, , $hba] = $tree('fill'); $put("$hba/serial_number", "01-01-01-01-01-01-01-01\n");
[$rc, $out] = $cap('fill', "--root $R --no-commands");
$is('fill: capture exits 0 and keeps 01-01-01-01-01-01-01-01 as it is', $rc === 0 && strpos($um('fill'), "A: serial_number=01-01-01-01-01-01-01-01\\n\n") !== false, $out);

// ---- roothub: a USB root hub (serial = its controller's name) and the stick's USB device (a real serial)
$USB = 'UQ7Z4471K2LM';
[$R] = $tree('roothub'); $u = "$R/sys/devices/pci0000:00/0000:00:14.0/usb1";
foreach (["$u" => '0000:00:14.0', "$u/1-4" => $USB] as $d => $s) {
  $put("$d/uevent", "DEVTYPE=usb_device\n"); $put("$d/serial", "$s\n");
  if (!is_link("$d/subsystem")) symlink(hwfx_rel(substr($d, strlen($R)), '/sys/bus/usb'), "$d/subsystem");
}
@mkdir("$R/sys/bus/usb", 0755, true);
[$rc, $out] = $cap('roothub', "--root $R --no-commands");
$t = $um('roothub');
$is('roothub: capture exits 0', $rc === 0, $out);
$is('roothub: the root hub keeps serial 0000:00:14.0 and every path below the controller is unchanged', strpos($rec($t, '/devices/pci0000:00/0000:00:14.0/usb1'), "A: serial=0000:00:14.0\\n") !== false
  && strpos($t, "P: /devices/pci0000:00/0000:00:14.0/usb1/1-4/1-4:1.0/host8\n") !== false);
$is('roothub: the USB device below it still has its serial replaced', strpos($t, 'P: /devices/pci0000:00/0000:00:14.0/usb1/1-4' . "\n") !== false && $gone('roothub', $USB));

// ---- md: a member partition (sda1) of an array created on another host
$MDN = 'oldnas7:vol-archive'; $MDU = 'e1f2a3b4:c5d6e7f8:01234567:89abcdef'; $MDD = '0a1b2c3d:4e5f6071:8293a4b5:c6d7e8f9';
$MDU4 = 'e1f2a3b4-c5d6-e7f8-0123-456789abcdef'; $MDD4 = '0a1b2c3d-4e5f-6071-8293-a4b5c6d7e8f9';
$OTHER = 'offsite:photos2024';   // shaped like "host:name", but the label of an ext4 file system: an ordinary label
[$R] = $tree('md'); [$ma, $mi] = explode(':', trim(file_get_contents(realpath("$R/sys/block/sda") . '/dev')));
$put("$R/run/udev/data/b$ma:" . ($mi + 1), "E:ID_FS_TYPE=linux_raid_member\nE:ID_FS_USAGE=raid\nE:ID_FS_UUID=$MDU4\nE:ID_FS_UUID_ENC=$MDU4\nE:ID_FS_LABEL=$MDN\nE:ID_FS_LABEL_ENC=$MDN\n"
  . "E:MD_LEVEL=raid1\nE:MD_NAME=$MDN\nE:MD_UUID=$MDU\nE:MD_DEV_UUID=$MDD\n");
$F = "$W/md/from"; @mkdir($F, 0755, true);
$ls = hwfx_json($host, 'lsblk');
foreach ($ls['blockdevices'] as &$b) if ($b['kname'] === 'sda') { $b['children'][0]['label'] = $MDN; $b['children'][0]['fstype'] = 'linux_raid_member'; $b['children'][0]['uuid'] = $MDU4; }
unset($b);
file_put_contents("$F/lsblk.json", json_encode($ls, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
file_put_contents("$F/blkid.export", "DEVNAME=/dev/sda1\nUUID=$MDU4\nUUID_SUB=$MDD4\nLABEL=$MDN\nVERSION=1.2\nTYPE=linux_raid_member\n\nDEVNAME=/dev/sdb1\nLABEL=$OTHER\nTYPE=ext4\n");
[$rc, $out] = $cap('md', "--root $R --from $F");
$t = $um('md'); $lj = json_decode((string)@file_get_contents("$W/md/out/lsblk.json"), true); $bk = (string)@file_get_contents("$W/md/out/blkid.export");
$is('md: capture exits 0', $rc === 0, $out);
$is('md: udev ID_FS_LABEL, ID_FS_LABEL_ENC and MD_NAME read host-example:vol-archive', strpos($t, "E: ID_FS_LABEL=host-example:vol-archive\n") !== false
  && strpos($t, "E: ID_FS_LABEL_ENC=host-example:vol-archive\n") !== false && strpos($t, "E: MD_NAME=host-example:vol-archive\n") !== false, $t === '' ? 'no output' : '');
$sda1 = null; foreach ($lj['blockdevices'] ?? [] as $b) if ($b['kname'] === 'sda') $sda1 = $b['children'][0]['label'] ?? null;
$is('md: lsblk label and blkid LABEL of the member read host-example:vol-archive', $sda1 === 'host-example:vol-archive' && strpos($bk, "LABEL=host-example:vol-archive\nVERSION") !== false, (string)$sda1);
$is('md: a "host:name" shaped label of a file system that is no md member gets an ordinary label stand-in (TYPE is read per blkid record)', (bool)preg_match('/DEVNAME=\/dev\/sdb1\nLABEL=label[0-9a-f]{6}\n/', $bk) && $gone('md', $OTHER));
$is('md: MD_UUID and MD_DEV_UUID are replaced in the 8:8:8:8 form', (bool)preg_match('/^E: MD_UUID=([0-9a-f]{8}:){3}[0-9a-f]{8}$/m', $t) && (bool)preg_match('/^E: MD_DEV_UUID=([0-9a-f]{8}:){3}[0-9a-f]{8}$/m', $t));
foreach (['host part' => 'oldnas7', 'MD_UUID' => $MDU, 'MD_DEV_UUID' => $MDD] as $k => $v) $is("md: the planted $k is gone from every file", $gone('md', $v));
[$rc] = $cap('md-keep', "--root $R --from $F --keep-ids");
$is('md control: with --keep-ids the host part and both md UUIDs are there', $rc === 0 && !$gone('md-keep', 'oldnas7') && !$gone('md-keep', $MDU) && !$gone('md-keep', $MDD));

// ---- mdarray: the assembled array (md127, udev's 63-md-raid-arrays.rules: mdadm --detail --export and the md links);
// its name is MD_DEVNAME too, a label, so the name part gets the same label stand-in everywhere
[$R] = $tree('mdarray'); $md = "$R/sys/devices/virtual/block/md127";
$put("$md/uevent", "MAJOR=9\nMINOR=127\nDEVNAME=md127\nDEVTYPE=disk\n"); $put("$md/dev", "9:127\n"); $put("$md/size", "1953259520\n");
@symlink('../../../../class/block', "$md/subsystem"); @symlink('../devices/virtual/block/md127', "$R/sys/block/md127");
$put("$R/run/udev/data/b9:127", "S:disk/by-id/md-name-$MDN\nS:disk/by-id/md-uuid-$MDU\nS:md/vol-archive\nE:DEVLINKS=/dev/disk/by-id/md-name-$MDN /dev/disk/by-id/md-uuid-$MDU /dev/md/vol-archive\n"
  . "E:MD_LEVEL=raid1\nE:MD_DEVICES=2\nE:MD_METADATA=1.2\nE:MD_UUID=$MDU\nE:MD_DEVNAME=vol-archive\nE:MD_NAME=$MDN\n");
[$rc, $out] = $cap('mdarray', "--root $R --no-commands");
$t = $um('mdarray'); $r = $rec($t, '/devices/virtual/block/md127');
$is('mdarray: capture exits 0 and md127 is recorded', $rc === 0 && $r !== '', $out);
$is('mdarray: MD_NAME, MD_DEVNAME and the md links carry one label stand-in for the name, host-example for the host',
  (bool)preg_match('/^E: MD_NAME=host-example:(label[0-9a-f]{6})$/m', $r, $m) && strpos($r, "E: MD_DEVNAME=$m[1]\n") !== false
  && strpos($r, "S: md/$m[1]\n") !== false && strpos($r, "S: disk/by-id/md-name-host-example:$m[1]\n") !== false
  && strpos($r, "/dev/md/$m[1]") !== false, $r);
$is('mdarray: the md-uuid link has the stand-in of MD_UUID', (bool)preg_match('/^E: MD_UUID=(([0-9a-f]{8}:){3}[0-9a-f]{8})$/m', $r, $u) && $u[1] !== $MDU && strpos($r, "S: disk/by-id/md-uuid-$u[1]\n") !== false, $r);
foreach (['host part' => 'oldnas7', 'name' => 'vol-archive', 'MD_UUID' => $MDU] as $k => $v) $is("mdarray: the planted $k is gone from every file", $gone('mdarray', $v));
[$rc] = $cap('mdarray-keep', "--root $R --no-commands --keep-ids");
$is('mdarray control: with --keep-ids the host part, the name and MD_UUID are there and md127 is recorded', $rc === 0 && !$gone('mdarray-keep', 'oldnas7')
  && !$gone('mdarray-keep', 'vol-archive') && !$gone('mdarray-keep', $MDU) && $rec($um('mdarray-keep'), '/devices/virtual/block/md127') !== '');

// ---- mac: a MAC address in a recorded attribute is still replaced
$MAC = 'a4:bf:01:2c:3d:4e';
[$R, $ahci] = $tree('mac'); $put("$ahci/test_mac", "$MAC\n");
[$rc, $out] = $cap('mac', "--root $R --no-commands");
$is('mac: capture exits 0 and the MAC became 02:00:00:00:00:00', $rc === 0 && strpos($um('mac'), "A: test_mac=02:00:00:00:00:00\\n") !== false && $gone('mac', $MAC), $out);

// ---- longrun: eight separated bytes that no rule collects (a made-up attribute) are refused
[$R, $ahci] = $tree('longrun'); $put("$ahci/test_eui", "9c-3e-55-a1-07-d2-48-6b\n");
[$rc, $out] = $cap('longrun', "--root $R --no-commands");
$is('longrun: refused with exit 3, nothing written, the message names the run', $rc === 3 && !file_exists("$W/longrun/out") && strpos($out, 'more than six hex bytes') !== false, "rc=$rc $out");
$put("$ahci/test_eui", "9c-3e-55-a1-07-d2\n");
[$rc] = $cap('longrun-six', "--root $R --no-commands");
$is('longrun control: the same six bytes alone pass (a MAC, replaced)', $rc === 0 && strpos($um('longrun-six'), "A: test_eui=02:00:00:00:00:00\\n") !== false);
exit($fail);

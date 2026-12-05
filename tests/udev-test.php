<?php
/* SPDX-License-Identifier: CC0-1.0
 * The serial of a SATA or SAS drive where real hosts have it: no sysfs "serial" attribute, the serial in VPD page 0x80 of
 * the SCSI device (binary, written byte for byte from an H: line), and udev's database /run/udev/data/b<maj>:<min> with
 * ID_SERIAL / ID_SERIAL_SHORT (ID_ properties are udev's: not in uevent). Checked against each SATA/SAS disk of
 * hosts/unraid-16bay-sata-jbod and hosts/unraid-sata-hba-nvme, with lsblk.json's serial as the expected value.
 * Run: php tests/udev-test.php */
require __DIR__ . '/../lib/hwfx.php';
$fail = 0; $is = function ($what, $ok) use (&$fail) { echo ($ok ? 'ok   ' : 'FAIL ') . "$what\n"; if (!$ok) $fail = 1; };
$W = __DIR__ . '/.work/udev'; exec('rm -rf ' . escapeshellarg($W));
foreach (['unraid-16bay-sata-jbod', 'unraid-sata-hba-nvme'] as $id) {
  $host = __DIR__ . "/../hosts/$id"; $R = "$W/$id"; hwfx_load($host, $R);
  $n = 0; $bad = [];
  foreach (hwfx_json($host, 'lsblk')['blockdevices'] as $b) {
    if (!in_array($b['tran'], ['sata', 'sas'], true) || ($b['serial'] ?? '') === '') continue;
    $n++; $k = $b['kname']; $sn = $b['serial'];
    if (file_exists("$R/sys/block/$k/device/serial")) $bad[] = "$k: a sysfs serial attribute (real SATA/SAS disks have none)";
    $v = @file_get_contents("$R/sys/block/$k/device/vpd_pg80");
    if ($v === false || strlen($v) < 5 || ord($v[1]) !== 0x80) { $bad[] = "$k: no VPD page 0x80"; continue; }
    $len = unpack('n', substr($v, 2, 2))[1];
    if (strlen($v) !== 4 + $len) $bad[] = "$k: vpd_pg80 is " . strlen($v) . " bytes, its header says " . (4 + $len) . ' (a final newline added?)';
    if (trim(substr($v, 4, $len)) !== $sn) $bad[] = "$k: vpd_pg80 serial " . json_encode(trim(substr($v, 4, $len))) . " != $sn";
    $db = @file_get_contents("$R/run/udev/data/b" . $b['maj:min']);
    $key = $b['tran'] === 'sas' ? 'ID_SCSI_SERIAL' : 'ID_SERIAL_SHORT';
    if ($db === false || strpos($db, "E:$key=$sn\n") === false) $bad[] = "$k: no E:$key=$sn in run/udev/data/b{$b['maj:min']}";
    if ($b['tran'] === 'sata' && strpos((string)$db, 'E:ID_SERIAL=' . str_replace(' ', '_', $b['model']) . "_$sn\n") === false) $bad[] = "$k: no E:ID_SERIAL=<model>_<serial>";
    if (strpos((string)@file_get_contents("$R/sys/block/$k/uevent"), 'ID_') !== false) $bad[] = "$k: an ID_ property in uevent";
  }
  $is("$id: $n SATA/SAS disks, serial in vpd_pg80 and udev's database, none in sysfs serial or uevent" . ($bad ? ': ' . implode('; ', array_slice($bad, 0, 4)) : ''), $n > 0 && !$bad);
}
// control: an A: attribute still gets sysfs's final newline, so the byte-for-byte rule is only for H:
$t = "P: /devices/x\nE: SUBSYSTEM=scsi\nA: model=M\nH: vpd_pg80=0080000141\n";
$R = "$W/ctl"; mkdir($R, 0755, true); hwfx_build_sys(hwfx_parse_umockdev($t), $R);
$is('control: A: gets a final newline, H: does not', file_get_contents("$R/sys/devices/x/model") === "M\n" && file_get_contents("$R/sys/devices/x/vpd_pg80") === "\x00\x80\x00\x01A");
exit($fail);

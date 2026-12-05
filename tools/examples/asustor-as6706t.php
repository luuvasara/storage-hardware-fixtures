<?php
/* SPDX-License-Identifier: CC0-1.0
 * Example host (example data): an Asustor AS6706T (Lockerstor 6 Gen2) running Unraid. Facts of the TYPE it follows: the
 * board's DMI names and the ASMedia ASM1166 SATA controller [1b21:1166], by which the asustor-platform-driver tells an
 * AS6706T apart; the six bays on ata1..ata6 of the ASM1166; two NVMe drives in M.2 slots as the pool cache/cache2.
 * Example values: the BIOS version and date, every PCI address and link, the drive models, serials, sizes, temperatures,
 * and which slot sits in which bay. Unraid's state files (disks.ini with array and pool slots, smart/) are the
 * "unraid-state" layer. Run: php tools/examples/asustor-as6706t.php [hosts dir] */
require __DIR__ . '/../hostgen.php';
$out = ($argv[1] ?? __DIR__ . '/../../hosts') . '/asustor-as6706t';
$h = new HostGen();
$h->dev('/devices/virtual/dmi/id', 'dmi', ['sys_vendor' => 'Intel Corporation', 'product_name' => 'Jasper Lake Client Platform',
  'board_vendor' => 'Intel Corporation', 'board_name' => 'Jasper Lake Client Platform', 'bios_vendor' => 'Phoenix Technologies Ltd.',
  'bios_version' => 'V9.99', 'bios_date' => '01/01/2025']);
$rp = $h->pci('/devices/pci0000:00/0000:00:1c.0', '8086:4dbc', '8086:7270', '0x060400', ['8.0', 2, '8.0', 2], 'pcieport');
$ctl = $h->pci("$rp/0000:01:00.0", '1b21:1166', '1b21:2116', '0x010601', ['8.0', 2, '8.0', 2], 'ahci');
$h->aer($ctl);
/* bay order = port order (the plugin's default); slot, kernel name, model, size GB, temperature (null: standby) */
$DISKS = [1 => ['parity', 'sdb', 'WDC WD80EFZZ', 8000, 40], 2 => ['disk1', 'sdc', 'WDC WD40EFRX', 4000, 39],
  3 => ['disk2', 'sdd', 'WDC WD40EFRX', 4000, 41], 4 => ['disk3', 'sde', 'ST4000VN008', 4000, null],
  5 => ['disk4', 'sdf', 'ST4000VN008', 4000, 43], 6 => ['parity2', 'sdg', 'WDC WD80EFZZ', 8000, 39]];
$ini = '';
foreach ($DISKS as $port => [$slot, $k, $model, $gb, $temp]) {
  $serial = sprintf('AS6%02d%s', $port, substr(md5($k), 0, 5));
  $id = str_replace(' ', '_', $model) . "_$serial";
  $h->sata($ctl, $port, $port - 1, $port, ['kname' => $k, 'model' => $model, 'serial' => $serial, 'sectors' => idema_lba($gb), 'rota' => true, 'rev' => '0A81',
    'links' => ["by-id/ata-$id"], 'part_links' => [], 'ptable' => ['PTTYPE' => 'gpt'], 'parts' => [[64, idema_lba($gb) - 98 - ((idema_lba($gb) - 98) % 8), ['TYPE' => 'xfs', 'USAGE' => 'filesystem']]]],
    ['caps' => 'c734ff2f']);
  $color = $temp === null ? 'green-blink' : 'green-on';
  $ini .= "[\"$slot\"]\nname=\"$slot\"\ndevice=\"$k\"\nid=\"$id\"\nstatus=\"DISK_OK\"\ncolor=\"$color\"\ntemp=\"" . ($temp ?? '*') . "\"\nspundown=\"" . ($temp === null ? 1 : 0) . "\"\nnumErrors=\"0\"\n";
  $h->file("platforms/unraid/smart/$slot", "ID# ATTRIBUTE_NAME          FLAG     VALUE WORST THRESH TYPE      UPDATED  WHEN_FAILED RAW_VALUE\n"
    . "  5 Reallocated_Sector_Ct   0x0033   200   200   140    Pre-fail  Always       -       0\n"
    . "  9 Power_On_Hours          0x0032   061   061   000    Old_age   Always       -       " . (21000 + 911 * $port) . "\n"
    . "194 Temperature_Celsius     0x0022   114   109   000    Old_age   Always       -       " . ($temp ?? 36) . "\n"
    . "197 Current_Pending_Sector  0x0032   200   200   000    Old_age   Always       -       0\n"
    . "199 UDMA_CRC_Error_Count    0x0032   200   200   000    Old_age   Always       -       0\n",
    ['kind' => 'unraid-smart', 'layer' => 'unraid-state', 'mount' => "/var/local/emhttp/smart/$slot", 'command' => 'smartctl -A as Unraid saves it per slot']);
}
/* two NVMe drives in M.2 slots (pool cache, cache2), behind a PCIe switch port */
foreach ([['nvme0n1', 'cache', 38, '0000:04:00.0'], ['nvme1n1', 'cache2', 43, '0000:05:00.0']] as $j => [$k, $slot, $temp, $addr]) {
  $p = $h->pci("/devices/pci0000:00/0000:00:1c.2/0000:02:00.0/0000:03:0" . ($j + 1) . ".0/$addr", '144d:a80a', '144d:a801', '0x010802', ['8.0', 1, '8.0', 1], 'nvme');
  $sn = sprintf('S5NV%02dEXAMPLE', $j);
  $c = $h->dev("$p/nvme/nvme$j", 'nvme', ['model' => 'Samsung SSD 980 PRO 1TB', 'serial' => $sn, 'firmware_rev' => '5B2QGXA7', 'address' => $addr, 'transport' => 'pcie', 'state' => 'live'], ['device' => "../../../$addr"]);
  $h->disk($c, ['kname' => $k, 'major' => 259, 'minor' => $j, 'model' => 'Samsung SSD 980 PRO 1TB', 'serial' => $sn, 'tran' => 'nvme', 'sectors' => idema_lba(1000), 'rota' => false, 'links' => [], 'part_links' => []]);
  $ini .= "[\"$slot\"]\nname=\"$slot\"\ndevice=\"$k\"\nid=\"Samsung_SSD_980_PRO_1TB_$sn\"\nstatus=\"DISK_OK\"\ncolor=\"green-on\"\ntemp=\"$temp\"\nspundown=\"0\"\nnumErrors=\"0\"\n";
}
$ini .= "[\"flash\"]\nname=\"flash\"\ndevice=\"sda\"\nid=\"Example_Flash\"\nstatus=\"DISK_OK\"\ncolor=\"green-on\"\ntemp=\"*\"\nspundown=\"0\"\nnumErrors=\"0\"\n";
$h->file('platforms/unraid/disks.ini', $ini, ['kind' => 'unraid-state', 'layer' => 'unraid-state', 'mount' => '/var/local/emhttp/disks.ini', 'command' => 'Unraid emhttpd state file (fields cut to the ones the tests read)']);
$h->write($out, [
  'id' => 'asustor-as6706t',
  'description' => 'Asustor AS6706T (Lockerstor 6 Gen2) running Unraid: six SATA bays on an ASM1166, two NVMe drives as the pool cache/cache2.',
  'source' => 'example',
  'written' => '2026-12-05',
  'os' => ['name' => 'Unraid', 'version' => '7.3.4', 'kernel' => '6.18.58-Unraid'],
  'tools' => ['lsblk' => 'util-linux 2.41', 'blkid' => 'util-linux 2.41'],
  'anonymised' => ['serials' => 'invented', 'uuids' => 'none', 'wwn' => 'none', 'mac' => 'none', 'hostname' => 'none', 'dmi' => 'bios_version and bios_date are example values'],
  'labels' => array_combine(array_column($DISKS, 1), array_map(function ($p) { return ['bay' => "Bay $p", 'port' => $p]; }, array_keys($DISKS))),
]);
echo "wrote $out\n";

<?php
/* SPDX-License-Identifier: CC0-1.0
 * Example host (example data): an Unraid server with a 16-bay SATA JBOD on a PCIe card that is a PCIe switch with four
 * 4-port AHCI controllers, one per SFF-8088 cable (the type of the QNAP QXP-1600eS + TL-D1600S: ASMedia ASM2824 switch
 * 1b21:2824, four ASM1164 1b21:1164 with QNAP's subsystem 1baa:c021). Twelve drives of mixed size and kind, Unraid
 * partition layouts (MBR up to 2 TiB, GPT above, one disk cleared), Unraid's state files for the unassigned drives.
 * Model strings are datasheet model numbers (the factory suffix a hard drive appends to its ATA model is left out); sizes
 * follow the IDEMA LBA formula. PCI ids per pci.ids. Sources: README.md, "Example hosts".
 * Run: php tools/examples/unraid-16bay-sata-jbod.php [hosts dir] */
require __DIR__ . '/../hostgen.php';
$out = ($argv[1] ?? __DIR__ . '/../../hosts') . '/unraid-16bay-sata-jbod';
$h = new HostGen();

$h->pci('/devices/pci0000:00/0000:00:01.0', '8086:a70d', '8086:7270', '0x060400', ['8.0', 8, '32.0', 16], 'pcieport');   // CPU x16 slot, card is Gen3 x8
$up = $h->pci('/devices/pci0000:00/0000:00:01.0/0000:01:00.0', '1b21:2824', '0000:0000', '0x060400', ['8.0', 8, '8.0', 8], 'pcieport');
$h->aer($up);
$ctl = [];
foreach (['00', '04', '08', '0c'] as $i => $dn) {
  $down = $h->pci("$up/0000:02:$dn.0", '1b21:2824', '0000:0000', '0x060400', ['8.0', 2, '8.0', 4], 'pcieport');
  $c = $h->pci(sprintf("$down/0000:%02x:00.0", 3 + $i), '1b21:1164', '1baa:c021', '0x010601', ['8.0', 2, '8.0', 2], 'ahci');
  $h->aer($c);
  $ctl[$i + 1] = $c;
}
// another maker's ASM1164 card on a CPU x4 port, no switch: not part of the JBOD
$h->pci('/devices/pci0000:00/0000:00:06.0', '8086:464d', '8086:7270', '0x060400', ['8.0', 4, '16.0', 4], 'pcieport');
$h->pci('/devices/pci0000:00/0000:00:06.0/0000:0a:00.0', '1b21:1164', '1b21:2116', '0x010601', ['8.0', 2, '8.0', 2], 'ahci');

$TB = function (int $gb) { return idema_lba($gb); };
/* bay, kernel name, controller (1 = 03:00.0), port, model (as the drive reports it), size GB, content:
 * btrfs = Unraid partition at 64 with a single-device btrfs; none = Unraid partition, no file system; cleared = Unraid's
 * cleared mark (an MBR whose only entry has type 00, which the kernel ignores, so no partition) */
$DISKS = [
  ['HDD1', 'sdk', 3, 4, 'WDC WD40EFPX', 4000, 'cleared'],
  ['HDD2', 'sdj', 3, 3, 'ST4000VN006', 4000, 'btrfs'],
  ['HDD4', 'sde', 3, 1, 'TOSHIBA HDWG760', 6000, 'btrfs'],
  ['HDD5', 'sdp', 4, 4, 'TOSHIBA HDWG780', 8000, 'btrfs'],
  ['HDD6', 'sdo', 4, 3, 'WDC WD40EFPX', 4000, 'btrfs'],
  ['HDD8', 'sdf', 4, 1, 'WDC WD20EFPX', 2000, 'btrfs'],
  ['HDD9', 'sdn', 1, 4, 'WDC WD80EFPX', 8000, 'btrfs'],
  ['HDD10', 'sdm', 1, 3, 'ST4000VN006', 4000, 'btrfs'],
  ['HDD11', 'sdl', 1, 2, 'WDC WD20EFPX', 2000, 'btrfs'],
  ['HDD12', 'sdi', 1, 1, 'WDC WD20EFPX', 2000, 'btrfs'],
  ['SSD1', 'sdh', 2, 4, 'CT500MX500SSD1', 500, 'none'],
  ['SSD2', 'sdg', 2, 3, 'WDC WDS500G1R0A-68A4W0', 500, 'none'],
];
$labels = [];
$devs = ''; $smart = []; $n = 0;
$temps = ['sdk' => 36, 'sdj' => null, 'sde' => 40, 'sdp' => 38, 'sdo' => 41, 'sdf' => 39, 'sdn' => 42, 'sdm' => 39, 'sdl' => 37, 'sdi' => 40, 'sdh' => 31, 'sdg' => 30];
foreach ($DISKS as $i => [$bay, $k, $c, $port, $model, $gb, $content]) {
  $a = 20 + ($c - 1) * 4 + $port;   // ata ports of a controller count up with its port number
  $sectors = $TB($gb);
  $ssd = strpos($bay, 'SSD') === 0;
  $serial = sprintf('EXJB%02d%s', $i + 1, strtoupper(substr(md5("jbod-$k"), 0, 6)));
  $id = str_replace(' ', '_', $model) . "_$serial";
  $gpt = $sectors * 512 > 2199023255552;   // Unraid: MBR up to 2 TiB, GPT above
  $size = $gpt ? $sectors - 64 - 34 - (($sectors - 64 - 34) % 8) : $sectors - 64;
  $fs = $content === 'btrfs' ? ['UUID' => sprintf('%08x-0000-4000-8000-%012x', crc32("jbod-$k"), $i + 1), 'UUID_SUB' => sprintf('%08x-1111-4000-8000-%012x', crc32("jbod-$k"), $i + 1),
    'BLOCK_SIZE' => 4096, 'TYPE' => 'btrfs', 'USAGE' => 'filesystem'] : [];
  if ($content !== 'cleared') $fs += ['PART_ENTRY_SCHEME' => $gpt ? 'gpt' : 'dos', 'PART_ENTRY_NUMBER' => 1, 'PART_ENTRY_OFFSET' => 64, 'PART_ENTRY_SIZE' => $size];
  $h->sata($ctl[$c], $a, $a, $port, ['kname' => $k, 'model' => $model, 'serial' => $serial, 'sectors' => $sectors, 'rota' => !$ssd,
    'rev' => $ssd ? 'M3CR046' : '0001', 'links' => ["by-id/ata-$id", sprintf('by-path/pci-%s-ata-%d', basename($ctl[$c]), $port)],
    'ptable' => $content === 'cleared' ? ['PTTYPE' => 'dos'] : ($gpt ? ['PTUUID' => sprintf('%08x-2222-4000-8000-%012x', crc32("jbod-$k"), $i + 1), 'PTTYPE' => 'gpt'] : ['PTUUID' => sprintf('%08x', crc32("pt-$k")), 'PTTYPE' => 'dos']),
    'parts' => $content === 'cleared' ? [] : [[64, $size, $fs, [], $gpt ? '0fc63daf-8483-4772-8e79-3d69d8477de4' : '0x83']]]);
  $labels[$k] = ['bay' => $bay, 'controller' => basename($ctl[$c]), 'port' => $port, 'content' => $content];
  $n++; $t = $temps[$k];
  $devs .= "[\"dev$n\"]\nname=\"dev$n\"\nid=\"$id\"\ndevice=\"$k\"\ntransport=\"ata\"\nsectors=\"$sectors\"\nsector_size=\"512\"\n"
         . "rotational=\"" . ($ssd ? 0 : 1) . "\"\ndiscard=\"0\"\nremovable=\"0\"\nspundown=\"" . ($t === null ? 1 : 0) . "\"\ntemp=\"" . ($t === null ? '*' : $t) . "\"\nnumReads=\"189\"\nnumWrites=\"0\"\n";
  if ($k === 'sdh') continue;   // no SMART report saved yet for this one
  $crc = $k === 'sdo' ? 14 : 0;
  $smart["dev$n"] = "smartctl 7.5 2025-04-30 r5714 [x86_64-linux-6.18.58-Unraid] (local build)\n"
    . "Copyright (C) 2002-25, Bruce Allen, Christian Franke, www.smartmontools.org\n\n=== START OF READ SMART DATA SECTION ===\n"
    . "SMART Attributes Data Structure revision number: 16\nVendor Specific SMART Attributes with Thresholds:\n"
    . "ID# ATTRIBUTE_NAME          FLAG     VALUE WORST THRESH TYPE      UPDATED  WHEN_FAILED RAW_VALUE\n"
    . "  5 Reallocated_Sector_Ct   0x0033   200   200   140    Pre-fail  Always       -       0\n"
    . "194 Temperature_Celsius     0x0022   114   109   000    Old_age   Always       -       " . ($t ?? 35) . "\n"
    . "197 Current_Pending_Sector  0x0032   200   200   000    Old_age   Always       -       0\n"
    . "199 UDMA_CRC_Error_Count    0x0032   200   200   000    Old_age   Always       -       $crc\n";
}
$h->file('unraid/devs.ini', $devs, ['kind' => 'unraid-state', 'layer' => 'unraid-state', 'mount' => '/var/local/emhttp/devs.ini',
  'command' => 'Unraid 7.3 emhttpd state file (unassigned devices)']);
foreach ($smart as $slot => $txt) $h->file("unraid/smart/$slot", $txt, ['kind' => 'unraid-smart', 'layer' => 'unraid-state',
  'mount' => "/var/local/emhttp/smart/$slot", 'command' => 'smartctl -A as Unraid saves it per slot']);

$h->write($out, [
  'id' => 'unraid-16bay-sata-jbod',
  'description' => 'Unraid server with a 16-bay SATA JBOD behind a PCIe switch card with four 4-port AHCI controllers (QXP-1600eS + TL-D1600S type); 12 drives, 4 empty bays (HDD3, HDD7, SSD3, SSD4).',
  'source' => 'example',
  'written' => '2026-12-05',
  'os' => ['name' => 'Unraid', 'version' => '7.3.4', 'kernel' => '6.18.58-Unraid'],
  'tools' => ['lsblk' => 'util-linux 2.41', 'blkid' => 'util-linux 2.41', 'smartctl' => '7.5'],
  'anonymised' => ['serials' => 'invented', 'uuids' => 'invented', 'wwn' => 'none', 'mac' => 'none', 'hostname' => 'none'],
  'labels' => $labels,
  'notes' => 'Bays: each ASM1164 serves four bays in reverse port order (port 1 = highest bay of the group); controller 03:00.0 = HDD9-12, 04 = SSD1-4, 05 = HDD1-4, 06 = HDD5-8.',
]);
echo "wrote $out\n";

<?php
/* SPDX-License-Identifier: CC0-1.0
 * Example host (example data): a small NVMe-only Unraid box on an Intel N100 (Alder Lake-N) board: two M.2 NVMe drives on
 * the CPU's PCIe root ports at Gen3 x1 and x2, no SATA drive, the USB flash drive; Unraid 7 with no array, one btrfs pool
 * "fast" of both NVMe drives. Model strings per the vendors' datasheets, PCI ids per pci.ids, sizes by the IDEMA formula.
 * Run: php tools/examples/unraid-nvme-mini.php [hosts dir] */
require __DIR__ . '/../hostgen.php';
$out = ($argv[1] ?? __DIR__ . '/../../hosts') . '/unraid-nvme-mini';
$h = new HostGen();
$h->dev('/devices/virtual/dmi/id', 'dmi', ['sys_vendor' => 'Example Systems', 'product_name' => 'Mini PC N100', 'board_vendor' => 'Example Systems',
  'board_name' => 'N100 Board', 'bios_vendor' => 'American Megatrends International, LLC.', 'bios_version' => 'EX1.00', 'bios_date' => '01/01/2025']);
$nv = [['0000:00:1c.0', '54b8', '0000:01:00.0', '15b7:5030', 'WD_BLACK SN850X 2000GB', 2000, ['8.0', 1, '8.0', 1], '620361WD'],
       ['0000:00:1d.0', '54b0', '0000:02:00.0', 'c0a9:5421', 'CT4000P3PSSD8', 4000, ['8.0', 2, '8.0', 2], 'P9CR40A']];
$uuid = 'dddddddd-0000-4000-8000-00000000000f';
foreach ($nv as $i => [$rp, $rpid, $addr, $id, $model, $gb, $link, $fw]) {
  $r = $h->pci("/devices/pci0000:00/$rp", "8086:$rpid", '8086:7270', '0x060400', $link, 'pcieport');
  $c = $h->pci("$r/$addr", $id, $id, '0x010802', [$link[0], $link[1], '16.0', 4], 'nvme');
  $sn = sprintf('EXNV%02d%s', $i, strtoupper(substr(md5("mini-$i"), 0, 6)));
  $ctl = $h->dev("$c/nvme/nvme$i", 'nvme', ['model' => $model, 'serial' => $sn, 'firmware_rev' => $fw, 'address' => $addr, 'transport' => 'pcie', 'state' => 'live'], ['device' => "../../../$addr"]);
  $h->disk($ctl, ['kname' => "nvme{$i}n1", 'major' => 259, 'minor' => $i * 2, 'model' => $model, 'serial' => $sn, 'tran' => 'nvme', 'sectors' => idema_lba($gb), 'rota' => false,
    'links' => ['by-id/nvme-' . str_replace(' ', '_', $model) . "_$sn"], 'ptable' => ['PTUUID' => sprintf('%08x', crc32("mini-pt-$i")), 'PTTYPE' => 'dos'],
    'parts' => [[2048, idema_lba($gb) - 2048, ['UUID' => $uuid, 'UUID_SUB' => sprintf('eeeeeeee-0000-4000-8000-%012x', $i + 1), 'BLOCK_SIZE' => 4096, 'TYPE' => 'btrfs', 'USAGE' => 'filesystem',
      'PART_ENTRY_SCHEME' => 'dos', 'PART_ENTRY_NUMBER' => 1, 'PART_ENTRY_OFFSET' => 2048]]]]);
  $ids[$i] = str_replace(' ', '_', $model) . "_$sn";
}
$usb = '/devices/pci0000:00/0000:00:14.0/usb2/2-1/2-1:1.0/host0/target0:0:0/0:0:0:0';
$h->dev(dirname($usb, 2), 'scsi', [], [], ['DEVTYPE' => 'scsi_host']);
$h->dev(dirname($usb), 'scsi', [], [], ['DEVTYPE' => 'scsi_target']);
$h->dev($usb, 'scsi', ['vendor' => 'SanDisk', 'model' => 'Cruzer Fit', 'rev' => '1.00', 'type' => 0, 'state' => 'running'], [], ['DEVTYPE' => 'scsi_device', 'DRIVER' => 'sd']);
$h->disk($usb, ['kname' => 'sda', 'model' => 'Cruzer Fit', 'vendor' => 'SanDisk ', 'serial' => 'EXFL0001', 'tran' => 'usb', 'hctl' => '0:0:0:0', 'sectors' => 62521344, 'rota' => false, 'removable' => 1,
  'links' => ['by-id/usb-SanDisk_Cruzer_Fit_EXFL0001-0:0'], 'part_links' => [], 'ptable' => ['PTUUID' => '0e0a0001', 'PTTYPE' => 'dos'],
  'parts' => [[2048, 62519296, ['LABEL' => 'UNRAID', 'UUID' => '0E0A-0001', 'BLOCK_SIZE' => 512, 'TYPE' => 'vfat', 'USAGE' => 'filesystem', 'LABEL_LINK' => ['by-label/UNRAID']]]]]);
$h->file('unraid/disks.ini', "[\"fast\"]\nname=\"fast\"\ndevice=\"nvme0n1\"\nid=\"{$ids[0]}\"\ntype=\"Cache\"\ndeviceSb=\"nvme0n1p1\"\nfsType=\"btrfs\"\ntemp=\"41\"\n"
  . "[\"fast2\"]\nname=\"fast2\"\ndevice=\"nvme1n1\"\nid=\"{$ids[1]}\"\ntype=\"Cache\"\ndeviceSb=\"nvme1n1p1\"\ntemp=\"44\"\n"
  . "[\"flash\"]\nname=\"flash\"\ndevice=\"sda\"\nid=\"Cruzer_Fit_EXFL0001\"\ntype=\"Flash\"\n",
  ['kind' => 'unraid-state', 'layer' => 'unraid-state', 'mount' => '/var/local/emhttp/disks.ini', 'command' => 'Unraid emhttpd state file (fields cut to the ones the tests read)']);
$h->file('cmd/btrfs-filesystem-show.txt', "Label: none  uuid: $uuid\n\tTotal devices 2 FS bytes used 1\n\tdevid    1 size 1 used 1 path /dev/nvme0n1p1\n\tdevid    2 size 1 used 1 path /dev/nvme1n1p1\n\n",
  ['kind' => 'btrfs-show', 'layer' => 'hardware', 'command' => 'btrfs filesystem show --mounted --raw']);
$h->write($out, [
  'id' => 'unraid-nvme-mini',
  'description' => 'Small NVMe-only Unraid box (Intel N100 class): two NVMe drives on CPU root ports at Gen3 x1/x2, no SATA drives, no array, one btrfs pool "fast".',
  'source' => 'example',
  'written' => '2026-12-05',
  'os' => ['name' => 'Unraid', 'version' => '7.3.4', 'kernel' => '6.18.58-Unraid'],
  'tools' => ['lsblk' => 'util-linux 2.41', 'blkid' => 'util-linux 2.41', 'btrfs' => 'btrfs-progs 6.x'],
  'anonymised' => ['serials' => 'invented', 'uuids' => 'invented', 'wwn' => 'none', 'mac' => 'none', 'hostname' => 'none', 'dmi' => 'example values'],
]);
echo "wrote $out\n";

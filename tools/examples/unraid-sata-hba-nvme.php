<?php
/* SPDX-License-Identifier: CC0-1.0
 * Example host (example data): an Unraid server with the shapes real servers have: SATA drives on the chipset's AHCI
 * controller, a SAS drive behind an HBA (Broadcom SAS 9300-8i, SAS3008 1000:0097) holding an encrypted array disk, two NVMe
 * drives in a btrfs pool called "nvme", an unassigned NVMe drive whose controller name (nvme2) equals a pool slot name, a
 * zfs mirror of two SATA SSDs, the USB flash drive, and the virtual devices Unraid makes (md, dm, loop).
 * Model strings are datasheet model numbers; sizes follow the IDEMA LBA formula. Run: php tools/examples/unraid-sata-hba-nvme.php */
require __DIR__ . '/../hostgen.php';
$out = ($argv[1] ?? __DIR__ . '/../../hosts') . '/unraid-sata-hba-nvme';
$h = new HostGen();
$pci = '/devices/pci0000:00';
$sata = $h->pci("$pci/0000:00:17.0", '8086:7a62', '8086:7270', '0x010601', [], 'ahci');
$h->sata($sata, 1, 0, 0, ['kname' => 'sda', 'model' => 'TOSHIBA MG10ACA20TE', 'serial' => '2CJAAAAA', 'wwn' => '0x5000cca0aaaaaaa0', 'sectors' => idema_lba(20000), 'rota' => true,
  'links' => ['by-id/ata-TOSHIBA_MG10ACA20TE_2CJAAAAA'], 'ptable' => ['PTUUID' => 'aaaaaaaa-1111-4000-8000-000000000001', 'PTTYPE' => 'gpt'],
  'parts' => [[64, idema_lba(20000) - 98 - ((idema_lba(20000) - 98) % 8), ['PART_ENTRY_SCHEME' => 'gpt', 'PART_ENTRY_NUMBER' => 1]]]], ['caps' => 'c734ff2f']);
$h->devs["$sata/ata1/host0/target0:0:0/0:0:0:0/block/sda"]['S'][] = 'disk/by-path/pci-0000:00:17.0-ata-1';
$h->sata($sata, 2, 1, 1, ['kname' => 'sdb', 'model' => 'WDC WD80EFPX', 'serial' => 'ZA1BBBBB', 'wwn' => '0x5000c500aaaaaaa1', 'sectors' => idema_lba(8000), 'rota' => true,
  'links' => ['by-id/ata-WDC_WD80EFPX_ZA1BBBBB'], 'part_links' => [], 'ptable' => ['PTUUID' => 'aaaaaaaa-1111-4000-8000-000000000002', 'PTTYPE' => 'gpt'],
  'parts' => [[64, idema_lba(8000) - 98 - ((idema_lba(8000) - 98) % 8), ['UUID' => '11111111-2222-4333-8444-555555555555', 'BLOCK_SIZE' => 512, 'TYPE' => 'xfs', 'USAGE' => 'filesystem']]]], ['caps' => 'c734ff2f']);
$h->devs["$sata/ata2/host1/target1:0:0/1:0:0:0/block/sdb"]['S'][] = 'disk/by-id/wwn-0x5000c500aaaaaaa1';
foreach ([[4, 3, 'sde', 'S5AAAAAA'], [5, 4, 'sdf', 'S5BBBBBB']] as [$ata, $host, $k, $sn])
  $h->sata($sata, $ata, $host, $ata - 1, ['kname' => $k, 'model' => 'Samsung SSD 870 EVO 1TB', 'serial' => $sn, 'sectors' => idema_lba(1000), 'rota' => false, 'rev' => 'SVT02B6Q',
    'ptable' => ['PTTYPE' => 'dos'], 'parts' => [[64, idema_lba(1000) - 64, ['TYPE' => 'zfs_member', 'USAGE' => 'raid', 'LABEL' => 'tank']]]], ['caps' => 'c734ff2f']);
$h->devs["$sata/ata4/host3/target3:0:0/3:0:0:0/block/sde"]['S'] = []; $h->devs["$sata/ata4/host3/target3:0:0/3:0:0:0/block/sde/sde1"]['S'] = [];
$h->devs["$sata/ata5/host4/target4:0:0/4:0:0:0/block/sdf"]['S'] = []; $h->devs["$sata/ata5/host4/target4:0:0/4:0:0:0/block/sdf/sdf1"]['S'] = [];
// the HBA behind a chipset root port (root ports not recorded), one SAS drive (array disk3, encrypted: its partition is held by dm-0)
$hba = $h->pci("$pci/0000:00:1c.0/0000:03:00.0", '1000:0097', '1000:30e0', '0x010700', ['8.0', 4, '8.0', 8], 'mpt3sas');
$h->dev("$hba/host7", 'scsi', [], [], ['DEVTYPE' => 'scsi_host']);
$h->dev("$hba/host7/scsi_host/host7", 'scsi_host', ['proc_name' => 'mpt3sas'], ['device' => '../../../host7']);
$sd = "$hba/host7/port-7:2/end_device-7:2/target7:0:2/7:0:2:0";
$h->dev("$hba/host7/port-7:2/end_device-7:2/target7:0:2", 'scsi', [], [], ['DEVTYPE' => 'scsi_target']);
$h->dev($sd, 'scsi', ['vendor' => 'SEAGATE', 'model' => 'ST18000NM004J', 'rev' => 'E004', 'type' => 0, 'state' => 'running'], ['driver' => HostGen::rel($sd, '/bus/scsi/drivers/sd')], ['DEVTYPE' => 'scsi_device', 'DRIVER' => 'sd']);
$h->disk($sd, ['kname' => 'sdc', 'model' => 'ST18000NM004J', 'lsblk_model' => 'ST18000NM004J', 'vendor' => 'SEAGATE ', 'serial' => 'ZA1CCCCC', 'wwn' => '0x5000c500bbbbbbb2',
  'tran' => 'sas', 'hctl' => '7:0:2:0', 'sectors' => idema_lba(18000), 'rota' => true, 'links' => ['by-id/scsi-35000c500bbbbbbb2'], 'part_links' => [],
  'vpd80' => true, 'udev' => ['ID_TYPE' => 'disk', 'ID_BUS' => 'scsi', 'ID_VENDOR' => 'SEAGATE', 'ID_MODEL' => 'ST18000NM004J', 'ID_SERIAL' => '35000c500bbbbbbb2',
    'ID_SERIAL_SHORT' => '5000c500bbbbbbb2', 'ID_SCSI_SERIAL' => 'ZA1CCCCC', 'ID_WWN' => '0x5000c500bbbbbbb2'],
  'ptable' => ['PTUUID' => 'aaaaaaaa-1111-4000-8000-000000000003', 'PTTYPE' => 'gpt'],
  'parts' => [[64, idema_lba(18000) - 98 - ((idema_lba(18000) - 98) % 8), ['UUID' => 'aaaaaaaa-0000-4000-8000-000000000003', 'TYPE' => 'crypto_LUKS', 'USAGE' => 'crypto', 'VERSION' => '2'],
    ['dm-0' => '/devices/virtual/block/dm-0']]]]);
// USB flash drive (the Unraid boot device)
$usb = "$pci/0000:00:14.0/usb1/1-4/1-4:1.0/host8/target8:0:0/8:0:0:0";
$h->dev("$pci/0000:00:14.0/usb1/1-4/1-4:1.0/host8", 'scsi', [], [], ['DEVTYPE' => 'scsi_host']);
$h->dev("$pci/0000:00:14.0/usb1/1-4/1-4:1.0/host8/target8:0:0", 'scsi', [], [], ['DEVTYPE' => 'scsi_target']);
$h->dev($usb, 'scsi', ['vendor' => 'SanDisk', 'model' => 'Cruzer Fit', 'rev' => '1.00', 'type' => 0, 'state' => 'running'], [], ['DEVTYPE' => 'scsi_device', 'DRIVER' => 'sd']);
$h->disk($usb, ['kname' => 'sdd', 'model' => 'Cruzer Fit', 'vendor' => 'SanDisk ', 'serial' => '4C530001', 'tran' => 'usb', 'hctl' => '8:0:0:0', 'sectors' => 62521344, 'rota' => false, 'removable' => 1,
  'links' => ['by-id/usb-SanDisk_Cruzer_Fit_4C530001-0:0'], 'part_links' => [], 'ptable' => ['PTUUID' => '2732a1b2', 'PTTYPE' => 'dos'],
  'parts' => [[2048, 62519296, ['LABEL' => 'UNRAID', 'UUID' => '2732-64F5', 'BLOCK_SIZE' => 512, 'TYPE' => 'vfat', 'USAGE' => 'filesystem', 'LABEL_LINK' => ['by-label/UNRAID']]]]]);
// NVMe: the pool "nvme" is nvme1n1 (slot nvme) + nvme0n1 (slot nvme2); nvme2n1 (controller nvme2) is unassigned
$nv = [0 => ['0000:01:00.0', '15b7:5030', 'WD_BLACK SN850X 2000GB', 2000, '0001', 'bbbbbbbb-0000-4000-8000-00000000000b', 'cccccccc-0000-4000-8000-000000000002', 'btrfs'],
       1 => ['0000:02:00.0', '15b7:5030', 'WD_BLACK SN850X 2000GB', 2000, '0001', 'bbbbbbbb-0000-4000-8000-00000000000b', 'cccccccc-0000-4000-8000-000000000001', 'btrfs'],
       2 => ['0000:05:00.0', 'c0a9:5421', 'CT4000P3PSSD8', 4000, null, null, null, null]];
foreach ($nv as $i => [$addr, $id, $model, $gb, $ns, $uuid, $sub, $fs]) {
  $c = $h->pci("$pci/0000:00:1d.$i/$addr", $id, $id === '15b7:5030' ? '15b7:5030' : 'c0a9:5421', '0x010802', ['16.0', 4, '16.0', 4], 'nvme');
  $ctl = $h->dev("$c/nvme/nvme$i", 'nvme', ['model' => $model, 'serial' => "NV00$i", 'firmware_rev' => $id === '15b7:5030' ? '620361WD' : 'P9CR40A', 'address' => $addr, 'transport' => 'pcie', 'state' => 'live'], ['device' => '../../../' . $addr]);
  $k = "nvme{$i}n1";
  $h->disk($ctl, ['kname' => $k, 'major' => 259, 'minor' => $i * 2, 'model' => $model, 'serial' => "NV00$i", 'tran' => 'nvme', 'sectors' => idema_lba($gb), 'rota' => false,
    'links' => ['by-id/nvme-' . str_replace(' ', '_', $model) . "_NV00$i"], 'part_links' => [], 'ptable' => ['PTTYPE' => 'dos'],
    'parts' => [[64, idema_lba($gb) - 64, $fs ? ['UUID' => $uuid, 'UUID_SUB' => $sub, 'BLOCK_SIZE' => 4096, 'TYPE' => 'btrfs', 'USAGE' => 'filesystem'] : []]]]);
}
// virtual devices: the array's md devices (md1p1 of array 1, mdb1p1 of a second array), a loop device, dm-0 over md3p1
foreach (['loop0' => 7, 'md1p1' => 9, 'mdb1p1' => 9] as $v => $maj)
  $h->dev("/devices/virtual/block/$v", 'block', ['size' => 100, 'ro' => 0, 'removable' => 0], [], ['DEVTYPE' => 'disk', 'MAJOR' => $maj]);
$h->dev('/devices/virtual/block/dm-0', 'block', ['size' => 100, 'ro' => 0, 'removable' => 0, 'dm/name' => 'md3p1', 'dm/uuid' => 'CRYPT-LUKS2-aaaaaaaa00004000800000000000000003-md3p1'],
  ['slaves/md3p1' => '../../md3p1'], ['DEVTYPE' => 'disk', 'MAJOR' => 254, 'MINOR' => 0, 'DM_NAME' => 'md3p1']);

$disksIni = <<<'INI'
["parity"]
name="parity"
device="sda"
id="TOSHIBA_MG10ACA20TE_2CJAAAAA"
type="Parity"
["disk1"]
name="disk1"
device="sdb"
id="WDC_WD80EFPX_ZA1BBBBB"
type="Data"
deviceSb="md1p1"
luksState="0"
fsType="xfs"
["disk3"]
name="disk3"
device="sdc"
id="ST18000NM004J_ZA1CCCCC"
type="Data"
deviceSb="md3p1"
luksState="1"
fsType="xfs"
["nvme"]
name="nvme"
device="nvme1n1"
id="WD_BLACK_SN850X_2000GB_NV001"
type="Cache"
deviceSb="nvme1n1p1"
fsType="btrfs"
["nvme2"]
name="nvme2"
device="nvme0n1"
id="WD_BLACK_SN850X_2000GB_NV000"
type="Cache"
deviceSb="nvme0n1p1"
["tank"]
name="tank"
device="sde"
id="Samsung_SSD_870_EVO_1TB_S5AAAAAA"
type="Cache"
fsType="zfs"
["tank2"]
name="tank2"
device="sdf"
id="Samsung_SSD_870_EVO_1TB_S5BBBBBB"
type="Cache"
["flash"]
name="flash"
device="sdd"
id="Cruzer_Fit"
type="Flash"

INI;
$h->file('unraid/disks.ini', $disksIni, ['kind' => 'unraid-state', 'layer' => 'unraid-state', 'mount' => '/var/local/emhttp/disks.ini', 'command' => 'Unraid emhttpd state file (array and pool slots; fields cut to the ones the tests read)']);
$h->file('unraid/devs.ini', "[\"dev1\"]\nname=\"dev1\"\ndevice=\"nvme2n1\"\nid=\"CT4000P3PSSD8_NV002\"\n[\"dev2\"]\nname=\"dev2\"\ndevice=\"sdz\"\nid=\"gone\"\n",
  ['kind' => 'unraid-state', 'layer' => 'unraid-state', 'mount' => '/var/local/emhttp/devs.ini', 'command' => 'Unraid emhttpd state file (unassigned devices; dev2 is a drive that went away)']);
$h->file('cmd/btrfs-filesystem-show.txt', "Label: none  uuid: bbbbbbbb-0000-4000-8000-00000000000b\n\tTotal devices 2 FS bytes used 1\n\tdevid    1 size 1 used 1 path /dev/nvme1n1p1\n\tdevid    2 size 1 used 1 path /dev/nvme0n1p1\n\n",
  ['kind' => 'btrfs-show', 'layer' => 'hardware', 'command' => 'btrfs filesystem show --mounted --raw']);
$h->file('cmd/zpool-status-P.txt', "  pool: tank\n state: ONLINE\nconfig:\n\n\tNAME           STATE     READ WRITE CKSUM\n\ttank           ONLINE       0     0     0\n\t  mirror-0     ONLINE       0     0     0\n\t    /dev/sde1  ONLINE       0     0     0\n\t    /dev/sdf1  ONLINE       0     0     0\n\nerrors: No known data errors\n",
  ['kind' => 'zpool-status-P', 'layer' => 'hardware', 'command' => 'zpool status -P']);
$h->file('cmd/zpool-status-gP.txt', "  pool: tank\n state: ONLINE\nconfig:\n\n\tNAME                      STATE     READ WRITE CKSUM\n\ttank                      ONLINE       0     0     0\n\t  1111111111111111111     ONLINE       0     0     0\n\t    2222222222222222222   ONLINE       0     0     0\n\t    3333333333333333333   ONLINE       0     0     0\n\nerrors: No known data errors\n",
  ['kind' => 'zpool-status-gP', 'layer' => 'hardware', 'command' => 'zpool status -gP']);
$h->write($out, [
  'id' => 'unraid-sata-hba-nvme',
  'description' => 'Unraid server: parity and a data disk on the chipset SATA, an encrypted SAS data disk behind a SAS3008 HBA, a btrfs pool of two NVMe drives named "nvme", an unassigned NVMe drive, a zfs mirror of two SATA SSDs, the USB flash drive, md/dm/loop devices.',
  'source' => 'example',
  'written' => '2026-12-05',
  'os' => ['name' => 'Unraid', 'version' => '7.3.4', 'kernel' => '6.18.58-Unraid'],
  'tools' => ['lsblk' => 'util-linux 2.41', 'blkid' => 'util-linux 2.41', 'btrfs' => 'btrfs-progs 6.x', 'zpool' => 'OpenZFS 2.3'],
  'anonymised' => ['serials' => 'invented', 'uuids' => 'invented', 'wwn' => 'invented', 'mac' => 'none', 'hostname' => 'none'],
]);
echo "wrote $out\n";

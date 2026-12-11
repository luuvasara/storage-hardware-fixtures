<?php
/* SPDX-License-Identifier: CC0-1.0
 * hostgen.php - writes an EXAMPLE host (example data, no real server) in the format of this repository, so example hosts
 * are authored in code and stay reproducible: `php tools/examples/<host>.php` rewrites hosts/<host>/. A captured host is
 * written by tools/capture.php instead; both give the same files.
 *
 * The sysfs layer follows the layout the kernel uses (ata ports, links and SCSI hosts under their controller, block
 * devices under their SCSI device or NVMe controller, PCI functions under their bridges); each record is a umockdev text
 * record. lsblk.json follows `lsblk --json --output-all --bytes` of util-linux 2.41 (every column; null where a column
 * has no value). blkid.export follows `blkid -p -o export <node>...`. */

class HostGen {
  public $devs = [];        // path => ['E' => [], 'A' => [], 'L' => [], 'N' => null, 'S' => []]
  public $blk = [];         // kname => lsblk record (children nested at write time)
  public $blkid = [];       // node => [KEY => value]
  public $files = [];       // extra files: path => [content, manifest entry]
  const LSBLK_COLS = ['alignment', 'id-link', 'id', 'disc-aln', 'dax', 'disc-gran', 'disk-seq', 'disc-max', 'disc-zero', 'fsavail',
    'fsroots', 'fssize', 'fstype', 'fsused', 'fsuse%', 'fsver', 'group', 'hctl', 'hotplug', 'kname', 'label', 'log-sec', 'maj:min',
    'maj', 'min', 'min-io', 'mode', 'model', 'mq', 'name', 'opt-io', 'owner', 'partflags', 'partlabel', 'partn', 'parttype',
    'parttypename', 'partuuid', 'path', 'phy-sec', 'pkname', 'pttype', 'ptuuid', 'ra', 'rand', 'rev', 'rm', 'ro', 'rota',
    'rq-size', 'sched', 'serial', 'size', 'start', 'state', 'subsystems', 'mountpoint', 'mountpoints', 'tran', 'type', 'uuid',
    'vendor', 'wsame', 'wwn', 'zoned', 'zone-sz', 'zone-wgran', 'zone-app', 'zone-nr', 'zone-omax', 'zone-amax'];
  private $seq = 0; private $minor = [];

  function dev(string $path, string $sub, array $attr = [], array $links = [], array $props = []): string {
    $d = $this->devs[$path] ?? ['E' => [], 'A' => [], 'L' => [], 'N' => null, 'S' => []];
    if ($sub !== '') $d['E'] = ['SUBSYSTEM' => $sub] + $props + $d['E']; else $d['E'] = $props + $d['E'];
    foreach ($attr as $k => $v) $d['A'][$k] = (string)$v;
    foreach ($links as $k => $v) $d['L'][$k] = $v;
    $this->devs[$path] = $d;
    return $path;
  }

  /* SCSI VPD page 0x80 (Unit Serial Number, SPC-4 7.8.16): peripheral byte, page code 0x80, 2-byte length, the serial;
   * for an ATA drive libata gives the 20-character ATA serial field, padded with blanks in front as drives fill it */
  static function vpd80(string $serial): string {
    $sn = str_pad($serial, 20, ' ', STR_PAD_LEFT);
    return "\x00\x80" . pack('n', strlen($sn)) . $sn;
  }

  static function rel(string $fromDir, string $to): string {
    $a = explode('/', trim($fromDir, '/')); $b = explode('/', trim($to, '/'));
    while ($a && $b && $a[0] === $b[0]) { array_shift($a); array_shift($b); }
    return rtrim(str_repeat('../', count($a)) . implode('/', $b), '/');
  }

  /* a PCI function. $link: [current GT/s, current width, max GT/s, max width] or [] */
  function pci(string $path, string $id, string $sub = '0000:0000', string $class = '0x060400', array $link = [], string $driver = ''): string {
    [$v, $d] = explode(':', $id); [$sv, $sd] = explode(':', $sub);
    $a = ['vendor' => "0x$v", 'device' => "0x$d", 'subsystem_vendor' => "0x$sv", 'subsystem_device' => "0x$sd", 'class' => $class];
    if ($link) $a += ['current_link_speed' => "{$link[0]} GT/s PCIe", 'current_link_width' => $link[1], 'max_link_speed' => "{$link[2]} GT/s PCIe", 'max_link_width' => $link[3]];
    $l = $driver !== '' ? ['driver' => self::rel($path, "/bus/pci/drivers/$driver")] : [];
    $p = ['PCI_ID' => strtoupper("$v:$d"), 'PCI_SUBSYS_ID' => strtoupper("$sv:$sd"), 'PCI_SLOT_NAME' => basename($path)];
    if ($driver !== '') $p = ['DRIVER' => $driver] + $p;
    return $this->dev($path, 'pci', $a, $l, $p);
  }

  function aer(string $path, array $counts = [0, 0, 0]): void {
    foreach (['correctable' => 'COR', 'nonfatal' => 'NONFATAL', 'fatal' => 'FATAL'] as $k => $t)
      $this->devs[$path]['A']["aer_dev_$k"] = "TOTAL_ERR_$t " . array_shift($counts);
  }

  private function node(string $path, string $name, array $links): void {
    $this->devs[$path]['N'] = $name;
    $this->devs[$path]['S'] = $links;
    $this->devs[$path]['E']['DEVNAME'] = "/dev/$name";
    if ($links) $this->devs[$path]['E']['DEVLINKS'] = implode(' ', array_map(function ($l) { return "/dev/$l"; }, $links));
  }

  /* a whole disk under $parent (its SCSI device or NVMe controller). $disk: kname, sectors, rota, model, serial, wwn, tran,
   * hctl, vendor, rev, links (by-id/by-path names, without /dev/disk/), parts: [[start, size, blkid], ...] with blkid
   * the partition's blkid -p fields; ptable: blkid fields of the whole disk (PTTYPE, PTUUID); udev: ID_ properties of the
   * disk (udev's database); vpd80: true = the SCSI device gets vpd_pg80 with the serial (SATA and SAS drives have no sysfs
   * "serial" attribute, the kernel shows the serial in VPD page 0x80) */
  function disk(string $parent, array $x): string {
    $k = $x['kname']; $path = "$parent/block/$k";
    $maj = $x['major'] ?? 8; $min = $this->minor[$maj] = ($this->minor[$maj] ?? -16) + ($maj === 8 ? 16 : 1);
    if (isset($x['minor'])) $min = $x['minor'];
    $phys = $x['phys'] ?? ($x['rota'] ? 4096 : 512);
    $this->dev($path, 'block', ['size' => $x['sectors'], 'ro' => 0, 'removable' => $x['removable'] ?? 0, 'dev' => "$maj:$min",
      'queue/rotational' => (int)$x['rota'], 'queue/logical_block_size' => 512, 'queue/physical_block_size' => $phys],
      ($x['device_link'] ?? true) ? ['device' => self::rel($path, $parent)] : [],
      ['DEVTYPE' => 'disk', 'MAJOR' => $maj, 'MINOR' => $min] + ($x['udev'] ?? []));
    if (!empty($x['vpd80']) && isset($x['serial'])) $this->devs[$parent]['A']['vpd_pg80'] = self::vpd80($x['serial']);
    $this->node($path, $k, array_map(function ($l) { return "disk/$l"; }, $x['links'] ?? []));
    foreach ($x['holders'] ?? [] as $h => $t) $this->devs[$path]['L']["holders/$h"] = self::rel("$path/holders", $t);
    $rec = ['name' => $k, 'kname' => $k, 'path' => "/dev/$k", 'maj:min' => "$maj:$min", 'maj' => (string)$maj, 'min' => (string)$min,
      'rm' => (bool)($x['removable'] ?? 0), 'ro' => false, 'size' => $x['sectors'] * 512, 'type' => 'disk', 'rota' => (bool)$x['rota'],
      'model' => $x['lsblk_model'] ?? $x['model'] ?? null, 'serial' => $x['serial'] ?? null, 'wwn' => $x['wwn'] ?? null, 'tran' => $x['tran'] ?? null,
      'hctl' => $x['hctl'] ?? null, 'vendor' => $x['vendor'] ?? null, 'rev' => $x['rev'] ?? null, 'log-sec' => 512, 'phy-sec' => $phys,
      'min-io' => $phys, 'opt-io' => 0, 'ra' => 128, 'rq-size' => 256, 'sched' => $x['rota'] ? 'mq-deadline' : 'none',
      'state' => ($x['tran'] ?? '') === 'nvme' ? 'live' : 'running', 'pttype' => $x['ptable']['PTTYPE'] ?? null, 'ptuuid' => $x['ptable']['PTUUID'] ?? null,
      'id' => $x['id'] ?? null, 'id-link' => $x['id_link'] ?? null, 'subsystems' => $x['subsystems'] ?? 'block', 'fstype' => $x['fs']['TYPE'] ?? null,
      'uuid' => $x['fs']['UUID'] ?? null, 'label' => $x['fs']['LABEL'] ?? null, 'mountpoints' => [null], 'children' => []];
    $this->blkid["/dev/$k"] = ($x['ptable'] ?? []) + ($x['fs'] ?? []);
    $n = 0;
    foreach ($x['parts'] ?? [] as $pt) {
      $n++; $pk = (preg_match('/\d$/', $k) ? "{$k}p" : $k) . $n; $pp = "$path/$pk";
      $this->dev($pp, 'block', ['start' => $pt[0], 'size' => $pt[1], 'partition' => $n, 'ro' => 0, 'dev' => "$maj:" . ($min + $n)], [],
        ['DEVTYPE' => 'partition', 'MAJOR' => $maj, 'MINOR' => $min + $n, 'PARTN' => $n]);
      $this->node($pp, $pk, array_map(function ($l) use ($n) { return "disk/$l-part$n"; }, $x['part_links'] ?? $x['links'] ?? []));
      foreach ($pt[3] ?? [] as $h => $t) $this->devs[$pp]['L']["holders/$h"] = self::rel("$pp/holders", $t);
      $fs = $pt[2] ?? [];
      foreach ($fs['LABEL_LINK'] ?? [] as $l) $this->devs[$pp]['S'][] = "disk/$l";
      unset($fs['LABEL_LINK']);
      $this->blkid["/dev/$pk"] = $fs;
      $rec['children'][] = ['name' => $pk, 'kname' => $pk, 'path' => "/dev/$pk", 'maj:min' => "$maj:" . ($min + $n), 'maj' => (string)$maj, 'min' => (string)($min + $n),
        'rm' => (bool)($x['removable'] ?? 0), 'ro' => false, 'size' => $pt[1] * 512, 'type' => 'part', 'rota' => (bool)$x['rota'], 'pkname' => $k,
        'start' => $pt[0], 'partn' => $n, 'log-sec' => 512, 'phy-sec' => $phys, 'fstype' => $fs['TYPE'] ?? null, 'uuid' => $fs['UUID'] ?? null,
        'label' => $fs['LABEL'] ?? null, 'fsver' => $fs['VERSION'] ?? null, 'pttype' => $x['ptable']['PTTYPE'] ?? null,
        'parttype' => $pt[4] ?? null, 'mountpoints' => [null]];
    }
    $this->blk[$k] = $rec;
    return $path;
  }

  /* one SATA port of an AHCI controller with (or without) a disk: ataN, linkN, hostH, the SCSI target and device */
  function sata(string $ctl, int $ata, int $host, int $portNo, ?array $disk, array $o = []): ?string {
    $ap = "$ctl/ata$ata";
    $this->dev("$ap/ata_port/ata$ata", 'ata_port', ['port_no' => $portNo, 'idle_irq' => 0, 'nr_pmp_links' => 0], ['device' => '../../../ata' . $ata]);
    $spd = $o['speed'] ?? '6.0 Gbps';
    $this->dev("$ap/link$ata/ata_link/link$ata", 'ata_link', ['sata_spd' => $disk ? $spd : '<unknown>', 'hw_sata_spd_limit' => $o['limit'] ?? '6.0 Gbps',
      'sata_spd_limit' => '<unknown>'], ['device' => '../../../link' . $ata]);
    $sh = "$ap/host$host";
    $this->dev($sh, 'scsi', [], [], ['DEVTYPE' => 'scsi_host']);
    $this->dev("$sh/scsi_host/host$host", 'scsi_host', ['proc_name' => 'ahci', 'ahci_host_caps' => $o['caps'] ?? 'ee349f37',
      'em_message_type' => $o['em'] ?? 0, 'link_power_management_policy' => $o['lpm'] ?? 'max_performance'], ['device' => '../../../host' . $host]);
    if (!$disk) return null;
    $t = "$sh/target$host:0:0"; $sd = "$t/$host:0:0:0";
    $this->dev($t, 'scsi', [], [], ['DEVTYPE' => 'scsi_target']);
    $this->dev($sd, 'scsi', ['vendor' => 'ATA', 'model' => substr($disk['model'], 0, 16), 'rev' => $disk['rev'] ?? '0001', 'type' => 0, 'state' => 'running'],
      ['driver' => self::rel($sd, '/bus/scsi/drivers/sd')], ['DEVTYPE' => 'scsi_device', 'DRIVER' => 'sd']);
    $this->dev("$ap/link$ata/dev$ata.0/ata_device/dev$ata.0", 'ata_device', ['class' => 'ata'], ['device' => '../../../dev' . $ata . '.0']);
    $disk += ['tran' => 'sata', 'hctl' => "$host:0:0:0", 'vendor' => 'ATA     ', 'lsblk_model' => $disk['model'], 'subsystems' => 'block:scsi:pci'];
    if (isset($disk['serial'])) {   // udev's ata_id: model with blanks as "_", then "_" and the serial
      $m = str_replace(' ', '_', $disk['lsblk_model']);
      $disk['udev'] = ($disk['udev'] ?? []) + ['ID_ATA' => 1, 'ID_TYPE' => 'disk', 'ID_BUS' => 'ata', 'ID_MODEL' => $m, 'ID_REVISION' => $disk['rev'] ?? '0001',
        'ID_SERIAL' => "{$m}_{$disk['serial']}", 'ID_SERIAL_SHORT' => $disk['serial']];
      $disk += ['vpd80' => true];
    }
    $disk['model'] = substr($disk['model'], 0, 16);
    return $this->disk($sd, $disk);
  }

  function file(string $path, string $content, array $entry): void { $this->files[$path] = [$content, ['path' => $path] + $entry]; }

  function umockdev(): string {
    // no comment line: umockdev's own parser wants "P:" as the first line ("device descriptions must start with a
    // P: /devices/path/... line"); where the file came from is in the manifest
    $out = '';
    $p = array_keys($this->devs); sort($p);
    foreach ($p as $path) {
      $d = $this->devs[$path];
      $out .= ($out === '' ? '' : "\n") . "P: $path\n";
      if ($d['N'] !== null) $out .= "N: {$d['N']}\n";
      foreach ($d['S'] as $s) $out .= "S: $s\n";
      foreach ($d['E'] as $k => $v) $out .= "E: $k=$v\n";
      $a = $d['A']; ksort($a);
      // binary (a NUL byte or not UTF-8, such as vpd_pg80) as H: hex, byte for byte; text as A: with sysfs's final newline
      foreach ($a as $k => $v) $out .= strpos($v, "\0") !== false || !preg_match('//u', $v) ? "H: $k=" . bin2hex($v) . "\n" : "A: $k=" . addcslashes($v . "\n", "\\\n") . "\n";
      $l = $d['L']; ksort($l);
      foreach ($l as $k => $v) $out .= "L: $k=$v\n";
    }
    return $out;
  }

  function lsblk(): string {
    $all = [];
    $fill = function ($r) { $o = []; foreach (self::LSBLK_COLS as $c) $o[$c] = $r[$c] ?? null; if (isset($r['children'])) $o['children'] = $r['children']; return $o; };
    foreach ($this->blk as $r) {
      $kids = array_map($fill, $r['children']);
      unset($r['children']);
      $o = $fill($r);
      if ($kids) $o['children'] = $kids;
      $all[] = $o;
    }
    return json_encode(['blockdevices' => $all], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
  }

  function blkidExport(): string {
    $o = [];
    foreach ($this->blkid as $node => $f) {
      $s = "DEVNAME=$node\n";
      foreach ($f as $k => $v) $s .= "$k=$v\n";
      $o[] = $s;
    }
    return implode("\n", $o);
  }

  /* writes hosts/<id>/: manifest.json, sysfs.umockdev, lsblk.json, blkid.export and the extra files */
  function write(string $dir, array $manifest): void {
    // built next to the old fixture and swapped in only when every file is written: a failed write (disk full, a path that
    // cannot be created) throws and leaves the previous fixture as it was
    $final = $dir; $dir = rtrim($dir, '/') . '.new';
    if (file_exists($dir)) exec('rm -rf ' . escapeshellarg($dir));
    if (!mkdir($dir, 0755, true)) throw new RuntimeException("cannot create $dir");
    $put = function ($p, $c) use ($dir) {
      if (!is_dir(dirname("$dir/$p")) && !mkdir(dirname("$dir/$p"), 0755, true)) { exec('rm -rf ' . escapeshellarg($dir)); throw new RuntimeException("cannot create the directory of $dir/$p"); }
      if (file_put_contents("$dir/$p", $c) !== strlen($c)) { exec('rm -rf ' . escapeshellarg($dir)); throw new RuntimeException("cannot write $dir/$p"); }
    };
    $files = [];
    $put('sysfs.umockdev', $this->umockdev());
    $files[] = ['path' => 'sysfs.umockdev', 'kind' => 'umockdev', 'layer' => 'hardware', 'command' => 'umockdev-record --all (block devices, their parents, ata/scsi/dmi classes)'];
    if ($this->blk) {
      $put('lsblk.json', $this->lsblk());
      $files[] = ['path' => 'lsblk.json', 'kind' => 'lsblk', 'layer' => 'hardware', 'command' => 'lsblk --json --output-all --bytes'];
      $put('blkid.export', $this->blkidExport());
      $files[] = ['path' => 'blkid.export', 'kind' => 'blkid', 'layer' => 'hardware', 'command' => 'blkid -p -o export <every disk and partition node>'];
    }
    ksort($this->files);
    $platforms = [];
    foreach ($this->files as $p => [$c, $e]) {   // a file under platforms/<name>/ belongs to that platform's layer
      if (preg_match('#^platforms/([a-z0-9]+)/#', $p, $pm)) { $e['platform'] = $pm[1]; $platforms[$pm[1]] = true; }
      $put($p, $c); $files[] = $e;
    }
    $m = ['format' => 'hwfx', 'format_version' => 2] + $manifest + ['platforms' => array_keys($platforms), 'files' => $files];
    $put('manifest.json', json_encode($m, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    if (file_exists($final)) exec('rm -rf ' . escapeshellarg($final));
    if (!rename($dir, $final)) throw new RuntimeException("cannot move $dir to $final");
  }
}

/* IDEMA LBA1-03: user LBAs of a drive of $gb decimal gigabytes, 512-byte sectors */
function idema_lba(int $gb): int { return 97696368 + 1953504 * ($gb - 50); }

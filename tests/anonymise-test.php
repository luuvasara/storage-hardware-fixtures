<?php
/* SPDX-License-Identifier: CC0-1.0
 * Anonymisation of tools/capture.php against every form an identifier takes on a real host: drive serials (sysfs, udev
 * ID_SERIAL/ID_SERIAL_SHORT/ID_SCSI_SERIAL, lsblk, smartctl JSON and its text lines, Unraid's ids), WWNs and SAS addresses
 * (bare, 0x, naa., eui., the 3-prefix of scsi- links, colon- and space-separated, smartctl's "5 000c50 0bbbbbbb2" and its
 * naa/oui/id object), NVMe eui/nguid/uuid/wwid/subsysnqn/hostnqn/hostid, blkid UUID, PTUUID/PART_ENTRY_UUID/
 * PART_ENTRY_NAME/LABEL, LABEL_FATBOOT. Everything is planted into a loaded example host; the search below is the test's own (every
 * planted value, compared with separators and case removed), not the capture's.
 * Controls: --keep-ids must leave the values (the search can fail); HWFX_CAPTURE_SKIP_REDACT=<kind> must make the
 * capture's own verification refuse (exit 3) for each kind. Run: php tests/anonymise-test.php */
require __DIR__ . '/../lib/hwfx.php';
/* HWFX_CAPTURE=py runs tools/capture.py instead of tools/capture.php (the same cases, the same expectations) */
$CAP = getenv('HWFX_CAPTURE') === 'py' ? 'python3 ' . escapeshellarg(__DIR__ . '/../tools/capture.py') : 'php ' . escapeshellarg(__DIR__ . '/../tools/capture.php');
echo 'capture: ' . (getenv('HWFX_CAPTURE') === 'py' ? 'tools/capture.py' : 'tools/capture.php') . "\n";
$fail = 0; $is = function ($what, $ok) use (&$fail) { echo ($ok ? 'ok   ' : 'FAIL ') . "$what\n"; if (!$ok) $fail = 1; };
$W = __DIR__ . '/.work/anonymise'; exec('rm -rf ' . escapeshellarg($W));
$host = __DIR__ . '/../hosts/sata-hba-nvme';
$R = "$W/root"; hwfx_load($host, $R);
$put = function ($f, $v) { @mkdir(dirname($f), 0755, true); file_put_contents($f, $v); };
$sdc = realpath("$R/sys/block/sdc"); $scsi = realpath("$sdc/device"); $ns = realpath("$R/sys/block/nvme0n1"); $ctl = realpath("$ns/device");
// identifiers (all example values); the test searches for each of these after the capture
$P = [
  'serial' => 'ZA1CCCCC', 'scsi_serial' => 'ZA1CCCCC0000C123ABCD', 'wwn' => '5000c500bbbbbbb2', 'sas' => '5000c500bbbbbbb1', 'attached_sas' => '500605b00e1d2c30',
  'nv_serial' => 'NV000', 'eui' => '0025385b71b23456', 'nguid' => '0123456789abcdef0025385b71b23456', 'nsuuid' => 'a1b2c3d4-0000-4000-8000-0000000000a1',
  'hostid' => '11112222-3333-4444-5555-666677778888', 'ptuuid' => 'aaaaaaaa-1111-4000-8000-000000000003', 'partuuid' => '9f0e1d2c-3b4a-4596-8877-665544332211',
  'partname' => 'secret-partition-name', 'splabel' => "Media Vault \u{e4}12", 'embedded' => 'QX7RT2KP9M',
  'splabel_plain' => 'Media_Vault_12', 'pname' => "Data Store \u{f6}x", 'pname_plain' => 'Data_Store_x', /* udev's plain forms drop what they cannot keep */ 'nalabel' => "\u{c4}\u{e4}kk\u{f6}nen", 'label' => 'mediadisk7', 'fsuuid' => 'aaaaaaaa-0000-4000-8000-000000000003', 'fatlabel' => 'FATLBL42',
  'vpd_serial' => 'VPD8SER77Q',   // a SATA serial known only from vpd_pg80 (no sysfs serial, no udev entry, not in lsblk)
  // encodings: a FAT label in Latin-1 (not UTF-8: json_encode refuses it), a partition name with a slash and quotes
  'latin1' => "Caf\xe9 Disk9", 'slashname' => 'my/"quoted" part',
  // nvme id-ctrl (serial padded with blanks, the NQN carrying it, FGUID) and dmidecode (system/board serials, UUID, asset tag)
  'idc_serial' => 'S4EWNX0R123456', 'fguid' => 'a1b2c3d4-e5f6-4a5b-8c7d-0123456789ab', 'dmi_serial' => 'DMISER12345X',
  'dmi_uuid' => '4c4c4544-0042-3510-8051-b2c04f4a3332', 'board_serial' => '.7XYZ123.CN1234567890AB.', 'asset' => 'ASSET-TAG-9981',
];
// sysfs attributes
$put("$scsi/wwid", "naa.{$P['wwn']}\n"); $put("$scsi/sas_address", "0x{$P['sas']}\n");
$put("$ns/nguid", substr($P['nguid'], 0, 8) . '-' . substr($P['nguid'], 8, 4) . '-' . substr($P['nguid'], 12, 4) . '-' . substr($P['nguid'], 16, 4) . '-' . substr($P['nguid'], 20) . "\n");
$put("$ns/eui", implode(' ', str_split($P['eui'], 2)) . "\n"); $put("$ns/uuid", "{$P['nsuuid']}\n"); $put("$ns/wwid", "eui.{$P['eui']}\n");
$put("$ctl/subsysnqn", "nqn.2014.08.org.nvmexpress:15b75030{$P['nv_serial']}     WD_BLACK SN850X 2000GB\n");
$put("$ctl/hostnqn", "nqn.2014-08.org.nvmexpress:uuid:{$P['hostid']}\n"); $put("$ctl/hostid", "{$P['hostid']}\n");
// a label with a space and a non-ASCII letter on sdb1 in its encodings (udev \xNN, udev with "_", blkid backslash, lsblk JSON),
// the same label inside a binary attribute (recorded as H: hex), and a serial embedded in a longer token
$sdb = realpath("$R/sys/block/sdb"); [$bma, $bmi] = explode(':', trim(file_get_contents("$sdb/dev")));
$enc = ''; foreach (str_split($P['splabel']) as $c) $enc .= preg_match('/[A-Za-z0-9]/', $c) ? $c : sprintf('\\x%02x', ord($c));
$penc = ''; foreach (str_split($P['pname']) as $c) $penc .= preg_match('/[A-Za-z0-9]/', $c) ? $c : sprintf('\\x%02x', ord($c));
$put("$R/run/udev/data/b$bma:" . ($bmi + 1), "E:ID_FS_LABEL={$P['splabel_plain']}\nE:ID_FS_LABEL_ENC=$enc\nE:ID_PART_ENTRY_NAME={$P['pname_plain']}\nE:ID_PART_ENTRY_NAME_ENC=$penc\n");
$put(realpath("$sdb/device") . '/vendor', "ATA\0" . $P['splabel'] . "\0\n");
$put("$scsi/rev", "rev-{$P['embedded']}-x\n");
// sde (SATA): its serial only in VPD page 0x80 (binary, never recorded) and inside a recorded attribute
$sde = realpath("$R/sys/block/sde/device");
$put("$sde/vpd_pg80", "\x00\x80\x00\x14" . str_pad($P['vpd_serial'], 20, ' ', STR_PAD_LEFT)); $put("$sde/rev", "R{$P['vpd_serial']}\n");
// a non-ASCII label (only 5 ASCII letters in it) on sdf1, and the same label inside a longer token of a recorded attribute
$put(realpath("$R/sys/block/sdf/device") . '/rev', "V{$P['nalabel']}7\n");
// udev database of sdc and sdc1
$dev = trim(file_get_contents("$sdc/dev")); [$ma, $mi] = explode(':', $dev);
$put("$R/run/udev/data/b$dev", "E:ID_SERIAL=SEAGATE_ST18000NM004J_{$P['serial']}\nE:ID_SERIAL_SHORT={$P['serial']}\nE:ID_SCSI_SERIAL={$P['scsi_serial']}\nE:ID_SERIAL_SHORT2=Z{$P['embedded']}9\n"
  . "E:ID_WWN=0x{$P['wwn']}\nE:ID_WWN_WITH_EXTENSION=0x{$P['wwn']}\nE:ID_PATH=pci-0000:03:00.0-sas-0x{$P['sas']}-lun-0\nE:ID_PART_TABLE_UUID={$P['ptuuid']}\n");
$put("$R/run/udev/data/b$ma:" . ($mi + 1), "E:ID_PART_ENTRY_NAME={$P['partname']}\nE:ID_PART_ENTRY_UUID={$P['partuuid']}\nE:ID_FS_UUID={$P['fsuuid']}\nE:ID_FS_LABEL={$P['label']}\n");
// command output: lsblk (the host's, with id-link and partlabel), blkid, smartctl JSON for the SAS and the NVMe drive
$F = "$W/from"; mkdir("$F/smartctl", 0755, true);
$ls = hwfx_json($host, 'lsblk');
foreach ($ls['blockdevices'] as &$b) { if ($b['kname'] === 'sdb') $b['children'][0]['label'] = $P['splabel']; if ($b['kname'] === 'sdf') $b['children'][0]['label'] = $P['nalabel']; }
unset($b);
foreach ($ls['blockdevices'] as &$b) if ($b['kname'] === 'sde') $b['children'][0]['partlabel'] = $P['slashname'];
unset($b);
foreach ($ls['blockdevices'] as &$b) if ($b['kname'] === 'sdc') { $b['serial'] = $P['embedded']; $b['id-link'] = "wwn-0x{$P['wwn']}"; $b['id'] = "35{$P['wwn']}"; $b['children'][0]['partlabel'] = $P['partname']; $b['children'][0]['partuuid'] = $P['partuuid']; $b['children'][0]['label'] = $P['label']; }
unset($b);
file_put_contents("$F/lsblk.json", json_encode($ls, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
file_put_contents("$F/blkid.export", hwfx_text($host, 'blkid') . "\nDEVNAME=/dev/sdb1\nLABEL=" . addcslashes($P['splabel'], ' ') . "\n\nDEVNAME=/dev/sde1\nLABEL_FATBOOT=" . addcslashes($P['latin1'], ' ') . "\n\nDEVNAME=/dev/sdc1\nUUID={$P['fsuuid']}\nTYPE=crypto_LUKS\nPART_ENTRY_UUID={$P['partuuid']}\nPART_ENTRY_NAME={$P['partname']}\nLABEL={$P['label']}\nLABEL_FATBOOT={$P['fatlabel']}\nPTUUID={$P['ptuuid']}\n");
$out = ["smartctl 7.5 2025-04-30 r5714 [x86_64-linux-6.18.58-Unraid] (local build)", "Serial number:        {$P['serial']}", 'Logical Unit id:      0x' . $P['wwn'],
  'LU WWN Device Id: ' . $P['wwn'][0] . ' ' . substr($P['wwn'], 1, 6) . ' ' . substr($P['wwn'], 7), "SAS address = 0x{$P['sas']}", "attached SAS address = 0x{$P['attached_sas']}",
  'WWN: ' . implode(':', str_split($P['wwn'], 2))];
file_put_contents("$F/smartctl/sdc.json", json_encode(['json_format_version' => [1, 0], 'smartctl' => ['output' => $out], 'serial_number' => $P['serial'],
  'wwn' => ['naa' => hexdec($P['wwn'][0]), 'oui' => hexdec(substr($P['wwn'], 1, 6)), 'id' => hexdec(substr($P['wwn'], 7))], 'logical_unit_id' => '0x' . $P['wwn'],
  'scsi_sas_port_0' => ['phy_0' => ['sas_address' => "0x{$P['sas']}", 'attached_sas_address' => "0x{$P['attached_sas']}"]],
  // what the re-encoding of smartctl's JSON must keep the same in both captures: floats, an empty object, number keys, a
  // non-ASCII string, a slash, a big integer
  'temperature' => ['current' => 38.5, 'ratio' => 0.0001, 'tiny' => 1e-7, 'big' => 1e20, 'whole' => 2.0], 'empty' => new stdClass(), 'numbered' => ['0' => 'a', '1' => 'b'],
  'gapped' => ['1' => 'a', '3' => 'b'], 'vendor_text' => "Ger\u{e4}t / \u{1f4be}", 'power_on_time' => ['hours' => 9007199254740993]], JSON_PRETTY_PRINT));
file_put_contents("$F/smartctl/nvme0n1.json", json_encode(['json_format_version' => [1, 0], 'smartctl' => ['output' => ["Serial Number:                      {$P['nv_serial']}",
  'Namespace 1 IEEE EUI-64:            ' . substr($P['eui'], 0, 6) . ' ' . substr($P['eui'], 6)]], 'serial_number' => $P['nv_serial'],
  'nvme_namespaces' => [['id' => 1, 'eui64' => ['oui' => hexdec(substr($P['eui'], 0, 6)), 'ext_id' => hexdec(substr($P['eui'], 6))], 'nguid' => $P['nguid']]]], JSON_PRETTY_PRINT));

// nvme id-ctrl as nvme-cli prints it, and dmidecode types 0-2
mkdir("$F/nvme", 0755, true);
file_put_contents("$F/nvme/nvme0.id-ctrl.json", json_encode(['vid' => 5197, 'sn' => str_pad($P['idc_serial'], 20), 'mn' => 'Samsung SSD 970 EVO Plus 1TB', 'fr' => '2B2QEXM7',
  'ieee' => 9528, 'subnqn' => 'nqn.2014.08.org.nvmexpress:144d144d' . str_pad($P['idc_serial'], 20) . 'Samsung SSD 970 EVO Plus 1TB', 'fguid' => $P['fguid'], 'psds' => [['max_power' => 750]]], JSON_PRETTY_PRINT) . "\n");
file_put_contents("$F/dmidecode.txt", "# dmidecode 3.6\nGetting SMBIOS data from sysfs.\nSMBIOS 3.3.0 present.\n\nHandle 0x0000, DMI type 0, 26 bytes\nBIOS Information\n\tVendor: American Megatrends Inc.\n\tVersion: 1.40\n\n"
  . "Handle 0x0001, DMI type 1, 27 bytes\nSystem Information\n\tManufacturer: Example\n\tProduct Name: Example Board\n\tSerial Number: {$P['dmi_serial']}\n\tUUID: " . strtoupper($P['dmi_uuid']) . "\n\tSKU Number: Default string\n\n"
  . "Handle 0x0002, DMI type 2, 15 bytes\nBase Board Information\n\tManufacturer: Example\n\tSerial Number: {$P['board_serial']}\n\tAsset Tag: {$P['asset']}\n\tLocation In Chassis: Default string\n");
$cap = function ($dir, $extra = '', $env = '') use ($W, $R, $F, $CAP) { exec("$env $CAP $W/$dir --root $R --from $F $extra 2>&1", $o, $rc); return [$rc, implode("\n", $o)]; };
$left = function ($dir) use ($W, $P) {
  $all = ''; foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$W/$dir", FilesystemIterator::SKIP_DOTS)) as $f) {
    $t = file_get_contents($f); $all .= $t . "\n";
    $j = json_decode($t, true); if (is_array($j)) array_walk_recursive($j, function ($v) use (&$all) { if (is_string($v)) $all .= "$v\n"; });
    $all .= preg_replace_callback('/\\\\x([0-9a-f]{2})/i', function ($m) { return chr(hexdec($m[1])); }, $t) . "\n";
    $all .= stripslashes($t) . "\n";
    if (preg_match_all('/^H: [^=]+=([0-9a-f]+)$/m', $t, $hm)) foreach ($hm[1] as $x) $all .= hex2bin($x) . "\n";
  }
  // separators and case removed, and smartctl's decimal forms of the JSON objects added back as hex
  $norm = strtolower((string)preg_replace('/[\s:.\-_\\\\]/', '', $all));
  preg_match_all('/"(?:naa|oui|id|ext_id)":\s*(\d+)/', $all, $m); foreach ($m[1] as $d) $norm .= '|' . dechex((int)$d);
  $hits = [];
  foreach ($P as $k => $v) { $n = strtolower((string)preg_replace('/[\s:.\-_\\\\]/', '', $v)); if (strpos($norm, $n) !== false) $hits[] = $k; }
  // the naa/oui/id object: the three numbers of one object must not rebuild the wwn
  if (preg_match_all('/"naa":\s*(\d+),\s*"oui":\s*(\d+),\s*"id":\s*(\d+)/', $all, $mm, PREG_SET_ORDER)) foreach ($mm as $x) if (dechex((int)$x[1]) . sprintf('%06x', $x[2]) . sprintf('%09x', $x[3]) === $P['wwn']) $hits[] = 'wwn-object';
  return array_values(array_unique($hits));
};
[$rc, $msg] = $cap('anon');
$is("capture exits 0 ($msg)", $rc === 0);
$hits = $rc === 0 ? $left('anon') : ['(no output)'];
$is('no planted identifier left in any form: ' . ($hits ? implode(', ', $hits) : count($P) . ' values clean'), !$hits);
[$rc] = $cap('keep', '--keep-ids');
$k = $left('keep');
$is('control: --keep-ids leaves them (' . count($k) . ' of ' . count($P) . ' found, missing: ' . implode(',', array_diff(array_keys($P), $k)) . '), so the search can fail', $rc === 0 && array_values(array_diff(array_keys($P), $k)) === ['nsuuid', 'hostid']);
$mf = json_decode((string)@file_get_contents("$W/anon/manifest.json"), true);
$is('the manifest lists nvme id-ctrl and dmidecode, and says dmidecode was replaced', in_array('nvme/nvme0.id-ctrl.json', array_column($mf['files'] ?? [], 'path'), true)
  && in_array('dmidecode.txt', array_column($mf['files'] ?? [], 'path'), true) && strpos($mf['anonymised']['dmi'] ?? '', 'dmidecode.txt: replaced') !== false);
$bk = (string)@file_get_contents("$W/anon/blkid.export");
$is('a label that is not UTF-8 is replaced, not the gaps between characters (blkid.export still starts with DEVNAME=)', strpos($bk, 'DEVNAME=/dev/') === 0 && substr_count($bk, 'label') < 40);
$sj = json_decode((string)@file_get_contents("$W/anon/smartctl/sdc.json"), true);
$is('smartctl JSON is re-encoded with its values (floats, number keys, text)', ($sj['temperature']['current'] ?? null) === 38.5 && ($sj['numbered'] ?? null) === ['a', 'b'] && ($sj['vendor_text'] ?? null) === "Ger\u{e4}t / \u{1f4be}");   // those two live only in attributes that are never recorded
$um = (string)@file_get_contents("$W/anon/sysfs.umockdev");
preg_match('/^E: ID_FS_LABEL=(\S+)$/m', $um, $l1); preg_match('/^E: ID_FS_LABEL_ENC=(\S+)$/m', $um, $l2);
$is('a plain udev label and its _ENC form get the same stand-in', isset($l1[1], $l2[1]) && $l1[1] === $l2[1] && strpos($l1[1], 'label') === 0);
$is('identifying attributes are not recorded at all (hostid, hostnqn, subsysnqn, nguid, eui, uuid, wwid, sas_address)', $um !== '' && !preg_match('/^A: (hostid|hostnqn|subsysnqn|nguid|eui|uuid|wwid|sas_address)=/m', $um));
foreach (['serial', 'wwn', 'uuid', 'label', 'dmi', 'encodings', 'token-only'] as $kind) {
  [$rc, $msg] = $cap("skip-$kind", '', "HWFX_CAPTURE_SKIP_REDACT=$kind");
  $is("control: with the $kind redaction off the capture refuses (exit 3) and writes nothing", $rc === 3 && !file_exists("$W/skip-$kind"));
}
exit($fail);

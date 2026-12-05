<?php
/* SPDX-License-Identifier: CC0-1.0
 * Round trip: load each host into a tree, capture that tree again (tools/capture.php --root --no-commands --keep-ids), and
 * compare the sysfs records: every recorded block device, PCI function, ata port/link and SCSI host of the host must come
 * back with the same attributes and links. Run: php tests/roundtrip.php */
require __DIR__ . '/../lib/hwfx.php';
/* HWFX_CAPTURE=py runs tools/capture.py instead of tools/capture.php (the same cases, the same expectations) */
$CAP = getenv('HWFX_CAPTURE') === 'py' ? 'python3 ' . escapeshellarg(__DIR__ . '/../tools/capture.py') : 'php ' . escapeshellarg(__DIR__ . '/../tools/capture.php');
echo 'capture: ' . (getenv('HWFX_CAPTURE') === 'py' ? 'tools/capture.py' : 'tools/capture.php') . "\n";
$fail = 0; $W = __DIR__ . '/.work/roundtrip';
exec('rm -rf ' . escapeshellarg($W));
foreach (glob(__DIR__ . '/../hosts/*/manifest.json') as $mf) {
  $host = dirname($mf); $id = basename($host);
  $root = "$W/$id/root"; $cap = "$W/$id/cap";
  hwfx_load($host, $root);
  if (getenv('HWFX_RT_NEGATIVE')) foreach (glob("$root/sys/block/*/size") as $f) { file_put_contents(realpath($f), "1\n"); break; }   // control: must FAIL
  exec("$CAP " . escapeshellarg($cap) . ' --root ' . escapeshellarg($root) . ' --no-commands --keep-ids 2>&1', $o, $rc);
  if ($rc !== 0) { echo "FAIL $id: capture rc=$rc " . implode(' ', $o) . "\n"; $fail = 1; continue; }
  $a = []; foreach (hwfx_files($host, 'umockdev') as $e) $a += hwfx_parse_umockdev(file_get_contents("$host/{$e['path']}"));
  $b = hwfx_parse_umockdev(file_get_contents("$cap/sysfs.umockdev"));
  $bad = [];
  foreach ($a as $p => $d) {
    $sub = $d['E']['SUBSYSTEM'] ?? '';
    if (!in_array($sub, ['block', 'pci', 'ata_port', 'ata_link', 'scsi_host', 'nvme', 'dmi'], true)) continue;
    if (!isset($b[$p])) { $bad[] = "$p not captured"; continue; }
    foreach ($d['A'] as $k => $v) { $want = substr($v, -1) === "\n" ? $v : "$v\n"; if (($b[$p]['A'][$k] ?? null) !== $want) $bad[] = "$p A:$k " . json_encode($b[$p]['A'][$k] ?? null) . ' != ' . json_encode($want); }
    foreach ($d['L'] as $k => $v) if (($b[$p]['L'][$k] ?? null) !== $v) $bad[] = "$p L:$k";
    if ($d['N'] !== ($b[$p]['N'] ?? null)) $bad[] = "$p N";
  }
  if ($bad) { echo "FAIL $id: " . count($bad) . " differences, first: " . implode('; ', array_slice($bad, 0, 4)) . "\n"; $fail = 1; }
  else echo "ok   $id: " . count($a) . " records, the comparable ones come back from a capture of the loaded tree\n";
}
exit($fail);

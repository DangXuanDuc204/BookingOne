<?php
require dirname(__DIR__, 2) . '/booking_khach_san/config/database.php';
$outDir = dirname(__DIR__, 2) . '/runtime_logs';
if (!is_dir($outDir)) mkdir($outDir, 0775, true);
$out = $outDir . '/ql_datphongkhachsan_before_832_' . date('Ymd_His') . '.sql';
$cnf = tempnam(sys_get_temp_dir(), 'b832_');
file_put_contents($cnf, "[client]\nhost=" . DB_HOST . "\nuser=" . DB_USER . "\npassword=" . DB_PASS . "\ndefault-character-set=utf8mb4\n");
$cmd = '"C:\\xampp\\mysql\\bin\\mysqldump.exe" --defaults-extra-file=' . escapeshellarg($cnf) . ' --single-transaction --routines --triggers ' . escapeshellarg(DB_NAME) . ' > ' . escapeshellarg($out);
exec($cmd, $lines, $code);
@unlink($cnf);
if ($code !== 0 || !is_file($out) || filesize($out) < 1000) throw new RuntimeException('Backup MySQL thất bại.');
echo json_encode(['path'=>$out,'bytes'=>filesize($out)], JSON_UNESCAPED_UNICODE);

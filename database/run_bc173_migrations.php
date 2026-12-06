<?php
declare(strict_types=1);

/**
 * BC173 Stage 2A Idempotent Database Migration & Media Normalization Runner
 *
 * Strictly CLI-only. Runs additive idempotent DDL scripts (bc173_01..03),
 * executes deterministic idempotent historical loyalty backfill, and optionally
 * executes lossless wrong-extension image normalization (--normalize-images).
 *
 * Usage:
 *   C:\xampp\php\php.exe D:\Do_An_Tot_Nghiep\BookingOne\database\run_bc173_migrations.php
 *   C:\xampp\php\php.exe D:\Do_An_Tot_Nghiep\BookingOne\database\run_bc173_migrations.php --normalize-images
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo '403 Forbidden: CLI execution only.';
    exit(1);
}

date_default_timezone_set('Asia/Ho_Chi_Minh');

$args = array_slice($argv ?? [], 1);
$doNormalizeImages = in_array('--normalize-images', $args, true);
$skipLoyaltyBackfill = in_array('--skip-loyalty-backfill', $args, true);

$dbHost = getenv('BC173_MIGRATE_DB_HOST') ?: '127.0.0.1';
$dbPort = getenv('BC173_MIGRATE_DB_PORT') ?: '3306';
$dbName = getenv('BC173_MIGRATE_DB_NAME') ?: 'ql_datphongkhachsan';
$dbUser = getenv('BC173_MIGRATE_DB_USER') ?: 'root';
$dbPass = getenv('BC173_MIGRATE_DB_PASS');
if ($dbPass === false) {
    $dbPass = '';
}

$databaseDir = __DIR__;
$projectRoot = dirname($databaseDir);
$webRoot     = $projectRoot . DIRECTORY_SEPARATOR . 'booking_khach_san';

/**
 * Split a SQL script into individual statements while respecting single/double quotes and comments.
 *
 * @return string[]
 */
function boSplitSqlStatements(string $sql): array
{
    $sql = ltrim($sql, "\xEF\xBB\xBF");
    $len = strlen($sql);
    $statements = [];
    $buffer = '';
    $inSingle = false;
    $inDouble = false;
    $inLineComment = false;
    $inBlockComment = false;

    for ($i = 0; $i < $len; $i++) {
        $ch = $sql[$i];
        $next = ($i + 1 < $len) ? $sql[$i + 1] : '';

        if ($inLineComment) {
            if ($ch === "\n") {
                $inLineComment = false;
                $buffer .= "\n";
            }
            continue;
        }

        if ($inBlockComment) {
            if ($ch === '*' && $next === '/') {
                $inBlockComment = false;
                $i++;
            }
            continue;
        }

        if (!$inSingle && !$inDouble) {
            if ($ch === '-' && $next === '-' && ($i + 2 >= $len || ctype_space($sql[$i + 2]))) {
                $inLineComment = true;
                $i++;
                continue;
            }
            if ($ch === '#') {
                $inLineComment = true;
                continue;
            }
            if ($ch === '/' && $next === '*') {
                $inBlockComment = true;
                $i++;
                continue;
            }
        }

        if ($ch === "'" && !$inDouble) {
            $buffer .= $ch;
            if ($inSingle) {
                if ($next === "'") {
                    $buffer .= $next;
                    $i++;
                } elseif ($i === 0 || $sql[$i - 1] !== '\\') {
                    $inSingle = false;
                }
            } else {
                $inSingle = true;
            }
            continue;
        }

        if ($ch === '"' && !$inSingle) {
            $buffer .= $ch;
            if ($inDouble) {
                if ($next === '"') {
                    $buffer .= $next;
                    $i++;
                } elseif ($i === 0 || $sql[$i - 1] !== '\\') {
                    $inDouble = false;
                }
            } else {
                $inDouble = true;
            }
            continue;
        }

        if ($ch === ';' && !$inSingle && !$inDouble) {
            $trimmed = trim($buffer);
            if ($trimmed !== '') {
                $statements[] = $trimmed;
            }
            $buffer = '';
            continue;
        }

        $buffer .= $ch;
    }

    $trimmed = trim($buffer);
    if ($trimmed !== '') {
        $statements[] = $trimmed;
    }

    return $statements;
}

/**
 * Execute all statements from a SQL file and return execution telemetry.
 */
function boExecuteSqlFile(PDO $pdo, string $filePath): array
{
    if (!is_file($filePath)) {
        throw new RuntimeException('Migration file not found: ' . $filePath);
    }
    $raw = file_get_contents($filePath);
    if ($raw === false) {
        throw new RuntimeException('Cannot read migration file: ' . $filePath);
    }

    $statements = boSplitSqlStatements($raw);
    $executed = 0;
    $skippedNotes = [];
    $affectedRows = 0;
    $statusMarker = null;

    foreach ($statements as $idx => $sql) {
        $stmt = $pdo->query($sql);
        if ($stmt === false) {
            $err = $pdo->errorInfo();
            throw new RuntimeException(sprintf(
                'SQL error in %s statement #%d: %s',
                basename($filePath),
                $idx + 1,
                (string)($err[2] ?? 'Unknown error')
            ));
        }

        $executed++;
        $rowCount = $stmt->rowCount();
        if (preg_match('/^(UPDATE|INSERT|DELETE)\b/i', $sql)) {
            $affectedRows += max(0, $rowCount);
        }

        do {
            if ($stmt->columnCount() > 0) {
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                foreach ($rows as $row) {
                    if (isset($row['migration_note'])) {
                        $skippedNotes[] = (string)$row['migration_note'];
                    }
                    if (isset($row['migration_status'])) {
                        $statusMarker = (string)$row['migration_status'];
                    }
                }
            }
        } while ($stmt->nextRowset());

        $stmt->closeCursor();
    }

    return [
        'file'            => basename($filePath),
        'sha256'          => hash_file('sha256', $filePath),
        'statements_run'  => $executed,
        'dml_rows_changed'=> $affectedRows,
        'skip_notes_count'=> count($skippedNotes),
        'skip_notes'      => $skippedNotes,
        'status_marker'   => $statusMarker,
    ];
}

/**
 * Deterministic idempotent backfill of LICH_SU_DIEM_THUONG & NGUOIDUNG.{Diem_Tich_Luy, Cap_Thanh_Vien}.
 */
function boRunIdempotentLoyaltyBackfill(PDO $pdo): array
{
    $tiers = $pdo->query("
        SELECT Ma_Hang, Diem_Toi_Thieu
        FROM CAU_HINH_HANG_THANH_VIEN
        ORDER BY Diem_Toi_Thieu DESC, Thu_Tu DESC
    ")->fetchAll(PDO::FETCH_ASSOC);

    $resolveTier = static function (int $points) use ($tiers): string {
        foreach ($tiers as $t) {
            if ($points >= (int)$t['Diem_Toi_Thieu']) {
                return (string)$t['Ma_Hang'];
            }
        }
        return 'bronze';
    };

    $pdo->beginTransaction();
    try {
        // 1. Historical earned bookings (completed stay + fully paid, net of completed refunds)
        $earnedRows = $pdo->query("
            SELECT dp.Ma_Dat_Phong,
                   dp.Ma_Nguoi_Dung,
                   dp.Ma_Don_Dat_Phong,
                   dp.Tong_Tien,
                   COALESCE(dp.Ngay_Cap_Nhat, dp.Ngay_Tao, NOW()) AS Event_Time,
                   COALESCE(
                       (SELECT SUM(t.So_Tien) FROM THANHTOAN t
                        WHERE t.Ma_Dat_Phong = dp.Ma_Dat_Phong AND t.Trang_Thai = 'thanh_cong'),
                       0
                   ) AS Tong_Thanh_Toan_TT,
                   COALESCE(
                       (SELECT SUM(h.So_Tien_Hoan_Thuc_Te) FROM HOANTIEN h
                        WHERE h.Ma_Dat_Phong = dp.Ma_Dat_Phong AND h.Trang_Thai = 'da_hoan_tien'),
                       0
                   ) AS Tong_Da_Hoan
            FROM DATPHONG dp
            WHERE dp.Ma_Nguoi_Dung IS NOT NULL
              AND dp.Trang_Thai_Dat_Phong = 'da_tra_phong'
              AND dp.Trang_Thai_Thanh_Toan = 'da_thanh_toan'
            ORDER BY dp.Ma_Nguoi_Dung ASC, dp.Ngay_Tra_Phong ASC, dp.Ma_Dat_Phong ASC
        ")->fetchAll(PDO::FETCH_ASSOC);

        // 2. Historical redeemed points tagged in Yeu_Cau_Dac_Biet on non-cancelled bookings
        $redeemedRows = $pdo->query("
            SELECT dp.Ma_Dat_Phong,
                   dp.Ma_Nguoi_Dung,
                   dp.Ma_Don_Dat_Phong,
                   dp.Yeu_Cau_Dac_Biet,
                   COALESCE(dp.Ngay_Tao, NOW()) AS Event_Time
            FROM DATPHONG dp
            WHERE dp.Ma_Nguoi_Dung IS NOT NULL
              AND dp.Trang_Thai_Dat_Phong <> 'da_huy'
              AND dp.Yeu_Cau_Dac_Biet LIKE '%[LOYALTY_REDEEM:%'
            ORDER BY dp.Ma_Nguoi_Dung ASC, dp.Ma_Dat_Phong ASC
        ")->fetchAll(PDO::FETCH_ASSOC);

        $stInsert = $pdo->prepare("
            INSERT IGNORE INTO LICH_SU_DIEM_THUONG
                (Ma_Nguoi_Dung, Ma_Dat_Phong, Loai_Giao_Dich, So_Diem, So_Du_Sau, Mo_Ta, Nguoi_Thuc_Hien, Ngay_Tao)
            VALUES
                (:uid, :dp_id, :loai, :so_diem, :so_du_sau, :mo_ta, NULL, :ngay_tao)
        ");

        $runningByUser = [];
        $stExistingSum = $pdo->query("
            SELECT Ma_Nguoi_Dung, COALESCE(SUM(So_Diem), 0) AS bal
            FROM LICH_SU_DIEM_THUONG
            GROUP BY Ma_Nguoi_Dung
        ");
        foreach ($stExistingSum->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $runningByUser[(int)$row['Ma_Nguoi_Dung']] = (int)$row['bal'];
        }

        $earnInserted = 0;
        $redeemInserted = 0;

        foreach ($earnedRows as $er) {
            $uid = (int)$er['Ma_Nguoi_Dung'];
            $dpId = (int)$er['Ma_Dat_Phong'];
            $bookingTotal = max(0.0, (float)$er['Tong_Tien']);
            $ttPaid = max(0.0, (float)$er['Tong_Thanh_Toan_TT']);
            $refunded = max(0.0, (float)$er['Tong_Da_Hoan']);
            $effectivePaid = ($ttPaid > 0.0) ? min($bookingTotal, $ttPaid) : $bookingTotal;
            $netPaid = max(0.0, $effectivePaid - $refunded);
            $pts = (int)floor($netPaid / 10000.0);
            if ($pts <= 0) {
                continue;
            }

            $nextBal = ($runningByUser[$uid] ?? 0) + $pts;
            $stInsert->execute([
                ':uid'      => $uid,
                ':dp_id'    => $dpId,
                ':loai'     => 'earn_booking',
                ':so_diem'  => $pts,
                ':so_du_sau'=> $nextBal,
                ':mo_ta'    => 'Tích điểm đơn hoàn tất #' . (string)$er['Ma_Don_Dat_Phong'] . ' (backfill BC173)',
                ':ngay_tao' => (string)$er['Event_Time'],
            ]);
            if ($stInsert->rowCount() > 0) {
                $runningByUser[$uid] = $nextBal;
                $earnInserted++;
            }
        }

        foreach ($redeemedRows as $rr) {
            $uid = (int)$rr['Ma_Nguoi_Dung'];
            $dpId = (int)$rr['Ma_Dat_Phong'];
            $note = (string)($rr['Yeu_Cau_Dac_Biet'] ?? '');
            $pts = 0;
            if (preg_match_all('/\[LOYALTY_REDEEM:(\d+)(?:_PTS=\d+_VND|pts)\]/i', $note, $m)) {
                foreach ($m[1] as $val) {
                    $pts += (int)$val;
                }
            }
            if ($pts <= 0) {
                continue;
            }
            $nextBal = max(0, ($runningByUser[$uid] ?? 0) - $pts);
            $stInsert->execute([
                ':uid'      => $uid,
                ':dp_id'    => $dpId,
                ':loai'     => 'redeem_booking',
                ':so_diem'  => -$pts,
                ':so_du_sau'=> $nextBal,
                ':mo_ta'    => 'Đổi điểm đơn #' . (string)$rr['Ma_Don_Dat_Phong'] . ' (backfill BC173)',
                ':ngay_tao' => (string)$rr['Event_Time'],
            ]);
            if ($stInsert->rowCount() > 0) {
                $runningByUser[$uid] = $nextBal;
                $redeemInserted++;
            }
        }

        // 3. Deterministically sync NGUOIDUNG.Diem_Tich_Luy & Cap_Thanh_Vien from LICH_SU_DIEM_THUONG
        $ledgerTotals = [];
        $stFinalSum = $pdo->query("
            SELECT Ma_Nguoi_Dung, GREATEST(0, COALESCE(SUM(So_Diem), 0)) AS bal
            FROM LICH_SU_DIEM_THUONG
            GROUP BY Ma_Nguoi_Dung
        ");
        foreach ($stFinalSum->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $ledgerTotals[(int)$row['Ma_Nguoi_Dung']] = (int)$row['bal'];
        }

        $usersUpdated = 0;
        $stUsers = $pdo->query("SELECT Ma_Nguoi_Dung, Diem_Tich_Luy, Cap_Thanh_Vien FROM NGUOIDUNG ORDER BY Ma_Nguoi_Dung ASC");
        $stUpdateUser = $pdo->prepare("
            UPDATE NGUOIDUNG
            SET Diem_Tich_Luy = :pts, Cap_Thanh_Vien = :tier
            WHERE Ma_Nguoi_Dung = :uid
              AND (Diem_Tich_Luy <> :pts2 OR Cap_Thanh_Vien <> :tier2)
        ");

        foreach ($stUsers->fetchAll(PDO::FETCH_ASSOC) as $u) {
            $uid = (int)$u['Ma_Nguoi_Dung'];
            $pts = $ledgerTotals[$uid] ?? 0;
            $tier = $resolveTier($pts);
            $stUpdateUser->execute([
                ':pts'   => $pts,
                ':tier'  => $tier,
                ':uid'   => $uid,
                ':pts2'  => $pts,
                ':tier2' => $tier,
            ]);
            if ($stUpdateUser->rowCount() > 0) {
                $usersUpdated++;
            }
        }

        $pdo->commit();

        $totalLedgerRows = (int)$pdo->query("SELECT COUNT(*) FROM LICH_SU_DIEM_THUONG")->fetchColumn();
        $usersWithPoints = (int)$pdo->query("SELECT COUNT(*) FROM NGUOIDUNG WHERE Diem_Tich_Luy > 0")->fetchColumn();

        return [
            'earn_rows_inserted'   => $earnInserted,
            'redeem_rows_inserted' => $redeemInserted,
            'users_synced_changed' => $usersUpdated,
            'total_ledger_rows'    => $totalLedgerRows,
            'users_with_points'    => $usersWithPoints,
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Losslessly rename the exact 6 wrong-extension JPEG-named-.png files and atomically update the 4 DB rows.
 */
function boRunLosslessImageNormalization(PDO $pdo, string $webRoot, string $sqlFile): array
{
    $targets = [
        [
            'old_rel'  => 'assets/images/rooms/phong1.png',
            'new_rel'  => 'assets/images/rooms/phong1.jpg',
            'sha256'   => '597fb3fd241fa3d19cacadfef1fe90402268a220f29d5050d637d52bd1a9e17d',
            'ma_anh'   => 906,
            'category' => 'db_referenced_room',
        ],
        [
            'old_rel'  => 'assets/images/rooms/phong2.png',
            'new_rel'  => 'assets/images/rooms/phong2.jpg',
            'sha256'   => '69d2a8aa52887240dd9e0dcca7b19e88acca1861b56ee9966d0b4fa6e45d5820',
            'ma_anh'   => 917,
            'category' => 'db_referenced_room',
        ],
        [
            'old_rel'  => 'assets/images/rooms/phong3.png',
            'new_rel'  => 'assets/images/rooms/phong3.jpg',
            'sha256'   => '04cce428b1e5b27e430bbc9787716d4bf33f70eb88e3f2f0c47d2d70cdde8a42',
            'ma_anh'   => 895,
            'category' => 'db_referenced_room',
        ],
        [
            'old_rel'  => 'assets/images/rooms/phong4.png',
            'new_rel'  => 'assets/images/rooms/phong4.jpg',
            'sha256'   => '3663f0391345990986e55974757ac4b47de4790c18873e4ea2cec74bcc0fa536',
            'ma_anh'   => 899,
            'category' => 'db_referenced_room',
        ],
        [
            'old_rel'  => 'assets/images/properties/anh1.png',
            'new_rel'  => 'assets/images/properties/anh1.jpg',
            'sha256'   => 'e2b1948f31ea50067ce0c741ee980a905f4265470486c4785933e98c131cbd1f',
            'ma_anh'   => null,
            'category' => 'unreferenced_orphan',
        ],
        [
            'old_rel'  => 'assets/images/properties/anh4.png',
            'new_rel'  => 'assets/images/properties/anh4.jpg',
            'sha256'   => '6b804961cf32cb20e637ae24e5e22362bf638877cf55e1ff1a4aa9f564e63dd4',
            'ma_anh'   => null,
            'category' => 'unreferenced_orphan',
        ],
    ];

    $fileResults = [];
    $renamedNow = 0;
    $alreadyNormalized = 0;

    foreach ($targets as $t) {
        $oldAbs = $webRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $t['old_rel']);
        $newAbs = $webRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $t['new_rel']);

        $oldExists = is_file($oldAbs);
        $newExists = is_file($newAbs);

        if ($oldExists && $newExists) {
            throw new RuntimeException('Collision detected: both ' . $t['old_rel'] . ' and ' . $t['new_rel'] . ' exist.');
        }

        if ($oldExists) {
            $head = file_get_contents($oldAbs, false, null, 0, 3);
            if ($head !== "\xFF\xD8\xFF") {
                throw new RuntimeException('Refusing rename: ' . $t['old_rel'] . ' does not start with JPEG magic FF D8 FF.');
            }
            $preSha = hash_file('sha256', $oldAbs);
            $preSize = filesize($oldAbs);
            if ($preSha !== $t['sha256']) {
                throw new RuntimeException('Pre-rename SHA-256 mismatch on ' . $t['old_rel']);
            }
            if (!rename($oldAbs, $newAbs)) {
                throw new RuntimeException('Filesystem rename failed for ' . $t['old_rel'] . ' -> ' . $t['new_rel']);
            }
            $postSha = hash_file('sha256', $newAbs);
            $postSize = filesize($newAbs);
            if ($postSha !== $preSha || $postSize !== $preSize) {
                throw new RuntimeException('Post-rename integrity mismatch on ' . $t['new_rel']);
            }
            $renamedNow++;
            $fileResults[] = [
                'old_rel'         => $t['old_rel'],
                'new_rel'         => $t['new_rel'],
                'ma_anh'          => $t['ma_anh'],
                'category'        => $t['category'],
                'action'          => 'renamed_lossless',
                'size_bytes'      => $postSize,
                'sha256_preserved'=> $postSha,
                'magic_hex'       => bin2hex((string)file_get_contents($newAbs, false, null, 0, 3)),
            ];
        } elseif ($newExists) {
            $postSha = hash_file('sha256', $newAbs);
            $postSize = filesize($newAbs);
            if ($postSha !== $t['sha256']) {
                throw new RuntimeException('Existing normalized file SHA-256 mismatch on ' . $t['new_rel']);
            }
            $alreadyNormalized++;
            $fileResults[] = [
                'old_rel'         => $t['old_rel'],
                'new_rel'         => $t['new_rel'],
                'ma_anh'          => $t['ma_anh'],
                'category'        => $t['category'],
                'action'          => 'already_normalized',
                'size_bytes'      => $postSize,
                'sha256_preserved'=> $postSha,
                'magic_hex'       => bin2hex((string)file_get_contents($newAbs, false, null, 0, 3)),
            ];
        } else {
            throw new RuntimeException('Missing both source and target image: ' . $t['old_rel']);
        }
    }

    $sqlResult = boExecuteSqlFile($pdo, $sqlFile);

    // Verify all DB image tables have 0 broken paths
    $imageChecks = [
        ['table' => 'ANH_KHACHSAN',     'pk' => 'Ma_Anh',        'col' => 'Duong_Dan_Anh'],
        ['table' => 'ANH_LOAI_PHONG',   'pk' => 'Ma_Anh',        'col' => 'Duong_Dan_Anh'],
        ['table' => 'CAM_NANG_DU_LICH', 'pk' => 'Ma_Bai_Viet',   'col' => 'Anh_Dai_Dien'],
        ['table' => 'TINH_THANH',       'pk' => 'Ma_Tinh_Thanh', 'col' => 'Hinh_Anh'],
        ['table' => 'NGUOIDUNG',        'pk' => 'Ma_Nguoi_Dung', 'col' => 'Anh_Dai_Dien'],
    ];

    $checkedByTable = [];
    $brokenPaths = [];
    $totalChecked = 0;

    foreach ($imageChecks as $chk) {
        $rows = $pdo->query("
            SELECT `{$chk['pk']}` AS id, `{$chk['col']}` AS img_path
            FROM `{$chk['table']}`
            WHERE `{$chk['col']}` IS NOT NULL AND TRIM(`{$chk['col']}`) <> ''
        ")->fetchAll(PDO::FETCH_ASSOC);

        $tblChecked = 0;
        $tblBroken = 0;
        foreach ($rows as $r) {
            $rawPath = trim((string)$r['img_path']);
            if (preg_match('#^https?://#i', $rawPath)) {
                $tblChecked++;
                $totalChecked++;
                continue;
            }
            $rel = ltrim(str_replace('\\', '/', $rawPath), '/');
            $abs = $webRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
            $tblChecked++;
            $totalChecked++;
            if (!is_file($abs)) {
                $tblBroken++;
                $brokenPaths[] = [
                    'table' => $chk['table'],
                    'id'    => (int)$r['id'],
                    'path'  => $rel,
                ];
            }
        }
        $checkedByTable[$chk['table']] = [
            'rows_checked' => $tblChecked,
            'broken_count' => $tblBroken,
        ];
    }

    // Verify exact 4 ANH_LOAI_PHONG rows
    $verified4Rows = $pdo->query("
        SELECT Ma_Anh, Ma_Loai_Phong, Duong_Dan_Anh
        FROM ANH_LOAI_PHONG
        WHERE Ma_Anh IN (895, 899, 906, 917)
        ORDER BY Ma_Anh ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    return [
        'files_renamed_this_run'   => $renamedNow,
        'files_already_normalized' => $alreadyNormalized,
        'files'                    => $fileResults,
        'db_sql_update'            => $sqlResult,
        'verified_4_anh_loai_phong'=> $verified4Rows,
        'all_db_image_tables_audit'=> $checkedByTable,
        'total_db_image_rows_checked' => $totalChecked,
        'broken_db_image_paths_count' => count($brokenPaths),
        'broken_db_image_paths'       => $brokenPaths,
    ];
}

/**
 * Collect post-migration schema & invariant metrics.
 */
function boCollectSchemaSnapshot(PDO $pdo): array
{
    $tableCounts = [];
    foreach ($pdo->query("
        SELECT TABLE_TYPE, COUNT(*) AS cnt
        FROM information_schema.TABLES
        WHERE TABLE_SCHEMA = DATABASE()
        GROUP BY TABLE_TYPE
    ")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $tableCounts[(string)$r['TABLE_TYPE']] = (int)$r['cnt'];
    }

    $fkCount = (int)$pdo->query("
        SELECT COUNT(*)
        FROM information_schema.TABLE_CONSTRAINTS
        WHERE TABLE_SCHEMA = DATABASE() AND CONSTRAINT_TYPE = 'FOREIGN KEY'
    ")->fetchColumn();

    $idxCount = (int)$pdo->query("
        SELECT COUNT(DISTINCT CONCAT(TABLE_NAME, '.', INDEX_NAME))
        FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE()
    ")->fetchColumn();

    $newTables = ['PHONG', 'PHAN_PHONG_LUUTRU', 'PHONG_BAO_TRI_LICH', 'LICH_SU_DIEM_THUONG', 'CAU_HINH_HANG_THANH_VIEN'];
    $newTableCounts = [];
    foreach ($newTables as $tbl) {
        $newTableCounts[$tbl] = (int)$pdo->query("SELECT COUNT(*) FROM `{$tbl}`")->fetchColumn();
    }

    $geoBreakdown = $pdo->query("
        SELECT Toa_Do_Uoc_Luong, Muc_Do_Chinh_Xac_Toa_Do, COUNT(*) AS cnt
        FROM KHACHSAN
        GROUP BY Toa_Do_Uoc_Luong, Muc_Do_Chinh_Xac_Toa_Do
        ORDER BY Toa_Do_Uoc_Luong DESC, Muc_Do_Chinh_Xac_Toa_Do ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    $tierRows = $pdo->query("
        SELECT Ma_Hang, Ten_Hien_Thi, Thu_Tu, Diem_Toi_Thieu,
               Kich_Hoat, Kich_Hoat_Giam_Gia, Ty_Le_Giam_Gia, Giam_Toi_Da,
               Kich_Hoat_Chinh_Sach_Huy, Gio_Huy_Mien_Phi_Them, Ty_Le_Hoan_Tien_Uu_Dai
        FROM CAU_HINH_HANG_THANH_VIEN
        ORDER BY Thu_Tu ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    $activePinHotels = (int)$pdo->query("SELECT COUNT(*) FROM KHACHSAN WHERE Yeu_Cau_PIN_Quan_Ly = 1")->fetchColumn();
    $autoApplyPromos = (int)$pdo->query("SELECT COUNT(*) FROM KHUYENMAI WHERE Tu_Dong_Ap_Dung = 1")->fetchColumn();
    $autoApplyCoupons = (int)$pdo->query("SELECT COUNT(*) FROM MA_GIAM_GIA WHERE Tu_Dong_Ap_Dung = 1")->fetchColumn();

    return [
        'mariadb_version'          => (string)$pdo->query("SELECT VERSION()")->fetchColumn(),
        'database_name'            => (string)$pdo->query("SELECT DATABASE()")->fetchColumn(),
        'base_tables_count'        => $tableCounts['BASE TABLE'] ?? 0,
        'views_count'              => $tableCounts['VIEW'] ?? 0,
        'total_tables_and_views'   => ($tableCounts['BASE TABLE'] ?? 0) + ($tableCounts['VIEW'] ?? 0),
        'foreign_keys_count'       => $fkCount,
        'indexes_count'            => $idxCount,
        'new_table_row_counts'     => $newTableCounts,
        'geo_precision_breakdown'  => $geoBreakdown,
        'tier_config_rows'         => $tierRows,
        'invariants'               => [
            'zero_fake_physical_rooms'       => ($newTableCounts['PHONG'] === 0),
            'all_tiers_disabled_by_default'  => array_reduce($tierRows, static function (bool $carry, array $r): bool {
                return $carry
                    && (int)$r['Kich_Hoat'] === 0
                    && (int)$r['Kich_Hoat_Giam_Gia'] === 0
                    && (float)$r['Ty_Le_Giam_Gia'] === 0.0
                    && (int)$r['Kich_Hoat_Chinh_Sach_Huy'] === 0;
            }, count($tierRows) === 4),
            'active_pin_hotels_default_zero' => ($activePinHotels === 0),
            'auto_apply_promos_default_zero' => ($autoApplyPromos === 0 && $autoApplyCoupons === 0),
        ],
    ];
}

try {
    $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $dbHost, $dbPort, $dbName);
    $pdo = new PDO($dsn, $dbUser, $dbPass, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);

    $sqlFiles = [
        $databaseDir . DIRECTORY_SEPARATOR . 'bc173_01_physical_rooms.sql',
        $databaseDir . DIRECTORY_SEPARATOR . 'bc173_02_loyalty_and_tier_config.sql',
        $databaseDir . DIRECTORY_SEPARATOR . 'bc173_03_partial_closures_and_geo.sql',
    ];

    $sqlResults = [];
    foreach ($sqlFiles as $file) {
        $sqlResults[] = boExecuteSqlFile($pdo, $file);
    }

    $loyaltyResult = $skipLoyaltyBackfill
        ? ['skipped' => true]
        : boRunIdempotentLoyaltyBackfill($pdo);

    $imageResult = null;
    if ($doNormalizeImages) {
        $imageResult = boRunLosslessImageNormalization(
            $pdo,
            $webRoot,
            $databaseDir . DIRECTORY_SEPARATOR . 'bc173_04_normalize_wrong_ext_images.sql'
        );
    }

    $snapshot = boCollectSchemaSnapshot($pdo);

    $output = [
        'ok'                 => true,
        'executed_at'        => date('c'),
        'sql_migrations'     => $sqlResults,
        'loyalty_backfill'   => $loyaltyResult,
        'image_normalization'=> $imageResult,
        'schema_snapshot'    => $snapshot,
    ];

    echo json_encode($output, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL;
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, json_encode([
        'ok'      => false,
        'error'   => $e->getMessage(),
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL);
    exit(1);
}

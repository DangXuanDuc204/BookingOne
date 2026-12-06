<?php
declare(strict_types=1);

/**
 * BC175 Stage 2A Idempotent Database Hygiene, Category Normalization &
 * Legal Image Quality / Rights Sync Runner
 *
 * Strictly CLI-only.
 * Executes idempotent SQL scripts (bc175_01..02) on sole DB `ql_datphongkhachsan`,
 * deterministically syncs `QUAN_TRI_BAN_QUYEN_ANH` from `IMAGE_LICENSES.json` v2.1-bc175
 * (commercial_verified strictly 0), verifies 0 untracked disk images, 0 broken DB image paths,
 * 0 public cross-hotel SHA-256 duplicate room groups, intact historical bookings/payments,
 * and intact least-privilege grants for `bookingone_app` & `bookingone_ai_ro`.
 *
 * Usage:
 *   C:\xampp\php\php.exe D:\Do_An_Tot_Nghiep\BookingOne\database\run_bc175_migrations.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo '403 Forbidden: CLI execution only.';
    exit(1);
}

date_default_timezone_set('Asia/Ho_Chi_Minh');

$dbHost = getenv('BC175_MIGRATE_DB_HOST') ?: '127.0.0.1';
$dbPort = getenv('BC175_MIGRATE_DB_PORT') ?: '3306';
$dbName = getenv('BC175_MIGRATE_DB_NAME') ?: 'ql_datphongkhachsan';
$dbUser = getenv('BC175_MIGRATE_DB_USER') ?: 'root';
$dbPass = getenv('BC175_MIGRATE_DB_PASS');
if ($dbPass === false) {
    $dbPass = '';
}

$databaseDir = __DIR__;
$projectRoot = dirname($databaseDir);
$webRoot     = $projectRoot . DIRECTORY_SEPARATOR . 'booking_khach_san';

require_once $webRoot . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'image-governance-functions.php';

/**
 * Split a SQL script into individual statements while respecting quotes and comments.
 *
 * @return string[]
 */
function boBc175SplitSqlStatements(string $sql): array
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
 * Execute all statements from a SQL file and collect idempotency telemetry.
 */
function boBc175ExecuteSqlFile(PDO $pdo, string $filePath): array
{
    if (!is_file($filePath)) {
        throw new RuntimeException('Migration file not found: ' . $filePath);
    }
    $raw = file_get_contents($filePath);
    if ($raw === false) {
        throw new RuntimeException('Cannot read migration file: ' . $filePath);
    }

    $statements = boBc175SplitSqlStatements($raw);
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
        'file'             => basename($filePath),
        'sha256'           => hash_file('sha256', $filePath),
        'statements_run'   => $executed,
        'dml_rows_changed' => $affectedRows,
        'skip_notes_count' => count($skippedNotes),
        'skip_notes'       => $skippedNotes,
        'status_marker'    => $statusMarker,
    ];
}

function boBc175Truncate(?string $val, int $maxLen): ?string
{
    if ($val === null) {
        return null;
    }
    $trimmed = trim($val);
    if ($trimmed === '') {
        return null;
    }
    if (function_exists('mb_substr')) {
        return mb_substr($trimmed, 0, $maxLen, 'UTF-8');
    }
    return substr($trimmed, 0, $maxLen);
}

/**
 * Deterministic, 100% idempotent sync of QUAN_TRI_BAN_QUYEN_ANH from IMAGE_LICENSES.json.
 * Strictly enforces Da_Xac_Minh_Thuong_Mai = 0 (never auto-promotes unverified assets).
 */
function boBc175SyncImageRightsTable(PDO $pdo, string $webRoot): array
{
    $licPath = $webRoot . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'images' . DIRECTORY_SEPARATOR . 'IMAGE_LICENSES.json';
    if (!is_file($licPath)) {
        throw new RuntimeException('IMAGE_LICENSES.json not found: ' . $licPath);
    }

    $raw = file_get_contents($licPath);
    if ($raw === false) {
        throw new RuntimeException('Cannot read IMAGE_LICENSES.json');
    }
    $lic = json_decode($raw, true);
    if (!is_array($lic)) {
        throw new RuntimeException('Invalid JSON in IMAGE_LICENSES.json');
    }

    $entries = [];
    foreach (($lic['hotels'] ?? []) as $hotelKey => $hotelBlock) {
        if (!is_array($hotelBlock) || empty($hotelBlock['files']) || !is_array($hotelBlock['files'])) {
            continue;
        }
        foreach ($hotelBlock['files'] as $filename => $meta) {
            if (!is_array($meta)) {
                continue;
            }
            $rel = 'assets/images/hotels/' . $hotelKey . '/' . $filename;
            $entries[$rel] = $meta;
        }
    }
    foreach (($lic['rooms'] ?? []) as $roomKey => $roomBlock) {
        if (!is_array($roomBlock) || empty($roomBlock['files']) || !is_array($roomBlock['files'])) {
            continue;
        }
        foreach ($roomBlock['files'] as $filename => $meta) {
            if (!is_array($meta)) {
                continue;
            }
            $rel = 'assets/images/rooms/' . $roomKey . '/' . $filename;
            $entries[$rel] = $meta;
        }
    }
    foreach (['wikimedia_commons_attributed', 'academic_reference_unlicensed_for_commercial', 'internal_illustrative_demo_assets'] as $sec) {
        foreach (($lic[$sec] ?? []) as $pathKey => $meta) {
            if (!is_array($meta)) {
                continue;
            }
            $rel = ltrim(str_replace('\\', '/', (string)$pathKey), '/');
            $entries[$rel] = $meta;
        }
    }

    ksort($entries);

    // 1. Resolve SHA-256 from disk (verify disk matches manifest!)
    $shaToPaths = [];
    $diskShaMismatches = [];
    foreach ($entries as $rel => $meta) {
        $abs = $webRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
        if (!is_file($abs)) {
            throw new RuntimeException('Manifest entry missing on disk: ' . $rel);
        }
        $diskSha = strtolower((string)hash_file('sha256', $abs));
        $manifestSha = strtolower(trim((string)($meta['sha256'] ?? '')));
        if ($manifestSha !== '' && $manifestSha !== $diskSha) {
            $diskShaMismatches[] = $rel;
        }
        $shaToPaths[$diskSha][] = $rel;
        $entries[$rel]['_resolved_sha256'] = $diskSha;
    }

    // 2. Detect cross-hotel public DB SHA-256 duplicates across ANH_LOAI_PHONG & ANH_KHACHSAN
    $shaToPublicHotels = [];
    $publicRoomImgs = $pdo->query("
        SELECT a.Duong_Dan_Anh, lp.Ma_Khach_San
        FROM ANH_LOAI_PHONG a
        INNER JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = a.Ma_Loai_Phong
        INNER JOIN KHACHSAN ks ON ks.Ma_Khach_San = lp.Ma_Khach_San
        WHERE COALESCE(ks.An_Danh_Muc_Chinh, 0) = 0
          AND ks.Trang_Thai IN ('active', 'reference')
          AND a.Duong_Dan_Anh IS NOT NULL AND TRIM(a.Duong_Dan_Anh) <> ''
    ")->fetchAll(PDO::FETCH_ASSOC);

    foreach ($publicRoomImgs as $r) {
        $rel = ltrim(str_replace('\\', '/', trim((string)$r['Duong_Dan_Anh'])), '/');
        $sha = (string)($entries[$rel]['_resolved_sha256'] ?? '');
        if ($sha !== '') {
            $shaToPublicHotels[$sha][(int)$r['Ma_Khach_San']] = true;
        }
    }

    $publicHotelImgs = $pdo->query("
        SELECT a.Duong_Dan_Anh, a.Ma_Khach_San
        FROM ANH_KHACHSAN a
        INNER JOIN KHACHSAN ks ON ks.Ma_Khach_San = a.Ma_Khach_San
        WHERE COALESCE(ks.An_Danh_Muc_Chinh, 0) = 0
          AND ks.Trang_Thai IN ('active', 'reference')
          AND a.Duong_Dan_Anh IS NOT NULL AND TRIM(a.Duong_Dan_Anh) <> ''
    ")->fetchAll(PDO::FETCH_ASSOC);

    foreach ($publicHotelImgs as $r) {
        $rel = ltrim(str_replace('\\', '/', trim((string)$r['Duong_Dan_Anh'])), '/');
        $sha = (string)($entries[$rel]['_resolved_sha256'] ?? '');
        if ($sha !== '') {
            $shaToPublicHotels[$sha][(int)$r['Ma_Khach_San']] = true;
        }
    }

    // Map IMAGE_LICENSES.json usage_scope -> QUAN_TRI_BAN_QUYEN_ANH enums (HARD GUARD: never commercial_verified)
    $scopeMap = [
        'academic_reference_unlicensed_for_commercial' => [
            'status' => 'academic_reference_unlicensed',
            'scope'  => 'academic_reference_unlicensed_for_commercial',
            'attr'   => 0,
        ],
        'internal_illustrative_demo' => [
            'status' => 'demo_seed',
            'scope'  => 'internal_illustrative_demo',
            'attr'   => 0,
        ],
        'cc_attribution_required' => [
            'status' => 'cc_attribution_required',
            'scope'  => 'cc_attribution_required',
            'attr'   => 1,
        ],
        'cc0_public_domain' => [
            'status' => 'cc0_public_domain',
            'scope'  => 'cc0_public_domain',
            'attr'   => 0,
        ],
    ];

    // Preload existing rows to guarantee 0 mutations on re-run
    $existingRows = [];
    foreach ($pdo->query("
        SELECT Duong_Dan_Anh, Sha256_Hash, Trang_Thai_Ban_Quyen, Pham_Vi_Su_Dung,
               Da_Xac_Minh_Thuong_Mai, Can_Ghi_Nguon_Tac_Gia, Nguon_Goc, Giay_Phep,
               Ghi_Chu_Tac_Gia, Nhom_Trung_Sha256, Trang_Thai_Trung_Lap, Ghi_Chu_Quan_Tri,
               Ma_Nguoi_Duyet, Ma_Hop_Dong_Doi_Tac
        FROM QUAN_TRI_BAN_QUYEN_ANH
    ")->fetchAll(PDO::FETCH_ASSOC) as $er) {
        $existingRows[(string)$er['Duong_Dan_Anh']] = $er;
    }

    $stInsert = $pdo->prepare("
        INSERT INTO QUAN_TRI_BAN_QUYEN_ANH (
            Duong_Dan_Anh, Sha256_Hash, Trang_Thai_Ban_Quyen, Pham_Vi_Su_Dung,
            Da_Xac_Minh_Thuong_Mai, Can_Ghi_Nguon_Tac_Gia, Nguon_Goc, Giay_Phep,
            Ghi_Chu_Tac_Gia, Nhom_Trung_Sha256, Trang_Thai_Trung_Lap, Ghi_Chu_Quan_Tri
        ) VALUES (
            :path, :sha, :status, :scope,
            0, :attr, :nguon, :giay_phep,
            :tac_gia, :nhom_trung, :tt_trung, :ghi_chu_qt
        )
    ");

    $stUpdate = $pdo->prepare("
        UPDATE QUAN_TRI_BAN_QUYEN_ANH
        SET Sha256_Hash = :sha,
            Trang_Thai_Ban_Quyen = :status,
            Pham_Vi_Su_Dung = :scope,
            Da_Xac_Minh_Thuong_Mai = 0,
            Can_Ghi_Nguon_Tac_Gia = :attr,
            Nguon_Goc = :nguon,
            Giay_Phep = :giay_phep,
            Ghi_Chu_Tac_Gia = :tac_gia,
            Nhom_Trung_Sha256 = :nhom_trung,
            Trang_Thai_Trung_Lap = :tt_trung,
            Ghi_Chu_Quan_Tri = :ghi_chu_qt
        WHERE Duong_Dan_Anh = :path
          AND Ma_Nguoi_Duyet IS NULL
          AND Ma_Hop_Dong_Doi_Tac IS NULL
    ");

    $inserted = 0;
    $updated = 0;
    $unchanged = 0;
    $preservedManual = 0;

    $pdo->beginTransaction();
    try {
        foreach ($entries as $rel => $meta) {
            $sha = (string)($meta['_resolved_sha256'] ?? '');
            if (strlen($sha) !== 64) {
                throw new RuntimeException('Missing valid 64-char SHA-256 for image: ' . $rel);
            }

            $rawScope = (string)($meta['usage_scope'] ?? 'academic_reference_unlicensed_for_commercial');
            $mapped = $scopeMap[$rawScope] ?? [
                'status' => 'pending_review',
                'scope'  => 'academic_reference_unlicensed_for_commercial',
                'attr'   => 0,
            ];

            $source = trim((string)($meta['source'] ?? ''));
            $sourceUrl = trim((string)($meta['source_url'] ?? ''));
            if ($source !== '' && $sourceUrl !== '' && $source !== $sourceUrl) {
                $nguonGoc = $source . ' | ' . $sourceUrl;
            } else {
                $nguonGoc = $source !== '' ? $source : $sourceUrl;
            }
            $nguonGoc = boBc175Truncate($nguonGoc, 500);

            $giayPhep = boBc175Truncate((string)($meta['license'] ?? ''), 255);

            $attrText = trim((string)($meta['attribution_text'] ?? ''));
            $author = trim((string)($meta['author'] ?? ''));
            $ghiChuTacGia = boBc175Truncate($attrText !== '' ? $attrText : $author, 500);

            $govNote = trim((string)($meta['governance_note'] ?? ($meta['commercial_compliance_note'] ?? '')));
            $ghiChuQuanTri = boBc175Truncate($govNote, 500);

            $isFileDup = isset($shaToPaths[$sha]) && count($shaToPaths[$sha]) > 1;
            $isCrossHotelDup = isset($shaToPublicHotels[$sha]) && count($shaToPublicHotels[$sha]) > 1;
            $isDup = ($isFileDup || $isCrossHotelDup);

            $nhomTrung = $isDup ? ('sha256:' . substr($sha, 0, 16)) : null;
            $ttTrung = $isDup ? 'trung_lap_can_thay' : 'duy_nhat';
            $attrFlag = (!empty($meta['attribution_required']) || $mapped['attr'] === 1) ? 1 : 0;

            $params = [
                ':path'       => $rel,
                ':sha'        => $sha,
                ':status'     => $mapped['status'],
                ':scope'      => $mapped['scope'],
                ':attr'       => $attrFlag,
                ':nguon'      => $nguonGoc,
                ':giay_phep'  => $giayPhep,
                ':tac_gia'    => $ghiChuTacGia,
                ':nhom_trung' => $nhomTrung,
                ':tt_trung'   => $ttTrung,
                ':ghi_chu_qt' => $ghiChuQuanTri,
            ];

            if (!isset($existingRows[$rel])) {
                $stInsert->execute($params);
                $inserted++;
            } else {
                $cur = $existingRows[$rel];
                if ($cur['Ma_Nguoi_Duyet'] !== null || $cur['Ma_Hop_Dong_Doi_Tac'] !== null) {
                    $preservedManual++;
                    continue;
                }
                $same = (
                    (string)$cur['Sha256_Hash'] === $sha
                    && (string)$cur['Trang_Thai_Ban_Quyen'] === $mapped['status']
                    && (string)$cur['Pham_Vi_Su_Dung'] === $mapped['scope']
                    && (int)$cur['Da_Xac_Minh_Thuong_Mai'] === 0
                    && (int)$cur['Can_Ghi_Nguon_Tac_Gia'] === $attrFlag
                    && ($cur['Nguon_Goc'] ?? null) === $nguonGoc
                    && ($cur['Giay_Phep'] ?? null) === $giayPhep
                    && ($cur['Ghi_Chu_Tac_Gia'] ?? null) === $ghiChuTacGia
                    && ($cur['Nhom_Trung_Sha256'] ?? null) === $nhomTrung
                    && (string)$cur['Trang_Thai_Trung_Lap'] === $ttTrung
                    && ($cur['Ghi_Chu_Quan_Tri'] ?? null) === $ghiChuQuanTri
                );
                if ($same) {
                    $unchanged++;
                } else {
                    $stUpdate->execute($params);
                    $updated += max(0, $stUpdate->rowCount());
                }
            }
        }

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    // 3. Scan actual disk under assets/images/ and reconcile 100% against QUAN_TRI_BAN_QUYEN_ANH
    $imagesRoot = $webRoot . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'images';
    $diskFiles = [];
    $rii = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($imagesRoot, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($rii as $fileInfo) {
        if (!$fileInfo->isFile()) {
            continue;
        }
        $ext = strtolower($fileInfo->getExtension());
        if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true)) {
            continue;
        }
        $absPath = str_replace('\\', '/', $fileInfo->getPathname());
        $webPrefix = rtrim(str_replace('\\', '/', $webRoot), '/') . '/';
        if (strpos($absPath, $webPrefix) === 0) {
            $rel = substr($absPath, strlen($webPrefix));
            $diskFiles[$rel] = true;
        }
    }

    $govPaths = [];
    foreach ($pdo->query("SELECT Duong_Dan_Anh FROM QUAN_TRI_BAN_QUYEN_ANH")->fetchAll(PDO::FETCH_COLUMN) as $gp) {
        $govPaths[(string)$gp] = true;
    }

    $untrackedDisk = array_values(array_diff(array_keys($diskFiles), array_keys($govPaths)));
    $orphanGovRows = array_values(array_diff(array_keys($govPaths), array_keys($diskFiles)));

    $statusBreakdown = [];
    foreach ($pdo->query("
        SELECT Trang_Thai_Ban_Quyen, COUNT(*) AS cnt
        FROM QUAN_TRI_BAN_QUYEN_ANH
        GROUP BY Trang_Thai_Ban_Quyen
        ORDER BY cnt DESC
    ")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $statusBreakdown[(string)$r['Trang_Thai_Ban_Quyen']] = (int)$r['cnt'];
    }

    return [
        'license_manifest_version'      => (string)($lic['_schema_and_governance']['schema_version'] ?? 'unknown'),
        'license_manifest_sha256'       => hash_file('sha256', $licPath),
        'disk_image_files_total'        => count($diskFiles),
        'manifest_entries_total'        => count($entries),
        'gov_table_total_rows'          => count($govPaths),
        'untracked_disk_files_count'    => count($untrackedDisk),
        'untracked_disk_files'          => $untrackedDisk,
        'orphan_gov_rows_count'         => count($orphanGovRows),
        'orphan_gov_rows'               => $orphanGovRows,
        'disk_sha_mismatches_count'     => count($diskShaMismatches),
        'rows_inserted_this_run'        => $inserted,
        'rows_updated_this_run'         => $updated,
        'rows_unchanged'                => $unchanged,
        'rows_preserved_manual'         => $preservedManual,
        'status_breakdown'              => $statusBreakdown,
    ];
}

/**
 * Verify 0 broken local DB image paths across ALL image-referencing tables.
 */
function boBc175VerifyAllDbImagePaths(PDO $pdo, string $webRoot): array
{
    $tablesToCheck = [
        ['table' => 'ANH_KHACHSAN',     'pk' => 'Ma_Anh',        'col' => 'Duong_Dan_Anh'],
        ['table' => 'ANH_LOAI_PHONG',   'pk' => 'Ma_Anh',        'col' => 'Duong_Dan_Anh'],
        ['table' => 'TINH_THANH',       'pk' => 'Ma_Tinh_Thanh', 'col' => 'Hinh_Anh'],
        ['table' => 'CAM_NANG_DU_LICH', 'pk' => 'Ma_Bai_Viet',   'col' => 'Anh_Dai_Dien'],
        ['table' => 'NGUOIDUNG',        'pk' => 'Ma_Nguoi_Dung', 'col' => 'Anh_Dai_Dien'],
        ['table' => 'HOANTIEN',         'pk' => 'Ma_Hoan_Tien',  'col' => 'Anh_Chung_Tu'],
    ];

    $checkedByTable = [];
    $broken = [];

    foreach ($tablesToCheck as $t) {
        $sql = sprintf(
            "SELECT %s AS id, %s AS path FROM %s WHERE %s IS NOT NULL AND TRIM(%s) <> ''",
            $t['pk'],
            $t['col'],
            $t['table'],
            $t['col'],
            $t['col']
        );
        $rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
        $localChecked = 0;
        $externalSkipped = 0;
        foreach ($rows as $r) {
            $raw = trim((string)$r['path']);
            if (preg_match('#^https?://#i', $raw)) {
                $externalSkipped++;
                continue;
            }
            $localChecked++;
            $rel = ltrim(str_replace('\\', '/', $raw), '/');
            $abs = $webRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
            if (!is_file($abs) || (@filesize($abs) ?: 0) <= 0) {
                $broken[] = [
                    'table' => $t['table'],
                    'id'    => (int)$r['id'],
                    'path'  => $rel,
                ];
            }
        }
        $checkedByTable[$t['table']] = [
            'local_paths_checked' => $localChecked,
            'external_skipped'    => $externalSkipped,
        ];
    }

    return [
        'checked_by_table'       => $checkedByTable,
        'broken_db_image_paths'  => count($broken),
        'broken_samples'         => array_slice($broken, 0, 20),
    ];
}

/**
 * Verify least-privilege runtime grants for bookingone_app & bookingone_ai_ro (in-memory only, 0 secrets logged).
 */
function boBc175VerifyLeastPrivilegeGrants(PDO $rootPdo, string $projectRoot, string $webRoot, string $dbHost, string $dbPort, string $dbName): array
{
    require_once $webRoot . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'env-loader.php';
    $envPath = $projectRoot . DIRECTORY_SEPARATOR . 'storage_secure_config' . DIRECTORY_SEPARATOR . 'db_runtime.local.env';
    $envVars = boParseEnvFileLines($envPath);

    $appUser = (string)($envVars['DB_USER'] ?? 'bookingone_app');
    $appPass = (string)($envVars['DB_PASS'] ?? '');
    $aiUser  = (string)($envVars['AI_DB_USER'] ?? 'bookingone_ai_ro');
    $aiPass  = (string)($envVars['AI_DB_PASS'] ?? '');

    $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $dbHost, $dbPort, $dbName);
    $pdoOpts = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ];

    // 1. bookingone_app: SELECT & CRUD rollback OK, DDL denied (errno 1142)
    $appPdo = new PDO($dsn, $appUser, $appPass, $pdoOpts);
    $appChecks = [
        'account'                      => $appUser,
        'select_khachsan_loai_hinh'    => false,
        'select_dichvu_clean'          => false,
        'select_quan_tri_ban_quyen'    => false,
        'crud_rollback_ban_quyen_anh'  => false,
        'ddl_create_denied'            => false,
        'ddl_alter_denied'             => false,
        'ddl_denied_mysql_errno'       => null,
    ];

    $appPdo->query("SELECT Ma_Khach_San, Loai_Hinh, Trang_Thai, An_Danh_Muc_Chinh FROM KHACHSAN WHERE Loai_Hinh = 'Khách sạn' AND Trang_Thai IN ('active','reference') AND An_Danh_Muc_Chinh = 0 LIMIT 5")->fetchAll();
    $appChecks['select_khachsan_loai_hinh'] = true;

    $appPdo->query("SELECT Ma_Dich_Vu, Ten_Dich_Vu, Mo_Ta FROM DICHVU WHERE Ma_Dich_Vu IN (66,93,94,95,96,97,98)")->fetchAll();
    $appChecks['select_dichvu_clean'] = true;

    $appPdo->query("SELECT Ma_Ban_Quyen, Duong_Dan_Anh, Trang_Thai_Ban_Quyen FROM QUAN_TRI_BAN_QUYEN_ANH LIMIT 5")->fetchAll();
    $appChecks['select_quan_tri_ban_quyen'] = true;

    $appPdo->beginTransaction();
    try {
        $probePath = 'assets/images/placeholders/_bc175_grant_probe_' . bin2hex(random_bytes(6)) . '.jpg';
        $st = $appPdo->prepare("INSERT INTO QUAN_TRI_BAN_QUYEN_ANH (Duong_Dan_Anh, Sha256_Hash, Trang_Thai_Ban_Quyen) VALUES (:p, :h, 'pending_review')");
        $st->execute([':p' => $probePath, ':h' => str_repeat('a', 64)]);
        $bid = (int)$appPdo->lastInsertId();
        $appPdo->prepare("UPDATE QUAN_TRI_BAN_QUYEN_ANH SET Trang_Thai_Ban_Quyen = 'rejected' WHERE Ma_Ban_Quyen = :id")->execute([':id' => $bid]);
        $appPdo->prepare("DELETE FROM QUAN_TRI_BAN_QUYEN_ANH WHERE Ma_Ban_Quyen = :id")->execute([':id' => $bid]);
        $appChecks['crud_rollback_ban_quyen_anh'] = true;
    } finally {
        if ($appPdo->inTransaction()) {
            $appPdo->rollBack();
        }
    }

    try {
        $appPdo->exec("CREATE TABLE _bc175_ddl_denied_probe (id INT)");
        $appChecks['ddl_create_denied'] = false;
    } catch (PDOException $e) {
        $errno = (int)($e->errorInfo[1] ?? 0);
        $appChecks['ddl_create_denied'] = ($errno === 1142);
        $appChecks['ddl_denied_mysql_errno'] = $errno;
    }

    try {
        $appPdo->exec("ALTER TABLE KHACHSAN COMMENT = 'bc175_ddl_probe'");
        $appChecks['ddl_alter_denied'] = false;
    } catch (PDOException $e) {
        $errno = (int)($e->errorInfo[1] ?? 0);
        $appChecks['ddl_alter_denied'] = ($errno === 1142);
    }
    $appPdo = null;

    // 2. bookingone_ai_ro: SELECT OK, INSERT/UPDATE denied (errno 1142)
    $aiPdo = new PDO($dsn, $aiUser, $aiPass, $pdoOpts);
    $aiChecks = [
        'account'                   => $aiUser,
        'select_khachsan_loai_hinh' => false,
        'select_ban_quyen_anh_cnt'  => 0,
        'insert_denied'             => false,
        'update_denied'             => false,
        'denied_mysql_errno'        => null,
    ];

    $cntPubKs = (int)$aiPdo->query("SELECT COUNT(*) FROM KHACHSAN WHERE Loai_Hinh = 'Khách sạn' AND Trang_Thai IN ('active','reference') AND COALESCE(An_Danh_Muc_Chinh,0)=0")->fetchColumn();
    $aiChecks['select_khachsan_loai_hinh'] = ($cntPubKs === 108);
    $aiChecks['select_ban_quyen_anh_cnt'] = (int)$aiPdo->query("SELECT COUNT(*) FROM QUAN_TRI_BAN_QUYEN_ANH")->fetchColumn();

    try {
        $aiPdo->exec("INSERT INTO QUAN_TRI_BAN_QUYEN_ANH (Duong_Dan_Anh, Sha256_Hash) VALUES ('assets/images/_ro_probe.jpg', REPEAT('0',64))");
        $aiChecks['insert_denied'] = false;
    } catch (PDOException $e) {
        $errno = (int)($e->errorInfo[1] ?? 0);
        $aiChecks['insert_denied'] = ($errno === 1142);
        $aiChecks['denied_mysql_errno'] = $errno;
    }

    try {
        $aiPdo->exec("UPDATE KHACHSAN SET Loai_Hinh = 'Khách sạn' WHERE Ma_Khach_San = 183");
        $aiChecks['update_denied'] = false;
    } catch (PDOException $e) {
        $errno = (int)($e->errorInfo[1] ?? 0);
        $aiChecks['update_denied'] = ($errno === 1142);
    }
    $aiPdo = null;

    $sanitizeGrants = static function (PDO $pdo, string $u, string $h): array {
        $out = [];
        foreach ($pdo->query("SHOW GRANTS FOR '{$u}'@'{$h}'")->fetchAll(PDO::FETCH_NUM) as $g) {
            $line = preg_replace('/IDENTIFIED BY PASSWORD\s+\'[^\']*\'/i', 'IDENTIFIED BY PASSWORD [REDACTED]', (string)$g[0]);
            $out[] = (string)$line;
        }
        return $out;
    };

    return [
        'bookingone_app_verification'   => $appChecks,
        'bookingone_ai_ro_verification' => $aiChecks,
        'sanitized_grants' => [
            'bookingone_app@127.0.0.1'   => $sanitizeGrants($rootPdo, 'bookingone_app', '127.0.0.1'),
            'bookingone_app@localhost'   => $sanitizeGrants($rootPdo, 'bookingone_app', 'localhost'),
            'bookingone_ai_ro@127.0.0.1' => $sanitizeGrants($rootPdo, 'bookingone_ai_ro', '127.0.0.1'),
            'bookingone_ai_ro@localhost' => $sanitizeGrants($rootPdo, 'bookingone_ai_ro', 'localhost'),
        ],
    ];
}

/**
 * Collect comprehensive post-migration verification snapshot & invariant checks (0 PII/secrets).
 */
function boBc175CollectVerificationSnapshot(PDO $pdo, array $imageSync, array $pathCheck): array
{
    // 1. Index verification
    $idxCols = $pdo->query("
        SELECT GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX)
        FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE()
          AND LOWER(TABLE_NAME) = 'khachsan'
          AND LOWER(INDEX_NAME) = 'idx_ks_loai_hinh_public'
    ")->fetchColumn();

    // 2. Category / taxonomy verification
    $all207ByType = [];
    foreach ($pdo->query("SELECT Loai_Hinh, COUNT(*) AS cnt FROM KHACHSAN GROUP BY Loai_Hinh ORDER BY cnt DESC")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $all207ByType[(string)$r['Loai_Hinh']] = (int)$r['cnt'];
    }

    $publicByType = [];
    foreach ($pdo->query("
        SELECT k.Loai_Hinh, COUNT(*) AS cnt
        FROM KHACHSAN k
        WHERE k.Trang_Thai IN ('active','reference')
          AND COALESCE(k.An_Danh_Muc_Chinh, 0) = 0
          AND EXISTS (SELECT 1 FROM LOAI_PHONG lp WHERE lp.Ma_Khach_San = k.Ma_Khach_San AND lp.Trang_Thai = 'active')
        GROUP BY k.Loai_Hinh
        ORDER BY cnt DESC
    ")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $publicByType[(string)$r['Loai_Hinh']] = (int)$r['cnt'];
    }

    $fixed14Rows = $pdo->query("
        SELECT Ma_Khach_San, Loai_Hinh, Trang_Thai, An_Danh_Muc_Chinh
        FROM KHACHSAN
        WHERE Ma_Khach_San IN (8,9,12,15,17,22,24,26,31,32,42,46,183,190)
        ORDER BY Ma_Khach_San ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    $expectedFixed14 = [
        8 => 'Khách sạn', 9 => 'Biệt thự', 12 => 'Khách sạn', 15 => 'Khách sạn',
        17 => 'Khách sạn', 22 => 'Biệt thự', 24 => 'Khách sạn', 26 => 'Biệt thự',
        31 => 'Khách sạn', 32 => 'Biệt thự', 42 => 'Khách sạn', 46 => 'Biệt thự',
        183 => 'Hostel', 190 => 'Resort',
    ];
    $fixed14Match = (count($fixed14Rows) === 14);
    foreach ($fixed14Rows as $r) {
        $id = (int)$r['Ma_Khach_San'];
        if (($expectedFixed14[$id] ?? null) !== (string)$r['Loai_Hinh']) {
            $fixed14Match = false;
        }
        if ($id <= 50 && (int)$r['An_Danh_Muc_Chinh'] !== 1) {
            $fixed14Match = false;
        }
    }

    $ambiguous8Rows = $pdo->query("
        SELECT Ma_Khach_San, Loai_Hinh
        FROM KHACHSAN
        WHERE Ma_Khach_San IN (145,176,187,194,244,261,307,308)
        ORDER BY Ma_Khach_San ASC
    ")->fetchAll(PDO::FETCH_ASSOC);
    $expectedAmbiguous8 = [
        145 => 'Khách sạn', 176 => 'Khách sạn', 187 => 'Khách sạn', 194 => 'Resort',
        244 => 'Khách sạn', 261 => 'Khách sạn', 307 => 'Resort', 308 => 'Resort',
    ];
    $ambiguous8Intact = (count($ambiguous8Rows) === 8);
    foreach ($ambiguous8Rows as $r) {
        if (($expectedAmbiguous8[(int)$r['Ma_Khach_San']] ?? null) !== (string)$r['Loai_Hinh']) {
            $ambiguous8Intact = false;
        }
    }

    $hiddenDemoCount = (int)$pdo->query("
        SELECT COUNT(*) FROM KHACHSAN
        WHERE Ma_Khach_San BETWEEN 5 AND 50 AND An_Danh_Muc_Chinh = 1
    ")->fetchColumn();

    // 3. DB copy fixes verification
    $dichvuRows = $pdo->query("
        SELECT Ma_Dich_Vu, Ten_Dich_Vu, Mo_Ta, Nguon_Xac_Minh_URL, Trang_Thai_Xac_Minh, Ma_Tien_Nghi_Lien_Ket
        FROM DICHVU
        WHERE Ma_Dich_Vu IN (66,93,94,95,96,97,98)
        ORDER BY Ma_Dich_Vu ASC
    ")->fetchAll(PDO::FETCH_ASSOC);
    $dichvuClean = (count($dichvuRows) === 7);
    foreach ($dichvuRows as $dv) {
        $text = (string)$dv['Ten_Dich_Vu'] . ' ' . (string)$dv['Mo_Ta'];
        if (mb_stripos($text, 'nội bộ đồ án', 0, 'UTF-8') !== false || mb_stripos($text, 'chưa được xác minh', 0, 'UTF-8') !== false) {
            $dichvuClean = false;
        }
        $dvid = (int)$dv['Ma_Dich_Vu'];
        if ($dvid >= 93 && $dvid <= 98 && strpos((string)$dv['Nguon_Xac_Minh_URL'], 'internal://') !== 0) {
            $dichvuClean = false;
        }
        if ($dvid === 97 && (int)$dv['Ma_Tien_Nghi_Lien_Ket'] !== 8) {
            $dichvuClean = false;
        }
    }
    $legacyDemoDvQuarantined = (int)$pdo->query("
        SELECT COUNT(*) FROM DICHVU
        WHERE Ma_Dich_Vu IN (41,42,43,44,45,46,47,49,52)
          AND Trang_Thai_Xac_Minh = 'chua_xac_minh'
    ")->fetchColumn();

    $demoCouponsInactive = (int)$pdo->query("
        SELECT COUNT(*) FROM MA_GIAM_GIA
        WHERE Ma_Giam_Gia IN (3,4,5) AND UPPER(Code) IN ('DEMO10','DEMO15','DEMO20') AND Trang_Thai = 'inactive'
    ")->fetchColumn();
    $activeNonDemoCoupons = (int)$pdo->query("
        SELECT COUNT(*) FROM MA_GIAM_GIA
        WHERE Trang_Thai = 'active' AND UPPER(Code) NOT LIKE 'DEMO%'
    ")->fetchColumn();
    $autoApplyEnabledCount = (int)$pdo->query("
        SELECT (SELECT COUNT(*) FROM MA_GIAM_GIA WHERE Tu_Dong_Ap_Dung = 1)
             + (SELECT COUNT(*) FROM KHUYENMAI WHERE Tu_Dong_Ap_Dung = 1)
    ")->fetchColumn();
    $km3MoTa = (string)$pdo->query("SELECT COALESCE(Mo_Ta,'') FROM KHUYENMAI WHERE Ma_Khuyen_Mai = 3")->fetchColumn();
    $km3Clean = ($km3MoTa !== '' && stripos($km3MoTa, 'demo') === false);

    // 4. 9 Cover swaps verification
    $expectedNewCovers = [
        143 => 258, 150 => 272, 155 => 279, 164 => 467, 189 => 356,
        304 => 804, 205 => 648, 256 => 707, 272 => 732,
    ];
    $coverSwapsVerified = 0;
    $coverSwapDetails = [];
    foreach ($expectedNewCovers as $hid => $expectedMaAnh) {
        $covers = $pdo->query("
            SELECT Ma_Anh, Duong_Dan_Anh, Thu_Tu_Hien_Thi
            FROM ANH_KHACHSAN
            WHERE Ma_Khach_San = {$hid} AND La_Anh_Chinh = 1
        ")->fetchAll(PDO::FETCH_ASSOC);
        $ok = (count($covers) === 1 && (int)$covers[0]['Ma_Anh'] === $expectedMaAnh);
        if ($ok) {
            $coverSwapsVerified++;
        }
        $coverSwapDetails[] = [
            'hotel_id'         => $hid,
            'expected_ma_anh'  => $expectedMaAnh,
            'actual_covers'    => $covers,
            'ok'               => $ok,
        ];
    }

    // 5. Zero-photo public hotels check (#344/#345)
    $zeroPhotoPublicHotels = (int)$pdo->query("
        SELECT COUNT(*)
        FROM KHACHSAN k
        WHERE k.Trang_Thai IN ('active','reference')
          AND COALESCE(k.An_Danh_Muc_Chinh, 0) = 0
          AND EXISTS (SELECT 1 FROM LOAI_PHONG lp WHERE lp.Ma_Khach_San = k.Ma_Khach_San AND lp.Trang_Thai = 'active')
          AND NOT EXISTS (SELECT 1 FROM ANH_KHACHSAN a WHERE a.Ma_Khach_San = k.Ma_Khach_San)
    ")->fetchColumn();

    $placeholderCovers344345 = $pdo->query("
        SELECT Ma_Anh, Ma_Khach_San, Duong_Dan_Anh, La_Anh_Chinh, Mo_Ta
        FROM ANH_KHACHSAN
        WHERE Ma_Khach_San IN (344, 345)
        ORDER BY Ma_Khach_San
    ")->fetchAll(PDO::FETCH_ASSOC);

    // 6. Active KS #1..#4 primary room rows intact
    $activePrimaryRooms = $pdo->query("
        SELECT a.Ma_Anh, a.Ma_Loai_Phong, lp.Ma_Khach_San, a.Duong_Dan_Anh
        FROM ANH_LOAI_PHONG a
        JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = a.Ma_Loai_Phong
        WHERE a.Ma_Anh IN (1, 3, 5, 7, 9, 11)
        ORDER BY a.Ma_Anh
    ")->fetchAll(PDO::FETCH_ASSOC);
    $expectedActiveRooms = [
        1  => 'assets/images/rooms/demo_room_family_connecting_1.jpg',
        3  => 'assets/images/rooms/room_002/main.jpg',
        5  => 'assets/images/rooms/demo_room_indochine_deluxe_1.jpg',
        7  => 'assets/images/rooms/hn_suite.jpg',
        9  => 'assets/images/rooms/room_005/main.jpg',
        11 => 'assets/images/rooms/demo_room_garden_villa_1.jpg',
    ];
    $activeRoomsIntact = (count($activePrimaryRooms) === 6);
    foreach ($activePrimaryRooms as $ar) {
        if (($expectedActiveRooms[(int)$ar['Ma_Anh']] ?? null) !== (string)$ar['Duong_Dan_Anh']) {
            $activeRoomsIntact = false;
        }
    }

    // 7. Image governance, duplicates & 5 CC rows
    $govSummary = boGetImageGovernanceSummary($pdo);
    $crossHotelDupGroups = boGetPublicCrossHotelDuplicateGroups($pdo);
    $intraHotelPublicRoomDups = (int)$pdo->query("
        SELECT COUNT(*) FROM (
            SELECT ks.Ma_Khach_San, q.Sha256_Hash
            FROM ANH_LOAI_PHONG a
            JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = a.Ma_Loai_Phong
            JOIN KHACHSAN ks ON ks.Ma_Khach_San = lp.Ma_Khach_San
            JOIN QUAN_TRI_BAN_QUYEN_ANH q ON q.Duong_Dan_Anh = TRIM(LEADING '/' FROM REPLACE(a.Duong_Dan_Anh, '\\\\', '/'))
            WHERE COALESCE(ks.An_Danh_Muc_Chinh, 0) = 0
              AND ks.Trang_Thai IN ('active', 'reference')
            GROUP BY ks.Ma_Khach_San, q.Sha256_Hash
            HAVING COUNT(*) > 1
        ) x
    ")->fetchColumn();

    $fixed5CcCount = (int)$pdo->query("
        SELECT COUNT(*) FROM QUAN_TRI_BAN_QUYEN_ANH
        WHERE Ma_Ban_Quyen IN (675, 682, 745, 748, 755)
          AND Trang_Thai_Ban_Quyen = 'cc_attribution_required'
          AND Pham_Vi_Su_Dung = 'cc_attribution_required'
          AND Can_Ghi_Nguon_Tac_Gia = 1
          AND Da_Xac_Minh_Thuong_Mai = 0
    ")->fetchColumn();
    $remainingMisclassifiedCc = (int)$pdo->query("
        SELECT COUNT(*) FROM QUAN_TRI_BAN_QUYEN_ANH
        WHERE Trang_Thai_Ban_Quyen = 'demo_seed'
          AND (Giay_Phep LIKE 'CC%' OR Nguon_Goc LIKE '%Wikimedia%')
    ")->fetchColumn();

    // 8. Hazard orphans strictly 0 DB references
    $hazardRefs = (int)$pdo->query("
        SELECT (
            SELECT COUNT(*) FROM ANH_KHACHSAN
            WHERE Duong_Dan_Anh IN (
                'assets/images/hotels/hotel_02/cover.jpg',
                'assets/images/properties/saigon_hotel_1.jpg',
                'assets/images/rooms/thao_dien_garden_deluxe.jpg',
                'assets/images/rooms/west_lake_emerald_deluxe.jpg'
            )
        ) + (
            SELECT COUNT(*) FROM ANH_LOAI_PHONG
            WHERE Duong_Dan_Anh IN (
                'assets/images/hotels/hotel_02/cover.jpg',
                'assets/images/properties/saigon_hotel_1.jpg',
                'assets/images/rooms/thao_dien_garden_deluxe.jpg',
                'assets/images/rooms/west_lake_emerald_deluxe.jpg'
            )
        )
    ")->fetchColumn();

    // 9. Historical bookings & payments integrity fingerprint (#1..#5, #655, #665, #693, #694, #713, #714)
    $histBookings = $pdo->query("
        SELECT Ma_Dat_Phong, Ma_Don_Dat_Phong, Ma_Khach_San, Ngay_Nhan_Phong, Ngay_Tra_Phong,
               So_Dem, Tam_Tinh, So_Tien_Giam, Thue_Phi, Tong_Tien,
               Trang_Thai_Dat_Phong, Trang_Thai_Thanh_Toan
        FROM DATPHONG
        WHERE Ma_Dat_Phong IN (1,2,3,4,5,655,665,693,694,713,714)
        ORDER BY Ma_Dat_Phong ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    $histPayments = $pdo->query("
        SELECT Ma_Thanh_Toan, Ma_Dat_Phong, So_Tien, Cong_Thanh_Toan, Trang_Thai
        FROM THANHTOAN
        WHERE Ma_Dat_Phong IN (1,2,3,4,5,655,665,693,694,713,714)
        ORDER BY Ma_Thanh_Toan ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    return [
        'mariadb_version'          => (string)$pdo->query("SELECT VERSION()")->fetchColumn(),
        'database_name'            => (string)$pdo->query("SELECT DATABASE()")->fetchColumn(),
        'idx_ks_loai_hinh_public'  => (string)$idxCols,
        'taxonomy' => [
            'all_207_by_loai_hinh'        => $all207ByType,
            'public_129_by_loai_hinh'     => $publicByType,
            'confirmed_14_fixed_rows'     => $fixed14Rows,
            'ambiguous_8_kept_unchanged'  => $ambiguous8Rows,
            'hidden_demo_5_to_50_count'   => $hiddenDemoCount,
        ],
        'copy_hygiene' => [
            'dichvu_cleaned_rows'          => $dichvuRows,
            'legacy_demo_dv_quarantined'   => $legacyDemoDvQuarantined,
            'demo_coupons_inactive_count'  => $demoCouponsInactive,
            'active_non_demo_coupons_count'=> $activeNonDemoCoupons,
            'tu_dong_ap_dung_enabled_count'=> $autoApplyEnabledCount,
            'khuyenmai_3_mo_ta'            => $km3MoTa,
        ],
        'image_quality_and_rights' => [
            'cover_swaps_verified_count'       => $coverSwapsVerified,
            'cover_swaps_details'              => $coverSwapDetails,
            'zero_photo_public_hotels_count'   => $zeroPhotoPublicHotels,
            'placeholder_covers_344_345'       => $placeholderCovers344345,
            'active_ks1_4_primary_rooms_intact'=> $activeRoomsIntact,
            'gov_summary'                      => $govSummary,
            'public_cross_hotel_dup_groups'    => count($crossHotelDupGroups),
            'intra_hotel_public_room_dups'     => $intraHotelPublicRoomDups,
            'misclassified_5_cc_fixed_count'   => $fixed5CcCount,
            'remaining_demo_seed_cc_count'     => $remainingMisclassifiedCc,
            'hazard_orphan_db_refs_count'      => $hazardRefs,
        ],
        'historical_integrity' => [
            'bookings_count'  => count($histBookings),
            'bookings_sha256' => hash('sha256', (string)json_encode($histBookings, JSON_UNESCAPED_UNICODE)),
            'payments_count'  => count($histPayments),
            'payments_sha256' => hash('sha256', (string)json_encode($histPayments, JSON_UNESCAPED_UNICODE)),
        ],
        'invariants' => [
            'sole_db_ql_datphongkhachsan'          => ((string)$pdo->query("SELECT DATABASE()")->fetchColumn() === 'ql_datphongkhachsan'),
            'idx_ks_loai_hinh_public_present'      => ((string)$idxCols === 'Loai_Hinh,Trang_Thai,An_Danh_Muc_Chinh'),
            'exact_14_taxonomy_fixes_applied'      => $fixed14Match,
            'exact_8_ambiguous_unchanged'          => $ambiguous8Intact,
            'all_46_hidden_demos_still_hidden'     => ($hiddenDemoCount === 46),
            'public_129_breakdown_unchanged'       => (($publicByType['Khách sạn'] ?? 0) === 108 && ($publicByType['Resort'] ?? 0) === 20 && ($publicByType['Biệt thự'] ?? 0) === 1),
            'dichvu_copy_clean_and_guards_intact'  => ($dichvuClean && $legacyDemoDvQuarantined === 9),
            'coupons_hygiene_and_no_auto_apply'    => ($demoCouponsInactive === 3 && $activeNonDemoCoupons === 9 && $autoApplyEnabledCount === 0 && $km3Clean),
            'all_9_cover_swaps_verified'           => ($coverSwapsVerified === 9),
            'zero_photo_public_hotels_resolved'    => ($zeroPhotoPublicHotels === 0 && count($placeholderCovers344345) === 2),
            'active_ks1_4_primary_rooms_intact'    => $activeRoomsIntact,
            'zero_public_cross_hotel_dup_groups'   => (count($crossHotelDupGroups) === 0),
            'zero_intra_hotel_public_room_dups'    => ($intraHotelPublicRoomDups === 0),
            'all_5_misclassified_cc_fixed'         => ($fixed5CcCount === 5 && $remainingMisclassifiedCc === 0),
            'zero_commercial_verified_images'      => ((int)$govSummary['commercial_verified'] === 0 && (int)$govSummary['da_xac_minh_thuong_mai_count'] === 0),
            'zero_room_rights_flags'               => ((int)$govSummary['room_rights_flagged_count'] === 0 && (int)$govSummary['room_rights_false_positive'] === 0),
            'zero_untracked_disk_images'           => ((int)$imageSync['untracked_disk_files_count'] === 0 && (int)$imageSync['orphan_gov_rows_count'] === 0 && (int)$imageSync['disk_sha_mismatches_count'] === 0),
            'zero_broken_db_image_paths'           => ((int)$pathCheck['broken_db_image_paths'] === 0),
            'zero_hazard_orphan_refs'              => ($hazardRefs === 0),
            'historical_11_bookings_present'       => (count($histBookings) === 11),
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

    if ((string)$pdo->query("SELECT DATABASE()")->fetchColumn() !== 'ql_datphongkhachsan') {
        throw new RuntimeException('Safety abort: runner must ONLY target ql_datphongkhachsan.');
    }

    $sqlFiles = [
        $databaseDir . DIRECTORY_SEPARATOR . 'bc175_01_category_and_copy_hygiene.sql',
        $databaseDir . DIRECTORY_SEPARATOR . 'bc175_02_image_quality_and_rights_sync.sql',
    ];

    $sqlResults = [];
    foreach ($sqlFiles as $file) {
        $sqlResults[] = boBc175ExecuteSqlFile($pdo, $file);
    }

    $imageSyncResult = boBc175SyncImageRightsTable($pdo, $webRoot);
    $pathCheckResult = boBc175VerifyAllDbImagePaths($pdo, $webRoot);
    $grantChecks     = boBc175VerifyLeastPrivilegeGrants($pdo, $projectRoot, $webRoot, $dbHost, $dbPort, $dbName);
    $snapshot        = boBc175CollectVerificationSnapshot($pdo, $imageSyncResult, $pathCheckResult);

    $totalSqlDml = 0;
    foreach ($sqlResults as $sr) {
        $totalSqlDml += (int)$sr['dml_rows_changed'];
    }
    $totalMutationsThisRun = $totalSqlDml
        + (int)$imageSyncResult['rows_inserted_this_run']
        + (int)$imageSyncResult['rows_updated_this_run'];

    $allInvariantsPassed = !in_array(false, $snapshot['invariants'], true);
    $allGrantChecksPassed = (
        $grantChecks['bookingone_app_verification']['select_khachsan_loai_hinh'] === true
        && $grantChecks['bookingone_app_verification']['select_dichvu_clean'] === true
        && $grantChecks['bookingone_app_verification']['select_quan_tri_ban_quyen'] === true
        && $grantChecks['bookingone_app_verification']['crud_rollback_ban_quyen_anh'] === true
        && $grantChecks['bookingone_app_verification']['ddl_create_denied'] === true
        && $grantChecks['bookingone_app_verification']['ddl_alter_denied'] === true
        && $grantChecks['bookingone_ai_ro_verification']['select_khachsan_loai_hinh'] === true
        && $grantChecks['bookingone_ai_ro_verification']['insert_denied'] === true
        && $grantChecks['bookingone_ai_ro_verification']['update_denied'] === true
    );

    $output = [
        'ok'                       => ($allInvariantsPassed && $allGrantChecksPassed),
        'executed_at'              => date('c'),
        'total_mutations_this_run' => $totalMutationsThisRun,
        'all_invariants_passed'    => $allInvariantsPassed,
        'all_grant_checks_passed'  => $allGrantChecksPassed,
        'sql_migrations'           => $sqlResults,
        'image_rights_sync'        => $imageSyncResult,
        'db_image_path_check'      => $pathCheckResult,
        'grant_checks'             => $grantChecks,
        'verification_snapshot'    => $snapshot,
    ];

    echo json_encode($output, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL;
    exit(($allInvariantsPassed && $allGrantChecksPassed) ? 0 : 2);
} catch (Throwable $e) {
    fwrite(STDERR, json_encode([
        'ok'    => false,
        'error' => $e->getMessage(),
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL);
    exit(1);
}

<?php
declare(strict_types=1);

/**
 * BC174 Stage 2A Idempotent Database Migration, Image Rights Sync & DB Hygiene Runner
 *
 * Strictly CLI-only.
 * Executes additive idempotent DDL/DML scripts (bc174_01..03) on ql_datphongkhachsan,
 * deterministically syncs QUAN_TRI_BAN_QUYEN_ANH from IMAGE_LICENSES.json v2.0 (0 commercial_verified),
 * drops unused passwordless pma@localhost (never touching root accounts), and verifies
 * least-privilege grants for bookingone_app (CRUD OK, DDL denied) & bookingone_ai_ro (SELECT OK, INSERT denied).
 *
 * Usage:
 *   C:\xampp\php\php.exe D:\Do_An_Tot_Nghiep\BookingOne\database\run_bc174_migrations.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo '403 Forbidden: CLI execution only.';
    exit(1);
}

date_default_timezone_set('Asia/Ho_Chi_Minh');

$dbHost = getenv('BC174_MIGRATE_DB_HOST') ?: '127.0.0.1';
$dbPort = getenv('BC174_MIGRATE_DB_PORT') ?: '3306';
$dbName = getenv('BC174_MIGRATE_DB_NAME') ?: 'ql_datphongkhachsan';
$dbUser = getenv('BC174_MIGRATE_DB_USER') ?: 'root';
$dbPass = getenv('BC174_MIGRATE_DB_PASS');
if ($dbPass === false) {
    $dbPass = '';
}

$databaseDir = __DIR__;
$projectRoot = dirname($databaseDir);
$webRoot     = $projectRoot . DIRECTORY_SEPARATOR . 'booking_khach_san';

/**
 * Split a SQL script into individual statements while respecting quotes and comments.
 *
 * @return string[]
 */
function boBc174SplitSqlStatements(string $sql): array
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
function boBc174ExecuteSqlFile(PDO $pdo, string $filePath): array
{
    if (!is_file($filePath)) {
        throw new RuntimeException('Migration file not found: ' . $filePath);
    }
    $raw = file_get_contents($filePath);
    if ($raw === false) {
        throw new RuntimeException('Cannot read migration file: ' . $filePath);
    }

    $statements = boBc174SplitSqlStatements($raw);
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

function boBc174Truncate(?string $val, int $maxLen): ?string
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
 * Deterministic, 100% idempotent seed/sync of QUAN_TRI_BAN_QUYEN_ANH from IMAGE_LICENSES.json v2.0.
 * Strictly enforces commercial_verified = 0 (never auto-promotes unverified assets).
 */
function boBc174SyncImageRightsTable(PDO $pdo, string $webRoot): array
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

    // 1. Detect file-level SHA-256 duplicates across all tracked assets
    $shaToPaths = [];
    foreach ($entries as $rel => $meta) {
        $sha = strtolower(trim((string)($meta['sha256'] ?? '')));
        if ($sha === '' || strlen($sha) !== 64) {
            $abs = $webRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
            if (is_file($abs)) {
                $sha = (string)hash_file('sha256', $abs);
            }
        }
        if ($sha !== '') {
            $shaToPaths[$sha][] = $rel;
            $entries[$rel]['_resolved_sha256'] = $sha;
        }
    }

    // 2. Detect cross-hotel public DB SHA-256 / same-path duplicates (captures all 13 public room dup groups)
    $shaToPublicHotels = [];
    $publicRoomImgs = $pdo->query("
        SELECT a.Duong_Dan_Anh, lp.Ma_Khach_San
        FROM ANH_LOAI_PHONG a
        INNER JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = a.Ma_Loai_Phong
        INNER JOIN KHACHSAN ks ON ks.Ma_Khach_San = lp.Ma_Khach_San
        WHERE ks.An_Danh_Muc_Chinh = 0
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
        WHERE ks.An_Danh_Muc_Chinh = 0
          AND a.Duong_Dan_Anh IS NOT NULL AND TRIM(a.Duong_Dan_Anh) <> ''
    ")->fetchAll(PDO::FETCH_ASSOC);

    foreach ($publicHotelImgs as $r) {
        $rel = ltrim(str_replace('\\', '/', trim((string)$r['Duong_Dan_Anh'])), '/');
        $sha = (string)($entries[$rel]['_resolved_sha256'] ?? '');
        if ($sha !== '') {
            $shaToPublicHotels[$sha][(int)$r['Ma_Khach_San']] = true;
        }
    }

    // Map IMAGE_LICENSES.json usage_scope -> QUAN_TRI_BAN_QUYEN_ANH enums (HARD GUARD: never auto commercial_verified)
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
            $nguonGoc = boBc174Truncate($nguonGoc, 500);

            $giayPhep = boBc174Truncate((string)($meta['license'] ?? ''), 255);

            $attrText = trim((string)($meta['attribution_text'] ?? ''));
            $author = trim((string)($meta['author'] ?? ''));
            $ghiChuTacGia = boBc174Truncate($attrText !== '' ? $attrText : $author, 500);

            $govNote = trim((string)($meta['governance_note'] ?? ($meta['commercial_compliance_note'] ?? '')));
            $ghiChuQuanTri = boBc174Truncate($govNote, 500);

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

    $statusBreakdown = [];
    foreach ($pdo->query("
        SELECT Trang_Thai_Ban_Quyen, COUNT(*) AS cnt
        FROM QUAN_TRI_BAN_QUYEN_ANH
        GROUP BY Trang_Thai_Ban_Quyen
        ORDER BY cnt DESC
    ")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $statusBreakdown[(string)$r['Trang_Thai_Ban_Quyen']] = (int)$r['cnt'];
    }

    $totalRows = (int)$pdo->query("SELECT COUNT(*) FROM QUAN_TRI_BAN_QUYEN_ANH")->fetchColumn();
    $commercialVerifiedRows = (int)$pdo->query("
        SELECT COUNT(*) FROM QUAN_TRI_BAN_QUYEN_ANH
        WHERE Trang_Thai_Ban_Quyen = 'commercial_verified' OR Da_Xac_Minh_Thuong_Mai = 1
    ")->fetchColumn();
    $dupFlaggedRows = (int)$pdo->query("
        SELECT COUNT(*) FROM QUAN_TRI_BAN_QUYEN_ANH
        WHERE Nhom_Trung_Sha256 IS NOT NULL
    ")->fetchColumn();
    $dupGroupCount = (int)$pdo->query("
        SELECT COUNT(DISTINCT Nhom_Trung_Sha256) FROM QUAN_TRI_BAN_QUYEN_ANH
        WHERE Nhom_Trung_Sha256 IS NOT NULL
    ")->fetchColumn();

    return [
        'license_manifest_version'      => (string)($lic['_schema_and_governance']['schema_version'] ?? 'unknown'),
        'license_manifest_sha256'       => hash_file('sha256', $licPath),
        'source_entries_total'          => count($entries),
        'rows_inserted_this_run'        => $inserted,
        'rows_updated_this_run'         => $updated,
        'rows_unchanged'                => $unchanged,
        'rows_preserved_manual'         => $preservedManual,
        'table_total_rows'              => $totalRows,
        'commercial_verified_rows'      => $commercialVerifiedRows,
        'duplicate_flagged_rows'        => $dupFlaggedRows,
        'duplicate_sha256_groups_total' => $dupGroupCount,
        'status_breakdown'              => $statusBreakdown,
    ];
}

/**
 * Least-privilege DB security hygiene:
 * - Drop unused passwordless pma@localhost cleanly (idempotent; NEVER touches root accounts!).
 * - Verify live grants and runtime CRUD/RO/DDL boundaries for bookingone_app & bookingone_ai_ro.
 */
function boBc174RunDbSecurityHygieneAndGrantChecks(PDO $rootPdo, string $projectRoot, string $webRoot, string $dbHost, string $dbPort, string $dbName): array
{
    // 1. Drop unused passwordless pma@localhost (NEVER touch root!)
    $pmaBefore = (int)$rootPdo->query("
        SELECT COUNT(*) FROM mysql.user WHERE User = 'pma' AND Host = 'localhost'
    ")->fetchColumn();
    $pmaDbPrivBefore = (int)$rootPdo->query("
        SELECT COUNT(*) FROM mysql.db WHERE User = 'pma' AND Host = 'localhost'
    ")->fetchColumn();

    $pmaDroppedThisRun = false;
    if ($pmaBefore > 0) {
        $rootPdo->exec("DROP USER IF EXISTS 'pma'@'localhost'");
        $rootPdo->exec("FLUSH PRIVILEGES");
        $pmaDroppedThisRun = true;
    }
    $pmaDbPrivAfterDrop = (int)$rootPdo->query("
        SELECT COUNT(*) FROM mysql.db WHERE User = 'pma' AND Host = 'localhost'
    ")->fetchColumn();
    if ($pmaDbPrivAfterDrop > 0) {
        $rootPdo->exec("DELETE FROM mysql.db WHERE User = 'pma' AND Host = 'localhost'");
        $rootPdo->exec("FLUSH PRIVILEGES");
        $pmaDroppedThisRun = true;
    }

    $pmaAfter = (int)$rootPdo->query("
        SELECT COUNT(*) FROM mysql.user WHERE User = 'pma' AND Host = 'localhost'
    ")->fetchColumn();
    $pmaDbPrivAfter = (int)$rootPdo->query("
        SELECT COUNT(*) FROM mysql.db WHERE User = 'pma' AND Host = 'localhost'
    ")->fetchColumn();

    $rootAccountsCount = (int)$rootPdo->query("
        SELECT COUNT(*) FROM mysql.user WHERE User = 'root'
    ")->fetchColumn();

    $nonRootAccounts = [];
    foreach ($rootPdo->query("
        SELECT User, Host, (authentication_string = '' OR authentication_string IS NULL) AS empty_pw
        FROM mysql.user
        WHERE User <> 'root'
        ORDER BY User, Host
    ")->fetchAll(PDO::FETCH_ASSOC) as $u) {
        $nonRootAccounts[] = [
            'user'     => (string)$u['User'],
            'host'     => (string)$u['Host'],
            'empty_pw' => ((int)$u['empty_pw'] === 1),
        ];
    }

    // 2. Load least-privilege credentials strictly in-memory (NEVER print/log!)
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

    // 3. Verify bookingone_app: CRUD on all new tables & columns, DDL denied!
    $appPdo = new PDO($dsn, $appUser, $appPass, $pdoOpts);
    $appChecks = [
        'account'                      => $appUser,
        'select_email_log_new_cols'    => false,
        'select_chinhsach_new_cols'    => false,
        'select_yeu_cau_doi_ngay'      => false,
        'select_khachsan_geo_cols'     => false,
        'select_quan_tri_ban_quyen'    => false,
        'select_lich_su_gia_doi_tac'   => false,
        'crud_rollback_email_log'      => false,
        'crud_rollback_yeu_cau_doi_ngay' => false,
        'crud_rollback_ban_quyen_anh'  => false,
        'crud_rollback_gia_doi_tac'    => false,
        'update_rollback_chinhsach'    => false,
        'ddl_create_denied'            => false,
        'ddl_alter_denied'             => false,
        'ddl_denied_mysql_errno'       => null,
    ];

    $appPdo->query("SELECT Ma_Email_Log, Ma_Dat_Phong, Loai_Email, Trang_Thai, So_Lan_Thu, So_Lan_Thu_Toi_Da, Thoi_Diem_Thu_Lai_Tiep, Loi_Cuoi, Payload_Json, Uu_Tien, Locked_By, Locked_At, Ngay_Tao, Ngay_Cap_Nhat FROM EMAIL_LOG LIMIT 1")->fetchAll();
    $appChecks['select_email_log_new_cols'] = true;

    $appPdo->query("SELECT Ma_Chinh_Sach, Che_Do_Doi_Ngay, Han_Xu_Ly_Doi_Ngay_Gio FROM CHINHSACH_KHACHSAN LIMIT 1")->fetchAll();
    $appChecks['select_chinhsach_new_cols'] = true;

    $appPdo->query("SELECT Ma_Yeu_Cau_Doi_Ngay, Trang_Thai, Da_Ap_Dung_Chenh_Lech FROM YEU_CAU_DOI_NGAY LIMIT 1")->fetchAll();
    $appChecks['select_yeu_cau_doi_ngay'] = true;

    $appPdo->query("SELECT Ma_Khach_San, Vi_Do, Kinh_Do, Toa_Do_Uoc_Luong, Muc_Do_Chinh_Xac_Toa_Do, Nguon_Toa_Do, Osm_Id, Ngay_Xac_Minh_Toa_Do FROM KHACHSAN WHERE Osm_Id IS NOT NULL LIMIT 1")->fetchAll();
    $appChecks['select_khachsan_geo_cols'] = true;

    $appPdo->query("SELECT Ma_Ban_Quyen, Duong_Dan_Anh, Sha256_Hash, Trang_Thai_Ban_Quyen, Nhom_Trung_Sha256 FROM QUAN_TRI_BAN_QUYEN_ANH LIMIT 1")->fetchAll();
    $appChecks['select_quan_tri_ban_quyen'] = true;

    $appPdo->query("SELECT Ma_Ban_Ghi, Ma_Khach_San, Gia_Thuc_Te_VND, Ma_Ho_So_Dong_Y FROM LICH_SU_GIA_THI_TRUONG_DOI_TAC LIMIT 1")->fetchAll();
    $appChecks['select_lich_su_gia_doi_tac'] = true;

    // CRUD probes inside explicit transactions rolled back immediately (0 committed rows!)
    $appPdo->beginTransaction();
    try {
        $probeKey = 'bc174_grant_probe_' . bin2hex(random_bytes(6));
        $st = $appPdo->prepare("
            INSERT INTO EMAIL_LOG (Ma_Dat_Phong, Loai_Email, Khoa_Chong_Trung, Email_Nhan, Tieu_De, Trang_Thai, Uu_Tien)
            VALUES (NULL, 'queue_self_test', :k, 'probe@bookingone.local', 'Grant Probe', 'queued', 90)
        ");
        $st->execute([':k' => $probeKey]);
        $id = (int)$appPdo->lastInsertId();
        $appPdo->prepare("UPDATE EMAIL_LOG SET Trang_Thai = 'processing', Locked_By = 'probe' WHERE Ma_Email_Log = :id")->execute([':id' => $id]);
        $appPdo->prepare("DELETE FROM EMAIL_LOG WHERE Ma_Email_Log = :id")->execute([':id' => $id]);
        $appChecks['crud_rollback_email_log'] = true;
    } finally {
        if ($appPdo->inTransaction()) {
            $appPdo->rollBack();
        }
    }

    $sampleDp = $appPdo->query("SELECT Ma_Dat_Phong, Ma_Khach_San, Ma_Nguoi_Dung FROM DATPHONG WHERE Ma_Nguoi_Dung IS NOT NULL LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    if ($sampleDp) {
        $appPdo->beginTransaction();
        try {
            $st = $appPdo->prepare("
                INSERT INTO YEU_CAU_DOI_NGAY (
                    Ma_Dat_Phong, Ma_Khach_San, Ma_Nguoi_Dung,
                    Ngay_Nhan_Cu, Ngay_Tra_Cu, So_Dem_Cu,
                    Ngay_Nhan_Moi, Ngay_Tra_Moi, So_Dem_Moi,
                    Snapshot_Phong_Json, Han_Xu_Ly
                ) VALUES (
                    :dp, :ks, :uid,
                    '2026-12-20', '2026-12-22', 2,
                    '2026-12-21', '2026-12-23', 2,
                    '[]', DATE_ADD(NOW(), INTERVAL 24 HOUR)
                )
            ");
            $st->execute([
                ':dp'  => (int)$sampleDp['Ma_Dat_Phong'],
                ':ks'  => (int)$sampleDp['Ma_Khach_San'],
                ':uid' => (int)$sampleDp['Ma_Nguoi_Dung'],
            ]);
            $rid = (int)$appPdo->lastInsertId();
            $appPdo->prepare("UPDATE YEU_CAU_DOI_NGAY SET Trang_Thai = 'khach_huy' WHERE Ma_Yeu_Cau_Doi_Ngay = :id")->execute([':id' => $rid]);
            $appPdo->prepare("DELETE FROM YEU_CAU_DOI_NGAY WHERE Ma_Yeu_Cau_Doi_Ngay = :id")->execute([':id' => $rid]);
            $appChecks['crud_rollback_yeu_cau_doi_ngay'] = true;
        } finally {
            if ($appPdo->inTransaction()) {
                $appPdo->rollBack();
            }
        }
    }

    $appPdo->beginTransaction();
    try {
        $probePath = 'assets/images/_bc174_grant_probe_' . bin2hex(random_bytes(6)) . '.jpg';
        $st = $appPdo->prepare("
            INSERT INTO QUAN_TRI_BAN_QUYEN_ANH (Duong_Dan_Anh, Sha256_Hash, Trang_Thai_Ban_Quyen)
            VALUES (:p, :h, 'pending_review')
        ");
        $st->execute([':p' => $probePath, ':h' => str_repeat('0', 64)]);
        $bid = (int)$appPdo->lastInsertId();
        $appPdo->prepare("UPDATE QUAN_TRI_BAN_QUYEN_ANH SET Trang_Thai_Ban_Quyen = 'rejected' WHERE Ma_Ban_Quyen = :id")->execute([':id' => $bid]);
        $appPdo->prepare("DELETE FROM QUAN_TRI_BAN_QUYEN_ANH WHERE Ma_Ban_Quyen = :id")->execute([':id' => $bid]);
        $appChecks['crud_rollback_ban_quyen_anh'] = true;
    } finally {
        if ($appPdo->inTransaction()) {
            $appPdo->rollBack();
        }
    }

    $appPdo->beginTransaction();
    try {
        $st = $appPdo->prepare("
            INSERT INTO LICH_SU_GIA_THI_TRUONG_DOI_TAC (
                Ma_Khach_San, Ma_Loai_Phong, Ma_Tinh_Thanh, Ngay_Ap_Dung, La_Cuoi_Tuan,
                Mua_Vu, Gia_Niem_Yet_VND, Gia_Thuc_Te_VND, Nguon_Du_Lieu, Ma_Ho_So_Dong_Y
            ) VALUES (1, 1, 1, '2026-12-20', 0, 'binh_thuong', 1000000.00, 1000000.00, 'partner_rate_card_consented', 'GRANT_PROBE')
        ");
        $st->execute();
        $gid = (int)$appPdo->lastInsertId();
        $appPdo->prepare("UPDATE LICH_SU_GIA_THI_TRUONG_DOI_TAC SET Trang_Thai_Xac_Minh = 'da_xac_minh' WHERE Ma_Ban_Ghi = :id")->execute([':id' => $gid]);
        $appPdo->prepare("DELETE FROM LICH_SU_GIA_THI_TRUONG_DOI_TAC WHERE Ma_Ban_Ghi = :id")->execute([':id' => $gid]);
        $appChecks['crud_rollback_gia_doi_tac'] = true;
    } finally {
        if ($appPdo->inTransaction()) {
            $appPdo->rollBack();
        }
    }

    $appPdo->beginTransaction();
    try {
        $appPdo->exec("UPDATE CHINHSACH_KHACHSAN SET Han_Xu_Ly_Doi_Ngay_Gio = 24 WHERE Ma_Khach_San = 1");
        $appChecks['update_rollback_chinhsach'] = true;
    } finally {
        if ($appPdo->inTransaction()) {
            $appPdo->rollBack();
        }
    }

    // Verify DDL DENIED for bookingone_app
    try {
        $appPdo->exec("CREATE TABLE _bc174_ddl_denied_probe (id INT)");
        $appChecks['ddl_create_denied'] = false;
    } catch (PDOException $e) {
        $errno = (int)($e->errorInfo[1] ?? 0);
        $appChecks['ddl_create_denied'] = ($errno === 1142);
        $appChecks['ddl_denied_mysql_errno'] = $errno;
    }

    try {
        $appPdo->exec("ALTER TABLE YEU_CAU_DOI_NGAY COMMENT = 'ddl_probe'");
        $appChecks['ddl_alter_denied'] = false;
    } catch (PDOException $e) {
        $errno = (int)($e->errorInfo[1] ?? 0);
        $appChecks['ddl_alter_denied'] = ($errno === 1142);
    }

    $appPdo = null;

    // 4. Verify bookingone_ai_ro: SELECT on KHACHSAN new geo cols & new tables OK, INSERT denied!
    $aiPdo = new PDO($dsn, $aiUser, $aiPass, $pdoOpts);
    $aiChecks = [
        'account'                      => $aiUser,
        'select_khachsan_new_geo_cols' => false,
        'verified_osm_rows_visible'    => 0,
        'select_gia_doi_tac_count'     => null,
        'select_ban_quyen_anh_count'   => null,
        'insert_denied'                => false,
        'insert_denied_mysql_errno'    => null,
        'update_denied'                => false,
    ];

    $geoSample = $aiPdo->query("
        SELECT Ma_Khach_San, Vi_Do, Kinh_Do, Toa_Do_Uoc_Luong, Muc_Do_Chinh_Xac_Toa_Do,
               Nguon_Toa_Do, Osm_Id, Ngay_Xac_Minh_Toa_Do
        FROM KHACHSAN
        WHERE Osm_Id IS NOT NULL
    ")->fetchAll(PDO::FETCH_ASSOC);
    $aiChecks['select_khachsan_new_geo_cols'] = (count($geoSample) === 33);
    $aiChecks['verified_osm_rows_visible'] = count($geoSample);
    $aiChecks['select_gia_doi_tac_count'] = (int)$aiPdo->query("SELECT COUNT(*) FROM LICH_SU_GIA_THI_TRUONG_DOI_TAC")->fetchColumn();
    $aiChecks['select_ban_quyen_anh_count'] = (int)$aiPdo->query("SELECT COUNT(*) FROM QUAN_TRI_BAN_QUYEN_ANH")->fetchColumn();

    try {
        $aiPdo->exec("
            INSERT INTO LICH_SU_GIA_THI_TRUONG_DOI_TAC (
                Ma_Khach_San, Ma_Tinh_Thanh, Ngay_Ap_Dung, La_Cuoi_Tuan,
                Mua_Vu, Gia_Niem_Yet_VND, Gia_Thuc_Te_VND, Nguon_Du_Lieu, Ma_Ho_So_Dong_Y
            ) VALUES (1, 1, '2026-12-20', 0, 'binh_thuong', 1000000.00, 1000000.00, 'partner_rate_card_consented', 'RO_PROBE')
        ");
        $aiChecks['insert_denied'] = false;
    } catch (PDOException $e) {
        $errno = (int)($e->errorInfo[1] ?? 0);
        $aiChecks['insert_denied'] = ($errno === 1142);
        $aiChecks['insert_denied_mysql_errno'] = $errno;
    }

    try {
        $aiPdo->exec("UPDATE KHACHSAN SET Nguon_Toa_Do = 'ro_probe' WHERE Ma_Khach_San = 281");
        $aiChecks['update_denied'] = false;
    } catch (PDOException $e) {
        $errno = (int)($e->errorInfo[1] ?? 0);
        $aiChecks['update_denied'] = ($errno === 1142);
    }

    $aiPdo = null;

    // 5. Inspect sanitized SHOW GRANTS (strip any IDENTIFIED BY PASSWORD hash!)
    $sanitizeGrants = static function (PDO $pdo, string $u, string $h): array {
        $out = [];
        foreach ($pdo->query("SHOW GRANTS FOR '{$u}'@'{$h}'")->fetchAll(PDO::FETCH_NUM) as $g) {
            $line = preg_replace('/IDENTIFIED BY PASSWORD\s+\'[^\']*\'/i', 'IDENTIFIED BY PASSWORD [REDACTED]', (string)$g[0]);
            $out[] = (string)$line;
        }
        return $out;
    };

    return [
        'pma_account_hygiene' => [
            'pma_existed_before'       => ($pmaBefore > 0 || $pmaDbPrivBefore > 0),
            'pma_dropped_this_run'     => $pmaDroppedThisRun,
            'pma_exists_after'         => ($pmaAfter > 0),
            'pma_db_priv_rows_after'   => $pmaDbPrivAfter,
            'root_accounts_intact'     => ($rootAccountsCount >= 1),
            'root_accounts_count'      => $rootAccountsCount,
            'non_root_accounts'        => $nonRootAccounts,
        ],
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
 * Collect complete post-migration schema, data-hygiene & invariant telemetry (0 PII/secrets).
 */
function boBc174CollectSchemaSnapshot(PDO $pdo): array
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

    // EMAIL_LOG audit
    $emailCols = $pdo->query("
        SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT
        FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'email_log'
        ORDER BY ORDINAL_POSITION
    ")->fetchAll(PDO::FETCH_ASSOC);

    $emailIndexes = $pdo->query("
        SELECT INDEX_NAME, NON_UNIQUE, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) AS cols
        FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'email_log'
        GROUP BY INDEX_NAME, NON_UNIQUE
        ORDER BY INDEX_NAME
    ")->fetchAll(PDO::FETCH_ASSOC);

    $emailFk = $pdo->query("
        SELECT rc.CONSTRAINT_NAME, rc.DELETE_RULE, kcu.COLUMN_NAME, kcu.REFERENCED_TABLE_NAME, kcu.REFERENCED_COLUMN_NAME
        FROM information_schema.REFERENTIAL_CONSTRAINTS rc
        INNER JOIN information_schema.KEY_COLUMN_USAGE kcu
            ON kcu.CONSTRAINT_SCHEMA = rc.CONSTRAINT_SCHEMA
           AND kcu.CONSTRAINT_NAME = rc.CONSTRAINT_NAME
           AND kcu.TABLE_NAME = rc.TABLE_NAME
        WHERE rc.CONSTRAINT_SCHEMA = DATABASE() AND LOWER(rc.TABLE_NAME) = 'email_log'
    ")->fetchAll(PDO::FETCH_ASSOC);

    $emailCountsByStatus = [];
    foreach ($pdo->query("SELECT Trang_Thai, COUNT(*) AS cnt FROM EMAIL_LOG GROUP BY Trang_Thai")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $emailCountsByStatus[(string)$r['Trang_Thai']] = (int)$r['cnt'];
    }

    // YEU_CAU_DOI_NGAY audit
    $ycdnCols = $pdo->query("
        SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT
        FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'yeu_cau_doi_ngay'
        ORDER BY ORDINAL_POSITION
    ")->fetchAll(PDO::FETCH_ASSOC);

    $ycdnFks = $pdo->query("
        SELECT rc.CONSTRAINT_NAME, rc.DELETE_RULE, kcu.COLUMN_NAME, kcu.REFERENCED_TABLE_NAME, kcu.REFERENCED_COLUMN_NAME
        FROM information_schema.REFERENTIAL_CONSTRAINTS rc
        INNER JOIN information_schema.KEY_COLUMN_USAGE kcu
            ON kcu.CONSTRAINT_SCHEMA = rc.CONSTRAINT_SCHEMA
           AND kcu.CONSTRAINT_NAME = rc.CONSTRAINT_NAME
           AND kcu.TABLE_NAME = rc.TABLE_NAME
        WHERE rc.CONSTRAINT_SCHEMA = DATABASE() AND LOWER(rc.TABLE_NAME) = 'yeu_cau_doi_ngay'
        ORDER BY rc.CONSTRAINT_NAME
    ")->fetchAll(PDO::FETCH_ASSOC);

    $ycdnIndexes = $pdo->query("
        SELECT INDEX_NAME, NON_UNIQUE, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) AS cols
        FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'yeu_cau_doi_ngay'
        GROUP BY INDEX_NAME, NON_UNIQUE
        ORDER BY INDEX_NAME
    ")->fetchAll(PDO::FETCH_ASSOC);

    // CHINHSACH_KHACHSAN policy audit
    $policyTop4 = $pdo->query("
        SELECT Ma_Khach_San, Che_Do_Doi_Ngay, Han_Xu_Ly_Doi_Ngay_Gio
        FROM CHINHSACH_KHACHSAN
        WHERE Ma_Khach_San IN (1,2,3,4)
        ORDER BY Ma_Khach_San ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    // KHACHSAN geo audit
    $geoBreakdown = $pdo->query("
        SELECT Toa_Do_Uoc_Luong, Muc_Do_Chinh_Xac_Toa_Do, Nguon_Toa_Do, COUNT(*) AS cnt
        FROM KHACHSAN
        GROUP BY Toa_Do_Uoc_Luong, Muc_Do_Chinh_Xac_Toa_Do, Nguon_Toa_Do
        ORDER BY Toa_Do_Uoc_Luong DESC, Muc_Do_Chinh_Xac_Toa_Do ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    $verifiedOsmRows = $pdo->query("
        SELECT Ma_Khach_San, Vi_Do, Kinh_Do, Toa_Do_Uoc_Luong, Muc_Do_Chinh_Xac_Toa_Do, Nguon_Toa_Do, Osm_Id
        FROM KHACHSAN
        WHERE Osm_Id IS NOT NULL
        ORDER BY Ma_Khach_San ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    $stillEstimatedIds = array_map('intval', $pdo->query("
        SELECT Ma_Khach_San FROM KHACHSAN WHERE Toa_Do_Uoc_Luong = 1 ORDER BY Ma_Khach_San ASC
    ")->fetchAll(PDO::FETCH_COLUMN));

    $expectedSafe33 = [
        227,228,229,230,231,232,235,238,240,241,242,243,247,248,250,252,254,
        258,261,262,263,267,269,271,273,274,275,278,279,280,281,282,284,
    ];
    $expectedKeep21 = [
        233,234,236,237,244,245,246,249,255,256,257,259,260,264,265,266,268,270,272,276,283,
    ];
    $actualVerifiedIds = array_map(static fn(array $r): int => (int)$r['Ma_Khach_San'], $verifiedOsmRows);
    $uniqueOsmIds = count(array_unique(array_column($verifiedOsmRows, 'Osm_Id')));

    // Image governance & IMG-GOV-P1-01/P1-02 audit
    $qtbqaCols = $pdo->query("
        SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT
        FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'quan_tri_ban_quyen_anh'
        ORDER BY ORDINAL_POSITION
    ")->fetchAll(PDO::FETCH_ASSOC);

    $fpRoomFlagsRemaining = (int)$pdo->query("SELECT COUNT(*) FROM LOAI_PHONG WHERE Xac_Nhan_Quyen_Hinh_Anh = 1")->fetchColumn();
    $dupRoomMissingMoTa = (int)$pdo->query("
        SELECT COUNT(*) FROM ANH_LOAI_PHONG
        WHERE Ma_Anh IN (290,345,868,870,871,875,879,886,887,894,896,900,904,905,907,908,910,912,914,915,922,924,926)
          AND (Mo_Ta IS NULL OR TRIM(Mo_Ta) = '')
    ")->fetchColumn();
    $dupRoomTaggedMoTa = (int)$pdo->query("
        SELECT COUNT(*) FROM ANH_LOAI_PHONG
        WHERE Ma_Anh IN (290,345,868,870,871,875,879,886,887,894,896,900,904,905,907,908,910,912,914,915,922,924,926)
          AND Mo_Ta IS NOT NULL AND TRIM(Mo_Ta) <> ''
    ")->fetchColumn();

    // ML partner staging table audit
    $mlCols = $pdo->query("
        SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT
        FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'lich_su_gia_thi_truong_doi_tac'
        ORDER BY ORDINAL_POSITION
    ")->fetchAll(PDO::FETCH_ASSOC);

    $mlRows = (int)$pdo->query("SELECT COUNT(*) FROM LICH_SU_GIA_THI_TRUONG_DOI_TAC")->fetchColumn();
    $ycdnRows = (int)$pdo->query("SELECT COUNT(*) FROM YEU_CAU_DOI_NGAY")->fetchColumn();
    $qtbqaRows = (int)$pdo->query("SELECT COUNT(*) FROM QUAN_TRI_BAN_QUYEN_ANH")->fetchColumn();
    $qtbqaCommercial = (int)$pdo->query("
        SELECT COUNT(*) FROM QUAN_TRI_BAN_QUYEN_ANH
        WHERE Trang_Thai_Ban_Quyen = 'commercial_verified' OR Da_Xac_Minh_Thuong_Mai = 1
    ")->fetchColumn();

    // Historical bookings non-PII integrity fingerprint (#1..#5, #655, #665, #693, #694)
    $histBookings = $pdo->query("
        SELECT Ma_Dat_Phong, Ma_Don_Dat_Phong, Ma_Khach_San, Ngay_Nhan_Phong, Ngay_Tra_Phong,
               So_Dem, Tam_Tinh, So_Tien_Giam, Thue_Phi, Tong_Tien,
               Trang_Thai_Dat_Phong, Trang_Thai_Thanh_Toan
        FROM DATPHONG
        WHERE Ma_Dat_Phong IN (1,2,3,4,5,655,665,693,694)
        ORDER BY Ma_Dat_Phong ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    return [
        'mariadb_version'        => (string)$pdo->query("SELECT VERSION()")->fetchColumn(),
        'database_name'          => (string)$pdo->query("SELECT DATABASE()")->fetchColumn(),
        'base_tables_count'      => $tableCounts['BASE TABLE'] ?? 0,
        'views_count'            => $tableCounts['VIEW'] ?? 0,
        'total_tables_and_views' => ($tableCounts['BASE TABLE'] ?? 0) + ($tableCounts['VIEW'] ?? 0),
        'foreign_keys_count'     => $fkCount,
        'indexes_count'          => $idxCount,
        'email_log' => [
            'column_count'      => count($emailCols),
            'columns'           => $emailCols,
            'indexes'           => $emailIndexes,
            'foreign_keys'      => $emailFk,
            'counts_by_status'  => $emailCountsByStatus,
            'total_rows'        => array_sum($emailCountsByStatus),
        ],
        'reschedule_approval' => [
            'chinhsach_hotels_1_to_4' => $policyTop4,
            'yeu_cau_doi_ngay_columns_count' => count($ycdnCols),
            'yeu_cau_doi_ngay_columns'       => $ycdnCols,
            'yeu_cau_doi_ngay_foreign_keys'  => $ycdnFks,
            'yeu_cau_doi_ngay_indexes'       => $ycdnIndexes,
            'yeu_cau_doi_ngay_row_count'     => $ycdnRows,
        ],
        'geo_coordinates' => [
            'precision_breakdown'      => $geoBreakdown,
            'verified_osm_count'       => count($verifiedOsmRows),
            'verified_unique_osm_ids'  => $uniqueOsmIds,
            'verified_osm_hotel_ids'   => $actualVerifiedIds,
            'remaining_estimated_count'=> count($stillEstimatedIds),
            'remaining_estimated_ids'  => $stillEstimatedIds,
        ],
        'image_rights_and_hygiene' => [
            'quan_tri_ban_quyen_anh_columns_count' => count($qtbqaCols),
            'quan_tri_ban_quyen_anh_columns'       => $qtbqaCols,
            'quan_tri_ban_quyen_anh_row_count'     => $qtbqaRows,
            'commercial_verified_count'            => $qtbqaCommercial,
            'loai_phong_xac_nhan_quyen_hinh_anh_1_remaining' => $fpRoomFlagsRemaining,
            'duplicate_groups_covered'             => 13,
            'anh_loai_phong_dup_ref_rows_tagged'   => $dupRoomTaggedMoTa,
            'anh_loai_phong_dup_ref_rows_missing'  => $dupRoomMissingMoTa,
        ],
        'ml_partner_staging' => [
            'table'         => 'LICH_SU_GIA_THI_TRUONG_DOI_TAC',
            'columns_count' => count($mlCols),
            'columns'       => $mlCols,
            'row_count'     => $mlRows,
        ],
        'historical_bookings_integrity' => [
            'count'  => count($histBookings),
            'sha256' => hash('sha256', (string)json_encode($histBookings, JSON_UNESCAPED_UNICODE)),
        ],
        'invariants' => [
            'sole_db_ql_datphongkhachsan'        => ((string)$pdo->query("SELECT DATABASE()")->fetchColumn() === 'ql_datphongkhachsan'),
            'email_log_33_historical_sent_intact'=> (($emailCountsByStatus['sent'] ?? 0) === 33 && array_sum($emailCountsByStatus) === 33),
            'email_log_fk_cascade_preserved'     => (count($emailFk) === 1 && ($emailFk[0]['DELETE_RULE'] ?? '') === 'CASCADE'),
            'yeu_cau_doi_ngay_37_cols_4_fks'     => (count($ycdnCols) === 37 && count($ycdnFks) === 4 && $ycdnRows === 0),
            'exact_33_osm_verified_matches_spec' => ($actualVerifiedIds === $expectedSafe33 && $uniqueOsmIds === 33),
            'exact_21_estimated_kept_spec'       => ($stillEstimatedIds === $expectedKeep21),
            'zero_commercial_verified_images'    => ($qtbqaRows === 1534 && $qtbqaCommercial === 0),
            'zero_false_positive_room_img_flags' => ($fpRoomFlagsRemaining === 0),
            'zero_missing_mo_ta_on_13_dup_groups'=> ($dupRoomMissingMoTa === 0 && $dupRoomTaggedMoTa === 23),
            'ml_staging_table_strictly_empty'    => ($mlRows === 0),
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
        $databaseDir . DIRECTORY_SEPARATOR . 'bc174_01_email_queue.sql',
        $databaseDir . DIRECTORY_SEPARATOR . 'bc174_02_reschedule_approval.sql',
        $databaseDir . DIRECTORY_SEPARATOR . 'bc174_03_geo_image_ml_schema.sql',
    ];

    $sqlResults = [];
    foreach ($sqlFiles as $file) {
        $sqlResults[] = boBc174ExecuteSqlFile($pdo, $file);
    }

    $imageSyncResult = boBc174SyncImageRightsTable($pdo, $webRoot);
    $securityHygieneResult = boBc174RunDbSecurityHygieneAndGrantChecks($pdo, $projectRoot, $webRoot, $dbHost, $dbPort, $dbName);
    $snapshot = boBc174CollectSchemaSnapshot($pdo);

    $totalSqlDml = 0;
    foreach ($sqlResults as $sr) {
        $totalSqlDml += (int)$sr['dml_rows_changed'];
    }
    $totalMutationsThisRun = $totalSqlDml
        + (int)$imageSyncResult['rows_inserted_this_run']
        + (int)$imageSyncResult['rows_updated_this_run']
        + (!empty($securityHygieneResult['pma_account_hygiene']['pma_dropped_this_run']) ? 1 : 0);

    $allInvariantsPassed = !in_array(false, $snapshot['invariants'], true);
    $allGrantChecksPassed = (
        $securityHygieneResult['pma_account_hygiene']['pma_exists_after'] === false
        && $securityHygieneResult['pma_account_hygiene']['root_accounts_intact'] === true
        && $securityHygieneResult['bookingone_app_verification']['select_email_log_new_cols'] === true
        && $securityHygieneResult['bookingone_app_verification']['select_chinhsach_new_cols'] === true
        && $securityHygieneResult['bookingone_app_verification']['select_yeu_cau_doi_ngay'] === true
        && $securityHygieneResult['bookingone_app_verification']['select_khachsan_geo_cols'] === true
        && $securityHygieneResult['bookingone_app_verification']['select_quan_tri_ban_quyen'] === true
        && $securityHygieneResult['bookingone_app_verification']['select_lich_su_gia_doi_tac'] === true
        && $securityHygieneResult['bookingone_app_verification']['crud_rollback_email_log'] === true
        && $securityHygieneResult['bookingone_app_verification']['crud_rollback_yeu_cau_doi_ngay'] === true
        && $securityHygieneResult['bookingone_app_verification']['crud_rollback_ban_quyen_anh'] === true
        && $securityHygieneResult['bookingone_app_verification']['crud_rollback_gia_doi_tac'] === true
        && $securityHygieneResult['bookingone_app_verification']['update_rollback_chinhsach'] === true
        && $securityHygieneResult['bookingone_app_verification']['ddl_create_denied'] === true
        && $securityHygieneResult['bookingone_app_verification']['ddl_alter_denied'] === true
        && $securityHygieneResult['bookingone_ai_ro_verification']['select_khachsan_new_geo_cols'] === true
        && $securityHygieneResult['bookingone_ai_ro_verification']['insert_denied'] === true
        && $securityHygieneResult['bookingone_ai_ro_verification']['update_denied'] === true
    );

    $output = [
        'ok'                       => ($allInvariantsPassed && $allGrantChecksPassed),
        'executed_at'              => date('c'),
        'total_mutations_this_run' => $totalMutationsThisRun,
        'all_invariants_passed'    => $allInvariantsPassed,
        'all_grant_checks_passed'  => $allGrantChecksPassed,
        'sql_migrations'           => $sqlResults,
        'image_rights_sync'        => $imageSyncResult,
        'db_security_hygiene'      => $securityHygieneResult,
        'schema_snapshot'          => $snapshot,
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

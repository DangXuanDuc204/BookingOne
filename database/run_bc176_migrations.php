<?php
declare(strict_types=1);

/**
 * BC176 Stage 2A-1 Idempotent Database Migration, Room/Bed Normalization,
 * 41 Verified Landmarks & 167 Verified 6-Region Hotel Catalog Runner
 *
 * Strictly CLI-only. Sole DB: `ql_datphongkhachsan` (127.0.0.1:3306).
 *
 * Responsibilities:
 *  1. Capture baseline pre-migration DB metrics (tables, views, FKs, indexes, counts).
 *  2. Execute SQL migrations:
 *       - database/bc176_01_room_bed_occupancy_schema.sql
 *       - database/bc176_02_landmarks_and_6region_hotels.sql
 *       - database/bc176_03_image_governance_v22_schema.sql
 *  3. Deterministically backfill all 557 existing LOAI_PHONG rows into loai_phong_giuong:
 *       - Apply 35 deterministic audit fixes (incl. #3/#6 +1 sofa_bed, 31 Triple, #499/#500)
 *       - Add flexible Nhom_Cau_Hinh=2 ('2 Giường đơn') on internal room #2
 *       - Flag 94 rows as Trang_Thai_Mo_Ban='cho_xac_minh', Nguon_Xac_Minh_Du_Lieu='legacy_unverified'
 *         (preserving 3 bedroom-only rows #563/#582/#585 with 0 fabricated bed rows and #575 partial)
 *       - Backfill 130 hidden demo rows structurally only (An_Danh_Muc_Chinh=1 untouched)
 *       - Keep LOAI_PHONG.Loai_Giuong deterministically synced with loai_phong_giuong
 *  4. Insert 6 controlled `qa_scenario` room types strictly on internal hotels #1..#4
 *     + rolling future PHONG_TON & GIA_PHONG (2026-12-07..2027-12-06) + LOAI_PHONG_TIENNGHI.
 *  5. Deterministically ingest all 167 verified 6-region hotels from Wave 1 JSON files
 *     (79 South + 88 North/Central) as `Trang_Thai='reference'`, `An_Danh_Muc_Chinh=0`,
 *     `Toa_Do_Uoc_Luong=0`, `Ma_Doi_Tac=NULL`, `So_Sao=stars_verified|NULL` (ZERO fake
 *     stars, prices, reviews, rooms, inventory, or contracts) with 4-way deduplication
 *     + verified OSM amenities ONLY into KHACHSAN_TIENNGHI.
 *  6. Verify all safety invariants & least-privilege grants (bookingone_app & bookingone_ai_ro).
 *  7. Write:
 *       - evidence/bc176/03_hotel_expansion/HOTEL_EXPANSION_SOURCE_MANIFEST_BC176.json
 *       - evidence/bc176/02_room_bed_audit/MIGRATION_EXECUTION_PROOF_BC176.json
 *
 * Usage:
 *   C:\xampp\php\php.exe D:\Do_An_Tot_Nghiep\BookingOne\database\run_bc176_migrations.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo '403 Forbidden: CLI execution only.';
    exit(1);
}

date_default_timezone_set('Asia/Ho_Chi_Minh');

$dbHost = getenv('BC176_MIGRATE_DB_HOST') ?: '127.0.0.1';
$dbPort = getenv('BC176_MIGRATE_DB_PORT') ?: '3306';
$dbName = getenv('BC176_MIGRATE_DB_NAME') ?: 'ql_datphongkhachsan';
$dbUser = getenv('BC176_MIGRATE_DB_USER') ?: 'root';
$dbPass = getenv('BC176_MIGRATE_DB_PASS');
if ($dbPass === false) {
    $dbPass = '';
}

$databaseDir = __DIR__;
$projectRoot = dirname($databaseDir);
$evidenceDir = $projectRoot . DIRECTORY_SEPARATOR . 'evidence' . DIRECTORY_SEPARATOR . 'bc176';

// ============================================================================
// SECTION 1: Helper Utilities (SQL Splitter, UTF-8 ASCII Normalizer, Slugger)
// ============================================================================

/**
 * Split a SQL script into individual statements while respecting quotes & comments.
 *
 * @return string[]
 */
function boBc176SplitSqlStatements(string $sql): array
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
function boBc176ExecuteSqlFile(PDO $pdo, string $filePath): array
{
    if (!is_file($filePath)) {
        throw new RuntimeException('Migration file not found: ' . $filePath);
    }
    $raw = file_get_contents($filePath);
    if ($raw === false) {
        throw new RuntimeException('Cannot read migration file: ' . $filePath);
    }

    $statements = boBc176SplitSqlStatements($raw);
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

function boBc176StripVietnamese(string $text): string
{
    $map = [
        'à'=>'a','á'=>'a','ạ'=>'a','ả'=>'a','ã'=>'a','â'=>'a','ầ'=>'a','ấ'=>'a','ậ'=>'a','ẩ'=>'a','ẫ'=>'a','ă'=>'a','ằ'=>'a','ắ'=>'a','ặ'=>'a','ẳ'=>'a','ẵ'=>'a',
        'è'=>'e','é'=>'e','ẹ'=>'e','ẻ'=>'e','ẽ'=>'e','ê'=>'e','ề'=>'e','ế'=>'e','ệ'=>'e','ể'=>'e','ễ'=>'e',
        'ì'=>'i','í'=>'i','ị'=>'i','ỉ'=>'i','ĩ'=>'i',
        'ò'=>'o','ó'=>'o','ọ'=>'o','ỏ'=>'o','õ'=>'o','ô'=>'o','ồ'=>'o','ố'=>'o','ộ'=>'o','ổ'=>'o','ỗ'=>'o','ơ'=>'o','ờ'=>'o','ớ'=>'o','ợ'=>'o','ở'=>'o','ỡ'=>'o',
        'ù'=>'u','ú'=>'u','ụ'=>'u','ủ'=>'u','ũ'=>'u','ư'=>'u','ừ'=>'u','ứ'=>'u','ự'=>'u','ử'=>'u','ữ'=>'u',
        'ỳ'=>'y','ý'=>'y','ỵ'=>'y','ỷ'=>'y','ỹ'=>'y','đ'=>'d',
        'À'=>'A','Á'=>'A','Ạ'=>'A','Ả'=>'A','Ã'=>'A','Â'=>'A','Ầ'=>'A','Ấ'=>'A','Ậ'=>'A','Ẩ'=>'A','Ẫ'=>'A','Ă'=>'A','Ằ'=>'A','Ắ'=>'A','Ặ'=>'A','Ẳ'=>'A','Ẵ'=>'A',
        'È'=>'E','É'=>'E','Ẹ'=>'E','Ẻ'=>'E','Ẽ'=>'E','Ê'=>'E','Ề'=>'E','Ế'=>'E','Ệ'=>'E','Ể'=>'E','Ễ'=>'E',
        'Ì'=>'I','Í'=>'I','Ị'=>'I','Ỉ'=>'I','Ĩ'=>'I',
        'Ò'=>'O','Ó'=>'O','Ọ'=>'O','Ỏ'=>'O','Õ'=>'O','Ô'=>'O','Ồ'=>'O','Ố'=>'O','Ộ'=>'O','Ổ'=>'O','Ỗ'=>'O','Ơ'=>'O','Ờ'=>'O','Ớ'=>'O','Ợ'=>'O','Ở'=>'O','Ỡ'=>'O',
        'Ù'=>'U','Ú'=>'U','Ụ'=>'U','Ủ'=>'U','ũ'=>'U','Ư'=>'U','Ừ'=>'U','Ứ'=>'U','Ự'=>'U','Ử'=>'U','Ữ'=>'U',
        'Ỳ'=>'Y','Ý'=>'Y','Ỵ'=>'Y','Ỷ'=>'Y','Ỹ'=>'Y','Đ'=>'D',
        'ë'=>'e','ï'=>'i','ö'=>'o','ü'=>'u','é'=>'e','è'=>'e','ê'=>'e','ç'=>'c','ñ'=>'n','ô'=>'o','î'=>'i','û'=>'u','â'=>'a','à'=>'a','á'=>'a',
        'Ë'=>'E','Ï'=>'I','Ö'=>'O','Ü'=>'U','Ç'=>'C','Ñ'=>'N',
    ];
    return strtr($text, $map);
}

function boBc176Slugify(string $text, int $maxLen = 180): string
{
    $ascii = boBc176StripVietnamese($text);
    $ascii = strtolower($ascii);
    $slug = trim((string)preg_replace('/[^a-z0-9]+/', '-', $ascii), '-');
    if ($slug === '') {
        $slug = 'item-' . substr(md5($text), 0, 8);
    }
    if (strlen($slug) > $maxLen) {
        $slug = rtrim(substr($slug, 0, $maxLen), '-');
    }
    return $slug;
}

function boBc176NormKey(string $text): string
{
    $ascii = strtolower(boBc176StripVietnamese($text));
    return trim((string)preg_replace('/\s+/', ' ', (string)preg_replace('/[^a-z0-9\s]+/', ' ', $ascii)));
}

function boBc176Truncate(?string $val, int $maxLen): ?string
{
    if ($val === null) {
        return null;
    }
    $t = trim($val);
    if ($t === '') {
        return null;
    }
    if (function_exists('mb_substr')) {
        return mb_substr($t, 0, $maxLen, 'UTF-8');
    }
    return substr($t, 0, $maxLen);
}

// ============================================================================
// SECTION 2: DB Snapshot Collector
// ============================================================================

function boBc176TableExists(PDO $pdo, string $tableLower): bool
{
    $st = $pdo->prepare(
        "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = :t"
    );
    $st->execute([':t' => strtolower($tableLower)]);
    return (int)$st->fetchColumn() > 0;
}

function boBc176ColumnExists(PDO $pdo, string $tableLower, string $colLower): bool
{
    $st = $pdo->prepare(
        "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = :t AND LOWER(COLUMN_NAME) = :c"
    );
    $st->execute([':t' => strtolower($tableLower), ':c' => strtolower($colLower)]);
    return (int)$st->fetchColumn() > 0;
}

function boBc176CaptureDbSnapshot(PDO $pdo): array
{
    $baseTables = (int)$pdo->query(
        "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'"
    )->fetchColumn();
    $views = (int)$pdo->query(
        "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'VIEW'"
    )->fetchColumn();
    $fks = (int)$pdo->query(
        "SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND CONSTRAINT_TYPE = 'FOREIGN KEY'"
    )->fetchColumn();
    $indexes = (int)$pdo->query(
        "SELECT COUNT(DISTINCT CONCAT(LOWER(TABLE_NAME), '.', LOWER(INDEX_NAME))) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE()"
    )->fetchColumn();

    $ksByStatus = [];
    foreach ($pdo->query(
        "SELECT Trang_Thai, An_Danh_Muc_Chinh, Toa_Do_Uoc_Luong, COUNT(*) AS cnt
         FROM KHACHSAN
         GROUP BY Trang_Thai, An_Danh_Muc_Chinh, Toa_Do_Uoc_Luong
         ORDER BY Trang_Thai, An_Danh_Muc_Chinh, Toa_Do_Uoc_Luong"
    )->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $k = sprintf('%s|hidden=%d|est=%d', $r['Trang_Thai'], (int)$r['An_Danh_Muc_Chinh'], (int)$r['Toa_Do_Uoc_Luong']);
        $ksByStatus[$k] = (int)$r['cnt'];
    }

    $ksByTypePublic = [];
    foreach ($pdo->query(
        "SELECT Loai_Hinh, COUNT(*) AS cnt
         FROM KHACHSAN
         WHERE Trang_Thai IN ('active','reference') AND An_Danh_Muc_Chinh = 0
         GROUP BY Loai_Hinh
         ORDER BY cnt DESC, Loai_Hinh ASC"
    )->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $ksByTypePublic[(string)$r['Loai_Hinh']] = (int)$r['cnt'];
    }

    $ksBy6RegionsPublic = [];
    foreach ($pdo->query(
        "SELECT tt.Ten_Tinh_Thanh, COUNT(*) AS cnt
         FROM KHACHSAN k
         JOIN TINH_THANH tt ON tt.Ma_Tinh_Thanh = k.Ma_Tinh_Thanh
         WHERE k.Trang_Thai IN ('active','reference') AND k.An_Danh_Muc_Chinh = 0
           AND tt.Ten_Tinh_Thanh IN ('TP. Hồ Chí Minh','Bình Dương','Vũng Tàu','Hà Nội','Đà Lạt','Đà Nẵng')
         GROUP BY tt.Ten_Tinh_Thanh
         ORDER BY tt.Ten_Tinh_Thanh"
    )->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $ksBy6RegionsPublic[(string)$r['Ten_Tinh_Thanh']] = (int)$r['cnt'];
    }

    $ks236 = $pdo->query(
        "SELECT Ma_Khach_San, Ten_Khach_San, Vi_Do, Kinh_Do, Toa_Do_Uoc_Luong, Muc_Do_Chinh_Xac_Toa_Do, Osm_Id
         FROM KHACHSAN WHERE Ma_Khach_San = 236"
    )->fetch(PDO::FETCH_ASSOC);

    $snap = [
        'base_tables'                      => $baseTables,
        'views'                            => $views,
        'total_tables_and_views'           => $baseTables + $views,
        'foreign_keys'                     => $fks,
        'unique_indexes'                   => $indexes,
        'tinh_thanh_count'                 => (int)$pdo->query("SELECT COUNT(*) FROM TINH_THANH")->fetchColumn(),
        'khachsan_total'                   => (int)$pdo->query("SELECT COUNT(*) FROM KHACHSAN")->fetchColumn(),
        'khachsan_public_total'            => (int)$pdo->query("SELECT COUNT(*) FROM KHACHSAN WHERE Trang_Thai IN ('active','reference') AND An_Danh_Muc_Chinh = 0")->fetchColumn(),
        'khachsan_public_active'           => (int)$pdo->query("SELECT COUNT(*) FROM KHACHSAN WHERE Trang_Thai = 'active' AND An_Danh_Muc_Chinh = 0")->fetchColumn(),
        'khachsan_public_reference'        => (int)$pdo->query("SELECT COUNT(*) FROM KHACHSAN WHERE Trang_Thai = 'reference' AND An_Danh_Muc_Chinh = 0")->fetchColumn(),
        'khachsan_hidden_active_demo'      => (int)$pdo->query("SELECT COUNT(*) FROM KHACHSAN WHERE Trang_Thai = 'active' AND An_Danh_Muc_Chinh = 1")->fetchColumn(),
        'khachsan_public_estimated_coords' => (int)$pdo->query("SELECT COUNT(*) FROM KHACHSAN WHERE Trang_Thai IN ('active','reference') AND An_Danh_Muc_Chinh = 0 AND Toa_Do_Uoc_Luong = 1")->fetchColumn(),
        'khachsan_status_breakdown'        => $ksByStatus,
        'khachsan_public_by_loai_hinh'     => $ksByTypePublic,
        'khachsan_public_by_6_regions'     => $ksBy6RegionsPublic,
        'khachsan_236'                     => $ks236 ?: null,
        'khachsan_tiennghi_rows'           => (int)$pdo->query("SELECT COUNT(*) FROM KHACHSAN_TIENNGHI")->fetchColumn(),
        'loai_phong_total'                 => (int)$pdo->query("SELECT COUNT(*) FROM LOAI_PHONG")->fetchColumn(),
        'loai_phong_active_1_to_4'         => (int)$pdo->query("SELECT COUNT(*) FROM LOAI_PHONG WHERE Ma_Khach_San IN (1,2,3,4) AND Trang_Thai = 'active'")->fetchColumn(),
        'phong_ton_total'                  => (int)$pdo->query("SELECT COUNT(*) FROM PHONG_TON")->fetchColumn(),
        'gia_phong_total'                  => (int)$pdo->query("SELECT COUNT(*) FROM GIA_PHONG")->fetchColumn(),
        'quan_tri_ban_quyen_anh_total'     => (int)$pdo->query("SELECT COUNT(*) FROM QUAN_TRI_BAN_QUYEN_ANH")->fetchColumn(),
        'commercial_verified_images'       => (int)$pdo->query("SELECT COUNT(*) FROM QUAN_TRI_BAN_QUYEN_ANH WHERE Trang_Thai_Ban_Quyen = 'commercial_verified' OR Da_Xac_Minh_Thuong_Mai = 1")->fetchColumn(),
        'loai_phong_image_rights_approved' => (int)$pdo->query("SELECT COUNT(*) FROM LOAI_PHONG WHERE Xac_Nhan_Quyen_Hinh_Anh = 1")->fetchColumn(),
        'loyalty_tiers_active'             => (int)$pdo->query("SELECT COUNT(*) FROM cau_hinh_hang_thanh_vien WHERE Kich_Hoat = 1")->fetchColumn(),
        'loai_giuong_chuan_count'          => boBc176TableExists($pdo, 'loai_giuong_chuan') ? (int)$pdo->query("SELECT COUNT(*) FROM loai_giuong_chuan")->fetchColumn() : 0,
        'loai_phong_giuong_count'          => boBc176TableExists($pdo, 'loai_phong_giuong') ? (int)$pdo->query("SELECT COUNT(*) FROM loai_phong_giuong")->fetchColumn() : 0,
        'loai_phong_with_structured_beds'  => boBc176TableExists($pdo, 'loai_phong_giuong') ? (int)$pdo->query("SELECT COUNT(DISTINCT Ma_Loai_Phong) FROM loai_phong_giuong")->fetchColumn() : 0,
        'dia_danh_du_lich_count'           => boBc176TableExists($pdo, 'dia_danh_du_lich') ? (int)$pdo->query("SELECT COUNT(*) FROM dia_danh_du_lich")->fetchColumn() : 0,
    ];

    if (boBc176ColumnExists($pdo, 'loai_phong', 'trang_thai_mo_ban')) {
        $moBan = [];
        foreach ($pdo->query("SELECT Trang_Thai_Mo_Ban, COUNT(*) AS cnt FROM LOAI_PHONG GROUP BY Trang_Thai_Mo_Ban ORDER BY Trang_Thai_Mo_Ban")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $moBan[(string)$r['Trang_Thai_Mo_Ban']] = (int)$r['cnt'];
        }
        $snap['loai_phong_by_trang_thai_mo_ban'] = $moBan;

        $nguon = [];
        foreach ($pdo->query("SELECT Nguon_Xac_Minh_Du_Lieu, COUNT(*) AS cnt FROM LOAI_PHONG GROUP BY Nguon_Xac_Minh_Du_Lieu ORDER BY Nguon_Xac_Minh_Du_Lieu")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $nguon[(string)$r['Nguon_Xac_Minh_Du_Lieu']] = (int)$r['cnt'];
        }
        $snap['loai_phong_by_nguon_xac_minh'] = $nguon;

        $hang = [];
        foreach ($pdo->query("SELECT COALESCE(Hang_Phong_Chuan,'NULL') AS h, COUNT(*) AS cnt FROM LOAI_PHONG GROUP BY h ORDER BY cnt DESC, h ASC")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $hang[(string)$r['h']] = (int)$r['cnt'];
        }
        $snap['loai_phong_by_hang_chuan'] = $hang;
    }

    if (boBc176TableExists($pdo, 'dia_danh_du_lich')) {
        $lmByReg = [];
        foreach ($pdo->query("SELECT Khu_Vuc_Du_Lich, COUNT(*) AS cnt FROM dia_danh_du_lich GROUP BY Khu_Vuc_Du_Lich ORDER BY Khu_Vuc_Du_Lich")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $lmByReg[(string)$r['Khu_Vuc_Du_Lich']] = (int)$r['cnt'];
        }
        $snap['dia_danh_by_khu_vuc'] = $lmByReg;
    }

    return $snap;
}

// ============================================================================
// SECTION 3: Deterministic Bed Parser, Hang_Phong_Chuan Classifier & Syncer
// ============================================================================

/**
 * Deterministically parse any of the 53 legacy LOAI_PHONG.Loai_Giuong texts
 * into structured rows: array of [group(int), code(string), qty(int), zone(string), note(?string)].
 */
function boBc176ParseLegacyBedText(string $rawBedText, int $roomId): array
{
    $norm = trim((string)preg_replace('/\s+/', ' ', $rawBedText));
    $low  = mb_strtolower($norm, 'UTF-8');

    // Bedroom-only rows with ZERO explicit bed types (#563, #582, #585) -> DO NOT fabricate!
    if (in_array($roomId, [563, 582, 585], true)) {
        return [];
    }

    // Partial bed row (#575: '1 giường King + phòng ngủ phụ')
    if ($roomId === 575) {
        return [
            [1, 'king', 1, 'Phòng ngủ chính', 'Còn phòng ngủ phụ chờ đối tác xác nhận cấu hình giường'],
        ];
    }

    // Exact multi-room / multi-bed / special patterns observed across the 557 rows
    if (strpos($low, '3 phòng ngủ (2 king + 2 giường đôi)') !== false) {
        return [
            [1, 'king', 2, 'Phòng ngủ 1-2', null],
            [1, 'double', 2, 'Phòng ngủ 3', null],
        ];
    }
    if (strpos($low, '2 phòng thông nhau (king + twin)') !== false) {
        return [
            [1, 'king', 1, 'Phòng 1', 'Phòng thông nhau'],
            [1, 'single', 2, 'Phòng 2', 'Phòng thông nhau'],
        ];
    }
    if (strpos($low, '2 phòng ngủ (king + twin)') !== false
        || strpos($low, '1 phòng king + 1 phòng 2 giường đơn') !== false
        || strpos($low, '1 phòng king + 1 phòng hollywood twin') !== false) {
        return [
            [1, 'king', 1, 'Phòng ngủ 1', null],
            [1, 'single', 2, 'Phòng ngủ 2', null],
        ];
    }
    if (strpos($low, '1 giường king + sofa bed') !== false) {
        return [
            [1, 'king', 1, 'Phòng ngủ', null],
            [1, 'sofa_bed', 1, 'Phòng khách', null],
        ];
    }
    if (strpos($low, '1 giường king + 2 giường đơn') !== false) {
        return [
            [1, 'king', 1, '', null],
            [1, 'single', 2, '', null],
        ];
    }
    if (strpos($low, '1 giường đôi + 1 giường đơn') !== false) {
        return [
            [1, 'double', 1, '', null],
            [1, 'single', 1, '', null],
        ];
    }

    // Flexible multi-group options ('hoặc' / '/')
    if (strpos($low, 'king/queen hoặc 2 giường đơn') !== false) {
        return [
            [1, 'king', 1, '', null],
            [2, 'queen', 1, '', null],
            [3, 'single', 2, '', null],
        ];
    }
    if (strpos($low, 'queen/double hoặc 2 giường đơn') !== false) {
        return [
            [1, 'queen', 1, '', null],
            [2, 'double', 1, '', null],
            [3, 'single', 2, '', null],
        ];
    }
    if (strpos($low, '1 giường king/queen') !== false) {
        return [
            [1, 'king', 1, '', null],
            [2, 'queen', 1, '', null],
        ];
    }
    if (strpos($low, '1 giường king hoặc 2 giường đôi') !== false) {
        return [
            [1, 'king', 1, '', null],
            [2, 'double', 2, '', null],
        ];
    }
    if (preg_match('/1\s*giường\s*king\s*(?:hoặc|\/)\s*2\s*giường\s*đơn/u', $low)) {
        return [
            [1, 'king', 1, '', null],
            [2, 'single', 2, '', null],
        ];
    }
    if (preg_match('/1\s*giường\s*queen\s*(?:hoặc|\/)\s*2\s*giường\s*đơn/u', $low)) {
        return [
            [1, 'queen', 1, '', null],
            [2, 'single', 2, '', null],
        ];
    }
    if (preg_match('/1\s*giường\s*đôi\s*(?:hoặc|\/)\s*2\s*giường\s*đơn/u', $low)) {
        return [
            [1, 'double', 1, '', null],
            [2, 'single', 2, '', null],
        ];
    }

    // Single-group deterministic patterns
    if (preg_match('/^(\d+)\s*giường\s*king\b/u', $low, $m)) {
        return [[1, 'king', (int)$m[1], '', null]];
    }
    if (preg_match('/^(\d+)\s*giường\s*queen\b/u', $low, $m)) {
        return [[1, 'queen', (int)$m[1], '', null]];
    }
    if (preg_match('/^1\s*giường\s*đôi\s*\(queen\)/u', $low)) {
        return [[1, 'queen', 1, '', null]];
    }
    if (preg_match('/^(\d+)\s*giường\s*đôi\b/u', $low, $m)) {
        return [[1, 'double', (int)$m[1], '', null]];
    }
    if (preg_match('/^(\d+)\s*giường\s*đơn\b/u', $low, $m)) {
        return [[1, 'single', (int)$m[1], '', null]];
    }
    if (preg_match('/^(\d+)\s*giường\s*lớn\b/u', $low, $m)) {
        return [[1, 'double', (int)$m[1], '', null]];
    }

    throw new RuntimeException(sprintf('Unparsed legacy Loai_Giuong for LP#%d: "%s"', $roomId, $rawBedText));
}

/**
 * Deterministically infer one of the 17 canonical Hang_Phong_Chuan ENUM values.
 */
function boBc176InferHangPhongChuan(string $title, string $bedText, int $maxAdults): string
{
    $t = mb_strtolower($title, 'UTF-8');
    $b = mb_strtolower($bedText, 'UTF-8');

    if (strpos($t, 'connecting') !== false || strpos($b, 'thông nhau') !== false) {
        return 'Connecting Room';
    }
    if (strpos($t, 'villa') !== false || strpos($t, 'biệt thự') !== false) {
        return 'Villa';
    }
    if (strpos($t, 'bungalow') !== false) {
        return 'Bungalow';
    }
    if (strpos($t, 'apartment') !== false || strpos($t, 'căn hộ') !== false || strpos($t, 'residence') !== false) {
        return 'Apartment';
    }
    if (strpos($t, 'studio') !== false) {
        return 'Studio';
    }
    if (strpos($t, 'family') !== false || strpos($t, 'gia đình') !== false) {
        if (strpos($t, 'suite') !== false) {
            return 'Family Suite';
        }
        return 'Family Room';
    }
    if (strpos($t, 'quad') !== false || strpos($t, '4 người') !== false) {
        return 'Quadruple';
    }
    if (strpos($t, 'triple') !== false) {
        return 'Triple';
    }
    if (strpos($t, 'suite') !== false || strpos($t, 'presidential') !== false || strpos($t, 'royal') !== false || strpos($t, 'penthouse') !== false || strpos($t, 'grand') !== false) {
        return 'Suite';
    }
    if (strpos($t, 'executive') !== false || strpos($t, 'club') !== false || strpos($t, 'the level') !== false) {
        return 'Executive';
    }
    if (strpos($t, 'twin') !== false) {
        return 'Twin';
    }
    if (strpos($t, 'single') !== false) {
        return 'Single';
    }
    if (strpos($t, 'deluxe') !== false || strpos($t, 'premier') !== false || strpos($t, 'luxury') !== false) {
        return 'Deluxe';
    }
    if (strpos($t, 'superior') !== false) {
        return 'Superior';
    }
    if (strpos($t, 'double') !== false || strpos($t, 'đôi') !== false) {
        return 'Double';
    }
    if (strpos($t, 'standard') !== false || strpos($t, 'classic') !== false) {
        return 'Standard';
    }
    if ($maxAdults >= 4) {
        return 'Family Room';
    }
    if (preg_match('/^2\s*giường\s*đơn/u', $b)) {
        return 'Twin';
    }
    return 'Standard';
}

/**
 * Format canonical Vietnamese Loai_Giuong summary from structured loai_phong_giuong rows.
 * Rule from audit contract:
 *   Within each Nhom_Cau_Hinh (sorted by Thu_Tu_Hien_Thi): join by ' + ' (aggregating qty per bed type in group).
 *   Across multiple Nhom_Cau_Hinh: join by ' hoặc '.
 */
function boBc176FormatSyncedBedSummary(array $dbRows, array $bedIdToMeta): string
{
    $byGroup = [];
    foreach ($dbRows as $r) {
        $g   = (int)$r['Nhom_Cau_Hinh'];
        $bid = (int)$r['Ma_Loai_Giuong'];
        $qty = (int)$r['So_Luong_Giuong'];
        if (!isset($byGroup[$g][$bid])) {
            $byGroup[$g][$bid] = 0;
        }
        $byGroup[$g][$bid] += $qty;
    }
    ksort($byGroup);
    $groupStrings = [];
    foreach ($byGroup as $g => $bidQtyMap) {
        uksort($bidQtyMap, function (int $a, int $b) use ($bedIdToMeta): int {
            return ((int)($bedIdToMeta[$a]['order'] ?? 99)) <=> ((int)($bedIdToMeta[$b]['order'] ?? 99));
        });
        $parts = [];
        foreach ($bidQtyMap as $bid => $qty) {
            $vi = (string)($bedIdToMeta[$bid]['vi'] ?? 'Giường');
            $parts[] = $qty . ' ' . $vi;
        }
        if ($parts !== []) {
            $groupStrings[] = implode(' + ', $parts);
        }
    }
    return implode(' hoặc ', $groupStrings);
}

/**
 * Sync exact expected bed rows for a room into loai_phong_giuong.
 * Returns number of mutations (inserts + updates + deletes); guaranteed 0 if already identical.
 */
function boBc176SyncRoomBedRows(PDO $pdo, int $roomId, array $desiredRows, array $bedCodeToId): int
{
    $desiredNorm = [];
    foreach ($desiredRows as $d) {
        $g    = (int)$d[0];
        $code = (string)$d[1];
        $qty  = (int)$d[2];
        $zone = (string)($d[3] ?? '');
        $note = isset($d[4]) && $d[4] !== null && trim((string)$d[4]) !== '' ? trim((string)$d[4]) : null;
        if (!isset($bedCodeToId[$code])) {
            throw new RuntimeException('Unknown canonical bed code: ' . $code);
        }
        $bid = (int)$bedCodeToId[$code];
        $key = $g . '|' . $bid . '|' . $zone;
        $desiredNorm[$key] = [
            'Nhom_Cau_Hinh'    => $g,
            'Ma_Loai_Giuong'   => $bid,
            'So_Luong_Giuong'  => $qty,
            'Vi_Tri_Phong_Ngu' => $zone,
            'Ghi_Chu'          => $note,
        ];
    }

    $stCur = $pdo->prepare(
        "SELECT Ma_Cau_Hinh_Giuong, Nhom_Cau_Hinh, Ma_Loai_Giuong, So_Luong_Giuong, Vi_Tri_Phong_Ngu, Ghi_Chu
         FROM loai_phong_giuong
         WHERE Ma_Loai_Phong = :lp"
    );
    $stCur->execute([':lp' => $roomId]);
    $curNorm = [];
    foreach ($stCur->fetchAll(PDO::FETCH_ASSOC) as $c) {
        $key = ((int)$c['Nhom_Cau_Hinh']) . '|' . ((int)$c['Ma_Loai_Giuong']) . '|' . ((string)$c['Vi_Tri_Phong_Ngu']);
        $curNorm[$key] = [
            'pk'               => (int)$c['Ma_Cau_Hinh_Giuong'],
            'Nhom_Cau_Hinh'    => (int)$c['Nhom_Cau_Hinh'],
            'Ma_Loai_Giuong'   => (int)$c['Ma_Loai_Giuong'],
            'So_Luong_Giuong'  => (int)$c['So_Luong_Giuong'],
            'Vi_Tri_Phong_Ngu' => (string)$c['Vi_Tri_Phong_Ngu'],
            'Ghi_Chu'          => $c['Ghi_Chu'] !== null ? (string)$c['Ghi_Chu'] : null,
        ];
    }

    $mutations = 0;

    // Delete unexpected rows
    $stDel = $pdo->prepare("DELETE FROM loai_phong_giuong WHERE Ma_Cau_Hinh_Giuong = :pk");
    foreach ($curNorm as $key => $c) {
        if (!isset($desiredNorm[$key])) {
            $stDel->execute([':pk' => $c['pk']]);
            $mutations += $stDel->rowCount();
        }
    }

    // Insert missing or update changed rows
    $stIns = $pdo->prepare(
        "INSERT INTO loai_phong_giuong (Ma_Loai_Phong, Nhom_Cau_Hinh, Ma_Loai_Giuong, So_Luong_Giuong, Vi_Tri_Phong_Ngu, Ghi_Chu)
         VALUES (:lp, :g, :bid, :qty, :zone, :note)"
    );
    $stUpd = $pdo->prepare(
        "UPDATE loai_phong_giuong
         SET So_Luong_Giuong = :qty, Ghi_Chu = :note
         WHERE Ma_Cau_Hinh_Giuong = :pk"
    );
    foreach ($desiredNorm as $key => $d) {
        if (!isset($curNorm[$key])) {
            $stIns->execute([
                ':lp'   => $roomId,
                ':g'    => $d['Nhom_Cau_Hinh'],
                ':bid'  => $d['Ma_Loai_Giuong'],
                ':qty'  => $d['So_Luong_Giuong'],
                ':zone' => $d['Vi_Tri_Phong_Ngu'],
                ':note' => $d['Ghi_Chu'],
            ]);
            $mutations += $stIns->rowCount();
        } else {
            $c = $curNorm[$key];
            if ($c['So_Luong_Giuong'] !== $d['So_Luong_Giuong'] || $c['Ghi_Chu'] !== $d['Ghi_Chu']) {
                $stUpd->execute([
                    ':qty'  => $d['So_Luong_Giuong'],
                    ':note' => $d['Ghi_Chu'],
                    ':pk'   => $c['pk'],
                ]);
                $mutations += $stUpd->rowCount();
            }
        }
    }

    return $mutations;
}

function boBc176LoadBedCatalog(PDO $pdo): array
{
    $codeToId = [];
    $idToMeta = [];
    foreach ($pdo->query("SELECT Ma_Loai_Giuong, Ma_Code, Ten_Tieng_Viet, Thu_Tu_Hien_Thi FROM loai_giuong_chuan ORDER BY Thu_Tu_Hien_Thi")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $id = (int)$r['Ma_Loai_Giuong'];
        $codeToId[(string)$r['Ma_Code']] = $id;
        $idToMeta[$id] = [
            'code'  => (string)$r['Ma_Code'],
            'vi'    => (string)$r['Ten_Tieng_Viet'],
            'order' => (int)$r['Thu_Tu_Hien_Thi'],
        ];
    }
    if (count($codeToId) !== 7) {
        throw new RuntimeException('Expected 7 canonical bed types in loai_giuong_chuan, found ' . count($codeToId));
    }
    return [$codeToId, $idToMeta];
}

// ============================================================================
// SECTION 4: Backfill All 557 Existing LOAI_PHONG Rows (100% Idempotent)
// ============================================================================

function boBc176BackfillExisting557Rooms(PDO $pdo, string $auditJsonPath): array
{
    if (!is_file($auditJsonPath)) {
        throw new RuntimeException('Audit JSON not found: ' . $auditJsonPath);
    }
    $audit = json_decode((string)file_get_contents($auditJsonPath), true);
    if (!is_array($audit) || empty($audit['task_2_loai_phong_557_classification'])) {
        throw new RuntimeException('Invalid ROOM_BED_OCCUPANCY_AUDIT_BC176.json');
    }
    $cls = $audit['task_2_loai_phong_557_classification'];

    $keepSet   = array_flip(array_map('intval', $cls['keep_valid_and_backfill_junction_ids'] ?? []));
    $hiddenSet = array_flip(array_map('intval', $cls['hidden_demo_untouched_backfill_only_ids'] ?? []));
    $fixMap    = [];
    foreach (($cls['deterministic_fix_from_title_or_metadata_rows'] ?? []) as $row) {
        $fixMap[(int)$row['room_id']] = $row;
    }
    $verifyMap = [];
    foreach (($cls['requires_partner_or_source_verification_rows'] ?? []) as $row) {
        $verifyMap[(int)$row['room_id']] = $row;
    }

    $allClassifiedIds = array_unique(array_merge(
        array_keys($keepSet),
        array_keys($hiddenSet),
        array_keys($fixMap),
        array_keys($verifyMap)
    ));
    if (count($allClassifiedIds) !== 557) {
        throw new RuntimeException('Expected 557 classified room IDs in audit JSON, got ' . count($allClassifiedIds));
    }

    [$bedCodeToId, $bedIdToMeta] = boBc176LoadBedCatalog($pdo);

    $inSql = implode(',', array_map('intval', $allClassifiedIds));
    $rows = $pdo->query(
        "SELECT lp.*, k.Trang_Thai AS KS_Trang_Thai, k.An_Danh_Muc_Chinh AS KS_An
         FROM LOAI_PHONG lp
         JOIN KHACHSAN k ON k.Ma_Khach_San = lp.Ma_Khach_San
         WHERE lp.Ma_Loai_Phong IN ($inSql)
         ORDER BY lp.Ma_Loai_Phong ASC"
    )->fetchAll(PDO::FETCH_ASSOC);

    if (count($rows) !== 557) {
        throw new RuntimeException('Expected 557 existing LOAI_PHONG rows in DB, found ' . count($rows));
    }

    $stGetCurBeds = $pdo->prepare(
        "SELECT Nhom_Cau_Hinh, Ma_Loai_Giuong, So_Luong_Giuong, Vi_Tri_Phong_Ngu
         FROM loai_phong_giuong
         WHERE Ma_Loai_Phong = :lp
         ORDER BY Nhom_Cau_Hinh ASC, Ma_Cau_Hinh_Giuong ASC"
    );

    $stUpdLp = $pdo->prepare(
        "UPDATE LOAI_PHONG
         SET Hang_Phong_Chuan          = :hang,
             So_Nguoi_Lon_Toi_Da       = :max_a,
             So_Tre_Em_Toi_Da          = :max_c,
             Tong_Suc_Chua_Toi_Da      = :tot_cap,
             Chinh_Sach_Tuoi_Tre_Em    = :child_pol,
             Loai_Giuong               = :loai_giuong,
             Cho_Phep_Giuong_Phu       = :extra_ok,
             Phi_Giuong_Phu            = :extra_fee,
             Cau_Hinh_Giuong_Linh_Hoat = :flex,
             Nguon_Xac_Minh_Du_Lieu    = :nguon_xm,
             Trang_Thai_Mo_Ban         = :mo_ban
         WHERE Ma_Loai_Phong = :lp"
    );

    $bedMutations = 0;
    $lpMutations  = 0;
    $stats = [
        'total_processed'    => 0,
        'internal_active_6'  => 0,
        'deterministic_35'   => 0,
        'verify_94'          => 0,
        'hidden_demo_130'    => 0,
        'keep_valid_298'     => 0,
        'bedroom_only_no_fab'=> 0,
        'bed_row_mutations'  => 0,
        'lp_row_mutations'   => 0,
    ];

    foreach ($rows as $r) {
        $lpId    = (int)$r['Ma_Loai_Phong'];
        $ksId    = (int)$r['Ma_Khach_San'];
        $ksStat  = (string)$r['KS_Trang_Thai'];
        $ksAn    = (int)$r['KS_An'];
        $title   = (string)$r['Ten_Loai_Phong'];
        $curBed  = (string)($r['Loai_Giuong'] ?? '');
        $curMaxA = (int)$r['So_Nguoi_Lon_Toi_Da'];
        $curMaxC = $r['So_Tre_Em_Toi_Da'] !== null ? (int)$r['So_Tre_Em_Toi_Da'] : null;

        $targetMaxA     = $curMaxA;
        $targetMaxC     = $curMaxC;
        $targetTotCap   = $curMaxA + (int)($curMaxC ?? 0);
        $targetChildPol = $r['Chinh_Sach_Tuoi_Tre_Em'] !== null ? (string)$r['Chinh_Sach_Tuoi_Tre_Em'] : null;
        $targetExtraOk  = (int)($r['Cho_Phep_Giuong_Phu'] ?? 0);
        $targetExtraFee = $r['Phi_Giuong_Phu'] !== null ? number_format((float)$r['Phi_Giuong_Phu'], 2, '.', '') : null;
        $targetHang     = $r['Hang_Phong_Chuan'] !== null ? (string)$r['Hang_Phong_Chuan'] : null;
        $preserveBedTxt = false;
        $explicitBeds   = null;

        if ($lpId >= 1 && $lpId <= 6 && $ksId >= 1 && $ksId <= 4) {
            $stats['internal_active_6']++;
            $targetNguon = 'qa_scenario';
            $targetMoBan = 'mo_ban';
            switch ($lpId) {
                case 1:
                    $targetHang     = 'Twin';
                    $targetTotCap   = 3;
                    $targetChildPol = 'Trẻ em dưới 6 tuổi miễn phí ngủ chung giường có sẵn; từ 6–11 tuổi tính theo sức chứa tối đa của phòng.';
                    $explicitBeds   = [[1, 'single', 2, '', null]];
                    break;
                case 2:
                    $targetHang     = 'Deluxe';
                    $targetTotCap   = 3;
                    $targetChildPol = 'Trẻ em dưới 6 tuổi miễn phí ngủ chung giường có sẵn; hỗ trợ chọn 1 Giường đôi hoặc 2 Giường đơn khi đặt phòng.';
                    $explicitBeds   = [
                        [1, 'double', 1, '', 'Lựa chọn mặc định (1 Giường đôi)'],
                        [2, 'single', 2, '', 'Lựa chọn giường linh hoạt nhóm 2 (2 Giường đơn)'],
                    ];
                    break;
                case 3:
                    $stats['deterministic_35']++;
                    $targetHang     = 'Suite';
                    $targetMaxA     = 3;
                    $targetMaxC     = 2;
                    $targetTotCap   = 4;
                    $targetExtraOk  = 1;
                    $targetExtraFee = '400000.00';
                    $targetChildPol = 'Tối đa 2 trẻ em trong tổng sức chứa 4 khách; hỗ trợ kê thêm giường phụ theo yêu cầu.';
                    $explicitBeds   = [
                        [1, 'king', 1, 'Phòng ngủ chính', null],
                        [1, 'sofa_bed', 1, 'Phòng khách', 'Bổ sung sofa giường khớp sức chứa 4 khách (BC176 Q8)'],
                    ];
                    break;
                case 4:
                    $targetHang     = 'Double';
                    $targetTotCap   = 3;
                    $targetChildPol = 'Trẻ em dưới 6 tuổi miễn phí ngủ chung giường có sẵn.';
                    $explicitBeds   = [[1, 'double', 1, '', null]];
                    break;
                case 5:
                    $targetHang     = 'Deluxe';
                    $targetTotCap   = 3;
                    $targetChildPol = 'Trẻ em dưới 6 tuổi miễn phí ngủ chung giường có sẵn.';
                    $explicitBeds   = [[1, 'king', 1, '', null]];
                    break;
                case 6:
                    $stats['deterministic_35']++;
                    $targetHang     = 'Suite';
                    $targetMaxA     = 3;
                    $targetMaxC     = 2;
                    $targetTotCap   = 4;
                    $targetExtraOk  = 1;
                    $targetExtraFee = '450000.00';
                    $targetChildPol = 'Tối đa 2 trẻ em trong tổng sức chứa 4 khách; hỗ trợ kê thêm giường phụ theo yêu cầu.';
                    $explicitBeds   = [
                        [1, 'king', 1, 'Phòng ngủ chính', null],
                        [1, 'sofa_bed', 1, 'Phòng khách', 'Bổ sung sofa giường khớp sức chứa 4 khách (BC176 Q8)'],
                    ];
                    break;
            }
            if (isset($keepSet[$lpId])) {
                $stats['keep_valid_298']++;
            }
        } elseif (isset($fixMap[$lpId])) {
            $stats['deterministic_35']++;
            $targetNguon = 'illustrative_research';
            $targetMoBan = ($ksAn === 1 || $ksStat === 'inactive' || $ksStat === 'pending') ? 'tam_dung' : 'tham_khao';
            if ($lpId === 499 || $lpId === 500) {
                $targetHang   = 'Double';
                $targetMaxA   = 2;
                $targetTotCap = 2 + (int)($curMaxC ?? 0);
                $explicitBeds = [[1, 'double', 1, '', 'Tên tiếng Việt Phòng đơn (1 giường đôi lớn) chuẩn hóa hạng Double']];
            } else {
                // 31 Triple / Family Triple deterministic title-verified fixes (reference hotels stay tham_khao)
                $targetHang   = (stripos($title, 'Family') !== false) ? 'Family Room' : 'Triple';
                $targetMaxA   = 3;
                $targetTotCap = 3 + (int)($curMaxC ?? 0);
                $explicitBeds = [
                    [1, 'double', 1, '', 'Hiệu chuẩn tiêu đề Triple BC176 (chờ đối tác xác nhận thực tế)'],
                    [1, 'single', 1, '', 'Hiệu chuẩn tiêu đề Triple BC176 (chờ đối tác xác nhận thực tế)'],
                ];
            }
        } elseif (isset($verifyMap[$lpId])) {
            $stats['verify_94']++;
            $targetNguon = 'legacy_unverified';
            $targetMoBan = 'cho_xac_minh';
            if ($targetHang === null) {
                $targetHang = boBc176InferHangPhongChuan($title, $curBed, $curMaxA);
            }
            if (in_array($lpId, [563, 582, 585], true)) {
                $stats['bedroom_only_no_fab']++;
                $explicitBeds   = [];
                $preserveBedTxt = true;
            } elseif ($lpId === 575) {
                $explicitBeds   = [[1, 'king', 1, 'Phòng ngủ chính', 'Còn phòng ngủ phụ chờ đối tác xác nhận cấu hình giường']];
                $preserveBedTxt = true;
            }
        } elseif (isset($hiddenSet[$lpId])) {
            $stats['hidden_demo_130']++;
            $targetNguon = 'qa_scenario';
            $targetMoBan = 'tam_dung';
            if ($targetHang === null) {
                $targetHang = boBc176InferHangPhongChuan($title, $curBed, $curMaxA);
            }
        } else {
            // keep_valid_and_backfill_junction (298 - 4 internal #1/#2/#4/#5 = 294)
            $stats['keep_valid_298']++;
            $targetNguon = 'illustrative_research';
            $targetMoBan = ($ksAn === 1 || $ksStat === 'inactive' || $ksStat === 'pending') ? 'tam_dung' : 'tham_khao';
            if ($targetHang === null) {
                $targetHang = boBc176InferHangPhongChuan($title, $curBed, $curMaxA);
            }
        }

        // Sync loai_phong_giuong:
        // - For explicit rules (#1..#6, fixMap, #563/#582/#585/#575): enforce exact desired rows.
        // - For general backfill rows: parse legacy text ONLY if loai_phong_giuong has 0 rows yet (100% idempotent!).
        if ($explicitBeds !== null) {
            $bedMutations += boBc176SyncRoomBedRows($pdo, $lpId, $explicitBeds, $bedCodeToId);
        } else {
            $stGetCurBeds->execute([':lp' => $lpId]);
            $existingBeds = $stGetCurBeds->fetchAll(PDO::FETCH_ASSOC);
            if ($existingBeds === []) {
                $parsed = boBc176ParseLegacyBedText($curBed, $lpId);
                $bedMutations += boBc176SyncRoomBedRows($pdo, $lpId, $parsed, $bedCodeToId);
            }
        }

        // Re-read authoritative loai_phong_giuong rows to compute canonical Loai_Giuong & flexible flag
        $stGetCurBeds->execute([':lp' => $lpId]);
        $finalBeds = $stGetCurBeds->fetchAll(PDO::FETCH_ASSOC);
        $distinctGroups = [];
        foreach ($finalBeds as $fb) {
            $distinctGroups[(int)$fb['Nhom_Cau_Hinh']] = true;
        }
        $targetFlex = (count($distinctGroups) >= 2) ? 1 : 0;

        if ($preserveBedTxt || $finalBeds === []) {
            $targetBedText = $curBed;
        } else {
            $targetBedText = boBc176FormatSyncedBedSummary($finalBeds, $bedIdToMeta);
        }

        // Check whether LOAI_PHONG needs any update (strict diff check for 0 mutations on Run #2)
        $curHang     = $r['Hang_Phong_Chuan'] !== null ? (string)$r['Hang_Phong_Chuan'] : null;
        $curTotCap   = $r['Tong_Suc_Chua_Toi_Da'] !== null ? (int)$r['Tong_Suc_Chua_Toi_Da'] : null;
        $curChildPol = $r['Chinh_Sach_Tuoi_Tre_Em'] !== null ? (string)$r['Chinh_Sach_Tuoi_Tre_Em'] : null;
        $curExtraOk  = (int)($r['Cho_Phep_Giuong_Phu'] ?? 0);
        $curExtraFee = $r['Phi_Giuong_Phu'] !== null ? number_format((float)$r['Phi_Giuong_Phu'], 2, '.', '') : null;
        $curFlex     = (int)($r['Cau_Hinh_Giuong_Linh_Hoat'] ?? 0);
        $curNguon    = (string)($r['Nguon_Xac_Minh_Du_Lieu'] ?? '');
        $curMoBan    = (string)($r['Trang_Thai_Mo_Ban'] ?? '');

        $needsUpdate = (
            $curHang !== $targetHang
            || $curMaxA !== $targetMaxA
            || $curMaxC !== $targetMaxC
            || $curTotCap !== $targetTotCap
            || $curChildPol !== $targetChildPol
            || $curBed !== $targetBedText
            || $curExtraOk !== $targetExtraOk
            || $curExtraFee !== $targetExtraFee
            || $curFlex !== $targetFlex
            || $curNguon !== $targetNguon
            || $curMoBan !== $targetMoBan
        );

        if ($needsUpdate) {
            $stUpdLp->execute([
                ':hang'        => $targetHang,
                ':max_a'       => $targetMaxA,
                ':max_c'       => $targetMaxC,
                ':tot_cap'     => $targetTotCap,
                ':child_pol'   => $targetChildPol,
                ':loai_giuong' => $targetBedText,
                ':extra_ok'    => $targetExtraOk,
                ':extra_fee'   => $targetExtraFee,
                ':flex'        => $targetFlex,
                ':nguon_xm'    => $targetNguon,
                ':mo_ban'      => $targetMoBan,
                ':lp'          => $lpId,
            ]);
            $lpMutations += $stUpdLp->rowCount();
        }

        $stats['total_processed']++;
    }

    $stats['bed_row_mutations'] = $bedMutations;
    $stats['lp_row_mutations']  = $lpMutations;
    return $stats;
}

// ============================================================================
// SECTION 5: Controlled QA Scenario Rooms Strictly on Internal Hotels #1..#4
//            + Rolling Future PHONG_TON & GIA_PHONG (2026-12-07..2027-12-06)
// ============================================================================

function boBc176SeedQaScenarioRooms(PDO $pdo): array
{
    [$bedCodeToId, $bedIdToMeta] = boBc176LoadBedCatalog($pdo);

    $qaSpecs = [
        [
            'hotel_id'   => 1,
            'name'       => 'Standard Solo Single',
            'slug'       => 'qa-standard-solo-single-ks1',
            'hang'       => 'Single',
            'area'       => '20.00',
            'max_a'      => 1,
            'max_c'      => 0,
            'tot_cap'    => 1,
            'child_pol'  => 'Phòng tiêu chuẩn dành riêng cho 1 khách đơn; không áp dụng thêm trẻ em hoặc giường phụ.',
            'extra_ok'   => 0,
            'extra_fee'  => null,
            'qty'        => 4,
            'price'      => '750000.00',
            'short_desc' => 'Phòng đơn gọn gàng 20 m² cho khách công tác hoặc du lịch một mình (1 Giường đơn).',
            'long_desc'  => 'Hạng phòng Standard Solo Single thuộc kịch bản kiểm thử nội bộ (qa_scenario) tại Saigon Central Hotel, trang bị 1 giường đơn tiêu chuẩn, bàn làm việc và Wifi miễn phí.',
            'beds'       => [[1, 'single', 1, 'Phòng ngủ', null]],
            'amenities'  => [1, 5, 12, 13, 14],
        ],
        [
            'hotel_id'   => 1,
            'name'       => 'Deluxe Triple City View',
            'slug'       => 'qa-deluxe-triple-city-view-ks1',
            'hang'       => 'Triple',
            'area'       => '38.00',
            'max_a'      => 3,
            'max_c'      => 1,
            'tot_cap'    => 3,
            'child_pol'  => 'Tối đa 3 khách (hoặc 2 người lớn + 1 trẻ em); hỗ trợ giường phụ có thu phí theo chính sách.',
            'extra_ok'   => 1,
            'extra_fee'  => '350000.00',
            'qty'        => 4,
            'price'      => '1550000.00',
            'short_desc' => 'Phòng Triple hướng phố rộng 38 m² với 1 Giường đôi + 1 Giường đơn, phù hợp nhóm 3 khách.',
            'long_desc'  => 'Hạng phòng Deluxe Triple City View thuộc kịch bản kiểm thử nội bộ (qa_scenario) tại Saigon Central Hotel, bố trí 1 giường đôi và 1 giường đơn cho nhóm bạn hoặc gia đình nhỏ 3 khách.',
            'beds'       => [
                [1, 'double', 1, 'Phòng ngủ', null],
                [1, 'single', 1, 'Phòng ngủ', null],
            ],
            'amenities'  => [1, 5, 12, 13, 14],
        ],
        [
            'hotel_id'   => 1,
            'name'       => 'Family Quad Room',
            'slug'       => 'qa-family-quad-room-ks1',
            'hang'       => 'Family Room',
            'area'       => '46.00',
            'max_a'      => 4,
            'max_c'      => 2,
            'tot_cap'    => 4,
            'child_pol'  => 'Phù hợp 4 người lớn hoặc gia đình 2 người lớn + 2 trẻ em trong cùng 1 phòng; hỗ trợ giường phụ.',
            'extra_ok'   => 1,
            'extra_fee'  => '350000.00',
            'qty'        => 4,
            'price'      => '1950000.00',
            'short_desc' => 'Phòng gia đình 46 m² trang bị 2 Giường đôi, đáp ứng thoải mái 4 khách hoặc gia đình có trẻ nhỏ.',
            'long_desc'  => 'Hạng phòng Family Quad Room thuộc kịch bản kiểm thử nội bộ (qa_scenario) tại Saigon Central Hotel, thiết kế 2 giường đôi rộng rãi đáp ứng nhóm 4 người lớn hoặc 2 người lớn + 2 trẻ em.',
            'beds'       => [[1, 'double', 2, 'Phòng ngủ', null]],
            'amenities'  => [1, 5, 9, 12, 13, 14],
        ],
        [
            'hotel_id'   => 2,
            'name'       => 'Executive Family Suite',
            'slug'       => 'qa-executive-family-suite-ks2',
            'hang'       => 'Family Suite',
            'area'       => '68.00',
            'max_a'      => 4,
            'max_c'      => 2,
            'tot_cap'    => 5,
            'child_pol'  => 'Phù hợp 4–5 khách (tối đa 4 người lớn, tối đa 2 trẻ em, tổng sức chứa 5 khách); hỗ trợ giường phụ.',
            'extra_ok'   => 1,
            'extra_fee'  => '450000.00',
            'qty'        => 3,
            'price'      => '3400000.00',
            'short_desc' => 'Suite gia đình cao cấp 68 m² với 1 Giường King + 2 Giường đơn, tối đa 5 khách.',
            'long_desc'  => 'Hạng phòng Executive Family Suite thuộc kịch bản kiểm thử nội bộ (qa_scenario) tại Saigon Luxury Palace, trang bị 1 giường King cùng 2 giường đơn và không gian sinh hoạt chung cho gia đình 4–5 khách.',
            'beds'       => [
                [1, 'king', 1, 'Phòng ngủ chính', null],
                [1, 'single', 2, 'Phòng ngủ phụ', null],
            ],
            'amenities'  => [1, 5, 9, 12, 13, 14],
        ],
        [
            'hotel_id'   => 3,
            'name'       => 'Family Bunk & King Room',
            'slug'       => 'qa-family-bunk-king-room-ks3',
            'hang'       => 'Family Room',
            'area'       => '45.00',
            'max_a'      => 4,
            'max_c'      => 2,
            'tot_cap'    => 4,
            'child_pol'  => 'Phù hợp gia đình 2 người lớn + 2 trẻ em hoặc 4 khách; giường tầng thiết kế an toàn cho trẻ từ 6 tuổi.',
            'extra_ok'   => 0,
            'extra_fee'  => null,
            'qty'        => 3,
            'price'      => '2100000.00',
            'short_desc' => 'Phòng gia đình 45 m² với 1 Giường King + 1 Giường tầng, tối đa 4 khách tại Hà Nội.',
            'long_desc'  => 'Hạng phòng Family Bunk & King Room thuộc kịch bản kiểm thử nội bộ (qa_scenario) tại Hanoi Lake View Hotel, kết hợp 1 giường King và 1 giường tầng tiện lợi cho gia đình có trẻ nhỏ.',
            'beds'       => [
                [1, 'king', 1, 'Khu vực giường chính', null],
                [1, 'bunk', 1, 'Khu vực giường tầng', null],
            ],
            'amenities'  => [1, 5, 9, 12, 13, 14],
        ],
        [
            'hotel_id'   => 4,
            'name'       => 'Two-Bedroom Beach Family Suite',
            'slug'       => 'qa-2br-beach-family-suite-ks4',
            'hang'       => 'Family Suite',
            'area'       => '92.00',
            'max_a'      => 5,
            'max_c'      => 2,
            'tot_cap'    => 6,
            'child_pol'  => 'Suite 2 phòng ngủ + phòng khách cho nhóm 5–6 khách (tối đa 5 người lớn, 2 trẻ em, tổng 6 khách); hỗ trợ giường phụ.',
            'extra_ok'   => 1,
            'extra_fee'  => '500000.00',
            'qty'        => 2,
            'price'      => '4200000.00',
            'short_desc' => 'Suite gia đình ven biển 2 phòng ngủ rộng 92 m² (1 King + 1 Queen + 1 Sofa giường), tối đa 6 khách.',
            'long_desc'  => 'Hạng phòng Two-Bedroom Beach Family Suite thuộc kịch bản kiểm thử nội bộ (qa_scenario) tại Danang Beach Resort, gồm phòng ngủ chính giường King, phòng ngủ 2 giường Queen và sofa giường tại phòng khách.',
            'beds'       => [
                [1, 'king', 1, 'Phòng ngủ chính', null],
                [1, 'queen', 1, 'Phòng ngủ 2', null],
                [1, 'sofa_bed', 1, 'Phòng khách', null],
            ],
            'amenities'  => [1, 5, 9, 12, 13, 14],
        ],
    ];

    // Match exact future rolling window of existing #1..#6 (2026-12-07 .. 2027-12-06 = 365 nights)
    $startDate = new DateTimeImmutable('2026-12-07');
    $endDate   = new DateTimeImmutable('2027-12-06');
    $allDates  = [];
    for ($d = $startDate; $d <= $endDate; $d = $d->modify('+1 day')) {
        $allDates[] = $d->format('Y-m-d');
    }

    $stFind = $pdo->prepare("SELECT Ma_Loai_Phong FROM LOAI_PHONG WHERE Ma_Khach_San = :ks AND Slug = :slug LIMIT 1");
    $stInsLp = $pdo->prepare(
        "INSERT INTO LOAI_PHONG
            (Ma_Khach_San, Ten_Loai_Phong, Hang_Phong_Chuan, Slug, Mo_Ta_Ngan, Mo_Ta_Chi_Tiet,
             Dien_Tich_M2, So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da, Tong_Suc_Chua_Toi_Da,
             Chinh_Sach_Tuoi_Tre_Em, Loai_Giuong, Cho_Phep_Giuong_Phu, Phi_Giuong_Phu,
             Cau_Hinh_Giuong_Linh_Hoat, So_Luong_Phong, Trang_Thai, Trang_Thai_Mo_Ban,
             Nguon_Du_Lieu, Nguon_Xac_Minh_Du_Lieu, Xac_Nhan_Thong_So, Xac_Nhan_Quyen_Hinh_Anh)
         VALUES
            (:ks, :name, :hang, :slug, :short_desc, :long_desc,
             :area, :max_a, :max_c, :tot_cap,
             :child_pol, :loai_giuong, :extra_ok, :extra_fee,
             0, :qty, 'active', 'mo_ban',
             'bc176_qa_scenario_internal_only', 'qa_scenario', 0, 0)"
    );
    $stInsAmen = $pdo->prepare("INSERT IGNORE INTO LOAI_PHONG_TIENNGHI (Ma_Loai_Phong, Ma_Tien_Nghi) VALUES (:lp, :tn)");
    $stInsPt = $pdo->prepare(
        "INSERT IGNORE INTO PHONG_TON
            (Ma_Loai_Phong, Ngay_Luu_Tru, Tong_So_Phong, So_Phong_Da_Dat, So_Phong_Giu_Cho,
             So_Phong_Da_Xac_Nhan, So_Phong_Bao_Tri, So_Phong_Con_Trong, Dung_Ban, Nguon_Cap_Nhat)
         VALUES
            (:lp, :ngay, :qty, 0, 0, 0, 0, :qty2, 0, 'bc176_qa_scenario')"
    );
    $stInsGp = $pdo->prepare(
        "INSERT IGNORE INTO GIA_PHONG
            (Ma_Loai_Phong, Ngay_Ap_Dung, Gia_Moi_Dem, Gia_Khuyen_Mai, Trang_Thai, Nguon_Cap_Nhat)
         VALUES
            (:lp, :ngay, :gia, NULL, 'active', 'bc176_qa_scenario')"
    );

    $insertedRooms = 0;
    $bedMutations  = 0;
    $amenInserted  = 0;
    $ptInserted    = 0;
    $gpInserted    = 0;
    $createdList   = [];

    foreach ($qaSpecs as $sp) {
        // Compute canonical bed summary from spec
        $tmpBedRows = [];
        foreach ($sp['beds'] as $b) {
            $tmpBedRows[] = [
                'Nhom_Cau_Hinh'   => (int)$b[0],
                'Ma_Loai_Giuong'  => (int)$bedCodeToId[(string)$b[1]],
                'So_Luong_Giuong' => (int)$b[2],
            ];
        }
        $bedSummary = boBc176FormatSyncedBedSummary($tmpBedRows, $bedIdToMeta);

        $stFind->execute([':ks' => $sp['hotel_id'], ':slug' => $sp['slug']]);
        $existingId = $stFind->fetchColumn();

        if ($existingId !== false) {
            $lpId = (int)$existingId;
        } else {
            $stInsLp->execute([
                ':ks'          => $sp['hotel_id'],
                ':name'        => $sp['name'],
                ':hang'        => $sp['hang'],
                ':slug'        => $sp['slug'],
                ':short_desc'  => $sp['short_desc'],
                ':long_desc'   => $sp['long_desc'],
                ':area'        => $sp['area'],
                ':max_a'       => $sp['max_a'],
                ':max_c'       => $sp['max_c'],
                ':tot_cap'     => $sp['tot_cap'],
                ':child_pol'   => $sp['child_pol'],
                ':loai_giuong' => $bedSummary,
                ':extra_ok'    => $sp['extra_ok'],
                ':extra_fee'   => $sp['extra_fee'],
                ':qty'         => $sp['qty'],
            ]);
            $lpId = (int)$pdo->lastInsertId();
            $insertedRooms++;
        }

        $bedMutations += boBc176SyncRoomBedRows($pdo, $lpId, $sp['beds'], $bedCodeToId);

        foreach ($sp['amenities'] as $tnId) {
            $stInsAmen->execute([':lp' => $lpId, ':tn' => $tnId]);
            $amenInserted += $stInsAmen->rowCount();
        }

        // Batch inside transaction for fast & clean rolling calendar insert
        $pdo->beginTransaction();
        try {
            foreach ($allDates as $dt) {
                $stInsPt->execute([':lp' => $lpId, ':ngay' => $dt, ':qty' => $sp['qty'], ':qty2' => $sp['qty']]);
                $ptInserted += $stInsPt->rowCount();
                $stInsGp->execute([':lp' => $lpId, ':ngay' => $dt, ':gia' => $sp['price']]);
                $gpInserted += $stInsGp->rowCount();
            }
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }

        $createdList[] = [
            'Ma_Loai_Phong'        => $lpId,
            'Ma_Khach_San'         => $sp['hotel_id'],
            'Ten_Loai_Phong'       => $sp['name'],
            'Slug'                 => $sp['slug'],
            'Hang_Phong_Chuan'     => $sp['hang'],
            'Loai_Giuong'          => $bedSummary,
            'So_Nguoi_Lon_Toi_Da'  => $sp['max_a'],
            'So_Tre_Em_Toi_Da'     => $sp['max_c'],
            'Tong_Suc_Chua_Toi_Da' => $sp['tot_cap'],
            'So_Luong_Phong'       => $sp['qty'],
            'Gia_Moi_Dem_QA'       => $sp['price'],
            'Nguon_Xac_Minh'       => 'qa_scenario',
        ];
    }

    return [
        'qa_rooms_count'         => count($createdList),
        'qa_rooms_inserted'      => $insertedRooms,
        'qa_bed_row_mutations'   => $bedMutations,
        'qa_amenities_inserted'  => $amenInserted,
        'qa_phong_ton_inserted'  => $ptInserted,
        'qa_gia_phong_inserted'  => $gpInserted,
        'rolling_window'         => [$startDate->format('Y-m-d'), $endDate->format('Y-m-d')],
        'rolling_days_per_room'  => count($allDates),
        'rooms'                  => $createdList,
    ];
}

// ============================================================================
// SECTION 6: Deterministic 167 Verified 6-Region Hotel Ingestion + 4-Way Dedup
// ============================================================================

function boBc176SeedVerified6RegionHotels(PDO $pdo, string $southJsonPath, string $ncJsonPath): array
{
    if (!is_file($southJsonPath) || !is_file($ncJsonPath)) {
        throw new RuntimeException('Missing Wave 1 hotel expansion JSON files.');
    }
    $south = json_decode((string)file_get_contents($southJsonPath), true);
    $nc    = json_decode((string)file_get_contents($ncJsonPath), true);
    if (!is_array($south) || !is_array($nc)) {
        throw new RuntimeException('Invalid Wave 1 hotel expansion JSON content.');
    }

    $southHotels = $south['verified_new_hotels'] ?? [];
    $ncHotels    = $nc['verified_new_hotels'] ?? [];
    if (count($southHotels) !== 79 || count($ncHotels) !== 88) {
        throw new RuntimeException(sprintf('Expected 79 South + 88 North/Central hotels, got %d + %d', count($southHotels), count($ncHotels)));
    }

    $binhDuongTinhId = (int)$pdo->query("SELECT Ma_Tinh_Thanh FROM TINH_THANH WHERE Slug = 'binh-duong' LIMIT 1")->fetchColumn();
    if ($binhDuongTinhId <= 0) {
        throw new RuntimeException('Bình Dương row missing from TINH_THANH.');
    }

    // Build 4-way dedup lookup tables from live KHACHSAN
    $existing = $pdo->query(
        "SELECT Ma_Khach_San, Ma_Tinh_Thanh, Ten_Khach_San, Slug, Dia_Chi, Osm_Id, Wikidata_Qid
         FROM KHACHSAN"
    )->fetchAll(PDO::FETCH_ASSOC);

    $bySlug     = [];
    $byOsm      = [];
    $byWiki     = [];
    $byNameCity = [];
    $byNameAddr = [];
    foreach ($existing as $e) {
        $id = (int)$e['Ma_Khach_San'];
        $bySlug[strtolower(trim((string)$e['Slug']))] = $id;
        if (!empty($e['Osm_Id'])) {
            $byOsm[strtolower(trim((string)$e['Osm_Id']))] = $id;
        }
        if (!empty($e['Wikidata_Qid'])) {
            $byWiki[strtoupper(trim((string)$e['Wikidata_Qid']))] = $id;
        }
        $nKey = boBc176NormKey((string)$e['Ten_Khach_San']);
        $aKey = boBc176NormKey((string)$e['Dia_Chi']);
        $byNameCity[$nKey . '|' . (int)$e['Ma_Tinh_Thanh']] = $id;
        $byNameAddr[$nKey . '|' . $aKey] = $id;
    }

    // Strictly verified OSM amenity token -> existing TIENNGHI.Ma_Tien_Nghi
    $amenityMap = [
        'wifi'             => 1,
        'free_wifi'        => 1,
        'swimming_pool'    => 2,
        'air_conditioning' => 5,
        'bar'              => 25,
    ];

    $stInsHotel = $pdo->prepare(
        "INSERT INTO KHACHSAN
            (Ma_Doi_Tac, Ma_Tinh_Thanh, Khu_Vuc_Du_Lich, Ten_Khach_San, Slug, Dia_Chi,
             Mo_Ta_Ngan, Mo_Ta_Chi_Tiet, Loai_Hinh, So_Sao, Diem_Danh_Gia, So_Luong_Danh_Gia,
             Vi_Do, Kinh_Do, Toa_Do_Uoc_Luong, Muc_Do_Chinh_Xac_Toa_Do, Nguon_Toa_Do,
             Osm_Id, Wikidata_Qid, Ngay_Xac_Minh_Toa_Do, Ngay_Xac_Minh_Ho_So,
             Website_Nguon, So_Dien_Thoai_Cong_Khai, Nguon_Du_Lieu,
             Trang_Thai, Noi_Bat, An_Danh_Muc_Chinh)
         VALUES
            (NULL, :ma_tt, :khu_vuc, :ten, :slug, :dia_chi,
             :mo_ta_ngan, :mo_ta_ct, :loai_hinh, :so_sao, 0.0, 0,
             :vi_do, :kinh_do, 0, 'chinh_xac', :nguon_td,
             :osm_id, :wiki_qid, :ngay_xm_td, :ngay_xm_hs,
             :website, :phone, :nguon_dl,
             'reference', 0, 0)"
    );
    $stInsAmen = $pdo->prepare("INSERT IGNORE INTO KHACHSAN_TIENNGHI (Ma_Khach_San, Ma_Tien_Nghi) VALUES (:ks, :tn)");
    $stGetSlug = $pdo->prepare("SELECT Slug FROM KHACHSAN WHERE Ma_Khach_San = :ks");

    $allCombined = [];
    foreach ($southHotels as $idx => $h) {
        $h['_source_batch'] = 'SOUTH_HOTELS_AND_LANDMARKS_BC176';
        $h['_region_group'] = (string)($h['region_group'] ?? $h['khu_vuc_du_lich'] ?? '');
        $allCombined[] = $h;
    }
    foreach ($ncHotels as $idx => $h) {
        $h['_source_batch'] = 'NORTH_CENTRAL_HOTELS_AND_LANDMARKS_BC176';
        $h['_region_group'] = (string)($h['khu_vuc_du_lich'] ?? '');
        $allCombined[] = $h;
    }

    $insertedCount    = 0;
    $existingMatched  = 0;
    $amenitiesLinked  = 0;
    $byRegionCounts   = [];
    $byTypeCounts     = [];
    $manifestRecords  = [];

    foreach ($allCombined as $idx => $h) {
        $ten        = boBc176Truncate((string)$h['ten_khach_san'], 200);
        $diaChi     = boBc176Truncate((string)$h['address_verified'], 255);
        $loaiHinh   = trim((string)$h['loai_hinh']);
        $khuVuc     = trim((string)($h['khu_vuc_du_lich'] ?? $h['_region_group']));
        $regGroup   = trim((string)$h['_region_group']);
        $zone       = trim((string)($h['tourist_zone'] ?? $khuVuc));
        $maTinh     = (isset($h['ma_tinh_thanh']) && $h['ma_tinh_thanh'] !== null && (int)$h['ma_tinh_thanh'] > 0)
            ? (int)$h['ma_tinh_thanh']
            : $binhDuongTinhId;
        $maDvhc     = (int)($h['ma_dvhc'] ?? 0);
        $lat        = (float)$h['lat'];
        $lon        = (float)$h['lon'];
        $latStr     = number_format($lat, 7, '.', '');
        $lonStr     = number_format($lon, 7, '.', '');
        $osmRef     = boBc176Truncate(isset($h['osm_ref']) ? (string)$h['osm_ref'] : null, 40);
        $wikiQid    = boBc176Truncate(isset($h['wikidata_id']) ? (string)$h['wikidata_id'] : null, 32);
        $website    = boBc176Truncate(isset($h['official_website']) ? (string)$h['official_website'] : null, 500);
        $phone      = boBc176Truncate(isset($h['phone_public']) ? (string)$h['phone_public'] : null, 40);
        $stars      = (isset($h['stars_verified']) && $h['stars_verified'] !== null && (int)$h['stars_verified'] >= 1 && (int)$h['stars_verified'] <= 5)
            ? (int)$h['stars_verified']
            : null;
        $coordSrc   = (string)($h['coord_source'] ?? 'osm');
        $nguonTd    = ($coordSrc === 'wikidata') ? 'Wikidata (CC0)' : 'OpenStreetMap Overpass/Nominatim (ODbL)';
        $verDate    = (string)($h['verified_date'] ?? '2026-12-07');
        $nguonDl    = 'verified_directory_reference | BC176 ' . ($coordSrc === 'wikidata' ? 'Wikidata' : 'OSM/Wikidata') . ' (' . $verDate . ')';

        $baseSlug   = boBc176Slugify((string)$ten, 170);
        $nKey       = boBc176NormKey((string)$ten);
        $aKey       = boBc176NormKey((string)$diaChi);

        // 4-way dedup check
        $matchedId = null;
        if ($osmRef !== null && isset($byOsm[strtolower($osmRef)])) {
            $matchedId = $byOsm[strtolower($osmRef)];
        } elseif ($wikiQid !== null && isset($byWiki[strtoupper($wikiQid)])) {
            $matchedId = $byWiki[strtoupper($wikiQid)];
        } elseif (isset($byNameCity[$nKey . '|' . $maTinh])) {
            $matchedId = $byNameCity[$nKey . '|' . $maTinh];
        } elseif (isset($byNameAddr[$nKey . '|' . $aKey])) {
            $matchedId = $byNameAddr[$nKey . '|' . $aKey];
        }

        if ($matchedId !== null) {
            $ksId = $matchedId;
            $stGetSlug->execute([':ks' => $ksId]);
            $assignedSlug = (string)$stGetSlug->fetchColumn();
            $existingMatched++;
        } else {
            // Ensure globally unique slug
            $slug = $baseSlug;
            if (isset($bySlug[$slug])) {
                $slug = boBc176Slugify($baseSlug . '-' . $khuVuc, 200);
            }
            $suffix = 2;
            while (isset($bySlug[$slug])) {
                $slug = boBc176Slugify($baseSlug . '-' . $khuVuc . '-' . $suffix, 210);
                $suffix++;
            }

            $srcLabel = [];
            if ($osmRef !== null) {
                $srcLabel[] = 'OSM ' . $osmRef;
            }
            if ($wikiQid !== null) {
                $srcLabel[] = 'Wikidata ' . $wikiQid;
            }
            $provStr = implode(' / ', $srcLabel);

            $moTaNgan = boBc176Truncate(sprintf(
                '%s (%s) tọa lạc tại %s (khu vực %s). Hồ sơ tham khảo danh mục đã xác minh tọa độ từ %s; hiện nhận gửi yêu cầu tư vấn đặt phòng.',
                (string)$ten,
                $loaiHinh,
                (string)$diaChi,
                $zone,
                $provStr !== '' ? $provStr : 'OpenStreetMap / Wikidata'
            ), 500);

            $moTaCt = sprintf(
                "%s là cơ sở lưu trú loại hình %s tại %s, khu vực %s (%s). Tọa độ địa lý (%s, %s) được xác minh trực tiếp từ nguồn mở %s ngày %s. Cơ sở hiện ở trạng thái hồ sơ tham khảo danh mục (verified_directory_reference), chưa mở bán trực tuyến tự động và không hiển thị giá/tồn phòng ước đoán cho đến khi đối tác ký kết và xác thực đầy đủ.",
                (string)$ten,
                $loaiHinh,
                (string)$diaChi,
                $zone,
                $khuVuc,
                $latStr,
                $lonStr,
                $provStr !== '' ? $provStr : 'OpenStreetMap / Wikidata',
                $verDate
            );

            $stInsHotel->execute([
                ':ma_tt'      => $maTinh,
                ':khu_vuc'    => $khuVuc,
                ':ten'        => $ten,
                ':slug'       => $slug,
                ':dia_chi'    => $diaChi,
                ':mo_ta_ngan' => $moTaNgan,
                ':mo_ta_ct'   => $moTaCt,
                ':loai_hinh'  => $loaiHinh,
                ':so_sao'     => $stars,
                ':vi_do'      => $latStr,
                ':kinh_do'    => $lonStr,
                ':nguon_td'   => $nguonTd,
                ':osm_id'     => $osmRef,
                ':wiki_qid'   => $wikiQid,
                ':ngay_xm_td' => $verDate . ' 00:00:00',
                ':ngay_xm_hs' => $verDate,
                ':website'    => $website,
                ':phone'      => $phone,
                ':nguon_dl'   => $nguonDl,
            ]);
            $ksId = (int)$pdo->lastInsertId();
            $assignedSlug = $slug;
            $insertedCount++;

            // Register into dedup maps immediately
            $bySlug[$slug] = $ksId;
            if ($osmRef !== null) {
                $byOsm[strtolower($osmRef)] = $ksId;
            }
            if ($wikiQid !== null) {
                $byWiki[strtoupper($wikiQid)] = $ksId;
            }
            $byNameCity[$nKey . '|' . $maTinh] = $ksId;
            $byNameAddr[$nKey . '|' . $aKey]   = $ksId;
        }

        // Link ONLY verified OSM amenities present in JSON
        $linkedTnIds = [];
        foreach (($h['amenities_verified'] ?? []) as $aToken) {
            $tok = strtolower(trim((string)$aToken));
            if (isset($amenityMap[$tok])) {
                $tnId = $amenityMap[$tok];
                if (!in_array($tnId, $linkedTnIds, true)) {
                    $stInsAmen->execute([':ks' => $ksId, ':tn' => $tnId]);
                    $amenitiesLinked += $stInsAmen->rowCount();
                    $linkedTnIds[] = $tnId;
                }
            }
        }

        $byRegionCounts[$regGroup] = ($byRegionCounts[$regGroup] ?? 0) + 1;
        $byTypeCounts[$loaiHinh]   = ($byTypeCounts[$loaiHinh] ?? 0) + 1;

        $manifestRecords[] = [
            'seq'                        => $idx + 1,
            'Ma_Khach_San'               => $ksId,
            'Ten_Khach_San'              => $ten,
            'Slug'                       => $assignedSlug,
            'Loai_Hinh'                  => $loaiHinh,
            'Ma_Tinh_Thanh'              => $maTinh,
            'Ma_DVHC'                    => $maDvhc > 0 ? $maDvhc : null,
            'region_group'               => $regGroup,
            'Khu_Vuc_Du_Lich'            => $khuVuc,
            'tourist_zone'               => $zone,
            'Dia_Chi'                    => $diaChi,
            'lat'                        => $lat,
            'lon'                        => $lon,
            'Toa_Do_Uoc_Luong'           => 0,
            'Trang_Thai'                 => 'reference',
            'An_Danh_Muc_Chinh'          => 0,
            'data_status'                => 'verified_directory_reference',
            'So_Sao'                     => $stars,
            'Osm_Id'                     => $osmRef,
            'Wikidata_Qid'               => $wikiQid,
            'Website_Nguon'              => $website,
            'So_Dien_Thoai_Cong_Khai'    => $phone,
            'coord_source'               => $coordSrc,
            'amenities_verified'         => array_values($h['amenities_verified'] ?? []),
            'tiennghi_ids_linked'        => $linkedTnIds,
            'wikimedia_image_file'       => $h['wikimedia_image_file'] ?? null,
            'wikimedia_license'          => $h['wikimedia_license'] ?? null,
            'wikimedia_license_url'      => $h['wikimedia_license_url'] ?? null,
            'wikimedia_image_url'        => $h['wikimedia_image_url'] ?? null,
            'wikimedia_source_page'      => $h['wikimedia_source_page'] ?? null,
            'wikimedia_author'           => $h['wikimedia_author'] ?? null,
            'wikimedia_image_dimensions' => $h['wikimedia_image_dimensions'] ?? null,
            'source_batch'               => $h['_source_batch'],
            'verified_date'              => $verDate,
        ];
    }

    return [
        'total_catalog_entries' => count($manifestRecords),
        'hotels_inserted'       => $insertedCount,
        'hotels_existing_dedup' => $existingMatched,
        'amenities_rows_added'  => $amenitiesLinked,
        'by_region'             => $byRegionCounts,
        'by_loai_hinh'          => $byTypeCounts,
        'records'               => $manifestRecords,
    ];
}

// ============================================================================
// SECTION 7: Safety Invariants & Least-Privilege Grants Verification
// ============================================================================

function boBc176VerifyInvariantsAndGrants(PDO $pdo, array $newHotelIds): array
{
    $checks = [];

    $commercialImg = (int)$pdo->query(
        "SELECT COUNT(*) FROM QUAN_TRI_BAN_QUYEN_ANH WHERE Trang_Thai_Ban_Quyen = 'commercial_verified' OR Da_Xac_Minh_Thuong_Mai = 1"
    )->fetchColumn();
    $checks['commercial_verified_images_eq_0'] = ['pass' => ($commercialImg === 0), 'actual' => $commercialImg, 'expected' => 0];

    $lpImgApproved = (int)$pdo->query("SELECT COUNT(*) FROM LOAI_PHONG WHERE Xac_Nhan_Quyen_Hinh_Anh = 1")->fetchColumn();
    $checks['loai_phong_image_rights_eq_0'] = ['pass' => ($lpImgApproved === 0), 'actual' => $lpImgApproved, 'expected' => 0];

    $loyaltyActive = (int)$pdo->query("SELECT COUNT(*) FROM cau_hinh_hang_thanh_vien WHERE Kich_Hoat = 1")->fetchColumn();
    $checks['loyalty_tiers_active_eq_0'] = ['pass' => ($loyaltyActive === 0), 'actual' => $loyaltyActive, 'expected' => 0];

    $hiddenDemo = (int)$pdo->query("SELECT COUNT(*) FROM KHACHSAN WHERE Trang_Thai = 'active' AND An_Danh_Muc_Chinh = 1")->fetchColumn();
    $checks['hidden_active_demos_eq_46'] = ['pass' => ($hiddenDemo === 46), 'actual' => $hiddenDemo, 'expected' => 46];

    $publicActive = (int)$pdo->query("SELECT COUNT(*) FROM KHACHSAN WHERE Trang_Thai = 'active' AND An_Danh_Muc_Chinh = 0")->fetchColumn();
    $checks['public_active_bookable_eq_4'] = ['pass' => ($publicActive === 4), 'actual' => $publicActive, 'expected' => 4];

    $publicRef = (int)$pdo->query("SELECT COUNT(*) FROM KHACHSAN WHERE Trang_Thai = 'reference' AND An_Danh_Muc_Chinh = 0")->fetchColumn();
    $checks['public_reference_hotels_eq_292'] = ['pass' => ($publicRef === 292), 'actual' => $publicRef, 'expected' => 292];

    $estCoords = (int)$pdo->query("SELECT COUNT(*) FROM KHACHSAN WHERE Trang_Thai IN ('active','reference') AND An_Danh_Muc_Chinh = 0 AND Toa_Do_Uoc_Luong = 1")->fetchColumn();
    $checks['estimated_coords_reduced_21_to_20'] = ['pass' => ($estCoords === 20), 'actual' => $estCoords, 'expected' => 20];

    $ks236Est = (int)$pdo->query("SELECT Toa_Do_Uoc_Luong FROM KHACHSAN WHERE Ma_Khach_San = 236")->fetchColumn();
    $checks['ks236_exact_osm_verified'] = ['pass' => ($ks236Est === 0), 'actual' => $ks236Est, 'expected' => 0];

    $lmCount = (int)$pdo->query("SELECT COUNT(*) FROM dia_danh_du_lich WHERE Trang_Thai = 'active'")->fetchColumn();
    $checks['landmarks_active_eq_41'] = ['pass' => ($lmCount === 41), 'actual' => $lmCount, 'expected' => 41];

    $bedTypesCount = (int)$pdo->query("SELECT COUNT(*) FROM loai_giuong_chuan")->fetchColumn();
    $checks['canonical_bed_types_eq_7'] = ['pass' => ($bedTypesCount === 7), 'actual' => $bedTypesCount, 'expected' => 7];

    $lpTotal = (int)$pdo->query("SELECT COUNT(*) FROM LOAI_PHONG")->fetchColumn();
    $checks['loai_phong_total_eq_563'] = ['pass' => ($lpTotal === 563), 'actual' => $lpTotal, 'expected' => 563];

    $lpWithBeds = (int)$pdo->query("SELECT COUNT(DISTINCT Ma_Loai_Phong) FROM loai_phong_giuong")->fetchColumn();
    $checks['loai_phong_with_structured_beds_eq_560'] = ['pass' => ($lpWithBeds === 560), 'actual' => $lpWithBeds, 'expected' => 560];

    // Verify ZERO fake rooms/prices/stock/reviews/partners/active status on all 167 new hotels
    $inNew = implode(',', array_map('intval', $newHotelIds));
    $badNewStatus = (int)$pdo->query(
        "SELECT COUNT(*) FROM KHACHSAN WHERE Ma_Khach_San IN ($inNew) AND (Trang_Thai <> 'reference' OR An_Danh_Muc_Chinh <> 0 OR Toa_Do_Uoc_Luong <> 0 OR Ma_Doi_Tac IS NOT NULL OR So_Luong_Danh_Gia <> 0)"
    )->fetchColumn();
    $checks['new_167_strictly_verified_reference'] = ['pass' => ($badNewStatus === 0), 'actual' => $badNewStatus, 'expected' => 0];

    $newRooms = (int)$pdo->query("SELECT COUNT(*) FROM LOAI_PHONG WHERE Ma_Khach_San IN ($inNew)")->fetchColumn();
    $checks['new_167_zero_fake_rooms'] = ['pass' => ($newRooms === 0), 'actual' => $newRooms, 'expected' => 0];

    $newReviews = (int)$pdo->query("SELECT COUNT(*) FROM DANHGIA WHERE Ma_Khach_San IN ($inNew)")->fetchColumn();
    $checks['new_167_zero_fake_reviews'] = ['pass' => ($newReviews === 0), 'actual' => $newReviews, 'expected' => 0];

    // Check grants for bookingone_app@localhost & bookingone_ai_ro@localhost (redact password hashes in proof JSON)
    $redactGrant = function (string $g): string {
        return (string)preg_replace("/IDENTIFIED BY PASSWORD '[^']+'/i", "IDENTIFIED BY PASSWORD '<REDACTED>'", $g);
    };
    $appGrants = array_map($redactGrant, $pdo->query("SHOW GRANTS FOR 'bookingone_app'@'localhost'")->fetchAll(PDO::FETCH_COLUMN));
    $aiGrants  = array_map($redactGrant, $pdo->query("SHOW GRANTS FOR 'bookingone_ai_ro'@'localhost'")->fetchAll(PDO::FETCH_COLUMN));

    $aiHasWrite = false;
    foreach ($aiGrants as $g) {
        if (preg_match('/\b(INSERT|UPDATE|DELETE|ALTER|DROP|CREATE|ALL PRIVILEGES)\b/i', (string)$g)) {
            $aiHasWrite = true;
        }
    }
    $checks['bookingone_ai_ro_strictly_readonly'] = ['pass' => (!$aiHasWrite), 'actual' => $aiHasWrite ? 'HAS_WRITE' : 'READ_ONLY', 'expected' => 'READ_ONLY'];

    $appText = implode("\n", $appGrants);
    $appOk = (strpos($appText, 'loai_giuong_chuan') !== false && strpos($appText, 'loai_phong_giuong') !== false && strpos($appText, 'dia_danh_du_lich') !== false);
    $checks['bookingone_app_new_table_grants'] = ['pass' => $appOk, 'actual' => $appOk, 'expected' => true];

    $aiText = implode("\n", $aiGrants);
    $aiOk = (strpos($aiText, 'loai_giuong_chuan') !== false && strpos($aiText, 'loai_phong_giuong') !== false && strpos($aiText, 'dia_danh_du_lich') !== false);
    $checks['bookingone_ai_ro_new_table_grants'] = ['pass' => $aiOk, 'actual' => $aiOk, 'expected' => true];

    $allPass = true;
    foreach ($checks as $c) {
        if (empty($c['pass'])) {
            $allPass = false;
        }
    }

    return [
        'all_passed'              => $allPass,
        'checks'                  => $checks,
        'bookingone_app_grants'   => $appGrants,
        'bookingone_ai_ro_grants' => $aiGrants,
    ];
}

// ============================================================================
// SECTION 8: Main Execution Flow
// ============================================================================

try {
    $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $dbHost, $dbPort, $dbName);
    $pdo = new PDO($dsn, $dbUser, $dbPass, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci",
    ]);

    $startedAt = date('c');
    $beforeSnap = boBc176CaptureDbSnapshot($pdo);

    echo "=== BC176 Stage 2A-1 Migration Runner ===\n";
    echo "DB: {$dbName} @ {$dbHost}:{$dbPort} | Started: {$startedAt}\n";

    // 1. Execute SQL migrations 01..03
    $sqlFiles = [
        $databaseDir . DIRECTORY_SEPARATOR . 'bc176_01_room_bed_occupancy_schema.sql',
        $databaseDir . DIRECTORY_SEPARATOR . 'bc176_02_landmarks_and_6region_hotels.sql',
        $databaseDir . DIRECTORY_SEPARATOR . 'bc176_03_image_governance_v22_schema.sql',
    ];
    $sqlResults = [];
    $sqlDmlTotal = 0;
    foreach ($sqlFiles as $sf) {
        $res = boBc176ExecuteSqlFile($pdo, $sf);
        $sqlResults[] = $res;
        $sqlDmlTotal += (int)$res['dml_rows_changed'];
        echo sprintf(
            "[SQL] %s -> stmts=%d dml_changed=%d skips=%d status=%s\n",
            $res['file'],
            $res['statements_run'],
            $res['dml_rows_changed'],
            $res['skip_notes_count'],
            (string)$res['status_marker']
        );
    }

    // 2. Backfill all 557 existing LOAI_PHONG rows
    $auditPath = $evidenceDir . DIRECTORY_SEPARATOR . '02_room_bed_audit' . DIRECTORY_SEPARATOR . 'ROOM_BED_OCCUPANCY_AUDIT_BC176.json';
    $backfillStats = boBc176BackfillExisting557Rooms($pdo, $auditPath);
    echo sprintf(
        "[BACKFILL 557] processed=%d bed_mutations=%d lp_mutations=%d (35_fixes=%d, 94_verify=%d, 130_hidden=%d, 298_keep=%d)\n",
        $backfillStats['total_processed'],
        $backfillStats['bed_row_mutations'],
        $backfillStats['lp_row_mutations'],
        $backfillStats['deterministic_35'],
        $backfillStats['verify_94'],
        $backfillStats['hidden_demo_130'],
        $backfillStats['keep_valid_298']
    );

    // 3. Seed 6 controlled QA scenario rooms strictly on internal #1..#4
    $qaStats = boBc176SeedQaScenarioRooms($pdo);
    echo sprintf(
        "[QA ROOMS #1..#4] total=%d inserted=%d bed_mut=%d amen=%d phong_ton=%d gia_phong=%d\n",
        $qaStats['qa_rooms_count'],
        $qaStats['qa_rooms_inserted'],
        $qaStats['qa_bed_row_mutations'],
        $qaStats['qa_amenities_inserted'],
        $qaStats['qa_phong_ton_inserted'],
        $qaStats['qa_gia_phong_inserted']
    );

    // 4. Ingest all 167 verified 6-region hotels + verified OSM amenities
    $southPath = $evidenceDir . DIRECTORY_SEPARATOR . '03_hotel_expansion' . DIRECTORY_SEPARATOR . 'SOUTH_HOTELS_AND_LANDMARKS_BC176.json';
    $ncPath    = $evidenceDir . DIRECTORY_SEPARATOR . '03_hotel_expansion' . DIRECTORY_SEPARATOR . 'NORTH_CENTRAL_HOTELS_AND_LANDMARKS_BC176.json';
    $hotelStats = boBc176SeedVerified6RegionHotels($pdo, $southPath, $ncPath);
    echo sprintf(
        "[167 HOTELS] total=%d inserted=%d dedup_existing=%d amenities_added=%d\n",
        $hotelStats['total_catalog_entries'],
        $hotelStats['hotels_inserted'],
        $hotelStats['hotels_existing_dedup'],
        $hotelStats['amenities_rows_added']
    );

    // 5. Verify all invariants & grants
    $newHotelIds = array_column($hotelStats['records'], 'Ma_Khach_San');
    $verification = boBc176VerifyInvariantsAndGrants($pdo, $newHotelIds);
    $afterSnap = boBc176CaptureDbSnapshot($pdo);

    $totalMutationsThisRun = $sqlDmlTotal
        + (int)$backfillStats['bed_row_mutations']
        + (int)$backfillStats['lp_row_mutations']
        + (int)$qaStats['qa_rooms_inserted']
        + (int)$qaStats['qa_bed_row_mutations']
        + (int)$qaStats['qa_amenities_inserted']
        + (int)$qaStats['qa_phong_ton_inserted']
        + (int)$qaStats['qa_gia_phong_inserted']
        + (int)$hotelStats['hotels_inserted']
        + (int)$hotelStats['amenities_rows_added'];

    echo sprintf(
        "[VERIFY] all_passed=%s | total_mutations_this_run=%d | tables=%d views=%d fks=%d indexes=%d\n",
        $verification['all_passed'] ? 'TRUE' : 'FALSE',
        $totalMutationsThisRun,
        $afterSnap['base_tables'],
        $afterSnap['views'],
        $afterSnap['foreign_keys'],
        $afterSnap['unique_indexes']
    );

    if (!$verification['all_passed']) {
        foreach ($verification['checks'] as $ck => $cv) {
            if (empty($cv['pass'])) {
                echo "  FAIL: {$ck} actual=" . json_encode($cv['actual']) . " expected=" . json_encode($cv['expected']) . "\n";
            }
        }
        throw new RuntimeException('One or more BC176 safety invariants failed!');
    }

    // 6. Write HOTEL_EXPANSION_SOURCE_MANIFEST_BC176.json (for bc176-w2-img-library & audit trail)
    $landmarksRows = $pdo->query(
        "SELECT Ma_Dia_Danh, Ma_Code, Ma_Tinh_Thanh, Ma_DVHC, Ten_Dia_Danh, Ten_Tieng_Anh, Slug,
                Loai_Dia_Danh, Khu_Vuc_Du_Lich, Vi_Do, Kinh_Do, Ban_Kinh_Mac_Dinh_Km,
                Osm_Ref, Wikidata_Qid, Ngay_Xac_Minh
         FROM dia_danh_du_lich
         ORDER BY Ma_Dia_Danh ASC"
    )->fetchAll(PDO::FETCH_ASSOC);

    $manifestPath = $evidenceDir . DIRECTORY_SEPARATOR . '03_hotel_expansion' . DIRECTORY_SEPARATOR . 'HOTEL_EXPANSION_SOURCE_MANIFEST_BC176.json';
    $manifestPayload = [
        'manifest_id'       => 'HOTEL_EXPANSION_SOURCE_MANIFEST_BC176',
        'generated_at'      => date('c'),
        'generated_by'      => 'bc176-w2-db-catalog (database/run_bc176_migrations.php)',
        'database'          => $dbName,
        'integrity_guarantees' => [
            'all_167_inserted_as_verified_directory_reference' => true,
            'zero_fabricated_rooms_prices_inventory_reviews_stars_contracts' => true,
            'all_167_exact_verified_coords_toa_do_uoc_luong_0' => true,
            'ks_236_upgraded_to_osm_node_4369429494' => true,
            'remaining_estimated_coords_honestly_kept' => 20,
            'hidden_active_demos_untouched' => 46,
            'binh_duong_tinh_thanh_id' => (int)$pdo->query("SELECT Ma_Tinh_Thanh FROM TINH_THANH WHERE Slug = 'binh-duong'")->fetchColumn(),
        ],
        'summary' => [
            'total_new_verified_hotels'         => count($hotelStats['records']),
            'by_region'                         => $hotelStats['by_region'],
            'by_loai_hinh'                      => $hotelStats['by_loai_hinh'],
            'with_wikimedia_image_file'         => count(array_filter($hotelStats['records'], function (array $r): bool { return !empty($r['wikimedia_image_file']); })),
            'with_verified_stars'               => count(array_filter($hotelStats['records'], function (array $r): bool { return $r['So_Sao'] !== null; })),
            'with_osm_id'                       => count(array_filter($hotelStats['records'], function (array $r): bool { return !empty($r['Osm_Id']); })),
            'with_wikidata_qid'                 => count(array_filter($hotelStats['records'], function (array $r): bool { return !empty($r['Wikidata_Qid']); })),
            'total_verified_landmarks_in_db'    => count($landmarksRows),
            'ma_khach_san_min'                  => min($newHotelIds),
            'ma_khach_san_max'                  => max($newHotelIds),
        ],
        'hotels'    => $hotelStats['records'],
        'landmarks' => $landmarksRows,
    ];
    file_put_contents($manifestPath, json_encode($manifestPayload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");

    // 7. Write/Update MIGRATION_EXECUTION_PROOF_BC176.json preserving Run #1 & Run #2 history
    $proofPath = $evidenceDir . DIRECTORY_SEPARATOR . '02_room_bed_audit' . DIRECTORY_SEPARATOR . 'MIGRATION_EXECUTION_PROOF_BC176.json';
    $priorProof = is_file($proofPath) ? json_decode((string)file_get_contents($proofPath), true) : null;
    $existingRuns = (is_array($priorProof) && is_array($priorProof['runs'] ?? null)) ? $priorProof['runs'] : [];
    $baselineBeforeRun1 = (is_array($priorProof) && is_array($priorProof['baseline_before_run_1'] ?? null))
        ? $priorProof['baseline_before_run_1']
        : $beforeSnap;

    $runNum = count($existingRuns) + 1;
    $thisRunEntry = [
        'run_number'              => $runNum,
        'started_at'              => $startedAt,
        'completed_at'            => date('c'),
        'errors_count'            => 0,
        'total_mutations'         => $totalMutationsThisRun,
        'sql_migrations'          => $sqlResults,
        'backfill_557_summary'    => $backfillStats,
        'qa_scenario_rooms_1_to_4'=> [
            'qa_rooms_count'        => $qaStats['qa_rooms_count'],
            'qa_rooms_inserted'     => $qaStats['qa_rooms_inserted'],
            'qa_bed_row_mutations'  => $qaStats['qa_bed_row_mutations'],
            'qa_amenities_inserted' => $qaStats['qa_amenities_inserted'],
            'qa_phong_ton_inserted' => $qaStats['qa_phong_ton_inserted'],
            'qa_gia_phong_inserted' => $qaStats['qa_gia_phong_inserted'],
            'rolling_window'        => $qaStats['rolling_window'],
            'rolling_days_per_room' => $qaStats['rolling_days_per_room'],
        ],
        'hotels_167_summary'      => [
            'total_catalog_entries' => $hotelStats['total_catalog_entries'],
            'hotels_inserted'       => $hotelStats['hotels_inserted'],
            'hotels_existing_dedup' => $hotelStats['hotels_existing_dedup'],
            'amenities_rows_added'  => $hotelStats['amenities_rows_added'],
            'by_region'             => $hotelStats['by_region'],
            'by_loai_hinh'          => $hotelStats['by_loai_hinh'],
        ],
    ];
    $existingRuns[] = $thisRunEntry;

    $idempotencyVerified = false;
    foreach ($existingRuns as $er) {
        if ((int)($er['run_number'] ?? 0) >= 2 && (int)($er['errors_count'] ?? 1) === 0 && (int)($er['total_mutations'] ?? 1) === 0) {
            $idempotencyVerified = true;
        }
    }

    $proofPayload = [
        'proof_id'                 => 'MIGRATION_EXECUTION_PROOF_BC176',
        'generated_by'             => 'bc176-w2-db-catalog',
        'database'                 => $dbName,
        'latest_run_at'            => date('c'),
        'total_runs_recorded'      => count($existingRuns),
        'idempotency_verified'     => $idempotencyVerified,
        'baseline_before_run_1'    => $baselineBeforeRun1,
        'after_latest_run'         => $afterSnap,
        'delta_summary'            => [
            'base_tables_added'          => $afterSnap['base_tables'] - $baselineBeforeRun1['base_tables'],
            'foreign_keys_added'         => $afterSnap['foreign_keys'] - $baselineBeforeRun1['foreign_keys'],
            'unique_indexes_added'       => $afterSnap['unique_indexes'] - $baselineBeforeRun1['unique_indexes'],
            'tinh_thanh_added'           => $afterSnap['tinh_thanh_count'] - $baselineBeforeRun1['tinh_thanh_count'],
            'khachsan_added'             => $afterSnap['khachsan_total'] - $baselineBeforeRun1['khachsan_total'],
            'estimated_coords_delta'     => $afterSnap['khachsan_public_estimated_coords'] - $baselineBeforeRun1['khachsan_public_estimated_coords'],
            'loai_phong_added_qa_only'   => $afterSnap['loai_phong_total'] - $baselineBeforeRun1['loai_phong_total'],
            'loai_phong_giuong_rows'     => $afterSnap['loai_phong_giuong_count'],
            'landmarks_added'            => $afterSnap['dia_danh_du_lich_count'] - $baselineBeforeRun1['dia_danh_du_lich_count'],
        ],
        'qa_scenario_rooms_assigned' => $qaStats['rooms'],
        'invariants_and_grants'      => $verification,
        'runs'                       => $existingRuns,
    ];
    file_put_contents($proofPath, json_encode($proofPayload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");

    echo "Wrote manifest: {$manifestPath}\n";
    echo "Wrote proof:    {$proofPath}\n";
    echo "=== RUN #{$runNum} COMPLETE (0 ERRORS, {$totalMutationsThisRun} MUTATIONS) ===\n";
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'FATAL ERROR: ' . $e->getMessage() . "\n");
    exit(1);
}

<?php
declare(strict_types=1);

/**
 * BC178 Wave 2A-1 Idempotent Database Migration Runner:
 *  - SQL 01: Additive schema prep ('phuong_xa' ENUM on KHACHSAN.Muc_Do_Chinh_Xac_Toa_Do,
 *            VARCHAR(500) widening on LOAI_PHONG.Chinh_Sach_Tuoi_Tre_Em) +
 *            Honest Coord Audit Revert on KS#257 & KS#265 (285 -> 283 exact / 11 -> 13 est)
 *  - SQL 02: Additive Support & PDPL schema on LIEN_HE_HOTRO (Phan_Loai, Muc_Do_Uu_Tien,
 *            idx_lhht_phanloai_uutien, PRV-* auto-classification; fixes SUP-GAP-01)
 *  - Task 1: Insert +137 official-website verified new rooms across 21 newly roomed hotels
 *            (strictly Trang_Thai='active', Trang_Thai_Mo_Ban='tham_khao', So_Luong_Phong=0,
 *             Nguon_Xac_Minh_Du_Lieu='verified_official', Xac_Nhan_Quyen_Hinh_Anh=0,
 *             Gia_Tham_Khao_VND ONLY on 5 verbatim VND rooms #473, 0 PHONG_TON, 0 GIA_PHONG)
 *  - Task 2: Apply 198 verified official enrichments on existing BC177 rooms
 *            (ONLY explicitly verified keys: max_adults +33, max_children +31, total_cap +98,
 *             child_age_policy +113, beds +31 missing resolved + LP#880 upgrade;
 *             0 active/future booking conflicts; NEVER guesses max_adults from total_cap)
 *  - Proof : Writes evidence/bc178/02_room_completion/MIGRATION_EXECUTION_PROOF_BC178.json
 *            with exact assigned Ma_Loai_Phong IDs for all +137 new rooms & 198 enrichments,
 *            Run #1 vs Run #2 idempotency proof, and all safety invariants & grants checks.
 *
 * Strictly CLI-only. Sole DB: `ql_datphongkhachsan` (127.0.0.1:3306).
 *
 * Usage:
 *   C:\xampp\php\php.exe D:\Do_An_Tot_Nghiep\BookingOne\database\run_bc178_migrations.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo '403 Forbidden: CLI execution only.';
    exit(1);
}

date_default_timezone_set('Asia/Ho_Chi_Minh');

$dbHost = getenv('BC178_MIGRATE_DB_HOST') ?: '127.0.0.1';
$dbPort = getenv('BC178_MIGRATE_DB_PORT') ?: '3306';
$dbName = getenv('BC178_MIGRATE_DB_NAME') ?: 'ql_datphongkhachsan';
$dbUser = getenv('BC178_MIGRATE_DB_USER') ?: 'root';
$dbPass = getenv('BC178_MIGRATE_DB_PASS');
if ($dbPass === false) {
    $dbPass = '';
}

$databaseDir = __DIR__;
$projectRoot = dirname($databaseDir);
$roomEvidenceDir = $projectRoot . DIRECTORY_SEPARATOR . 'evidence' . DIRECTORY_SEPARATOR . 'bc178' . DIRECTORY_SEPARATOR . '02_room_completion';
$coordEvidenceDir = $projectRoot . DIRECTORY_SEPARATOR . 'evidence' . DIRECTORY_SEPARATOR . 'bc178' . DIRECTORY_SEPARATOR . '04_maps_and_coords';

const BC178_VERIFIED_DATE = '2026-12-07';
const BC178_MISSING_BED_TEXT = 'Đang cập nhật cấu hình giường';

// ============================================================================
// SECTION 1: Helper Utilities (SQL Splitter, Executor, Normalizers, Slugger)
// ============================================================================

/**
 * Split a SQL script into individual statements while respecting quotes & comments.
 *
 * @return string[]
 */
function boBc178SplitSqlStatements(string $sql): array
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
function boBc178ExecuteSqlFile(PDO $pdo, string $filePath): array
{
    if (!is_file($filePath)) {
        throw new RuntimeException('Migration file not found: ' . $filePath);
    }
    $raw = file_get_contents($filePath);
    if ($raw === false) {
        throw new RuntimeException('Cannot read migration file: ' . $filePath);
    }

    $statements = boBc178SplitSqlStatements($raw);
    $executed = 0;
    $skippedNotes = [];
    $affectedRows = 0;
    $ddlApplied = 0;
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

        $sawSkipInThisStmt = false;
        do {
            if ($stmt->columnCount() > 0) {
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                foreach ($rows as $row) {
                    if (isset($row['migration_note'])) {
                        $skippedNotes[] = (string)$row['migration_note'];
                        $sawSkipInThisStmt = true;
                    }
                    if (isset($row['migration_status'])) {
                        $statusMarker = (string)$row['migration_status'];
                    }
                }
            }
        } while ($stmt->nextRowset());

        if (preg_match('/^EXECUTE\s+stmt\b/i', $sql) && !$sawSkipInThisStmt) {
            $ddlApplied++;
        }

        $stmt->closeCursor();
    }

    return [
        'file'             => basename($filePath),
        'sha256'           => hash_file('sha256', $filePath),
        'statements_run'   => $executed,
        'ddl_applied'      => $ddlApplied,
        'dml_rows_changed' => $affectedRows,
        'skip_notes_count' => count($skippedNotes),
        'skip_notes'       => $skippedNotes,
        'status_marker'    => $statusMarker,
    ];
}

function boBc178StripVietnamese(string $text): string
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
        'Ù'=>'U','Ú'=>'U','Ụ'=>'U','Ủ'=>'U','Ũ'=>'U','Ư'=>'U','Ừ'=>'U','Ứ'=>'U','Ự'=>'U','Ử'=>'U','Ữ'=>'U',
        'Ỳ'=>'Y','Ý'=>'Y','Ỵ'=>'Y','Ỷ'=>'Y','Ỹ'=>'Y','Đ'=>'D',
        'ë'=>'e','ï'=>'i','ö'=>'o','ü'=>'u','ç'=>'c','ñ'=>'n','î'=>'i','û'=>'u',
        'Ë'=>'E','Ï'=>'I','Ö'=>'O','Ü'=>'U','Ç'=>'C','Ñ'=>'N',
    ];
    return strtr($text, $map);
}

function boBc178Slugify(string $text, int $maxLen = 170): string
{
    $ascii = strtolower(boBc178StripVietnamese($text));
    $slug = trim((string)preg_replace('/[^a-z0-9]+/', '-', $ascii), '-');
    if ($slug === '') {
        $slug = 'room-' . substr(md5($text), 0, 8);
    }
    if (strlen($slug) > $maxLen) {
        $slug = rtrim(substr($slug, 0, $maxLen), '-');
    }
    return $slug;
}

function boBc178Truncate(?string $val, int $maxLen): ?string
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

function boBc178ReadJsonFile(string $path): array
{
    if (!is_file($path)) {
        throw new RuntimeException('JSON input not found: ' . $path);
    }
    $raw = file_get_contents($path);
    if ($raw === false) {
        throw new RuntimeException('Cannot read JSON input: ' . $path);
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        throw new RuntimeException('Invalid JSON in ' . $path . ': ' . json_last_error_msg());
    }
    return $decoded;
}

function boBc178ColumnExists(PDO $pdo, string $tableLower, string $colLower): bool
{
    $st = $pdo->prepare(
        "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = :t AND LOWER(COLUMN_NAME) = :c"
    );
    $st->execute([':t' => strtolower($tableLower), ':c' => strtolower($colLower)]);
    return (int)$st->fetchColumn() > 0;
}

function boBc178ColumnInfo(PDO $pdo, string $tableLower, string $colLower): ?array
{
    $st = $pdo->prepare(
        "SELECT COLUMN_NAME, COLUMN_TYPE, CHARACTER_MAXIMUM_LENGTH, IS_NULLABLE, COLUMN_DEFAULT
         FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = :t AND LOWER(COLUMN_NAME) = :c"
    );
    $st->execute([':t' => strtolower($tableLower), ':c' => strtolower($colLower)]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function boBc178IndexExists(PDO $pdo, string $tableLower, string $idxLower): bool
{
    $st = $pdo->prepare(
        "SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = :t AND LOWER(INDEX_NAME) = :i"
    );
    $st->execute([':t' => strtolower($tableLower), ':i' => strtolower($idxLower)]);
    return (int)$st->fetchColumn() > 0;
}

function boBc178NormalizeHangPhongChuan(?string $raw): string
{
    static $map = [
        'Single Room'    => 'Single',
        'Double Room'    => 'Double',
        'Twin Room'      => 'Twin',
        'Triple Room'    => 'Triple',
        'Quadruple Room' => 'Quadruple',
    ];
    static $allowed = [
        'Standard'        => true,
        'Superior'        => true,
        'Deluxe'          => true,
        'Executive'       => true,
        'Suite'           => true,
        'Single'          => true,
        'Double'          => true,
        'Twin'            => true,
        'Triple'          => true,
        'Quadruple'       => true,
        'Family Room'     => true,
        'Family Suite'    => true,
        'Connecting Room' => true,
        'Studio'          => true,
        'Apartment'       => true,
        'Bungalow'        => true,
        'Villa'           => true,
    ];
    $val = trim((string)$raw);
    if (isset($map[$val])) {
        $val = $map[$val];
    }
    if (!isset($allowed[$val])) {
        throw new RuntimeException(sprintf('Invalid Hang_Phong_Chuan ENUM value: "%s"', $val));
    }
    return $val;
}

// ============================================================================
// SECTION 2: Canonical Bed Sync & Deterministic Loai_Giuong Formatter
// ============================================================================

function boBc178LoadBedMeta(PDO $pdo): array
{
    $codeToId = [];
    $idToMeta = [];
    $rows = $pdo->query(
        "SELECT Ma_Loai_Giuong, Ma_Code, Ten_Tieng_Viet, Thu_Tu_Hien_Thi FROM loai_giuong_chuan ORDER BY Thu_Tu_Hien_Thi ASC"
    )->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $r) {
        $id = (int)$r['Ma_Loai_Giuong'];
        $code = (string)$r['Ma_Code'];
        $codeToId[$code] = $id;
        $idToMeta[$id] = [
            'id'    => $id,
            'code'  => $code,
            'vi'    => (string)$r['Ten_Tieng_Viet'],
            'order' => (int)$r['Thu_Tu_Hien_Thi'],
        ];
    }
    if (count($codeToId) !== 7) {
        throw new RuntimeException('Expected 7 canonical bed types in loai_giuong_chuan, found ' . count($codeToId));
    }
    return ['codeToId' => $codeToId, 'idToMeta' => $idToMeta];
}

/**
 * Deterministically format Vietnamese Loai_Giuong summary from structured rows.
 * Matches BC176/BC177 & booking_khach_san/includes/functions.php ordering:
 *   Within each Nhom_Cau_Hinh: sorted by Thu_Tu_Hien_Thi, joined by ' + '.
 *   Across distinct Nhom_Cau_Hinh: joined by ' hoặc '.
 */
function boBc178FormatSyncedBedSummary(array $desiredNormRows, array $idToMeta): string
{
    if ($desiredNormRows === []) {
        return BC178_MISSING_BED_TEXT;
    }
    $byGroup = [];
    foreach ($desiredNormRows as $r) {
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
    foreach ($byGroup as $bidQtyMap) {
        uksort($bidQtyMap, static function (int $a, int $b) use ($idToMeta): int {
            return ((int)($idToMeta[$a]['order'] ?? 99)) <=> ((int)($idToMeta[$b]['order'] ?? 99));
        });
        $parts = [];
        foreach ($bidQtyMap as $bid => $qty) {
            $vi = (string)($idToMeta[$bid]['vi'] ?? 'Giường');
            $parts[] = $qty . ' ' . $vi;
        }
        if ($parts !== []) {
            $groupStrings[] = implode(' + ', $parts);
        }
    }
    return $groupStrings !== [] ? implode(' hoặc ', $groupStrings) : BC178_MISSING_BED_TEXT;
}

/**
 * Sync exact desired bed rows into loai_phong_giuong for one Ma_Loai_Phong.
 * Returns exact count of DB row mutations (0 when already identical!).
 *
 * @param array<int,array{group:int,code:string,qty:int,zone?:string,note?:?string}> $desiredBeds
 * @return array{mutations:int,normalized:array}
 */
function boBc178SyncRoomBedRows(PDO $pdo, int $roomId, array $desiredBeds, array $codeToId): array
{
    $desiredNorm = [];
    foreach ($desiredBeds as $d) {
        $g    = max(1, (int)($d['group'] ?? 1));
        $code = trim((string)($d['code'] ?? ''));
        $qty  = (int)($d['qty'] ?? 0);
        $zone = trim((string)($d['zone'] ?? ''));
        $note = isset($d['note']) && $d['note'] !== null && trim((string)$d['note']) !== ''
            ? boBc178Truncate((string)$d['note'], 255)
            : null;
        if (!isset($codeToId[$code])) {
            throw new RuntimeException(sprintf('Unknown bed code "%s" for LP#%d', $code, $roomId));
        }
        if ($qty <= 0) {
            throw new RuntimeException(sprintf('Invalid non-positive bed qty %d for LP#%d', $qty, $roomId));
        }
        $bid = (int)$codeToId[$code];
        $key = $g . '|' . $bid . '|' . $zone;
        if (isset($desiredNorm[$key])) {
            $desiredNorm[$key]['So_Luong_Giuong'] += $qty;
        } else {
            $desiredNorm[$key] = [
                'Nhom_Cau_Hinh'    => $g,
                'Ma_Loai_Giuong'   => $bid,
                'So_Luong_Giuong'  => $qty,
                'Vi_Tri_Phong_Ngu' => $zone,
                'Ghi_Chu'          => $note,
            ];
        }
    }

    $stCur = $pdo->prepare(
        "SELECT Ma_Cau_Hinh_Giuong, Nhom_Cau_Hinh, Ma_Loai_Giuong, So_Luong_Giuong, Vi_Tri_Phong_Ngu, Ghi_Chu
         FROM loai_phong_giuong
         WHERE Ma_Loai_Phong = :rid"
    );
    $stCur->execute([':rid' => $roomId]);
    $existingByKey = [];
    foreach ($stCur->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $k = (int)$row['Nhom_Cau_Hinh'] . '|' . (int)$row['Ma_Loai_Giuong'] . '|' . (string)$row['Vi_Tri_Phong_Ngu'];
        $existingByKey[$k] = $row;
    }

    $mutations = 0;

    // 1. Delete rows not in desired set
    $stDel = $pdo->prepare("DELETE FROM loai_phong_giuong WHERE Ma_Cau_Hinh_Giuong = :id");
    foreach ($existingByKey as $k => $er) {
        if (!isset($desiredNorm[$k])) {
            $stDel->execute([':id' => (int)$er['Ma_Cau_Hinh_Giuong']]);
            $mutations += $stDel->rowCount();
        }
    }

    // 2. Insert missing or update changed rows
    $stIns = $pdo->prepare(
        "INSERT INTO loai_phong_giuong (Ma_Loai_Phong, Nhom_Cau_Hinh, Ma_Loai_Giuong, So_Luong_Giuong, Vi_Tri_Phong_Ngu, Ghi_Chu)
         VALUES (:rid, :grp, :bid, :qty, :zone, :note)"
    );
    $stUpd = $pdo->prepare(
        "UPDATE loai_phong_giuong
         SET So_Luong_Giuong = :qty, Ghi_Chu = :note
         WHERE Ma_Cau_Hinh_Giuong = :id"
    );
    foreach ($desiredNorm as $k => $dr) {
        if (!isset($existingByKey[$k])) {
            $stIns->execute([
                ':rid'  => $roomId,
                ':grp'  => $dr['Nhom_Cau_Hinh'],
                ':bid'  => $dr['Ma_Loai_Giuong'],
                ':qty'  => $dr['So_Luong_Giuong'],
                ':zone' => $dr['Vi_Tri_Phong_Ngu'],
                ':note' => $dr['Ghi_Chu'],
            ]);
            $mutations += $stIns->rowCount();
        } else {
            $er = $existingByKey[$k];
            $curNote = ($er['Ghi_Chu'] === null || trim((string)$er['Ghi_Chu']) === '') ? null : (string)$er['Ghi_Chu'];
            if ((int)$er['So_Luong_Giuong'] !== (int)$dr['So_Luong_Giuong'] || $curNote !== $dr['Ghi_Chu']) {
                $stUpd->execute([
                    ':qty'  => $dr['So_Luong_Giuong'],
                    ':note' => $dr['Ghi_Chu'],
                    ':id'   => (int)$er['Ma_Cau_Hinh_Giuong'],
                ]);
                $mutations += $stUpd->rowCount();
            }
        }
    }

    return [
        'mutations'  => $mutations,
        'normalized' => array_values($desiredNorm),
    ];
}

// ============================================================================
// SECTION 3: DB Snapshot Collector
// ============================================================================

function boBc178CaptureDbSnapshot(PDO $pdo): array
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

    $publicTotal = (int)$pdo->query(
        "SELECT COUNT(*) FROM KHACHSAN WHERE Trang_Thai IN ('active','reference') AND An_Danh_Muc_Chinh = 0"
    )->fetchColumn();
    $publicEst = (int)$pdo->query(
        "SELECT COUNT(*) FROM KHACHSAN WHERE Trang_Thai IN ('active','reference') AND An_Danh_Muc_Chinh = 0 AND Toa_Do_Uoc_Luong = 1"
    )->fetchColumn();
    $publicExact = $publicTotal - $publicEst;

    $moBan = [];
    foreach ($pdo->query("SELECT Trang_Thai_Mo_Ban, COUNT(*) AS cnt FROM LOAI_PHONG GROUP BY Trang_Thai_Mo_Ban ORDER BY Trang_Thai_Mo_Ban")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $moBan[(string)$r['Trang_Thai_Mo_Ban']] = (int)$r['cnt'];
    }
    $nguon = [];
    foreach ($pdo->query("SELECT Nguon_Xac_Minh_Du_Lieu, COUNT(*) AS cnt FROM LOAI_PHONG GROUP BY Nguon_Xac_Minh_Du_Lieu ORDER BY Nguon_Xac_Minh_Du_Lieu")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $nguon[(string)$r['Nguon_Xac_Minh_Du_Lieu']] = (int)$r['cnt'];
    }
    $hang = [];
    foreach ($pdo->query("SELECT COALESCE(Hang_Phong_Chuan,'NULL') AS h, COUNT(*) AS cnt FROM LOAI_PHONG GROUP BY h ORDER BY cnt DESC, h ASC")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $hang[(string)$r['h']] = (int)$r['cnt'];
    }

    $room3 = $pdo->query(
        "SELECT Ma_Loai_Phong, Ma_Khach_San, Ten_Loai_Phong, Hang_Phong_Chuan, Dien_Tich_M2,
                So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da, Tong_Suc_Chua_Toi_Da, Chinh_Sach_Tuoi_Tre_Em,
                Loai_Giuong, So_Luong_Phong, Trang_Thai, Trang_Thai_Mo_Ban, Nguon_Xac_Minh_Du_Lieu
         FROM LOAI_PHONG WHERE Ma_Loai_Phong = 3"
    )->fetch(PDO::FETCH_ASSOC);

    $lhHasPhanLoai = boBc178ColumnExists($pdo, 'lien_he_hotro', 'phan_loai');
    $lhHasUuTien   = boBc178ColumnExists($pdo, 'lien_he_hotro', 'muc_do_uu_tien');
    $lhHasIdx      = boBc178IndexExists($pdo, 'lien_he_hotro', 'idx_lhht_phanloai_uutien');

    $childPolCol = boBc178ColumnInfo($pdo, 'loai_phong', 'chinh_sach_tuoi_tre_em');
    $coordPrecCol = boBc178ColumnInfo($pdo, 'khachsan', 'muc_do_chinh_xac_toa_do');

    return [
        'base_tables'                            => $baseTables,
        'views'                                  => $views,
        'total_tables_and_views'                 => $baseTables + $views,
        'foreign_keys'                           => $fks,
        'unique_indexes'                         => $indexes,
        'khachsan_total'                         => (int)$pdo->query("SELECT COUNT(*) FROM KHACHSAN")->fetchColumn(),
        'khachsan_public_total'                  => $publicTotal,
        'khachsan_public_active'                 => (int)$pdo->query("SELECT COUNT(*) FROM KHACHSAN WHERE Trang_Thai = 'active' AND An_Danh_Muc_Chinh = 0")->fetchColumn(),
        'khachsan_public_reference'              => (int)$pdo->query("SELECT COUNT(*) FROM KHACHSAN WHERE Trang_Thai = 'reference' AND An_Danh_Muc_Chinh = 0")->fetchColumn(),
        'khachsan_hidden_active_demo'            => (int)$pdo->query("SELECT COUNT(*) FROM KHACHSAN WHERE Trang_Thai = 'active' AND An_Danh_Muc_Chinh = 1")->fetchColumn(),
        'khachsan_public_estimated_coords'       => $publicEst,
        'khachsan_public_exact_coords'           => $publicExact,
        'khachsan_public_exact_coords_pct'       => $publicTotal > 0 ? round(($publicExact / $publicTotal) * 100, 2) : 0.0,
        'khachsan_public_roomed_hotels'          => (int)$pdo->query(
            "SELECT COUNT(DISTINCT k.Ma_Khach_San) FROM KHACHSAN k INNER JOIN LOAI_PHONG lp ON lp.Ma_Khach_San = k.Ma_Khach_San WHERE k.An_Danh_Muc_Chinh = 0 AND k.Trang_Thai IN ('active','reference')"
        )->fetchColumn(),
        'khachsan_new167_roomed_hotels'          => (int)$pdo->query(
            "SELECT COUNT(DISTINCT lp.Ma_Khach_San) FROM LOAI_PHONG lp WHERE lp.Ma_Khach_San BETWEEN 355 AND 521"
        )->fetchColumn(),
        'khachsan_new167_empty_hotels'           => 167 - (int)$pdo->query(
            "SELECT COUNT(DISTINCT lp.Ma_Khach_San) FROM LOAI_PHONG lp WHERE lp.Ma_Khach_San BETWEEN 355 AND 521"
        )->fetchColumn(),
        'loai_phong_total'                       => (int)$pdo->query("SELECT COUNT(*) FROM LOAI_PHONG")->fetchColumn(),
        'loai_phong_new167_total'                => (int)$pdo->query("SELECT COUNT(*) FROM LOAI_PHONG WHERE Ma_Khach_San BETWEEN 355 AND 521")->fetchColumn(),
        'loai_phong_by_trang_thai_mo_ban'        => $moBan,
        'loai_phong_by_nguon_xac_minh'           => $nguon,
        'loai_phong_by_hang_chuan'               => $hang,
        'loai_phong_with_url_nguon'              => (int)$pdo->query("SELECT COUNT(*) FROM LOAI_PHONG WHERE Url_Nguon_Thong_So IS NOT NULL AND Url_Nguon_Thong_So <> ''")->fetchColumn(),
        'loai_phong_with_gia_tham_khao_vnd'      => (int)$pdo->query("SELECT COUNT(*) FROM LOAI_PHONG WHERE Gia_Tham_Khao_VND IS NOT NULL AND Gia_Tham_Khao_VND > 0")->fetchColumn(),
        'loai_phong_with_null_max_adults'        => (int)$pdo->query("SELECT COUNT(*) FROM LOAI_PHONG WHERE So_Nguoi_Lon_Toi_Da IS NULL")->fetchColumn(),
        'loai_phong_with_explicit_max_children'  => (int)$pdo->query("SELECT COUNT(*) FROM LOAI_PHONG WHERE Ma_Khach_San BETWEEN 355 AND 521 AND So_Tre_Em_Toi_Da IS NOT NULL")->fetchColumn(),
        'loai_phong_with_total_cap'              => (int)$pdo->query("SELECT COUNT(*) FROM LOAI_PHONG WHERE Tong_Suc_Chua_Toi_Da IS NOT NULL")->fetchColumn(),
        'loai_phong_with_child_age_policy'       => (int)$pdo->query("SELECT COUNT(*) FROM LOAI_PHONG WHERE Chinh_Sach_Tuoi_Tre_Em IS NOT NULL AND Chinh_Sach_Tuoi_Tre_Em <> ''")->fetchColumn(),
        'loai_phong_with_missing_bed_text'       => (int)$pdo->query("SELECT COUNT(*) FROM LOAI_PHONG WHERE Loai_Giuong = " . $pdo->quote(BC178_MISSING_BED_TEXT))->fetchColumn(),
        'loai_phong_giuong_count'                => (int)$pdo->query("SELECT COUNT(*) FROM loai_phong_giuong")->fetchColumn(),
        'loai_phong_with_structured_beds'        => (int)$pdo->query("SELECT COUNT(DISTINCT Ma_Loai_Phong) FROM loai_phong_giuong")->fetchColumn(),
        'loai_phong_flexible_beds_count'         => (int)$pdo->query("SELECT COUNT(*) FROM LOAI_PHONG WHERE Cau_Hinh_Giuong_Linh_Hoat = 1")->fetchColumn(),
        'loai_phong_tiennghi_count'              => (int)$pdo->query("SELECT COUNT(*) FROM LOAI_PHONG_TIENNGHI")->fetchColumn(),
        'phong_ton_total'                        => (int)$pdo->query("SELECT COUNT(*) FROM PHONG_TON")->fetchColumn(),
        'gia_phong_total'                        => (int)$pdo->query("SELECT COUNT(*) FROM GIA_PHONG")->fetchColumn(),
        'danhgia_total'                          => (int)$pdo->query("SELECT COUNT(*) FROM DANHGIA")->fetchColumn(),
        'datphong_total'                         => (int)$pdo->query("SELECT COUNT(*) FROM DATPHONG")->fetchColumn(),
        'lien_he_hotro_total'                    => (int)$pdo->query("SELECT COUNT(*) FROM LIEN_HE_HOTRO")->fetchColumn(),
        'commercial_verified_images'             => (int)$pdo->query("SELECT COUNT(*) FROM QUAN_TRI_BAN_QUYEN_ANH WHERE Trang_Thai_Ban_Quyen = 'commercial_verified' OR Da_Xac_Minh_Thuong_Mai = 1")->fetchColumn(),
        'loai_phong_image_rights_approved'       => (int)$pdo->query("SELECT COUNT(*) FROM LOAI_PHONG WHERE Xac_Nhan_Quyen_Hinh_Anh = 1")->fetchColumn(),
        'loyalty_tiers_active'                   => (int)$pdo->query("SELECT COUNT(*) FROM cau_hinh_hang_thanh_vien WHERE Kich_Hoat = 1")->fetchColumn(),
        'bc178_schema_checks'                    => [
            'khachsan_coord_precision_type' => $coordPrecCol['COLUMN_TYPE'] ?? null,
            'loai_phong_child_policy_len'   => isset($childPolCol['CHARACTER_MAXIMUM_LENGTH']) ? (int)$childPolCol['CHARACTER_MAXIMUM_LENGTH'] : null,
            'lien_he_hotro_Phan_Loai'       => $lhHasPhanLoai,
            'lien_he_hotro_Muc_Do_Uu_Tien'  => $lhHasUuTien,
            'idx_lhht_phanloai_uutien'      => $lhHasIdx,
        ],
        'room_3_snapshot'                        => $room3 ?: null,
    ];
}

// ============================================================================
// SECTION 4: Task 1 — Insert +137 Verified Official Rooms Across 21 Hotels
// ============================================================================

function boBc178Ingest137NewRooms(PDO $pdo, array $manifest, array $bedMeta): array
{
    $hotels66 = $manifest['hotels_66'] ?? [];
    if (count($hotels66) !== 66) {
        throw new RuntimeException('Expected exactly 66 hotels in hotels_66, found ' . count($hotels66));
    }

    // Deterministic sort by Ma_Khach_San ASC so assigned Ma_Loai_Phong IDs are clean & predictable
    usort($hotels66, static fn(array $a, array $b): int => (int)$a['Ma_Khach_San'] <=> (int)$b['Ma_Khach_San']);

    $all66Ids = array_map(static fn(array $h): int => (int)$h['Ma_Khach_San'], $hotels66);
    $in66 = implode(',', $all66Ids);

    // Load live KHACHSAN for all 66 hotels and verify public reference invariants
    $ksRows = [];
    foreach ($pdo->query(
        "SELECT Ma_Khach_San, Ten_Khach_San, Slug, Loai_Hinh, Khu_Vuc_Du_Lich,
                Trang_Thai, An_Danh_Muc_Chinh, Ma_Doi_Tac, Website_Nguon
         FROM KHACHSAN
         WHERE Ma_Khach_San IN ({$in66})
         ORDER BY Ma_Khach_San ASC"
    )->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $ksRows[(int)$r['Ma_Khach_San']] = $r;
    }
    if (count($ksRows) !== 66) {
        throw new RuntimeException('Expected 66 hotels in live KHACHSAN, found ' . count($ksRows));
    }

    // Load room-scoped active TIENNGHI IDs ONLY (Loai_Tien_Nghi='room' OR Ma_Tien_Nghi=1 Wifi mien phi)
    // Matches 100% of existing 3,423 LOAI_PHONG_TIENNGHI rows and excludes hotel-level facilities (pool/bar/gym/restaurant/meeting room)
    $validRoomTienNghiIds = [];
    foreach ($pdo->query(
        "SELECT Ma_Tien_Nghi FROM TIENNGHI WHERE Trang_Thai = 'active' AND (Loai_Tien_Nghi = 'room' OR Ma_Tien_Nghi = 1)"
    )->fetchAll(PDO::FETCH_COLUMN) as $tid) {
        $validRoomTienNghiIds[(int)$tid] = true;
    }

    // Existing slugs across entire LOAI_PHONG for globally unique Slug assignment
    $existingSlugs = [];
    foreach ($pdo->query("SELECT Slug FROM LOAI_PHONG")->fetchAll(PDO::FETCH_COLUMN) as $sl) {
        $existingSlugs[(string)$sl] = true;
    }

    // Existing rooms on the 66 hotels for deterministic (Ma_Khach_San, LOWER(TRIM(Ten_Loai_Phong))) deduplication
    $existingByKey = [];
    foreach ($pdo->query(
        "SELECT Ma_Loai_Phong, Ma_Khach_San, Ten_Loai_Phong, Hang_Phong_Chuan, Slug,
                Dien_Tich_M2, So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da,
                Tong_Suc_Chua_Toi_Da, Chinh_Sach_Tuoi_Tre_Em, Loai_Giuong,
                Cho_Phep_Giuong_Phu, Gia_Tham_Khao_VND, Cau_Hinh_Giuong_Linh_Hoat,
                So_Luong_Phong, Trang_Thai, Trang_Thai_Mo_Ban, Nguon_Du_Lieu,
                Nguon_Xac_Minh_Du_Lieu, Url_Nguon_Thong_So, Ngay_Xac_Minh_Thong_So,
                Xac_Nhan_Thong_So, Xac_Nhan_Quyen_Hinh_Anh
         FROM LOAI_PHONG
         WHERE Ma_Khach_San IN ({$in66})"
    )->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $dk = (int)$r['Ma_Khach_San'] . '|' . mb_strtolower(trim((string)$r['Ten_Loai_Phong']), 'UTF-8');
        $existingByKey[$dk] = $r;
    }

    // Existing LOAI_PHONG_TIENNGHI links on the 66 hotels
    $existingAmenLinks = [];
    foreach ($pdo->query(
        "SELECT lpt.Ma_Loai_Phong, lpt.Ma_Tien_Nghi
         FROM LOAI_PHONG_TIENNGHI lpt
         JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = lpt.Ma_Loai_Phong
         WHERE lp.Ma_Khach_San IN ({$in66})"
    )->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $existingAmenLinks[(int)$r['Ma_Loai_Phong'] . '|' . (int)$r['Ma_Tien_Nghi']] = true;
    }

    $stInsLp = $pdo->prepare(
        "INSERT INTO LOAI_PHONG (
            Ma_Khach_San, Ten_Loai_Phong, Hang_Phong_Chuan, Slug, Mo_Ta_Ngan,
            Dien_Tich_M2, So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da, Tong_Suc_Chua_Toi_Da,
            Chinh_Sach_Tuoi_Tre_Em, Loai_Giuong, Cho_Phep_Giuong_Phu, Phi_Giuong_Phu,
            Gia_Tham_Khao_VND, Cau_Hinh_Giuong_Linh_Hoat, So_Luong_Phong,
            Trang_Thai, Trang_Thai_Mo_Ban, Nguon_Du_Lieu, Nguon_Xac_Minh_Du_Lieu,
            Url_Nguon_Thong_So, Ngay_Xac_Minh_Thong_So, Xac_Nhan_Thong_So, Xac_Nhan_Quyen_Hinh_Anh
        ) VALUES (
            :ks, :ten, :hang, :slug, NULL,
            :area, :max_a, :max_c, :tot_cap,
            :child_pol, :bed_txt, 0, NULL,
            :ref_price, :flex, 0,
            'active', 'tham_khao', :src_url, 'verified_official',
            :url_ts, :ver_date, 1, 0
        )"
    );

    $stUpdLp = $pdo->prepare(
        "UPDATE LOAI_PHONG
         SET Hang_Phong_Chuan = :hang,
             Dien_Tich_M2 = :area,
             So_Nguoi_Lon_Toi_Da = :max_a,
             So_Tre_Em_Toi_Da = :max_c,
             Tong_Suc_Chua_Toi_Da = :tot_cap,
             Chinh_Sach_Tuoi_Tre_Em = :child_pol,
             Loai_Giuong = :bed_txt,
             Gia_Tham_Khao_VND = :ref_price,
             Cau_Hinh_Giuong_Linh_Hoat = :flex,
             So_Luong_Phong = 0,
             Trang_Thai = 'active',
             Trang_Thai_Mo_Ban = 'tham_khao',
             Nguon_Du_Lieu = :src_url,
             Nguon_Xac_Minh_Du_Lieu = 'verified_official',
             Url_Nguon_Thong_So = :url_ts,
             Ngay_Xac_Minh_Thong_So = :ver_date,
             Xac_Nhan_Thong_So = 1,
             Xac_Nhan_Quyen_Hinh_Anh = 0
         WHERE Ma_Loai_Phong = :rid"
    );

    $stInsAmen = $pdo->prepare(
        "INSERT IGNORE INTO LOAI_PHONG_TIENNGHI (Ma_Loai_Phong, Ma_Tien_Nghi) VALUES (:rid, :tid)"
    );

    $hotelsRoomed = 0;
    $hotelsStillEmpty = 0;
    $roomsTotal = 0;
    $roomsInserted = 0;
    $roomsExistingDedup = 0;
    $roomsUpdated = 0;
    $bedMutations = 0;
    $amenitiesInserted = 0;
    $amenitiesHotelLevelExcluded = 0;
    $roomsWithBeds = 0;
    $roomsNoBeds = 0;
    $roomsFlex = 0;
    $roomsWithRefPrice = 0;
    $roomsWithArea = 0;
    $roomsWithExplicitAdults = 0;
    $roomsWithMaxChildren = 0;
    $roomsWithTotalCap = 0;
    $roomsWithChildPolicy = 0;
    $assignedNewRooms = [];
    $assignedByHotel = [];

    $pdo->beginTransaction();
    try {
        foreach ($hotels66 as $h) {
            $ksId = (int)$h['Ma_Khach_San'];
            $dbKs = $ksRows[$ksId];
            if ((string)$dbKs['Trang_Thai'] !== 'reference' || (int)$dbKs['An_Danh_Muc_Chinh'] !== 0 || $dbKs['Ma_Doi_Tac'] !== null) {
                throw new RuntimeException("SAFETY BLOCK: KS#{$ksId} is not a clean public reference hotel!");
            }

            $verifiedRooms = is_array($h['verified_rooms'] ?? null) ? $h['verified_rooms'] : [];
            if ($verifiedRooms === []) {
                $hotelsStillEmpty++;
                continue;
            }
            $hotelsRoomed++;
            $region = (string)($h['region_group'] ?? $dbKs['Khu_Vuc_Du_Lich'] ?? 'Unknown');
            $hotelWebsite = boBc178Truncate((string)($h['official_website_url'] ?? ($dbKs['Website_Nguon'] ?? '')), 500);
            $hotelRoomIds = [];

            foreach ($verifiedRooms as $r) {
                $roomsTotal++;
                $roomName = boBc178Truncate((string)($r['room_name_official'] ?? ''), 150);
                if ($roomName === null) {
                    throw new RuntimeException("Empty room_name_official on KS#{$ksId}");
                }
                $hang = boBc178NormalizeHangPhongChuan((string)($r['hang_phong_chuan'] ?? ''));
                $sourceUrl = boBc178Truncate((string)($r['source_url'] ?? ($hotelWebsite ?? '')), 500);
                if ($sourceUrl === null) {
                    throw new RuntimeException("Missing official source_url for KS#{$ksId} / {$roomName}");
                }

                // Strictly preserve NULL for unpublished fields (NEVER fabricate or guess!)
                $areaSqm  = (isset($r['area_sqm']) && $r['area_sqm'] !== null) ? round((float)$r['area_sqm'], 2) : null;
                $maxA     = (isset($r['max_adults']) && $r['max_adults'] !== null) ? (int)$r['max_adults'] : null;
                $maxC     = (isset($r['max_children']) && $r['max_children'] !== null) ? (int)$r['max_children'] : null;
                $totCap   = (isset($r['total_cap']) && $r['total_cap'] !== null) ? (int)$r['total_cap'] : null;
                $rawCp    = $r['child_age_policy'] ?? ($r['child_policy_official'] ?? null);
                $childPol = ($rawCp !== null) ? boBc178Truncate((string)$rawCp, 500) : null;
                $refPrice = (isset($r['reference_price_vnd']) && $r['reference_price_vnd'] !== null && (float)$r['reference_price_vnd'] > 0)
                    ? round((float)$r['reference_price_vnd'], 2)
                    : null;

                // Anti-fabrication guard: Gia_Tham_Khao_VND allowed ONLY on KS#473 verified VND rooms
                if ($refPrice !== null && $ksId !== 473) {
                    throw new RuntimeException("SAFETY BLOCK: Unexpected reference_price_vnd on KS#{$ksId} ({$roomName})!");
                }

                if ($areaSqm !== null) { $roomsWithArea++; }
                if ($maxA !== null) { $roomsWithExplicitAdults++; }
                if ($maxC !== null) { $roomsWithMaxChildren++; }
                if ($totCap !== null) { $roomsWithTotalCap++; }
                if ($childPol !== null) { $roomsWithChildPolicy++; }
                if ($refPrice !== null) { $roomsWithRefPrice++; }

                // Structured beds (ONLY when explicitly verified on official website)
                $rawBeds = is_array($r['beds'] ?? null) ? $r['beds'] : [];
                $desiredBeds = [];
                $distinctGroups = [];
                foreach ($rawBeds as $b) {
                    $grp  = max(1, (int)($b['group_no'] ?? 1));
                    $code = trim((string)($b['bed_type'] ?? ''));
                    $qty  = (int)($b['qty'] ?? 0);
                    $distinctGroups[$grp] = true;
                    $desiredBeds[] = [
                        'group' => $grp,
                        'code'  => $code,
                        'qty'   => $qty,
                        'zone'  => '',
                        'note'  => null,
                    ];
                }
                $isFlex = (count($distinctGroups) >= 2) ? 1 : 0;
                if ($desiredBeds !== []) {
                    $roomsWithBeds++;
                    if ($isFlex === 1) {
                        $roomsFlex++;
                    }
                    $previewNorm = [];
                    foreach ($desiredBeds as $dbItem) {
                        if (!isset($bedMeta['codeToId'][$dbItem['code']])) {
                            throw new RuntimeException("Unknown bed code '{$dbItem['code']}' on KS#{$ksId} {$roomName}");
                        }
                        $previewNorm[] = [
                            'Nhom_Cau_Hinh'   => $dbItem['group'],
                            'Ma_Loai_Giuong'  => $bedMeta['codeToId'][$dbItem['code']],
                            'So_Luong_Giuong' => $dbItem['qty'],
                        ];
                    }
                    $loaiGiuongStr = boBc178FormatSyncedBedSummary($previewNorm, $bedMeta['idToMeta']);
                } else {
                    $roomsNoBeds++;
                    $loaiGiuongStr = BC178_MISSING_BED_TEXT;
                }

                $dedupKey = $ksId . '|' . mb_strtolower(trim($roomName), 'UTF-8');

                if (!isset($existingByKey[$dedupKey])) {
                    $baseSlug = boBc178Slugify('ks-' . $ksId . '-' . $roomName, 170);
                    $slug = $baseSlug;
                    $sfx = 2;
                    while (isset($existingSlugs[$slug])) {
                        $slug = $baseSlug . '-' . $sfx;
                        $sfx++;
                    }
                    $existingSlugs[$slug] = true;

                    $stInsLp->execute([
                        ':ks'        => $ksId,
                        ':ten'       => $roomName,
                        ':hang'      => $hang,
                        ':slug'      => $slug,
                        ':area'      => $areaSqm,
                        ':max_a'     => $maxA,
                        ':max_c'     => $maxC,
                        ':tot_cap'   => $totCap,
                        ':child_pol' => $childPol,
                        ':bed_txt'   => $loaiGiuongStr,
                        ':ref_price' => $refPrice,
                        ':flex'      => $isFlex,
                        ':src_url'   => $sourceUrl,
                        ':url_ts'    => $sourceUrl,
                        ':ver_date'  => BC178_VERIFIED_DATE,
                    ]);
                    $lpId = (int)$pdo->lastInsertId();
                    $assignedSlug = $slug;
                    $roomsInserted++;

                    $existingByKey[$dedupKey] = [
                        'Ma_Loai_Phong' => $lpId,
                        'Slug'          => $slug,
                    ];
                } else {
                    $er = $existingByKey[$dedupKey];
                    $lpId = (int)$er['Ma_Loai_Phong'];
                    $assignedSlug = (string)$er['Slug'];
                    $roomsExistingDedup++;

                    $curArea  = $er['Dien_Tich_M2'] !== null ? round((float)$er['Dien_Tich_M2'], 2) : null;
                    $curMaxA  = $er['So_Nguoi_Lon_Toi_Da'] !== null ? (int)$er['So_Nguoi_Lon_Toi_Da'] : null;
                    $curMaxC  = $er['So_Tre_Em_Toi_Da'] !== null ? (int)$er['So_Tre_Em_Toi_Da'] : null;
                    $curTot   = $er['Tong_Suc_Chua_Toi_Da'] !== null ? (int)$er['Tong_Suc_Chua_Toi_Da'] : null;
                    $curPrice = $er['Gia_Tham_Khao_VND'] !== null ? round((float)$er['Gia_Tham_Khao_VND'], 2) : null;
                    $curCp    = ($er['Chinh_Sach_Tuoi_Tre_Em'] !== null && trim((string)$er['Chinh_Sach_Tuoi_Tre_Em']) !== '')
                        ? (string)$er['Chinh_Sach_Tuoi_Tre_Em']
                        : null;

                    $needsSync = (
                        (string)($er['Hang_Phong_Chuan'] ?? '') !== $hang
                        || $curArea !== $areaSqm
                        || $curMaxA !== $maxA
                        || $curMaxC !== $maxC
                        || $curTot !== $totCap
                        || $curCp !== $childPol
                        || (string)($er['Loai_Giuong'] ?? '') !== $loaiGiuongStr
                        || $curPrice !== $refPrice
                        || (int)($er['Cau_Hinh_Giuong_Linh_Hoat'] ?? 0) !== $isFlex
                        || (int)($er['So_Luong_Phong'] ?? 0) !== 0
                        || (string)($er['Trang_Thai'] ?? '') !== 'active'
                        || (string)($er['Trang_Thai_Mo_Ban'] ?? '') !== 'tham_khao'
                        || (string)($er['Nguon_Du_Lieu'] ?? '') !== $sourceUrl
                        || (string)($er['Nguon_Xac_Minh_Du_Lieu'] ?? '') !== 'verified_official'
                        || (string)($er['Url_Nguon_Thong_So'] ?? '') !== $sourceUrl
                        || (string)($er['Ngay_Xac_Minh_Thong_So'] ?? '') !== BC178_VERIFIED_DATE
                        || (int)($er['Xac_Nhan_Thong_So'] ?? 0) !== 1
                        || (int)($er['Xac_Nhan_Quyen_Hinh_Anh'] ?? 0) !== 0
                    );
                    if ($needsSync) {
                        $stUpdLp->execute([
                            ':hang'      => $hang,
                            ':area'      => $areaSqm,
                            ':max_a'     => $maxA,
                            ':max_c'     => $maxC,
                            ':tot_cap'   => $totCap,
                            ':child_pol' => $childPol,
                            ':bed_txt'   => $loaiGiuongStr,
                            ':ref_price' => $refPrice,
                            ':flex'      => $isFlex,
                            ':src_url'   => $sourceUrl,
                            ':url_ts'    => $sourceUrl,
                            ':ver_date'  => BC178_VERIFIED_DATE,
                            ':rid'       => $lpId,
                        ]);
                        $roomsUpdated += max(1, $stUpdLp->rowCount());
                    }
                }

                // Sync loai_phong_giuong
                $bedSync = boBc178SyncRoomBedRows($pdo, $lpId, $desiredBeds, $bedMeta['codeToId']);
                $bedMutations += $bedSync['mutations'];

                // Link verified room-scoped amenities ONLY (excludes hotel-level facilities like restaurant/bar/gym/pool/meeting room)
                $rawMatchedIds = array_values(array_unique(array_map('intval', is_array($r['tiennghi_ids_matched'] ?? null) ? $r['tiennghi_ids_matched'] : [])));
                sort($rawMatchedIds);
                $linkedRoomAmenIds = [];
                foreach ($rawMatchedIds as $tid) {
                    if (isset($validRoomTienNghiIds[$tid])) {
                        $linkedRoomAmenIds[] = $tid;
                        $linkKey = $lpId . '|' . $tid;
                        if (!isset($existingAmenLinks[$linkKey])) {
                            $stInsAmen->execute([':rid' => $lpId, ':tid' => $tid]);
                            $amenitiesInserted += $stInsAmen->rowCount();
                            $existingAmenLinks[$linkKey] = true;
                        }
                    } else {
                        $amenitiesHotelLevelExcluded++;
                    }
                }

                $hotelRoomIds[] = $lpId;
                $assignedNewRooms[] = [
                    'Ma_Loai_Phong'             => $lpId,
                    'Ma_Khach_San'              => $ksId,
                    'Ten_Khach_San'             => (string)$dbKs['Ten_Khach_San'],
                    'region_group'              => $region,
                    'Ten_Loai_Phong'            => $roomName,
                    'Slug'                      => $assignedSlug,
                    'Hang_Phong_Chuan'          => $hang,
                    'Dien_Tich_M2'              => $areaSqm,
                    'So_Nguoi_Lon_Toi_Da'       => $maxA,
                    'So_Tre_Em_Toi_Da'          => $maxC,
                    'Tong_Suc_Chua_Toi_Da'      => $totCap,
                    'Chinh_Sach_Tuoi_Tre_Em'    => $childPol,
                    'Loai_Giuong'               => $loaiGiuongStr,
                    'Cau_Hinh_Giuong_Linh_Hoat' => $isFlex,
                    'beds_verified_count'       => count($bedSync['normalized']),
                    'beds'                      => $rawBeds,
                    'Gia_Tham_Khao_VND'         => $refPrice,
                    'Trang_Thai'                => 'active',
                    'Trang_Thai_Mo_Ban'         => 'tham_khao',
                    'So_Luong_Phong'            => 0,
                    'Nguon_Xac_Minh_Du_Lieu'    => 'verified_official',
                    'Url_Nguon_Thong_So'        => $sourceUrl,
                    'Ngay_Xac_Minh_Thong_So'    => BC178_VERIFIED_DATE,
                    'Xac_Nhan_Quyen_Hinh_Anh'   => 0,
                    'tiennghi_ids_room_linked'  => $linkedRoomAmenIds,
                ];
            }

            $assignedByHotel[] = [
                'Ma_Khach_San'     => $ksId,
                'Ten_Khach_San'    => (string)$dbKs['Ten_Khach_San'],
                'region_group'     => $region,
                'new_rooms_count'  => count($hotelRoomIds),
                'ma_loai_phong_ids'=> $hotelRoomIds,
            ];
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    if ($hotelsRoomed !== 21 || $hotelsStillEmpty !== 45 || $roomsTotal !== 137) {
        throw new RuntimeException(sprintf(
            'Task 1 count mismatch: hotelsRoomed=%d (exp 21), hotelsStillEmpty=%d (exp 45), roomsTotal=%d (exp 137)',
            $hotelsRoomed,
            $hotelsStillEmpty,
            $roomsTotal
        ));
    }

    return [
        'total_checked_hotels'                        => 66,
        'newly_roomed_hotels'                         => $hotelsRoomed,
        'honestly_empty_hotels'                       => $hotelsStillEmpty,
        'total_new_verified_rooms'                    => $roomsTotal,
        'rooms_inserted'                              => $roomsInserted,
        'rooms_existing_dedup'                        => $roomsExistingDedup,
        'rooms_updated'                               => $roomsUpdated,
        'bed_row_mutations'                           => $bedMutations,
        'amenities_room_rows_inserted'                => $amenitiesInserted,
        'amenities_hotel_level_excluded_from_room_tbl'=> $amenitiesHotelLevelExcluded,
        'rooms_with_structured_beds'                  => $roomsWithBeds,
        'rooms_missing_beds_honest'                   => $roomsNoBeds,
        'rooms_with_flexible_beds'                    => $roomsFlex,
        'rooms_with_official_vnd_ref_price'           => $roomsWithRefPrice,
        'rooms_with_area_sqm'                         => $roomsWithArea,
        'rooms_with_explicit_adults'                  => $roomsWithExplicitAdults,
        'rooms_with_explicit_children'                => $roomsWithMaxChildren,
        'rooms_with_total_cap'                        => $roomsWithTotalCap,
        'rooms_with_child_age_policy'                 => $roomsWithChildPolicy,
        'assigned_new_rooms_by_hotel_21'              => $assignedByHotel,
        'assigned_new_rooms_137'                      => $assignedNewRooms,
    ];
}

// ============================================================================
// SECTION 5: Task 2 — Apply 198 Verified Official Enrichments on BC177 Rooms
// ============================================================================

function boBc178Apply198ExistingEnrichments(PDO $pdo, array $manifest, array $bedMeta): array
{
    $enrichments = $manifest['existing_room_enrichments'] ?? [];
    if (count($enrichments) !== 198) {
        throw new RuntimeException('Expected exactly 198 existing_room_enrichments, found ' . count($enrichments));
    }

    $targetIds = [];
    foreach ($enrichments as $e) {
        $rid = (int)($e['Ma_Loai_Phong'] ?? 0);
        if ($rid <= 0) {
            throw new RuntimeException('Invalid Ma_Loai_Phong in existing_room_enrichments');
        }
        if ($rid === 3) {
            throw new RuntimeException('SAFETY BLOCK: Room #3 (Luxury Suite) MUST NEVER be modified!');
        }
        $targetIds[] = $rid;
    }
    $targetIds = array_values(array_unique($targetIds));
    if (count($targetIds) !== 198) {
        throw new RuntimeException('Duplicate Ma_Loai_Phong detected in existing_room_enrichments!');
    }

    $in198 = implode(',', $targetIds);

    // HARD SAFETY CHECK 1: 0 active/confirmed future bookings on ALL 198 target IDs
    $futureBookings = (int)$pdo->query(
        "SELECT COUNT(*)
         FROM DATPHONG dp
         JOIN DATPHONG_PHONG dpp ON dpp.Ma_Dat_Phong = dp.Ma_Dat_Phong
         WHERE dpp.Ma_Loai_Phong IN ({$in198})
           AND dp.Trang_Thai_Dat_Phong IN ('cho_xac_nhan','da_xac_nhan','da_nhan_phong')
           AND dp.Ngay_Tra_Phong >= CURDATE()"
    )->fetchColumn();
    if ($futureBookings > 0) {
        throw new RuntimeException("SAFETY BLOCK: Found {$futureBookings} active/future bookings on 198 enriched rooms!");
    }

    // HARD SAFETY CHECK 2: None of the 198 rooms belong to hidden demos or 'mo_ban'
    $unsafeRows = (int)$pdo->query(
        "SELECT COUNT(*)
         FROM LOAI_PHONG lp
         JOIN KHACHSAN k ON k.Ma_Khach_San = lp.Ma_Khach_San
         WHERE lp.Ma_Loai_Phong IN ({$in198})
           AND (k.An_Danh_Muc_Chinh = 1 OR lp.Trang_Thai_Mo_Ban = 'mo_ban')"
    )->fetchColumn();
    if ($unsafeRows > 0) {
        throw new RuntimeException("SAFETY BLOCK: {$unsafeRows} of 198 enrichments touch hidden demo or mo_ban room!");
    }

    $stFetchLp = $pdo->prepare(
        "SELECT Ma_Loai_Phong, Ma_Khach_San, Ten_Loai_Phong,
                So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da, Tong_Suc_Chua_Toi_Da,
                Chinh_Sach_Tuoi_Tre_Em, Loai_Giuong, Cau_Hinh_Giuong_Linh_Hoat,
                Url_Nguon_Thong_So, Ngay_Xac_Minh_Thong_So
         FROM LOAI_PHONG
         WHERE Ma_Loai_Phong = :rid"
    );

    $stUpdLp = $pdo->prepare(
        "UPDATE LOAI_PHONG
         SET So_Nguoi_Lon_Toi_Da = :max_a,
             So_Tre_Em_Toi_Da = :max_c,
             Tong_Suc_Chua_Toi_Da = :tot_cap,
             Chinh_Sach_Tuoi_Tre_Em = :child_pol,
             Loai_Giuong = :bed_txt,
             Cau_Hinh_Giuong_Linh_Hoat = :flex,
             Ngay_Xac_Minh_Thong_So = :ver_date
         WHERE Ma_Loai_Phong = :rid"
    );

    $lpMutations = 0;
    $bedMutations = 0;
    $appliedCounters = [
        'max_adults'       => 0,
        'max_children'     => 0,
        'total_cap'        => 0,
        'child_age_policy' => 0,
        'beds'             => 0,
    ];
    $enrichedRecords = [];
    $enrichedBedRoomIds = [];

    $pdo->beginTransaction();
    try {
        foreach ($enrichments as $e) {
            $rid = (int)$e['Ma_Loai_Phong'];
            $expectedKs = (int)$e['Ma_Khach_San'];
            $u = is_array($e['updates'] ?? null) ? $e['updates'] : [];
            if ($u === []) {
                throw new RuntimeException("Empty updates object for LP#{$rid}");
            }

            $stFetchLp->execute([':rid' => $rid]);
            $dbRow = $stFetchLp->fetch(PDO::FETCH_ASSOC);
            if (!$dbRow) {
                throw new RuntimeException("Enriched LP#{$rid} not found in live DB!");
            }
            if ((int)$dbRow['Ma_Khach_San'] !== $expectedKs) {
                throw new RuntimeException("Hotel mismatch for LP#{$rid}: DB={$dbRow['Ma_Khach_San']} vs manifest={$expectedKs}");
            }

            $curMaxA     = $dbRow['So_Nguoi_Lon_Toi_Da'] !== null ? (int)$dbRow['So_Nguoi_Lon_Toi_Da'] : null;
            $curMaxC     = $dbRow['So_Tre_Em_Toi_Da'] !== null ? (int)$dbRow['So_Tre_Em_Toi_Da'] : null;
            $curTotCap   = $dbRow['Tong_Suc_Chua_Toi_Da'] !== null ? (int)$dbRow['Tong_Suc_Chua_Toi_Da'] : null;
            $curChildPol = ($dbRow['Chinh_Sach_Tuoi_Tre_Em'] !== null && trim((string)$dbRow['Chinh_Sach_Tuoi_Tre_Em']) !== '')
                ? (string)$dbRow['Chinh_Sach_Tuoi_Tre_Em']
                : null;
            $curBedTxt   = (string)($dbRow['Loai_Giuong'] ?? '');
            $curFlex     = (int)$dbRow['Cau_Hinh_Giuong_Linh_Hoat'];

            $targetMaxA     = $curMaxA;
            $targetMaxC     = $curMaxC;
            $targetTotCap   = $curTotCap;
            $targetChildPol = $curChildPol;
            $targetBedTxt   = $curBedTxt;
            $targetFlex     = $curFlex;
            $updatedFields  = [];
            $bedsChanged    = false;
            $rawBedsAfter   = null;

            // Update ONLY explicitly verified keys in $u (NEVER infer or overwrite unverified fields!)
            foreach ($u as $uk => $uv) {
                if (!in_array($uk, ['max_adults', 'max_children', 'total_cap', 'child_age_policy', 'beds', 'flexible_beds'], true)) {
                    throw new RuntimeException("Unexpected enrichment key '{$uk}' on LP#{$rid}");
                }
            }

            if (array_key_exists('max_adults', $u) && $u['max_adults'] !== null) {
                $targetMaxA = (int)$u['max_adults'];
                $appliedCounters['max_adults']++;
                $updatedFields[] = 'max_adults';
            }
            if (array_key_exists('max_children', $u) && $u['max_children'] !== null) {
                $targetMaxC = (int)$u['max_children'];
                $appliedCounters['max_children']++;
                $updatedFields[] = 'max_children';
            }
            if (array_key_exists('total_cap', $u) && $u['total_cap'] !== null) {
                $targetTotCap = (int)$u['total_cap'];
                $appliedCounters['total_cap']++;
                $updatedFields[] = 'total_cap';
            }
            if (array_key_exists('child_age_policy', $u) && $u['child_age_policy'] !== null) {
                $targetChildPol = boBc178Truncate((string)$u['child_age_policy'], 500);
                $appliedCounters['child_age_policy']++;
                $updatedFields[] = 'child_age_policy';
            }
            if (array_key_exists('beds', $u) && is_array($u['beds']) && count($u['beds']) > 0) {
                $desiredBeds = [];
                $distinctGroups = [];
                foreach ($u['beds'] as $b) {
                    $grp  = max(1, (int)($b['group_no'] ?? 1));
                    $code = trim((string)($b['bed_type'] ?? ''));
                    $qty  = (int)($b['qty'] ?? 0);
                    $distinctGroups[$grp] = true;
                    $desiredBeds[] = [
                        'group' => $grp,
                        'code'  => $code,
                        'qty'   => $qty,
                        'zone'  => '',
                        'note'  => null,
                    ];
                }
                $bedSync = boBc178SyncRoomBedRows($pdo, $rid, $desiredBeds, $bedMeta['codeToId']);
                $bedMutations += $bedSync['mutations'];
                $targetBedTxt = boBc178FormatSyncedBedSummary($bedSync['normalized'], $bedMeta['idToMeta']);
                $targetFlex   = (count($distinctGroups) >= 2) ? 1 : 0;
                $appliedCounters['beds']++;
                $updatedFields[] = 'beds';
                $bedsChanged = true;
                $rawBedsAfter = $u['beds'];
                $enrichedBedRoomIds[] = $rid;
            }

            $needsLpUpdate = (
                $curMaxA !== $targetMaxA
                || $curMaxC !== $targetMaxC
                || $curTotCap !== $targetTotCap
                || $curChildPol !== $targetChildPol
                || $curBedTxt !== $targetBedTxt
                || $curFlex !== $targetFlex
                || (string)($dbRow['Ngay_Xac_Minh_Thong_So'] ?? '') !== BC178_VERIFIED_DATE
            );

            if ($needsLpUpdate) {
                $stUpdLp->execute([
                    ':max_a'     => $targetMaxA,
                    ':max_c'     => $targetMaxC,
                    ':tot_cap'   => $targetTotCap,
                    ':child_pol' => $targetChildPol,
                    ':bed_txt'   => $targetBedTxt,
                    ':flex'      => $targetFlex,
                    ':ver_date'  => BC178_VERIFIED_DATE,
                    ':rid'       => $rid,
                ]);
                $lpMutations += max(1, $stUpdLp->rowCount());
            }

            $rec = [
                'Ma_Loai_Phong'                   => $rid,
                'Ma_Khach_San'                    => $expectedKs,
                'Ten_Loai_Phong'                  => (string)$dbRow['Ten_Loai_Phong'],
                'updated_fields'                  => $updatedFields,
                'beds_changed'                    => $bedsChanged,
                'So_Nguoi_Lon_Toi_Da_after'       => $targetMaxA,
                'So_Tre_Em_Toi_Da_after'          => $targetMaxC,
                'Tong_Suc_Chua_Toi_Da_after'      => $targetTotCap,
                'Loai_Giuong_after'               => $targetBedTxt,
                'Cau_Hinh_Giuong_Linh_Hoat_after' => $targetFlex,
            ];
            if ($bedsChanged) {
                $rec['beds_after'] = $rawBedsAfter;
            }
            $enrichedRecords[] = $rec;
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    sort($enrichedBedRoomIds);

    return [
        'total_enrichments'           => count($enrichments),
        'future_bookings_asserted'    => $futureBookings,
        'lp_row_mutations'            => $lpMutations,
        'bed_row_mutations'           => $bedMutations,
        'fields_targeted_counts'      => $appliedCounters,
        'enriched_beds_32_ids'        => $enrichedBedRoomIds,
        'enriched_existing_rooms_198' => $enrichedRecords,
    ];
}

// ============================================================================
// SECTION 6: Safety Invariants & Least-Privilege Grants Verification
// ============================================================================

function boBc178VerifyInvariantsAndGrants(
    PDO $pdo,
    array $task1Stats,
    array $task2Stats,
    array $beforeSnap
): array {
    $checks = [];

    // 1. Commercial / Licensing / Loyalty / Hidden Demo Zero-Fabrication Invariants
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

    // 2. Honest Coordinate Revert Invariants (285 -> 283 exact / 11 -> 13 est)
    $pubEst = (int)$pdo->query(
        "SELECT COUNT(*) FROM KHACHSAN WHERE Trang_Thai IN ('active','reference') AND An_Danh_Muc_Chinh = 0 AND Toa_Do_Uoc_Luong = 1"
    )->fetchColumn();
    $pubExact = (int)$pdo->query(
        "SELECT COUNT(*) FROM KHACHSAN WHERE Trang_Thai IN ('active','reference') AND An_Danh_Muc_Chinh = 0 AND Toa_Do_Uoc_Luong = 0"
    )->fetchColumn();
    $checks['public_estimated_coords_11_to_13'] = ['pass' => ($pubEst === 13), 'actual' => $pubEst, 'expected' => 13];
    $checks['public_exact_coords_285_to_283']   = ['pass' => ($pubExact === 283), 'actual' => $pubExact, 'expected' => 283];

    $reverted2 = (int)$pdo->query(
        "SELECT COUNT(*) FROM KHACHSAN WHERE Ma_Khach_San IN (257, 265) AND Toa_Do_Uoc_Luong = 1 AND Muc_Do_Chinh_Xac_Toa_Do = 'phuong_xa'"
    )->fetchColumn();
    $checks['reverted_2_hotels_257_265_phuong_xa'] = ['pass' => ($reverted2 === 2), 'actual' => $reverted2, 'expected' => 2];

    $confirmed7 = (int)$pdo->query(
        "SELECT COUNT(*) FROM KHACHSAN WHERE Ma_Khach_San IN (233,234,245,255,260,264,283) AND Toa_Do_Uoc_Luong = 0 AND Muc_Do_Chinh_Xac_Toa_Do = 'chinh_xac'"
    )->fetchColumn();
    $checks['confirmed_7_hotels_kept_exact'] = ['pass' => ($confirmed7 === 7), 'actual' => $confirmed7, 'expected' => 7];

    // 3. Room Completion & Enrichment Totals
    $lpTotal = (int)$pdo->query("SELECT COUNT(*) FROM LOAI_PHONG")->fetchColumn();
    $checks['loai_phong_total_1126_to_1263'] = ['pass' => ($lpTotal === 1263), 'actual' => $lpTotal, 'expected' => 1263];

    $new167Lp = (int)$pdo->query("SELECT COUNT(*) FROM LOAI_PHONG WHERE Ma_Khach_San BETWEEN 355 AND 521")->fetchColumn();
    $checks['new167_rooms_563_to_700'] = ['pass' => ($new167Lp === 700), 'actual' => $new167Lp, 'expected' => 700];

    $pubRoomed = (int)$pdo->query(
        "SELECT COUNT(DISTINCT k.Ma_Khach_San) FROM KHACHSAN k INNER JOIN LOAI_PHONG lp ON lp.Ma_Khach_San = k.Ma_Khach_San WHERE k.An_Danh_Muc_Chinh = 0 AND k.Trang_Thai IN ('active','reference')"
    )->fetchColumn();
    $checks['public_roomed_hotels_230_to_251'] = ['pass' => ($pubRoomed === 251), 'actual' => $pubRoomed, 'expected' => 251];

    $new167Roomed = (int)$pdo->query("SELECT COUNT(DISTINCT Ma_Khach_San) FROM LOAI_PHONG WHERE Ma_Khach_San BETWEEN 355 AND 521")->fetchColumn();
    $checks['new167_roomed_hotels_101_to_122'] = ['pass' => ($new167Roomed === 122), 'actual' => $new167Roomed, 'expected' => 122];

    // All +137 newly assigned rooms strictly tham_khao / active / 0 stock / verified_official / 0 image rights
    $newIds = array_map(static fn(array $r): int => (int)$r['Ma_Loai_Phong'], $task1Stats['assigned_new_rooms_137']);
    $inNew = implode(',', $newIds);
    $badNew = (int)$pdo->query(
        "SELECT COUNT(*) FROM LOAI_PHONG
         WHERE Ma_Loai_Phong IN ({$inNew})
           AND (Trang_Thai <> 'active' OR Trang_Thai_Mo_Ban <> 'tham_khao' OR So_Luong_Phong <> 0
                OR Nguon_Xac_Minh_Du_Lieu <> 'verified_official' OR Xac_Nhan_Quyen_Hinh_Anh <> 0
                OR Url_Nguon_Thong_So IS NULL OR Url_Nguon_Thong_So = '')"
    )->fetchColumn();
    $checks['new_137_strictly_tham_khao_zero_stock_verified'] = ['pass' => ($badNew === 0), 'actual' => $badNew, 'expected' => 0];

    $new137RefPrice = (int)$pdo->query(
        "SELECT COUNT(*) FROM LOAI_PHONG WHERE Ma_Loai_Phong IN ({$inNew}) AND Gia_Tham_Khao_VND IS NOT NULL AND Gia_Tham_Khao_VND > 0"
    )->fetchColumn();
    $new137RefPriceNon473 = (int)$pdo->query(
        "SELECT COUNT(*) FROM LOAI_PHONG WHERE Ma_Loai_Phong IN ({$inNew}) AND Ma_Khach_San <> 473 AND Gia_Tham_Khao_VND IS NOT NULL"
    )->fetchColumn();
    $checks['new_137_official_vnd_only_5_on_ks473'] = [
        'pass'     => ($new137RefPrice === 5 && $new137RefPriceNon473 === 0),
        'actual'   => ['total' => $new137RefPrice, 'non_473' => $new137RefPriceNon473],
        'expected' => ['total' => 5, 'non_473' => 0],
    ];

    $new137WithBeds = (int)$pdo->query(
        "SELECT COUNT(DISTINCT Ma_Loai_Phong) FROM loai_phong_giuong WHERE Ma_Loai_Phong IN ({$inNew})"
    )->fetchColumn();
    $new137NoBedsHonest = (int)$pdo->query(
        "SELECT COUNT(*) FROM LOAI_PHONG lp
         WHERE lp.Ma_Loai_Phong IN ({$inNew})
           AND lp.Loai_Giuong = " . $pdo->quote(BC178_MISSING_BED_TEXT) . "
           AND NOT EXISTS (SELECT 1 FROM loai_phong_giuong lpg WHERE lpg.Ma_Loai_Phong = lp.Ma_Loai_Phong)"
    )->fetchColumn();
    $new137Flex = (int)$pdo->query(
        "SELECT COUNT(*) FROM LOAI_PHONG WHERE Ma_Loai_Phong IN ({$inNew}) AND Cau_Hinh_Giuong_Linh_Hoat = 1"
    )->fetchColumn();
    $checks['new_137_beds_104_struct_33_missing_45_flex'] = [
        'pass'     => ($new137WithBeds === 104 && $new137NoBedsHonest === 33 && $new137Flex === 45),
        'actual'   => ['structured' => $new137WithBeds, 'missing_honest' => $new137NoBedsHonest, 'flexible' => $new137Flex],
        'expected' => ['structured' => 104, 'missing_honest' => 33, 'flexible' => 45],
    ];

    // Zero fake PHONG_TON / GIA_PHONG / reviews / auto-opened hotels on #355..#521
    $newPhongTon = (int)$pdo->query(
        "SELECT COUNT(*) FROM PHONG_TON pt JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = pt.Ma_Loai_Phong WHERE lp.Ma_Khach_San BETWEEN 355 AND 521"
    )->fetchColumn();
    $checks['zero_fake_phong_ton_on_new167'] = ['pass' => ($newPhongTon === 0), 'actual' => $newPhongTon, 'expected' => 0];

    $newGiaPhong = (int)$pdo->query(
        "SELECT COUNT(*) FROM GIA_PHONG gp JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = gp.Ma_Loai_Phong WHERE lp.Ma_Khach_San BETWEEN 355 AND 521"
    )->fetchColumn();
    $checks['zero_fake_gia_phong_on_new167'] = ['pass' => ($newGiaPhong === 0), 'actual' => $newGiaPhong, 'expected' => 0];

    $badNewHotels = (int)$pdo->query(
        "SELECT COUNT(*) FROM KHACHSAN WHERE Ma_Khach_San BETWEEN 355 AND 521 AND (Trang_Thai <> 'reference' OR An_Danh_Muc_Chinh <> 0 OR Ma_Doi_Tac IS NOT NULL OR So_Luong_Danh_Gia <> 0)"
    )->fetchColumn();
    $checks['zero_auto_opened_hotels_on_new167'] = ['pass' => ($badNewHotels === 0), 'actual' => $badNewHotels, 'expected' => 0];

    $newReviews = (int)$pdo->query("SELECT COUNT(*) FROM DANHGIA WHERE Ma_Khach_San BETWEEN 355 AND 521")->fetchColumn();
    $checks['zero_fake_reviews_on_new167'] = ['pass' => ($newReviews === 0), 'actual' => $newReviews, 'expected' => 0];

    // 4. Spotlight Honest-NULL & Enrichment Verification (#355, #399, #401, LP#880, Room #3)
    $spotlightNullAdults = (int)$pdo->query(
        "SELECT COUNT(*) FROM LOAI_PHONG WHERE Ma_Khach_San IN (355, 399, 401) AND So_Nguoi_Lon_Toi_Da IS NOT NULL"
    )->fetchColumn();
    $checks['spotlight_355_399_401_max_adults_strictly_null'] = ['pass' => ($spotlightNullAdults === 0), 'actual' => $spotlightNullAdults, 'expected' => 0];

    $ks399Resolved = (int)$pdo->query(
        "SELECT COUNT(*) FROM LOAI_PHONG lp
         WHERE lp.Ma_Khach_San = 399
           AND lp.So_Nguoi_Lon_Toi_Da IS NULL
           AND lp.So_Tre_Em_Toi_Da = 1
           AND lp.Chinh_Sach_Tuoi_Tre_Em IS NOT NULL AND CHAR_LENGTH(lp.Chinh_Sach_Tuoi_Tre_Em) > 255
           AND EXISTS (SELECT 1 FROM loai_phong_giuong lpg WHERE lpg.Ma_Loai_Phong = lp.Ma_Loai_Phong)"
    )->fetchColumn();
    $checks['ks399_citadines_6_rooms_enriched_no_truncation'] = ['pass' => ($ks399Resolved === 6), 'actual' => $ks399Resolved, 'expected' => 6];

    $lp880 = $pdo->query(
        "SELECT lp.Loai_Giuong, lp.Tong_Suc_Chua_Toi_Da, (SELECT COUNT(*) FROM loai_phong_giuong lpg WHERE lpg.Ma_Loai_Phong = lp.Ma_Loai_Phong) AS bed_rows
         FROM LOAI_PHONG lp WHERE lp.Ma_Loai_Phong = 880"
    )->fetch(PDO::FETCH_ASSOC);
    $lp880Ok = (
        $lp880
        && (string)$lp880['Loai_Giuong'] === '1 Giường đơn + 1 Giường Queen'
        && (int)$lp880['Tong_Suc_Chua_Toi_Da'] === 3
        && (int)$lp880['bed_rows'] === 2
    );
    $checks['lp880_upgraded_single_plus_queen_cap3'] = ['pass' => $lp880Ok, 'actual' => $lp880, 'expected' => ['Loai_Giuong' => '1 Giường đơn + 1 Giường Queen', 'Tong_Suc_Chua_Toi_Da' => 3, 'bed_rows' => 2]];

    $afterRoom3 = $pdo->query(
        "SELECT Ma_Loai_Phong, Ma_Khach_San, Ten_Loai_Phong, Hang_Phong_Chuan, Dien_Tich_M2,
                So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da, Tong_Suc_Chua_Toi_Da, Chinh_Sach_Tuoi_Tre_Em,
                Loai_Giuong, So_Luong_Phong, Trang_Thai, Trang_Thai_Mo_Ban, Nguon_Xac_Minh_Du_Lieu
         FROM LOAI_PHONG WHERE Ma_Loai_Phong = 3"
    )->fetch(PDO::FETCH_ASSOC);
    $room3Unchanged = (($beforeSnap['room_3_snapshot'] ?? null) == $afterRoom3);
    $checks['room_3_luxury_suite_untouched'] = ['pass' => $room3Unchanged, 'actual' => $room3Unchanged, 'expected' => true];

    // 5. Support Ticket & PDPL Schema Verification (LIEN_HE_HOTRO)
    $lhOk = (
        boBc178ColumnExists($pdo, 'lien_he_hotro', 'phan_loai')
        && boBc178ColumnExists($pdo, 'lien_he_hotro', 'muc_do_uu_tien')
        && boBc178IndexExists($pdo, 'lien_he_hotro', 'idx_lhht_phanloai_uutien')
    );
    $checks['lien_he_hotro_sup_gap_01_schema_present'] = ['pass' => $lhOk, 'actual' => $lhOk, 'expected' => true];

    // 6. Least-Privilege Grants Verification (redact password hashes)
    $redactGrant = static function (string $g): string {
        return (string)preg_replace("/IDENTIFIED BY PASSWORD '[^']+'/i", "IDENTIFIED BY PASSWORD '<REDACTED>'", $g);
    };
    $grantsByUser = [];
    foreach (["'bookingone_app'@'localhost'", "'bookingone_app'@'127.0.0.1'", "'bookingone_ai_ro'@'localhost'", "'bookingone_ai_ro'@'127.0.0.1'"] as $u) {
        $grantsByUser[$u] = array_map($redactGrant, $pdo->query("SHOW GRANTS FOR {$u}")->fetchAll(PDO::FETCH_COLUMN));
    }

    $appHasCrudNoDdl = true;
    foreach (["'bookingone_app'@'localhost'", "'bookingone_app'@'127.0.0.1'"] as $au) {
        $joined = implode("\n", $grantsByUser[$au]);
        $hasCrud = (stripos($joined, 'SELECT') !== false && stripos($joined, 'INSERT') !== false && stripos($joined, 'UPDATE') !== false && stripos($joined, 'DELETE') !== false);
        $hasDdl  = (bool)preg_match('/\b(ALTER|DROP|CREATE|ALL PRIVILEGES)\b/i', $joined);
        if (!$hasCrud || $hasDdl) {
            $appHasCrudNoDdl = false;
        }
    }
    $checks['bookingone_app_crud_least_privilege'] = ['pass' => $appHasCrudNoDdl, 'actual' => $appHasCrudNoDdl ? 'CRUD_NO_DDL' : 'VIOLATION', 'expected' => 'CRUD_NO_DDL'];

    $aiHasWrite = false;
    foreach (["'bookingone_ai_ro'@'localhost'", "'bookingone_ai_ro'@'127.0.0.1'"] as $ru) {
        foreach ($grantsByUser[$ru] as $g) {
            if (preg_match('/\b(INSERT|UPDATE|DELETE|ALTER|DROP|CREATE|ALL PRIVILEGES)\b/i', (string)$g)) {
                $aiHasWrite = true;
            }
        }
    }
    $checks['bookingone_ai_ro_strictly_readonly'] = ['pass' => (!$aiHasWrite), 'actual' => $aiHasWrite ? 'HAS_WRITE' : 'READ_ONLY', 'expected' => 'READ_ONLY'];

    $allPass = true;
    foreach ($checks as $c) {
        if (empty($c['pass'])) {
            $allPass = false;
        }
    }

    return [
        'all_passed' => $allPass,
        'checks'     => $checks,
        'grants'     => $grantsByUser,
    ];
}

// ============================================================================
// SECTION 7: Main Execution Flow
// ============================================================================

try {
    $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $dbHost, $dbPort, $dbName);
    $pdo = new PDO($dsn, $dbUser, $dbPass, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci",
    ]);

    $startedAt  = date('c');
    $beforeSnap = boBc178CaptureDbSnapshot($pdo);

    echo "=== BC178 Wave 2A-1 Migration Runner ===\n";
    echo "DB: {$dbName} @ {$dbHost}:{$dbPort} | Started: {$startedAt}\n";

    // 1. Execute SQL 01 (additive prep + honest coord audit revert on #257 & #265)
    $sql01Path = $databaseDir . DIRECTORY_SEPARATOR . 'bc178_01_room_completion_and_coord_audit.sql';
    $sql01Res  = boBc178ExecuteSqlFile($pdo, $sql01Path);
    echo sprintf(
        "[SQL 01] %s -> stmts=%d ddl_applied=%d dml_changed=%d skips=%d status=%s\n",
        $sql01Res['file'],
        $sql01Res['statements_run'],
        $sql01Res['ddl_applied'],
        $sql01Res['dml_rows_changed'],
        $sql01Res['skip_notes_count'],
        (string)$sql01Res['status_marker']
    );

    // 2. Execute SQL 02 (LIEN_HE_HOTRO support classification + PDPL PRV-* auto-classification)
    $sql02Path = $databaseDir . DIRECTORY_SEPARATOR . 'bc178_02_support_and_pdpl_schema.sql';
    $sql02Res  = boBc178ExecuteSqlFile($pdo, $sql02Path);
    echo sprintf(
        "[SQL 02] %s -> stmts=%d ddl_applied=%d dml_changed=%d skips=%d status=%s\n",
        $sql02Res['file'],
        $sql02Res['statements_run'],
        $sql02Res['ddl_applied'],
        $sql02Res['dml_rows_changed'],
        $sql02Res['skip_notes_count'],
        (string)$sql02Res['status_marker']
    );

    // 3. Load authoritative Wave 1 manifest & bed metadata
    $manifestPath = $roomEvidenceDir . DIRECTORY_SEPARATOR . 'HOTEL_ROOM_COMPLETION_MANIFEST_BC178.json';
    $manifestData = boBc178ReadJsonFile($manifestPath);
    $bedMeta      = boBc178LoadBedMeta($pdo);

    // 4. Task 1: Insert +137 verified official new rooms across 21 newly roomed hotels
    $task1Stats = boBc178Ingest137NewRooms($pdo, $manifestData, $bedMeta);
    echo sprintf(
        "[TASK 1 +137 ROOMS] hotels_roomed=%d empty=%d total=%d inserted=%d dedup=%d updated=%d bed_mut=%d amen_ins=%d\n",
        $task1Stats['newly_roomed_hotels'],
        $task1Stats['honestly_empty_hotels'],
        $task1Stats['total_new_verified_rooms'],
        $task1Stats['rooms_inserted'],
        $task1Stats['rooms_existing_dedup'],
        $task1Stats['rooms_updated'],
        $task1Stats['bed_row_mutations'],
        $task1Stats['amenities_room_rows_inserted']
    );

    // 5. Task 2: Apply 198 verified official enrichments on existing BC177 rooms
    $task2Stats = boBc178Apply198ExistingEnrichments($pdo, $manifestData, $bedMeta);
    echo sprintf(
        "[TASK 2 198 ENRICH] total=%d future_bookings=%d lp_mut=%d bed_mut=%d\n",
        $task2Stats['total_enrichments'],
        $task2Stats['future_bookings_asserted'],
        $task2Stats['lp_row_mutations'],
        $task2Stats['bed_row_mutations']
    );

    // 6. Verify all safety invariants & grants
    $verification = boBc178VerifyInvariantsAndGrants($pdo, $task1Stats, $task2Stats, $beforeSnap);
    $afterSnap    = boBc178CaptureDbSnapshot($pdo);

    $totalMutationsThisRun = (int)$sql01Res['ddl_applied']
        + (int)$sql01Res['dml_rows_changed']
        + (int)$sql02Res['ddl_applied']
        + (int)$sql02Res['dml_rows_changed']
        + (int)$task1Stats['rooms_inserted']
        + (int)$task1Stats['rooms_updated']
        + (int)$task1Stats['bed_row_mutations']
        + (int)$task1Stats['amenities_room_rows_inserted']
        + (int)$task2Stats['lp_row_mutations']
        + (int)$task2Stats['bed_row_mutations'];

    echo sprintf(
        "[VERIFY] all_passed=%s | total_mutations=%d | LOAI_PHONG=%d | loai_phong_giuong=%d | roomed_public=%d | exact_coords=%d/%d (est=%d)\n",
        $verification['all_passed'] ? 'TRUE' : 'FALSE',
        $totalMutationsThisRun,
        $afterSnap['loai_phong_total'],
        $afterSnap['loai_phong_giuong_count'],
        $afterSnap['khachsan_public_roomed_hotels'],
        $afterSnap['khachsan_public_exact_coords'],
        $afterSnap['khachsan_public_total'],
        $afterSnap['khachsan_public_estimated_coords']
    );

    if (!$verification['all_passed']) {
        foreach ($verification['checks'] as $ck => $cv) {
            if (empty($cv['pass'])) {
                echo "  FAIL: {$ck} actual=" . json_encode($cv['actual'], JSON_UNESCAPED_UNICODE) . " expected=" . json_encode($cv['expected'], JSON_UNESCAPED_UNICODE) . "\n";
            }
        }
        throw new RuntimeException('One or more BC178 safety invariants failed!');
    }

    // 7. Collect post-migration coordinate audit rows & LIEN_HE_HOTRO rows for proof
    $coordReverted2 = $pdo->query(
        "SELECT Ma_Khach_San, Ten_Khach_San, Vi_Do, Kinh_Do, Toa_Do_Uoc_Luong,
                Muc_Do_Chinh_Xac_Toa_Do, Nguon_Toa_Do, Wikidata_Qid, Ngay_Xac_Minh_Toa_Do
         FROM KHACHSAN WHERE Ma_Khach_San IN (257, 265) ORDER BY Ma_Khach_San ASC"
    )->fetchAll(PDO::FETCH_ASSOC);

    $coordConfirmed7 = $pdo->query(
        "SELECT Ma_Khach_San, Ten_Khach_San, Vi_Do, Kinh_Do, Toa_Do_Uoc_Luong,
                Muc_Do_Chinh_Xac_Toa_Do, Nguon_Toa_Do, Wikidata_Qid, Ngay_Xac_Minh_Toa_Do
         FROM KHACHSAN WHERE Ma_Khach_San IN (233,234,245,255,260,264,283) ORDER BY Ma_Khach_San ASC"
    )->fetchAll(PDO::FETCH_ASSOC);

    $lhRowsSummary = $pdo->query(
        "SELECT Phan_Loai, Muc_Do_Uu_Tien, Trang_Thai, COUNT(*) AS cnt
         FROM LIEN_HE_HOTRO
         GROUP BY Phan_Loai, Muc_Do_Uu_Tien, Trang_Thai
         ORDER BY Phan_Loai, Muc_Do_Uu_Tien"
    )->fetchAll(PDO::FETCH_ASSOC);

    // 8. Write/Update MIGRATION_EXECUTION_PROOF_BC178.json preserving Run #1 baseline & Run #1+#2 history
    $proofPath = $roomEvidenceDir . DIRECTORY_SEPARATOR . 'MIGRATION_EXECUTION_PROOF_BC178.json';
    $priorProof = is_file($proofPath) ? json_decode((string)file_get_contents($proofPath), true) : null;
    $existingRuns = (is_array($priorProof) && is_array($priorProof['runs'] ?? null)) ? $priorProof['runs'] : [];
    $baselineBeforeBc178 = (is_array($priorProof) && is_array($priorProof['baseline_before_bc178'] ?? null))
        ? $priorProof['baseline_before_bc178']
        : $beforeSnap;

    $runNum = count($existingRuns) + 1;
    $thisRunEntry = [
        'run_number'          => $runNum,
        'started_at'          => $startedAt,
        'completed_at'        => date('c'),
        'errors_count'        => 0,
        'total_mutations'     => $totalMutationsThisRun,
        'sql_01_migration'    => $sql01Res,
        'sql_02_migration'    => $sql02Res,
        'task1_new_137_summary' => [
            'newly_roomed_hotels'                          => $task1Stats['newly_roomed_hotels'],
            'honestly_empty_hotels'                        => $task1Stats['honestly_empty_hotels'],
            'total_new_verified_rooms'                     => $task1Stats['total_new_verified_rooms'],
            'rooms_inserted'                               => $task1Stats['rooms_inserted'],
            'rooms_existing_dedup'                         => $task1Stats['rooms_existing_dedup'],
            'rooms_updated'                                => $task1Stats['rooms_updated'],
            'bed_row_mutations'                            => $task1Stats['bed_row_mutations'],
            'amenities_room_rows_inserted'                 => $task1Stats['amenities_room_rows_inserted'],
            'amenities_hotel_level_excluded_from_room_tbl' => $task1Stats['amenities_hotel_level_excluded_from_room_tbl'],
        ],
        'task2_enrich_198_summary' => [
            'total_enrichments'        => $task2Stats['total_enrichments'],
            'future_bookings_asserted' => $task2Stats['future_bookings_asserted'],
            'lp_row_mutations'         => $task2Stats['lp_row_mutations'],
            'bed_row_mutations'        => $task2Stats['bed_row_mutations'],
            'fields_targeted_counts'   => $task2Stats['fields_targeted_counts'],
        ],
    ];
    $existingRuns[] = $thisRunEntry;

    $idempotencyVerified = false;
    foreach ($existingRuns as $er) {
        if ((int)($er['run_number'] ?? 0) >= 2 && (int)($er['errors_count'] ?? 1) === 0 && (int)($er['total_mutations'] ?? 1) === 0) {
            $idempotencyVerified = true;
        }
    }

    $assignedIds = array_map(static fn(array $r): int => (int)$r['Ma_Loai_Phong'], $task1Stats['assigned_new_rooms_137']);

    $proofPayload = [
        'proof_id'              => 'MIGRATION_EXECUTION_PROOF_BC178',
        'generated_by'          => 'bc178-w2-db-catalog (database/run_bc178_migrations.php)',
        'database'              => $dbName,
        'verified_date'         => BC178_VERIFIED_DATE,
        'latest_run_at'         => date('c'),
        'total_runs_recorded'   => count($existingRuns),
        'idempotency_verified'  => $idempotencyVerified,
        'authoritative_inputs'  => [
            'room_completion_manifest' => 'evidence/bc178/02_room_completion/HOTEL_ROOM_COMPLETION_MANIFEST_BC178.json',
            'coord_arch_audit'         => 'evidence/bc178/04_maps_and_coords/MAP_COORDS_AND_ARCH_AUDIT_BC178.json',
            'pms_ops_audit'            => 'evidence/bc178/05_pms_ops_runtime/PMS_PAYMENT_OPS_AUDIT_BC178.json',
        ],
        'baseline_before_bc178' => $baselineBeforeBc178,
        'after_latest_run'      => $afterSnap,
        'delta_summary'         => [
            'base_tables_delta'                 => $afterSnap['base_tables'] - $baselineBeforeBc178['base_tables'],
            'foreign_keys_delta'                => $afterSnap['foreign_keys'] - $baselineBeforeBc178['foreign_keys'],
            'unique_indexes_added'              => $afterSnap['unique_indexes'] - $baselineBeforeBc178['unique_indexes'],
            'public_exact_coords_before'        => $baselineBeforeBc178['khachsan_public_exact_coords'],
            'public_exact_coords_after'         => $afterSnap['khachsan_public_exact_coords'],
            'public_exact_coords_pct_after'     => $afterSnap['khachsan_public_exact_coords_pct'],
            'public_estimated_coords_before'    => $baselineBeforeBc178['khachsan_public_estimated_coords'],
            'public_estimated_coords_after'     => $afterSnap['khachsan_public_estimated_coords'],
            'public_estimated_coords_delta'     => $afterSnap['khachsan_public_estimated_coords'] - $baselineBeforeBc178['khachsan_public_estimated_coords'],
            'public_roomed_hotels_before'       => $baselineBeforeBc178['khachsan_public_roomed_hotels'],
            'public_roomed_hotels_after'        => $afterSnap['khachsan_public_roomed_hotels'],
            'public_roomed_hotels_delta'        => $afterSnap['khachsan_public_roomed_hotels'] - $baselineBeforeBc178['khachsan_public_roomed_hotels'],
            'new167_empty_hotels_before'        => $baselineBeforeBc178['khachsan_new167_empty_hotels'],
            'new167_empty_hotels_after'         => $afterSnap['khachsan_new167_empty_hotels'],
            'loai_phong_before'                 => $baselineBeforeBc178['loai_phong_total'],
            'loai_phong_after'                  => $afterSnap['loai_phong_total'],
            'loai_phong_added'                  => $afterSnap['loai_phong_total'] - $baselineBeforeBc178['loai_phong_total'],
            'new_ma_loai_phong_min'             => min($assignedIds),
            'new_ma_loai_phong_max'             => max($assignedIds),
            'loai_phong_giuong_before'          => $baselineBeforeBc178['loai_phong_giuong_count'],
            'loai_phong_giuong_after'           => $afterSnap['loai_phong_giuong_count'],
            'loai_phong_giuong_delta'           => $afterSnap['loai_phong_giuong_count'] - $baselineBeforeBc178['loai_phong_giuong_count'],
            'loai_phong_with_beds_before'       => $baselineBeforeBc178['loai_phong_with_structured_beds'],
            'loai_phong_with_beds_after'        => $afterSnap['loai_phong_with_structured_beds'],
            'loai_phong_with_beds_delta'        => $afterSnap['loai_phong_with_structured_beds'] - $baselineBeforeBc178['loai_phong_with_structured_beds'],
            'loai_phong_flexible_before'        => $baselineBeforeBc178['loai_phong_flexible_beds_count'],
            'loai_phong_flexible_after'         => $afterSnap['loai_phong_flexible_beds_count'],
            'loai_phong_flexible_delta'         => $afterSnap['loai_phong_flexible_beds_count'] - $baselineBeforeBc178['loai_phong_flexible_beds_count'],
            'loai_phong_missing_bed_txt_before' => $baselineBeforeBc178['loai_phong_with_missing_bed_text'],
            'loai_phong_missing_bed_txt_after'  => $afterSnap['loai_phong_with_missing_bed_text'],
            'loai_phong_tiennghi_before'        => $baselineBeforeBc178['loai_phong_tiennghi_count'],
            'loai_phong_tiennghi_after'         => $afterSnap['loai_phong_tiennghi_count'],
            'loai_phong_tiennghi_added'         => $afterSnap['loai_phong_tiennghi_count'] - $baselineBeforeBc178['loai_phong_tiennghi_count'],
            'loai_phong_ref_price_before'       => $baselineBeforeBc178['loai_phong_with_gia_tham_khao_vnd'],
            'loai_phong_ref_price_after'        => $afterSnap['loai_phong_with_gia_tham_khao_vnd'],
            'phong_ton_delta'                   => $afterSnap['phong_ton_total'] - $baselineBeforeBc178['phong_ton_total'],
            'gia_phong_delta'                   => $afterSnap['gia_phong_total'] - $baselineBeforeBc178['gia_phong_total'],
            'danhgia_delta'                     => $afterSnap['danhgia_total'] - $baselineBeforeBc178['danhgia_total'],
            'datphong_delta'                    => $afterSnap['datphong_total'] - $baselineBeforeBc178['datphong_total'],
        ],
        'coord_audit_reverts_2'         => $coordReverted2,
        'coord_audit_confirmed_exact_7' => $coordConfirmed7,
        'support_and_pdpl_schema'       => [
            'table'                => 'LIEN_HE_HOTRO',
            'columns_added'        => ['Phan_Loai', 'Muc_Do_Uu_Tien'],
            'index_added'          => 'idx_lhht_phanloai_uutien',
            'live_row_breakdown'   => $lhRowsSummary,
        ],
        'task1_new_137_field_coverage'  => [
            'rooms_with_structured_beds'        => $task1Stats['rooms_with_structured_beds'],
            'rooms_missing_beds_honest'         => $task1Stats['rooms_missing_beds_honest'],
            'rooms_with_flexible_beds'          => $task1Stats['rooms_with_flexible_beds'],
            'rooms_with_area_sqm'               => $task1Stats['rooms_with_area_sqm'],
            'rooms_with_explicit_adults'        => $task1Stats['rooms_with_explicit_adults'],
            'rooms_with_explicit_children'      => $task1Stats['rooms_with_explicit_children'],
            'rooms_with_total_cap'              => $task1Stats['rooms_with_total_cap'],
            'rooms_with_child_age_policy'       => $task1Stats['rooms_with_child_age_policy'],
            'rooms_with_official_vnd_ref_price' => $task1Stats['rooms_with_official_vnd_ref_price'],
            'room_amenity_policy'               => 'Linked only active room-scoped TIENNGHI (Loai_Tien_Nghi=room OR Ma_Tien_Nghi=1 Wifi), excluding hotel-level facilities (pool/gym/bar/restaurant/meeting room) from LOAI_PHONG_TIENNGHI for 100% parity with existing 3,423 links.',
        ],
        'invariants_and_grants'         => $verification,
        'runs'                          => $existingRuns,
        'stage_2a2_handoff'             => [
            'ready_for_bc178_w2_real_photos' => true,
            'new_room_count'                 => count($assignedIds),
            'new_ma_loai_phong_min'          => min($assignedIds),
            'new_ma_loai_phong_max'          => max($assignedIds),
            'enriched_bed_rooms_32_ids'      => $task2Stats['enriched_beds_32_ids'],
            'assigned_new_rooms_by_hotel_21' => $task1Stats['assigned_new_rooms_by_hotel_21'],
        ],
        'assigned_new_rooms_137'        => $task1Stats['assigned_new_rooms_137'],
        'enriched_existing_rooms_198'   => $task2Stats['enriched_existing_rooms_198'],
    ];

    file_put_contents(
        $proofPath,
        json_encode($proofPayload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n"
    );

    echo "Wrote proof: {$proofPath}\n";
    echo "=== RUN #{$runNum} COMPLETE (0 ERRORS, {$totalMutationsThisRun} MUTATIONS, idempotency_verified=" . ($idempotencyVerified ? 'TRUE' : 'PENDING_RUN2') . ") ===\n";
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'FATAL ERROR: ' . $e->getMessage() . "\n");
    exit(1);
}

<?php
declare(strict_types=1);

/**
 * BC177 Wave 2A-1 Idempotent Database Migration Runner:
 *  - Governance v2.3 Forensic Media Columns + Index on QUAN_TRI_BAN_QUYEN_ANH
 *  - Official Provenance & Reference Rate Columns on LOAI_PHONG
 *  - W2-PERF-01 Covering Indexes on LOAI_PHONG, ANH_LOAI_PHONG & KHACHSAN
 *  - 9 Multi-Source Verified Exact Coordinates (20 -> 11 public estimated; 285/296 = 96.28% exact)
 *  - 44 Official-Source-Verified Legacy Room Fixes (0 active/future booking conflict)
 *  - +563 Official-Website Verified Room Types Across 101 New Hotels (#355..#521)
 *    (strictly Trang_Thai_Mo_Ban='tham_khao', So_Luong_Phong=0, 0 PHONG_TON, 0 GIA_PHONG)
 *
 * Strictly CLI-only. Sole DB: `ql_datphongkhachsan` (127.0.0.1:3306).
 *
 * Usage:
 *   C:\xampp\php\php.exe D:\Do_An_Tot_Nghiep\BookingOne\database\run_bc177_migrations.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo '403 Forbidden: CLI execution only.';
    exit(1);
}

date_default_timezone_set('Asia/Ho_Chi_Minh');

$dbHost = getenv('BC177_MIGRATE_DB_HOST') ?: '127.0.0.1';
$dbPort = getenv('BC177_MIGRATE_DB_PORT') ?: '3306';
$dbName = getenv('BC177_MIGRATE_DB_NAME') ?: 'ql_datphongkhachsan';
$dbUser = getenv('BC177_MIGRATE_DB_USER') ?: 'root';
$dbPass = getenv('BC177_MIGRATE_DB_PASS');
if ($dbPass === false) {
    $dbPass = '';
}

$databaseDir = __DIR__;
$projectRoot = dirname($databaseDir);
$evidenceDir = $projectRoot . DIRECTORY_SEPARATOR . 'evidence' . DIRECTORY_SEPARATOR . 'bc177' . DIRECTORY_SEPARATOR . '04_hotel_room_expansion';

const BC177_VERIFIED_DATE = '2026-12-07';
const BC177_MISSING_BED_TEXT = 'Đang cập nhật cấu hình giường';

// ============================================================================
// SECTION 1: Helper Utilities (SQL Splitter, Executor, Normalizers, Slugger)
// ============================================================================

/**
 * Split a SQL script into individual statements while respecting quotes & comments.
 *
 * @return string[]
 */
function boBc177SplitSqlStatements(string $sql): array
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
function boBc177ExecuteSqlFile(PDO $pdo, string $filePath): array
{
    if (!is_file($filePath)) {
        throw new RuntimeException('Migration file not found: ' . $filePath);
    }
    $raw = file_get_contents($filePath);
    if ($raw === false) {
        throw new RuntimeException('Cannot read migration file: ' . $filePath);
    }

    $statements = boBc177SplitSqlStatements($raw);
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

function boBc177StripVietnamese(string $text): string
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
        'ë'=>'e','ï'=>'i','ö'=>'o','ü'=>'u','é'=>'e','è'=>'e','ê'=>'e','ç'=>'c','ñ'=>'n','ô'=>'o','î'=>'i','û'=>'u','â'=>'a','à'=>'a','á'=>'a',
        'Ë'=>'E','Ï'=>'I','Ö'=>'O','Ü'=>'U','Ç'=>'C','Ñ'=>'N',
    ];
    return strtr($text, $map);
}

function boBc177Slugify(string $text, int $maxLen = 175): string
{
    $ascii = strtolower(boBc177StripVietnamese($text));
    $slug = trim((string)preg_replace('/[^a-z0-9]+/', '-', $ascii), '-');
    if ($slug === '') {
        $slug = 'room-' . substr(md5($text), 0, 8);
    }
    if (strlen($slug) > $maxLen) {
        $slug = rtrim(substr($slug, 0, $maxLen), '-');
    }
    return $slug;
}

function boBc177Truncate(?string $val, int $maxLen): ?string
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

function boBc177ReadJsonFile(string $path): array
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

function boBc177ColumnExists(PDO $pdo, string $tableLower, string $colLower): bool
{
    $st = $pdo->prepare(
        "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = :t AND LOWER(COLUMN_NAME) = :c"
    );
    $st->execute([':t' => strtolower($tableLower), ':c' => strtolower($colLower)]);
    return (int)$st->fetchColumn() > 0;
}

function boBc177IndexExists(PDO $pdo, string $tableLower, string $idxLower): bool
{
    $st = $pdo->prepare(
        "SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = :t AND LOWER(INDEX_NAME) = :i"
    );
    $st->execute([':t' => strtolower($tableLower), ':i' => strtolower($idxLower)]);
    return (int)$st->fetchColumn() > 0;
}

function boBc177NormalizeHangPhongChuan(?string $raw): string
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

/**
 * Map verified official room amenity strings cleanly to existing TIENNGHI IDs ONLY.
 * Zero hallucination: every match requires an explicit verified amenity token.
 *
 * Existing TIENNGHI IDs mapped:
 *   1  = Wifi miễn phí
 *   5  = Điều hòa
 *   12 = Tủ lạnh
 *   13 = Nước nóng
 *   14 = Vòi tắm đứng
 *   15 = Ban công riêng
 *   16 = Bồn tắm nằm
 *   17 = Két an toàn
 *   18 = Máy sấy tóc
 *   19 = Ấm đun siêu tốc
 *   20 = Bàn làm việc
 *   21 = TV màn hình phẳng
 *
 * @param string[] $amenities
 * @param array<int,bool> $validTienNghiIds
 * @return int[]
 */
function boBc177MapRoomAmenitiesToTienNghiIds(array $amenities, array $validTienNghiIds): array
{
    $found = [];
    foreach ($amenities as $raw) {
        $s = mb_strtolower(trim((string)$raw), 'UTF-8');
        if ($s === '') {
            continue;
        }
        $ids = [];

        // 1: Wi-Fi / Internet
        if (preg_match('/(^|[^a-z])wi-?fi($|[^a-z])|wireless internet|high[- ]speed internet|internet access|free internet/u', $s)) {
            $ids[] = 1;
        }
        // 5: Air conditioning (strictly bounded; never matches "tea/coffee")
        if (preg_match('/air[- _]?condition|(^|[^a-z\/])a\/c($|[^a-z\/])|(^|[^a-z])ac($|[^a-z])|climate control|điều hòa|máy lạnh/u', $s)) {
            $ids[] = 5;
        }
        // 12: Refrigerator
        if (preg_match('/refrigerator|mini[- _]?fridge|(^|[^a-z])fridge($|[^a-z])|tủ lạnh/u', $s)) {
            $ids[] = 12;
        }
        // 13: Hot water
        if (preg_match('/hot water|hot\/cold water|water heater|nước nóng|bình nóng lạnh/u', $s)) {
            $ids[] = 13;
        }
        // 14: Shower (exclude "shower toilet" bidet)
        if (preg_match('/shower|vòi tắm|vòi sen|phòng tắm đứng/u', $s)
            && strpos($s, 'shower toilet') === false
            && strpos($s, 'no shower') === false
            && strpos($s, 'without shower') === false) {
            $ids[] = 14;
        }
        // 15: Private balcony / terrace (exclude uncertain/optional balconies)
        if (preg_match('/balcon|ban công|private terrace/u', $s)
            && strpos($s, 'no balcony') === false
            && strpos($s, 'without balcony') === false
            && strpos($s, 'window or balcony') === false
            && strpos($s, 'subject to availability') === false
            && strpos($s, 'juliet') === false) {
            $ids[] = 15;
        }
        // 16: Bathtub / Jacuzzi in-room (exclude hotel facility access or selected rooms)
        if (preg_match('/bath ?tub|soaking tub|jacuzzi|whirlpool|bồn tắm/u', $s)
            && strpos($s, 'no bathtub') === false
            && strpos($s, 'without bathtub') === false
            && strpos($s, 'access') === false
            && strpos($s, 'selected rooms') === false) {
            $ids[] = 16;
        }
        // 17: Safe / safety box
        if (preg_match('/(^|[^a-z])safe($|[^a-z])|safety[- _]?box|in-?room safe|electronic safe|safe[- _]?box|deposit[- _]?box|két sắt|két an toàn/u', $s)) {
            $ids[] = 17;
        }
        // 18: Hair dryer
        if (preg_match('/hair[- _]?dryer|máy sấy tóc/u', $s)) {
            $ids[] = 18;
        }
        // 19: Electric kettle
        if (preg_match('/kettle|ấm đun|water boiler/u', $s)) {
            $ids[] = 19;
        }
        // 20: Work / writing desk
        if (preg_match('/(^|[^a-z])desk($|[^a-z])|work[- _]?desk|writing[- _]?desk|working[- _]?desk|workstation|bàn làm việc/u', $s)) {
            $ids[] = 20;
        }
        // 21: Flat-screen / LCD / LED / Smart / IPTV / Cable TV (exclude standalone apple_tv)
        if ($s !== 'apple_tv'
            && preg_match('/(^|[^a-z])tv($|[^a-z])|television|iptv|smart[- _]?tv|lcd[- _]?tv|led[- _]?tv|cable[- _]?tv|flat[- _]?screen[- _]?tv|flat_screen_web_tv|tv_vod|tv_\d+|tivi/u', $s)) {
            $ids[] = 21;
        }

        foreach ($ids as $tid) {
            if (isset($validTienNghiIds[$tid])) {
                $found[$tid] = true;
            }
        }
    }

    $result = array_keys($found);
    sort($result);
    return $result;
}

// ============================================================================
// SECTION 2: Canonical Bed Sync & Deterministic Loai_Giuong Formatter
// ============================================================================

function boBc177LoadBedMeta(PDO $pdo): array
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
 * Matches BC176 & booking_khach_san/includes/functions.php ordering:
 *   Within each Nhom_Cau_Hinh: sorted by Thu_Tu_Hien_Thi, joined by ' + '.
 *   Across distinct Nhom_Cau_Hinh: joined by ' hoặc '.
 */
function boBc177FormatSyncedBedSummary(array $desiredNormRows, array $idToMeta): string
{
    if ($desiredNormRows === []) {
        return BC177_MISSING_BED_TEXT;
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
    return $groupStrings !== [] ? implode(' hoặc ', $groupStrings) : BC177_MISSING_BED_TEXT;
}

/**
 * Sync exact desired bed rows into loai_phong_giuong for one Ma_Loai_Phong.
 * Returns exact count of DB row mutations (0 when already identical!).
 *
 * @param array<int,array{group:int,code:string,qty:int,zone?:string,note?:?string}> $desiredBeds
 * @return array{mutations:int,normalized:array}
 */
function boBc177SyncRoomBedRows(PDO $pdo, int $roomId, array $desiredBeds, array $codeToId): array
{
    $desiredNorm = [];
    foreach ($desiredBeds as $d) {
        $g    = max(1, (int)($d['group'] ?? 1));
        $code = trim((string)($d['code'] ?? ''));
        $qty  = (int)($d['qty'] ?? 0);
        $zone = trim((string)($d['zone'] ?? ''));
        $note = isset($d['note']) && $d['note'] !== null && trim((string)$d['note']) !== ''
            ? boBc177Truncate((string)$d['note'], 255)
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
// SECTION 3: DB Snapshot & W2-PERF-01 EXPLAIN Collector
// ============================================================================

function boBc177CaptureExplainChecks(PDO $pdo): array
{
    $queries = [
        'loai_phong_hotel_rooms_order' => "EXPLAIN SELECT lp.* FROM LOAI_PHONG lp WHERE lp.Ma_Khach_San = 1 AND lp.Trang_Thai = 'active' ORDER BY lp.So_Nguoi_Lon_Toi_Da ASC, lp.Ma_Loai_Phong ASC",
        'anh_loai_phong_main_thumb'    => "EXPLAIN SELECT alp.Duong_Dan_Anh FROM ANH_LOAI_PHONG alp WHERE alp.Ma_Loai_Phong = 1 AND alp.La_Anh_Chinh = 1 ORDER BY alp.Thu_Tu_Hien_Thi LIMIT 1",
        'khachsan_public_default_rank' => "EXPLAIN SELECT k.Ma_Khach_San, k.Ten_Khach_San FROM KHACHSAN k WHERE k.An_Danh_Muc_Chinh = 0 AND k.Trang_Thai IN ('active','reference') ORDER BY k.Noi_Bat DESC, k.Diem_Danh_Gia DESC, k.Ma_Khach_San DESC LIMIT 20",
    ];
    $out = [];
    foreach ($queries as $name => $sql) {
        $row = $pdo->query($sql)->fetch(PDO::FETCH_ASSOC);
        $extra = (string)($row['Extra'] ?? '');
        $out[$name] = [
            'key'           => $row['key'] ?? null,
            'type'          => $row['type'] ?? null,
            'rows'          => isset($row['rows']) ? (int)$row['rows'] : null,
            'extra'         => $extra,
            'uses_filesort' => (stripos($extra, 'Using filesort') !== false),
        ];
    }
    return $out;
}

function boBc177CaptureDbSnapshot(PDO $pdo): array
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

    $hasUrlCol = boBc177ColumnExists($pdo, 'loai_phong', 'url_nguon_thong_so');
    $hasPriceCol = boBc177ColumnExists($pdo, 'loai_phong', 'gia_tham_khao_vnd');

    $room3 = $pdo->query(
        "SELECT Ma_Loai_Phong, Ma_Khach_San, Ten_Loai_Phong, Hang_Phong_Chuan, Dien_Tich_M2,
                So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da, Tong_Suc_Chua_Toi_Da, Loai_Giuong,
                So_Luong_Phong, Trang_Thai, Trang_Thai_Mo_Ban, Nguon_Xac_Minh_Du_Lieu
         FROM LOAI_PHONG WHERE Ma_Loai_Phong = 3"
    )->fetch(PDO::FETCH_ASSOC);

    $lp563 = $pdo->query(
        "SELECT lp.Ma_Loai_Phong, lp.Ten_Loai_Phong, lp.Trang_Thai_Mo_Ban, lp.Nguon_Xac_Minh_Du_Lieu,
                (SELECT COUNT(*) FROM loai_phong_giuong lpg WHERE lpg.Ma_Loai_Phong = lp.Ma_Loai_Phong) AS bed_rows
         FROM LOAI_PHONG lp WHERE lp.Ma_Loai_Phong = 563"
    )->fetch(PDO::FETCH_ASSOC);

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
        'loai_phong_with_url_nguon'              => $hasUrlCol ? (int)$pdo->query("SELECT COUNT(*) FROM LOAI_PHONG WHERE Url_Nguon_Thong_So IS NOT NULL AND Url_Nguon_Thong_So <> ''")->fetchColumn() : 0,
        'loai_phong_with_gia_tham_khao_vnd'      => $hasPriceCol ? (int)$pdo->query("SELECT COUNT(*) FROM LOAI_PHONG WHERE Gia_Tham_Khao_VND IS NOT NULL AND Gia_Tham_Khao_VND > 0")->fetchColumn() : 0,
        'loai_phong_with_null_max_adults'        => (int)$pdo->query("SELECT COUNT(*) FROM LOAI_PHONG WHERE So_Nguoi_Lon_Toi_Da IS NULL")->fetchColumn(),
        'loai_phong_with_missing_bed_text'       => (int)$pdo->query("SELECT COUNT(*) FROM LOAI_PHONG WHERE Loai_Giuong = " . $pdo->quote(BC177_MISSING_BED_TEXT))->fetchColumn(),
        'loai_phong_giuong_count'                => (int)$pdo->query("SELECT COUNT(*) FROM loai_phong_giuong")->fetchColumn(),
        'loai_phong_with_structured_beds'        => (int)$pdo->query("SELECT COUNT(DISTINCT Ma_Loai_Phong) FROM loai_phong_giuong")->fetchColumn(),
        'loai_phong_flexible_beds_count'         => (int)$pdo->query("SELECT COUNT(*) FROM LOAI_PHONG WHERE Cau_Hinh_Giuong_Linh_Hoat = 1")->fetchColumn(),
        'loai_phong_tiennghi_count'              => (int)$pdo->query("SELECT COUNT(*) FROM LOAI_PHONG_TIENNGHI")->fetchColumn(),
        'phong_ton_total'                        => (int)$pdo->query("SELECT COUNT(*) FROM PHONG_TON")->fetchColumn(),
        'gia_phong_total'                        => (int)$pdo->query("SELECT COUNT(*) FROM GIA_PHONG")->fetchColumn(),
        'danhgia_total'                          => (int)$pdo->query("SELECT COUNT(*) FROM DANHGIA")->fetchColumn(),
        'datphong_total'                         => (int)$pdo->query("SELECT COUNT(*) FROM DATPHONG")->fetchColumn(),
        'commercial_verified_images'             => (int)$pdo->query("SELECT COUNT(*) FROM QUAN_TRI_BAN_QUYEN_ANH WHERE Trang_Thai_Ban_Quyen = 'commercial_verified' OR Da_Xac_Minh_Thuong_Mai = 1")->fetchColumn(),
        'loai_phong_image_rights_approved'       => (int)$pdo->query("SELECT COUNT(*) FROM LOAI_PHONG WHERE Xac_Nhan_Quyen_Hinh_Anh = 1")->fetchColumn(),
        'loyalty_tiers_active'                   => (int)$pdo->query("SELECT COUNT(*) FROM cau_hinh_hang_thanh_vien WHERE Kich_Hoat = 1")->fetchColumn(),
        'governance_v23_schema'                  => [
            'Phan_Loai_Phap_Y'       => boBc177ColumnExists($pdo, 'quan_tri_ban_quyen_anh', 'phan_loai_phap_y'),
            'Tac_Gia_Anh'            => boBc177ColumnExists($pdo, 'quan_tri_ban_quyen_anh', 'tac_gia_anh'),
            'Url_Trang_Nguon'        => boBc177ColumnExists($pdo, 'quan_tri_ban_quyen_anh', 'url_trang_nguon'),
            'Url_Tep_Goc'            => boBc177ColumnExists($pdo, 'quan_tri_ban_quyen_anh', 'url_tep_goc'),
            'Bang_Chung_Camera_Exif' => boBc177ColumnExists($pdo, 'quan_tri_ban_quyen_anh', 'bang_chung_camera_exif'),
            'idx_qt_phan_loai_phap_y'=> boBc177IndexExists($pdo, 'quan_tri_ban_quyen_anh', 'idx_qt_phan_loai_phap_y'),
        ],
        'loai_phong_bc177_schema'                => [
            'Url_Nguon_Thong_So'         => $hasUrlCol,
            'Ngay_Xac_Minh_Thong_So'     => boBc177ColumnExists($pdo, 'loai_phong', 'ngay_xac_minh_thong_so'),
            'Gia_Tham_Khao_VND'          => $hasPriceCol,
            'idx_lp_ks_status_adults_id' => boBc177IndexExists($pdo, 'loai_phong', 'idx_lp_ks_status_adults_id'),
            'idx_lp_ks_ten_phong'        => boBc177IndexExists($pdo, 'loai_phong', 'idx_lp_ks_ten_phong'),
            'idx_anhlp_lp_main_order'    => boBc177IndexExists($pdo, 'anh_loai_phong', 'idx_anhlp_lp_main_order'),
            'idx_ks_public_status_rank'  => boBc177IndexExists($pdo, 'khachsan', 'idx_ks_public_status_rank'),
        ],
        'room_3_snapshot'                        => $room3 ?: null,
        'lp_563_snapshot'                        => $lp563 ?: null,
        'w2_perf_01_explain'                     => boBc177CaptureExplainChecks($pdo),
    ];
}

// ============================================================================
// SECTION 4: Apply 44 Official-Source-Verified Legacy Room Fixes
// ============================================================================

function boBc177Apply44LegacyRoomFixes(PDO $pdo, array $legacyAudit, array $bedMeta): array
{
    $t1 = $legacyAudit['task_1_legacy_room_verification'] ?? [];
    $fixes = $t1['verified_fixes'] ?? [];
    $unverified = $t1['unverified_keep_cho_xac_minh'] ?? [];

    if (count($fixes) !== 44) {
        throw new RuntimeException('Expected exactly 44 verified legacy fixes, found ' . count($fixes));
    }

    $targetIds = [];
    foreach ($fixes as $fx) {
        $rid = (int)($fx['current']['Ma_Loai_Phong'] ?? 0);
        if ($rid <= 0) {
            throw new RuntimeException('Invalid Ma_Loai_Phong in legacy verified_fixes');
        }
        if ($rid === 3) {
            throw new RuntimeException('SAFETY BLOCK: Room #3 (Luxury Suite) MUST NEVER be modified!');
        }
        $targetIds[] = $rid;
    }
    $targetIds = array_values(array_unique($targetIds));
    if (count($targetIds) !== 44) {
        throw new RuntimeException('Duplicate Ma_Loai_Phong detected in 44 legacy verified_fixes');
    }

    // HARD SAFETY CHECK 1: 0 active/confirmed future bookings on ALL 44 target IDs
    $inList = implode(',', $targetIds);
    $futureBookings = (int)$pdo->query(
        "SELECT COUNT(*)
         FROM DATPHONG dp
         JOIN DATPHONG_PHONG dpp ON dpp.Ma_Dat_Phong = dp.Ma_Dat_Phong
         WHERE dpp.Ma_Loai_Phong IN ({$inList})
           AND dp.Trang_Thai_Dat_Phong IN ('cho_xac_nhan','da_xac_nhan','da_nhan_phong')
           AND dp.Ngay_Tra_Phong >= CURDATE()"
    )->fetchColumn();
    if ($futureBookings > 0) {
        throw new RuntimeException("SAFETY BLOCK: Found {$futureBookings} active/future bookings on 44 target legacy rooms!");
    }

    // HARD SAFETY CHECK 2: None of the 44 rooms belong to hidden demos or 'mo_ban'
    $unsafeRows = (int)$pdo->query(
        "SELECT COUNT(*)
         FROM LOAI_PHONG lp
         JOIN KHACHSAN k ON k.Ma_Khach_San = lp.Ma_Khach_San
         WHERE lp.Ma_Loai_Phong IN ({$inList})
           AND (k.An_Danh_Muc_Chinh = 1 OR lp.Trang_Thai_Mo_Ban = 'mo_ban')"
    )->fetchColumn();
    if ($unsafeRows > 0) {
        throw new RuntimeException("SAFETY BLOCK: {$unsafeRows} of 44 legacy fixes touch hidden demo or mo_ban room!");
    }

    $stFetchLp = $pdo->prepare(
        "SELECT Ma_Loai_Phong, Ma_Khach_San, Ten_Loai_Phong, Hang_Phong_Chuan, Dien_Tich_M2,
                So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da, Tong_Suc_Chua_Toi_Da, Chinh_Sach_Tuoi_Tre_Em,
                Loai_Giuong, Cau_Hinh_Giuong_Linh_Hoat, Trang_Thai_Mo_Ban, Nguon_Du_Lieu,
                Nguon_Xac_Minh_Du_Lieu, Url_Nguon_Thong_So, Ngay_Xac_Minh_Thong_So,
                Xac_Nhan_Thong_So, Xac_Nhan_Quyen_Hinh_Anh
         FROM LOAI_PHONG
         WHERE Ma_Loai_Phong = :rid"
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
             Cau_Hinh_Giuong_Linh_Hoat = :flex,
             Trang_Thai_Mo_Ban = 'tham_khao',
             Nguon_Du_Lieu = :src_url,
             Nguon_Xac_Minh_Du_Lieu = 'verified_official',
             Url_Nguon_Thong_So = :url_ts,
             Ngay_Xac_Minh_Thong_So = :ver_date,
             Xac_Nhan_Thong_So = 1,
             Xac_Nhan_Quyen_Hinh_Anh = 0
         WHERE Ma_Loai_Phong = :rid"
    );

    $bedMutations = 0;
    $lpMutations = 0;
    $statusUpgradedChoToThamKhao = 0;
    $manifestRecords = [];

    $pdo->beginTransaction();
    try {
        foreach ($fixes as $fx) {
            $cur = $fx['current'];
            $pf  = $fx['proposed_fix'];
            $rid = (int)$cur['Ma_Loai_Phong'];
            $sourceUrl = boBc177Truncate((string)($fx['source_url'] ?? ''), 500);
            if ($sourceUrl === null) {
                throw new RuntimeException("Missing source_url for legacy fix LP#{$rid}");
            }

            $stFetchLp->execute([':rid' => $rid]);
            $dbRow = $stFetchLp->fetch(PDO::FETCH_ASSOC);
            if (!$dbRow) {
                throw new RuntimeException("Legacy LP#{$rid} not found in live DB!");
            }

            // 1. Sync structured beds into loai_phong_giuong
            $desiredBeds = [];
            foreach (($pf['structured_beds'] ?? []) as $sb) {
                $desiredBeds[] = [
                    'group' => (int)($sb['Nhom_Lua_Chon'] ?? ($sb['Nhom_Cau_Hinh'] ?? 1)),
                    'code'  => (string)$sb['bed_code'],
                    'qty'   => (int)$sb['So_Luong_Giuong'],
                    'zone'  => '',
                    'note'  => null,
                ];
            }
            if ($desiredBeds === []) {
                throw new RuntimeException("Verified legacy fix LP#{$rid} has empty structured_beds!");
            }

            $syncRes = boBc177SyncRoomBedRows($pdo, $rid, $desiredBeds, $bedMeta['codeToId']);
            $bedMutations += $syncRes['mutations'];

            // 2. Deterministically compute Loai_Giuong human summary
            $syncedBedText = boBc177FormatSyncedBedSummary($syncRes['normalized'], $bedMeta['idToMeta']);

            // 3. Target LOAI_PHONG values
            $targetHang     = boBc177NormalizeHangPhongChuan((string)($pf['Hang_Phong_Chuan'] ?? $dbRow['Hang_Phong_Chuan']));
            $targetArea     = isset($pf['Dien_Tich_M2']) && $pf['Dien_Tich_M2'] !== null ? round((float)$pf['Dien_Tich_M2'], 2) : ($dbRow['Dien_Tich_M2'] !== null ? round((float)$dbRow['Dien_Tich_M2'], 2) : null);
            $targetMaxA     = isset($pf['So_Nguoi_Lon_Toi_Da']) && $pf['So_Nguoi_Lon_Toi_Da'] !== null ? (int)$pf['So_Nguoi_Lon_Toi_Da'] : null;
            $targetMaxC     = isset($pf['So_Tre_Em_Toi_Da']) && $pf['So_Tre_Em_Toi_Da'] !== null ? (int)$pf['So_Tre_Em_Toi_Da'] : null;
            $targetTotCap   = isset($pf['Tong_Suc_Chua_Toi_Da']) && $pf['Tong_Suc_Chua_Toi_Da'] !== null ? (int)$pf['Tong_Suc_Chua_Toi_Da'] : null;
            $targetFlex     = (int)($pf['Cau_Hinh_Giuong_Linh_Hoat'] ?? 0);
            $targetChildPol = array_key_exists('Chinh_Sach_Tuoi_Tre_Em', $pf)
                ? boBc177Truncate((string)$pf['Chinh_Sach_Tuoi_Tre_Em'], 255)
                : ($dbRow['Chinh_Sach_Tuoi_Tre_Em'] !== null ? (string)$dbRow['Chinh_Sach_Tuoi_Tre_Em'] : null);

            $curArea   = $dbRow['Dien_Tich_M2'] !== null ? round((float)$dbRow['Dien_Tich_M2'], 2) : null;
            $curMaxA   = $dbRow['So_Nguoi_Lon_Toi_Da'] !== null ? (int)$dbRow['So_Nguoi_Lon_Toi_Da'] : null;
            $curMaxC   = $dbRow['So_Tre_Em_Toi_Da'] !== null ? (int)$dbRow['So_Tre_Em_Toi_Da'] : null;
            $curTotCap = $dbRow['Tong_Suc_Chua_Toi_Da'] !== null ? (int)$dbRow['Tong_Suc_Chua_Toi_Da'] : null;

            $needsUpdate = (
                (string)$dbRow['Hang_Phong_Chuan'] !== $targetHang
                || $curArea !== $targetArea
                || $curMaxA !== $targetMaxA
                || $curMaxC !== $targetMaxC
                || $curTotCap !== $targetTotCap
                || ($dbRow['Chinh_Sach_Tuoi_Tre_Em'] ?? null) !== $targetChildPol
                || (string)($dbRow['Loai_Giuong'] ?? '') !== $syncedBedText
                || (int)$dbRow['Cau_Hinh_Giuong_Linh_Hoat'] !== $targetFlex
                || (string)$dbRow['Trang_Thai_Mo_Ban'] !== 'tham_khao'
                || (string)($dbRow['Nguon_Du_Lieu'] ?? '') !== $sourceUrl
                || (string)$dbRow['Nguon_Xac_Minh_Du_Lieu'] !== 'verified_official'
                || (string)($dbRow['Url_Nguon_Thong_So'] ?? '') !== $sourceUrl
                || (string)($dbRow['Ngay_Xac_Minh_Thong_So'] ?? '') !== BC177_VERIFIED_DATE
                || (int)$dbRow['Xac_Nhan_Thong_So'] !== 1
                || (int)$dbRow['Xac_Nhan_Quyen_Hinh_Anh'] !== 0
            );

            if ($needsUpdate) {
                if ((string)$dbRow['Trang_Thai_Mo_Ban'] === 'cho_xac_minh') {
                    $statusUpgradedChoToThamKhao++;
                }
                $stUpdLp->execute([
                    ':hang'      => $targetHang,
                    ':area'      => $targetArea,
                    ':max_a'     => $targetMaxA,
                    ':max_c'     => $targetMaxC,
                    ':tot_cap'   => $targetTotCap,
                    ':child_pol' => $targetChildPol,
                    ':bed_txt'   => $syncedBedText,
                    ':flex'      => $targetFlex,
                    ':src_url'   => $sourceUrl,
                    ':url_ts'    => $sourceUrl,
                    ':ver_date'  => BC177_VERIFIED_DATE,
                    ':rid'       => $rid,
                ]);
                $lpMutations += max(1, $stUpdLp->rowCount());
            }

            $manifestRecords[] = [
                'Ma_Loai_Phong'             => $rid,
                'Ma_Khach_San'              => (int)$dbRow['Ma_Khach_San'],
                'Ten_Khach_San'             => (string)$cur['Ten_Khach_San'],
                'Ten_Loai_Phong'            => (string)$dbRow['Ten_Loai_Phong'],
                'category'                  => (string)$fx['category'],
                'Hang_Phong_Chuan'          => $targetHang,
                'Dien_Tich_M2'              => $targetArea,
                'So_Nguoi_Lon_Toi_Da'       => $targetMaxA,
                'So_Tre_Em_Toi_Da'          => $targetMaxC,
                'Tong_Suc_Chua_Toi_Da'      => $targetTotCap,
                'Cau_Hinh_Giuong_Linh_Hoat' => $targetFlex,
                'Loai_Giuong_Synced'        => $syncedBedText,
                'structured_beds_count'     => count($syncRes['normalized']),
                'Trang_Thai_Mo_Ban'         => 'tham_khao',
                'Nguon_Xac_Minh_Du_Lieu'    => 'verified_official',
                'Url_Nguon_Thong_So'        => $sourceUrl,
                'Ngay_Xac_Minh_Thong_So'    => BC177_VERIFIED_DATE,
            ];
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    // Enforce recommended_trang_thai_mo_ban='cho_xac_minh' on all 26 unverified legacy rooms
    // (downgrades the 5 contradicted/closed Triple rooms #266,#310,#349,#354,#408 from BC176 tham_khao
    //  to cho_xac_minh / legacy_unverified without mutating their beds/area/capacity; 0 future bookings!)
    $unverifiedIds = [];
    foreach ($unverified as $uv) {
        $uid = (int)($uv['current']['Ma_Loai_Phong'] ?? 0);
        if ($uid > 0) {
            if ($uid === 3) {
                throw new RuntimeException('SAFETY BLOCK: Room #3 MUST NEVER be in unverified list!');
            }
            $unverifiedIds[] = $uid;
        }
    }
    $unverifiedIds = array_values(array_unique($unverifiedIds));
    $downgradedUnverified = 0;
    if ($unverifiedIds !== []) {
        $inUv = implode(',', $unverifiedIds);
        $uvFuture = (int)$pdo->query(
            "SELECT COUNT(*)
             FROM DATPHONG dp
             JOIN DATPHONG_PHONG dpp ON dpp.Ma_Dat_Phong = dp.Ma_Dat_Phong
             WHERE dpp.Ma_Loai_Phong IN ({$inUv})
               AND dp.Trang_Thai_Dat_Phong IN ('cho_xac_nhan','da_xac_nhan','da_nhan_phong')
               AND dp.Ngay_Tra_Phong >= CURDATE()"
        )->fetchColumn();
        if ($uvFuture > 0) {
            throw new RuntimeException("SAFETY BLOCK: Found {$uvFuture} active/future bookings on 26 unverified rooms!");
        }
        $stDownUv = $pdo->prepare(
            "UPDATE LOAI_PHONG
             SET Trang_Thai_Mo_Ban = 'cho_xac_minh',
                 Nguon_Xac_Minh_Du_Lieu = 'legacy_unverified'
             WHERE Ma_Loai_Phong IN ({$inUv})
               AND (Trang_Thai_Mo_Ban <> 'cho_xac_minh' OR Nguon_Xac_Minh_Du_Lieu <> 'legacy_unverified')"
        );
        $stDownUv->execute();
        $downgradedUnverified = $stDownUv->rowCount();
    }

    return [
        'verified_fixes_total'            => count($fixes),
        'future_bookings_asserted'        => $futureBookings,
        'bed_row_mutations'               => $bedMutations,
        'lp_row_mutations'                => $lpMutations + $downgradedUnverified,
        'upgraded_cho_xac_minh_to_tk'     => $statusUpgradedChoToThamKhao,
        'downgraded_unverified_to_cho'    => $downgradedUnverified,
        'unverified_kept_ids'             => $unverifiedIds,
        'verified_fix_ids'                => $targetIds,
        'records'                         => $manifestRecords,
    ];
}

// ============================================================================
// SECTION 5: Insert +563 Official-Website Verified Room Types (#355..#521)
// ============================================================================

function boBc177Ingest563NewHotelRooms(PDO $pdo, array $southData, array $ncData, array $bedMeta): array
{
    $southHotels = $southData['hotels'] ?? [];
    $ncHotels    = $ncData['hotels'] ?? [];
    if (count($southHotels) !== 79 || count($ncHotels) !== 88) {
        throw new RuntimeException(sprintf('Expected 79 South + 88 NC hotels, got %d + %d', count($southHotels), count($ncHotels)));
    }

    $allHotels = [];
    foreach ($southHotels as $h) {
        $h['_source_batch'] = 'south_79';
        $allHotels[] = $h;
    }
    foreach ($ncHotels as $h) {
        $h['_source_batch'] = 'north_central_88';
        $allHotels[] = $h;
    }
    usort($allHotels, static fn(array $a, array $b): int => (int)$a['Ma_Khach_San'] <=> (int)$b['Ma_Khach_San']);

    // Load live KHACHSAN for #355..#521 and assert strictly reference + public
    $ksRows = [];
    foreach ($pdo->query(
        "SELECT Ma_Khach_San, Ten_Khach_San, Slug, Loai_Hinh, Khu_Vuc_Du_Lich, Dia_Chi,
                Trang_Thai, An_Danh_Muc_Chinh, Ma_Doi_Tac, Website_Nguon
         FROM KHACHSAN
         WHERE Ma_Khach_San BETWEEN 355 AND 521
         ORDER BY Ma_Khach_San ASC"
    )->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $ksRows[(int)$r['Ma_Khach_San']] = $r;
    }
    if (count($ksRows) !== 167) {
        throw new RuntimeException('Expected 167 hotels in KHACHSAN #355..#521, found ' . count($ksRows));
    }

    // Load existing TIENNGHI IDs
    $validTienNghiIds = [];
    foreach ($pdo->query("SELECT Ma_Tien_Nghi FROM TIENNGHI WHERE Trang_Thai = 'active'")->fetchAll(PDO::FETCH_COLUMN) as $tid) {
        $validTienNghiIds[(int)$tid] = true;
    }

    // Load existing LOAI_PHONG on #355..#521 for deterministic (Ma_Khach_San, Ten_Loai_Phong) deduplication
    $existingByKey = [];
    $existingSlugs = [];
    foreach ($pdo->query("SELECT Slug FROM LOAI_PHONG")->fetchAll(PDO::FETCH_COLUMN) as $sl) {
        $existingSlugs[(string)$sl] = true;
    }
    foreach ($pdo->query(
        "SELECT Ma_Loai_Phong, Ma_Khach_San, Ten_Loai_Phong, Hang_Phong_Chuan, Slug,
                Mo_Ta_Ngan, Dien_Tich_M2, So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da,
                Tong_Suc_Chua_Toi_Da, Chinh_Sach_Tuoi_Tre_Em, Loai_Giuong,
                Cho_Phep_Giuong_Phu, Gia_Tham_Khao_VND, Cau_Hinh_Giuong_Linh_Hoat,
                So_Luong_Phong, Trang_Thai, Trang_Thai_Mo_Ban, Nguon_Du_Lieu,
                Nguon_Xac_Minh_Du_Lieu, Url_Nguon_Thong_So, Ngay_Xac_Minh_Thong_So,
                Xac_Nhan_Thong_So, Xac_Nhan_Quyen_Hinh_Anh
         FROM LOAI_PHONG
         WHERE Ma_Khach_San BETWEEN 355 AND 521"
    )->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $dedupKey = (int)$r['Ma_Khach_San'] . '|' . mb_strtolower(trim((string)$r['Ten_Loai_Phong']), 'UTF-8');
        $existingByKey[$dedupKey] = $r;
    }

    // Load existing LOAI_PHONG_TIENNGHI links on #355..#521
    $existingAmenLinks = [];
    foreach ($pdo->query(
        "SELECT lpt.Ma_Loai_Phong, lpt.Ma_Tien_Nghi
         FROM LOAI_PHONG_TIENNGHI lpt
         JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = lpt.Ma_Loai_Phong
         WHERE lp.Ma_Khach_San BETWEEN 355 AND 521"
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
            :ks, :ten, :hang, :slug, :mtn,
            :area, :max_a, :max_c, :tot_cap,
            :child_pol, :bed_txt, :xbed, NULL,
            :ref_price, :flex, 0,
            'active', 'tham_khao', :src_url, 'verified_official',
            :url_ts, :ver_date, 1, 0
        )"
    );

    $stUpdLp = $pdo->prepare(
        "UPDATE LOAI_PHONG
         SET Hang_Phong_Chuan = :hang,
             Mo_Ta_Ngan = :mtn,
             Dien_Tich_M2 = :area,
             So_Nguoi_Lon_Toi_Da = :max_a,
             So_Tre_Em_Toi_Da = :max_c,
             Tong_Suc_Chua_Toi_Da = :tot_cap,
             Chinh_Sach_Tuoi_Tre_Em = :child_pol,
             Loai_Giuong = :bed_txt,
             Cho_Phep_Giuong_Phu = :xbed,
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

    $roomsTotal = 0;
    $roomsInserted = 0;
    $roomsExistingDedup = 0;
    $roomsUpdated = 0;
    $bedMutations = 0;
    $amenitiesInserted = 0;
    $roomsWithBedsCount = 0;
    $roomsNoBedsCount = 0;
    $roomsFlexCount = 0;
    $roomsWithRefPriceCount = 0;
    $roomsWithAreaCount = 0;
    $roomsWithExplicitAdults = 0;
    $roomsWithTotalCapOnly = 0;
    $roomsWithNoCap = 0;
    $hotelsWithRoomsCount = 0;
    $hotelsEmptyCount = 0;
    $byHang = [];
    $byRegion = [];
    $manifestHotels = [];

    $pdo->beginTransaction();
    try {
        foreach ($allHotels as $h) {
            $ksId = (int)$h['Ma_Khach_San'];
            if (!isset($ksRows[$ksId])) {
                throw new RuntimeException("Hotel KS#{$ksId} not found in live KHACHSAN!");
            }
            $dbKs = $ksRows[$ksId];
            if ((string)$dbKs['Trang_Thai'] !== 'reference' || (int)$dbKs['An_Danh_Muc_Chinh'] !== 0 || $dbKs['Ma_Doi_Tac'] !== null) {
                throw new RuntimeException("SAFETY BLOCK: KS#{$ksId} is not a clean public reference hotel!");
            }

            $region = (string)($h['region_group'] ?? $dbKs['Khu_Vuc_Du_Lich'] ?? 'Unknown');
            if (!isset($byRegion[$region])) {
                $byRegion[$region] = ['total_hotels' => 0, 'roomed_hotels' => 0, 'empty_hotels' => 0, 'verified_rooms' => 0];
            }
            $byRegion[$region]['total_hotels']++;

            $hotelWebsite = boBc177Truncate(
                (string)($h['rooms_page_url'] ?? ($h['official_website_used'] ?? ($h['official_website_verified'] ?? ($h['Website_Chinh_Thuc'] ?? ($dbKs['Website_Nguon'] ?? ''))))),
                500
            );
            $verifiedRooms = $h['verified_rooms'] ?? [];
            $hotelManifestRooms = [];

            if (count($verifiedRooms) > 0) {
                $hotelsWithRoomsCount++;
                $byRegion[$region]['roomed_hotels']++;
            } else {
                $hotelsEmptyCount++;
                $byRegion[$region]['empty_hotels']++;
            }

            foreach ($verifiedRooms as $r) {
                $roomsTotal++;
                $byRegion[$region]['verified_rooms']++;

                $roomName = boBc177Truncate((string)($r['room_name_official'] ?? ''), 150);
                if ($roomName === null) {
                    throw new RuntimeException("Empty room_name_official on KS#{$ksId}");
                }
                $hang = boBc177NormalizeHangPhongChuan((string)($r['hang_phong_chuan'] ?? ''));
                $byHang[$hang] = ($byHang[$hang] ?? 0) + 1;

                $sourceUrl = boBc177Truncate((string)($r['source_url'] ?? ($hotelWebsite ?? '')), 500);
                if ($sourceUrl === null) {
                    throw new RuntimeException("Missing official source_url for KS#{$ksId} / {$roomName}");
                }

                // Official factual description ONLY (zero fabrication)
                $noteParts = [];
                $rawNotes = trim((string)($r['official_notes'] ?? ($r['notes'] ?? '')));
                if ($rawNotes !== '') {
                    $noteParts[] = $rawNotes;
                }
                $areaRange = trim((string)($r['area_sqm_official_range'] ?? ''));
                if ($areaRange !== '' && stripos($rawNotes, $areaRange) === false) {
                    $noteParts[] = 'Diện tích công bố: ' . $areaRange;
                }
                $moTaNgan = $noteParts !== [] ? boBc177Truncate(implode(' | ', $noteParts), 500) : null;

                // Strictly preserve NULL for unpublished fields (NEVER fabricate!)
                $areaSqm  = (isset($r['area_sqm']) && $r['area_sqm'] !== null) ? round((float)$r['area_sqm'], 2) : null;
                $maxA     = (isset($r['max_adults']) && $r['max_adults'] !== null) ? (int)$r['max_adults'] : null;
                $maxC     = (isset($r['max_children']) && $r['max_children'] !== null) ? (int)$r['max_children'] : null;
                $totCap   = (isset($r['total_cap']) && $r['total_cap'] !== null) ? (int)$r['total_cap'] : null;
                $childPol = isset($r['child_policy_official']) ? boBc177Truncate((string)$r['child_policy_official'], 255) : null;
                $extraBed = (($r['extra_bed_allowed'] ?? false) === true) ? 1 : 0;
                $refPrice = (isset($r['reference_price_vnd']) && $r['reference_price_vnd'] !== null && (float)$r['reference_price_vnd'] > 0)
                    ? round((float)$r['reference_price_vnd'], 2)
                    : null;

                if ($areaSqm !== null) {
                    $roomsWithAreaCount++;
                }
                if ($refPrice !== null) {
                    $roomsWithRefPriceCount++;
                }
                if ($maxA !== null) {
                    $roomsWithExplicitAdults++;
                } elseif ($totCap !== null) {
                    $roomsWithTotalCapOnly++;
                } else {
                    $roomsWithNoCap++;
                }

                // Structured beds (ONLY when explicitly published on official site)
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
                    $roomsWithBedsCount++;
                    if ($isFlex === 1) {
                        $roomsFlexCount++;
                    }
                    // Build normalized preview for deterministic Loai_Giuong summary
                    $previewNorm = [];
                    foreach ($desiredBeds as $dbItem) {
                        $previewNorm[] = [
                            'Nhom_Cau_Hinh'   => $dbItem['group'],
                            'Ma_Loai_Giuong'  => $bedMeta['codeToId'][$dbItem['code']],
                            'So_Luong_Giuong' => $dbItem['qty'],
                        ];
                    }
                    $loaiGiuongStr = boBc177FormatSyncedBedSummary($previewNorm, $bedMeta['idToMeta']);
                } else {
                    $roomsNoBedsCount++;
                    $loaiGiuongStr = BC177_MISSING_BED_TEXT;
                }

                $dedupKey = $ksId . '|' . mb_strtolower(trim($roomName), 'UTF-8');

                if (!isset($existingByKey[$dedupKey])) {
                    $baseSlug = boBc177Slugify('ks-' . $ksId . '-' . $roomName, 170);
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
                        ':mtn'       => $moTaNgan,
                        ':area'      => $areaSqm,
                        ':max_a'     => $maxA,
                        ':max_c'     => $maxC,
                        ':tot_cap'   => $totCap,
                        ':child_pol' => $childPol,
                        ':bed_txt'   => $loaiGiuongStr,
                        ':xbed'      => $extraBed,
                        ':ref_price' => $refPrice,
                        ':flex'      => $isFlex,
                        ':src_url'   => $sourceUrl,
                        ':url_ts'    => $sourceUrl,
                        ':ver_date'  => BC177_VERIFIED_DATE,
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

                    $needsSync = (
                        (string)($er['Hang_Phong_Chuan'] ?? '') !== $hang
                        || ($er['Mo_Ta_Ngan'] ?? null) !== $moTaNgan
                        || $curArea !== $areaSqm
                        || $curMaxA !== $maxA
                        || $curMaxC !== $maxC
                        || $curTot !== $totCap
                        || ($er['Chinh_Sach_Tuoi_Tre_Em'] ?? null) !== $childPol
                        || (string)($er['Loai_Giuong'] ?? '') !== $loaiGiuongStr
                        || (int)($er['Cho_Phep_Giuong_Phu'] ?? 0) !== $extraBed
                        || $curPrice !== $refPrice
                        || (int)($er['Cau_Hinh_Giuong_Linh_Hoat'] ?? 0) !== $isFlex
                        || (int)($er['So_Luong_Phong'] ?? 0) !== 0
                        || (string)($er['Trang_Thai'] ?? '') !== 'active'
                        || (string)($er['Trang_Thai_Mo_Ban'] ?? '') !== 'tham_khao'
                        || (string)($er['Nguon_Du_Lieu'] ?? '') !== $sourceUrl
                        || (string)($er['Nguon_Xac_Minh_Du_Lieu'] ?? '') !== 'verified_official'
                        || (string)($er['Url_Nguon_Thong_So'] ?? '') !== $sourceUrl
                        || (string)($er['Ngay_Xac_Minh_Thong_So'] ?? '') !== BC177_VERIFIED_DATE
                        || (int)($er['Xac_Nhan_Thong_So'] ?? 0) !== 1
                        || (int)($er['Xac_Nhan_Quyen_Hinh_Anh'] ?? 0) !== 0
                    );
                    if ($needsSync) {
                        $stUpdLp->execute([
                            ':hang'      => $hang,
                            ':mtn'       => $moTaNgan,
                            ':area'      => $areaSqm,
                            ':max_a'     => $maxA,
                            ':max_c'     => $maxC,
                            ':tot_cap'   => $totCap,
                            ':child_pol' => $childPol,
                            ':bed_txt'   => $loaiGiuongStr,
                            ':xbed'      => $extraBed,
                            ':ref_price' => $refPrice,
                            ':flex'      => $isFlex,
                            ':src_url'   => $sourceUrl,
                            ':url_ts'    => $sourceUrl,
                            ':ver_date'  => BC177_VERIFIED_DATE,
                            ':rid'       => $lpId,
                        ]);
                        $roomsUpdated += max(1, $stUpdLp->rowCount());
                    }
                }

                // Sync loai_phong_giuong (empty for 124 missing-bed rooms, structured for 439 rooms)
                $bedSync = boBc177SyncRoomBedRows($pdo, $lpId, $desiredBeds, $bedMeta['codeToId']);
                $bedMutations += $bedSync['mutations'];

                // Link verified amenities cleanly matched against existing TIENNGHI
                $rawAmenities = is_array($r['amenities_verified'] ?? null) ? $r['amenities_verified'] : [];
                $matchedTnIds = boBc177MapRoomAmenitiesToTienNghiIds($rawAmenities, $validTienNghiIds);
                foreach ($matchedTnIds as $tid) {
                    $linkKey = $lpId . '|' . $tid;
                    if (!isset($existingAmenLinks[$linkKey])) {
                        $stInsAmen->execute([':rid' => $lpId, ':tid' => $tid]);
                        $amenitiesInserted += $stInsAmen->rowCount();
                        $existingAmenLinks[$linkKey] = true;
                    }
                }

                $hotelManifestRooms[] = [
                    'Ma_Loai_Phong'             => $lpId,
                    'Ma_Khach_San'              => $ksId,
                    'Ten_Loai_Phong'            => $roomName,
                    'Slug'                      => $assignedSlug,
                    'Hang_Phong_Chuan'          => $hang,
                    'Dien_Tich_M2'              => $areaSqm,
                    'So_Nguoi_Lon_Toi_Da'       => $maxA,
                    'So_Tre_Em_Toi_Da'          => $maxC,
                    'Tong_Suc_Chua_Toi_Da'      => $totCap,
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
                    'Ngay_Xac_Minh_Thong_So'    => BC177_VERIFIED_DATE,
                    'Xac_Nhan_Quyen_Hinh_Anh'   => 0,
                    'missing_fields'            => array_values($r['missing_fields'] ?? []),
                    'tiennghi_ids_linked'       => $matchedTnIds,
                ];
            }

            $manifestHotels[] = [
                'Ma_Khach_San'         => $ksId,
                'Ten_Khach_San'        => (string)$dbKs['Ten_Khach_San'],
                'Slug'                 => (string)$dbKs['Slug'],
                'Loai_Hinh'            => (string)$dbKs['Loai_Hinh'],
                'region_group'         => $region,
                'Khu_Vuc_Du_Lich'      => (string)($dbKs['Khu_Vuc_Du_Lich'] ?? $region),
                'source_batch'         => (string)$h['_source_batch'],
                'room_research_status' => (string)($h['room_research_status'] ?? 'unknown'),
                'status_reason'        => $h['status_reason'] ?? ($h['status_note'] ?? null),
                'official_website_url' => $hotelWebsite,
                'verified_rooms_count' => count($hotelManifestRooms),
                'verified_rooms'       => $hotelManifestRooms,
            ];
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    arsort($byHang);
    ksort($byRegion);

    return [
        'total_new_hotels'            => count($allHotels),
        'hotels_with_verified_rooms'  => $hotelsWithRoomsCount,
        'hotels_honestly_empty'       => $hotelsEmptyCount,
        'total_verified_rooms'        => $roomsTotal,
        'rooms_inserted'              => $roomsInserted,
        'rooms_existing_dedup'        => $roomsExistingDedup,
        'rooms_updated'               => $roomsUpdated,
        'bed_row_mutations'           => $bedMutations,
        'amenities_rows_inserted'     => $amenitiesInserted,
        'rooms_with_structured_beds'  => $roomsWithBedsCount,
        'rooms_missing_beds_honest'   => $roomsNoBedsCount,
        'rooms_with_flexible_beds'    => $roomsFlexCount,
        'rooms_with_official_vnd'     => $roomsWithRefPriceCount,
        'rooms_with_area_sqm'         => $roomsWithAreaCount,
        'rooms_with_explicit_adults'  => $roomsWithExplicitAdults,
        'rooms_with_total_cap_only'   => $roomsWithTotalCapOnly,
        'rooms_with_no_capacity'      => $roomsWithNoCap,
        'by_hang_phong_chuan'         => $byHang,
        'by_region'                   => $byRegion,
        'hotels'                      => $manifestHotels,
    ];
}

// ============================================================================
// SECTION 6: Safety Invariants & Least-Privilege Grants Verification
// ============================================================================

function boBc177VerifyInvariantsAndGrants(
    PDO $pdo,
    array $legacyAudit,
    array $legacyStats,
    array $newRoomStats,
    array $beforeRoom3
): array {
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

    // Coordinates: 20 -> 11 estimated (9 upgraded, 11 honestly kept)
    $estCoords = (int)$pdo->query(
        "SELECT COUNT(*) FROM KHACHSAN WHERE Trang_Thai IN ('active','reference') AND An_Danh_Muc_Chinh = 0 AND Toa_Do_Uoc_Luong = 1"
    )->fetchColumn();
    $checks['estimated_coords_reduced_20_to_11'] = ['pass' => ($estCoords === 11), 'actual' => $estCoords, 'expected' => 11];

    $upgraded9Exact = (int)$pdo->query(
        "SELECT COUNT(*) FROM KHACHSAN WHERE Ma_Khach_San IN (233,234,245,255,257,260,264,265,283) AND Toa_Do_Uoc_Luong = 0 AND Muc_Do_Chinh_Xac_Toa_Do = 'chinh_xac'"
    )->fetchColumn();
    $checks['upgraded_9_hotels_all_exact'] = ['pass' => ($upgraded9Exact === 9), 'actual' => $upgraded9Exact, 'expected' => 9];

    $kept11Est = (int)$pdo->query(
        "SELECT COUNT(*) FROM KHACHSAN WHERE Ma_Khach_San IN (237,244,246,249,256,259,266,268,270,272,276) AND Toa_Do_Uoc_Luong = 1"
    )->fetchColumn();
    $checks['remaining_11_estimated_untouched'] = ['pass' => ($kept11Est === 11), 'actual' => $kept11Est, 'expected' => 11];

    // Room catalog totals
    $lpTotal = (int)$pdo->query("SELECT COUNT(*) FROM LOAI_PHONG")->fetchColumn();
    $checks['loai_phong_total_eq_1126'] = ['pass' => ($lpTotal === 1126), 'actual' => $lpTotal, 'expected' => 1126];

    $newLpCount = (int)$pdo->query("SELECT COUNT(*) FROM LOAI_PHONG WHERE Ma_Khach_San BETWEEN 355 AND 521")->fetchColumn();
    $checks['new_167_rooms_eq_563'] = ['pass' => ($newLpCount === 563), 'actual' => $newLpCount, 'expected' => 563];

    $pubRoomed = (int)$pdo->query(
        "SELECT COUNT(DISTINCT k.Ma_Khach_San) FROM KHACHSAN k INNER JOIN LOAI_PHONG lp ON lp.Ma_Khach_San = k.Ma_Khach_San WHERE k.An_Danh_Muc_Chinh = 0 AND k.Trang_Thai IN ('active','reference')"
    )->fetchColumn();
    $checks['public_roomed_hotels_129_to_230'] = ['pass' => ($pubRoomed === 230), 'actual' => $pubRoomed, 'expected' => 230];

    $new167Roomed = (int)$pdo->query("SELECT COUNT(DISTINCT Ma_Khach_San) FROM LOAI_PHONG WHERE Ma_Khach_San BETWEEN 355 AND 521")->fetchColumn();
    $checks['new_167_roomed_hotels_eq_101'] = ['pass' => ($new167Roomed === 101), 'actual' => $new167Roomed, 'expected' => 101];

    // Anti-fabrication checks on all +563 new rooms & 167 new hotels
    $badNewRooms = (int)$pdo->query(
        "SELECT COUNT(*) FROM LOAI_PHONG
         WHERE Ma_Khach_San BETWEEN 355 AND 521
           AND (Trang_Thai <> 'active' OR Trang_Thai_Mo_Ban <> 'tham_khao' OR So_Luong_Phong <> 0
                OR Nguon_Xac_Minh_Du_Lieu <> 'verified_official' OR Xac_Nhan_Quyen_Hinh_Anh <> 0
                OR Url_Nguon_Thong_So IS NULL OR Url_Nguon_Thong_So = '')"
    )->fetchColumn();
    $checks['new_563_strictly_tham_khao_zero_stock_verified'] = ['pass' => ($badNewRooms === 0), 'actual' => $badNewRooms, 'expected' => 0];

    $newPhongTon = (int)$pdo->query(
        "SELECT COUNT(*) FROM PHONG_TON pt JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = pt.Ma_Loai_Phong WHERE lp.Ma_Khach_San BETWEEN 355 AND 521"
    )->fetchColumn();
    $checks['new_563_zero_fake_phong_ton'] = ['pass' => ($newPhongTon === 0), 'actual' => $newPhongTon, 'expected' => 0];

    $newGiaPhong = (int)$pdo->query(
        "SELECT COUNT(*) FROM GIA_PHONG gp JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = gp.Ma_Loai_Phong WHERE lp.Ma_Khach_San BETWEEN 355 AND 521"
    )->fetchColumn();
    $checks['new_563_zero_fake_gia_phong'] = ['pass' => ($newGiaPhong === 0), 'actual' => $newGiaPhong, 'expected' => 0];

    $badNewHotels = (int)$pdo->query(
        "SELECT COUNT(*) FROM KHACHSAN
         WHERE Ma_Khach_San BETWEEN 355 AND 521
           AND (Trang_Thai <> 'reference' OR An_Danh_Muc_Chinh <> 0 OR Ma_Doi_Tac IS NOT NULL OR So_Luong_Danh_Gia <> 0)"
    )->fetchColumn();
    $checks['new_167_zero_auto_opened_hotels'] = ['pass' => ($badNewHotels === 0), 'actual' => $badNewHotels, 'expected' => 0];

    $newReviews = (int)$pdo->query("SELECT COUNT(*) FROM DANHGIA WHERE Ma_Khach_San BETWEEN 355 AND 521")->fetchColumn();
    $checks['new_167_zero_fake_reviews'] = ['pass' => ($newReviews === 0), 'actual' => $newReviews, 'expected' => 0];

    $newWithRefPrice = (int)$pdo->query(
        "SELECT COUNT(*) FROM LOAI_PHONG WHERE Ma_Khach_San BETWEEN 355 AND 521 AND Gia_Tham_Khao_VND IS NOT NULL AND Gia_Tham_Khao_VND > 0"
    )->fetchColumn();
    $checks['new_563_official_ref_price_eq_57'] = ['pass' => ($newWithRefPrice === 57), 'actual' => $newWithRefPrice, 'expected' => 57];

    $newWithBeds = (int)$pdo->query(
        "SELECT COUNT(DISTINCT lpg.Ma_Loai_Phong) FROM loai_phong_giuong lpg JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = lpg.Ma_Loai_Phong WHERE lp.Ma_Khach_San BETWEEN 355 AND 521"
    )->fetchColumn();
    $checks['new_563_with_structured_beds_eq_439'] = ['pass' => ($newWithBeds === 439), 'actual' => $newWithBeds, 'expected' => 439];

    $newNoBedsHonest = (int)$pdo->query(
        "SELECT COUNT(*) FROM LOAI_PHONG lp
         WHERE lp.Ma_Khach_San BETWEEN 355 AND 521
           AND lp.Loai_Giuong = " . $pdo->quote(BC177_MISSING_BED_TEXT) . "
           AND NOT EXISTS (SELECT 1 FROM loai_phong_giuong lpg WHERE lpg.Ma_Loai_Phong = lp.Ma_Loai_Phong)"
    )->fetchColumn();
    $checks['new_563_missing_beds_honest_eq_124'] = ['pass' => ($newNoBedsHonest === 124), 'actual' => $newNoBedsHonest, 'expected' => 124];

    // Legacy 44 verified + 26 unverified + Room #3 untouched
    $in44 = implode(',', array_map('intval', $legacyStats['verified_fix_ids']));
    $ok44 = (int)$pdo->query(
        "SELECT COUNT(*) FROM LOAI_PHONG
         WHERE Ma_Loai_Phong IN ({$in44})
           AND Trang_Thai_Mo_Ban = 'tham_khao'
           AND Nguon_Xac_Minh_Du_Lieu = 'verified_official'
           AND Url_Nguon_Thong_So IS NOT NULL
           AND Ngay_Xac_Minh_Thong_So = '" . BC177_VERIFIED_DATE . "'"
    )->fetchColumn();
    $checks['legacy_44_all_verified_official_tham_khao'] = ['pass' => ($ok44 === 44), 'actual' => $ok44, 'expected' => 44];

    $in26 = implode(',', array_map('intval', $legacyStats['unverified_kept_ids']));
    $ok26 = (int)$pdo->query(
        "SELECT COUNT(*) FROM LOAI_PHONG WHERE Ma_Loai_Phong IN ({$in26}) AND Trang_Thai_Mo_Ban = 'cho_xac_minh'"
    )->fetchColumn();
    $checks['legacy_26_unverified_kept_cho_xac_minh'] = ['pass' => ($ok26 === 26), 'actual' => $ok26, 'expected' => 26];

    $lp563Beds = (int)$pdo->query("SELECT COUNT(*) FROM loai_phong_giuong WHERE Ma_Loai_Phong = 563")->fetchColumn();
    $checks['lp_563_zero_fabricated_beds'] = ['pass' => ($lp563Beds === 0), 'actual' => $lp563Beds, 'expected' => 0];

    $afterRoom3 = $pdo->query(
        "SELECT Ma_Loai_Phong, Ma_Khach_San, Ten_Loai_Phong, Hang_Phong_Chuan, Dien_Tich_M2,
                So_Nguoi_Lon_Toi_Da, So_Tre_Em_Toi_Da, Tong_Suc_Chua_Toi_Da, Loai_Giuong,
                So_Luong_Phong, Trang_Thai, Trang_Thai_Mo_Ban, Nguon_Xac_Minh_Du_Lieu
         FROM LOAI_PHONG WHERE Ma_Loai_Phong = 3"
    )->fetch(PDO::FETCH_ASSOC);
    $room3Unchanged = ($beforeRoom3 == $afterRoom3);
    $checks['room_3_luxury_suite_untouched'] = ['pass' => $room3Unchanged, 'actual' => $room3Unchanged, 'expected' => true];

    // Governance v2.3 schema present
    $v23Ok = (
        boBc177ColumnExists($pdo, 'quan_tri_ban_quyen_anh', 'phan_loai_phap_y')
        && boBc177ColumnExists($pdo, 'quan_tri_ban_quyen_anh', 'tac_gia_anh')
        && boBc177ColumnExists($pdo, 'quan_tri_ban_quyen_anh', 'url_trang_nguon')
        && boBc177ColumnExists($pdo, 'quan_tri_ban_quyen_anh', 'url_tep_goc')
        && boBc177ColumnExists($pdo, 'quan_tri_ban_quyen_anh', 'bang_chung_camera_exif')
        && boBc177IndexExists($pdo, 'quan_tri_ban_quyen_anh', 'idx_qt_phan_loai_phap_y')
    );
    $checks['governance_v23_schema_complete'] = ['pass' => $v23Ok, 'actual' => $v23Ok, 'expected' => true];

    // Least-privilege grants (redact password hashes)
    $redactGrant = static function (string $g): string {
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
    $checks['bookingone_ai_ro_strictly_readonly'] = [
        'pass'     => (!$aiHasWrite),
        'actual'   => $aiHasWrite ? 'HAS_WRITE' : 'READ_ONLY',
        'expected' => 'READ_ONLY',
    ];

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
    $beforeSnap = boBc177CaptureDbSnapshot($pdo);

    echo "=== BC177 Wave 2A-1 Migration Runner ===\n";
    echo "DB: {$dbName} @ {$dbHost}:{$dbPort} | Started: {$startedAt}\n";

    // 1. Execute SQL migration (Governance v2.3 cols, LOAI_PHONG provenance cols, W2-PERF-01 indexes, 9 exact coords)
    $sqlPath = $databaseDir . DIRECTORY_SEPARATOR . 'bc177_01_room_expansion_and_legacy_fixes.sql';
    $sqlResult = boBc177ExecuteSqlFile($pdo, $sqlPath);
    echo sprintf(
        "[SQL] %s -> stmts=%d ddl_applied=%d dml_changed=%d skips=%d status=%s\n",
        $sqlResult['file'],
        $sqlResult['statements_run'],
        $sqlResult['ddl_applied'],
        $sqlResult['dml_rows_changed'],
        $sqlResult['skip_notes_count'],
        (string)$sqlResult['status_marker']
    );

    // 2. Load authoritative Wave 1 JSON inputs & canonical bed metadata
    $southPath  = $evidenceDir . DIRECTORY_SEPARATOR . 'SOUTH_NEW_HOTEL_ROOMS_BC177.json';
    $ncPath     = $evidenceDir . DIRECTORY_SEPARATOR . 'NORTH_CENTRAL_NEW_HOTEL_ROOMS_BC177.json';
    $legacyPath = $evidenceDir . DIRECTORY_SEPARATOR . 'LEGACY_ROOMS_COORDS_WORD_AUDIT_BC177.json';

    $southData   = boBc177ReadJsonFile($southPath);
    $ncData      = boBc177ReadJsonFile($ncPath);
    $legacyAudit = boBc177ReadJsonFile($legacyPath);
    $bedMeta     = boBc177LoadBedMeta($pdo);

    // 3. Apply 44 Official-Source-Verified Legacy Room Fixes
    $legacyStats = boBc177Apply44LegacyRoomFixes($pdo, $legacyAudit, $bedMeta);
    echo sprintf(
        "[LEGACY 44] fixes=%d future_bookings=%d lp_mut=%d bed_mut=%d upgraded_cho_to_tk=%d\n",
        $legacyStats['verified_fixes_total'],
        $legacyStats['future_bookings_asserted'],
        $legacyStats['lp_row_mutations'],
        $legacyStats['bed_row_mutations'],
        $legacyStats['upgraded_cho_xac_minh_to_tk']
    );

    // 4. Insert +563 Official-Website Verified Room Types Across 101 New Hotels (#355..#521)
    $newRoomStats = boBc177Ingest563NewHotelRooms($pdo, $southData, $ncData, $bedMeta);
    echo sprintf(
        "[NEW +563 ROOMS] hotels=%d (roomed=%d, empty=%d) rooms=%d inserted=%d dedup=%d updated=%d bed_mut=%d amen_ins=%d\n",
        $newRoomStats['total_new_hotels'],
        $newRoomStats['hotels_with_verified_rooms'],
        $newRoomStats['hotels_honestly_empty'],
        $newRoomStats['total_verified_rooms'],
        $newRoomStats['rooms_inserted'],
        $newRoomStats['rooms_existing_dedup'],
        $newRoomStats['rooms_updated'],
        $newRoomStats['bed_row_mutations'],
        $newRoomStats['amenities_rows_inserted']
    );

    // 5. Verify all safety invariants & least-privilege grants
    $verification = boBc177VerifyInvariantsAndGrants(
        $pdo,
        $legacyAudit,
        $legacyStats,
        $newRoomStats,
        $beforeSnap['room_3_snapshot'] ?? []
    );
    $afterSnap = boBc177CaptureDbSnapshot($pdo);

    $totalMutationsThisRun = (int)$sqlResult['ddl_applied']
        + (int)$sqlResult['dml_rows_changed']
        + (int)$legacyStats['lp_row_mutations']
        + (int)$legacyStats['bed_row_mutations']
        + (int)$newRoomStats['rooms_inserted']
        + (int)$newRoomStats['rooms_updated']
        + (int)$newRoomStats['bed_row_mutations']
        + (int)$newRoomStats['amenities_rows_inserted'];

    echo sprintf(
        "[VERIFY] all_passed=%s | total_mutations=%d | LOAI_PHONG=%d | loai_phong_giuong=%d | roomed_public=%d | est_coords=%d\n",
        $verification['all_passed'] ? 'TRUE' : 'FALSE',
        $totalMutationsThisRun,
        $afterSnap['loai_phong_total'],
        $afterSnap['loai_phong_giuong_count'],
        $afterSnap['khachsan_public_roomed_hotels'],
        $afterSnap['khachsan_public_estimated_coords']
    );

    if (!$verification['all_passed']) {
        foreach ($verification['checks'] as $ck => $cv) {
            if (empty($cv['pass'])) {
                echo "  FAIL: {$ck} actual=" . json_encode($cv['actual']) . " expected=" . json_encode($cv['expected']) . "\n";
            }
        }
        throw new RuntimeException('One or more BC177 safety invariants failed!');
    }

    // 6. Write HOTEL_ROOM_EXPANSION_MANIFEST_BC177.json (authoritative handoff for bc177-w2-real-media & thesis)
    $coordRows = $pdo->query(
        "SELECT Ma_Khach_San, Ten_Khach_San, Vi_Do, Kinh_Do, Toa_Do_Uoc_Luong,
                Muc_Do_Chinh_Xac_Toa_Do, Nguon_Toa_Do, Wikidata_Qid, Ngay_Xac_Minh_Toa_Do
         FROM KHACHSAN
         WHERE Ma_Khach_San IN (233,234,245,255,257,260,264,265,283)
         ORDER BY Ma_Khach_San ASC"
    )->fetchAll(PDO::FETCH_ASSOC);

    $allAssignedRoomIds = [];
    foreach ($newRoomStats['hotels'] as $mh) {
        foreach ($mh['verified_rooms'] as $mr) {
            $allAssignedRoomIds[] = (int)$mr['Ma_Loai_Phong'];
        }
    }

    $manifestPath = $evidenceDir . DIRECTORY_SEPARATOR . 'HOTEL_ROOM_EXPANSION_MANIFEST_BC177.json';
    $manifestPayload = [
        'manifest_id'  => 'HOTEL_ROOM_EXPANSION_MANIFEST_BC177',
        'generated_at' => date('c'),
        'generated_by' => 'bc177-w2-db-rooms (database/run_bc177_migrations.php)',
        'database'     => $dbName,
        'verified_date'=> BC177_VERIFIED_DATE,
        'sources'      => [
            'south_rooms_json'         => 'evidence/bc177/04_hotel_room_expansion/SOUTH_NEW_HOTEL_ROOMS_BC177.json',
            'north_central_rooms_json' => 'evidence/bc177/04_hotel_room_expansion/NORTH_CENTRAL_NEW_HOTEL_ROOMS_BC177.json',
            'legacy_audit_json'        => 'evidence/bc177/04_hotel_room_expansion/LEGACY_ROOMS_COORDS_WORD_AUDIT_BC177.json',
        ],
        'integrity_guarantees' => [
            'zero_fabricated_rooms_beds_areas_capacities_prices_inventory' => true,
            'all_563_new_rooms_strictly_tham_khao_active_zero_stock'       => true,
            'zero_fake_phong_ton_and_gia_phong_rows'                       => true,
            'zero_auto_opened_hotels_or_fake_reviews'                      => true,
            'commercial_verified_images_eq_0'                              => true,
            'loai_phong_image_rights_eq_0'                                 => true,
            'room_3_and_46_hidden_demos_untouched'                         => true,
            'legacy_26_unverified_and_lp563_kept_cho_xac_minh'             => true,
            'schema_note_gia_tham_khao_vnd'                                => 'Live LOAI_PHONG schema has no Gia_Co_Ban column; additive nullable Gia_Tham_Khao_VND stores ONLY the 57 verbatim official-website VND reference rates (NULL for 506 rooms, 0 commercial GIA_PHONG rows).',
            'wave2b_ui_note_null_max_adults'                               => '431/563 new official rooms omit explicit adult-vs-child split on official websites (142 have total_cap only, 289 omit all occupancy) and therefore honestly store So_Nguoi_Lon_Toi_Da = NULL. Wave 2B PHP UI (chi-tiet-khach-san.php L445) should allow So_Nguoi_Lon_Toi_Da IS NULL for Trang_Thai_Mo_Ban=tham_khao so these rooms render honestly.',
        ],
        'summary' => [
            'total_new_hotels'                  => $newRoomStats['total_new_hotels'],
            'hotels_with_verified_rooms'        => $newRoomStats['hotels_with_verified_rooms'],
            'hotels_honestly_empty'             => $newRoomStats['hotels_honestly_empty'],
            'total_new_verified_rooms'          => $newRoomStats['total_verified_rooms'],
            'new_ma_loai_phong_min'             => min($allAssignedRoomIds),
            'new_ma_loai_phong_max'             => max($allAssignedRoomIds),
            'rooms_with_structured_beds'        => $newRoomStats['rooms_with_structured_beds'],
            'rooms_missing_beds_honest'         => $newRoomStats['rooms_missing_beds_honest'],
            'rooms_with_flexible_beds'          => $newRoomStats['rooms_with_flexible_beds'],
            'rooms_with_area_sqm'               => $newRoomStats['rooms_with_area_sqm'],
            'rooms_with_explicit_adults'        => $newRoomStats['rooms_with_explicit_adults'],
            'rooms_with_total_cap_only'         => $newRoomStats['rooms_with_total_cap_only'],
            'rooms_with_no_capacity'            => $newRoomStats['rooms_with_no_capacity'],
            'rooms_with_official_vnd_ref_price' => $newRoomStats['rooms_with_official_vnd'],
            'by_hang_phong_chuan'               => $newRoomStats['by_hang_phong_chuan'],
            'by_region'                         => $newRoomStats['by_region'],
            'legacy_verified_fixes_applied'     => $legacyStats['verified_fixes_total'],
            'legacy_unverified_kept'            => count($legacyStats['unverified_kept_ids']),
            'exact_coord_upgrades_applied'      => count($coordRows),
            'public_estimated_coords_after'     => $afterSnap['khachsan_public_estimated_coords'],
            'public_exact_coords_pct_after'     => $afterSnap['khachsan_public_exact_coords_pct'],
            'public_roomed_hotels_after'        => $afterSnap['khachsan_public_roomed_hotels'],
            'loai_phong_total_after'            => $afterSnap['loai_phong_total'],
            'loai_phong_giuong_total_after'     => $afterSnap['loai_phong_giuong_count'],
        ],
        'hotels_167'           => $newRoomStats['hotels'],
        'legacy_fixes_44'      => $legacyStats['records'],
        'coord_upgrades_9'     => $coordRows,
    ];
    file_put_contents($manifestPath, json_encode($manifestPayload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");

    // 7. Write/Update MIGRATION_EXECUTION_PROOF_BC177.json preserving Run #1 & Run #2 history
    //    and authoritative pre-BC177 baseline (from BC176 final state)
    $proofPath = $evidenceDir . DIRECTORY_SEPARATOR . 'MIGRATION_EXECUTION_PROOF_BC177.json';
    $bc176ProofPath = $projectRoot . DIRECTORY_SEPARATOR . 'evidence' . DIRECTORY_SEPARATOR . 'bc176'
        . DIRECTORY_SEPARATOR . '02_room_bed_audit' . DIRECTORY_SEPARATOR . 'MIGRATION_EXECUTION_PROOF_BC176.json';
    $bc176After = is_file($bc176ProofPath)
        ? ((json_decode((string)file_get_contents($bc176ProofPath), true)['after_latest_run']) ?? null)
        : null;

    $priorProof = is_file($proofPath) ? json_decode((string)file_get_contents($proofPath), true) : null;
    $existingRuns = (is_array($priorProof) && is_array($priorProof['runs'] ?? null)) ? $priorProof['runs'] : [];

    if (is_array($priorProof) && is_array($priorProof['baseline_before_bc177'] ?? null)) {
        $baselineBeforeBc177 = $priorProof['baseline_before_bc177'];
    } elseif (is_array($bc176After)) {
        $lptnPre177 = (int)$pdo->query(
            "SELECT COUNT(*) FROM LOAI_PHONG_TIENNGHI lpt JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = lpt.Ma_Loai_Phong WHERE lp.Ma_Khach_San NOT BETWEEN 355 AND 521"
        )->fetchColumn();
        $baselineBeforeBc177 = [
            'source'                           => 'evidence/bc176/02_room_bed_audit/MIGRATION_EXECUTION_PROOF_BC176.json#after_latest_run',
            'base_tables'                      => (int)$bc176After['base_tables'],
            'views'                            => (int)$bc176After['views'],
            'total_tables_and_views'           => (int)$bc176After['total_tables_and_views'],
            'foreign_keys'                     => (int)$bc176After['foreign_keys'],
            'unique_indexes'                   => (int)$bc176After['unique_indexes'],
            'khachsan_total'                   => (int)$bc176After['khachsan_total'],
            'khachsan_public_total'            => (int)$bc176After['khachsan_public_total'],
            'khachsan_public_active'           => (int)$bc176After['khachsan_public_active'],
            'khachsan_public_reference'        => (int)$bc176After['khachsan_public_reference'],
            'khachsan_hidden_active_demo'      => (int)$bc176After['khachsan_hidden_active_demo'],
            'khachsan_public_estimated_coords' => (int)$bc176After['khachsan_public_estimated_coords'],
            'khachsan_public_exact_coords'     => (int)$bc176After['khachsan_public_total'] - (int)$bc176After['khachsan_public_estimated_coords'],
            'khachsan_public_exact_coords_pct' => round((((int)$bc176After['khachsan_public_total'] - (int)$bc176After['khachsan_public_estimated_coords']) / (int)$bc176After['khachsan_public_total']) * 100, 2),
            'khachsan_public_roomed_hotels'    => 129,
            'loai_phong_total'                 => (int)$bc176After['loai_phong_total'],
            'loai_phong_by_trang_thai_mo_ban'  => $bc176After['loai_phong_by_trang_thai_mo_ban'],
            'loai_phong_by_nguon_xac_minh'     => $bc176After['loai_phong_by_nguon_xac_minh'],
            'loai_phong_giuong_count'          => (int)$bc176After['loai_phong_giuong_count'],
            'loai_phong_with_structured_beds'  => (int)$bc176After['loai_phong_with_structured_beds'],
            'loai_phong_tiennghi_count'        => $lptnPre177,
            'phong_ton_total'                  => (int)$bc176After['phong_ton_total'],
            'gia_phong_total'                  => (int)$bc176After['gia_phong_total'],
            'danhgia_total'                    => $afterSnap['danhgia_total'],
            'commercial_verified_images'       => (int)$bc176After['commercial_verified_images'],
            'loai_phong_image_rights_approved' => (int)$bc176After['loai_phong_image_rights_approved'],
            'loyalty_tiers_active'             => (int)$bc176After['loyalty_tiers_active'],
        ];
    } else {
        $baselineBeforeBc177 = $beforeSnap;
    }

    $runNum = count($existingRuns) + 1;
    $thisRunEntry = [
        'run_number'          => $runNum,
        'started_at'          => $startedAt,
        'completed_at'        => date('c'),
        'errors_count'        => 0,
        'total_mutations'     => $totalMutationsThisRun,
        'sql_migration'       => $sqlResult,
        'legacy_44_summary'   => [
            'verified_fixes_total'         => $legacyStats['verified_fixes_total'],
            'future_bookings_asserted'     => $legacyStats['future_bookings_asserted'],
            'lp_row_mutations'             => $legacyStats['lp_row_mutations'],
            'bed_row_mutations'            => $legacyStats['bed_row_mutations'],
            'upgraded_cho_xac_minh_to_tk'  => $legacyStats['upgraded_cho_xac_minh_to_tk'],
            'downgraded_unverified_to_cho' => $legacyStats['downgraded_unverified_to_cho'],
        ],
        'new_563_rooms_summary' => [
            'total_new_hotels'            => $newRoomStats['total_new_hotels'],
            'hotels_with_verified_rooms'  => $newRoomStats['hotels_with_verified_rooms'],
            'hotels_honestly_empty'       => $newRoomStats['hotels_honestly_empty'],
            'total_verified_rooms'        => $newRoomStats['total_verified_rooms'],
            'rooms_inserted'              => $newRoomStats['rooms_inserted'],
            'rooms_existing_dedup'        => $newRoomStats['rooms_existing_dedup'],
            'rooms_updated'               => $newRoomStats['rooms_updated'],
            'bed_row_mutations'           => $newRoomStats['bed_row_mutations'],
            'amenities_rows_inserted'     => $newRoomStats['amenities_rows_inserted'],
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
        'proof_id'              => 'MIGRATION_EXECUTION_PROOF_BC177',
        'generated_by'          => 'bc177-w2-db-rooms',
        'database'              => $dbName,
        'latest_run_at'         => date('c'),
        'total_runs_recorded'   => count($existingRuns),
        'idempotency_verified'  => $idempotencyVerified,
        'baseline_before_bc177' => $baselineBeforeBc177,
        'after_latest_run'      => $afterSnap,
        'delta_summary'         => [
            'base_tables_delta'              => $afterSnap['base_tables'] - $baselineBeforeBc177['base_tables'],
            'foreign_keys_delta'             => $afterSnap['foreign_keys'] - $baselineBeforeBc177['foreign_keys'],
            'unique_indexes_added'           => $afterSnap['unique_indexes'] - $baselineBeforeBc177['unique_indexes'],
            'public_estimated_coords_before' => $baselineBeforeBc177['khachsan_public_estimated_coords'],
            'public_estimated_coords_after'  => $afterSnap['khachsan_public_estimated_coords'],
            'public_estimated_coords_delta'  => $afterSnap['khachsan_public_estimated_coords'] - $baselineBeforeBc177['khachsan_public_estimated_coords'],
            'public_roomed_hotels_before'    => $baselineBeforeBc177['khachsan_public_roomed_hotels'],
            'public_roomed_hotels_after'     => $afterSnap['khachsan_public_roomed_hotels'],
            'public_roomed_hotels_delta'     => $afterSnap['khachsan_public_roomed_hotels'] - $baselineBeforeBc177['khachsan_public_roomed_hotels'],
            'loai_phong_before'              => $baselineBeforeBc177['loai_phong_total'],
            'loai_phong_after'               => $afterSnap['loai_phong_total'],
            'loai_phong_added'               => $afterSnap['loai_phong_total'] - $baselineBeforeBc177['loai_phong_total'],
            'loai_phong_giuong_before'       => $baselineBeforeBc177['loai_phong_giuong_count'],
            'loai_phong_giuong_after'        => $afterSnap['loai_phong_giuong_count'],
            'loai_phong_giuong_delta'        => $afterSnap['loai_phong_giuong_count'] - $baselineBeforeBc177['loai_phong_giuong_count'],
            'loai_phong_tiennghi_before'     => $baselineBeforeBc177['loai_phong_tiennghi_count'],
            'loai_phong_tiennghi_after'      => $afterSnap['loai_phong_tiennghi_count'],
            'loai_phong_tiennghi_added'      => $afterSnap['loai_phong_tiennghi_count'] - $baselineBeforeBc177['loai_phong_tiennghi_count'],
            'phong_ton_delta'                => $afterSnap['phong_ton_total'] - $baselineBeforeBc177['phong_ton_total'],
            'gia_phong_delta'                => $afterSnap['gia_phong_total'] - $baselineBeforeBc177['gia_phong_total'],
            'danhgia_delta'                  => $afterSnap['danhgia_total'] - $baselineBeforeBc177['danhgia_total'],
        ],
        'invariants_and_grants' => $verification,
        'runs'                  => $existingRuns,
    ];
    file_put_contents($proofPath, json_encode($proofPayload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");

    echo "Wrote manifest: {$manifestPath}\n";
    echo "Wrote proof:    {$proofPath}\n";
    echo "=== RUN #{$runNum} COMPLETE (0 ERRORS, {$totalMutationsThisRun} MUTATIONS, idempotency_verified=" . ($idempotencyVerified ? 'TRUE' : 'PENDING_RUN2') . ") ===\n";
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'FATAL ERROR: ' . $e->getMessage() . "\n");
    exit(1);
}

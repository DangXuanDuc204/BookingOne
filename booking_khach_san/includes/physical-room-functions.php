<?php
/**
 * booking_khach_san/includes/physical-room-functions.php
 * [BC173 Stage 2B — Section IV] Physical Room Management, Front-Desk Assignment,
 * Mid-Stay Room Transfer, Check-Out Cleaning Transition, and Safe Maintenance PHONG_TON Delta Sync.
 *
 * Hard Engineering Invariants:
 * - ZERO fake/synthetic room numbers ever auto-seeded.
 * - Graceful fallback to free-text room input when a hotel has 0 PHONG rows configured.
 * - Deterministic lock ordering (ORDER BY Ma_Phong ASC / Ngay_Luu_Tru ASC FOR UPDATE) to avoid deadlocks.
 * - Maintenance blocks apply strict atomic deltas to PHONG_TON.So_Phong_Bao_Tri (never overwrite Tong_So_Phong,
 *   never let So_Phong_Con_Trong go negative, and always enforce Late Checkout #96 turnover safety).
 * - Nested-transaction safe (uses SAVEPOINT when already inside an active transaction).
 */

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    if (!headers_sent()) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
    }
    exit('403 Forbidden');
}

// ============================================================================
// 1. INTERNAL HELPERS & SCHEMA GUARDS
// ============================================================================

function boEnsurePhysicalRoomDependencies(): void
{
    $deps = [
        __DIR__ . '/hotel-management-functions.php',
        __DIR__ . '/inventory-functions.php',
        __DIR__ . '/service-functions.php',
        __DIR__ . '/rate-limit-functions.php',
        __DIR__ . '/booking-management-functions.php',
        __DIR__ . '/ai-recommendation-functions.php',
    ];
    foreach ($deps as $dep) {
        if (is_file($dep)) {
            require_once $dep;
        }
    }
}

/**
 * Defensive schema check confirming PHONG, PHAN_PHONG_LUUTRU, and PHONG_BAO_TRI_LICH exist.
 */
function boPhysicalRoomTablesExist(PDO $db): bool
{
    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }
    try {
        $hasPhong = (bool)$db->query("SHOW TABLES LIKE 'PHONG'")->fetchColumn();
        $hasPpl   = (bool)$db->query("SHOW TABLES LIKE 'PHAN_PHONG_LUUTRU'")->fetchColumn();
        $hasPbt   = (bool)$db->query("SHOW TABLES LIKE 'PHONG_BAO_TRI_LICH'")->fetchColumn();
        $cached   = ($hasPhong && $hasPpl && $hasPbt);
    } catch (Throwable $e) {
        $cached = false;
    }
    return $cached;
}

/**
 * Resolve actor role from explicit parameter, active session, or NGUOIDUNG fallback.
 */
function boResolvePhysicalRoomActorRole(PDO $db, int $actorId, string $actorRole = ''): string
{
    $clean = trim($actorRole);
    if ($clean !== '') {
        return $clean;
    }
    if (function_exists('currentUserId') && function_exists('currentUserRole') && currentUserId() === $actorId && $actorId > 0) {
        $sessRole = trim((string)currentUserRole());
        if ($sessRole !== '') {
            return $sessRole;
        }
    }
    if ($actorId <= 0) {
        return '';
    }
    try {
        $st = $db->prepare('SELECT Vai_Tro FROM NGUOIDUNG WHERE Ma_Nguoi_Dung = :uid LIMIT 1');
        $st->execute([':uid' => $actorId]);
        return trim((string)($st->fetchColumn() ?: ''));
    } catch (Throwable $e) {
        return '';
    }
}

/**
 * Enforce strict RBAC on physical room resources:
 * - admin / super_admin: full read & write across all hotels
 * - hotel_admin: full read & write ONLY for hotels passing userCanManageHotel()
 * - operator: read-only front-desk support scope (write rejected with HTTP 403)
 * - customer / anonymous: rejected with HTTP 403
 */
function boResolvePhysicalRoomActorScope(
    PDO $db,
    int $userId,
    string $role,
    int $hotelId,
    bool $requireWrite = true
): array {
    boEnsurePhysicalRoomDependencies();
    if ($userId <= 0 || $hotelId <= 0) {
        return [
            'allowed'     => false,
            'can_write'   => false,
            'http_status' => 400,
            'message'     => 'Thông tin tài khoản hoặc mã khách sạn không hợp lệ.',
            'hotel'       => null,
        ];
    }

    if (in_array($role, ['admin', 'super_admin'], true)) {
        $perm = userCanManageHotel($db, $userId, $role, $hotelId);
        return [
            'allowed'     => !empty($perm['allowed']),
            'can_write'   => !empty($perm['allowed']),
            'http_status' => (int)($perm['http_status'] ?? 200),
            'message'     => (string)($perm['message'] ?? 'OK'),
            'hotel'       => $perm['hotel'] ?? null,
        ];
    }

    if ($role === 'hotel_admin') {
        $perm = userCanManageHotel($db, $userId, $role, $hotelId);
        return [
            'allowed'     => !empty($perm['allowed']),
            'can_write'   => !empty($perm['allowed']),
            'http_status' => (int)($perm['http_status'] ?? 403),
            'message'     => (string)($perm['message'] ?? 'Bạn không có quyền quản lý phòng vật lý của khách sạn này.'),
            'hotel'       => $perm['hotel'] ?? null,
        ];
    }

    if ($role === 'operator') {
        if ($requireWrite) {
            return [
                'allowed'     => false,
                'can_write'   => false,
                'http_status' => 403,
                'message'     => 'Nhân viên vận hành chỉ có quyền xem trạng thái phòng vật lý để hỗ trợ lễ tân, không được thêm/sửa/khóa phòng.',
                'hotel'       => null,
            ];
        }
        $stH = $db->prepare('SELECT * FROM KHACHSAN WHERE Ma_Khach_San = :hid LIMIT 1');
        $stH->execute([':hid' => $hotelId]);
        $hotel = $stH->fetch(PDO::FETCH_ASSOC);
        if (!$hotel) {
            return [
                'allowed'     => false,
                'can_write'   => false,
                'http_status' => 404,
                'message'     => 'Không tìm thấy khách sạn.',
                'hotel'       => null,
            ];
        }
        return [
            'allowed'     => true,
            'can_write'   => false,
            'http_status' => 200,
            'message'     => 'OK (Read-Only)',
            'hotel'       => $hotel,
        ];
    }

    return [
        'allowed'     => false,
        'can_write'   => false,
        'http_status' => 403,
        'message'     => 'Bạn không có quyền truy cập quản lý phòng vật lý.',
        'hotel'       => null,
    ];
}

/**
 * Audit physical room mutation to SECURITY_AUDIT_LOG + fallback file logger.
 */
function boAuditPhysicalRoomEvent(
    PDO $db,
    string $eventType,
    int $actorId,
    string $actorRole,
    string $detail,
    string $severity = 'info'
): void {
    boEnsurePhysicalRoomDependencies();
    if (function_exists('boLogSecurityAudit')) {
        boLogSecurityAudit($db, $eventType, $severity, $actorId > 0 ? $actorId : null, $actorRole !== '' ? $actorRole : null, $detail);
    }
}

/**
 * Normalize either DB ENUM ('AVAILABLE','OCCUPIED','CLEANING','MAINTENANCE','OUT_OF_ORDER')
 * or Vietnamese slug ('san_sang','dang_o','dang_don','bao_tri','ngung_su_dung') to canonical DB ENUM.
 */
function boNormalizePhysicalRoomStatus(string $status): ?string
{
    $key = strtolower(trim($status));
    return match ($key) {
        'available', 'san_sang'           => 'AVAILABLE',
        'occupied', 'dang_o'              => 'OCCUPIED',
        'cleaning', 'dang_don'            => 'CLEANING',
        'maintenance', 'bao_tri'          => 'MAINTENANCE',
        'out_of_order', 'ngung_su_dung'   => 'OUT_OF_ORDER',
        default                           => null,
    };
}

/**
 * Normalize maintenance block type ('MAINTENANCE'/'bao_tri', 'OUT_OF_ORDER'/'ngung_su_dung').
 */
function boNormalizeMaintenanceBlockType(string $blockType): ?string
{
    $key = strtolower(trim($blockType));
    return match ($key) {
        'maintenance', 'bao_tri'        => 'MAINTENANCE',
        'out_of_order', 'ngung_su_dung' => 'OUT_OF_ORDER',
        default                         => null,
    };
}

/**
 * Return localized Vietnamese UI badge metadata for physical room status.
 */
function boGetPhysicalRoomStatusMeta(string $status): array
{
    $norm = boNormalizePhysicalRoomStatus($status) ?? strtoupper(trim($status));
    $map = [
        'AVAILABLE' => [
            'code'        => 'AVAILABLE',
            'slug'        => 'san_sang',
            'label'       => 'Sẵn sàng',
            'badge_class' => 'ha-badge--green',
            'bg'          => '#dcfce7',
            'fg'          => '#15803d',
            'icon'        => 'fa-door-open',
        ],
        'OCCUPIED' => [
            'code'        => 'OCCUPIED',
            'slug'        => 'dang_o',
            'label'       => 'Đang có khách',
            'badge_class' => 'ha-badge--purple',
            'bg'          => '#ede9fe',
            'fg'          => '#6d28d9',
            'icon'        => 'fa-bed',
        ],
        'CLEANING' => [
            'code'        => 'CLEANING',
            'slug'        => 'dang_don',
            'label'       => 'Đang dọn phòng',
            'badge_class' => 'ha-badge--amber',
            'bg'          => '#fef3c7',
            'fg'          => '#b45309',
            'icon'        => 'fa-broom',
        ],
        'MAINTENANCE' => [
            'code'        => 'MAINTENANCE',
            'slug'        => 'bao_tri',
            'label'       => 'Đang bảo trì',
            'badge_class' => 'ha-badge--blue',
            'bg'          => '#dbeafe',
            'fg'          => '#1d4ed8',
            'icon'        => 'fa-screwdriver-wrench',
        ],
        'OUT_OF_ORDER' => [
            'code'        => 'OUT_OF_ORDER',
            'slug'        => 'ngung_su_dung',
            'label'       => 'Ngưng sử dụng',
            'badge_class' => 'ha-badge--red',
            'bg'          => '#fee2e2',
            'fg'          => '#b91c1c',
            'icon'        => 'fa-ban',
        ],
    ];
    return $map[$norm] ?? [
        'code'        => $norm,
        'slug'        => strtolower($norm),
        'label'       => 'Không xác định',
        'badge_class' => 'ha-badge--slate',
        'bg'          => '#f1f5f9',
        'fg'          => '#475569',
        'icon'        => 'fa-circle-info',
    ];
}

/**
 * Allowed state machine transitions for PHONG.Trang_Thai_Phong.
 */
function boGetPhysicalRoomAllowedTransitions(): array
{
    return [
        'AVAILABLE'    => ['OCCUPIED', 'CLEANING', 'MAINTENANCE', 'OUT_OF_ORDER'],
        'OCCUPIED'     => ['CLEANING', 'AVAILABLE'],
        'CLEANING'     => ['AVAILABLE', 'MAINTENANCE', 'OUT_OF_ORDER'],
        'MAINTENANCE'  => ['AVAILABLE', 'CLEANING', 'OUT_OF_ORDER'],
        'OUT_OF_ORDER' => ['MAINTENANCE', 'CLEANING', 'AVAILABLE'],
    ];
}

function boCanTransitionPhysicalRoomStatus(string $fromStatus, string $toStatus): bool
{
    $from = boNormalizePhysicalRoomStatus($fromStatus);
    $to   = boNormalizePhysicalRoomStatus($toStatus);
    if ($from === null || $to === null) {
        return false;
    }
    if ($from === $to) {
        return true;
    }
    $matrix = boGetPhysicalRoomAllowedTransitions();
    return in_array($to, $matrix[$from] ?? [], true);
}

/**
 * Insert a stay-action record into LICHSU_LUUTRU matching live schema.
 */
function boRecordPhysicalRoomStayLog(
    PDO $db,
    int $bookingId,
    int $hotelId,
    string $action,
    string $roomNumbersText,
    string $note,
    int $actorId
): void {
    if ($bookingId <= 0 || $hotelId <= 0 || $actorId <= 0) {
        return;
    }
    try {
        $hasTbl = (bool)$db->query("SHOW TABLES LIKE 'LICHSU_LUUTRU'")->fetchColumn();
        if (!$hasTbl) {
            return;
        }
        $st = $db->prepare("
            INSERT INTO LICHSU_LUUTRU (
                Ma_Dat_Phong, Ma_Khach_San, Hanh_Dong, So_Phong_Thuc_Te, Ghi_Chu, Ma_Nguoi_Thuc_Hien, Thoi_Gian
            ) VALUES (
                :bid, :hid, :act, :room_no, :note, :uid, NOW()
            )
        ");
        $cleanAct  = mb_substr(trim($action), 0, 40, 'UTF-8');
        $cleanRoom = mb_substr(trim($roomNumbersText), 0, 40, 'UTF-8');
        $cleanNote = mb_substr(trim($note), 0, 1000, 'UTF-8');
        $st->execute([
            ':bid'     => $bookingId,
            ':hid'     => $hotelId,
            ':act'     => $cleanAct !== '' ? $cleanAct : 'note',
            ':room_no' => $cleanRoom !== '' ? $cleanRoom : null,
            ':note'    => $cleanNote !== '' ? $cleanNote : null,
            ':uid'     => $actorId,
        ]);
    } catch (Throwable $e) {
        error_log('[BC173][PhysicalRooms] LICHSU_LUUTRU insert skipped: ' . $e->getMessage());
    }
}

/**
 * Check if a booking has Late Checkout #96 (either explicit DATPHONG_DICHVU or Suite included privilege).
 */
function boBookingHasLateCheckoutPrivilege(PDO $db, int $bookingId): bool
{
    if ($bookingId <= 0) {
        return false;
    }
    try {
        $st = $db->prepare("
            SELECT 1
            FROM   DATPHONG_DICHVU dpdv
            JOIN   DICHVU dv ON dv.Ma_Dich_Vu = dpdv.Ma_Dich_Vu
            WHERE  dpdv.Ma_Dat_Phong = :bid
              AND  (dpdv.Ma_Dich_Vu = 96
                    OR LOWER(dv.Ten_Dich_Vu) LIKE '%trả phòng muộn%'
                    OR LOWER(dv.Ten_Dich_Vu) LIKE '%late checkout%')
            LIMIT  1
        ");
        $st->execute([':bid' => $bookingId]);
        if ($st->fetchColumn()) {
            return true;
        }
        $stSuite = $db->prepare("
            SELECT 1
            FROM   DATPHONG_PHONG dpp
            JOIN   LOAI_PHONG_DICHVU lpdv ON lpdv.Ma_Loai_Phong = dpp.Ma_Loai_Phong
            WHERE  dpp.Ma_Dat_Phong = :bid
              AND  lpdv.Ma_Dich_Vu = 96
              AND  COALESCE(lpdv.Bao_Gom_Trong_Gia_Phong, 0) = 1
            LIMIT  1
        ");
        $stSuite->execute([':bid' => $bookingId]);
        return (bool)$stSuite->fetchColumn();
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * Internal helper: open transaction or nested SAVEPOINT safely.
 * Returns closure array ['commit' => callable, 'rollback' => callable].
 */
function boBeginNestedSafeTx(PDO $db, string $spName): array
{
    $ownTx = !$db->inTransaction();
    $useSp = false;
    if ($ownTx) {
        $db->beginTransaction();
    } else {
        $safeSp = preg_replace('/[^a-zA-Z0-9_]/', '_', $spName);
        $db->exec('SAVEPOINT ' . $safeSp);
        $useSp = true;
    }

    return [
        'commit' => static function () use ($db, &$ownTx, &$useSp, $spName): void {
            if ($ownTx && $db->inTransaction()) {
                $db->commit();
                $ownTx = false;
            } elseif ($useSp && $db->inTransaction()) {
                $safeSp = preg_replace('/[^a-zA-Z0-9_]/', '_', $spName);
                try {
                    $db->exec('RELEASE SAVEPOINT ' . $safeSp);
                } catch (Throwable $e) {
                }
                $useSp = false;
            }
        },
        'rollback' => static function () use ($db, &$ownTx, &$useSp, $spName): void {
            if ($ownTx && $db->inTransaction()) {
                $db->rollBack();
                $ownTx = false;
            } elseif ($useSp && $db->inTransaction()) {
                $safeSp = preg_replace('/[^a-zA-Z0-9_]/', '_', $spName);
                try {
                    $db->exec('ROLLBACK TO SAVEPOINT ' . $safeSp);
                    $db->exec('RELEASE SAVEPOINT ' . $safeSp);
                } catch (Throwable $e) {
                }
                $useSp = false;
            }
        },
    ];
}

// ============================================================================
// 2. READ / QUERY FUNCTIONS (FROZEN BLUEPRINT CONTRACTS)
// ============================================================================

/**
 * List physical rooms for a hotel with current occupancy & active maintenance block summaries.
 *
 * @param array{room_type_id?:int,status?:string,floor?:string,search?:string,include_inactive?:bool} $filters
 */
function boGetHotelPhysicalRooms(PDO $db, int $hotelId, array $filters = []): array
{
    if ($hotelId <= 0 || !boPhysicalRoomTablesExist($db)) {
        return [];
    }

    $where  = ['p.Ma_Khach_San = :hid'];
    $params = [':hid' => $hotelId];

    if (empty($filters['include_inactive'])) {
        $where[] = "p.Trang_Thai = 'active'";
    }
    $rtId = (int)($filters['room_type_id'] ?? 0);
    if ($rtId > 0) {
        $where[] = 'p.Ma_Loai_Phong = :rid';
        $params[':rid'] = $rtId;
    }
    if (!empty($filters['status'])) {
        $stNorm = boNormalizePhysicalRoomStatus((string)$filters['status']);
        if ($stNorm !== null) {
            $where[] = 'p.Trang_Thai_Phong = :st';
            $params[':st'] = $stNorm;
        }
    }
    $floor = trim((string)($filters['floor'] ?? ''));
    if ($floor !== '') {
        $where[] = 'p.Tang = :tang';
        $params[':tang'] = $floor;
    }
    $zone = trim((string)($filters['zone'] ?? ''));
    if ($zone !== '') {
        $where[] = 'p.Khu_Vuc = :kv';
        $params[':kv'] = $zone;
    }
    $search = trim((string)($filters['search'] ?? ''));
    if ($search !== '') {
        $where[] = '(p.So_Phong LIKE :q1 OR p.Tang LIKE :q2 OR p.Khu_Vuc LIKE :q3 OR p.Ghi_Chu LIKE :q4 OR lp.Ten_Loai_Phong LIKE :q5)';
        $like = '%' . $search . '%';
        $params[':q1'] = $like;
        $params[':q2'] = $like;
        $params[':q3'] = $like;
        $params[':q4'] = $like;
        $params[':q5'] = $like;
    }

    $sql = "
        SELECT p.*,
               lp.Ten_Loai_Phong,
               lp.Trang_Thai AS Loai_Phong_Trang_Thai,
               ppl.Ma_Phan_Phong AS Active_Ma_Phan_Phong,
               ppl.Ma_Dat_Phong AS Active_Ma_Dat_Phong,
               ppl.Thoi_Gian_Nhan AS Active_Thoi_Gian_Nhan,
               dp.Ma_Don_Dat_Phong AS Active_Ma_Don_Dat_Phong,
               dp.Ten_Nguoi_Lien_He AS Active_Ten_Khach,
               dp.Ngay_Nhan_Phong AS Active_Ngay_Nhan,
               dp.Ngay_Tra_Phong AS Active_Ngay_Tra,
               (
                   SELECT COUNT(*)
                   FROM   PHONG_BAO_TRI_LICH pbt
                   WHERE  pbt.Ma_Phong = p.Ma_Phong
                     AND  pbt.Trang_Thai = 'active'
                     AND  pbt.Den_Ngay >= CURDATE()
               ) AS Active_Maintenance_Count,
               (
                   SELECT CONCAT(pbt2.Loai_Khoa, '|', pbt2.Tu_Ngay, '|', pbt2.Den_Ngay, '|', pbt2.Ma_Khoa_Bao_Tri)
                   FROM   PHONG_BAO_TRI_LICH pbt2
                   WHERE  pbt2.Ma_Phong = p.Ma_Phong
                     AND  pbt2.Trang_Thai = 'active'
                     AND  pbt2.Den_Ngay >= CURDATE()
                   ORDER  BY pbt2.Tu_Ngay ASC
                   LIMIT  1
               ) AS Next_Maintenance_Info
        FROM   PHONG p
        JOIN   LOAI_PHONG lp ON lp.Ma_Loai_Phong = p.Ma_Loai_Phong
        LEFT JOIN PHAN_PHONG_LUUTRU ppl
               ON ppl.Ma_Phong = p.Ma_Phong
              AND ppl.Trang_Thai = 'dang_o'
        LEFT JOIN DATPHONG dp
               ON dp.Ma_Dat_Phong = ppl.Ma_Dat_Phong
        WHERE  " . implode(' AND ', $where) . "
        ORDER  BY lp.Ten_Loai_Phong ASC, p.Tang ASC, p.So_Phong ASC, p.Ma_Phong ASC
    ";

    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Aggregate physical room counts by status for hotel KPI cards.
 */
function boGetHotelPhysicalRoomStats(PDO $db, int $hotelId): array
{
    $stats = [
        'total_active'              => 0,
        'AVAILABLE'                 => 0,
        'OCCUPIED'                  => 0,
        'CLEANING'                  => 0,
        'MAINTENANCE'               => 0,
        'OUT_OF_ORDER'              => 0,
        'inactive'                  => 0,
        'active_maintenance_blocks' => 0,
    ];
    if ($hotelId <= 0 || !boPhysicalRoomTablesExist($db)) {
        return $stats;
    }

    $st = $db->prepare("
        SELECT Trang_Thai, Trang_Thai_Phong, COUNT(*) AS cnt
        FROM   PHONG
        WHERE  Ma_Khach_San = :hid
        GROUP  BY Trang_Thai, Trang_Thai_Phong
    ");
    $st->execute([':hid' => $hotelId]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $cnt = (int)$r['cnt'];
        if ((string)$r['Trang_Thai'] !== 'active') {
            $stats['inactive'] += $cnt;
            continue;
        }
        $stats['total_active'] += $cnt;
        $code = (string)$r['Trang_Thai_Phong'];
        if (isset($stats[$code])) {
            $stats[$code] += $cnt;
        }
    }

    $stM = $db->prepare("
        SELECT COUNT(*)
        FROM   PHONG_BAO_TRI_LICH
        WHERE  Ma_Khach_San = :hid
          AND  Trang_Thai = 'active'
          AND  Den_Ngay >= CURDATE()
    ");
    $stM->execute([':hid' => $hotelId]);
    $stats['active_maintenance_blocks'] = (int)$stM->fetchColumn();

    return $stats;
}

/**
 * Return [Ma_Loai_Phong => int active_physical_room_count] for a hotel.
 * Used by front desk to detect whether physical rooms are configured vs graceful free-text fallback.
 */
function boGetHotelPhysicalRoomCountByRoomType(PDO $db, int $hotelId): array
{
    if ($hotelId <= 0 || !boPhysicalRoomTablesExist($db)) {
        return [];
    }
    $st = $db->prepare("
        SELECT Ma_Loai_Phong, COUNT(*) AS cnt
        FROM   PHONG
        WHERE  Ma_Khach_San = :hid
          AND  Trang_Thai = 'active'
        GROUP  BY Ma_Loai_Phong
    ");
    $st->execute([':hid' => $hotelId]);
    $map = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $map[(int)$r['Ma_Loai_Phong']] = (int)$r['cnt'];
    }
    return $map;
}

/**
 * [BC178 PMS-BUG-02] Soft capacity-sync warning: detect room types where active physical PHONG count
 * exceeds LOAI_PHONG.So_Luong_Phong.
 */
function boGetHotelPhysicalRoomInventoryWarnings(PDO $db, int $hotelId): array
{
    if ($hotelId <= 0 || !boPhysicalRoomTablesExist($db)) {
        return [];
    }
    try {
        $st = $db->prepare("
            SELECT lp.Ma_Loai_Phong, lp.Ten_Loai_Phong,
                   COALESCE(lp.So_Luong_Phong, 0) AS Configured_Room_Qty,
                   COUNT(p.Ma_Phong) AS Active_Physical_Count
            FROM   LOAI_PHONG lp
            JOIN   PHONG p
                   ON p.Ma_Loai_Phong = lp.Ma_Loai_Phong
                  AND p.Ma_Khach_San  = lp.Ma_Khach_San
                  AND p.Trang_Thai    = 'active'
            WHERE  lp.Ma_Khach_San = :hid
            GROUP  BY lp.Ma_Loai_Phong, lp.Ten_Loai_Phong, lp.So_Luong_Phong
            HAVING COUNT(p.Ma_Phong) > COALESCE(lp.So_Luong_Phong, 0)
            ORDER  BY lp.Ma_Loai_Phong ASC
        ");
        $st->execute([':hid' => $hotelId]);
        $warnings = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $warnings[] = [
                'ma_loai_phong'         => (int)$r['Ma_Loai_Phong'],
                'ten_loai_phong'        => (string)$r['Ten_Loai_Phong'],
                'configured_room_qty'   => (int)$r['Configured_Room_Qty'],
                'active_physical_count' => (int)$r['Active_Physical_Count'],
                'message'               => 'Hạng phòng "' . (string)$r['Ten_Loai_Phong'] . '" đang có '
                    . (int)$r['Active_Physical_Count'] . ' phòng vật lý hoạt động, vượt quá So_Luong_Phong ('
                    . (int)$r['Configured_Room_Qty'] . ') trên cấu hình hạng phòng.',
            ];
        }
        return $warnings;
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * [BC178 PMS-BUG-03] Strict date-interval + Late Checkout #96 turnover conflict check on PHAN_PHONG_LUUTRU.
 *
 * A booking A occupying [ci_A, co_A) has effective exclusive end:
 *   co_eff_A = co_A + 1 day if A has Late Checkout #96 (15:00 checkout conflicts with 14:00 check-in),
 *   else co_A.
 * Additionally, if A is still physically in-house (dang_o + da_nhan_phong) and overdue past today,
 * it blocks any check-in on or before today.
 *
 * Conflict exists iff: ci_A < co_eff_candidate AND co_eff_A > ci_candidate.
 */
function boFindPhysicalRoomAssignmentConflict(
    PDO $db,
    int $roomId,
    string $ciDate,
    string $coDate,
    bool $candidateHasLateCo = false,
    int $excludeBookingId = 0
): ?array {
    if ($roomId <= 0 || !boPhysicalRoomTablesExist($db)) {
        return null;
    }
    $ci = substr(trim($ciDate), 0, 10);
    $co = substr(trim($coDate), 0, 10);
    if ($ci === '' || $co === '' || $co <= $ci) {
        $co = date('Y-m-d', strtotime(($ci !== '' ? $ci : date('Y-m-d')) . ' +1 day'));
    }
    $candCoBound = $candidateHasLateCo ? date('Y-m-d', strtotime($co . ' +1 day')) : $co;
    $todayYmd    = date('Y-m-d');
    $tomorrowYmd = date('Y-m-d', strtotime($todayYmd . ' +1 day'));

    $st = $db->prepare("
        SELECT ppl.Ma_Phan_Phong, ppl.Ma_Dat_Phong, ppl.Trang_Thai AS Assign_Status,
               dp.Ma_Don_Dat_Phong, dp.Trang_Thai_Dat_Phong,
               dp.Ngay_Nhan_Phong, dp.Ngay_Tra_Phong
        FROM   PHAN_PHONG_LUUTRU ppl
        JOIN   DATPHONG dp ON dp.Ma_Dat_Phong = ppl.Ma_Dat_Phong
        WHERE  ppl.Ma_Phong = :pid
          AND  ppl.Trang_Thai IN ('dang_gan', 'dang_o')
          AND  dp.Trang_Thai_Dat_Phong NOT IN ('da_huy', 'da_tra_phong')
          AND  (:ex_bid = 0 OR ppl.Ma_Dat_Phong <> :ex_bid2)
        ORDER  BY dp.Ngay_Nhan_Phong ASC, ppl.Ma_Phan_Phong ASC
    ");
    $st->execute([
        ':pid'     => $roomId,
        ':ex_bid'  => max(0, $excludeBookingId),
        ':ex_bid2' => max(0, $excludeBookingId),
    ]);

    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $otherBid = (int)$row['Ma_Dat_Phong'];
        $otherCi  = substr((string)$row['Ngay_Nhan_Phong'], 0, 10);
        $otherCo  = substr((string)$row['Ngay_Tra_Phong'], 0, 10);
        if ($otherCi === '' || $otherCo === '') {
            return [
                'booking_id'         => $otherBid,
                'booking_code'       => (string)($row['Ma_Don_Dat_Phong'] ?? ('#' . $otherBid)),
                'assign_status'      => (string)$row['Assign_Status'],
                'checkin'            => $otherCi,
                'checkout'           => $otherCo,
                'late_checkout_96'   => false,
                'same_day_turnover'  => false,
                'overdue_in_house'   => false,
            ];
        }
        $otherHasLc  = boBookingHasLateCheckoutPrivilege($db, $otherBid);
        $otherCoEff  = $otherHasLc ? date('Y-m-d', strtotime($otherCo . ' +1 day')) : $otherCo;
        $isOverdueIn = ((string)$row['Assign_Status'] === 'dang_o'
            && (string)$row['Trang_Thai_Dat_Phong'] === 'da_nhan_phong'
            && $otherCo <= $todayYmd
            && $ci <= $todayYmd);
        if ($isOverdueIn && $otherCoEff < $tomorrowYmd) {
            $otherCoEff = $tomorrowYmd;
        }

        if ($otherCi < $candCoBound && $otherCoEff > $ci) {
            $isSameDayLcTurnover = (
                ($otherHasLc && $otherCo === $ci)
                || ($candidateHasLateCo && $co === $otherCi)
            );
            return [
                'booking_id'        => $otherBid,
                'booking_code'      => (string)($row['Ma_Don_Dat_Phong'] ?? ('#' . $otherBid)),
                'assign_status'     => (string)$row['Assign_Status'],
                'checkin'           => $otherCi,
                'checkout'          => $otherCo,
                'late_checkout_96'  => $otherHasLc || $candidateHasLateCo,
                'same_day_turnover' => $isSameDayLcTurnover,
                'overdue_in_house'  => $isOverdueIn,
            ];
        }
    }
    return null;
}

/**
 * List physical rooms conflict-free for a booking stay range [checkin, checkout).
 * Pass $roomTypeId = 0 to retrieve available rooms across all room types in $hotelId (for upgrade transfers).
 * Pass $forPreAssign = true to include active rooms that are currently OCCUPIED/CLEANING on non-overlapping dates.
 */
function boGetAvailablePhysicalRoomsForBooking(
    PDO $db,
    int $hotelId,
    int $roomTypeId,
    string $checkin,
    string $checkout,
    int $excludeBookingId = 0,
    bool $includeCheckoutDay = false,
    bool $forPreAssign = false
): array {
    if ($hotelId <= 0 || !boPhysicalRoomTablesExist($db)) {
        return [];
    }
    boEnsurePhysicalRoomDependencies();
    $ci = (function_exists('validateStrictYmdDate') && validateStrictYmdDate($checkin)) ? $checkin : date('Y-m-d');
    $co = (function_exists('validateStrictYmdDate') && validateStrictYmdDate($checkout)) ? $checkout : date('Y-m-d', strtotime($ci . ' +1 day'));
    if ($co <= $ci) {
        $co = date('Y-m-d', strtotime($ci . ' +1 day'));
    }
    $coExclusive = $includeCheckoutDay ? date('Y-m-d', strtotime($co . ' +1 day')) : $co;
    $todayYmd    = date('Y-m-d');

    $params = [
        ':hid'         => $hotelId,
        ':ex_bid'      => max(0, $excludeBookingId),
        ':ex_bid2'     => max(0, $excludeBookingId),
        ':ci'          => $ci,
        ':ci2'         => $ci,
        ':ci3'         => $ci,
        ':ci4'         => $ci,
        ':co_excl'     => $coExclusive,
        ':co_excl2'    => $coExclusive,
        ':today_d1'    => $todayYmd,
        ':today_d2'    => $todayYmd,
    ];
    $rtSql = '';
    if ($roomTypeId > 0) {
        $rtSql = ' AND p.Ma_Loai_Phong = :rid ';
        $params[':rid'] = $roomTypeId;
    }
    $statusSql = $forPreAssign
        ? ($ci <= $todayYmd
            ? " AND p.Trang_Thai_Phong NOT IN ('OUT_OF_ORDER', 'MAINTENANCE') "
            : " AND p.Trang_Thai_Phong <> 'OUT_OF_ORDER' ")
        : " AND p.Trang_Thai_Phong = 'AVAILABLE' ";

    // [BC178 PMS-BUG-03] Strict DATPHONG date-range overlap + Late Checkout #96 same-day turnover check
    $sql = "
        SELECT p.*, lp.Ten_Loai_Phong
        FROM   PHONG p
        JOIN   LOAI_PHONG lp ON lp.Ma_Loai_Phong = p.Ma_Loai_Phong
        WHERE  p.Ma_Khach_San = :hid
          AND  p.Trang_Thai = 'active'
          {$statusSql}
          {$rtSql}
          AND  NOT EXISTS (
              SELECT 1
              FROM   PHAN_PHONG_LUUTRU ppl
              JOIN   DATPHONG dp ON dp.Ma_Dat_Phong = ppl.Ma_Dat_Phong
              WHERE  ppl.Ma_Phong = p.Ma_Phong
                AND  ppl.Trang_Thai IN ('dang_gan', 'dang_o')
                AND  dp.Trang_Thai_Dat_Phong NOT IN ('da_huy', 'da_tra_phong')
                AND  (:ex_bid = 0 OR ppl.Ma_Dat_Phong <> :ex_bid2)
                AND  dp.Ngay_Nhan_Phong < :co_excl2
                AND  (
                    dp.Ngay_Tra_Phong > :ci2
                    OR (
                        dp.Ngay_Tra_Phong = :ci3
                        AND (
                            EXISTS (
                                SELECT 1
                                FROM   DATPHONG_DICHVU dpdv
                                JOIN   DICHVU dv ON dv.Ma_Dich_Vu = dpdv.Ma_Dich_Vu
                                WHERE  dpdv.Ma_Dat_Phong = dp.Ma_Dat_Phong
                                  AND  (dpdv.Ma_Dich_Vu = 96
                                        OR LOWER(dv.Ten_Dich_Vu) LIKE '%trả phòng muộn%'
                                        OR LOWER(dv.Ten_Dich_Vu) LIKE '%late checkout%')
                            )
                            OR EXISTS (
                                SELECT 1
                                FROM   DATPHONG_PHONG dpp_lc
                                JOIN   LOAI_PHONG_DICHVU lpdv ON lpdv.Ma_Loai_Phong = dpp_lc.Ma_Loai_Phong
                                WHERE  dpp_lc.Ma_Dat_Phong = dp.Ma_Dat_Phong
                                  AND  lpdv.Ma_Dich_Vu = 96
                                  AND  COALESCE(lpdv.Bao_Gom_Trong_Gia_Phong, 0) = 1
                            )
                        )
                    )
                    OR (
                        ppl.Trang_Thai = 'dang_o'
                        AND dp.Trang_Thai_Dat_Phong = 'da_nhan_phong'
                        AND dp.Ngay_Tra_Phong <= :today_d1
                        AND :ci4 <= :today_d2
                    )
                )
          )
          AND  NOT EXISTS (
              SELECT 1
              FROM   PHONG_BAO_TRI_LICH pbt
              WHERE  pbt.Ma_Phong = p.Ma_Phong
                AND  pbt.Trang_Thai = 'active'
                AND  pbt.Tu_Ngay < :co_excl
                AND  pbt.Den_Ngay >= :ci
          )
        ORDER  BY lp.Ma_Loai_Phong ASC, p.Tang ASC, p.So_Phong ASC, p.Ma_Phong ASC
    ";
    $st = $db->prepare($sql);
    $st->execute($params);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Retrieve physical room assignment history for a single booking.
 */
function boGetBookingPhysicalRoomAssignments(PDO $db, int $bookingId, bool $activeOnly = false): array
{
    if ($bookingId <= 0 || !boPhysicalRoomTablesExist($db)) {
        return [];
    }
    $activeSql = $activeOnly ? " AND ppl.Trang_Thai = 'dang_o' " : '';
    $st = $db->prepare("
        SELECT ppl.*,
               p.So_Phong, p.Tang, p.Khu_Vuc, p.Trang_Thai_Phong, p.Ma_Loai_Phong,
               lp.Ten_Loai_Phong,
               p_prev.So_Phong AS So_Phong_Truoc,
               u.Ho_Ten AS Ten_Nguoi_Thuc_Hien
        FROM   PHAN_PHONG_LUUTRU ppl
        JOIN   PHONG p ON p.Ma_Phong = ppl.Ma_Phong
        JOIN   LOAI_PHONG lp ON lp.Ma_Loai_Phong = p.Ma_Loai_Phong
        LEFT JOIN PHONG p_prev ON p_prev.Ma_Phong = ppl.Ma_Phong_Truoc
        LEFT JOIN NGUOIDUNG u  ON u.Ma_Nguoi_Dung = ppl.Nguoi_Thuc_Hien
        WHERE  ppl.Ma_Dat_Phong = :bid
          {$activeSql}
        ORDER  BY FIELD(ppl.Trang_Thai, 'dang_o', 'dang_gan', 'da_tra', 'da_chuyen', 'da_huy'), ppl.Ma_Phan_Phong DESC
    ");
    $st->execute([':bid' => $bookingId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Batch-load physical room assignments for multiple booking IDs (zero N+1 queries on front desk).
 */
function boGetBookingsPhysicalRoomAssignmentsBatch(PDO $db, array $bookingIds): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $bookingIds), static fn($v) => $v > 0)));
    if (empty($ids) || !boPhysicalRoomTablesExist($db)) {
        return [];
    }
    $inSql = implode(',', $ids);
    $st = $db->query("
        SELECT ppl.*,
               p.So_Phong, p.Tang, p.Khu_Vuc, p.Trang_Thai_Phong, p.Ma_Loai_Phong,
               lp.Ten_Loai_Phong,
               p_prev.So_Phong AS So_Phong_Truoc,
               u.Ho_Ten AS Ten_Nguoi_Thuc_Hien
        FROM   PHAN_PHONG_LUUTRU ppl
        JOIN   PHONG p ON p.Ma_Phong = ppl.Ma_Phong
        JOIN   LOAI_PHONG lp ON lp.Ma_Loai_Phong = p.Ma_Loai_Phong
        LEFT JOIN PHONG p_prev ON p_prev.Ma_Phong = ppl.Ma_Phong_Truoc
        LEFT JOIN NGUOIDUNG u  ON u.Ma_Nguoi_Dung = ppl.Nguoi_Thuc_Hien
        WHERE  ppl.Ma_Dat_Phong IN ({$inSql})
        ORDER  BY ppl.Ma_Dat_Phong ASC, FIELD(ppl.Trang_Thai, 'dang_o', 'dang_gan', 'da_tra', 'da_chuyen', 'da_huy'), ppl.Ma_Phan_Phong DESC
    ");
    $map = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $map[(int)$r['Ma_Dat_Phong']][] = $r;
    }
    return $map;
}

/**
 * List maintenance / out-of-order schedule blocks for a hotel.
 */
function boGetHotelMaintenanceBlocks(PDO $db, int $hotelId, array $filters = []): array
{
    if ($hotelId <= 0 || !boPhysicalRoomTablesExist($db)) {
        return [];
    }
    $where  = ['pbt.Ma_Khach_San = :hid'];
    $params = [':hid' => $hotelId];
    if (!empty($filters['status']) && in_array($filters['status'], ['active', 'completed', 'cancelled'], true)) {
        $where[] = 'pbt.Trang_Thai = :st';
        $params[':st'] = $filters['status'];
    }
    if (!empty($filters['room_id'])) {
        $where[] = 'pbt.Ma_Phong = :pid';
        $params[':pid'] = (int)$filters['room_id'];
    }
    $limit = max(1, min(200, (int)($filters['limit'] ?? 50)));

    $st = $db->prepare("
        SELECT pbt.*,
               p.So_Phong, p.Tang, p.Trang_Thai_Phong,
               lp.Ten_Loai_Phong,
               u.Ho_Ten AS Ten_Nguoi_Tao
        FROM   PHONG_BAO_TRI_LICH pbt
        JOIN   PHONG p ON p.Ma_Phong = pbt.Ma_Phong
        JOIN   LOAI_PHONG lp ON lp.Ma_Loai_Phong = pbt.Ma_Loai_Phong
        LEFT JOIN NGUOIDUNG u ON u.Ma_Nguoi_Dung = pbt.Nguoi_Tao
        WHERE  " . implode(' AND ', $where) . "
        ORDER  BY FIELD(pbt.Trang_Thai, 'active', 'completed', 'cancelled'), pbt.Tu_Ngay DESC, pbt.Ma_Khoa_Bao_Tri DESC
        LIMIT  {$limit}
    ");
    $st->execute($params);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

// ============================================================================
// 3. PHYSICAL ROOM CRUD & STATUS LIFECYCLE
// ============================================================================

/**
 * Create or update a physical room unit (PHONG) with strict RBAC, uniqueness, and occupancy safety.
 */
function boSavePhysicalRoom(PDO $db, int $userId, string $role, array $input): array
{
    boEnsurePhysicalRoomDependencies();
    if (!boPhysicalRoomTablesExist($db)) {
        return ['success' => false, 'http_status' => 503, 'message' => 'Bảng quản lý phòng vật lý chưa được khởi tạo.'];
    }

    $roomId     = (int)($input['ma_phong'] ?? 0);
    $hotelId    = (int)($input['ma_khach_san'] ?? 0);
    $roomTypeId = (int)($input['ma_loai_phong'] ?? 0);
    $soPhong    = trim((string)($input['so_phong'] ?? ''));
    $tang       = trim((string)($input['tang'] ?? ''));
    $khuVuc     = trim((string)($input['khu_vuc'] ?? ''));
    $ghiChu     = trim((string)($input['ghi_chu'] ?? ''));
    $activeFlag = trim((string)($input['trang_thai'] ?? 'active'));
    if (!in_array($activeFlag, ['active', 'inactive'], true)) {
        $activeFlag = 'active';
    }

    if ($roomId > 0 && $hotelId <= 0) {
        $stH = $db->prepare('SELECT Ma_Khach_San FROM PHONG WHERE Ma_Phong = :pid LIMIT 1');
        $stH->execute([':pid' => $roomId]);
        $hotelId = (int)$stH->fetchColumn();
    }

    $scope = boResolvePhysicalRoomActorScope($db, $userId, $role, $hotelId, true);
    if (empty($scope['allowed'])) {
        return ['success' => false, 'http_status' => $scope['http_status'], 'message' => $scope['message']];
    }

    if ($soPhong === '' || mb_strlen($soPhong, 'UTF-8') > 30 || preg_match('/[\r\n\0<>]/', $soPhong)) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Số phòng không hợp lệ (1–30 ký tự, không chứa ký tự đặc biệt).'];
    }
    if (mb_strlen($tang, 'UTF-8') > 20) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Thông tin tầng tối đa 20 ký tự.'];
    }
    if (mb_strlen($khuVuc, 'UTF-8') > 60) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Thông tin khu vực tối đa 60 ký tự.'];
    }
    if (mb_strlen($ghiChu, 'UTF-8') > 255) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Ghi chú phòng tối đa 255 ký tự.'];
    }

    // Verify room type belongs to the same hotel
    $stRt = $db->prepare('SELECT Ma_Loai_Phong, Ten_Loai_Phong, COALESCE(So_Luong_Phong, 0) AS So_Luong_Phong FROM LOAI_PHONG WHERE Ma_Loai_Phong = :rid AND Ma_Khach_San = :hid LIMIT 1');
    $stRt->execute([':rid' => $roomTypeId, ':hid' => $hotelId]);
    $rtRow = $stRt->fetch(PDO::FETCH_ASSOC);
    if (!$rtRow) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Loại phòng được chọn không tồn tại hoặc không thuộc khách sạn này.'];
    }

    // Check unique (Ma_Khach_San, So_Phong)
    $stDup = $db->prepare("
        SELECT Ma_Phong
        FROM   PHONG
        WHERE  Ma_Khach_San = :hid
          AND  LOWER(TRIM(So_Phong)) = LOWER(TRIM(:sp))
          AND  (:pid = 0 OR Ma_Phong <> :pid2)
        LIMIT  1
    ");
    $stDup->execute([':hid' => $hotelId, ':sp' => $soPhong, ':pid' => $roomId, ':pid2' => $roomId]);
    if ($stDup->fetchColumn()) {
        return [
            'success'     => false,
            'http_status' => 409,
            'message'     => 'Số phòng "' . $soPhong . '" đã tồn tại trong khách sạn này. Mỗi phòng vật lý phải có số phòng duy nhất.',
        ];
    }

    if ($roomId > 0) {
        $stCur = $db->prepare('SELECT * FROM PHONG WHERE Ma_Phong = :pid AND Ma_Khach_San = :hid LIMIT 1');
        $stCur->execute([':pid' => $roomId, ':hid' => $hotelId]);
        $existing = $stCur->fetch(PDO::FETCH_ASSOC);
        if (!$existing) {
            return ['success' => false, 'http_status' => 404, 'message' => 'Không tìm thấy phòng vật lý cần cập nhật trong khách sạn này.'];
        }

        $changingType = ((int)$existing['Ma_Loai_Phong'] !== $roomTypeId);
        $deactivating = ($activeFlag === 'inactive' && (string)$existing['Trang_Thai'] === 'active');

        if ($changingType || $deactivating) {
            if ((string)$existing['Trang_Thai_Phong'] === 'OCCUPIED') {
                return [
                    'success'     => false,
                    'http_status' => 409,
                    'message'     => 'Phòng ' . $existing['So_Phong'] . ' đang có khách lưu trú. Vui lòng chuyển phòng hoặc trả phòng trước khi đổi loại phòng/ngưng hoạt động.',
                ];
            }
            $stActPpl = $db->prepare("SELECT COUNT(*) FROM PHAN_PHONG_LUUTRU WHERE Ma_Phong = :pid AND Trang_Thai IN ('dang_gan','dang_o')");
            $stActPpl->execute([':pid' => $roomId]);
            if ((int)$stActPpl->fetchColumn() > 0) {
                return [
                    'success'     => false,
                    'http_status' => 409,
                    'message'     => 'Phòng đang có lượt phân phòng hoạt động, không thể đổi loại phòng hoặc vô hiệu hóa.',
                ];
            }
            $stActM = $db->prepare("SELECT COUNT(*) FROM PHONG_BAO_TRI_LICH WHERE Ma_Phong = :pid AND Trang_Thai = 'active' AND Den_Ngay >= CURDATE()");
            $stActM->execute([':pid' => $roomId]);
            if ((int)$stActM->fetchColumn() > 0) {
                return [
                    'success'     => false,
                    'http_status' => 409,
                    'message'     => 'Phòng đang có lịch bảo trì hiệu lực. Vui lòng hoàn tất hoặc hủy lịch bảo trì trước.',
                ];
            }
        }

        $upd = $db->prepare("
            UPDATE PHONG
            SET Ma_Loai_Phong = :rid,
                So_Phong      = :sp,
                Tang          = :tang,
                Khu_Vuc       = :kv,
                Ghi_Chu       = :note,
                Trang_Thai    = :act,
                Ngay_Cap_Nhat = NOW()
            WHERE Ma_Phong = :pid AND Ma_Khach_San = :hid
        ");
        $upd->execute([
            ':rid'  => $roomTypeId,
            ':sp'   => $soPhong,
            ':tang' => $tang !== '' ? $tang : null,
            ':kv'   => $khuVuc !== '' ? $khuVuc : null,
            ':note' => $ghiChu !== '' ? $ghiChu : null,
            ':act'  => $activeFlag,
            ':pid'  => $roomId,
            ':hid'  => $hotelId,
        ]);

        boAuditPhysicalRoomEvent(
            $db,
            'physical_room_updated',
            $userId,
            $role,
            'Updated physical room #' . $roomId . ' (' . $soPhong . ') in hotel #' . $hotelId . ', room_type #' . $roomTypeId . ', active=' . $activeFlag
        );
        if (!$db->inTransaction() && function_exists('boInvalidateAiCache')) {
            boInvalidateAiCache('catalog');
        }

        $softWarning = '';
        $stCntRt = $db->prepare("SELECT COUNT(*) FROM PHONG WHERE Ma_Khach_San = :hid AND Ma_Loai_Phong = :rid AND Trang_Thai = 'active'");
        $stCntRt->execute([':hid' => $hotelId, ':rid' => $roomTypeId]);
        $activeRtPhys = (int)$stCntRt->fetchColumn();
        $cfgRtQty     = (int)($rtRow['So_Luong_Phong'] ?? 0);
        if ($activeFlag === 'active' && $activeRtPhys > $cfgRtQty) {
            $softWarning = ' Lưu ý: Số phòng vật lý hoạt động của hạng "' . $rtRow['Ten_Loai_Phong'] . '" (' . $activeRtPhys . ') đang vượt quá So_Luong_Phong (' . $cfgRtQty . ').';
        }

        return [
            'success'      => true,
            'http_status'  => 200,
            'room_id'      => $roomId,
            'soft_warning' => trim($softWarning),
            'message'      => 'Đã cập nhật thông tin phòng vật lý ' . $soPhong . '.' . $softWarning,
        ];
    }

    // Create new physical room (default AVAILABLE)
    $initStatus = 'AVAILABLE';
    if (!empty($input['trang_thai_phong'])) {
        $cand = boNormalizePhysicalRoomStatus((string)$input['trang_thai_phong']);
        if (in_array($cand, ['AVAILABLE', 'CLEANING'], true)) {
            $initStatus = $cand;
        }
    }

    $ins = $db->prepare("
        INSERT INTO PHONG (
            Ma_Khach_San, Ma_Loai_Phong, So_Phong, Tang, Khu_Vuc, Trang_Thai_Phong, Ghi_Chu, Trang_Thai
        ) VALUES (
            :hid, :rid, :sp, :tang, :kv, :st, :note, :act
        )
    ");
    $ins->execute([
        ':hid'  => $hotelId,
        ':rid'  => $roomTypeId,
        ':sp'   => $soPhong,
        ':tang' => $tang !== '' ? $tang : null,
        ':kv'   => $khuVuc !== '' ? $khuVuc : null,
        ':st'   => $initStatus,
        ':note' => $ghiChu !== '' ? $ghiChu : null,
        ':act'  => $activeFlag,
    ]);
    $newId = (int)$db->lastInsertId();

    boAuditPhysicalRoomEvent(
        $db,
        'physical_room_created',
        $userId,
        $role,
        'Created physical room #' . $newId . ' (' . $soPhong . ') in hotel #' . $hotelId . ', room_type #' . $roomTypeId
    );
    if (!$db->inTransaction() && function_exists('boInvalidateAiCache')) {
        boInvalidateAiCache('catalog');
    }

    $softWarning = '';
    $stCntRt = $db->prepare("SELECT COUNT(*) FROM PHONG WHERE Ma_Khach_San = :hid AND Ma_Loai_Phong = :rid AND Trang_Thai = 'active'");
    $stCntRt->execute([':hid' => $hotelId, ':rid' => $roomTypeId]);
    $activeRtPhys = (int)$stCntRt->fetchColumn();
    $cfgRtQty     = (int)($rtRow['So_Luong_Phong'] ?? 0);
    if ($activeFlag === 'active' && $activeRtPhys > $cfgRtQty) {
        $softWarning = ' Lưu ý: Số phòng vật lý hoạt động của hạng "' . $rtRow['Ten_Loai_Phong'] . '" (' . $activeRtPhys . ') đang vượt quá So_Luong_Phong (' . $cfgRtQty . ').';
    }

    return [
        'success'      => true,
        'http_status'  => 200,
        'room_id'      => $newId,
        'soft_warning' => trim($softWarning),
        'message'      => 'Đã thêm phòng vật lý ' . $soPhong . ' thuộc loại phòng ' . $rtRow['Ten_Loai_Phong'] . '.' . $softWarning,
    ];
}

/**
 * Safely delete (if unused) or soft-deactivate (if historical assignments exist) a physical room.
 */
function boDeleteOrDeactivatePhysicalRoom(PDO $db, int $userId, string $role, int $roomId): array
{
    boEnsurePhysicalRoomDependencies();
    if (!boPhysicalRoomTablesExist($db) || $roomId <= 0) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Mã phòng vật lý không hợp lệ.'];
    }

    $st = $db->prepare('SELECT * FROM PHONG WHERE Ma_Phong = :pid LIMIT 1');
    $st->execute([':pid' => $roomId]);
    $room = $st->fetch(PDO::FETCH_ASSOC);
    if (!$room) {
        return ['success' => false, 'http_status' => 404, 'message' => 'Không tìm thấy phòng vật lý.'];
    }

    $scope = boResolvePhysicalRoomActorScope($db, $userId, $role, (int)$room['Ma_Khach_San'], true);
    if (empty($scope['allowed'])) {
        return ['success' => false, 'http_status' => $scope['http_status'], 'message' => $scope['message']];
    }

    if ((string)$room['Trang_Thai_Phong'] === 'OCCUPIED') {
        return ['success' => false, 'http_status' => 409, 'message' => 'Không thể xóa/ngưng phòng ' . $room['So_Phong'] . ' khi đang có khách lưu trú.'];
    }

    $stActPpl = $db->prepare("SELECT COUNT(*) FROM PHAN_PHONG_LUUTRU WHERE Ma_Phong = :pid AND Trang_Thai IN ('dang_gan','dang_o')");
    $stActPpl->execute([':pid' => $roomId]);
    if ((int)$stActPpl->fetchColumn() > 0) {
        return ['success' => false, 'http_status' => 409, 'message' => 'Phòng đang có lượt phân phòng hoạt động.'];
    }

    $stActM = $db->prepare("SELECT COUNT(*) FROM PHONG_BAO_TRI_LICH WHERE Ma_Phong = :pid AND Trang_Thai = 'active' AND Den_Ngay >= CURDATE()");
    $stActM->execute([':pid' => $roomId]);
    if ((int)$stActM->fetchColumn() > 0) {
        return ['success' => false, 'http_status' => 409, 'message' => 'Phòng đang có lịch bảo trì hiệu lực. Vui lòng đóng lịch bảo trì trước.'];
    }

    $stHist = $db->prepare('SELECT COUNT(*) FROM PHAN_PHONG_LUUTRU WHERE Ma_Phong = :pid OR Ma_Phong_Truoc = :pid2');
    $stHist->execute([':pid' => $roomId, ':pid2' => $roomId]);
    $hasHistory = ((int)$stHist->fetchColumn() > 0);

    if ($hasHistory) {
        $db->prepare("UPDATE PHONG SET Trang_Thai = 'inactive', Ngay_Cap_Nhat = NOW() WHERE Ma_Phong = :pid")
           ->execute([':pid' => $roomId]);
        boAuditPhysicalRoomEvent($db, 'physical_room_deactivated', $userId, $role, 'Soft-deactivated physical room #' . $roomId . ' (' . $room['So_Phong'] . ') preserving stay history');
        if (!$db->inTransaction() && function_exists('boInvalidateAiCache')) {
            boInvalidateAiCache('catalog');
        }
        return [
            'success'     => true,
            'http_status' => 200,
            'mode'        => 'deactivated',
            'message'     => 'Phòng ' . $room['So_Phong'] . ' đã có lịch sử lưu trú nên được chuyển sang trạng thái Ngưng hoạt động để bảo toàn dữ liệu đối soát.',
        ];
    }

    $db->prepare('DELETE FROM PHONG WHERE Ma_Phong = :pid')->execute([':pid' => $roomId]);
    boAuditPhysicalRoomEvent($db, 'physical_room_deleted', $userId, $role, 'Deleted unused physical room #' . $roomId . ' (' . $room['So_Phong'] . ')');
    if (!$db->inTransaction() && function_exists('boInvalidateAiCache')) {
        boInvalidateAiCache('catalog');
    }
    return [
        'success'     => true,
        'http_status' => 200,
        'mode'        => 'deleted',
        'message'     => 'Đã xóa phòng vật lý ' . $room['So_Phong'] . '.',
    ];
}

/**
 * Transition a physical room's housekeeping/operational status following the strict state machine.
 */
function boTransitionPhysicalRoomStatus(
    PDO $db,
    int $userId,
    string $role,
    int $roomId,
    string $targetStatus,
    string $note = ''
): array {
    boEnsurePhysicalRoomDependencies();
    if (!boPhysicalRoomTablesExist($db) || $roomId <= 0) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Mã phòng vật lý không hợp lệ.'];
    }

    $normTarget = boNormalizePhysicalRoomStatus($targetStatus);
    if ($normTarget === null) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Trạng thái phòng đích không hợp lệ.'];
    }
    if ($normTarget === 'OCCUPIED') {
        return ['success' => false, 'http_status' => 400, 'message' => 'Trạng thái Đang có khách (OCCUPIED) chỉ được gán tự động qua luồng Check-in hoặc Chuyển phòng.'];
    }
    if (in_array($normTarget, ['MAINTENANCE', 'OUT_OF_ORDER'], true)) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Để chuyển phòng sang Bảo trì / Ngưng sử dụng đồng bộ tồn kho PHONG_TON, vui lòng tạo Lịch bảo trì theo khoảng ngày.'];
    }

    $tx = boBeginNestedSafeTx($db, 'bo_pr_status');
    try {
        $st = $db->prepare('SELECT * FROM PHONG WHERE Ma_Phong = :pid LIMIT 1 FOR UPDATE');
        $st->execute([':pid' => $roomId]);
        $room = $st->fetch(PDO::FETCH_ASSOC);
        if (!$room) {
            $tx['rollback']();
            return ['success' => false, 'http_status' => 404, 'message' => 'Không tìm thấy phòng vật lý.'];
        }

        $scope = boResolvePhysicalRoomActorScope($db, $userId, $role, (int)$room['Ma_Khach_San'], true);
        if (empty($scope['allowed'])) {
            $tx['rollback']();
            return ['success' => false, 'http_status' => $scope['http_status'], 'message' => $scope['message']];
        }

        $curStatus = (string)$room['Trang_Thai_Phong'];
        if ($curStatus === $normTarget) {
            $tx['rollback']();
            $meta = boGetPhysicalRoomStatusMeta($normTarget);
            return ['success' => true, 'http_status' => 200, 'room_id' => $roomId, 'status' => $normTarget, 'message' => 'Phòng ' . $room['So_Phong'] . ' đã ở trạng thái ' . $meta['label'] . '.'];
        }

        if (!boCanTransitionPhysicalRoomStatus($curStatus, $normTarget)) {
            $tx['rollback']();
            return ['success' => false, 'http_status' => 409, 'message' => 'Không thể chuyển phòng ' . $room['So_Phong'] . ' từ trạng thái ' . $curStatus . ' sang ' . $normTarget . '.'];
        }

        if ($curStatus === 'OCCUPIED') {
            $stAct = $db->prepare("SELECT COUNT(*) FROM PHAN_PHONG_LUUTRU WHERE Ma_Phong = :pid AND Trang_Thai = 'dang_o'");
            $stAct->execute([':pid' => $roomId]);
            if ((int)$stAct->fetchColumn() > 0) {
                $tx['rollback']();
                return ['success' => false, 'http_status' => 409, 'message' => 'Phòng ' . $room['So_Phong'] . ' đang gắn với đơn lưu trú hiện hành. Vui lòng thao tác Trả phòng hoặc Chuyển phòng tại màn hình Lễ tân.'];
            }
        }

        if (in_array($curStatus, ['MAINTENANCE', 'OUT_OF_ORDER'], true) && $normTarget === 'AVAILABLE') {
            $stBlk = $db->prepare("
                SELECT COUNT(*)
                FROM   PHONG_BAO_TRI_LICH
                WHERE  Ma_Phong = :pid
                  AND  Trang_Thai = 'active'
                  AND  CURDATE() BETWEEN Tu_Ngay AND Den_Ngay
            ");
            $stBlk->execute([':pid' => $roomId]);
            if ((int)$stBlk->fetchColumn() > 0) {
                $tx['rollback']();
                return [
                    'success'     => false,
                    'http_status' => 409,
                    'message'     => 'Phòng ' . $room['So_Phong'] . ' đang có lịch bảo trì hiệu lực hôm nay. Vui lòng bấm Hoàn tất / Hủy lịch bảo trì để tự động hoàn trả tồn kho PHONG_TON.',
                ];
            }
        }

        $noteClean = trim($note);
        if ($noteClean !== '') {
            $upd = $db->prepare('UPDATE PHONG SET Trang_Thai_Phong = :st, Ghi_Chu = :note, Ngay_Cap_Nhat = NOW() WHERE Ma_Phong = :pid');
            $upd->execute([':st' => $normTarget, ':note' => mb_substr($noteClean, 0, 255, 'UTF-8'), ':pid' => $roomId]);
        } else {
            $upd = $db->prepare('UPDATE PHONG SET Trang_Thai_Phong = :st, Ngay_Cap_Nhat = NOW() WHERE Ma_Phong = :pid');
            $upd->execute([':st' => $normTarget, ':pid' => $roomId]);
        }

        $tx['commit']();

        boAuditPhysicalRoomEvent(
            $db,
            'physical_room_status_changed',
            $userId,
            $role,
            'Room #' . $roomId . ' (' . $room['So_Phong'] . ') status ' . $curStatus . ' -> ' . $normTarget . ($noteClean !== '' ? ' | ' . $noteClean : '')
        );
        if (!$db->inTransaction() && function_exists('boInvalidateAiCache')) {
            boInvalidateAiCache('catalog');
        }

        $toMeta = boGetPhysicalRoomStatusMeta($normTarget);
        return [
            'success'     => true,
            'http_status' => 200,
            'room_id'     => $roomId,
            'from_status' => $curStatus,
            'status'      => $normTarget,
            'message'     => 'Đã chuyển trạng thái phòng ' . $room['So_Phong'] . ' sang ' . $toMeta['label'] . '.',
        ];
    } catch (Throwable $e) {
        $tx['rollback']();
        error_log('[BC173][PhysicalRooms] boTransitionPhysicalRoomStatus error: ' . $e->getMessage());
        return ['success' => false, 'http_status' => 500, 'message' => 'Không thể cập nhật trạng thái phòng vật lý.'];
    }
}

/**
 * Convenience helper: mark a CLEANING room ready for guests (CLEANING -> AVAILABLE).
 */
function boMarkPhysicalRoomHousekeepingReady(
    PDO $db,
    int $userId,
    string $role,
    int $roomId,
    string $note = ''
): array {
    return boTransitionPhysicalRoomStatus($db, $userId, $role, $roomId, 'AVAILABLE', $note);
}

// ============================================================================
// 4. FRONT-DESK PRE-ASSIGN, CHECK-IN, MID-STAY TRANSFER & CHECK-OUT
// ============================================================================

/**
 * [BC178 PMS-BUG-02 + PMS-BUG-03] Pre-assign physical room(s) (PHAN_PHONG_LUUTRU.Trang_Thai = 'dang_gan')
 * for a confirmed booking BEFORE check-in, enforcing strict date-interval overlap, Late Checkout #96
 * same-day turnover, and PHONG_BAO_TRI_LICH maintenance guards.
 *
 * Does NOT transition PHONG.Trang_Thai_Phong to OCCUPIED until actual check-in.
 *
 * @param array $assignmentsByDppId Map [Ma_Dat_Phong_Phong => int|int[]]
 */
function boPreAssignPhysicalRoomsForBooking(
    PDO $db,
    int $bookingId,
    array $assignmentsByDppId,
    int $actorId,
    string $actorRole = '',
    string $note = '',
    bool $replaceExisting = false
): array {
    boEnsurePhysicalRoomDependencies();
    if (!boPhysicalRoomTablesExist($db)) {
        return ['success' => false, 'http_status' => 503, 'message' => 'Bảng quản lý phòng vật lý chưa được khởi tạo.'];
    }
    if ($bookingId <= 0 || $actorId <= 0) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Thông tin đơn đặt phòng hoặc tài khoản không hợp lệ.'];
    }

    $resolvedRole = boResolvePhysicalRoomActorRole($db, $actorId, $actorRole);
    $noteClean    = mb_substr(trim($note), 0, 200, 'UTF-8');

    $tx = boBeginNestedSafeTx($db, 'bo_pr_preassign');
    try {
        $stBk = $db->prepare('SELECT * FROM DATPHONG WHERE Ma_Dat_Phong = :bid LIMIT 1 FOR UPDATE');
        $stBk->execute([':bid' => $bookingId]);
        $booking = $stBk->fetch(PDO::FETCH_ASSOC);
        if (!$booking) {
            $tx['rollback']();
            return ['success' => false, 'http_status' => 404, 'message' => 'Không tìm thấy đơn đặt phòng.'];
        }

        $hotelId = (int)$booking['Ma_Khach_San'];
        $scope = boResolvePhysicalRoomActorScope($db, $actorId, $resolvedRole, $hotelId, true);
        if (empty($scope['allowed'])) {
            $tx['rollback']();
            return ['success' => false, 'http_status' => $scope['http_status'], 'message' => $scope['message']];
        }

        if ((string)$booking['Trang_Thai_Dat_Phong'] !== 'da_xac_nhan') {
            $tx['rollback']();
            return ['success' => false, 'http_status' => 409, 'message' => 'Chỉ có thể phân phòng trước (gán phòng dự kiến) cho đơn ở trạng thái Đã xác nhận.'];
        }

        // Load room lines ordered deterministically
        $stLines = $db->prepare("
            SELECT dpp.Ma_Dat_Phong_Phong, dpp.Ma_Loai_Phong, dpp.So_Luong_Phong, lp.Ten_Loai_Phong
            FROM   DATPHONG_PHONG dpp
            JOIN   LOAI_PHONG lp ON lp.Ma_Loai_Phong = dpp.Ma_Loai_Phong
            WHERE  dpp.Ma_Dat_Phong = :bid
            ORDER  BY dpp.Ma_Loai_Phong ASC, dpp.Ma_Dat_Phong_Phong ASC
        ");
        $stLines->execute([':bid' => $bookingId]);
        $linesByDpp = [];
        foreach ($stLines->fetchAll(PDO::FETCH_ASSOC) as $ln) {
            $linesByDpp[(int)$ln['Ma_Dat_Phong_Phong']] = $ln;
        }
        if (empty($linesByDpp)) {
            $tx['rollback']();
            return ['success' => false, 'http_status' => 409, 'message' => 'Đơn đặt phòng thiếu chi tiết hạng phòng.'];
        }

        // Load existing active assignments (dang_gan / dang_o) for this booking
        $stEx = $db->prepare("
            SELECT Ma_Phan_Phong, Ma_Dat_Phong_Phong, Ma_Phong, Trang_Thai
            FROM   PHAN_PHONG_LUUTRU
            WHERE  Ma_Dat_Phong = :bid
              AND  Trang_Thai IN ('dang_gan', 'dang_o')
            FOR UPDATE
        ");
        $stEx->execute([':bid' => $bookingId]);
        $existingRows = $stEx->fetchAll(PDO::FETCH_ASSOC);
        $existingPreByKey  = []; // "dppId:roomId" => Ma_Phan_Phong
        $existingPreCount  = []; // dppId => int
        $existingStayCount = []; // dppId => int
        $existingStayRoomIds = [];
        foreach ($existingRows as $er) {
            $dId = (int)$er['Ma_Dat_Phong_Phong'];
            $pId = (int)$er['Ma_Phong'];
            if ((string)$er['Trang_Thai'] === 'dang_gan') {
                $existingPreByKey[$dId . ':' . $pId] = (int)$er['Ma_Phan_Phong'];
                $existingPreCount[$dId] = ($existingPreCount[$dId] ?? 0) + 1;
            } else {
                $existingStayCount[$dId] = ($existingStayCount[$dId] ?? 0) + 1;
                $existingStayRoomIds[$pId] = true;
            }
        }

        // Normalize requested rooms
        $normalizedPlan = [];
        $seenRoomIds    = [];
        $perLineSubmitted = [];
        foreach ($assignmentsByDppId as $rawDppId => $rawRooms) {
            $dppId = (int)$rawDppId;
            if ($dppId <= 0 || !isset($linesByDpp[$dppId])) {
                continue;
            }
            $roomList = is_array($rawRooms) ? $rawRooms : [$rawRooms];
            $perLineSubmitted[$dppId] = [];
            foreach ($roomList as $rawPid) {
                $pid = (int)$rawPid;
                if ($pid <= 0) {
                    continue;
                }
                if (isset($seenRoomIds[$pid]) || isset($existingStayRoomIds[$pid])) {
                    $tx['rollback']();
                    return ['success' => false, 'http_status' => 400, 'message' => 'Không thể gán trùng một số phòng vật lý cho hai suất phòng trong cùng đơn.'];
                }
                $seenRoomIds[$pid] = true;
                $perLineSubmitted[$dppId][] = $pid;
                $normalizedPlan[] = [
                    'dpp_id'       => $dppId,
                    'room_type_id' => (int)$linesByDpp[$dppId]['Ma_Loai_Phong'],
                    'room_id'      => $pid,
                ];
            }

            $expectedQty = max(1, (int)$linesByDpp[$dppId]['So_Luong_Phong']);
            $newCountOnLine = 0;
            foreach ($perLineSubmitted[$dppId] as $pidChk) {
                if (!isset($existingPreByKey[$dppId . ':' . $pidChk])) {
                    $newCountOnLine++;
                }
            }
            $projectedTotal = $replaceExisting
                ? (($existingStayCount[$dppId] ?? 0) + count($perLineSubmitted[$dppId]))
                : (($existingStayCount[$dppId] ?? 0) + ($existingPreCount[$dppId] ?? 0) + $newCountOnLine);
            if ($projectedTotal > $expectedQty) {
                $tx['rollback']();
                return ['success' => false, 'http_status' => 400, 'message' => 'Tổng số phòng gán trước cho "' . $linesByDpp[$dppId]['Ten_Loai_Phong'] . '" vượt quá số lượng phòng đã đặt (' . $expectedQty . ').'];
            }
        }

        if (empty($normalizedPlan)) {
            $tx['rollback']();
            return ['success' => false, 'http_status' => 400, 'message' => 'Vui lòng chọn ít nhất một phòng vật lý để phân phòng trước.'];
        }

        // Deterministic lock order: ORDER BY Ma_Phong ASC FOR UPDATE
        $roomIdsSorted = array_keys($seenRoomIds);
        sort($roomIdsSorted, SORT_NUMERIC);
        $phList = implode(',', array_fill(0, count($roomIdsSorted), '?'));
        $stLockP = $db->prepare("SELECT * FROM PHONG WHERE Ma_Phong IN ({$phList}) ORDER BY Ma_Phong ASC FOR UPDATE");
        $stLockP->execute($roomIdsSorted);
        $lockedRoomsById = [];
        foreach ($stLockP->fetchAll(PDO::FETCH_ASSOC) as $pRow) {
            $lockedRoomsById[(int)$pRow['Ma_Phong']] = $pRow;
        }

        $ciDate    = substr((string)$booking['Ngay_Nhan_Phong'], 0, 10);
        $coDate    = substr((string)$booking['Ngay_Tra_Phong'], 0, 10);
        $hasLateCo = boBookingHasLateCheckoutPrivilege($db, $bookingId);
        $coBound   = $hasLateCo ? date('Y-m-d', strtotime($coDate . ' +1 day')) : $coDate;
        if ($coBound <= $ciDate) {
            $coBound = date('Y-m-d', strtotime($ciDate . ' +1 day'));
        }
        $todayYmd = date('Y-m-d');

        $roomLabels = [];
        foreach ($normalizedPlan as $item) {
            $pid = $item['room_id'];
            if (!isset($lockedRoomsById[$pid])) {
                $tx['rollback']();
                return ['success' => false, 'http_status' => 404, 'message' => 'Không tìm thấy phòng vật lý #' . $pid . '.'];
            }
            $pRow = $lockedRoomsById[$pid];
            if ((int)$pRow['Ma_Khach_San'] !== $hotelId) {
                $tx['rollback']();
                return ['success' => false, 'http_status' => 403, 'message' => 'Phòng ' . $pRow['So_Phong'] . ' không thuộc khách sạn của đơn đặt phòng này.'];
            }
            if ((int)$pRow['Ma_Loai_Phong'] !== $item['room_type_id']) {
                $tx['rollback']();
                return ['success' => false, 'http_status' => 400, 'message' => 'Phòng ' . $pRow['So_Phong'] . ' không đúng loại phòng đã đặt.'];
            }
            if ((string)$pRow['Trang_Thai'] !== 'active') {
                $tx['rollback']();
                return ['success' => false, 'http_status' => 409, 'message' => 'Phòng ' . $pRow['So_Phong'] . ' đang ở trạng thái ngưng hoạt động.'];
            }
            if ((string)$pRow['Trang_Thai_Phong'] === 'OUT_OF_ORDER') {
                $tx['rollback']();
                return ['success' => false, 'http_status' => 409, 'message' => 'Phòng ' . $pRow['So_Phong'] . ' đang ngưng sử dụng (OUT_OF_ORDER), không thể phân phòng trước.'];
            }
            if ($ciDate <= $todayYmd && (string)$pRow['Trang_Thai_Phong'] === 'MAINTENANCE') {
                $tx['rollback']();
                return ['success' => false, 'http_status' => 409, 'message' => 'Phòng ' . $pRow['So_Phong'] . ' đang bảo trì hôm nay, không thể phân phòng.'];
            }

            // Strict date-interval overlap + Late Checkout #96 conflict check (PMS-BUG-03)
            $conflict = boFindPhysicalRoomAssignmentConflict($db, $pid, $ciDate, $coDate, $hasLateCo, $bookingId);
            if ($conflict !== null) {
                $tx['rollback']();
                $extraLc = !empty($conflict['same_day_turnover']) ? ' (xung đột quay vòng Trả phòng muộn 15:00 #96)' : '';
                return [
                    'success'     => false,
                    'http_status' => 409,
                    'reason'      => !empty($conflict['same_day_turnover']) ? 'late_checkout_turnover_conflict' : 'date_overlap_conflict',
                    'message'     => 'Phòng ' . $pRow['So_Phong'] . ' bị trùng lịch với đơn ' . $conflict['booking_code']
                        . ' (' . date('d/m/Y', strtotime((string)$conflict['checkin'])) . ' → ' . date('d/m/Y', strtotime((string)$conflict['checkout'])) . ')' . $extraLc . '.',
                ];
            }

            // Maintenance block overlap check
            $stMaint = $db->prepare("
                SELECT Tu_Ngay, Den_Ngay, Loai_Khoa
                FROM   PHONG_BAO_TRI_LICH
                WHERE  Ma_Phong = :pid
                  AND  Trang_Thai = 'active'
                  AND  Tu_Ngay < :co_bound
                  AND  Den_Ngay >= :ci
                LIMIT  1
            ");
            $stMaint->execute([':pid' => $pid, ':co_bound' => $coBound, ':ci' => $ciDate]);
            $mRow = $stMaint->fetch(PDO::FETCH_ASSOC);
            if ($mRow) {
                $tx['rollback']();
                return [
                    'success'     => false,
                    'http_status' => 409,
                    'reason'      => 'maintenance_conflict',
                    'message'     => 'Phòng ' . $pRow['So_Phong'] . ' có lịch bảo trì từ ' . date('d/m/Y', strtotime((string)$mRow['Tu_Ngay'])) . ' đến ' . date('d/m/Y', strtotime((string)$mRow['Den_Ngay'])) . '.',
                ];
            }

            $roomLabels[] = (string)$pRow['So_Phong'];
        }

        // If replaceExisting, cancel old dang_gan rows on submitted lines that are not kept
        if ($replaceExisting) {
            $keepKeys = [];
            foreach ($normalizedPlan as $item) {
                $keepKeys[$item['dpp_id'] . ':' . $item['room_id']] = true;
            }
            $stCancelOld = $db->prepare("
                UPDATE PHAN_PHONG_LUUTRU
                SET Trang_Thai = 'da_huy', Thoi_Gian_Tra = NOW(), Ly_Do_Chuyen = 'Thay đổi phân phòng trước Check-in'
                WHERE Ma_Phan_Phong = :id AND Trang_Thai = 'dang_gan'
            ");
            foreach ($existingRows as $er) {
                $dId = (int)$er['Ma_Dat_Phong_Phong'];
                $pId = (int)$er['Ma_Phong'];
                if ((string)$er['Trang_Thai'] === 'dang_gan' && isset($perLineSubmitted[$dId]) && !isset($keepKeys[$dId . ':' . $pId])) {
                    $stCancelOld->execute([':id' => (int)$er['Ma_Phan_Phong']]);
                }
            }
        }

        $stInsPre = $db->prepare("
            INSERT INTO PHAN_PHONG_LUUTRU (
                Ma_Dat_Phong, Ma_Dat_Phong_Phong, Ma_Phong, Ma_Phong_Truoc,
                Trang_Thai, Thoi_Gian_Nhan, Nguoi_Thuc_Hien
            ) VALUES (
                :bid, :dpp_id, :pid, NULL, 'dang_gan', NOW(), :uid
            )
        ");

        $preAssignedDetails = [];
        foreach ($normalizedPlan as $item) {
            $key = $item['dpp_id'] . ':' . $item['room_id'];
            if (isset($existingPreByKey[$key])) {
                $assignId = $existingPreByKey[$key];
            } else {
                $stInsPre->execute([
                    ':bid'    => $bookingId,
                    ':dpp_id' => $item['dpp_id'],
                    ':pid'    => $item['room_id'],
                    ':uid'    => $actorId,
                ]);
                $assignId = (int)$db->lastInsertId();
            }
            $preAssignedDetails[] = [
                'ma_phan_phong'      => $assignId,
                'ma_dat_phong_phong' => $item['dpp_id'],
                'ma_phong'           => $item['room_id'],
                'so_phong'           => (string)$lockedRoomsById[$item['room_id']]['So_Phong'],
                'trang_thai'         => 'dang_gan',
            ];
        }

        $roomNosText = implode(', ', $roomLabels);
        $logNote = $noteClean !== ''
            ? ('Phân phòng trước Check-in: ' . $noteClean)
            : 'Lễ tân phân phòng trước (Đã phân trước) cho đơn đã xác nhận';
        boRecordPhysicalRoomStayLog($db, $bookingId, $hotelId, 'pre_assign', $roomNosText, $logNote, $actorId);

        $tx['commit']();

        boAuditPhysicalRoomEvent(
            $db,
            'physical_room_preassigned',
            $actorId,
            $resolvedRole,
            'Booking #' . $bookingId . ' pre-assigned rooms [' . $roomNosText . '] (status=dang_gan)'
        );

        return [
            'success'           => true,
            'http_status'       => 200,
            'assigned_rooms'    => $preAssignedDetails,
            'room_numbers_text' => $roomNosText,
            'message'           => 'Đã phân phòng trước (dự kiến) cho đơn ' . (string)$booking['Ma_Don_Dat_Phong'] . ': ' . $roomNosText . '.',
        ];
    } catch (Throwable $e) {
        $tx['rollback']();
        error_log('[BC178][PhysicalRooms] boPreAssignPhysicalRoomsForBooking error: ' . $e->getMessage());
        return ['success' => false, 'http_status' => 500, 'message' => 'Lỗi hệ thống khi phân phòng trước Check-in.'];
    }
}

/**
 * [BC178 PMS-BUG-05] Release any pre-assigned (dang_gan) physical room rows to 'da_huy'
 * when a booking is cancelled, rejected, marked No-Show, or hold-expired.
 */
function boReleasePreAssignedPhysicalRoomsOnCancel(
    PDO $db,
    int $bookingId,
    int $actorId,
    string $actorRole,
    string $reason = 'Hủy đơn đặt phòng'
): int {
    if ($bookingId <= 0 || !boPhysicalRoomTablesExist($db)) {
        return 0;
    }
    try {
        $st = $db->prepare("
            SELECT ppl.Ma_Phan_Phong, ppl.Ma_Phong, p.So_Phong, p.Ma_Khach_San
            FROM   PHAN_PHONG_LUUTRU ppl
            JOIN   PHONG p ON p.Ma_Phong = ppl.Ma_Phong
            WHERE  ppl.Ma_Dat_Phong = :bid
              AND  ppl.Trang_Thai = 'dang_gan'
            ORDER  BY ppl.Ma_Phong ASC
            FOR UPDATE
        ");
        $st->execute([':bid' => $bookingId]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        if (empty($rows)) {
            return 0;
        }
        $reasonClean = mb_substr(trim($reason) !== '' ? trim($reason) : 'Giải phóng phân phòng trước do hủy đơn', 0, 255, 'UTF-8');
        $stUpd = $db->prepare("
            UPDATE PHAN_PHONG_LUUTRU
            SET Trang_Thai = 'da_huy', Thoi_Gian_Tra = NOW(), Ly_Do_Chuyen = :reason
            WHERE Ma_Phan_Phong = :id AND Trang_Thai = 'dang_gan'
        ");
        $roomNos = [];
        $hotelId = (int)$rows[0]['Ma_Khach_San'];
        foreach ($rows as $r) {
            $stUpd->execute([':reason' => $reasonClean, ':id' => (int)$r['Ma_Phan_Phong']]);
            $roomNos[] = (string)$r['So_Phong'];
        }
        $roomNosText = implode(', ', $roomNos);
        if ($actorId > 0) {
            boRecordPhysicalRoomStayLog($db, $bookingId, $hotelId, 'pre_assign_released', $roomNosText, $reasonClean, $actorId);
        }
        boAuditPhysicalRoomEvent(
            $db,
            'physical_room_preassign_released',
            $actorId,
            $actorRole,
            'Released ' . count($rows) . ' pre-assigned room(s) [' . $roomNosText . '] for booking #' . $bookingId . ' | ' . $reasonClean
        );
        return count($rows);
    } catch (Throwable $e) {
        error_log('[BC178][PhysicalRooms] boReleasePreAssignedPhysicalRoomsOnCancel error: ' . $e->getMessage());
        return 0;
    }
}

/**
 * [BC178 PMS-BUG-04] Lock any actively assigned (dang_gan / dang_o) physical rooms on a booking
 * and assert zero overlapping PHONG_BAO_TRI_LICH or other booking PHAN_PHONG_LUUTRU conflicts
 * across the proposed stay date range [$newCheckin, $newCheckout).
 */
function boAssertAssignedPhysicalRoomsConflictFreeForDates(
    PDO $db,
    int $bookingId,
    string $newCheckin,
    string $newCheckout
): array {
    if ($bookingId <= 0 || !boPhysicalRoomTablesExist($db)) {
        return ['ok' => true, 'checked_rooms' => 0];
    }
    $ci = substr(trim($newCheckin), 0, 10);
    $co = substr(trim($newCheckout), 0, 10);
    if ($ci === '' || $co === '' || $co <= $ci) {
        return ['ok' => true, 'checked_rooms' => 0];
    }

    $stAss = $db->prepare("
        SELECT ppl.Ma_Phan_Phong, ppl.Ma_Phong, ppl.Trang_Thai, p.So_Phong
        FROM   PHAN_PHONG_LUUTRU ppl
        JOIN   PHONG p ON p.Ma_Phong = ppl.Ma_Phong
        WHERE  ppl.Ma_Dat_Phong = :bid
          AND  ppl.Trang_Thai IN ('dang_gan', 'dang_o')
        ORDER  BY ppl.Ma_Phong ASC
        FOR UPDATE
    ");
    $stAss->execute([':bid' => $bookingId]);
    $assigned = $stAss->fetchAll(PDO::FETCH_ASSOC);
    if (empty($assigned)) {
        return ['ok' => true, 'checked_rooms' => 0];
    }

    // Lock PHONG rows in deterministic ascending ID order
    $pids = array_values(array_unique(array_map(static fn($r) => (int)$r['Ma_Phong'], $assigned)));
    sort($pids, SORT_NUMERIC);
    $ph = implode(',', array_fill(0, count($pids), '?'));
    $db->prepare("SELECT Ma_Phong FROM PHONG WHERE Ma_Phong IN ({$ph}) ORDER BY Ma_Phong ASC FOR UPDATE")
       ->execute($pids);

    $hasLateCo = boBookingHasLateCheckoutPrivilege($db, $bookingId);
    $coBound   = $hasLateCo ? date('Y-m-d', strtotime($co . ' +1 day')) : $co;

    $stMaint = $db->prepare("
        SELECT Tu_Ngay, Den_Ngay, Loai_Khoa
        FROM   PHONG_BAO_TRI_LICH
        WHERE  Ma_Phong = :pid
          AND  Trang_Thai = 'active'
          AND  Tu_Ngay < :co_bound
          AND  Den_Ngay >= :ci
        LIMIT  1
    ");

    foreach ($assigned as $a) {
        $pid     = (int)$a['Ma_Phong'];
        $soPhong = (string)$a['So_Phong'];

        $stMaint->execute([':pid' => $pid, ':co_bound' => $coBound, ':ci' => $ci]);
        $mRow = $stMaint->fetch(PDO::FETCH_ASSOC);
        if ($mRow) {
            return [
                'ok'          => false,
                'http_status' => 409,
                'reason'      => 'physical_room_maintenance_conflict',
                'room_id'     => $pid,
                'room_number' => $soPhong,
                'message'     => 'Không thể gia hạn/đổi ngày: phòng vật lý ' . $soPhong . ' đã có lịch bảo trì từ '
                    . date('d/m/Y', strtotime((string)$mRow['Tu_Ngay'])) . ' đến ' . date('d/m/Y', strtotime((string)$mRow['Den_Ngay']))
                    . '. Vui lòng chuyển phòng vật lý trước.',
            ];
        }

        $conflict = boFindPhysicalRoomAssignmentConflict($db, $pid, $ci, $co, $hasLateCo, $bookingId);
        if ($conflict !== null) {
            $extraLc = !empty($conflict['same_day_turnover']) ? ' (xung đột Trả phòng muộn 15:00 #96)' : '';
            return [
                'ok'          => false,
                'http_status' => 409,
                'reason'      => 'physical_room_assignment_conflict',
                'room_id'     => $pid,
                'room_number' => $soPhong,
                'conflict'    => $conflict,
                'message'     => 'Không thể gia hạn/đổi ngày: phòng vật lý ' . $soPhong . ' đã được phân cho đơn '
                    . $conflict['booking_code'] . ' (' . date('d/m/Y', strtotime((string)$conflict['checkin'])) . ' → '
                    . date('d/m/Y', strtotime((string)$conflict['checkout'])) . ')' . $extraLc
                    . '. Vui lòng chuyển phòng hoặc điều chỉnh phân phòng trước.',
            ];
        }
    }

    return ['ok' => true, 'checked_rooms' => count($assigned)];
}

/**
 * [BC178 PMS-BUG-01] Check whether a booking's hotel has active physical rooms configured for its room types,
 * and whether the booking already has complete pre-assigned (dang_gan) rooms ready to be promoted on Check-in.
 */
function boInspectBookingPhysicalCheckInReadiness(PDO $db, int $bookingId): array
{
    $empty = [
        'has_physical_inventory' => false,
        'required_physical_qty'  => 0,
        'pre_assigned_count'     => 0,
        'in_house_count'         => 0,
        'is_fully_pre_assigned'  => false,
        'pre_assigned_numbers'   => [],
    ];
    if ($bookingId <= 0 || !boPhysicalRoomTablesExist($db)) {
        return $empty;
    }

    $stDp = $db->prepare('SELECT Ma_Khach_San FROM DATPHONG WHERE Ma_Dat_Phong = :bid LIMIT 1');
    $stDp->execute([':bid' => $bookingId]);
    $hotelId = (int)$stDp->fetchColumn();
    if ($hotelId <= 0) {
        return $empty;
    }

    $cfgCounts = boGetHotelPhysicalRoomCountByRoomType($db, $hotelId);
    if (empty($cfgCounts)) {
        return $empty;
    }

    $stLines = $db->prepare('SELECT Ma_Dat_Phong_Phong, Ma_Loai_Phong, So_Luong_Phong FROM DATPHONG_PHONG WHERE Ma_Dat_Phong = :bid');
    $stLines->execute([':bid' => $bookingId]);
    $lines = $stLines->fetchAll(PDO::FETCH_ASSOC);

    $requiredByDpp = [];
    $totalReq = 0;
    foreach ($lines as $ln) {
        $rtId = (int)$ln['Ma_Loai_Phong'];
        if ((int)($cfgCounts[$rtId] ?? 0) > 0) {
            $qty = max(1, (int)$ln['So_Luong_Phong']);
            $requiredByDpp[(int)$ln['Ma_Dat_Phong_Phong']] = $qty;
            $totalReq += $qty;
        }
    }
    if ($totalReq <= 0) {
        return $empty;
    }

    $stAss = $db->prepare("
        SELECT ppl.Ma_Dat_Phong_Phong, ppl.Trang_Thai, p.So_Phong
        FROM   PHAN_PHONG_LUUTRU ppl
        JOIN   PHONG p ON p.Ma_Phong = ppl.Ma_Phong
        WHERE  ppl.Ma_Dat_Phong = :bid
          AND  ppl.Trang_Thai IN ('dang_gan', 'dang_o')
        ORDER  BY ppl.Ma_Phan_Phong ASC
    ");
    $stAss->execute([':bid' => $bookingId]);
    $preByDpp = [];
    $preCount = 0;
    $inHouse  = 0;
    $preNums  = [];
    foreach ($stAss->fetchAll(PDO::FETCH_ASSOC) as $ar) {
        $dId = (int)$ar['Ma_Dat_Phong_Phong'];
        if ((string)$ar['Trang_Thai'] === 'dang_gan') {
            $preCount++;
            $preByDpp[$dId] = ($preByDpp[$dId] ?? 0) + 1;
            $preNums[] = (string)$ar['So_Phong'];
        } else {
            $inHouse++;
            $preByDpp[$dId] = ($preByDpp[$dId] ?? 0) + 1;
        }
    }

    $allCovered = true;
    foreach ($requiredByDpp as $dId => $reqQty) {
        if (($preByDpp[$dId] ?? 0) < $reqQty) {
            $allCovered = false;
            break;
        }
    }

    return [
        'has_physical_inventory' => true,
        'required_physical_qty'  => $totalReq,
        'pre_assigned_count'     => $preCount,
        'in_house_count'         => $inHouse,
        'is_fully_pre_assigned'  => $allCovered,
        'pre_assigned_numbers'   => $preNums,
    ];
}

/**
 * Assign physical room(s) at check-in for single-room or multi-room bookings,
 * seamlessly promoting existing pre-assigned (dang_gan) rooms -> dang_o + PHONG -> OCCUPIED,
 * with graceful degradation to free-text room numbers when a hotel has 0 PHONG rows configured.
 *
 * @param array $assignmentsByDppId Map [Ma_Dat_Phong_Phong => int|int[]] (or empty array to promote existing dang_gan / free-text fallback)
 */
function boAssignPhysicalRoomsAtCheckIn(
    PDO $db,
    int $bookingId,
    array $assignmentsByDppId,
    int $actorId,
    string $actorRole = '',
    string $freeTextRoomNo = '',
    string $note = '',
    bool $transitionBookingStatus = false
): array {
    boEnsurePhysicalRoomDependencies();
    if ($bookingId <= 0 || $actorId <= 0) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Thông tin đơn đặt phòng hoặc tài khoản lễ tân không hợp lệ.'];
    }

    $resolvedRole = boResolvePhysicalRoomActorRole($db, $actorId, $actorRole);
    $freeTextClean = mb_substr(trim($freeTextRoomNo), 0, 40, 'UTF-8');
    $noteClean     = mb_substr(trim($note), 0, 200, 'UTF-8');

    $tx = boBeginNestedSafeTx($db, 'bo_pr_checkin');
    try {
        $stBk = $db->prepare('SELECT * FROM DATPHONG WHERE Ma_Dat_Phong = :bid LIMIT 1 FOR UPDATE');
        $stBk->execute([':bid' => $bookingId]);
        $booking = $stBk->fetch(PDO::FETCH_ASSOC);
        if (!$booking) {
            $tx['rollback']();
            return ['success' => false, 'http_status' => 404, 'message' => 'Không tìm thấy đơn đặt phòng.'];
        }

        $hotelId = (int)$booking['Ma_Khach_San'];
        $scope = boResolvePhysicalRoomActorScope($db, $actorId, $resolvedRole, $hotelId, true);
        if (empty($scope['allowed'])) {
            $tx['rollback']();
            return ['success' => false, 'http_status' => $scope['http_status'], 'message' => $scope['message']];
        }

        $bkStatus = (string)$booking['Trang_Thai_Dat_Phong'];
        if ($transitionBookingStatus) {
            if ($bkStatus !== 'da_xac_nhan') {
                $tx['rollback']();
                return ['success' => false, 'http_status' => 409, 'message' => 'Chỉ có thể Check-in cho đơn ở trạng thái Đã xác nhận.'];
            }
        } elseif (!in_array($bkStatus, ['da_xac_nhan', 'da_nhan_phong'], true)) {
            $tx['rollback']();
            return ['success' => false, 'http_status' => 409, 'message' => 'Đơn đặt phòng không ở trạng thái hợp lệ để gán phòng vật lý.'];
        }

        // Load all DATPHONG_PHONG lines ordered deterministically
        $stLines = $db->prepare("
            SELECT dpp.Ma_Dat_Phong_Phong, dpp.Ma_Loai_Phong, dpp.So_Luong_Phong, lp.Ten_Loai_Phong
            FROM   DATPHONG_PHONG dpp
            JOIN   LOAI_PHONG lp ON lp.Ma_Loai_Phong = dpp.Ma_Loai_Phong
            WHERE  dpp.Ma_Dat_Phong = :bid
            ORDER  BY dpp.Ma_Loai_Phong ASC, dpp.Ma_Dat_Phong_Phong ASC
        ");
        $stLines->execute([':bid' => $bookingId]);
        $roomLines = $stLines->fetchAll(PDO::FETCH_ASSOC);
        $linesByDpp = [];
        foreach ($roomLines as $ln) {
            $linesByDpp[(int)$ln['Ma_Dat_Phong_Phong']] = $ln;
        }

        $hasPhysicalTables = boPhysicalRoomTablesExist($db);
        $configuredCounts  = $hasPhysicalTables ? boGetHotelPhysicalRoomCountByRoomType($db, $hotelId) : [];

        // [BC178 PMS-BUG-02] Load existing active PHAN_PHONG_LUUTRU rows BEFORE validating counts or promoting dang_gan
        $existingDangOByDpp    = []; // dppId => int count
        $existingDangORoomIds  = []; // roomId => true
        $existingDangGanRows   = []; // list of rows
        $existingDangGanByKey  = []; // "dppId:roomId" => Ma_Phan_Phong
        if ($hasPhysicalTables) {
            $stExPpl = $db->prepare("
                SELECT Ma_Phan_Phong, Ma_Dat_Phong_Phong, Ma_Phong, Trang_Thai
                FROM   PHAN_PHONG_LUUTRU
                WHERE  Ma_Dat_Phong = :bid
                  AND  Trang_Thai IN ('dang_gan', 'dang_o')
                ORDER  BY Ma_Phong ASC
                FOR UPDATE
            ");
            $stExPpl->execute([':bid' => $bookingId]);
            foreach ($stExPpl->fetchAll(PDO::FETCH_ASSOC) as $exRow) {
                $exDpp = (int)$exRow['Ma_Dat_Phong_Phong'];
                $exPid = (int)$exRow['Ma_Phong'];
                if ((string)$exRow['Trang_Thai'] === 'dang_o') {
                    $existingDangOByDpp[$exDpp] = ($existingDangOByDpp[$exDpp] ?? 0) + 1;
                    $existingDangORoomIds[$exPid] = true;
                } else {
                    $existingDangGanRows[] = $exRow;
                    $existingDangGanByKey[$exDpp . ':' . $exPid] = (int)$exRow['Ma_Phan_Phong'];
                }
            }
        }

        // If caller passed empty $assignmentsByDppId but booking already has pre-assigned (dang_gan) rooms, promote them automatically!
        $hasExplicitAssignments = false;
        foreach ($assignmentsByDppId as $rawDppId => $rawRooms) {
            $roomList = is_array($rawRooms) ? $rawRooms : [$rawRooms];
            foreach ($roomList as $rp) {
                if ((int)$rp > 0) {
                    $hasExplicitAssignments = true;
                    break 2;
                }
            }
        }
        if (!$hasExplicitAssignments && !empty($existingDangGanRows)) {
            $assignmentsByDppId = [];
            foreach ($existingDangGanRows as $dgRow) {
                $dId = (int)$dgRow['Ma_Dat_Phong_Phong'];
                $assignmentsByDppId[$dId][] = (int)$dgRow['Ma_Phong'];
            }
        }

        // Normalize requested physical assignments
        $normalizedPlan = []; // list of ['dpp_id' => int, 'room_type_id' => int, 'room_id' => int, 'promote_ppl_id' => int]
        $seenRoomIds    = [];
        $submittedDppIds = [];
        foreach ($assignmentsByDppId as $rawDppId => $rawRooms) {
            $dppId = (int)$rawDppId;
            if ($dppId <= 0 || !isset($linesByDpp[$dppId])) {
                continue;
            }
            $roomList = is_array($rawRooms) ? $rawRooms : [$rawRooms];
            $validForLine = [];
            foreach ($roomList as $rawPid) {
                $pid = (int)$rawPid;
                if ($pid <= 0) {
                    continue;
                }
                if (isset($seenRoomIds[$pid]) || isset($existingDangORoomIds[$pid])) {
                    $tx['rollback']();
                    return ['success' => false, 'http_status' => 400, 'message' => 'Không thể gán trùng một số phòng vật lý cho hai suất phòng trong cùng đơn.'];
                }
                $seenRoomIds[$pid] = true;
                $validForLine[] = $pid;
                $submittedDppIds[$dppId] = true;
                $normalizedPlan[] = [
                    'dpp_id'         => $dppId,
                    'room_type_id'   => (int)$linesByDpp[$dppId]['Ma_Loai_Phong'],
                    'room_id'        => $pid,
                    'promote_ppl_id' => (int)($existingDangGanByKey[$dppId . ':' . $pid] ?? 0),
                ];
            }
            // [BC178 PMS-BUG-02] Subtract pre-existing active dang_o assignments from $expectedQty
            $expectedQty = max(1, (int)$linesByDpp[$dppId]['So_Luong_Phong']);
            $alreadyOccupiedOnLine = (int)($existingDangOByDpp[$dppId] ?? 0);
            $remainingAllowed = max(0, $expectedQty - $alreadyOccupiedOnLine);
            if (count($validForLine) > $remainingAllowed) {
                $tx['rollback']();
                return [
                    'success'     => false,
                    'http_status' => 400,
                    'message'     => 'Số phòng vật lý gán cho "' . $linesByDpp[$dppId]['Ten_Loai_Phong'] . '" (' . count($validForLine)
                        . ($alreadyOccupiedOnLine > 0 ? (' + ' . $alreadyOccupiedOnLine . ' đã gán') : '')
                        . ') vượt quá số lượng phòng đã đặt (' . $expectedQty . ').',
                ];
            }
        }

        // Check if any booked room type has active physical rooms configured
        $anyConfigured = false;
        foreach ($roomLines as $ln) {
            $rtId = (int)$ln['Ma_Loai_Phong'];
            $cfgCount = (int)($configuredCounts[$rtId] ?? 0);
            if ($cfgCount > 0) {
                $anyConfigured = true;
            }
        }

        // Verify physical assignments if present
        $lockedRoomsById = [];
        $assignedRoomLabels = [];
        if ($hasPhysicalTables && !empty($normalizedPlan)) {
            $roomIdsSorted = array_keys($seenRoomIds);
            sort($roomIdsSorted, SORT_NUMERIC);
            $phList = implode(',', array_fill(0, count($roomIdsSorted), '?'));

            // Deterministic lock order: ORDER BY Ma_Phong ASC FOR UPDATE
            $stLockP = $db->prepare("SELECT * FROM PHONG WHERE Ma_Phong IN ({$phList}) ORDER BY Ma_Phong ASC FOR UPDATE");
            $stLockP->execute($roomIdsSorted);
            foreach ($stLockP->fetchAll(PDO::FETCH_ASSOC) as $pRow) {
                $lockedRoomsById[(int)$pRow['Ma_Phong']] = $pRow;
            }

            $ciDate = substr((string)$booking['Ngay_Nhan_Phong'], 0, 10);
            $coDate = substr((string)$booking['Ngay_Tra_Phong'], 0, 10);
            $hasLateCo = boBookingHasLateCheckoutPrivilege($db, $bookingId);
            $coBound = $hasLateCo ? date('Y-m-d', strtotime($coDate . ' +1 day')) : $coDate;
            if ($coBound <= $ciDate) {
                $coBound = date('Y-m-d', strtotime($ciDate . ' +1 day'));
            }

            foreach ($normalizedPlan as $item) {
                $pid = $item['room_id'];
                if (!isset($lockedRoomsById[$pid])) {
                    $tx['rollback']();
                    return ['success' => false, 'http_status' => 404, 'message' => 'Không tìm thấy phòng vật lý #' . $pid . '.'];
                }
                $pRow = $lockedRoomsById[$pid];
                if ((int)$pRow['Ma_Khach_San'] !== $hotelId) {
                    $tx['rollback']();
                    return ['success' => false, 'http_status' => 403, 'message' => 'Phòng ' . $pRow['So_Phong'] . ' không thuộc khách sạn của đơn đặt phòng này.'];
                }
                if ((int)$pRow['Ma_Loai_Phong'] !== $item['room_type_id']) {
                    $tx['rollback']();
                    return ['success' => false, 'http_status' => 400, 'message' => 'Phòng ' . $pRow['So_Phong'] . ' không đúng loại phòng đã đặt.'];
                }
                if ((string)$pRow['Trang_Thai'] !== 'active') {
                    $tx['rollback']();
                    return ['success' => false, 'http_status' => 409, 'message' => 'Phòng ' . $pRow['So_Phong'] . ' đang ở trạng thái ngưng hoạt động.'];
                }
                if ((string)$pRow['Trang_Thai_Phong'] !== 'AVAILABLE') {
                    $stMeta = boGetPhysicalRoomStatusMeta((string)$pRow['Trang_Thai_Phong']);
                    $tx['rollback']();
                    return ['success' => false, 'http_status' => 409, 'message' => 'Phòng ' . $pRow['So_Phong'] . ' hiện không sẵn sàng (' . $stMeta['label'] . ').'];
                }

                // [BC178 PMS-BUG-03] Strict date-interval overlap + Late Checkout #96 turnover check (excluding self booking)
                $conflict = boFindPhysicalRoomAssignmentConflict($db, $pid, $ciDate, $coDate, $hasLateCo, $bookingId);
                if ($conflict !== null) {
                    $tx['rollback']();
                    $extraLc = !empty($conflict['same_day_turnover']) ? ' (xung đột Trả phòng muộn 15:00 #96)' : '';
                    return [
                        'success'     => false,
                        'http_status' => 409,
                        'reason'      => !empty($conflict['same_day_turnover']) ? 'late_checkout_turnover_conflict' : 'date_overlap_conflict',
                        'message'     => 'Phòng ' . $pRow['So_Phong'] . ' bị trùng lịch với đơn ' . $conflict['booking_code'] . $extraLc . '.',
                    ];
                }

                // Double-check no overlapping active maintenance block
                $stMaint = $db->prepare("
                    SELECT Tu_Ngay, Den_Ngay, Loai_Khoa
                    FROM   PHONG_BAO_TRI_LICH
                    WHERE  Ma_Phong = :pid
                      AND  Trang_Thai = 'active'
                      AND  Tu_Ngay < :co_bound
                      AND  Den_Ngay >= :ci
                    LIMIT  1
                ");
                $stMaint->execute([':pid' => $pid, ':co_bound' => $coBound, ':ci' => $ciDate]);
                $mRow = $stMaint->fetch(PDO::FETCH_ASSOC);
                if ($mRow) {
                    $tx['rollback']();
                    return [
                        'success'     => false,
                        'http_status' => 409,
                        'message'     => 'Phòng ' . $pRow['So_Phong'] . ' có lịch bảo trì/ngưng sử dụng từ ' . date('d/m/Y', strtotime((string)$mRow['Tu_Ngay'])) . ' đến ' . date('d/m/Y', strtotime((string)$mRow['Den_Ngay'])) . '.',
                    ];
                }

                $assignedRoomLabels[] = (string)$pRow['So_Phong'];
            }
        }

        // Compose room string & note
        $roomNosText = !empty($assignedRoomLabels) ? implode(', ', $assignedRoomLabels) : $freeTextClean;
        $noteForBooking = $noteClean;
        if ($roomNosText !== '') {
            $roomTag = 'Phòng ' . $roomNosText;
            $noteForBooking = $noteForBooking !== '' ? ($roomTag . ' · ' . $noteForBooking) : $roomTag;
        }

        // Transition booking status atomically inside the same transaction if requested
        $transitionMsg = '';
        if ($transitionBookingStatus) {
            if (!function_exists('transitionManagedBookingStatus')) {
                $tx['rollback']();
                return ['success' => false, 'http_status' => 500, 'message' => 'Thiếu hàm chuyển trạng thái đơn đặt phòng.'];
            }
            $trRes = transitionManagedBookingStatus(
                $db,
                $actorId,
                $resolvedRole,
                $bookingId,
                'da_nhan_phong',
                '',
                $noteForBooking,
                ['from_physical_room_flow' => true]
            );
            if (empty($trRes['success'])) {
                $tx['rollback']();
                return [
                    'success'     => false,
                    'http_status' => (int)($trRes['http_status'] ?? 409),
                    'message'     => (string)($trRes['message'] ?? 'Không thể chuyển đơn sang trạng thái Đang lưu trú.'),
                ];
            }
            $transitionMsg = (string)($trRes['message'] ?? '');
        }

        // Persist or promote PHAN_PHONG_LUUTRU and mark PHONG = OCCUPIED
        $assignedDetails = [];
        $promotedCount   = 0;
        if ($hasPhysicalTables && !empty($normalizedPlan)) {
            // Cancel any superseded dang_gan rows for lines being replaced at check-in
            $promotedPplIds = [];
            foreach ($normalizedPlan as $item) {
                if ((int)$item['promote_ppl_id'] > 0) {
                    $promotedPplIds[(int)$item['promote_ppl_id']] = true;
                }
            }
            if (!empty($existingDangGanRows)) {
                $stCancelUnusedPre = $db->prepare("
                    UPDATE PHAN_PHONG_LUUTRU
                    SET Trang_Thai = 'da_huy', Thoi_Gian_Tra = NOW(), Ly_Do_Chuyen = 'Thay đổi phòng thực tế khi Check-in'
                    WHERE Ma_Phan_Phong = :id AND Trang_Thai = 'dang_gan'
                ");
                foreach ($existingDangGanRows as $dgRow) {
                    $dgId = (int)$dgRow['Ma_Phan_Phong'];
                    if (!isset($promotedPplIds[$dgId]) && isset($submittedDppIds[(int)$dgRow['Ma_Dat_Phong_Phong']])) {
                        $stCancelUnusedPre->execute([':id' => $dgId]);
                    }
                }
            }

            $stPromotePpl = $db->prepare("
                UPDATE PHAN_PHONG_LUUTRU
                SET Trang_Thai = 'dang_o', Thoi_Gian_Nhan = NOW(), Nguoi_Thuc_Hien = :uid
                WHERE Ma_Phan_Phong = :id AND Trang_Thai = 'dang_gan'
            ");
            $stInsPpl = $db->prepare("
                INSERT INTO PHAN_PHONG_LUUTRU (
                    Ma_Dat_Phong, Ma_Dat_Phong_Phong, Ma_Phong, Ma_Phong_Truoc,
                    Trang_Thai, Thoi_Gian_Nhan, Nguoi_Thuc_Hien
                ) VALUES (
                    :bid, :dpp_id, :pid, NULL, 'dang_o', NOW(), :uid
                )
            ");
            $stUpdP = $db->prepare("UPDATE PHONG SET Trang_Thai_Phong = 'OCCUPIED', Ngay_Cap_Nhat = NOW() WHERE Ma_Phong = :pid");
            foreach ($normalizedPlan as $item) {
                $pid = $item['room_id'];
                $promoteId = (int)$item['promote_ppl_id'];
                $wasPromoted = false;
                if ($promoteId > 0) {
                    $stPromotePpl->execute([':uid' => $actorId, ':id' => $promoteId]);
                    $assignId = $promoteId;
                    $wasPromoted = true;
                    $promotedCount++;
                } else {
                    $stInsPpl->execute([
                        ':bid'    => $bookingId,
                        ':dpp_id' => $item['dpp_id'],
                        ':pid'    => $pid,
                        ':uid'    => $actorId,
                    ]);
                    $assignId = (int)$db->lastInsertId();
                }
                $stUpdP->execute([':pid' => $pid]);
                $assignedDetails[] = [
                    'ma_phan_phong'      => $assignId,
                    'ma_dat_phong_phong' => $item['dpp_id'],
                    'ma_phong'           => $pid,
                    'so_phong'           => (string)$lockedRoomsById[$pid]['So_Phong'],
                    'promoted_from_pre'  => $wasPromoted,
                ];
            }
        }

        // Record LICHSU_LUUTRU check_in log
        $mode = !empty($assignedDetails) ? 'physical' : 'free_text';
        $logNote = $noteClean !== ''
            ? $noteClean
            : ($mode === 'physical'
                ? ($promotedCount > 0
                    ? 'Lễ tân xác nhận nhận phòng (chuyển tiếp từ phân phòng trước: Đã phân trước -> Đang ở)'
                    : 'Lễ tân xác nhận nhận phòng và gán phòng vật lý')
                : ($anyConfigured
                    ? 'Lễ tân xác nhận nhận phòng (nhập tay số phòng)'
                    : 'Lễ tân xác nhận nhận phòng (chế độ nhập tay linh hoạt — KS chưa cấu hình bảng phòng vật lý)'));

        boRecordPhysicalRoomStayLog(
            $db,
            $bookingId,
            $hotelId,
            'check_in',
            $roomNosText,
            $logNote,
            $actorId
        );

        $tx['commit']();

        boAuditPhysicalRoomEvent(
            $db,
            'physical_room_checkin',
            $actorId,
            $resolvedRole,
            'Booking #' . $bookingId . ' checked in (mode=' . $mode . ', promoted_pre=' . $promotedCount . ', rooms=' . ($roomNosText !== '' ? $roomNosText : 'none') . ')'
        );

        $finalMsg = $transitionMsg !== '' ? $transitionMsg : 'Đã gán phòng nhận lưu trú thành công.';
        if ($roomNosText !== '') {
            $finalMsg .= ' (Phòng thực tế: ' . $roomNosText . ')';
        }

        return [
            'success'           => true,
            'http_status'       => 200,
            'mode'              => $mode,
            'promoted_count'    => $promotedCount,
            'assigned_rooms'    => $assignedDetails,
            'room_numbers_text' => $roomNosText,
            'message'           => $finalMsg,
        ];
    } catch (Throwable $e) {
        $tx['rollback']();
        error_log('[BC173][PhysicalRooms] boAssignPhysicalRoomsAtCheckIn error: ' . $e->getMessage());
        return ['success' => false, 'http_status' => 500, 'message' => 'Lỗi hệ thống khi gán phòng Check-in.'];
    }
}

/**
 * Mid-stay physical room transfer (Chuyển phòng):
 * - Closes old PHAN_PHONG_LUUTRU ('da_chuyen')
 * - Transitions old PHONG -> 'CLEANING' (dang_don)
 * - Creates new PHAN_PHONG_LUUTRU ('dang_o', Ma_Phong_Truoc = oldRoomId)
 * - Transitions new PHONG -> 'OCCUPIED' (dang_o)
 * - Records LICHSU_LUUTRU ('room_change')
 * - Never mutates DATPHONG.Tong_Tien silently on complimentary upgrade transfers.
 */
function boTransferPhysicalRoomDuringStay(
    PDO $db,
    int $bookingId,
    int $oldRoomId,
    int $newRoomId,
    string $reason,
    int $actorId,
    string $actorRole = '',
    bool $allowUpgrade = false
): array {
    boEnsurePhysicalRoomDependencies();
    if (!boPhysicalRoomTablesExist($db)) {
        return ['success' => false, 'http_status' => 503, 'message' => 'Tính năng chuyển phòng vật lý chưa sẵn sàng.'];
    }
    if ($bookingId <= 0 || $oldRoomId <= 0 || $newRoomId <= 0 || $oldRoomId === $newRoomId) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Vui lòng chọn phòng cũ và phòng mới hợp lệ (khác nhau).'];
    }
    $reasonClean = mb_substr(trim($reason), 0, 255, 'UTF-8');
    if (mb_strlen($reasonClean, 'UTF-8') < 3) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Vui lòng nhập lý do chuyển phòng (tối thiểu 3 ký tự).'];
    }

    $resolvedRole = boResolvePhysicalRoomActorRole($db, $actorId, $actorRole);
    $tx = boBeginNestedSafeTx($db, 'bo_pr_transfer');
    try {
        $stBk = $db->prepare('SELECT * FROM DATPHONG WHERE Ma_Dat_Phong = :bid LIMIT 1 FOR UPDATE');
        $stBk->execute([':bid' => $bookingId]);
        $booking = $stBk->fetch(PDO::FETCH_ASSOC);
        if (!$booking) {
            $tx['rollback']();
            return ['success' => false, 'http_status' => 404, 'message' => 'Không tìm thấy đơn đặt phòng.'];
        }
        if ((string)$booking['Trang_Thai_Dat_Phong'] !== 'da_nhan_phong') {
            $tx['rollback']();
            return ['success' => false, 'http_status' => 409, 'message' => 'Chỉ có thể chuyển phòng vật lý khi đơn đang ở trạng thái Đang lưu trú.'];
        }

        $hotelId = (int)$booking['Ma_Khach_San'];
        $scope = boResolvePhysicalRoomActorScope($db, $actorId, $resolvedRole, $hotelId, true);
        if (empty($scope['allowed'])) {
            $tx['rollback']();
            return ['success' => false, 'http_status' => $scope['http_status'], 'message' => $scope['message']];
        }

        // Lock both PHONG rows in deterministic ascending order (deadlock-free)
        $minPid = min($oldRoomId, $newRoomId);
        $maxPid = max($oldRoomId, $newRoomId);
        $stLock = $db->prepare('SELECT * FROM PHONG WHERE Ma_Phong IN (:p1, :p2) ORDER BY Ma_Phong ASC FOR UPDATE');
        $stLock->execute([':p1' => $minPid, ':p2' => $maxPid]);
        $roomsMap = [];
        foreach ($stLock->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $roomsMap[(int)$r['Ma_Phong']] = $r;
        }
        if (!isset($roomsMap[$oldRoomId]) || !isset($roomsMap[$newRoomId])) {
            $tx['rollback']();
            return ['success' => false, 'http_status' => 404, 'message' => 'Không tìm thấy phòng cũ hoặc phòng mới trong hệ thống.'];
        }
        $oldRoom = $roomsMap[$oldRoomId];
        $newRoom = $roomsMap[$newRoomId];

        if ((int)$oldRoom['Ma_Khach_San'] !== $hotelId || (int)$newRoom['Ma_Khach_San'] !== $hotelId) {
            $tx['rollback']();
            return ['success' => false, 'http_status' => 403, 'message' => 'Chỉ được phép chuyển phòng trong cùng khách sạn.'];
        }

        // Lock active assignment row for old room
        $stOldPpl = $db->prepare("
            SELECT *
            FROM   PHAN_PHONG_LUUTRU
            WHERE  Ma_Dat_Phong = :bid
              AND  Ma_Phong = :pid
              AND  Trang_Thai = 'dang_o'
            LIMIT  1
            FOR UPDATE
        ");
        $stOldPpl->execute([':bid' => $bookingId, ':pid' => $oldRoomId]);
        $oldPpl = $stOldPpl->fetch(PDO::FETCH_ASSOC);
        if (!$oldPpl) {
            $tx['rollback']();
            return ['success' => false, 'http_status' => 409, 'message' => 'Phòng ' . $oldRoom['So_Phong'] . ' không phải là phòng đang lưu trú hiện tại của đơn này.'];
        }

        // Validate room type compatibility (same room type or explicit upgrade permission)
        $isDifferentType = ((int)$newRoom['Ma_Loai_Phong'] !== (int)$oldRoom['Ma_Loai_Phong']);
        if ($isDifferentType && !$allowUpgrade) {
            $tx['rollback']();
            return [
                'success'     => false,
                'http_status' => 400,
                'message'     => 'Phòng ' . $newRoom['So_Phong'] . ' thuộc loại phòng khác. Vui lòng tích xác nhận "Cho phép chuyển sang hạng phòng khác/nâng hạng" nếu thực hiện chuyển khác hạng.',
            ];
        }

        if ((string)$newRoom['Trang_Thai'] !== 'active' || (string)$newRoom['Trang_Thai_Phong'] !== 'AVAILABLE') {
            $meta = boGetPhysicalRoomStatusMeta((string)$newRoom['Trang_Thai_Phong']);
            $tx['rollback']();
            return ['success' => false, 'http_status' => 409, 'message' => 'Phòng mới ' . $newRoom['So_Phong'] . ' hiện không sẵn sàng (' . $meta['label'] . ').'];
        }

        // Verify new room has no overlapping stay (PMS-BUG-03) and no overlapping maintenance for remaining stay
        $todayYmd = date('Y-m-d');
        $ciEff    = max($todayYmd, substr((string)$booking['Ngay_Nhan_Phong'], 0, 10));
        $coDate   = substr((string)$booking['Ngay_Tra_Phong'], 0, 10);
        $hasLate  = boBookingHasLateCheckoutPrivilege($db, $bookingId);
        $coBound  = $hasLate ? date('Y-m-d', strtotime($coDate . ' +1 day')) : $coDate;
        if ($coBound <= $ciEff) {
            $coBound = date('Y-m-d', strtotime($ciEff . ' +1 day'));
        }

        $newConflict = boFindPhysicalRoomAssignmentConflict($db, $newRoomId, $ciEff, $coDate, $hasLate, $bookingId);
        if ($newConflict !== null) {
            $tx['rollback']();
            $extraLc = !empty($newConflict['same_day_turnover']) ? ' (xung đột Trả phòng muộn 15:00 #96)' : '';
            return [
                'success'     => false,
                'http_status' => 409,
                'message'     => 'Phòng mới ' . $newRoom['So_Phong'] . ' bị trùng lịch với đơn ' . $newConflict['booking_code'] . $extraLc . '.',
            ];
        }

        $stMaint = $db->prepare("
            SELECT Tu_Ngay, Den_Ngay
            FROM   PHONG_BAO_TRI_LICH
            WHERE  Ma_Phong = :pid
              AND  Trang_Thai = 'active'
              AND  Tu_Ngay < :co_bound
              AND  Den_Ngay >= :ci
            LIMIT  1
        ");
        $stMaint->execute([':pid' => $newRoomId, ':co_bound' => $coBound, ':ci' => $ciEff]);
        $mConflict = $stMaint->fetch(PDO::FETCH_ASSOC);
        if ($mConflict) {
            $tx['rollback']();
            return ['success' => false, 'http_status' => 409, 'message' => 'Phòng mới ' . $newRoom['So_Phong'] . ' có lịch bảo trì trùng thời gian lưu trú còn lại.'];
        }

        // [BC178 PMS-BUG-08] For cross-type transfers, validate remaining-night PHONG_TON availability on target room type
        $oldRtId = (int)$oldRoom['Ma_Loai_Phong'];
        $newRtId = (int)$newRoom['Ma_Loai_Phong'];
        $targetPhongTonChecked = false;
        $oldRtName = 'Loại phòng #' . $oldRtId;
        $newRtName = 'Loại phòng #' . $newRtId;
        if ($isDifferentType) {
            $stRtNames = $db->prepare('SELECT Ma_Loai_Phong, Ten_Loai_Phong FROM LOAI_PHONG WHERE Ma_Loai_Phong IN (:r1, :r2)');
            $stRtNames->execute([':r1' => $oldRtId, ':r2' => $newRtId]);
            foreach ($stRtNames->fetchAll(PDO::FETCH_ASSOC) as $rtn) {
                if ((int)$rtn['Ma_Loai_Phong'] === $oldRtId) {
                    $oldRtName = (string)$rtn['Ten_Loai_Phong'];
                }
                if ((int)$rtn['Ma_Loai_Phong'] === $newRtId) {
                    $newRtName = (string)$rtn['Ten_Loai_Phong'];
                }
            }

            if ($ciEff < $coDate && function_exists('checkRoomAvailability')) {
                $stHasTargetPt = $db->prepare('SELECT COUNT(*) FROM PHONG_TON WHERE Ma_Loai_Phong = :rid AND Ngay_Luu_Tru >= :ci AND Ngay_Luu_Tru < :co');
                $stHasTargetPt->execute([':rid' => $newRtId, ':ci' => $ciEff, ':co' => $coDate]);
                if ((int)$stHasTargetPt->fetchColumn() > 0) {
                    $targetPhongTonChecked = true;
                    $targetAvail = checkRoomAvailability($db, $newRtId, $ciEff, $coDate, 1, true, $bookingId);
                    if (empty($targetAvail['available'])) {
                        $tx['rollback']();
                        return [
                            'success'     => false,
                            'http_status' => 409,
                            'reason'      => 'target_room_type_no_phong_ton',
                            'message'     => 'Không thể chuyển sang hạng phòng "' . $newRtName . '" (#' . $newRtId . '): tồn phòng PHONG_TON các đêm còn lại ('
                                . date('d/m/Y', strtotime($ciEff)) . ' → ' . date('d/m/Y', strtotime($coDate)) . ') không đủ trống ('
                                . (string)($targetAvail['message'] ?? 'hết tồn phòng') . ').',
                        ];
                    }
                }
            }
        }

        // 1. Close old assignment
        $db->prepare("
            UPDATE PHAN_PHONG_LUUTRU
            SET Trang_Thai   = 'da_chuyen',
                Thoi_Gian_Tra = NOW(),
                Ly_Do_Chuyen = :reason
            WHERE Ma_Phan_Phong = :id
        ")->execute([':reason' => $reasonClean, ':id' => (int)$oldPpl['Ma_Phan_Phong']]);

        // 2. Insert new assignment
        $db->prepare("
            INSERT INTO PHAN_PHONG_LUUTRU (
                Ma_Dat_Phong, Ma_Dat_Phong_Phong, Ma_Phong, Ma_Phong_Truoc,
                Trang_Thai, Thoi_Gian_Nhan, Ly_Do_Chuyen, Nguoi_Thuc_Hien
            ) VALUES (
                :bid, :dpp_id, :new_pid, :old_pid,
                'dang_o', NOW(), :reason, :uid
            )
        ")->execute([
            ':bid'     => $bookingId,
            ':dpp_id'  => (int)$oldPpl['Ma_Dat_Phong_Phong'],
            ':new_pid' => $newRoomId,
            ':old_pid' => $oldRoomId,
            ':reason'  => $reasonClean,
            ':uid'     => $actorId,
        ]);
        $newAssignId = (int)$db->lastInsertId();

        // 3. Transition old room -> CLEANING, new room -> OCCUPIED
        $db->prepare("UPDATE PHONG SET Trang_Thai_Phong = 'CLEANING', Ngay_Cap_Nhat = NOW() WHERE Ma_Phong = :pid")
           ->execute([':pid' => $oldRoomId]);
        $db->prepare("UPDATE PHONG SET Trang_Thai_Phong = 'OCCUPIED', Ngay_Cap_Nhat = NOW() WHERE Ma_Phong = :pid")
           ->execute([':pid' => $newRoomId]);

        // 4. Record LICHSU_LUUTRU room_change event with explicit Ma_Loai_Phong delta (PMS-BUG-08)
        $transferRoomTag = $oldRoom['So_Phong'] . ' -> ' . $newRoom['So_Phong'];
        $transferNote    = $isDifferentType
            ? ('[Chuyển khác hạng phòng · giữ nguyên giá đơn · Ma_Loai_Phong #' . $oldRtId . ' (' . $oldRtName . ') -> #' . $newRtId . ' (' . $newRtName . ')'
                . ($targetPhongTonChecked ? ' · Đã kiểm định PHONG_TON đêm còn lại ' . $ciEff . '..' . $coDate : '')
                . '] ' . $reasonClean)
            : $reasonClean;
        boRecordPhysicalRoomStayLog(
            $db,
            $bookingId,
            $hotelId,
            'room_change',
            $transferRoomTag,
            $transferNote,
            $actorId
        );

        $tx['commit']();

        boAuditPhysicalRoomEvent(
            $db,
            'physical_room_transferred',
            $actorId,
            $resolvedRole,
            'Booking #' . $bookingId . ' transferred ' . $oldRoom['So_Phong'] . ' (#' . $oldRoomId . ', rt#' . $oldRtId . ' -> CLEANING) to '
                . $newRoom['So_Phong'] . ' (#' . $newRoomId . ', rt#' . $newRtId . ' -> OCCUPIED)'
                . ($isDifferentType ? ' [cross_type_upgrade=1, phong_ton_checked=' . ($targetPhongTonChecked ? '1' : '0') . ']' : '')
        );

        return [
            'success'                => true,
            'http_status'            => 200,
            'new_assignment_id'      => $newAssignId,
            'old_room_id'            => $oldRoomId,
            'new_room_id'            => $newRoomId,
            'old_room_type_id'       => $oldRtId,
            'new_room_type_id'       => $newRtId,
            'old_room_number'        => (string)$oldRoom['So_Phong'],
            'new_room_number'        => (string)$newRoom['So_Phong'],
            'upgraded_type'          => $isDifferentType,
            'phong_ton_target_checked' => $targetPhongTonChecked,
            'message'                => 'Đã chuyển phòng ' . $oldRoom['So_Phong'] . ' → ' . $newRoom['So_Phong'] . '. Phòng ' . $oldRoom['So_Phong'] . ' đã chuyển sang Đang dọn phòng.',
        ];
    } catch (Throwable $e) {
        $tx['rollback']();
        error_log('[BC173][PhysicalRooms] boTransferPhysicalRoomDuringStay error: ' . $e->getMessage());
        return ['success' => false, 'http_status' => 500, 'message' => 'Lỗi hệ thống khi thực hiện chuyển phòng.'];
    }
}

/**
 * Release all active physical rooms on check-out (OCCUPIED -> CLEANING) and record stay log.
 * Respects Late Checkout #96 metadata, enforces server-side unpaid incidental guard (PMS-BUG-06),
 * and works smoothly even when booking used free-text fallback.
 *
 * @param array{confirm_unpaid_incidentals?:bool} $options
 */
function boReleasePhysicalRoomsOnCheckOut(
    PDO $db,
    int $bookingId,
    int $actorId,
    string $actorRole = '',
    string $freeTextRoomNo = '',
    string $note = '',
    bool $transitionBookingStatus = false,
    array $options = []
): array {
    boEnsurePhysicalRoomDependencies();
    if ($bookingId <= 0 || $actorId <= 0) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Thông tin trả phòng không hợp lệ.'];
    }

    $resolvedRole  = boResolvePhysicalRoomActorRole($db, $actorId, $actorRole);
    $freeTextClean = mb_substr(trim($freeTextRoomNo), 0, 40, 'UTF-8');
    $noteClean     = mb_substr(trim($note), 0, 200, 'UTF-8');
    $confirmUnpaid = !empty($options['confirm_unpaid_incidentals']);

    $tx = boBeginNestedSafeTx($db, 'bo_pr_checkout');
    try {
        $stBk = $db->prepare('SELECT * FROM DATPHONG WHERE Ma_Dat_Phong = :bid LIMIT 1 FOR UPDATE');
        $stBk->execute([':bid' => $bookingId]);
        $booking = $stBk->fetch(PDO::FETCH_ASSOC);
        if (!$booking) {
            $tx['rollback']();
            return ['success' => false, 'http_status' => 404, 'message' => 'Không tìm thấy đơn đặt phòng.'];
        }

        $hotelId = (int)$booking['Ma_Khach_San'];
        $scope = boResolvePhysicalRoomActorScope($db, $actorId, $resolvedRole, $hotelId, true);
        if (empty($scope['allowed'])) {
            $tx['rollback']();
            return ['success' => false, 'http_status' => $scope['http_status'], 'message' => $scope['message']];
        }

        // [BC178 PMS-BUG-06] Server-side unpaid CHI_PHI_PHAT_SINH_LUUTRU verification on Check-out
        $unpaidIncCount = 0;
        $unpaidIncTotal = 0.0;
        try {
            $hasIncTbl = (bool)$db->query("SHOW TABLES LIKE 'CHI_PHI_PHAT_SINH_LUUTRU'")->fetchColumn();
            if ($hasIncTbl) {
                $stUnpaid = $db->prepare("
                    SELECT COUNT(*) AS cnt, COALESCE(SUM(So_Tien), 0) AS total_unpaid
                    FROM   CHI_PHI_PHAT_SINH_LUUTRU
                    WHERE  Ma_Dat_Phong = :bid
                      AND  Trang_Thai = 'chua_thanh_toan'
                      AND  So_Tien > 0
                ");
                $stUnpaid->execute([':bid' => $bookingId]);
                $uRow = $stUnpaid->fetch(PDO::FETCH_ASSOC);
                if ($uRow) {
                    $unpaidIncCount = (int)($uRow['cnt'] ?? 0);
                    $unpaidIncTotal = round(max(0.0, (float)($uRow['total_unpaid'] ?? 0)), 2);
                }
            }
        } catch (Throwable $incErr) {
            $unpaidIncCount = 0;
            $unpaidIncTotal = 0.0;
        }

        if ($unpaidIncCount > 0 && $unpaidIncTotal > 0.01 && !$confirmUnpaid) {
            $tx['rollback']();
            return [
                'success'                  => false,
                'http_status'              => 409,
                'reason'                   => 'unpaid_incidentals_confirmation_required',
                'unpaid_incidentals_count' => $unpaidIncCount,
                'unpaid_incidentals_total' => $unpaidIncTotal,
                'message'                  => 'Đơn còn ' . $unpaidIncCount . ' khoản chi phí phát sinh chưa thanh toán tại quầy ('
                    . number_format($unpaidIncTotal, 0, ',', '.') . ' ₫). Vui lòng thu đủ tại quầy hoặc xác nhận rõ ràng (confirm_unpaid_incidentals=1) trước khi hoàn tất Check-out.',
            ];
        }

        $hasPhysicalTables = boPhysicalRoomTablesExist($db);
        $activeAssignments = [];
        $releasedRoomNumbers = [];
        $releasedRoomIds = [];

        if ($hasPhysicalTables) {
            $stAct = $db->prepare("
                SELECT ppl.Ma_Phan_Phong, ppl.Ma_Phong, p.So_Phong
                FROM   PHAN_PHONG_LUUTRU ppl
                JOIN   PHONG p ON p.Ma_Phong = ppl.Ma_Phong
                WHERE  ppl.Ma_Dat_Phong = :bid
                  AND  ppl.Trang_Thai = 'dang_o'
                ORDER  BY ppl.Ma_Phong ASC
                FOR UPDATE
            ");
            $stAct->execute([':bid' => $bookingId]);
            $activeAssignments = $stAct->fetchAll(PDO::FETCH_ASSOC);

            if (!empty($activeAssignments)) {
                $pids = array_map(static fn($r) => (int)$r['Ma_Phong'], $activeAssignments);
                sort($pids, SORT_NUMERIC);
                $ph = implode(',', array_fill(0, count($pids), '?'));
                $db->prepare("SELECT Ma_Phong FROM PHONG WHERE Ma_Phong IN ({$ph}) ORDER BY Ma_Phong ASC FOR UPDATE")
                   ->execute($pids);
                foreach ($activeAssignments as $ar) {
                    $releasedRoomIds[]     = (int)$ar['Ma_Phong'];
                    $releasedRoomNumbers[] = (string)$ar['So_Phong'];
                }
            }
        }

        $hasLateCheckout = boBookingHasLateCheckoutPrivilege($db, $bookingId);
        $roomNosText = !empty($releasedRoomNumbers) ? implode(', ', $releasedRoomNumbers) : $freeTextClean;
        $noteForBooking = $noteClean;
        if ($roomNosText !== '') {
            $roomTag = 'Phòng ' . $roomNosText;
            $noteForBooking = $noteForBooking !== '' ? ($roomTag . ' · ' . $noteForBooking) : $roomTag;
        }
        if ($hasLateCheckout) {
            $noteForBooking = $noteForBooking !== '' ? ($noteForBooking . ' · Trả phòng muộn 15:00 (#96)') : 'Trả phòng muộn 15:00 (#96)';
        }

        $transitionMsg = '';
        if ($transitionBookingStatus) {
            if (!function_exists('transitionManagedBookingStatus')) {
                $tx['rollback']();
                return ['success' => false, 'http_status' => 500, 'message' => 'Thiếu hàm chuyển trạng thái đơn đặt phòng.'];
            }
            $trRes = transitionManagedBookingStatus(
                $db,
                $actorId,
                $resolvedRole,
                $bookingId,
                'da_tra_phong',
                '',
                $noteForBooking,
                [
                    'from_physical_room_flow'    => true,
                    'confirm_unpaid_incidentals' => $confirmUnpaid,
                ]
            );
            if (empty($trRes['success'])) {
                $tx['rollback']();
                return [
                    'success'     => false,
                    'http_status' => (int)($trRes['http_status'] ?? 409),
                    'message'     => (string)($trRes['message'] ?? 'Không thể hoàn tất trả phòng cho đơn này.'),
                ];
            }
            $transitionMsg = (string)($trRes['message'] ?? '');
        }

        if ($hasPhysicalTables && !empty($activeAssignments)) {
            $stClose = $db->prepare("
                UPDATE PHAN_PHONG_LUUTRU
                SET Trang_Thai    = 'da_tra',
                    Thoi_Gian_Tra = NOW()
                WHERE Ma_Phan_Phong = :id
            ");
            $stClean = $db->prepare("
                UPDATE PHONG
                SET Trang_Thai_Phong = 'CLEANING',
                    Ngay_Cap_Nhat    = NOW()
                WHERE Ma_Phong = :pid
            ");
            foreach ($activeAssignments as $ar) {
                $stClose->execute([':id' => (int)$ar['Ma_Phan_Phong']]);
                $stClean->execute([':pid' => (int)$ar['Ma_Phong']]);
            }
        }
        if ($hasPhysicalTables) {
            // Cancel any leftover dang_gan pre-assignments on check-out so zero active rows remain
            $db->prepare("
                UPDATE PHAN_PHONG_LUUTRU
                SET Trang_Thai = 'da_huy', Thoi_Gian_Tra = NOW(), Ly_Do_Chuyen = 'Đóng phân phòng dự kiến khi Check-out'
                WHERE Ma_Dat_Phong = :bid AND Trang_Thai = 'dang_gan'
            ")->execute([':bid' => $bookingId]);
        }

        $logNote = $noteClean !== ''
            ? $noteClean
            : (!empty($releasedRoomNumbers)
                ? 'Lễ tân xác nhận trả phòng · Chuyển phòng sang Đang dọn (CLEANING)'
                : 'Lễ tân xác nhận hoàn tất trả phòng');
        if ($hasLateCheckout) {
            $logNote .= ' [Trả phòng muộn 15:00 #96]';
        }
        if ($unpaidIncCount > 0 && $unpaidIncTotal > 0.01) {
            $logNote .= ' [Xác nhận trả phòng còn ' . $unpaidIncCount . ' khoản phụ thu chưa thu: ' . number_format($unpaidIncTotal, 0, ',', '.') . ' ₫]';
        }

        boRecordPhysicalRoomStayLog(
            $db,
            $bookingId,
            $hotelId,
            'check_out',
            $roomNosText,
            $logNote,
            $actorId
        );

        $tx['commit']();

        boAuditPhysicalRoomEvent(
            $db,
            'physical_room_checkout',
            $actorId,
            $resolvedRole,
            'Booking #' . $bookingId . ' checked out (rooms=' . ($roomNosText !== '' ? $roomNosText : 'none')
                . ', late_checkout_96=' . ($hasLateCheckout ? '1' : '0')
                . ', unpaid_inc_count=' . $unpaidIncCount . ', unpaid_inc_total=' . $unpaidIncTotal . ')'
        );

        $finalMsg = $transitionMsg !== '' ? $transitionMsg : 'Đã hoàn tất trả phòng vật lý.';
        if (!empty($releasedRoomNumbers)) {
            $finalMsg .= ' (Phòng ' . implode(', ', $releasedRoomNumbers) . ' đã chuyển sang trạng thái Đang dọn phòng)';
        } elseif ($roomNosText !== '') {
            $finalMsg .= ' (Phòng thực tế: ' . $roomNosText . ')';
        }
        if ($unpaidIncCount > 0 && $unpaidIncTotal > 0.01) {
            $finalMsg .= ' [Lưu ý: còn ' . $unpaidIncCount . ' khoản phụ thu chưa thanh toán ' . number_format($unpaidIncTotal, 0, ',', '.') . ' ₫ đã ghi nhật ký]';
        }

        return [
            'success'                  => true,
            'http_status'              => 200,
            'released_room_ids'        => $releasedRoomIds,
            'released_room_numbers'    => $releasedRoomNumbers,
            'room_numbers_text'        => $roomNosText,
            'late_checkout_96'         => $hasLateCheckout,
            'unpaid_incidentals_count' => $unpaidIncCount,
            'unpaid_incidentals_total' => $unpaidIncTotal,
            'message'                  => $finalMsg,
        ];
    } catch (Throwable $e) {
        $tx['rollback']();
        error_log('[BC173][PhysicalRooms] boReleasePhysicalRoomsOnCheckOut error: ' . $e->getMessage());
        return ['success' => false, 'http_status' => 500, 'message' => 'Lỗi hệ thống khi hoàn tất trả phòng.'];
    }
}

// ============================================================================
// 5. MAINTENANCE / OUT-OF-ORDER SCHEDULE & SAFE PHONG_TON DELTA SYNC
// ============================================================================

/**
 * Create a date-range maintenance / out-of-order block on a physical room and safely apply
 * +1 atomic delta to PHONG_TON.So_Phong_Bao_Tri across existing PHONG_TON dates in [fromDate..toDate].
 *
 * Guarantees:
 * - Never overwrites PHONG_TON.Tong_So_Phong.
 * - Rejects & rolls back cleanly if ANY date would make So_Phong_Con_Trong < 0 or violate Late Checkout #96!
 * - Logs every adjusted date into LICH_SU_TON_PHONG.
 */
function boCreatePhysicalRoomMaintenanceBlock(
    PDO $db,
    int $roomId,
    string $fromDate,
    string $toDate,
    string $blockType,
    string $reason,
    int $actorId,
    string $actorRole = ''
): array {
    boEnsurePhysicalRoomDependencies();
    if (!boPhysicalRoomTablesExist($db)) {
        return ['success' => false, 'http_status' => 503, 'message' => 'Bảng lịch bảo trì phòng vật lý chưa được khởi tạo.'];
    }
    if ($roomId <= 0 || $actorId <= 0) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Thông tin phòng hoặc tài khoản không hợp lệ.'];
    }

    $normType = boNormalizeMaintenanceBlockType($blockType);
    if ($normType === null) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Loại khóa phòng phải là Bảo trì (MAINTENANCE) hoặc Ngưng sử dụng (OUT_OF_ORDER).'];
    }
    if (!function_exists('validateStrictYmdDate') || !validateStrictYmdDate($fromDate) || !validateStrictYmdDate($toDate)) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Định dạng ngày bắt đầu / kết thúc không hợp lệ (YYYY-MM-DD).'];
    }
    if ($toDate < $fromDate) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Ngày kết thúc bảo trì phải lớn hơn hoặc bằng ngày bắt đầu.'];
    }
    $dStart = DateTimeImmutable::createFromFormat('!Y-m-d', $fromDate);
    $dEnd   = DateTimeImmutable::createFromFormat('!Y-m-d', $toDate);
    $daySpan = (int)$dStart->diff($dEnd)->days + 1;
    if ($daySpan > 365) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Khoảng thời gian khóa bảo trì mỗi đợt tối đa 365 ngày.'];
    }
    $reasonClean = mb_substr(trim($reason), 0, 255, 'UTF-8');
    if (mb_strlen($reasonClean, 'UTF-8') < 3) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Vui lòng nhập lý do bảo trì / ngưng sử dụng (tối thiểu 3 ký tự).'];
    }

    $resolvedRole = boResolvePhysicalRoomActorRole($db, $actorId, $actorRole);
    $tx = boBeginNestedSafeTx($db, 'bo_pr_maint_create');
    try {
        $stRoom = $db->prepare('SELECT * FROM PHONG WHERE Ma_Phong = :pid LIMIT 1 FOR UPDATE');
        $stRoom->execute([':pid' => $roomId]);
        $room = $stRoom->fetch(PDO::FETCH_ASSOC);
        if (!$room) {
            $tx['rollback']();
            return ['success' => false, 'http_status' => 404, 'message' => 'Không tìm thấy phòng vật lý.'];
        }
        if ((string)$room['Trang_Thai'] !== 'active') {
            $tx['rollback']();
            return ['success' => false, 'http_status' => 409, 'message' => 'Phòng ' . $room['So_Phong'] . ' đang ngưng hoạt động.'];
        }

        $hotelId    = (int)$room['Ma_Khach_San'];
        $roomTypeId = (int)$room['Ma_Loai_Phong'];
        $scope = boResolvePhysicalRoomActorScope($db, $actorId, $resolvedRole, $hotelId, true);
        if (empty($scope['allowed'])) {
            $tx['rollback']();
            return ['success' => false, 'http_status' => $scope['http_status'], 'message' => $scope['message']];
        }

        // Prevent overlapping active maintenance blocks on the same physical room
        $stOverlap = $db->prepare("
            SELECT Tu_Ngay, Den_Ngay
            FROM   PHONG_BAO_TRI_LICH
            WHERE  Ma_Phong = :pid
              AND  Trang_Thai = 'active'
              AND  Tu_Ngay <= :to_d
              AND  Den_Ngay >= :from_d
            LIMIT  1
        ");
        $stOverlap->execute([':pid' => $roomId, ':to_d' => $toDate, ':from_d' => $fromDate]);
        $ov = $stOverlap->fetch(PDO::FETCH_ASSOC);
        if ($ov) {
            $tx['rollback']();
            return [
                'success'     => false,
                'http_status' => 409,
                'message'     => 'Phòng ' . $room['So_Phong'] . ' đã có lịch bảo trì trùng từ ' . date('d/m/Y', strtotime((string)$ov['Tu_Ngay'])) . ' đến ' . date('d/m/Y', strtotime((string)$ov['Den_Ngay'])) . '.',
            ];
        }

        // [BC178 PMS-BUG-09] Prevent locking a room occupied or pre-assigned during [fromDate, toDate] inclusive,
        // INCLUDING same-day Late Checkout #96 turnover overlap on fromDate!
        $todayYmd = date('Y-m-d');
        $maintExclusiveEnd = date('Y-m-d', strtotime($toDate . ' +1 day'));
        $occConflict = boFindPhysicalRoomAssignmentConflict($db, $roomId, $fromDate, $maintExclusiveEnd, false, 0);
        if ($occConflict !== null || ((string)$room['Trang_Thai_Phong'] === 'OCCUPIED' && $fromDate <= $todayYmd && $toDate >= $todayYmd)) {
            $tx['rollback']();
            $extraLc = ($occConflict !== null && !empty($occConflict['same_day_turnover']))
                ? ' (trùng lịch Trả phòng muộn 15:00 #96)'
                : '';
            return [
                'success'     => false,
                'http_status' => 409,
                'reason'      => ($occConflict !== null && !empty($occConflict['same_day_turnover'])) ? 'late_checkout_turnover_conflict' : 'occupied_conflict',
                'message'     => 'Phòng ' . $room['So_Phong'] . ' đang có khách lưu trú/phân phòng trong khoảng ngày chọn'
                    . ($occConflict ? (' (đơn ' . $occConflict['booking_code'] . ')') : '') . $extraLc
                    . '. Vui lòng chuyển phòng hoặc chờ trả phòng trước.',
            ];
        }

        // Lock existing PHONG_TON rows for (Ma_Loai_Phong, Ngay_Luu_Tru BETWEEN fromDate AND toDate) in ASC order
        $stLockPt = $db->prepare("
            SELECT Ma_Phong_Ton, Ngay_Luu_Tru, Tong_So_Phong, So_Phong_Da_Dat,
                   COALESCE(So_Phong_Bao_Tri, 0) AS So_Phong_Bao_Tri,
                   So_Phong_Con_Trong, COALESCE(Dung_Ban, 0) AS Dung_Ban
            FROM   PHONG_TON
            WHERE  Ma_Loai_Phong = :rid
              AND  Ngay_Luu_Tru >= :from_d
              AND  Ngay_Luu_Tru <= :to_d
            ORDER  BY Ngay_Luu_Tru ASC
            FOR UPDATE
        ");
        $stLockPt->execute([':rid' => $roomTypeId, ':from_d' => $fromDate, ':to_d' => $toDate]);
        $ptRows = $stLockPt->fetchAll(PDO::FETCH_ASSOC);

        // Pre-validate EVERY PHONG_TON row BEFORE mutating any row
        $plannedUpdates = [];
        foreach ($ptRows as $pt) {
            $dateYmd     = (string)$pt['Ngay_Luu_Tru'];
            $dLabel      = date('d/m/Y', strtotime($dateYmd));
            $tong        = max(0, (int)$pt['Tong_So_Phong']);
            $daDat       = max(0, (int)$pt['So_Phong_Da_Dat']);
            $oldBaoTri   = max(0, (int)$pt['So_Phong_Bao_Tri']);
            $oldConTrong = max(0, (int)$pt['So_Phong_Con_Trong']);
            $dungBan     = (int)$pt['Dung_Ban'];

            $newBaoTri   = $oldBaoTri + 1;
            $rawRemain   = $tong - $daDat - $newBaoTri;

            if ($rawRemain < 0 || ($dungBan === 0 && $oldConTrong < 1)) {
                $tx['rollback']();
                return [
                    'success'     => false,
                    'http_status' => 409,
                    'message'     => 'Ngày ' . $dLabel . ' không đủ tồn phòng trống để khóa bảo trì thêm 1 phòng (Tổng: ' . $tong . ', Đã đặt: ' . $daDat . ', Đang bảo trì: ' . $oldBaoTri . '). Đã hoàn tác để bảo vệ đơn đặt phòng hiện có.',
                ];
            }

            $newConTrong = max(0, $rawRemain);

            // Enforce Late Checkout #96 turnover safety invariant
            if (function_exists('boAssertInventoryUpdateRespectsLateCheckout')) {
                $lcCheck = boAssertInventoryUpdateRespectsLateCheckout(
                    $db,
                    $roomTypeId,
                    $dateYmd,
                    $newConTrong,
                    $dungBan,
                    0,
                    true
                );
                if (empty($lcCheck['ok'])) {
                    $tx['rollback']();
                    return [
                        'success'     => false,
                        'http_status' => (int)($lcCheck['http_status'] ?? 409),
                        'message'     => (string)($lcCheck['message'] ?? ('Ngày ' . $dLabel . ' vi phạm quỹ quay vòng Trả phòng muộn #96.')),
                    ];
                }
            }

            $plannedUpdates[] = [
                'ma_phong_ton'  => (int)$pt['Ma_Phong_Ton'],
                'ngay'          => $dateYmd,
                'tong'          => $tong,
                'old_con_trong' => $oldConTrong,
                'new_con_trong' => $newConTrong,
                'new_bao_tri'   => $newBaoTri,
                'dung_ban'      => $dungBan,
            ];
        }

        // Apply atomic PHONG_TON updates & log LICH_SU_TON_PHONG
        $sourceTag = ($resolvedRole === 'hotel_admin') ? 'partner_portal' : 'admin_manual';
        $stUpdPt = $db->prepare("
            UPDATE PHONG_TON
            SET So_Phong_Bao_Tri   = :bt,
                So_Phong_Con_Trong = :ct,
                Nguon_Cap_Nhat     = :src,
                Nguoi_Cap_Nhat     = :uid,
                Thoi_Gian_Cap_Nhat = NOW()
            WHERE Ma_Phong_Ton = :id
        ");
        $stLogTon = $db->prepare("
            INSERT INTO LICH_SU_TON_PHONG (
                Ma_Loai_Phong, Ngay_Luu_Tru,
                Tong_So_Phong_Truoc, Tong_So_Phong_Sau,
                So_Phong_Trong_Truoc, So_Phong_Trong_Sau,
                Dung_Ban_Sau, Nguon_Cap_Nhat, Nguoi_Thuc_Hien, Vai_Tro_Thuc_Hien, Ghi_Chu
            ) VALUES (
                :rid, :ngay, :t_pre, :t_post, :a_pre, :a_post, :db_post, :src, :uid, :role, :note
            )
        ");

        $logSummary = 'Khóa ' . ($normType === 'OUT_OF_ORDER' ? 'ngưng sử dụng' : 'bảo trì')
            . ' phòng ' . $room['So_Phong'] . ' (+1 bảo trì): ' . $reasonClean;
        $logSummary = mb_substr($logSummary, 0, 255, 'UTF-8');

        foreach ($plannedUpdates as $u) {
            $stUpdPt->execute([
                ':bt'  => $u['new_bao_tri'],
                ':ct'  => $u['new_con_trong'],
                ':src' => $sourceTag,
                ':uid' => $actorId,
                ':id'  => $u['ma_phong_ton'],
            ]);
            try {
                $stLogTon->execute([
                    ':rid'     => $roomTypeId,
                    ':ngay'    => $u['ngay'],
                    ':t_pre'   => $u['tong'],
                    ':t_post'  => $u['tong'],
                    ':a_pre'   => $u['old_con_trong'],
                    ':a_post'  => $u['new_con_trong'],
                    ':db_post' => $u['dung_ban'],
                    ':src'     => $sourceTag,
                    ':uid'     => $actorId,
                    ':role'    => mb_substr($resolvedRole !== '' ? $resolvedRole : 'admin', 0, 50, 'UTF-8'),
                    ':note'    => $logSummary,
                ]);
            } catch (Throwable $logErr) {
                // Non-fatal if LICH_SU_TON_PHONG unavailable
            }
        }

        // Insert PHONG_BAO_TRI_LICH row
        $stInsBlk = $db->prepare("
            INSERT INTO PHONG_BAO_TRI_LICH (
                Ma_Phong, Ma_Khach_San, Ma_Loai_Phong, Tu_Ngay, Den_Ngay, Loai_Khoa, Ly_Do, Trang_Thai, Nguoi_Tao
            ) VALUES (
                :pid, :hid, :rid, :from_d, :to_d, :ltype, :reason, 'active', :uid
            )
        ");
        $stInsBlk->execute([
            ':pid'    => $roomId,
            ':hid'    => $hotelId,
            ':rid'    => $roomTypeId,
            ':from_d' => $fromDate,
            ':to_d'   => $toDate,
            ':ltype'  => $normType,
            ':reason' => $reasonClean,
            ':uid'    => $actorId,
        ]);
        $blockId = (int)$db->lastInsertId();

        // Update current room status immediately if block covers today
        $roomStatusUpdated = false;
        if ($todayYmd >= $fromDate && $todayYmd <= $toDate) {
            $db->prepare('UPDATE PHONG SET Trang_Thai_Phong = :st, Ngay_Cap_Nhat = NOW() WHERE Ma_Phong = :pid')
               ->execute([':st' => $normType, ':pid' => $roomId]);
            $roomStatusUpdated = true;
        }

        $tx['commit']();

        boAuditPhysicalRoomEvent(
            $db,
            'physical_room_maintenance_created',
            $actorId,
            $resolvedRole,
            'Created block #' . $blockId . ' (' . $normType . ') on room ' . $room['So_Phong'] . ' [' . $fromDate . '..' . $toDate . '], synced ' . count($plannedUpdates) . ' PHONG_TON dates'
        );
        if (!$db->inTransaction() && function_exists('boInvalidateAiCache')) {
            boInvalidateAiCache('catalog');
        }

        return [
            'success'                => true,
            'http_status'            => 200,
            'block_id'               => $blockId,
            'phong_ton_dates_synced' => count($plannedUpdates),
            'room_status_updated'    => $roomStatusUpdated,
            'message'                => 'Đã tạo lịch ' . ($normType === 'OUT_OF_ORDER' ? 'ngưng sử dụng' : 'bảo trì')
                . ' cho phòng ' . $room['So_Phong']
                . ' (' . date('d/m/Y', strtotime($fromDate)) . ' – ' . date('d/m/Y', strtotime($toDate))
                . ', đồng bộ ' . count($plannedUpdates) . ' ngày tồn kho PHONG_TON).',
        ];
    } catch (Throwable $e) {
        $tx['rollback']();
        error_log('[BC173][PhysicalRooms] boCreatePhysicalRoomMaintenanceBlock error: ' . $e->getMessage());
        return ['success' => false, 'http_status' => 500, 'message' => 'Không thể tạo lịch bảo trì phòng vật lý.'];
    }
}

/**
 * Complete or cancel an active maintenance block and atomically restore exact -1 delta on
 * PHONG_TON.So_Phong_Bao_Tri for all remaining unelapsed dates (>= GREATEST(Tu_Ngay, CURDATE())).
 */
function boClosePhysicalRoomMaintenanceBlock(
    PDO $db,
    int $blockId,
    string $targetStatus,
    int $actorId,
    string $actorRole = '',
    string $roomNextStatus = 'AVAILABLE'
): array {
    boEnsurePhysicalRoomDependencies();
    if (!boPhysicalRoomTablesExist($db) || $blockId <= 0 || $actorId <= 0) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Thông tin lịch bảo trì không hợp lệ.'];
    }
    $cleanTarget = strtolower(trim($targetStatus));
    if (!in_array($cleanTarget, ['completed', 'cancelled'], true)) {
        return ['success' => false, 'http_status' => 400, 'message' => 'Trạng thái đóng lịch bảo trì phải là completed hoặc cancelled.'];
    }
    $nextRoomSt = boNormalizePhysicalRoomStatus($roomNextStatus);
    if (!in_array($nextRoomSt, ['AVAILABLE', 'CLEANING'], true)) {
        $nextRoomSt = 'AVAILABLE';
    }

    $resolvedRole = boResolvePhysicalRoomActorRole($db, $actorId, $actorRole);
    $tx = boBeginNestedSafeTx($db, 'bo_pr_maint_close');
    try {
        $stBlk = $db->prepare('SELECT * FROM PHONG_BAO_TRI_LICH WHERE Ma_Khoa_Bao_Tri = :id LIMIT 1 FOR UPDATE');
        $stBlk->execute([':id' => $blockId]);
        $block = $stBlk->fetch(PDO::FETCH_ASSOC);
        if (!$block) {
            $tx['rollback']();
            return ['success' => false, 'http_status' => 404, 'message' => 'Không tìm thấy lịch bảo trì cần đóng.'];
        }
        if ((string)$block['Trang_Thai'] !== 'active') {
            $tx['rollback']();
            return ['success' => false, 'http_status' => 409, 'message' => 'Lịch bảo trì này đã được đóng trước đó.'];
        }

        $hotelId    = (int)$block['Ma_Khach_San'];
        $roomId     = (int)$block['Ma_Phong'];
        $roomTypeId = (int)$block['Ma_Loai_Phong'];
        $scope = boResolvePhysicalRoomActorScope($db, $actorId, $resolvedRole, $hotelId, true);
        if (empty($scope['allowed'])) {
            $tx['rollback']();
            return ['success' => false, 'http_status' => $scope['http_status'], 'message' => $scope['message']];
        }

        $stRoom = $db->prepare('SELECT * FROM PHONG WHERE Ma_Phong = :pid LIMIT 1 FOR UPDATE');
        $stRoom->execute([':pid' => $roomId]);
        $room = $stRoom->fetch(PDO::FETCH_ASSOC);
        if (!$room) {
            $tx['rollback']();
            return ['success' => false, 'http_status' => 404, 'message' => 'Không tìm thấy phòng vật lý liên kết.'];
        }

        $todayYmd    = date('Y-m-d');
        $tuNgay      = substr((string)$block['Tu_Ngay'], 0, 10);
        $denNgay     = substr((string)$block['Den_Ngay'], 0, 10);
        $restoreFrom = ($tuNgay > $todayYmd) ? $tuNgay : $todayYmd;
        $restoredCount = 0;

        if ($restoreFrom <= $denNgay) {
            $stLockPt = $db->prepare("
                SELECT Ma_Phong_Ton, Ngay_Luu_Tru, Tong_So_Phong, So_Phong_Da_Dat,
                       COALESCE(So_Phong_Bao_Tri, 0) AS So_Phong_Bao_Tri,
                       So_Phong_Con_Trong, COALESCE(Dung_Ban, 0) AS Dung_Ban
                FROM   PHONG_TON
                WHERE  Ma_Loai_Phong = :rid
                  AND  Ngay_Luu_Tru >= :from_d
                  AND  Ngay_Luu_Tru <= :to_d
                ORDER  BY Ngay_Luu_Tru ASC
                FOR UPDATE
            ");
            $stLockPt->execute([':rid' => $roomTypeId, ':from_d' => $restoreFrom, ':to_d' => $denNgay]);
            $ptRows = $stLockPt->fetchAll(PDO::FETCH_ASSOC);

            $sourceTag = ($resolvedRole === 'hotel_admin') ? 'partner_portal' : 'admin_manual';
            $stUpdPt = $db->prepare("
                UPDATE PHONG_TON
                SET So_Phong_Bao_Tri   = :bt,
                    So_Phong_Con_Trong = :ct,
                    Nguon_Cap_Nhat     = :src,
                    Nguoi_Cap_Nhat     = :uid,
                    Thoi_Gian_Cap_Nhat = NOW()
                WHERE Ma_Phong_Ton = :id
            ");
            $stLogTon = $db->prepare("
                INSERT INTO LICH_SU_TON_PHONG (
                    Ma_Loai_Phong, Ngay_Luu_Tru,
                    Tong_So_Phong_Truoc, Tong_So_Phong_Sau,
                    So_Phong_Trong_Truoc, So_Phong_Trong_Sau,
                    Dung_Ban_Sau, Nguon_Cap_Nhat, Nguoi_Thuc_Hien, Vai_Tro_Thuc_Hien, Ghi_Chu
                ) VALUES (
                    :rid, :ngay, :t_pre, :t_post, :a_pre, :a_post, :db_post, :src, :uid, :role, :note
                )
            ");
            $noteTxt = ($cleanTarget === 'completed' ? 'Hoàn tất' : 'Hủy') . ' lịch bảo trì phòng ' . $room['So_Phong'] . ' (-1 bảo trì)';

            foreach ($ptRows as $pt) {
                $tong        = max(0, (int)$pt['Tong_So_Phong']);
                $daDat       = max(0, (int)$pt['So_Phong_Da_Dat']);
                $oldBaoTri   = max(0, (int)$pt['So_Phong_Bao_Tri']);
                $oldConTrong = max(0, (int)$pt['So_Phong_Con_Trong']);
                $dungBan     = (int)$pt['Dung_Ban'];

                $newBaoTri   = max(0, $oldBaoTri - 1);
                $newConTrong = max(0, $tong - $daDat - $newBaoTri);

                $stUpdPt->execute([
                    ':bt'  => $newBaoTri,
                    ':ct'  => $newConTrong,
                    ':src' => $sourceTag,
                    ':uid' => $actorId,
                    ':id'  => (int)$pt['Ma_Phong_Ton'],
                ]);
                try {
                    $stLogTon->execute([
                        ':rid'     => $roomTypeId,
                        ':ngay'    => (string)$pt['Ngay_Luu_Tru'],
                        ':t_pre'   => $tong,
                        ':t_post'  => $tong,
                        ':a_pre'   => $oldConTrong,
                        ':a_post'  => $newConTrong,
                        ':db_post' => $dungBan,
                        ':src'     => $sourceTag,
                        ':uid'     => $actorId,
                        ':role'    => mb_substr($resolvedRole !== '' ? $resolvedRole : 'admin', 0, 50, 'UTF-8'),
                        ':note'    => mb_substr($noteTxt, 0, 255, 'UTF-8'),
                    ]);
                } catch (Throwable $logErr) {
                }
                $restoredCount++;
            }
        }

        // Update PHONG_BAO_TRI_LICH status
        $db->prepare('UPDATE PHONG_BAO_TRI_LICH SET Trang_Thai = :st, Ngay_Cap_Nhat = NOW() WHERE Ma_Khoa_Bao_Tri = :id')
           ->execute([':st' => $cleanTarget, ':id' => $blockId]);

        // If no other active maintenance block covers today and room is MAINTENANCE/OUT_OF_ORDER, restore room status
        $finalRoomStatus = (string)$room['Trang_Thai_Phong'];
        if (in_array($finalRoomStatus, ['MAINTENANCE', 'OUT_OF_ORDER'], true)) {
            $stOther = $db->prepare("
                SELECT Loai_Khoa
                FROM   PHONG_BAO_TRI_LICH
                WHERE  Ma_Phong = :pid
                  AND  Ma_Khoa_Bao_Tri <> :id
                  AND  Trang_Thai = 'active'
                  AND  CURDATE() BETWEEN Tu_Ngay AND Den_Ngay
                LIMIT  1
            ");
            $stOther->execute([':pid' => $roomId, ':id' => $blockId]);
            $otherType = $stOther->fetchColumn();
            if ($otherType) {
                $finalRoomStatus = (string)$otherType;
            } else {
                $finalRoomStatus = $nextRoomSt;
            }
            $db->prepare('UPDATE PHONG SET Trang_Thai_Phong = :st, Ngay_Cap_Nhat = NOW() WHERE Ma_Phong = :pid')
               ->execute([':st' => $finalRoomStatus, ':pid' => $roomId]);
        }

        $tx['commit']();

        boAuditPhysicalRoomEvent(
            $db,
            'physical_room_maintenance_' . $cleanTarget,
            $actorId,
            $resolvedRole,
            'Closed block #' . $blockId . ' (' . $cleanTarget . ') on room ' . $room['So_Phong'] . ', restored ' . $restoredCount . ' PHONG_TON dates, room_status=' . $finalRoomStatus
        );
        if (!$db->inTransaction() && function_exists('boInvalidateAiCache')) {
            boInvalidateAiCache('catalog');
        }

        return [
            'success'                  => true,
            'http_status'              => 200,
            'block_id'                 => $blockId,
            'target_status'            => $cleanTarget,
            'phong_ton_dates_restored' => $restoredCount,
            'room_status'              => $finalRoomStatus,
            'message'                  => 'Đã ' . ($cleanTarget === 'completed' ? 'hoàn tất' : 'hủy')
                . ' lịch bảo trì phòng ' . $room['So_Phong']
                . ' (đã hoàn trả ' . $restoredCount . ' ngày tồn kho PHONG_TON).',
        ];
    } catch (Throwable $e) {
        $tx['rollback']();
        error_log('[BC173][PhysicalRooms] boClosePhysicalRoomMaintenanceBlock error: ' . $e->getMessage());
        return ['success' => false, 'http_status' => 500, 'message' => 'Không thể đóng lịch bảo trì phòng vật lý.'];
    }
}

/**
 * Compatibility alias for boCreatePhysicalRoomMaintenanceBlock().
 */
function boSchedulePhysicalRoomMaintenance(
    PDO $db,
    int $roomId,
    string $fromDate,
    string $toDate,
    string $blockType,
    string $reason,
    int $actorId,
    string $actorRole = ''
): array {
    return boCreatePhysicalRoomMaintenanceBlock($db, $roomId, $fromDate, $toDate, $blockType, $reason, $actorId, $actorRole);
}

/**
 * [BC178 PMS-BUG-09] Sync PHONG.Trang_Thai_Phong for maintenance blocks active on $refDate (default CURDATE())
 * and auto-complete expired blocks (Den_Ngay < $refDate), restoring rooms back to AVAILABLE if no other active block covers today.
 * Safe inside an active TX (uses SAVEPOINT) and supports dry_run preview.
 */
function boSyncActiveMaintenanceRoomStatuses(
    PDO $db,
    int $hotelId = 0,
    ?string $refDate = null,
    bool $dryRun = false
): array {
    if (!boPhysicalRoomTablesExist($db)) {
        return [
            'ok'                 => true,
            'dry_run'            => $dryRun,
            'ref_date'           => $refDate ?? date('Y-m-d'),
            'activated_rooms'    => 0,
            'expired_blocks'     => 0,
            'restored_rooms'     => 0,
            'room_ids_activated' => [],
            'room_ids_restored'  => [],
        ];
    }

    $today = ($refDate !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $refDate)) ? $refDate : date('Y-m-d');
    $hotelFilterPbt = $hotelId > 0 ? ' AND pbt.Ma_Khach_San = :hid ' : '';
    $hotelFilterP   = $hotelId > 0 ? ' AND p.Ma_Khach_San = :hid ' : '';

    $tx = !$dryRun ? boBeginNestedSafeTx($db, 'bo_pr_maint_sync') : null;
    try {
        // 1. Find active maintenance blocks covering $today where room is not OCCUPIED and status != Loai_Khoa
        $paramsAct = [':td1' => $today, ':td2' => $today];
        if ($hotelId > 0) {
            $paramsAct[':hid'] = $hotelId;
        }
        $stToActivate = $db->prepare("
            SELECT pbt.Ma_Phong, pbt.Loai_Khoa, p.So_Phong, p.Trang_Thai_Phong
            FROM   PHONG_BAO_TRI_LICH pbt
            JOIN   PHONG p ON p.Ma_Phong = pbt.Ma_Phong
            WHERE  pbt.Trang_Thai = 'active'
              AND  pbt.Tu_Ngay <= :td1
              AND  pbt.Den_Ngay >= :td2
              AND  p.Trang_Thai = 'active'
              AND  p.Trang_Thai_Phong <> 'OCCUPIED'
              AND  p.Trang_Thai_Phong <> pbt.Loai_Khoa
              {$hotelFilterPbt}
            ORDER  BY pbt.Ma_Phong ASC, FIELD(pbt.Loai_Khoa, 'OUT_OF_ORDER', 'MAINTENANCE')
        ");
        $stToActivate->execute($paramsAct);
        $toActivateByRoom = [];
        foreach ($stToActivate->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $pid = (int)$r['Ma_Phong'];
            if (!isset($toActivateByRoom[$pid])) {
                $toActivateByRoom[$pid] = (string)$r['Loai_Khoa'];
            }
        }

        // 2. Find expired active blocks (Den_Ngay < $today)
        $paramsExp = [':td' => $today];
        if ($hotelId > 0) {
            $paramsExp[':hid'] = $hotelId;
        }
        $stExpired = $db->prepare("
            SELECT pbt.Ma_Khoa_Bao_Tri, pbt.Ma_Phong
            FROM   PHONG_BAO_TRI_LICH pbt
            WHERE  pbt.Trang_Thai = 'active'
              AND  pbt.Den_Ngay < :td
              {$hotelFilterPbt}
            ORDER  BY pbt.Ma_Khoa_Bao_Tri ASC
        ");
        $stExpired->execute($paramsExp);
        $expiredBlocks = $stExpired->fetchAll(PDO::FETCH_ASSOC);

        // 3. Find rooms stuck in MAINTENANCE/OUT_OF_ORDER that have ZERO active blocks covering $today
        $paramsRest = [':td1' => $today, ':td2' => $today];
        if ($hotelId > 0) {
            $paramsRest[':hid'] = $hotelId;
        }
        $stToRestore = $db->prepare("
            SELECT p.Ma_Phong, p.So_Phong
            FROM   PHONG p
            WHERE  p.Trang_Thai = 'active'
              AND  p.Trang_Thai_Phong IN ('MAINTENANCE', 'OUT_OF_ORDER')
              {$hotelFilterP}
              AND  NOT EXISTS (
                  SELECT 1
                  FROM   PHONG_BAO_TRI_LICH pbt
                  WHERE  pbt.Ma_Phong = p.Ma_Phong
                    AND  pbt.Trang_Thai = 'active'
                    AND  pbt.Tu_Ngay <= :td1
                    AND  pbt.Den_Ngay >= :td2
              )
            ORDER  BY p.Ma_Phong ASC
        ");
        $stToRestore->execute($paramsRest);
        $toRestoreIds = array_map('intval', $stToRestore->fetchAll(PDO::FETCH_COLUMN));

        if (!$dryRun) {
            if (!empty($expiredBlocks)) {
                $stCloseExp = $db->prepare("UPDATE PHONG_BAO_TRI_LICH SET Trang_Thai = 'completed', Ngay_Cap_Nhat = NOW() WHERE Ma_Khoa_Bao_Tri = :id AND Trang_Thai = 'active'");
                foreach ($expiredBlocks as $eb) {
                    $stCloseExp->execute([':id' => (int)$eb['Ma_Khoa_Bao_Tri']]);
                }
            }
            if (!empty($toActivateByRoom)) {
                $stSetMaint = $db->prepare('UPDATE PHONG SET Trang_Thai_Phong = :st, Ngay_Cap_Nhat = NOW() WHERE Ma_Phong = :pid');
                foreach ($toActivateByRoom as $pid => $targetSt) {
                    $stSetMaint->execute([':st' => $targetSt, ':pid' => $pid]);
                }
            }
            if (!empty($toRestoreIds)) {
                $stRest = $db->prepare("UPDATE PHONG SET Trang_Thai_Phong = 'AVAILABLE', Ngay_Cap_Nhat = NOW() WHERE Ma_Phong = :pid AND Trang_Thai_Phong IN ('MAINTENANCE', 'OUT_OF_ORDER')");
                foreach ($toRestoreIds as $pid) {
                    if (!isset($toActivateByRoom[$pid])) {
                        $stRest->execute([':pid' => $pid]);
                    }
                }
            }
            if ($tx !== null) {
                $tx['commit']();
            }
            if (!empty($toActivateByRoom) || !empty($expiredBlocks) || !empty($toRestoreIds)) {
                boAuditPhysicalRoomEvent(
                    $db,
                    'physical_room_maintenance_status_synced',
                    0,
                    'system',
                    'Synced maintenance statuses for ' . $today . ': activated=' . count($toActivateByRoom) . ', expired_blocks=' . count($expiredBlocks) . ', restored=' . count($toRestoreIds)
                );
            }
        }

        return [
            'ok'                 => true,
            'dry_run'            => $dryRun,
            'ref_date'           => $today,
            'activated_rooms'    => count($toActivateByRoom),
            'expired_blocks'     => count($expiredBlocks),
            'restored_rooms'     => count($toRestoreIds),
            'room_ids_activated' => array_keys($toActivateByRoom),
            'room_ids_restored'  => $toRestoreIds,
        ];
    } catch (Throwable $e) {
        if ($tx !== null) {
            $tx['rollback']();
        }
        error_log('[BC178][PhysicalRooms] boSyncActiveMaintenanceRoomStatuses error: ' . $e->getMessage());
        return [
            'ok'                 => false,
            'dry_run'            => $dryRun,
            'ref_date'           => $today,
            'error'              => $e->getMessage(),
            'activated_rooms'    => 0,
            'expired_blocks'     => 0,
            'restored_rooms'     => 0,
            'room_ids_activated' => [],
            'room_ids_restored'  => [],
        ];
    }
}

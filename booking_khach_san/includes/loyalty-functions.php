<?php
/**
 * includes/loyalty-functions.php
 * [BC173 Stage 2B] Hệ thống Điểm thưởng (LICH_SU_DIEM_THUONG) & Chính sách Hạng thành viên
 * cấu hình động bởi Admin Tổng (CAU_HINH_HANG_THANH_VIEN).
 *
 * Hợp đồng hàm đóng băng (Frozen Cross-Worker Contracts):
 *  1. boGetMemberTierConfig(PDO $db): array
 *  2. boGetUserLoyaltySummary(PDO $db, int $userId): array
 *  3. boEvaluateTierDiscountForBooking(PDO $db, int $userId, float $taxableBase): array
 *  4. boEvaluateTierCancelPolicy(PDO $db, int $userId): array
 *  5. boAwardLoyaltyPointsForCompletedBooking(PDO $db, int $bookingId, ?int $actorId = null): array
 *  6. boRedeemLoyaltyPointsForBooking(PDO $db, int $userId, int $bookingId, int $points): array
 *  7. boRefundLoyaltyPointsOnCancel(PDO $db, int $bookingId, ?int $actorId = null, string $reason = ''): array
 *
 * Nguyên tắc bất biến:
 * - Tích điểm chuẩn: 1 điểm / 10.000 VNĐ thanh toán thực (đã trừ hoàn tiền) trên đơn da_tra_phong + da_thanh_toan.
 * - Số dư khả dụng = GREATEST(0, SUM(So_Diem)) từ LICH_SU_DIEM_THUONG, đồng bộ chặt với NGUOIDUNG.Diem_Tich_Luy & Cap_Thanh_Vien.
 * - Tuyệt đối KHÔNG hardcode % chiết khấu hạng hay chính sách hủy thương mại chưa phê duyệt:
 *   chỉ áp dụng khi CAU_HINH_HANG_THANH_VIEN.Kich_Hoat = 1 VÀ cờ chi tiết tương ứng = 1.
 * - Mọi thao tác cộng/đổi/hoàn điểm đều an toàn giao dịch lồng nhau (nested-tx safe), khóa FOR UPDATE và idempotent.
 */

if (!defined('BO_LOYALTY_EARN_VND_PER_POINT')) {
    define('BO_LOYALTY_EARN_VND_PER_POINT', 10000.0);
}
if (!defined('BO_LOYALTY_REDEEM_VND_PER_POINT')) {
    define('BO_LOYALTY_REDEEM_VND_PER_POINT', 100.0);
}
if (!defined('BO_LOYALTY_MAX_TIER_DISCOUNT_PCT')) {
    define('BO_LOYALTY_MAX_TIER_DISCOUNT_PCT', 50.0);
}

if (!function_exists('boLoyaltyGetTierVisualMeta')) {
    /**
     * Metadata hiển thị giao diện theo mã hạng chuẩn hóa (bronze / silver / gold / platinum).
     *
     * @return array{short_name: string, color: string, icon: string, badge_bg: string}
     */
    function boLoyaltyGetTierVisualMeta(string $tierCode): array
    {
        $code = strtolower(trim($tierCode));
        return match ($code) {
            'silver', 'bac' => [
                'short_name' => 'Bạc',
                'color'      => '#64748b',
                'icon'       => 'fa-award',
                'badge_bg'   => '#f1f5f9',
            ],
            'gold', 'vang' => [
                'short_name' => 'Vàng',
                'color'      => '#d97706',
                'icon'       => 'fa-crown',
                'badge_bg'   => '#fffbeb',
            ],
            'platinum', 'diamond', 'kim_cuong', 'bach_kim' => [
                'short_name' => 'Bạch Kim',
                'color'      => '#0194f3',
                'icon'       => 'fa-gem',
                'badge_bg'   => '#e0f2fe',
            ],
            default => [
                'short_name' => 'Đồng',
                'color'      => '#cd7f32',
                'icon'       => 'fa-medal',
                'badge_bg'   => '#fff7ed',
            ],
        };
    }
}

if (!function_exists('boLoyaltyDefaultTierConfigRows')) {
    /**
     * Dự phòng an toàn tuyệt đối khi bảng CAU_HINH_HANG_THANH_VIEN chưa tồn tại:
     * toàn bộ cờ thương mại đều = 0 (KHÔNG áp dụng chiết khấu hay ưu đãi hủy chưa phê duyệt).
     *
     * @return array<int, array<string, mixed>>
     */
    function boLoyaltyDefaultTierConfigRows(): array
    {
        return [
            [
                'Ma_Hang'                  => 'bronze',
                'Ten_Hien_Thi'             => 'Thành viên Đồng',
                'Thu_Tu'                   => 1,
                'Diem_Toi_Thieu'           => 0,
                'Kich_Hoat'                => 0,
                'Kich_Hoat_Giam_Gia'       => 0,
                'Ty_Le_Giam_Gia'           => 0.00,
                'Giam_Toi_Da'              => 0.00,
                'Kich_Hoat_Chinh_Sach_Huy' => 0,
                'Gio_Huy_Mien_Phi_Them'    => 0,
                'Ty_Le_Hoan_Tien_Uu_Dai'   => null,
                'Mo_Ta_Quyen_Loi'          => 'Hạng mặc định tích điểm theo cấu hình hệ thống.',
                'Nguoi_Cap_Nhat'           => null,
                'Ngay_Cap_Nhat'            => null,
            ],
            [
                'Ma_Hang'                  => 'silver',
                'Ten_Hien_Thi'             => 'Thành viên Bạc',
                'Thu_Tu'                   => 2,
                'Diem_Toi_Thieu'           => 500,
                'Kich_Hoat'                => 0,
                'Kich_Hoat_Giam_Gia'       => 0,
                'Ty_Le_Giam_Gia'           => 0.00,
                'Giam_Toi_Da'              => 0.00,
                'Kich_Hoat_Chinh_Sach_Huy' => 0,
                'Gio_Huy_Mien_Phi_Them'    => 0,
                'Ty_Le_Hoan_Tien_Uu_Dai'   => null,
                'Mo_Ta_Quyen_Loi'          => 'Tích lũy từ 500 điểm; ưu đãi kích hoạt khi Quản trị viên phê duyệt.',
                'Nguoi_Cap_Nhat'           => null,
                'Ngay_Cap_Nhat'            => null,
            ],
            [
                'Ma_Hang'                  => 'gold',
                'Ten_Hien_Thi'             => 'Thành viên Vàng',
                'Thu_Tu'                   => 3,
                'Diem_Toi_Thieu'           => 2000,
                'Kich_Hoat'                => 0,
                'Kich_Hoat_Giam_Gia'       => 0,
                'Ty_Le_Giam_Gia'           => 0.00,
                'Giam_Toi_Da'              => 0.00,
                'Kich_Hoat_Chinh_Sach_Huy' => 0,
                'Gio_Huy_Mien_Phi_Them'    => 0,
                'Ty_Le_Hoan_Tien_Uu_Dai'   => null,
                'Mo_Ta_Quyen_Loi'          => 'Tích lũy từ 2.000 điểm; ưu đãi kích hoạt khi Quản trị viên phê duyệt.',
                'Nguoi_Cap_Nhat'           => null,
                'Ngay_Cap_Nhat'            => null,
            ],
            [
                'Ma_Hang'                  => 'platinum',
                'Ten_Hien_Thi'             => 'Thành viên Bạch Kim',
                'Thu_Tu'                   => 4,
                'Diem_Toi_Thieu'           => 5000,
                'Kich_Hoat'                => 0,
                'Kich_Hoat_Giam_Gia'       => 0,
                'Ty_Le_Giam_Gia'           => 0.00,
                'Giam_Toi_Da'              => 0.00,
                'Kich_Hoat_Chinh_Sach_Huy' => 0,
                'Gio_Huy_Mien_Phi_Them'    => 0,
                'Ty_Le_Hoan_Tien_Uu_Dai'   => null,
                'Mo_Ta_Quyen_Loi'          => 'Tích lũy từ 5.000 điểm; ưu đãi kích hoạt khi Quản trị viên phê duyệt.',
                'Nguoi_Cap_Nhat'           => null,
                'Ngay_Cap_Nhat'            => null,
            ],
        ];
    }
}

if (!function_exists('boGetMemberTierConfig')) {
    /**
     * Đọc danh sách cấu hình hạng thành viên từ CAU_HINH_HANG_THANH_VIEN (sắp xếp Thu_Tu ASC, Diem_Toi_Thieu ASC).
     *
     * @return array<int, array<string, mixed>>
     */
    function boGetMemberTierConfig(PDO $db): array
    {
        $rawRows = [];
        try {
            $stmt = $db->query("
                SELECT Ma_Hang, Ten_Hien_Thi, Thu_Tu, Diem_Toi_Thieu,
                       Kich_Hoat, Kich_Hoat_Giam_Gia, Ty_Le_Giam_Gia, Giam_Toi_Da,
                       Kich_Hoat_Chinh_Sach_Huy, Gio_Huy_Mien_Phi_Them, Ty_Le_Hoan_Tien_Uu_Dai,
                       Mo_Ta_Quyen_Loi, Nguoi_Cap_Nhat, Ngay_Cap_Nhat
                FROM CAU_HINH_HANG_THANH_VIEN
                ORDER BY Thu_Tu ASC, Diem_Toi_Thieu ASC
            ");
            if ($stmt) {
                $rawRows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            }
        } catch (Throwable $e) {
            error_log('[BookingOne][loyalty] boGetMemberTierConfig fallback: ' . $e->getMessage());
            $rawRows = [];
        }

        if (empty($rawRows)) {
            $rawRows = boLoyaltyDefaultTierConfigRows();
        }

        $normalized = [];
        $count      = count($rawRows);
        for ($i = 0; $i < $count; $i++) {
            $r            = $rawRows[$i];
            $code         = strtolower(trim((string)($r['Ma_Hang'] ?? 'bronze')));
            $displayName  = trim((string)($r['Ten_Hien_Thi'] ?? 'Thành viên Đồng'));
            $thuTu        = (int)($r['Thu_Tu'] ?? ($i + 1));
            $minPts       = max(0, (int)($r['Diem_Toi_Thieu'] ?? 0));
            $nextMin      = isset($rawRows[$i + 1]) ? max(0, (int)($rawRows[$i + 1]['Diem_Toi_Thieu'] ?? 0)) : null;
            $maxPts       = ($nextMin !== null && $nextMin > $minPts) ? ($nextMin - 1) : null;
            $kichHoat     = ((int)($r['Kich_Hoat'] ?? 0) === 1);
            $khGiamGia    = ((int)($r['Kich_Hoat_Giam_Gia'] ?? 0) === 1);
            $tyLeGiam     = round(max(0.0, min(BO_LOYALTY_MAX_TIER_DISCOUNT_PCT, (float)($r['Ty_Le_Giam_Gia'] ?? 0.0))), 2);
            $giamToiDa    = round(max(0.0, (float)($r['Giam_Toi_Da'] ?? 0.0)), 2);
            $khHuy        = ((int)($r['Kich_Hoat_Chinh_Sach_Huy'] ?? 0) === 1);
            $gioHuyThem   = max(0, min(720, (int)($r['Gio_Huy_Mien_Phi_Them'] ?? 0)));
            $tyLeHoanRaw  = $r['Ty_Le_Hoan_Tien_Uu_Dai'] ?? null;
            $tyLeHoan     = ($tyLeHoanRaw !== null && $tyLeHoanRaw !== '')
                ? round(max(0.0, min(100.0, (float)$tyLeHoanRaw)), 2)
                : null;
            $moTa         = trim((string)($r['Mo_Ta_Quyen_Loi'] ?? ''));
            $visual       = boLoyaltyGetTierVisualMeta($code);

            $discountActive     = ($kichHoat && $khGiamGia && $tyLeGiam > 0.0);
            $cancelPolicyActive = ($kichHoat && $khHuy && ($gioHuyThem > 0 || $tyLeHoan !== null));

            $normalized[] = [
                // Canonical DB column aliases
                'Ma_Hang'                  => $code,
                'Ten_Hien_Thi'             => $displayName,
                'Thu_Tu'                   => $thuTu,
                'Diem_Toi_Thieu'           => $minPts,
                'Kich_Hoat'                => $kichHoat ? 1 : 0,
                'Kich_Hoat_Giam_Gia'       => $khGiamGia ? 1 : 0,
                'Ty_Le_Giam_Gia'           => $tyLeGiam,
                'Giam_Toi_Da'              => $giamToiDa,
                'Kich_Hoat_Chinh_Sach_Huy' => $khHuy ? 1 : 0,
                'Gio_Huy_Mien_Phi_Them'    => $gioHuyThem,
                'Ty_Le_Hoan_Tien_Uu_Dai'   => $tyLeHoan,
                'Mo_Ta_Quyen_Loi'          => $moTa,
                'Nguoi_Cap_Nhat'           => isset($r['Nguoi_Cap_Nhat']) && $r['Nguoi_Cap_Nhat'] !== null ? (int)$r['Nguoi_Cap_Nhat'] : null,
                'Ngay_Cap_Nhat'            => $r['Ngay_Cap_Nhat'] ?? null,

                // Clean snake_case keys
                'ma_hang'                  => $code,
                'ten_hien_thi'             => $displayName,
                'short_name'               => $visual['short_name'],
                'thu_tu'                   => $thuTu,
                'diem_toi_thieu'           => $minPts,
                'diem_toi_da'              => $maxPts,
                'kich_hoat'                => $kichHoat,
                'kich_hoat_giam_gia'       => $khGiamGia,
                'ty_le_giam_gia'           => $tyLeGiam,
                'giam_toi_da'              => $giamToiDa,
                'kich_hoat_chinh_sach_huy' => $khHuy,
                'gio_huy_mien_phi_them'    => $gioHuyThem,
                'ty_le_hoan_tien_uu_dai'   => $tyLeHoan,
                'mo_ta_quyen_loi'          => $moTa,
                'discount_active'          => $discountActive,
                'cancel_policy_active'     => $cancelPolicyActive,
                'color'                    => $visual['color'],
                'icon'                     => $visual['icon'],
                'badge_bg'                 => $visual['badge_bg'],
            ];
        }

        return $normalized;
    }
}

if (!function_exists('boResolveTierFromPoints')) {
    /**
     * Xác định hạng hiện tại & hạng kế tiếp từ danh sách cấu hình hạng đã sắp xếp tăng dần.
     *
     * @param array<int, array<string, mixed>> $tiers
     * @return array{current: array<string, mixed>, next: ?array<string, mixed>, points_to_next: int, progress_pct: float}
     */
    function boResolveTierFromPoints(array $tiers, int $points): array
    {
        if (empty($tiers)) {
            $tiers = boLoyaltyDefaultTierConfigRows();
        }
        $safePts     = max(0, $points);
        $currentIdx  = 0;
        $bestMinSeen = -1;

        foreach ($tiers as $idx => $tier) {
            $minReq = max(0, (int)($tier['diem_toi_thieu'] ?? ($tier['Diem_Toi_Thieu'] ?? 0)));
            if ($safePts >= $minReq && $minReq >= $bestMinSeen) {
                $bestMinSeen = $minReq;
                $currentIdx  = $idx;
            }
        }

        $current = $tiers[$currentIdx];
        $next    = $tiers[$currentIdx + 1] ?? null;

        $pointsToNext = 0;
        $progressPct  = 100.0;
        if ($next !== null) {
            $curMin       = max(0, (int)($current['diem_toi_thieu'] ?? ($current['Diem_Toi_Thieu'] ?? 0)));
            $nextMin      = max($curMin + 1, (int)($next['diem_toi_thieu'] ?? ($next['Diem_Toi_Thieu'] ?? 0)));
            $pointsToNext = max(0, $nextMin - $safePts);
            $span         = max(1, $nextMin - $curMin);
            $progressPct  = round(min(100.0, max(0.0, (($safePts - $curMin) / $span) * 100.0)), 1);
        }

        return [
            'current'        => $current,
            'next'           => $next,
            'points_to_next' => $pointsToNext,
            'progress_pct'   => $progressPct,
        ];
    }
}

if (!function_exists('boSyncUserLoyaltySnapshotLocked')) {
    /**
     * Đồng bộ chính xác NGUOIDUNG.Diem_Tich_Luy & Cap_Thanh_Vien từ sổ cái LICH_SU_DIEM_THUONG.
     * Gọi sau khi đã khóa hàng NGUOIDUNG (FOR UPDATE) trong transaction.
     *
     * @return array{net_points: int, tier_code: string, tier_name: string}
     */
    function boSyncUserLoyaltySnapshotLocked(PDO $db, int $userId): array
    {
        $stSum = $db->prepare("
            SELECT COALESCE(SUM(So_Diem), 0) AS net_sum
            FROM LICH_SU_DIEM_THUONG
            WHERE Ma_Nguoi_Dung = :uid
        ");
        $stSum->execute([':uid' => $userId]);
        $netPoints = max(0, (int)$stSum->fetchColumn());

        $tiers    = boGetMemberTierConfig($db);
        $resolved = boResolveTierFromPoints($tiers, $netPoints);
        $tierCode = (string)($resolved['current']['ma_hang'] ?? 'bronze');
        $tierName = (string)($resolved['current']['ten_hien_thi'] ?? 'Thành viên Đồng');

        $stUpd = $db->prepare("
            UPDATE NGUOIDUNG
            SET Diem_Tich_Luy = :pts,
                Cap_Thanh_Vien = :tier
            WHERE Ma_Nguoi_Dung = :uid
              AND (Diem_Tich_Luy <> :pts2 OR Cap_Thanh_Vien <> :tier2)
        ");
        $stUpd->execute([
            ':pts'   => $netPoints,
            ':tier'  => $tierCode,
            ':uid'   => $userId,
            ':pts2'  => $netPoints,
            ':tier2' => $tierCode,
        ]);

        return [
            'net_points' => $netPoints,
            'tier_code'  => $tierCode,
            'tier_name'  => $tierName,
        ];
    }
}

if (!function_exists('boGetUserLoyaltySummary')) {
    /**
     * Tổng hợp điểm thưởng & hạng thành viên chuẩn xác từ LICH_SU_DIEM_THUONG,
     * đồng bộ nhất quán với NGUOIDUNG.{Diem_Tich_Luy, Cap_Thanh_Vien}.
     *
     * Công thức số dư ròng: net_points = GREATEST(0, earned - redeemed + refunded + admin_adjust).
     *
     * @return array<string, mixed>
     */
    function boGetUserLoyaltySummary(PDO $db, int $userId): array
    {
        $tiers = boGetMemberTierConfig($db);
        $anyCommercialActive = false;
        foreach ($tiers as $tRow) {
            if (!empty($tRow['kich_hoat']) && (!empty($tRow['discount_active']) || !empty($tRow['cancel_policy_active']))) {
                $anyCommercialActive = true;
                break;
            }
        }

        $baseResolved = boResolveTierFromPoints($tiers, 0);
        $baseTier     = $baseResolved['current'];

        if ($userId <= 0) {
            return [
                'user_id'                    => 0,
                'net_points'                 => 0,
                'available_points'           => 0,
                'diem_tich_luy'              => 0,
                'earned_points'              => 0,
                'redeemed_points'            => 0,
                'refunded_points'            => 0,
                'adjusted_points'            => 0,
                'net_redeemed_points'        => 0,
                'ledger_count'               => 0,
                'completed_bookings_count'   => 0,
                'total_completed_spent'      => 0.0,
                'tier_code'                  => (string)$baseTier['ma_hang'],
                'cap_thanh_vien'             => (string)$baseTier['ma_hang'],
                'tier_name'                  => (string)$baseTier['ten_hien_thi'],
                'tier_short_name'            => (string)$baseTier['short_name'],
                'tier_color'                 => (string)$baseTier['color'],
                'tier_icon'                  => (string)$baseTier['icon'],
                'tier_badge_bg'              => (string)$baseTier['badge_bg'],
                'tier_config'                => $baseTier,
                'next_tier'                  => $baseResolved['next'],
                'points_to_next_tier'        => $baseResolved['points_to_next'],
                'progress_pct'               => $baseResolved['progress_pct'],
                'tiers'                      => $tiers,
                'tier_commercial_active'     => (bool)$baseTier['kich_hoat'],
                'tier_discount_active'       => (bool)$baseTier['discount_active'],
                'tier_cancel_policy_active'  => (bool)$baseTier['cancel_policy_active'],
                'any_tier_commercial_active' => $anyCommercialActive,
                'earn_vnd_per_point'         => BO_LOYALTY_EARN_VND_PER_POINT,
                'redeem_vnd_per_point'       => BO_LOYALTY_REDEEM_VND_PER_POINT,
                'recent_ledger'              => [],
                'db_synced'                  => false,
            ];
        }

        $earnedPoints   = 0;
        $redeemedPoints = 0;
        $refundedPoints = 0;
        $adjustedPoints = 0;
        $rawLedgerSum   = 0;
        $ledgerCount    = 0;
        $recentLedger   = [];

        try {
            $stAgg = $db->prepare("
                SELECT
                    COALESCE(SUM(CASE WHEN Loai_Giao_Dich IN ('earn_booking','migration_backfill') AND So_Diem > 0 THEN So_Diem ELSE 0 END), 0) AS earned_pts,
                    COALESCE(SUM(CASE WHEN Loai_Giao_Dich = 'redeem_booking' THEN ABS(So_Diem) ELSE 0 END), 0) AS redeemed_pts,
                    COALESCE(SUM(CASE WHEN Loai_Giao_Dich = 'refund_cancel' AND So_Diem > 0 THEN So_Diem ELSE 0 END), 0) AS refunded_pts,
                    COALESCE(SUM(CASE WHEN Loai_Giao_Dich = 'admin_adjust' THEN So_Diem ELSE 0 END), 0) AS adjusted_pts,
                    COALESCE(SUM(So_Diem), 0) AS raw_sum,
                    COUNT(*) AS cnt
                FROM LICH_SU_DIEM_THUONG
                WHERE Ma_Nguoi_Dung = :uid
            ");
            $stAgg->execute([':uid' => $userId]);
            $agg = $stAgg->fetch(PDO::FETCH_ASSOC);
            if ($agg) {
                $earnedPoints   = (int)$agg['earned_pts'];
                $redeemedPoints = (int)$agg['redeemed_pts'];
                $refundedPoints = (int)$agg['refunded_pts'];
                $adjustedPoints = (int)$agg['adjusted_pts'];
                $rawLedgerSum   = (int)$agg['raw_sum'];
                $ledgerCount    = (int)$agg['cnt'];
            }

            $stRecent = $db->prepare("
                SELECT l.Ma_Giao_Dich_Diem, l.Ma_Nguoi_Dung, l.Ma_Dat_Phong,
                       l.Loai_Giao_Dich, l.So_Diem, l.So_Du_Sau, l.Mo_Ta,
                       l.Nguoi_Thuc_Hien, l.Ngay_Tao,
                       dp.Ma_Don_Dat_Phong, dp.Ngay_Nhan_Phong, dp.Ngay_Tra_Phong, dp.So_Dem, dp.Tong_Tien,
                       ks.Ten_Khach_San
                FROM LICH_SU_DIEM_THUONG l
                LEFT JOIN DATPHONG dp ON dp.Ma_Dat_Phong = l.Ma_Dat_Phong
                LEFT JOIN KHACHSAN ks ON ks.Ma_Khach_San = dp.Ma_Khach_San
                WHERE l.Ma_Nguoi_Dung = :uid
                ORDER BY l.Ngay_Tao DESC, l.Ma_Giao_Dich_Diem DESC
                LIMIT 100
            ");
            $stRecent->execute([':uid' => $userId]);
            $recentLedger = $stRecent->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $e) {
            error_log('[BookingOne][loyalty] boGetUserLoyaltySummary ledger query failed: ' . $e->getMessage());
        }

        // Thống kê chi tiêu thực tế trên các đơn đã hoàn tất lưu trú & thanh toán
        $completedBookingsCount = 0;
        $totalCompletedSpent    = 0.0;
        try {
            $stSpent = $db->prepare("
                SELECT dp.Ma_Dat_Phong, dp.Tong_Tien,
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
                WHERE dp.Ma_Nguoi_Dung = :uid
                  AND dp.Trang_Thai_Dat_Phong = 'da_tra_phong'
                  AND dp.Trang_Thai_Thanh_Toan = 'da_thanh_toan'
            ");
            $stSpent->execute([':uid' => $userId]);
            foreach ($stSpent->fetchAll(PDO::FETCH_ASSOC) as $sr) {
                $bookingTotal  = max(0.0, (float)($sr['Tong_Tien'] ?? 0));
                $ttPaid        = max(0.0, (float)($sr['Tong_Thanh_Toan_TT'] ?? 0));
                $refunded      = max(0.0, (float)($sr['Tong_Da_Hoan'] ?? 0));
                $effectivePaid = ($ttPaid > 0.0) ? min($bookingTotal, $ttPaid) : $bookingTotal;
                $netPaid       = max(0.0, $effectivePaid - $refunded);
                $totalCompletedSpent += $netPaid;
                $completedBookingsCount++;
            }
        } catch (Throwable $e) {
            // Non-fatal metric
        }

        $netPoints = max(0, $rawLedgerSum);
        $resolved  = boResolveTierFromPoints($tiers, $netPoints);
        $curTier   = $resolved['current'];
        $tierCode  = (string)$curTier['ma_hang'];

        // Tự động đồng bộ an toàn cột NGUOIDUNG.Diem_Tich_Luy & Cap_Thanh_Vien nếu phát hiện lệch
        $dbSynced = true;
        try {
            $stUser = $db->prepare('SELECT Diem_Tich_Luy, Cap_Thanh_Vien FROM NGUOIDUNG WHERE Ma_Nguoi_Dung = :uid LIMIT 1');
            $stUser->execute([':uid' => $userId]);
            $uRow = $stUser->fetch(PDO::FETCH_ASSOC);
            if ($uRow) {
                $storedPts  = (int)($uRow['Diem_Tich_Luy'] ?? 0);
                $storedTier = strtolower(trim((string)($uRow['Cap_Thanh_Vien'] ?? 'bronze')));
                if ($storedPts !== $netPoints || $storedTier !== $tierCode) {
                    try {
                        $db->prepare('UPDATE NGUOIDUNG SET Diem_Tich_Luy = :pts, Cap_Thanh_Vien = :tier WHERE Ma_Nguoi_Dung = :uid')
                           ->execute([':pts' => $netPoints, ':tier' => $tierCode, ':uid' => $userId]);
                    } catch (Throwable $syncErr) {
                        // Read-only connection (e.g. AI RO user) — skip silent write without failing
                        $dbSynced = false;
                    }
                }
            }
        } catch (Throwable $e) {
            $dbSynced = false;
        }

        return [
            'user_id'                    => $userId,
            'net_points'                 => $netPoints,
            'available_points'           => $netPoints,
            'diem_tich_luy'              => $netPoints,
            'earned_points'              => $earnedPoints,
            'redeemed_points'            => $redeemedPoints,
            'refunded_points'            => $refundedPoints,
            'adjusted_points'            => $adjustedPoints,
            'net_redeemed_points'        => max(0, $redeemedPoints - $refundedPoints),
            'ledger_count'               => $ledgerCount,
            'completed_bookings_count'   => $completedBookingsCount,
            'total_completed_spent'      => round($totalCompletedSpent, 2),
            'tier_code'                  => $tierCode,
            'cap_thanh_vien'             => $tierCode,
            'tier_name'                  => (string)$curTier['ten_hien_thi'],
            'tier_short_name'            => (string)$curTier['short_name'],
            'tier_color'                 => (string)$curTier['color'],
            'tier_icon'                  => (string)$curTier['icon'],
            'tier_badge_bg'              => (string)$curTier['badge_bg'],
            'tier_config'                => $curTier,
            'next_tier'                  => $resolved['next'],
            'points_to_next_tier'        => $resolved['points_to_next'],
            'progress_pct'               => $resolved['progress_pct'],
            'tiers'                      => $tiers,
            'tier_commercial_active'     => (bool)$curTier['kich_hoat'],
            'tier_discount_active'       => (bool)$curTier['discount_active'],
            'tier_cancel_policy_active'  => (bool)$curTier['cancel_policy_active'],
            'any_tier_commercial_active' => $anyCommercialActive,
            'earn_vnd_per_point'         => BO_LOYALTY_EARN_VND_PER_POINT,
            'redeem_vnd_per_point'       => BO_LOYALTY_REDEEM_VND_PER_POINT,
            'recent_ledger'              => $recentLedger,
            'db_synced'                  => $dbSynced,
        ];
    }
}

if (!function_exists('boEvaluateTierDiscountForBooking')) {
    /**
     * Đánh giá chiết khấu theo hạng thành viên dựa hoàn toàn vào CAU_HINH_HANG_THANH_VIEN.
     * BẮT BUỘC trả về discount_amount = 0.0 khi Kich_Hoat = 0 hoặc Kich_Hoat_Giam_Gia = 0.
     *
     * @return array<string, mixed>
     */
    function boEvaluateTierDiscountForBooking(PDO $db, int $userId, float $taxableBase): array
    {
        $base = round(max(0.0, $taxableBase), 2);
        if ($userId <= 0 || $base <= 0.0) {
            return [
                'eligible'           => false,
                'applied'            => false,
                'user_id'            => max(0, $userId),
                'tier_code'          => 'bronze',
                'tier_name'          => 'Thành viên Đồng',
                'kich_hoat'          => false,
                'kich_hoat_giam_gia' => false,
                'taxable_base'       => $base,
                'discount_percent'   => 0.0,
                'max_discount_cap'   => 0.0,
                'discount_amount'    => 0.0,
                'reason'             => $userId <= 0 ? 'guest_user' : 'zero_base',
                'label'              => '',
                'message'            => $userId <= 0 ? 'Khách chưa đăng nhập.' : 'Giá trị tính giảm bằng 0.',
            ];
        }

        $summary  = boGetUserLoyaltySummary($db, $userId);
        $tier     = (array)($summary['tier_config'] ?? []);
        $tierCode = (string)($tier['ma_hang'] ?? 'bronze');
        $tierName = (string)($tier['ten_hien_thi'] ?? 'Thành viên Đồng');
        $kichHoat = !empty($tier['kich_hoat']);
        $khGiam   = !empty($tier['kich_hoat_giam_gia']);
        $rate     = round(max(0.0, min(BO_LOYALTY_MAX_TIER_DISCOUNT_PCT, (float)($tier['ty_le_giam_gia'] ?? 0.0))), 2);
        $cap      = round(max(0.0, (float)($tier['giam_toi_da'] ?? 0.0)), 2);

        if (!$kichHoat || !$khGiam || $rate <= 0.0) {
            $reason = !$kichHoat
                ? 'tier_inactive'
                : (!$khGiam ? 'tier_discount_disabled' : 'zero_rate');
            return [
                'eligible'           => false,
                'applied'            => false,
                'user_id'            => $userId,
                'tier_code'          => $tierCode,
                'tier_name'          => $tierName,
                'kich_hoat'          => $kichHoat,
                'kich_hoat_giam_gia' => $khGiam,
                'taxable_base'       => $base,
                'discount_percent'   => 0.0,
                'max_discount_cap'   => $cap,
                'discount_amount'    => 0.0,
                'reason'             => $reason,
                'label'              => '',
                'message'            => 'Ưu đãi giảm giá theo hạng thành viên chưa được Quản trị viên kích hoạt.',
            ];
        }

        $rawDiscount = round($base * ($rate / 100.0));
        if ($cap > 0.0) {
            $rawDiscount = min($rawDiscount, $cap);
        }
        $discountAmount = round(min($base, max(0.0, $rawDiscount)), 2);
        $rateLabel      = rtrim(rtrim(number_format($rate, 2, '.', ''), '0'), '.');

        return [
            'eligible'           => $discountAmount > 0.0,
            'applied'            => $discountAmount > 0.0,
            'user_id'            => $userId,
            'tier_code'          => $tierCode,
            'tier_name'          => $tierName,
            'kich_hoat'          => true,
            'kich_hoat_giam_gia' => true,
            'taxable_base'       => $base,
            'discount_percent'   => $rate,
            'max_discount_cap'   => $cap,
            'discount_amount'    => $discountAmount,
            'reason'             => $discountAmount > 0.0 ? 'applied' : 'zero_amount',
            'label'              => "Ưu đãi {$tierName} (-{$rateLabel}%)",
            'message'            => "Áp dụng ưu đãi giảm {$rateLabel}% cho {$tierName}"
                . ($cap > 0.0 ? (' (tối đa ' . number_format($cap, 0, ',', '.') . ' ₫)') : '') . '.',
        ];
    }
}

if (!function_exists('boEvaluateTierCancelPolicy')) {
    /**
     * Đánh giá chính sách hủy phòng ưu đãi theo hạng từ CAU_HINH_HANG_THANH_VIEN.
     * BẮT BUỘC quay về chính sách hủy tiêu chuẩn của khách sạn khi Kich_Hoat = 0 hoặc Kich_Hoat_Chinh_Sach_Huy = 0.
     *
     * @return array<string, mixed>
     */
    function boEvaluateTierCancelPolicy(PDO $db, int $userId): array
    {
        if ($userId <= 0) {
            return [
                'active'                   => false,
                'fallback_to_baseline'     => true,
                'user_id'                  => 0,
                'tier_code'                => 'bronze',
                'tier_name'                => 'Thành viên Đồng',
                'kich_hoat'                => false,
                'kich_hoat_chinh_sach_huy' => false,
                'extra_free_cancel_hours'  => 0,
                'gio_huy_mien_phi_them'    => 0,
                'gio_mien_phi_huy'         => 0,
                'preferential_refund_pct'  => null,
                'ty_le_hoan_tien_uu_dai'   => null,
                'description'              => 'Áp dụng chính sách hủy tiêu chuẩn của khách sạn.',
            ];
        }

        $summary   = boGetUserLoyaltySummary($db, $userId);
        $tier      = (array)($summary['tier_config'] ?? []);
        $tierCode  = (string)($tier['ma_hang'] ?? 'bronze');
        $tierName  = (string)($tier['ten_hien_thi'] ?? 'Thành viên Đồng');
        $kichHoat  = !empty($tier['kich_hoat']);
        $khHuy     = !empty($tier['kich_hoat_chinh_sach_huy']);
        $extraHrs  = max(0, min(720, (int)($tier['gio_huy_mien_phi_them'] ?? 0)));
        $prefPct   = $tier['ty_le_hoan_tien_uu_dai'] ?? null;
        $prefPct   = ($prefPct !== null && $prefPct !== '') ? round(max(0.0, min(100.0, (float)$prefPct)), 2) : null;

        if (!$kichHoat || !$khHuy || ($extraHrs === 0 && $prefPct === null)) {
            return [
                'active'                   => false,
                'fallback_to_baseline'     => true,
                'user_id'                  => $userId,
                'tier_code'                => $tierCode,
                'tier_name'                => $tierName,
                'kich_hoat'                => $kichHoat,
                'kich_hoat_chinh_sach_huy' => $khHuy,
                'extra_free_cancel_hours'  => 0,
                'gio_huy_mien_phi_them'    => 0,
                'gio_mien_phi_huy'         => 0,
                'preferential_refund_pct'  => null,
                'ty_le_hoan_tien_uu_dai'   => null,
                'description'              => 'Áp dụng chính sách hủy tiêu chuẩn của khách sạn (ưu đãi hủy theo hạng chưa kích hoạt).',
            ];
        }

        $parts = [];
        if ($extraHrs > 0) {
            $parts[] = "gia hạn thêm {$extraHrs} giờ cho mốc hủy miễn phí";
        }
        if ($prefPct !== null) {
            $pctStr  = rtrim(rtrim(number_format($prefPct, 2, '.', ''), '0'), '.');
            $parts[] = "tỷ lệ hoàn tiền ưu đãi tối thiểu {$pctStr}% khi hủy muộn";
        }

        return [
            'active'                   => true,
            'fallback_to_baseline'     => false,
            'user_id'                  => $userId,
            'tier_code'                => $tierCode,
            'tier_name'                => $tierName,
            'kich_hoat'                => true,
            'kich_hoat_chinh_sach_huy' => true,
            'extra_free_cancel_hours'  => $extraHrs,
            'gio_huy_mien_phi_them'    => $extraHrs,
            'gio_mien_phi_huy'         => $extraHrs,
            'preferential_refund_pct'  => $prefPct,
            'ty_le_hoan_tien_uu_dai'   => $prefPct,
            'description'              => "Ưu đãi hủy {$tierName}: " . implode('; ', $parts) . '.',
        ];
    }
}

if (!function_exists('boAwardLoyaltyPointsForCompletedBooking')) {
    /**
     * Cộng điểm thưởng idempotent cho đơn đã hoàn tất lưu trú & thanh toán (da_tra_phong + da_thanh_toan).
     * Chống cộng trùng tuyệt đối nhờ UNIQUE KEY uk_lsdt_booking_type (Ma_Dat_Phong, Loai_Giao_Dich).
     *
     * @return array<string, mixed>
     */
    function boAwardLoyaltyPointsForCompletedBooking(PDO $db, int $bookingId, ?int $actorId = null): array
    {
        if ($bookingId <= 0) {
            return [
                'success'         => false,
                'awarded'         => false,
                'idempotent_skip' => false,
                'booking_id'      => $bookingId,
                'user_id'         => 0,
                'points'          => 0,
                'new_balance'     => 0,
                'reason'          => 'invalid_booking_id',
                'message'         => 'Mã đơn đặt phòng không hợp lệ.',
            ];
        }

        $startedTx = !$db->inTransaction();
        if ($startedTx) {
            $db->beginTransaction();
        }

        try {
            $stDp = $db->prepare("
                SELECT Ma_Dat_Phong, Ma_Don_Dat_Phong, Ma_Nguoi_Dung,
                       Trang_Thai_Dat_Phong, Trang_Thai_Thanh_Toan, Tong_Tien
                FROM DATPHONG
                WHERE Ma_Dat_Phong = :id
                LIMIT 1
                FOR UPDATE
            ");
            $stDp->execute([':id' => $bookingId]);
            $dp = $stDp->fetch(PDO::FETCH_ASSOC);

            if (!$dp) {
                if ($startedTx) {
                    $db->rollBack();
                }
                return [
                    'success'         => false,
                    'awarded'         => false,
                    'idempotent_skip' => false,
                    'booking_id'      => $bookingId,
                    'user_id'         => 0,
                    'points'          => 0,
                    'new_balance'     => 0,
                    'reason'          => 'booking_not_found',
                    'message'         => 'Không tìm thấy đơn đặt phòng.',
                ];
            }

            $userId = (int)($dp['Ma_Nguoi_Dung'] ?? 0);
            if ($userId <= 0) {
                if ($startedTx) {
                    $db->commit();
                }
                return [
                    'success'         => true,
                    'awarded'         => false,
                    'idempotent_skip' => false,
                    'booking_id'      => $bookingId,
                    'user_id'         => 0,
                    'points'          => 0,
                    'new_balance'     => 0,
                    'reason'          => 'guest_booking_no_account',
                    'message'         => 'Đơn đặt khách vãng lai không gắn tài khoản thành viên.',
                ];
            }

            $stStatus = (string)($dp['Trang_Thai_Dat_Phong'] ?? '');
            $payStat  = (string)($dp['Trang_Thai_Thanh_Toan'] ?? '');
            if ($stStatus !== 'da_tra_phong' || $payStat !== 'da_thanh_toan') {
                if ($startedTx) {
                    $db->commit();
                }
                return [
                    'success'         => false,
                    'awarded'         => false,
                    'idempotent_skip' => false,
                    'booking_id'      => $bookingId,
                    'user_id'         => $userId,
                    'points'          => 0,
                    'new_balance'     => 0,
                    'reason'          => 'not_eligible',
                    'message'         => 'Chỉ cộng điểm thưởng khi đơn ở trạng thái Đã trả phòng và Đã thanh toán.',
                ];
            }

            // Khóa hàng NGUOIDUNG chống race condition cập nhật số dư song song
            $stUser = $db->prepare('SELECT Ma_Nguoi_Dung, Diem_Tich_Luy, Cap_Thanh_Vien FROM NGUOIDUNG WHERE Ma_Nguoi_Dung = :uid LIMIT 1 FOR UPDATE');
            $stUser->execute([':uid' => $userId]);
            $uRow = $stUser->fetch(PDO::FETCH_ASSOC);
            if (!$uRow) {
                if ($startedTx) {
                    $db->rollBack();
                }
                return [
                    'success'         => false,
                    'awarded'         => false,
                    'idempotent_skip' => false,
                    'booking_id'      => $bookingId,
                    'user_id'         => $userId,
                    'points'          => 0,
                    'new_balance'     => 0,
                    'reason'          => 'user_not_found',
                    'message'         => 'Không tìm thấy tài khoản người dùng.',
                ];
            }

            // Kiểm tra idempotent trước khi chèn
            $stExist = $db->prepare("
                SELECT Ma_Giao_Dich_Diem, So_Diem, So_Du_Sau
                FROM LICH_SU_DIEM_THUONG
                WHERE Ma_Dat_Phong = :dp_id
                  AND Loai_Giao_Dich = 'earn_booking'
                LIMIT 1
            ");
            $stExist->execute([':dp_id' => $bookingId]);
            $existing = $stExist->fetch(PDO::FETCH_ASSOC);
            if ($existing) {
                $synced = boSyncUserLoyaltySnapshotLocked($db, $userId);
                if ($startedTx) {
                    $db->commit();
                }
                return [
                    'success'         => true,
                    'awarded'         => false,
                    'idempotent_skip' => true,
                    'booking_id'      => $bookingId,
                    'user_id'         => $userId,
                    'points'          => (int)$existing['So_Diem'],
                    'new_balance'     => $synced['net_points'],
                    'tier_code'       => $synced['tier_code'],
                    'tier_name'       => $synced['tier_name'],
                    'ledger_id'       => (int)$existing['Ma_Giao_Dich_Diem'],
                    'reason'          => 'already_awarded',
                    'message'         => 'Đơn đặt phòng này đã được cộng điểm thưởng trước đó.',
                ];
            }

            // Tính thanh toán thực tế sau hoàn tiền (khớp 100% với migration backfill Stage 2A)
            $stPaid = $db->prepare("SELECT COALESCE(SUM(So_Tien), 0) FROM THANHTOAN WHERE Ma_Dat_Phong = :id AND Trang_Thai = 'thanh_cong'");
            $stPaid->execute([':id' => $bookingId]);
            $ttPaid = max(0.0, (float)$stPaid->fetchColumn());

            $stRef = $db->prepare("SELECT COALESCE(SUM(So_Tien_Hoan_Thuc_Te), 0) FROM HOANTIEN WHERE Ma_Dat_Phong = :id AND Trang_Thai = 'da_hoan_tien'");
            $stRef->execute([':id' => $bookingId]);
            $refunded = max(0.0, (float)$stRef->fetchColumn());

            $bookingTotal  = max(0.0, (float)($dp['Tong_Tien'] ?? 0));
            $effectivePaid = ($ttPaid > 0.0) ? min($bookingTotal, $ttPaid) : $bookingTotal;
            $netPaid       = max(0.0, $effectivePaid - $refunded);
            $points        = (int)floor($netPaid / BO_LOYALTY_EARN_VND_PER_POINT);

            if ($points <= 0) {
                $synced = boSyncUserLoyaltySnapshotLocked($db, $userId);
                if ($startedTx) {
                    $db->commit();
                }
                return [
                    'success'         => true,
                    'awarded'         => false,
                    'idempotent_skip' => false,
                    'booking_id'      => $bookingId,
                    'user_id'         => $userId,
                    'points'          => 0,
                    'new_balance'     => $synced['net_points'],
                    'tier_code'       => $synced['tier_code'],
                    'tier_name'       => $synced['tier_name'],
                    'reason'          => 'zero_points',
                    'message'         => 'Giá trị thanh toán thực chưa đủ 10.000 ₫ để tích điểm.',
                ];
            }

            $stCurBal = $db->prepare('SELECT COALESCE(SUM(So_Diem), 0) FROM LICH_SU_DIEM_THUONG WHERE Ma_Nguoi_Dung = :uid FOR UPDATE');
            $stCurBal->execute([':uid' => $userId]);
            $curBal   = max(0, (int)$stCurBal->fetchColumn());
            $nextBal  = $curBal + $points;
            $dpCode   = trim((string)($dp['Ma_Don_Dat_Phong'] ?? '')) ?: ('#' . $bookingId);
            $safeActor = ($actorId !== null && $actorId > 0) ? $actorId : null;

            $stIns = $db->prepare("
                INSERT IGNORE INTO LICH_SU_DIEM_THUONG
                    (Ma_Nguoi_Dung, Ma_Dat_Phong, Loai_Giao_Dich, So_Diem, So_Du_Sau, Mo_Ta, Nguoi_Thuc_Hien, Ngay_Tao)
                VALUES
                    (:uid, :dp_id, 'earn_booking', :pts, :bal, :desc, :actor, NOW())
            ");
            $stIns->execute([
                ':uid'   => $userId,
                ':dp_id' => $bookingId,
                ':pts'   => $points,
                ':bal'   => $nextBal,
                ':desc'  => mb_substr("Tích điểm đơn hoàn tất {$dpCode}", 0, 255, 'UTF-8'),
                ':actor' => $safeActor,
            ]);

            if ($stIns->rowCount() === 0) {
                $synced = boSyncUserLoyaltySnapshotLocked($db, $userId);
                if ($startedTx) {
                    $db->commit();
                }
                return [
                    'success'         => true,
                    'awarded'         => false,
                    'idempotent_skip' => true,
                    'booking_id'      => $bookingId,
                    'user_id'         => $userId,
                    'points'          => $points,
                    'new_balance'     => $synced['net_points'],
                    'tier_code'       => $synced['tier_code'],
                    'tier_name'       => $synced['tier_name'],
                    'reason'          => 'already_awarded_race',
                    'message'         => 'Đơn đặt phòng này đã được cộng điểm thưởng trước đó.',
                ];
            }

            $ledgerId = (int)$db->lastInsertId();
            $synced   = boSyncUserLoyaltySnapshotLocked($db, $userId);

            if ($startedTx) {
                $db->commit();
            }

            return [
                'success'          => true,
                'awarded'          => true,
                'idempotent_skip'  => false,
                'booking_id'       => $bookingId,
                'user_id'          => $userId,
                'points'           => $points,
                'net_paid'         => round($netPaid, 2),
                'previous_balance' => $curBal,
                'new_balance'      => $synced['net_points'],
                'tier_code'        => $synced['tier_code'],
                'tier_name'        => $synced['tier_name'],
                'ledger_id'        => $ledgerId,
                'reason'           => 'awarded',
                'message'          => "Đã cộng +{$points} điểm thưởng cho đơn {$dpCode}.",
            ];
        } catch (Throwable $e) {
            if ($startedTx && $db->inTransaction()) {
                $db->rollBack();
            }
            error_log('[BookingOne][loyalty] boAwardLoyaltyPointsForCompletedBooking error: ' . $e->getMessage());
            return [
                'success'         => false,
                'awarded'         => false,
                'idempotent_skip' => false,
                'booking_id'      => $bookingId,
                'user_id'         => 0,
                'points'          => 0,
                'new_balance'     => 0,
                'reason'          => 'db_error',
                'message'         => 'Không thể cộng điểm thưởng do lỗi hệ thống.',
            ];
        }
    }
}

if (!function_exists('boRedeemLoyaltyPointsForBooking')) {
    /**
     * Đổi điểm thưởng cho đơn đặt phòng một cách nguyên tử (FOR UPDATE), ngăn tuyệt đối số dư âm
     * và idempotent theo UNIQUE KEY uk_lsdt_booking_type (Ma_Dat_Phong, 'redeem_booking').
     *
     * @return array<string, mixed>
     */
    function boRedeemLoyaltyPointsForBooking(PDO $db, int $userId, int $bookingId, int $points): array
    {
        if ($userId <= 0 || $bookingId <= 0 || $points <= 0) {
            return [
                'success'          => false,
                'redeemed'         => false,
                'idempotent_skip'  => false,
                'user_id'          => max(0, $userId),
                'booking_id'       => max(0, $bookingId),
                'points'           => 0,
                'points_redeemed'  => 0,
                'discount_vnd'     => 0.0,
                'new_balance'      => 0,
                'reason'           => 'invalid_input',
                'message'          => 'Thông tin đổi điểm thưởng không hợp lệ.',
            ];
        }

        $startedTx = !$db->inTransaction();
        if ($startedTx) {
            $db->beginTransaction();
        }

        try {
            // Khóa hàng NGUOIDUNG FOR UPDATE ngăn concurrent double-spend
            $stUser = $db->prepare('SELECT Ma_Nguoi_Dung, Diem_Tich_Luy, Cap_Thanh_Vien FROM NGUOIDUNG WHERE Ma_Nguoi_Dung = :uid LIMIT 1 FOR UPDATE');
            $stUser->execute([':uid' => $userId]);
            $uRow = $stUser->fetch(PDO::FETCH_ASSOC);
            if (!$uRow) {
                if ($startedTx) {
                    $db->rollBack();
                }
                return [
                    'success'         => false,
                    'redeemed'        => false,
                    'idempotent_skip' => false,
                    'user_id'         => $userId,
                    'booking_id'      => $bookingId,
                    'points'          => 0,
                    'points_redeemed' => 0,
                    'discount_vnd'    => 0.0,
                    'new_balance'     => 0,
                    'reason'          => 'user_not_found',
                    'message'         => 'Không tìm thấy tài khoản người dùng.',
                ];
            }

            // Kiểm tra idempotent: đơn này đã từng đổi điểm chưa?
            $stExist = $db->prepare("
                SELECT Ma_Giao_Dich_Diem, So_Diem, So_Du_Sau
                FROM LICH_SU_DIEM_THUONG
                WHERE Ma_Dat_Phong = :dp_id
                  AND Loai_Giao_Dich = 'redeem_booking'
                LIMIT 1
            ");
            $stExist->execute([':dp_id' => $bookingId]);
            $existing = $stExist->fetch(PDO::FETCH_ASSOC);
            if ($existing) {
                $existingPts = abs((int)$existing['So_Diem']);
                $synced      = boSyncUserLoyaltySnapshotLocked($db, $userId);
                if ($startedTx) {
                    $db->commit();
                }
                return [
                    'success'         => true,
                    'redeemed'        => false,
                    'idempotent_skip' => true,
                    'user_id'         => $userId,
                    'booking_id'      => $bookingId,
                    'points'          => $existingPts,
                    'points_redeemed' => $existingPts,
                    'discount_vnd'    => round($existingPts * BO_LOYALTY_REDEEM_VND_PER_POINT, 2),
                    'new_balance'     => $synced['net_points'],
                    'tier_code'       => $synced['tier_code'],
                    'ledger_id'       => (int)$existing['Ma_Giao_Dich_Diem'],
                    'reason'          => 'already_redeemed',
                    'message'         => 'Đơn đặt phòng này đã ghi nhận giao dịch đổi điểm trước đó.',
                ];
            }

            // Tính số dư khả dụng chính xác từ sổ cái có khóa FOR UPDATE
            $stBal = $db->prepare('SELECT COALESCE(SUM(So_Diem), 0) FROM LICH_SU_DIEM_THUONG WHERE Ma_Nguoi_Dung = :uid FOR UPDATE');
            $stBal->execute([':uid' => $userId]);
            $available = max(0, (int)$stBal->fetchColumn());

            if ($points > $available) {
                if ($startedTx) {
                    $db->rollBack();
                }
                return [
                    'success'          => false,
                    'redeemed'         => false,
                    'idempotent_skip'  => false,
                    'user_id'          => $userId,
                    'booking_id'       => $bookingId,
                    'points'           => 0,
                    'points_redeemed'  => 0,
                    'requested_points' => $points,
                    'available_points' => $available,
                    'discount_vnd'     => 0.0,
                    'new_balance'      => $available,
                    'reason'           => 'insufficient_points',
                    'message'          => "Số dư điểm thưởng không đủ (khả dụng: {$available} điểm, yêu cầu: {$points} điểm).",
                ];
            }

            $dpCode = '#' . $bookingId;
            $stDp   = $db->prepare('SELECT Ma_Don_Dat_Phong FROM DATPHONG WHERE Ma_Dat_Phong = :id LIMIT 1');
            $stDp->execute([':id' => $bookingId]);
            $codeCol = $stDp->fetchColumn();
            if (is_string($codeCol) && trim($codeCol) !== '') {
                $dpCode = trim($codeCol);
            }

            $nextBal = $available - $points; // Guaranteed >= 0

            $stIns = $db->prepare("
                INSERT IGNORE INTO LICH_SU_DIEM_THUONG
                    (Ma_Nguoi_Dung, Ma_Dat_Phong, Loai_Giao_Dich, So_Diem, So_Du_Sau, Mo_Ta, Nguoi_Thuc_Hien, Ngay_Tao)
                VALUES
                    (:uid, :dp_id, 'redeem_booking', :neg_pts, :bal, :desc, :actor, NOW())
            ");
            $stIns->execute([
                ':uid'     => $userId,
                ':dp_id'   => $bookingId,
                ':neg_pts' => -$points,
                ':bal'     => $nextBal,
                ':desc'    => mb_substr("Đổi {$points} điểm thưởng cho đơn {$dpCode}", 0, 255, 'UTF-8'),
                ':actor'   => $userId,
            ]);

            if ($stIns->rowCount() === 0) {
                $synced = boSyncUserLoyaltySnapshotLocked($db, $userId);
                if ($startedTx) {
                    $db->commit();
                }
                return [
                    'success'         => true,
                    'redeemed'        => false,
                    'idempotent_skip' => true,
                    'user_id'         => $userId,
                    'booking_id'      => $bookingId,
                    'points'          => $points,
                    'points_redeemed' => $points,
                    'discount_vnd'    => round($points * BO_LOYALTY_REDEEM_VND_PER_POINT, 2),
                    'new_balance'     => $synced['net_points'],
                    'tier_code'       => $synced['tier_code'],
                    'reason'          => 'already_redeemed_race',
                    'message'         => 'Đơn đặt phòng này đã ghi nhận giao dịch đổi điểm trước đó.',
                ];
            }

            $ledgerId = (int)$db->lastInsertId();
            $synced   = boSyncUserLoyaltySnapshotLocked($db, $userId);

            if ($startedTx) {
                $db->commit();
            }

            return [
                'success'          => true,
                'redeemed'         => true,
                'idempotent_skip'  => false,
                'user_id'          => $userId,
                'booking_id'       => $bookingId,
                'points'           => $points,
                'points_redeemed'  => $points,
                'discount_vnd'     => round($points * BO_LOYALTY_REDEEM_VND_PER_POINT, 2),
                'previous_balance' => $available,
                'new_balance'      => $synced['net_points'],
                'tier_code'        => $synced['tier_code'],
                'tier_name'        => $synced['tier_name'],
                'ledger_id'        => $ledgerId,
                'reason'           => 'redeemed',
                'message'          => "Đã đổi {$points} điểm thưởng cho đơn {$dpCode}.",
            ];
        } catch (Throwable $e) {
            if ($startedTx && $db->inTransaction()) {
                $db->rollBack();
            }
            error_log('[BookingOne][loyalty] boRedeemLoyaltyPointsForBooking error: ' . $e->getMessage());
            return [
                'success'         => false,
                'redeemed'        => false,
                'idempotent_skip' => false,
                'user_id'         => $userId,
                'booking_id'      => $bookingId,
                'points'          => 0,
                'points_redeemed' => 0,
                'discount_vnd'    => 0.0,
                'new_balance'     => 0,
                'reason'          => 'db_error',
                'message'         => 'Không thể trừ điểm thưởng do lỗi hệ thống.',
            ];
        }
    }
}

if (!function_exists('boRefundLoyaltyPointsOnCancel')) {
    /**
     * Tự động hoàn lại toàn bộ điểm đã đổi cho đơn đặt phòng khi bị hủy / từ chối / hết hạn giữ chỗ.
     * Idempotent tuyệt đối nhờ UNIQUE KEY uk_lsdt_booking_type (Ma_Dat_Phong, 'refund_cancel')
     * và chỉ hoàn số điểm thực tế đã bị trừ qua dòng 'redeem_booking' (ngăn hoàn khống).
     *
     * @return array<string, mixed>
     */
    function boRefundLoyaltyPointsOnCancel(PDO $db, int $bookingId, ?int $actorId = null, string $reason = ''): array
    {
        if ($bookingId <= 0) {
            return [
                'success'         => false,
                'refunded'        => false,
                'idempotent_skip' => false,
                'booking_id'      => $bookingId,
                'user_id'         => 0,
                'points'          => 0,
                'points_refunded' => 0,
                'new_balance'     => 0,
                'reason'          => 'invalid_booking_id',
                'message'         => 'Mã đơn đặt phòng không hợp lệ.',
            ];
        }

        $startedTx = !$db->inTransaction();
        if ($startedTx) {
            $db->beginTransaction();
        }

        try {
            // 1. Kiểm tra idempotent: đã hoàn điểm cho đơn này chưa?
            $stRefExist = $db->prepare("
                SELECT Ma_Giao_Dich_Diem, Ma_Nguoi_Dung, So_Diem, So_Du_Sau
                FROM LICH_SU_DIEM_THUONG
                WHERE Ma_Dat_Phong = :dp_id
                  AND Loai_Giao_Dich = 'refund_cancel'
                LIMIT 1
            ");
            $stRefExist->execute([':dp_id' => $bookingId]);
            $existingRefund = $stRefExist->fetch(PDO::FETCH_ASSOC);
            if ($existingRefund) {
                $uidExist = (int)$existingRefund['Ma_Nguoi_Dung'];
                $ptsExist = abs((int)$existingRefund['So_Diem']);
                $synced   = boSyncUserLoyaltySnapshotLocked($db, $uidExist);
                if ($startedTx) {
                    $db->commit();
                }
                return [
                    'success'         => true,
                    'refunded'        => false,
                    'idempotent_skip' => true,
                    'booking_id'      => $bookingId,
                    'user_id'         => $uidExist,
                    'points'          => $ptsExist,
                    'points_refunded' => $ptsExist,
                    'new_balance'     => $synced['net_points'],
                    'tier_code'       => $synced['tier_code'],
                    'ledger_id'       => (int)$existingRefund['Ma_Giao_Dich_Diem'],
                    'reason'          => 'already_refunded',
                    'message'         => 'Điểm thưởng của đơn đặt phòng này đã được hoàn lại trước đó.',
                ];
            }

            // 2. Tra cứu giao dịch redeem_booking thực tế của đơn
            $stRedeem = $db->prepare("
                SELECT Ma_Giao_Dich_Diem, Ma_Nguoi_Dung, So_Diem
                FROM LICH_SU_DIEM_THUONG
                WHERE Ma_Dat_Phong = :dp_id
                  AND Loai_Giao_Dich = 'redeem_booking'
                LIMIT 1
            ");
            $stRedeem->execute([':dp_id' => $bookingId]);
            $redeemRow = $stRedeem->fetch(PDO::FETCH_ASSOC);

            if (!$redeemRow) {
                if ($startedTx) {
                    $db->commit();
                }
                return [
                    'success'         => true,
                    'refunded'        => false,
                    'idempotent_skip' => false,
                    'booking_id'      => $bookingId,
                    'user_id'         => 0,
                    'points'          => 0,
                    'points_refunded' => 0,
                    'new_balance'     => 0,
                    'reason'          => 'no_points_redeemed',
                    'message'         => 'Đơn đặt phòng không có giao dịch đổi điểm thưởng cần hoàn lại.',
                ];
            }

            $userId         = (int)$redeemRow['Ma_Nguoi_Dung'];
            $pointsToRefund = abs((int)$redeemRow['So_Diem']);
            if ($userId <= 0 || $pointsToRefund <= 0) {
                if ($startedTx) {
                    $db->commit();
                }
                return [
                    'success'         => true,
                    'refunded'        => false,
                    'idempotent_skip' => false,
                    'booking_id'      => $bookingId,
                    'user_id'         => $userId,
                    'points'          => 0,
                    'points_refunded' => 0,
                    'new_balance'     => 0,
                    'reason'          => 'zero_points',
                    'message'         => 'Không có điểm thưởng hợp lệ cần hoàn lại.',
                ];
            }

            // 3. Khóa hàng NGUOIDUNG FOR UPDATE và kiểm tra lại trong khóa
            $stUser = $db->prepare('SELECT Ma_Nguoi_Dung FROM NGUOIDUNG WHERE Ma_Nguoi_Dung = :uid LIMIT 1 FOR UPDATE');
            $stUser->execute([':uid' => $userId]);
            if (!$stUser->fetchColumn()) {
                if ($startedTx) {
                    $db->rollBack();
                }
                return [
                    'success'         => false,
                    'refunded'        => false,
                    'idempotent_skip' => false,
                    'booking_id'      => $bookingId,
                    'user_id'         => $userId,
                    'points'          => 0,
                    'points_refunded' => 0,
                    'new_balance'     => 0,
                    'reason'          => 'user_not_found',
                    'message'         => 'Không tìm thấy tài khoản người dùng.',
                ];
            }

            $stCurBal = $db->prepare('SELECT COALESCE(SUM(So_Diem), 0) FROM LICH_SU_DIEM_THUONG WHERE Ma_Nguoi_Dung = :uid FOR UPDATE');
            $stCurBal->execute([':uid' => $userId]);
            $curBal  = max(0, (int)$stCurBal->fetchColumn());
            $nextBal = $curBal + $pointsToRefund;

            $dpCode = '#' . $bookingId;
            $stDp   = $db->prepare('SELECT Ma_Don_Dat_Phong FROM DATPHONG WHERE Ma_Dat_Phong = :id LIMIT 1');
            $stDp->execute([':id' => $bookingId]);
            $codeCol = $stDp->fetchColumn();
            if (is_string($codeCol) && trim($codeCol) !== '') {
                $dpCode = trim($codeCol);
            }

            $reasonClean = trim(preg_replace('/[\r\n\0]+/', ' ', $reason));
            $desc        = "Hoàn {$pointsToRefund} điểm thưởng do hủy/hết hạn đơn {$dpCode}"
                . ($reasonClean !== '' ? (' (' . $reasonClean . ')') : '');
            $safeActor   = ($actorId !== null && $actorId > 0) ? $actorId : null;

            $stIns = $db->prepare("
                INSERT IGNORE INTO LICH_SU_DIEM_THUONG
                    (Ma_Nguoi_Dung, Ma_Dat_Phong, Loai_Giao_Dich, So_Diem, So_Du_Sau, Mo_Ta, Nguoi_Thuc_Hien, Ngay_Tao)
                VALUES
                    (:uid, :dp_id, 'refund_cancel', :pts, :bal, :desc, :actor, NOW())
            ");
            $stIns->execute([
                ':uid'   => $userId,
                ':dp_id' => $bookingId,
                ':pts'   => $pointsToRefund,
                ':bal'   => $nextBal,
                ':desc'  => mb_substr($desc, 0, 255, 'UTF-8'),
                ':actor' => $safeActor,
            ]);

            if ($stIns->rowCount() === 0) {
                $synced = boSyncUserLoyaltySnapshotLocked($db, $userId);
                if ($startedTx) {
                    $db->commit();
                }
                return [
                    'success'         => true,
                    'refunded'        => false,
                    'idempotent_skip' => true,
                    'booking_id'      => $bookingId,
                    'user_id'         => $userId,
                    'points'          => $pointsToRefund,
                    'points_refunded' => $pointsToRefund,
                    'new_balance'     => $synced['net_points'],
                    'tier_code'       => $synced['tier_code'],
                    'reason'          => 'already_refunded_race',
                    'message'         => 'Điểm thưởng của đơn đặt phòng này đã được hoàn lại trước đó.',
                ];
            }

            $ledgerId = (int)$db->lastInsertId();
            $synced   = boSyncUserLoyaltySnapshotLocked($db, $userId);

            if ($startedTx) {
                $db->commit();
            }

            return [
                'success'          => true,
                'refunded'         => true,
                'idempotent_skip'  => false,
                'booking_id'       => $bookingId,
                'user_id'          => $userId,
                'points'           => $pointsToRefund,
                'points_refunded'  => $pointsToRefund,
                'previous_balance' => $curBal,
                'new_balance'      => $synced['net_points'],
                'tier_code'        => $synced['tier_code'],
                'tier_name'        => $synced['tier_name'],
                'ledger_id'        => $ledgerId,
                'reason'           => 'refunded',
                'message'          => "Đã tự động hoàn +{$pointsToRefund} điểm thưởng về tài khoản cho đơn {$dpCode}.",
            ];
        } catch (Throwable $e) {
            if ($startedTx && $db->inTransaction()) {
                $db->rollBack();
            }
            error_log('[BookingOne][loyalty] boRefundLoyaltyPointsOnCancel error: ' . $e->getMessage());
            return [
                'success'         => false,
                'refunded'        => false,
                'idempotent_skip' => false,
                'booking_id'      => $bookingId,
                'user_id'         => 0,
                'points'          => 0,
                'points_refunded' => 0,
                'new_balance'     => 0,
                'reason'          => 'db_error',
                'message'         => 'Không thể hoàn điểm thưởng do lỗi hệ thống.',
            ];
        }
    }
}

if (!function_exists('boSaveMemberTierConfig')) {
    /**
     * Lưu cấu hình một hoặc nhiều hạng thành viên trong CAU_HINH_HANG_THANH_VIEN (Admin Tổng / Super Admin).
     * Kiểm tra hợp lệ chặt chẽ, cập nhật nguyên tử và ghi nhận SECURITY_AUDIT_LOG.
     *
     * @param array<string, array<string, mixed>> $tiersByCode Map [ma_hang => payload]
     * @return array{success: bool, http_status: int, message: string, updated_tiers?: array<int, string>}
     */
    function boSaveMemberTierConfig(PDO $db, int $actorId, string $actorRole, array $tiersByCode): array
    {
        if (!in_array(strtolower(trim($actorRole)), ['admin', 'super_admin'], true)) {
            return [
                'success'     => false,
                'http_status' => 403,
                'message'     => 'Chỉ Quản trị viên Tổng (Admin) mới được phép cấu hình chính sách hạng thành viên.',
            ];
        }

        if (empty($tiersByCode)) {
            return [
                'success'     => false,
                'http_status' => 400,
                'message'     => 'Không có dữ liệu cấu hình hạng thành viên nào để lưu.',
            ];
        }

        $existingList = boGetMemberTierConfig($db);
        $existingMap  = [];
        foreach ($existingList as $row) {
            $existingMap[(string)$row['ma_hang']] = $row;
        }

        $validated = [];
        foreach ($tiersByCode as $rawCode => $in) {
            $code = strtolower(trim((string)$rawCode));
            if (!isset($existingMap[$code]) || !is_array($in)) {
                return [
                    'success'     => false,
                    'http_status' => 400,
                    'message'     => "Mã hạng thành viên không hợp lệ: {$code}.",
                ];
            }

            $cur = $existingMap[$code];

            $tenHienThi = trim((string)($in['ten_hien_thi'] ?? $cur['ten_hien_thi']));
            $tenHienThi = trim((string)preg_replace('/[\r\n\0]+/', ' ', $tenHienThi));
            if ($tenHienThi === '' || mb_strlen($tenHienThi, 'UTF-8') > 80) {
                return [
                    'success'     => false,
                    'http_status' => 400,
                    'message'     => "Tên hiển thị của hạng '{$code}' không được trống và tối đa 80 ký tự.",
                ];
            }

            $diemRaw = $in['diem_toi_thieu'] ?? $cur['diem_toi_thieu'];
            if (!is_numeric($diemRaw) || (int)$diemRaw < 0 || (int)$diemRaw > 10000000) {
                return [
                    'success'     => false,
                    'http_status' => 400,
                    'message'     => "Ngưỡng điểm tối thiểu của hạng '{$code}' phải là số nguyên từ 0 đến 10.000.000.",
                ];
            }
            $diemToiThieu = ($code === 'bronze') ? 0 : (int)$diemRaw;

            $kichHoat         = !empty($in['kich_hoat']) ? 1 : 0;
            $kichHoatGiamGia  = !empty($in['kich_hoat_giam_gia']) ? 1 : 0;
            $kichHoatHuy      = !empty($in['kich_hoat_chinh_sach_huy']) ? 1 : 0;

            $tyLeGiamRaw = trim((string)($in['ty_le_giam_gia'] ?? '0'));
            if ($tyLeGiamRaw === '' || !is_numeric($tyLeGiamRaw) || (float)$tyLeGiamRaw < 0.0 || (float)$tyLeGiamRaw > BO_LOYALTY_MAX_TIER_DISCOUNT_PCT) {
                return [
                    'success'     => false,
                    'http_status' => 400,
                    'message'     => "Tỷ lệ giảm giá của hạng '{$code}' phải từ 0% đến " . BO_LOYALTY_MAX_TIER_DISCOUNT_PCT . '%.',
                ];
            }
            $tyLeGiam = round((float)$tyLeGiamRaw, 2);

            $giamToiDaRaw = trim((string)($in['giam_toi_da'] ?? '0'));
            if ($giamToiDaRaw === '' || !is_numeric($giamToiDaRaw) || (float)$giamToiDaRaw < 0.0 || (float)$giamToiDaRaw > 50000000.0) {
                return [
                    'success'     => false,
                    'http_status' => 400,
                    'message'     => "Mức giảm tối đa của hạng '{$code}' phải từ 0 đến 50.000.000 ₫.",
                ];
            }
            $giamToiDa = round((float)$giamToiDaRaw, 2);

            // Chấp nhận cả tên cột chuẩn Gio_Huy_Mien_Phi_Them và alias gio_mien_phi_huy
            $gioHuyRaw = $in['gio_huy_mien_phi_them'] ?? ($in['gio_mien_phi_huy'] ?? $cur['gio_huy_mien_phi_them']);
            if ($gioHuyRaw === '' || !is_numeric($gioHuyRaw) || (int)$gioHuyRaw < 0 || (int)$gioHuyRaw > 168) {
                return [
                    'success'     => false,
                    'http_status' => 400,
                    'message'     => "Số giờ gia hạn hủy miễn phí của hạng '{$code}' phải từ 0 đến 168 giờ.",
                ];
            }
            $gioHuyThem = (int)$gioHuyRaw;

            $tyLeHoanRaw = isset($in['ty_le_hoan_tien_uu_dai']) ? trim((string)$in['ty_le_hoan_tien_uu_dai']) : '';
            $tyLeHoan    = null;
            if ($tyLeHoanRaw !== '') {
                if (!is_numeric($tyLeHoanRaw) || (float)$tyLeHoanRaw < 0.0 || (float)$tyLeHoanRaw > 100.0) {
                    return [
                        'success'     => false,
                        'http_status' => 400,
                        'message'     => "Tỷ lệ hoàn tiền ưu đãi của hạng '{$code}' phải từ 0% đến 100% (hoặc để trống).",
                    ];
                }
                $tyLeHoan = round((float)$tyLeHoanRaw, 2);
            }

            $moTa = trim((string)($in['mo_ta_quyen_loi'] ?? $cur['mo_ta_quyen_loi']));
            $moTa = trim((string)preg_replace('/[\r\n\0]+/', ' ', $moTa));
            if (mb_strlen($moTa, 'UTF-8') > 255) {
                return [
                    'success'     => false,
                    'http_status' => 400,
                    'message'     => "Mô tả quyền lợi của hạng '{$code}' tối đa 255 ký tự.",
                ];
            }

            $validated[$code] = [
                'ten_hien_thi'             => $tenHienThi,
                'diem_toi_thieu'           => $diemToiThieu,
                'kich_hoat'                => $kichHoat,
                'kich_hoat_giam_gia'       => $kichHoatGiamGia,
                'ty_le_giam_gia'           => $tyLeGiam,
                'giam_toi_da'              => $giamToiDa,
                'kich_hoat_chinh_sach_huy' => $kichHoatHuy,
                'gio_huy_mien_phi_them'    => $gioHuyThem,
                'ty_le_hoan_tien_uu_dai'   => $tyLeHoan,
                'mo_ta_quyen_loi'          => $moTa,
            ];
        }

        // Kiểm tra tính đơn điệu ngưỡng điểm giữa các hạng theo Thu_Tu
        $mergedThresholds = [];
        foreach ($existingList as $row) {
            $c = (string)$row['ma_hang'];
            $mergedThresholds[] = [
                'code' => $c,
                'min'  => isset($validated[$c]) ? $validated[$c]['diem_toi_thieu'] : (int)$row['diem_toi_thieu'],
            ];
        }
        for ($i = 1; $i < count($mergedThresholds); $i++) {
            if ($mergedThresholds[$i]['min'] <= $mergedThresholds[$i - 1]['min']) {
                return [
                    'success'     => false,
                    'http_status' => 400,
                    'message'     => "Ngưỡng điểm của hạng '{$mergedThresholds[$i]['code']}' ({$mergedThresholds[$i]['min']}) phải lớn hơn hạng '{$mergedThresholds[$i - 1]['code']}' ({$mergedThresholds[$i - 1]['min']}).",
                ];
            }
        }

        $startedTx = !$db->inTransaction();
        if ($startedTx) {
            $db->beginTransaction();
        }

        try {
            $stUpd = $db->prepare("
                UPDATE CAU_HINH_HANG_THANH_VIEN
                SET Ten_Hien_Thi             = :ten,
                    Diem_Toi_Thieu           = :diem,
                    Kich_Hoat                = :kh,
                    Kich_Hoat_Giam_Gia       = :kh_gg,
                    Ty_Le_Giam_Gia           = :tl_gg,
                    Giam_Toi_Da              = :giam_max,
                    Kich_Hoat_Chinh_Sach_Huy = :kh_huy,
                    Gio_Huy_Mien_Phi_Them    = :gio_huy,
                    Ty_Le_Hoan_Tien_Uu_Dai   = :tl_hoan,
                    Mo_Ta_Quyen_Loi          = :mo_ta,
                    Nguoi_Cap_Nhat           = :actor,
                    Ngay_Cap_Nhat            = NOW()
                WHERE Ma_Hang = :code
            ");

            $auditDiffs = [];
            foreach ($validated as $code => $v) {
                $stUpd->execute([
                    ':ten'      => $v['ten_hien_thi'],
                    ':diem'     => $v['diem_toi_thieu'],
                    ':kh'       => $v['kich_hoat'],
                    ':kh_gg'    => $v['kich_hoat_giam_gia'],
                    ':tl_gg'    => $v['ty_le_giam_gia'],
                    ':giam_max' => $v['giam_toi_da'],
                    ':kh_huy'   => $v['kich_hoat_chinh_sach_huy'],
                    ':gio_huy'  => $v['gio_huy_mien_phi_them'],
                    ':tl_hoan'  => $v['ty_le_hoan_tien_uu_dai'],
                    ':mo_ta'    => $v['mo_ta_quyen_loi'],
                    ':actor'    => $actorId > 0 ? $actorId : null,
                    ':code'     => $code,
                ]);
                $auditDiffs[] = sprintf(
                    '%s[kh=%d,gg=%d:%.2f%%,cap=%.0f,huy=%d:+%dh/ref=%s,min=%d]',
                    $code,
                    $v['kich_hoat'],
                    $v['kich_hoat_giam_gia'],
                    $v['ty_le_giam_gia'],
                    $v['giam_toi_da'],
                    $v['kich_hoat_chinh_sach_huy'],
                    $v['gio_huy_mien_phi_them'],
                    $v['ty_le_hoan_tien_uu_dai'] !== null ? (string)$v['ty_le_hoan_tien_uu_dai'] . '%' : 'base',
                    $v['diem_toi_thieu']
                );
            }

            if ($startedTx) {
                $db->commit();
            }

            if (function_exists('boLogSecurityAudit')) {
                boLogSecurityAudit(
                    $db,
                    'member_tier_config_updated',
                    'info',
                    $actorId > 0 ? $actorId : null,
                    $actorRole,
                    'Cập nhật CAU_HINH_HANG_THANH_VIEN: ' . implode('; ', $auditDiffs)
                );
            }

            return [
                'success'       => true,
                'http_status'   => 200,
                'updated_tiers' => array_keys($validated),
                'message'       => 'Đã lưu cấu hình hạng thành viên thành công (' . count($validated) . ' hạng).',
            ];
        } catch (Throwable $e) {
            if ($startedTx && $db->inTransaction()) {
                $db->rollBack();
            }
            error_log('[BookingOne][loyalty] boSaveMemberTierConfig error: ' . $e->getMessage());
            return [
                'success'     => false,
                'http_status' => 500,
                'message'     => 'Không thể lưu cấu hình hạng thành viên do lỗi cơ sở dữ liệu.',
            ];
        }
    }
}

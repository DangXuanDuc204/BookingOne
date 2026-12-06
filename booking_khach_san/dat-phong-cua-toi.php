<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/payment-functions.php';
if (is_file(__DIR__ . '/includes/booking-ops-functions.php')) {
    require_once __DIR__ . '/includes/booking-ops-functions.php';
}
requireLogin();

$db  = (new Database())->getConnection();
$uid = currentUserId();

$statusFilter = trim($_GET['status'] ?? '');
$validStatuses = ['cho_xac_nhan','da_xac_nhan','da_nhan_phong','da_tra_phong','da_huy'];

$where  = "dp.Ma_Nguoi_Dung = :uid";
$params = [':uid' => $uid];
if ($statusFilter && in_array($statusFilter, $validStatuses)) {
    $where .= " AND dp.Trang_Thai_Dat_Phong = :st";
    $params[':st'] = $statusFilter;
}

$stmt = $db->prepare("
    SELECT dp.*,
           k.Ten_Khach_San, k.Dia_Chi, k.So_Sao,
           tt.Ten_Tinh_Thanh,
           (SELECT a.Duong_Dan_Anh FROM ANH_KHACHSAN a
            WHERE a.Ma_Khach_San = k.Ma_Khach_San AND a.La_Anh_Chinh = 1
            ORDER BY a.Thu_Tu_Hien_Thi LIMIT 1) AS Anh_KS,
           (SELECT GROUP_CONCAT(CONCAT(lp.Ten_Loai_Phong, ' ×', dpp.So_Luong_Phong) ORDER BY dpp.Ma_Loai_Phong ASC, dpp.Ma_Dat_Phong_Phong ASC SEPARATOR ', ')
            FROM DATPHONG_PHONG dpp
            JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = dpp.Ma_Loai_Phong
            WHERE dpp.Ma_Dat_Phong = dp.Ma_Dat_Phong) AS Ten_Phong,
           (SELECT COALESCE(SUM(dpp.So_Luong_Phong), 0) FROM DATPHONG_PHONG dpp
            WHERE dpp.Ma_Dat_Phong = dp.Ma_Dat_Phong) AS So_Phong,
           (SELECT COUNT(*) FROM DATPHONG_PHONG dpp
            WHERE dpp.Ma_Dat_Phong = dp.Ma_Dat_Phong) AS So_Loai_Phong,
           (SELECT COUNT(*) FROM DANHGIA dg
            WHERE dg.Ma_Dat_Phong = dp.Ma_Dat_Phong) AS Da_Danh_Gia
    FROM DATPHONG dp
    JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
    JOIN TINH_THANH tt ON tt.Ma_Tinh_Thanh = k.Ma_Tinh_Thanh
    WHERE $where
    ORDER BY dp.Ngay_Tao DESC
");
$stmt->execute($params);
$danhSach = $stmt->fetchAll();

// [BC174 WR-POST-006] Batch-query trạng thái yêu cầu đổi ngày YEU_CAU_DOI_NGAY (0 N+1)
$dateChangeSummaryMap = [];
if (!empty($danhSach) && function_exists('boGetPendingDateChangeCountsByBookingIds')) {
    $userBookingIds = array_map(static fn(array $r): int => (int)($r['Ma_Dat_Phong'] ?? 0), $danhSach);
    $dateChangeSummaryMap = boGetPendingDateChangeCountsByBookingIds($db, $userBookingIds);
}

$statusMap = [
    'cho_xac_nhan' => ['label'=>'Chờ xác nhận','class'=>'status--pending',  'icon'=>'fa-clock'],
    'da_xac_nhan'  => ['label'=>'Đã xác nhận', 'class'=>'status--confirmed','icon'=>'fa-circle-check'],
    'da_nhan_phong'=> ['label'=>'Đang lưu trú','class'=>'status--checkin',  'icon'=>'fa-door-open'],
    'da_tra_phong' => ['label'=>'Đã hoàn thành','class'=>'status--done',    'icon'=>'fa-circle-check'],
    'da_huy'       => ['label'=>'Đã hủy',      'class'=>'status--cancelled','icon'=>'fa-ban'],
];

$tabs = [
    ''              => 'Tất cả',
    'cho_xac_nhan'  => 'Chờ xác nhận',
    'da_xac_nhan'   => 'Đã xác nhận',
    'da_tra_phong'  => 'Đã hoàn thành',
    'da_huy'        => 'Đã hủy',
];

$pageTitle = 'Đặt phòng của tôi – ' . SITE_NAME;
include 'includes/header.php';
include 'includes/navbar.php';
?>
<style>
.booking-history-card .bhc-img {
    width: 160px;
    height: 120px;
    min-width: 160px;
    aspect-ratio: 4 / 3;
    border-radius: var(--bo-radius-md, 8px);
    overflow: hidden;
    background: var(--bo-surface-subtle, #F1F5F9);
    flex-shrink: 0;
}
.booking-history-card .bhc-img img {
    width: 100%;
    height: 100%;
    object-fit: cover;
    object-position: center;
    display: block;
}
.booking-history-card .bhc-total {
    font-variant-numeric: tabular-nums;
    color: var(--bo-cta-text, #C2410C);
}
@media (max-width: 640px) {
    .booking-history-card .bhc-img {
        width: 100%;
        min-width: 0;
        height: auto;
        aspect-ratio: 4 / 3;
    }
}
</style>
<div class="user-page">
<div class="container">
<div class="user-layout">
<?php include 'includes/user-sidebar.php'; ?>
<main class="user-content">

    <div class="user-page-header">
        <h1><i class="fa-solid fa-calendar-check"></i> Đặt phòng của tôi</h1>
    </div>

    <!-- Tabs -->
    <div class="booking-tabs">
        <?php foreach ($tabs as $val => $label): ?>
        <a href="?status=<?= $val ?>"
           class="booking-tab <?= $statusFilter === $val ? 'active' : '' ?>">
            <?= $label ?>
        </a>
        <?php endforeach; ?>
    </div>

    <?php if (!empty($danhSach)): ?>
    <div class="booking-history-list">
        <?php foreach ($danhSach as $dp):
            $st = $statusMap[$dp['Trang_Thai_Dat_Phong']] ?? ['label'=>'Đang cập nhật','class'=>'','icon'=>'fa-circle'];
            $isCancelledOrder = (($dp['Trang_Thai_Dat_Phong'] ?? '') === 'da_huy');
            $payMeta = getBookingPaymentStatusMeta((string)($dp['Trang_Thai_Thanh_Toan'] ?? 'chua_thanh_toan'), $dp);
            if (isset($payMeta['label'])) {
                $payMeta['label'] = str_replace('Chờ xác nhận IPN', 'Chờ xác nhận thanh toán', (string)$payMeta['label']);
            }
            $paidForRow = getNetPaidAmount($db, (int)$dp['Ma_Dat_Phong']);
            $remForRow  = max(0.0, round((float)$dp['Tong_Tien'] - $paidForRow, 2));
            if ($isCancelledOrder && $paidForRow <= 0.01 && ($payMeta['code'] ?? '') !== 'hoan_tien') {
                $payMeta = [
                    'code'  => 'da_huy_chua_tt',
                    'label' => 'Chưa phát sinh thanh toán',
                    'class' => 'status--cancelled',
                    'icon'  => 'fa-ban',
                ];
            }
            $canCancel  = in_array($dp['Trang_Thai_Dat_Phong'], ['cho_xac_nhan','da_xac_nhan'], true);
            $canChangeDate = $canCancel;
            $canExtend  = in_array($dp['Trang_Thai_Dat_Phong'], ['da_xac_nhan','da_nhan_phong'], true);
            $dcSummary  = $dateChangeSummaryMap[(int)$dp['Ma_Dat_Phong']] ?? null;
            $hasPendingDateChange = ($dcSummary !== null && (int)($dcSummary['pending_count'] ?? 0) > 0);
            $dcLatestMeta = ($dcSummary !== null && function_exists('boGetDateChangeRequestStatusMeta'))
                ? boGetDateChangeRequestStatusMeta((string)($dcSummary['latest_status'] ?? ''))
                : null;
            $todayIso   = function_exists('boToday') ? boToday() : date('Y-m-d');
            $isCompleted = ((string)$dp['Trang_Thai_Dat_Phong'] === 'da_tra_phong')
                           && substr((string)($dp['Ngay_Tra_Phong'] ?? ''), 0, 10) <= $todayIso;
            $daDanhGia  = (int)($dp['Da_Danh_Gia'] ?? 0) > 0;
            $canReview  = $isCompleted && !$daDanhGia;
        ?>
        <div class="booking-history-card">
            <div class="bhc-img">
                <img src="<?= imageUrlKhachSan($dp['Anh_KS'], $dp['Ten_Khach_San'], $dp['Ten_Tinh_Thanh']) ?>"
                     alt="<?= e($dp['Ten_Khach_San']) ?>" loading="lazy" decoding="async">
            </div>
            <div class="bhc-body">
                <div class="bhc-top">
                    <div>
                        <h3><?= e($dp['Ten_Khach_San']) ?></h3>
                        <p class="bhc-addr"><i class="fa-solid fa-location-dot"></i> <?= e($dp['Ten_Tinh_Thanh']) ?></p>
                    </div>
                    <div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center">
                        <span class="booking-status-badge <?= $st['class'] ?>"><i class="fa-solid <?= e($st['icon']) ?>" aria-hidden="true"></i> <?= e($st['label']) ?></span>
                        <span class="booking-status-badge <?= e($payMeta['class']) ?>"><i class="fa-solid <?= e($payMeta['icon'] ?? 'fa-circle-info') ?>" aria-hidden="true"></i> <?= e($payMeta['label']) ?></span>
                        <?php if ($hasPendingDateChange): ?>
                        <a href="<?= BASE_URL ?>chi-tiet-don-dat-phong.php?id=<?= (int)$dp['Ma_Dat_Phong'] ?>#rescheduleRequestsCard"
                           class="booking-status-badge status--pending" style="text-decoration:none;background:#fef3c7;color:#b45309;border:1px solid #fde68a">
                            <i class="fa-solid fa-clock" aria-hidden="true"></i> Đổi ngày chờ KS duyệt
                        </a>
                        <?php elseif ($dcLatestMeta !== null): ?>
                        <a href="<?= BASE_URL ?>chi-tiet-don-dat-phong.php?id=<?= (int)$dp['Ma_Dat_Phong'] ?>#rescheduleRequestsCard"
                           style="text-decoration:none;display:inline-flex;align-items:center;gap:4px;padding:3px 9px;border-radius:999px;font-size:11.5px;font-weight:700;background:<?= e($dcLatestMeta['bg']) ?>;color:<?= e($dcLatestMeta['color']) ?>;border:1px solid <?= e($dcLatestMeta['border']) ?>">
                            <i class="fa-solid <?= e($dcLatestMeta['icon']) ?>" aria-hidden="true"></i> Đổi ngày: <?= e($dcLatestMeta['short_label']) ?>
                        </a>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="bhc-meta">
                    <span class="bo-col-code"><i class="fa-solid fa-hashtag" aria-hidden="true"></i> <?= e($dp['Ma_Don_Dat_Phong']) ?></span>
                    <?php if (!empty($dp['Ten_Phong'])): ?>
                    <span>
                        <i class="fa-solid fa-door-open" aria-hidden="true"></i> <?= e($dp['Ten_Phong']) ?>
                        <?php if ((int)($dp['So_Loai_Phong'] ?? 1) > 1): ?>
                        <em style="color:var(--bo-primary,#0064D2);font-style:normal;font-weight:600"> (<?= (int)$dp['So_Loai_Phong'] ?> hạng · <?= (int)$dp['So_Phong'] ?> phòng)</em>
                        <?php endif; ?>
                    </span>
                    <?php endif; ?>
                </div>
                <div class="bhc-dates">
                    <span><i class="fa-regular fa-calendar"></i> <?= dateVN($dp['Ngay_Nhan_Phong']) ?></span>
                    <i class="fa-solid fa-arrow-right fa-xs"></i>
                    <span><?= dateVN($dp['Ngay_Tra_Phong']) ?></span>
                    <span class="bhc-nights"><?= (int)$dp['So_Dem'] ?> đêm</span>
                </div>
                <?php if ($hasPendingDateChange && $dcSummary): ?>
                <div style="margin-top:6px;padding:6px 10px;border-radius:8px;background:#fffbeb;border:1px solid #fde68a;font-size:12px;color:#92400e">
                    <i class="fa-solid fa-calendar-days"></i>
                    Yêu cầu đổi ngày <strong>#<?= (int)$dcSummary['latest_request_id'] ?></strong> sang
                    <strong><?= dateVN((string)$dcSummary['latest_new_checkin']) ?> → <?= dateVN((string)$dcSummary['latest_new_checkout']) ?></strong>
                    đang chờ khách sạn xét duyệt<?php if (!empty($dcSummary['latest_han_xu_ly'])): ?> (hạn <?= date('H:i d/m/Y', strtotime((string)$dcSummary['latest_han_xu_ly'])) ?>)<?php endif; ?>.
                </div>
                <?php endif; ?>
                <div class="bhc-footer">
                    <div>
                        <span class="bhc-total bo-tabular"><?= formatPrice($dp['Tong_Tien']) ?></span>
                        <?php if ($isCancelledOrder): ?>
                            <?php if ($paidForRow > 0.01): ?>
                            <div style="font-size:12px;color:#475569;margin-top:2px" class="bo-tabular">
                                Đã thanh toán: <strong style="color:#0f172a"><?= formatPrice($paidForRow) ?></strong>
                            </div>
                            <?php endif; ?>
                        <?php elseif (($payMeta['code'] ?? '') === 'dat_coc' && $paidForRow > 0): ?>
                        <div style="font-size:12px;color:#475569;margin-top:2px" class="bo-tabular">
                            Đã cọc: <strong style="color:#15803D"><?= formatPrice($paidForRow) ?></strong> · Còn lại: <strong style="color:var(--bo-cta-text,#C2410C)"><?= formatPrice($remForRow) ?></strong>
                        </div>
                        <?php elseif ($dp['So_Tien_Can_Coc'] !== null && (float)$dp['So_Tien_Can_Coc'] > 0 && ($payMeta['code'] ?? '') === 'chua_thanh_toan'): ?>
                        <div style="font-size:12px;color:var(--bo-primary,#0064D2);margin-top:2px" class="bo-tabular">
                            Cần đặt cọc VNPAY: <strong><?= formatPrice((float)$dp['So_Tien_Can_Coc']) ?></strong>
                        </div>
                        <?php endif; ?>
                    </div>
                    <div class="bhc-actions">
                        <a href="<?= BASE_URL ?>chi-tiet-don-dat-phong.php?id=<?= $dp['Ma_Dat_Phong'] ?>"
                           class="btn btn-outline-primary btn-sm">Chi tiết</a>
                        <a href="<?= BASE_URL ?>in-phieu-dat-phong.php?id=<?= $dp['Ma_Dat_Phong'] ?>"
                           target="_blank" class="btn btn-sm" style="border:1.5px solid #64748b;color:#64748b">
                            <i class="fa-solid fa-print"></i> In phiếu
                        </a>
                        <?php if ($canChangeDate): ?>
                        <a href="<?= BASE_URL ?>doi-ngay-dat-phong.php?id=<?= $dp['Ma_Dat_Phong'] ?>"
                           class="btn btn-sm" style="border:1.5px solid var(--bo-primary,#0064D2);color:var(--bo-primary,#0064D2)">
                            <i class="fa-solid fa-calendar-days" aria-hidden="true"></i> <?= $hasPendingDateChange ? 'YC đổi ngày' : 'Đổi ngày' ?>
                        </a>
                        <?php endif; ?>
                        <?php if ($canCancel): ?>
                        <a href="<?= BASE_URL ?>chi-tiet-don-dat-phong.php?id=<?= $dp['Ma_Dat_Phong'] ?>#cancel"
                           class="btn btn-sm" style="border:1.5px solid #B91C1C;color:#B91C1C">
                            <i class="fa-solid fa-ban" aria-hidden="true"></i> Hủy
                        </a>
                        <?php endif; ?>
                        <?php if ($canExtend): ?>
                        <a href="<?= BASE_URL ?>gia-han-phong.php?id=<?= $dp['Ma_Dat_Phong'] ?>"
                           class="btn btn-sm" style="border:1.5px solid var(--bo-primary,#0064D2);color:var(--bo-primary,#0064D2)">Gia hạn</a>
                        <?php endif; ?>
                        <?php if ($canReview): ?>
                        <a href="<?= BASE_URL ?>danh-gia.php?booking_id=<?= $dp['Ma_Dat_Phong'] ?>"
                           class="btn btn-sm booking-review-action">
                            <i class="fa-solid fa-star"></i> Đánh giá
                        </a>
                        <?php elseif ($isCompleted && $daDanhGia): ?>
                        <span class="booking-reviewed-badge">
                            <i class="fa-solid fa-circle-check"></i> Đã đánh giá
                        </span>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
    <?php else: ?>
    <div class="user-empty">
        <i class="fa-solid fa-suitcase-rolling"></i>
        <p>Bạn chưa có đặt phòng nào<?= $statusFilter ? ' trong trạng thái này' : '' ?>.</p>
        <a href="<?= BASE_URL ?>tim-kiem.php" class="bo-btn bo-btn--primary">Tìm chỗ nghỉ</a>
    </div>
    <?php endif; ?>

</main>
</div>
</div>
</div>
<?php include 'includes/footer.php'; ?>

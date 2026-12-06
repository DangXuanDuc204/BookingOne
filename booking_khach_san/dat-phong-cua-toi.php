<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/payment-functions.php';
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

$statusMap = [
    'cho_xac_nhan' => ['label'=>'Chờ xác nhận','class'=>'status--pending'],
    'da_xac_nhan'  => ['label'=>'Đã xác nhận', 'class'=>'status--confirmed'],
    'da_nhan_phong'=> ['label'=>'Đang lưu trú','class'=>'status--checkin'],
    'da_tra_phong' => ['label'=>'Đã hoàn thành','class'=>'status--done'],
    'da_huy'       => ['label'=>'Đã hủy',      'class'=>'status--cancelled'],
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
            $st = $statusMap[$dp['Trang_Thai_Dat_Phong']] ?? ['label'=>$dp['Trang_Thai_Dat_Phong'],'class'=>''];
            $isCancelledOrder = (($dp['Trang_Thai_Dat_Phong'] ?? '') === 'da_huy');
            $payMeta = getBookingPaymentStatusMeta((string)($dp['Trang_Thai_Thanh_Toan'] ?? 'chua_thanh_toan'), $dp);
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
            $canExtend  = in_array($dp['Trang_Thai_Dat_Phong'], ['da_xac_nhan','da_nhan_phong'], true);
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
                        <span class="booking-status-badge <?= $st['class'] ?>"><?= $st['label'] ?></span>
                        <span class="booking-status-badge <?= e($payMeta['class']) ?>"><?= e($payMeta['label']) ?></span>
                    </div>
                </div>
                <div class="bhc-meta">
                    <span><i class="fa-solid fa-hashtag"></i> <?= e($dp['Ma_Don_Dat_Phong']) ?></span>
                    <?php if (!empty($dp['Ten_Phong'])): ?>
                    <span>
                        <i class="fa-solid fa-door-open"></i> <?= e($dp['Ten_Phong']) ?>
                        <?php if ((int)($dp['So_Loai_Phong'] ?? 1) > 1): ?>
                        <em style="color:#0284c7;font-style:normal;font-weight:600"> (<?= (int)$dp['So_Loai_Phong'] ?> hạng · <?= (int)$dp['So_Phong'] ?> phòng)</em>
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
                <div class="bhc-footer">
                    <div>
                        <span class="bhc-total"><?= formatPrice($dp['Tong_Tien']) ?></span>
                        <?php if ($isCancelledOrder): ?>
                            <?php if ($paidForRow > 0.01): ?>
                            <div style="font-size:12px;color:#475569;margin-top:2px">
                                Đã thu thực tế: <strong style="color:#0f172a"><?= formatPrice($paidForRow) ?></strong> · <?= e($payMeta['label']) ?>
                            </div>
                            <?php else: ?>
                            <div style="font-size:12px;color:#64748b;margin-top:2px">
                                Đã hủy — Chưa phát sinh thanh toán
                            </div>
                            <?php endif; ?>
                        <?php elseif (($payMeta['code'] ?? '') === 'dat_coc' && $paidForRow > 0): ?>
                        <div style="font-size:12px;color:#475569;margin-top:2px">
                            Đã cọc: <strong style="color:#16a34a"><?= formatPrice($paidForRow) ?></strong> · Còn lại: <strong style="color:#ea580c"><?= formatPrice($remForRow) ?></strong>
                        </div>
                        <?php elseif ($dp['So_Tien_Can_Coc'] !== null && (float)$dp['So_Tien_Can_Coc'] > 0 && ($payMeta['code'] ?? '') === 'chua_thanh_toan'): ?>
                        <div style="font-size:12px;color:#1d4ed8;margin-top:2px">
                            Cần cọc VNPAY: <strong><?= formatPrice((float)$dp['So_Tien_Can_Coc']) ?></strong>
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
                        <?php if ($canCancel): ?>
                        <a href="<?= BASE_URL ?>chi-tiet-don-dat-phong.php?id=<?= $dp['Ma_Dat_Phong'] ?>#cancel"
                           class="btn btn-sm" style="border:1.5px solid #ef4444;color:#ef4444">
                            <i class="fa-solid fa-ban"></i> Hủy
                        </a>
                        <?php endif; ?>
                        <?php if ($canExtend): ?>
                        <a href="<?= BASE_URL ?>gia-han-phong.php?id=<?= $dp['Ma_Dat_Phong'] ?>"
                           class="btn btn-sm" style="border:1.5px solid #0194f3;color:#0194f3">Gia hạn</a>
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
        <a href="<?= BASE_URL ?>khach-san.php" class="btn btn-primary">Tìm khách sạn</a>
    </div>
    <?php endif; ?>

</main>
</div>
</div>
</div>
<?php include 'includes/footer.php'; ?>

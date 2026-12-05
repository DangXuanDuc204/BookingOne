<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/refund-functions.php';
requireLogin();

$db   = (new Database())->getConnection();
$uid  = currentUserId();
$bid  = (int)($_GET['booking_id'] ?? 0);
$sent = isset($_GET['sent']);
$csrf = generateCsrfToken();

$flashError = (string)($_SESSION['refund_flash_error'] ?? '');
unset($_SESSION['refund_flash_error']);

$dp   = null;
$elig = null;
if ($bid > 0) {
    $stmt = $db->prepare("
        SELECT dp.*, k.Ten_Khach_San, tt.Ten_Tinh_Thanh
        FROM DATPHONG dp
        JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
        JOIN TINH_THANH tt ON tt.Ma_Tinh_Thanh = k.Ma_Tinh_Thanh
        WHERE dp.Ma_Dat_Phong = :id AND dp.Ma_Nguoi_Dung = :uid LIMIT 1
    ");
    $stmt->execute([':id' => $bid, ':uid' => $uid]);
    $dp = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($dp) {
        $elig = getRefundEligibilityForBooking($db, $dp);
    }
}

// Danh sách đơn có phát sinh thanh toán (cọc 30% hoặc đã thanh toán đủ) thuộc user
$stmtList = $db->prepare("
    SELECT dp.Ma_Dat_Phong, dp.Ma_Don_Dat_Phong, dp.Tong_Tien,
           dp.Trang_Thai_Dat_Phong, dp.Trang_Thai_Thanh_Toan, dp.Ngay_Tao,
           k.Ten_Khach_San
    FROM DATPHONG dp
    JOIN KHACHSAN k ON k.Ma_Khach_San = dp.Ma_Khach_San
    WHERE dp.Ma_Nguoi_Dung = :uid
      AND dp.Trang_Thai_Thanh_Toan IN ('dat_coc', 'da_thanh_toan')
    ORDER BY dp.Ngay_Tao DESC
");
$stmtList->execute([':uid' => $uid]);
$danhSachHT = $stmtList->fetchAll(PDO::FETCH_ASSOC);

$myRefundRequests = getCustomerRefundRequests($db, $uid);

$pageTitle = 'Hoàn tiền – ' . SITE_NAME;
include 'includes/header.php';
include 'includes/navbar.php';
?>
<div class="user-page">
<div class="container">
<div class="user-layout">
<?php include 'includes/user-sidebar.php'; ?>
<main class="user-content">
    <div class="user-page-header">
        <h1><i class="fa-solid fa-rotate-left"></i> Hoàn tiền</h1>
        <p>Gửi yêu cầu và theo dõi trạng thái xử lý hoàn tiền cho đơn đặt phòng của bạn</p>
    </div>

    <?php if ($sent): ?>
    <div class="alert-success"><i class="fa-solid fa-circle-check"></i> Yêu cầu hoàn tiền của bạn đã được lưu vào hệ thống và đang chờ Nhân viên vận hành xét duyệt.</div>
    <?php endif; ?>
    <?php if ($flashError !== ''): ?>
    <div class="alert-error"><i class="fa-solid fa-circle-exclamation"></i> <?= e($flashError) ?></div>
    <?php endif; ?>

    <?php if ($dp && $elig): ?>
    <div class="user-card">
        <h2 class="user-card-title"><i class="fa-solid fa-file-invoice"></i> Yêu cầu hoàn tiền</h2>
        <div class="refund-booking-info">
            <strong><?= e($dp['Ten_Khach_San']) ?></strong>
            <span>Mã đơn: <?= e($dp['Ma_Don_Dat_Phong']) ?></span>
            <span>Đã thanh toán: <strong><?= formatPrice($elig['confirmed_paid']) ?></strong></span>
            <span>Có thể hoàn tối đa: <strong style="color:#0284c7"><?= formatPrice($elig['max_refundable']) ?></strong></span>
        </div>
        <?php if ($elig['confirmed_paid'] <= 0): ?>
        <div class="alert-error" style="margin-top:12px"><i class="fa-solid fa-circle-info"></i> Đơn này chưa có giao dịch thanh toán thành công nên không thể yêu cầu hoàn tiền.</div>
        <?php elseif ($elig['max_refundable'] <= 0): ?>
        <div class="alert-error" style="margin-top:12px"><i class="fa-solid fa-circle-info"></i> Đơn này đã được hoàn hết số tiền hợp lệ.</div>
        <?php else: ?>
        <form method="POST" action="<?= BASE_URL ?>xu-ly-hoan-tien.php" style="margin-top:16px">
            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
            <input type="hidden" name="booking_id" value="<?= $bid ?>">
            <div class="pf-grid" style="display:grid;grid-template-columns:1fr 1fr;gap:14px">
                <div class="auth-field">
                    <label>Lý do hoàn tiền <span class="req">*</span></label>
                    <select name="ly_do" style="height:46px;padding:0 12px;border:1.5px solid #e5e7eb;border-radius:10px;font-size:14px;outline:none;width:100%" required>
                        <option value="">-- Chọn lý do --</option>
                        <option value="huy_don">Đã hủy đặt phòng</option>
                        <option value="khach_san_loi">Khách sạn không đúng mô tả / Bồi thường sự cố</option>
                        <option value="hoan_coc">Hoàn một phần tiền cọc</option>
                        <option value="thanh_toan_sai">Thanh toán sai / thừa số tiền</option>
                        <option value="khac">Ưu đãi / Bồi thường / Lý do khác</option>
                    </select>
                </div>
                <div class="auth-field">
                    <label>Số tiền đề xuất hoàn (tối đa <?= formatPrice($elig['max_refundable']) ?>)</label>
                    <div class="auth-input-wrap">
                        <i class="fa-solid fa-dong-sign"></i>
                        <input type="number" name="so_tien" placeholder="Để trống = hoàn tối đa"
                               min="1000" max="<?= (float)$elig['max_refundable'] ?>">
                    </div>
                </div>
                <div class="auth-field" style="grid-column:1/-1">
                    <label>Phương thức nhận hoàn tiền</label>
                    <select name="phuong_thuc" style="height:46px;padding:0 12px;border:1.5px solid #e5e7eb;border-radius:10px;font-size:14px;outline:none;width:100%">
                        <option value="chuyen_khoan">Chuyển khoản ngân hàng</option>
                        <option value="vi_dien_tu">Ví điện tử</option>
                        <option value="tien_mat">Tiền mặt tại quầy</option>
                    </select>
                </div>
                <div class="auth-field" style="grid-column:1/-1">
                    <label>Ghi chú thêm</label>
                    <textarea name="ghi_chu" rows="3" style="width:100%;padding:12px;border:1.5px solid #e5e7eb;border-radius:10px;font-size:14px;font-family:inherit;resize:vertical;outline:none;box-sizing:border-box" placeholder="Thông tin tài khoản nhận hoàn tiền hoặc ghi chú..."></textarea>
                </div>
            </div>
            <div class="booking-action-bar" style="margin-top:16px">
                <a href="<?= BASE_URL ?>chi-tiet-don-dat-phong.php?id=<?= $bid ?>" class="btn btn-outline-primary">Quay lại</a>
                <button type="submit" class="btn btn-primary"><i class="fa-solid fa-paper-plane"></i> Gửi yêu cầu</button>
            </div>
        </form>
        <?php endif; ?>
    </div>
    <?php else: ?>
    <div class="user-card" style="margin-bottom:18px">
        <h2 class="user-card-title">Đơn có thể yêu cầu hoàn tiền</h2>
        <?php if (!empty($danhSachHT)): ?>
        <div class="transaction-list">
            <?php foreach ($danhSachHT as $d): ?>
            <div class="transaction-card">
                <div class="tc-left">
                    <div class="tc-icon" style="background:#fff1f2;color:#e11d48"><i class="fa-solid fa-rotate-left"></i></div>
                    <div class="tc-info">
                        <strong><?= e($d['Ten_Khach_San']) ?></strong>
                        <span class="tc-code"><?= e($d['Ma_Don_Dat_Phong']) ?></span>
                    </div>
                </div>
                <div class="tc-right">
                    <span class="tc-amount"><?= formatPrice($d['Tong_Tien']) ?></span>
                    <a href="?booking_id=<?= (int)$d['Ma_Dat_Phong'] ?>" class="btn btn-sm" style="background:#ef4444;color:#fff;border:none">Yêu cầu hoàn tiền</a>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
        <?php else: ?>
        <div class="user-empty" style="padding:20px 0">
            <i class="fa-solid fa-rotate-left"></i>
            <p>Không có đơn nào đã thanh toán có thể yêu cầu hoàn tiền.</p>
        </div>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <!-- Lịch sử yêu cầu hoàn tiền của tôi (từ MySQL HOANTIEN) -->
    <div class="user-card">
        <h2 class="user-card-title"><i class="fa-solid fa-clock-rotate-left"></i> Lịch sử yêu cầu hoàn tiền của tôi</h2>
        <?php if (empty($myRefundRequests)): ?>
        <p style="color:#64748b;margin:0">Bạn chưa gửi yêu cầu hoàn tiền nào.</p>
        <?php else: ?>
        <div style="overflow-x:auto">
            <table style="width:100%;border-collapse:collapse;font-size:13.5px">
                <thead>
                    <tr style="background:#f8fafc;border-bottom:1.5px solid #e2e8f0;text-align:left">
                        <th style="padding:8px">Mã YC</th>
                        <th style="padding:8px">Đơn / Khách sạn</th>
                        <th style="padding:8px">Đề nghị hoàn</th>
                        <th style="padding:8px">Hoàn thực tế</th>
                        <th style="padding:8px">Trạng thái</th>
                        <th style="padding:8px">Ghi chú xử lý</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($myRefundRequests as $req):
                        $rmeta = getRefundStatusMeta((string)$req['Trang_Thai']);
                    ?>
                    <tr style="border-bottom:1px solid #f1f5f9">
                        <td style="padding:8px">#<?= (int)$req['Ma_Hoan_Tien'] ?></td>
                        <td style="padding:8px">
                            <strong><?= e($req['Ma_Don_Dat_Phong']) ?></strong><br>
                            <span style="font-size:12px;color:#64748b"><?= e($req['Ten_Khach_San']) ?></span>
                        </td>
                        <td style="padding:8px"><?= formatPrice((float)$req['So_Tien_De_Nghi']) ?></td>
                        <td style="padding:8px;font-weight:700;color:#16a34a"><?= formatPrice((float)$req['So_Tien_Hoan_Thuc_Te']) ?></td>
                        <td style="padding:8px">
                            <?php $cmeta = getRefundChannelMeta((string)($req['Kenh_Hoan_Tien'] ?? 'hoan_noi_bo')); ?>
                            <span style="padding:3px 9px;border-radius:999px;font-size:12px;font-weight:700;background:<?= $rmeta['bg'] ?>;color:<?= $rmeta['fg'] ?>">
                                <?= e($rmeta['label']) ?>
                            </span>
                            <div style="margin-top:4px">
                                <span style="padding:2px 7px;border-radius:6px;font-size:11px;font-weight:600;background:<?= $cmeta['bg'] ?>;color:<?= $cmeta['fg'] ?>">
                                    <?= e($cmeta['label']) ?>
                                </span>
                            </div>
                        </td>
                        <td style="padding:8px;font-size:12.5px;color:#475569">
                            <?= e((string)($req['Ly_Do_Xu_Ly'] ?? '—')) ?>
                            <?php if (!empty($req['Ma_Tham_Chieu_Hoan_Tien'])): ?>
                            <br><span style="font-family:monospace">Ref: <?= e($req['Ma_Tham_Chieu_Hoan_Tien']) ?></span>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>
</main>
</div>
</div>
</div>
<?php include 'includes/footer.php'; ?>

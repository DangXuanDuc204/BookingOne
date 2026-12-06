<?php
/**
 * [BC93] Mẫu Hợp đồng Hợp tác Kinh doanh Dịch vụ Lưu trú BookingOne (hỗ trợ In / Xuất PDF A4).
 * Không tự ghi nhận đã ký khi Trang_Thai_Hop_Dong chưa qua bước đối tác chấp thuận & ký kết.
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/contract-functions.php';

if (!isLoggedIn()) {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' || isApiOrJsonRequest()) {
        http_response_code(401);
        echo 'Vui lòng đăng nhập.';
        exit;
    }
    header('Location: ' . BASE_URL . 'dang-nhap.php');
    exit;
}

if (!canAccessOperations() && !isHotelAdmin()) {
    renderBookingOne403Page('Bạn không có quyền xem hoặc xuất PDF hợp đồng đối tác.');
}

$db       = (new Database())->getConnection();
$userId   = currentUserId();
$userRole = currentUserRole();
$userEmail = currentUserEmail();
$id       = (int)($_GET['id'] ?? 0);

$st = $db->prepare('SELECT * FROM HOP_DONG_DOI_TAC WHERE Ma_Hop_Dong = :id LIMIT 1');
$st->execute([':id' => $id]);
$hd = $st->fetch(PDO::FETCH_ASSOC);
if (!$hd) {
    http_response_code(404);
    echo 'Không tìm thấy hợp đồng hợp tác.';
    exit;
}

$canView = canAccessOperations();
if (!$canView && isHotelAdmin()) {
    if ($userEmail !== '' && strcasecmp((string)$hd['Email_Doi_Tac'], $userEmail) === 0) {
        $canView = true;
    }
    if (!$canView && !empty($hd['Ma_Doi_Tac'])) {
        $stDt = $db->prepare('SELECT Ma_Nguoi_Dung FROM DOITAC WHERE Ma_Doi_Tac = :dt LIMIT 1');
        $stDt->execute([':dt' => (int)$hd['Ma_Doi_Tac']]);
        $canView = ((int)$stDt->fetchColumn() === $userId);
    }
    if (!$canView && !empty($hd['Ma_Khach_San'])) {
        $stAs = $db->prepare('SELECT 1 FROM PHANCONG_ADMIN_KHACHSAN WHERE Ma_Nguoi_Dung = :uid AND Ma_Khach_San = :hid LIMIT 1');
        $stAs->execute([':uid' => $userId, ':hid' => (int)$hd['Ma_Khach_San']]);
        $canView = (bool)$stAs->fetchColumn();
    }
}
if (!$canView) {
    renderBookingOne403Page('Bạn không có quyền xem hoặc xuất PDF hợp đồng này.');
}
$meta = getPartnerContractStatusMeta((string)$hd['Trang_Thai_Hop_Dong']);
$isSignedByPartner = !empty($hd['Ngay_Doi_Tac_Ky']);
$isVerifiedByAdmin = ((string)$hd['Trang_Thai_Hop_Dong'] === 'da_xac_minh');

$fmtContractDate = static function (?string $val, string $fallback = 'Chưa cập nhật'): string {
    $raw = trim((string)$val);
    if ($raw === '' || str_starts_with($raw, '0000-00-00')) {
        return $fallback;
    }
    $ts = strtotime($raw);
    return $ts !== false ? date('d/m/Y', $ts) : $raw;
};
$fmtContractDateTime = static function (?string $val, string $fallback = 'Chưa cập nhật'): string {
    $raw = trim((string)$val);
    if ($raw === '' || str_starts_with($raw, '0000-00-00')) {
        return $fallback;
    }
    $ts = strtotime($raw);
    return $ts !== false ? date('d/m/Y H:i', $ts) : $raw;
};

$payPolicyCode   = trim((string)($hd['Chinh_Sach_Thanh_Toan'] ?? ''));
$payPolicyLabel  = getContractPaymentPolicyLabel($payPolicyCode);
$payPolicySuffix = ($payPolicyCode === 'no_deposit')
    ? '(áp dụng theo cấu hình thanh toán đã xác minh của đối tác)'
    : '(qua cổng VNPAY theo cấu hình đã xác minh)';
$ngayBatDauFmt   = $fmtContractDate($hd['Ngay_Bat_Dau'] ?? null);
$ngayKetThucFmt  = $fmtContractDate($hd['Ngay_Ket_Thuc'] ?? null);
$ngayXacMinhFmt  = $fmtContractDateTime($hd['Ngay_Xac_Minh'] ?? null);
$ngayDoiTacKyFmt = $fmtContractDateTime($hd['Ngay_Doi_Tac_Ky'] ?? null);
$chucVuDaiDien   = trim((string)($hd['Chuc_Vu_Dai_Dien'] ?? ''));
$snapshotHash    = trim((string)($hd['Noi_Dung_Snapshot_Hash'] ?? ''));
$hashIntact      = ($snapshotHash !== '' && hash_equals($snapshotHash, buildContractSnapshotHash($hd)));
?><!doctype html>
<html lang="vi">
<head>
<meta charset="utf-8">
<title>Hợp đồng Hợp tác BookingOne <?= e($hd['So_Hop_Dong']) ?></title>
<style>
@page { size: A4; margin: 16mm; }
body { font-family: "Times New Roman", Arial, sans-serif; color: #0f172a; font-size: 13px; line-height: 1.55; max-width: 780px; margin: 0 auto; padding: 20px; }
.no-print { margin-bottom: 14px; display: flex; flex-wrap: wrap; gap: 10px; align-items: center; font-family: Arial, sans-serif; }
.btn { padding: 8px 14px; border-radius: 8px; border: 1px solid #0284c7; background: #0284c7; color: #fff; cursor: pointer; text-decoration: none; font-size: 13px; font-weight: 700; }
.btn-out { background: #fff; color: #0284c7; }
.hdr { text-align: center; margin-bottom: 14px; }
.hdr h2 { margin: 0; font-size: 14px; text-transform: uppercase; }
.hdr h1 { margin: 8px 0 4px; font-size: 17px; text-transform: uppercase; color: #0369a1; }
.box { border: 1px solid #cbd5e1; padding: 10px 14px; border-radius: 6px; background: #f8fafc; margin: 10px 0; }
.sig-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 24px; margin-top: 26px; text-align: center; }
.sig-box { border: 1px dashed #94a3b8; padding: 14px; border-radius: 8px; min-height: 120px; }
.integrity-note { font-size: 11.5px; color: #475569; margin-top: 4px; }
@media print { .no-print { display: none; } body { padding: 0; } }
</style>
</head>
<body>
<div class="no-print">
    <button type="button" class="btn" id="btnPrintContract">In / Xuất PDF Hợp đồng</button>
    <a class="btn btn-out" href="<?= BASE_URL ?>admin/kiem-duyet-khach-san/hop-dong.php">Quay lại</a>
    <span style="font-size:12px;color:#475569">Trạng thái: <strong><?= e($meta['label']) ?></strong></span>
    <?php if ($snapshotHash !== ''): ?>
    <span style="font-size:12px;font-weight:700;color:<?= $hashIntact ? '#166534' : '#b91c1c' ?>">
        <?= $hashIntact ? 'Toàn vẹn nội dung nội bộ (SHA-256): Khớp' : 'Cảnh báo: Mã kiểm chứng SHA-256 không khớp' ?>
    </span>
    <?php endif; ?>
</div>

<div class="hdr">
    <h2>CỘNG HÒA XÃ HỘI CHỦ NGHĨA VIỆT NAM</h2>
    <p style="margin:2px 0 8px;font-weight:700">Độc lập - Tự do - Hạnh phúc</p>
    <h1>HỢP ĐỒNG HỢP TÁC CUNG CẤP DỊCH VỤ LƯU TRÚ TRỰC TUYẾN</h1>
    <div>Số: <strong><?= e($hd['So_Hop_Dong']) ?></strong> · Trạng thái quy trình: <strong><?= e($meta['label']) ?></strong></div>
</div>

<p><strong>BÊN A (Nền tảng trung gian thương mại điện tử):</strong> Hệ thống đặt phòng trực tuyến <strong>BookingOne</strong>.</p>
<div class="box">
    <strong>BÊN B (Đối tác Cơ sở lưu trú):</strong> <?= e($hd['Ten_Phap_Nhan']) ?><br>
    Mã số thuế: <strong><?= e((string)($hd['Ma_So_Thue'] ?: 'Chưa cập nhật')) ?></strong> ·
    Cơ sở lưu trú: <strong><?= e($hd['Ten_Khach_San']) ?></strong><br>
    Địa chỉ: <?= e($hd['Dia_Chi_Khach_San']) ?><br>
    Người đại diện: <strong><?= e($hd['Ten_Nguoi_Dai_Dien']) ?></strong><?= $chucVuDaiDien !== '' ? ' (' . e($chucVuDaiDien) . ')' : '' ?> ·
    Email: <?= e($hd['Email_Doi_Tac']) ?> · SĐT: <?= e($hd['So_Dien_Thoai']) ?>
</div>

<p><strong>Điều 1. Phạm vi hợp tác &amp; Hiển thị bán phòng:</strong> Bên B ủy quyền cho Bên A niêm yết thông tin phòng, tiện nghi, giá bán thực tế và tồn phòng theo ngày do Bên B cập nhật và được xác minh. Chỉ kích hoạt nhận đặt phòng trực tuyến khi đủ hợp đồng, giá, tồn phòng và chính sách thanh toán hợp lệ.</p>
<p><strong>Điều 2. Hoa hồng nền tảng &amp; Thanh toán:</strong> Tỷ lệ hoa hồng BookingOne là <strong><?= number_format((float)$hd['Ty_Le_Hoa_Hong'], 2) ?>%</strong> trên giá trị đơn đặt phòng hoàn tất/hợp lệ. Chính sách thanh toán áp dụng: <strong><?= e($payPolicyLabel) ?></strong> <?= e($payPolicySuffix) ?>.</p>
<p><strong>Điều 3. Chính sách hủy đơn &amp; Hoàn tiền:</strong> <?= e($hd['Chinh_Sach_Huy_Mac_Dinh']) ?>. Chính sách tại thời điểm đặt đơn được khóa bất biến làm căn cứ giải quyết khiếu nại.</p>
<p><strong>Điều 4. Thời hạn hiệu lực &amp; Kiểm chứng toàn vẹn:</strong> Từ ngày <strong><?= e($ngayBatDauFmt) ?></strong> đến ngày <strong><?= e($ngayKetThucFmt) ?></strong>. Mã kiểm chứng toàn vẹn nội dung nội bộ (SHA-256): <code><?= e($snapshotHash !== '' ? $snapshotHash : 'Chưa khởi tạo') ?></code>.</p>
<p class="integrity-note"><em>Lưu ý pháp lý:</em> Mã băm SHA-256 trên chỉ phục vụ đối chiếu tính toàn vẹn dữ liệu nội bộ trên hệ thống BookingOne, không tự động có giá trị thay thế chữ ký số công cộng (CA) hoặc hợp đồng thương mại có dấu pháp nhân khi triển khai chính thức.</p>
<?php if (!empty($hd['Dieu_Khoan_Bo_Sung'])): ?>
<p><strong>Điều 5. Điều khoản bổ sung:</strong> <?= nl2br(e((string)$hd['Dieu_Khoan_Bo_Sung'])) ?></p>
<?php endif; ?>

<div class="sig-grid">
    <div class="sig-box">
        <strong>ĐẠI DIỆN BÊN A (BOOKINGONE)</strong><br>
        <?php if ($isVerifiedByAdmin): ?>
            <div style="color:#166534;font-weight:700;margin-top:18px">ĐÃ XÁC MINH HIỆU LỰC</div>
            <div style="font-size:12px">Thời điểm: <?= e($ngayXacMinhFmt) ?></div>
        <?php else: ?>
            <div style="color:#b45309;font-weight:700;margin-top:18px">CHƯA XÁC MINH HIỆU LỰC</div>
            <div style="font-size:12px">(Chờ đối tác chấp thuận &amp; Quản trị viên đối soát)</div>
        <?php endif; ?>
    </div>
    <div class="sig-box">
        <strong>ĐẠI DIỆN BÊN B (ĐỐI TÁC)</strong><br>
        <?php if ($isSignedByPartner): ?>
            <div style="color:#166534;font-weight:700;margin-top:18px">ĐÃ CHẤP THUẬN ĐIỆN TỬ TRÊN HỆ THỐNG</div>
            <div style="font-size:12px">Người xác nhận: <?= e((string)$hd['Ten_Nguoi_Ky_Doi_Tac']) ?> · <?= e($ngayDoiTacKyFmt) ?></div>
        <?php else: ?>
            <div style="color:#b91c1c;font-weight:700;margin-top:18px">CHƯA KÝ KẾT</div>
            <div style="font-size:12px">(Hợp đồng chưa có xác nhận của Bên B)</div>
        <?php endif; ?>
    </div>
</div>
<script<?= function_exists('boCspNonce') ? ' nonce="' . htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') . '"' : '' ?>>
document.addEventListener('DOMContentLoaded', function () {
    var btn = document.getElementById('btnPrintContract');
    if (btn) {
        btn.addEventListener('click', function () {
            window.print();
        });
    }
});
</script>
</body>
</html>

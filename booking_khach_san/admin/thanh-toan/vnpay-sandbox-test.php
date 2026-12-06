<?php
/**
 * admin/thanh-toan/vnpay-sandbox-test.php
 * Báo cáo 90 — Luồng giao dịch VNPay Sandbox API 2.1.0 cách ly bằng dữ liệu TEST.
 * - Tái sử dụng createVnpayTransactionAndUrl(), vnpay-return.php, vnpay-ipn.php và bảng THANHTOAN / DATPHONG.
 * - Chỉ dành cho admin / operator được phân quyền; chặn khách hàng thường và hotel_admin.
 * - Chỉ tạo bản ghi gắn nhãn Moi_Truong_Du_Lieu='test', Nguon_Du_Lieu_Giao_Dich='test' trên khách sạn Demo ẩn (#1),
 *   TUYỆT ĐỐI không bật thanh toán cho 144 khách sạn reference, không tạo doanh thu thương mại giả, không in Secret Key.
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/vnpay-functions.php';

requireAdminStrict();

$userId    = currentUserId();
$userRole  = currentUserRole();
$userEmail = currentUserEmail();

if (!canExecuteVnpaySandboxPayment($userId, $userRole, $userEmail)) {
    http_response_code(403);
    echo 'Bạn không có quyền truy cập trang kiểm thử VNPay Sandbox.';
    exit;
}

$db = (new Database())->getConnection();

// Bảng mệnh giá TEST cố định phía server (không tin số tiền frontend tự truyền)
$serverPresets = [
    'p100k' => ['amount' => 100000.0, 'label' => '100.000 ₫ (Gói kiểm thử chuẩn — thanh toán Sandbox)'],
    'p250k' => ['amount' => 250000.0, 'label' => '250.000 ₫ (Gói kiểm thử trung bình — thanh toán Sandbox)'],
    'p500k' => ['amount' => 500000.0, 'label' => '500.000 ₫ (Gói kiểm thử cao — thanh toán Sandbox)'],
];

$flash    = '';
$flashErr = '';
$createdPaymentUrl = '';
$createdTxnRef     = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        http_response_code(403);
        $flashErr = 'Phiên làm việc không hợp lệ (CSRF).';
    } else {
        $action = trim((string)($_POST['action'] ?? ''));
        if ($action === 'create_sandbox_tx') {
            $presetKey = trim((string)($_POST['preset_code'] ?? ''));
            $payType   = (($_POST['pay_type'] ?? 'full') === 'deposit') ? 'deposit' : 'full';
            if (!isset($serverPresets[$presetKey])) {
                $flashErr = 'Gói mệnh giá kiểm thử không hợp lệ (chỉ chấp nhận mệnh giá cố định phía server).';
            } else {
                $envCheck = getVnpayEnvironmentStatus();
                if (empty($envCheck['has_secret_key'])) {
                    $flashErr = 'BLOCKED: Chưa có VNPAY_HASH_SECRET mới trong file bảo mật ngoài webroot (storage_secure_config/vnpay_merchant.local.env). Vui lòng nhập Secret Key mới vào file cục bộ trước khi tạo kết nối thật tới VNPay Sandbox.';
                } else {
                    // Tìm 1 khách sạn Demo ẩn (An_Danh_Muc_Chinh = 1, không phải reference) để cách ly 100% khỏi 144 KS công khai
                    $demoHotelId = (int)$db->query("SELECT Ma_Khach_San FROM KHACHSAN WHERE An_Danh_Muc_Chinh = 1 AND Trang_Thai != 'reference' ORDER BY Ma_Khach_San ASC LIMIT 1")->fetchColumn();
                    if ($demoHotelId <= 0) {
                        $flashErr = 'Không tìm thấy khách sạn Demo ẩn để khởi tạo đơn TEST cách ly.';
                    } else {
                        $serverAmount = $serverPresets[$presetKey]['amount'];
                        $orderCode    = 'R90-TEST-' . date('YmdHis') . '-' . strtoupper(bin2hex(random_bytes(2)));
                        $ci           = date('Y-m-d', strtotime('+10 days'));
                        $co           = date('Y-m-d', strtotime('+11 days'));

                        $insDp = $db->prepare("
                            INSERT INTO DATPHONG (
                                Ma_Don_Dat_Phong, Ma_Xac_Nhan_Khach_San, Ma_Nguoi_Dung, Ma_Khach_San,
                                Ngay_Nhan_Phong, Ngay_Tra_Phong, So_Dem, Tam_Tinh, So_Tien_Giam, Tong_Tien,
                                Trang_Thai_Dat_Phong, Trang_Thai_Thanh_Toan,
                                Ten_Nguoi_Lien_He, Email_Lien_He, So_Dien_Thoai_Lien_He, Yeu_Cau_Dac_Biet,
                                Nguon_Du_Lieu_Giao_Dich, Moi_Truong_Du_Lieu, Trang_Thai_Xac_Minh_Du_Lieu
                            ) VALUES (
                                :code, 'SANDBOX-TEST-CONF', :uid, :hid,
                                :ci, :co, 1, :amt, 0, :amt2,
                                'da_xac_nhan', 'chua_thanh_toan',
                                'Sandbox Tester (R90)', :uemail, '0900000090', 'DON KIEM THU VNPAY SANDBOX R90 - CACH LY THUONG MAI',
                                'test', 'test', 'chua_xac_minh'
                            )
                        ");
                        $insDp->execute([
                            ':code'   => $orderCode,
                            ':uid'    => $userId,
                            ':hid'    => $demoHotelId,
                            ':ci'     => $ci,
                            ':co'     => $co,
                            ':amt'    => $serverAmount,
                            ':amt2'   => $serverAmount,
                            ':uemail' => $userEmail !== '' ? $userEmail : 'admin@bookingone.local',
                        ]);
                        $newBookingId = (int)$db->lastInsertId();

                        $clientIp = (string)($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
                        $res = createVnpayTransactionAndUrl($db, $newBookingId, $payType, $clientIp);
                        if (!empty($res['ok'])) {
                            if (!empty($_POST['auto_redirect'])) {
                                header('Location: ' . $res['payment_url']);
                                exit;
                            }
                            $createdPaymentUrl = (string)$res['payment_url'];
                            $createdTxnRef     = (string)$res['txn_ref'];
                            $flash = 'Đã tạo đơn TEST cách ly ' . $orderCode . ' và sinh Payment URL chuẩn VNPay v2.1.0 (Mã GD: ' . $createdTxnRef . ').';
                        } else {
                            $flashErr = (string)($res['message'] ?? 'Không tạo được Payment URL.');
                        }
                    }
                }
            }
        } elseif ($action === 'cleanup_sandbox_test') {
            $db->beginTransaction();
            try {
                $testIds = $db->query("SELECT Ma_Dat_Phong FROM DATPHONG WHERE Ma_Don_Dat_Phong LIKE 'R90-TEST-%' AND Moi_Truong_Du_Lieu = 'test'")->fetchAll(PDO::FETCH_COLUMN);
                $deletedCount = count($testIds);
                if ($deletedCount > 0) {
                    $inList = implode(',', array_map('intval', $testIds));
                    $db->exec("DELETE FROM HOA_HONG_DON WHERE Ma_Dat_Phong IN ({$inList})");
                    $db->exec("DELETE FROM THANHTOAN WHERE Ma_Dat_Phong IN ({$inList})");
                    $db->exec("DELETE FROM DATPHONG WHERE Ma_Dat_Phong IN ({$inList})");
                }
                $db->commit();
                $flash = 'Đã dọn sạch ' . $deletedCount . ' đơn & giao dịch kiểm thử R90-TEST khỏi CSDL.';
            } catch (Throwable $e) {
                if ($db->inTransaction()) $db->rollBack();
                $flashErr = 'Lỗi khi dọn dữ liệu kiểm thử Sandbox.';
            }
        }
    }
}

$envStatus = getVnpayEnvironmentStatus();
$testRows  = $db->query("
    SELECT tt.Ma_Thanh_Toan, tt.Ma_Giao_Dich, tt.So_Tien, tt.Trang_Thai, tt.Ngay_Thanh_Toan, tt.Noi_Dung,
           dp.Ma_Dat_Phong, dp.Ma_Don_Dat_Phong, dp.Trang_Thai_Thanh_Toan, dp.Moi_Truong_Du_Lieu
    FROM   THANHTOAN tt
    JOIN   DATPHONG dp ON dp.Ma_Dat_Phong = tt.Ma_Dat_Phong
    WHERE  dp.Ma_Don_Dat_Phong LIKE 'R90-TEST-%' AND dp.Moi_Truong_Du_Lieu = 'test'
    ORDER  BY tt.Ma_Thanh_Toan DESC
    LIMIT  20
")->fetchAll(PDO::FETCH_ASSOC);

$pageTitle = 'Kiểm thử VNPay Sandbox API 2.1.0 – ' . SITE_NAME;
include __DIR__ . '/../includes/admin-shell-top.php';

$sandboxAlerts = [
    [
        'key'            => 'vnpay.sandbox_lock',
        'severity'       => empty($envStatus['has_secret_key']) ? 'action' : 'info',
        'category'       => 'finance',
        'category_label' => 'An toàn cổng thanh toán',
        'title'          => 'Chế độ Thanh toán Thực (LIVE) đang TẮT tuyệt đối — Chỉ cho phép VNPay Sandbox cách ly',
        'cause'          => 'Các khách sạn tham khảo bị khóa thanh toán trực tuyến; mọi đơn kiểm thử được gắn nhãn môi trường kiểm thử trên khách sạn Demo ẩn, hoàn toàn tách biệt khỏi doanh thu thương mại và không bao giờ hiển thị khóa bí mật.',
    ],
];
?>
<div class="ha-page">
    <section class="ha-page-hero">
        <div>
            <span class="ha-eyebrow ha-eyebrow--amber"><i class="fa-solid fa-flask-vial"></i> CÔNG CỤ KIỂM THỬ CỔNG THANH TOÁN</span>
            <h1>Kiểm thử VNPay Sandbox API 2.1.0</h1>
            <p>
                Công cụ dành riêng cho Admin Tổng kiểm tra ký chữ ký HMAC-SHA512 và luồng Sandbox cách ly thương mại.
                Mã Merchant: <strong><?= e($envStatus['tmn_code_masked'] ?: 'Chưa cấu hình') ?></strong> · Chế độ: <strong>Chỉ Sandbox (LIVE tắt)</strong>.
            </p>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
            <span class="ha-badge ha-badge--green"><i class="fa-solid fa-shield-halved"></i> Thanh toán thực: TẮT</span>
            <a href="<?= BASE_URL ?>admin/thanh-toan/" class="ha-btn ha-btn--outline ha-btn--sm">
                <i class="fa-solid fa-arrow-left"></i> Nhật ký thanh toán
            </a>
        </div>
    </section>

    <?php if (function_exists('admRenderFlashBanner')): ?>
        <?= admRenderFlashBanner($flash, $flashErr) ?>
    <?php else: ?>
        <?php if ($flash): ?><div class="ha-alert ha-alert--success"><i class="fa-solid fa-circle-check"></i><span><?= e($flash) ?></span></div><?php endif; ?>
        <?php if ($flashErr): ?><div class="ha-alert ha-alert--error"><i class="fa-solid fa-circle-exclamation"></i><span><?= e($flashErr) ?></span></div><?php endif; ?>
    <?php endif; ?>

    <?php if (function_exists('admRenderAlertStack')): ?>
        <?= admRenderAlertStack($sandboxAlerts, ['max_visible' => 2]) ?>
    <?php endif; ?>

    <!-- 1. Trạng thái cấu hình bảo mật ngoài webroot -->
    <section class="ha-card">
        <div class="ha-card-head">
            <div>
                <h2 class="ha-card-title"><i class="fa-solid fa-shield-halved" style="color:#0284c7;margin-right:6px"></i>1. Trạng thái cấu hình Merchant Sandbox &amp; Endpoint</h2>
                <p class="ha-card-sub">Khóa bí mật được lưu cục bộ ngoài thư mục công khai và ẩn hoàn toàn khỏi giao diện.</p>
            </div>
            <span class="ha-badge <?= !empty($envStatus['is_sandbox']) ? 'ha-badge--blue' : 'ha-badge--red' ?>">
                <?= !empty($envStatus['is_sandbox']) ? 'Môi trường Sandbox' : 'Bị chặn Production' ?>
            </span>
        </div>

        <div class="adm-stat-strip-4" style="margin-bottom:14px">
            <div class="adm-stat-card">
                <div class="ha-field-lbl">Tệp cấu hình bảo mật</div>
                <div style="margin-top:6px">
                    <?php if (!empty($envStatus['config_outside_webroot'])): ?>
                        <span class="ha-badge ha-badge--green"><i class="fa-solid fa-check"></i> Đã tách ngoài webroot</span>
                    <?php else: ?>
                        <span class="ha-badge ha-badge--red"><i class="fa-solid fa-xmark"></i> Chưa khởi tạo</span>
                    <?php endif; ?>
                </div>
            </div>
            <div class="adm-stat-card">
                <div class="ha-field-lbl">Mã Merchant Sandbox</div>
                <div class="ha-field-val" style="font-size:15px;margin-top:4px"><?= e($envStatus['tmn_code_masked'] ?: 'Chưa có') ?></div>
            </div>
            <div class="adm-stat-card">
                <div class="ha-field-lbl">Khóa bí mật HMAC-SHA512</div>
                <div style="margin-top:6px">
                    <?php if (!empty($envStatus['has_secret_key'])): ?>
                        <span class="ha-badge ha-badge--green"><i class="fa-solid fa-lock"></i> Đã nạp cục bộ (ẩn giá trị)</span>
                    <?php else: ?>
                        <span class="ha-badge ha-badge--red"><i class="fa-solid fa-triangle-exclamation"></i> Chưa nạp khóa</span>
                    <?php endif; ?>
                </div>
            </div>
            <div class="adm-stat-card">
                <div class="ha-field-lbl">Khóa an toàn Thương mại</div>
                <div style="margin-top:6px">
                    <span class="ha-badge ha-badge--green"><i class="fa-solid fa-ban"></i> Thanh toán thực: TẮT</span>
                </div>
            </div>
        </div>

        <div class="ha-field-grid-2">
            <div class="ha-field-box">
                <div class="ha-field-lbl">Đường dẫn cổng thanh toán Sandbox</div>
                <div class="ha-field-val" style="font-size:12.5px;word-break:break-all"><?= e((string)$envStatus['vnp_url']) ?></div>
            </div>
            <div class="ha-field-box">
                <div class="ha-field-lbl">Đường dẫn nhận kết quả trình duyệt</div>
                <div class="ha-field-val" style="font-size:12.5px;word-break:break-all"><?= e((string)$envStatus['return_url']) ?></div>
            </div>
            <div class="ha-field-box" style="grid-column:1/-1">
                <div class="ha-field-lbl">Đường dẫn IPN Server-to-Server (HTTPS công khai cho Sandbox)</div>
                <div class="ha-field-val" style="font-size:12.5px;word-break:break-all">
                    <?= e($envStatus['ipn_url_public'] !== '' ? (string)$envStatus['ipn_url_public'] : 'Chưa cấu hình tên miền HTTPS công khai cho IPN Sandbox') ?>
                </div>
                <div style="font-size:12px;color:#64748b;margin-top:4px">
                    Khi mở kết nối HTTPS từ bên ngoài để VNPay Sandbox gọi IPN, tường lửa ứng dụng tự động khóa toàn bộ khu vực quản trị khỏi địa chỉ truy cập ngoài máy chủ cục bộ.
                </div>
            </div>
        </div>
    </section>

    <?php if ($createdPaymentUrl !== ''): ?>
    <section class="ha-card" style="border-color:#86efac;background:#f0fdf4">
        <div class="ha-card-head" style="margin-bottom:10px">
            <div>
                <h2 class="ha-card-title" style="color:#166534"><i class="fa-solid fa-circle-check"></i> Đường dẫn thanh toán Sandbox đã ký HMAC-SHA512</h2>
                <p class="ha-card-sub" style="color:#15803d">Mã giao dịch kiểm thử: <strong><?= e($createdTxnRef) ?></strong></p>
            </div>
            <a href="<?= e($createdPaymentUrl) ?>" target="_blank" rel="noopener" class="ha-btn ha-btn--emerald ha-btn--sm">
                <i class="fa-solid fa-up-right-from-square"></i> Mở cổng VNPay Sandbox
            </a>
        </div>
        <div style="word-break:break-all;font-family:Consolas,monospace;font-size:12px;background:#fff;padding:10px 12px;border-radius:10px;border:1px solid #bbf7d0;color:#0f172a">
            <?= e($createdPaymentUrl) ?>
        </div>
    </section>
    <?php endif; ?>

    <!-- 2. Tạo giao dịch Sandbox TEST cách ly -->
    <section class="ha-card">
        <div class="ha-card-head">
            <div>
                <h2 class="ha-card-title"><i class="fa-solid fa-signature" style="color:#0284c7;margin-right:6px"></i>2. Khởi tạo giao dịch kiểm thử cách ly</h2>
                <p class="ha-card-sub">Mệnh giá cố định ở phía máy chủ; gắn nhãn dữ liệu kiểm thử để tách biệt hoàn toàn khỏi báo cáo thương mại.</p>
            </div>
        </div>
        <form method="POST" class="adm-filter-bar adm-filter-bar--auto">
            <input type="hidden" name="csrf_token" value="<?= e(generateCsrfToken()) ?>">
            <input type="hidden" name="action" value="create_sandbox_tx">
            <div class="adm-filter-field" style="flex:2;min-width:260px">
                <label class="ha-label" for="vnpTestPresetCode">Mệnh giá kiểm thử cố định (phía máy chủ)</label>
                <select id="vnpTestPresetCode" name="preset_code" class="ha-select">
                    <?php foreach ($serverPresets as $pk => $pv): ?>
                    <option value="<?= e($pk) ?>"><?= e($pv['label']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="adm-filter-field">
                <label class="ha-label" for="vnpTestPayType">Hình thức thanh toán</label>
                <select id="vnpTestPayType" name="pay_type" class="ha-select">
                    <option value="full">Thanh toán 100%</option>
                    <option value="deposit">Đặt cọc 30%</option>
                </select>
            </div>
            <div class="adm-filter-actions">
                <button type="submit" class="ha-btn ha-btn--primary" <?= empty($envStatus['has_secret_key']) ? 'disabled title="Cần nạp khóa bí mật Sandbox ngoài webroot trước"' : '' ?>>
                    <i class="fa-solid fa-signature"></i> Tạo giao dịch &amp; Ký URL
                </button>
            </div>
        </form>
    </section>

    <!-- 3. Danh sách giao dịch kiểm thử & dọn sạch -->
    <section class="ha-card">
        <div class="ha-card-head">
            <div>
                <h2 class="ha-card-title"><i class="fa-solid fa-list-check" style="color:#0284c7;margin-right:6px"></i>3. Danh sách giao dịch kiểm thử cách ly (<?= count($testRows) ?>)</h2>
                <p class="ha-card-sub">Chỉ liệt kê các đơn kiểm thử Sandbox được gắn nhãn môi trường kiểm thử (không ảnh hưởng dữ liệu lịch sử hoặc thương mại).</p>
            </div>
            <?php if (!empty($testRows)): ?>
            <form method="POST" style="margin:0" data-adm-confirm="Bạn chắc chắn muốn xóa toàn bộ đơn và giao dịch kiểm thử Sandbox khỏi dữ liệu kiểm thử?" data-adm-confirm-title="Dọn sạch dữ liệu kiểm thử" data-adm-confirm-tone="danger">
                <input type="hidden" name="csrf_token" value="<?= e(generateCsrfToken()) ?>">
                <input type="hidden" name="action" value="cleanup_sandbox_test">
                <button type="submit" class="ha-btn ha-btn--soft-danger ha-btn--sm">
                    <i class="fa-solid fa-trash-can"></i> Dọn sạch dữ liệu kiểm thử
                </button>
            </form>
            <?php endif; ?>
        </div>

        <?php if (empty($testRows)): ?>
            <?php if (function_exists('admRenderEmptyState')): ?>
                <?= admRenderEmptyState('Chưa có bản ghi kiểm thử Sandbox nào', 'Các giao dịch lịch sử gốc đang được bảo toàn nguyên vẹn. Bạn có thể tạo giao dịch kiểm thử cách ly phía trên và dọn sạch sau khi hoàn tất.', 'fa-flask-vial') ?>
            <?php else: ?>
                <div class="ha-empty">
                    <i class="fa-solid fa-flask-vial"></i>
                    <div>Hiện không có bản ghi kiểm thử Sandbox nào trong CSDL.</div>
                </div>
            <?php endif; ?>
        <?php else: ?>
        <div class="ha-table-wrap">
            <table class="ha-table adm-table adm-table--dense">
                <thead>
                    <tr>
                        <th>Mã đơn kiểm thử</th>
                        <th>Mã tham chiếu VNPay</th>
                        <th style="text-align:right">Số tiền</th>
                        <th>Trạng thái GD</th>
                        <th>Trạng thái đơn</th>
                        <th>Thời gian</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($testRows as $tr):
                        $txDate = function_exists('admFormatDateTime') ? admFormatDateTime((string)($tr['Ngay_Thanh_Toan'] ?? '')) : (string)($tr['Ngay_Thanh_Toan'] ?? '—');
                    ?>
                    <tr>
                        <td><strong><?= e((string)$tr['Ma_Don_Dat_Phong']) ?></strong></td>
                        <td style="font-size:12px;color:#2563eb;font-weight:700;word-break:break-all"><?= e((string)$tr['Ma_Giao_Dich']) ?></td>
                        <td style="text-align:right;font-weight:800;white-space:nowrap"><?= formatPrice((float)$tr['So_Tien']) ?></td>
                        <td>
                            <?= function_exists('admRenderStatusBadge') ? admRenderStatusBadge('payment', (string)$tr['Trang_Thai']) : e(getTransactionStatusMeta((string)$tr['Trang_Thai'])['label']) ?>
                        </td>
                        <td>
                            <?= function_exists('admRenderStatusBadge') ? admRenderStatusBadge('payment', (string)$tr['Trang_Thai_Thanh_Toan']) : e(getBookingPaymentStatusMeta((string)$tr['Trang_Thai_Thanh_Toan'])['label']) ?>
                        </td>
                        <td style="font-size:12px;color:#475569;white-space:nowrap"><?= e($txDate) ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>
</div>
<?php include __DIR__ . '/../includes/admin-shell-bottom.php'; ?>

<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/refund-functions.php';
requireLogin();

$db   = (new Database())->getConnection();
$uid  = currentUserId();
$bid  = (int)($_REQUEST['booking_id'] ?? 0);
$sent = isset($_GET['sent']);
$csrf = generateCsrfToken();

$flashError = (string)($_SESSION['refund_flash_error'] ?? '');
unset($_SESSION['refund_flash_error']);

$formOld = [
    'ly_do'               => '',
    'so_tien'             => '',
    'phuong_thuc'         => 'chuyen_khoan',
    'bank_name'           => '',
    'bank_account_number' => '',
    'bank_account_holder' => '',
    'ghi_chu'             => '',
];

// [WR-POST-005] Xử lý gửi yêu cầu hoàn tiền có trường tài khoản ngân hàng có cấu trúc (không phá vỡ schema HOANTIEN)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $bid > 0) {
    if (!verifyCsrfToken((string)($_POST['csrf_token'] ?? ''))) {
        http_response_code(403);
        $flashError = 'Phiên làm việc hoặc mã bảo mật CSRF không hợp lệ. Vui lòng tải lại trang.';
    } else {
        $formOld['ly_do']               = trim((string)($_POST['ly_do'] ?? ''));
        $formOld['so_tien']             = trim((string)($_POST['so_tien'] ?? ''));
        $formOld['phuong_thuc']         = trim((string)($_POST['phuong_thuc'] ?? 'chuyen_khoan'));
        $formOld['bank_name']           = trim((string)($_POST['bank_name'] ?? ''));
        $formOld['bank_account_number'] = preg_replace('/\s+/', '', trim((string)($_POST['bank_account_number'] ?? '')));
        $formOld['bank_account_holder'] = trim((string)($_POST['bank_account_holder'] ?? ''));
        $formOld['ghi_chu']             = trim((string)($_POST['ghi_chu'] ?? ''));

        $bankErr = '';
        if ($formOld['phuong_thuc'] === 'chuyen_khoan') {
            if ($formOld['bank_name'] === '') {
                $bankErr = 'Vui lòng nhập hoặc chọn Tên ngân hàng nhận hoàn tiền.';
            } elseif ($formOld['bank_account_number'] === '' || !preg_match('/^[0-9A-Za-z\-]{6,24}$/', $formOld['bank_account_number'])) {
                $bankErr = 'Số tài khoản ngân hàng không hợp lệ (6–24 ký tự số/chữ).';
            } elseif ($formOld['bank_account_holder'] === '' || mb_strlen($formOld['bank_account_holder'], 'UTF-8') < 2) {
                $bankErr = 'Vui lòng nhập đầy đủ Tên chủ tài khoản nhận hoàn tiền.';
            }
        }

        if ($bankErr !== '') {
            $flashError = $bankErr;
        } else {
            $noteParts = [];
            if ($formOld['bank_name'] !== '' || $formOld['bank_account_number'] !== '' || $formOld['bank_account_holder'] !== '') {
                $noteParts[] = sprintf(
                    '[TK Nhận hoàn tiền] Ngân hàng: %s | Số TK: %s | Chủ TK: %s',
                    $formOld['bank_name'] !== '' ? $formOld['bank_name'] : '—',
                    $formOld['bank_account_number'] !== '' ? $formOld['bank_account_number'] : '—',
                    mb_strtoupper($formOld['bank_account_holder'] !== '' ? $formOld['bank_account_holder'] : '—', 'UTF-8')
                );
            }
            if ($formOld['ghi_chu'] !== '') {
                $noteParts[] = 'Ghi chú: ' . $formOld['ghi_chu'];
            }
            $payload = $_POST;
            $payload['ghi_chu'] = implode("\n", $noteParts);

            $res = createRefundRequest($db, $uid, $bid, $payload);
            if (!empty($res['success'])) {
                header('Location: ' . BASE_URL . 'hoan-tien.php?sent=1');
                exit;
            }
            $flashError = (string)($res['message'] ?? 'Không thể gửi yêu cầu hoàn tiền.');
        }
    }
}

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

// Danh sách đơn có phát sinh thanh toán (cọc hoặc đã thanh toán đủ) thuộc user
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
        <form method="POST" action="<?= BASE_URL ?>hoan-tien.php?booking_id=<?= $bid ?>" style="margin-top:16px" id="refundRequestForm">
            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
            <input type="hidden" name="booking_id" value="<?= $bid ?>">
            <div class="pf-grid" style="display:grid;grid-template-columns:1fr 1fr;gap:14px">
                <div class="auth-field">
                    <label>Lý do hoàn tiền <span class="req">*</span></label>
                    <select name="ly_do" style="height:46px;padding:0 12px;border:1.5px solid #e5e7eb;border-radius:10px;font-size:14px;outline:none;width:100%" required>
                        <option value="">-- Chọn lý do --</option>
                        <option value="huy_don" <?= $formOld['ly_do'] === 'huy_don' ? 'selected' : '' ?>>Đã hủy đặt phòng</option>
                        <option value="khach_san_loi" <?= $formOld['ly_do'] === 'khach_san_loi' ? 'selected' : '' ?>>Khách sạn không đúng mô tả / Bồi thường sự cố</option>
                        <option value="hoan_coc" <?= $formOld['ly_do'] === 'hoan_coc' ? 'selected' : '' ?>>Hoàn một phần tiền cọc</option>
                        <option value="thanh_toan_sai" <?= $formOld['ly_do'] === 'thanh_toan_sai' ? 'selected' : '' ?>>Thanh toán sai / thừa số tiền</option>
                        <option value="khac" <?= $formOld['ly_do'] === 'khac' ? 'selected' : '' ?>>Ưu đãi / Bồi thường / Lý do khác</option>
                    </select>
                </div>
                <div class="auth-field">
                    <label>Số tiền đề xuất hoàn (tối đa <?= formatPrice($elig['max_refundable']) ?>)</label>
                    <div class="auth-input-wrap">
                        <i class="fa-solid fa-dong-sign"></i>
                        <input type="number" name="so_tien" placeholder="Để trống = hoàn tối đa"
                               value="<?= e($formOld['so_tien']) ?>"
                               min="1000" max="<?= (float)$elig['max_refundable'] ?>">
                    </div>
                </div>
                <div class="auth-field" style="grid-column:1/-1">
                    <label>Phương thức nhận hoàn tiền <span class="req">*</span></label>
                    <select name="phuong_thuc" id="refundMethodSelect" style="height:46px;padding:0 12px;border:1.5px solid #e5e7eb;border-radius:10px;font-size:14px;outline:none;width:100%">
                        <option value="chuyen_khoan" <?= $formOld['phuong_thuc'] === 'chuyen_khoan' ? 'selected' : '' ?>>Chuyển khoản ngân hàng</option>
                        <option value="vi_dien_tu" <?= $formOld['phuong_thuc'] === 'vi_dien_tu' ? 'selected' : '' ?>>Ví điện tử</option>
                        <option value="tien_mat" <?= $formOld['phuong_thuc'] === 'tien_mat' ? 'selected' : '' ?>>Tiền mặt tại quầy</option>
                    </select>
                </div>

                <!-- Thông tin tài khoản ngân hàng có cấu trúc (WR-POST-005) -->
                <div id="bankRefundFields" style="grid-column:1/-1;background:#f8fafc;border:1.5px solid #cbd5e1;border-radius:12px;padding:14px 16px;<?= $formOld['phuong_thuc'] === 'chuyen_khoan' ? '' : 'display:none;' ?>">
                    <div style="font-size:13px;font-weight:700;color:#0f172a;margin-bottom:10px">
                        <i class="fa-solid fa-building-columns" style="color:#0284c7"></i> Thông tin tài khoản ngân hàng nhận hoàn tiền
                    </div>
                    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:12px">
                        <div class="auth-field" style="margin:0">
                            <label for="bank_name">Tên ngân hàng <span class="req">*</span></label>
                            <div class="auth-input-wrap" style="background:#fff">
                                <i class="fa-solid fa-landmark"></i>
                                <input type="text" id="bank_name" name="bank_name" list="vnBankList"
                                       value="<?= e($formOld['bank_name']) ?>"
                                       placeholder="VD: Vietcombank, BIDV, Techcombank..."
                                       <?= $formOld['phuong_thuc'] === 'chuyen_khoan' ? 'required' : '' ?>>
                                <datalist id="vnBankList">
                                    <option value="Vietcombank"></option>
                                    <option value="BIDV"></option>
                                    <option value="VietinBank"></option>
                                    <option value="Agribank"></option>
                                    <option value="Techcombank"></option>
                                    <option value="MB Bank"></option>
                                    <option value="ACB"></option>
                                    <option value="VPBank"></option>
                                    <option value="Sacombank"></option>
                                    <option value="TPBank"></option>
                                    <option value="VIB"></option>
                                    <option value="HDBank"></option>
                                    <option value="SHB"></option>
                                    <option value="MSB"></option>
                                    <option value="OCB"></option>
                                </datalist>
                            </div>
                        </div>
                        <div class="auth-field" style="margin:0">
                            <label for="bank_account_number">Số tài khoản <span class="req">*</span></label>
                            <div class="auth-input-wrap" style="background:#fff">
                                <i class="fa-solid fa-hashtag"></i>
                                <input type="text" id="bank_account_number" name="bank_account_number"
                                       value="<?= e($formOld['bank_account_number']) ?>"
                                       placeholder="Nhập số tài khoản nhận tiền"
                                       pattern="[0-9A-Za-z\-]{6,24}"
                                       <?= $formOld['phuong_thuc'] === 'chuyen_khoan' ? 'required' : '' ?>>
                            </div>
                        </div>
                        <div class="auth-field" style="margin:0">
                            <label for="bank_account_holder">Tên chủ tài khoản <span class="req">*</span></label>
                            <div class="auth-input-wrap" style="background:#fff">
                                <i class="fa-solid fa-user-check"></i>
                                <input type="text" id="bank_account_holder" name="bank_account_holder"
                                       value="<?= e($formOld['bank_account_holder']) ?>"
                                       placeholder="NGUYEN VAN A (viết in hoa không dấu)"
                                       style="text-transform:uppercase"
                                       <?= $formOld['phuong_thuc'] === 'chuyen_khoan' ? 'required' : '' ?>>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="auth-field" style="grid-column:1/-1">
                    <label>Ghi chú thêm</label>
                    <textarea name="ghi_chu" rows="3" style="width:100%;padding:12px;border:1.5px solid #e5e7eb;border-radius:10px;font-size:14px;font-family:inherit;resize:vertical;outline:none;box-sizing:border-box" placeholder="Thông tin ví điện tử hoặc ghi chú bổ sung cho bộ phận vận hành..."><?= e($formOld['ghi_chu']) ?></textarea>
                </div>
            </div>
            <div class="booking-action-bar" style="margin-top:16px">
                <a href="<?= BASE_URL ?>chi-tiet-don-dat-phong.php?id=<?= $bid ?>" class="btn btn-outline-primary">Quay lại</a>
                <button type="submit" class="btn btn-primary"><i class="fa-solid fa-paper-plane"></i> Gửi yêu cầu</button>
            </div>
        </form>
        <script nonce="<?= htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') ?>">
        (function(){
            var sel = document.getElementById('refundMethodSelect');
            var box = document.getElementById('bankRefundFields');
            var fBank = document.getElementById('bank_name');
            var fNum  = document.getElementById('bank_account_number');
            var fHold = document.getElementById('bank_account_holder');
            if (!sel || !box) return;
            function syncBankFields() {
                var isBank = sel.value === 'chuyen_khoan';
                box.style.display = isBank ? '' : 'none';
                [fBank, fNum, fHold].forEach(function(el){
                    if (el) el.required = isBank;
                });
            }
            sel.addEventListener('change', syncBankFields);
            syncBankFields();
        })();
        </script>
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
                        <th style="padding:8px">Thông tin nhận &amp; xử lý</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($myRefundRequests as $req):
                        $rmeta = getRefundStatusMeta((string)$req['Trang_Thai']);
                        $rawReqNote = trim((string)($req['Ghi_Chu'] ?? ''));
                        $bankPreview = '';
                        if ($rawReqNote !== '' && preg_match('/^\[TK Nhận hoàn tiền\]\s*(.+)$/mu', $rawReqNote, $bm)) {
                            $bankPreview = preg_replace('/(Số TK:\s*)([0-9A-Za-z\-]{4,})/', '$1****', $bm[1]);
                            if (preg_match('/Số TK:\s*([0-9A-Za-z\-]{4,})/u', $bm[1], $nm)) {
                                $acctTail = substr($nm[1], -4);
                                $bankPreview = preg_replace('/Số TK:\s*[0-9A-Za-z\-]+/u', 'Số TK: ****' . $acctTail, $bm[1]);
                            }
                        }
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
                            <?php if ($bankPreview !== ''): ?>
                            <div style="margin-bottom:4px;color:#0369a1;font-weight:600"><i class="fa-solid fa-building-columns"></i> <?= e($bankPreview) ?></div>
                            <?php endif; ?>
                            <?= e((string)($req['Ly_Do_Xu_Ly'] ?? '—')) ?>
                            <?php if (!empty($req['Ma_Tham_Chieu_Hoan_Tien'])): ?>
                            <br><span style="font-family:monospace">Ref: <?= e($req['Ma_Tham_Chieu_Hoan_Tien']) ?></span>
                            <?php endif; ?>
                            <?php if (!empty($req['Ma_Giao_Dich_Hoan']) && (string)$req['Ma_Giao_Dich_Hoan'] !== (string)($req['Ma_Tham_Chieu_Hoan_Tien'] ?? '')): ?>
                            <br><span style="font-family:monospace;color:#0369a1">Mã GD hoàn: <?= e((string)$req['Ma_Giao_Dich_Hoan']) ?></span>
                            <?php endif; ?>
                            <?php if (!empty($req['Anh_Chung_Tu'])): ?>
                            <div style="margin-top:6px">
                                <a href="<?= e(boGetRefundProofViewUrl((int)$req['Ma_Hoan_Tien'])) ?>"
                                   target="_blank" rel="noopener"
                                   style="display:inline-flex;align-items:center;gap:5px;padding:4px 10px;border-radius:7px;background:#ecfdf5;border:1px solid #a7f3d0;color:#047857;font-size:12px;font-weight:700;text-decoration:none">
                                    <i class="fa-solid fa-file-image"></i> Xem chứng từ hoàn tiền
                                </a>
                            </div>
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

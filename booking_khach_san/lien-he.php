<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';

$db       = (new Database())->getConnection();
$isLogged = isLoggedIn();
$uid      = $isLogged ? currentUserId() : 0;

$sent         = false;
$ticketCode   = '';
$errors       = [];

// Giá trị mặc định cho form (tự điền thông tin tài khoản nếu đã đăng nhập)
$formVals = [
    'name'    => $isLogged ? currentUserName() : '',
    'email'   => $isLogged ? currentUserEmail() : '',
    'phone'   => '',
    'subject' => '',
    'message' => '',
];

if ($isLogged && $uid > 0 && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    try {
        $stUser = $db->prepare('SELECT Ho_Ten, Email, So_Dien_Thoai FROM NGUOIDUNG WHERE Ma_Nguoi_Dung = :uid LIMIT 1');
        $stUser->execute([':uid' => $uid]);
        $uRow = $stUser->fetch(PDO::FETCH_ASSOC);
        if ($uRow) {
            if (!empty($uRow['Ho_Ten']))        $formVals['name']  = (string)$uRow['Ho_Ten'];
            if (!empty($uRow['Email']))         $formVals['email'] = (string)$uRow['Email'];
            if (!empty($uRow['So_Dien_Thoai'])) $formVals['phone'] = (string)$uRow['So_Dien_Thoai'];
        }
    } catch (Throwable $e) {
        // Non-fatal prefill
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $formVals = [
        'name'    => trim((string)($_POST['name']    ?? '')),
        'email'   => trim((string)($_POST['email']   ?? '')),
        'phone'   => trim((string)($_POST['phone']   ?? '')),
        'subject' => trim((string)($_POST['subject'] ?? '')),
        'message' => trim((string)($_POST['message'] ?? '')),
    ];

    if (!verifyCsrfToken((string)($_POST['csrf_token'] ?? ''))) {
        http_response_code(403);
        $errors[] = 'Phiên làm việc hoặc mã bảo mật CSRF không hợp lệ.';
    } else {
        // Giới hạn tần suất gửi yêu cầu liên hệ (5 lần / 15 phút theo IP)
        $rateLimited = false;
        if (function_exists('boRateLimitCheck')) {
            $clientIp = function_exists('boGetClientIp') ? boGetClientIp() : (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
            $rl = boRateLimitCheck('lien_he_submit', $clientIp, 5, 900);
            if (empty($rl['allowed'])) {
                $rateLimited = true;
                $retrySec    = max(1, (int)($rl['retry_after'] ?? 60));
                $waitMin     = max(1, (int)ceil($retrySec / 60));
                http_response_code(429);
                header('Retry-After: ' . $retrySec);
                $errors[] = 'Bạn đã gửi quá số lần liên hệ cho phép (tối đa 5 yêu cầu / 15 phút). Vui lòng thử lại sau khoảng ' . $waitMin . ' phút.';
                if (function_exists('boLogSecurityAudit')) {
                    boLogSecurityAudit($db, 'contact_form_rate_limited', 'warning', $uid > 0 ? $uid : null, $isLogged ? currentUserRole() : 'guest', 'lien-he.php exceeded 5 submits / 15 min');
                }
            }
        }

        if (!$rateLimited) {
            $nameLen = mb_strlen($formVals['name'], 'UTF-8');
            $subLen  = mb_strlen($formVals['subject'], 'UTF-8');
            $msgLen  = mb_strlen($formVals['message'], 'UTF-8');

            if ($nameLen < 2 || $nameLen > 120) {
                $errors[] = 'Họ tên phải từ 2 đến 120 ký tự.';
            }
            if ($formVals['email'] === '' || mb_strlen($formVals['email'], 'UTF-8') > 150 || !filter_var($formVals['email'], FILTER_VALIDATE_EMAIL)) {
                $errors[] = 'Địa chỉ email không hợp lệ.';
            }
            if ($formVals['phone'] !== '' && (mb_strlen($formVals['phone'], 'UTF-8') > 30 || !preg_match('/^[0-9+\-\s().]{6,30}$/', $formVals['phone']))) {
                $errors[] = 'Số điện thoại không hợp lệ.';
            }
            if ($subLen < 3 || $subLen > 150) {
                $errors[] = 'Tiêu đề phải từ 3 đến 150 ký tự.';
            }
            if ($msgLen < 10 || $msgLen > 4000) {
                $errors[] = 'Nội dung hỗ trợ phải từ 10 đến 4.000 ký tự.';
            }

            if (empty($errors)) {
                $datePart = date('Ymd');
                $inserted = false;
                $stmtIns = $db->prepare("
                    INSERT INTO LIEN_HE_HOTRO (
                        Ma_Ticket, Ma_Nguoi_Dung, Ho_Ten, Email, So_Dien_Thoai,
                        Chu_De, Noi_Dung, Trang_Thai, Ngay_Tao, Ngay_Cap_Nhat
                    ) VALUES (
                        :ticket, :uid, :ho_ten, :email, :sdt,
                        :chu_de, :noi_dung, 'moi', NOW(), NOW()
                    )
                ");

                for ($attempt = 0; $attempt < 5; $attempt++) {
                    $candidate = 'LH-' . $datePart . '-' . strtoupper(bin2hex(random_bytes(2)));
                    try {
                        $stmtIns->execute([
                            ':ticket'   => $candidate,
                            ':uid'      => $uid > 0 ? $uid : null,
                            ':ho_ten'   => $formVals['name'],
                            ':email'    => $formVals['email'],
                            ':sdt'      => $formVals['phone'] !== '' ? $formVals['phone'] : null,
                            ':chu_de'   => $formVals['subject'],
                            ':noi_dung' => $formVals['message'],
                        ]);
                        $ticketCode = $candidate;
                        $inserted   = true;
                        $sent       = true;
                        break;
                    } catch (PDOException $ex) {
                        // Retry ONLY on duplicate key (SQLSTATE 23000)
                        if ((string)$ex->getCode() === '23000') {
                            continue;
                        }
                        error_log('[BookingOne][lien-he] Insert failed: ' . $ex->getMessage());
                        $errors[] = 'Không thể lưu yêu cầu hỗ trợ lúc này. Vui lòng thử lại sau.';
                        break;
                    }
                }
                if (!$inserted && empty($errors)) {
                    $errors[] = 'Không thể tạo mã yêu cầu hỗ trợ. Vui lòng thử lại.';
                }
            }
        }
    }
}

// Tải lịch sử yêu cầu hỗ trợ đã gửi của tài khoản đang đăng nhập
$myTickets = [];
if ($isLogged && $uid > 0) {
    try {
        $stTk = $db->prepare("
            SELECT Ma_Ticket, Chu_De, Noi_Dung, Trang_Thai, Phan_Hoi_Nhan_Vien, Ngay_Tao, Ngay_Cap_Nhat
            FROM LIEN_HE_HOTRO
            WHERE Ma_Nguoi_Dung = :uid
            ORDER BY Ngay_Tao DESC, Ma_Lien_He DESC
            LIMIT 10
        ");
        $stTk->execute([':uid' => $uid]);
        $myTickets = $stTk->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        $myTickets = [];
    }
}

function boContactTicketStatusMeta(string $status): array
{
    switch ($status) {
        case 'dang_xu_ly':
            return ['label' => 'Đang xử lý', 'bg' => '#fef3c7', 'color' => '#b45309'];
        case 'da_phan_hoi':
            return ['label' => 'Đã phản hồi', 'bg' => '#dcfce7', 'color' => '#15803d'];
        case 'dong':
            return ['label' => 'Đã đóng', 'bg' => '#f1f5f9', 'color' => '#475569'];
        default:
            return ['label' => 'Mới tiếp nhận', 'bg' => '#e0f2fe', 'color' => '#0369a1'];
    }
}

$pageTitle = 'Liên hệ – ' . SITE_NAME;
include 'includes/header.php';
include 'includes/navbar.php';
?>
<div class="simple-page">
    <div class="page-hero" style="background:linear-gradient(135deg,#0194f3,#0064d2);padding:48px 0">
        <div class="container">
            <div class="ph-content ph-content--center">
                <h1>Liên hệ với chúng tôi</h1>
                <p>Gửi yêu cầu hỗ trợ để nhận mã theo dõi Ticket từ đội ngũ BookingOne</p>
            </div>
        </div>
    </div>
    <div class="page-container">
        <div style="display:grid;grid-template-columns:1fr 1.4fr;gap:24px;align-items:start">

            <!-- Thông tin liên hệ -->
            <div style="display:flex;flex-direction:column;gap:16px">
                <?php
                $contacts = [
                    ['icon'=>'fa-phone',   'color'=>'#0194f3','title'=>'Hotline',       'val'=>'1900 1234',           'sub'=>'Miễn phí · 24/7'],
                    ['icon'=>'fa-envelope','color'=>'#16a34a','title'=>'Email hỗ trợ',  'val'=>'support@bookingone.vn','sub'=>'Phản hồi trong 2 giờ'],
                    ['icon'=>'fa-location-dot','color'=>'#ef4444','title'=>'Địa chỉ',   'val'=>'123 Nguyễn Huệ, Q.1, TP.HCM','sub'=>'Thứ 2–6 · 8:00–17:00'],
                    ['icon'=>'fa-brands fa-facebook-f','color'=>'#1877f2','title'=>'Facebook','val'=>'BookingOne Official','sub'=>'Nhắn tin trực tiếp'],
                ];
                foreach ($contacts as $c): ?>
                <div class="user-card" style="display:flex;align-items:center;gap:14px;padding:18px">
                    <div style="width:44px;height:44px;border-radius:12px;background:<?= $c['color'] ?>22;color:<?= $c['color'] ?>;display:flex;align-items:center;justify-content:center;font-size:20px;flex-shrink:0">
                        <i class="<?= strpos($c['icon'],'fa-brands')!==false ? $c['icon'] : 'fa-solid '.$c['icon'] ?>"></i>
                    </div>
                    <div>
                        <div style="font-size:12px;color:#64748b;text-transform:uppercase;letter-spacing:.4px"><?= e($c['title']) ?></div>
                        <div style="font-size:15px;font-weight:700;color:#0f172a"><?= e($c['val']) ?></div>
                        <div style="font-size:12px;color:#94a3b8"><?= e($c['sub']) ?></div>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>

            <!-- Form liên hệ lưu DB -->
            <div class="user-card">
                <h2 class="user-card-title"><i class="fa-solid fa-paper-plane"></i> Gửi yêu cầu hỗ trợ</h2>

                <?php if ($sent && $ticketCode !== ''): ?>
                <div class="alert-success" style="flex-direction:column;align-items:flex-start;gap:6px;padding:18px;border-radius:12px;margin-bottom:16px">
                    <div style="width:100%">
                        <div style="font-weight:700;font-size:15px;margin-bottom:8px">
                            <i class="fa-solid fa-circle-check"></i> Đã tiếp nhận yêu cầu hỗ trợ của bạn!
                        </div>
                        <p style="margin:0 0 8px;font-size:14px;line-height:1.5">
                            Mã theo dõi Ticket của bạn là:
                            <strong style="display:inline-block;white-space:nowrap;padding:3px 10px;border-radius:8px;background:#fff;border:1px solid #86efac;color:#15803d;font-family:monospace;font-size:15px;margin-left:4px"><?= e($ticketCode) ?></strong>
                        </p>
                        <p style="margin:0;font-size:13px;color:#166534;line-height:1.5">Đội ngũ vận hành BookingOne đã ghi nhận vào hệ thống và sẽ phản hồi qua email <strong><?= e($formVals['email']) ?></strong> trong thời gian sớm nhất.</p>
                    </div>
                </div>
                <a href="<?= BASE_URL ?>lien-he.php" class="btn btn-outline-primary btn-sm">
                    <i class="fa-solid fa-plus"></i> Gửi thêm yêu cầu khác
                </a>
                <?php endif; ?>

                <?php if (!empty($errors)): ?>
                <div class="alert-error" style="margin-bottom:16px"><i class="fa-solid fa-circle-exclamation"></i> <?= implode(' ', array_map('e', $errors)) ?></div>
                <?php endif; ?>

                <?php if (!$sent): ?>
                <form method="POST" action="">
                    <input type="hidden" name="csrf_token" value="<?= e(generateCsrfToken()) ?>">
                    <div style="display:grid;grid-template-columns:1fr 1fr;gap:14px">
                        <div class="auth-field">
                            <label>Họ và tên <span class="req">*</span></label>
                            <div class="auth-input-wrap"><i class="fa-solid fa-user"></i>
                                <input type="text" name="name" placeholder="Nguyễn Văn A" maxlength="120"
                                       value="<?= e($formVals['name']) ?>" required>
                            </div>
                        </div>
                        <div class="auth-field">
                            <label>Email <span class="req">*</span></label>
                            <div class="auth-input-wrap"><i class="fa-solid fa-envelope"></i>
                                <input type="email" name="email" placeholder="email@example.com" maxlength="150"
                                       value="<?= e($formVals['email']) ?>" required>
                            </div>
                        </div>
                        <div class="auth-field">
                            <label>Số điện thoại</label>
                            <div class="auth-input-wrap"><i class="fa-solid fa-phone"></i>
                                <input type="tel" name="phone" placeholder="0901234567" maxlength="30"
                                       value="<?= e($formVals['phone']) ?>">
                            </div>
                        </div>
                        <div class="auth-field">
                            <label>Tiêu đề <span class="req">*</span></label>
                            <div class="auth-input-wrap"><i class="fa-solid fa-pen"></i>
                                <input type="text" name="subject" placeholder="Tôi cần hỗ trợ về..." maxlength="150"
                                       value="<?= e($formVals['subject']) ?>" required>
                            </div>
                        </div>
                        <div class="auth-field" style="grid-column:1/-1">
                            <label>Nội dung <span class="req">*</span></label>
                            <textarea name="message" rows="5" maxlength="4000" required
                                      style="width:100%;padding:12px;border:1.5px solid #e5e7eb;border-radius:10px;font-size:14px;font-family:inherit;resize:vertical;outline:none;box-sizing:border-box"
                                      placeholder="Mô tả chi tiết vấn đề bạn cần hỗ trợ (tối thiểu 10 ký tự)..."><?= e($formVals['message']) ?></textarea>
                        </div>
                    </div>
                    <button type="submit" class="auth-submit" style="max-width:220px;margin-top:14px">
                        <i class="fa-solid fa-paper-plane"></i> Gửi yêu cầu hỗ trợ
                    </button>
                </form>
                <?php endif; ?>
            </div>
        </div>

        <?php if (!empty($myTickets)): ?>
        <div class="user-card" style="margin-top:24px">
            <h2 class="user-card-title"><i class="fa-solid fa-ticket"></i> Yêu cầu hỗ trợ gần đây của bạn</h2>
            <div class="transaction-list">
                <?php foreach ($myTickets as $tk):
                    $stMeta = boContactTicketStatusMeta((string)$tk['Trang_Thai']);
                ?>
                <div class="transaction-card" style="align-items:flex-start">
                    <div class="tc-left" style="align-items:flex-start">
                        <div class="tc-icon"><i class="fa-solid fa-headset"></i></div>
                        <div class="tc-info">
                            <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:4px">
                                <strong style="font-family:monospace;color:#0194f3"><?= e($tk['Ma_Ticket']) ?></strong>
                                <span style="padding:2px 10px;border-radius:20px;font-size:11px;font-weight:700;background:<?= e($stMeta['bg']) ?>;color:<?= e($stMeta['color']) ?>">
                                    <?= e($stMeta['label']) ?>
                                </span>
                            </div>
                            <div style="font-weight:700;color:#0f172a;font-size:14px;margin-bottom:4px"><?= e($tk['Chu_De']) ?></div>
                            <div style="font-size:13px;color:#475569;white-space:pre-line"><?= e($tk['Noi_Dung']) ?></div>
                            <?php if (!empty($tk['Phan_Hoi_Nhan_Vien'])): ?>
                            <div style="margin-top:8px;padding:10px 12px;border-radius:10px;background:#f0fdf4;border:1px solid #bbf7d0;font-size:13px;color:#166534">
                                <strong><i class="fa-solid fa-reply"></i> Phản hồi từ BookingOne:</strong>
                                <div style="margin-top:4px;white-space:pre-line"><?= e($tk['Phan_Hoi_Nhan_Vien']) ?></div>
                            </div>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="tc-right">
                        <span class="tc-date"><?= e(date('H:i d/m/Y', strtotime((string)$tk['Ngay_Tao']))) ?></span>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>
    </div>
</div>
<?php include 'includes/footer.php'; ?>

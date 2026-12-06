<?php
/**
 * booking_khach_san/admin/xac-thuc-pin.php
 * [BC173 / WR-HA-002] Màn hình & AJAX Endpoint xác thực mã PIN quản lý khách sạn.
 *
 * Bảo mật:
 * - Yêu cầu đăng nhập (hotel_admin / admin / super_admin) và kiểm tra userCanManageHotel() phía server.
 * - Mã PIN xác thực qua PBKDF2-HMAC-SHA256 + per-hotel random salt (hash_equals), rate-limit 5 lần/15 phút.
 * - Mọi thao tác POST bắt buộc CSRF token hợp lệ; chống Open Redirect bằng boIsSafeLocalRedirect().
 * - Hỗ trợ cả trang HTML chuẩn và phản hồi JSON (Accept: application/json / X-Requested-With / ajax=1).
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/hotel-management-functions.php';
require_once __DIR__ . '/../includes/rate-limit-functions.php';
if (is_file(__DIR__ . '/../includes/ha-ui-helpers.php')) {
    require_once __DIR__ . '/../includes/ha-ui-helpers.php';
}

$isAjax = isApiOrJsonRequest()
    || (string)($_POST['ajax'] ?? '') === '1'
    || strtolower(trim((string)($_GET['format'] ?? ''))) === 'json';

$sendJson = static function (int $status, array $payload): void {
    if (!headers_sent()) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, no-cache, must-revalidate');
    }
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
};

if (!isLoggedIn()) {
    if ($isAjax || $_SERVER['REQUEST_METHOD'] === 'POST') {
        $sendJson(401, [
            'ok'       => false,
            'success'  => false,
            'verified' => false,
            'message'  => 'Vui lòng đăng nhập để xác thực mã PIN quản lý.',
        ]);
    }
    header('Location: ' . BASE_URL . 'dang-nhap.php');
    exit;
}

$userId   = currentUserId();
$userRole = currentUserRole();
if (!in_array($userRole, ['hotel_admin', 'admin', 'super_admin'], true)) {
    if ($isAjax) {
        $sendJson(403, [
            'ok'       => false,
            'success'  => false,
            'verified' => false,
            'message'  => 'Chỉ tài khoản Quản trị khách sạn hoặc Quản trị viên hệ thống mới được xác thực PIN quản lý.',
        ]);
    }
    renderBookingOne403Page('Bạn không có quyền truy cập trang xác thực PIN quản lý khách sạn.');
}

$db               = (new Database())->getConnection();
$csrf             = generateCsrfToken();
$manageableHotels = getManageableHotelsForPartner($db, $userId, $userRole);
$hotelsById       = [];
foreach ($manageableHotels as $_mh) {
    $hotelsById[(int)$_mh['Ma_Khach_San']] = $_mh;
}

$rawHotelId = 0;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['hotel_id'])) {
    $rawHotelId = (int)$_POST['hotel_id'];
} elseif (isset($_GET['hotel_id'])) {
    $rawHotelId = (int)$_GET['hotel_id'];
} elseif (isset($_GET['switch_hotel_id'])) {
    $rawHotelId = (int)$_GET['switch_hotel_id'];
} else {
    $rawHotelId = resolvePartnerActiveHotelScope($manageableHotels);
}

if ($rawHotelId <= 0 && !empty($manageableHotels)) {
    $rawHotelId = (int)$manageableHotels[0]['Ma_Khach_San'];
}

if ($rawHotelId <= 0) {
    if ($isAjax) {
        $sendJson(400, [
            'ok'       => false,
            'success'  => false,
            'verified' => false,
            'message'  => 'Chưa xác định khách sạn cần xác thực mã PIN.',
        ]);
    }
    renderBookingOne403Page('Tài khoản của bạn chưa được phân công quản lý khách sạn nào.', BASE_URL . 'admin/', 'Về Bảng điều khiển');
}

$perm = userCanManageHotel($db, $userId, $userRole, $rawHotelId);
if (empty($perm['allowed'])) {
    if ($isAjax) {
        $sendJson((int)($perm['http_status'] ?? 403), [
            'ok'       => false,
            'success'  => false,
            'verified' => false,
            'message'  => (string)($perm['message'] ?? 'Bạn không có quyền thao tác trên khách sạn này.'),
        ]);
    }
    renderBookingOne403Page('Bạn không có quyền xác thực PIN cho khách sạn #' . $rawHotelId . '.', BASE_URL . 'admin/', 'Quay về Bảng điều khiển');
}

$targetHotel = $perm['hotel'];

$rawRedirect  = trim((string)($_POST['redirect'] ?? ($_GET['redirect'] ?? '')));
$safeRedirect = BASE_URL . 'admin/phong/?hotel_id=' . $rawHotelId;
if ($rawRedirect !== '' && boIsSafeLocalRedirect($rawRedirect, true)) {
    // Avoid redirect loop back to xac-thuc-pin.php
    if (stripos($rawRedirect, 'xac-thuc-pin.php') === false) {
        $safeRedirect = $rawRedirect;
    }
}

// GET JSON status probe
if ($_SERVER['REQUEST_METHOD'] === 'GET' && $isAjax) {
    $pinStatus = boGetHotelManagerPinStatus($db, $rawHotelId);
    $sendJson(200, [
        'ok'           => true,
        'success'      => true,
        'hotel_id'     => $rawHotelId,
        'hotel_name'   => (string)($targetHotel['Ten_Khach_San'] ?? ''),
        'pin_status'   => $pinStatus,
        'redirect_url' => $safeRedirect,
    ]);
}

$errorMsg      = '';
$successMsg    = '';
$lastVerifyRes = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken((string)($_POST['csrf_token'] ?? ''))) {
        if ($isAjax) {
            $sendJson(403, [
                'ok'       => false,
                'success'  => false,
                'verified' => false,
                'message'  => 'Mã bảo mật CSRF không hợp lệ. Vui lòng tải lại trang.',
            ]);
        }
        http_response_code(403);
        $errorMsg = 'Mã bảo mật CSRF không hợp lệ. Vui lòng tải lại trang và thử lại.';
    } else {
        $act = trim((string)($_POST['action'] ?? 'verify_pin'));
        if ($act === 'lock_pin') {
            boClearHotelManagerPinSession($rawHotelId);
            boLogSecurityAudit($db, 'hotel_pin_manual_lock', 'info', $userId, $userRole, 'Actor manually locked Manager PIN session for hotel #' . $rawHotelId);
            if ($isAjax) {
                $sendJson(200, [
                    'ok'       => true,
                    'success'  => true,
                    'verified' => false,
                    'hotel_id' => $rawHotelId,
                    'message'  => 'Đã khóa lại phiên PIN quản lý cho khách sạn #' . $rawHotelId . '.',
                ]);
            }
            $successMsg = 'Đã khóa lại phiên PIN quản lý cho khách sạn ' . (string)$targetHotel['Ten_Khach_San'] . '.';
        } elseif ($act === 'verify_pin') {
            $pinInput = trim((string)($_POST['pin'] ?? ''));
            $res = boVerifyHotelManagerPin($db, $rawHotelId, $pinInput, $userId, $userRole);
            $lastVerifyRes = $res;

            if (!empty($res['success'])) {
                if ($isAjax) {
                    $sendJson(200, [
                        'ok'           => true,
                        'success'      => true,
                        'verified'     => true,
                        'locked'       => false,
                        'hotel_id'     => $rawHotelId,
                        'ttl_seconds'  => (int)($res['ttl_seconds'] ?? BO_MANAGER_PIN_SESSION_TTL),
                        'redirect_url' => $safeRedirect,
                        'message'      => (string)$res['message'],
                    ]);
                }
                header('Location: ' . $safeRedirect);
                exit;
            }

            $httpCode = (int)($res['http_status'] ?? 401);
            if ($isAjax) {
                $sendJson($httpCode, [
                    'ok'          => false,
                    'success'     => false,
                    'verified'    => false,
                    'locked'      => !empty($res['locked']),
                    'attempts'    => (int)($res['attempts'] ?? 0),
                    'remaining'   => (int)($res['remaining'] ?? 0),
                    'retry_after' => (int)($res['retry_after'] ?? 0),
                    'hotel_id'    => $rawHotelId,
                    'message'     => (string)($res['message'] ?? 'Mã PIN quản lý không chính xác.'),
                ]);
            }
            http_response_code($httpCode);
            $errorMsg = (string)($res['message'] ?? 'Mã PIN quản lý không chính xác.');
        } else {
            if ($isAjax) {
                $sendJson(400, ['ok' => false, 'success' => false, 'message' => 'Thao tác không hợp lệ.']);
            }
            http_response_code(400);
            $errorMsg = 'Thao tác không hợp lệ.';
        }
    }
}

$pinStatus = boGetHotelManagerPinStatus($db, $rawHotelId);
$pageTitle = 'Xác thực PIN quản lý khách sạn – ' . SITE_NAME;
include __DIR__ . '/includes/admin-shell-top.php';
?>
<div class="ha-page" style="max-width:620px;margin:24px auto">
    <section class="ha-card" style="padding:28px 26px;border-radius:18px;box-shadow:0 12px 32px rgba(15,23,42,.06)">
        <div style="display:flex;align-items:center;gap:14px;margin-bottom:18px">
            <div style="width:52px;height:52px;border-radius:14px;background:linear-gradient(135deg,#0284c7,#2563eb);color:#fff;display:flex;align-items:center;justify-content:center;font-size:22px;flex-shrink:0">
                <i class="fa-solid fa-shield-halved"></i>
            </div>
            <div style="min-width:0">
                <span class="ha-badge ha-badge--blue" style="margin-bottom:4px">BẢO MẬT QUẢN LÝ KHÁCH SẠN (WR-HA-002)</span>
                <h1 style="margin:0;font-size:20px;font-weight:800;color:#0f172a">Xác thực mã PIN quản lý</h1>
                <div style="font-size:13px;color:#475569;margin-top:2px">
                    <i class="fa-solid fa-hotel" style="color:#0284c7"></i>
                    <strong>#<?= (int)$rawHotelId ?> · <?= e((string)$targetHotel['Ten_Khach_San']) ?></strong>
                </div>
            </div>
        </div>

        <?php if ($successMsg !== ''): ?>
        <div class="ha-alert ha-alert--success" style="margin-bottom:14px"><i class="fa-solid fa-circle-check"></i><span><?= e($successMsg) ?></span></div>
        <?php endif; ?>
        <?php if ($errorMsg !== ''): ?>
        <div class="ha-alert ha-alert--error" style="margin-bottom:14px"><i class="fa-solid fa-circle-exclamation"></i><span><?= e($errorMsg) ?></span></div>
        <?php endif; ?>

        <?php if (empty($pinStatus['require_pin'])): ?>
        <div style="padding:16px;border-radius:12px;background:#f0fdf4;border:1px solid #bbf7d0;margin-bottom:16px">
            <div style="font-weight:800;color:#166534;margin-bottom:4px">
                <i class="fa-solid fa-lock-open"></i> Khách sạn này hiện chưa bật yêu cầu xác thực mã PIN
            </div>
            <p style="margin:0;font-size:13px;color:#15803d;line-height:1.55">
                Bạn có thể tiếp tục quản trị bình thường hoặc thiết lập mã PIN bảo vệ tại mục <strong>Thông tin khách sạn</strong>.
            </p>
        </div>
        <div style="display:flex;gap:10px;flex-wrap:wrap">
            <a href="<?= e($safeRedirect) ?>" class="ha-btn ha-btn--primary">
                <i class="fa-solid fa-arrow-right"></i> Tiếp tục quản lý
            </a>
            <a href="<?= BASE_URL ?>admin/khach-san/?hotel_id=<?= (int)$rawHotelId ?>" class="ha-btn ha-btn--soft">
                <i class="fa-solid fa-gear"></i> Cấu hình PIN quản lý
            </a>
        </div>

        <?php elseif (!empty($pinStatus['session_verified'])): ?>
        <div style="padding:16px;border-radius:12px;background:#eff6ff;border:1px solid #bfdbfe;margin-bottom:16px">
            <div style="font-weight:800;color:#1d4ed8;margin-bottom:4px">
                <i class="fa-solid fa-circle-check"></i> Phiên làm việc đã được xác thực PIN
            </div>
            <p style="margin:0;font-size:13px;color:#1e40af;line-height:1.55">
                Phiên mở khóa PIN cho khách sạn này còn hiệu lực khoảng <strong><?= max(1, (int)ceil((int)$pinStatus['ttl_remaining'] / 60)) ?> phút</strong> (tự động xóa khi đăng xuất).
            </p>
        </div>
        <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:center">
            <a href="<?= e($safeRedirect) ?>" class="ha-btn ha-btn--primary">
                <i class="fa-solid fa-arrow-right"></i> Tiếp tục thao tác
            </a>
            <form method="POST" action="<?= BASE_URL ?>admin/xac-thuc-pin.php" style="margin:0">
                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                <input type="hidden" name="action" value="lock_pin">
                <input type="hidden" name="hotel_id" value="<?= (int)$rawHotelId ?>">
                <input type="hidden" name="redirect" value="<?= e($safeRedirect) ?>">
                <button type="submit" class="ha-btn ha-btn--soft-amber">
                    <i class="fa-solid fa-lock"></i> Khóa phiên PIN ngay
                </button>
            </form>
        </div>

        <?php else: ?>
        <p style="margin:0 0 16px;font-size:13.4px;color:#475569;line-height:1.6">
            Khách sạn <strong><?= e((string)$targetHotel['Ten_Khach_San']) ?></strong> đã kích hoạt lớp bảo vệ bằng mã PIN quản lý. Vui lòng nhập mã PIN (4–8 chữ số) để mở khóa phiên làm việc trong 30 phút.
        </p>

        <div id="boPinAjaxAlert" style="display:none;margin-bottom:14px"></div>

        <form method="POST" action="<?= BASE_URL ?>admin/xac-thuc-pin.php" id="boManagerPinForm" autocomplete="off" style="display:flex;flex-direction:column;gap:14px">
            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
            <input type="hidden" name="action" value="verify_pin">
            <input type="hidden" name="hotel_id" value="<?= (int)$rawHotelId ?>">
            <input type="hidden" name="redirect" value="<?= e($safeRedirect) ?>">

            <div>
                <label for="boPinInput" style="display:block;font-size:12.5px;font-weight:800;color:#334155;margin-bottom:6px">
                    Mã PIN quản lý khách sạn
                </label>
                <div style="position:relative;display:flex;gap:8px">
                    <input
                        type="password"
                        id="boPinInput"
                        name="pin"
                        inputmode="numeric"
                        pattern="[0-9]{4,8}"
                        minlength="4"
                        maxlength="8"
                        required
                        autofocus
                        autocomplete="one-time-code"
                        class="ha-input"
                        style="flex:1;font-size:18px;letter-spacing:.35em;font-weight:800;padding:10px 14px;text-align:center"
                        placeholder="••••••"
                    >
                    <button type="button" id="boPinToggleBtn" class="ha-btn ha-btn--soft" title="Hiện / Ẩn mã PIN" aria-label="Hiện hoặc ẩn mã PIN">
                        <i class="fa-regular fa-eye"></i>
                    </button>
                </div>
                <div style="font-size:11.6px;color:#64748b;margin-top:6px">
                    <i class="fa-solid fa-lock"></i> Mã PIN được bảo vệ bằng PBKDF2-HMAC-SHA256 + salt riêng từng khách sạn. Nhập sai tối đa <strong>5 lần</strong> trong 15 phút.
                </div>
            </div>

            <div style="display:flex;gap:10px;flex-wrap:wrap;margin-top:4px">
                <button type="submit" id="boPinSubmitBtn" class="ha-btn ha-btn--primary" style="flex:1;justify-content:center;padding:10px 16px">
                    <i class="fa-solid fa-key"></i> Xác thực &amp; Mở khóa
                </button>
                <a href="<?= BASE_URL ?>admin/" class="ha-btn ha-btn--soft">
                    <i class="fa-solid fa-arrow-left"></i> Về Bảng điều khiển
                </a>
            </div>
        </form>
        <?php endif; ?>
    </section>
</div>

<script nonce="<?= htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') ?>">
(function () {
    var toggleBtn = document.getElementById('boPinToggleBtn');
    var pinInput  = document.getElementById('boPinInput');
    if (toggleBtn && pinInput) {
        toggleBtn.addEventListener('click', function () {
            var isPwd = pinInput.type === 'password';
            pinInput.type = isPwd ? 'text' : 'password';
            toggleBtn.innerHTML = isPwd ? '<i class="fa-regular fa-eye-slash"></i>' : '<i class="fa-regular fa-eye"></i>';
        });
        pinInput.addEventListener('input', function () {
            this.value = this.value.replace(/[^0-9]/g, '').slice(0, 8);
        });
    }
})();
</script>
<?php include __DIR__ . '/includes/admin-shell-bottom.php'; ?>

<?php
/**
 * admin/hoan-tien/index.php
 * Xử lý yêu cầu hoàn tiền (HOANTIEN) dành cho Nhân viên vận hành (operator) và Quản trị viên (admin).
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/refund-functions.php';
require_once __DIR__ . '/../../includes/vnpay-functions.php';

requireOperatorOrAdmin();

$db            = (new Database())->getConnection();
$processorId   = currentUserId();
$processorRole = currentUserRole();
$csrf          = generateCsrfToken();

$actionSuccess = '';
$actionError   = '';
if (!empty($_SESSION['admin_refund_flash']) && is_array($_SESSION['admin_refund_flash'])) {
    if (($_SESSION['admin_refund_flash']['type'] ?? '') === 'success') {
        $actionSuccess = (string)($_SESSION['admin_refund_flash']['message'] ?? '');
    } else {
        $actionError = (string)($_SESSION['admin_refund_flash']['message'] ?? '');
    }
    unset($_SESSION['admin_refund_flash']);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedCsrf = $_POST['csrf_token'] ?? '';
    if (!verifyCsrfToken($postedCsrf)) {
        http_response_code(403);
        $actionError = 'Phiên làm việc hoặc mã bảo mật CSRF không hợp lệ. Thao tác bị từ chối.';
    } else {
        $postAction = trim((string)($_POST['action'] ?? ''));
        if ($postAction === 'vnpay_refund_api') {
            $res = refundVnpayTransaction(
                $db,
                (int)($_POST['ma_hoan_tien'] ?? 0),
                $processorId,
                $processorRole,
                (string)($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1')
            );
            if (!empty($res['ok'])) {
                $actionSuccess = $res['message'];
            } else {
                if (!empty($res['http_status']) && (int)$res['http_status'] >= 400) {
                    http_response_code((int)$res['http_status']);
                }
                $actionError = $res['message'] ?? 'VNPAY Refund API chưa xác nhận hoàn tiền.';
            }
        } elseif ($postAction === 'reconcile_vnpay') {
            $res = reconcilePendingVnpayRefund(
                $db,
                $processorId,
                $processorRole,
                (int)($_POST['ma_hoan_tien'] ?? 0),
                trim((string)($_POST['reconcile_outcome'] ?? '')),
                $_POST
            );
            if (!empty($res['success'])) {
                $actionSuccess = $res['message'];
            } else {
                if (!empty($res['http_status']) && (int)$res['http_status'] >= 400) {
                    http_response_code((int)$res['http_status']);
                }
                $actionError = $res['message'] ?? 'Không thể đối soát yêu cầu hoàn tiền.';
            }
        } else {
            $targetRefundId    = (int)($_POST['ma_hoan_tien'] ?? 0);
            $decisionInput     = $_POST;
            $uploadedProofPath = '';
            $proofUploadErr    = '';

            if ($postAction === 'complete_manual'
                && isset($_FILES['proof_file'])
                && is_array($_FILES['proof_file'])
                && (int)($_FILES['proof_file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE
            ) {
                $pErr = (int)($_FILES['proof_file']['error'] ?? UPLOAD_ERR_NO_FILE);
                $pTmp = (string)($_FILES['proof_file']['tmp_name'] ?? '');
                if ($pErr !== UPLOAD_ERR_OK || $pTmp === '' || !is_uploaded_file($pTmp)) {
                    $proofUploadErr = 'Tệp ảnh chứng từ hoàn tiền tải lên không hợp lệ (chấp nhận JPG, PNG, WEBP tối đa 5MB).';
                } else {
                    $imgRes = boProcessAndStoreRefundProofImage($pTmp, $targetRefundId, 5 * 1024 * 1024);
                    if (empty($imgRes['ok'])) {
                        $proofUploadErr = (string)($imgRes['message'] ?? 'Không thể xử lý tệp ảnh chứng từ hoàn tiền.');
                    } else {
                        $decisionInput['anh_chung_tu']        = (string)$imgRes['filename'];
                        $decisionInput['anh_chung_tu_sha256'] = (string)$imgRes['sha256'];
                        $uploadedProofPath                    = (string)$imgRes['full_path'];
                    }
                }
            }

            if ($proofUploadErr !== '') {
                http_response_code(400);
                $actionError = $proofUploadErr;
            } else {
                $res = processRefundDecision(
                    $db,
                    $processorId,
                    $processorRole,
                    $targetRefundId,
                    $postAction,
                    $decisionInput
                );
                if (!empty($res['success'])) {
                    if ($uploadedProofPath !== '' && function_exists('boLogSecurityAudit')) {
                        boLogSecurityAudit(
                            $db,
                            'refund_proof_uploaded',
                            'info',
                            $processorId,
                            $processorRole,
                            "HOANTIEN #{$targetRefundId} (complete_manual) | File: " . basename($uploadedProofPath)
                            . ' | SHA256: ' . substr((string)($decisionInput['anh_chung_tu_sha256'] ?? ''), 0, 16)
                        );
                    }
                    $actionSuccess = $res['message'] . ($uploadedProofPath !== '' ? ' Đã đính kèm ảnh chứng từ bảo mật.' : '');
                } else {
                    if ($uploadedProofPath !== '' && is_file($uploadedProofPath)) {
                        @unlink($uploadedProofPath);
                    }
                    if (!empty($res['http_status']) && (int)$res['http_status'] >= 400) {
                        http_response_code((int)$res['http_status']);
                    }
                    $actionError = $res['message'] ?? 'Không thể xử lý yêu cầu hoàn tiền.';
                }
            }
        }
    }
}

$statusFilter = trim((string)($_GET['status'] ?? ''));
if (!in_array($statusFilter, ['', 'cho_xu_ly', 'da_chap_thuan', 'cho_doi_soat_vnpay', 'da_hoan_tien', 'tu_choi'], true)) {
    $statusFilter = '';
}
$searchQ = trim((string)($_GET['q'] ?? ''));
$requests = getRefundRequestsForAdmin($db, $statusFilter);

// Lọc thêm theo từ khóa tìm kiếm (mã YC, mã đơn, khách sạn, khách hàng, mã GD)
if ($searchQ !== '' && !empty($requests)) {
    $needle = mb_strtolower($searchQ, 'UTF-8');
    $requests = array_values(array_filter($requests, static function (array $item) use ($needle): bool {
        $haystack = implode(' ', [
            '#' . (int)($item['Ma_Hoan_Tien'] ?? 0),
            (string)($item['Ma_Don_Dat_Phong'] ?? ''),
            (string)($item['Ten_Khach_San'] ?? ''),
            (string)($item['Ten_Nguoi_Yeu_Cau'] ?? ''),
            (string)($item['Email_Nguoi_Yeu_Cau'] ?? ''),
            (string)($item['Orig_Ma_Giao_Dich'] ?? ''),
            (string)($item['Ma_Tham_Chieu_Hoan_Tien'] ?? ''),
            (string)($item['Ma_Giao_Dich_Hoan'] ?? ''),
        ]);
        return mb_stripos($haystack, $needle, 0, 'UTF-8') !== false;
    }));
}

// Thống kê tổng hợp toàn bảng HOANTIEN (không bị méo khi đang chọn bộ lọc)
$refundCounts = [
    'total'              => 0,
    'cho_xu_ly'          => 0,
    'da_chap_thuan'      => 0,
    'cho_doi_soat_vnpay' => 0,
    'da_hoan_tien'       => 0,
    'tu_choi'            => 0,
    'sum_pending'        => 0.0,
    'sum_completed'      => 0.0,
];
try {
    $cntRow = $db->query("
        SELECT COUNT(*) AS total_cnt,
               SUM(CASE WHEN Trang_Thai = 'cho_xu_ly' THEN 1 ELSE 0 END) AS c_pend,
               SUM(CASE WHEN Trang_Thai = 'da_chap_thuan' THEN 1 ELSE 0 END) AS c_appr,
               SUM(CASE WHEN Trang_Thai IN ('cho_xu_ly','da_chap_thuan') AND (Ma_Tham_Chieu_Hoan_Tien LIKE 'INIT_API:%' OR Ma_Tham_Chieu_Hoan_Tien LIKE 'PENDING_API:%' OR Ma_Tham_Chieu_Hoan_Tien LIKE 'RESP_%') THEN 1 ELSE 0 END) AS c_vnp,
               SUM(CASE WHEN Trang_Thai = 'da_hoan_tien' THEN 1 ELSE 0 END) AS c_done,
               SUM(CASE WHEN Trang_Thai = 'tu_choi' THEN 1 ELSE 0 END) AS c_rej,
               COALESCE(SUM(CASE WHEN Trang_Thai IN ('cho_xu_ly','da_chap_thuan') THEN So_Tien_De_Nghi ELSE 0 END), 0) AS s_pend,
               COALESCE(SUM(CASE WHEN Trang_Thai = 'da_hoan_tien' THEN So_Tien_Hoan_Thuc_Te ELSE 0 END), 0) AS s_done
        FROM HOANTIEN
    ")->fetch(PDO::FETCH_ASSOC);
    if ($cntRow) {
        $refundCounts['total']              = (int)$cntRow['total_cnt'];
        $refundCounts['cho_xu_ly']          = (int)$cntRow['c_pend'];
        $refundCounts['da_chap_thuan']      = (int)$cntRow['c_appr'];
        $refundCounts['cho_doi_soat_vnpay'] = (int)$cntRow['c_vnp'];
        $refundCounts['da_hoan_tien']       = (int)$cntRow['c_done'];
        $refundCounts['tu_choi']            = (int)$cntRow['c_rej'];
        $refundCounts['sum_pending']        = round((float)$cntRow['s_pend'], 2);
        $refundCounts['sum_completed']      = round((float)$cntRow['s_done'], 2);
    }
} catch (Throwable $e) {
}

// Đối chiếu các giao dịch hoàn tiền lịch sử trên THANHTOAN chưa có chứng từ HOANTIEN
$histUnverified = ['cnt' => 0, 'sum' => 0.0];
try {
    $huRow = $db->query("
        SELECT COUNT(*) AS cnt, COALESCE(SUM(tt.So_Tien), 0) AS total_amt
        FROM THANHTOAN tt
        WHERE tt.Trang_Thai = 'hoan_tien'
          AND NOT EXISTS (
              SELECT 1 FROM HOANTIEN ht
              WHERE ht.Ma_Dat_Phong = tt.Ma_Dat_Phong AND ht.Trang_Thai = 'da_hoan_tien'
          )
    ")->fetch(PDO::FETCH_ASSOC);
    if ($huRow) {
        $histUnverified['cnt'] = (int)$huRow['cnt'];
        $histUnverified['sum'] = round((float)$huRow['total_amt'], 2);
    }
} catch (Throwable $e) {
}

$vnpEnvStatus = getVnpayEnvironmentStatus();

$localizeRefundMethod = static function (string $m): string {
    return match (strtolower(trim($m))) {
        'chuyen_khoan', 'bank_transfer' => 'Chuyển khoản ngân hàng',
        'vi_dien_tu', 'momo', 'ewallet' => 'Ví điện tử',
        'tien_mat', 'cash'              => 'Tiền mặt tại quầy',
        'vnpay'                         => 'VNPay (Sandbox)',
        default                         => $m !== '' ? $m : 'Chuyển khoản ngân hàng',
    };
};

$localizeRefundReason = static function (string $r): string {
    return match (strtolower(trim($r))) {
        'huy_don'                 => 'Hủy đơn đặt phòng',
        'thanh_toan_muon_het_han' => 'Thanh toán muộn sau khi hết hạn giữ chỗ',
        'thanh_toan_sai'          => 'Thanh toán nhầm / thu thừa',
        'hoan_coc'                => 'Hoàn một phần tiền cọc',
        'doi_ngay'                => 'Hoàn chênh lệch đổi ngày lưu trú',
        'thay_doi_ke_hoach'       => 'Khách thay đổi kế hoạch lưu trú',
        'khieu_nai_dich_vu'       => 'Bồi thường / hỗ trợ dịch vụ',
        default                   => $r !== '' ? $r : 'Yêu cầu hoàn tiền từ khách hàng',
    };
};

$pageTitle = 'Yêu cầu hủy & hoàn tiền – ' . SITE_NAME;
include __DIR__ . '/../includes/admin-shell-top.php';

$roleLabelTxt = function_exists('admGetRoleLabel') ? admGetRoleLabel($processorRole) : ($processorRole === 'operator' ? 'Vận hành' : 'Admin Tổng');

$refundAlerts = [
    [
        'key'            => 'refund.simulated_vs_gateway',
        'severity'       => 'info',
        'category'       => 'finance',
        'category_label' => 'An toàn hoàn tiền',
        'title'          => 'Phân biệt quy trình hoàn tiền nội bộ có chứng từ thủ công và hoàn tiền thật qua cổng thanh toán',
        'cause'          => 'Cổng thanh toán thương mại đang TẮT (chế độ chỉ Sandbox, không kích hoạt LIVE). Mọi thao tác chấp thuận và ghi nhận hoàn tiền tại đây vận hành theo quy trình nội bộ có mã chứng từ đối soát (chuyển khoản/tiền mặt) và không tự động trích chi tiền thật trên cổng ngân hàng.',
    ],
];
if ($histUnverified['cnt'] > 0) {
    $refundAlerts[] = [
        'key'            => 'refund.historical_unverified',
        'severity'       => 'action',
        'category'       => 'finance',
        'category_label' => 'Đối soát lịch sử',
        'title'          => 'Có ' . $histUnverified['cnt'] . ' giao dịch hoàn tiền lịch sử (' . formatPrice($histUnverified['sum']) . ') trên nhật ký thanh toán chưa có chứng từ chi hoàn',
        'cause'          => 'Các bản ghi hoàn tiền cũ chỉ ghi nhận trạng thái hoàn trên sổ giao dịch thanh toán, chưa có hồ sơ chi hoàn xác nhận trong hàng đợi hoàn tiền. Hệ thống bảo toàn dữ liệu lịch sử gốc và không tự tạo chứng từ giả.',
        'count'          => $histUnverified['cnt'],
        'action_label'   => 'Xem ' . $histUnverified['cnt'] . ' GD hoàn lịch sử',
        'action_url'     => BASE_URL . 'admin/thanh-toan/?status=hoan_tien',
    ];
}

$statusTabs = [
    ''                   => ['label' => 'Tất cả',               'count' => $refundCounts['total']],
    'cho_xu_ly'          => ['label' => 'Chờ xử lý',            'count' => $refundCounts['cho_xu_ly']],
    'da_chap_thuan'      => ['label' => 'Đã chấp thuận (Chờ chi)', 'count' => $refundCounts['da_chap_thuan']],
    'cho_doi_soat_vnpay' => ['label' => 'Chờ đối soát VNPAY',   'count' => $refundCounts['cho_doi_soat_vnpay']],
    'da_hoan_tien'       => ['label' => 'Đã hoàn tiền',         'count' => $refundCounts['da_hoan_tien']],
    'tu_choi'            => ['label' => 'Từ chối',              'count' => $refundCounts['tu_choi']],
];
$hasFilters = ($statusFilter !== '' || $searchQ !== '');
?>
<div class="ha-page">
    <!-- Hero Header with Hình 5.31 Top-Right Counter Pills -->
    <section class="ha-page-hero">
        <div>
            <span class="ha-eyebrow ha-eyebrow--amber"><i class="fa-solid fa-rotate-left"></i> QUẢN LÝ HỦY &amp; HOÀN TIỀN</span>
            <h1>Yêu cầu hủy &amp; hoàn tiền</h1>
            <p>
                Tài khoản: <strong><?= e(currentUserName()) ?></strong> (<?= e($roleLabelTxt) ?>) ·
                Phân tách rõ <strong>Chấp thuận hoàn tiền (Chờ chi)</strong> và <strong>Đã hoàn tiền thành công</strong> (chỉ chốt khi có mã chứng từ chi hợp lệ).
            </p>
        </div>
        <div class="adm-hero-counters">
            <a href="?status=cho_xu_ly" class="adm-hero-counter adm-hero-counter--amber" style="text-decoration:none">
                <strong><?= (int)$refundCounts['cho_xu_ly'] ?></strong>
                <span>Chờ xử lý</span>
            </a>
            <a href="?status=da_chap_thuan" class="adm-hero-counter adm-hero-counter--blue" style="text-decoration:none">
                <strong><?= (int)$refundCounts['da_chap_thuan'] ?></strong>
                <span>Đã chấp thuận</span>
            </a>
            <a href="?status=da_hoan_tien" class="adm-hero-counter adm-hero-counter--green" style="text-decoration:none">
                <strong><?= (int)$refundCounts['da_hoan_tien'] ?></strong>
                <span>Đã hoàn tiền</span>
            </a>
            <a href="?status=tu_choi" class="adm-hero-counter adm-hero-counter--red" style="text-decoration:none">
                <strong><?= (int)$refundCounts['tu_choi'] ?></strong>
                <span>Từ chối</span>
            </a>
        </div>
    </section>

    <?php if (function_exists('admRenderFlashBanner')): ?>
        <?= admRenderFlashBanner($actionSuccess, $actionError) ?>
    <?php else: ?>
        <?php if ($actionSuccess !== ''): ?><div class="ha-alert ha-alert--success"><i class="fa-solid fa-circle-check"></i><span><?= e($actionSuccess) ?></span></div><?php endif; ?>
        <?php if ($actionError !== ''): ?><div class="ha-alert ha-alert--error"><i class="fa-solid fa-circle-exclamation"></i><span><?= e($actionError) ?></span></div><?php endif; ?>
    <?php endif; ?>

    <!-- Summary Metrics Strip -->
    <section class="adm-stat-strip-4">
        <div class="adm-stat-card">
            <div class="ha-field-lbl">Tổng đề nghị đang chờ</div>
            <div class="ha-field-val" style="font-size:17px;color:#d97706"><?= formatPrice($refundCounts['sum_pending']) ?></div>
            <div style="font-size:11.5px;color:#64748b"><?= (int)($refundCounts['cho_xu_ly'] + $refundCounts['da_chap_thuan']) ?> yêu cầu chưa chốt chi</div>
        </div>
        <div class="adm-stat-card">
            <div class="ha-field-lbl">Đã hoàn có chứng từ</div>
            <div class="ha-field-val" style="font-size:17px;color:#059669"><?= formatPrice($refundCounts['sum_completed']) ?></div>
            <div style="font-size:11.5px;color:#64748b"><?= (int)$refundCounts['da_hoan_tien'] ?> hồ sơ hoàn tất</div>
        </div>
        <div class="adm-stat-card">
            <div class="ha-field-lbl">Hoàn lịch sử thiếu chứng từ</div>
            <div class="ha-field-val" style="font-size:17px;color:#6d28d9"><?= formatPrice($histUnverified['sum']) ?></div>
            <div style="font-size:11.5px;color:#64748b"><?= (int)$histUnverified['cnt'] ?> GD trên sổ thanh toán</div>
        </div>
        <div class="adm-stat-card">
            <div class="ha-field-lbl">Cổng hoàn tiền VNPAY</div>
            <div style="margin-top:6px">
                <span class="ha-badge ha-badge--green"><i class="fa-solid fa-shield-halved"></i> LIVE TẮT · Chỉ nội bộ / Sandbox</span>
            </div>
            <div style="font-size:11.5px;color:#64748b;margin-top:4px"><?= (int)$refundCounts['cho_doi_soat_vnpay'] ?> hồ sơ chờ đối soát API</div>
        </div>
    </section>

    <!-- Mandatory Safety & Reconciliation Banners -->
    <?php if (function_exists('admRenderAlertStack')): ?>
        <?= admRenderAlertStack($refundAlerts, ['max_visible' => 3, 'heading' => 'Nguyên tắc vận hành & đối soát hoàn tiền']) ?>
    <?php elseif (function_exists('haRenderAlertStack')): ?>
        <?= haRenderAlertStack($refundAlerts, ['max_visible' => 3, 'heading' => 'Nguyên tắc vận hành & đối soát hoàn tiền']) ?>
    <?php endif; ?>

    <!-- Filter Bar (Hình 5.31) -->
    <section class="ha-card ha-card--tight">
        <div class="ha-pill-tabs" style="margin-bottom:12px">
            <?php foreach ($statusTabs as $stVal => $stMeta): ?>
            <a href="?status=<?= urlencode($stVal) ?><?= $searchQ !== '' ? '&amp;q=' . urlencode($searchQ) : '' ?>"
               class="ha-pill-tab <?= $statusFilter === $stVal ? 'is-active' : '' ?>">
                <?= e($stMeta['label']) ?> (<?= (int)$stMeta['count'] ?>)
            </a>
            <?php endforeach; ?>
        </div>
        <form method="GET" action="<?= BASE_URL ?>admin/hoan-tien/" class="adm-filter-bar adm-filter-bar--3">
            <div class="adm-filter-field">
                <label class="ha-label">Trạng thái xử lý</label>
                <select name="status" class="ha-select">
                    <?php foreach ($statusTabs as $stVal => $stMeta): ?>
                    <option value="<?= e($stVal) ?>" <?= $statusFilter === $stVal ? 'selected' : '' ?>><?= e($stMeta['label']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="adm-filter-field">
                <label class="ha-label">Từ khóa tìm kiếm</label>
                <input type="text" name="q" class="ha-input" value="<?= e($searchQ) ?>" placeholder="Mã YC, mã đơn, tên khách, khách sạn, mã GD...">
            </div>
            <div class="adm-filter-actions">
                <button type="submit" class="ha-btn ha-btn--primary"><i class="fa-solid fa-filter"></i> Lọc</button>
                <?php if ($hasFilters): ?>
                <a href="<?= BASE_URL ?>admin/hoan-tien/" class="ha-btn ha-btn--soft">Đặt lại</a>
                <?php endif; ?>
            </div>
        </form>
    </section>

    <!-- Refund Queue Table (Hình 5.31) -->
    <section class="ha-card">
        <div class="ha-card-head">
            <div>
                <h2 class="ha-card-title">Danh sách yêu cầu hoàn tiền (<?= count($requests) ?>)</h2>
                <p class="ha-card-sub">Bấm <strong>Xem / Xử lý</strong> để kiểm tra đối soát giao dịch gốc, số dư còn có thể hoàn và phê duyệt / ghi nhận chứng từ chi.</p>
            </div>
            <div style="display:flex;gap:8px;flex-wrap:wrap">
                <a href="<?= BASE_URL ?>admin/thanh-toan/?status=hoan_tien" class="ha-btn ha-btn--soft-blue ha-btn--sm">
                    <i class="fa-solid fa-receipt"></i> Nhật ký hoàn lịch sử
                </a>
                <a href="<?= BASE_URL ?>admin/ho-tro-don/" class="ha-btn ha-btn--outline ha-btn--sm">
                    <i class="fa-solid fa-headset"></i> Hỗ trợ hủy / đổi ngày
                </a>
            </div>
        </div>

        <?php if (empty($requests)): ?>
            <?php if (function_exists('admRenderEmptyState')): ?>
                <?= admRenderEmptyState(
                    $hasFilters ? 'Không tìm thấy yêu cầu hoàn tiền phù hợp bộ lọc' : 'Hiện chưa có yêu cầu hoàn tiền nào trong hàng đợi',
                    $hasFilters
                        ? 'Thử xóa bộ lọc trạng thái hoặc từ khóa để xem toàn bộ danh sách.'
                        : ($histUnverified['cnt'] > 0
                            ? 'Hàng đợi yêu cầu hoàn tiền mới đang trống (0 yêu cầu). Có ' . $histUnverified['cnt'] . ' giao dịch hoàn tiền lịch sử (' . formatPrice($histUnverified['sum']) . ') trên sổ thanh toán được lưu tách biệt và bảo toàn nguyên trạng.'
                            : 'Khi khách hàng hoặc bộ phận vận hành phát sinh yêu cầu hoàn tiền hợp lệ, hồ sơ sẽ hiển thị tại đây để phê duyệt và ghi nhận chứng từ.'),
                    'fa-rotate-left',
                    $hasFilters ? 'Xem tất cả yêu cầu' : 'Xem sổ giao dịch thanh toán',
                    $hasFilters ? (BASE_URL . 'admin/hoan-tien/') : (BASE_URL . 'admin/thanh-toan/?status=hoan_tien')
                ) ?>
            <?php else: ?>
                <div class="ha-empty">
                    <i class="fa-solid fa-rotate-left"></i>
                    <div>Chưa có yêu cầu hoàn tiền nào.</div>
                </div>
            <?php endif; ?>
        <?php else: ?>
        <div class="ha-table-wrap">
            <table class="ha-table adm-table adm-table--dense">
                <thead>
                    <tr>
                        <th>Mã YC</th>
                        <th>Đơn đặt phòng &amp; Khách sạn</th>
                        <th>Khách hàng</th>
                        <th style="text-align:right">Số tiền hoàn &amp; GD gốc</th>
                        <th>Lý do &amp; Kênh hoàn</th>
                        <th>Ngày tạo &amp; Trạng thái</th>
                        <th class="adm-col-actions">Thao tác</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($requests as $r):
                        $rid    = (int)$r['Ma_Hoan_Tien'];
                        $meta   = getRefundStatusMeta((string)$r['Trang_Thai']);
                        $cmeta  = getRefundChannelMeta((string)($r['Kenh_Hoan_Tien'] ?? 'hoan_noi_bo'));
                        $elig   = $r['_elig'];
                        $paidAmt = (float)($elig['confirmed_paid'] ?? 0);
                        $showAmt = ((string)$r['Trang_Thai'] === 'da_hoan_tien' && (float)$r['So_Tien_Hoan_Thuc_Te'] > 0)
                            ? (float)$r['So_Tien_Hoan_Thuc_Te']
                            : (float)$r['So_Tien_De_Nghi'];
                        $pctPaid = $paidAmt > 0 ? round(($showAmt / $paidAmt) * 100) : 0;
                        $origTxnRef = trim((string)($r['Orig_Ma_Giao_Dich'] ?? ''));
                        $refTrace   = trim((string)($r['Ma_Tham_Chieu_Hoan_Tien'] ?? ''));
                        $isPendingVnpayReconcile = (
                            strpos($refTrace, 'INIT_API:') === 0
                            || strpos($refTrace, 'PENDING_API:') === 0
                            || strpos($refTrace, 'RESP_') === 0
                        );
                        $isLatePay = (strpos((string)($r['Ghi_Chu'] ?? ''), '[NGUON:THANH_TOAN_MUON]') !== false || ($r['Ly_Do'] ?? '') === 'thanh_toan_muon_het_han');
                        $createdFmt = function_exists('admFormatDateTime') ? admFormatDateTime((string)($r['Ngay_Yeu_Cau'] ?? '')) : (string)($r['Ngay_Yeu_Cau'] ?? '—');
                        $procFmt    = !empty($r['Ngay_Hoan_Thanh'])
                            ? (function_exists('admFormatDateTime') ? admFormatDateTime((string)$r['Ngay_Hoan_Thanh']) : (string)$r['Ngay_Hoan_Thanh'])
                            : (!empty($r['Ngay_Xu_Ly']) ? (function_exists('admFormatDateTime') ? admFormatDateTime((string)$r['Ngay_Xu_Ly']) : (string)$r['Ngay_Xu_Ly']) : '');
                        $bookingUrl = isAdmin()
                            ? (BASE_URL . 'admin/dat-phong/?view_id=' . (int)$r['Ma_Dat_Phong'])
                            : (BASE_URL . 'admin/ho-tro-don/?q=' . urlencode((string)$r['Ma_Don_Dat_Phong']));
                        $needAction = in_array((string)$r['Trang_Thai'], ['cho_xu_ly', 'da_chap_thuan'], true);
                    ?>
                    <tr>
                        <td>
                            <strong style="color:#0f172a">#<?= $rid ?></strong>
                            <?php if ($isLatePay): ?>
                            <div style="margin-top:4px"><span class="ha-badge ha-badge--orange" style="font-size:10px">TT muộn hết hạn</span></div>
                            <?php endif; ?>
                            <?php if ($isPendingVnpayReconcile): ?>
                            <div style="margin-top:4px"><span class="ha-badge ha-badge--amber" style="font-size:10px">Chờ đối soát API</span></div>
                            <?php endif; ?>
                            <?php if (!empty($r['Anh_Chung_Tu'])): ?>
                            <div style="margin-top:4px">
                                <a href="<?= e(boGetRefundProofViewUrl($rid)) ?>" target="_blank" rel="noopener" class="ha-badge ha-badge--green" style="font-size:10px;text-decoration:none">
                                    <i class="fa-solid fa-file-image"></i> Có ảnh chứng từ
                                </a>
                            </div>
                            <?php endif; ?>
                        </td>
                        <td>
                            <a href="<?= e($bookingUrl) ?>" style="font-weight:800;color:#2563eb;text-decoration:none"><?= e((string)$r['Ma_Don_Dat_Phong']) ?></a>
                            <div style="font-size:12px;color:#334155"><?= e((string)$r['Ten_Khach_San']) ?></div>
                            <?php if (function_exists('admRenderStatusBadge')): ?>
                            <div style="margin-top:3px"><?= admRenderStatusBadge('booking', (string)($r['Trang_Thai_Dat_Phong'] ?? '')) ?></div>
                            <?php endif; ?>
                        </td>
                        <td>
                            <div style="font-weight:700;color:#0f172a"><?= e((string)$r['Ten_Nguoi_Yeu_Cau']) ?></div>
                            <div style="font-size:11.5px;color:#64748b;word-break:break-all"><?= e((string)$r['Email_Nguoi_Yeu_Cau']) ?></div>
                        </td>
                        <td style="text-align:right">
                            <div style="font-weight:800;color:#dc2626;white-space:nowrap"><?= formatPrice($showAmt) ?></div>
                            <div style="font-size:11px;color:#64748b;white-space:nowrap">Hoàn <?= (int)$pctPaid ?>% / Đã thu <?= formatPrice($paidAmt) ?></div>
                            <?php if ($origTxnRef !== ''): ?>
                            <div style="font-size:10.8px;color:#2563eb;word-break:break-all">GD gốc: <?= e($origTxnRef) ?></div>
                            <?php endif; ?>
                        </td>
                        <td>
                            <div style="font-weight:600;color:#0f172a;font-size:12.2px"><?= e($localizeRefundReason((string)$r['Ly_Do'])) ?></div>
                            <div style="font-size:11.2px;color:#64748b;margin-top:2px"><?= e(getRefundTypeLabel((string)($r['Loai_Hoan_Tien'] ?? 'boi_thuong_uu_dai'))) ?> · <?= e($localizeRefundMethod((string)$r['Phuong_Thuc'])) ?></div>
                            <div style="margin-top:4px">
                                <span class="ha-badge" style="background:<?= e($cmeta['bg']) ?>;color:<?= e($cmeta['fg']) ?>;font-size:10.5px"><?= e($cmeta['label']) ?></span>
                            </div>
                        </td>
                        <td>
                            <div style="font-size:11.5px;color:#475569;margin-bottom:4px"><?= e($createdFmt) ?></div>
                            <?php if (function_exists('admRenderStatusBadge')): ?>
                                <?= admRenderStatusBadge('refund', (string)$r['Trang_Thai']) ?>
                            <?php else: ?>
                                <span class="ha-badge" style="background:<?= e($meta['bg']) ?>;color:<?= e($meta['fg']) ?>"><?= e($meta['label']) ?></span>
                            <?php endif; ?>
                            <?php if ($procFmt !== ''): ?>
                            <div style="font-size:10.8px;color:#64748b;margin-top:3px">Cập nhật: <?= e($procFmt) ?></div>
                            <?php endif; ?>
                        </td>
                        <td class="adm-col-actions">
                            <div class="adm-actions-cell">
                                <button type="button"
                                        class="ha-btn ha-btn--sm <?= $needAction ? 'ha-btn--primary' : 'ha-btn--soft-blue' ?>"
                                        data-adm-modal-open="refundModal_<?= $rid ?>">
                                    <i class="fa-solid <?= $needAction ? 'fa-gavel' : 'fa-eye' ?>"></i>
                                    <?= $needAction ? 'Xử lý' : 'Xem' ?>
                                </button>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>
</div>

<!-- Detail & Decision Modals for Refund Requests -->
<?php foreach ($requests as $r):
    $rid    = (int)$r['Ma_Hoan_Tien'];
    $meta   = getRefundStatusMeta((string)$r['Trang_Thai']);
    $cmeta  = getRefundChannelMeta((string)($r['Kenh_Hoan_Tien'] ?? 'hoan_noi_bo'));
    $elig   = $r['_elig'];
    $origTxnRef = trim((string)($r['Orig_Ma_Giao_Dich'] ?? ''));
    $vnpReqId   = trim((string)($r['Vnp_Request_Id'] ?? ''));
    $refTrace   = trim((string)($r['Ma_Tham_Chieu_Hoan_Tien'] ?? ''));
    $isPendingVnpayReconcile = (
        strpos($refTrace, 'INIT_API:') === 0
        || strpos($refTrace, 'PENDING_API:') === 0
        || strpos($refTrace, 'RESP_') === 0
    );
    $hasAnyApiAttempt = ($vnpReqId !== '' || $refTrace !== '');
    $isSelfRequest    = ((int)$r['Ma_Nguoi_Yeu_Cau'] === $processorId);
    $procRoleLbl      = !empty($r['Vai_Tro_Xu_Ly'])
        ? (function_exists('admGetRoleLabel') ? admGetRoleLabel((string)$r['Vai_Tro_Xu_Ly']) : (string)$r['Vai_Tro_Xu_Ly'])
        : '';
    $createdFmt = function_exists('admFormatDateTime') ? admFormatDateTime((string)($r['Ngay_Yeu_Cau'] ?? '')) : (string)($r['Ngay_Yeu_Cau'] ?? '—');
    $procFmt    = !empty($r['Ngay_Xu_Ly']) ? (function_exists('admFormatDateTime') ? admFormatDateTime((string)$r['Ngay_Xu_Ly']) : (string)$r['Ngay_Xu_Ly']) : '—';
    $doneFmt    = !empty($r['Ngay_Hoan_Thanh']) ? (function_exists('admFormatDateTime') ? admFormatDateTime((string)$r['Ngay_Hoan_Thanh']) : (string)$r['Ngay_Hoan_Thanh']) : '—';
?>
<div class="ha-modal-backdrop" id="refundModal_<?= $rid ?>" role="dialog" aria-modal="true" aria-labelledby="refundModalTitle_<?= $rid ?>">
    <div class="ha-modal ha-modal--lg">
        <div class="ha-modal-head">
            <div>
                <h3 id="refundModalTitle_<?= $rid ?>" style="margin:0;font-size:17px;font-weight:800;color:#0f172a">
                    Yêu cầu hoàn tiền #<?= $rid ?> · Đơn <?= e((string)$r['Ma_Don_Dat_Phong']) ?>
                </h3>
                <div style="font-size:12.2px;color:#64748b;margin-top:2px"><?= e((string)$r['Ten_Khach_San']) ?> · Tạo lúc <?= e($createdFmt) ?></div>
            </div>
            <button type="button" class="ha-btn ha-btn--soft ha-btn--sm" data-adm-modal-close="refundModal_<?= $rid ?>" aria-label="Đóng">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>
        <div class="ha-modal-body" style="display:flex;flex-direction:column;gap:14px">
            <!-- Status & Financial Summary -->
            <div style="display:flex;flex-wrap:wrap;gap:8px;align-items:center">
                <?= function_exists('admRenderStatusBadge') ? admRenderStatusBadge('refund', (string)$r['Trang_Thai']) : ('<span class="ha-badge" style="background:' . e($meta['bg']) . ';color:' . e($meta['fg']) . '">' . e($meta['label']) . '</span>') ?>
                <span class="ha-badge" style="background:<?= e($cmeta['bg']) ?>;color:<?= e($cmeta['fg']) ?>"><?= e($cmeta['label']) ?></span>
                <span class="ha-badge ha-badge--blue"><?= e(getRefundTypeLabel((string)($r['Loai_Hoan_Tien'] ?? 'boi_thuong_uu_dai'))) ?></span>
                <span class="ha-badge ha-badge--slate"><?= e($localizeRefundMethod((string)$r['Phuong_Thuc'])) ?></span>
            </div>

            <div class="ha-field-grid-2">
                <div class="ha-field-box">
                    <div class="ha-field-lbl">Khách hàng gửi yêu cầu</div>
                    <div class="ha-field-val"><?= e((string)$r['Ten_Nguoi_Yeu_Cau']) ?></div>
                    <div style="font-size:12px;color:#64748b"><?= e((string)$r['Email_Nguoi_Yeu_Cau']) ?></div>
                </div>
                <div class="ha-field-box">
                    <div class="ha-field-lbl">Giao dịch thanh toán gốc</div>
                    <div class="ha-field-val" style="word-break:break-all"><?= e($origTxnRef !== '' ? $origTxnRef : 'Không có GD VNPAY gốc') ?></div>
                    <div style="font-size:12px;color:#64748b">Mã yêu cầu API: <?= e($vnpReqId !== '' ? $vnpReqId : 'Chưa phát sinh') ?></div>
                </div>
                <div class="ha-field-box">
                    <div class="ha-field-lbl">Đối soát số tiền (Đơn <?= formatPrice((float)$r['Tong_Tien']) ?>)</div>
                    <div style="font-size:12.8px;color:#334155;line-height:1.55">
                        Đã thu thực tế: <strong><?= formatPrice($elig['confirmed_paid']) ?></strong><br>
                        Đã hoàn trước đó: <strong><?= formatPrice($elig['already_refunded']) ?></strong><br>
                        Còn có thể hoàn tối đa: <strong style="color:#0284c7"><?= formatPrice($elig['max_refundable']) ?></strong>
                    </div>
                </div>
                <div class="ha-field-box">
                    <div class="ha-field-lbl">Số tiền đề nghị / thực hoàn</div>
                    <div style="font-size:15px;font-weight:800;color:#dc2626">Đề nghị: <?= formatPrice((float)$r['So_Tien_De_Nghi']) ?></div>
                    <?php if ((float)$r['So_Tien_Hoan_Thuc_Te'] > 0): ?>
                    <div style="font-size:13px;font-weight:800;color:#059669">Đã hoàn thực tế: <?= formatPrice((float)$r['So_Tien_Hoan_Thuc_Te']) ?></div>
                    <?php endif; ?>
                    <?php if ($refTrace !== ''): ?>
                    <div style="font-size:11.5px;color:#475569;margin-top:3px;word-break:break-all">Chứng từ / Đối soát: <strong><?= e($refTrace) ?></strong></div>
                    <?php endif; ?>
                    <?php if (!empty($r['Ma_Giao_Dich_Hoan'])): ?>
                    <div style="font-size:11.5px;color:#0369a1;margin-top:2px;word-break:break-all">Mã GD hoàn tiền: <strong><?= e((string)$r['Ma_Giao_Dich_Hoan']) ?></strong></div>
                    <?php endif; ?>
                </div>
            </div>

            <?php if (!empty($r['Anh_Chung_Tu'])): ?>
            <div class="ha-field-box" style="background:#f0fdf4;border:1px solid #bbf7d0">
                <div class="ha-field-lbl" style="color:#166534"><i class="fa-solid fa-file-shield"></i> Chứng từ hoàn tiền đã đính kèm (Lưu bảo mật ngoài webroot)</div>
                <div style="display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;margin-top:6px">
                    <div style="font-size:12px;color:#15803d;word-break:break-all">
                        <div>Tệp: <code><?= e((string)$r['Anh_Chung_Tu']) ?></code></div>
                        <?php if (!empty($r['Anh_Chung_Tu_Sha256'])): ?>
                        <div style="font-size:11px;color:#475569;margin-top:2px">SHA-256: <code><?= e(substr((string)$r['Anh_Chung_Tu_Sha256'], 0, 24)) ?>…</code></div>
                        <?php endif; ?>
                    </div>
                    <a href="<?= e(boGetRefundProofViewUrl($rid)) ?>" target="_blank" rel="noopener" class="ha-btn ha-btn--emerald ha-btn--sm">
                        <i class="fa-solid fa-image"></i> Xem chứng từ hoàn tiền
                    </a>
                </div>
            </div>
            <?php endif; ?>

            <div class="ha-field-box">
                <div class="ha-field-lbl">Lý do &amp; Chính sách tham chiếu</div>
                <div style="font-size:13px;color:#0f172a;line-height:1.55">
                    <strong>Lý do:</strong> <?= e($localizeRefundReason((string)$r['Ly_Do'])) ?><br>
                    <strong>Chính sách tham chiếu:</strong> <?= e((string)($elig['policy']['note'] ?? 'Theo chính sách đơn đặt phòng')) ?>
                    <?php if (!empty($r['Ghi_Chu'])): ?>
                    <br><strong>Ghi chú nguồn:</strong> <?= e((string)$r['Ghi_Chu']) ?>
                    <?php endif; ?>
                </div>
            </div>

            <?php if (!empty($r['Ten_Nguoi_Xu_Ly']) || !empty($r['Ly_Do_Xu_Ly'])): ?>
            <div class="ha-field-box" style="background:#f8fafc">
                <div class="ha-field-lbl">Lịch sử xử lý gần nhất</div>
                <div style="font-size:12.8px;color:#334155;line-height:1.55">
                    Người xử lý: <strong><?= e((string)($r['Ten_Nguoi_Xu_Ly'] ?? '—')) ?></strong><?= $procRoleLbl !== '' ? (' (' . e($procRoleLbl) . ')') : '' ?> ·
                    Xử lý: <?= e($procFmt) ?> · Hoàn tất: <?= e($doneFmt) ?><br>
                    Ghi chú xử lý: <?= e((string)($r['Ly_Do_Xu_Ly'] ?? '—')) ?>
                </div>
            </div>
            <?php endif; ?>

            <?php if ($isSelfRequest && in_array((string)$r['Trang_Thai'], ['cho_xu_ly', 'da_chap_thuan'], true)): ?>
            <div class="ha-alert ha-alert--warn">
                <i class="fa-solid fa-user-lock"></i>
                <span>Quy tắc kiểm soát nội bộ: bạn không được tự phê duyệt yêu cầu hoàn tiền do chính tài khoản mình tạo.</span>
            </div>
            <?php endif; ?>

            <?php if ($isPendingVnpayReconcile && in_array((string)$r['Trang_Thai'], ['cho_xu_ly', 'da_chap_thuan'], true)): ?>
            <div style="background:#fffbeb;border:1.5px solid #f59e0b;border-radius:12px;padding:14px">
                <div style="font-size:13px;font-weight:800;color:#92400e;margin-bottom:8px">
                    <i class="fa-solid fa-triangle-exclamation"></i> Giao dịch đang chờ đối soát kết quả VNPAY (<?= e($refTrace) ?>) — Khóa gửi lại API để chống hoàn trùng
                </div>
                <form method="POST" action="<?= BASE_URL ?>admin/hoan-tien/?status=<?= urlencode($statusFilter) ?>" style="display:flex;flex-direction:column;gap:10px">
                    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                    <input type="hidden" name="action" value="reconcile_vnpay">
                    <input type="hidden" name="ma_hoan_tien" value="<?= $rid ?>">
                    <div class="ha-field-grid-2">
                        <div>
                            <label class="ha-label">Kết luận đối soát *</label>
                            <select name="reconcile_outcome" required class="ha-select">
                                <option value="vnpay_not_refunded">VNPAY chưa hoàn (Giữ mã yêu cầu cũ, chuyển hoàn nội bộ)</option>
                                <option value="vnpay_confirmed">VNPAY đã hoàn (Bắt buộc dữ liệu JSON có chữ ký HMAC-SHA512)</option>
                            </select>
                        </div>
                        <div>
                            <label class="ha-label">Nguồn bằng chứng *</label>
                            <select name="nguon_bang_chung" required class="ha-select">
                                <option value="vnpay_merchant_portal">Cổng đối tác VNPAY Merchant</option>
                                <option value="vnpay_querydr">Tra cứu VNPAY QueryDR</option>
                                <option value="vnpay_support_email">Email hỗ trợ VNPAY</option>
                                <option value="ke_toan_doi_soat">Kế toán đối soát nội bộ</option>
                            </select>
                        </div>
                        <div>
                            <label class="ha-label">Mã tham chiếu đối soát *</label>
                            <input type="text" name="ma_tham_chieu_doi_soat" required minlength="4" class="ha-input" placeholder="Nhập mã tham chiếu đối soát...">
                        </div>
                        <div>
                            <label class="ha-label">Thời gian đối soát *</label>
                            <input type="datetime-local" name="thoi_gian_doi_soat" required value="<?= date('Y-m-d\TH:i') ?>" class="ha-input">
                        </div>
                    </div>
                    <div class="ha-field-grid-2">
                        <div>
                            <label class="ha-label">Số tiền đối soát (₫)</label>
                            <input type="number" name="so_tien_thuc_te" value="<?= (float)$r['So_Tien_De_Nghi'] ?>" min="1" max="<?= (float)$elig['max_refundable'] ?>" class="ha-input">
                        </div>
                        <div>
                            <label class="ha-label">Ghi chú bằng chứng *</label>
                            <input type="text" name="ghi_chu_doi_soat" required minlength="4" class="ha-input" placeholder="Ghi chú chi tiết kết quả kiểm tra...">
                        </div>
                    </div>
                    <div>
                        <label class="ha-label">Dữ liệu JSON phản hồi xác thực VNPAY (chỉ bắt buộc khi chọn VNPAY đã hoàn)</label>
                        <textarea name="evidence_payload" rows="2" class="ha-textarea" placeholder="Dán dữ liệu JSON phản hồi hoàn tiền xác thực từ VNPAY có chữ ký hợp lệ..."></textarea>
                    </div>
                    <div>
                        <button type="submit" class="ha-btn ha-btn--sm" style="background:#b45309;color:#fff">
                            <i class="fa-solid fa-check-double"></i> Xác nhận kết quả đối soát
                        </button>
                    </div>
                </form>
            </div>
            <?php endif; ?>

            <?php if ((string)$r['Trang_Thai'] === 'cho_xu_ly'): ?>
            <form method="POST" action="<?= BASE_URL ?>admin/hoan-tien/?status=<?= urlencode($statusFilter) ?>" style="display:flex;flex-direction:column;gap:10px;border-top:1px solid #e2e8f0;padding-top:12px">
                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                <input type="hidden" name="ma_hoan_tien" value="<?= $rid ?>">
                <div class="ha-field-grid-2">
                    <div>
                        <label class="ha-label">Số tiền duyệt hoàn (₫) *</label>
                        <input type="number" name="so_tien_duyet" value="<?= (float)$r['So_Tien_De_Nghi'] ?>" min="1" max="<?= (float)$elig['max_refundable'] ?>" class="ha-input">
                    </div>
                    <div>
                        <label class="ha-label">Phân loại hoàn tiền</label>
                        <select name="loai_hoan_tien" class="ha-select">
                            <?php $curLoai = (string)($r['Loai_Hoan_Tien'] ?? 'boi_thuong_uu_dai'); ?>
                            <option value="boi_thuong_uu_dai" <?= $curLoai === 'boi_thuong_uu_dai' ? 'selected' : '' ?>>Bồi thường / Giảm trừ nghĩa vụ</option>
                            <option value="giam_gia_doi_ngay" <?= $curLoai === 'giam_gia_doi_ngay' ? 'selected' : '' ?>>Hoàn trả dư đổi ngày</option>
                            <option value="huy_don" <?= $curLoai === 'huy_don' ? 'selected' : '' ?>>Hoàn tiền hủy đơn</option>
                            <option value="hoan_coc" <?= $curLoai === 'hoan_coc' ? 'selected' : '' ?>>Hoàn một phần cọc</option>
                            <option value="thu_thua" <?= $curLoai === 'thu_thua' ? 'selected' : '' ?>>Hoàn tiền thu thừa</option>
                        </select>
                    </div>
                </div>
                <div>
                    <label class="ha-label">Lý do chấp thuận / từ chối (tối thiểu 5 ký tự) *</label>
                    <input type="text" name="ly_do_xu_ly" required minlength="5" class="ha-input" placeholder="Nhập căn cứ phê duyệt hoặc lý do từ chối cụ thể...">
                </div>
                <div style="display:flex;gap:8px;flex-wrap:wrap">
                    <button type="submit" name="action" value="approve" class="ha-btn ha-btn--primary ha-btn--sm" <?= $isSelfRequest ? 'disabled' : '' ?>>
                        <i class="fa-solid fa-check"></i> Chấp thuận (Chờ chi nội bộ)
                    </button>
                    <button type="submit" name="action" value="reject" class="ha-btn ha-btn--soft-danger ha-btn--sm" <?= $isSelfRequest ? 'disabled' : '' ?>>
                        <i class="fa-solid fa-xmark"></i> Từ chối yêu cầu
                    </button>
                </div>
            </form>
            <?php elseif ((string)$r['Trang_Thai'] === 'da_chap_thuan'): ?>
            <form method="POST" enctype="multipart/form-data" action="<?= BASE_URL ?>admin/hoan-tien/?status=<?= urlencode($statusFilter) ?>" style="display:flex;flex-direction:column;gap:10px;border-top:1px solid #e2e8f0;padding-top:12px">
                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                <input type="hidden" name="ma_hoan_tien" value="<?= $rid ?>">
                <input type="hidden" name="kenh_hoan_tien" value="hoan_noi_bo">
                <div class="ha-field-grid-2">
                    <div>
                        <label class="ha-label">Số tiền chi hoàn thực tế (₫) *</label>
                        <input type="number" name="so_tien_thuc_te" value="<?= (float)$r['So_Tien_De_Nghi'] ?>" min="1" max="<?= (float)$elig['max_refundable'] ?>" class="ha-input">
                    </div>
                    <div>
                        <label class="ha-label">Mã chứng từ / tham chiếu chi hoàn nội bộ *</label>
                        <input type="text" name="ma_tham_chieu" minlength="5" class="ha-input" placeholder="VD: UNC-20261205-001 (tối thiểu 5 ký tự)">
                    </div>
                </div>
                <div class="ha-field-grid-2">
                    <div>
                        <label class="ha-label">Mã giao dịch hoàn tiền ngân hàng (tùy chọn)</label>
                        <input type="text" name="ma_giao_dich_hoan" maxlength="100" value="<?= e((string)($r['Ma_Giao_Dich_Hoan'] ?? '')) ?>" class="ha-input" placeholder="VD: FT26340123456789">
                    </div>
                    <div>
                        <label class="ha-label">Ảnh chứng từ / Ủy nhiệm chi (JPG/PNG/WEBP, tối đa 5MB)</label>
                        <input type="file" name="proof_file" accept="image/jpeg,image/png,image/webp" class="ha-input" style="padding:6px 10px">
                    </div>
                </div>
                <div>
                    <label class="ha-label">Ghi chú chi hoàn (tùy chọn)</label>
                    <input type="text" name="ly_do_xu_ly" class="ha-input" placeholder="Ghi chú biên lai hoặc lý do nếu hủy/từ chối...">
                </div>
                <label style="display:flex;align-items:flex-start;gap:8px;font-size:12.8px;color:#334155;background:#f8fafc;padding:10px 12px;border-radius:10px;border:1px solid #e2e8f0;cursor:pointer">
                    <input type="checkbox" name="confirm_manual_proof" value="1" style="margin-top:3px">
                    <span>Xác nhận đây là <strong>hoàn tiền nội bộ thủ công có chứng từ</strong> (Chuyển khoản / Tiền mặt) — không phải xác nhận hoàn tự động từ cổng thanh toán thực VNPAY.</span>
                </label>
                <div style="display:flex;gap:8px;flex-wrap:wrap">
                    <button type="submit" name="action" value="complete_manual" class="ha-btn ha-btn--emerald ha-btn--sm" <?= $isSelfRequest ? 'disabled' : '' ?>>
                        <i class="fa-solid fa-file-circle-check"></i> Ghi nhận hoàn tiền nội bộ
                    </button>
                    <?php if (!$hasAnyApiAttempt && $origTxnRef !== ''): ?>
                    <button type="submit" name="action" value="vnpay_refund_api" class="ha-btn ha-btn--soft-blue ha-btn--sm" formnovalidate <?= $isSelfRequest ? 'disabled' : '' ?>>
                        <i class="fa-solid fa-paper-plane"></i> Gửi VNPAY Sandbox API (LIVE tắt)
                    </button>
                    <?php elseif ($hasAnyApiAttempt): ?>
                    <button type="button" disabled class="ha-btn ha-btn--soft ha-btn--sm" style="cursor:not-allowed">
                        <i class="fa-solid fa-lock"></i> Đã khóa gửi lại API
                    </button>
                    <?php endif; ?>
                    <button type="submit" name="action" value="reject" class="ha-btn ha-btn--soft-danger ha-btn--sm" formnovalidate <?= $isSelfRequest ? 'disabled' : '' ?>>
                        <i class="fa-solid fa-ban"></i> Hủy / Từ chối
                    </button>
                </div>
            </form>
            <?php endif; ?>

            <?php if (in_array((string)$r['Trang_Thai'], ['da_chap_thuan', 'da_hoan_tien'], true)): ?>
            <form method="POST" enctype="multipart/form-data" action="<?= BASE_URL ?>admin/hoan-tien/upload-chung-tu.php" style="display:flex;flex-direction:column;gap:10px;border-top:1px dashed #cbd5e1;padding-top:12px">
                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                <input type="hidden" name="ma_hoan_tien" value="<?= $rid ?>">
                <input type="hidden" name="status_filter" value="<?= e($statusFilter) ?>">
                <div style="font-size:12.8px;font-weight:700;color:#0f172a">
                    <i class="fa-solid fa-cloud-arrow-up" style="color:#0284c7"></i>
                    <?= !empty($r['Anh_Chung_Tu']) ? 'Cập nhật / Thay thế ảnh chứng từ hoàn tiền' : 'Tải lên ảnh chứng từ hoàn tiền (Biên lai / Ủy nhiệm chi)' ?>
                </div>
                <div class="ha-field-grid-2">
                    <div>
                        <label class="ha-label">Mã giao dịch hoàn tiền (tùy chọn)</label>
                        <input type="text" name="ma_giao_dich_hoan" maxlength="100" value="<?= e((string)($r['Ma_Giao_Dich_Hoan'] ?? '')) ?>" class="ha-input" placeholder="VD: FT26340123456789">
                    </div>
                    <div>
                        <label class="ha-label">Chọn tệp ảnh chứng từ (JPG/PNG/WEBP ≤ 5MB) *</label>
                        <input type="file" name="proof_file" accept="image/jpeg,image/png,image/webp" required class="ha-input" style="padding:6px 10px">
                    </div>
                </div>
                <div>
                    <button type="submit" class="ha-btn ha-btn--soft-blue ha-btn--sm">
                        <i class="fa-solid fa-upload"></i> Lưu ảnh chứng từ bảo mật
                    </button>
                </div>
            </form>
            <?php endif; ?>
        </div>
        <div class="ha-modal-foot">
            <button type="button" class="ha-btn ha-btn--soft ha-btn--sm" data-adm-modal-close="refundModal_<?= $rid ?>">Đóng</button>
        </div>
    </div>
</div>
<?php endforeach; ?>

<?php include __DIR__ . '/../includes/admin-shell-bottom.php'; ?>

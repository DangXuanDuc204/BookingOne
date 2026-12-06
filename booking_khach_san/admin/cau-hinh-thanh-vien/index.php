<?php
/**
 * [BC173 Stage 2B] admin/cau-hinh-thanh-vien/index.php
 * Cấu hình Hạng thành viên, Chiết khấu theo hạng & Chính sách hủy theo hạng (CAU_HINH_HANG_THANH_VIEN).
 *
 * Bảo mật & Quản trị thương mại:
 * - Chỉ dành riêng cho Quản trị viên Tổng (requireAdminStrict — Hotel Admin / Operator / Customer bị chặn 403).
 * - Tách biệt hoàn toàn khỏi admin/he-thong/index.php (read-only).
 * - Bảo vệ CSRF bắt buộc cho mọi thao tác POST + ghi nhận SECURITY_AUDIT_LOG.
 * - Mặc định toàn bộ hạng có Kich_Hoat = 0 (KHÔNG áp dụng chiết khấu hay ưu đãi hủy cho tới khi Admin Tổng chủ động bật).
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/loyalty-functions.php';
if (is_file(__DIR__ . '/../../includes/admin-v2-helpers.php')) {
    require_once __DIR__ . '/../../includes/admin-v2-helpers.php';
}
if (is_file(__DIR__ . '/../../includes/ha-ui-helpers.php')) {
    require_once __DIR__ . '/../../includes/ha-ui-helpers.php';
}

requireAdminStrict();

$db        = (new Database())->getConnection();
$actorId   = currentUserId();
$actorRole = currentUserRole();

$flashOk  = '';
$flashErr = '';
if (!empty($_SESSION['bo_tier_cfg_flash']) && is_array($_SESSION['bo_tier_cfg_flash'])) {
    $flashOk  = (string)($_SESSION['bo_tier_cfg_flash']['ok'] ?? '');
    $flashErr = (string)($_SESSION['bo_tier_cfg_flash']['err'] ?? '');
    unset($_SESSION['bo_tier_cfg_flash']);
}

// ═══ XỬ LÝ POST (CSRF + VALIDATE + AUDIT LOG) ═════════════════════════════════
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        http_response_code(403);
        if (function_exists('boLogSecurityAudit')) {
            boLogSecurityAudit($db, 'member_tier_csrf_blocked', 'warning', $actorId, $actorRole, 'Chặn yêu cầu POST không có CSRF hợp lệ trên admin/cau-hinh-thanh-vien/.');
        }
        $flashErr = 'Mã bảo mật CSRF không hợp lệ hoặc phiên đã hết hạn. Vui lòng tải lại trang và thử lại.';
    } else {
        $action = trim((string)($_POST['action'] ?? ''));

        if ($action === 'disable_all_commercial') {
            $curTiers = boGetMemberTierConfig($db);
            $payload  = [];
            foreach ($curTiers as $t) {
                $code = (string)$t['ma_hang'];
                $payload[$code] = [
                    'ten_hien_thi'             => $t['ten_hien_thi'],
                    'diem_toi_thieu'           => $t['diem_toi_thieu'],
                    'kich_hoat'                => 0,
                    'kich_hoat_giam_gia'       => 0,
                    'ty_le_giam_gia'           => $t['ty_le_giam_gia'],
                    'giam_toi_da'              => $t['giam_toi_da'],
                    'kich_hoat_chinh_sach_huy' => 0,
                    'gio_huy_mien_phi_them'    => $t['gio_huy_mien_phi_them'],
                    'ty_le_hoan_tien_uu_dai'   => $t['ty_le_hoan_tien_uu_dai'] !== null ? (string)$t['ty_le_hoan_tien_uu_dai'] : '',
                    'mo_ta_quyen_loi'          => $t['mo_ta_quyen_loi'],
                ];
            }
            $res = boSaveMemberTierConfig($db, $actorId, $actorRole, $payload);
            $_SESSION['bo_tier_cfg_flash'] = !empty($res['success'])
                ? ['ok' => 'Đã tắt toàn bộ cờ kích hoạt ưu đãi thương mại (Kich_Hoat = 0) trên tất cả 4 hạng thành viên.']
                : ['err' => (string)($res['message'] ?? 'Không thể cập nhật.')];
            header('Location: ' . BASE_URL . 'admin/cau-hinh-thanh-vien/');
            exit;
        } elseif ($action === 'save_tier') {
            $tierCode = strtolower(trim((string)($_POST['ma_hang'] ?? '')));
            $gioHuyIn = $_POST['gio_huy_mien_phi_them'] ?? ($_POST['gio_mien_phi_huy'] ?? 0);
            $payload  = [
                $tierCode => [
                    'ten_hien_thi'             => $_POST['ten_hien_thi'] ?? '',
                    'diem_toi_thieu'           => $_POST['diem_toi_thieu'] ?? 0,
                    'kich_hoat'                => !empty($_POST['kich_hoat']) ? 1 : 0,
                    'kich_hoat_giam_gia'       => !empty($_POST['kich_hoat_giam_gia']) ? 1 : 0,
                    'ty_le_giam_gia'           => $_POST['ty_le_giam_gia'] ?? '0',
                    'giam_toi_da'              => $_POST['giam_toi_da'] ?? '0',
                    'kich_hoat_chinh_sach_huy' => !empty($_POST['kich_hoat_chinh_sach_huy']) ? 1 : 0,
                    'gio_huy_mien_phi_them'    => $gioHuyIn,
                    'ty_le_hoan_tien_uu_dai'   => $_POST['ty_le_hoan_tien_uu_dai'] ?? '',
                    'mo_ta_quyen_loi'          => $_POST['mo_ta_quyen_loi'] ?? '',
                ],
            ];
            $res = boSaveMemberTierConfig($db, $actorId, $actorRole, $payload);
            if (!empty($res['success'])) {
                $_SESSION['bo_tier_cfg_flash'] = ['ok' => (string)$res['message']];
                header('Location: ' . BASE_URL . 'admin/cau-hinh-thanh-vien/');
                exit;
            }
            http_response_code((int)($res['http_status'] ?? 400));
            $flashErr = (string)($res['message'] ?? 'Không thể lưu cấu hình hạng thành viên.');
        } elseif ($action === 'save_all_tiers') {
            $rawTiers = $_POST['tiers'] ?? [];
            if (!is_array($rawTiers) || empty($rawTiers)) {
                http_response_code(400);
                $flashErr = 'Dữ liệu cấu hình gửi lên không hợp lệ.';
            } else {
                $payload = [];
                foreach ($rawTiers as $code => $item) {
                    if (!is_array($item)) {
                        continue;
                    }
                    $c = strtolower(trim((string)$code));
                    $gioHuyIn = $item['gio_huy_mien_phi_them'] ?? ($item['gio_mien_phi_huy'] ?? 0);
                    $payload[$c] = [
                        'ten_hien_thi'             => $item['ten_hien_thi'] ?? '',
                        'diem_toi_thieu'           => $item['diem_toi_thieu'] ?? 0,
                        'kich_hoat'                => !empty($item['kich_hoat']) ? 1 : 0,
                        'kich_hoat_giam_gia'       => !empty($item['kich_hoat_giam_gia']) ? 1 : 0,
                        'ty_le_giam_gia'           => $item['ty_le_giam_gia'] ?? '0',
                        'giam_toi_da'              => $item['giam_toi_da'] ?? '0',
                        'kich_hoat_chinh_sach_huy' => !empty($item['kich_hoat_chinh_sach_huy']) ? 1 : 0,
                        'gio_huy_mien_phi_them'    => $gioHuyIn,
                        'ty_le_hoan_tien_uu_dai'   => $item['ty_le_hoan_tien_uu_dai'] ?? '',
                        'mo_ta_quyen_loi'          => $item['mo_ta_quyen_loi'] ?? '',
                    ];
                }
                $res = boSaveMemberTierConfig($db, $actorId, $actorRole, $payload);
                if (!empty($res['success'])) {
                    $_SESSION['bo_tier_cfg_flash'] = ['ok' => (string)$res['message']];
                    header('Location: ' . BASE_URL . 'admin/cau-hinh-thanh-vien/');
                    exit;
                }
                http_response_code((int)($res['http_status'] ?? 400));
                $flashErr = (string)($res['message'] ?? 'Không thể lưu cấu hình hạng thành viên.');
            }
        } else {
            http_response_code(400);
            $flashErr = 'Hành động không hợp lệ.';
        }
    }
}

// ═══ NẠP DỮ LIỆU HIỂN THỊ ═════════════════════════════════════════════════════
$tiers = boGetMemberTierConfig($db);

$activeTiersCount        = 0;
$activeDiscountCount     = 0;
$activeCancelPolicyCount = 0;
foreach ($tiers as $t) {
    if (!empty($t['kich_hoat'])) {
        $activeTiersCount++;
    }
    if (!empty($t['discount_active'])) {
        $activeDiscountCount++;
    }
    if (!empty($t['cancel_policy_active'])) {
        $activeCancelPolicyCount++;
    }
}

// Phân bố tài khoản theo hạng thành viên
$memberCountsByTier = [];
$totalMembersCount  = 0;
$totalCirculatingPts = 0;
$totalLedgerTxCount  = 0;
try {
    foreach ($db->query("SELECT COALESCE(Cap_Thanh_Vien, 'bronze') AS tier, COUNT(*) AS cnt, COALESCE(SUM(Diem_Tich_Luy), 0) AS pts FROM NGUOIDUNG WHERE Vai_Tro = 'customer' GROUP BY COALESCE(Cap_Thanh_Vien, 'bronze')")->fetchAll(PDO::FETCH_ASSOC) as $mr) {
        $tk = strtolower((string)$mr['tier']);
        $memberCountsByTier[$tk] = (int)$mr['cnt'];
        $totalMembersCount      += (int)$mr['cnt'];
        $totalCirculatingPts    += max(0, (int)$mr['pts']);
    }
    $totalLedgerTxCount = (int)$db->query('SELECT COUNT(*) FROM LICH_SU_DIEM_THUONG')->fetchColumn();
} catch (Throwable $e) {
    // Non-fatal
}

// Map tên quản trị viên cập nhật gần nhất
$actorNameMap = [];
try {
    foreach ($db->query("SELECT Ma_Nguoi_Dung, Ho_Ten FROM NGUOIDUNG WHERE Vai_Tro IN ('admin','operator')")->fetchAll(PDO::FETCH_ASSOC) as $ar) {
        $actorNameMap[(int)$ar['Ma_Nguoi_Dung']] = (string)$ar['Ho_Ten'];
    }
} catch (Throwable $e) {
}

// Lịch sử kiểm toán thay đổi cấu hình hạng thành viên
$auditRows = [];
try {
    $stAud = $db->query("
        SELECT l.Ma_Log, l.Thoi_Gian, l.Loai_Su_Kien, l.Muc_Do, l.Ma_Nguoi_Dung, l.Vai_Tro, l.Chi_Tiet,
               u.Ho_Ten
        FROM SECURITY_AUDIT_LOG l
        LEFT JOIN NGUOIDUNG u ON u.Ma_Nguoi_Dung = l.Ma_Nguoi_Dung
        WHERE l.Loai_Su_Kien IN ('member_tier_config_updated', 'member_tier_csrf_blocked')
        ORDER BY l.Ma_Log DESC
        LIMIT 15
    ");
    $auditRows = $stAud ? $stAud->fetchAll(PDO::FETCH_ASSOC) : [];
} catch (Throwable $e) {
    $auditRows = [];
}

$fmtNum = static fn($v): string => number_format((float)$v, 0, ',', '.');
$fmtDT  = static fn(?string $v): string => ($v !== null && trim($v) !== '') ? date('d/m/Y H:i:s', strtotime($v)) : '—';
$csrf   = generateCsrfToken();

$pageTitle = 'Cấu hình Hạng thành viên & Chính sách ưu đãi – ' . SITE_NAME;
include __DIR__ . '/../includes/admin-shell-top.php';
?>
<div class="ha-page">
    <!-- ═══ HERO HEADER ═══ -->
    <section class="ha-page-hero">
        <div>
            <span class="ha-eyebrow"><i class="fa-solid fa-crown"></i> QUẢN TRỊ CHÍNH SÁCH THƯƠNG MẠI · ADMIN TỔNG</span>
            <h1>Cấu hình Hạng thành viên &amp; Ưu đãi Điểm thưởng</h1>
            <p>
                Quản lý tập trung bảng <code>CAU_HINH_HANG_THANH_VIEN</code>: ngưỡng điểm từng hạng, công tắc phê duyệt thương mại (<code>Kich_Hoat</code>),
                tỷ lệ chiết khấu đặt phòng theo hạng và chính sách gia hạn hủy miễn phí / hoàn tiền ưu đãi. Mọi thay đổi đều được ghi nhật ký kiểm toán bảo mật.
            </p>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
            <?php if ($activeTiersCount > 0): ?>
            <form method="POST" action="" style="margin:0" onsubmit="return confirm('Tắt ngay toàn bộ cờ Kich_Hoat thương mại trên tất cả 4 hạng về 0?');">
                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                <input type="hidden" name="action" value="disable_all_commercial">
                <button type="submit" class="ha-btn ha-btn--outline ha-btn--sm" style="border-color:#dc2626;color:#dc2626">
                    <i class="fa-solid fa-power-off"></i> Tắt toàn bộ ưu đãi (Kich_Hoat=0)
                </button>
            </form>
            <?php endif; ?>
            <a href="<?= BASE_URL ?>admin/he-thong/" class="ha-btn ha-btn--outline ha-btn--sm">
                <i class="fa-solid fa-server"></i> Giám sát Hệ thống
            </a>
            <a href="<?= BASE_URL ?>admin/" class="ha-btn ha-btn--soft ha-btn--sm">
                <i class="fa-solid fa-arrow-left"></i> Tổng quan
            </a>
        </div>
    </section>

    <?php if ($flashOk !== ''): ?>
    <div class="ha-alert ha-alert--ok" role="status" style="margin-bottom:14px">
        <i class="fa-solid fa-circle-check"></i> <?= e($flashOk) ?>
    </div>
    <?php endif; ?>
    <?php if ($flashErr !== ''): ?>
    <div class="ha-alert ha-alert--err" role="alert" style="margin-bottom:14px">
        <i class="fa-solid fa-circle-exclamation"></i> <?= e($flashErr) ?>
    </div>
    <?php endif; ?>

    <!-- ═══ 4 KPI CARDS ═══ -->
    <section class="ha-grad-grid-4">
        <div class="ha-grad-kpi ha-grad--blue">
            <div class="ha-grad-lbl">Số hạng thành viên</div>
            <div class="ha-grad-val"><?= count($tiers) ?></div>
            <div class="ha-grad-sub">Khách hàng hệ thống: <?= $fmtNum($totalMembersCount) ?> tài khoản</div>
        </div>
        <div class="ha-grad-kpi <?= $activeTiersCount > 0 ? 'ha-grad--emerald' : 'ha-grad--amber' ?>">
            <div class="ha-grad-lbl">Hạng đang kích hoạt thương mại</div>
            <div class="ha-grad-val"><?= $activeTiersCount ?> <span style="font-size:15px;opacity:.85">/ <?= count($tiers) ?></span></div>
            <div class="ha-grad-sub">
                Giảm giá bật: <?= $activeDiscountCount ?> · Chính sách hủy bật: <?= $activeCancelPolicyCount ?>
            </div>
        </div>
        <div class="ha-grad-kpi ha-grad--teal">
            <div class="ha-grad-lbl">Điểm thưởng đang lưu hành</div>
            <div class="ha-grad-val"><?= $fmtNum($totalCirculatingPts) ?></div>
            <div class="ha-grad-sub">Sổ cái LICH_SU_DIEM_THUONG: <?= $fmtNum($totalLedgerTxCount) ?> giao dịch</div>
        </div>
        <div class="ha-grad-kpi ha-grad--violet">
            <div class="ha-grad-lbl">Chế độ an toàn thương mại</div>
            <div class="ha-grad-val" style="font-size:19px"><?= $activeTiersCount === 0 ? 'Chờ phê duyệt (0%)' : 'Đang áp dụng động' ?></div>
            <div class="ha-grad-sub">
                <?= $activeTiersCount === 0 ? 'Tất cả Kich_Hoat=0 · Không áp dụng giảm giá mặc định' : 'Áp dụng trực tiếp từ bảng cấu hình' ?>
            </div>
        </div>
    </section>

    <!-- ═══ NGUYÊN TẮC VẬN HÀNH ═══ -->
    <section class="ha-card" style="margin-bottom:16px">
        <div class="ha-alert <?= $activeTiersCount === 0 ? 'ha-alert--info' : 'ha-alert--warn' ?>" style="margin:0">
            <i class="fa-solid fa-shield-halved"></i>
            <div style="font-size:13px;line-height:1.55">
                <strong>Nguyên tắc kích hoạt 2 lớp (An toàn thương mại):</strong>
                Một ưu đãi chỉ thực sự có hiệu lực tại bước đặt phòng / hủy phòng khi <strong>CẢ HAI</strong> điều kiện được bật:
                (1) Công tắc tổng của hạng <code>Kich_Hoat = 1</code> VÀ
                (2) Công tắc nhánh tương ứng (<code>Kich_Hoat_Giam_Gia = 1</code> với <code>Ty_Le_Giam_Gia &gt; 0</code>, hoặc <code>Kich_Hoat_Chinh_Sach_Huy = 1</code>).
                Khi <code>Kich_Hoat = 0</code>, hệ thống luôn trả về mức giảm giá hạng = <strong>0 ₫</strong> và áp dụng nguyên trạng chính sách hủy cơ sở của khách sạn.
            </div>
        </div>
    </section>

    <!-- ═══ FORM CẤU HÌNH TỔNG HỢP 4 HẠNG ═══ -->
    <section class="ha-card">
        <div class="ha-card-head">
            <div>
                <span class="ha-eyebrow"><i class="fa-solid fa-sliders"></i> CAU_HINH_HANG_THANH_VIEN</span>
                <h2 class="ha-card-title">Thiết lập thông số từng Hạng thành viên</h2>
                <p class="ha-card-sub">
                    Ngưỡng điểm phải tăng dần nghiêm ngặt giữa các hạng (Đồng = 0). Tỷ lệ giảm giá tối đa 50%; số giờ gia hạn hủy miễn phí từ 0 đến 168 giờ (giảm mốc giờ yêu cầu trước check-in, VD: khách sạn yêu cầu 72h + ưu đãi 24h =&gt; thành viên được hủy miễn phí đến trước 48h).
                </p>
            </div>
            <span class="ha-badge <?= $activeTiersCount === 0 ? 'ha-badge--amber' : 'ha-badge--green' ?>">
                <?= $activeTiersCount === 0 ? 'Kich_Hoat = 0 (Mặc định an toàn)' : ($activeTiersCount . ' hạng đang kích hoạt') ?>
            </span>
        </div>

        <form method="POST" action="">
            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
            <input type="hidden" name="action" value="save_all_tiers">

            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:16px">
                <?php foreach ($tiers as $t):
                    $code       = (string)$t['ma_hang'];
                    $memCnt     = (int)($memberCountsByTier[$code] ?? 0);
                    $khOn       = !empty($t['kich_hoat']);
                    $ggOn       = !empty($t['kich_hoat_giam_gia']);
                    $huyOn      = !empty($t['kich_hoat_chinh_sach_huy']);
                    $discActive = !empty($t['discount_active']);
                    $canActive  = !empty($t['cancel_policy_active']);
                    $updById    = $t['Nguoi_Cap_Nhat'] ?? null;
                    $updByName  = ($updById !== null && isset($actorNameMap[(int)$updById])) ? $actorNameMap[(int)$updById] : 'Hệ thống (mặc định)';
                ?>
                <div style="border:1px solid <?= $khOn ? '#86efac' : '#e2e8f0' ?>;border-radius:14px;padding:16px;background:<?= $khOn ? '#f8fff9' : '#ffffff' ?>;display:flex;flex-direction:column;gap:12px">
                    <div style="display:flex;align-items:center;justify-content:space-between;gap:10px;border-bottom:1px solid #f1f5f9;padding-bottom:10px">
                        <div style="display:flex;align-items:center;gap:10px">
                            <span style="width:40px;height:40px;border-radius:10px;background:<?= e((string)$t['badge_bg']) ?>;color:<?= e((string)$t['color']) ?>;display:inline-flex;align-items:center;justify-content:center;font-size:18px;border:1px solid #e2e8f0">
                                <i class="fa-solid <?= e((string)$t['icon']) ?>"></i>
                            </span>
                            <div>
                                <div style="font-weight:800;color:#0f172a;font-size:15px"><?= e((string)$t['ten_hien_thi']) ?></div>
                                <div style="font-size:11.8px;color:#64748b">
                                    Mã: <code><?= e($code) ?></code> · Thứ tự #<?= (int)$t['thu_tu'] ?> · <strong><?= $fmtNum($memCnt) ?></strong> khách
                                </div>
                            </div>
                        </div>
                        <span class="ha-badge <?= $khOn ? 'ha-badge--green' : 'ha-badge--gray' ?>">
                            <?= $khOn ? 'Kich_Hoat=1' : 'Kich_Hoat=0' ?>
                        </span>
                    </div>

                    <div style="display:grid;grid-template-columns:1fr 130px;gap:10px">
                        <div>
                            <label style="display:block;font-size:12px;font-weight:700;color:#334155;margin-bottom:4px">Tên hiển thị</label>
                            <input type="text" name="tiers[<?= e($code) ?>][ten_hien_thi]" maxlength="80" required
                                   value="<?= e((string)$t['ten_hien_thi']) ?>"
                                   style="width:100%;padding:8px 10px;border:1px solid #cbd5e1;border-radius:8px;font-size:13px">
                        </div>
                        <div>
                            <label style="display:block;font-size:12px;font-weight:700;color:#334155;margin-bottom:4px">Điểm tối thiểu</label>
                            <input type="number" name="tiers[<?= e($code) ?>][diem_toi_thieu]" min="0" max="10000000" step="1" required
                                   value="<?= (int)$t['diem_toi_thieu'] ?>" <?= $code === 'bronze' ? 'readonly style="width:100%;padding:8px 10px;border:1px solid #e2e8f0;border-radius:8px;font-size:13px;background:#f8fafc;color:#64748b"' : 'style="width:100%;padding:8px 10px;border:1px solid #cbd5e1;border-radius:8px;font-size:13px"' ?>>
                        </div>
                    </div>

                    <!-- Công tắc tổng Kich_Hoat -->
                    <label style="display:flex;align-items:center;gap:9px;padding:9px 11px;border-radius:10px;background:<?= $khOn ? '#dcfce7' : '#f8fafc' ?>;border:1px solid <?= $khOn ? '#86efac' : '#e2e8f0' ?>;cursor:pointer;font-size:13px;font-weight:700;color:#0f172a">
                        <input type="checkbox" name="tiers[<?= e($code) ?>][kich_hoat]" value="1" <?= $khOn ? 'checked' : '' ?> style="width:16px;height:16px">
                        <span>Kích hoạt ưu đãi thương mại cho hạng này (<code>Kich_Hoat</code>)</span>
                    </label>

                    <!-- Nhóm Chiết khấu đặt phòng -->
                    <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:10px 12px">
                        <label style="display:flex;align-items:center;gap:8px;cursor:pointer;font-size:12.6px;font-weight:700;color:#1e293b;margin-bottom:8px">
                            <input type="checkbox" name="tiers[<?= e($code) ?>][kich_hoat_giam_gia]" value="1" <?= $ggOn ? 'checked' : '' ?> style="width:15px;height:15px">
                            <span>Bật giảm giá đặt phòng theo hạng (<code>Kich_Hoat_Giam_Gia</code>)</span>
                        </label>
                        <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px">
                            <div>
                                <label style="display:block;font-size:11.5px;color:#475569;margin-bottom:3px">Tỷ lệ giảm (% · 0–50)</label>
                                <input type="number" name="tiers[<?= e($code) ?>][ty_le_giam_gia]" min="0" max="50" step="0.5"
                                       value="<?= e(number_format((float)$t['ty_le_giam_gia'], 2, '.', '')) ?>"
                                       style="width:100%;padding:7px 9px;border:1px solid #cbd5e1;border-radius:7px;font-size:13px">
                            </div>
                            <div>
                                <label style="display:block;font-size:11.5px;color:#475569;margin-bottom:3px">Giảm tối đa (VNĐ · 0=không trần)</label>
                                <input type="number" name="tiers[<?= e($code) ?>][giam_toi_da]" min="0" max="50000000" step="1000"
                                       value="<?= e(number_format((float)$t['giam_toi_da'], 0, '.', '')) ?>"
                                       style="width:100%;padding:7px 9px;border:1px solid #cbd5e1;border-radius:7px;font-size:13px">
                            </div>
                        </div>
                    </div>

                    <!-- Nhóm Chính sách hủy -->
                    <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:10px 12px">
                        <label style="display:flex;align-items:center;gap:8px;cursor:pointer;font-size:12.6px;font-weight:700;color:#1e293b;margin-bottom:8px">
                            <input type="checkbox" name="tiers[<?= e($code) ?>][kich_hoat_chinh_sach_huy]" value="1" <?= $huyOn ? 'checked' : '' ?> style="width:15px;height:15px">
                            <span>Bật chính sách hủy ưu đãi (<code>Kich_Hoat_Chinh_Sach_Huy</code>)</span>
                        </label>
                        <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px">
                            <div>
                                <label style="display:block;font-size:11.5px;color:#475569;margin-bottom:3px">Giờ hủy miễn phí thêm (0–168h)</label>
                                <input type="number" name="tiers[<?= e($code) ?>][gio_huy_mien_phi_them]" min="0" max="168" step="1"
                                       value="<?= (int)$t['gio_huy_mien_phi_them'] ?>"
                                       style="width:100%;padding:7px 9px;border:1px solid #cbd5e1;border-radius:7px;font-size:13px">
                            </div>
                            <div>
                                <label style="display:block;font-size:11.5px;color:#475569;margin-bottom:3px">Sàn % hoàn khi hủy muộn (trống=gốc)</label>
                                <input type="number" name="tiers[<?= e($code) ?>][ty_le_hoan_tien_uu_dai]" min="0" max="100" step="1"
                                       value="<?= $t['ty_le_hoan_tien_uu_dai'] !== null ? e(number_format((float)$t['ty_le_hoan_tien_uu_dai'], 2, '.', '')) : '' ?>"
                                       placeholder="Theo KS"
                                       style="width:100%;padding:7px 9px;border:1px solid #cbd5e1;border-radius:7px;font-size:13px">
                            </div>
                        </div>
                    </div>

                    <div>
                        <label style="display:block;font-size:12px;font-weight:700;color:#334155;margin-bottom:4px">Mô tả quyền lợi hiển thị cho khách</label>
                        <input type="text" name="tiers[<?= e($code) ?>][mo_ta_quyen_loi]" maxlength="255"
                               value="<?= e((string)$t['mo_ta_quyen_loi']) ?>"
                               style="width:100%;padding:8px 10px;border:1px solid #cbd5e1;border-radius:8px;font-size:12.8px">
                    </div>

                    <!-- Tóm tắt hiệu lực thực tế -->
                    <div style="font-size:11.8px;color:#475569;padding-top:8px;border-top:1px dashed #e2e8f0;display:flex;justify-content:space-between;gap:8px;flex-wrap:wrap">
                        <span>
                            Hiệu lực thực tế:
                            <strong style="color:<?= $discActive ? '#15803d' : '#64748b' ?>">
                                <?= $discActive ? ('Giảm ' . rtrim(rtrim(number_format((float)$t['ty_le_giam_gia'], 2, '.', ''), '0'), '.') . '%') : 'Giảm 0%' ?>
                            </strong> ·
                            <strong style="color:<?= $canActive ? '#15803d' : '#64748b' ?>">
                                <?= $canActive ? 'Hủy ưu đãi BẬT' : 'Hủy tiêu chuẩn KS' ?>
                            </strong>
                        </span>
                        <span style="color:#94a3b8">Cập nhật: <?= e($updByName) ?> · <?= e($fmtDT($t['Ngay_Cap_Nhat'] ?? null)) ?></span>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>

            <div style="margin-top:18px;display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;padding-top:14px;border-top:1px solid #e2e8f0">
                <div style="font-size:12.5px;color:#64748b">
                    <i class="fa-solid fa-circle-info"></i> Các thay đổi có hiệu lực ngay với đơn đặt mới và được ghi vết vào <code>SECURITY_AUDIT_LOG</code>.
                </div>
                <button type="submit" class="ha-btn ha-btn--primary">
                    <i class="fa-solid fa-floppy-disk"></i> Lưu toàn bộ cấu hình hạng thành viên
                </button>
            </div>
        </form>
    </section>

    <!-- ═══ NHẬT KÝ KIỂM TOÁN THAY ĐỔI CẤU HÌNH ═══ -->
    <section class="ha-card" style="margin-top:16px">
        <div class="ha-card-head">
            <div>
                <span class="ha-eyebrow"><i class="fa-solid fa-shield-halved"></i> NHẬT KÝ KIỂM TOÁN (SECURITY_AUDIT_LOG)</span>
                <h2 class="ha-card-title">Lịch sử cập nhật Chính sách Hạng thành viên</h2>
            </div>
            <span class="ha-badge ha-badge--cyan"><?= count($auditRows) ?> bản ghi gần nhất</span>
        </div>

        <?php if (empty($auditRows)): ?>
        <div class="ha-empty" style="padding:20px">
            <i class="fa-solid fa-clock-rotate-left"></i>
            <div style="font-weight:700;color:#334155">Chưa có thay đổi cấu hình nào được thực hiện</div>
            <div style="font-size:12.3px;color:#64748b">Hệ thống đang giữ nguyên cấu hình mặc định an toàn từ Stage 2A (tất cả Kich_Hoat = 0).</div>
        </div>
        <?php else: ?>
        <div class="ha-table-wrap">
            <table class="adm-table adm-table--dense">
                <thead>
                    <tr>
                        <th style="width:155px">Thời gian</th>
                        <th style="width:170px">Sự kiện</th>
                        <th style="width:160px">Người thực hiện</th>
                        <th>Chi tiết thay đổi</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($auditRows as $ar): ?>
                    <tr>
                        <td class="adm-nowrap" style="font-size:12px;color:#475569"><?= e($fmtDT($ar['Thoi_Gian'] ?? null)) ?></td>
                        <td>
                            <span class="ha-badge <?= ($ar['Muc_Do'] ?? 'info') === 'warning' ? 'ha-badge--red' : 'ha-badge--blue' ?>">
                                <?= e((string)($ar['Loai_Su_Kien'] ?? '')) ?>
                            </span>
                        </td>
                        <td style="font-size:12.5px">
                            <strong><?= e((string)($ar['Ho_Ten'] ?? ('#' . (int)($ar['Ma_Nguoi_Dung'] ?? 0)))) ?></strong>
                            <div style="font-size:11px;color:#64748b"><?= e((string)($ar['Vai_Tro'] ?? '')) ?></div>
                        </td>
                        <td style="font-size:12.2px;color:#334155;word-break:break-word"><?= e((string)($ar['Chi_Tiet'] ?? '')) ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>
</div>
<?php include __DIR__ . '/../includes/admin-shell-bottom.php'; ?>

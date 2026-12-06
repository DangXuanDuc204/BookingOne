<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/booking-request-functions.php';
requireLogin();

$db  = (new Database())->getConnection();
$uid = currentUserId();
$flash = '';
$flashErr = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken((string)($_POST['csrf_token'] ?? ''))) {
        http_response_code(403);
        $flashErr = 'Phiên làm việc không hợp lệ (CSRF). Vui lòng tải lại trang.';
    } elseif (($_POST['action'] ?? '') === 'cancel') {
        $id = (int)($_POST['id'] ?? 0);
        $st = $db->prepare("UPDATE YEU_CAU_DAT_PHONG SET Trang_Thai = 'da_huy' WHERE Ma_Yeu_Cau = :id AND Ma_Nguoi_Dung = :u AND Trang_Thai IN ('cho_xu_ly','dang_lien_he','cho_khach_san_xac_nhan')");
        $st->execute([':id' => $id, ':u' => $uid]);
        if ($st->rowCount() > 0) {
            $db->prepare("UPDATE YEU_CAU_DAT_PHONG_DICHVU SET Trang_Thai='tu_choi',Ghi_Chu_Xu_Ly='Yêu cầu phòng đã được khách hủy',Ngay_Xu_Ly=NOW() WHERE Ma_Yeu_Cau=:id AND Trang_Thai='cho_xac_nhan'")->execute([':id'=>$id]);
            $db->prepare("INSERT INTO LICH_SU_YEU_CAU_DAT_PHONG (Ma_Yeu_Cau, Trang_Thai_Cu, Trang_Thai_Moi, Ghi_Chu, Nguoi_Thuc_Hien, Vai_Tro_Thuc_Hien) VALUES (:id, 'open', 'da_huy', 'Khách tự hủy yêu cầu', :u, 'customer')")
               ->execute([':id' => $id, ':u' => $uid]);
            $flash = 'Đã hủy yêu cầu đặt phòng.';
        } else {
            $flashErr = 'Không thể hủy yêu cầu này (đã được xử lý hoặc không thuộc tài khoản của bạn).';
        }
    }
}

$stmt = $db->prepare("
    SELECT y.*, COALESCE(lp.Ten_Loai_Phong, 'Tư vấn lưu trú theo yêu cầu') AS Ten_Loai_Phong, k.Ten_Khach_San, tt.Ten_Tinh_Thanh
    FROM YEU_CAU_DAT_PHONG y
    LEFT JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = y.Ma_Loai_Phong
    JOIN KHACHSAN k ON k.Ma_Khach_San = y.Ma_Khach_San
    JOIN TINH_THANH tt ON tt.Ma_Tinh_Thanh = k.Ma_Tinh_Thanh
    WHERE y.Ma_Nguoi_Dung = :u
    ORDER BY y.Ngay_Tao DESC
    LIMIT 100
");
$stmt->execute([':u' => $uid]);
$rows = $stmt->fetchAll();
$serviceByReq=[]; if($rows){$ids=implode(',',array_map('intval',array_column($rows,'Ma_Yeu_Cau')));$q=$db->query("SELECT ycd.Ma_Yeu_Cau,dv.Ten_Dich_Vu,ycd.Trang_Thai FROM YEU_CAU_DAT_PHONG_DICHVU ycd JOIN DICHVU dv ON dv.Ma_Dich_Vu=ycd.Ma_Dich_Vu WHERE ycd.Ma_Yeu_Cau IN ($ids)");foreach($q as $sv)$serviceByReq[(int)$sv['Ma_Yeu_Cau']][]=$sv;}
$meta = brStatusMeta();
$filterSt = (string)($_GET['status'] ?? '');
$countsByGroup = ['all' => count($rows), 'open' => 0, 'da_xac_nhan' => 0, 'closed' => 0];
foreach ($rows as $rowItem) {
    if (in_array($rowItem['Trang_Thai'], brOpenStatuses(), true)) $countsByGroup['open']++;
    elseif ($rowItem['Trang_Thai'] === 'da_xac_nhan') $countsByGroup['da_xac_nhan']++;
    else $countsByGroup['closed']++;
}
$filteredRows = array_values(array_filter($rows, static function ($r) use ($filterSt) {
    if ($filterSt === 'open') return in_array($r['Trang_Thai'], brOpenStatuses(), true);
    if ($filterSt === 'da_xac_nhan') return $r['Trang_Thai'] === 'da_xac_nhan';
    if ($filterSt === 'closed') return in_array($r['Trang_Thai'], ['tu_choi', 'da_huy'], true);
    return true;
}));

$pageTitle = 'Yêu cầu đặt phòng của tôi – ' . SITE_NAME;
include 'includes/header.php';
include 'includes/navbar.php';
?>
<div class="user-page">
<div class="container">
<div class="user-layout">
<?php include 'includes/user-sidebar.php'; ?>
<main class="user-content">
    <div class="user-page-header">
        <h1><i class="fa-solid fa-paper-plane"></i> Yêu cầu đặt phòng của tôi</h1>
        <p>Theo dõi trạng thái các yêu cầu đặt phòng bạn đã gửi. Yêu cầu sẽ được xác nhận trực tiếp trước khi hoàn tất đặt phòng.</p>
    </div>
    <?php if ($flash): ?><div class="auth-alert auth-alert--success" style="margin-bottom:14px"><i class="fa-solid fa-circle-check"></i> <?= e($flash) ?></div><?php endif; ?>
    <?php if ($flashErr): ?><div class="auth-alert auth-alert--error" style="margin-bottom:14px"><i class="fa-solid fa-circle-exclamation"></i> <?= e($flashErr) ?></div><?php endif; ?>
    <?php if (!$rows): ?>
    <div class="user-empty">
        <i class="fa-solid fa-paper-plane"></i>
        <p>Bạn chưa gửi yêu cầu đặt phòng nào.</p>
        <a href="<?= BASE_URL ?>khach-san.php" class="btn btn-primary">Khám phá khách sạn</a>
    </div>
    <?php else: ?>
    <div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:14px">
        <?php foreach (['' => 'Tất cả (' . $countsByGroup['all'] . ')', 'open' => 'Đang chờ xử lý (' . $countsByGroup['open'] . ')', 'da_xac_nhan' => 'Đã xác nhận (' . $countsByGroup['da_xac_nhan'] . ')', 'closed' => 'Đã hủy / Từ chối (' . $countsByGroup['closed'] . ')'] as $fk => $fl):
            $isAct = ($filterSt === $fk); ?>
        <a href="<?= BASE_URL ?>yeu-cau-cua-toi.php<?= $fk !== '' ? '?status=' . urlencode($fk) : '' ?>"
           style="padding:7px 14px;border-radius:999px;font-size:13px;font-weight:700;text-decoration:none;border:1px solid <?= $isAct ? '#0284c7' : '#cbd5e1' ?>;background:<?= $isAct ? '#0284c7' : '#fff' ?>;color:<?= $isAct ? '#fff' : '#334155' ?>"><?= e($fl) ?></a>
        <?php endforeach; ?>
    </div>
    <?php if (!$filteredRows): ?>
    <div class="user-empty"><p>Không có yêu cầu nào trong nhóm trạng thái này.</p></div>
    <?php endif; ?>
    <?php
        $svcStatusMap = [
            'cho_xac_nhan' => 'Chờ xác nhận',
            'da_xac_nhan'  => 'Đã xác nhận',
            'tu_choi'      => 'Không khả dụng',
            'da_huy'       => 'Đã hủy',
        ];
        foreach ($filteredRows as $r):
        $m = $meta[$r['Trang_Thai']] ?? ['label' => 'Đang cập nhật', 'bg' => '#f1f5f9', 'fg' => '#334155'];
        $nights = max(1, (int)round((strtotime($r['Ngay_Tra']) - strtotime($r['Ngay_Nhan'])) / 86400));
        $step2Done = in_array($r['Trang_Thai'], ['dang_lien_he', 'cho_khach_san_xac_nhan', 'da_xac_nhan'], true);
        $step3Done = ($r['Trang_Thai'] === 'da_xac_nhan');
        $reqServices = $serviceByReq[(int)$r['Ma_Yeu_Cau']] ?? [];
        $reqSvcStatuses = !empty($reqServices)
            ? array_values(array_unique(array_map(
                static fn(array $sv): string => $svcStatusMap[(string)($sv['Trang_Thai'] ?? '')] ?? 'Đang cập nhật',
                $reqServices
            )))
            : [];
    ?>
    <div class="booking-request-card" style="background:#fff;border:1px solid #e2e8f0;border-radius:14px;padding:18px 20px;margin-bottom:14px;box-shadow:0 1px 6px rgba(15,23,42,.03)">
        <?php if (!empty($reqServices)): ?><div class="booking-request-services" style="margin-bottom:10px;padding:8px;background:#f0f9ff;border-radius:8px;font-size:13px"><strong>Dịch vụ đã yêu cầu:</strong> <?= e(implode(', ', array_column($reqServices, 'Ten_Dich_Vu'))) ?> · <?= e(implode(', ', $reqSvcStatuses)) ?> · Giá cần xác nhận</div><?php endif; ?>
        <div style="display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap;align-items:flex-start">
            <div>
                <div style="font-size:12.5px;color:#64748b;margin-bottom:2px">Mã tra cứu: <strong style="color:#0369a1"><?= e($r['Ma_Tra_Cuu']) ?></strong> · Gửi lúc <?= e(date('d/m/Y H:i', strtotime($r['Ngay_Tao']))) ?></div>
                <a href="<?= BASE_URL ?>chi-tiet-khach-san.php?id=<?= (int)$r['Ma_Khach_San'] ?>" style="font-size:16.5px;font-weight:800;color:#0f172a;text-decoration:none"><?= e($r['Ten_Khach_San']) ?></a>
                <span style="color:#64748b;font-size:13px"> · <?= e($r['Ten_Tinh_Thanh']) ?></span>
                <div style="color:#334155;font-size:13.5px;margin-top:6px">
                    <i class="fa-solid fa-bed" style="color:#0284c7"></i> <strong><?= e($r['Ten_Loai_Phong']) ?></strong>
                    · <i class="fa-regular fa-calendar" style="color:#0284c7"></i> <?= e(date('d/m/Y', strtotime($r['Ngay_Nhan']))) ?> → <?= e(date('d/m/Y', strtotime($r['Ngay_Tra']))) ?> (<?= $nights ?> đêm)
                    · <?= (int)$r['So_Nguoi_Lon'] ?> người lớn<?= (int)$r['So_Tre_Em'] > 0 ? ', ' . (int)$r['So_Tre_Em'] . ' trẻ em' : '' ?> · <?= (int)$r['So_Phong'] ?> phòng
                </div>
            </div>
            <span class="br-status" style="align-self:flex-start;padding:5px 12px;border-radius:999px;font-size:12.5px;font-weight:700;background:<?= $m['bg'] ?>;color:<?= $m['fg'] ?>"><?= e($m['label']) ?></span>
        </div>

        <div style="display:grid;grid-template-columns:repeat(3,1fr);gap:8px;margin-top:12px;padding-top:12px;border-top:1px solid #f1f5f9;font-size:12px;font-weight:700">
            <div style="color:#166534"><i class="fa-solid fa-circle-check"></i> 1. Đã gửi yêu cầu</div>
            <div style="color:<?= $step2Done ? '#0369a1' : '#94a3b8' ?>"><i class="fa-solid <?= $step2Done ? 'fa-circle-check' : 'fa-clock' ?>"></i> 2. Liên hệ &amp; kiểm tra phòng</div>
            <div style="color:<?= $step3Done ? '#166534' : (in_array($r['Trang_Thai'], ['tu_choi','da_huy'], true) ? '#b91c1c' : '#94a3b8') ?>">
                <i class="fa-solid <?= $step3Done ? 'fa-circle-check' : (in_array($r['Trang_Thai'], ['tu_choi','da_huy'], true) ? 'fa-circle-xmark' : 'fa-hourglass-half') ?>"></i>
                <?= $step3Done ? '3. Đã xác nhận' : ($r['Trang_Thai'] === 'tu_choi' ? '3. Không đáp ứng' : ($r['Trang_Thai'] === 'da_huy' ? '3. Đã hủy' : '3. Chờ khách sạn xác nhận')) ?>
            </div>
        </div>

        <?php if (!empty($r['Ngay_Xu_Ly'])): ?>
        <div style="margin-top:10px;font-size:12.5px;color:#475569">
            <i class="fa-regular fa-clock" style="color:#0284c7"></i> <strong>Thời điểm xử lý:</strong> <?= e(date('d/m/Y H:i', strtotime($r['Ngay_Xu_Ly']))) ?>
        </div>
        <?php endif; ?>
        <?php if (!empty($r['Ghi_Chu_Xu_Ly'])): ?>
        <div style="margin-top:8px;padding:9px 12px;background:#f8fafc;border-radius:8px;font-size:13px;color:#334155"><strong>Phản hồi:</strong> <?= e($r['Ghi_Chu_Xu_Ly']) ?></div>
        <?php endif; ?>
        <?php if ($r['Trang_Thai'] === 'da_xac_nhan'): ?>
        <div style="margin-top:8px;padding:10px 12px;background:#f0fdf4;border:1px solid #bbf7d0;border-radius:8px;font-size:13px;color:#166534;line-height:1.5">
            <?php if (!empty($r['Nguon_Xac_Nhan']) || !empty($r['Bang_Chung_Xac_Nhan'])): ?>
            <div><strong>Xác nhận từ khách sạn:</strong> <?= e((string)($r['Nguon_Xac_Nhan'] ?? '')) ?><?= !empty($r['Bang_Chung_Xac_Nhan']) ? ' · Mã xác nhận: ' . e($r['Bang_Chung_Xac_Nhan']) : '' ?></div>
            <?php endif; ?>
            <div style="margin-top:4px;font-size:12.5px;color:#15803d"><i class="fa-solid fa-circle-info"></i> Lưu ý: Đây là <strong>yêu cầu đã được xác nhận</strong>, chưa phải đặt phòng được đảm bảo hoặc đã thanh toán.</div>
        </div>
        <?php endif; ?>
        <?php if (in_array($r['Trang_Thai'], ['tu_choi', 'da_huy'], true)): ?>
        <div style="margin-top:12px;display:flex;gap:8px;flex-wrap:wrap">
            <a href="<?= BASE_URL ?>khach-san.php" class="btn btn-primary btn-sm" style="text-decoration:none"><i class="fa-solid fa-magnifying-glass"></i> Tìm khách sạn khác</a>
            <a href="<?= BASE_URL ?>chi-tiet-khach-san.php?id=<?= (int)$r['Ma_Khach_San'] ?>" class="btn btn-outline btn-sm" style="text-decoration:none"><i class="fa-solid fa-rotate-right"></i> Gửi yêu cầu mới</a>
        </div>
        <?php endif; ?>

        <?php if (in_array($r['Trang_Thai'], brOpenStatuses(), true)): ?>
        <form method="POST" action="<?= BASE_URL ?>yeu-cau-cua-toi.php" style="margin-top:12px" data-confirm-submit="Hủy yêu cầu đặt phòng này?">
            <input type="hidden" name="csrf_token" value="<?= e(generateCsrfToken()) ?>">
            <input type="hidden" name="action" value="cancel">
            <input type="hidden" name="id" value="<?= (int)$r['Ma_Yeu_Cau'] ?>">
            <button type="submit" class="btn btn-outline btn-sm" style="border-color:#ef4444;color:#dc2626"><i class="fa-solid fa-xmark"></i> Hủy yêu cầu</button>
        </form>
        <?php endif; ?>
    </div>
    <?php endforeach; endif; ?>
</main>
</div>
</div>
</div>
<?php include 'includes/footer.php'; ?>

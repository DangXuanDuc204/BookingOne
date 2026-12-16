<?php
/**
 * admin/khach-hang/index.php
 * Quản lý & Tra cứu Khách hàng (CRM / CSKH) cho Nhân viên Hệ thống & Admin Tổng.
 * - Nhân viên Hệ thống: tra cứu hồ sơ, hạng thành viên, điểm thưởng, lịch sử đơn & chi tiêu phục vụ CSKH.
 * - Admin Tổng: toàn quyền xem + liên kết nhanh sang Phân quyền/Khóa tài khoản & Cấu hình Hạng thành viên.
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/loyalty-functions.php';

requireOperatorOrAdmin();

$db         = (new Database())->getConnection();
$actorRole  = currentUserRole();
$isAdminTop = ($actorRole === 'admin');

// ── Bộ lọc & sắp xếp ────────────────────────────────────────────────────────
$searchQ   = trim((string)($_GET['q'] ?? ''));
$tierF     = strtolower(trim((string)($_GET['tier'] ?? '')));
$statusF   = strtolower(trim((string)($_GET['status'] ?? '')));
$sortF     = strtolower(trim((string)($_GET['sort'] ?? 'spend_desc')));
$page      = max(1, (int)($_GET['page'] ?? 1));
$perPage   = 15;
$viewId    = max(0, (int)($_GET['view_id'] ?? 0));

$allowedTiers = ['bronze', 'silver', 'gold', 'platinum'];
if (!in_array($tierF, $allowedTiers, true)) $tierF = '';
if (!in_array($statusF, ['active', 'locked'], true)) $statusF = '';
if (!in_array($sortF, ['newest', 'spend_desc', 'points_desc', 'bookings_desc'], true)) $sortF = 'spend_desc';

// ── KPI tổng quan khách hàng ────────────────────────────────────────────────
$kpi = $db->query("
    SELECT
        COUNT(*) AS total_customers,
        SUM(CASE WHEN Trang_Thai = 'active' THEN 1 ELSE 0 END) AS active_customers,
        SUM(CASE WHEN Trang_Thai <> 'active' THEN 1 ELSE 0 END) AS locked_customers,
        SUM(CASE WHEN LOWER(COALESCE(Cap_Thanh_Vien, 'bronze')) IN ('silver','gold','platinum') THEN 1 ELSE 0 END) AS loyal_customers,
        SUM(COALESCE(Diem_Tich_Luy, 0)) AS total_points
    FROM NGUOIDUNG
    WHERE Vai_Tro = 'customer'
")->fetch(PDO::FETCH_ASSOC) ?: [];

$kpiBooking = $db->query("
    SELECT
        COUNT(DISTINCT dp.Ma_Nguoi_Dung) AS customers_with_booking,
        COALESCE(SUM(CASE WHEN dp.Trang_Thai_Dat_Phong NOT IN ('da_huy','khong_den') AND dp.Trang_Thai_Thanh_Toan = 'da_thanh_toan' THEN dp.Tong_Tien ELSE 0 END), 0) AS total_spend
    FROM DATPHONG dp
    JOIN NGUOIDUNG nd ON nd.Ma_Nguoi_Dung = dp.Ma_Nguoi_Dung AND nd.Vai_Tro = 'customer'
")->fetch(PDO::FETCH_ASSOC) ?: [];

// ── Điều kiện lọc danh sách ─────────────────────────────────────────────────
$where  = ["nd.Vai_Tro = 'customer'"];
$params = [];
if ($searchQ !== '') {
    $where[] = "(nd.Ho_Ten LIKE :q OR nd.Email LIKE :q OR nd.So_Dien_Thoai LIKE :q OR CAST(nd.Ma_Nguoi_Dung AS CHAR) = :q_exact)";
    $params[':q']       = '%' . $searchQ . '%';
    $params[':q_exact'] = $searchQ;
}
if ($tierF !== '') {
    $where[] = "LOWER(COALESCE(nd.Cap_Thanh_Vien, 'bronze')) = :tier";
    $params[':tier'] = $tierF;
}
if ($statusF === 'active') {
    $where[] = "nd.Trang_Thai = 'active'";
} elseif ($statusF === 'locked') {
    $where[] = "nd.Trang_Thai <> 'active'";
}
$whereSql = implode(' AND ', $where);

$stCount = $db->prepare("SELECT COUNT(*) FROM NGUOIDUNG nd WHERE $whereSql");
$stCount->execute($params);
$totalRows  = (int)$stCount->fetchColumn();
$totalPages = max(1, (int)ceil($totalRows / $perPage));
if ($page > $totalPages) $page = $totalPages;
$offset = ($page - 1) * $perPage;

$orderSql = match ($sortF) {
    'newest'        => 'nd.Ngay_Tao DESC, nd.Ma_Nguoi_Dung DESC',
    'points_desc'   => 'COALESCE(nd.Diem_Tich_Luy, 0) DESC, Tong_Chi_Tieu DESC, nd.Ma_Nguoi_Dung DESC',
    'bookings_desc' => 'Tong_So_Don DESC, Tong_Chi_Tieu DESC, nd.Ma_Nguoi_Dung DESC',
    default         => 'Tong_Chi_Tieu DESC, So_Don_Thanh_Cong DESC, COALESCE(nd.Diem_Tich_Luy, 0) DESC, nd.Ma_Nguoi_Dung DESC',
};

$sqlList = "
    SELECT
        nd.Ma_Nguoi_Dung, nd.Ho_Ten, nd.Email, nd.So_Dien_Thoai, nd.Dia_Chi,
        nd.Trang_Thai, nd.Diem_Tich_Luy, nd.Cap_Thanh_Vien, nd.Ngay_Tao, nd.Lan_Dang_Nhap_Cuoi,
        COALESCE(bk.Tong_So_Don, 0) AS Tong_So_Don,
        COALESCE(bk.So_Don_Thanh_Cong, 0) AS So_Don_Thanh_Cong,
        COALESCE(bk.Tong_Chi_Tieu, 0) AS Tong_Chi_Tieu,
        bk.Lan_Dat_Cuoi
    FROM NGUOIDUNG nd
    LEFT JOIN (
        SELECT
            Ma_Nguoi_Dung,
            COUNT(*) AS Tong_So_Don,
            SUM(CASE WHEN Trang_Thai_Dat_Phong IN ('da_xac_nhan','da_nhan_phong','da_tra_phong') THEN 1 ELSE 0 END) AS So_Don_Thanh_Cong,
            SUM(CASE WHEN Trang_Thai_Dat_Phong NOT IN ('da_huy','khong_den') AND Trang_Thai_Thanh_Toan = 'da_thanh_toan' THEN Tong_Tien ELSE 0 END) AS Tong_Chi_Tieu,
            MAX(Ngay_Tao) AS Lan_Dat_Cuoi
        FROM DATPHONG
        WHERE Ma_Nguoi_Dung IS NOT NULL
        GROUP BY Ma_Nguoi_Dung
    ) bk ON bk.Ma_Nguoi_Dung = nd.Ma_Nguoi_Dung
    WHERE $whereSql
    ORDER BY $orderSql
    LIMIT $perPage OFFSET $offset
";
$stList = $db->prepare($sqlList);
$stList->execute($params);
$customers = $stList->fetchAll(PDO::FETCH_ASSOC);

// ── Chi tiết khách hàng cho Modal Popup nổi ─────────────────────────────────
$detailCust      = null;
$detailLoyalty   = null;
$detailBookings  = [];
$detailPointLogs = [];
if ($viewId > 0) {
    $stDet = $db->prepare("
        SELECT Ma_Nguoi_Dung, Ho_Ten, Email, So_Dien_Thoai, Ngay_Sinh, Dia_Chi,
               Trang_Thai, Diem_Tich_Luy, Cap_Thanh_Vien, Ngay_Tao, Lan_Dang_Nhap_Cuoi
        FROM NGUOIDUNG
        WHERE Ma_Nguoi_Dung = :id AND Vai_Tro = 'customer'
        LIMIT 1
    ");
    $stDet->execute([':id' => $viewId]);
    $detailCust = $stDet->fetch(PDO::FETCH_ASSOC) ?: null;

    if ($detailCust) {
        $detailLoyalty = boGetUserLoyaltySummary($db, $viewId);

        $stBk = $db->prepare("
            SELECT dp.Ma_Dat_Phong, dp.Ma_Don_Dat_Phong, dp.Ngay_Nhan_Phong, dp.Ngay_Tra_Phong,
                   dp.So_Dem, dp.Tong_Tien, dp.Trang_Thai_Dat_Phong, dp.Trang_Thai_Thanh_Toan,
                   dp.Ngay_Tao, ks.Ten_Khach_San
            FROM DATPHONG dp
            LEFT JOIN KHACHSAN ks ON ks.Ma_Khach_San = dp.Ma_Khach_San
            WHERE dp.Ma_Nguoi_Dung = :uid
            ORDER BY dp.Ma_Dat_Phong DESC
            LIMIT 8
        ");
        $stBk->execute([':uid' => $viewId]);
        $detailBookings = $stBk->fetchAll(PDO::FETCH_ASSOC);

        $stPt = $db->prepare("
            SELECT Ma_Giao_Dich_Diem, Ma_Dat_Phong, Loai_Giao_Dich, So_Diem, So_Du_Sau, Mo_Ta, Ngay_Tao
            FROM LICH_SU_DIEM_THUONG
            WHERE Ma_Nguoi_Dung = :uid
            ORDER BY Ma_Giao_Dich_Diem DESC
            LIMIT 8
        ");
        $stPt->execute([':uid' => $viewId]);
        $detailPointLogs = $stPt->fetchAll(PDO::FETCH_ASSOC);
    }
}

$bkStatusLabels = [
    'cho_xac_nhan'  => ['label' => 'Chờ xác nhận',  'cls' => 'ha-badge--amber'],
    'da_xac_nhan'   => ['label' => 'Đã xác nhận',   'cls' => 'ha-badge--blue'],
    'da_nhan_phong' => ['label' => 'Đang lưu trú',  'cls' => 'ha-badge--blue'],
    'da_tra_phong'  => ['label' => 'Đã trả phòng',  'cls' => 'ha-badge--green'],
    'da_huy'        => ['label' => 'Đã hủy',        'cls' => 'ha-badge--red'],
    'khong_den'     => ['label' => 'Không đến',     'cls' => 'ha-badge--slate'],
];

$baseQuery = array_filter([
    'q'      => $searchQ,
    'tier'   => $tierF,
    'status' => $statusF,
    'sort'   => $sortF !== 'spend_desc' ? $sortF : '',
], static fn($v) => $v !== '');

$closeModalUrl = BASE_URL . 'admin/khach-hang/' . (!empty($baseQuery) ? ('?' . http_build_query($baseQuery)) : '');

$pageTitle = 'Quản lý Khách hàng';
$admPageTitle = 'Quản lý Khách hàng';
$admBreadcrumb = 'Khách hàng';
require_once __DIR__ . '/../includes/admin-shell-top.php';
?>

<section class="ha-card" style="margin-bottom:18px">
    <div style="display:flex;align-items:flex-start;justify-content:space-between;gap:14px;flex-wrap:wrap">
        <div>
            <span class="ha-eyebrow"><i class="fa-solid fa-users"></i> CHĂM SÓC KHÁCH HÀNG &amp; CRM</span>
            <h1 style="margin:4px 0 6px;font-size:24px;font-weight:800;color:#0f172a">Quản lý &amp; Tra cứu Khách hàng</h1>
            <p style="margin:0;font-size:13.5px;color:#475569">
                Vai trò: <strong><?= $isAdminTop ? 'Admin Tổng' : 'Vận hành / CSKH' ?></strong> ·
                Tra cứu hồ sơ khách hàng, hạng thành viên, điểm thưởng, lịch sử đặt phòng và tổng chi tiêu trên toàn hệ thống.
            </p>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap">
            <?php if ($isAdminTop): ?>
            <a href="<?= BASE_URL ?>admin/cau-hinh-thanh-vien/" class="ha-btn ha-btn--primary">
                <i class="fa-solid fa-crown"></i> Cấu hình Hạng thành viên
            </a>
            <a href="<?= BASE_URL ?>admin/nguoi-dung/?role=customer" class="ha-btn ha-btn--outline">
                <i class="fa-solid fa-user-shield"></i> Phân quyền &amp; Khóa TK
            </a>
            <?php else: ?>
            <a href="<?= BASE_URL ?>admin/tin-nhan/" class="ha-btn ha-btn--primary">
                <i class="fa-solid fa-comments"></i> Tin nhắn hỗ trợ
            </a>
            <?php endif; ?>
        </div>
    </div>
</section>

<!-- 4 KPI Cards -->
<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(215px,1fr));gap:14px;margin-bottom:18px">
    <div class="ha-card" style="margin:0;padding:16px 18px">
        <div style="display:flex;align-items:center;justify-content:space-between;gap:8px">
            <span style="font-size:12.5px;font-weight:700;color:#64748b">Tổng khách hàng</span>
            <span style="width:34px;height:34px;border-radius:10px;background:#eff6ff;color:#0064d2;display:inline-flex;align-items:center;justify-content:center"><i class="fa-solid fa-users"></i></span>
        </div>
        <div style="font-size:26px;font-weight:800;color:#0f172a;margin:8px 0 4px" class="bo-tabular"><?= number_format((int)($kpi['total_customers'] ?? 0)) ?></div>
        <div style="font-size:12px;color:#64748b"><?= number_format((int)($kpi['active_customers'] ?? 0)) ?> đang hoạt động · <?= number_format((int)($kpi['locked_customers'] ?? 0)) ?> tạm khóa</div>
    </div>

    <div class="ha-card" style="margin:0;padding:16px 18px">
        <div style="display:flex;align-items:center;justify-content:space-between;gap:8px">
            <span style="font-size:12.5px;font-weight:700;color:#64748b">Thành viên Bạc trở lên</span>
            <span style="width:34px;height:34px;border-radius:10px;background:#fffbeb;color:#d97706;display:inline-flex;align-items:center;justify-content:center"><i class="fa-solid fa-crown"></i></span>
        </div>
        <div style="font-size:26px;font-weight:800;color:#0f172a;margin:8px 0 4px" class="bo-tabular"><?= number_format((int)($kpi['loyal_customers'] ?? 0)) ?></div>
        <div style="font-size:12px;color:#64748b">Tổng <?= number_format((int)($kpi['total_points'] ?? 0)) ?> điểm khả dụng toàn sàn</div>
    </div>

    <div class="ha-card" style="margin:0;padding:16px 18px">
        <div style="display:flex;align-items:center;justify-content:space-between;gap:8px">
            <span style="font-size:12.5px;font-weight:700;color:#64748b">Khách đã đặt phòng</span>
            <span style="width:34px;height:34px;border-radius:10px;background:#ecfdf5;color:#059669;display:inline-flex;align-items:center;justify-content:center"><i class="fa-solid fa-calendar-check"></i></span>
        </div>
        <div style="font-size:26px;font-weight:800;color:#0f172a;margin:8px 0 4px" class="bo-tabular"><?= number_format((int)($kpiBooking['customers_with_booking'] ?? 0)) ?></div>
        <div style="font-size:12px;color:#64748b">Khách phát sinh ít nhất 1 đơn đặt phòng</div>
    </div>

    <div class="ha-card" style="margin:0;padding:16px 18px">
        <div style="display:flex;align-items:center;justify-content:space-between;gap:8px">
            <span style="font-size:12.5px;font-weight:700;color:#64748b">Tổng chi tiêu đã thu</span>
            <span style="width:34px;height:34px;border-radius:10px;background:#f5f3ff;color:#7c3aed;display:inline-flex;align-items:center;justify-content:center"><i class="fa-solid fa-wallet"></i></span>
        </div>
        <div style="font-size:21px;font-weight:800;color:#059669;margin:10px 0 4px" class="bo-tabular"><?= formatPrice((float)($kpiBooking['total_spend'] ?? 0), 'VND') ?></div>
        <div style="font-size:12px;color:#64748b">Tính trên các đơn hợp lệ đã thanh toán</div>
    </div>
</div>

<!-- Bộ lọc tìm kiếm -->
<section class="ha-card" style="margin-bottom:18px;padding:16px 18px">
    <form method="GET" action="<?= BASE_URL ?>admin/khach-hang/" style="display:grid;grid-template-columns:2fr 1fr 1fr 1fr auto;gap:12px;align-items:end">
        <div>
            <label for="custSearchQ" style="display:block;font-size:12px;font-weight:700;color:#475569;margin-bottom:5px">Tìm khách hàng</label>
            <input type="text" id="custSearchQ" name="q" value="<?= e($searchQ) ?>" placeholder="Tên, email, số điện thoại hoặc ID..."
                   style="width:100%;height:38px;padding:0 12px;border:1px solid #cbd5e1;border-radius:9px;font-size:13.5px;background:#fff">
        </div>
        <div>
            <label for="custTier" style="display:block;font-size:12px;font-weight:700;color:#475569;margin-bottom:5px">Hạng thành viên</label>
            <select id="custTier" name="tier" style="width:100%;height:38px;padding:0 10px;border:1px solid #cbd5e1;border-radius:9px;font-size:13.5px;background:#fff">
                <option value="">Tất cả hạng</option>
                <option value="bronze" <?= $tierF === 'bronze' ? 'selected' : '' ?>>Thành viên Đồng</option>
                <option value="silver" <?= $tierF === 'silver' ? 'selected' : '' ?>>Thành viên Bạc</option>
                <option value="gold" <?= $tierF === 'gold' ? 'selected' : '' ?>>Thành viên Vàng</option>
                <option value="platinum" <?= $tierF === 'platinum' ? 'selected' : '' ?>>Thành viên Bạch Kim</option>
            </select>
        </div>
        <div>
            <label for="custStatus" style="display:block;font-size:12px;font-weight:700;color:#475569;margin-bottom:5px">Trạng thái</label>
            <select id="custStatus" name="status" style="width:100%;height:38px;padding:0 10px;border:1px solid #cbd5e1;border-radius:9px;font-size:13.5px;background:#fff">
                <option value="">Tất cả</option>
                <option value="active" <?= $statusF === 'active' ? 'selected' : '' ?>>Hoạt động</option>
                <option value="locked" <?= $statusF === 'locked' ? 'selected' : '' ?>>Tạm khóa</option>
            </select>
        </div>
        <div>
            <label for="custSort" style="display:block;font-size:12px;font-weight:700;color:#475569;margin-bottom:5px">Sắp xếp</label>
            <select id="custSort" name="sort" style="width:100%;height:38px;padding:0 10px;border:1px solid #cbd5e1;border-radius:9px;font-size:13.5px;background:#fff">
                <option value="spend_desc" <?= $sortF === 'spend_desc' ? 'selected' : '' ?>>Chi tiêu cao nhất</option>
                <option value="points_desc" <?= $sortF === 'points_desc' ? 'selected' : '' ?>>Điểm thưởng cao nhất</option>
                <option value="bookings_desc" <?= $sortF === 'bookings_desc' ? 'selected' : '' ?>>Nhiều đơn nhất</option>
                <option value="newest" <?= $sortF === 'newest' ? 'selected' : '' ?>>Mới đăng ký</option>
            </select>
        </div>
        <div style="display:flex;gap:8px">
            <button type="submit" class="ha-btn ha-btn--primary" style="height:38px"><i class="fa-solid fa-magnifying-glass"></i> Lọc</button>
            <?php if (!empty($baseQuery)): ?>
            <a href="<?= BASE_URL ?>admin/khach-hang/" class="ha-btn ha-btn--soft" style="height:38px">Đặt lại</a>
            <?php endif; ?>
        </div>
    </form>
</section>

<!-- Bảng danh sách khách hàng -->
<section class="ha-card">
    <div class="ha-card-head">
        <div>
            <h2 class="ha-card-title">Danh sách Khách hàng (<?= number_format($totalRows) ?>)</h2>
            <p class="ha-card-sub">Theo dõi hồ sơ liên hệ, hạng thành viên, điểm thưởng và mức độ gắn bó của từng khách hàng.</p>
        </div>
        <span class="ha-badge ha-badge--blue">Trang <?= $page ?> / <?= $totalPages ?></span>
    </div>

    <div class="ha-table-wrap">
        <table class="adm-table adm-table--dense">
            <thead>
                <tr>
                    <th style="min-width:240px">Khách hàng</th>
                    <th style="min-width:155px">Hạng &amp; Điểm</th>
                    <th style="min-width:125px">Đơn đặt phòng</th>
                    <th style="min-width:145px;text-align:right">Tổng chi tiêu</th>
                    <th style="min-width:130px">Trạng thái</th>
                    <th style="min-width:120px;text-align:right">Thao tác</th>
                </tr>
            </thead>
            <tbody>
            <?php if (empty($customers)): ?>
                <tr>
                    <td colspan="6" style="text-align:center;padding:34px 16px;color:#64748b">
                        <i class="fa-regular fa-face-meh" style="font-size:24px;display:block;margin-bottom:8px;color:#94a3b8"></i>
                        Không tìm thấy khách hàng nào khớp bộ lọc hiện tại.
                    </td>
                </tr>
            <?php else: foreach ($customers as $c):
                $cid      = (int)$c['Ma_Nguoi_Dung'];
                $tierCode = strtolower((string)($c['Cap_Thanh_Vien'] ?? 'bronze'));
                $tMeta    = boLoyaltyGetTierVisualMeta($tierCode);
                $initial  = mb_strtoupper(mb_substr(trim((string)($c['Ho_Ten'] ?: 'K')), 0, 1, 'UTF-8'), 'UTF-8');
                $isAct    = (($c['Trang_Thai'] ?? 'active') === 'active');
                $viewUrl  = BASE_URL . 'admin/khach-hang/?' . http_build_query(array_merge($baseQuery, ['page' => $page, 'view_id' => $cid]));
            ?>
                <tr>
                    <td>
                        <div style="display:flex;align-items:center;gap:10px">
                            <div style="width:36px;height:36px;border-radius:50%;background:linear-gradient(135deg,#0064d2,#0194f3);color:#fff;font-weight:800;font-size:14px;display:inline-flex;align-items:center;justify-content:center;flex-shrink:0">
                                <?= e($initial) ?>
                            </div>
                            <div style="min-width:0">
                                <div style="font-weight:700;color:#0f172a;font-size:13.5px"><?= e((string)$c['Ho_Ten']) ?> <span style="font-size:11.5px;color:#94a3b8;font-weight:600">#<?= $cid ?></span></div>
                                <div style="font-size:12px;color:#475569"><?= e((string)$c['Email']) ?></div>
                                <?php if (!empty($c['So_Dien_Thoai'])): ?>
                                <div style="font-size:11.5px;color:#64748b"><i class="fa-solid fa-phone fa-2xs"></i> <?= e((string)$c['So_Dien_Thoai']) ?></div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </td>
                    <td>
                        <span style="display:inline-flex;align-items:center;gap:5px;padding:3px 9px;border-radius:999px;font-size:11.5px;font-weight:800;background:<?= e($tMeta['badge_bg']) ?>;color:<?= e($tMeta['color']) ?>;border:1px solid #cbd5e1">
                            <i class="fa-solid <?= e($tMeta['icon']) ?>"></i> <?= e($tMeta['short_name']) ?>
                        </span>
                        <div style="font-size:12px;color:#334155;font-weight:700;margin-top:4px" class="bo-tabular">
                            <?= number_format((int)($c['Diem_Tich_Luy'] ?? 0)) ?> điểm
                        </div>
                    </td>
                    <td class="bo-tabular">
                        <div style="font-weight:800;color:#0f172a;font-size:13.5px"><?= (int)$c['Tong_So_Don'] ?> đơn</div>
                        <div style="font-size:11.5px;color:#059669;font-weight:600"><?= (int)$c['So_Don_Thanh_Cong'] ?> thành công</div>
                    </td>
                    <td style="text-align:right;font-weight:800;color:#0f172a;font-size:13.5px" class="bo-tabular">
                        <?= formatPrice((float)$c['Tong_Chi_Tieu'], 'VND') ?>
                    </td>
                    <td>
                        <span class="ha-badge <?= $isAct ? 'ha-badge--green' : 'ha-badge--red' ?>">
                            <?= $isAct ? 'Hoạt động' : 'Tạm khóa' ?>
                        </span>
                        <div style="font-size:11.5px;color:#64748b;margin-top:4px">
                            <?= !empty($c['Ngay_Tao']) ? date('d/m/Y', strtotime((string)$c['Ngay_Tao'])) : '—' ?>
                        </div>
                    </td>
                    <td style="text-align:right">
                        <a href="<?= e($viewUrl) ?>" class="ha-btn ha-btn--sm ha-btn--primary">
                            <i class="fa-solid fa-eye"></i> Chi tiết
                        </a>
                    </td>
                </tr>
            <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>

    <?php if ($totalPages > 1): ?>
    <div style="margin-top:14px;display:flex;justify-content:flex-end;gap:6px;flex-wrap:wrap">
        <?php for ($p = 1; $p <= $totalPages; $p++):
            $pUrl = BASE_URL . 'admin/khach-hang/?' . http_build_query(array_merge($baseQuery, ['page' => $p]));
        ?>
        <a href="<?= e($pUrl) ?>" class="ha-btn ha-btn--sm <?= $p === $page ? 'ha-btn--primary' : 'ha-btn--soft' ?>"><?= $p ?></a>
        <?php endfor; ?>
    </div>
    <?php endif; ?>
</section>

<?php if ($detailCust && $detailLoyalty): ?>
<!-- Floating Modal Popup: Hồ sơ chi tiết Khách hàng (CRM) -->
<div class="ha-bk-modal-backdrop is-open" id="admCustDetailModal" role="dialog" aria-modal="true" aria-labelledby="admCustModalTitle" data-close-url="<?= e($closeModalUrl) ?>">
    <div class="ha-bk-modal-dialog" style="max-width:860px;width:94vw;max-height:90vh;overflow-y:auto">
        <div style="display:flex;align-items:flex-start;justify-content:space-between;gap:12px;padding-bottom:14px;border-bottom:1px solid #e2e8f0">
            <div>
                <div style="font-size:11.5px;font-weight:800;text-transform:uppercase;letter-spacing:.05em;color:#0284c7">Hồ sơ Khách hàng #<?= (int)$detailCust['Ma_Nguoi_Dung'] ?></div>
                <h2 id="admCustModalTitle" style="margin:3px 0 0;font-size:20px;font-weight:800;color:#0f172a"><?= e((string)$detailCust['Ho_Ten']) ?></h2>
                <div style="font-size:13px;color:#475569;margin-top:3px">
                    <?= e((string)$detailCust['Email']) ?>
                    <?php if (!empty($detailCust['So_Dien_Thoai'])): ?> · <?= e((string)$detailCust['So_Dien_Thoai']) ?><?php endif; ?>
                </div>
            </div>
            <a href="<?= e($closeModalUrl) ?>" class="ha-btn ha-btn--sm ha-btn--soft" id="admCustModalCloseBtn">
                <i class="fa-solid fa-xmark"></i> Đóng
            </a>
        </div>

        <!-- 2 cột tóm tắt: Hồ sơ & Hạng thành viên -->
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:14px;margin-top:16px">
            <div style="padding:14px 16px;border-radius:12px;background:#f8fafc;border:1px solid #e2e8f0">
                <div style="font-size:12px;font-weight:800;color:#475569;text-transform:uppercase;margin-bottom:8px">Thông tin liên hệ</div>
                <div style="font-size:13px;color:#1e293b;display:grid;gap:6px">
                    <div><strong>Trạng thái:</strong> <?= ($detailCust['Trang_Thai'] === 'active') ? '<span style="color:#059669;font-weight:700">Hoạt động</span>' : '<span style="color:#dc2626;font-weight:700">Tạm khóa</span>' ?></div>
                    <div><strong>Điện thoại:</strong> <?= e((string)($detailCust['So_Dien_Thoai'] ?: 'Chưa cập nhật')) ?></div>
                    <div><strong>Địa chỉ:</strong> <?= e((string)($detailCust['Dia_Chi'] ?: 'Chưa cập nhật')) ?></div>
                    <div><strong>Ngày đăng ký:</strong> <?= !empty($detailCust['Ngay_Tao']) ? date('d/m/Y H:i', strtotime((string)$detailCust['Ngay_Tao'])) : '—' ?></div>
                </div>
            </div>

            <div style="padding:14px 16px;border-radius:12px;background:linear-gradient(135deg,#f8fbff,#eef6ff);border:1px solid #bae6fd">
                <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;margin-bottom:8px">
                    <span style="font-size:12px;font-weight:800;color:#0284c7;text-transform:uppercase">Hạng &amp; Điểm thưởng</span>
                    <span style="font-size:12px;font-weight:800;padding:2px 10px;border-radius:999px;background:<?= e((string)$detailLoyalty['tier_badge_bg']) ?>;color:<?= e((string)$detailLoyalty['tier_color']) ?>;border:1px solid #cbd5e1">
                        <i class="fa-solid <?= e((string)$detailLoyalty['tier_icon']) ?>"></i> <?= e((string)$detailLoyalty['tier_name']) ?>
                    </span>
                </div>
                <div style="font-size:22px;font-weight:800;color:#0f172a" class="bo-tabular">
                    <?= number_format((int)$detailLoyalty['available_points']) ?> <span style="font-size:13px;font-weight:600;color:#475569">điểm khả dụng (≈ <?= formatPrice((int)$detailLoyalty['available_points'] * 100, 'VND') ?>)</span>
                </div>
                <div style="font-size:12.5px;color:#475569;margin-top:6px;display:flex;gap:12px;flex-wrap:wrap">
                    <span>Đã tích: <strong style="color:#16a34a">+<?= number_format((int)$detailLoyalty['earned_points']) ?></strong></span>
                    <span>Đã đổi: <strong style="color:#ea580c">-<?= number_format((int)$detailLoyalty['redeemed_points']) ?></strong></span>
                </div>
            </div>
        </div>

        <!-- Lịch sử đơn đặt phòng gần đây -->
        <div style="margin-top:16px">
            <div style="font-size:13.5px;font-weight:800;color:#0f172a;margin-bottom:8px">
                <i class="fa-solid fa-calendar-check" style="color:#0064d2"></i> Lịch sử đặt phòng gần đây (<?= count($detailBookings) ?>)
            </div>
            <?php if (empty($detailBookings)): ?>
            <div style="padding:14px;border-radius:10px;background:#f8fafc;border:1px dashed #cbd5e1;font-size:13px;color:#64748b">Khách hàng này chưa phát sinh đơn đặt phòng nào.</div>
            <?php else: ?>
            <div class="ha-table-wrap" style="border:1px solid #e2e8f0;border-radius:10px">
                <table class="adm-table adm-table--dense" style="font-size:12.5px">
                    <thead>
                        <tr>
                            <th>Mã đơn</th>
                            <th>Khách sạn</th>
                            <th>Lưu trú</th>
                            <th>Trạng thái</th>
                            <th style="text-align:right">Tổng tiền</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($detailBookings as $bk):
                        $stMeta = $bkStatusLabels[(string)$bk['Trang_Thai_Dat_Phong']] ?? ['label' => (string)$bk['Trang_Thai_Dat_Phong'], 'cls' => 'ha-badge--slate'];
                    ?>
                        <tr>
                            <td><strong><?= e((string)($bk['Ma_Don_Dat_Phong'] ?: ('#' . $bk['Ma_Dat_Phong']))) ?></strong></td>
                            <td><?= e((string)($bk['Ten_Khach_San'] ?: '—')) ?></td>
                            <td><?= date('d/m/Y', strtotime((string)$bk['Ngay_Nhan_Phong'])) ?> → <?= date('d/m/Y', strtotime((string)$bk['Ngay_Tra_Phong'])) ?> (<?= (int)$bk['So_Dem'] ?>đ)</td>
                            <td><span class="ha-badge <?= e($stMeta['cls']) ?>"><?= e($stMeta['label']) ?></span></td>
                            <td style="text-align:right;font-weight:700" class="bo-tabular"><?= formatPrice((float)$bk['Tong_Tien'], 'VND') ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>

        <!-- Lịch sử điểm thưởng gần đây -->
        <div style="margin-top:16px">
            <div style="font-size:13.5px;font-weight:800;color:#0f172a;margin-bottom:8px">
                <i class="fa-solid fa-star" style="color:#d97706"></i> Lịch sử điểm thưởng gần đây (<?= count($detailPointLogs) ?>)
            </div>
            <?php if (empty($detailPointLogs)): ?>
            <div style="padding:14px;border-radius:10px;background:#f8fafc;border:1px dashed #cbd5e1;font-size:13px;color:#64748b">Chưa có giao dịch điểm thưởng.</div>
            <?php else: ?>
            <div class="ha-table-wrap" style="border:1px solid #e2e8f0;border-radius:10px">
                <table class="adm-table adm-table--dense" style="font-size:12.5px">
                    <thead>
                        <tr>
                            <th>Thời gian</th>
                            <th>Mô tả</th>
                            <th style="text-align:right">Biến động</th>
                            <th style="text-align:right">Số dư sau</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($detailPointLogs as $pl):
                        $ptsDelta = (int)$pl['So_Diem'];
                    ?>
                        <tr>
                            <td><?= !empty($pl['Ngay_Tao']) ? date('d/m/Y H:i', strtotime((string)$pl['Ngay_Tao'])) : '—' ?></td>
                            <td><?= e((string)($pl['Mo_Ta'] ?: $pl['Loai_Giao_Dich'])) ?></td>
                            <td style="text-align:right;font-weight:800;color:<?= $ptsDelta >= 0 ? '#16a34a' : '#dc2626' ?>" class="bo-tabular"><?= $ptsDelta >= 0 ? ('+' . number_format($ptsDelta)) : number_format($ptsDelta) ?></td>
                            <td style="text-align:right;font-weight:700" class="bo-tabular"><?= number_format((int)$pl['So_Du_Sau']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>

        <!-- Hành động nhanh theo đúng phân quyền -->
        <div style="margin-top:16px;padding-top:14px;border-top:1px solid #e2e8f0;display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap">
            <span style="font-size:12px;color:#64748b">
                <?= $isAdminTop ? 'Admin Tổng có toàn quyền quản lý tài khoản và cấu hình hạng thành viên.' : 'Chế độ Vận hành/CSKH chỉ tra cứu thông tin hỗ trợ — không thay đổi phân quyền hệ thống.' ?>
            </span>
            <div style="display:flex;gap:8px;flex-wrap:wrap">
                <?php if ($isAdminTop): ?>
                <a href="<?= BASE_URL ?>admin/nguoi-dung/?edit_id=<?= (int)$detailCust['Ma_Nguoi_Dung'] ?>" class="ha-btn ha-btn--sm ha-btn--primary">
                    <i class="fa-solid fa-user-pen"></i> Chỉnh sửa / Khóa TK
                </a>
                <?php else: ?>
                <a href="<?= BASE_URL ?>admin/tin-nhan/" class="ha-btn ha-btn--sm ha-btn--primary">
                    <i class="fa-solid fa-comments"></i> Mở hộp thư hỗ trợ
                </a>
                <?php endif; ?>
                <a href="<?= e($closeModalUrl) ?>" class="ha-btn ha-btn--sm ha-btn--soft">Đóng</a>
            </div>
        </div>
    </div>
</div>
<script nonce="<?= htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') ?>">
(function () {
    var modal = document.getElementById('admCustDetailModal');
    if (!modal) return;
    var closeUrl = modal.getAttribute('data-close-url') || '';
    document.body.style.overflow = 'hidden';
    modal.addEventListener('click', function (e) {
        if (e.target === modal && closeUrl) window.location.href = closeUrl;
    });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && closeUrl) window.location.href = closeUrl;
    });
})();
</script>
<?php endif; ?>

<?php require_once __DIR__ . '/../includes/admin-shell-bottom.php'; ?>

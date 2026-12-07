<?php
/**
 * admin/khach-san/kiem-ke-du-lieu.php
 * [BC159] Admin v2 upgrade — Kiểm kê & Phân loại Dữ liệu Khách sạn, Loại phòng, Giá bán, Tồn phòng & Điều kiện thương mại.
 * Phục vụ cả Nhân viên vận hành (operator) và Quản trị viên Tổng (admin) với phân quyền nút thao tác chuẩn RBAC
 * (không render liên kết admin/khach-san/ gây lỗi 403 đối với vai trò Operator).
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/hotel-management-functions.php';

requireOperatorOrAdmin();

$db             = (new Database())->getConnection();
$userRole       = currentUserRole();
$canManageRooms = function_exists('canManageInventory') && canManageInventory();

$rawGroup    = is_string($_GET['group'] ?? null) ? trim((string)$_GET['group']) : 'all';
$validGroups = ['all', 'missing_rooms', 'missing_price', 'missing_stock', 'missing_partner', 'ready_direct'];
$groupFilter = in_array($rawGroup, $validGroups, true) ? $rawGroup : 'all';
$searchQ     = is_string($_GET['q'] ?? null) ? trim((string)$_GET['q']) : '';

$sql = "
    SELECT k.Ma_Khach_San, k.Ten_Khach_San, k.Trang_Thai, k.So_Sao, k.Website_Nguon, k.Ma_Doi_Tac,
           tt.Ten_Tinh_Thanh,
           dt.Ten_Doi_Tac, dt.Trang_Thai_Xac_Minh AS DT_Xac_Minh,
           COALESCE(dt.Duoc_Phep_Nhan_Booking, 0) AS DT_Allow_Book,
           dt.Chinh_Sach_Thanh_Toan,
           (SELECT COUNT(*) FROM LOAI_PHONG lp WHERE lp.Ma_Khach_San = k.Ma_Khach_San AND lp.Trang_Thai = 'active') AS Active_Rooms,
           (SELECT COUNT(*) FROM LOAI_PHONG lp WHERE lp.Ma_Khach_San = k.Ma_Khach_San AND lp.Trang_Thai = 'pending') AS Pending_Rooms,
           (SELECT COUNT(*) FROM LOAI_PHONG lp WHERE lp.Ma_Khach_San = k.Ma_Khach_San AND lp.Trang_Thai = 'active' AND COALESCE(lp.So_Nguoi_Lon_Toi_Da, 0) >= 1) AS Valid_Cap_Rooms,
           (SELECT COUNT(DISTINCT gp.Ma_Loai_Phong)
            FROM GIA_PHONG gp JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = gp.Ma_Loai_Phong
            WHERE lp.Ma_Khach_San = k.Ma_Khach_San AND lp.Trang_Thai = 'active' AND gp.Trang_Thai = 'active'
              AND COALESCE(gp.Nguon_Cap_Nhat, 'legacy_seed') != 'legacy_seed') AS Verified_Price_Rooms,
           (SELECT COUNT(DISTINCT pt.Ma_Loai_Phong)
            FROM PHONG_TON pt JOIN LOAI_PHONG lp ON lp.Ma_Loai_Phong = pt.Ma_Loai_Phong
            WHERE lp.Ma_Khach_San = k.Ma_Khach_San AND lp.Trang_Thai = 'active'
              AND pt.Ngay_Luu_Tru >= CURDATE() AND pt.So_Phong_Con_Trong > 0 AND COALESCE(pt.Dung_Ban, 0) = 0
              AND COALESCE(pt.Nguon_Cap_Nhat, 'legacy_seed') != 'legacy_seed') AS Verified_Stock_Rooms
    FROM KHACHSAN k
    JOIN TINH_THANH tt ON tt.Ma_Tinh_Thanh = k.Ma_Tinh_Thanh
    LEFT JOIN DOITAC dt ON dt.Ma_Doi_Tac = k.Ma_Doi_Tac
    WHERE COALESCE(k.An_Danh_Muc_Chinh, 0) = 0
      AND k.Trang_Thai IN ('active', 'reference')
    ORDER BY FIELD(k.Trang_Thai, 'active', 'reference'), k.So_Sao DESC, k.Ma_Khach_San ASC
";
$allPublicHotels = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);

$hiddenBreakdown = $db->query("
    SELECT
        COUNT(*) AS total_hidden,
        COALESCE(SUM(Trang_Thai = 'active'), 0) AS hidden_demo_active,
        COALESCE(SUM(Trang_Thai = 'reference'), 0) AS hidden_ref_missing
    FROM KHACHSAN
    WHERE COALESCE(An_Danh_Muc_Chinh, 0) = 1
")->fetch(PDO::FETCH_ASSOC) ?: ['total_hidden' => 0, 'hidden_demo_active' => 0, 'hidden_ref_missing' => 0];

$counts = [
    'all'             => count($allPublicHotels),
    'missing_rooms'   => 0,
    'missing_price'   => 0,
    'missing_stock'   => 0,
    'missing_partner' => 0,
    'ready_direct'    => 0,
];

$classifiedRows = [];
foreach ($allPublicHotels as $h) {
    $activeRooms = (int)$h['Active_Rooms'];
    $priceRooms  = (int)$h['Verified_Price_Rooms'];
    $stockRooms  = (int)$h['Verified_Stock_Rooms'];
    $partnerOk   = (($h['DT_Xac_Minh'] ?? '') === 'da_xac_minh' && (int)$h['DT_Allow_Book'] === 1);
    $isDirectOk  = ($h['Trang_Thai'] === 'active' && $partnerOk && $activeRooms > 0 && $priceRooms > 0 && $stockRooms > 0);

    $flags = [
        'missing_rooms'   => ($activeRooms === 0),
        'missing_price'   => ($activeRooms > 0 && $priceRooms === 0),
        'missing_stock'   => ($stockRooms === 0),
        'missing_partner' => (!$partnerOk),
        'ready_direct'    => $isDirectOk,
    ];
    foreach ($flags as $fk => $fv) {
        if ($fv) {
            $counts[$fk]++;
        }
    }

    if ($groupFilter !== 'all' && empty($flags[$groupFilter])) {
        continue;
    }
    if ($searchQ !== '') {
        $haystack = mb_strtolower($h['Ma_Khach_San'] . ' ' . $h['Ten_Khach_San'] . ' ' . $h['Ten_Tinh_Thanh'], 'UTF-8');
        if (mb_strpos($haystack, mb_strtolower($searchQ, 'UTF-8')) === false) {
            continue;
        }
    }

    $h['_flags']      = $flags;
    $h['_partner_ok'] = $partnerOk;
    $classifiedRows[] = $h;
}

// Pagination (20 per page) for fast clean rendering
$invPage       = max(1, is_scalar($_GET['page'] ?? null) ? (int)$_GET['page'] : 1);
$invPerPage    = 20;
$invTotalRows  = count($classifiedRows);
$invTotalPages = max(1, (int)ceil($invTotalRows / $invPerPage));
if ($invPage > $invTotalPages) {
    $invPage = $invTotalPages;
}
$pagedRows = array_slice($classifiedRows, ($invPage - 1) * $invPerPage, $invPerPage);

$officialRoomProposals = array_values(getOfficialRoomProposalsCatalog());

$groupTabs = [
    'all'             => ['label' => 'Tất cả KS công khai',             'count' => $counts['all'],             'cls' => ''],
    'ready_direct'    => ['label' => 'Đủ điều kiện đặt trực tiếp',      'count' => $counts['ready_direct'],    'cls' => ''],
    'missing_rooms'   => ['label' => 'Thiếu thông tin loại phòng',      'count' => $counts['missing_rooms'],   'cls' => $counts['missing_rooms'] > 0 ? 'ha-kpi-accent--orange' : ''],
    'missing_price'   => ['label' => 'Có phòng · Thiếu giá xác minh',   'count' => $counts['missing_price'],   'cls' => ''],
    'missing_stock'   => ['label' => 'Thiếu tồn phòng xác minh',        'count' => $counts['missing_stock'],   'cls' => ''],
    'missing_partner' => ['label' => 'Chưa có đối tác thương mại',      'count' => $counts['missing_partner'], 'cls' => ''],
];

$pageTitle = 'Kiểm kê dữ liệu khách sạn & loại phòng – ' . SITE_NAME;
include __DIR__ . '/../includes/admin-shell-top.php';

$fmtNum = static fn($v): string => function_exists('admFormatNumber') ? admFormatNumber($v) : number_format((float)$v, 0, ',', '.');
?>

<div class="ha-page kk-page">
    <style>
        body.adm-v2 .kk-page,
        body.adm-v2 .kk-page > .ha-card,
        body.adm-v2 .kk-page > section {
            min-width: 0;
            max-width: 100%;
            box-sizing: border-box;
        }
        body.adm-v2 .kk-page .kk-search-field {
            grid-column: span 2;
            min-width: 0;
        }
        body.adm-v2 .kk-page .adm-filter-bar > *,
        body.adm-v2 .kk-page .ha-input {
            min-width: 0;
            max-width: 100%;
            box-sizing: border-box;
        }
        body.adm-v2 .kk-page .ha-table-wrap {
            width: 100%;
            max-width: 100%;
            overflow-x: auto;
            -webkit-overflow-scrolling: touch;
        }
        body.adm-v2 .kk-page .kk-prop-head {
            min-width: 0;
            overflow-wrap: anywhere;
            word-break: break-word;
        }
        @media (max-width: 768px) {
            body.adm-v2 .kk-page .kk-search-field {
                grid-column: 1 / -1;
            }
        }
        @media (max-width: 520px) {
            body.adm-v2 .kk-page .ha-badge {
                white-space: normal;
                overflow-wrap: anywhere;
                max-width: 100%;
                height: auto;
                line-height: 1.35;
            }
        }
    </style>
    <section class="ha-page-hero">
        <div>
            <span class="ha-eyebrow"><i class="fa-solid fa-clipboard-list"></i> KIỂM KÊ CHẤT LƯỢNG DỮ LIỆU · BOOKINGONE</span>
            <h1>Kiểm kê &amp; Phân loại Dữ liệu Khách sạn – Loại phòng</h1>
            <p>
                Tổng <strong><?= $fmtNum($counts['all']) ?></strong> khách sạn hiển thị công khai (<strong><?= $fmtNum($hiddenBreakdown['total_hidden']) ?></strong> cơ sở đang ẩn cách ly gồm <?= $fmtNum($hiddenBreakdown['hidden_demo_active']) ?> mẫu nội bộ và <?= $fmtNum($hiddenBreakdown['hidden_ref_missing']) ?> hồ sơ tham khảo thiếu hạng phòng). Không tự sinh phòng, giá hay tồn kho giả.
            </p>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap">
            <?php if ($canManageRooms): ?>
            <a href="<?= BASE_URL ?>admin/khach-san/" class="ha-btn ha-btn--primary ha-btn--sm">
                <i class="fa-solid fa-hotel"></i> Quản lý KS &amp; Thêm phòng
            </a>
            <?php else: ?>
            <a href="<?= BASE_URL ?>admin/kiem-duyet-khach-san/?tab=hotels" class="ha-btn ha-btn--primary ha-btn--sm">
                <i class="fa-solid fa-clipboard-check"></i> Kiểm duyệt khách sạn
            </a>
            <?php endif; ?>
            <a href="<?= BASE_URL ?>admin/" class="ha-btn ha-btn--soft ha-btn--sm">
                <i class="fa-solid fa-arrow-left"></i> Tổng quan
            </a>
        </div>
    </section>

    <!-- 6 nhóm phân loại nghiệp vụ -->
    <section class="ha-kpi-strip-6">
        <?php foreach ($groupTabs as $gk => $gt):
            $isActTab = ($groupFilter === $gk);
            $tabUrl   = BASE_URL . 'admin/khach-san/kiem-ke-du-lieu.php?' . http_build_query(array_filter(['group' => $gk, 'q' => $searchQ], static fn($v) => $v !== ''));
        ?>
        <a href="<?= e($tabUrl) ?>" class="ha-kpi-accent <?= e($gt['cls']) ?>" style="text-decoration:none;<?= $isActTab ? 'box-shadow:0 0 0 2px #0064D2' : '' ?>">
            <div class="ha-kpi-accent-top"><span><?= e($gt['label']) ?></span></div>
            <div class="ha-kpi-accent-val"><?= $fmtNum($gt['count']) ?></div>
            <div class="ha-kpi-accent-sub">khách sạn công khai</div>
        </a>
        <?php endforeach; ?>
    </section>

    <!-- Bộ lọc tìm nhanh -->
    <section class="ha-card ha-card--tight">
        <form method="GET" action="<?= BASE_URL ?>admin/khach-san/kiem-ke-du-lieu.php" class="adm-filter-bar adm-filter-bar--3">
            <input type="hidden" name="group" value="<?= e($groupFilter) ?>">
            <div class="adm-filter-field kk-search-field">
                <label class="ha-label" for="kkSearchQ">Tìm theo mã ID, tên khách sạn hoặc tỉnh/thành</label>
                <input id="kkSearchQ" type="text" name="q" value="<?= e($searchQ) ?>" placeholder="VD: Saigon, Đà Nẵng, Park Hyatt..." class="ha-input">
            </div>
            <div class="adm-filter-actions">
                <button type="submit" class="ha-btn ha-btn--primary ha-btn--sm"><i class="fa-solid fa-magnifying-glass"></i> Lọc danh sách</button>
                <?php if ($searchQ !== ''): ?>
                <a href="<?= BASE_URL ?>admin/khach-san/kiem-ke-du-lieu.php?group=<?= urlencode($groupFilter) ?>" class="ha-btn ha-btn--soft ha-btn--sm">Xóa từ khóa</a>
                <?php endif; ?>
            </div>
        </form>
    </section>

    <!-- Bảng danh sách khách sạn thuộc nhóm đang chọn -->
    <section class="ha-card">
        <div class="ha-card-head">
            <div>
                <h2 class="ha-card-title"><?= e($groupTabs[$groupFilter]['label']) ?> — <?= $fmtNum($invTotalRows) ?> cơ sở</h2>
                <p class="ha-card-sub">Trang <?= $invPage ?> / <?= $invTotalPages ?> · Đối chiếu loại phòng, giá bán xác minh, tồn phòng và hợp đồng đối tác.</p>
            </div>
        </div>

        <?php if (empty($pagedRows)): ?>
            <?= function_exists('admRenderEmptyState')
                ? admRenderEmptyState('Không có khách sạn nào thuộc nhóm này', 'Nhóm "' . $groupTabs[$groupFilter]['label'] . '" hiện ghi nhận 0 cơ sở phù hợp bộ lọc.', 'fa-circle-check', 'Xem tất cả KS công khai', BASE_URL . 'admin/khach-san/kiem-ke-du-lieu.php?group=all')
                : '<div class="ha-empty"><p>Hiện có 0 khách sạn trong nhóm này.</p></div>' ?>
        <?php else: ?>
        <div class="ha-table-wrap">
            <table class="adm-table adm-table--dense">
                <thead>
                    <tr>
                        <th>Khách sạn &amp; Tỉnh/Thành</th>
                        <th style="width:120px">Trạng thái</th>
                        <th style="width:120px">Loại phòng</th>
                        <th style="width:125px">Giá xác minh</th>
                        <th style="width:125px">Tồn phòng</th>
                        <th style="width:120px">Đối tác TM</th>
                        <th class="adm-col-actions" style="width:155px">Thao tác</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($pagedRows as $row):
                        $hid   = (int)$row['Ma_Khach_San'];
                        $ar    = (int)$row['Active_Rooms'];
                        $pendR = (int)($row['Pending_Rooms'] ?? 0);
                        $pr    = (int)$row['Verified_Price_Rooms'];
                        $sr    = (int)$row['Verified_Stock_Rooms'];
                    ?>
                    <tr>
                        <td>
                            <strong>#<?= $hid ?> · <?= e((string)$row['Ten_Khach_San']) ?></strong>
                            <div style="font-size:11.8px;color:#64748b;margin-top:2px">
                                <?= e((string)$row['Ten_Tinh_Thanh']) ?> · <?= ((int)($row['So_Sao'] ?? 0) > 0) ? ((int)$row['So_Sao'] . ' sao') : 'Chưa phân hạng' ?>
                                <?php if (!empty($row['Website_Nguon'])): ?>
                                    · <a href="<?= e($row['Website_Nguon']) ?>" target="_blank" rel="noopener" style="color:#0284c7">Nguồn chính thức</a>
                                <?php endif; ?>
                            </div>
                        </td>
                        <td>
                            <?= function_exists('admRenderStatusBadge')
                                ? admRenderStatusBadge('hotel', (string)$row['Trang_Thai'])
                                : '<span class="ha-badge ha-badge--slate">' . e((string)$row['Trang_Thai']) . '</span>' ?>
                        </td>
                        <td>
                            <?php if ($ar > 0): ?>
                                <span class="ha-badge ha-badge--green"><?= $ar ?> hạng phòng</span>
                            <?php else: ?>
                                <span class="ha-badge ha-badge--red">Thiếu (0)</span>
                            <?php endif; ?>
                            <?php if ($pendR > 0): ?>
                                <div style="margin-top:3px"><span class="ha-badge ha-badge--amber"><?= $pendR ?> chờ duyệt</span></div>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?= $pr > 0 ? '<span class="ha-badge ha-badge--green">' . $pr . ' phòng có giá</span>' : '<span class="ha-badge ha-badge--amber">Chưa xác minh</span>' ?>
                        </td>
                        <td>
                            <?= $sr > 0 ? '<span class="ha-badge ha-badge--blue">' . $sr . ' phòng mở tồn</span>' : '<span class="ha-badge ha-badge--amber">Chưa xác minh</span>' ?>
                        </td>
                        <td>
                            <?= $row['_partner_ok'] ? '<span class="ha-badge ha-badge--green">Đã xác minh</span>' : '<span class="ha-badge ha-badge--slate">Chưa có HĐ TM</span>' ?>
                        </td>
                        <td class="adm-col-actions">
                            <div class="adm-actions-cell">
                                <?php if ($canManageRooms): ?>
                                <a href="<?= BASE_URL ?>admin/khach-san/?ma_khach_san=<?= $hid ?>#roomForm" class="ha-btn ha-btn--outline ha-btn--sm">
                                    <?= $ar === 0 ? '+ Phòng' : 'Hồ sơ' ?>
                                </a>
                                <?php else: ?>
                                <a href="<?= BASE_URL ?>admin/kiem-duyet-khach-san/?tab=hotels" class="ha-btn ha-btn--outline ha-btn--sm">Kiểm duyệt</a>
                                <?php endif; ?>
                                <a href="<?= BASE_URL ?>chi-tiet-khach-san.php?id=<?= $hid ?>" target="_blank" rel="noopener" class="adm-icon-btn adm-icon-btn--slate" title="Xem trang công khai">
                                    <i class="fa-solid fa-arrow-up-right-from-square"></i>
                                </a>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php
        if (function_exists('admRenderPagination')) {
            echo admRenderPagination($invPage, $invTotalPages, $invTotalRows, BASE_URL . 'admin/khach-san/kiem-ke-du-lieu.php', array_filter(['group' => $groupFilter, 'q' => $searchQ], static fn($v) => $v !== ''), 'page');
        }
        ?>
        <?php endif; ?>
    </section>

    <!-- Đề xuất hạng phòng đối chiếu nguồn công khai chính thức (Chỉ đọc) -->
    <?php if (!empty($officialRoomProposals)): ?>
    <section class="ha-card">
        <div class="ha-card-head">
            <div>
                <h2 class="ha-card-title"><i class="fa-solid fa-book-open-reader" style="color:#0284c7;margin-right:6px"></i> Đề xuất Hạng phòng Đối chiếu Nguồn Công khai Chính thức (Chỉ đọc)</h2>
                <p class="ha-card-sub">Tổng hợp từ website chính thức của các cơ sở lưu trú nổi bật. Hệ thống không tự động ghi vào cơ sở dữ liệu khi chưa được Quản trị viên kiểm duyệt.</p>
            </div>
        </div>

        <?php foreach ($officialRoomProposals as $prop): ?>
        <div style="border:1px solid #e2e8f0;border-radius:12px;padding:14px;margin-bottom:12px;background:#f8fafc;min-width:0;max-width:100%;box-sizing:border-box">
            <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:10px;min-width:0">
                <div class="kk-prop-head">
                    <strong>#<?= (int)$prop['hotel_id'] ?> · <?= e($prop['hotel_name']) ?></strong> (<?= e($prop['city']) ?>)
                    · Nguồn: <a href="<?= e($prop['source_url']) ?>" target="_blank" rel="noopener" style="color:#0284c7;overflow-wrap:anywhere;word-break:break-word"><?= e($prop['source_url']) ?></a>
                </div>
                <?php if ($canManageRooms): ?>
                <a href="<?= BASE_URL ?>admin/khach-san/?ma_khach_san=<?= (int)$prop['hotel_id'] ?>#roomForm" class="ha-btn ha-btn--outline ha-btn--sm">
                    Mở form nhập phòng #<?= (int)$prop['hotel_id'] ?>
                </a>
                <?php endif; ?>
            </div>
            <div class="ha-table-wrap">
                <table class="adm-table adm-table--dense">
                    <thead>
                        <tr>
                            <th>Tên hạng phòng công bố</th>
                            <th style="width:95px">Diện tích</th>
                            <th>Cấu hình giường</th>
                            <th style="width:140px">Sức chứa chuẩn</th>
                            <?php if ($canManageRooms): ?>
                            <th class="adm-col-actions" style="width:155px">Nhập có kiểm duyệt</th>
                            <?php endif; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($prop['rooms'] as $rIdx => $pr): ?>
                        <tr>
                            <td><strong><?= e($pr['name']) ?></strong></td>
                            <td class="adm-nowrap"><?= e($pr['area']) ?></td>
                            <td><?= e($pr['beds']) ?></td>
                            <td><?= e($pr['cap']) ?></td>
                            <?php if ($canManageRooms): ?>
                            <td class="adm-col-actions">
                                <a href="<?= BASE_URL ?>admin/khach-san/?ma_khach_san=<?= (int)$prop['hotel_id'] ?>&amp;proposal_idx=<?= (int)$rIdx ?>#roomForm" class="ha-btn ha-btn--primary ha-btn--sm">
                                    Nạp vào form
                                </a>
                            </td>
                            <?php endif; ?>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <?php endforeach; ?>
    </section>
    <?php endif; ?>
</div>

<?php include __DIR__ . '/../includes/admin-shell-bottom.php'; ?>

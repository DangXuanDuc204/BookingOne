<?php
/**
 * [BC157] Hotel Admin Add-on Services View (BookingOne-specific module, aligned with Admin v2)
 */
if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    http_response_code(403);
    exit('403 Forbidden');
}
require_once __DIR__ . '/../../../includes/ha-ui-helpers.php';

// Classify active catalog rows cleanly: verified UTF-8 items first; unverified/demo & corrupted separated transparently
$catalogEncInfo = haAnalyzeServiceCatalogEncoding($catalogActive);
$verifiedCatalogItems = [];
$unverifiedCatalogItems = [];
$flaggedCatalogItems = [];
foreach ($catalogActive as $_dv) {
    $_nameIssue = haDetectEncodingIssue((string)($_dv['Ten_Dich_Vu'] ?? ''));
    $_unitInfo  = haFormatServiceUnitDisplay((string)($_dv['Don_Vi_Tinh'] ?? ''));
    $_dv['_unit_display'] = $_unitInfo['display'];
    $_dv['_unit_issue']   = $_unitInfo['has_issue'];
    $_dv['_name_issue']   = $_nameIssue !== null;
    if ($_dv['_name_issue']) {
        $flaggedCatalogItems[] = $_dv;
    } elseif (!empty($_dv['_provenance']['is_verified'])) {
        $verifiedCatalogItems[] = $_dv;
    } else {
        $unverifiedCatalogItems[] = $_dv;
    }
}
$cleanCatalogItems = array_merge($verifiedCatalogItems, $unverifiedCatalogItems);
?>
<div class="ha-page">
    <section class="ha-page-hero">
        <div>
            <span class="ha-eyebrow"><i class="fa-solid fa-concierge-bell"></i> DỊCH VỤ KHÁCH SẠN</span>
            <h1>Quản lý dịch vụ đi kèm</h1>
            <p>Cấu hình dịch vụ phụ trợ (ăn sáng, đưa đón, spa, bãi đỗ xe...) áp dụng cho từng khách sạn và loại phòng thuộc phạm vi phân công.</p>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap">
            <span class="ha-badge ha-badge--blue"><?= count($hotelServices) ?> dịch vụ KS</span>
            <span class="ha-badge ha-badge--purple"><?= count($roomTypeServices) ?> cấu hình riêng phòng</span>
        </div>
    </section>

    <?php if ($actionSuccess !== ''): ?>
    <div id="serviceSuccessAlert" class="ha-alert ha-alert--success"><i class="fa-solid fa-circle-check"></i><span><?= e($actionSuccess) ?></span></div>
    <?php endif; ?>
    <?php if ($actionError !== ''): ?>
    <div id="serviceErrorAlert" class="ha-alert ha-alert--error"><i class="fa-solid fa-circle-exclamation"></i><span><?= e($actionError) ?></span></div>
    <?php endif; ?>

    <?php if (!empty($manageableHotels)): ?>
        <?= haRenderSingleHotelModeNotice('Dịch vụ đi kèm', $selectedHotel, count($manageableHotels), (int)($activeScopeHid ?? 0)) ?>
    <?php endif; ?>

    <?php if ($catalogEncInfo['total_issues'] > 0):
        $encParts = [];
        if (!empty($catalogEncInfo['qmark_ids'])) {
            $encParts[] = count($catalogEncInfo['qmark_ids']) . ' mục dữ liệu thử nghiệm chứa ký tự lỗi "?" (#' . implode(', #', $catalogEncInfo['qmark_ids']) . ')';
        }
        if (!empty($catalogEncInfo['mojibake_ids'])) {
            $encParts[] = count($catalogEncInfo['mojibake_ids']) . ' mục có lỗi mã hóa đơn vị tính trong CSDL (#' . implode(', #', $catalogEncInfo['mojibake_ids']) . ')';
        }
    ?>
    <?= haRenderAlertBanner([
        'key'      => 'services.catalog_encoding_data_required',
        'severity' => 'missing_data',
        'category' => 'services',
        'title'    => 'Phát hiện ' . $catalogEncInfo['total_issues'] . ' mục trong danh mục dịch vụ toàn sàn cần Admin Tổng chuẩn hóa ký tự tiếng Việt',
        'cause'    => 'Chi tiết: ' . implode('; ', $encParts) . '. Các mục bị lỗi ký tự đã được tách xuống cuối danh sách chọn để tránh chọn nhầm.',
        'count'    => $catalogEncInfo['total_issues'],
    ]) ?>
    <?php endif; ?>

    <?php if (empty($manageableHotels)): ?>
    <div class="ha-card ha-empty">
        <i class="fa-solid fa-concierge-bell"></i>
        <p style="margin:0">Tài khoản chưa có khách sạn nào được phân công.</p>
    </div>
    <?php else: ?>

    <!-- Hotel Selector Pills -->
    <section class="ha-card ha-card--tight" style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:10px">
        <form method="GET" action="<?= BASE_URL ?>admin/dich-vu/" style="display:flex;flex-wrap:wrap;gap:10px;align-items:center;flex:1">
            <label for="selHotelId" class="ha-label" style="margin:0">Khách sạn cấu hình:</label>
            <select id="selHotelId" name="ma_khach_san" class="ha-select" style="max-width:340px" onchange="this.form.submit()">
                <?php foreach ($manageableHotels as $h): ?>
                <option value="<?= (int)$h['Ma_Khach_San'] ?>" <?= (int)$h['Ma_Khach_San'] === $selectedHotelId ? 'selected' : '' ?>>
                    #<?= (int)$h['Ma_Khach_San'] ?> · <?= e($h['Ten_Khach_San']) ?>
                </option>
                <?php endforeach; ?>
            </select>
            <button type="submit" class="ha-btn ha-btn--primary ha-btn--sm"><i class="fa-solid fa-filter"></i> Tải cấu hình</button>
        </form>
        <span class="ha-badge ha-badge--slate">Danh mục chuẩn toàn sàn: <?= count($catalogActive) ?> dịch vụ đang hoạt động</span>
    </section>

    <!-- Hotel Level Services (KHACHSAN_DICHVU) -->
    <section class="ha-card">
        <div class="ha-card-head">
            <div>
                <h2 class="ha-card-title">Dịch vụ cấp khách sạn: <?= e($selectedHotel['Ten_Khach_San'] ?? '') ?></h2>
                <p class="ha-card-sub">Chọn dịch vụ từ danh mục chuẩn BookingOne và thiết lập hình thức miễn phí, bao gồm giá phòng hoặc thu phí.</p>
            </div>
        </div>

        <?php if (!empty($catalogActive)): ?>
        <form method="POST" action="<?= BASE_URL ?>admin/dich-vu/" id="hotelServiceForm"
              style="display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:10px;align-items:end;background:#f8fafc;padding:14px;border-radius:12px;border:1px solid #e2e8f0;margin-bottom:16px">
            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
            <input type="hidden" name="action" value="save_hotel_service">
            <input type="hidden" name="ma_khach_san" value="<?= (int)$selectedHotelId ?>">

            <div>
                <label class="ha-label">Dịch vụ *</label>
                <select name="ma_dich_vu" id="ksDvId" class="ha-select" required>
                    <option value="">-- Chọn dịch vụ từ danh mục chuẩn --</option>
                    <?php if (!empty($verifiedCatalogItems)): ?>
                    <optgroup label="Dịch vụ chuẩn đã xác minh">
                        <?php foreach ($verifiedCatalogItems as $dv): ?>
                        <option value="<?= (int)$dv['Ma_Dich_Vu'] ?>">#<?= (int)$dv['Ma_Dich_Vu'] ?> <?= e($dv['Ten_Dich_Vu']) ?> (<?= e($dv['_unit_display']) ?>) — <?= e($dv['_provenance']['label'] ?? '') ?></option>
                        <?php endforeach; ?>
                    </optgroup>
                    <?php endif; ?>
                    <?php if (!empty($unverifiedCatalogItems)): ?>
                    <optgroup label="Dịch vụ mẫu (Demo) / chưa xác minh">
                        <?php foreach ($unverifiedCatalogItems as $dv): ?>
                        <option value="<?= (int)$dv['Ma_Dich_Vu'] ?>">#<?= (int)$dv['Ma_Dich_Vu'] ?> <?= e($dv['Ten_Dich_Vu']) ?> (<?= e($dv['_unit_display']) ?>)</option>
                        <?php endforeach; ?>
                    </optgroup>
                    <?php endif; ?>
                    <?php if (!empty($flaggedCatalogItems)): ?>
                    <optgroup label="Mục thử nghiệm / lỗi ký tự (cần Admin chuẩn hóa)">
                        <?php foreach ($flaggedCatalogItems as $dv): ?>
                        <option value="<?= (int)$dv['Ma_Dich_Vu'] ?>">#<?= (int)$dv['Ma_Dich_Vu'] ?> <?= e($dv['Ten_Dich_Vu']) ?> (<?= e($dv['_unit_display']) ?>)</option>
                        <?php endforeach; ?>
                    </optgroup>
                    <?php endif; ?>
                </select>
            </div>
            <div>
                <label class="ha-label">Hình thức *</label>
                <select name="pricing_mode" id="ksPricingMode" class="ha-select" onchange="haToggleSvPrice('ksPricingMode','ksGiaDv')">
                    <option value="paid">Thu phí (VNĐ)</option>
                    <option value="free">Miễn phí (0 đ)</option>
                    <option value="included">Bao gồm trong giá phòng</option>
                </select>
            </div>
            <div>
                <label class="ha-label">Giá (VNĐ)</label>
                <input type="number" name="gia_dich_vu" id="ksGiaDv" class="ha-input" min="0" step="1000" value="0">
            </div>
            <div>
                <label class="ha-label">Từ số khách</label>
                <input type="number" name="ap_dung_tu_so_nguoi" id="ksMinGuests" class="ha-input" min="1" max="50" value="1">
            </div>
            <div>
                <label class="ha-label">Trạng thái</label>
                <select name="trang_thai" id="ksTrangThai" class="ha-select">
                    <option value="active">Hoạt động</option>
                    <option value="inactive">Tạm tắt</option>
                </select>
            </div>
            <button type="submit" class="ha-btn ha-btn--primary"><i class="fa-solid fa-floppy-disk"></i> Lưu cấu hình</button>
        </form>
        <div style="font-size:12px;color:#475569;margin:-8px 0 14px;display:flex;align-items:center;gap:6px">
            <i class="fa-solid fa-shield-halved" style="color:#0284c7"></i>
            <span>Quy trình minh bạch: Cấu hình dịch vụ do Chủ khách sạn cập nhật sẽ ở trạng thái <strong>Chờ Admin xác nhận</strong> (phân biệt rõ <em>Dịch vụ nội bộ đồ án</em> với <em>Xác minh đối tác thương mại</em>) trước khi hiển thị đặt thêm công khai.</span>
        </div>
        <?php endif; ?>

        <?php if (empty($hotelServices)): ?>
        <div class="ha-empty" style="padding:20px"><i class="fa-solid fa-bell-concierge"></i><div>Khách sạn này chưa cấu hình dịch vụ đi kèm nào.</div></div>
        <?php else: ?>
        <div class="ha-table-wrap">
            <table class="ha-table">
                <thead>
                    <tr><th>Dịch vụ</th><th>Đơn vị</th><th>Hình thức</th><th style="text-align:right">Giá</th><th>Điều kiện</th><th>Xác minh</th><th>Trạng thái</th><th style="text-align:right">Thao tác</th></tr>
                </thead>
                <tbody>
                    <?php foreach ($hotelServices as $hs):
                        $mode = ((int)$hs['Bao_Gom_Trong_Gia_Phong'] === 1) ? 'included' : (((int)$hs['Mien_Phi'] === 1) ? 'free' : 'paid');
                        $hsUnit = haFormatServiceUnitDisplay((string)$hs['Don_Vi_Tinh']);
                        $hsProv = $hs['_provenance'] ?? classifyServiceProvenance((string)($hs['Trang_Thai_Xac_Minh'] ?? 'chua_xac_minh'), $hs['Nguon_Xac_Minh_URL'] ?? null);
                    ?>
                    <tr>
                        <td><strong>#<?= (int)$hs['Ma_Dich_Vu'] ?> · <?= e($hs['Ten_Dich_Vu']) ?></strong></td>
                        <td><?= e($hsUnit['display']) ?></td>
                        <td>
                            <span class="ha-badge <?= $mode === 'included' ? 'ha-badge--purple' : ($mode === 'free' ? 'ha-badge--blue' : 'ha-badge--amber') ?>">
                                <?= $mode === 'included' ? 'Bao gồm giá phòng' : ($mode === 'free' ? 'Miễn phí' : 'Thu phí') ?>
                            </span>
                        </td>
                        <td style="text-align:right;font-weight:800"><?= formatPrice((float)$hs['Gia_Dich_Vu']) ?></td>
                        <td style="font-size:12px">≥ <?= (int)$hs['Ap_Dung_Tu_So_Nguoi'] ?> khách · <?= (int)$hs['So_Don_Da_Phat_Sinh'] ?> đơn</td>
                        <td>
                            <span class="ha-badge <?= e($hsProv['badge_class']) ?>" title="<?= e($hsProv['source_url'] !== '' ? ('Nguồn: ' . $hsProv['source_url']) : 'Chưa xác minh') ?>">
                                <?= e($hsProv['label']) ?>
                            </span>
                        </td>
                        <td><?= haRenderEntityStatusBadge((string)$hs['Trang_Thai'], 'service') ?></td>
                        <td style="text-align:right;white-space:nowrap">
                            <button type="button" class="ha-btn ha-btn--sm ha-btn--soft-blue"
                                    onclick='haFillKsSv(<?= json_encode(["id"=>(int)$hs["Ma_Dich_Vu"],"mode"=>$mode,"gia"=>(float)$hs["Gia_Dich_Vu"],"guests"=>(int)$hs["Ap_Dung_Tu_So_Nguoi"],"tt"=>$hs["Trang_Thai"]], JSON_HEX_APOS|JSON_HEX_QUOT) ?>)'>Sửa</button>
                            <form method="POST" action="<?= BASE_URL ?>admin/dich-vu/" style="display:inline">
                                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                <input type="hidden" name="action" value="toggle_hotel_service">
                                <input type="hidden" name="ma_khach_san" value="<?= (int)$selectedHotelId ?>">
                                <input type="hidden" name="ma_dich_vu" value="<?= (int)$hs['Ma_Dich_Vu'] ?>">
                                <input type="hidden" name="target_status" value="<?= $hs['Trang_Thai'] === 'active' ? 'inactive' : 'active' ?>">
                                <button type="submit" class="ha-btn ha-btn--sm ha-btn--soft"><?= $hs['Trang_Thai'] === 'active' ? 'Tắt' : 'Bật' ?></button>
                            </form>
                            <?php if ((int)$hs['So_Don_Da_Phat_Sinh'] === 0): ?>
                            <form method="POST" action="<?= BASE_URL ?>admin/dich-vu/" style="display:inline" onsubmit="return confirm('Gỡ cấu hình dịch vụ này khỏi khách sạn?');">
                                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                <input type="hidden" name="action" value="delete_hotel_service">
                                <input type="hidden" name="ma_khach_san" value="<?= (int)$selectedHotelId ?>">
                                <input type="hidden" name="ma_dich_vu" value="<?= (int)$hs['Ma_Dich_Vu'] ?>">
                                <button type="submit" class="ha-btn ha-btn--sm ha-btn--soft-danger">Gỡ</button>
                            </form>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>

    <!-- Room Type Level Services (LOAI_PHONG_DICHVU) -->
    <section class="ha-card">
        <div class="ha-card-head">
            <div>
                <h2 class="ha-card-title">Dịch vụ riêng theo loại phòng</h2>
                <p class="ha-card-sub">Thiết lập ưu đãi miễn phí / bao gồm riêng cho từng hạng phòng của khách sạn.</p>
            </div>
        </div>

        <?php if (!empty($catalogActive) && !empty($hotelRoomTypes)): ?>
        <form method="POST" action="<?= BASE_URL ?>admin/dich-vu/"
              style="display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:10px;align-items:end;background:#f8fafc;padding:14px;border-radius:12px;border:1px solid #e2e8f0;margin-bottom:16px">
            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
            <input type="hidden" name="action" value="save_room_service">
            <input type="hidden" name="ma_khach_san" value="<?= (int)$selectedHotelId ?>">
            <div>
                <label class="ha-label">Loại phòng *</label>
                <select name="ma_loai_phong" class="ha-select" required>
                    <?php foreach ($hotelRoomTypes as $lp): ?>
                    <option value="<?= (int)$lp['Ma_Loai_Phong'] ?>">#<?= (int)$lp['Ma_Loai_Phong'] ?> <?= e($lp['Ten_Loai_Phong']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="ha-label">Dịch vụ *</label>
                <select name="ma_dich_vu" class="ha-select" required>
                    <option value="">-- Chọn dịch vụ từ danh mục chuẩn --</option>
                    <?php foreach ($cleanCatalogItems as $dv): ?>
                    <option value="<?= (int)$dv['Ma_Dich_Vu'] ?>">#<?= (int)$dv['Ma_Dich_Vu'] ?> <?= e($dv['Ten_Dich_Vu']) ?> (<?= e($dv['_unit_display']) ?>)</option>
                    <?php endforeach; ?>
                    <?php if (!empty($flaggedCatalogItems)): ?>
                    <optgroup label="Mục thử nghiệm / lỗi ký tự (cần Admin chuẩn hóa)">
                        <?php foreach ($flaggedCatalogItems as $dv): ?>
                        <option value="<?= (int)$dv['Ma_Dich_Vu'] ?>">#<?= (int)$dv['Ma_Dich_Vu'] ?> <?= e($dv['Ten_Dich_Vu']) ?> (<?= e($dv['_unit_display']) ?>)</option>
                        <?php endforeach; ?>
                    </optgroup>
                    <?php endif; ?>
                </select>
            </div>
            <div>
                <label class="ha-label">Hình thức</label>
                <select name="pricing_mode" id="lpPricingMode" class="ha-select" onchange="haToggleSvPrice('lpPricingMode','lpGiaDv')">
                    <option value="included">Bao gồm giá phòng</option>
                    <option value="free">Miễn phí (0 đ)</option>
                    <option value="paid">Thu phí (VNĐ)</option>
                </select>
            </div>
            <div>
                <label class="ha-label">Giá (VNĐ)</label>
                <input type="number" name="gia_dich_vu" id="lpGiaDv" class="ha-input" min="0" step="1000" value="0">
            </div>
            <div>
                <label class="ha-label">Trạng thái</label>
                <select name="trang_thai" class="ha-select">
                    <option value="active">Hoạt động</option>
                    <option value="inactive">Tạm tắt</option>
                </select>
            </div>
            <button type="submit" class="ha-btn ha-btn--primary"><i class="fa-solid fa-check"></i> Áp dụng phòng</button>
        </form>
        <?php endif; ?>

        <?php if (empty($roomTypeServices)): ?>
        <p style="margin:0;color:#64748b;font-size:13px">Chưa có cấu hình dịch vụ riêng ở cấp loại phòng.</p>
        <?php else: ?>
        <div class="ha-table-wrap">
            <table class="ha-table">
                <thead><tr><th>Loại phòng</th><th>Dịch vụ</th><th>Hình thức</th><th style="text-align:right">Giá</th><th>Trạng thái</th><th style="text-align:right">Thao tác</th></tr></thead>
                <tbody>
                    <?php foreach ($roomTypeServices as $lps):
                        $lpMode = ((int)$lps['Bao_Gom_Trong_Gia_Phong'] === 1) ? 'included' : (((int)$lps['Mien_Phi'] === 1) ? 'free' : 'paid');
                        $lpUnit = haFormatServiceUnitDisplay((string)$lps['Don_Vi_Tinh']);
                    ?>
                    <tr>
                        <td><strong><?= e($lps['Ten_Loai_Phong']) ?></strong></td>
                        <td><?= e($lps['Ten_Dich_Vu']) ?> (<?= e($lpUnit['display']) ?>)</td>
                        <td><span class="ha-badge ha-badge--purple"><?= $lpMode === 'included' ? 'Bao gồm' : ($lpMode === 'free' ? 'Miễn phí' : 'Thu phí') ?></span></td>
                        <td style="text-align:right;font-weight:700"><?= formatPrice((float)$lps['Gia_Dich_Vu']) ?></td>
                        <td><?= haRenderEntityStatusBadge((string)$lps['Trang_Thai'], 'service') ?></td>
                        <td style="text-align:right">
                            <form method="POST" action="<?= BASE_URL ?>admin/dich-vu/" style="display:inline">
                                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                <input type="hidden" name="action" value="toggle_room_service">
                                <input type="hidden" name="ma_khach_san" value="<?= (int)$selectedHotelId ?>">
                                <input type="hidden" name="ma_loai_phong" value="<?= (int)$lps['Ma_Loai_Phong'] ?>">
                                <input type="hidden" name="ma_dich_vu" value="<?= (int)$lps['Ma_Dich_Vu'] ?>">
                                <input type="hidden" name="target_status" value="<?= $lps['Trang_Thai'] === 'active' ? 'inactive' : 'active' ?>">
                                <button type="submit" class="ha-btn ha-btn--sm ha-btn--soft"><?= $lps['Trang_Thai'] === 'active' ? 'Tắt' : 'Bật' ?></button>
                            </form>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>

    <script<?= function_exists('boCspNonce') ? ' nonce="' . htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') . '"' : '' ?>>
    function haToggleSvPrice(mId, pId) {
        var m = document.getElementById(mId), p = document.getElementById(pId);
        if (!m || !p) return;
        if (m.value === 'free' || m.value === 'included') { p.value = '0'; p.readOnly = true; p.style.background = '#f1f5f9'; }
        else { p.readOnly = false; p.style.background = '#fff'; }
    }
    function haFillKsSv(d) {
        document.getElementById('ksDvId').value = d.id;
        document.getElementById('ksPricingMode').value = d.mode;
        document.getElementById('ksGiaDv').value = d.gia;
        document.getElementById('ksMinGuests').value = d.guests;
        document.getElementById('ksTrangThai').value = d.tt;
        haToggleSvPrice('ksPricingMode', 'ksGiaDv');
    }
    document.addEventListener('DOMContentLoaded', function () {
        haToggleSvPrice('ksPricingMode', 'ksGiaDv');
        haToggleSvPrice('lpPricingMode', 'lpGiaDv');
    });
    </script>
    <?php endif; ?>
</div>

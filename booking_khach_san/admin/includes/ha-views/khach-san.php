<?php
/**
 * [BC157] Hotel Admin Hotel Profile View (Inspired by Nhom 9 — Hinh 5.24)
 * Preserves 100% of update_hotel, MapLibre picker, BC155 FileReader upload preview & CRUD,
 * deposit policy & readiness checks from admin/khach-san/index.php.
 */
if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    http_response_code(403);
    exit('403 Forbidden');
}
require_once __DIR__ . '/../../../includes/ha-ui-helpers.php';
if (is_file(__DIR__ . '/../../../includes/rating-functions.php')) {
    require_once __DIR__ . '/../../../includes/rating-functions.php';
}

// Fetch partner info, hotel amenities, check-in/out policy, active contract & Manager PIN state for selected hotel
$partnerInfo    = null;
$hotelAmenities = [];
$hotelPolicyRow = null;
$hotelContract  = null;
$hotelPinState  = ['enabled' => false, 'has_hash' => false, 'updated_at' => null];

if ($selectedHotel) {
    $shid = (int)$selectedHotel['Ma_Khach_San'];
    try {
        $stPinInfo = $db->prepare('SELECT Yeu_Cau_PIN_Quan_Ly, Ngay_Cap_Nhat_PIN, (Ma_PIN_Quan_Ly_Hash IS NOT NULL AND Ma_PIN_Quan_Ly_Hash != "") AS has_hash FROM KHACHSAN WHERE Ma_Khach_San = :hid LIMIT 1');
        $stPinInfo->execute([':hid' => $shid]);
        if ($rPin = $stPinInfo->fetch(PDO::FETCH_ASSOC)) {
            $hotelPinState = [
                'enabled'    => ((int)($rPin['Yeu_Cau_PIN_Quan_Ly'] ?? 0) === 1),
                'has_hash'   => ((int)($rPin['has_hash'] ?? 0) === 1),
                'updated_at' => $rPin['Ngay_Cap_Nhat_PIN'] ?? null,
            ];
        }
    } catch (Throwable $e) {
    }
    if (!empty($selectedHotel['Ma_Doi_Tac'])) {
        $stDt = $db->prepare("
            SELECT dt.*, nd.Ho_Ten AS Ten_Chu_TK, nd.Email AS Email_DT, nd.So_Dien_Thoai AS SDT_DT
            FROM DOITAC dt
            LEFT JOIN NGUOIDUNG nd ON nd.Ma_Nguoi_Dung = dt.Ma_Nguoi_Dung
            WHERE dt.Ma_Doi_Tac = :dtid LIMIT 1
        ");
        $stDt->execute([':dtid' => (int)$selectedHotel['Ma_Doi_Tac']]);
        $partnerInfo = $stDt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    $stTn = $db->prepare("
        SELECT tn.Ten_Tien_Nghi, tn.Icon
        FROM KHACHSAN_TIENNGHI ktn
        JOIN TIENNGHI tn ON tn.Ma_Tien_Nghi = ktn.Ma_Tien_Nghi
        WHERE ktn.Ma_Khach_San = :hid
        ORDER BY tn.Ten_Tien_Nghi ASC
    ");
    $stTn->execute([':hid' => $shid]);
    $hotelAmenities = $stTn->fetchAll(PDO::FETCH_ASSOC);

    $stPol = $db->prepare("SELECT * FROM CHINHSACH_KHACHSAN WHERE Ma_Khach_San = :hid LIMIT 1");
    $stPol->execute([':hid' => $shid]);
    $hotelPolicyRow = $stPol->fetch(PDO::FETCH_ASSOC) ?: null;

    $stHd = $db->prepare("SELECT * FROM HOP_DONG_DOI_TAC WHERE Ma_Khach_San = :hid ORDER BY Ma_Hop_Dong DESC LIMIT 1");
    $stHd->execute([':hid' => $shid]);
    $hotelContract = $stHd->fetch(PDO::FETCH_ASSOC) ?: null;
}

$sellChecklist = ($selectedHotel && function_exists('boEvaluateHotelSellabilityChecklist'))
    ? boEvaluateHotelSellabilityChecklist($db, (int)$selectedHotel['Ma_Khach_San'])
    : null;

$activeTab = trim((string)($_GET['tab'] ?? 'overview'));
if (!in_array($activeTab, ['overview', 'edit', 'amenities', 'images', 'policy', 'pin', 'readiness'], true)) {
    $activeTab = 'overview';
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $pa = trim((string)($_POST['action'] ?? ''));
    if (in_array($pa, ['upload_hotel_image', 'set_primary_hotel_image', 'delete_hotel_image'], true)) $activeTab = 'images';
    elseif (in_array($pa, ['save_deposit_policy', 'save_date_change_policy'], true)) $activeTab = 'policy';
    elseif ($pa === 'save_hotel_amenities_policy') $activeTab = 'amenities';
    elseif ($pa === 'save_hotel_manager_pin') $activeTab = 'pin';
    elseif ($pa === 'update_hotel') $activeTab = 'edit';
}
?>
<div class="ha-page">
    <?php if ($actionSuccess !== ''): ?>
    <div class="ha-alert ha-alert--success"><i class="fa-solid fa-circle-check"></i><span><?= e($actionSuccess) ?></span></div>
    <?php endif; ?>
    <?php if ($actionError !== ''): ?>
    <div class="ha-alert ha-alert--error"><i class="fa-solid fa-circle-exclamation"></i><span><?= e($actionError) ?></span></div>
    <?php endif; ?>

    <?php if (empty($manageableHotels)): ?>
    <div class="ha-card ha-empty">
        <i class="fa-solid fa-hotel"></i>
        <p style="margin:0 0 12px">Tài khoản của bạn hiện chưa có khách sạn nào được phân công.</p>
        <button type="button" class="ha-btn ha-btn--primary ha-btn--sm" data-ha-modal-open="haSubmitNewHotelModal">
            <i class="fa-solid fa-plus"></i> Đăng ký thêm khách sạn mới
        </button>
    </div>
    <?php elseif ($selectedHotel):
        $hst      = $hotelStatusLabels[$selectedHotel['Trang_Thai']] ?? ['label' => $selectedHotel['Trang_Thai'], 'bg' => '#f1f5f9', 'fg' => '#334155'];
        $selCover = $hotelCoverMap[$selectedHotelId] ?? null;
    ?>

    <!-- [SW-02] Single-hotel mode clarity banner when global switcher is in aggregate (0) mode -->
    <?= haRenderSingleHotelModeNotice('Thông tin khách sạn', $selectedHotel, count($manageableHotels), (int)($activeScopeHotelId ?? 0)) ?>

    <!-- Clean Page Header with semantic H1 -->
    <section class="ha-page-hero">
        <div>
            <span class="ha-eyebrow"><i class="fa-solid fa-hotel"></i> HỒ SƠ KHÁCH SẠN #<?= (int)$selectedHotel['Ma_Khach_San'] ?></span>
            <h1><?= e($selectedHotel['Ten_Khach_San']) ?></h1>
            <p><?= e($selectedHotel['Dia_Chi']) ?><?= !empty($selectedHotel['Ten_Tinh_Thanh']) ? (' · ' . e((string)$selectedHotel['Ten_Tinh_Thanh'])) : '' ?></p>
        </div>
        <div style="display:flex;flex-wrap:wrap;gap:8px;align-items:center">
            <a href="<?= BASE_URL ?>admin/loai-phong/?hotel_id=<?= (int)$selectedHotelId ?>" class="ha-btn ha-btn--sm ha-btn--primary"><i class="fa-solid fa-bed"></i> Loại phòng (<?= count($roomTypes) ?>)</a>
            <a href="<?= BASE_URL ?>admin/gia-phong/?hotel_id=<?= (int)$selectedHotelId ?>" class="ha-btn ha-btn--sm ha-btn--outline"><i class="fa-solid fa-tags"></i> Lịch giá</a>
            <a href="<?= BASE_URL ?>admin/ton-phong/?hotel_id=<?= (int)$selectedHotelId ?>" class="ha-btn ha-btn--sm ha-btn--outline"><i class="fa-solid fa-calendar-days"></i> Lịch tồn</a>
            <button type="button" class="ha-btn ha-btn--sm ha-btn--outline" data-ha-modal-open="haSubmitNewHotelModal">
                <i class="fa-solid fa-plus"></i> Đăng ký thêm khách sạn
            </button>
        </div>
    </section>

    <!-- ═══ TOP PROFILE CARD ═══ -->
    <section class="ha-card">
        <div class="ha-profile-top">
            <div class="ha-profile-photo">
                <?php if (!empty($selCover['has_real_image'])): ?>
                    <img src="<?= e($selCover['url']) ?>" alt="<?= e($selectedHotel['Ten_Khach_San']) ?>">
                    <span class="ha-profile-photo-cap">
                        <i class="fa-regular fa-images"></i> Ảnh đại diện · <?= count($hotelImages) ?> ảnh
                    </span>
                <?php else: ?>
                    <?= haRenderMissingImagePlaceholder('Chưa có ảnh đại diện khách sạn', '', 'lg') ?>
                <?php endif; ?>
            </div>

            <div style="display:flex;flex-direction:column;justify-content:space-between;gap:12px">
                <div class="ha-field-grid-2">
                    <div class="ha-field-box">
                        <div class="ha-field-lbl">Mã khách sạn</div>
                        <div class="ha-field-val">#<?= (int)$selectedHotel['Ma_Khach_San'] ?></div>
                    </div>
                    <div class="ha-field-box">
                        <div class="ha-field-lbl">Tên khách sạn</div>
                        <div class="ha-field-val"><?= e($selectedHotel['Ten_Khach_San']) ?></div>
                    </div>
                    <div class="ha-field-box">
                        <div class="ha-field-lbl">Loại hình</div>
                        <div class="ha-field-val"><?= e((string)($selectedHotel['Loai_Hinh'] ?? 'Khách sạn')) ?></div>
                    </div>
                    <div class="ha-field-box">
                        <div class="ha-field-lbl">Số sao</div>
                        <div class="ha-field-val" style="color:#d97706"><?= ((int)($selectedHotel['So_Sao'] ?? 0) > 0) ? ((int)$selectedHotel['So_Sao'] . ' ★') : 'Chưa phân hạng' ?></div>
                    </div>
                    <div class="ha-field-box">
                        <div class="ha-field-lbl">Trạng thái</div>
                        <div class="ha-field-val" style="display:flex;flex-wrap:wrap;gap:5px;align-items:center">
                            <?= haRenderEntityStatusBadge((string)$selectedHotel['Trang_Thai'], 'hotel') ?>
                            <?php if (!empty($sellChecklist['is_internal_operational'])): ?>
                                <span class="ha-badge ha-badge--blue" style="font-size:10.5px"><i class="fa-solid fa-building-shield"></i> Vận hành nội bộ</span>
                            <?php endif; ?>
                            <?php if ($sellChecklist && empty($sellChecklist['is_hidden_demo'])): ?>
                                <span class="ha-badge <?= e((string)$sellChecklist['overall_badge_cls']) ?>" style="font-size:10.5px">
                                    <?= (int)$sellChecklist['passed_count'] ?>/13 bước
                                </span>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="ha-field-box">
                        <div class="ha-field-lbl">Ngày tạo</div>
                        <div class="ha-field-val"><?= e(haFormatDateTime((string)($selectedHotel['Ngay_Tao'] ?? ''))) ?></div>
                    </div>
                    <div class="ha-field-box span-2">
                        <div class="ha-field-lbl">Địa chỉ</div>
                        <div class="ha-field-val"><?= e($selectedHotel['Dia_Chi']) ?></div>
                    </div>
                    <div class="ha-field-box">
                        <div class="ha-field-lbl">Tỉnh / Thành phố</div>
                        <div class="ha-field-val"><?= e((string)($selectedHotel['Ten_Tinh_Thanh'] ?? '—')) ?></div>
                    </div>
                    <?php
                    $selRatingSum = function_exists('boResolveHotelCardRating')
                        ? boResolveHotelCardRating($selectedHotel, $db)
                        : [
                            'has_reviews' => ((int)($selectedHotel['So_Luong_Danh_Gia'] ?? 0) > 0 && (float)($selectedHotel['Diem_Danh_Gia'] ?? 0) > 0),
                            'total_count' => (int)($selectedHotel['So_Luong_Danh_Gia'] ?? 0),
                            'primary_score' => (float)($selectedHotel['Diem_Danh_Gia'] ?? 0),
                            'primary_scale' => ((float)($selectedHotel['Diem_Danh_Gia'] ?? 0) > 5.0) ? 10 : 5,
                        ];
                    $selRatingText = !empty($selRatingSum['has_reviews'])
                        ? (haFormatHotelRatingLabel((float)$selRatingSum['primary_score'], (int)$selRatingSum['total_count'], $selRatingSum['primary_scale'] ?? null) . ' ★')
                        : 'Chưa có đánh giá';
                    ?>
                    <div class="ha-field-box">
                        <div class="ha-field-lbl">Đánh giá, Phòng &amp; Tọa độ</div>
                        <div class="ha-field-val" style="display:flex;flex-wrap:wrap;gap:5px;align-items:center">
                            <span><?= e($selRatingText) ?> · <?= count($roomTypes) ?> loại phòng</span>
                            <?php if ((int)($selectedHotel['Toa_Do_Uoc_Luong'] ?? 0) === 1): ?>
                                <span class="ha-badge ha-badge--amber" style="font-size:10px;padding:1px 6px"><i class="fa-solid fa-location-crosshairs"></i> Tọa độ ước lượng</span>
                            <?php elseif (!empty($selectedHotel['Vi_Do']) && !empty($selectedHotel['Kinh_Do'])): ?>
                                <span class="ha-badge ha-badge--green" style="font-size:10px;padding:1px 6px"><i class="fa-solid fa-location-dot"></i> Tọa độ chính xác</span>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <div style="display:flex;flex-wrap:wrap;gap:8px">
                    <a href="<?= BASE_URL ?>admin/phong/?hotel_id=<?= (int)$selectedHotelId ?>" class="ha-btn ha-btn--sm ha-btn--outline"><i class="fa-solid fa-door-closed"></i> Phòng vật lý</a>
                    <a href="<?= BASE_URL ?>admin/khach-san/bao-cao.php?hotel_id=<?= (int)$selectedHotelId ?>" class="ha-btn ha-btn--sm ha-btn--outline"><i class="fa-solid fa-chart-line"></i> Báo cáo doanh thu</a>
                </div>
            </div>
        </div>
    </section>

    <!-- ═══ STRUCTURED TABS ═══ -->
    <section class="ha-card">
        <div class="ha-tabs">
            <button type="button" class="ha-tab-btn <?= $activeTab === 'overview' ? 'is-active' : '' ?>" data-ha-tab="overview" data-ha-tab-group="hotelProfile">
                <i class="fa-solid fa-circle-info"></i> Tổng quan &amp; Đối tác
            </button>
            <button type="button" class="ha-tab-btn <?= $activeTab === 'edit' ? 'is-active' : '' ?>" data-ha-tab="edit" data-ha-tab-group="hotelProfile">
                <i class="fa-solid fa-pen-to-square"></i> Chỉnh sửa &amp; Bản đồ MapLibre
            </button>
            <button type="button" class="ha-tab-btn <?= $activeTab === 'amenities' ? 'is-active' : '' ?>" data-ha-tab="amenities" data-ha-tab-group="hotelProfile">
                <i class="fa-solid fa-sliders"></i> Tiện nghi &amp; Nội quy lưu trú (<?= count($hotelAmenities) ?>)
            </button>
            <button type="button" class="ha-tab-btn <?= $activeTab === 'images' ? 'is-active' : '' ?>" data-ha-tab="images" data-ha-tab-group="hotelProfile">
                <i class="fa-regular fa-images"></i> Hình ảnh khách sạn (<?= count($hotelImages) ?>)
            </button>
            <button type="button" class="ha-tab-btn <?= $activeTab === 'policy' ? 'is-active' : '' ?>" data-ha-tab="policy" data-ha-tab-group="hotelProfile">
                <i class="fa-solid fa-hand-holding-dollar"></i> Chính sách Đặt cọc, Hủy &amp; Đổi ngày
            </button>
            <button type="button" class="ha-tab-btn <?= $activeTab === 'pin' ? 'is-active' : '' ?>" data-ha-tab="pin" data-ha-tab-group="hotelProfile">
                <i class="fa-solid fa-key"></i> PIN quản lý
                <?php if ($hotelPinState['enabled']): ?>
                    <span class="ha-badge ha-badge--green" style="font-size:10px;padding:1px 6px;margin-left:3px">Bật</span>
                <?php endif; ?>
            </button>
            <button type="button" class="ha-tab-btn <?= $activeTab === 'readiness' ? 'is-active' : '' ?>" data-ha-tab="readiness" data-ha-tab-group="hotelProfile">
                <i class="fa-solid fa-shield-halved"></i> Trạng thái Hồ sơ &amp; Hợp đồng
            </button>
        </div>

        <!-- TAB 1: OVERVIEW & PARTNER INFO (Hinh 5.24 bottom 2-col) -->
        <div data-ha-pane="overview" data-ha-tab-group="hotelProfile" style="<?= $activeTab === 'overview' ? '' : 'display:none' ?>">
            <div class="ha-grid-2" style="margin-bottom:16px">
                <div style="border:1px solid #e2e8f0;border-radius:14px;padding:16px">
                    <span class="ha-eyebrow" style="margin-bottom:6px">MÔ TẢ</span>
                    <h3 style="margin:0 0 10px;font-size:16px;font-weight:800">Giới thiệu khách sạn</h3>
                    <div class="ha-field-box" style="margin-bottom:10px">
                        <div class="ha-field-lbl">Mô tả ngắn</div>
                        <div style="font-size:13.2px;color:#334155;line-height:1.55">
                            <?= !empty($selectedHotel['Mo_Ta_Ngan']) ? e((string)$selectedHotel['Mo_Ta_Ngan']) : '<em>Chưa cập nhật mô tả ngắn.</em>' ?>
                        </div>
                    </div>
                    <?php if (!empty($selectedHotel['Mo_Ta_Chi_Tiet'])): ?>
                    <div class="ha-field-box">
                        <div class="ha-field-lbl">Mô tả chi tiết</div>
                        <div style="font-size:13px;color:#475569;line-height:1.55"><?= nl2br(e((string)$selectedHotel['Mo_Ta_Chi_Tiet'])) ?></div>
                    </div>
                    <?php endif; ?>
                </div>

                <div style="border:1px solid #e2e8f0;border-radius:14px;padding:16px">
                    <span class="ha-eyebrow ha-eyebrow--purple" style="margin-bottom:6px">ĐỐI TÁC</span>
                    <h3 style="margin:0 0 10px;font-size:16px;font-weight:800">Thông tin đối tác &amp; Hợp đồng</h3>
                    <div style="display:flex;flex-direction:column;gap:8px">
                        <div class="ha-field-box">
                            <div class="ha-field-lbl">Tên công ty / Đơn vị đối tác</div>
                            <div class="ha-field-val"><?= e((string)($partnerInfo['Ten_Cong_Ty'] ?? ($partnerInfo['Ten_Doi_Tac'] ?? 'Phân công trực tiếp cho Hotel Admin'))) ?></div>
                        </div>
                        <div class="ha-field-box">
                            <div class="ha-field-lbl">Email &amp; Số điện thoại liên hệ</div>
                            <div class="ha-field-val">
                                <?= e((string)($partnerInfo['Email_DT'] ?? currentUserEmail())) ?>
                                <?= !empty($partnerInfo['SDT_DT']) ? ' · ' . e((string)$partnerInfo['SDT_DT']) : '' ?>
                            </div>
                        </div>
                        <div class="ha-field-box">
                            <div class="ha-field-lbl">Hợp đồng &amp; Giờ nhận/trả phòng</div>
                            <div class="ha-field-val">
                                <?php if ($hotelContract): ?>
                                    HĐ <?= e((string)$hotelContract['So_Hop_Dong']) ?> <?= haRenderContractStatusBadge((string)$hotelContract['Trang_Thai_Hop_Dong']) ?>
                                <?php else: ?>
                                    Chưa gắn hợp đồng đối tác
                                <?php endif; ?>
                                <?php if ($hotelPolicyRow):
                                    $ovDcMode = (string)($hotelPolicyRow['Che_Do_Doi_Ngay'] ?? 'require_approval');
                                    $ovDcHrs  = (int)($hotelPolicyRow['Han_Xu_Ly_Doi_Ngay_Gio'] ?? 24);
                                ?>
                                    <div style="font-size:12px;color:#475569;margin-top:3px">
                                        Nhận phòng: <strong><?= e(substr((string)($hotelPolicyRow['Gio_Nhan_Phong'] ?? '14:00'), 0, 5)) ?></strong> ·
                                        Trả phòng: <strong><?= e(substr((string)($hotelPolicyRow['Gio_Tra_Phong'] ?? '12:00'), 0, 5)) ?></strong> ·
                                        Đổi ngày: <strong><?= $ovDcMode === 'instant' ? 'Đổi ngày tự động' : ('Khách sạn xét duyệt (' . $ovDcHrs . ' giờ)') ?></strong>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <div style="border:1px solid #e2e8f0;border-radius:14px;padding:16px">
                <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:10px">
                    <div style="font-size:14px;font-weight:800;color:#0f172a">
                        <i class="fa-solid fa-wand-magic-sparkles" style="color:#2563eb;margin-right:5px"></i> Tiện nghi khách sạn (<?= count($hotelAmenities) ?>)
                    </div>
                    <a href="<?= BASE_URL ?>admin/khach-san/?ma_khach_san=<?= (int)$selectedHotelId ?>&amp;tab=amenities" class="ha-btn ha-btn--sm ha-btn--soft-blue">
                        <i class="fa-solid fa-sliders"></i> Chỉnh sửa tiện nghi &amp; giờ nhận/trả phòng
                    </a>
                </div>
                <?php if (empty($hotelAmenities)): ?>
                    <p style="margin:0;color:#64748b;font-size:13px">Chưa cấu hình danh sách tiện nghi cho khách sạn này.</p>
                <?php else: ?>
                    <div class="ha-spec-chips" style="margin:0">
                        <?php foreach ($hotelAmenities as $am): ?>
                        <span class="ha-spec-chip"><i class="fa-solid fa-check" style="color:#10b981"></i> <?= e((string)$am['Ten_Tien_Nghi']) ?></span>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- TAB 2: EDIT PROFILE & MAPLIBRE COORDINATES -->
        <div data-ha-pane="edit" data-ha-tab-group="hotelProfile" style="<?= $activeTab === 'edit' ? '' : 'display:none' ?>">
            <form method="POST" action="<?= BASE_URL ?>admin/khach-san/?ma_khach_san=<?= (int)$selectedHotelId ?>&tab=edit" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:12px">
                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                <input type="hidden" name="action" value="update_hotel">
                <input type="hidden" name="ma_khach_san" value="<?= (int)$selectedHotelId ?>">

                <?php
                    $haCanonTypes = function_exists('haGetCanonicalPropertyTypes')
                        ? haGetCanonicalPropertyTypes()
                        : ['Khách sạn', 'Resort', 'Homestay', 'Biệt thự', 'Căn hộ', 'Hostel'];
                    $haCurType = trim((string)($selectedHotel['Loai_Hinh'] ?? 'Khách sạn'));
                    if ($haCurType === '') {
                        $haCurType = 'Khách sạn';
                    }
                    $haTypeOpts = $haCanonTypes;
                    if (!in_array($haCurType, $haTypeOpts, true)) {
                        $haTypeOpts[] = $haCurType;
                    }
                ?>
                <div>
                    <label class="ha-label" for="haEditHotelName">Tên khách sạn *</label>
                    <input id="haEditHotelName" type="text" name="ten_khach_san" class="ha-input" required maxlength="200" value="<?= e($selectedHotel['Ten_Khach_San']) ?>">
                </div>
                <div>
                    <label class="ha-label" for="haEditHotelTinh">Tỉnh / Thành phố *</label>
                    <select id="haEditHotelTinh" name="ma_tinh_thanh" class="ha-select">
                        <?php foreach ($tinhList as $t): ?>
                        <option value="<?= (int)$t['Ma_Tinh_Thanh'] ?>" <?= (int)$t['Ma_Tinh_Thanh'] === (int)$selectedHotel['Ma_Tinh_Thanh'] ? 'selected' : '' ?>><?= e($t['Ten_Tinh_Thanh']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="ha-label" for="haEditHotelType">Loại hình</label>
                    <select id="haEditHotelType" name="loai_hinh" class="ha-select">
                        <?php foreach ($haTypeOpts as $_lhOpt): ?>
                        <option value="<?= e($_lhOpt) ?>" <?= $haCurType === $_lhOpt ? 'selected' : '' ?>><?= e($_lhOpt) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="ha-label" for="haEditHotelStars">Hạng sao (1–5)</label>
                    <input id="haEditHotelStars" type="number" name="so_sao" class="ha-input" min="1" max="5" value="<?= (int)($selectedHotel['So_Sao'] ?? 3) ?>">
                </div>
                <div style="grid-column:1/-1">
                    <label class="ha-label" for="haEditHotelAddr">Địa chỉ *</label>
                    <input id="haEditHotelAddr" type="text" name="dia_chi" class="ha-input" required maxlength="255" value="<?= e($selectedHotel['Dia_Chi']) ?>">
                </div>
                <div>
                    <label class="ha-label" for="admInputViDo">Vĩ độ (Latitude)</label>
                    <input type="text" id="admInputViDo" name="vi_do" class="ha-input" value="<?= e((string)($selectedHotel['Vi_Do'] ?? '')) ?>" placeholder="VD: 10.776900">
                </div>
                <div>
                    <label class="ha-label" for="admInputKinhDo">Kinh độ (Longitude)</label>
                    <input type="text" id="admInputKinhDo" name="kinh_do" class="ha-input" value="<?= e((string)($selectedHotel['Kinh_Do'] ?? '')) ?>" placeholder="VD: 106.700900">
                </div>
                <div style="grid-column:1/-1">
                    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:6px">
                        <span class="ha-label" style="margin:0"><i class="fa-solid fa-map-location-dot" style="color:#2563eb"></i> Vị trí MapLibre (nhấp hoặc kéo ghim)</span>
                        <span id="admMapPickerStatus" style="font-size:12px;color:#0284c7;font-weight:700"></span>
                    </div>
                    <div id="admHotelMapPicker" style="width:100%;height:280px;border-radius:12px;border:1.5px solid #cbd5e1;overflow:hidden;background:#f1f5f9"></div>
                </div>
                <div style="grid-column:1/-1">
                    <label class="ha-label" for="haEditHotelShortDesc">Mô tả ngắn</label>
                    <input id="haEditHotelShortDesc" type="text" name="mo_ta_ngan" class="ha-input" maxlength="500" value="<?= e((string)($selectedHotel['Mo_Ta_Ngan'] ?? '')) ?>">
                </div>
                <div style="grid-column:1/-1">
                    <label class="ha-label" for="haEditHotelLongDesc">Mô tả chi tiết</label>
                    <textarea id="haEditHotelLongDesc" name="mo_ta_chi_tiet" class="ha-textarea" rows="3"><?= e((string)($selectedHotel['Mo_Ta_Chi_Tiet'] ?? '')) ?></textarea>
                </div>
                <div style="grid-column:1/-1;display:flex;justify-content:flex-end">
                    <button type="submit" class="ha-btn ha-btn--primary"><i class="fa-solid fa-floppy-disk"></i> Lưu thông tin khách sạn</button>
                </div>
            </form>
        </div>

        <!-- TAB 2B: HOTEL AMENITIES & STAY POLICY EDITOR (WR-HA-009) -->
        <?php
            $haAllAmenities = isset($allAmenitiesCatalog) && is_array($allAmenitiesCatalog) ? $allAmenitiesCatalog : [];
            $haSelAmMap     = isset($selectedAmenityMap) && is_array($selectedAmenityMap) ? $selectedAmenityMap : [];
            $haHotelAms     = array_values(array_filter($haAllAmenities, static fn(array $a): bool => ($a['Loai_Tien_Nghi'] ?? 'hotel') === 'hotel'));
            $haRoomAms      = array_values(array_filter($haAllAmenities, static fn(array $a): bool => ($a['Loai_Tien_Nghi'] ?? 'hotel') !== 'hotel'));
            $haCheckinTime  = substr((string)($hotelPolicyRow['Gio_Nhan_Phong'] ?? '14:00:00'), 0, 5);
            $haCheckoutTime = substr((string)($hotelPolicyRow['Gio_Tra_Phong'] ?? '12:00:00'), 0, 5);
        ?>
        <div id="hotelAmenitiesPolicyCard" data-ha-pane="amenities" data-ha-tab-group="hotelProfile" style="<?= $activeTab === 'amenities' ? '' : 'display:none' ?>">
            <form method="POST" action="<?= BASE_URL ?>admin/khach-san/?ma_khach_san=<?= (int)$selectedHotelId ?>&amp;tab=amenities#hotelAmenitiesPolicyCard" style="display:flex;flex-direction:column;gap:16px">
                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                <input type="hidden" name="action" value="save_hotel_amenities_policy">
                <input type="hidden" name="ma_khach_san" value="<?= (int)$selectedHotelId ?>">

                <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:12px;padding:14px">
                    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:10px">
                        <div style="font-size:13.5px;font-weight:800;color:#0f172a">
                            <i class="fa-solid fa-hotel" style="color:#2563eb;margin-right:5px"></i> Tiện nghi chung khách sạn (<?= count($haHotelAms) ?>)
                        </div>
                        <div style="display:flex;gap:6px">
                            <button type="button" class="ha-btn ha-btn--sm ha-btn--soft" data-ha-amenity-toggle="all">Chọn tất cả</button>
                            <button type="button" class="ha-btn ha-btn--sm ha-btn--outline" data-ha-amenity-toggle="none">Bỏ chọn</button>
                        </div>
                    </div>
                    <?php if (empty($haAllAmenities)): ?>
                        <p style="margin:0;color:#64748b;font-size:13px">Danh mục tiện nghi hiện chưa có mục nào đang hoạt động.</p>
                    <?php else: ?>
                    <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(190px,1fr));gap:8px">
                        <?php foreach ($haHotelAms as $am):
                            $amId = (int)$am['Ma_Tien_Nghi'];
                            $isOn = isset($haSelAmMap[$amId]);
                        ?>
                        <label style="display:flex;align-items:center;gap:8px;padding:8px 10px;border-radius:9px;border:1px solid <?= $isOn ? '#93c5fd' : '#e2e8f0' ?>;background:<?= $isOn ? '#eff6ff' : '#fff' ?>;font-size:12.6px;font-weight:600;color:#1e293b;cursor:pointer">
                            <input type="checkbox" name="tien_nghi_ids[]" value="<?= $amId ?>" <?= $isOn ? 'checked' : '' ?>>
                            <span><?= e((string)$am['Ten_Tien_Nghi']) ?></span>
                        </label>
                        <?php endforeach; ?>
                    </div>
                    <?php if (!empty($haRoomAms)): ?>
                    <div style="font-size:13.5px;font-weight:800;color:#0f172a;margin:14px 0 8px">
                        <i class="fa-solid fa-bed" style="color:#2563eb;margin-right:5px"></i> Tiện nghi phòng nổi bật (<?= count($haRoomAms) ?>)
                    </div>
                    <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(190px,1fr));gap:8px">
                        <?php foreach ($haRoomAms as $am):
                            $amId = (int)$am['Ma_Tien_Nghi'];
                            $isOn = isset($haSelAmMap[$amId]);
                        ?>
                        <label style="display:flex;align-items:center;gap:8px;padding:8px 10px;border-radius:9px;border:1px solid <?= $isOn ? '#93c5fd' : '#e2e8f0' ?>;background:<?= $isOn ? '#eff6ff' : '#fff' ?>;font-size:12.6px;font-weight:600;color:#1e293b;cursor:pointer">
                            <input type="checkbox" name="tien_nghi_ids[]" value="<?= $amId ?>" <?= $isOn ? 'checked' : '' ?>>
                            <span><?= e((string)$am['Ten_Tien_Nghi']) ?></span>
                        </label>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                    <?php endif; ?>
                </div>

                <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:12px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:12px;padding:14px">
                    <div>
                        <label class="ha-label" for="haAmCheckin">Giờ nhận phòng (Check-in) *</label>
                        <input id="haAmCheckin" type="time" name="gio_nhan_phong" required value="<?= e($haCheckinTime) ?>" class="ha-input">
                    </div>
                    <div>
                        <label class="ha-label" for="haAmCheckout">Giờ trả phòng (Check-out) *</label>
                        <input id="haAmCheckout" type="time" name="gio_tra_phong" required value="<?= e($haCheckoutTime) ?>" class="ha-input">
                    </div>
                    <div style="grid-column:1/-1">
                        <label class="ha-label" for="haAmChild">Chính sách trẻ em &amp; giường phụ</label>
                        <textarea id="haAmChild" name="chinh_sach_tre_em" rows="2" maxlength="1000" class="ha-textarea" placeholder="VD: Trẻ em dưới 6 tuổi miễn phí ngủ chung giường với bố mẹ..."><?= e((string)($hotelPolicyRow['Chinh_Sach_Tre_Em'] ?? '')) ?></textarea>
                    </div>
                    <div>
                        <label class="ha-label" for="haAmPet">Chính sách thú cưng</label>
                        <textarea id="haAmPet" name="chinh_sach_thu_cung" rows="2" maxlength="1000" class="ha-textarea" placeholder="VD: Không cho phép mang thú cưng."><?= e((string)($hotelPolicyRow['Chinh_Sach_Thu_Cung'] ?? '')) ?></textarea>
                    </div>
                    <div>
                        <label class="ha-label" for="haAmSmoke">Chính sách hút thuốc</label>
                        <textarea id="haAmSmoke" name="chinh_sach_hut_thuoc" rows="2" maxlength="1000" class="ha-textarea" placeholder="VD: Không hút thuốc trong phòng nghỉ."><?= e((string)($hotelPolicyRow['Chinh_Sach_Hut_Thuoc'] ?? '')) ?></textarea>
                    </div>
                    <div style="grid-column:1/-1">
                        <label class="ha-label" for="haAmOther">Quy định lưu trú khác</label>
                        <textarea id="haAmOther" name="quy_dinh_khac" rows="2" maxlength="2000" class="ha-textarea" placeholder="VD: Xuất trình CCCD/Hộ chiếu khi nhận phòng..."><?= e((string)($hotelPolicyRow['Quy_Dinh_Khac'] ?? '')) ?></textarea>
                    </div>
                    <div style="grid-column:1/-1;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px">
                        <span style="font-size:12.2px;color:#475569"><i class="fa-solid fa-circle-info" style="color:#0284c7"></i> Thay đổi tiện nghi &amp; nội quy lưu trú có hiệu lực ngay và không làm thay đổi trạng thái xác minh đặt cọc.</span>
                        <button type="submit" class="ha-btn ha-btn--primary ha-btn--sm"><i class="fa-solid fa-floppy-disk"></i> Lưu tiện nghi &amp; nội quy</button>
                    </div>
                </div>
            </form>
        </div>

        <!-- TAB 3: HOTEL IMAGES (Preserves 100% of BC155 FileReader Live Preview & CRUD) -->
        <div id="hotelImagesCard" data-ha-pane="images" data-ha-tab-group="hotelProfile" style="<?= $activeTab === 'images' ? '' : 'display:none' ?>">
            <form method="POST" enctype="multipart/form-data" action="<?= BASE_URL ?>admin/khach-san/?ma_khach_san=<?= (int)$selectedHotelId ?>&tab=images#hotelImagesCard"
                  style="display:flex;flex-wrap:wrap;gap:10px;align-items:center;background:#f8fafc;border:1px solid #e2e8f0;border-radius:12px;padding:14px;margin-bottom:16px">
                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                <input type="hidden" name="action" value="upload_hotel_image">
                <input type="hidden" name="ma_khach_san" value="<?= (int)$selectedHotelId ?>">
                <label for="inpHotelImageFile" class="sr-only">Chọn tệp hình ảnh khách sạn</label>
                <input type="file" id="inpHotelImageFile" name="hotel_image_file" accept=".jpg,.jpeg,.png,.webp" required style="font-size:13px">
                <label style="display:inline-flex;align-items:center;gap:6px;font-size:13px;font-weight:700;color:#334155;cursor:pointer">
                    <input type="checkbox" name="la_anh_chinh" value="1" <?= empty($hotelImages) ? 'checked' : '' ?>>
                    <span>Đặt làm ảnh đại diện chính</span>
                </label>
                <button type="submit" class="ha-btn ha-btn--primary ha-btn--sm"><i class="fa-solid fa-upload"></i> Tải ảnh lên</button>
                <div id="hotelUploadPreviewBox" style="display:none;width:100%;margin-top:8px;padding:10px;background:#fff;border:1.5px dashed #2563eb;border-radius:10px;align-items:center;gap:12px">
                    <img id="hotelUploadPreviewImg" src="<?= e(haGetTransparentImagePlaceholderUri()) ?>" alt="Xem trước ảnh tải lên" style="width:128px;height:84px;object-fit:cover;border-radius:8px;border:1px solid #cbd5e1">
                    <div style="font-size:12.5px;color:#334155">
                        <div style="font-weight:800;color:#2563eb"><i class="fa-solid fa-eye"></i> Xem trước ảnh trước khi lưu:</div>
                        <div id="hotelUploadPreviewMeta" style="color:#475569;margin-top:2px"></div>
                    </div>
                </div>
            </form>
            <script<?= function_exists('boCspNonceAttr') ? boCspNonceAttr() : (function_exists('boCspNonce') ? ' nonce="' . htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') . '"' : '') ?>>
            function previewHotelUploadImage(inp) {
                var box = document.getElementById('hotelUploadPreviewBox');
                var img = document.getElementById('hotelUploadPreviewImg');
                var meta = document.getElementById('hotelUploadPreviewMeta');
                if (!box || !img || !inp.files || !inp.files[0]) { if (box) box.style.display = 'none'; return; }
                var f = inp.files[0];
                var reader = new FileReader();
                reader.onload = function (ev) {
                    img.src = ev.target.result;
                    if (meta) meta.textContent = f.name + ' (' + Math.round(f.size / 1024) + ' KB · ' + (f.type || 'image') + ')';
                    box.style.display = 'flex';
                };
                reader.readAsDataURL(f);
            }
            (function () {
                var inp = document.getElementById('inpHotelImageFile');
                if (inp) {
                    inp.addEventListener('change', function () {
                        previewHotelUploadImage(this);
                    });
                }
            })();
            </script>

            <?php if (empty($hotelImages)): ?>
            <div class="ha-empty">
                <i class="fa-regular fa-image"></i>
                <div>Khách sạn hiện chưa có hình ảnh nào. Hãy tải ảnh đại diện ở biểu mẫu phía trên.</div>
            </div>
            <?php else: ?>
            <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(210px,1fr));gap:12px">
                <?php foreach ($hotelImages as $imgItem):
                    $isPrim = ((int)$imgItem['La_Anh_Chinh'] === 1);
                ?>
                <div style="border:<?= $isPrim ? '2px solid #2563eb' : '1px solid #e2e8f0' ?>;border-radius:12px;overflow:hidden;background:#fff">
                    <div style="position:relative;height:132px;background:#f1f5f9">
                        <?php if (!empty($imgItem['_exists'])): ?>
                            <img src="<?= e($imgItem['_url']) ?>" alt="Ảnh #<?= (int)$imgItem['Ma_Anh'] ?>" style="width:100%;height:100%;object-fit:cover;display:block">
                        <?php else: ?>
                            <?= haRenderMissingImagePlaceholder('Tệp ảnh không tồn tại', '', 'sm') ?>
                        <?php endif; ?>
                        <?php if ($isPrim): ?>
                            <span class="ha-badge ha-badge--blue" style="position:absolute;top:8px;left:8px">Ảnh chính</span>
                        <?php endif; ?>
                    </div>
                    <div style="padding:10px;font-size:11.8px;color:#475569">
                        <div style="white-space:nowrap;overflow:hidden;text-overflow:ellipsis;margin-bottom:8px"><code>#<?= (int)$imgItem['Ma_Anh'] ?></code> · <?= e(basename((string)$imgItem['Duong_Dan_Anh'])) ?></div>
                        <div style="display:flex;gap:6px;flex-wrap:wrap">
                            <?php if (!$isPrim): ?>
                            <form method="POST" action="<?= BASE_URL ?>admin/khach-san/?ma_khach_san=<?= (int)$selectedHotelId ?>&tab=images#hotelImagesCard">
                                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                <input type="hidden" name="action" value="set_primary_hotel_image">
                                <input type="hidden" name="ma_khach_san" value="<?= (int)$selectedHotelId ?>">
                                <input type="hidden" name="ma_anh" value="<?= (int)$imgItem['Ma_Anh'] ?>">
                                <button type="submit" class="ha-btn ha-btn--sm ha-btn--soft-blue">Đặt ảnh chính</button>
                            </form>
                            <?php endif; ?>
                            <?php if (count($hotelImages) > 1): ?>
                            <form method="POST" action="<?= BASE_URL ?>admin/khach-san/?ma_khach_san=<?= (int)$selectedHotelId ?>&tab=images#hotelImagesCard">
                                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                <input type="hidden" name="action" value="delete_hotel_image">
                                <input type="hidden" name="ma_khach_san" value="<?= (int)$selectedHotelId ?>">
                                <input type="hidden" name="ma_anh" value="<?= (int)$imgItem['Ma_Anh'] ?>">
                                <button type="submit" class="ha-btn ha-btn--sm ha-btn--soft-danger" data-ha-confirm-title="Xóa ảnh khách sạn" data-ha-confirm="Xóa hình ảnh #<?= (int)$imgItem['Ma_Anh'] ?> khỏi khách sạn?">Xóa</button>
                            </form>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>

        <!-- TAB 4: DEPOSIT & CANCEL POLICY -->
        <div id="depositPolicyCard" data-ha-pane="policy" data-ha-tab-group="hotelProfile" style="<?= $activeTab === 'policy' ? '' : 'display:none' ?>">
            <?php if ($hotelDepPolicy):
                $dpMode = (string)$hotelDepPolicy['mode'];
            ?>
            <form method="POST" action="<?= BASE_URL ?>admin/khach-san/?ma_khach_san=<?= (int)$selectedHotelId ?>&tab=policy"
                  style="display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:12px">
                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                <input type="hidden" name="action" value="save_deposit_policy">
                <input type="hidden" name="ma_khach_san" value="<?= (int)$selectedHotelId ?>">
                <input type="hidden" name="trang_thai_xac_minh_chinh_sach" value="cho_duyet">

                <div>
                    <label class="ha-label" for="haSelDepMode">Chế độ đặt cọc / thanh toán *</label>
                    <select id="haSelDepMode" name="loai_chinh_sach_thanh_toan" class="ha-select">
                        <option value="unverified" <?= $dpMode === 'unverified' ? 'selected' : '' ?>>Chưa xác minh</option>
                        <option value="no_deposit" <?= $dpMode === 'no_deposit' ? 'selected' : '' ?>>Không yêu cầu đặt cọc (0 đ)</option>
                        <option value="deposit_percent" <?= $dpMode === 'deposit_percent' ? 'selected' : '' ?>>Đặt cọc theo % tổng đơn</option>
                        <option value="deposit_fixed" <?= $dpMode === 'deposit_fixed' ? 'selected' : '' ?>>Đặt cọc cố định (VNĐ)</option>
                        <option value="prepay_100" <?= $dpMode === 'prepay_100' ? 'selected' : '' ?>>Thanh toán trước 100%</option>
                    </select>
                </div>
                <div id="haWrapPct" style="display:<?= $dpMode === 'deposit_percent' ? 'block' : 'none' ?>">
                    <label class="ha-label" for="haInpDepPct">Tỷ lệ cọc (1–99%)</label>
                    <input id="haInpDepPct" type="number" step="0.5" min="1" max="99" name="ty_le_coc" class="ha-input" value="<?= e($hotelDepPolicy['deposit_percent'] !== null ? (string)$hotelDepPolicy['deposit_percent'] : '') ?>">
                </div>
                <div id="haWrapFix" style="display:<?= $dpMode === 'deposit_fixed' ? 'block' : 'none' ?>">
                    <label class="ha-label" for="haInpDepFix">Tiền cọc cố định (VNĐ)</label>
                    <input id="haInpDepFix" type="number" step="1000" min="10000" name="so_tien_coc_co_dinh" class="ha-input" value="<?= e($hotelDepPolicy['deposit_fixed'] !== null ? (string)(int)$hotelDepPolicy['deposit_fixed'] : '') ?>">
                </div>
                <div>
                    <label class="ha-label" for="haSelCollectTiming">Điều kiện thu tiền</label>
                    <select id="haSelCollectTiming" name="dieu_kien_thu_tien" class="ha-select">
                        <option value="after_hotel_confirm" <?= $hotelDepPolicy['collect_timing'] === 'after_hotel_confirm' ? 'selected' : '' ?>>Sau khi KS xác nhận</option>
                        <option value="immediate_hold" <?= $hotelDepPolicy['collect_timing'] === 'immediate_hold' ? 'selected' : '' ?>>Thu ngay khi giữ chỗ</option>
                        <option value="at_checkin" <?= $hotelDepPolicy['collect_timing'] === 'at_checkin' ? 'selected' : '' ?>>Thu khi nhận phòng</option>
                    </select>
                </div>
                <div>
                    <label class="ha-label" for="haInpDepDeadline">Hạn thanh toán cọc (phút)</label>
                    <input id="haInpDepDeadline" type="number" min="5" max="2880" name="thoi_han_thanh_toan_coc_phut" class="ha-input" value="<?= (int)$hotelDepPolicy['payment_deadline_minutes'] ?>">
                </div>
                <div>
                    <label class="ha-label" for="haSelBalanceTiming">Thanh toán phần còn lại</label>
                    <select id="haSelBalanceTiming" name="thoi_diem_thanh_toan_con_lai" class="ha-select">
                        <option value="at_checkin" <?= $hotelDepPolicy['balance_timing'] === 'at_checkin' ? 'selected' : '' ?>>Khi nhận phòng</option>
                        <option value="before_checkin_24h" <?= $hotelDepPolicy['balance_timing'] === 'before_checkin_24h' ? 'selected' : '' ?>>Trước check-in 24h</option>
                        <option value="not_applicable" <?= $hotelDepPolicy['balance_timing'] === 'not_applicable' ? 'selected' : '' ?>>Không áp dụng</option>
                    </select>
                </div>
                <div>
                    <label class="ha-label" for="haInpFreeCancelHours">Hủy miễn phí trước (giờ)</label>
                    <div style="display:flex;gap:8px;align-items:center">
                        <input id="haChkFreeCancel" type="checkbox" name="cho_phep_huy_mien_phi" value="1" aria-label="Cho phép hủy miễn phí" <?= $hotelDepPolicy['free_cancel_allowed'] ? 'checked' : '' ?>>
                        <input id="haInpFreeCancelHours" type="number" min="0" max="720" name="so_gio_truoc_checkin_mien_phi" class="ha-input" value="<?= (int)$hotelDepPolicy['free_cancel_hours'] ?>">
                    </div>
                </div>
                <div>
                    <label class="ha-label" for="haInpLateRefundPct">% Hoàn tiền sau hạn</label>
                    <input id="haInpLateRefundPct" type="number" step="5" min="0" max="100" name="ty_le_hoan_sau_han" class="ha-input" value="<?= e((string)$hotelDepPolicy['late_refund_percent']) ?>">
                </div>
                <div style="grid-column:1/-1">
                    <label class="ha-label" for="haInpCancelDesc">Mô tả chính sách hủy hiển thị cho khách</label>
                    <input id="haInpCancelDesc" type="text" name="chinh_sach_huy" class="ha-input" maxlength="500" value="<?= e($hotelDepPolicy['cancel_text']) ?>">
                </div>
                <div style="grid-column:1/-1;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px">
                    <span style="font-size:12.4px;color:#475569">Đang áp dụng: <strong><?= e($hotelDepPolicy['raw_mode_label'] ?? $hotelDepPolicy['mode_label']) ?></strong> · <?= e($hotelDepPolicy['cancel_summary']) ?></span>
                    <button type="submit" class="ha-btn ha-btn--primary ha-btn--sm"><i class="fa-solid fa-floppy-disk"></i> Gửi cập nhật chính sách</button>
                </div>
            </form>
            <?php endif; ?>

            <!-- [BC174 / WR-POST-006] Chính sách Đổi ngày lưu trú (CHINHSACH_KHACHSAN.Che_Do_Doi_Ngay & Han_Xu_Ly_Doi_Ngay_Gio) -->
            <?php
                $curDateChangeMode  = (string)($hotelPolicyRow['Che_Do_Doi_Ngay'] ?? 'require_approval');
                if (!in_array($curDateChangeMode, ['require_approval', 'instant'], true)) {
                    $curDateChangeMode = 'require_approval';
                }
                $curDateChangeHours = (int)($hotelPolicyRow['Han_Xu_Ly_Doi_Ngay_Gio'] ?? 24);
                if ($curDateChangeHours < 1 || $curDateChangeHours > 168) {
                    $curDateChangeHours = 24;
                }
            ?>
            <div id="haDateChangePolicyBox" style="margin-top:18px;padding:16px;border:1px solid #cbd5e1;border-radius:14px;background:#f8fafc">
                <div style="display:flex;justify-content:space-between;align-items:flex-start;flex-wrap:wrap;gap:10px;margin-bottom:12px">
                    <div>
                        <span class="ha-eyebrow"><i class="fa-solid fa-calendar-days"></i> CHÍNH SÁCH ĐỔI NGÀY LƯU TRÚ</span>
                        <h3 style="margin:4px 0 4px;font-size:15.5px;font-weight:800;color:#0f172a">Chế độ xử lý yêu cầu đổi ngày đặt phòng</h3>
                        <p style="margin:0;font-size:12.4px;color:#475569">
                            Các khách sạn xác minh mặc định áp dụng <strong>Cần khách sạn xét duyệt</strong> để kiểm soát tồn phòng &amp; chênh lệch giá trước khi xác nhận. Bạn có thể chuyển sang <strong>Đổi ngày tự động</strong> nếu muốn hệ thống duyệt ngay khi còn phòng trống.
                        </p>
                    </div>
                    <span class="ha-badge <?= $curDateChangeMode === 'require_approval' ? 'ha-badge--blue' : 'ha-badge--green' ?>">
                        <?= $curDateChangeMode === 'require_approval'
                            ? ('Cần KS xét duyệt · Hạn ' . $curDateChangeHours . ' giờ')
                            : 'Đổi ngày tự động' ?>
                    </span>
                </div>
                <form method="POST" action="<?= BASE_URL ?>admin/khach-san/?ma_khach_san=<?= (int)$selectedHotelId ?>&amp;tab=policy#haDateChangePolicyBox"
                      style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:12px;background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:14px">
                    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                    <input type="hidden" name="action" value="save_date_change_policy">
                    <input type="hidden" name="ma_khach_san" value="<?= (int)$selectedHotelId ?>">

                    <div style="grid-column:1 / -1;min-width:0">
                        <label class="ha-label" for="haSelDateChangeMode">Chế độ xử lý đổi ngày *</label>
                        <select id="haSelDateChangeMode" name="che_do_doi_ngay" class="ha-select" style="width:100%">
                            <option value="require_approval" <?= $curDateChangeMode === 'require_approval' ? 'selected' : '' ?>>Cần KS xét duyệt trước khi hiệu lực</option>
                            <option value="instant" <?= $curDateChangeMode === 'instant' ? 'selected' : '' ?>>Đổi ngày tự động (không cần chờ duyệt)</option>
                        </select>
                    </div>
                    <div style="min-width:0">
                        <label class="ha-label" for="haInpDateChangeHours">Hạn khách sạn xử lý yêu cầu (giờ, 1–168) *</label>
                        <input id="haInpDateChangeHours" type="number" name="han_xu_ly_doi_ngay_gio" min="1" max="168" required class="ha-input" value="<?= $curDateChangeHours ?>">
                    </div>
                    <div style="grid-column:1 / -1;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px">
                        <span style="font-size:12px;color:#64748b">
                            <i class="fa-solid fa-circle-info" style="color:#64748b"></i>
                            Quá hạn <strong><?= $curDateChangeHours ?> giờ</strong> chưa xét duyệt, yêu cầu đang chờ sẽ tự chuyển trạng thái hết hạn mà không làm thay đổi tồn phòng.
                        </span>
                        <button type="submit" class="ha-btn ha-btn--primary ha-btn--sm">
                            <i class="fa-solid fa-floppy-disk"></i> Lưu chính sách đổi ngày
                        </button>
                    </div>
                </form>
            </div>
        </div>

        <!-- TAB 5: MANAGER PIN SECURITY (WR-HA-002) -->
        <div id="hotelManagerPinCard" data-ha-pane="pin" data-ha-tab-group="hotelProfile" style="<?= $activeTab === 'pin' ? '' : 'display:none' ?>">
            <div style="border:1px solid #cbd5e1;border-radius:14px;padding:16px;background:#f8fafc">
                <div style="display:flex;justify-content:space-between;align-items:flex-start;flex-wrap:wrap;gap:10px;margin-bottom:14px">
                    <div>
                        <span class="ha-eyebrow"><i class="fa-solid fa-shield-halved"></i> BẢO MẬT TRUY CẬP CƠ SỞ</span>
                        <h3 style="margin:4px 0 4px;font-size:16px;font-weight:800;color:#0f172a">Cấu hình PIN quản lý khách sạn</h3>
                        <p style="margin:0;font-size:12.6px;color:#475569">
                            Khi kích hoạt, hệ thống yêu cầu nhập mã PIN 4–8 chữ số (mã hóa bảo mật riêng cho từng khách sạn) mỗi khi chọn hoặc chuyển sang quản lý khách sạn này. Mặc định tắt để không ảnh hưởng quy trình thông thường.
                        </p>
                    </div>
                    <div style="display:flex;flex-direction:column;align-items:flex-end;gap:4px">
                        <span class="ha-badge <?= $hotelPinState['enabled'] ? 'ha-badge--green' : 'ha-badge--slate' ?>">
                            <i class="fa-solid <?= $hotelPinState['enabled'] ? 'fa-lock' : 'fa-lock-open' ?>"></i>
                            <?= $hotelPinState['enabled'] ? 'Đang bật xác thực PIN' : 'Đang tắt yêu cầu PIN' ?>
                        </span>
                        <?php if (!empty($hotelPinState['updated_at'])): ?>
                        <span style="font-size:11.2px;color:#64748b">Cập nhật PIN: <?= e(haFormatDateTime((string)$hotelPinState['updated_at'])) ?></span>
                        <?php endif; ?>
                    </div>
                </div>

                <form method="POST" action="<?= BASE_URL ?>admin/khach-san/?ma_khach_san=<?= (int)$selectedHotelId ?>&amp;tab=pin#hotelManagerPinCard"
                      style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:12px;background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:14px">
                    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                    <input type="hidden" name="action" value="save_hotel_manager_pin">
                    <input type="hidden" name="ma_khach_san" value="<?= (int)$selectedHotelId ?>">

                    <div style="grid-column:1 / -1">
                        <label style="display:inline-flex;align-items:center;gap:8px;font-size:13.2px;font-weight:700;color:#0f172a;cursor:pointer">
                            <input type="checkbox" name="yeu_cau_pin_quan_ly" value="1" <?= $hotelPinState['enabled'] ? 'checked' : '' ?>>
                            <span>Bật yêu cầu nhập mã PIN quản lý khi truy cập khách sạn #<?= (int)$selectedHotelId ?></span>
                        </label>
                    </div>

                    <div>
                        <label class="ha-label" for="haPinInput">Mã PIN mới (4–8 chữ số)<?= $hotelPinState['has_hash'] ? ' — để trống nếu giữ nguyên' : ' *' ?></label>
                        <input id="haPinInput" type="password" name="ma_pin_quan_ly" inputmode="numeric" pattern="\d{4,8}" minlength="4" maxlength="8" autocomplete="new-password" class="ha-input" placeholder="VD: 246810">
                    </div>

                    <div>
                        <label class="ha-label" for="haPinConfirm">Nhập lại mã PIN mới</label>
                        <input id="haPinConfirm" type="password" name="ma_pin_quan_ly_confirm" inputmode="numeric" pattern="\d{4,8}" minlength="4" maxlength="8" autocomplete="new-password" class="ha-input" placeholder="Nhập lại mã PIN 4–8 chữ số">
                    </div>

                    <div style="grid-column:1 / -1">
                        <label class="ha-label" for="haPinCurPw">Mật khẩu tài khoản hiện tại (bắt buộc để xác nhận) *</label>
                        <input id="haPinCurPw" type="password" name="current_password" required autocomplete="current-password" class="ha-input" placeholder="Nhập mật khẩu đăng nhập tài khoản Hotel Admin của bạn...">
                    </div>

                    <div style="grid-column:1 / -1;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px">
                        <span style="font-size:12px;color:#64748b">
                            <i class="fa-solid fa-circle-info" style="color:#0284c7"></i>
                            Trạng thái mã PIN: <strong><?= $hotelPinState['has_hash'] ? 'Đã thiết lập mã PIN được băm an toàn' : 'Chưa thiết lập mã PIN' ?></strong>. Sai quá 5 lần sẽ tự động khóa 15 phút.
                        </span>
                        <button type="submit" class="ha-btn ha-btn--primary ha-btn--sm">
                            <i class="fa-solid fa-floppy-disk"></i> Lưu cấu hình PIN quản lý
                        </button>
                    </div>
                </form>
            </div>
        </div>

        <!-- TAB 6: READINESS & CONTRACT STATUS (BC176 13-Step Partner Sellability Checklist) -->
        <div data-ha-pane="readiness" data-ha-tab-group="hotelProfile" style="<?= $activeTab === 'readiness' ? '' : 'display:none' ?>">
            <?php if ($sellChecklist && !empty($sellChecklist['found']) && empty($sellChecklist['is_hidden_demo'])): ?>
            <div style="background:#ffffff;border:1px solid #cbd5e1;border-radius:14px;padding:16px;margin-bottom:16px">
                <div style="display:flex;justify-content:space-between;align-items:flex-start;flex-wrap:wrap;gap:10px;margin-bottom:12px">
                    <div>
                        <span class="ha-eyebrow"><i class="fa-solid fa-list-check"></i> CHECKLIST 13 BƯỚC SẴN SÀNG MỞ BÁN ĐỐI TÁC</span>
                        <h3 style="margin:4px 0 4px;font-size:16px;font-weight:800;color:#0f172a">
                            Tiến độ sẵn sàng: <?= (int)$sellChecklist['passed_count'] ?>/13 bước đạt
                        </h3>
                        <p style="margin:0;font-size:12.4px;color:#475569">
                            Phân tách thẩm quyền: <strong>Hotel Admin</strong> hoàn thiện Bước 1–11 (<?= (int)$sellChecklist['hotel_admin_steps_done'] ?>/11 đạt) ·
                            <strong>Admin Tổng</strong> thẩm định &amp; kích hoạt Bước 12–13 (<?= (int)$sellChecklist['admin_steps_done'] ?>/2 đạt).
                            Hệ thống tuyệt đối không tự động mở bán bất kỳ cơ sở nào.
                        </p>
                    </div>
                    <div style="display:flex;flex-wrap:wrap;gap:6px;align-items:center">
                        <?php if (!empty($sellChecklist['is_internal_operational'])): ?>
                            <span class="ha-badge ha-badge--blue"><i class="fa-solid fa-building-shield"></i> Vận hành nội bộ</span>
                        <?php endif; ?>
                        <span class="ha-badge <?= e((string)$sellChecklist['overall_badge_cls']) ?>"><?= e((string)$sellChecklist['overall_label']) ?></span>
                        <span class="ha-badge <?= (int)$sellChecklist['hard_blocker_count'] > 0 ? 'ha-badge--red' : 'ha-badge--green' ?>">
                            Chặn cứng: <?= (int)$sellChecklist['hard_blocker_count'] ?>
                        </span>
                        <span class="ha-badge <?= (int)$sellChecklist['warning_count'] > 0 ? 'ha-badge--amber' : 'ha-badge--slate' ?>">
                            Khuyến nghị: <?= (int)$sellChecklist['warning_count'] ?>
                        </span>
                    </div>
                </div>

                <details open style="border:1px solid #e2e8f0;border-radius:10px;padding:10px 12px;background:#f8fafc">
                    <summary style="cursor:pointer;font-size:13px;font-weight:700;color:#0f172a;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;list-style:none">
                        <span><i class="fa-solid fa-clipboard-check" style="color:#0284c7"></i> Chi tiết từng bước (1–13) — Chặn cứng vs Khuyến nghị</span>
                        <span style="font-size:11.6px;color:#64748b">Nhấn để thu gọn / mở rộng</span>
                    </summary>
                    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%, 265px),1fr));gap:9px;margin-top:10px">
                        <?php foreach ($sellChecklist['steps'] as $stItem):
                            $isOk    = !empty($stItem['passed']);
                            $isBlock = (!$isOk && ($stItem['severity'] ?? '') === 'hard_blocker');
                            $bdColor = $isOk ? '#bbf7d0' : ($isBlock ? '#fecaca' : '#fde68a');
                            $bgColor = $isOk ? '#ffffff' : ($isBlock ? '#fef2f2' : '#fffbeb');
                            $icColor = $isOk ? '#15803d' : ($isBlock ? '#b91c1c' : '#b45309');
                            $icClass = $isOk ? 'fa-circle-check' : ($isBlock ? 'fa-circle-xmark' : 'fa-triangle-exclamation');
                        ?>
                        <div style="padding:10px 12px;border-radius:10px;border:1px solid <?= $bdColor ?>;background:<?= $bgColor ?>">
                            <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:6px;margin-bottom:4px">
                                <div style="font-size:12.4px;font-weight:800;color:<?= $icColor ?>">
                                    <i class="fa-solid <?= $icClass ?>"></i>
                                    B<?= (int)$stItem['step_no'] ?>. <?= e((string)$stItem['title']) ?>
                                </div>
                                <span class="ha-badge <?= ($stItem['owner_role'] ?? '') === 'admin' ? 'ha-badge--slate' : 'ha-badge--blue' ?>" style="font-size:9.8px;padding:1px 5px;white-space:nowrap">
                                    <?= e((string)$stItem['owner_label']) ?>
                                </span>
                            </div>
                            <div style="font-size:11.8px;color:#334155;line-height:1.45"><?= e((string)$stItem['detail']) ?></div>
                            <div style="display:flex;justify-content:space-between;align-items:center;margin-top:6px;gap:6px">
                                <span style="font-size:10.5px;font-weight:700;color:<?= $icColor ?>">
                                    <?= $isOk ? 'Đạt chuẩn' : ($isBlock ? 'Chặn cứng mở bán' : 'Cảnh báo khuyến nghị') ?>
                                </span>
                                <?php if (!$isOk && ($stItem['owner_role'] ?? '') === 'hotel_admin' && !empty($stItem['action_url'])): ?>
                                <a href="<?= e((string)$stItem['action_url']) ?>" style="font-size:11px;font-weight:700;color:#0284c7;text-decoration:none">Bổ sung &rarr;</a>
                                <?php endif; ?>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </details>
            </div>
            <?php endif; ?>

            <?php if ($readiness): ?>
            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(230px,1fr));gap:10px;margin-bottom:14px">
                <?php foreach ($readiness['checks'] as $ck): ?>
                <div style="padding:12px;border-radius:12px;border:1px solid <?= $ck['passed'] ? '#bbf7d0' : '#fde68a' ?>;background:<?= $ck['passed'] ? '#f0fdf4' : '#fffbeb' ?>">
                    <div style="font-size:12.5px;font-weight:800;color:<?= $ck['passed'] ? '#15803d' : '#b45309' ?>;margin-bottom:4px">
                        <i class="fa-solid <?= $ck['passed'] ? 'fa-circle-check' : 'fa-triangle-exclamation' ?>"></i> <?= e($ck['label']) ?>
                    </div>
                    <div style="font-size:12px;color:#334155"><?= e($ck['detail']) ?></div>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
            <div style="display:flex;gap:10px;flex-wrap:wrap">
                <a href="<?= BASE_URL ?>admin/kiem-duyet-khach-san/hop-dong.php" class="ha-btn ha-btn--primary ha-btn--sm"><i class="fa-solid fa-file-contract"></i> Xem &amp; Ký hợp đồng đối tác</a>
                <a href="<?= BASE_URL ?>admin/loai-phong/?hotel_id=<?= (int)$selectedHotelId ?>" class="ha-btn ha-btn--outline ha-btn--sm"><i class="fa-solid fa-bed"></i> Mở quản lý loại phòng</a>
            </div>
        </div>
    </section>
    <?php endif; ?>
</div>

<!-- [BC173 / WR-HA-003] Modal Hotel Admin Đăng ký thêm Cơ sở Lưu trú mới (Trang_Thai = pending) -->
<div class="ha-modal-backdrop" id="haSubmitNewHotelModal" role="dialog" aria-modal="true" aria-labelledby="haSubmitNewHotelTitle">
    <div class="ha-modal" style="max-width:620px">
        <div class="ha-modal-head">
            <h3 id="haSubmitNewHotelTitle"><i class="fa-solid fa-hotel" style="color:#2563eb;margin-right:6px"></i>Đăng ký thêm cơ sở lưu trú mới</h3>
            <button type="button" class="ha-modal-close" data-ha-modal-close="haSubmitNewHotelModal" aria-label="Đóng">&times;</button>
        </div>
        <form method="POST" action="<?= BASE_URL ?>admin/khach-san/">
            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
            <input type="hidden" name="action" value="submit_new_hotel_partner">
            <div class="ha-modal-body" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:12px">
                <div style="grid-column:1 / -1;background:#eff6ff;border:1px solid #bfdbfe;border-radius:10px;padding:10px 12px;font-size:12.4px;color:#1e40af">
                    <i class="fa-solid fa-circle-info"></i>
                    Cơ sở lưu trú mới sẽ được khởi tạo ở trạng thái <strong>Chờ kiểm duyệt</strong> và gắn với hồ sơ đối tác hiện tại của bạn. Sau khi tạo, bạn có thể bổ sung ảnh và loại phòng để Quản trị viên thẩm định trước khi mở bán.
                </div>
                <div style="grid-column:1 / -1">
                    <label class="ha-label" for="haNewHotelName">Tên khách sạn / cơ sở lưu trú *</label>
                    <input id="haNewHotelName" type="text" name="ten_khach_san" required minlength="3" maxlength="200" class="ha-input" placeholder="VD: Sunrise Boutique Hotel Đà Nẵng">
                </div>
                <div>
                    <label class="ha-label" for="haNewHotelTinh">Tỉnh / Thành phố *</label>
                    <select id="haNewHotelTinh" name="ma_tinh_thanh" required class="ha-select">
                        <option value="">-- Chọn tỉnh / thành phố --</option>
                        <?php foreach ($tinhList as $tOpt): ?>
                        <option value="<?= (int)$tOpt['Ma_Tinh_Thanh'] ?>"><?= e((string)$tOpt['Ten_Tinh_Thanh']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="ha-label" for="haNewHotelType">Loại hình</label>
                    <select id="haNewHotelType" name="loai_hinh" class="ha-select">
                        <?php foreach ((function_exists('haGetCanonicalPropertyTypes') ? haGetCanonicalPropertyTypes() : ['Khách sạn', 'Resort', 'Homestay', 'Biệt thự', 'Căn hộ', 'Hostel']) as $_lhOpt): ?>
                        <option value="<?= e($_lhOpt) ?>"><?= e($_lhOpt) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="ha-label" for="haNewHotelStars">Hạng sao (1–5)</label>
                    <input id="haNewHotelStars" type="number" name="so_sao" min="1" max="5" value="3" class="ha-input">
                </div>
                <div style="grid-column:1 / -1">
                    <label class="ha-label" for="haNewHotelAddr">Địa chỉ chi tiết *</label>
                    <input id="haNewHotelAddr" type="text" name="dia_chi" required minlength="5" maxlength="255" class="ha-input" placeholder="Số nhà, tên đường, phường/xã, quận/huyện...">
                </div>
                <div>
                    <label class="ha-label" for="haNewHotelLat">Vĩ độ (tùy chọn)</label>
                    <input id="haNewHotelLat" type="text" name="vi_do" class="ha-input" placeholder="VD: 16.054400">
                </div>
                <div>
                    <label class="ha-label" for="haNewHotelLng">Kinh độ (tùy chọn)</label>
                    <input id="haNewHotelLng" type="text" name="kinh_do" class="ha-input" placeholder="VD: 108.202200">
                </div>
                <div style="grid-column:1 / -1">
                    <label class="ha-label" for="haNewHotelDesc">Mô tả ngắn</label>
                    <textarea id="haNewHotelDesc" name="mo_ta_ngan" rows="2" maxlength="500" class="ha-textarea" placeholder="Giới thiệu nổi bật về cơ sở lưu trú..."></textarea>
                </div>
            </div>
            <div class="ha-modal-foot">
                <button type="button" class="ha-btn ha-btn--soft" data-ha-modal-close="haSubmitNewHotelModal">Hủy</button>
                <button type="submit" class="ha-btn ha-btn--primary"><i class="fa-solid fa-paper-plane"></i> Gửi đăng ký chờ duyệt</button>
            </div>
        </form>
    </div>
</div>

<link rel="stylesheet" href="<?= asset('assets/vendor/maplibre/maplibre-gl.css') ?>?v=<?= filemtime(__DIR__ . '/../../../assets/vendor/maplibre/maplibre-gl.css') ?>">
<script src="<?= asset('assets/vendor/maplibre/maplibre-gl.js') ?>?v=<?= filemtime(__DIR__ . '/../../../assets/vendor/maplibre/maplibre-gl.js') ?>"></script>
<script src="<?= asset('assets/js/bookingone-map.js') ?>?v=<?= filemtime(__DIR__ . '/../../../assets/js/bookingone-map.js') ?>"></script>
<script<?= function_exists('boCspNonceAttr') ? boCspNonceAttr() : (function_exists('boCspNonce') ? ' nonce="' . htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') . '"' : '') ?>>
document.addEventListener('DOMContentLoaded', function () {
    var mapInited = false;
    function ensureMap() {
        if (mapInited || !window.BookingOneMap || !document.getElementById('admHotelMapPicker')) return;
        var pane = document.getElementById('admHotelMapPicker').closest('[data-ha-pane]');
        if (pane && pane.style.display === 'none') return;
        mapInited = true;
        window.BookingOneMap.initCoordinatePicker({
            mapId: 'admHotelMapPicker',
            latInputId: 'admInputViDo',
            lngInputId: 'admInputKinhDo',
            statusId: 'admMapPickerStatus',
            boundaryUrl: '<?= asset('assets/data/vietnam-boundary.geojson') ?>?v=<?= filemtime(__DIR__ . '/../../../assets/data/vietnam-boundary.geojson') ?>',
            provincesUrl: '<?= asset('assets/data/vietnam-provinces.json') ?>?v=<?= filemtime(__DIR__ . '/../../../assets/data/vietnam-provinces.json') ?>'
        });
    }
    ensureMap();
    document.addEventListener('click', function (e) {
        if (e.target.closest('[data-ha-tab="edit"]')) {
            setTimeout(ensureMap, 60);
        }
    });
    document.querySelectorAll('[data-ha-amenity-toggle]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var checked = (btn.getAttribute('data-ha-amenity-toggle') === 'all');
            document.querySelectorAll('#hotelAmenitiesPolicyCard input[name="tien_nghi_ids[]"]').forEach(function (cb) {
                cb.checked = checked;
            });
        });
    });
    var haSelDepMode = document.getElementById('haSelDepMode');
    if (haSelDepMode) {
        haSelDepMode.addEventListener('change', function () {
            var m = haSelDepMode.value;
            var pct = document.getElementById('haWrapPct');
            var fix = document.getElementById('haWrapFix');
            if (pct) pct.style.display = (m === 'deposit_percent' ? 'block' : 'none');
            if (fix) fix.style.display = (m === 'deposit_fixed' ? 'block' : 'none');
        });
    }
});
</script>

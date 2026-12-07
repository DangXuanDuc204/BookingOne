<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/partner-onboarding-functions.php';

$db = (new Database())->getConnection();

// Lấy danh sách tỉnh/thành phố hỗ trợ & danh sách khách sạn hiện có trên BookingOne
$stmtTinh = $db->query("SELECT Ma_Tinh_Thanh, Ten_Tinh_Thanh FROM TINH_THANH WHERE Trang_Thai = 'active' ORDER BY Ma_Tinh_Thanh ASC");
$danhSachTinh = $stmtTinh->fetchAll(PDO::FETCH_ASSOC);

$stmtExistingHotels = $db->query("
    SELECT k.Ma_Khach_San, k.Ten_Khach_San, k.Dia_Chi, tt.Ten_Tinh_Thanh
    FROM   KHACHSAN k
    LEFT JOIN TINH_THANH tt ON tt.Ma_Tinh_Thanh = k.Ma_Tinh_Thanh
    WHERE  COALESCE(k.An_Danh_Muc_Chinh, 0) = 0
    ORDER  BY k.Ten_Khach_San ASC
");
$existingHotelsList = $stmtExistingHotels->fetchAll(PDO::FETCH_ASSOC);

$submitted          = false;
$errors             = [];
$registrationResult = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        http_response_code(403);
        $errors = ['Phiên làm việc hoặc mã bảo mật CSRF không hợp lệ. Vui lòng tải lại trang và thử lại.'];
    } else {
        $clientIp = function_exists('boGetClientIp')
            ? boGetClientIp()
            : trim(explode(',', (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'))[0]);

        // [WR-AUTH-013] Giới hạn tần suất gửi hồ sơ hợp tác (5 lần / 15 phút theo IP)
        $rateLimited = false;
        if (function_exists('boRateLimitCheck')) {
            $rl = boRateLimitCheck('hop_tac_submit', $clientIp, 5, 900);
            if (empty($rl['allowed'])) {
                $rateLimited = true;
                http_response_code(429);
                $waitMin = max(1, (int)ceil(((int)($rl['retry_after'] ?? 60)) / 60));
                $errors[] = 'Bạn đã gửi quá số lần đăng ký hợp tác cho phép (tối đa 5 hồ sơ / 15 phút). Vui lòng thử lại sau khoảng ' . $waitMin . ' phút.';
                if (function_exists('boLogSecurityAudit')) {
                    boLogSecurityAudit($db, 'partner_submit_rate_limited', 'warning', currentUserId() ?: null, currentUserRole() ?: null, 'hop-tac.php exceeded 5 submits / 15 min');
                }
            }
        }

        // [WR-AUTH-013] Chặn trùng lặp Email hoặc Số điện thoại đang có hồ sơ xử lý / đã duyệt
        if (!$rateLimited) {
            $subEmail      = strtolower(trim((string)($_POST['partner_email'] ?? '')));
            $subPhoneRaw   = trim((string)($_POST['partner_phone'] ?? ''));
            $subPhoneDigit = preg_replace('/\D+/', '', $subPhoneRaw);

            if ($subEmail !== '' && filter_var($subEmail, FILTER_VALIDATE_EMAIL)) {
                $stDupEmail = $db->prepare("
                    SELECT Ma_Ho_So, Trang_Thai
                    FROM   YEU_CAU_HOP_TAC
                    WHERE  LOWER(Email) = :email
                      AND  Trang_Thai IN ('moi_tiep_nhan', 'dang_xac_minh', 'can_bo_sung', 'da_duyet')
                    ORDER  BY Ma_Yeu_Cau DESC
                    LIMIT  1
                ");
                $stDupEmail->execute([':email' => $subEmail]);
                $dupEmailRow = $stDupEmail->fetch(PDO::FETCH_ASSOC);
                if ($dupEmailRow) {
                    $errors[] = 'Email này đã có hồ sơ đăng ký hợp tác đang xử lý hoặc đã được phê duyệt trên hệ thống. Vui lòng tra cứu trạng thái hồ sơ ở mục bên dưới thay vì gửi trùng.';
                }
            }

            if ($subPhoneDigit !== '' && strlen($subPhoneDigit) >= 9) {
                $stDupPhone = $db->prepare("
                    SELECT Ma_Ho_So, Trang_Thai
                    FROM   YEU_CAU_HOP_TAC
                    WHERE  REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(So_Dien_Thoai, ' ', ''), '-', ''), '.', ''), '(', ''), ')', '') = :phone
                      AND  Trang_Thai IN ('moi_tiep_nhan', 'dang_xac_minh', 'can_bo_sung', 'da_duyet')
                    ORDER  BY Ma_Yeu_Cau DESC
                    LIMIT  1
                ");
                $stDupPhone->execute([':phone' => $subPhoneDigit]);
                $dupPhoneRow = $stDupPhone->fetch(PDO::FETCH_ASSOC);
                if ($dupPhoneRow) {
                    $errors[] = 'Số điện thoại này đã được đăng ký trong một hồ sơ hợp tác đang xử lý hoặc đã được phê duyệt. Vui lòng kiểm tra mục Tra cứu hồ sơ hoặc liên hệ hỗ trợ.';
                }
            }

            if (empty($errors)) {
                $reg = submitPartnerOnboardingApplication($db, $_POST, $_FILES, $clientIp);
                if ($reg['success']) {
                    $submitted          = true;
                    $registrationResult = $reg;
                } else {
                    $errors = $reg['errors'] ?? ['Có lỗi xảy ra khi kiểm tra thông tin đăng ký.'];
                }
            }
        }
    }
}

$lookupCode   = trim((string)($_GET['tra_cuu_ma_ho_so'] ?? ''));
$lookupEmail  = trim((string)($_GET['tra_cuu_email'] ?? ''));
$lookupResult = ($lookupCode !== '' && $lookupEmail !== '')
    ? lookupPartnerApplicationByCodeAndEmail($db, $lookupCode, $lookupEmail)
    : null;

$pageTitle = 'Hợp tác với chúng tôi – ' . SITE_NAME;
include 'includes/header.php';
include 'includes/navbar.php';
?>
<link rel="stylesheet" href="<?= asset('assets/vendor/maplibre/maplibre-gl.css') ?>?v=<?= filemtime(__DIR__ . '/assets/vendor/maplibre/maplibre-gl.css') ?>">
<link rel="stylesheet" href="<?= asset('assets/css/map-tvlk.css') ?>?v=<?= filemtime(__DIR__ . '/assets/css/map-tvlk.css') ?>">
<style>
/* [BC178 W3-A11Y-01] Đảm bảo độ tương phản WCAG AA/AAA (>= 7.0:1) cho chữ phụ trên nền #f6f8fb và #ffffff */
.simple-page .partner-step p,
.simple-page .partner-benefit-card p {
    color: #475569;
}
</style>

<main id="mainContent" class="simple-page">

    <!-- Hero -->
    <div class="page-hero page-hero--partner">
        <div class="container">
            <div class="ph-content ph-content--center">
                <span class="ph-tag"><i class="fa-solid fa-handshake"></i> ĐỐI TÁC</span>
                <h1>Hợp tác cùng BookingOne</h1>
                <p>Đưa khách sạn của bạn đến với hàng ngàn khách hàng mỗi ngày</p>
                <a href="#partner-form" class="btn btn-accent btn-lg">
                    <i class="fa-solid fa-pen-to-square"></i> Đăng ký hợp tác ngay
                </a>
            </div>
        </div>
    </div>

    <div class="page-container">

        <!-- Lợi ích -->
        <section class="partner-section">
            <h2 class="partner-section-title">Tại sao chọn BookingOne?</h2>
            <div class="partner-benefit-grid">
                <div class="partner-benefit-card">
                    <div class="pbc-icon" style="background:#e6f3fe;color:#0194f3"><i class="fa-solid fa-chart-line"></i></div>
                    <h3>Tăng lượng đặt phòng</h3>
                    <p>Tiếp cận hàng nghìn khách hàng đang tìm kiếm chỗ nghỉ mỗi ngày trên nền tảng của chúng tôi.</p>
                </div>
                <div class="partner-benefit-card">
                    <div class="pbc-icon" style="background:#f0fdf4;color:#16a34a"><i class="fa-solid fa-gauge"></i></div>
                    <h3>Quản lý dễ dàng</h3>
                    <p>Hệ thống quản lý phòng, đặt chỗ và doanh thu trực quan, dễ sử dụng ngay cả với người mới.</p>
                </div>
                <div class="partner-benefit-card">
                    <div class="pbc-icon" style="background:#fdf4ff;color:#9333ea"><i class="fa-solid fa-map-location-dot"></i></div>
                    <h3>Tiếp cận toàn quốc</h3>
                    <p>Khách sạn của bạn xuất hiện trên kết quả tìm kiếm của khách hàng từ khắp cả nước.</p>
                </div>
                <div class="partner-benefit-card">
                    <div class="pbc-icon" style="background:#fff7ed;color:#ea580c"><i class="fa-solid fa-headset"></i></div>
                    <h3>Hỗ trợ đối tác 24/7</h3>
                    <p>Đội ngũ hỗ trợ chuyên nghiệp luôn sẵn sàng giải đáp mọi thắc mắc của đối tác.</p>
                </div>
            </div>
        </section>

        <!-- Quy trình -->
        <section class="partner-section">
            <h2 class="partner-section-title">Quy trình hợp tác</h2>
            <div class="partner-step-grid">
                <div class="partner-step">
                    <div class="ps-num">1</div>
                    <div class="ps-icon"><i class="fa-solid fa-file-pen"></i></div>
                    <h3>Gửi thông tin</h3>
                    <p>Điền form đăng ký và ghim vị trí khách sạn trên bản đồ</p>
                </div>
                <div class="partner-step-arrow"><i class="fa-solid fa-arrow-right"></i></div>
                <div class="partner-step">
                    <div class="ps-num">2</div>
                    <div class="ps-icon"><i class="fa-solid fa-magnifying-glass"></i></div>
                    <h3>Kiểm duyệt</h3>
                    <p>Đội ngũ chúng tôi xác minh địa chỉ, tọa độ và liên hệ trong 1-3 ngày làm việc</p>
                </div>
                <div class="partner-step-arrow"><i class="fa-solid fa-arrow-right"></i></div>
                <div class="partner-step">
                    <div class="ps-num">3</div>
                    <div class="ps-icon"><i class="fa-solid fa-hotel"></i></div>
                    <h3>Đăng khách sạn</h3>
                    <p>Khách sạn sau khi xác thực sẽ xuất hiện trên hệ thống BookingOne</p>
                </div>
                <div class="partner-step-arrow"><i class="fa-solid fa-arrow-right"></i></div>
                <div class="partner-step">
                    <div class="ps-num">4</div>
                    <div class="ps-icon"><i class="fa-solid fa-calendar-check"></i></div>
                    <h3>Nhận đặt phòng</h3>
                    <p>Bắt đầu nhận đặt phòng và tăng doanh thu ngay hôm nay</p>
                </div>
            </div>
        </section>

        <!-- Form đăng ký -->
        <section class="partner-section" id="partner-form">
            <h2 class="partner-section-title">Đăng ký hợp tác</h2>

            <?php if ($submitted && $registrationResult): ?>
            <div class="partner-success" id="partnerSuccessBox">
                <div class="ps-icon-big"><i class="fa-solid fa-circle-check"></i></div>
                <h3>Hồ sơ đăng ký hợp tác đã được tiếp nhận!</h3>
                <p>Hồ sơ của bạn đang ở trạng thái <strong>Mới tiếp nhận</strong>. Đội ngũ kiểm duyệt đối tác BookingOne sẽ thẩm định thông tin pháp nhân, tài liệu đại diện và liên hệ xác nhận trước khi kích hoạt tài khoản đối tác.</p>
                <div style="max-width:620px;margin:16px auto;text-align:left;background:#f8fafc;border:1px solid #e2e8f0;border-radius:12px;padding:16px 20px;font-size:14px;line-height:1.7">
                    <div><strong>Mã hồ sơ tiếp nhận:</strong> <code><?= e($registrationResult['ma_ho_so']) ?></code></div>
                    <div><strong>Hình thức đăng ký:</strong> <?= $registrationResult['loai_dang_ky'] === 'khach_san_hien_co' ? 'Khách sạn đã có trên BookingOne' : 'Đăng ký cơ sở lưu trú mới' ?></div>
                    <div><strong>Tên khách sạn:</strong> <?= e($registrationResult['hotel_name']) ?></div>
                    <div><strong>Pháp nhân / Doanh nghiệp:</strong> <?= e($registrationResult['ten_phap_nhan']) ?></div>
                    <div><strong>Tỉnh/Thành phố:</strong> <?= e($registrationResult['city_name']) ?></div>
                    <div><strong>Địa chỉ kê khai:</strong> <?= e($registrationResult['address']) ?></div>
                    <div><strong>Tài liệu đính kèm:</strong> <?= !empty($registrationResult['has_doc']) ? '<span style="color:#166534;font-weight:700">Đã tải lên và lưu trữ bảo mật</span>' : '<span style="color:#b45309">Chưa đính kèm (BookingOne có thể liên hệ yêu cầu bổ sung)</span>' ?></div>
                    <div><strong>Trạng thái hồ sơ:</strong> <span style="background:#e0f2fe;color:#0369a1;padding:2px 8px;border-radius:6px;font-weight:700">Mới tiếp nhận</span></div>
                </div>
                <a href="<?= BASE_URL ?>" class="btn btn-primary">Về trang chủ</a>
            </div>
            <?php else: ?>

            <?php if (!empty($errors)): ?>
            <div class="alert-error" id="partnerErrorBox" style="margin-bottom:16px">
                <i class="fa-solid fa-circle-exclamation"></i>
                <ul style="margin:0;padding-left:16px"><?php foreach ($errors as $e): ?><li><?= htmlspecialchars($e) ?></li><?php endforeach; ?></ul>
            </div>
            <?php endif; ?>

            <div class="partner-form-card">
                <form method="POST" enctype="multipart/form-data" action="<?= BASE_URL ?>hop-tac.php#partner-form" class="partner-form" id="partnerRegistrationForm">
                    <input type="hidden" name="csrf_token" value="<?= e(generateCsrfToken()) ?>">
                    <input type="hidden" name="location_source" id="locationSourceInput" value="<?= htmlspecialchars($_POST['location_source'] ?? '') ?>">
                    <div style="position:absolute;left:-9999px;opacity:0;height:0;overflow:hidden" aria-hidden="true">
                        <label>Website</label>
                        <input type="text" name="website_url" tabindex="-1" autocomplete="off" value="">
                    </div>

                    <div class="pf-grid">
                        <div class="auth-field pf-full" style="background:#f8fafc;border:1px solid #cbd5e1;border-radius:10px;padding:12px 14px">
                            <label style="font-weight:700;color:#0f172a;margin-bottom:8px;display:block">Hình thức đăng ký hợp tác <span class="req">*</span></label>
                            <?php $regType = $_POST['loai_dang_ky'] ?? 'khach_san_hien_co'; ?>
                            <div style="display:flex;gap:18px;flex-wrap:wrap;margin-bottom:10px">
                                <label style="display:flex;align-items:center;gap:6px;cursor:pointer;font-weight:600">
                                    <input type="radio" name="loai_dang_ky" value="khach_san_hien_co" <?= $regType === 'khach_san_hien_co' ? 'checked' : '' ?>>
                                    Khách sạn đã có trên BookingOne
                                </label>
                                <label style="display:flex;align-items:center;gap:6px;cursor:pointer;font-weight:600">
                                    <input type="radio" name="loai_dang_ky" value="co_so_moi" <?= $regType === 'co_so_moi' ? 'checked' : '' ?>>
                                    Đăng ký cơ sở lưu trú mới
                                </label>
                            </div>
                            <div id="existingHotelPicker" style="<?= $regType === 'khach_san_hien_co' ? '' : 'display:none;' ?>">
                                <label style="font-size:12.5px;font-weight:600;color:#334155;display:block;margin-bottom:4px">Chọn khách sạn hiện có trên hệ thống</label>
                                <select name="ma_khach_san_lien_ket" id="existingHotelSelect" style="width:100%;padding:9px 10px;border:1.5px solid #cbd5e1;border-radius:8px;font-size:13.5px;background:#fff">
                                    <option value="0">-- Chọn khách sạn thuộc sở hữu/đại diện của bạn --</option>
                                    <?php foreach ($existingHotelsList as $eh): ?>
                                    <option value="<?= (int)$eh['Ma_Khach_San'] ?>"
                                            data-name="<?= e($eh['Ten_Khach_San']) ?>"
                                            data-city="<?= e((string)($eh['Ten_Tinh_Thanh'] ?? '')) ?>"
                                            data-addr="<?= e($eh['Dia_Chi']) ?>"
                                            <?= (int)($_POST['ma_khach_san_lien_ket'] ?? 0) === (int)$eh['Ma_Khach_San'] ? 'selected' : '' ?>>
                                        <?= e($eh['Ten_Khach_San']) ?> — <?= e((string)($eh['Ten_Tinh_Thanh'] ?? '')) ?>
                                    </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>

                        <div class="auth-field">
                            <label>Họ và tên người đại diện <span class="req">*</span></label>
                            <div class="auth-input-wrap">
                                <i class="fa-solid fa-user"></i>
                                <input type="text" name="partner_name" placeholder="Nguyễn Văn A"
                                       value="<?= htmlspecialchars($_POST['partner_name'] ?? '') ?>" required>
                            </div>
                        </div>
                        <div class="auth-field">
                            <label>Chức vụ người đại diện</label>
                            <div class="auth-input-wrap">
                                <i class="fa-solid fa-id-badge"></i>
                                <input type="text" name="chuc_vu_dai_dien" placeholder="Giám đốc / Chủ cơ sở / Quản lý"
                                       value="<?= htmlspecialchars($_POST['chuc_vu_dai_dien'] ?? '') ?>">
                            </div>
                        </div>
                        <div class="auth-field">
                            <label>Email liên hệ <span class="req">*</span></label>
                            <div class="auth-input-wrap">
                                <i class="fa-solid fa-envelope"></i>
                                <input type="email" name="partner_email" placeholder="email@khachsan.vn"
                                       value="<?= htmlspecialchars($_POST['partner_email'] ?? '') ?>" required>
                            </div>
                        </div>
                        <div class="auth-field">
                            <label>Số điện thoại <span class="req">*</span></label>
                            <div class="auth-input-wrap">
                                <i class="fa-solid fa-phone"></i>
                                <input type="tel" name="partner_phone" placeholder="0901234567"
                                       value="<?= htmlspecialchars($_POST['partner_phone'] ?? '') ?>" required>
                            </div>
                        </div>
                        <div class="auth-field">
                            <label>Tên pháp nhân / Công ty / HKD <span class="req">*</span></label>
                            <div class="auth-input-wrap">
                                <i class="fa-solid fa-building"></i>
                                <input type="text" name="ten_phap_nhan" placeholder="Công ty TNHH Khách sạn ABC"
                                       value="<?= htmlspecialchars($_POST['ten_phap_nhan'] ?? '') ?>" required>
                            </div>
                        </div>
                        <div class="auth-field">
                            <label>Mã số thuế (nếu có)</label>
                            <div class="auth-input-wrap">
                                <i class="fa-solid fa-file-invoice"></i>
                                <input type="text" name="ma_so_thue" placeholder="0101234567"
                                       value="<?= htmlspecialchars($_POST['ma_so_thue'] ?? '') ?>">
                            </div>
                        </div>
                        <div class="auth-field">
                            <label>Tên khách sạn <span class="req">*</span></label>
                            <div class="auth-input-wrap">
                                <i class="fa-solid fa-hotel"></i>
                                <input type="text" name="hotel_name" id="partnerHotelNameInput" placeholder="Tên khách sạn của bạn"
                                       value="<?= htmlspecialchars($_POST['hotel_name'] ?? '') ?>" required>
                            </div>
                        </div>
                        <div class="auth-field">
                            <label>Tỉnh/Thành phố <span class="req">*</span></label>
                            <div class="auth-input-wrap">
                                <i class="fa-solid fa-location-dot"></i>
                                <input type="text" name="city" id="partnerCityInput" list="partnerCityList"
                                       placeholder="Hà Nội, TP. Hồ Chí Minh, Đà Nẵng..."
                                       value="<?= htmlspecialchars($_POST['city'] ?? '') ?>" required>
                                <datalist id="partnerCityList">
                                    <?php foreach ($danhSachTinh as $t): ?>
                                    <option value="<?= e($t['Ten_Tinh_Thanh']) ?>"></option>
                                    <?php endforeach; ?>
                                </datalist>
                            </div>
                        </div>
                        <div class="auth-field">
                            <label>Số phòng</label>
                            <div class="auth-input-wrap">
                                <i class="fa-solid fa-door-open"></i>
                                <input type="number" name="num_rooms" placeholder="Ví dụ: 20"
                                       min="1" value="<?= htmlspecialchars($_POST['num_rooms'] ?? '') ?>">
                            </div>
                        </div>
                        <div class="auth-field pf-full">
                            <label>Địa chỉ khách sạn <span class="req">*</span></label>
                            <div class="auth-input-wrap">
                                <i class="fa-solid fa-map-pin"></i>
                                <input type="text" name="address" id="partnerAddressInput"
                                       placeholder="Số nhà, tên đường, phường/xã, quận/huyện..."
                                       value="<?= htmlspecialchars($_POST['address'] ?? '') ?>" required>
                            </div>
                        </div>

                        <!-- ═══ KHUNG CHỌN VỊ TRÍ KHÁCH SẠN TRÊN BẢN ĐỒ MAPLIBRE (OSM) ═══ -->
                        <div class="auth-field pf-full" id="partnerMapSection" style="background:#f8fafc;border:1.5px solid #e2e8f0;border-radius:12px;padding:16px">
                            <label style="display:flex;align-items:center;justify-content:space-between;margin-bottom:8px;font-weight:700;color:#1e293b">
                                <span><i class="fa-solid fa-map-location-dot" style="color:#0194f3" aria-hidden="true"></i> Định vị &amp; Chọn vị trí khách sạn trên bản đồ</span>
                                <span id="mapModeBadge" style="font-size:11px;font-weight:600;padding:3px 8px;border-radius:20px;background:#e0f2fe;color:#0369a1">
                                    Bản đồ tương tác MapLibre (OSM)
                                </span>
                            </label>

                            <!-- Hướng dẫn sử dụng bản đồ tương tác -->
                            <div id="mapApiStatusBanner" style="display:flex;align-items:center;gap:8px;background:#f0f9ff;border:1px solid #bae6fd;color:#0369a1;padding:9px 12px;border-radius:8px;font-size:12.5px;margin-bottom:10px">
                                <i class="fa-solid fa-circle-info" aria-hidden="true"></i>
                                <span id="mapApiStatusText">
                                    Tìm kiếm địa chỉ bằng ô bên dưới, hoặc nhấp chọn / kéo thả ghim trực tiếp trên bản đồ để đánh dấu vị trí thực tế của khách sạn trong lãnh thổ Việt Nam.
                                </span>
                            </div>

                            <!-- Thanh tìm kiếm địa chỉ qua bộ đệm địa lý nội bộ BookingOne -->
                            <div style="position:relative;margin-bottom:10px">
                                <div style="display:flex;gap:8px">
                                    <div class="auth-input-wrap" style="flex:1;background:#fff">
                                        <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
                                        <input type="text" id="mapSearchInput" autocomplete="off"
                                               placeholder="Nhập tên địa danh, đường phố hoặc thành phố (VD: Chợ Bến Thành, Đà Lạt, Mỹ Khê)...">
                                    </div>
                                    <button type="button" id="btnSearchAddress" class="btn btn-primary btn-sm" style="white-space:nowrap;padding:0 14px">
                                        <i class="fa-solid fa-location-crosshairs" aria-hidden="true"></i> Tìm vị trí
                                    </button>
                                </div>
                                <div id="placeSuggestionsDropdown" style="display:none;position:absolute;top:100%;left:0;right:0;z-index:50;background:#fff;border:1px solid #cbd5e1;border-radius:8px;box-shadow:0 8px 20px rgba(0,0,0,.12);max-height:210px;overflow-y:auto;margin-top:4px"></div>
                            </div>

                            <!-- Khung bản đồ tương tác MapLibre GL JS v4.7.1 (OpenFreeMap Liberty + OSM Raster fallback) -->
                            <div id="partnerMapCanvas" style="position:relative;width:100%;height:340px;border-radius:10px;border:1px solid #cbd5e1;overflow:hidden;background:#e2e8f0"></div>
                            <div id="partnerMapPickerStatus" style="margin-top:8px;font-size:12.5px;font-weight:600;color:#0064D2;line-height:1.45">
                                Đang tải bản đồ &amp; dữ liệu ranh giới Việt Nam...
                            </div>

                            <!-- 2 ô Vĩ độ (Vi_Do) và Kinh độ (Kinh_Do) -->
                            <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;margin-top:12px">
                                <div>
                                    <label style="font-size:12.5px;font-weight:600;color:#334155;display:block;margin-bottom:4px">
                                        Vĩ độ
                                    </label>
                                    <div class="auth-input-wrap" style="background:#fff">
                                        <i class="fa-solid fa-compass"></i>
                                        <input type="text" name="vi_do" id="partnerLatInput"
                                               placeholder="VD: 10.776889"
                                               value="<?= htmlspecialchars($_POST['vi_do'] ?? '') ?>">
                                    </div>
                                </div>
                                <div>
                                    <label style="font-size:12.5px;font-weight:600;color:#334155;display:block;margin-bottom:4px">
                                        Kinh độ
                                    </label>
                                    <div class="auth-input-wrap" style="background:#fff">
                                        <i class="fa-solid fa-compass"></i>
                                        <input type="text" name="kinh_do" id="partnerLngInput"
                                               placeholder="VD: 106.700806"
                                               value="<?= htmlspecialchars($_POST['kinh_do'] ?? '') ?>">
                                    </div>
                                </div>
                            </div>

                            <!-- Khung hiển thị & xác nhận vị trí đã chọn của đối tác -->
                            <div id="locationConfirmBox" style="margin-top:12px;background:#fff;border:1px solid #cbd5e1;border-radius:10px;padding:12px 14px;font-size:13px">
                                <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:6px">
                                    <strong style="color:#0f172a"><i class="fa-solid fa-thumbtack" style="color:#ef4444"></i> Thông tin vị trí ghim trên bản đồ:</strong>
                                    <span id="confirmStatusBadge" style="font-size:11.5px;font-weight:700;padding:2px 8px;border-radius:6px;background:#f1f5f9;color:#475569">
                                        Chưa chọn vị trí
                                    </span>
                                </div>
                                <div style="color:#334155;line-height:1.6">
                                    <div>• <strong>Địa chỉ nhận diện:</strong> <span id="confirmAddrText"><?= !empty($_POST['address']) ? e($_POST['address']) : 'Chưa ghim trên bản đồ' ?></span></div>
                                    <div>• <strong>Tọa độ:</strong> Vĩ độ <code id="confirmLatText"><?= !empty($_POST['vi_do']) ? e($_POST['vi_do']) : '—' ?></code> | Kinh độ <code id="confirmLngText"><?= !empty($_POST['kinh_do']) ? e($_POST['kinh_do']) : '—' ?></code></div>
                                </div>
                                <label style="display:flex;align-items:flex-start;gap:8px;margin-top:8px;padding-top:8px;border-top:1px dashed #e2e8f0;cursor:pointer;color:#1e293b;font-weight:500">
                                    <input type="checkbox" name="confirm_location" id="confirmLocationCheckbox" value="1"
                                           <?= !empty($_POST['confirm_location']) ? 'checked' : '' ?>
                                           style="margin-top:3px">
                                    <span>Tôi xác nhận địa chỉ và tọa độ (Vĩ độ, Kinh độ) trên bản đồ là vị trí thực tế của khách sạn. (Nếu chưa xác minh, khách sạn sẽ được đánh dấu chờ duyệt vị trí).</span>
                                </label>
                            </div>
                        </div>

                        <div class="auth-field">
                            <label>Chính sách thanh toán đề xuất</label>
                            <select name="chinh_sach_thanh_toan_de_xuat" style="width:100%;padding:11px 12px;border:1.5px solid #e5e7eb;border-radius:10px;font-size:14px;background:#fff">
                                <?php $csPost = $_POST['chinh_sach_thanh_toan_de_xuat'] ?? 'pay_at_hotel'; ?>
                                <option value="pay_at_hotel" <?= $csPost === 'pay_at_hotel' ? 'selected' : '' ?>>Thanh toán tại khách sạn</option>
                                <option value="pay_after_confirm" <?= $csPost === 'pay_after_confirm' ? 'selected' : '' ?>>Thanh toán trực tuyến sau khi xác nhận</option>
                                <option value="deposit_30" <?= $csPost === 'deposit_30' ? 'selected' : '' ?>>Đặt cọc 30% trực tuyến</option>
                                <option value="full_prepay" <?= $csPost === 'full_prepay' ? 'selected' : '' ?>>Thanh toán trước 100% trực tuyến</option>
                            </select>
                        </div>
                        <div class="auth-field">
                            <label>Tài liệu chứng minh quyền đại diện / ĐKKD (PDF, PNG, JPG &le; 10MB)</label>
                            <input type="file" name="partner_proof_doc" accept=".pdf,.png,.jpg,.jpeg"
                                   style="width:100%;padding:9px;border:1.5px dashed #cbd5e1;border-radius:10px;font-size:13.5px;background:#fff;box-sizing:border-box">
                        </div>

                        <div class="auth-field pf-full">
                            <label>Đề nghị hợp tác &amp; thông tin bổ sung <span class="req">*</span></label>
                            <textarea name="de_nghi_hop_tac" rows="3" required style="width:100%;padding:12px;border:1.5px solid #e5e7eb;border-radius:10px;font-size:14px;font-family:inherit;resize:vertical;outline:none;box-sizing:border-box"
                                      placeholder="Nêu rõ hạng phòng dự kiến mở bán, chính sách giá/chiết khấu đề xuất và thông tin liên hệ xác minh..."><?= htmlspecialchars($_POST['de_nghi_hop_tac'] ?? ($_POST['note'] ?? '')) ?></textarea>
                        </div>
                    </div>
                    <button type="submit" class="auth-submit" style="max-width:280px;margin-top:8px">
                        <i class="fa-solid fa-paper-plane"></i> Gửi đăng ký hợp tác
                    </button>
                </form>
            </div>
            <?php endif; ?>
        </section>

        <!-- Tra cứu trạng thái hồ sơ hợp tác (BC84.2) -->
        <section class="partner-section" id="partner-lookup" style="margin-top:28px">
            <h2 class="partner-section-title">Tra cứu trạng thái hồ sơ đã gửi</h2>
            <div class="partner-form-card" style="padding:20px">
                <form method="GET" action="<?= BASE_URL ?>hop-tac.php#partner-lookup" style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end">
                    <div style="flex:1;min-width:190px">
                        <label style="font-size:12.5px;font-weight:600;color:#334155;display:block;margin-bottom:4px">Mã hồ sơ</label>
                        <input type="text" name="tra_cuu_ma_ho_so" placeholder="VD: HT20261122..." value="<?= e($lookupCode) ?>"
                               style="width:100%;padding:9px 11px;border:1.5px solid #cbd5e1;border-radius:8px;font-size:13.5px;box-sizing:border-box">
                    </div>
                    <div style="flex:1;min-width:210px">
                        <label style="font-size:12.5px;font-weight:600;color:#334155;display:block;margin-bottom:4px">Email đăng ký</label>
                        <input type="email" name="tra_cuu_email" placeholder="email@khachsan.vn" value="<?= e($lookupEmail) ?>"
                               style="width:100%;padding:9px 11px;border:1.5px solid #cbd5e1;border-radius:8px;font-size:13.5px;box-sizing:border-box">
                    </div>
                    <button type="submit" class="btn btn-outline-primary" style="padding:9px 16px">
                        <i class="fa-solid fa-magnifying-glass"></i> Tra cứu hồ sơ
                    </button>
                </form>
                <?php if ($lookupCode !== '' && $lookupEmail !== ''): ?>
                    <?php if ($lookupResult):
                        $lkMeta = getPartnerApplicationStatusMeta((string)$lookupResult['Trang_Thai']);
                    ?>
                    <div style="margin-top:14px;background:#f8fafc;border:1px solid #cbd5e1;border-radius:10px;padding:12px 14px;font-size:13.5px;line-height:1.6">
                        <div><strong>Mã hồ sơ:</strong> <code><?= e($lookupResult['Ma_Ho_So']) ?></code> · <strong>Khách sạn:</strong> <?= e($lookupResult['Ten_Khach_San']) ?></div>
                        <div><strong>Trạng thái:</strong> <span style="padding:2px 8px;border-radius:999px;font-weight:700;background:<?= $lkMeta['bg'] ?>;color:<?= $lkMeta['fg'] ?>"><?= e($lkMeta['label']) ?></span></div>
                        <?php if (!empty($lookupResult['Phan_Hoi_Admin'])): ?>
                        <div style="margin-top:4px;color:#0369a1"><strong>Phản hồi từ BookingOne:</strong> <?= e($lookupResult['Phan_Hoi_Admin']) ?></div>
                        <?php endif; ?>
                    </div>
                    <?php else: ?>
                    <div style="margin-top:12px;color:#b91c1c;font-size:13px">Không tìm thấy hồ sơ khớp với Mã hồ sơ và Email đã nhập.</div>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </section>

    </div>
</main>

<script nonce="<?= htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') ?>">
function toggleRegType(val) {
    var picker = document.getElementById('existingHotelPicker');
    if (picker) picker.style.display = (val === 'khach_san_hien_co') ? 'block' : 'none';
}
(function () {
    document.querySelectorAll('input[name="loai_dang_ky"]').forEach(function (rad) {
        rad.addEventListener('change', function () { toggleRegType(rad.value); });
    });
    var sel = document.getElementById('existingHotelSelect');
    if (sel) {
        sel.addEventListener('change', function () {
            var opt = sel.options[sel.selectedIndex];
            if (!opt || sel.value === '0') return;
            var hName = document.getElementById('partnerHotelNameInput');
            var cInp  = document.getElementById('partnerCityInput');
            var aInp  = document.getElementById('partnerAddressInput');
            if (hName && opt.dataset.name) hName.value = opt.dataset.name;
            if (cInp && opt.dataset.city)  cInp.value  = opt.dataset.city;
            if (aInp && opt.dataset.addr)  aInp.value  = opt.dataset.addr;
        });
    }
})();
</script>
<script src="<?= asset('assets/vendor/maplibre/maplibre-gl.js') ?>?v=<?= filemtime(__DIR__ . '/assets/vendor/maplibre/maplibre-gl.js') ?>"></script>
<script src="<?= asset('assets/js/bookingone-map.js') ?>?v=<?= filemtime(__DIR__ . '/assets/js/bookingone-map.js') ?>"></script>
<script nonce="<?= htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') ?>">
(function () {
    var formEl = document.getElementById('partnerRegistrationForm');
    if (!formEl) return;

    var GEOCODE_ENDPOINT = <?= json_encode(BASE_URL . 'ajax/geocode-cache.php', JSON_UNESCAPED_SLASHES) ?>;
    var BOUNDARY_URL     = <?= json_encode(asset('assets/data/vietnam-boundary.geojson') . '?v=' . filemtime(__DIR__ . '/assets/data/vietnam-boundary.geojson'), JSON_UNESCAPED_SLASHES) ?>;
    var PROVINCES_URL    = <?= json_encode(asset('assets/data/vietnam-provinces.json') . '?v=' . filemtime(__DIR__ . '/assets/data/vietnam-provinces.json'), JSON_UNESCAPED_SLASHES) ?>;

    var cityInput      = document.getElementById('partnerCityInput');
    var addrInput      = document.getElementById('partnerAddressInput');
    var latInput       = document.getElementById('partnerLatInput');
    var lngInput       = document.getElementById('partnerLngInput');
    var srcInput       = document.getElementById('locationSourceInput');
    var searchInput    = document.getElementById('mapSearchInput');
    var searchBtn      = document.getElementById('btnSearchAddress');
    var suggDropdown   = document.getElementById('placeSuggestionsDropdown');

    var confirmAddrEl  = document.getElementById('confirmAddrText');
    var confirmLatEl   = document.getElementById('confirmLatText');
    var confirmLngEl   = document.getElementById('confirmLngText');
    var confirmBadgeEl = document.getElementById('confirmStatusBadge');

    function validateLatLngJS(latStr, lngStr) {
        if (latStr === '' && lngStr === '') return { valid: true, isNull: true, msg: 'Chưa chọn vị trí' };
        if (latStr === '' || lngStr === '') return { valid: false, isNull: false, msg: 'Thiếu 1 chiều tọa độ' };
        var numRx = /^[+-]?(?:\d+(?:\.\d+)?|\.\d+)$/;
        if (!numRx.test(latStr) || !numRx.test(lngStr)) return { valid: false, isNull: false, msg: 'Tọa độ không phải số' };
        var lat = parseFloat(latStr), lng = parseFloat(lngStr);
        if (lat < 8.0 || lat > 24.0 || lng < 102.0 || lng > 110.0) {
            return { valid: false, isNull: false, msg: 'Tọa độ nằm ngoài phạm vi Việt Nam' };
        }
        return { valid: true, isNull: false, lat: lat, lng: lng, msg: 'Tọa độ hợp lệ' };
    }

    function updateConfirmationSummary() {
        var latStr = latInput ? latInput.value.trim() : '';
        var lngStr = lngInput ? lngInput.value.trim() : '';
        var addr   = addrInput ? addrInput.value.trim() : '';
        var check  = validateLatLngJS(latStr, lngStr);

        if (confirmAddrEl) confirmAddrEl.textContent = addr !== '' ? addr : 'Chưa nhập địa chỉ';
        if (confirmLatEl)  confirmLatEl.textContent  = latStr !== '' ? latStr : '—';
        if (confirmLngEl)  confirmLngEl.textContent  = lngStr !== '' ? lngStr : '—';

        if (!confirmBadgeEl) return;
        if (check.isNull) {
            confirmBadgeEl.textContent = 'Chưa ghim tọa độ (Chờ duyệt)';
            confirmBadgeEl.style.background = '#f1f5f9';
            confirmBadgeEl.style.color      = '#475569';
        } else if (!check.valid) {
            confirmBadgeEl.textContent = 'Lỗi: ' + check.msg;
            confirmBadgeEl.style.background = '#fef2f2';
            confirmBadgeEl.style.color      = '#dc2626';
        } else {
            confirmBadgeEl.textContent = 'Tọa độ hợp lệ (MapLibre)';
            confirmBadgeEl.style.background = '#dcfce7';
            confirmBadgeEl.style.color      = '#15803d';
        }
    }

    function normalizeCityMatchKey(str) {
        return String(str || '').toLowerCase()
            .normalize('NFD').replace(/[\u0300-\u036f]/g, '')
            .replace(/đ/g, 'd')
            .replace(/^(?:tp\.?|thanh pho|tinh)\s+/g, '')
            .replace(/\s+city$/g, '')
            .trim();
    }

    function trySelectCityOption(cityName) {
        if (!cityInput || !cityName) return;
        var rawCity = String(cityName).trim();
        if (!rawCity) return;
        var norm = rawCity.toLowerCase();
        var cityList = document.getElementById('partnerCityList');
        var opts = [];
        if (cityInput.tagName === 'SELECT' && cityInput.options) {
            opts = Array.prototype.slice.call(cityInput.options);
        } else if (cityList && cityList.options) {
            opts = Array.prototype.slice.call(cityList.options);
        } else if (cityList) {
            opts = Array.prototype.slice.call(cityList.querySelectorAll('option'));
        }
        for (var i = 0; i < opts.length; i++) {
            var optValRaw = String((opts[i] && opts[i].value) || '').trim();
            var optVal = optValRaw.toLowerCase();
            if (optVal && (optVal === norm || norm.indexOf(optVal) !== -1 || optVal.indexOf(norm) !== -1)) {
                cityInput.value = optValRaw;
                return;
            }
        }
        var normAscii = normalizeCityMatchKey(rawCity);
        if (normAscii) {
            for (var j = 0; j < opts.length; j++) {
                var ovRaw = String((opts[j] && opts[j].value) || '').trim();
                var ovAscii = normalizeCityMatchKey(ovRaw);
                if (ovAscii && (ovAscii === normAscii || normAscii.indexOf(ovAscii) !== -1 || ovAscii.indexOf(normAscii) !== -1)) {
                    cityInput.value = ovRaw;
                    return;
                }
            }
        }
        if (!cityInput.value.trim()) {
            cityInput.value = rawCity;
        }
    }

    function reverseGeocodeIfNeeded(lat, lng) {
        if (!addrInput) return;
        fetch(GEOCODE_ENDPOINT + '?mode=reverse&lat=' + encodeURIComponent(lat.toFixed(5)) + '&lng=' + encodeURIComponent(lng.toFixed(5)))
            .then(function (r) { return r.ok ? r.json() : null; })
            .then(function (data) {
                if (!data || !data.ok || !data.result) return;
                if (!addrInput.value.trim() && data.result.display_name) {
                    addrInput.value = data.result.display_name;
                }
                if (data.result.city && (!cityInput || !cityInput.value)) {
                    trySelectCityOption(data.result.city);
                }
                updateConfirmationSummary();
            })
            .catch(function () {});
    }

    var pickerHandle = null;
    if (window.BookingOneMap && typeof window.BookingOneMap.initCoordinatePicker === 'function') {
        pickerHandle = window.BookingOneMap.initCoordinatePicker({
            mapId: 'partnerMapCanvas',
            latInputId: 'partnerLatInput',
            lngInputId: 'partnerLngInput',
            statusId: 'partnerMapPickerStatus',
            provinceSelectSelector: '#partnerCityInput',
            addressInputSelector: '#partnerAddressInput',
            boundaryUrl: BOUNDARY_URL,
            provincesUrl: PROVINCES_URL,
            onPick: function (lat, lng, source) {
                if (srcInput && source) srcInput.value = source;
                updateConfirmationSummary();
                if (source === 'maplibre_click' || source === 'maplibre_marker_drag') {
                    reverseGeocodeIfNeeded(lat, lng);
                }
            }
        });
    }

    if (cityInput) {
        cityInput.addEventListener('change', function () {
            if (!pickerHandle || !cityInput.value) return;
            var pInfo = pickerHandle.getProvinceByName(cityInput.value);
            if (pInfo && typeof pInfo.lat === 'number' && typeof pInfo.lng === 'number') {
                pickerHandle.flyTo(pInfo.lat, pInfo.lng, 12);
            }
        });
    }

    // ── Tìm kiếm địa chỉ thông qua ajax/geocode-cache.php (30-day cached, offline-safe) ──
    var searchTimer = null;
    function escapeHtml(s) {
        return String(s == null ? '' : s)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    function renderGeocodeSuggestions(items) {
        if (!suggDropdown) return;
        if (!Array.isArray(items) || items.length === 0) {
            suggDropdown.style.display = 'none';
            suggDropdown.innerHTML = '';
            return;
        }
        suggDropdown.innerHTML = '';
        items.slice(0, 6).forEach(function (item) {
            var row = document.createElement('div');
            row.setAttribute('data-geocode-suggestion', '1');
            row.setAttribute('role', 'option');
            row.style.cssText = 'padding:9px 12px;cursor:pointer;border-bottom:1px solid #f1f5f9;font-size:13px;display:flex;align-items:center;gap:8px';
            row.innerHTML = '<i class="fa-solid fa-location-dot" style="color:#0194f3" aria-hidden="true"></i>'
                + '<div><div style="font-weight:600;color:#1e293b">' + escapeHtml(item.display_name || item.name) + '</div>'
                + '<small style="color:#475569">Tọa độ: ' + Number(item.lat).toFixed(6) + ', ' + Number(item.lng).toFixed(6)
                + (item.city ? (' · ' + escapeHtml(item.city)) : '') + '</small></div>';
            row.addEventListener('click', function () {
                if (searchInput) searchInput.value = item.display_name || item.name || '';
                if (addrInput && (item.display_name || item.name)) {
                    addrInput.value = item.display_name || item.name;
                }
                if (item.city) trySelectCityOption(item.city);
                if (suggDropdown) suggDropdown.style.display = 'none';
                var latNum = Number(item.lat);
                var lngNum = Number(item.lng);
                if (pickerHandle) {
                    pickerHandle.setPosition(latNum, lngNum, true, item.source || 'geocode_cache');
                } else if (Number.isFinite(latNum) && Number.isFinite(lngNum)) {
                    if (latInput) latInput.value = latNum.toFixed(6);
                    if (lngInput) lngInput.value = lngNum.toFixed(6);
                    if (srcInput) srcInput.value = item.source || 'geocode_cache';
                }
                updateConfirmationSummary();
            });
            suggDropdown.appendChild(row);
        });
        suggDropdown.style.display = 'block';
    }

    function runGeocodeSearch(query, autoPickFirst) {
        query = (query || '').trim();
        if (query.length < 2) {
            renderGeocodeSuggestions([]);
            return;
        }
        fetch(GEOCODE_ENDPOINT + '?mode=search&q=' + encodeURIComponent(query))
            .then(function (r) { return r.ok ? r.json() : null; })
            .then(function (data) {
                var list = (data && data.ok && Array.isArray(data.results)) ? data.results : [];
                if (autoPickFirst && list.length > 0) {
                    var top = list[0];
                    if (addrInput && !addrInput.value.trim()) {
                        addrInput.value = top.display_name || top.name || query;
                    }
                    if (top.city) trySelectCityOption(top.city);
                    var topLat = Number(top.lat);
                    var topLng = Number(top.lng);
                    if (pickerHandle) {
                        pickerHandle.setPosition(topLat, topLng, true, top.source || 'geocode_cache');
                    } else if (Number.isFinite(topLat) && Number.isFinite(topLng)) {
                        if (latInput) latInput.value = topLat.toFixed(6);
                        if (lngInput) lngInput.value = topLng.toFixed(6);
                        if (srcInput) srcInput.value = top.source || 'geocode_cache';
                    }
                    renderGeocodeSuggestions([]);
                    updateConfirmationSummary();
                } else {
                    renderGeocodeSuggestions(list);
                }
            })
            .catch(function () {
                renderGeocodeSuggestions([]);
            });
    }

    if (searchInput) {
        searchInput.addEventListener('input', function () {
            if (searchTimer) clearTimeout(searchTimer);
            searchTimer = setTimeout(function () {
                runGeocodeSearch(searchInput.value, false);
            }, 260);
        });
        searchInput.addEventListener('keydown', function (ev) {
            if (ev.key === 'Enter') {
                ev.preventDefault();
                runGeocodeSearch(searchInput.value, true);
            }
        });
    }
    if (searchBtn) {
        searchBtn.addEventListener('click', function () {
            var q = (searchInput ? searchInput.value.trim() : '') || (addrInput ? addrInput.value.trim() : '');
            if (q) runGeocodeSearch(q, true);
        });
    }

    document.addEventListener('click', function (e) {
        if (suggDropdown && !suggDropdown.contains(e.target) && e.target !== searchInput) {
            suggDropdown.style.display = 'none';
        }
    });

    if (latInput) latInput.addEventListener('input', updateConfirmationSummary);
    if (lngInput) lngInput.addEventListener('input', updateConfirmationSummary);
    if (addrInput) addrInput.addEventListener('input', updateConfirmationSummary);

    updateConfirmationSummary();
})();
</script>

<?php include 'includes/footer.php'; ?>

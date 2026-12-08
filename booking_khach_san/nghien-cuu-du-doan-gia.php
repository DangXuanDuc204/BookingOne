<?php
/**
 * booking_khach_san/nghien-cuu-du-doan-gia.php
 * [BC180 WP1 / AUD-180-10] Trang Thực Nghiệm Học Thuật Localhost — Dự Đoán Giá Phòng ADR (EUR, Bồ Đào Nha 2015–2017)
 *
 * BẢO ĐẢM CÔ LẬP TUYỆT ĐỐI (ISOLATION INVARIANTS):
 * - Chỉ cho phép truy cập từ Localhost (`127.0.0.1` / `::1`), trả HTTP 403 cho mọi IP/host khác.
 * - KHÔNG gắn liên kết trong thanh điều hướng, chân trang hay luồng đặt phòng khách hàng BookingOne.
 * - KHÔNG can thiệp bảng giá GIA_PHONG, xếp hạng khách sạn Việt Nam, TripContext hay Checkout.
 * - KHÔNG quy đổi EUR -> VNĐ (`usable_for_vietnam_vnd = false`, mô hình giá VNĐ khóa ở `CHUA_DU_DU_LIEU`).
 * - Tuân thủ 100% BookingOne Design System & CSP `script-src-attr 'none'` (0 inline `on*=`).
 */

// ── 1. CỔNG CHẶN LOCALHOST NGHIÊM NGẶT (127.0.0.1 / ::1 ONLY) ────────────────
$boIsLocalhostRequest = static function (): bool {
    if (PHP_SAPI === 'cli') {
        return true;
    }
    $remoteAddr = trim((string)($_SERVER['REMOTE_ADDR'] ?? ''));
    if (!in_array($remoteAddr, ['127.0.0.1', '::1'], true)) {
        return false;
    }
    foreach (['HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP', 'HTTP_CF_CONNECTING_IP'] as $fwdKey) {
        $fwdVal = trim((string)($_SERVER[$fwdKey] ?? ''));
        if ($fwdVal !== '') {
            $firstHop = trim(explode(',', $fwdVal)[0]);
            if (!in_array($firstHop, ['127.0.0.1', '::1'], true)) {
                return false;
            }
        }
    }
    $host = strtolower(trim((string)($_SERVER['HTTP_HOST'] ?? 'localhost')));
    $hostNoPort = (string)preg_replace('/:\d+$/', '', $host);
    if (!in_array($hostNoPort, ['localhost', '127.0.0.1', '[::1]'], true)) {
        return false;
    }
    return true;
};

if (!$boIsLocalhostRequest()) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    header('X-Robots-Tag: noindex, nofollow');
    exit('403 Forbidden — Trang thực nghiệm học thuật dự đoán ADR (EUR, Bồ Đào Nha) chỉ được phép truy cập cục bộ trên Localhost (127.0.0.1 / ::1).');
}

require_once __DIR__ . '/config/config.php';
if (is_file(__DIR__ . '/includes/ai-recommendation-functions.php')) {
    require_once __DIR__ . '/includes/ai-recommendation-functions.php';
}

if (!headers_sent()) {
    header('X-Robots-Tag: noindex, nofollow');
    header('Cache-Control: no-store, no-cache, must-revalidate');
}

// ── 2. THAM SỐ ĐẦU VÀO MẶC ĐỊNH & CHUẨN HÓA ──────────────────────────────────
$hotelTypes = [
    'City Hotel'   => 'City Hotel (Khách sạn thành phố — Lisbon)',
    'Resort Hotel' => 'Resort Hotel (Khu nghỉ dưỡng — Algarve)',
];
$roomTypes = ['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H'];
$mealOptions = [
    'BB'        => 'BB — Bed & Breakfast (Bao gồm bữa sáng)',
    'HB'        => 'HB — Half Board (Bữa sáng + 1 bữa chính)',
    'SC'        => 'SC — Self Catering (Không bao gồm bữa ăn)',
    'FB'        => 'FB — Full Board (3 bữa/ngày)',
    'Undefined' => 'Undefined (Chưa xác định gói ăn)',
];
$declaredTripOptions = [
    ''               => '-- Không khai báo (để hệ thống suy luận từ cơ cấu khách/đêm) --',
    'business_solo'  => 'Công tác / Cá nhân (business_solo)',
    'couple_leisure' => 'Cặp đôi / Nghỉ dưỡng (couple_leisure)',
    'family_kids'    => 'Gia đình có trẻ nhỏ (family_kids)',
    'group_friends'  => 'Nhóm bạn / Đoàn khách (group_friends)',
];

$reqSrc = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' ? $_POST : $_GET;
$submitted = (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') || !empty($_GET['run']);

$adults           = max(1, min(10, (int)($reqSrc['adults'] ?? 2)));
$children         = max(0, min(10, (int)($reqSrc['children'] ?? 0)));
$babies           = max(0, min(5, (int)($reqSrc['babies'] ?? 0)));
$nights           = max(1, min(30, (int)($reqSrc['nights'] ?? 2)));
$checkinDate      = trim((string)($reqSrc['checkin_date'] ?? '2017-07-15'));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $checkinDate)) {
    $checkinDate = '2017-07-15';
}
$hotelType        = isset($hotelTypes[(string)($reqSrc['hotel_type'] ?? '')]) ? (string)$reqSrc['hotel_type'] : 'City Hotel';
$reservedRoomType = in_array(strtoupper(trim((string)($reqSrc['reserved_room_type'] ?? 'A'))), $roomTypes, true)
    ? strtoupper(trim((string)($reqSrc['reserved_room_type'] ?? 'A')))
    : 'A';
$meal             = isset($mealOptions[(string)($reqSrc['meal'] ?? '')]) ? (string)$reqSrc['meal'] : 'BB';
$declaredTripType = isset($declaredTripOptions[(string)($reqSrc['declared_trip_type'] ?? '')])
    ? (string)$reqSrc['declared_trip_type']
    : '';
$leadTimeRaw      = trim((string)($reqSrc['lead_time'] ?? ''));
$leadTime         = ($leadTimeRaw !== '' && is_numeric($leadTimeRaw)) ? max(0, min(730, (int)$leadTimeRaw)) : null;

$apiResponse  = null;
$apiError     = '';
$apiHttpCode  = 0;

if ($submitted) {
    $payload = [
        'adults'             => $adults,
        'children'           => $children,
        'babies'             => $babies,
        'nights'             => $nights,
        'checkin_date'       => $checkinDate,
        'hotel_type'         => $hotelType,
        'reserved_room_type' => $reservedRoomType,
        'meal'               => $meal,
    ];
    if ($declaredTripType !== '') {
        $payload['declared_trip_type'] = $declaredTripType;
        $payload['trip_type']          = $declaredTripType;
    }
    if ($leadTime !== null) {
        $payload['lead_time'] = $leadTime;
    }

    $flaskBase = function_exists('boGetAiApiBaseUrl') ? boGetAiApiBaseUrl() : 'http://127.0.0.1:5000';
    $endpoint  = rtrim($flaskBase, '/') . '/api/research/eur-price-predict';
    $jsonBody  = json_encode($payload, JSON_UNESCAPED_UNICODE);

    $rawResp = false;
    try {
        if (function_exists('curl_init')) {
            $ch = curl_init($endpoint);
            if ($ch !== false) {
                $hdrs = function_exists('boBuildAiInternalHeaders')
                    ? boBuildAiInternalHeaders(['Content-Type: application/json; charset=utf-8', 'Accept: application/json'])
                    : ['Content-Type: application/json; charset=utf-8', 'Accept: application/json'];
                curl_setopt_array($ch, [
                    CURLOPT_POST              => true,
                    CURLOPT_POSTFIELDS        => $jsonBody,
                    CURLOPT_RETURNTRANSFER    => true,
                    CURLOPT_HTTPHEADER        => $hdrs,
                    CURLOPT_CONNECTTIMEOUT_MS => 1500,
                    CURLOPT_TIMEOUT_MS        => 6000,
                ]);
                $rawResp     = curl_exec($ch);
                $apiHttpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
                curl_close($ch);
            }
        } else {
            $hdrStr = function_exists('boBuildAiInternalHeaderString')
                ? boBuildAiInternalHeaderString(['Content-Type: application/json; charset=utf-8', 'Accept: application/json'])
                : "Content-Type: application/json; charset=utf-8\r\nAccept: application/json\r\n";
            $ctx = stream_context_create([
                'http' => [
                    'method'        => 'POST',
                    'header'        => $hdrStr,
                    'content'       => $jsonBody,
                    'timeout'       => 6,
                    'ignore_errors' => true,
                ],
            ]);
            $rawResp = @file_get_contents($endpoint, false, $ctx);
            if (isset($http_response_header) && is_array($http_response_header)) {
                foreach ($http_response_header as $hLine) {
                    if (preg_match('#^HTTP/\S+\s+(\d{3})#', (string)$hLine, $m)) {
                        $apiHttpCode = (int)$m[1];
                        break;
                    }
                }
            }
        }
    } catch (Throwable $e) {
        $apiError = 'Không thể kết nối tới dịch vụ thực nghiệm cục bộ trên 127.0.0.1:5000.';
    }

    if ($rawResp === false || $rawResp === '') {
        $apiError = 'Không nhận được phản hồi từ API thực nghiệm http://127.0.0.1:5000/api/research/eur-price-predict (kiểm tra dịch vụ Waitress cục bộ).';
    } else {
        $decoded = json_decode((string)$rawResp, true);
        if (is_array($decoded) && !empty($decoded['success']) && $apiHttpCode === 200) {
            $apiResponse = $decoded;
        } else {
            $apiError = is_array($decoded) && !empty($decoded['error'])
                ? ('API trả về mã ' . $apiHttpCode . ': ' . (string)$decoded['error'])
                : ('API thực nghiệm trả về lỗi HTTP ' . $apiHttpCode . '.');
        }
    }
}

$fmtEur = static function ($v): string {
    if ($v === null || !is_numeric($v)) {
        return '—';
    }
    return number_format((float)$v, 2, ',', '.') . ' €';
};

$fmtInterval = static function ($pair) use ($fmtEur): string {
    if (!is_array($pair) || count($pair) < 2) {
        return '—';
    }
    return $fmtEur($pair[0]) . ' – ' . $fmtEur($pair[1]);
};

$pageTitle = 'Thực nghiệm học thuật Localhost — Dự đoán ADR (EUR, Bồ Đào Nha)';
$pageDesc  = 'Trang thực nghiệm học thuật nội bộ trên Localhost so sánh Random Forest và XGBoost trên bộ dữ liệu Hotel Booking Demand (Bồ Đào Nha, EUR, 2015–2017).';
include __DIR__ . '/includes/header.php';
?>
<main id="mainContent" style="min-height:100vh;background:#F8FAFC;padding:28px 16px 48px">
    <div style="max-width:1120px;margin:0 auto">
        <!-- HEADER CÔ LẬP HỌC THUẬT (0 LINK SANG CHECKOUT / LUỒNG ĐẶT PHÒNG) -->
        <div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:12px;margin-bottom:16px">
            <div>
                <span style="display:inline-flex;align-items:center;gap:6px;padding:4px 10px;border-radius:999px;background:#DBEAFE;color:#1D4ED8;font-size:12px;font-weight:700;margin-bottom:8px">
                    <i class="fa-solid fa-flask" aria-hidden="true"></i> Localhost Academic Sandbox · Isolated Research Demo
                </span>
                <h1 style="margin:0;font-size:24px;font-weight:800;color:#0F172A;line-height:1.3">
                    Thực nghiệm dự đoán giá phòng ADR theo đêm (EUR) — Random Forest &amp; XGBoost
                </h1>
            </div>
            <div style="font-size:12px;color:#475569;text-align:right">
                <div><strong>Endpoint nội bộ:</strong> <code>POST 127.0.0.1:5000/api/research/eur-price-predict</code></div>
                <div><strong>Trạng thái ML giá VNĐ:</strong> <span style="color:#B45309;font-weight:700">CHUA_DU_DU_LIEU</span></div>
            </div>
        </div>

        <!-- BANNER CẢNH BÁO PHẠM VI BẮT BUỘC (AUD-180-10) -->
        <section role="alert" aria-label="Cảnh báo phạm vi học thuật"
                 style="margin-bottom:20px;padding:15px 18px;border-radius:12px;background:#FFFBEB;border:2px solid #F59E0B;color:#78350F;display:flex;align-items:flex-start;gap:12px">
            <i class="fa-solid fa-triangle-exclamation" style="font-size:20px;color:#D97706;margin-top:2px;flex-shrink:0" aria-hidden="true"></i>
            <div style="font-size:13.8px;line-height:1.55">
                <div style="font-weight:800;font-size:14.5px;color:#92400E;margin-bottom:4px">
                    Nghiên cứu học thuật Localhost — Dữ liệu Bồ Đào Nha (EUR, 2015–2017) — KHÔNG áp dụng cho giá phòng VNĐ (<code>CHUA_DU_DU_LIEU</code>) hoặc thanh toán BookingOne
                </div>
                <div>
                    Mô hình <strong>Random Forest</strong> và <strong>XGBoost</strong> được huấn luyện theo tách thời gian (chronological split, <code>train = 51.372</code>, <code>val = 11.010</code>, <code>test = 11.006</code>) trên tập dữ liệu <em>Hotel Booking Demand</em> (Antonio et al., 2019 — Bồ Đào Nha, đơn vị <strong>EUR</strong>). Trang này bị chặn ở mức mạng ngoài Localhost (<code>HTTP 403</code>), tuyệt đối <strong>không quy đổi sang VNĐ</strong> và <strong>không liên kết</strong> với bảng giá <code>GIA_PHONG</code> hay xếp hạng khách sạn Việt Nam.
                </div>
            </div>
        </section>

        <!-- FORM CHỌN ĐẶC TRƯNG PORTUGAL EUR -->
        <section style="background:#FFFFFF;border:1px solid #E2E8F0;border-radius:14px;padding:20px;box-shadow:0 4px 16px rgba(15,23,42,0.04);margin-bottom:22px">
            <h2 style="margin:0 0 14px;font-size:16.5px;font-weight:800;color:#0F172A">
                <i class="fa-solid fa-sliders" style="color:#0064D2;margin-right:6px" aria-hidden="true"></i>
                Tham số đầu vào thực nghiệm (Portugal Hotel Booking Demand — EUR)
            </h2>
            <form method="POST" action="nghien-cuu-du-doan-gia.php">
                <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:14px">
                    <div>
                        <label for="resHotelType" style="display:block;font-size:12.5px;font-weight:700;color:#334155;margin-bottom:5px">Loại hình khách sạn (hotel_type)</label>
                        <select id="resHotelType" name="hotel_type" style="width:100%;padding:9px 11px;border:1px solid #CBD5E1;border-radius:8px;font-size:13.5px;background:#fff;color:#0F172A">
                            <?php foreach ($hotelTypes as $htVal => $htLbl): ?>
                            <option value="<?= e($htVal) ?>" <?= $hotelType === $htVal ? 'selected' : '' ?>><?= e($htLbl) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label for="resCheckinDate" style="display:block;font-size:12.5px;font-weight:700;color:#334155;margin-bottom:5px">Ngày nhận phòng (checkin_date)</label>
                        <input id="resCheckinDate" type="date" name="checkin_date" value="<?= e($checkinDate) ?>" required
                               style="width:100%;padding:8px 11px;border:1px solid #CBD5E1;border-radius:8px;font-size:13.5px;color:#0F172A">
                        <small style="display:block;margin-top:3px;font-size:11.2px;color:#64748B">Giai đoạn gốc: 2015–2017 (năm &gt; 2017 sẽ kẹp về 2017 kèm cảnh báo).</small>
                    </div>
                    <div>
                        <label for="resNights" style="display:block;font-size:12.5px;font-weight:700;color:#334155;margin-bottom:5px">Số đêm lưu trú (nights)</label>
                        <input id="resNights" type="number" name="nights" min="1" max="30" value="<?= (int)$nights ?>" required
                               style="width:100%;padding:8px 11px;border:1px solid #CBD5E1;border-radius:8px;font-size:13.5px;color:#0F172A">
                    </div>
                    <div>
                        <label for="resAdults" style="display:block;font-size:12.5px;font-weight:700;color:#334155;margin-bottom:5px">Người lớn (adults)</label>
                        <input id="resAdults" type="number" name="adults" min="1" max="10" value="<?= (int)$adults ?>" required
                               style="width:100%;padding:8px 11px;border:1px solid #CBD5E1;border-radius:8px;font-size:13.5px;color:#0F172A">
                    </div>
                    <div>
                        <label for="resChildren" style="display:block;font-size:12.5px;font-weight:700;color:#334155;margin-bottom:5px">Trẻ em (children)</label>
                        <input id="resChildren" type="number" name="children" min="0" max="10" value="<?= (int)$children ?>"
                               style="width:100%;padding:8px 11px;border:1px solid #CBD5E1;border-radius:8px;font-size:13.5px;color:#0F172A">
                    </div>
                    <div>
                        <label for="resRoomType" style="display:block;font-size:12.5px;font-weight:700;color:#334155;margin-bottom:5px">Mã hạng phòng (reserved_room_type)</label>
                        <select id="resRoomType" name="reserved_room_type" style="width:100%;padding:9px 11px;border:1px solid #CBD5E1;border-radius:8px;font-size:13.5px;background:#fff;color:#0F172A">
                            <?php foreach ($roomTypes as $rtCode): ?>
                            <option value="<?= e($rtCode) ?>" <?= $reservedRoomType === $rtCode ? 'selected' : '' ?>>Hạng phòng <?= e($rtCode) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label for="resMeal" style="display:block;font-size:12.5px;font-weight:700;color:#334155;margin-bottom:5px">Gói bữa ăn (meal)</label>
                        <select id="resMeal" name="meal" style="width:100%;padding:9px 11px;border:1px solid #CBD5E1;border-radius:8px;font-size:13.5px;background:#fff;color:#0F172A">
                            <?php foreach ($mealOptions as $mVal => $mLbl): ?>
                            <option value="<?= e($mVal) ?>" <?= $meal === $mVal ? 'selected' : '' ?>><?= e($mLbl) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label for="resTripType" style="display:block;font-size:12.5px;font-weight:700;color:#334155;margin-bottom:5px">Mục đích khai báo (declared_trip_type)</label>
                        <select id="resTripType" name="declared_trip_type" style="width:100%;padding:9px 11px;border:1px solid #CBD5E1;border-radius:8px;font-size:13.5px;background:#fff;color:#0F172A">
                            <?php foreach ($declaredTripOptions as $dtVal => $dtLbl): ?>
                            <option value="<?= e($dtVal) ?>" <?= $declaredTripType === $dtVal ? 'selected' : '' ?>><?= e($dtLbl) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label for="resLeadTime" style="display:block;font-size:12.5px;font-weight:700;color:#334155;margin-bottom:5px">Số ngày đặt trước (lead_time, tùy chọn)</label>
                        <input id="resLeadTime" type="number" name="lead_time" min="0" max="730"
                               value="<?= $leadTime !== null ? (int)$leadTime : '' ?>"
                               placeholder="Để trống = trung vị train (39 ngày)"
                               style="width:100%;padding:8px 11px;border:1px solid #CBD5E1;border-radius:8px;font-size:13.5px;color:#0F172A">
                    </div>
                </div>
                <div style="margin-top:16px;display:flex;flex-wrap:wrap;align-items:center;gap:12px">
                    <button type="submit"
                            style="display:inline-flex;align-items:center;gap:8px;padding:10px 20px;border:none;border-radius:10px;background:#0064D2;color:#FFFFFF;font-size:14px;font-weight:700;cursor:pointer">
                        <i class="fa-solid fa-chart-line" aria-hidden="true"></i> Chạy dự đoán RF &amp; XGBoost (EUR)
                    </button>
                    <span style="font-size:12px;color:#64748B">
                        Dữ liệu đầu vào gửi hoàn toàn ẩn danh (0 PII) tới máy chủ thực nghiệm nội bộ <code>127.0.0.1:5000</code>.
                    </span>
                </div>
            </form>
        </section>

        <?php if ($apiError !== ''): ?>
        <section role="alert" style="margin-bottom:20px;padding:14px 16px;border-radius:12px;background:#FEF2F2;border:1px solid #FECACA;color:#991B1B;font-size:13.5px">
            <strong><i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i> Không thể chạy thực nghiệm:</strong>
            <?= e($apiError) ?>
        </section>
        <?php endif; ?>

        <?php if (is_array($apiResponse)):
            $preds = (array)($apiResponse['predictions'] ?? []);
            $xgb   = (array)($preds['xgboost_champion_bc178b'] ?? ($preds['xgboost'] ?? []));
            $rf    = (array)($preds['random_forest_chrono_bc178b'] ?? ($preds['random_forest'] ?? []));
            $echo  = (array)($apiResponse['input_echo'] ?? []);
            $declaredOut = (string)($echo['declared_trip_type'] ?? ($apiResponse['declared_trip_type'] ?? ($declaredTripType !== '' ? $declaredTripType : 'Không khai báo')));
            $inferredOut = (string)($echo['model_inferred_trip_persona'] ?? ($echo['inferred_trip_persona'] ?? ($apiResponse['inferred_trip_persona'] ?? '—')));
            $clampedWarn = !empty($echo['out_of_period_year_clamped']) || !empty($apiResponse['out_of_period_warning']);
            $imputedMap  = (array)($echo['imputed_defaults_applied'] ?? ($apiResponse['imputed_features'] ?? []));
        ?>
        <!-- KẾT QUẢ SO SÁNH 2 MÔ HÌNH: RANDOM FOREST & XGBOOST -->
        <section aria-label="Kết quả dự đoán EUR" style="margin-bottom:22px">
            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:16px">
                <!-- CARD 1: XGBOOST -->
                <article style="background:#FFFFFF;border:1.5px solid #93C5FD;border-radius:14px;padding:18px;box-shadow:0 4px 14px rgba(0,100,210,0.06)">
                    <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;margin-bottom:10px">
                        <h3 style="margin:0;font-size:16px;font-weight:800;color:#0F172A">XGBoost (Chronological Champion)</h3>
                        <span style="padding:3px 9px;border-radius:999px;background:#DBEAFE;color:#1D4ED8;font-size:11.5px;font-weight:700">EUR / đêm</span>
                    </div>
                    <div style="font-size:30px;font-weight:800;color:#0064D2;letter-spacing:-0.02em;margin-bottom:4px">
                        <?= e($fmtEur($xgb['predicted_adr_eur'] ?? null)) ?>
                        <span style="font-size:13px;font-weight:600;color:#64748B">/ đêm</span>
                    </div>
                    <div style="font-size:13.5px;color:#334155;margin-bottom:12px">
                        Ước tính tổng <?= (int)$nights ?> đêm: <strong><?= e($fmtEur($xgb['estimated_total_stay_eur'] ?? ($xgb['total_stay_eur'] ?? null))) ?></strong>
                    </div>
                    <div style="background:#F8FAFC;border:1px solid #E2E8F0;border-radius:10px;padding:10px 12px;font-size:12.5px;color:#334155;display:flex;flex-direction:column;gap:6px">
                        <div><strong>Khoảng tin cậy Conformal 80% (Tỷ lệ thích ứng ±30,67%):</strong> <?= e($fmtInterval($xgb['conformal_80pct_relative_eur'] ?? ($xgb['conformal_80_relative_eur'] ?? null))) ?></div>
                        <div><strong>Khoảng tin cậy Conformal 90% (Tỷ lệ thích ứng ±40,33%):</strong> <?= e($fmtInterval($xgb['conformal_90pct_relative_eur'] ?? ($xgb['conformal_90_relative_eur'] ?? null))) ?></div>
                        <div style="color:#64748B"><strong>Conformal cộng (Additive 80% / 90%):</strong> <?= e($fmtInterval($xgb['conformal_80pct_additive_eur'] ?? ($xgb['conformal_80_additive_eur'] ?? null))) ?> · <?= e($fmtInterval($xgb['conformal_90pct_additive_eur'] ?? ($xgb['conformal_90_additive_eur'] ?? null))) ?></div>
                    </div>
                    <div style="margin-top:10px;font-size:11.8px;color:#475569">
                        Benchmark tập kiểm thử thời gian (N=11.006): <strong>Test MAE 23,51 € · R² = 0,6667</strong> (Độ phủ thực tế 80%/90%: 80,05% / 92,04%).
                    </div>
                </article>

                <!-- CARD 2: RANDOM FOREST -->
                <article style="background:#FFFFFF;border:1.5px solid #A7F3D0;border-radius:14px;padding:18px;box-shadow:0 4px 14px rgba(5,150,105,0.06)">
                    <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;margin-bottom:10px">
                        <h3 style="margin:0;font-size:16px;font-weight:800;color:#0F172A">Random Forest (Chronological BC178B)</h3>
                        <span style="padding:3px 9px;border-radius:999px;background:#D1FAE5;color:#065F46;font-size:11.5px;font-weight:700">EUR / đêm</span>
                    </div>
                    <div style="font-size:30px;font-weight:800;color:#047857;letter-spacing:-0.02em;margin-bottom:4px">
                        <?= e($fmtEur($rf['predicted_adr_eur'] ?? null)) ?>
                        <span style="font-size:13px;font-weight:600;color:#64748B">/ đêm</span>
                    </div>
                    <div style="font-size:13.5px;color:#334155;margin-bottom:12px">
                        Ước tính tổng <?= (int)$nights ?> đêm: <strong><?= e($fmtEur($rf['estimated_total_stay_eur'] ?? ($rf['total_stay_eur'] ?? null))) ?></strong>
                    </div>
                    <div style="background:#F8FAFC;border:1px solid #E2E8F0;border-radius:10px;padding:10px 12px;font-size:12.5px;color:#334155;display:flex;flex-direction:column;gap:6px">
                        <div><strong>Khoảng tin cậy Conformal 80% (Tỷ lệ thích ứng ±31,58%):</strong> <?= e($fmtInterval($rf['conformal_80pct_relative_eur'] ?? ($rf['conformal_80_relative_eur'] ?? null))) ?></div>
                        <div><strong>Khoảng tin cậy Conformal 90% (Tỷ lệ thích ứng ±44,15%):</strong> <?= e($fmtInterval($rf['conformal_90pct_relative_eur'] ?? ($rf['conformal_90_relative_eur'] ?? null))) ?></div>
                        <div style="color:#64748B"><strong>Conformal cộng (Additive 80% / 90%):</strong> <?= e($fmtInterval($rf['conformal_80pct_additive_eur'] ?? ($rf['conformal_80_additive_eur'] ?? null))) ?> · <?= e($fmtInterval($rf['conformal_90pct_additive_eur'] ?? ($rf['conformal_90_additive_eur'] ?? null))) ?></div>
                    </div>
                    <div style="margin-top:10px;font-size:11.8px;color:#475569">
                        Benchmark tập kiểm thử thời gian (N=11.006): <strong>Test MAE 24,50 € · R² = 0,6254</strong> (Độ phủ thực tế 80%/90%: 80,01% / 93,17%).
                    </div>
                </article>
            </div>
        </section>

        <!-- MINH BẠCH NGỮ CẢNH & ĐẶC TRƯNG NỘI SUY MẶC ĐỊNH (KHÔNG BỊA ĐẶT ĐẦU VÀO) -->
        <section style="background:#FFFFFF;border:1px solid #E2E8F0;border-radius:14px;padding:18px;box-shadow:0 4px 14px rgba(15,23,42,0.04)">
            <h2 style="margin:0 0 12px;font-size:15.5px;font-weight:800;color:#0F172A">
                <i class="fa-solid fa-eye" style="color:#0284C7;margin-right:6px" aria-hidden="true"></i>
                Minh bạch hóa ngữ cảnh &amp; các đặc trưng dùng giá trị mặc định tập huấn luyện (<code>train N=51.372</code>)
            </h2>
            <div style="display:flex;flex-wrap:wrap;gap:10px;margin-bottom:12px;font-size:13px">
                <span style="padding:5px 11px;border-radius:999px;background:#EFF6FF;border:1px solid #BFDBFE;color:#1E40AF">
                    <strong>declared_trip_type:</strong> <?= e($declaredOut !== '' ? $declaredOut : 'Không khai báo') ?>
                </span>
                <span style="padding:5px 11px;border-radius:999px;background:#F0FDF4;border:1px solid #BBF7D0;color:#166534">
                    <strong>inferred_trip_persona:</strong> <?= e($inferredOut) ?>
                </span>
                <span style="padding:5px 11px;border-radius:999px;background:#FEF2F2;border:1px solid #FECACA;color:#991B1B">
                    <strong>usable_for_vietnam_vnd:</strong> false (0 quy đổi VNĐ)
                </span>
                <?php if ($clampedWarn): ?>
                <span style="padding:5px 11px;border-radius:999px;background:#FFFBEB;border:1px solid #FCD34D;color:#92400E">
                    <i class="fa-solid fa-clock-rotate-left" aria-hidden="true"></i> Năm nhận phòng vượt khung 2015–2017 nên đã được kẹp về 2017 để suy luận trong miền dữ liệu.
                </span>
                <?php endif; ?>
            </div>

            <?php if (!empty($imputedMap)): ?>
            <div style="overflow-x:auto">
                <table style="width:100%;border-collapse:collapse;font-size:12.5px">
                    <thead>
                        <tr style="background:#F8FAFC;text-align:left;border-bottom:1px solid #CBD5E1">
                            <th style="padding:8px 10px;color:#334155">Đặc trưng (Feature)</th>
                            <th style="padding:8px 10px;color:#334155">Giá trị mặc định từ tập train (Imputed Default)</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($imputedMap as $fName => $fVal): ?>
                        <tr style="border-bottom:1px solid #F1F5F9">
                            <td style="padding:7px 10px;font-family:monospace;color:#0F172A"><?= e((string)$fName) ?></td>
                            <td style="padding:7px 10px;color:#475569"><?= e(is_scalar($fVal) ? (string)$fVal : json_encode($fVal, JSON_UNESCAPED_UNICODE)) ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php else: ?>
            <p style="margin:0;font-size:12.5px;color:#64748B">Không có đặc trưng nội suy bổ sung được báo cáo.</p>
            <?php endif; ?>
        </section>
        <?php endif; ?>
    </div>
</main>
</body>
</html>

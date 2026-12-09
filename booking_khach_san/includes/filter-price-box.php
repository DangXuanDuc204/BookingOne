<?php
/**
 * includes/filter-price-box.php — Bộ lọc khoảng giá đa phạm vi + thuế/phí + ngữ cảnh ưu tiên mềm
 * (dùng chung cho khach-san.php & tim-kiem.php; đầy đủ <label for> WCAG 2.2 AA & 0 inline JS).
 */
$curMinP          = isset($minPrice) ? (int)$minPrice : 0;
$curMaxP          = isset($maxPrice) ? (int)$maxPrice : 0;
$curBudgetScope   = isset($budgetScope) ? (string)$budgetScope : (function_exists('boNormalizeBudgetScope') ? boNormalizeBudgetScope(null) : 'per_night_total');
$curBudgetIncTax  = !empty($budgetIncludesTax);
$curTripType      = isset($tripType) ? (string)$tripType : '';
$curSoftPrefs     = isset($softPreferences) && is_array($softPreferences) ? $softPreferences : [];
$curFreeTextNote  = isset($freeTextIntent) ? (string)$freeTextIntent : '';

$scopeOptions = function_exists('boGetBudgetScopeCatalog')
    ? boGetBudgetScopeCatalog()
    : [
        'per_room_night'  => ['label' => 'Tối đa mỗi phòng / mỗi đêm', 'unit_vi' => '/phòng/đêm'],
        'per_night_total' => ['label' => 'Tổng mỗi đêm (tất cả phòng)', 'unit_vi' => '/đêm'],
        'total_stay'      => ['label' => 'Cả kỳ nghỉ', 'unit_vi' => ' cả kỳ nghỉ'],
    ];
$tripOptions = function_exists('boGetTripPurposeCatalog') ? boGetTripPurposeCatalog() : [];
$softPrefChoices = [
    'yen_tinh'      => 'Yên tĩnh',
    'gan_bien'      => 'Gần biển',
    'gan_trung_tam' => 'Gần trung tâm',
    'bua_sang'      => 'Có bữa sáng',
    'ho_boi'        => 'Hồ bơi',
    'ban_lam_viec'  => 'Phù hợp làm việc',
];

$pricePresets = [
    ['label' => 'Dưới 1 triệu',  'min' => 0,       'max' => 1000000],
    ['label' => '1 – 2 triệu',   'min' => 1000000, 'max' => 2000000],
    ['label' => '2 – 4 triệu',   'min' => 2000000, 'max' => 4000000],
    ['label' => 'Trên 4 triệu',  'min' => 4000000, 'max' => 0],
];
?>
<details class="tvl-acc" open>
    <summary class="tvl-acc__sum">
        <span><i class="fa-solid fa-tag" aria-hidden="true" style="color:var(--bo-primary,#0064D2);margin-right:6px"></i>Ngân sách &amp; Khoảng giá</span>
        <i class="fa-solid fa-chevron-down tvl-acc-chev" aria-hidden="true"></i>
    </summary>
    <div class="tvl-acc__body">
        <div style="margin-bottom:8px">
            <label for="filterBudgetScope" style="display:block;font-size:12px;font-weight:700;color:var(--bo-text-secondary,#475569);margin-bottom:4px">Tính ngân sách theo</label>
            <select id="filterBudgetScope" name="budget_scope" style="width:100%;padding:7px 9px;border:1px solid var(--bo-border-strong,#CBD5E1);border-radius:8px;font-size:12.5px;background:#fff;color:var(--bo-text,#0F172A)">
                <?php foreach ($scopeOptions as $sKey => $sMeta): ?>
                <option value="<?= e($sKey) ?>" <?= $curBudgetScope === $sKey ? 'selected' : '' ?>><?= e((string)$sMeta['label']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="tvl-price-presets">
            <?php foreach ($pricePresets as $pp):
                $isActP = ($curMinP === $pp['min'] && $curMaxP === $pp['max'] && ($pp['min'] > 0 || $pp['max'] > 0));
            ?>
            <button type="button"
                    class="tvl-price-preset <?= $isActP ? 'is-active' : '' ?>"
                    aria-pressed="<?= $isActP ? 'true' : 'false' ?>"
                    data-min-price="<?= $pp['min'] > 0 ? $pp['min'] : '' ?>"
                    data-max-price="<?= $pp['max'] > 0 ? $pp['max'] : '' ?>">
                <?= e($pp['label']) ?>
            </button>
            <?php endforeach; ?>
        </div>
        <div class="tvl-price-inputs">
            <div class="filter-cap-field">
                <label for="filterMinPrice" style="display:block;font-size:12px;font-weight:600;color:var(--bo-text-secondary,#475569);margin-bottom:4px">Từ (VNĐ)</label>
                <input type="number" id="filterMinPrice" name="min_price" value="<?= $curMinP > 0 ? $curMinP : '' ?>" min="0" step="100000" placeholder="0">
            </div>
            <div class="filter-cap-field">
                <label for="filterMaxPrice" style="display:block;font-size:12px;font-weight:600;color:var(--bo-text-secondary,#475569);margin-bottom:4px">Đến (VNĐ)</label>
                <input type="number" id="filterMaxPrice" name="max_price" value="<?= $curMaxP > 0 ? $curMaxP : '' ?>" min="0" step="100000" placeholder="Tối đa">
            </div>
        </div>
        <label for="filterBudgetIncTax" style="display:flex;align-items:flex-start;gap:7px;margin-top:9px;font-size:12px;color:#334155;cursor:pointer;line-height:1.4">
            <input type="checkbox" id="filterBudgetIncTax" name="budget_includes_tax" value="1" <?= $curBudgetIncTax ? 'checked' : '' ?> style="margin-top:2px;accent-color:#0064D2">
            <span><strong>Tính đã gồm thuế &amp; phí bắt buộc</strong> theo biểu phí đối tác</span>
        </label>
        <div style="margin-top:5px;font-size:11px;color:#64748B;line-height:1.4">
            <?php if ($curBudgetScope === 'per_room_night'): ?>
                Áp dụng trần giá tối đa cho <strong>từng phòng riêng lẻ ở mọi đêm</strong> (không lấy trung bình tổ hợp).
            <?php endif; ?>
            <?php if ($curBudgetIncTax): ?>
                Đang so khớp ngân sách theo tổng <strong>đã gồm thuế &amp; phí bắt buộc</strong>.
            <?php else: ?>
                Mặc định so khớp theo giá phòng <strong>chưa gồm thuế/phí</strong>; tổng thanh toán cuối tại bước đặt phòng luôn hiển thị đầy đủ <strong>đã gồm thuế &amp; phí bắt buộc</strong>.
            <?php endif; ?>
        </div>
    </div>
</details>

<!-- [BC179 Wave 2] Mục đích chuyến đi & Ưu tiên mềm (KHÔNG ẩn kết quả bắt buộc) -->
<details class="tvl-acc" <?= ($curTripType !== '' || !empty($curSoftPrefs) || $curFreeTextNote !== '') ? 'open' : '' ?>>
    <summary class="tvl-acc__sum">
        <span><i class="fa-solid fa-compass" aria-hidden="true" style="color:var(--bo-primary,#0064D2);margin-right:6px"></i>Mục đích &amp; Ưu tiên thêm</span>
        <i class="fa-solid fa-chevron-down tvl-acc-chev" aria-hidden="true"></i>
    </summary>
    <div class="tvl-acc__body">
        <div style="margin-bottom:9px">
            <label for="filterTripType" style="display:block;font-size:12px;font-weight:700;color:var(--bo-text-secondary,#475569);margin-bottom:4px">Mục đích chuyến đi</label>
            <select id="filterTripType" name="trip_type" style="width:100%;padding:7px 9px;border:1px solid var(--bo-border-strong,#CBD5E1);border-radius:8px;font-size:12.5px;background:#fff;color:var(--bo-text,#0F172A)">
                <option value="" <?= $curTripType === '' ? 'selected' : '' ?>>-- Tất cả chuyến đi --</option>
                <?php foreach ($tripOptions as $tKey => $tMeta): ?>
                <option value="<?= e($tKey) ?>" <?= $curTripType === $tKey ? 'selected' : '' ?>><?= e((string)$tMeta['label']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div style="margin-bottom:9px">
            <div style="font-size:12px;font-weight:700;color:var(--bo-text-secondary,#475569);margin-bottom:5px">Ưu tiên thêm <span style="font-weight:400;color:#64748B">(đưa lên trên, không ẩn chỗ nghỉ)</span></div>
            <div style="display:flex;flex-wrap:wrap;gap:6px">
                <?php foreach ($softPrefChoices as $spKey => $spLbl):
                    $spChecked = in_array($spKey, $curSoftPrefs, true) || in_array($spLbl, $curSoftPrefs, true);
                ?>
                <label style="display:inline-flex;align-items:center;gap:4px;padding:4px 9px;border-radius:999px;font-size:11.8px;font-weight:600;cursor:pointer;border:1px solid <?= $spChecked ? '#0064D2' : '#CBD5E1' ?>;background:<?= $spChecked ? '#EFF6FF' : '#FFFFFF' ?>;color:<?= $spChecked ? '#1D4ED8' : '#334155' ?>">
                    <input type="checkbox" name="soft_preferences[]" value="<?= e($spKey) ?>" <?= $spChecked ? 'checked' : '' ?> style="width:13px;height:13px;accent-color:#0064D2">
                    <span><?= e($spLbl) ?></span>
                </label>
                <?php endforeach; ?>
            </div>
        </div>
        <div>
            <label for="filterFreeTextIntent" style="display:block;font-size:12px;font-weight:700;color:var(--bo-text-secondary,#475569);margin-bottom:4px">Ghi chú nhu cầu mềm (tùy chọn)</label>
            <input type="text" id="filterFreeTextIntent" name="free_text_intent"
                   value="<?= e($curFreeTextNote) ?>"
                   maxlength="240"
                   placeholder="VD: yên tĩnh, gần biển, không cần hồ bơi"
                   style="width:100%;padding:7px 9px;border:1px solid var(--bo-border-strong,#CBD5E1);border-radius:8px;font-size:12.5px;background:#fff;color:var(--bo-text,#0F172A)">
            <small style="display:block;font-size:11px;color:#64748B;margin-top:3px">Hệ thống ưu tiên thứ tự phù hợp hơn, tuyệt đối không tự ý thay đổi bộ lọc bắt buộc của bạn.</small>
        </div>
        <button type="submit" class="bo-btn bo-btn--primary" style="width:100%;margin-top:9px;padding:7px 12px;font-size:12.5px">
            <i class="fa-solid fa-check" aria-hidden="true"></i> Áp dụng ưu tiên
        </button>
    </div>
</details>

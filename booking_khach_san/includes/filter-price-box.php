<?php
/**
 * includes/filter-price-box.php — Bộ lọc khoảng giá mỗi đêm (dùng chung khach-san.php & tim-kiem.php)
 * Sử dụng $minPrice và $maxPrice đã có sẵn ở backend; đầy đủ <label for> chuẩn WCAG 2.2 AA.
 */
$curMinP = isset($minPrice) ? (int)$minPrice : 0;
$curMaxP = isset($maxPrice) ? (int)$maxPrice : 0;
$pricePresets = [
    ['label' => 'Dưới 1 triệu',  'min' => 0,       'max' => 1000000],
    ['label' => '1 – 2 triệu',   'min' => 1000000, 'max' => 2000000],
    ['label' => '2 – 4 triệu',   'min' => 2000000, 'max' => 4000000],
    ['label' => 'Trên 4 triệu',  'min' => 4000000, 'max' => 0],
];
?>
<details class="tvl-acc" open>
    <summary class="tvl-acc__sum">
        <span><i class="fa-solid fa-tag" aria-hidden="true" style="color:var(--bo-primary,#0064D2);margin-right:6px"></i>Khoảng giá / đêm</span>
        <i class="fa-solid fa-chevron-down tvl-acc-chev" aria-hidden="true"></i>
    </summary>
    <div class="tvl-acc__body">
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
    </div>
</details>

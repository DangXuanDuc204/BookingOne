<?php
/**
 * includes/filter-price-box.php — Bộ lọc khoảng giá mỗi đêm (dùng chung khach-san.php & tim-kiem.php)
 * Sử dụng $minPrice và $maxPrice đã có sẵn ở backend.
 */
$curMinP = isset($minPrice) ? (int)$minPrice : 0;
$curMaxP = isset($maxPrice) ? (int)$maxPrice : 0;
$pricePresets = [
    ['label' => 'Dưới 1 triệu',    'min' => 0,       'max' => 1000000],
    ['label' => '1 – 2 triệu',     'min' => 1000000, 'max' => 2000000],
    ['label' => '2 – 4 triệu',     'min' => 2000000, 'max' => 4000000],
    ['label' => 'Trên 4 triệu',    'min' => 4000000, 'max' => 0],
];
?>
<details class="tvl-acc" open>
    <summary class="tvl-acc__sum">
        <span><i class="fa-solid fa-tag" style="color:#0194f3;margin-right:6px"></i>Khoảng giá / đêm</span>
        <i class="fa-solid fa-chevron-down tvl-acc-chev"></i>
    </summary>
    <div class="tvl-acc__body">
        <div class="tvl-price-presets">
            <?php foreach ($pricePresets as $pp):
                $isActP = ($curMinP === $pp['min'] && $curMaxP === $pp['max'] && ($pp['min'] > 0 || $pp['max'] > 0));
            ?>
            <button type="button"
                    class="tvl-price-preset <?= $isActP ? 'is-active' : '' ?>"
                    data-min-price="<?= $pp['min'] > 0 ? $pp['min'] : '' ?>"
                    data-max-price="<?= $pp['max'] > 0 ? $pp['max'] : '' ?>"
                    onclick="var f=this.closest('form');if(f){f.querySelector('[name=min_price]').value=this.dataset.minPrice;f.querySelector('[name=max_price]').value=this.dataset.maxPrice;f.submit();}">
                <?= e($pp['label']) ?>
            </button>
            <?php endforeach; ?>
        </div>
        <div class="tvl-price-inputs">
            <label class="filter-cap-field">Từ (VNĐ)
                <input type="number" name="min_price" value="<?= $curMinP > 0 ? $curMinP : '' ?>" min="0" step="100000" placeholder="0">
            </label>
            <label class="filter-cap-field">Đến (VNĐ)
                <input type="number" name="max_price" value="<?= $curMaxP > 0 ? $curMaxP : '' ?>" min="0" step="100000" placeholder="Tối đa">
            </label>
        </div>
    </div>
</details>

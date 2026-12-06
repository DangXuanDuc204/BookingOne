<?php
/**
 * includes/near-me-bar.php — Nút "Khách sạn gần tôi" + fallback chọn khu vực thủ công khi từ chối quyền vị trí.
 * Chỉ gọi navigator.geolocation khi người dùng chủ động nhấn nút.
 */
?>
<div class="bo-nearme-bar" id="boNearMeBar">
    <button type="button" class="bo-nearme-btn" id="btnNearMeSearch">
        <i class="fa-solid fa-location-crosshairs"></i>
        <span>Khách sạn gần tôi</span>
    </button>
    <span class="bo-nearme-hint">Tìm khách sạn gần vị trí hiện tại (<?= (defined('GOOGLE_MAPS_API_KEY') && GOOGLE_MAPS_API_KEY !== '') ? 'Google Routes' : 'Khoảng cách đường thẳng' ?>) &amp; mở bản đồ</span>
</div>
<div class="bo-nearme-fallback" id="nearMeFallbackBox" hidden>
    <div class="bo-nearme-fallback__msg" id="nearMeFallbackMsg">
        <i class="fa-solid fa-circle-info"></i>
        <span>Không thể lấy vị trí tự động. Vui lòng chọn nhanh thành phố/khu vực bên dưới:</span>
    </div>
    <div class="bo-nearme-fallback__controls">
        <select id="nearMeFallbackCity" class="bo-nearme-select" aria-label="Chọn khu vực tìm khách sạn gần đây">
            <option value="">-- Chọn khu vực / tỉnh thành --</option>
            <option value="10.7769,106.7009|TP. Hồ Chí Minh">TP. Hồ Chí Minh</option>
            <option value="21.0285,105.8542|Hà Nội">Hà Nội</option>
            <option value="16.0610,108.2270|Đà Nẵng">Đà Nẵng</option>
            <option value="20.9558,107.0445|Hạ Long (Quảng Ninh)">Hạ Long (Quảng Ninh)</option>
            <option value="11.9404,108.4583|Đà Lạt (Lâm Đồng)">Đà Lạt (Lâm Đồng)</option>
            <option value="12.2388,109.1967|Nha Trang (Khánh Hòa)">Nha Trang (Khánh Hòa)</option>
            <option value="10.2270,103.9630|Phú Quốc (An Giang)">Phú Quốc (An Giang)</option>
            <option value="10.3460,107.0843|Vũng Tàu">Vũng Tàu</option>
        </select>
        <button type="button" class="bo-nearme-go" id="btnNearMeFallbackGo">Xem khách sạn</button>
    </div>
</div>
<style>
.bo-nearme-bar{display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin-top:10px}
.bo-nearme-btn{display:inline-flex;align-items:center;gap:7px;padding:7px 14px;border-radius:999px;border:1.5px solid #0194f3;background:#eff6ff;color:#0264c8;font-size:13px;font-weight:700;cursor:pointer;transition:all .15s}
.bo-nearme-btn:hover{background:#0194f3;color:#fff}
.bo-nearme-btn:disabled{opacity:.7;cursor:wait}
.bo-nearme-hint{font-size:12.5px;color:#64748b}
.bo-nearme-fallback{margin-top:10px;padding:10px 14px;border-radius:10px;background:#fff7ed;border:1px solid #fed7aa;display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap}
.bo-nearme-fallback[hidden]{display:none}
.bo-nearme-fallback__msg{display:flex;align-items:center;gap:7px;font-size:12.5px;color:#9a3412;font-weight:600}
.bo-nearme-fallback__controls{display:flex;align-items:center;gap:8px;flex-wrap:wrap}
.bo-nearme-select{padding:7px 10px;border:1.5px solid #fdba74;border-radius:8px;font-size:13px;background:#fff;color:#0f172a}
.bo-nearme-go{padding:7px 14px;border:none;border-radius:8px;background:#ff5e1f;color:#fff;font-size:13px;font-weight:700;cursor:pointer}
.bo-nearme-go:hover{background:#ea580c}
</style>
<script nonce="<?= htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') ?>">
(function(){
    var btn = document.getElementById('btnNearMeSearch');
    var fbBox = document.getElementById('nearMeFallbackBox');
    var fbMsg = document.getElementById('nearMeFallbackMsg');
    var fbSel = document.getElementById('nearMeFallbackCity');
    var fbGo  = document.getElementById('btnNearMeFallbackGo');
    if (!btn) return;

    function buildNearMeUrl(lat, lng, place, source) {
        var base = <?= json_encode(BASE_URL . 'tim-kiem.php') ?>;
        var params = new URLSearchParams();
        params.set('near_me', '1');
        params.set('sort', 'khoang_cach');
        params.set('dest_lat', Number(lat).toFixed(6));
        params.set('dest_lng', Number(lng).toFixed(6));
        params.set('dest_place', place);
        params.set('dest_source', source);
        params.set('open_map', '1');

        var form = btn.closest('.tv-search-float, .search-bar-inline') || document;
        var ci = form.querySelector('input[name="checkin"]');
        var co = form.querySelector('input[name="checkout"]');
        var ad = form.querySelector('input[name="adults"]');
        var gu = form.querySelector('input[name="guests"]');
        var ch = form.querySelector('input[name="children"]');
        var ca = form.querySelector('input[name="child_ages"]');
        var rmMode = form.querySelector('input[name="room_mode"]');
        var rm = form.querySelector('input[name="rooms"]');
        if (ci && ci.value) params.set('checkin', ci.value);
        if (co && co.value) params.set('checkout', co.value);
        if (ad && ad.value) { params.set('adults', ad.value); params.set('guests', ad.value); }
        else if (gu && gu.value) { params.set('adults', gu.value); params.set('guests', gu.value); }
        if (ch && ch.value) params.set('children', ch.value);
        if (ca && ca.value) params.set('child_ages', ca.value);
        if (rmMode && rmMode.value) params.set('room_mode', rmMode.value);
        if (rm && !rm.disabled && rm.value) params.set('rooms', rm.value);
        return base + '?' + params.toString();
    }

    function showFallback(message) {
        if (fbMsg) {
            var span = fbMsg.querySelector('span');
            if (span) span.textContent = message;
        }
        if (fbBox) fbBox.hidden = false;
    }

    btn.addEventListener('click', function () {
        if (!navigator.geolocation) {
            showFallback('Trình duyệt không hỗ trợ định vị. Hãy chọn khu vực thủ công bên dưới:');
            return;
        }
        var origHtml = btn.innerHTML;
        btn.disabled = true;
        btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> <span>Đang xác định vị trí...</span>';

        navigator.geolocation.getCurrentPosition(
            function (pos) {
                var lat = pos.coords.latitude;
                var lng = pos.coords.longitude;
                if (lat < 8.0 || lat > 24.0 || lng < 102.0 || lng > 110.0) {
                    btn.disabled = false;
                    btn.innerHTML = origHtml;
                    showFallback('Vị trí hiện tại nằm ngoài phạm vi Việt Nam. Hãy chọn thành phố/khu vực bên dưới:');
                    return;
                }
                window.location.href = buildNearMeUrl(lat, lng, 'Vị trí của tôi', 'geolocation');
            },
            function () {
                btn.disabled = false;
                btn.innerHTML = origHtml;
                showFallback('Bạn đã từ chối quyền vị trí hoặc chưa bật định vị. Hãy chọn thành phố/khu vực bên dưới:');
            },
            { enableHighAccuracy: false, timeout: 8000, maximumAge: 60000 }
        );
    });

    if (fbGo && fbSel) {
        fbGo.addEventListener('click', function () {
            var val = fbSel.value;
            if (!val) { fbSel.focus(); return; }
            var parts = val.split('|');
            var coords = parts[0].split(',');
            var place = parts[1] || 'Khu vực đã chọn';
            window.location.href = buildNearMeUrl(coords[0], coords[1], place, 'manual_fallback');
        });
    }
})();
</script>

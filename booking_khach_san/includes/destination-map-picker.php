<?php
/**
 * includes/destination-map-picker.php — Bộ chọn vị trí trên bản đồ nội bộ BookingOne (MapLibre GL JS + OpenFreeMap).
 * Không hiển thị chuỗi tọa độ dài trên thanh tìm kiếm; không dùng Google Maps JS API hay mở Google Maps ngoài website.
 */
if (!isset($destState)) {
    $destState = resolveCustomerDestination($_GET);
}
$keywordInputId = $keywordInputId ?? 'keyword';
$hasValidDest   = !empty($destState['has_destination']) && !empty($destState['valid']);
$hasDestError   = isset($destState['valid']) && $destState['valid'] === false;
$initPlaceStr   = $hasValidDest ? (string)$destState['dest_place'] : '';
$initSrcStr     = $hasValidDest ? (string)($destState['dest_source'] ?? '') : '';
$displayLabel   = ($initSrcStr === 'geolocation' || $initPlaceStr === 'Vị trí của tôi')
    ? 'Gần vị trí của bạn'
    : (($initSrcStr === 'map_pin' || $initPlaceStr === 'Vị trí đã ghim trên bản đồ')
        ? 'Gần địa điểm đã chọn'
        : ($initPlaceStr !== '' ? $initPlaceStr : 'Gần địa điểm đã chọn'));
?>
<div class="dest-map-picker-wrap" id="customerDestPickerWrap" style="margin-top:10px;text-align:left">
    <div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:10px;background:rgba(255,255,255,0.96);border:1px solid #cbd5e1;border-radius:12px;padding:9px 14px">
        <div style="display:flex;align-items:center;gap:10px;flex:1;min-width:220px">
            <span style="width:32px;height:32px;border-radius:8px;background:#e0f2fe;color:#0284c7;display:inline-flex;align-items:center;justify-content:center;font-size:15px;flex-shrink:0">
                <i class="fa-solid fa-map-pin"></i>
            </span>
            <div style="font-size:13px;line-height:1.4;color:#1e293b">
                <div style="font-weight:700;color:#0f172a">
                    Vị trí tìm kiếm:
                    <span id="selectedDestBadge" style="margin-left:6px;font-size:11px;padding:2px 8px;border-radius:20px;font-weight:600;<?= $hasValidDest ? 'background:#dcfce7;color:#15803d;' : 'background:#f1f5f9;color:#64748b;' ?>">
                        <?= $hasValidDest ? e($displayLabel) : 'Chưa chọn ghim bản đồ' ?>
                    </span>
                </div>
                <div id="selectedDestSummaryLine" style="color:#64748b;font-size:12px;margin-top:1px">
                    <?= $hasValidDest ? ((defined('GOOGLE_MAPS_API_KEY') && GOOGLE_MAPS_API_KEY !== '') ? 'Đang lọc và sắp xếp theo khoảng cách di chuyển.' : 'Đang lọc và sắp xếp theo Khoảng cách đường thẳng.') : 'Tùy chọn: ghim điểm đến trên bản đồ BookingOne để tìm khách sạn gần nhất.' ?>
                </div>
            </div>
        </div>

        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
            <button type="button" id="btnToggleDestMap"
                    style="background:#0194f3;color:#fff;border:none;border-radius:8px;padding:7px 13px;font-size:12.5px;font-weight:700;cursor:pointer;display:inline-flex;align-items:center;gap:6px">
                <i class="fa-solid fa-map-location-dot"></i>
                <span id="btnToggleDestMapLabel"><?= $hasValidDest ? 'Đổi vị trí ghim' : 'Ghim vị trí trên bản đồ' ?></span>
            </button>
            <button type="button" id="btnClearDestPin"
                    style="<?= $hasValidDest ? 'display:inline-flex;' : 'display:none;' ?>background:#fee2e2;color:#b91c1c;border:1px solid #fecaca;border-radius:8px;padding:7px 11px;font-size:12.5px;font-weight:700;cursor:pointer;align-items:center;gap:5px">
                <i class="fa-solid fa-xmark"></i> Xóa ghim
            </button>
        </div>
    </div>

    <?php if ($hasDestError): ?>
    <div id="destCoordErrorAlert" style="display:flex;align-items:center;gap:8px;margin-top:8px;background:#fef2f2;border:1px solid #fecaca;color:#b91c1c;padding:8px 12px;border-radius:10px;font-size:12.5px">
        <i class="fa-solid fa-circle-exclamation"></i>
        <span><?= e($destState['error_message']) ?></span>
    </div>
    <?php endif; ?>

    <div id="customerDestMapPanel" style="display:none;margin-top:10px;background:#fff;border:1.5px solid #cbd5e1;border-radius:14px;padding:14px;box-shadow:0 12px 28px rgba(15,23,42,0.12)">
        <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:8px">
            <span style="font-size:13px;font-weight:700;color:#0f172a">Nhấp lên bản đồ BookingOne hoặc kéo ghim để chọn vị trí</span>
            <span id="destMapPickerStatus" style="font-size:12px;font-weight:600;color:#0369a1"></span>
        </div>
        <div id="boCustomerMapPicker" style="width:100%;height:280px;border-radius:10px;border:1px solid #cbd5e1;overflow:hidden;background:#f1f5f9"></div>
        <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:10px">
            <button type="button" id="btnCloseDestMapPanel" style="padding:7px 13px;border:1px solid #cbd5e1;background:#fff;border-radius:8px;font-size:12.5px;font-weight:600;cursor:pointer">Đóng</button>
            <button type="button" id="btnApplyDestMapPin" style="padding:7px 14px;border:none;background:#ff5e1f;color:#fff;border-radius:8px;font-size:12.5px;font-weight:700;cursor:pointer">Áp dụng vị trí &amp; tìm kiếm</button>
        </div>
    </div>
</div>

<script>
(function () {
    var wrap = document.getElementById('customerDestPickerWrap');
    var kwInput = document.getElementById(<?= json_encode($keywordInputId) ?>);
    var form = kwInput ? kwInput.closest('form') : (wrap ? wrap.parentElement.querySelector('form') : null);
    var btnToggle = document.getElementById('btnToggleDestMap');
    var btnClear  = document.getElementById('btnClearDestPin');
    var panel     = document.getElementById('customerDestMapPanel');
    var btnClose  = document.getElementById('btnCloseDestMapPanel');
    var btnApply  = document.getElementById('btnApplyDestMapPin');
    var statusEl  = document.getElementById('destMapPickerStatus');
    if (!wrap || !form || !btnToggle || !panel) return;

    function ensureH(name) {
        var el = form.querySelector('input[name="' + name + '"]');
        if (!el) {
            el = document.createElement('input');
            el.type = 'hidden';
            el.name = name;
            form.appendChild(el);
        }
        return el;
    }

    var mapInited = false;
    var tempLat = parseFloat((ensureH('dest_lat').value || '').trim());
    var tempLng = parseFloat((ensureH('dest_lng').value || '').trim());

    function initMapIfNeeded() {
        if (mapInited || !window.maplibregl) return;
        mapInited = true;
        var hasInit = Number.isFinite(tempLat) && Number.isFinite(tempLng) && tempLat >= 8 && tempLat <= 24 && tempLng >= 102 && tempLng <= 110;
        var map = new maplibregl.Map({
            container: 'boCustomerMapPicker',
            style: 'https://tiles.openfreemap.org/styles/liberty',
            center: hasInit ? [tempLng, tempLat] : [106.7009, 10.7769],
            zoom: hasInit ? 13 : 5.5
        });
        map.addControl(new maplibregl.NavigationControl({ showCompass: false }), 'bottom-right');
        var marker = null;
        function setPin(lat, lng) {
            if (lat < 8 || lat > 24 || lng < 102 || lng > 110) {
                if (statusEl) statusEl.textContent = 'Vui lòng chọn vị trí trong lãnh thổ Việt Nam.';
                return;
            }
            tempLat = lat; tempLng = lng;
            if (!marker) {
                marker = new maplibregl.Marker({ draggable: true, color: '#0194f3' }).setLngLat([lng, lat]).addTo(map);
                marker.on('dragend', function () {
                    var p = marker.getLngLat();
                    setPin(p.lat, p.lng);
                });
            } else {
                marker.setLngLat([lng, lat]);
            }
            if (statusEl) statusEl.textContent = 'Đã chọn vị trí trên bản đồ BookingOne. Bấm "Áp dụng vị trí & tìm kiếm".';
        }
        if (hasInit) setPin(tempLat, tempLng);
        map.on('click', function (ev) { setPin(ev.lngLat.lat, ev.lngLat.lng); });
    }

    btnToggle.addEventListener('click', function () {
        var show = panel.style.display === 'none';
        panel.style.display = show ? 'block' : 'none';
        if (show) {
            if (!window.maplibregl) {
                var css = document.createElement('link');
                css.rel = 'stylesheet';
                css.href = <?= json_encode(asset('assets/vendor/maplibre/maplibre-gl.css')) ?>;
                document.head.appendChild(css);
                var sc = document.createElement('script');
                sc.src = <?= json_encode(asset('assets/vendor/maplibre/maplibre-gl.js')) ?>;
                sc.onload = initMapIfNeeded;
                document.body.appendChild(sc);
            } else {
                setTimeout(initMapIfNeeded, 30);
            }
        }
    });

    if (btnClose) btnClose.addEventListener('click', function () { panel.style.display = 'none'; });

    if (btnApply) {
        btnApply.addEventListener('click', function () {
            if (!Number.isFinite(tempLat) || !Number.isFinite(tempLng)) {
                if (statusEl) statusEl.textContent = 'Hãy nhấp lên bản đồ để chọn vị trí trước.';
                return;
            }
            ensureH('dest_lat').value = tempLat.toFixed(6);
            ensureH('dest_lng').value = tempLng.toFixed(6);
            ensureH('dest_place').value = 'Vị trí đã ghim trên bản đồ';
            ensureH('dest_source').value = 'map_pin';
            ensureH('destination_type').value = 'near_me';
            ensureH('near_me').value = '1';
            ensureH('sort').value = 'khoang_cach';
            if (!ensureH('radius').value) ensureH('radius').value = '10';
            ensureH('open_map').value = '1';
            if (kwInput && (kwInput.value.trim() === 'Vị trí của tôi' || kwInput.value.trim() === 'Vị trí đã ghim trên bản đồ')) {
                kwInput.value = '';
            }
            form.submit();
        });
    }

    if (btnClear) {
        btnClear.addEventListener('click', function () {
            ['dest_lat', 'dest_lng', 'dest_place', 'dest_source', 'destination_type', 'selected_hotel_id', 'near_me', 'radius', 'open_map'].forEach(function (k) {
                var el = form.querySelector('input[name="' + k + '"]');
                if (el) el.value = '';
            });
            var sortEl = form.querySelector('input[name="sort"]');
            if (sortEl && sortEl.value === 'khoang_cach') sortEl.remove();
            if (kwInput && (kwInput.value.trim() === 'Vị trí của tôi' || kwInput.value.trim() === 'Vị trí đã ghim trên bản đồ')) {
                kwInput.value = '';
            }
            var badge = document.getElementById('selectedDestBadge');
            if (badge) { badge.textContent = 'Chưa chọn ghim bản đồ'; badge.style.background = '#f1f5f9'; badge.style.color = '#64748b'; }
            btnClear.style.display = 'none';
            if (window.location.pathname.indexOf('tim-kiem.php') !== -1 || window.location.pathname.indexOf('khach-san.php') !== -1) {
                form.submit();
            }
        });
    }
})();
</script>

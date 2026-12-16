<?php
/**
 * includes/destination-map-picker.php — Bộ chọn vị trí trên bản đồ BookingOne (MapLibre GL JS + OpenFreeMap / OSM fallback).
 * Bảo toàn loai_hinh & bộ lọc hiện hành khi áp dụng hoặc xóa ghim vị trí.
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
<style>
#customerDestPickerWrap .dest-map-picker-info{min-width:0;flex:1 1 200px}
#customerDestPickerWrap #selectedDestBadge{display:inline-block;margin-top:3px;max-width:100%;white-space:normal;overflow-wrap:break-word;vertical-align:middle}
#customerDestPickerWrap .dest-map-picker-actions{display:flex;align-items:center;flex-wrap:wrap;gap:6px;max-width:100%}
@media (max-width:480px){
  #customerDestPickerWrap .dest-map-picker-bar{flex-direction:column;align-items:stretch;gap:10px !important;padding:12px !important}
  #customerDestPickerWrap .dest-map-picker-info{flex:0 0 auto !important;width:100%}
  #customerDestPickerWrap .dest-map-picker-actions{width:100%;justify-content:flex-start}
}
</style>
<div class="dest-map-picker-wrap" id="customerDestPickerWrap" style="margin-top:0;text-align:left;display:inline-flex;flex-direction:column;align-items:flex-start;max-width:100%">
    <div class="dest-map-picker-bar" style="display:inline-flex;flex-wrap:wrap;align-items:center;gap:8px;background:transparent;border:0;padding:0">
        <span id="selectedDestBadge" style="display:none"><?= $hasValidDest ? e($displayLabel) : '' ?></span>
        <span id="selectedDestSummaryLine" style="display:none"></span>
        <div class="dest-map-picker-actions" style="display:inline-flex;align-items:center;gap:6px;flex-wrap:wrap">
            <button type="button" id="btnToggleDestMap"
                    aria-expanded="false"
                    aria-controls="customerDestMapPanel"
                    style="background:#FFFFFF;color:#0194F3;border:1px solid #BAE6FD;border-radius:999px;padding:6px 13px;font-size:12.5px;font-weight:700;cursor:pointer;display:inline-flex;align-items:center;gap:6px">
                <i class="fa-solid fa-map-location-dot" aria-hidden="true"></i>
                <span id="btnToggleDestMapLabel"><?= $hasValidDest ? e($displayLabel) : 'Chọn điểm trên bản đồ' ?></span>
            </button>
            <button type="button" id="btnClearDestPin"
                    title="Xóa vị trí đang chọn"
                    style="<?= $hasValidDest ? 'display:inline-flex;' : 'display:none;' ?>background:#F1F5F9;color:#475569;border:1px solid #CBD5E1;border-radius:999px;padding:6px 10px;font-size:12px;font-weight:700;cursor:pointer;align-items:center;gap:4px">
                <i class="fa-solid fa-xmark" aria-hidden="true"></i> Bỏ vị trí
            </button>
        </div>
    </div>

    <?php if ($hasDestError): ?>
    <div id="destCoordErrorAlert" style="display:flex;align-items:center;gap:8px;margin-top:8px;background:var(--bo-danger-bg,#FEF2F2);border:1px solid var(--bo-danger-border,#FECACA);color:var(--bo-danger,#B91C1C);padding:8px 12px;border-radius:10px;font-size:12.5px">
        <i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i>
        <span><?= e($destState['error_message']) ?></span>
    </div>
    <?php endif; ?>

    <div id="customerDestMapPanel" style="display:none;margin-top:10px;background:#fff;border:1.5px solid var(--bo-border-strong,#CBD5E1);border-radius:14px;padding:14px;box-shadow:var(--bo-shadow-2,0 10px 25px rgba(15,23,42,0.12))">
        <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:8px">
            <span style="font-size:13px;font-weight:700;color:var(--bo-text,#0F172A)">Nhấp lên bản đồ hoặc kéo ghim để chọn vị trí</span>
            <span id="destMapPickerStatus" style="font-size:12px;font-weight:600;color:var(--bo-primary,#0064D2)"></span>
        </div>
        <div id="destMapFallbackBanner" role="status" aria-live="polite" style="display:none;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap;margin-bottom:8px;padding:7px 10px;border-radius:8px;background:var(--bo-warning-bg,#FFFBEB);border:1px solid var(--bo-warning-border,#FDE68A);color:var(--bo-warning,#B45309);font-size:12px;line-height:1.4">
            <span id="destMapFallbackBannerText"></span>
            <button type="button" id="btnRetryDestMapTiles" style="display:none;padding:4px 9px;border:1px solid var(--bo-warning,#B45309);background:#fff;color:var(--bo-warning,#B45309);border-radius:6px;font-size:11.5px;font-weight:700;cursor:pointer">
                <i class="fa-solid fa-rotate-right" aria-hidden="true"></i> Thử tải lại
            </button>
        </div>
        <div id="boCustomerMapPicker" style="width:100%;height:280px;border-radius:10px;border:1px solid var(--bo-border-strong,#CBD5E1);overflow:hidden;background:var(--bo-surface-subtle,#F1F5F9)"></div>
        <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:10px">
            <button type="button" id="btnCloseDestMapPanel" style="padding:7px 13px;border:1px solid var(--bo-border-strong,#CBD5E1);background:#fff;color:var(--bo-text,#0F172A);border-radius:8px;font-size:12.5px;font-weight:600;cursor:pointer">Đóng</button>
            <button type="button" id="btnApplyDestMapPin" style="padding:7px 14px;border:none;background:var(--bo-cta,#C2410C);color:#fff;border-radius:8px;font-size:12.5px;font-weight:700;cursor:pointer">Áp dụng vị trí &amp; tìm kiếm</button>
        </div>
    </div>
</div>

<script nonce="<?= htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') ?>">
(function () {
    var wrap = document.getElementById('customerDestPickerWrap');
    var kwInput = document.getElementById(<?= json_encode($keywordInputId, JSON_HEX_TAG) ?>);
    var form = kwInput ? kwInput.closest('form') : (wrap ? wrap.parentElement.querySelector('form') : null);
    var btnToggle = document.getElementById('btnToggleDestMap');
    var btnClear  = document.getElementById('btnClearDestPin');
    var panel     = document.getElementById('customerDestMapPanel');
    var btnClose  = document.getElementById('btnCloseDestMapPanel');
    var btnApply  = document.getElementById('btnApplyDestMapPin');
    var statusEl  = document.getElementById('destMapPickerStatus');
    var bannerEl  = document.getElementById('destMapFallbackBanner');
    var bannerTxt = document.getElementById('destMapFallbackBannerText');
    var btnRetry  = document.getElementById('btnRetryDestMapTiles');
    if (!wrap || !form || !btnToggle || !panel) return;

    var OPENFREEMAP_STYLE = 'https://tiles.openfreemap.org/styles/bright';
    var OSM_RASTER_FALLBACK_STYLE = {
        version: 8,
        sources: {
            osm: {
                type: 'raster',
                tiles: ['https://tile.openstreetmap.org/{z}/{x}/{y}.png'],
                tileSize: 256,
                attribution: '© OpenStreetMap contributors'
            }
        },
        layers: [{ id: 'osm-tiles', type: 'raster', source: 'osm', minzoom: 0, maxzoom: 19 }]
    };

    function showBanner(msg, level, allowRetry) {
        if (!bannerEl || !bannerTxt) return;
        bannerTxt.textContent = msg;
        if (level === 'info') {
            bannerEl.style.background = '#EFF6FF';
            bannerEl.style.borderColor = '#BFDBFE';
            bannerEl.style.color = '#0064D2';
        } else {
            bannerEl.style.background = '#FFFBEB';
            bannerEl.style.borderColor = '#FDE68A';
            bannerEl.style.color = '#B45309';
        }
        bannerEl.style.display = 'flex';
        if (btnRetry) btnRetry.style.display = allowRetry ? 'inline-flex' : 'none';
    }

    function hideBanner() {
        if (bannerEl) bannerEl.style.display = 'none';
        if (btnRetry) btnRetry.style.display = 'none';
    }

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

    function preserveCategoryAndFilters() {
        var curParams = new URLSearchParams(window.location.search);
        ['loai_hinh', 'stars', 'min_price', 'max_price', 'min_rating', 'dat_ngay', 'bed_mode'].forEach(function (key) {
            var existing = form.querySelector('input[name="' + key + '"]');
            if (existing && existing.value !== '') return;
            var val = curParams.get(key);
            if (val !== null && val !== '') {
                ensureH(key).value = val;
            }
        });
        if (!form.querySelector('input[name="bed_types[]"]')) {
            curParams.getAll('bed_types[]').forEach(function (bt) {
                if (bt) {
                    var inp = document.createElement('input');
                    inp.type = 'hidden';
                    inp.name = 'bed_types[]';
                    inp.value = bt;
                    form.appendChild(inp);
                }
            });
        }
    }

    var mapInited = false;
    var mapInstance = null;
    var fallbackApplied = false;
    var fallbackTilesSucceeded = 0;
    var fallbackTileErrors = 0;
    var loadTimer = null;
    var retryTimer = null;
    var tempLat = parseFloat((ensureH('dest_lat').value || '').trim());
    var tempLng = parseFloat((ensureH('dest_lng').value || '').trim());

    function clearTimers() {
        if (loadTimer) { clearTimeout(loadTimer); loadTimer = null; }
        if (retryTimer) { clearTimeout(retryTimer); retryTimer = null; }
    }

    function applyOsmFallback() {
        if (!mapInstance || fallbackApplied) return false;
        fallbackApplied = true;
        fallbackTilesSucceeded = 0;
        fallbackTileErrors = 0;
        try {
            mapInstance.setStyle(OSM_RASTER_FALLBACK_STYLE);
            if (retryTimer) clearTimeout(retryTimer);
            retryTimer = setTimeout(function () {
                if (mapInstance && (!mapInstance.isStyleLoaded() || !mapInstance.areTilesLoaded()) && fallbackTilesSucceeded === 0) {
                    showBanner('Không thể tải nền bản đồ lúc này. Bạn vẫn có thể tìm kiếm theo tên địa điểm hoặc thử tải lại.', 'warn', true);
                }
            }, 8000);
            return true;
        } catch (err) {
            showBanner('Không thể chuyển sang nền bản đồ dự phòng. Vui lòng thử lại hoặc nhập địa điểm tìm kiếm.', 'warn', true);
            return false;
        }
    }

    function scheduleWatchdog() {
        clearTimers();
        loadTimer = setTimeout(function () {
            if (mapInstance && (!mapInstance.isStyleLoaded() || !mapInstance.areTilesLoaded())) {
                if (!applyOsmFallback()) {
                    showBanner('Không thể tải nền bản đồ lúc này. Vui lòng kiểm tra kết nối mạng hoặc nhập địa điểm tìm kiếm.', 'warn', true);
                }
            }
        }, 6500);
    }

    function initMapIfNeeded() {
        if (mapInited) {
            if (mapInstance) mapInstance.resize();
            return;
        }
        if (!window.maplibregl) {
            showBanner('Không thể tải thư viện bản đồ. Vui lòng nhập trực tiếp tên địa điểm vào ô tìm kiếm.', 'warn', false);
            return;
        }
        mapInited = true;
        fallbackApplied = false;
        fallbackTilesSucceeded = 0;
        fallbackTileErrors = 0;
        hideBanner();

        var hasInit = Number.isFinite(tempLat) && Number.isFinite(tempLng) && tempLat >= 8 && tempLat <= 24 && tempLng >= 102 && tempLng <= 110;
        try {
            mapInstance = new maplibregl.Map({
                container: 'boCustomerMapPicker',
                style: OPENFREEMAP_STYLE,
                center: hasInit ? [tempLng, tempLat] : [106.7009, 10.7769],
                zoom: hasInit ? 13 : 5.5,
                attributionControl: true
            });
        } catch (err) {
            mapInited = false;
            showBanner('Trình duyệt không hỗ trợ hiển thị bản đồ. Bạn vẫn có thể tìm kiếm theo tên địa điểm.', 'warn', false);
            return;
        }
        mapInstance.addControl(new maplibregl.NavigationControl({ showCompass: false }), 'bottom-right');
        mapInstance.on('style.load', function () {
            try {
                var st = mapInstance.getStyle();
                if (!st || !Array.isArray(st.layers)) return;
                st.layers.forEach(function (layer) {
                    var id = String(layer.id || '').toLowerCase();
                    try {
                        if (layer.type === 'background') mapInstance.setPaintProperty(layer.id, 'background-color', '#F1F5F2');
                        else if (layer.type === 'fill') {
                            if (id.indexOf('water') !== -1) mapInstance.setPaintProperty(layer.id, 'fill-color', '#AADAFF');
                            else if (id.indexOf('park') !== -1 || id.indexOf('grass') !== -1 || id.indexOf('wood') !== -1 || id.indexOf('forest') !== -1 || id.indexOf('landcover') !== -1 || id.indexOf('meadow') !== -1) mapInstance.setPaintProperty(layer.id, 'fill-color', '#D7F0DC');
                            else if (id.indexOf('building') !== -1) mapInstance.setPaintProperty(layer.id, 'fill-color', '#E8ECEF');
                            else if (id.indexOf('residential') !== -1 || id.indexOf('landuse') !== -1) mapInstance.setPaintProperty(layer.id, 'fill-color', '#F4F6F8');
                        } else if (layer.type === 'line') {
                            if (id.indexOf('water') !== -1) mapInstance.setPaintProperty(layer.id, 'line-color', '#AADAFF');
                            else if (id.indexOf('casing') !== -1) mapInstance.setPaintProperty(layer.id, 'line-color', '#D1D9E0');
                            else if (id.indexOf('motorway') !== -1 || id.indexOf('trunk') !== -1 || id.indexOf('highway') !== -1 || id.indexOf('primary') !== -1 || id.indexOf('secondary') !== -1) mapInstance.setPaintProperty(layer.id, 'line-color', '#FFFFFF');
                        }
                    } catch (e) {}
                });
            } catch (e) {}
        });

        mapInstance.on('error', function () {
            if (!fallbackApplied) {
                applyOsmFallback();
            } else {
                fallbackTileErrors++;
                if (fallbackTilesSucceeded === 0) {
                    showBanner('Không thể tải nền bản đồ lúc này. Bạn vẫn có thể tìm kiếm theo tên địa điểm hoặc thử tải lại.', 'warn', true);
                }
            }
        });
        mapInstance.on('data', function (e) {
            if (fallbackApplied && e && e.dataType === 'source' && e.tile && e.tile.state === 'loaded') {
                fallbackTilesSucceeded++;
                clearTimers();
                hideBanner();
            }
        });
        mapInstance.on('idle', function () {
            if (!mapInstance) return;
            if (mapInstance.isStyleLoaded() && mapInstance.areTilesLoaded()) {
                if (fallbackApplied && fallbackTileErrors > 0 && fallbackTilesSucceeded === 0) {
                    showBanner('Không thể tải nền bản đồ lúc này. Vui lòng thử tải lại hoặc tìm kiếm theo tên địa điểm.', 'warn', true);
                } else {
                    clearTimers();
                    hideBanner();
                }
            }
        });

        scheduleWatchdog();

        var marker = null;
        function setPin(lat, lng) {
            if (lat < 8 || lat > 24 || lng < 102 || lng > 110) {
                if (statusEl) statusEl.textContent = 'Vui lòng chọn vị trí trong lãnh thổ Việt Nam.';
                return;
            }
            tempLat = lat; tempLng = lng;
            if (!marker) {
                marker = new maplibregl.Marker({ draggable: true, color: '#0064D2' }).setLngLat([lng, lat]).addTo(mapInstance);
                marker.on('dragend', function () {
                    var p = marker.getLngLat();
                    setPin(p.lat, p.lng);
                });
            } else {
                marker.setLngLat([lng, lat]);
            }
            if (statusEl) statusEl.textContent = 'Đã chọn vị trí trên bản đồ. Bấm "Áp dụng vị trí & tìm kiếm".';
        }
        if (hasInit) setPin(tempLat, tempLng);
        mapInstance.on('click', function (ev) { setPin(ev.lngLat.lat, ev.lngLat.lng); });
    }

    if (btnRetry) {
        btnRetry.addEventListener('click', function () {
            if (!mapInstance) {
                mapInited = false;
                initMapIfNeeded();
                return;
            }
            fallbackApplied = false;
            fallbackTilesSucceeded = 0;
            fallbackTileErrors = 0;
            hideBanner();
            try {
                mapInstance.setStyle(OPENFREEMAP_STYLE);
                scheduleWatchdog();
            } catch (err) {
                applyOsmFallback();
            }
        });
    }

    btnToggle.addEventListener('click', function () {
        var show = panel.style.display === 'none';
        panel.style.display = show ? 'block' : 'none';
        btnToggle.setAttribute('aria-expanded', show ? 'true' : 'false');
        if (show) {
            if (!window.maplibregl) {
                var css = document.createElement('link');
                css.rel = 'stylesheet';
                css.href = <?= json_encode(asset('assets/vendor/maplibre/maplibre-gl.css'), JSON_HEX_TAG | JSON_UNESCAPED_SLASHES) ?>;
                document.head.appendChild(css);
                var sc = document.createElement('script');
                sc.src = <?= json_encode(asset('assets/vendor/maplibre/maplibre-gl.js'), JSON_HEX_TAG | JSON_UNESCAPED_SLASHES) ?>;
                sc.onload = initMapIfNeeded;
                sc.onerror = function () {
                    showBanner('Không thể tải thư viện bản đồ. Bạn vẫn có thể tìm kiếm theo tên địa điểm.', 'warn', false);
                };
                document.body.appendChild(sc);
            } else {
                setTimeout(initMapIfNeeded, 30);
            }
        }
    });

    if (btnClose) btnClose.addEventListener('click', function () {
        panel.style.display = 'none';
        btnToggle.setAttribute('aria-expanded', 'false');
    });

    if (btnApply) {
        btnApply.addEventListener('click', function () {
            if (!Number.isFinite(tempLat) || !Number.isFinite(tempLng)) {
                if (statusEl) statusEl.textContent = 'Hãy nhấp lên bản đồ để chọn vị trí trước.';
                return;
            }
            preserveCategoryAndFilters();
            var clearEl = form.querySelector('input[name="clear_dest"]');
            if (clearEl) clearEl.remove();
            ensureH('dest_lat').value = tempLat.toFixed(6);
            ensureH('dest_lng').value = tempLng.toFixed(6);
            ensureH('dest_place').value = 'Vị trí đã ghim trên bản đồ';
            ensureH('dest_source').value = 'map_pin';
            ensureH('destination_type').value = 'near_me';
            ensureH('near_me').value = '1';
            ensureH('sort').value = 'khoang_cach';
            if (!ensureH('radius').value) ensureH('radius').value = '10';
            if (kwInput && (kwInput.value.trim() === 'Vị trí của tôi' || kwInput.value.trim() === 'Vị trí đã ghim trên bản đồ')) {
                kwInput.value = '';
            }
            form.submit();
        });
    }

    if (btnClear) {
        btnClear.addEventListener('click', function () {
            preserveCategoryAndFilters();
            ['dest_lat', 'dest_lng', 'dest_place', 'dest_source', 'destination_type', 'selected_hotel_id', 'landmark_id', 'landmark_slug', 'near_me', 'radius', 'open_map'].forEach(function (k) {
                var el = form.querySelector('input[name="' + k + '"]');
                if (el) el.value = '';
            });
            ensureH('clear_dest').value = '1';
            var sortEl = form.querySelector('input[name="sort"]');
            if (sortEl && sortEl.value === 'khoang_cach') sortEl.remove();
            if (kwInput && (kwInput.value.trim() === 'Vị trí của tôi' || kwInput.value.trim() === 'Vị trí đã ghim trên bản đồ')) {
                kwInput.value = '';
            }
            var badge = document.getElementById('selectedDestBadge');
            if (badge) { badge.textContent = 'Chưa chọn ghim bản đồ'; badge.style.background = '#F1F5F9'; badge.style.color = '#64748B'; }
            btnClear.style.display = 'none';
            if (
                window.location.pathname.indexOf('tim-kiem.php') !== -1 ||
                window.location.pathname.indexOf('khach-san.php') !== -1 ||
                window.location.pathname.indexOf('goi-y-khach-san.php') !== -1
            ) {
                form.submit();
            }
        });
    }
})();
</script>

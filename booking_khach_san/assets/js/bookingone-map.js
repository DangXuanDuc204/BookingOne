/* [BC87 / BC175] BookingOne MapLibre GL JS + OpenFreeMap + OSM Fallback + Clean 4:3 Popups */
window.BookingOneMap = (function () {
    'use strict';

    var OPENFREEMAP_STYLE = 'https://tiles.openfreemap.org/styles/liberty';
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
    var VN_LAT_MIN = 8.0, VN_LAT_MAX = 24.0, VN_LNG_MIN = 102.0, VN_LNG_MAX = 110.0;

    function isValidVietnamCoord(lat, lng) {
        return Number.isFinite(lat) && Number.isFinite(lng)
            && lat >= VN_LAT_MIN && lat <= VN_LAT_MAX
            && lng >= VN_LNG_MIN && lng <= VN_LNG_MAX;
    }

    function esc(str) {
        return String(str || '').replace(/[&<>"']/g, function (m) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[m];
        });
    }

    function propertyTypeIcon(propertyType) {
        var t = String(propertyType || '').toLowerCase();
        if (t.indexOf('resort') !== -1) return 'fa-umbrella-beach';
        if (t.indexOf('homestay') !== -1) return 'fa-house-chimney';
        if (t.indexOf('biệt thự') !== -1 || t.indexOf('villa') !== -1) return 'fa-building-columns';
        if (t.indexOf('căn hộ') !== -1) return 'fa-building';
        return 'fa-hotel';
    }

    function isSafeRealPhotoUrl(url) {
        var s = String(url || '').trim();
        if (!s) return false;
        var low = s.toLowerCase();
        if (low.indexOf('data:') === 0) return false;
        if (low.indexOf('default-property') !== -1 || low.indexOf('default-room') !== -1) return false;
        return true;
    }

    function ensurePopupStyles() {
        if (document.getElementById('bo-map-popup-bc175-style')) return;
        var st = document.createElement('style');
        st.id = 'bo-map-popup-bc175-style';
        st.textContent = ''
            + '.maplibregl-popup-content{padding:0;overflow:hidden;border-radius:12px}'
            + '.tvl-map-popup-media{position:relative;width:100%;aspect-ratio:4/3;margin:0;padding:0;line-height:0;overflow:hidden;background:#F1F5F9;display:block}'
            + '.tvl-map-popup-media img{position:absolute;inset:0;width:100%;height:100%;object-fit:cover;object-position:center;display:block;border:0}'
            + '.tvl-map-popup-media--empty{display:flex;align-items:center;justify-content:center;color:#64748B;font-size:24px}'
            + '.tvl-map-popup-illus-note{display:block;margin:0;padding:4px 10px;background:#F1F5F9;color:#475569;font-size:11px;font-weight:500;line-height:1.35;border-bottom:1px solid #E2E8F0}'
            + '.tvl-map-popup-type{position:absolute;top:8px;left:8px;z-index:2;background:rgba(15,23,42,.84);color:#fff;font-size:11px;font-weight:700;padding:2px 8px;border-radius:6px;line-height:1.3}'
            + '.tvl-map-popup-meta{display:flex;align-items:center;gap:6px;margin:0 0 4px;font-size:11.5px;font-weight:600;color:#475569}'
            + '.tvl-map-popup-meta .fa-star{color:#F59E0B}'
            + '.tvl-map-popup-est{margin:0 0 6px;display:inline-flex;align-items:center;gap:5px;padding:2px 8px;border-radius:6px;background:#FFFBEB;border:1px solid #FDE68A;color:#B45309;font-size:11.5px;font-weight:600}'
            + '.tvl-map-popup-dist{margin:0 0 6px;font-size:11.5px;font-weight:600;color:#0064D2;display:flex;align-items:center;gap:5px}'
            + '.tvl-map-popup-price{font-variant-numeric:tabular-nums;color:#C2410C}'
            + '.tvl-map-popup-price.is-unverified{color:#475569;font-weight:600}'
            + '.tvl-map-pin,.tvl-map-cluster{background:#0064D2}'
            + '.tvl-map-cluster:hover{background:#0052AD}'
            + '.tvl-map-landmark-pin{display:inline-flex;align-items:center;gap:6px;padding:5px 10px;border-radius:999px;background:#B45309;color:#FFFFFF;border:2px solid #FFFFFF;box-shadow:0 4px 12px rgba(15,23,42,.28);font-size:12px;font-weight:700;cursor:pointer;white-space:nowrap}'
            + '.tvl-map-landmark-pin i{color:#FEF08A}'
            + '@media (max-width:992px){.tvl-split-wrap.is-map-open .tvl-map-pane{height:100vh;height:100dvh;width:100%;padding-top:env(safe-area-inset-top,0px);padding-bottom:env(safe-area-inset-bottom,0px)}}';
        document.head.appendChild(st);
    }

    function createMap(containerEl, centerLngLat, zoom, onCreatedError) {
        if (!window.maplibregl || !containerEl) return null;
        try {
            var map = new maplibregl.Map({
                container: containerEl,
                style: OPENFREEMAP_STYLE,
                center: centerLngLat,
                zoom: zoom || 12,
                attributionControl: true
            });
            map.addControl(new maplibregl.NavigationControl({ showCompass: false }), 'bottom-right');
            var fallbackApplied = false;
            map.on('error', function (e) {
                if (typeof onCreatedError === 'function') {
                    onCreatedError(e);
                    return;
                }
                if (!fallbackApplied && !map.isStyleLoaded()) {
                    fallbackApplied = true;
                    try {
                        map.setStyle(OSM_RASTER_FALLBACK_STYLE);
                    } catch (err) {}
                }
            });
            return map;
        } catch (err) {
            if (typeof onCreatedError === 'function') onCreatedError(err);
            return null;
        }
    }

    function initListingMap(opts) {
        var splitWrap = document.getElementById(opts.splitWrapId || 'tvlSplitWrap');
        var mapPane = document.getElementById(opts.mapPaneId || 'tvlMapPane');
        var mapCanvas = document.getElementById(opts.mapCanvasId || 'tvlListingMapCanvas');
        var toggleBtn = document.getElementById(opts.toggleBtnId || 'btnOpenResultsMap');
        var closeBtn = document.getElementById(opts.closeBtnId || 'btnCloseListingMap');
        var countPill = document.getElementById(opts.countPillId || 'tvlMapCountPill');
        var hotels = Array.isArray(opts.hotels) ? opts.hotels : [];
        var categoryLabel = (opts.categoryLabel && String(opts.categoryLabel).trim()) || 'chỗ nghỉ';

        if (!splitWrap || !mapPane || !mapCanvas || !toggleBtn) return;

        ensurePopupStyles();

        var validHotels = hotels.filter(function (h) {
            var lat = parseFloat(h.lat), lng = parseFloat(h.lng);
            return isValidVietnamCoord(lat, lng);
        });

        var hotelsById = {};
        validHotels.forEach(function (h) { hotelsById[h.id] = h; });

        var map = null;
        var activePopup = null;
        var activeId = null;
        var renderedMarkers = [];
        var isBaseMapReady = false;
        var fallbackTried = false;
        var fallbackTileErrors = 0;
        var fallbackTilesSucceeded = 0;
        var loadTimer = null;
        var retryTimer = null;

        var statusOverlay = document.createElement('div');
        statusOverlay.className = 'tvl-map-status-overlay';
        statusOverlay.style.display = 'none';
        mapPane.appendChild(statusOverlay);

        function showLoadingOverlay() {
            isBaseMapReady = false;
            mapCanvas.removeAttribute('data-map-ready');
            if (countPill) {
                countPill.textContent = 'Đang tải bản đồ... (' + validHotels.length + ' ' + categoryLabel + ')';
            }
            statusOverlay.innerHTML = '<div class="tvl-map-status-spinner"><i class="fa-solid fa-spinner fa-spin" aria-hidden="true"></i></div>'
                + '<div class="tvl-map-status-title">Đang tải nền bản đồ...</div>'
                + '<div class="tvl-map-status-sub">Đang nạp dữ liệu đường phố và vị trí ' + esc(categoryLabel) + '</div>';
            statusOverlay.style.display = 'flex';
        }

        function showErrorOverlay(msg) {
            isBaseMapReady = false;
            mapCanvas.setAttribute('data-map-error', '1');
            if (countPill) {
                countPill.textContent = 'Lỗi tải nền bản đồ (' + validHotels.length + ' ' + categoryLabel + ')';
            }
            statusOverlay.innerHTML = '<div class="tvl-map-status-icon"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i></div>'
                + '<div class="tvl-map-status-title">' + esc(msg || 'Không thể tải nền bản đồ.') + '</div>'
                + '<div class="tvl-map-status-sub">Vui lòng kiểm tra kết nối mạng hoặc thử tải lại.</div>'
                + '<button type="button" class="tvl-map-retry-btn" id="btnRetryListingMap"><i class="fa-solid fa-rotate-right" aria-hidden="true"></i> Thử tải lại bản đồ</button>';
            statusOverlay.style.display = 'flex';
            var retryBtn = document.getElementById('btnRetryListingMap');
            if (retryBtn) {
                retryBtn.addEventListener('click', function () {
                    mapCanvas.removeAttribute('data-map-error');
                    fallbackTried = false;
                    fallbackTileErrors = 0;
                    fallbackTilesSucceeded = 0;
                    showLoadingOverlay();
                    if (map) {
                        try {
                            map.setStyle(OPENFREEMAP_STYLE);
                            scheduleReadinessWatchdog();
                        } catch (e) {
                            showErrorOverlay('Không thể khởi tạo lại nền bản đồ.');
                        }
                    } else {
                        ensureMapInitialized();
                    }
                });
            }
        }

        function markMapReady() {
            if (!map) return;
            if (!map.isStyleLoaded() || !map.areTilesLoaded()) return;
            if (fallbackTried && fallbackTileErrors > 0 && fallbackTilesSucceeded === 0) {
                showErrorOverlay('Không thể tải nền bản đồ từ các nguồn hiện có.');
                return;
            }
            if (loadTimer) { clearTimeout(loadTimer); loadTimer = null; }
            if (retryTimer) { clearTimeout(retryTimer); retryTimer = null; }
            isBaseMapReady = true;
            mapCanvas.removeAttribute('data-map-error');
            mapCanvas.setAttribute('data-map-ready', '1');
            mapCanvas.setAttribute('data-map-source', fallbackTried ? 'osm-fallback' : 'openfreemap');
            statusOverlay.style.display = 'none';
            if (countPill) {
                countPill.textContent = validHotels.length + ' ' + categoryLabel + ' trên bản đồ';
            }
        }

        function tryFallbackStyle() {
            if (!map || fallbackTried) return false;
            fallbackTried = true;
            try {
                map.setStyle(OSM_RASTER_FALLBACK_STYLE);
                if (retryTimer) clearTimeout(retryTimer);
                retryTimer = setTimeout(function () {
                    if (map && (!map.isStyleLoaded() || !map.areTilesLoaded())) {
                        showErrorOverlay('Không thể tải nền bản đồ lúc này.');
                    }
                }, 8000);
                return true;
            } catch (e) {
                return false;
            }
        }

        function scheduleReadinessWatchdog() {
            if (loadTimer) clearTimeout(loadTimer);
            loadTimer = setTimeout(function () {
                if (map && (!map.isStyleLoaded() || !map.areTilesLoaded())) {
                    if (!tryFallbackStyle()) {
                        showErrorOverlay('Quá thời gian chờ tải nền bản đồ.');
                    }
                }
            }, 6500);
        }

        function buildPopupHtml(h) {
            var pType = h.propertyType ? String(h.propertyType) : '';
            var stars = parseInt(h.stars || 0, 10);
            var typePillHtml = pType
                ? '<span class="tvl-map-popup-type">' + esc(pType) + '</span>'
                : '';
            var metaHtml = '';
            if (stars > 0 || h.city) {
                metaHtml = '<div class="tvl-map-popup-meta">'
                    + (stars > 0 ? '<span><i class="fa-solid fa-star" aria-hidden="true"></i> ' + stars + ' sao</span>' : '')
                    + (stars > 0 && h.city ? '<span>·</span>' : '')
                    + (h.city ? '<span>' + esc(h.city) + '</span>' : '')
                    + '</div>';
            }
            var locStatusHtml = '';
            if (h.coordsEstimated) {
                locStatusHtml = '<div class="tvl-map-popup-est"><i class="fa-solid fa-map-pin" aria-hidden="true"></i> Vị trí ước lượng theo khu vực</div>';
            } else if (h.distanceText) {
                locStatusHtml = '<div class="tvl-map-popup-dist"><i class="fa-solid fa-compass" aria-hidden="true"></i> ' + esc(h.distanceText) + '</div>';
            }
            var priceText = h.priceText || 'Liên hệ để biết giá';
            var priceHtml = '<div class="tvl-map-popup-price' + (h.priceVerified ? '' : ' is-unverified') + '">' + esc(priceText) + '</div>';

            var hasPhoto = isSafeRealPhotoUrl(h.image);
            var mediaHtml = hasPhoto
                ? '<div class="tvl-map-popup-media">'
                    + '<img src="' + esc(h.image) + '" alt="' + esc(h.name) + '" loading="lazy" decoding="async" data-popup-photo="1">'
                    + typePillHtml
                    + '</div>'
                : '<div class="tvl-map-popup-media tvl-map-popup-media--empty" aria-label="' + esc(h.name) + '">'
                    + '<i class="fa-solid ' + propertyTypeIcon(pType) + '" aria-hidden="true"></i>'
                    + typePillHtml
                    + '</div>';
            var illusNoteHtml = (hasPhoto && h.imageRoleNote)
                ? '<div class="tvl-map-popup-illus-note">' + esc(h.imageRoleNote) + '</div>'
                : '';

            return '<div class="tvl-map-popup" data-hotel-id="' + esc(h.id) + '">'
                + mediaHtml
                + illusNoteHtml
                + '<div class="tvl-map-popup-body">'
                + metaHtml
                + '<h4 class="tvl-map-popup-title">' + esc(h.name) + '</h4>'
                + (h.address ? '<p class="tvl-map-popup-addr">' + esc(h.address) + '</p>' : '')
                + locStatusHtml
                + priceHtml
                + '<a href="' + esc(h.url) + '" class="tvl-map-popup-cta" data-hotel-id="' + esc(h.id) + '">Xem phòng</a>'
                + '</div></div>';
        }

        function clearRenderedMarkers() {
            renderedMarkers.forEach(function (m) { m.remove(); });
            renderedMarkers = [];
        }

        function getDisplayCoords(h, idx, all) {
            var lat = parseFloat(h.lat), lng = parseFloat(h.lng);
            var dupIndex = 0;
            for (var j = 0; j < idx; j++) {
                var oLat = parseFloat(all[j].lat), oLng = parseFloat(all[j].lng);
                if (Math.abs(oLat - lat) < 0.00008 && Math.abs(oLng - lng) < 0.00008) {
                    dupIndex++;
                }
            }
            if (dupIndex === 0) return [lng, lat];
            var angle = dupIndex * 2.399963;
            var r = 0.00014 * Math.sqrt(dupIndex);
            return [lng + r * Math.cos(angle), lat + r * Math.sin(angle)];
        }

        function renderClusteredMarkers() {
            if (!map) return;
            clearRenderedMarkers();

            var zoom = map.getZoom();
            var radiusPx = zoom >= 15.8 ? 0 : (zoom >= 14.5 ? 24 : 44);
            var clusters = [];

            validHotels.forEach(function (h, idx) {
                var dispLngLat = getDisplayCoords(h, idx, validHotels);
                var pt = map.project(dispLngLat);
                var matched = null;
                if (radiusPx > 0 && h.id !== activeId) {
                    for (var i = 0; i < clusters.length; i++) {
                        if (clusters[i].hasActive) continue;
                        var dx = clusters[i].px - pt.x;
                        var dy = clusters[i].py - pt.y;
                        if (dx * dx + dy * dy <= radiusPx * radiusPx) {
                            matched = clusters[i];
                            break;
                        }
                    }
                }
                if (matched) {
                    var n = matched.items.length;
                    matched.lat = (matched.lat * n + dispLngLat[1]) / (n + 1);
                    matched.lng = (matched.lng * n + dispLngLat[0]) / (n + 1);
                    matched.px = (matched.px * n + pt.x) / (n + 1);
                    matched.py = (matched.py * n + pt.y) / (n + 1);
                    matched.items.push({ hotel: h, lngLat: dispLngLat });
                } else {
                    clusters.push({
                        lat: dispLngLat[1],
                        lng: dispLngLat[0],
                        px: pt.x,
                        py: pt.y,
                        hasActive: h.id === activeId,
                        items: [{ hotel: h, lngLat: dispLngLat }]
                    });
                }
            });

            clusters.forEach(function (cl) {
                if (cl.items.length > 1) {
                    var cEl = document.createElement('button');
                    cEl.type = 'button';
                    cEl.className = 'tvl-map-cluster';
                    cEl.title = cl.items.length + ' ' + categoryLabel + ' tại khu vực này';
                    cEl.setAttribute('aria-label', cl.items.length + ' ' + categoryLabel + ' tại khu vực này');
                    cEl.textContent = String(cl.items.length);
                    cEl.addEventListener('click', function (ev) {
                        ev.stopPropagation();
                        map.easeTo({ center: [cl.lng, cl.lat], zoom: Math.min(map.getZoom() + 2.2, 16.5), duration: 400 });
                    });
                    renderedMarkers.push(
                        new maplibregl.Marker({ element: cEl }).setLngLat([cl.lng, cl.lat]).addTo(map)
                    );
                } else {
                    var h = cl.items[0].hotel;
                    var pinLngLat = cl.items[0].lngLat;
                    var pEl = document.createElement('button');
                    pEl.type = 'button';
                    pEl.className = 'tvl-map-pin' + (h.id === activeId ? ' is-active' : '');
                    pEl.setAttribute('data-hotel-id', String(h.id));
                    pEl.setAttribute('aria-label', h.name + (h.propertyType ? ' (' + h.propertyType + ')' : ''));
                    pEl.innerHTML = '<i class="fa-solid ' + propertyTypeIcon(h.propertyType) + '" aria-hidden="true"></i>';
                    pEl.addEventListener('click', function (ev) {
                        ev.stopPropagation();
                        focusHotel(h.id, false);
                        var card = document.querySelector('.tvl-hcard[data-hotel-id="' + h.id + '"]');
                        if (card) card.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
                    });
                    renderedMarkers.push(
                        new maplibregl.Marker({ element: pEl }).setLngLat(pinLngLat).addTo(map)
                    );
                }
            });
        }

        function focusHotel(id, panTo) {
            var h = hotelsById[id];
            if (!h || !map) return;

            document.querySelectorAll('.tvl-hcard.is-map-active').forEach(function (c) {
                c.classList.remove('is-map-active');
            });
            var card = document.querySelector('.tvl-hcard[data-hotel-id="' + id + '"]');
            if (card) card.classList.add('is-map-active');

            activeId = id;
            var lngLat = [parseFloat(h.lng), parseFloat(h.lat)];

            if (activePopup) activePopup.remove();
            activePopup = new maplibregl.Popup({ offset: 22, closeButton: true })
                .setLngLat(lngLat)
                .setHTML(buildPopupHtml(h))
                .addTo(map);
            var popupEl = activePopup.getElement ? activePopup.getElement() : null;
            var popupImg = popupEl ? popupEl.querySelector('img[data-popup-photo="1"]') : null;
            if (popupImg) {
                popupImg.addEventListener('error', function () {
                    var wrap = popupImg.parentElement;
                    if (!wrap) return;
                    popupImg.remove();
                    wrap.classList.add('tvl-map-popup-media--empty');
                    var icon = document.createElement('i');
                    icon.className = 'fa-solid ' + propertyTypeIcon(h.propertyType);
                    icon.setAttribute('aria-hidden', 'true');
                    wrap.insertBefore(icon, wrap.firstChild);
                }, { once: true });
            }

            if (panTo) {
                map.easeTo({ center: lngLat, zoom: Math.max(map.getZoom(), 15), duration: 450 });
            }
            renderClusteredMarkers();
        }

        var userLoc = opts.userLocation && isValidVietnamCoord(parseFloat(opts.userLocation.lat), parseFloat(opts.userLocation.lng))
            ? {
                lat: parseFloat(opts.userLocation.lat),
                lng: parseFloat(opts.userLocation.lng),
                label: opts.userLocation.label || 'Vị trí của bạn',
                isLandmark: !!opts.userLocation.isLandmark,
                city: opts.userLocation.city || '',
                radiusKm: opts.userLocation.radiusKm || null
            }
            : null;

        function fitMapToResults() {
            if (!map) return;
            if (userLoc) {
                var nearBounds = new maplibregl.LngLatBounds([userLoc.lng, userLoc.lat], [userLoc.lng, userLoc.lat]);
                validHotels.slice(0, 18).forEach(function (h) {
                    nearBounds.extend([parseFloat(h.lng), parseFloat(h.lat)]);
                });
                map.fitBounds(nearBounds, { padding: 54, maxZoom: 14, duration: 0 });
            } else if (validHotels.length > 1) {
                var bounds = new maplibregl.LngLatBounds();
                validHotels.forEach(function (h) {
                    bounds.extend([parseFloat(h.lng), parseFloat(h.lat)]);
                });
                map.fitBounds(bounds, { padding: 48, maxZoom: 13.5, duration: 0 });
            } else if (validHotels.length === 1) {
                map.setCenter([parseFloat(validHotels[0].lng), parseFloat(validHotels[0].lat)]);
                map.setZoom(14);
            }
        }

        function ensureMapInitialized() {
            if (map) {
                map.resize();
                fitMapToResults();
                renderClusteredMarkers();
                if (map.isStyleLoaded() && map.areTilesLoaded()) {
                    markMapReady();
                } else {
                    showLoadingOverlay();
                    scheduleReadinessWatchdog();
                }
                return;
            }
            showLoadingOverlay();
            var defaultCenter = userLoc
                ? [userLoc.lng, userLoc.lat]
                : (validHotels.length
                    ? [parseFloat(validHotels[0].lng), parseFloat(validHotels[0].lat)]
                    : [106.7009, 10.7769]);

            map = createMap(mapCanvas, defaultCenter, 12, function () {
                if (!fallbackTried) {
                    tryFallbackStyle();
                } else {
                    fallbackTileErrors++;
                    if (fallbackTilesSucceeded === 0) {
                        showErrorOverlay('Không thể tải nền bản đồ lúc này.');
                    }
                }
            });
            if (!map) {
                showErrorOverlay('Trình duyệt không hỗ trợ hiển thị bản đồ.');
                return;
            }
            map.resize();
            map.on('data', function (e) {
                if (fallbackTried && e && e.dataType === 'source' && e.tile && e.tile.state === 'loaded') {
                    fallbackTilesSucceeded++;
                }
            });

            if (userLoc) {
                var uEl = document.createElement('div');
                if (userLoc.isLandmark) {
                    uEl.className = 'tvl-map-landmark-pin';
                    uEl.setAttribute('data-landmark-pin', '1');
                    uEl.title = userLoc.label;
                    uEl.innerHTML = '<i class="fa-solid fa-landmark" aria-hidden="true"></i><span>' + esc(userLoc.label) + '</span>';
                } else {
                    uEl.className = 'tvl-map-marker-origin';
                    uEl.title = userLoc.label;
                }
                var uPopup = new maplibregl.Popup({ offset: 16 }).setHTML(
                    '<div class="tvl-map-popup"><div class="tvl-map-popup-body">'
                    + '<h4 class="tvl-map-popup-title">' + esc(userLoc.label) + '</h4>'
                    + '<p class="tvl-map-popup-addr">'
                    + (userLoc.isLandmark
                        ? ('Địa danh du lịch' + (userLoc.city ? (' · ' + esc(userLoc.city)) : '') + (userLoc.radiusKm ? (' · Bán kính ' + esc(String(userLoc.radiusKm)) + ' km') : '') + ' · Khoảng cách đường chim bay — không phải quãng đường đường bộ')
                        : 'Vị trí tìm kiếm hiện tại · Khoảng cách đường chim bay — không phải quãng đường đường bộ')
                    + '</p>'
                    + '</div></div>'
                );
                new maplibregl.Marker({ element: uEl })
                    .setLngLat([userLoc.lng, userLoc.lat])
                    .setPopup(uPopup)
                    .addTo(map);
            }

            fitMapToResults();
            renderClusteredMarkers();
            scheduleReadinessWatchdog();

            map.on('style.load', function () {
                map.resize();
                fitMapToResults();
                renderClusteredMarkers();
                markMapReady();
            });
            map.on('styledata', markMapReady);
            map.on('sourcedata', markMapReady);
            map.on('idle', function () {
                markMapReady();
                renderClusteredMarkers();
            });
            map.on('zoomend', renderClusteredMarkers);
            map.on('moveend', renderClusteredMarkers);
        }

        window.addEventListener('resize', function () {
            if (window.innerWidth > 992) {
                mapPane.style.height = '';
            } else if (splitWrap.classList.contains('is-map-open')) {
                mapPane.style.height = '100dvh';
            }
            if (map && splitWrap.classList.contains('is-map-open')) {
                map.resize();
                renderClusteredMarkers();
            }
        });

        function setMapOpen(open) {
            splitWrap.classList.toggle('is-map-open', open);
            toggleBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
            toggleBtn.innerHTML = open
                ? '<i class="fa-solid fa-list" aria-hidden="true"></i> Ẩn bản đồ'
                : '<i class="fa-solid fa-map-location-dot" aria-hidden="true"></i> Xem bản đồ';
            if (window.innerWidth <= 992) {
                document.body.style.overflow = open ? 'hidden' : '';
                mapPane.style.height = open ? '100dvh' : '';
            } else {
                mapPane.style.height = '';
            }
            if (open) {
                requestAnimationFrame(ensureMapInitialized);
            }
        }

        toggleBtn.addEventListener('click', function () {
            setMapOpen(!splitWrap.classList.contains('is-map-open'));
        });
        if (closeBtn) {
            closeBtn.addEventListener('click', function () { setMapOpen(false); });
        }

        document.querySelectorAll('.tvl-hcard[data-hotel-id]').forEach(function (card) {
            card.addEventListener('click', function (ev) {
                if (!splitWrap.classList.contains('is-map-open')) return;
                if (ev.target.closest('a, button')) return;
                ev.preventDefault();
                ev.stopPropagation();
                var hid = parseInt(card.getAttribute('data-hotel-id'), 10);
                focusHotel(hid, true);
            }, true);
        });

        if (opts.openOnLoad) {
            setMapOpen(true);
        }
    }

    function initDetailMap(opts) {
        var mapEl = document.getElementById(opts.mapId || 'tvdDetailMap');
        if (!mapEl) return;

        var destLat = parseFloat(opts.lat);
        var destLng = parseFloat(opts.lng);
        if (!isValidVietnamCoord(destLat, destLng)) return;

        ensurePopupStyles();

        var map = createMap(mapEl, [destLng, destLat], 14);
        if (!map) return;

        var hotelMarkerEl = document.createElement('div');
        hotelMarkerEl.className = 'tvl-map-marker';
        hotelMarkerEl.innerHTML = '<i class="fa-solid ' + propertyTypeIcon(opts.propertyType) + '" aria-hidden="true"></i><span>' + esc(opts.name) + '</span>';

        var popup = new maplibregl.Popup({ offset: 18 }).setHTML(
            '<div class="tvl-map-popup"><div class="tvl-map-popup-body">'
            + '<h4 class="tvl-map-popup-title">' + esc(opts.name) + '</h4>'
            + '<p class="tvl-map-popup-addr">' + esc(opts.address) + '</p>'
            + (opts.coordsEstimated ? '<div class="tvl-map-popup-est"><i class="fa-solid fa-map-pin" aria-hidden="true"></i> Vị trí ước lượng theo khu vực</div>' : '')
            + '</div></div>'
        );
        new maplibregl.Marker({ element: hotelMarkerEl })
            .setLngLat([destLng, destLat])
            .setPopup(popup)
            .addTo(map);
    }

    function initCoordinatePicker(opts) {
        var mapEl = document.getElementById(opts.mapId || 'admHotelMapPicker');
        var latInput = document.getElementById(opts.latInputId || 'admInputViDo');
        var lngInput = document.getElementById(opts.lngInputId || 'admInputKinhDo');
        var statusEl = document.getElementById(opts.statusId || 'admMapPickerStatus');
        var formEl = latInput ? latInput.closest('form') : null;
        var provSelect = formEl ? formEl.querySelector(opts.provinceSelectSelector || 'select[name="ma_tinh_thanh"]') : null;
        var addrInput = formEl ? formEl.querySelector(opts.addressInputSelector || 'input[name="dia_chi"]') : null;
        if (!mapEl || !latInput || !lngInput) return;

        var boundaryFeatures = null;
        var provinceMap = null;
        var geoReady = false;
        var lastGeoValid = true;
        var lastGeoError = '';

        function haversineKm(lat1, lng1, lat2, lng2) {
            var R = 6371.0;
            var p1 = lat1 * Math.PI / 180, p2 = lat2 * Math.PI / 180;
            var dp = (lat2 - lat1) * Math.PI / 180, dl = (lng2 - lng1) * Math.PI / 180;
            var a = Math.sin(dp / 2) * Math.sin(dp / 2) + Math.cos(p1) * Math.cos(p2) * Math.sin(dl / 2) * Math.sin(dl / 2);
            return 2 * R * Math.asin(Math.min(1, Math.sqrt(a)));
        }

        function pointInRing(lat, lng, ring) {
            var inside = false, n = ring.length, j = n - 1;
            for (var i = 0; i < n; i++) {
                var xi = ring[i][0], yi = ring[i][1];
                var xj = ring[j][0], yj = ring[j][1];
                if (((yi > lat) !== (yj > lat))) {
                    var denom = (yj - yi) || 1e-15;
                    if (lng < (xj - xi) * (lat - yi) / denom + xi) inside = !inside;
                }
                j = i;
            }
            return inside;
        }

        function distPtSegKm(lat, lng, x1, y1, x2, y2) {
            var dx = x2 - x1, dy = y2 - y1;
            var lenSq = dx * dx + dy * dy;
            var t = lenSq > 0 ? Math.max(0, Math.min(1, ((lng - x1) * dx + (lat - y1) * dy) / lenSq)) : 0;
            var px = x1 + t * dx, py = y1 + t * dy;
            var cosLat = Math.cos(lat * Math.PI / 180);
            return Math.hypot((lat - py) * 111.32, (lng - px) * 111.32 * cosLat);
        }

        function checkVietnamBoundary(lat, lng) {
            if (!isValidVietnamCoord(lat, lng)) {
                return { inVietnam: false, borderDistKm: 9999 };
            }
            if (!boundaryFeatures || !boundaryFeatures.length) {
                return { inVietnam: false, borderDistKm: -1, loading: true };
            }
            var bestD = 99999;
            for (var f = 0; f < boundaryFeatures.length; f++) {
                var geom = boundaryFeatures[f].geometry;
                if (!geom) continue;
                var polys = geom.type === 'Polygon' ? [geom.coordinates] : geom.coordinates;
                for (var p = 0; p < polys.length; p++) {
                    var poly = polys[p];
                    if (!poly || !poly[0]) continue;
                    if (pointInRing(lat, lng, poly[0])) {
                        var inHole = false;
                        for (var h = 1; h < poly.length; h++) {
                            if (pointInRing(lat, lng, poly[h])) { inHole = true; break; }
                        }
                        if (!inHole) return { inVietnam: true, borderDistKm: 0 };
                    }
                    var ring = poly[0];
                    for (var i = 0; i < ring.length - 1; i++) {
                        var d = distPtSegKm(lat, lng, ring[i][0], ring[i][1], ring[i + 1][0], ring[i + 1][1]);
                        if (d < bestD) bestD = d;
                    }
                }
            }
            return { inVietnam: bestD <= 2.5, borderDistKm: bestD };
        }

        function resolveSelectedProvince() {
            if (!provinceMap || !provSelect) return null;
            var rawVal = String(provSelect.value || '').trim();
            if (!rawVal) return null;
            if (provinceMap[rawVal]) return provinceMap[rawVal];
            var rawLower = rawVal.toLowerCase();
            var keys = Object.keys(provinceMap);
            for (var i = 0; i < keys.length; i++) {
                var p = provinceMap[keys[i]];
                if (p && p.name && String(p.name).toLowerCase() === rawLower) {
                    return p;
                }
            }
            return null;
        }

        function evaluateLocation(lat, lng) {
            if (!Number.isFinite(lat) || !Number.isFinite(lng)) {
                return { valid: false, level: 'error', msg: 'Tọa độ không hợp lệ.' };
            }
            var bRes = checkVietnamBoundary(lat, lng);
            if (bRes.loading) {
                return { valid: false, level: 'warn', msg: 'Đang tải dữ liệu ranh giới Việt Nam...' };
            }
            if (!bRes.inVietnam) {
                var distStr = bRes.borderDistKm < 9000 ? (' (cách ranh giới ~' + bRes.borderDistKm.toFixed(1) + ' km)') : '';
                return {
                    valid: false,
                    level: 'error',
                    msg: 'Từ chối: Tọa độ (' + lat.toFixed(6) + ', ' + lng.toFixed(6) + ') nằm ngoài lãnh thổ Việt Nam' + distStr + '.'
                };
            }
            var pInfo = resolveSelectedProvince();
            if (pInfo) {
                var dProv = haversineKm(lat, lng, pInfo.lat, pInfo.lng);
                if (dProv > pInfo.radius_km) {
                    return {
                        valid: true,
                        level: 'warn',
                        msg: 'Cảnh báo: Tọa độ thuộc Việt Nam nhưng cách trung tâm ' + pInfo.name + ' ~' + dProv.toFixed(1) + ' km (vượt bán kính ' + pInfo.radius_km + ' km), chưa thể xác minh tự động khớp địa chỉ. Cần kiểm duyệt!'
                    };
                }
                return {
                    valid: true,
                    level: 'info',
                    msg: 'Đã chọn ' + lat.toFixed(6) + ', ' + lng.toFixed(6) + ' — Thuộc ranh giới Việt Nam, khu vực ' + pInfo.name + ' (~' + dProv.toFixed(1) + ' km từ trung tâm; cần đối chiếu địa chỉ khi kiểm duyệt).'
                };
            }
            return {
                valid: true,
                level: 'warn',
                msg: 'Tọa độ thuộc ranh giới Việt Nam nhưng chưa đối chiếu được tỉnh/thành. Cần kiểm duyệt.'
            };
        }

        function setStatus(msg, level) {
            if (!statusEl) return;
            statusEl.textContent = msg;
            statusEl.style.color = level === 'error' ? '#B91C1C' : (level === 'warn' ? '#B45309' : '#0064D2');
        }

        var initLat = parseFloat(latInput.value);
        var initLng = parseFloat(lngInput.value);
        var hasInit = Number.isFinite(initLat) && Number.isFinite(initLng) && initLat !== 0 && initLng !== 0;
        var startCenter = hasInit ? [initLng, initLat] : [106.7009, 10.7769];
        var startZoom = hasInit ? 14 : 5.5;

        var map = createMap(mapEl, startCenter, startZoom);
        if (!map) return;

        var marker = null;

        function placeOrUpdateMarker(lat, lng, panTo, updateInputFields, pickSource) {
            var ev = evaluateLocation(lat, lng);
            lastGeoValid = ev.valid;
            lastGeoError = ev.valid ? '' : ev.msg;
            setStatus(ev.msg, ev.level);

            if (!ev.valid) {
                return false;
            }
            if (updateInputFields) {
                latInput.value = lat.toFixed(6);
                lngInput.value = lng.toFixed(6);
            }
            if (!marker) {
                marker = new maplibregl.Marker({ draggable: true, color: ev.level === 'warn' ? '#B45309' : '#0064D2' })
                    .setLngLat([lng, lat])
                    .addTo(map);
                marker.on('dragend', function () {
                    var pos = marker.getLngLat();
                    placeOrUpdateMarker(pos.lat, pos.lng, false, true, 'maplibre_marker_drag');
                });
            } else {
                marker.setLngLat([lng, lat]);
            }
            if (panTo) {
                map.easeTo({ center: [lng, lat], zoom: Math.max(map.getZoom(), 14), duration: 350 });
            }
            if (typeof opts.onPick === 'function') {
                opts.onPick(lat, lng, pickSource || 'maplibre_click', ev);
            }
            return true;
        }

        map.on('click', function (ev) {
            if (!geoReady) {
                setStatus('Đang tải dữ liệu ranh giới Việt Nam, vui lòng thử lại sau giây lát.', 'warn');
                return;
            }
            placeOrUpdateMarker(ev.lngLat.lat, ev.lngLat.lng, false, true, 'maplibre_click');
        });

        function syncFromInputs() {
            var latStr = latInput.value.trim();
            var lngStr = lngInput.value.trim();
            if (!latStr && !lngStr) {
                lastGeoValid = true;
                lastGeoError = '';
                if (marker) { marker.remove(); marker = null; }
                setStatus('Đã xóa tọa độ. Nhấp lên bản đồ để chọn vị trí tại Việt Nam.', 'info');
                return;
            }
            var lat = parseFloat(latStr), lng = parseFloat(lngStr);
            placeOrUpdateMarker(lat, lng, true, false);
        }

        latInput.addEventListener('change', syncFromInputs);
        lngInput.addEventListener('change', syncFromInputs);
        if (provSelect) {
            provSelect.addEventListener('change', function () {
                if (latInput.value.trim() && lngInput.value.trim()) syncFromInputs();
            });
        }
        if (addrInput) {
            addrInput.addEventListener('change', function () {
                if (latInput.value.trim() && lngInput.value.trim()) syncFromInputs();
            });
        }
        if (formEl) {
            formEl.addEventListener('submit', function (e) {
                var latStr = latInput.value.trim();
                var lngStr = lngInput.value.trim();
                if ((latStr || lngStr) && geoReady) {
                    var ev = evaluateLocation(parseFloat(latStr), parseFloat(lngStr));
                    if (!ev.valid) {
                        e.preventDefault();
                        lastGeoValid = false;
                        lastGeoError = ev.msg;
                        setStatus(ev.msg, 'error');
                        latInput.focus();
                    }
                }
            });
        }

        Promise.all([
            fetch(opts.boundaryUrl).then(function (r) { return r.json(); }),
            fetch(opts.provincesUrl).then(function (r) { return r.json(); })
        ]).then(function (res) {
            boundaryFeatures = (res[0] && res[0].features) ? res[0].features : [];
            provinceMap = res[1] || {};
            geoReady = true;
            if (hasInit) {
                placeOrUpdateMarker(initLat, initLng, false, false);
            } else {
                setStatus('Nhấp lên bản đồ để chọn vị trí trong lãnh thổ Việt Nam.', 'info');
            }
        }).catch(function () {
            setStatus('Không thể tải dữ liệu ranh giới Việt Nam. Hệ thống vẫn kiểm tra ở máy chủ khi lưu.', 'warn');
        });

        return {
            setPosition: function (lat, lng, panTo, source) {
                if (!geoReady) {
                    if (isValidVietnamCoord(lat, lng)) {
                        latInput.value = Number(lat).toFixed(6);
                        lngInput.value = Number(lng).toFixed(6);
                        map.easeTo({ center: [lng, lat], zoom: Math.max(map.getZoom(), 14), duration: 350 });
                        if (typeof opts.onPick === 'function') {
                            opts.onPick(lat, lng, source || 'geocode_search', { valid: true, level: 'info', msg: '' });
                        }
                    }
                    return true;
                }
                return placeOrUpdateMarker(lat, lng, panTo !== false, true, source || 'geocode_search');
            },
            flyTo: function (lat, lng, zoom) {
                if (map && isValidVietnamCoord(lat, lng)) {
                    map.easeTo({ center: [lng, lat], zoom: zoom || 12.5, duration: 400 });
                }
            },
            getProvinceByName: function (name) {
                if (!provinceMap || !name) return null;
                var low = String(name).trim().toLowerCase();
                var keys = Object.keys(provinceMap);
                for (var i = 0; i < keys.length; i++) {
                    var p = provinceMap[keys[i]];
                    if (p && p.name && String(p.name).toLowerCase() === low) return p;
                }
                return null;
            },
            getMap: function () { return map; }
        };
    }

    return {
        initListingMap: initListingMap,
        initDetailMap: initDetailMap,
        initCoordinatePicker: initCoordinatePicker
    };
})();

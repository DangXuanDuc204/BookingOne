/* [BC87 / BC175] BookingOne MapLibre GL JS + OpenFreeMap + OSM Fallback + Clean 4:3 Popups */
window.BookingOneMap = (function () {
    'use strict';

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
            + '.bo-tvl-expand-btn{position:absolute;top:12px;left:12px;z-index:12;display:inline-flex;align-items:center;gap:6px;padding:7px 12px;border-radius:8px;border:1px solid #CBD5E1;background:#FFFFFF;color:#0F172A;font-size:12.5px;font-weight:700;cursor:pointer;box-shadow:0 3px 10px rgba(15,23,42,.18);transition:background .15s,transform .15s}'
            + '.bo-tvl-expand-btn:hover{background:#F8FAFC;color:#0064D2;transform:translateY(-1px)}'
            + '.bo-tvl-expand-btn--listing{position:relative;z-index:15;pointer-events:auto;padding:5px 10px;font-size:12px;box-shadow:0 2px 6px rgba(15,23,42,.12)}'
            + '.bo-tvl-modal{position:fixed;inset:0;z-index:99990;background:#FFFFFF;display:flex;flex-direction:row;overflow:hidden;font-family:inherit}'
            + '.bo-tvl-sidebar{width:410px;max-width:90vw;height:100%;background:#FFFFFF;border-right:1px solid #E2E8F0;display:flex;flex-direction:column;position:relative;z-index:5;box-shadow:4px 0 20px rgba(15,23,42,.08);transition:margin-left .22s ease}'
            + '.bo-tvl-sidebar.is-collapsed{margin-left:-410px}'
            + '.bo-tvl-sidebar-head{padding:14px 16px;border-bottom:1px solid #E2E8F0;font-size:14px;font-weight:800;color:#0F172A;background:#FFFFFF;flex-shrink:0}'
            + '.bo-tvl-collapse-btn{position:absolute;top:16px;right:-48px;width:36px;height:36px;background:#FFFFFF;border:1px solid #E2E8F0;border-radius:999px;cursor:pointer;display:flex;align-items:center;justify-content:center;color:#0194F3;box-shadow:0 3px 10px rgba(15,23,42,.18);z-index:12}'
            + '.bo-tvl-collapse-btn:hover{background:#F0F9FF}'
            + '.bo-tvl-tabs{display:flex;border-bottom:1px solid #E2E8F0;background:#FFFFFF;flex-shrink:0}'
            + '.bo-tvl-tab{flex:1;padding:13px 10px;border:0;background:transparent;font-size:13px;font-weight:700;color:#64748B;cursor:pointer;display:inline-flex;align-items:center;justify-content:center;gap:6px;border-bottom:2.5px solid transparent;transition:color .15s,border-color .15s}'
            + '.bo-tvl-tab.is-active{color:#0194F3;border-bottom-color:#0194F3}'
            + '.bo-tvl-chips{display:flex;flex-wrap:wrap;gap:6px;padding:10px 12px 6px;background:#FFFFFF;border-bottom:1px solid #F1F5F9}'
            + '.bo-tvl-chip{border:0;border-radius:8px;padding:6px 11px;font-size:12px;font-weight:700;cursor:pointer;background:#F1F5F9;color:#0F172A;transition:background .12s,color .12s}'
            + '.bo-tvl-chip:hover{background:#E2E8F0}'
            + '.bo-tvl-chip.is-active{background:#0194F3;color:#FFFFFF}'
            + '.bo-tvl-list{flex:1;overflow-y:auto;padding:10px 12px;background:#F7F9FA}'
            + '.bo-tvl-hcard{display:flex;gap:12px;background:#FFFFFF;border:1px solid #E2E8F0;border-radius:10px;padding:10px;margin-bottom:10px;cursor:pointer;transition:border-color .15s,box-shadow .15s}'
            + '.bo-tvl-hcard:hover,.bo-tvl-hcard.is-active{border-color:#0194F3;box-shadow:0 4px 14px rgba(1,148,243,.16)}'
            + '.bo-tvl-hcard-img{width:112px;height:96px;border-radius:8px;overflow:hidden;background:#E2E8F0;flex-shrink:0;display:flex;align-items:center;justify-content:center;color:#64748B;font-size:22px}'
            + '.bo-tvl-hcard-img img{width:100%;height:100%;object-fit:cover;display:block}'
            + '.bo-tvl-hcard-body{flex:1;min-width:0;display:flex;flex-direction:column;justify-content:space-between}'
            + '.bo-tvl-hcard-title{font-size:13.5px;font-weight:700;color:#0F172A;line-height:1.3;margin:0 0 4px;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden}'
            + '.bo-tvl-hcard-meta{display:flex;align-items:center;gap:6px;flex-wrap:wrap;margin-bottom:4px}'
            + '.bo-tvl-hcard-badge{display:inline-flex;align-items:center;gap:4px;padding:2px 7px;border-radius:6px;background:#EBF5FF;color:#0194F3;font-size:11px;font-weight:700}'
            + '.bo-tvl-hcard-stars{color:#F59E0B;font-size:11px;letter-spacing:1px}'
            + '.bo-tvl-hcard-addr{font-size:11.5px;color:#64748B;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;margin-bottom:4px}'
            + '.bo-tvl-hcard-foot{display:flex;align-items:flex-end;justify-content:space-between;gap:8px;margin-top:4px}'
            + '.bo-tvl-hcard-price{font-size:14.5px;font-weight:800;color:#FF5E1F;font-variant-numeric:tabular-nums;line-height:1.2}'
            + '.bo-tvl-hcard-price.is-ref{font-size:12px;font-weight:600;color:#475569}'
            + '.bo-tvl-hcard-cta{font-size:11.5px;font-weight:700;color:#0194F3;text-decoration:none;white-space:nowrap}'
            + '.bo-tvl-hcard-cta:hover{text-decoration:underline}'
            + '.bo-tvl-item{width:100%;text-align:left;background:#FFFFFF;border:0;border-bottom:1px solid #F1F5F9;padding:12px 14px;display:flex;align-items:flex-start;gap:12px;cursor:pointer;transition:background .12s;border-radius:8px;margin-bottom:4px}'
            + '.bo-tvl-item:hover,.bo-tvl-item.is-active{background:#EBF5FF}'
            + '.bo-tvl-icon{width:30px;height:30px;border-radius:999px;display:inline-flex;align-items:center;justify-content:center;color:#FFFFFF;font-size:13px;flex-shrink:0;margin-top:2px}'
            + '.bo-tvl-item-body{flex:1;min-width:0}'
            + '.bo-tvl-item-title{font-size:13.5px;font-weight:700;color:#0F172A;line-height:1.35;margin-bottom:2px;word-break:break-word}'
            + '.bo-tvl-item-sub{font-size:12px;color:#64748B;line-height:1.35}'
            + '.bo-tvl-item-dist{font-size:12px;font-weight:600;color:#334155;margin-top:3px}'
            + '.bo-tvl-item-chev{color:#94A3B8;font-size:11px;align-self:center;flex-shrink:0}'
            + '.bo-tvl-empty{padding:24px 16px;text-align:center;color:#64748B;font-size:13px}'
            + '.bo-tvl-stage{flex:1;position:relative;height:100%;min-width:0;background:#E6F2EA}'
            + '.bo-tvl-map-canvas{position:absolute;inset:0;width:100%;height:100%}'
            + '.bo-tvl-top-left{position:absolute;top:14px;left:64px;z-index:10;display:flex;flex-direction:column;align-items:flex-start;gap:8px;max-width:calc(100% - 140px)}'
            + '.bo-tvl-search-form{display:flex;align-items:center;background:#FFFFFF;border:1px solid #CBD5E1;border-radius:8px;box-shadow:0 4px 14px rgba(15,23,42,.15);overflow:hidden;width:300px;max-width:100%}'
            + '.bo-tvl-search-form i{padding:0 8px 0 12px;color:#64748B;font-size:13px}'
            + '.bo-tvl-search-input{flex:1;border:0;outline:0;padding:9px 8px 9px 0;font-size:13px;color:#0F172A;min-width:0;background:transparent}'
            + '.bo-tvl-search-btn{border:0;background:#0194F3;color:#FFFFFF;padding:9px 12px;font-size:12px;font-weight:700;cursor:pointer}'
            + '.bo-tvl-search-btn:hover{background:#0284C7}'
            + '.bo-tvl-search-msg{background:#FFFFFF;color:#334155;font-size:11.5px;padding:5px 10px;border-radius:6px;box-shadow:0 2px 8px rgba(15,23,42,.12);display:none}'
            + '.bo-tvl-recenter{display:inline-flex;align-items:center;gap:7px;padding:7px 12px;border-radius:8px;border:1px solid #CBD5E1;background:#FFFFFF;color:#0194F3;font-size:12.5px;font-weight:700;cursor:pointer;box-shadow:0 3px 10px rgba(15,23,42,.14)}'
            + '.bo-tvl-recenter:hover{background:#F0F9FF}'
            + '.bo-tvl-close{position:absolute;top:14px;right:16px;z-index:12;width:38px;height:38px;border-radius:999px;border:1px solid #E2E8F0;background:#FFFFFF;color:#0194F3;font-size:16px;font-weight:800;cursor:pointer;display:flex;align-items:center;justify-content:center;box-shadow:0 3px 12px rgba(15,23,42,.2)}'
            + '.bo-tvl-close:hover{background:#0194F3;color:#FFFFFF}'
            + '.bo-tvl-pin-main{width:38px;height:38px;border-radius:999px;background:#0194F3;color:#FFFFFF;border:3px solid #FFFFFF;box-shadow:0 4px 14px rgba(1,148,243,.48);display:flex;align-items:center;justify-content:center;font-size:16px;cursor:pointer}'
            + '.bo-tvl-pin-poi{width:28px;height:28px;border-radius:999px;color:#FFFFFF;border:2px solid #FFFFFF;box-shadow:0 3px 8px rgba(15,23,42,.26);display:flex;align-items:center;justify-content:center;font-size:12px;cursor:pointer}'
            + '.bo-tvl-pin-price{display:inline-flex;align-items:center;gap:4px;padding:5px 10px;border-radius:999px;background:#FFFFFF;color:#0F172A;border:1.5px solid #E2E8F0;box-shadow:0 3px 10px rgba(15,23,42,.22);font-size:12px;font-weight:800;font-variant-numeric:tabular-nums;cursor:pointer;white-space:nowrap;transition:background .12s,color .12s,transform .12s}'
            + '.bo-tvl-pin-price:hover,.bo-tvl-pin-price.is-active{background:#0194F3;color:#FFFFFF;border-color:#FFFFFF;transform:scale(1.06);z-index:20}'
            + '@media (max-width:768px){.bo-tvl-modal{flex-direction:column-reverse}.bo-tvl-sidebar{width:100%;max-width:100%;height:46%;border-right:0;border-top:1px solid #E2E8F0}.bo-tvl-sidebar.is-collapsed{margin-left:0;height:46px}.bo-tvl-collapse-btn{display:none}.bo-tvl-stage{height:54%}.bo-tvl-top-left{left:12px}.bo-tvl-search-form{width:215px}}'
            + '@media (max-width:992px){.tvl-split-wrap.is-map-open .tvl-map-pane{height:100vh;height:100dvh;width:100%;padding-top:env(safe-area-inset-top,0px);padding-bottom:env(safe-area-inset-bottom,0px)}}';
        document.head.appendChild(st);
    }

    function applyGoogleTravelokaTheme(map) {
        if (!map || !map.getStyle) return;
        try {
            var style = map.getStyle();
            if (!style || !Array.isArray(style.layers)) return;
            style.layers.forEach(function (layer) {
                var id = String(layer.id || '').toLowerCase();
                var type = layer.type;
                try {
                    if (type === 'background') {
                        map.setPaintProperty(layer.id, 'background-color', '#F1F5F2');
                    } else if (type === 'fill') {
                        if (id.indexOf('water') !== -1) {
                            map.setPaintProperty(layer.id, 'fill-color', '#AADAFF');
                        } else if (id.indexOf('park') !== -1 || id.indexOf('grass') !== -1 || id.indexOf('wood') !== -1 || id.indexOf('forest') !== -1 || id.indexOf('landcover') !== -1 || id.indexOf('meadow') !== -1) {
                            map.setPaintProperty(layer.id, 'fill-color', '#D7F0DC');
                        } else if (id.indexOf('building') !== -1) {
                            map.setPaintProperty(layer.id, 'fill-color', '#E8ECEF');
                        } else if (id.indexOf('residential') !== -1 || id.indexOf('landuse') !== -1) {
                            map.setPaintProperty(layer.id, 'fill-color', '#F4F6F8');
                        }
                    } else if (type === 'line') {
                        if (id.indexOf('water') !== -1) {
                            map.setPaintProperty(layer.id, 'line-color', '#AADAFF');
                        } else if (id.indexOf('casing') !== -1) {
                            map.setPaintProperty(layer.id, 'line-color', '#D1D9E0');
                        } else if (id.indexOf('motorway') !== -1 || id.indexOf('trunk') !== -1 || id.indexOf('highway') !== -1 || id.indexOf('primary') !== -1 || id.indexOf('secondary') !== -1) {
                            map.setPaintProperty(layer.id, 'line-color', '#FFFFFF');
                        }
                    }
                } catch (e) {}
            });
        } catch (err) {}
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
            map.on('style.load', function () { applyGoogleTravelokaTheme(map); });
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
                    uEl.className = 'tvl-map-marker-origin bo-map-user-pin';
                    uEl.setAttribute('data-user-origin-pin', '1');
                    uEl.title = userLoc.label;
                    uEl.innerHTML = '<span class="bo-map-user-pin__pulse" aria-hidden="true"></span>'
                        + '<span class="bo-map-user-pin__badge"><i class="fa-solid fa-location-crosshairs" aria-hidden="true"></i><span>' + esc(userLoc.label || 'Vị trí của tôi') + '</span></span>';
                }
                var uPopup = new maplibregl.Popup({ offset: 20 }).setHTML(
                    '<div class="tvl-map-popup"><div class="tvl-map-popup-body">'
                    + '<h4 class="tvl-map-popup-title">' + esc(userLoc.label) + '</h4>'
                    + '<p class="tvl-map-popup-addr">'
                    + (userLoc.isLandmark
                        ? ('Địa danh / Điểm đến đã chọn' + (userLoc.city ? (' · ' + esc(userLoc.city)) : '') + (userLoc.radiusKm ? (' · Bán kính ' + esc(String(userLoc.radiusKm)) + ' km') : ''))
                        : 'Vị trí hiện tại của bạn' + (userLoc.radiusKm ? (' · Bán kính ' + esc(String(userLoc.radiusKm)) + ' km') : ''))
                    + '</p>'
                    + '</div></div>'
                );
                new maplibregl.Marker({ element: uEl, anchor: 'center' })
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
            if (open) {
                openTravelokaModal({
                    mode: 'listing',
                    hotels: validHotels,
                    userLoc: userLoc,
                    geocodeUrl: opts.geocodeUrl || 'ajax/geocode-cache.php',
                    detailBaseUrl: opts.detailBaseUrl || 'chi-tiet-khach-san.php?id='
                });
                return;
            }
            splitWrap.classList.remove('is-map-open');
            toggleBtn.setAttribute('aria-expanded', 'false');
            toggleBtn.innerHTML = '<i class="fa-solid fa-map-location-dot" aria-hidden="true"></i> Xem bản đồ';
        }

        toggleBtn.addEventListener('click', function () {
            setMapOpen(true);
        });
        document.querySelectorAll('[data-open-traveloka-map="1"]').forEach(function (el) {
            el.addEventListener('click', function (ev) {
                ev.preventDefault();
                ev.stopPropagation();
                setMapOpen(true);
            });
        });
        if (closeBtn) {
            closeBtn.addEventListener('click', function () { setMapOpen(false); });
            if (closeBtn.parentNode && !document.getElementById('btnExpandListingMapModal')) {
                var expandListingBtn = document.createElement('button');
                expandListingBtn.type = 'button';
                expandListingBtn.id = 'btnExpandListingMapModal';
                expandListingBtn.className = 'bo-tvl-expand-btn bo-tvl-expand-btn--listing';
                expandListingBtn.innerHTML = '<i class="fa-solid fa-expand" aria-hidden="true"></i> Toàn màn hình';
                expandListingBtn.addEventListener('click', function () {
                    openTravelokaModal({
                        mode: 'listing',
                        hotels: validHotels,
                        userLoc: userLoc,
                        geocodeUrl: opts.geocodeUrl || 'ajax/geocode-cache.php',
                        detailBaseUrl: opts.detailBaseUrl || 'chi-tiet-khach-san.php?id='
                    });
                });
                closeBtn.parentNode.insertBefore(expandListingBtn, closeBtn);
            }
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

    function landmarkCategoryStyle(cat) {
        var c = String(cat || '').toLowerCase();
        if (c === 'san_bay') return { color: '#0284C7', icon: 'fa-plane-departure', label: 'Sân bay / Giao thông' };
        if (c === 'bai_bien') return { color: '#0EA5E9', icon: 'fa-umbrella-beach', label: 'Bãi biển' };
        if (c === 'ho_cong_vien') return { color: '#16A34A', icon: 'fa-tree', label: 'Công viên & Hồ' };
        if (c === 'cho_dem' || c === 'trung_tam_thuong_mai') return { color: '#EA580C', icon: 'fa-bag-shopping', label: 'Mua sắm & Chợ' };
        if (c === 'di_tich') return { color: '#9333EA', icon: 'fa-landmark', label: 'Di tích & Văn hóa' };
        if (c === 'khu_du_lich') return { color: '#0D9488', icon: 'fa-compass', label: 'Khu du lịch' };
        if (c === 'khu_cong_nghiep') return { color: '#475569', icon: 'fa-industry', label: 'Khu công nghiệp' };
        return { color: '#DC2626', icon: 'fa-location-dot', label: 'Địa điểm nổi bật' };
    }

    function formatDistShort(km) {
        var n = parseFloat(km);
        if (!Number.isFinite(n) || n < 0) return '';
        if (n < 1) return Math.round(n * 1000) + ' m từ nơi nghỉ';
        return n.toFixed(2) + ' km từ nơi nghỉ';
    }

    function openTravelokaModal(opts) {
        opts = opts || {};
        ensurePopupStyles();
        var existing = document.getElementById('boTravelokaMapModal');
        if (existing) existing.remove();

        var isDetail = (opts.mode === 'detail');
        var mainLat = parseFloat(opts.lat);
        var mainLng = parseFloat(opts.lng);
        var landmarks = Array.isArray(opts.nearbyLandmarks) ? opts.nearbyLandmarks : [];
        var hotels = Array.isArray(opts.hotels) ? opts.hotels : (Array.isArray(opts.nearbyHotels) ? opts.nearbyHotels : []);
        var geocodeUrl = opts.geocodeUrl || 'ajax/geocode-cache.php';
        var detailBaseUrl = opts.detailBaseUrl || 'chi-tiet-khach-san.php?id=';

        var modal = document.createElement('div');
        modal.id = 'boTravelokaMapModal';
        modal.className = 'bo-tvl-modal';
        modal.setAttribute('role', 'dialog');
        modal.setAttribute('aria-modal', 'true');
        modal.setAttribute('aria-label', 'Bản đồ toàn màn hình BookingOne');

        var tab1Label = isDetail ? 'Địa điểm lân cận' : ('Chỗ nghỉ (' + hotels.length + ')');
        var tab2Label = isDetail ? ('Chỗ nghỉ quanh đây (' + hotels.length + ')') : 'Địa điểm lân cận';

        modal.innerHTML = ''
            + '<aside class="bo-tvl-sidebar" id="boTvlSidebar">'
            + (isDetail
                ? ('  <div class="bo-tvl-tabs" role="tablist">'
                    + '    <button type="button" class="bo-tvl-tab is-active" data-tab="tab1" role="tab" aria-selected="true"><i class="fa-solid fa-location-dot" aria-hidden="true"></i><span>' + esc(tab1Label) + '</span></button>'
                    + '    <button type="button" class="bo-tvl-tab" data-tab="tab2" role="tab" aria-selected="false"><i class="fa-solid fa-hotel" aria-hidden="true"></i><span>' + esc(tab2Label) + '</span></button>'
                    + '  </div>')
                : ('  <div class="bo-tvl-sidebar-head">Tìm thấy ' + hotels.length + ' chỗ nghỉ trong khu vực</div>'))
            + '  <div class="bo-tvl-list" id="boTvlList"></div>'
            + '  <button type="button" class="bo-tvl-collapse-btn" id="boTvlCollapseBtn" title="Thu gọn / mở rộng danh sách"><i class="fa-solid fa-chevron-left" aria-hidden="true"></i></button>'
            + '</aside>'
            + '<div class="bo-tvl-stage">'
            + '  <div class="bo-tvl-top-left">'
            + '    <form class="bo-tvl-search-form" id="boTvlSearchForm">'
            + '      <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>'
            + '      <input type="text" class="bo-tvl-search-input" id="boTvlSearchInput" placeholder="Tìm kiếm địa điểm (vd: Chợ Bến Thành...)" autocomplete="off">'
            + '      <button type="submit" class="bo-tvl-search-btn">Tìm</button>'
            + '    </form>'
            + '    <div class="bo-tvl-search-msg" id="boTvlSearchMsg"></div>'
            + '    <button type="button" class="bo-tvl-recenter" id="boTvlRecenterBtn"><i class="fa-solid fa-location-crosshairs" aria-hidden="true"></i> Định vị lại bản đồ</button>'
            + '  </div>'
            + '  <button type="button" class="bo-tvl-close" id="boTvlCloseBtn" title="Đóng bản đồ" aria-label="Đóng bản đồ"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>'
            + '  <div class="bo-tvl-map-canvas" id="boTvlMapCanvas"></div>'
            + '</div>';

        document.body.appendChild(modal);
        var prevOverflow = document.body.style.overflow;
        document.body.style.overflow = 'hidden';

        var mapCanvas = document.getElementById('boTvlMapCanvas');
        var listEl = document.getElementById('boTvlList');
        var sidebarEl = document.getElementById('boTvlSidebar');
        var collapseBtn = document.getElementById('boTvlCollapseBtn');
        var closeBtn = document.getElementById('boTvlCloseBtn');
        var recenterBtn = document.getElementById('boTvlRecenterBtn');
        var searchForm = document.getElementById('boTvlSearchForm');
        var searchInput = document.getElementById('boTvlSearchInput');
        var searchMsg = document.getElementById('boTvlSearchMsg');

        var startCenter = [106.7009, 10.7769];
        var startZoom = 14;
        if (isDetail && isValidVietnamCoord(mainLat, mainLng)) {
            startCenter = [mainLng, mainLat];
            startZoom = 14.2;
        } else if (hotels.length > 0 && isValidVietnamCoord(parseFloat(hotels[0].lat), parseFloat(hotels[0].lng))) {
            startCenter = [parseFloat(hotels[0].lng), parseFloat(hotels[0].lat)];
            startZoom = 12.5;
        }

        var modalMap = createMap(mapCanvas, startCenter, startZoom);
        var markerMap = {};
        var searchMarker = null;

        function closeModal() {
            if (modalMap) {
                try { modalMap.remove(); } catch (e) {}
                modalMap = null;
            }
            modal.remove();
            document.body.style.overflow = prevOverflow;
            document.removeEventListener('keydown', onEscKey);
        }
        function onEscKey(e) {
            if (e.key === 'Escape') closeModal();
        }
        document.addEventListener('keydown', onEscKey);
        closeBtn.addEventListener('click', closeModal);
        collapseBtn.addEventListener('click', function () {
            var collapsed = sidebarEl.classList.toggle('is-collapsed');
            collapseBtn.innerHTML = collapsed
                ? '<i class="fa-solid fa-chevron-right" aria-hidden="true"></i>'
                : '<i class="fa-solid fa-chevron-left" aria-hidden="true"></i>';
            setTimeout(function () { if (modalMap) modalMap.resize(); }, 240);
        });

        var modalUserLoc = (opts.userLoc && isValidVietnamCoord(parseFloat(opts.userLoc.lat), parseFloat(opts.userLoc.lng)))
            ? {
                lat: parseFloat(opts.userLoc.lat),
                lng: parseFloat(opts.userLoc.lng),
                label: String(opts.userLoc.label || 'Vị trí của tôi'),
                isLandmark: !!opts.userLoc.isLandmark,
                city: String(opts.userLoc.city || ''),
                radiusKm: opts.userLoc.radiusKm || null
            }
            : null;

        function recenterMap() {
            if (!modalMap) return;
            if (isDetail && isValidVietnamCoord(mainLat, mainLng)) {
                modalMap.flyTo({ center: [mainLng, mainLat], zoom: 14.5, duration: 500 });
            } else if (hotels.length > 0 || modalUserLoc) {
                var bounds = new maplibregl.LngLatBounds();
                var added = 0;
                if (modalUserLoc) {
                    bounds.extend([modalUserLoc.lng, modalUserLoc.lat]);
                    added++;
                }
                hotels.forEach(function (h) {
                    var la = parseFloat(h.lat), lo = parseFloat(h.lng);
                    if (isValidVietnamCoord(la, lo)) { bounds.extend([lo, la]); added++; }
                });
                if (added === 1) {
                    var cPt = modalUserLoc ? [modalUserLoc.lng, modalUserLoc.lat] : [parseFloat(hotels[0].lng), parseFloat(hotels[0].lat)];
                    modalMap.flyTo({ center: cPt, zoom: 14, duration: 500 });
                } else if (added > 1) {
                    modalMap.fitBounds(bounds, { padding: 72, maxZoom: 15, duration: 500 });
                }
            }
        }
        recenterBtn.addEventListener('click', recenterMap);

        if (modalMap) {
            if (!isDetail && modalUserLoc) {
                var muEl = document.createElement('div');
                var isMyLoc = !modalUserLoc.isLandmark && /vị trí của tôi|my location/i.test(modalUserLoc.label);
                muEl.className = isMyLoc ? 'bo-map-user-pin bo-map-user-pin--me' : 'bo-map-user-pin bo-map-user-pin--dest';
                muEl.setAttribute('data-user-origin-pin', '1');
                muEl.title = modalUserLoc.label;
                muEl.innerHTML = '<span class="bo-map-user-pin__pulse" aria-hidden="true"></span>'
                    + '<span class="bo-map-user-pin__badge">'
                    + '<i class="fa-solid ' + (isMyLoc ? 'fa-location-crosshairs' : 'fa-location-dot') + '" aria-hidden="true"></i>'
                    + '<span>' + esc(modalUserLoc.label) + '</span>'
                    + '</span>';
                var muPop = new maplibregl.Popup({ offset: 22 }).setHTML(
                    '<div class="tvl-map-popup"><div class="tvl-map-popup-body">'
                    + '<h4 class="tvl-map-popup-title">' + esc(modalUserLoc.label) + '</h4>'
                    + '<p class="tvl-map-popup-addr">'
                    + (isMyLoc
                        ? 'Vị trí hiện tại của bạn'
                        : ('Điểm đến đã chọn' + (modalUserLoc.city ? (' · ' + esc(modalUserLoc.city)) : '')))
                    + (modalUserLoc.radiusKm ? (' · Bán kính ' + esc(String(modalUserLoc.radiusKm)) + ' km') : '')
                    + '</p>'
                    + '</div></div>'
                );
                new maplibregl.Marker({ element: muEl, anchor: 'center' })
                    .setLngLat([modalUserLoc.lng, modalUserLoc.lat])
                    .setPopup(muPop)
                    .addTo(modalMap);
            }

            if (isDetail && isValidVietnamCoord(mainLat, mainLng)) {
                var mEl = document.createElement('div');
                mEl.className = 'bo-tvl-pin-main';
                mEl.title = opts.name || 'Khách sạn đang xem';
                mEl.innerHTML = '<i class="fa-solid ' + propertyTypeIcon(opts.propertyType) + '" aria-hidden="true"></i>';
                var mPop = new maplibregl.Popup({ offset: 20 }).setHTML(
                    '<div class="tvl-map-popup"><div class="tvl-map-popup-body">'
                    + '<h4 class="tvl-map-popup-title">' + esc(opts.name || '') + '</h4>'
                    + '<p class="tvl-map-popup-addr">' + esc(opts.address || '') + '</p>'
                    + '</div></div>'
                );
                new maplibregl.Marker({ element: mEl }).setLngLat([mainLng, mainLat]).setPopup(mPop).addTo(modalMap);
            }

            landmarks.forEach(function (lm, idx) {
                var la = parseFloat(lm.lat), lo = parseFloat(lm.lng);
                if (!isValidVietnamCoord(la, lo)) return;
                var st = landmarkCategoryStyle(lm.type);
                var pEl = document.createElement('div');
                pEl.className = 'bo-tvl-pin-poi';
                pEl.style.background = st.color;
                pEl.title = lm.name || '';
                pEl.innerHTML = '<i class="fa-solid ' + st.icon + '" aria-hidden="true"></i>';
                var pPop = new maplibregl.Popup({ offset: 16 }).setHTML(
                    '<div class="tvl-map-popup"><div class="tvl-map-popup-body">'
                    + '<h4 class="tvl-map-popup-title">' + esc(lm.name || '') + '</h4>'
                    + '<p class="tvl-map-popup-addr">' + esc(st.label) + (lm.dist_km !== undefined ? (' · ' + esc(formatDistShort(lm.dist_km))) : '') + '</p>'
                    + '</div></div>'
                );
                var mk = new maplibregl.Marker({ element: pEl }).setLngLat([lo, la]).setPopup(pPop).addTo(modalMap);
                markerMap['lm_' + idx] = { marker: mk, popup: pPop, lngLat: [lo, la] };
            });

            hotels.forEach(function (h, idx) {
                var la = parseFloat(h.lat), lo = parseFloat(h.lng);
                if (!isValidVietnamCoord(la, lo)) return;
                var hEl = document.createElement('div');
                hEl.className = 'bo-tvl-pin-price';
                hEl.setAttribute('data-pin-key', 'ht_' + idx);
                var hasNumericPrice = (h.priceVerified && h.priceText) || (h.price && Number(h.price) > 0);
                var pillLabel = hasNumericPrice
                    ? (h.priceText || (Number(h.price).toLocaleString('vi-VN') + ' VND'))
                    : (String(h.name || 'Chỗ nghỉ').slice(0, 18) + (String(h.name || '').length > 18 ? '…' : ''));
                hEl.textContent = pillLabel;
                var href = h.url || (detailBaseUrl + encodeURIComponent(String(h.id || '')));
                var starsCount = Math.max(0, Math.min(5, parseInt(h.stars || 0, 10)));
                var starsHtml = '';
                for (var s = 0; s < starsCount; s++) {
                    starsHtml += '<i class="fa-solid fa-star" style="color:#f59e0b;font-size:11px;margin-right:1px" aria-hidden="true"></i>';
                }
                var ratingNum = parseFloat(h.rating || 0);
                var reviewCnt = parseInt(h.reviewCount || 0, 10);
                var ratingHtml = ratingNum > 0
                    ? ('<span style="display:inline-flex;align-items:center;gap:4px;font-size:12px;font-weight:700;color:#0284c7"><i class="fa-solid fa-award" style="font-size:11px" aria-hidden="true"></i>' + ratingNum.toFixed(1) + (reviewCnt > 0 ? (' <span style="font-weight:500;color:#64748b">(' + reviewCnt + ')</span>') : '') + '</span>')
                    : '';
                var imgHtml = h.image
                    ? ('<a href="' + esc(href) + '" style="display:block;position:relative;width:100%;height:126px;overflow:hidden;background:#f1f5f9">'
                        + '<img src="' + esc(h.image) + '" alt="' + esc(h.name || '') + '" loading="lazy" style="width:100%;height:100%;object-fit:cover;display:block">'
                        + (h.propertyType ? '<span style="position:absolute;top:8px;left:8px;padding:2px 8px;border-radius:6px;background:rgba(15,23,42,.75);color:#fff;font-size:11px;font-weight:700">' + esc(h.propertyType) + '</span>' : '')
                        + '</a>')
                    : '';
                var shortAddr = h.address || h.city || '';
                var distClean = h.distanceText ? String(h.distanceText).replace(/\s*\([^)]*đường chim bay[^)]*\)/gi, '').trim() : '';
                var hPop = new maplibregl.Popup({ offset: 18, maxWidth: '268px' }).setHTML(
                    '<div class="tvl-map-popup" style="width:252px">'
                    + imgHtml
                    + '<div class="tvl-map-popup-body" style="padding:10px 12px 11px">'
                    + '<a href="' + esc(href) + '" style="text-decoration:none;color:#0f172a;display:block"><h4 class="tvl-map-popup-title" style="margin:0 0 4px;font-size:14px;font-weight:800;line-height:1.3">' + esc(h.name || '') + '</h4></a>'
                    + ((starsHtml || ratingHtml)
                        ? '<div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;margin:0 0 5px">' + (starsHtml ? '<span>' + starsHtml + '</span>' : '') + ratingHtml + '</div>'
                        : '')
                    + (distClean ? '<div style="display:inline-flex;align-items:center;gap:5px;margin:0 0 6px;padding:2px 8px;border-radius:999px;background:#eff6ff;color:#0369a1;font-size:11.5px;font-weight:700"><i class="fa-solid fa-route" style="font-size:10.5px" aria-hidden="true"></i><span>' + esc(distClean) + '</span></div>' : '')
                    + (shortAddr ? '<p class="tvl-map-popup-addr" style="margin:0 0 8px;font-size:12px;color:#64748b;line-height:1.35;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden"><i class="fa-solid fa-location-dot" style="color:#94a3b8;margin-right:4px" aria-hidden="true"></i>' + esc(shortAddr) + '</p>' : '')
                    + '<div class="tvl-map-popup-foot" style="display:flex;align-items:center;justify-content:space-between;gap:8px;padding-top:7px;border-top:1px solid #f1f5f9">'
                    + '<span class="tvl-map-popup-price" style="font-size:14.5px;font-weight:800;color:#ea580c">' + esc(h.priceText || 'Liên hệ xem giá') + '</span>'
                    + '<a class="tvl-map-popup-link" href="' + esc(href) + '" style="font-size:12px;font-weight:700;color:#0064d2;text-decoration:none;white-space:nowrap">Xem phòng →</a>'
                    + '</div>'
                    + '</div></div>'
                );
                var mk = new maplibregl.Marker({ element: hEl }).setLngLat([lo, la]).setPopup(hPop).addTo(modalMap);
                hEl.addEventListener('click', function () {
                    Object.keys(markerMap).forEach(function (k) {
                        if (markerMap[k].el) markerMap[k].el.classList.remove('is-active');
                    });
                    hEl.classList.add('is-active');
                });
                markerMap['ht_' + idx] = { marker: mk, popup: hPop, lngLat: [lo, la], el: hEl };
            });

            if (!isDetail) {
                modalMap.on('load', recenterMap);
            }
        }

        function focusKey(key) {
            var rec = markerMap[key];
            if (!rec || !modalMap) return;
            modalMap.flyTo({ center: rec.lngLat, zoom: 15.2, duration: 450 });
            try { rec.marker.togglePopup(); } catch (e) {}
        }

        var activeLandmarkCat = 'all';
        function landmarkGroupOf(type) {
            var c = String(type || '').toLowerCase();
            if (c === 'san_bay') return 'transport';
            if (c === 'cho_dem' || c === 'trung_tam_thuong_mai') return 'shopping';
            if (c === 'ho_cong_vien' || c === 'bai_bien' || c === 'khu_du_lich') return 'leisure';
            return 'other';
        }

        function renderTab(tabKey) {
            listEl.innerHTML = '';
            if (isDetail && tabKey === 'tab1') {
                if (!landmarks.length) {
                    listEl.innerHTML = '<div class="bo-tvl-empty">Chưa có địa điểm lân cận trong bán kính 25 km. Bạn có thể gõ tên địa điểm vào ô tìm kiếm phía trên.</div>';
                    return;
                }
                var chipBar = document.createElement('div');
                chipBar.className = 'bo-tvl-chips';
                var chipDefs = [
                    { key: 'all', label: 'Tất cả' },
                    { key: 'transport', label: 'Giao thông' },
                    { key: 'leisure', label: 'Giải trí & Công viên' },
                    { key: 'shopping', label: 'Mua sắm & Chợ' },
                    { key: 'other', label: 'Di tích & Khác' }
                ];
                chipDefs.forEach(function (cd) {
                    var cb = document.createElement('button');
                    cb.type = 'button';
                    cb.className = 'bo-tvl-chip' + (activeLandmarkCat === cd.key ? ' is-active' : '');
                    cb.textContent = cd.label;
                    cb.addEventListener('click', function () {
                        activeLandmarkCat = cd.key;
                        renderTab('tab1');
                    });
                    chipBar.appendChild(cb);
                });
                listEl.appendChild(chipBar);

                var shown = 0;
                landmarks.forEach(function (lm, idx) {
                    if (activeLandmarkCat !== 'all' && landmarkGroupOf(lm.type) !== activeLandmarkCat) return;
                    shown++;
                    var st = landmarkCategoryStyle(lm.type);
                    var btn = document.createElement('button');
                    btn.type = 'button';
                    btn.className = 'bo-tvl-item';
                    btn.innerHTML = ''
                        + '<span class="bo-tvl-icon" style="background:' + st.color + '"><i class="fa-solid ' + st.icon + '" aria-hidden="true"></i></span>'
                        + '<span class="bo-tvl-item-body">'
                        + '  <span class="bo-tvl-item-title" style="display:block">' + esc(lm.name || '') + '</span>'
                        + '  <span class="bo-tvl-item-sub" style="display:block">' + esc(st.label) + '</span>'
                        + '  <span class="bo-tvl-item-dist" style="display:block">' + esc(formatDistShort(lm.dist_km)) + '</span>'
                        + '</span>'
                        + '<i class="fa-solid fa-chevron-right bo-tvl-item-chev" aria-hidden="true"></i>';
                    btn.addEventListener('click', function () {
                        listEl.querySelectorAll('.bo-tvl-item').forEach(function (el) { el.classList.remove('is-active'); });
                        btn.classList.add('is-active');
                        focusKey('lm_' + idx);
                    });
                    listEl.appendChild(btn);
                });
                if (shown === 0) {
                    var em = document.createElement('div');
                    em.className = 'bo-tvl-empty';
                    em.textContent = 'Không có địa điểm thuộc nhóm này trong khu vực.';
                    listEl.appendChild(em);
                }
            } else {
                if (!hotels.length) {
                    listEl.innerHTML = '<div class="bo-tvl-empty">Không có chỗ nghỉ khác có tọa độ xác minh trong khu vực này.</div>';
                    return;
                }
                hotels.forEach(function (h, idx) {
                    var hasRealImg = isSafeRealPhotoUrl(h.image);
                    var stars = parseInt(h.stars || 0, 10);
                    var starStr = stars > 0 ? '★'.repeat(Math.min(5, stars)) : '';
                    var href = h.url || (detailBaseUrl + encodeURIComponent(String(h.id || '')));
                    var hasPrice = (h.priceVerified && h.priceText) || (h.price && Number(h.price) > 0);
                    var priceDisplay = hasPrice ? (h.priceText || (Number(h.price).toLocaleString('vi-VN') + ' VND')) : 'Chưa mở đặt trực tuyến';
                    var card = document.createElement('div');
                    card.className = 'bo-tvl-hcard';
                    card.setAttribute('tabindex', '0');
                    card.innerHTML = ''
                        + '<div class="bo-tvl-hcard-img">'
                        + (hasRealImg
                            ? '<img src="' + esc(h.image) + '" alt="' + esc(h.name || '') + '" loading="lazy">'
                            : '<i class="fa-solid ' + propertyTypeIcon(h.propertyType || h.type) + '" aria-hidden="true"></i>')
                        + '</div>'
                        + '<div class="bo-tvl-hcard-body">'
                        + '  <div>'
                        + '    <div class="bo-tvl-hcard-title">' + esc(h.name || '') + '</div>'
                        + '    <div class="bo-tvl-hcard-meta">'
                        + '      <span class="bo-tvl-hcard-badge"><i class="fa-solid ' + propertyTypeIcon(h.propertyType || h.type) + '" aria-hidden="true"></i> ' + esc(h.propertyType || 'Khách sạn') + '</span>'
                        + (starStr ? '      <span class="bo-tvl-hcard-stars">' + starStr + '</span>' : '')
                        + '    </div>'
                        + (h.distanceText ? '    <div class="bo-tvl-hcard-addr">' + esc(h.distanceText) + '</div>' : (h.dist_km !== undefined ? '    <div class="bo-tvl-hcard-addr">' + esc(formatDistShort(h.dist_km)) + '</div>' : (h.address ? '    <div class="bo-tvl-hcard-addr">' + esc(h.address) + '</div>' : '')))
                        + '  </div>'
                        + '  <div class="bo-tvl-hcard-foot">'
                        + '    <span class="bo-tvl-hcard-price' + (hasPrice ? '' : ' is-ref') + '">' + esc(priceDisplay) + '</span>'
                        + '    <a class="bo-tvl-hcard-cta" href="' + esc(href) + '">Xem phòng →</a>'
                        + '  </div>'
                        + '</div>';
                    card.addEventListener('mouseenter', function () {
                        var rec = markerMap['ht_' + idx];
                        if (rec && rec.el) rec.el.classList.add('is-active');
                    });
                    card.addEventListener('mouseleave', function () {
                        var rec = markerMap['ht_' + idx];
                        if (rec && rec.el) rec.el.classList.remove('is-active');
                    });
                    card.addEventListener('click', function (ev) {
                        if (ev.target.closest('a')) return;
                        listEl.querySelectorAll('.bo-tvl-hcard').forEach(function (el) { el.classList.remove('is-active'); });
                        Object.keys(markerMap).forEach(function (k) { if (markerMap[k].el) markerMap[k].el.classList.remove('is-active'); });
                        card.classList.add('is-active');
                        var rec = markerMap['ht_' + idx];
                        if (rec && rec.el) rec.el.classList.add('is-active');
                        focusKey('ht_' + idx);
                    });
                    listEl.appendChild(card);
                });
            }
        }

        modal.querySelectorAll('.bo-tvl-tab').forEach(function (tBtn) {
            tBtn.addEventListener('click', function () {
                modal.querySelectorAll('.bo-tvl-tab').forEach(function (b) {
                    b.classList.remove('is-active');
                    b.setAttribute('aria-selected', 'false');
                });
                tBtn.classList.add('is-active');
                tBtn.setAttribute('aria-selected', 'true');
                renderTab(tBtn.getAttribute('data-tab'));
            });
        });
        renderTab('tab1');

        searchForm.addEventListener('submit', function (ev) {
            ev.preventDefault();
            var q = (searchInput.value || '').trim();
            if (!q) return;
            searchMsg.style.display = 'block';
            searchMsg.textContent = 'Đang tìm "' + q + '"...';
            fetch(geocodeUrl + '?q=' + encodeURIComponent(q), { credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (data) {
                    var item = null;
                    if (data && Array.isArray(data.results) && data.results.length > 0) item = data.results[0];
                    else if (Array.isArray(data) && data.length > 0) item = data[0];
                    else if (data && data.lat && data.lng) item = data;
                    if (item && isValidVietnamCoord(parseFloat(item.lat), parseFloat(item.lon || item.lng))) {
                        var la = parseFloat(item.lat), lo = parseFloat(item.lon || item.lng);
                        var lbl = item.display_name || item.name || q;
                        searchMsg.textContent = 'Đã định vị: ' + lbl.slice(0, 70);
                        if (searchMarker) searchMarker.remove();
                        searchMarker = new maplibregl.Marker({ color: '#DC2626' })
                            .setLngLat([lo, la])
                            .setPopup(new maplibregl.Popup({ offset: 18 }).setHTML('<div class="tvl-map-popup"><div class="tvl-map-popup-body"><h4 class="tvl-map-popup-title">' + esc(lbl) + '</h4></div></div>'))
                            .addTo(modalMap);
                        modalMap.flyTo({ center: [lo, la], zoom: 15, duration: 500 });
                        try { searchMarker.togglePopup(); } catch (e) {}
                    } else {
                        searchMsg.textContent = 'Không tìm thấy địa điểm phù hợp tại Việt Nam.';
                    }
                })
                .catch(function () {
                    searchMsg.textContent = 'Không thể tra cứu địa điểm lúc này.';
                });
        });
    }

    function initDetailMap(opts) {
        var mapEl = document.getElementById(opts.mapId || 'tvdDetailMap');
        if (!mapEl) return;

        var destLat = parseFloat(opts.lat);
        var destLng = parseFloat(opts.lng);
        if (!isValidVietnamCoord(destLat, destLng)) return;

        ensurePopupStyles();

        var map = createMap(mapEl, [destLng, destLat], 14.5);
        if (!map) return;

        if (!mapEl.querySelector('.bo-tvl-expand-btn')) {
            mapEl.style.position = 'relative';
            var expandBtn = document.createElement('button');
            expandBtn.type = 'button';
            expandBtn.id = 'btnOpenTravelokaDetailMap';
            expandBtn.className = 'bo-tvl-expand-btn';
            expandBtn.innerHTML = '<i class="fa-solid fa-expand" aria-hidden="true"></i> Xem bản đồ lớn';
            expandBtn.addEventListener('click', function () {
                openTravelokaModal({
                    mode: 'detail',
                    lat: destLat,
                    lng: destLng,
                    name: opts.name,
                    address: opts.address,
                    propertyType: opts.propertyType,
                    coordsEstimated: opts.coordsEstimated,
                    nearbyLandmarks: opts.nearbyLandmarks || [],
                    nearbyHotels: opts.nearbyHotels || [],
                    geocodeUrl: opts.geocodeUrl || 'ajax/geocode-cache.php',
                    detailBaseUrl: opts.detailBaseUrl || 'chi-tiet-khach-san.php?id='
                });
            });
            mapEl.appendChild(expandBtn);
        }

        var hotelMarkerEl = document.createElement('div');
        hotelMarkerEl.className = 'bo-tvl-pin-main';
        hotelMarkerEl.title = opts.name || 'Khách sạn';
        hotelMarkerEl.innerHTML = '<i class="fa-solid ' + propertyTypeIcon(opts.propertyType) + '" aria-hidden="true"></i>';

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
        initCoordinatePicker: initCoordinatePicker,
        openTravelokaModal: openTravelokaModal
    };
})();

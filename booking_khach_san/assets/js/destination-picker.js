/* BookingOne Traveloka-Style Destination Picker */
(function () {
    'use strict';

    var popularCache = null;

    function esc(str) {
        return String(str || '').replace(/[&<>"']/g, function (m) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[m];
        });
    }

    function ensureHidden(form, name, val) {
        var el = form.querySelector('input[name="' + name + '"]');
        if (!el) {
            el = document.createElement('input');
            el.type = 'hidden';
            el.name = name;
            form.appendChild(el);
        }
        if (val !== undefined) el.value = val;
        return el;
    }

    function attachDestinationPicker(input) {
        if (!input || input.dataset.boDestInit === '1') return;
        input.dataset.boDestInit = '1';

        var form = input.closest('form');
        var field = input.closest('.search-field') || input.parentElement;
        if (!form || !field) return;
        field.classList.add('bo-dest-field');

        var endpoint = input.dataset.endpoint || '/BookingOne/ajax/search-destinations.php';
        var detailBase = input.dataset.detailBase || '/BookingOne/chi-tiet-khach-san.php';

        var hPlace = ensureHidden(form, 'dest_place');
        var hLat   = ensureHidden(form, 'dest_lat');
        var hLng   = ensureHidden(form, 'dest_lng');
        var hSrc   = ensureHidden(form, 'dest_source');
        var hType  = ensureHidden(form, 'destination_type');
        var hHid   = ensureHidden(form, 'selected_hotel_id');
        var hLmId  = ensureHidden(form, 'landmark_id');
        var hLmSlug = ensureHidden(form, 'landmark_slug');

        var qs = new URLSearchParams(window.location.search);
        if (!hPlace.value && qs.get('dest_place')) hPlace.value = qs.get('dest_place');
        if (!hLat.value && qs.get('dest_lat')) hLat.value = qs.get('dest_lat');
        if (!hLng.value && qs.get('dest_lng')) hLng.value = qs.get('dest_lng');
        if (!hSrc.value && qs.get('dest_source')) hSrc.value = qs.get('dest_source');
        if (!hType.value && qs.get('destination_type')) hType.value = qs.get('destination_type');
        if (!hLmId.value && qs.get('landmark_id')) hLmId.value = qs.get('landmark_id');
        if (!hLmSlug.value && qs.get('landmark_slug')) hLmSlug.value = qs.get('landmark_slug');
        if (!input.value && hPlace.value) input.value = hPlace.value;

        // Remove legacy autocomplete container if present
        var oldDrop = field.querySelector('#destinationSuggestions');
        if (oldDrop) oldDrop.remove();

        var backdrop = document.createElement('div');
        backdrop.className = 'bo-dest-backdrop';
        document.body.appendChild(backdrop);

        var drop = document.createElement('div');
        drop.className = 'bo-dest-dropdown';
        drop.setAttribute('role', 'listbox');
        drop.innerHTML = ''
            + '<div class="bo-dest-mobile-head"><span>Chọn điểm đến / khách sạn</span>'
            + '<button type="button" class="bo-dest-mobile-close" aria-label="Đóng">✕</button></div>'
            + '<div class="bo-dest-scroll">'
            + '  <button type="button" class="bo-dest-nearme" data-role="nearme">'
            + '    <span class="bo-dest-nearme__icon"><i class="fa-solid fa-location-crosshairs"></i></span>'
            + '    <span><div class="bo-dest-nearme__title">Gần tôi</div>'
            + '    <div class="bo-dest-nearme__sub">Tìm khách sạn gần vị trí hiện tại của bạn</div></span>'
            + '  </button>'
            + '  <div class="bo-dest-fb" hidden>'
            + '    <div>Không thể lấy vị trí tự động. Chọn nhanh thành phố:</div>'
            + '    <div class="bo-dest-fb-row">'
            + '      <select>'
            + '        <option value="">-- Chọn tỉnh/thành --</option>'
            + '        <option value="10.7769,106.7009|TP. Hồ Chí Minh">TP. Hồ Chí Minh</option>'
            + '        <option value="10.9805,106.6543|Bình Dương">Bình Dương</option>'
            + '        <option value="10.3460,107.0843|Vũng Tàu">Vũng Tàu</option>'
            + '        <option value="21.0285,105.8542|Hà Nội">Hà Nội</option>'
            + '        <option value="16.0610,108.2270|Đà Nẵng">Đà Nẵng</option>'
            + '        <option value="11.9404,108.4583|Đà Lạt">Đà Lạt</option>'
            + '        <option value="12.2388,109.1967|Nha Trang">Nha Trang</option>'
            + '        <option value="10.2270,103.9630|Phú Quốc">Phú Quốc</option>'
            + '      </select>'
            + '      <button type="button">Chọn</button>'
            + '    </div>'
            + '  </div>'
            + '  <div class="bo-dest-results"></div>'
            + '</div>';
        field.appendChild(drop);

        var scrollEl  = drop.querySelector('.bo-dest-scroll');
        var nearBtn   = drop.querySelector('[data-role="nearme"]');
        var fbBox     = drop.querySelector('.bo-dest-fb');
        var fbSel     = fbBox.querySelector('select');
        var fbBtn     = fbBox.querySelector('button');
        var resultsEl = drop.querySelector('.bo-dest-results');
        var mobClose  = drop.querySelector('.bo-dest-mobile-close');

        var activeIndex = -1;
        var currentItems = [];
        var debounceTimer = null;
        var abortCtrl = null;
        var justOpenedAt = 0;

        function isMobile() { return window.innerWidth <= 640; }

        function openDrop() {
            justOpenedAt = Date.now();
            document.querySelectorAll('.bo-dest-dropdown.is-open').forEach(function (other) {
                if (other !== drop) other.classList.remove('is-open');
            });
            drop.classList.add('is-open');
            if (isMobile()) backdrop.classList.add('is-open');
            input.setAttribute('aria-expanded', 'true');
        }

        function closeDrop() {
            drop.classList.remove('is-open');
            backdrop.classList.remove('is-open');
            input.setAttribute('aria-expanded', 'false');
            activeIndex = -1;
        }

        function renderGroup(title, list) {
            if (!list || !list.length) return '';
            var html = '<div class="bo-dest-sec-title">' + esc(title) + '</div>';
            list.forEach(function (item) {
                var idx = currentItems.length;
                currentItems.push(item);
                var isSel = (hPlace.value && hPlace.value === item.name && hType.value === item.type);
                var iconCls = item.type === 'hotel' ? 'fa-hotel' : (item.type === 'landmark' ? 'fa-landmark' : 'fa-location-dot');
                var countHtml = (item.hotel_count !== null && item.hotel_count !== undefined)
                    ? '<span class="bo-dest-count">' + item.hotel_count + ' chỗ nghỉ</span>' : '';
                html += '<button type="button" class="bo-dest-item bo-dest-item--' + esc(item.type) + (isSel ? ' is-selected' : '') + '" data-idx="' + idx + '" role="option">'
                    + '<span class="bo-dest-item__left">'
                    + '  <span class="bo-dest-item__icon"><i class="fa-solid ' + iconCls + '"></i></span>'
                    + '  <span class="bo-dest-item__text">'
                    + '    <div class="bo-dest-item__name">' + esc(item.name) + '</div>'
                    + '    <div class="bo-dest-item__sub">' + esc(item.subtitle || 'Việt Nam') + '</div>'
                    + '  </span>'
                    + '</span>'
                    + '<span class="bo-dest-item__right">'
                    + '  <span class="bo-dest-badge">' + esc(item.badge || (item.type === 'hotel' ? 'Khách sạn' : (item.type === 'landmark' ? 'Địa danh' : 'Thành phố'))) + '</span>'
                    + countHtml
                    + '</span>'
                    + '</button>';
            });
            return html;
        }

        function renderData(data, q) {
            currentItems = [];
            activeIndex = -1;
            var html = '';
            if (!q) {
                html += renderGroup('Điểm đến phổ biến', data.popular || []);
                if (data.popular_landmarks && data.popular_landmarks.length) {
                    html += renderGroup('Địa danh du lịch nổi bật', data.popular_landmarks);
                }
            } else {
                html += renderGroup('Địa danh du lịch', data.landmarks || []);
                html += renderGroup('Điểm đến', data.destinations || []);
                html += renderGroup('Khách sạn & chỗ nghỉ', data.hotels || []);
                if (!html) {
                    html = '<div class="bo-dest-empty">Không tìm thấy địa danh, thành phố hoặc khách sạn khớp "' + esc(q) + '".</div>';
                }
            }
            resultsEl.innerHTML = html;
            resultsEl.querySelectorAll('.bo-dest-item').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    var idx = parseInt(btn.dataset.idx, 10);
                    if (currentItems[idx]) selectItem(currentItems[idx]);
                });
            });
        }

        function selectItem(item) {
            input.value = item.name;
            hPlace.value = item.name;
            hLat.value = item.lat !== null && item.lat !== undefined ? String(item.lat) : '';
            hLng.value = item.lng !== null && item.lng !== undefined ? String(item.lng) : '';
            hSrc.value = item.source || (item.type === 'hotel' ? 'db_hotel' : (item.type === 'landmark' ? 'db_landmark' : 'db_province'));
            hType.value = item.type;
            hHid.value = item.type === 'hotel' ? String(item.id) : '';
            hLmId.value = item.type === 'landmark' ? String(item.id) : '';
            hLmSlug.value = item.type === 'landmark' ? String(item.slug || '') : '';
            if (item.type === 'landmark') {
                ensureHidden(form, 'sort', 'khoang_cach');
                if (item.default_radius_km) {
                    ensureHidden(form, 'radius', String(item.default_radius_km));
                }
                ['near_me'].forEach(function (nm) {
                    var extra = form.querySelector('input[name="' + nm + '"]');
                    if (extra) extra.remove();
                });
            } else if (item.type !== 'near_me') {
                ['near_me', 'radius', 'open_map'].forEach(function (nm) {
                    var extra = form.querySelector('input[name="' + nm + '"]');
                    if (extra) extra.remove();
                });
            }
            closeDrop();
        }

        var latestReqId = 0;

        function clearSelectionState() {
            hPlace.value = '';
            hLat.value = '';
            hLng.value = '';
            hSrc.value = '';
            hType.value = '';
            hHid.value = '';
            hLmId.value = '';
            hLmSlug.value = '';
            ['near_me', 'open_map'].forEach(function (nm) {
                var extra = form.querySelector('input[name="' + nm + '"]');
                if (extra) extra.remove();
            });
        }

        function loadSuggestions(q) {
            var reqId = ++latestReqId;
            if (!q && popularCache) {
                renderData(popularCache, '');
                return;
            }
            if (abortCtrl) abortCtrl.abort();
            abortCtrl = new AbortController();
            fetch(endpoint + '?q=' + encodeURIComponent(q), {
                signal: abortCtrl.signal,
                headers: { 'Accept': 'application/json' }
            }).then(function (r) { return r.json(); })
              .then(function (data) {
                  if (reqId !== latestReqId) return;
                  if (!q) popularCache = data;
                  renderData(data, q);
              })
              .catch(function () {});
        }

        function highlight(idx) {
            var btns = resultsEl.querySelectorAll('.bo-dest-item');
            btns.forEach(function (b) { b.classList.remove('is-active'); });
            if (idx >= 0 && idx < btns.length) {
                activeIndex = idx;
                btns[idx].classList.add('is-active');
                btns[idx].scrollIntoView({ block: 'nearest' });
            } else {
                activeIndex = -1;
            }
        }

        input.addEventListener('focus', function () {
            openDrop();
            var curQ = input.value.trim();
            if (curQ === 'Vị trí của tôi' || curQ === 'Gần tôi' || curQ === 'Vị trí đã ghim trên bản đồ') {
                input.select();
                loadSuggestions('');
            } else {
                loadSuggestions(curQ);
            }
        });

        input.addEventListener('input', function () {
            // Clear ALL stale destination hidden fields when user clears or edits text
            if (input.value.trim() === '' || input.value.trim() !== hPlace.value) {
                clearSelectionState();
            }
            openDrop();
            clearTimeout(debounceTimer);
            var q = input.value.trim();
            debounceTimer = setTimeout(function () { loadSuggestions(q); }, 200);
        });

        input.addEventListener('keydown', function (e) {
            if (!drop.classList.contains('is-open')) return;
            var btns = resultsEl.querySelectorAll('.bo-dest-item');
            if (e.key === 'ArrowDown') {
                e.preventDefault();
                highlight(btns.length ? (activeIndex + 1) % btns.length : -1);
            } else if (e.key === 'ArrowUp') {
                e.preventDefault();
                highlight(btns.length ? (activeIndex <= 0 ? btns.length - 1 : activeIndex - 1) : -1);
            } else if (e.key === 'Enter' && activeIndex >= 0 && currentItems[activeIndex]) {
                e.preventDefault();
                selectItem(currentItems[activeIndex]);
            } else if (e.key === 'Escape') {
                closeDrop();
            }
        });

        nearBtn.addEventListener('click', function () {
            if (!navigator.geolocation) {
                fbBox.hidden = false;
                return;
            }
            var titleEl = nearBtn.querySelector('.bo-dest-nearme__title');
            titleEl.textContent = 'Đang xác định vị trí...';
            navigator.geolocation.getCurrentPosition(
                function (pos) {
                    var lat = pos.coords.latitude, lng = pos.coords.longitude;
                    titleEl.textContent = 'Gần tôi';
                    if (lat < 8.0 || lat > 24.0 || lng < 102.0 || lng > 110.0) {
                        fbBox.hidden = false;
                        return;
                    }
                    input.value = 'Vị trí của tôi';
                    hPlace.value = 'Vị trí của tôi';
                    hLat.value = lat.toFixed(6);
                    hLng.value = lng.toFixed(6);
                    hSrc.value = 'geolocation';
                    hType.value = 'near_me';
                    hHid.value = '';
                    fbBox.hidden = true;
                    closeDrop();
                },
                function () {
                    titleEl.textContent = 'Gần tôi';
                    fbBox.hidden = false;
                },
                { enableHighAccuracy: false, timeout: 8000 }
            );
        });

        fbBtn.addEventListener('click', function () {
            if (!fbSel.value) { fbSel.focus(); return; }
            var parts = fbSel.value.split('|');
            var coords = parts[0].split(',');
            selectItem({
                id: 0,
                name: parts[1],
                subtitle: 'Việt Nam',
                type: 'city',
                lat: parseFloat(coords[0]),
                lng: parseFloat(coords[1]),
                source: 'manual_fallback'
            });
            fbBox.hidden = true;
        });

        form.addEventListener('submit', function (e) {
            var curText = input.value.trim();
            if (curText === '' || (hPlace.value && curText !== hPlace.value)) {
                clearSelectionState();
            }
            if (hType.value === 'hotel' && hHid.value && curText === hPlace.value) {
                e.preventDefault();
                var p = new URLSearchParams();
                p.set('id', hHid.value);
                ['checkin', 'checkout', 'adults', 'children', 'child_ages', 'room_mode', 'rooms'].forEach(function (k) {
                    var el = form.querySelector('[name="' + k + '"]');
                    if (el && !el.disabled && el.value !== '') p.set(k, el.value);
                });
                window.location.href = detailBase + '?' + p.toString() + '#rooms';
                return;
            }
            if (hType.value === 'near_me' && hLat.value && hLng.value) {
                ensureHidden(form, 'near_me', '1');
                ensureHidden(form, 'sort', 'khoang_cach');
                if (!ensureHidden(form, 'radius').value) ensureHidden(form, 'radius', '10');
                // Clear keyword "Vị trí của tôi" so it searches all nearby public hotels
                if (input.value.trim() === 'Vị trí của tôi') {
                    input.value = '';
                }
            }
        });

        drop.addEventListener('click', function (ev) { ev.stopPropagation(); });
        backdrop.addEventListener('click', function () {
            if (Date.now() - justOpenedAt < 250) return;
            closeDrop();
        });
        if (mobClose) mobClose.addEventListener('click', closeDrop);
        document.addEventListener('click', function (ev) {
            if (Date.now() - justOpenedAt < 250) return;
            if (!field.contains(ev.target) && !drop.contains(ev.target)) {
                closeDrop();
            }
        });
    }

    document.addEventListener('DOMContentLoaded', function () {
        document.querySelectorAll('input[data-bo-dest-picker="1"]').forEach(attachDestinationPicker);
    });
})();

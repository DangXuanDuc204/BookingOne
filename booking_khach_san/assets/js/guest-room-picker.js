/* BookingOne Smart Guest & Room Picker (Report 88.1) */
(function () {
    'use strict';

    function initPicker(root) {
        if (!root || root.dataset.boGrpInit === '1') return;
        root.dataset.boGrpInit = '1';

        var displayEl = root.querySelector('.bo-grp-display');
        var labelEl   = root.querySelector('.bo-grp-label-text');
        var dropEl    = root.querySelector('.bo-grp-dropdown');
        var modeBtns  = root.querySelectorAll('.bo-grp-mode-btn');
        var roomsRow  = root.querySelector('.bo-grp-rooms-row');
        var agesBox   = root.querySelector('.bo-grp-ages');
        var agesGrid  = root.querySelector('.bo-grp-ages-grid');
        var allocBox  = root.querySelector('.bo-grp-alloc');
        var allocBtn  = root.querySelector('.bo-grp-alloc-toggle');
        var allocList = root.querySelector('.bo-grp-alloc-list');
        var warnBox   = root.querySelector('.bo-grp-warn');
        var applyBtn  = root.querySelector('.bo-grp-apply');

        var inAdults    = root.querySelector('input[name="adults"]');
        var inGuests    = root.querySelector('input[name="guests"]');
        var inChildren  = root.querySelector('input[name="children"]');
        var inChildAges = root.querySelector('input[name="child_ages"]');
        var inMode      = root.querySelector('input[name="room_mode"]');
        var inRooms     = root.querySelector('input[name="rooms"]');
        var inAlloc     = root.querySelector('input[name="room_alloc"]');

        var valAdults   = root.querySelector('[data-val="adults"]');
        var valChildren = root.querySelector('[data-val="children"]');
        var valRooms    = root.querySelector('[data-val="rooms"]');

        var state = {
            adults: Math.max(1, parseInt(inAdults.value || '2', 10) || 2),
            children: Math.max(0, parseInt(inChildren.value || '0', 10) || 0),
            childAges: (inChildAges.value || '').split(',').filter(function (x) { return x !== ''; }).map(function (x) { return parseInt(x, 10); }),
            roomMode: (inMode.value === 'manual') ? 'manual' : 'auto',
            rooms: Math.max(1, parseInt(inRooms.value || '1', 10) || 1),
            allocOpen: false,
            alloc: []
        };
        try {
            if (inAlloc.value) {
                var parsed = JSON.parse(inAlloc.value);
                if (Array.isArray(parsed)) state.alloc = parsed;
            }
        } catch (e) {}

        function syncHiddenInputs() {
            inAdults.value = String(state.adults);
            if (inGuests) inGuests.value = String(state.adults);
            inChildren.value = String(state.children);
            inChildAges.value = state.childAges.slice(0, state.children).join(',');
            inMode.value = state.roomMode;
            if (state.roomMode === 'manual') {
                inRooms.disabled = false;
                inRooms.value = String(state.rooms);
            } else {
                inRooms.disabled = true;
                inRooms.value = '';
            }
            inAlloc.value = (state.roomMode === 'manual' && state.alloc.length > 0)
                ? JSON.stringify(state.alloc)
                : '';
        }

        function updateLabelAndWarnings() {
            if (valAdults) valAdults.textContent = String(state.adults);
            if (valChildren) valChildren.textContent = String(state.children);
            if (valRooms) valRooms.textContent = String(state.rooms);

            var gText = state.children > 0
                ? (state.adults + ' người lớn, ' + state.children + ' trẻ em')
                : (state.adults === 1 ? '1 người' : state.adults + ' người');
            var rText = state.roomMode === 'auto' ? 'Tự đề xuất phòng' : (state.rooms + ' phòng');
            if (labelEl) labelEl.textContent = gText + ' · ' + rText;

            if (roomsRow) roomsRow.style.display = state.roomMode === 'manual' ? 'flex' : 'none';
            if (allocBox) allocBox.style.display = (state.roomMode === 'manual' && state.rooms >= 2) ? 'block' : 'none';

            modeBtns.forEach(function (b) {
                b.classList.toggle('is-active', b.dataset.mode === state.roomMode);
            });

            var warns = [];
            var totalG = state.adults + state.children;
            if (state.roomMode === 'manual' && state.rooms > totalG) {
                warns.push('Số phòng (' + state.rooms + ') nhiều hơn tổng số khách (' + totalG + '). Vui lòng xác nhận lại nhu cầu.');
            }
            if (state.roomMode === 'manual' && state.rooms === 1 && totalG > 6) {
                warns.push('Đoàn ' + totalG + ' người trong 1 phòng: chỉ phù hợp phòng tập thể/nguyên căn lớn. Bạn có thể chọn "Tự đề xuất phòng" hoặc tăng số phòng.');
            }
            if (state.children > 0 && state.childAges.length < state.children) {
                warns.push('Vui lòng chọn độ tuổi cho từng trẻ em để đánh giá đúng sức chứa.');
            }
            if (state.roomMode === 'manual' && state.alloc.length > 0) {
                var sumA = 0, sumC = 0, childOnly = false;
                state.alloc.forEach(function (r) {
                    sumA += r.adults;
                    sumC += r.children;
                    if (r.adults === 0 && r.children > 0) childOnly = true;
                });
                if (childOnly) warns.push('Có phòng chỉ có trẻ em và không có người lớn đi kèm.');
                if (sumA !== state.adults || sumC !== state.children) {
                    warns.push('Tổng phân bổ (' + sumA + ' người lớn, ' + sumC + ' trẻ em) chưa khớp tổng khách.');
                }
            }
            if (warnBox) {
                if (warns.length > 0) {
                    warnBox.innerHTML = '<i class="fa-solid fa-triangle-exclamation"></i> ' + warns.join('<br>');
                    warnBox.classList.add('is-visible');
                } else {
                    warnBox.textContent = '';
                    warnBox.classList.remove('is-visible');
                }
            }
            syncHiddenInputs();
        }

        function renderChildAges() {
            if (!agesBox || !agesGrid) return;
            if (state.children <= 0) {
                agesBox.hidden = true;
                agesGrid.innerHTML = '';
                state.childAges = [];
                return;
            }
            agesBox.hidden = false;
            while (state.childAges.length < state.children) state.childAges.push(6);
            state.childAges = state.childAges.slice(0, state.children);
            agesGrid.innerHTML = '';
            for (var i = 0; i < state.children; i++) {
                (function (idx) {
                    var wrap = document.createElement('div');
                    wrap.className = 'bo-grp-age-item';
                    var lbl = document.createElement('label');
                    lbl.textContent = 'Tuổi trẻ ' + (idx + 1);
                    var sel = document.createElement('select');
                    for (var age = 0; age <= 17; age++) {
                        var opt = document.createElement('option');
                        opt.value = String(age);
                        opt.textContent = age === 0 ? '< 1 tuổi (sơ sinh)' : (age + ' tuổi');
                        if (state.childAges[idx] === age) opt.selected = true;
                        sel.appendChild(opt);
                    }
                    sel.addEventListener('change', function () {
                        state.childAges[idx] = parseInt(sel.value, 10);
                        updateLabelAndWarnings();
                    });
                    wrap.appendChild(lbl);
                    wrap.appendChild(sel);
                    agesGrid.appendChild(wrap);
                })(i);
            }
        }

        function buildDefaultAlloc() {
            var arr = [];
            for (var i = 0; i < state.rooms; i++) {
                arr.push({ adults: 0, children: 0 });
            }
            var remA = state.adults;
            for (var p = 0; p < state.rooms && remA > 0; p++) { arr[p].adults = 1; remA--; }
            var idx = 0;
            while (remA > 0) { arr[idx % state.rooms].adults++; remA--; idx++; }
            var remC = state.children;
            idx = 0;
            while (remC > 0) { arr[idx % state.rooms].children++; remC--; idx++; }
            return arr;
        }

        function renderAlloc() {
            if (!allocList) return;
            if (!state.allocOpen || state.roomMode !== 'manual' || state.rooms < 2) {
                allocList.hidden = true;
                return;
            }
            allocList.hidden = false;
            if (state.alloc.length !== state.rooms) {
                state.alloc = buildDefaultAlloc();
            }
            allocList.innerHTML = '';
            state.alloc.forEach(function (item, idx) {
                var row = document.createElement('div');
                row.className = 'bo-grp-alloc-row';
                row.innerHTML = '<strong>Phòng ' + (idx + 1) + '</strong>'
                    + '<span>NL: <input type="number" min="0" max="20" value="' + item.adults + '" data-role="a"></span>'
                    + '<span>TE: <input type="number" min="0" max="20" value="' + item.children + '" data-role="c"></span>';
                row.querySelector('[data-role="a"]').addEventListener('change', function (e) {
                    item.adults = Math.max(0, parseInt(e.target.value || '0', 10) || 0);
                    updateLabelAndWarnings();
                });
                row.querySelector('[data-role="c"]').addEventListener('change', function (e) {
                    item.children = Math.max(0, parseInt(e.target.value || '0', 10) || 0);
                    updateLabelAndWarnings();
                });
                allocList.appendChild(row);
            });
        }

        if (displayEl && dropEl) {
            displayEl.addEventListener('click', function (ev) {
                ev.stopPropagation();
                document.querySelectorAll('.bo-grp-dropdown.is-open').forEach(function (other) {
                    if (other !== dropEl) other.classList.remove('is-open');
                });
                dropEl.classList.toggle('is-open');
            });
            dropEl.addEventListener('click', function (ev) { ev.stopPropagation(); });
        }

        modeBtns.forEach(function (b) {
            b.addEventListener('click', function () {
                state.roomMode = b.dataset.mode === 'manual' ? 'manual' : 'auto';
                if (state.roomMode === 'auto') {
                    state.allocOpen = false;
                    state.alloc = [];
                }
                renderAlloc();
                updateLabelAndWarnings();
            });
        });

        root.querySelectorAll('.bo-grp-cbtn').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var key = btn.dataset.key;
                var delta = btn.dataset.action === 'plus' ? 1 : -1;
                if (key === 'adults') {
                    state.adults = Math.max(1, Math.min(60, state.adults + delta));
                } else if (key === 'children') {
                    state.children = Math.max(0, Math.min(20, state.children + delta));
                    renderChildAges();
                } else if (key === 'rooms') {
                    state.rooms = Math.max(1, Math.min(50, state.rooms + delta));
                    if (state.allocOpen) state.alloc = buildDefaultAlloc();
                    renderAlloc();
                }
                updateLabelAndWarnings();
            });
        });

        if (allocBtn) {
            allocBtn.addEventListener('click', function () {
                state.allocOpen = !state.allocOpen;
                if (state.allocOpen && state.alloc.length !== state.rooms) {
                    state.alloc = buildDefaultAlloc();
                }
                renderAlloc();
                updateLabelAndWarnings();
            });
        }

        if (applyBtn && dropEl) {
            applyBtn.addEventListener('click', function () {
                dropEl.classList.remove('is-open');
            });
        }

        renderChildAges();
        renderAlloc();
        updateLabelAndWarnings();
    }

    document.addEventListener('DOMContentLoaded', function () {
        document.querySelectorAll('.bo-grp-field').forEach(initPicker);
    });
    document.addEventListener('click', function () {
        document.querySelectorAll('.bo-grp-dropdown.is-open').forEach(function (el) {
            el.classList.remove('is-open');
        });
    });
})();

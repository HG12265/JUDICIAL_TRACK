(function () {
    'use strict';

    // Auto-submit storage section filter dropdown without inline onchange handler (CSP-safe)
    var secFilter = document.querySelector('select[data-auto-submit="1"]');
    if (secFilter && secFilter.form) {
        secFilter.addEventListener('change', function () {
            secFilter.form.submit();
        });
    }

    // Dependent Room -> Rack -> Shelf -> Position dropdowns on Assign / Relocate Storage Location
    var form = document.getElementById('jt-storage-assign-form');
    if (!form) {
        return;
    }

    var raw = form.getAttribute('data-hierarchy') || '{}';
    var data;
    try {
        data = JSON.parse(raw);
    } catch (e) {
        return;
    }

    var rm = document.getElementById('room_id');
    var rk = document.getElementById('rack_id');
    var sh = document.getElementById('shelf_id');
    var ps = document.getElementById('position_id');
    if (!rm || !rk || !sh || !ps) {
        return;
    }

    function resetSelect(el, placeholder) {
        while (el.firstChild) {
            el.removeChild(el.firstChild);
        }
        var opt = document.createElement('option');
        opt.value = '';
        opt.textContent = placeholder;
        el.appendChild(opt);
    }

    function populateRacks(roomId) {
        resetSelect(rk, 'Select Rack');
        resetSelect(sh, 'Select Shelf');
        resetSelect(ps, 'Shared Shelf (No specific position)');
        if (!roomId) {
            return;
        }
        (data.racks || []).forEach(function (x) {
            if (String(x.room_id) === String(roomId)) {
                var o = document.createElement('option');
                o.value = String(x.rack_id);
                o.textContent = x.rack_label;
                rk.appendChild(o);
            }
        });
    }

    function populateShelves(rackId) {
        resetSelect(sh, 'Select Shelf');
        resetSelect(ps, 'Shared Shelf (No specific position)');
        if (!rackId) {
            return;
        }
        (data.shelves || []).forEach(function (x) {
            if (String(x.rack_id) === String(rackId)) {
                var o = document.createElement('option');
                o.value = String(x.shelf_id);
                o.textContent = x.shelf_label;
                sh.appendChild(o);
            }
        });
    }

    function populatePositions(shelfId) {
        resetSelect(ps, 'Shared Shelf (No specific position)');
        if (!shelfId) {
            return;
        }
        (data.positions || []).forEach(function (x) {
            if (String(x.shelf_id) === String(shelfId)) {
                var o = document.createElement('option');
                o.value = String(x.location_id);
                var occupied = x.is_exclusive && parseInt(x.occupied_count, 10) > 0;
                o.textContent = (x.position_label || x.position_code) + (occupied ? ' (Occupied)' : '');
                if (occupied) {
                    o.disabled = true;
                }
                ps.appendChild(o);
            }
        });
    }

    rm.addEventListener('change', function () {
        populateRacks(rm.value);
    });
    rk.addEventListener('change', function () {
        populateShelves(rk.value);
    });
    sh.addEventListener('change', function () {
        populatePositions(sh.value);
    });

    // If Room is already preselected (e.g. only 1 room exists), populate racks immediately
    if (rm.value) {
        populateRacks(rm.value);
        if (rk.options.length === 2) {
            rk.selectedIndex = 1;
            populateShelves(rk.value);
            if (sh.options.length === 2) {
                sh.selectedIndex = 1;
                populatePositions(sh.value);
            }
        }
    }
})();

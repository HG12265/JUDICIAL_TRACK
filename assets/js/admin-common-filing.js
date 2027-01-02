/**
 * JUDICIAL TRACK — Super Admin Common Filing Administration (UI Phase 07)
 * Strictly CSP script-src 'self' compliant. Zero external calls.
 * On-demand tab loading, Download Report (.xlsx/.pdf), drawers, and dialogs.
 */
(function () {
    'use strict';

    var app = document.getElementById('cf-app');
    if (!app) { return; }

    var apiUrl = app.getAttribute('data-api-url') || '/admin/api/common_filing.php';
    var exportUrl = app.getAttribute('data-export-url') || '/admin/reports/common_filing_export.php';
    var assignmentsUrl = app.getAttribute('data-assignments-url') || '/admin/users/index.php';
    var directBundles = parseInt(app.getAttribute('data-direct-bundles') || '0', 10) || 0;
    var directDocs = parseInt(app.getAttribute('data-direct-docs') || '0', 10) || 0;

    var tabBody = document.getElementById('cf-tab-body');
    var courtsTpl = document.getElementById('cf-courts-options');
    var tablesTpl = document.getElementById('cf-tables-options');
    var courtsOptionsHtml = courtsTpl ? courtsTpl.innerHTML : '<option value="">All Courts</option>';
    var tablesOptionsHtml = tablesTpl ? tablesTpl.innerHTML : '<option value="">All Locations</option>';

    function esc(v) {
        return String(v == null ? '' : v)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function lockBody(lock) { document.body.classList.toggle('cf-lock', !!lock); }
    function anyOpen() {
        return ['cf-table-backdrop', 'cf-assign-backdrop', 'cf-detail-backdrop', 'cf-confirm-backdrop'].some(function (id) {
            var el = document.getElementById(id);
            return el && !el.hidden;
        });
    }

    var state = {
        tab: app.getAttribute('data-initial-tab') || 'staff',
        staff: { search: '', table_id: '', page: 1 },
        tables: { search: '', status: '', assignment: '', page: 1 },
        registered: { search: '', original_court_id: '', current_court_id: '', date_from: '', date_to: '', page: 1 },
        custody: { search: '', court_id: '', table_id: '', page: 1 },
        dispatches: { view: 'all', search: '', dest_court_id: '', date_from: '', date_to: '', page: 1 }
    };

    var loadSeq = 0;

    function statusPill(st) {
        var s = String(st || '');
        var cls = 'cf-pill-muted';
        if (s === 'RECEIVED' || s === 'ACTIVE') { cls = 'cf-pill-active'; }
        else if (s === 'IN_TRANSIT') { cls = 'cf-pill-info'; }
        else if (s === 'DISPATCHED_EXTERNAL') { cls = 'cf-pill-inactive'; }
        return '<span class="cf-pill ' + cls + '">' + esc(s) + '</span>';
    }

    function setActiveTab(tab, dispatchView) {
        state.tab = tab;
        if (tab === 'dispatches' && dispatchView) {
            state.dispatches.view = dispatchView;
            state.dispatches.page = 1;
        }
        document.querySelectorAll('.cf-tab').forEach(function (b) {
            var active = b.getAttribute('data-tab') === tab;
            b.classList.toggle('is-active', active);
            b.setAttribute('aria-selected', active ? 'true' : 'false');
        });
        loadCurrentTab();
    }

    function buildExportMenu(type, params) {
        var qs = 'type=' + encodeURIComponent(type);
        Object.keys(params).forEach(function (k) {
            if (params[k] !== '' && params[k] != null && k !== 'page') {
                qs += '&' + encodeURIComponent(k) + '=' + encodeURIComponent(params[k]);
            }
        });
        return '<div class="cf-export-wrap">'
            + '<button type="button" class="cf-btn cf-btn-sm cf-export-toggle" aria-expanded="false">Download Report &#9662;</button>'
            + '<div class="cf-export-menu" hidden>'
            +   '<a class="cf-export-item" href="' + esc(exportUrl + '?' + qs + '&format=xlsx') + '">Excel (.xlsx)</a>'
            +   '<a class="cf-export-item" href="' + esc(exportUrl + '?' + qs + '&format=pdf') + '">PDF (.pdf)</a>'
            + '</div></div>';
    }

    function renderPager(data, tabKey) {
        if (!data || (data.total || 0) === 0) { return ''; }
        var start = (data.page - 1) * data.page_size + 1;
        var end = Math.min(data.total, data.page * data.page_size);
        return '<div class="cf-pagination">'
            + '<div>Showing <strong>' + esc(start) + '</strong>–<strong>' + esc(end) + '</strong> of <strong>' + esc(data.total) + '</strong></div>'
            + '<div class="cf-page-nav">'
            +   (data.page > 1 ? '<button type="button" class="cf-act-btn" data-page-tab="' + esc(tabKey) + '" data-page="' + esc(data.page - 1) + '">&laquo; Prev</button>' : '')
            +   '<span>Page ' + esc(data.page) + ' / ' + esc(data.total_pages) + '</span>'
            +   (data.page < data.total_pages ? '<button type="button" class="cf-act-btn" data-page-tab="' + esc(tabKey) + '" data-page="' + esc(data.page + 1) + '">Next &raquo;</button>' : '')
            + '</div></div>';
    }

    function loadCurrentTab() {
        if (!tabBody) { return; }
        var mySeq = ++loadSeq;
        tabBody.innerHTML = '<div class="cf-loading">Loading data...</div>';

        var qs = '';
        if (state.tab === 'staff') {
            qs = 'action=staff&page=' + state.staff.page + '&search=' + encodeURIComponent(state.staff.search) + '&table_id=' + encodeURIComponent(state.staff.table_id);
        } else if (state.tab === 'tables') {
            qs = 'action=tables&page=' + state.tables.page + '&search=' + encodeURIComponent(state.tables.search) + '&status=' + encodeURIComponent(state.tables.status) + '&assignment=' + encodeURIComponent(state.tables.assignment);
        } else if (state.tab === 'registered') {
            qs = 'action=registered_cases&page=' + state.registered.page + '&search=' + encodeURIComponent(state.registered.search)
                + '&original_court_id=' + encodeURIComponent(state.registered.original_court_id)
                + '&current_court_id=' + encodeURIComponent(state.registered.current_court_id)
                + '&date_from=' + encodeURIComponent(state.registered.date_from)
                + '&date_to=' + encodeURIComponent(state.registered.date_to);
        } else if (state.tab === 'custody') {
            qs = 'action=custody&page=' + state.custody.page + '&search=' + encodeURIComponent(state.custody.search)
                + '&court_id=' + encodeURIComponent(state.custody.court_id)
                + '&table_id=' + encodeURIComponent(state.custody.table_id);
        } else if (state.tab === 'dispatches') {
            qs = 'action=dispatches&page=' + state.dispatches.page + '&view=' + encodeURIComponent(state.dispatches.view)
                + '&search=' + encodeURIComponent(state.dispatches.search)
                + '&dest_court_id=' + encodeURIComponent(state.dispatches.dest_court_id)
                + '&date_from=' + encodeURIComponent(state.dispatches.date_from)
                + '&date_to=' + encodeURIComponent(state.dispatches.date_to);
        }

        fetch(apiUrl + '?' + qs, { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (json) {
                if (mySeq !== loadSeq) { return; }
                if (!json || !json.ok || !json.data) {
                    tabBody.innerHTML = '<div class="cf-alert cf-alert-err">Unable to load records.</div>';
                    return;
                }
                if (state.tab === 'staff') { renderStaff(json.data); }
                else if (state.tab === 'tables') { renderTables(json.data); }
                else if (state.tab === 'registered') { renderRegistered(json.data); }
                else if (state.tab === 'custody') { renderCustody(json.data); }
                else if (state.tab === 'dispatches') { renderDispatches(json.data); }
            })
            .catch(function () {
                if (mySeq !== loadSeq) { return; }
                tabBody.innerHTML = '<div class="cf-alert cf-alert-err">Network error loading data.</div>';
            });
    }

    function renderStaff(data) {
        var f = state.staff;
        var html = '<form class="cf-toolbar" data-filter-tab="staff">'
            + '<input class="cf-input" type="search" name="search" value="' + esc(f.search) + '" placeholder="Search name, employee code, or username">'
            + '<select class="cf-select" name="table_id">' + tablesOptionsHtml + '</select>'
            + '<button class="cf-btn cf-btn-sm cf-btn-primary" type="submit">Apply</button>'
            + '<button class="cf-btn cf-btn-sm" type="button" data-reset-tab="staff">Reset</button>'
            + '</form>';
        var items = data.items || [];
        if (items.length === 0) {
            html += '<div class="cf-tab-empty"><p style="margin:0 0 10px;">No staff assigned to Common Filing.</p>'
                + '<button type="button" class="cf-btn cf-btn-sm cf-btn-primary" id="cf-empty-assign">Assign Staff</button></div>';
        } else {
            html += '<div class="cf-table-wrap"><table class="cf-table"><thead><tr>'
                + '<th>Staff Name</th><th>Employee Code</th><th>Username</th><th>Assigned Work Table</th><th>Status</th><th>Assigned Date</th><th>Actions</th>'
                + '</tr></thead><tbody>';
            var cards = '<div class="cf-card-list">';
            items.forEach(function (r) {
                html += '<tr>'
                    + '<td><strong>' + esc(r.full_name) + '</strong><div class="cf-sub-txt">' + esc(r.designation) + '</div></td>'
                    + '<td class="mono">' + esc(r.employee_code) + '</td>'
                    + '<td class="mono">' + esc(r.username) + '</td>'
                    + '<td>' + esc(r.table_label) + '</td>'
                    + '<td><span class="cf-pill cf-pill-active">Active</span></td>'
                    + '<td class="mono">' + esc(r.assigned_at_ist) + '</td>'
                    + '<td><div class="cf-row-actions">'
                    +   '<a class="cf-act-btn" href="' + esc(assignmentsUrl) + '">Manage</a>'
                    +   '<button type="button" class="cf-act-btn is-danger" data-revoke-id="' + esc(r.assignment_id) + '" data-revoke-name="' + esc(r.full_name) + '">Revoke</button>'
                    + '</div></td></tr>';
                cards += '<article class="cf-mcard"><div class="cf-mcard-top"><h3 class="cf-mcard-title">' + esc(r.full_name) + '</h3><span class="cf-pill cf-pill-active">Active</span></div>'
                    + '<div class="cf-mcard-meta"><div><span>Code / User:</span> ' + esc(r.employee_code) + ' · ' + esc(r.username) + '</div>'
                    + '<div><span>Work Table:</span> ' + esc(r.table_label) + '</div><div><span>Assigned:</span> ' + esc(r.assigned_at_ist) + '</div></div>'
                    + '<div class="cf-mcard-actions"><a class="cf-act-btn" href="' + esc(assignmentsUrl) + '">Manage</a>'
                    + '<button type="button" class="cf-act-btn is-danger" data-revoke-id="' + esc(r.assignment_id) + '" data-revoke-name="' + esc(r.full_name) + '">Revoke</button></div></article>';
            });
            html += '</tbody></table></div>' + cards + '</div>' + renderPager(data, 'staff');
        }
        tabBody.innerHTML = html;
        var sel = tabBody.querySelector('select[name="table_id"]');
        if (sel) { sel.value = f.table_id; }
        var empAssign = document.getElementById('cf-empty-assign');
        if (empAssign) { empAssign.addEventListener('click', openAssignDrawer); }
    }

    function renderTables(data) {
        var f = state.tables;
        var html = '';
        if (directBundles > 0 || directDocs > 0) {
            html += '<div class="cf-direct-banner"><strong>Section-Wide Direct Custody:</strong> '
                + '<span>' + esc(directBundles) + ' bundle(s)</span>'
                + '<span>' + esc(directDocs) + ' separate document(s)</span></div>';
        }
        html += '<form class="cf-toolbar" data-filter-tab="tables">'
            + '<input class="cf-input" type="search" name="search" value="' + esc(f.search) + '" placeholder="Search table name or code">'
            + '<select class="cf-select" name="status"><option value="">All Statuses</option><option value="active">Active</option><option value="inactive">Inactive</option></select>'
            + '<select class="cf-select" name="assignment"><option value="">All Assignments</option><option value="assigned">Assigned</option><option value="unassigned">Unassigned</option></select>'
            + '<button class="cf-btn cf-btn-sm cf-btn-primary" type="submit">Apply</button>'
            + '<button class="cf-btn cf-btn-sm" type="button" data-reset-tab="tables">Reset</button>'
            + '</form>';
        var items = data.items || [];
        if (items.length === 0) {
            html += '<div class="cf-tab-empty"><p style="margin:0 0 10px;">No physical work tables configured.</p>'
                + '<button type="button" class="cf-btn cf-btn-sm cf-btn-primary" id="cf-empty-add-table">Add Work Table</button></div>';
        } else {
            html += '<div class="cf-table-wrap"><table class="cf-table"><thead><tr>'
                + '<th>Work Table</th><th>Code</th><th>Staff</th><th>Bundles</th><th>Separate Docs</th><th>Status</th><th>Actions</th>'
                + '</tr></thead><tbody>';
            var cards = '<div class="cf-card-list">';
            items.forEach(function (t) {
                var actLbl = t.is_active ? 'Deactivate' : 'Activate';
                html += '<tr>'
                    + '<td><strong>' + esc(t.table_name) + '</strong></td>'
                    + '<td class="mono">' + esc(t.table_code) + '</td>'
                    + '<td>' + (t.assigned_staff_count > 0 ? esc(t.assigned_staff_count) : '<span class="cf-pill cf-pill-muted">Unassigned</span>') + '</td>'
                    + '<td>' + esc(t.bundle_count) + '</td>'
                    + '<td>' + esc(t.separate_doc_count) + '</td>'
                    + '<td><span class="cf-pill ' + (t.is_active ? 'cf-pill-active' : 'cf-pill-inactive') + '">' + (t.is_active ? 'Active' : 'Inactive') + '</span></td>'
                    + '<td><div class="cf-row-actions">'
                    +   '<button type="button" class="cf-act-btn" data-open-table="' + esc(t.table_id) + '">View</button>'
                    +   '<button type="button" class="cf-act-btn" data-edit-table="' + esc(t.table_id) + '" data-tname="' + esc(t.table_name) + '" data-tcode="' + esc(t.table_code) + '">Edit</button>'
                    +   '<button type="button" class="cf-act-btn ' + (t.is_active ? 'is-danger' : '') + '" data-toggle-table="' + esc(t.table_id) + '" data-target="' + (t.is_active ? '0' : '1') + '" data-tname="' + esc(t.table_name) + '">' + actLbl + '</button>'
                    + '</div></td></tr>';
                cards += '<article class="cf-mcard"><div class="cf-mcard-top"><div><h3 class="cf-mcard-title">' + esc(t.table_name) + '</h3><div class="cf-sub-txt mono">' + esc(t.table_code) + '</div></div>'
                    + '<span class="cf-pill ' + (t.is_active ? 'cf-pill-active' : 'cf-pill-inactive') + '">' + (t.is_active ? 'Active' : 'Inactive') + '</span></div>'
                    + '<div class="cf-mcard-meta"><div><span>Staff:</span> ' + esc(t.assigned_staff_count) + ' · <span>Bundles:</span> ' + esc(t.bundle_count) + ' · <span>Docs:</span> ' + esc(t.separate_doc_count) + '</div></div>'
                    + '<div class="cf-mcard-actions"><button type="button" class="cf-act-btn" data-open-table="' + esc(t.table_id) + '">View</button>'
                    + '<button type="button" class="cf-act-btn" data-edit-table="' + esc(t.table_id) + '" data-tname="' + esc(t.table_name) + '" data-tcode="' + esc(t.table_code) + '">Edit</button>'
                    + '<button type="button" class="cf-act-btn ' + (t.is_active ? 'is-danger' : '') + '" data-toggle-table="' + esc(t.table_id) + '" data-target="' + (t.is_active ? '0' : '1') + '" data-tname="' + esc(t.table_name) + '">' + actLbl + '</button></div></article>';
            });
            html += '</tbody></table></div>' + cards + '</div>' + renderPager(data, 'tables');
        }
        tabBody.innerHTML = html;
        var sSel = tabBody.querySelector('select[name="status"]'); if (sSel) { sSel.value = f.status; }
        var aSel = tabBody.querySelector('select[name="assignment"]'); if (aSel) { aSel.value = f.assignment; }
        var empAdd = document.getElementById('cf-empty-add-table');
        if (empAdd) { empAdd.addEventListener('click', openAddTableDrawer); }
    }

    function renderRegistered(data) {
        var f = state.registered;
        var html = '<form class="cf-toolbar" data-filter-tab="registered">'
            + '<input class="cf-input" type="search" name="search" value="' + esc(f.search) + '" placeholder="Search temp no., perm no., or bundle ref">'
            + '<select class="cf-select" name="original_court_id">' + courtsOptionsHtml + '</select>'
            + '<select class="cf-select" name="current_court_id">' + courtsOptionsHtml + '</select>'
            + '<input class="cf-input" style="flex:0 1 150px;" type="date" name="date_from" value="' + esc(f.date_from) + '" aria-label="From date">'
            + '<input class="cf-input" style="flex:0 1 150px;" type="date" name="date_to" value="' + esc(f.date_to) + '" aria-label="To date">'
            + '<button class="cf-btn cf-btn-sm cf-btn-primary" type="submit">Apply</button>'
            + '<button class="cf-btn cf-btn-sm" type="button" data-reset-tab="registered">Reset</button>'
            + buildExportMenu('registered_cases', f)
            + '</form>';
        var items = data.items || [];
        if (items.length === 0) {
            html += '<div class="cf-tab-empty">No registered cases match the current filters.</div>';
        } else {
            html += '<div class="cf-table-wrap"><table class="cf-table"><thead><tr>'
                + '<th>Case &amp; Bundle</th><th>Filing Date</th><th>Original Court</th><th>Current Court &amp; Location</th><th>Status</th><th>Action</th>'
                + '</tr></thead><tbody>';
            var cards = '<div class="cf-card-list">';
            items.forEach(function (r) {
                var perm = r.permanent_case_number || 'Not Assigned';
                html += '<tr>'
                    + '<td><strong class="mono">' + esc(r.temporary_case_number) + '</strong><div class="cf-sub-txt mono">' + esc(perm) + ' · ' + esc(r.bundle_reference_number) + '</div></td>'
                    + '<td>' + esc(r.filing_date) + '<div class="cf-sub-txt">' + esc(r.registered_by) + '</div></td>'
                    + '<td>' + esc(r.original_court_name) + '</td>'
                    + '<td>' + esc(r.current_court_name) + '<div class="cf-sub-txt">' + esc(r.current_location) + '</div></td>'
                    + '<td>' + statusPill(r.movement_status) + '</td>'
                    + '<td><button type="button" class="cf-act-btn" data-open-bundle="' + esc(r.bundle_id) + '">View Details</button></td></tr>';
                cards += '<article class="cf-mcard"><div class="cf-mcard-top"><div><h3 class="cf-mcard-title mono">' + esc(r.temporary_case_number) + '</h3><div class="cf-sub-txt mono">' + esc(perm) + '</div></div>' + statusPill(r.movement_status) + '</div>'
                    + '<div class="cf-mcard-meta"><div><span>Bundle:</span> ' + esc(r.bundle_reference_number) + '</div><div><span>Dest:</span> ' + esc(r.original_court_name) + '</div><div><span>Current:</span> ' + esc(r.current_court_name) + ' (' + esc(r.current_location) + ')</div></div>'
                    + '<div class="cf-mcard-actions"><button type="button" class="cf-act-btn" data-open-bundle="' + esc(r.bundle_id) + '">View Details</button></div></article>';
            });
            html += '</tbody></table></div>' + cards + '</div>' + renderPager(data, 'registered');
        }
        tabBody.innerHTML = html;
        var oc = tabBody.querySelector('select[name="original_court_id"]'); if (oc) { oc.value = f.original_court_id; }
        var cc = tabBody.querySelector('select[name="current_court_id"]'); if (cc) { cc.value = f.current_court_id; }
    }

    function renderCustody(data) {
        var f = state.custody;
        var html = '<form class="cf-toolbar" data-filter-tab="custody">'
            + '<input class="cf-input" type="search" name="search" value="' + esc(f.search) + '" placeholder="Search case no. or bundle ref">'
            + '<select class="cf-select" name="court_id">' + courtsOptionsHtml + '</select>'
            + '<select class="cf-select" name="table_id">' + tablesOptionsHtml + '</select>'
            + '<button class="cf-btn cf-btn-sm cf-btn-primary" type="submit">Apply</button>'
            + '<button class="cf-btn cf-btn-sm" type="button" data-reset-tab="custody">Reset</button>'
            + buildExportMenu('custody', f)
            + '</form>';
        var items = data.items || [];
        if (items.length === 0) {
            html += '<div class="cf-tab-empty">No physical bundles are currently held in Common Filing custody.</div>';
        } else {
            html += '<div class="cf-table-wrap"><table class="cf-table"><thead><tr>'
                + '<th>Case &amp; Bundle</th><th>Destination Court</th><th>Work Table</th><th>Registered Date</th><th>Docs</th><th>Status</th><th>Action</th>'
                + '</tr></thead><tbody>';
            var cards = '<div class="cf-card-list">';
            items.forEach(function (r) {
                var perm = r.permanent_case_number || 'Not Assigned';
                html += '<tr>'
                    + '<td><strong class="mono">' + esc(r.temporary_case_number) + '</strong><div class="cf-sub-txt mono">' + esc(perm) + ' · ' + esc(r.bundle_reference_number) + '</div></td>'
                    + '<td>' + esc(r.destination_court_name) + '</td>'
                    + '<td>' + esc(r.current_table_name) + '</td>'
                    + '<td>' + esc(r.registration_date) + '</td>'
                    + '<td>' + esc(r.document_count) + '</td>'
                    + '<td>' + statusPill(r.movement_status) + '</td>'
                    + '<td><button type="button" class="cf-act-btn" data-open-bundle="' + esc(r.bundle_id) + '">View Details</button></td></tr>';
                cards += '<article class="cf-mcard"><div class="cf-mcard-top"><div><h3 class="cf-mcard-title mono">' + esc(r.temporary_case_number) + '</h3><div class="cf-sub-txt mono">' + esc(r.bundle_reference_number) + '</div></div>' + statusPill(r.movement_status) + '</div>'
                    + '<div class="cf-mcard-meta"><div><span>Court:</span> ' + esc(r.destination_court_name) + '</div><div><span>Table:</span> ' + esc(r.current_table_name) + ' · <span>Docs:</span> ' + esc(r.document_count) + '</div></div>'
                    + '<div class="cf-mcard-actions"><button type="button" class="cf-act-btn" data-open-bundle="' + esc(r.bundle_id) + '">View Details</button></div></article>';
            });
            html += '</tbody></table></div>' + cards + '</div>' + renderPager(data, 'custody');
        }
        tabBody.innerHTML = html;
        var cs = tabBody.querySelector('select[name="court_id"]'); if (cs) { cs.value = f.court_id; }
        var ts = tabBody.querySelector('select[name="table_id"]'); if (ts) { ts.value = f.table_id; }
    }

    function renderDispatches(data) {
        var f = state.dispatches;
        var html = '<form class="cf-toolbar" data-filter-tab="dispatches">'
            + '<select class="cf-select" name="view">'
            +   '<option value="all">All Dispatches</option>'
            +   '<option value="in_transit">In Transit</option>'
            +   '<option value="received">Received</option>'
            +   '<option value="external">External Dispatches</option>'
            +   '<option value="initial_sealing">Initial Sealing Receipts</option>'
            + '</select>'
            + '<input class="cf-input" type="search" name="search" value="' + esc(f.search) + '" placeholder="Search case no. or bundle ref">'
            + '<select class="cf-select" name="dest_court_id">' + courtsOptionsHtml + '</select>'
            + '<input class="cf-input" style="flex:0 1 150px;" type="date" name="date_from" value="' + esc(f.date_from) + '" aria-label="From date">'
            + '<input class="cf-input" style="flex:0 1 150px;" type="date" name="date_to" value="' + esc(f.date_to) + '" aria-label="To date">'
            + '<button class="cf-btn cf-btn-sm cf-btn-primary" type="submit">Apply</button>'
            + '<button class="cf-btn cf-btn-sm" type="button" data-reset-tab="dispatches">Reset</button>'
            + buildExportMenu('dispatches', f)
            + '</form>';
        var items = data.items || [];
        if (items.length === 0) {
            html += '<div class="cf-tab-empty">No dispatch records match the selected view and filters.</div>';
        } else {
            html += '<div class="cf-table-wrap"><table class="cf-table"><thead><tr>'
                + '<th>Case &amp; Bundle</th><th>Source Table</th><th>Destination</th><th>Dispatched</th><th>Received</th><th>Status</th><th>Action</th>'
                + '</tr></thead><tbody>';
            var cards = '<div class="cf-card-list">';
            items.forEach(function (r) {
                html += '<tr>'
                    + '<td><strong class="mono">' + esc(r.temporary_case_number) + '</strong><div class="cf-sub-txt mono">' + esc(r.bundle_reference_number) + '</div></td>'
                    + '<td>' + esc(r.source_table_name) + '</td>'
                    + '<td>' + esc(r.destination_court) + '<div class="cf-sub-txt">' + esc(r.destination_section) + '</div></td>'
                    + '<td>' + esc(r.dispatched_by) + '<div class="cf-sub-txt mono">' + esc(r.dispatched_at_ist) + '</div></td>'
                    + '<td>' + esc(r.received_by) + '<div class="cf-sub-txt mono">' + esc(r.received_at_ist) + '</div></td>'
                    + '<td>' + statusPill(r.movement_status) + '</td>'
                    + '<td><button type="button" class="cf-act-btn" data-open-bundle="' + esc(r.bundle_id) + '">View Details</button></td></tr>';
                cards += '<article class="cf-mcard"><div class="cf-mcard-top"><div><h3 class="cf-mcard-title mono">' + esc(r.temporary_case_number) + '</h3><div class="cf-sub-txt">' + esc(r.destination_court) + ' → ' + esc(r.destination_section) + '</div></div>' + statusPill(r.movement_status) + '</div>'
                    + '<div class="cf-mcard-meta"><div><span>Dispatched:</span> ' + esc(r.dispatched_by) + ' · ' + esc(r.dispatched_at_ist) + '</div><div><span>Received:</span> ' + esc(r.received_by) + ' · ' + esc(r.received_at_ist) + '</div></div>'
                    + '<div class="cf-mcard-actions"><button type="button" class="cf-act-btn" data-open-bundle="' + esc(r.bundle_id) + '">View Details</button></div></article>';
            });
            html += '</tbody></table></div>' + cards + '</div>' + renderPager(data, 'dispatches');
        }
        tabBody.innerHTML = html;
        var vs = tabBody.querySelector('select[name="view"]'); if (vs) { vs.value = f.view; }
        var dc = tabBody.querySelector('select[name="dest_court_id"]'); if (dc) { dc.value = f.dest_court_id; }
    }

    // Main tab & stat card clicks
    document.querySelectorAll('.cf-tab').forEach(function (btn) {
        btn.addEventListener('click', function () { setActiveTab(btn.getAttribute('data-tab')); });
    });
    document.querySelectorAll('.cf-stat').forEach(function (card) {
        card.addEventListener('click', function () {
            setActiveTab(card.getAttribute('data-stat-tab'), card.getAttribute('data-dispatch-view') || '');
            var panel = document.querySelector('.cf-panel');
            if (panel) { panel.scrollIntoView({ behavior: 'smooth', block: 'start' }); }
        });
    });

    // Delegated events inside tab body
    if (tabBody) {
        tabBody.addEventListener('submit', function (ev) {
            var form = ev.target.closest('form[data-filter-tab]');
            if (!form) { return; }
            ev.preventDefault();
            var key = form.getAttribute('data-filter-tab');
            var fd = new FormData(form);
            fd.forEach(function (val, k) {
                if (state[key] && k in state[key]) { state[key][k] = String(val).trim(); }
            });
            state[key].page = 1;
            loadCurrentTab();
        });
        tabBody.addEventListener('click', function (ev) {
            var resetBtn = ev.target.closest('[data-reset-tab]');
            if (resetBtn) {
                var rkey = resetBtn.getAttribute('data-reset-tab');
                Object.keys(state[rkey]).forEach(function (k) {
                    state[rkey][k] = k === 'page' ? 1 : (k === 'view' ? 'all' : '');
                });
                loadCurrentTab();
                return;
            }
            var pgBtn = ev.target.closest('[data-page-tab]');
            if (pgBtn) {
                var pkey = pgBtn.getAttribute('data-page-tab');
                state[pkey].page = parseInt(pgBtn.getAttribute('data-page'), 10) || 1;
                loadCurrentTab();
                return;
            }
            var expToggle = ev.target.closest('.cf-export-toggle');
            if (expToggle) {
                var menu = expToggle.parentElement.querySelector('.cf-export-menu');
                if (menu) {
                    var wasHidden = menu.hidden;
                    menu.hidden = !wasHidden;
                    expToggle.setAttribute('aria-expanded', wasHidden ? 'true' : 'false');
                }
                return;
            }
            var revBtn = ev.target.closest('[data-revoke-id]');
            if (revBtn) {
                openConfirmDialog({
                    title: 'Revoke Common Filing Assignment?',
                    body: 'Revoke access for <strong>' + esc(revBtn.getAttribute('data-revoke-name')) + '</strong>?',
                    action: 'revoke_cf_assignment',
                    assignmentId: revBtn.getAttribute('data-revoke-id'),
                    btnText: 'Revoke Assignment',
                    danger: true
                });
                return;
            }
            var togBtn = ev.target.closest('[data-toggle-table]');
            if (togBtn) {
                var act = togBtn.getAttribute('data-target') === '1';
                openConfirmDialog({
                    title: act ? 'Activate Work Table?' : 'Deactivate Work Table?',
                    body: '<strong>' + esc(togBtn.getAttribute('data-tname')) + '</strong> (Common Filing Section)',
                    action: 'toggle_cf_table',
                    tableId: togBtn.getAttribute('data-toggle-table'),
                    targetStatus: togBtn.getAttribute('data-target'),
                    btnText: act ? 'Activate' : 'Deactivate',
                    danger: !act
                });
                return;
            }
            var editBtn = ev.target.closest('[data-edit-table]');
            if (editBtn) {
                openEditTableDrawer(editBtn.getAttribute('data-edit-table'), editBtn.getAttribute('data-tname'), editBtn.getAttribute('data-tcode'));
                return;
            }
            var tblDetBtn = ev.target.closest('[data-open-table]');
            if (tblDetBtn) {
                openTableDetail(tblDetBtn.getAttribute('data-open-table'));
                return;
            }
            var bndBtn = ev.target.closest('[data-open-bundle]');
            if (bndBtn) {
                openBundleDetail(bndBtn.getAttribute('data-open-bundle'), '');
            }
        });
    }

    // Close export menu on outside click
    document.addEventListener('click', function (ev) {
        if (!ev.target.closest('.cf-export-wrap')) {
            document.querySelectorAll('.cf-export-menu').forEach(function (m) { m.hidden = true; });
        }
    });

    // ------------------------------------------------------------------
    // Drawers: Add/Edit CF Work Table, Assign Staff, Read-Only Details
    // ------------------------------------------------------------------
    var tableBackdrop = document.getElementById('cf-table-backdrop');
    var tableTitle = document.getElementById('cf-table-drawer-title');
    var tableAction = document.getElementById('cf-table-action');
    var tableIdInput = document.getElementById('cf-table-id');
    var tableNameInput = document.getElementById('cf-input-table-name');
    var tableCodeInput = document.getElementById('cf-input-table-code');
    var regenCodeBtn = document.getElementById('cf-regen-table-code');
    var tableSubmitBtn = document.getElementById('cf-table-submit');

    function fetchCfSuggestion() {
        fetch(apiUrl + '?action=suggest_table', { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (json) {
                if (json && json.ok && json.data) {
                    if (tableNameInput) { tableNameInput.value = json.data.table_name || ''; }
                    if (tableCodeInput) { tableCodeInput.value = json.data.table_code || ''; }
                }
            }).catch(function () {});
    }

    function openAddTableDrawer() {
        if (!tableBackdrop) { return; }
        tableTitle.textContent = 'Add Filing Work Table';
        tableAction.value = 'create_cf_table';
        tableIdInput.value = '';
        tableNameInput.value = '';
        tableCodeInput.value = '';
        regenCodeBtn.hidden = false;
        tableSubmitBtn.textContent = 'Create Work Table';
        tableBackdrop.hidden = false;
        lockBody(true);
        fetchCfSuggestion();
    }
    function openEditTableDrawer(id, name, code) {
        if (!tableBackdrop) { return; }
        tableTitle.textContent = 'Edit Filing Work Table';
        tableAction.value = 'update_cf_table';
        tableIdInput.value = String(id || '');
        tableNameInput.value = name || '';
        tableCodeInput.value = code || '';
        regenCodeBtn.hidden = true;
        tableSubmitBtn.textContent = 'Save Changes';
        tableBackdrop.hidden = false;
        lockBody(true);
    }
    if (regenCodeBtn) { regenCodeBtn.addEventListener('click', fetchCfSuggestion); }
    var openAddBtn = document.getElementById('cf-open-add-table');
    if (openAddBtn) { openAddBtn.addEventListener('click', openAddTableDrawer); }
    ['cf-table-close', 'cf-table-cancel'].forEach(function (id) {
        var el = document.getElementById(id);
        if (el) { el.addEventListener('click', function () { tableBackdrop.hidden = true; if (!anyOpen()) { lockBody(false); } }); }
    });

    // Assign Staff Drawer + live filter on unassigned dropdown
    var assignBackdrop = document.getElementById('cf-assign-backdrop');
    var userSearch = document.getElementById('cf-user-search');
    var userSelect = document.getElementById('cf-select-user');
    var origUserOptions = userSelect ? Array.prototype.slice.call(userSelect.options) : [];

    function openAssignDrawer() {
        if (!assignBackdrop) { return; }
        assignBackdrop.hidden = false;
        lockBody(true);
        if (userSearch) { userSearch.focus(); }
    }
    if (userSearch && userSelect) {
        userSearch.addEventListener('input', function () {
            var q = userSearch.value.trim().toLowerCase();
            userSelect.innerHTML = '';
            origUserOptions.forEach(function (opt, idx) {
                if (idx === 0 || q === '' || opt.textContent.toLowerCase().indexOf(q) !== -1) {
                    userSelect.appendChild(opt.cloneNode(true));
                }
            });
        });
    }
    var openAssignBtn = document.getElementById('cf-open-assign-staff');
    if (openAssignBtn) { openAssignBtn.addEventListener('click', openAssignDrawer); }
    ['cf-assign-close', 'cf-assign-cancel'].forEach(function (id) {
        var el = document.getElementById(id);
        if (el) { el.addEventListener('click', function () { assignBackdrop.hidden = true; if (!anyOpen()) { lockBody(false); } }); }
    });

    // Read-Only Details Drawer
    var detailBackdrop = document.getElementById('cf-detail-backdrop');
    var detailTitle = document.getElementById('cf-detail-title');
    var detailSub = document.getElementById('cf-detail-sub');
    var detailBody = document.getElementById('cf-detail-body');
    var detailBack = document.getElementById('cf-detail-back');
    var detailBackLabel = document.getElementById('cf-detail-back-label');
    var lastTableId = null;

    function openTableDetail(tableId) {
        lastTableId = tableId;
        detailBack.hidden = true;
        detailTitle.textContent = 'Common Filing Work Table Details';
        detailSub.textContent = 'District-level scope';
        detailBody.innerHTML = '<div class="cf-loading">Loading details...</div>';
        detailBackdrop.hidden = false;
        lockBody(true);
        fetch(apiUrl + '?action=table_detail&table_id=' + encodeURIComponent(tableId), { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (json) {
                if (!json || !json.ok || !json.data) {
                    detailBody.innerHTML = '<div class="cf-alert cf-alert-err">Unable to load work table details.</div>';
                    return;
                }
                var t = json.data.table;
                var st = json.data.stats;
                var html = '<div class="cf-kv-grid">'
                    + kv('Table Name', t.table_name)
                    + kv('Table Code', t.table_code)
                    + kv('Section', t.section_name)
                    + kv('Scope', 'District-Level')
                    + kv('Status', t.is_active ? 'Active' : 'Inactive')
                    + kv('Assigned Staff', String(st.assigned_staff))
                    + kv('Physical Bundles', String(st.bundle_count))
                    + kv('Separate Documents', String(st.separate_documents))
                    + '</div>';
                var staffRows = json.data.staff || [];
                html += '<h3 style="margin:6px 0 0;font-size:14px;color:#10213D;">Assigned Staff (' + esc(staffRows.length) + ')</h3>';
                if (staffRows.length === 0) {
                    html += '<div class="cf-tab-empty">No staff assigned to this work table.</div>';
                } else {
                    html += '<div class="cf-timeline">';
                    staffRows.forEach(function (sr) {
                        html += '<div class="cf-tl-item"><div class="cf-tl-route">' + esc(sr.full_name) + ' (' + esc(sr.employee_code) + ')</div><div class="cf-tl-meta">' + esc(sr.username) + ' · ' + esc(sr.role_name) + ' · ' + esc(sr.assigned_at_ist) + '</div></div>';
                    });
                    html += '</div>';
                }
                detailBody.innerHTML = html;
            }).catch(function () {
                detailBody.innerHTML = '<div class="cf-alert cf-alert-err">Unable to load details right now.</div>';
            });
    }

    function openBundleDetail(bundleId, backToTableId) {
        if (backToTableId) {
            detailBack.hidden = false;
            detailBackLabel.textContent = 'Back to Work Table Details';
            detailBack.onclick = function () { openTableDetail(backToTableId); };
        } else {
            detailBack.hidden = true;
        }
        detailTitle.textContent = 'Bundle & Movement Details';
        detailSub.textContent = 'Read-only monitoring view';
        detailBody.innerHTML = '<div class="cf-loading">Loading bundle timeline...</div>';
        detailBackdrop.hidden = false;
        lockBody(true);
        fetch(apiUrl + '?action=bundle_detail&bundle_id=' + encodeURIComponent(bundleId), { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (json) {
                if (!json || !json.ok || !json.data) {
                    detailBody.innerHTML = '<div class="cf-alert cf-alert-err">Unable to load bundle details.</div>';
                    return;
                }
                var bd = json.data.bundle || {};
                var tl = json.data.timeline || [];
                var html = '<div class="cf-kv-grid">'
                    + kv('Temporary Case No.', bd.temporary_case_number)
                    + kv('Permanent Case No.', bd.permanent_case_number || 'Not Assigned')
                    + kv('Bundle Reference', bd.bundle_reference_number)
                    + kv('Movement Status', bd.current_movement_status)
                    + kv('Current Court', bd.current_court_name)
                    + kv('Current Section / Table', (bd.current_section_name || '—') + ' / ' + (bd.current_table_name || 'Section-Wide'))
                    + '</div><h3 style="margin:6px 0 0;font-size:14px;color:#10213D;">Movement History (' + esc(tl.length) + ')</h3>';
                if (tl.length === 0) {
                    html += '<div class="cf-tab-empty">No movement records yet.</div>';
                } else {
                    html += '<div class="cf-timeline">';
                    tl.forEach(function (ev) {
                        html += '<div class="cf-tl-item"><div class="cf-tl-route">' + esc(ev.from_label || ev.source_label || 'Origin') + ' &rarr; ' + esc(ev.to_label || ev.destination_label || 'Destination') + '</div>'
                            + '<div class="cf-tl-meta">' + esc(ev.movement_status || ev.status || '') + ' · ' + esc(ev.event_time_ist || ev.dispatched_at_ist || '') + '</div></div>';
                    });
                    html += '</div>';
                }
                detailBody.innerHTML = html;
            }).catch(function () {
                detailBody.innerHTML = '<div class="cf-alert cf-alert-err">Unable to load bundle details right now.</div>';
            });
    }

    function kv(k, v) {
        return '<div class="cf-kv"><div class="cf-kv-k">' + esc(k) + '</div><div class="cf-kv-v">' + esc(v || '—') + '</div></div>';
    }
    ['cf-detail-close', 'cf-detail-close-btn'].forEach(function (id) {
        var el = document.getElementById(id);
        if (el) { el.addEventListener('click', function () { detailBackdrop.hidden = true; if (!anyOpen()) { lockBody(false); } }); }
    });

    // Confirmation Dialog
    var confirmBackdrop = document.getElementById('cf-confirm-backdrop');
    function openConfirmDialog(cfg) {
        document.getElementById('cf-confirm-title').textContent = cfg.title;
        document.getElementById('cf-confirm-body').innerHTML = cfg.body;
        document.getElementById('cf-confirm-action').value = cfg.action;
        document.getElementById('cf-confirm-table-id').value = cfg.tableId || '';
        document.getElementById('cf-confirm-target-status').value = cfg.targetStatus || '';
        document.getElementById('cf-confirm-assignment-id').value = cfg.assignmentId || '';
        var sub = document.getElementById('cf-confirm-submit');
        sub.textContent = cfg.btnText;
        sub.className = 'cf-btn ' + (cfg.danger ? 'cf-btn-danger' : 'cf-btn-primary');
        confirmBackdrop.hidden = false;
        lockBody(true);
    }
    var confirmCancel = document.getElementById('cf-confirm-cancel');
    if (confirmCancel) { confirmCancel.addEventListener('click', function () { confirmBackdrop.hidden = true; if (!anyOpen()) { lockBody(false); } }); }

    // Escape closes topmost open overlay
    document.addEventListener('keydown', function (ev) {
        if (ev.key !== 'Escape') { return; }
        if (confirmBackdrop && !confirmBackdrop.hidden) { confirmBackdrop.hidden = true; }
        else if (tableBackdrop && !tableBackdrop.hidden) { tableBackdrop.hidden = true; }
        else if (assignBackdrop && !assignBackdrop.hidden) { assignBackdrop.hidden = true; }
        else if (detailBackdrop && !detailBackdrop.hidden) { detailBackdrop.hidden = true; }
        if (!anyOpen()) { lockBody(false); }
    });

    // Reopen drawer after validation error
    var reopen = app.getAttribute('data-reopen-drawer') || '';
    if (reopen === 'add_table' || reopen === 'edit_table') {
        if (tableBackdrop) { tableBackdrop.hidden = false; lockBody(true); }
    } else if (reopen === 'assign_staff') {
        if (assignBackdrop) { assignBackdrop.hidden = false; lockBody(true); }
    }

    // Boot default tab
    setActiveTab(state.tab);
})();

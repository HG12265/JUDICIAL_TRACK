/**
 * JUDICIAL TRACK — Super Admin Incoming Files Monitoring (UI Phase 12)
 * Strictly CSP script-src 'self' compliant, strictly read-only.
 */
(function () {
    'use strict';

    var app = document.getElementById('inc-app');
    if (!app) { return; }

    var apiUrl = app.getAttribute('data-api-url') || '/admin/api/incoming.php';
    var exportUrl = app.getAttribute('data-export-url') || '/admin/reports/incoming_export.php';
    var allSections = [];
    var allTables = [];
    try { allSections = JSON.parse(app.getAttribute('data-sections-json') || '[]') || []; } catch (e) {}
    try { allTables = JSON.parse(app.getAttribute('data-tables-json') || '[]') || []; } catch (e) {}

    function esc(v) {
        return String(v == null ? '' : v)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }

    var state = {
        item_type: '',
        search: '',
        src_court_id: '',
        dest_court_id: '',
        dest_section_id: '',
        dest_table_id: '',
        date_from: '',
        date_to: '',
        duration: '',
        sort: 'oldest',
        page: 1,
        page_size: 10
    };
    var listSeq = 0;

    function buildQuery(extra) {
        var p = [];
        var merged = Object.assign({}, state, extra || {});
        Object.keys(merged).forEach(function (k) {
            if (merged[k] !== '' && merged[k] != null) {
                p.push(encodeURIComponent(k) + '=' + encodeURIComponent(merged[k]));
            }
        });
        return p.join('&');
    }

    function syncExportLinks() {
        var q = buildQuery({ page: '', page_size: '' });
        var x = document.getElementById('inc-export-xlsx');
        var f = document.getElementById('inc-export-pdf');
        if (x) { x.href = exportUrl + '?format=xlsx' + (q ? '&' + q : ''); }
        if (f) { f.href = exportUrl + '?format=pdf' + (q ? '&' + q : ''); }
    }

    function loadList() {
        var body = document.getElementById('inc-list-body');
        if (!body) { return; }
        syncExportLinks();
        var mySeq = ++listSeq;
        body.innerHTML = '<div class="inc-empty-sm">Loading pending incoming files...</div>';
        fetch(apiUrl + '?action=list&' + buildQuery(), { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (json) {
                if (mySeq !== listSeq) { return; }
                if (!json || !json.ok || !json.data) {
                    body.innerHTML = '<div class="inc-empty-sm">Unable to load incoming files.</div>';
                    return;
                }
                if (json.data.updated_at) {
                    document.getElementById('inc-updated-at').textContent = 'Updated: ' + json.data.updated_at;
                }
                renderList(json.data);
            }).catch(function () {
                if (mySeq !== listSeq) { return; }
                body.innerHTML = '<div class="inc-empty-sm">Network error loading incoming files.</div>';
            });
    }

    function renderList(data) {
        var body = document.getElementById('inc-list-body');
        var items = data.items || [];
        var hasFilter = !!(state.search || state.src_court_id || state.dest_court_id || state.dest_section_id || state.dest_table_id || state.date_from || state.date_to || state.duration || state.item_type);
        if (items.length === 0) {
            body.innerHTML = '<div class="inc-empty">'
                + '<span class="inc-empty-ico" aria-hidden="true"><svg viewBox="0 0 24 24" width="24" height="24" fill="none"><circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="1.8"/><path d="M8.5 12.5L10.8 14.8L15.8 9.6" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></span>'
                + '<h3 class="inc-empty-title">' + (hasFilter ? 'No matching incoming files' : 'No incoming files pending receipt') + '</h3>'
                + '<p class="inc-empty-sub">' + (hasFilter ? 'Try adjusting or clearing your filters.' : 'All incoming bundles and documents have been acknowledged, or no incoming dispatches are available.') + '</p>'
                + (hasFilter ? '<button type="button" class="inc-btn" id="inc-empty-clear">Clear Filters</button>' : '')
                + '</div>';
            var clr = document.getElementById('inc-empty-clear');
            if (clr) { clr.addEventListener('click', resetAll); }
            return;
        }
        var tbl = '<div class="inc-table-wrap"><table class="inc-table"><thead><tr>'
            + '<th>Case Information</th><th>Item Details</th><th>Dispatched From</th><th>Destination</th><th>Dispatched At</th><th>Pending Duration</th><th>Status</th><th class="actions-col">Action</th>'
            + '</tr></thead><tbody>';
        var cards = '<div class="inc-card-list">';
        items.forEach(function (r) {
            var caseMain = r.permanent_case_number || r.temporary_case_number;
            var caseSub = r.permanent_case_number ? r.temporary_case_number : 'Not Assigned';
            var durCls = r.duration_level === 'danger' ? 'inc-pill-danger' : (r.duration_level === 'warn' ? 'inc-pill-warn' : 'inc-pill-ok');
            tbl += '<tr>'
                + '<td><strong class="mono">' + esc(caseMain) + '</strong><div class="inc-sub mono">' + esc(caseSub) + '</div></td>'
                + '<td><strong>' + esc(r.item_type_label) + '</strong><div class="inc-sub mono">' + esc(r.document_title || r.bundle_reference_number) + '</div></td>'
                + '<td>' + esc(r.source_label) + '</td>'
                + '<td>' + esc(r.dest_label) + '</td>'
                + '<td class="mono">' + esc(r.dispatched_at_ist) + '</td>'
                + '<td><span class="inc-pill ' + durCls + '">' + esc(r.duration_label) + '</span></td>'
                + '<td><span class="inc-pill inc-pill-transit">' + esc(r.status_label) + '</span></td>'
                + '<td class="actions-col"><button type="button" class="inc-act-btn" data-open-mov="' + esc(r.movement_id) + '">View Details</button></td></tr>';
            cards += '<article class="inc-mcard"><div class="inc-mcard-top"><div><strong class="mono">' + esc(caseMain) + '</strong><div class="inc-sub">' + esc(r.item_type_label) + ' · ' + esc(r.bundle_reference_number) + '</div></div><span class="inc-pill ' + durCls + '">' + esc(r.duration_label) + '</span></div>'
                + '<div class="inc-mcard-meta"><div><span>From:</span> ' + esc(r.source_label) + '</div><div><span>To:</span> ' + esc(r.dest_label) + '</div><div><span>Sent:</span> ' + esc(r.dispatched_at_ist) + '</div></div>'
                + '<button type="button" class="inc-act-btn" data-open-mov="' + esc(r.movement_id) + '">View Details</button></article>';
        });
        tbl += '</tbody></table></div>' + cards + '</div>'
            + '<div class="inc-pagination"><span>Showing ' + esc(items.length) + ' of ' + esc(data.total) + '</span>'
            + '<div class="inc-page-nav">'
            + (data.page > 1 ? '<button type="button" class="inc-act-btn" data-page="' + esc(data.page - 1) + '">&laquo; Prev</button>' : '')
            + '<span>Page ' + esc(data.page) + ' / ' + esc(data.total_pages) + '</span>'
            + (data.page < data.total_pages ? '<button type="button" class="inc-act-btn" data-page="' + esc(data.page + 1) + '">Next &raquo;</button>' : '')
            + '</div></div>';
        body.innerHTML = tbl;
    }

    function refreshStats() {
        fetch(apiUrl + '?action=snapshot', { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (json) {
                if (!json || !json.ok || !json.data) { return; }
                var st = json.data.stats;
                document.getElementById('inc-stat-total').textContent = st.total_pending;
                document.getElementById('inc-stat-bundles').textContent = st.case_bundles;
                document.getElementById('inc-stat-docs').textContent = st.individual_documents;
                document.getElementById('inc-stat-24').textContent = st.over_24h;
                document.getElementById('inc-stat-48').textContent = st.over_48h;
                document.getElementById('inc-cnt-all').textContent = st.total_pending;
                document.getElementById('inc-cnt-bundles').textContent = st.case_bundles;
                document.getElementById('inc-cnt-docs').textContent = st.individual_documents;
            }).catch(function () {});
    }

    function resetAll() {
        state.item_type = ''; state.search = ''; state.src_court_id = ''; state.dest_court_id = '';
        state.dest_section_id = ''; state.dest_table_id = ''; state.date_from = ''; state.date_to = '';
        state.duration = ''; state.sort = 'oldest'; state.page = 1;
        document.getElementById('inc-search').value = '';
        document.getElementById('inc-src-court').value = '';
        document.getElementById('inc-dest-court').value = '';
        document.getElementById('inc-dest-sec').innerHTML = '<option value="">All Destination Sections</option>';
        document.getElementById('inc-dest-sec').disabled = true;
        document.getElementById('inc-dest-tbl').innerHTML = '<option value="">All Work Tables</option>';
        document.getElementById('inc-dest-tbl').disabled = true;
        document.getElementById('inc-date-from').value = '';
        document.getElementById('inc-date-to').value = '';
        document.getElementById('inc-duration').value = '';
        document.getElementById('inc-sort').value = 'oldest';
        document.querySelectorAll('.inc-tab').forEach(function (t) { t.classList.toggle('is-active', t.getAttribute('data-itype') === ''); });
        document.querySelectorAll('.inc-stat').forEach(function (c) { c.classList.toggle('is-selected', c.getAttribute('data-card-filter') === 'all'); });
        loadList();
    }

    // Collapsible court-wise overview
    var bkToggle = document.getElementById('inc-bk-toggle');
    var bkBody = document.getElementById('inc-bk-body');
    var bkChev = document.getElementById('inc-bk-chev');
    if (bkToggle && bkBody) {
        bkToggle.addEventListener('click', function () {
            var show = bkBody.hidden;
            bkBody.hidden = !show;
            bkToggle.setAttribute('aria-expanded', show ? 'true' : 'false');
            bkChev.innerHTML = show ? '&#9650;' : '&#9660;';
        });
    }

    // Export dropdown
    var expToggle = document.getElementById('inc-export-toggle');
    var expMenu = document.getElementById('inc-export-menu');
    if (expToggle && expMenu) {
        expToggle.addEventListener('click', function () {
            var open = expMenu.hidden;
            expMenu.hidden = !open;
            expToggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        });
        document.addEventListener('click', function (ev) {
            if (!ev.target.closest('.inc-export-wrap')) { expMenu.hidden = true; }
        });
    }

    // Dependent destination dropdowns
    var destCourt = document.getElementById('inc-dest-court');
    var destSec = document.getElementById('inc-dest-sec');
    var destTbl = document.getElementById('inc-dest-tbl');
    function populateDestSections(val, selSec) {
        destTbl.innerHTML = '<option value="">All Work Tables</option>'; destTbl.disabled = true;
        if (!val) { destSec.innerHTML = '<option value="">All Destination Sections</option>'; destSec.disabled = true; return; }
        var secs = val === 'COMMON_FILING'
            ? allSections.filter(function (s) { return s.scope_level === 'DISTRICT'; })
            : allSections.filter(function (s) { return String(s.court_id) === String(val); });
        var html = '<option value="">All Destination Sections</option>';
        secs.forEach(function (s) { html += '<option value="' + esc(s.section_id) + '">' + esc(s.section_name) + '</option>'; });
        destSec.innerHTML = html;
        destSec.disabled = secs.length === 0;
        if (selSec) { destSec.value = String(selSec); }
    }
    if (destCourt) { destCourt.addEventListener('change', function () { populateDestSections(destCourt.value, ''); }); }
    if (destSec) {
        destSec.addEventListener('change', function () {
            var sid = parseInt(destSec.value || '0', 10) || 0;
            var tbls = allTables.filter(function (t) { return t.section_id === sid; });
            var html = '<option value="">All Work Tables</option>';
            tbls.forEach(function (t) { html += '<option value="' + esc(t.table_id) + '">' + esc(t.table_name) + '</option>'; });
            destTbl.innerHTML = html; destTbl.disabled = tbls.length === 0;
        });
    }

    // Toolbar & cards & tabs
    document.getElementById('inc-more-btn').addEventListener('click', function () {
        var extra = document.getElementById('inc-extra-filters');
        var open = extra.classList.toggle('is-open');
        this.setAttribute('aria-expanded', open ? 'true' : 'false');
    });
    document.getElementById('inc-refresh-btn').addEventListener('click', function () { refreshStats(); loadList(); });
    document.getElementById('inc-reset-btn').addEventListener('click', resetAll);
    document.getElementById('inc-filter-form').addEventListener('submit', function (ev) {
        ev.preventDefault();
        state.search = document.getElementById('inc-search').value.trim();
        state.src_court_id = document.getElementById('inc-src-court').value;
        state.dest_court_id = destCourt.value;
        state.dest_section_id = destSec.value;
        state.dest_table_id = destTbl.value;
        state.date_from = document.getElementById('inc-date-from').value;
        state.date_to = document.getElementById('inc-date-to').value;
        state.duration = document.getElementById('inc-duration').value;
        state.sort = document.getElementById('inc-sort').value;
        state.page = 1;
        loadList();
    });

    app.addEventListener('click', function (ev) {
        var card = ev.target.closest('[data-card-filter]');
        if (card) {
            var f = card.getAttribute('data-card-filter');
            document.querySelectorAll('.inc-stat').forEach(function (c) { c.classList.toggle('is-selected', c === card); });
            state.item_type = f === 'bundle' ? 'CASE_BUNDLE' : (f === 'doc' ? 'DOCUMENT' : '');
            state.duration = f === 'over_24' ? 'over_24' : (f === 'over_48' ? 'over_48' : '');
            document.getElementById('inc-duration').value = state.duration;
            document.querySelectorAll('.inc-tab').forEach(function (t) { t.classList.toggle('is-active', t.getAttribute('data-itype') === state.item_type); });
            state.page = 1; loadList(); return;
        }
        var tab = ev.target.closest('[data-itype]');
        if (tab) {
            state.item_type = tab.getAttribute('data-itype');
            document.querySelectorAll('.inc-tab').forEach(function (t) { t.classList.toggle('is-active', t === tab); });
            state.page = 1; loadList(); return;
        }
        var expCourt = ev.target.closest('[data-expand-court]');
        if (expCourt) {
            var ck = expCourt.getAttribute('data-expand-court');
            var row = app.querySelector('[data-court-secs="' + ck + '"]');
            if (row) { row.hidden = !row.hidden; }
            return;
        }
        var vf = ev.target.closest('[data-filter-dest-sec]');
        if (vf) {
            var dc = vf.getAttribute('data-filter-dest-court');
            var ds = vf.getAttribute('data-filter-dest-sec');
            destCourt.value = dc;
            populateDestSections(dc, ds);
            state.dest_court_id = dc; state.dest_section_id = ds; state.page = 1;
            loadList();
            document.getElementById('inc-dir-panel').scrollIntoView({ behavior: 'smooth' });
            return;
        }
        var pg = ev.target.closest('[data-page]');
        if (pg) { state.page = parseInt(pg.getAttribute('data-page'), 10) || 1; loadList(); return; }
        var detBtn = ev.target.closest('[data-open-mov]');
        if (detBtn) { openDrawer(detBtn.getAttribute('data-open-mov')); }
    });

    // 4-Tab Read-Only Details Drawer
    var detBackdrop = document.getElementById('inc-detail-backdrop');
    var detBody = document.getElementById('inc-detail-body');
    var activeDet = null;
    var activeTab = 'overview';

    function openDrawer(mid) {
        activeTab = 'overview';
        detBody.innerHTML = '<div class="inc-empty-sm">Loading details...</div>';
        detBackdrop.hidden = false;
        document.body.classList.add('inc-lock');
        fetch(apiUrl + '?action=details&movement_id=' + encodeURIComponent(mid), { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (json) {
                if (!json || !json.ok || !json.data) {
                    detBody.innerHTML = '<div class="inc-empty-sm">Unable to load movement details.</div>';
                    return;
                }
                activeDet = json.data;
                renderDrawer();
            });
    }
    function kv(k, v) { return '<div class="inc-kv"><div class="inc-kv-k">' + esc(k) + '</div><div class="inc-kv-v">' + esc(v || '—') + '</div></div>'; }
    function dtab(k, lbl) { return '<button type="button" class="inc-dtab' + (activeTab === k ? ' is-active' : '') + '" data-dtab="' + esc(k) + '">' + esc(lbl) + '</button>'; }

    function renderDrawer() {
        var o = activeDet.overview, dp = activeDet.dispatch, tl = activeDet.timeline || [], docs = activeDet.documents || [];
        var h = '<div class="inc-identity"><div><h3 class="mono">' + esc(o.perm_case_no || o.temp_case_no) + '</h3><p>' + esc(o.item_type) + ' · ' + esc(o.bundle_ref) + '</p></div><span class="inc-pill inc-pill-transit">' + esc(o.status_label) + '</span></div>'
            + '<div class="inc-route">' + esc(dp.source_court + ' → ' + dp.source_section) + ' &nbsp;&rarr;&nbsp; In Transit &nbsp;&rarr;&nbsp; ' + esc(dp.dest_court + ' → ' + dp.dest_section) + '</div>'
            + '<div class="inc-dtabs">' + dtab('overview', 'Overview') + dtab('dispatch', 'Dispatch Details') + dtab('history', 'Movement History') + dtab('docs', 'Documents') + '</div><div id="inc-dtab-cont"></div>';
        detBody.innerHTML = h;
        detBody.querySelectorAll('.inc-dtab').forEach(function (b) {
            b.addEventListener('click', function () { activeTab = b.getAttribute('data-dtab'); renderDrawer(); });
        });
        var cont = document.getElementById('inc-dtab-cont');
        if (activeTab === 'overview') {
            cont.innerHTML = '<div class="inc-kv-grid">' + kv('Temporary Case No.', o.temp_case_no) + kv('Permanent Case No.', o.perm_case_no || 'Not Assigned') + kv('Case Type', o.case_type) + kv('Original Court', o.original_court) + kv('Current Responsible Court', o.current_court) + kv('Bundle Reference', o.bundle_ref) + (o.document_title ? kv('Document', o.document_title) : '') + kv('Movement Status', o.status_label) + '</div>';
        } else if (activeTab === 'dispatch') {
            cont.innerHTML = '<div class="inc-kv-grid">' + kv('Source Court', dp.source_court) + kv('Source Section', dp.source_section) + kv('Source Work Table', dp.source_table) + kv('Dispatched By', dp.dispatched_by) + kv('Dispatched At', dp.dispatched_at) + kv('Destination Court', dp.dest_court) + kv('Destination Section', dp.dest_section) + kv('Destination Work Table', dp.dest_table) + kv('Pending Duration', dp.duration_label) + kv('Remarks', dp.remarks) + '</div>';
        } else if (activeTab === 'history') {
            cont.innerHTML = tl.length === 0 ? '<div class="inc-empty-sm">No movement history.</div>' : tl.map(function (ev) {
                return '<div class="inc-tl-item' + (ev.is_current ? ' is-current' : '') + '"><strong>' + esc(ev.src_lbl) + ' &rarr; ' + esc(ev.dst_lbl) + '</strong><div class="inc-sub">Sent: ' + esc(ev.sent_by) + ' · ' + esc(ev.sent_at) + ' | Received: ' + esc(ev.recv_by) + ' · ' + esc(ev.recv_at) + ' · ' + esc(ev.status) + '</div></div>';
            }).join('');
        } else {
            cont.innerHTML = docs.length === 0 ? '<div class="inc-empty-sm">No documents linked.</div>' : docs.map(function (d) {
                return '<div class="inc-tl-item"><strong>' + esc(d.title) + '</strong> (' + esc(d.type) + ')<div class="inc-sub">Location: ' + esc(d.location) + ' · Status: ' + esc(d.status) + '</div></div>';
            }).join('');
        }
    }
    ['inc-detail-close', 'inc-detail-close-btn'].forEach(function (id) {
        var el = document.getElementById(id);
        if (el) { el.addEventListener('click', function () { detBackdrop.hidden = true; document.body.classList.remove('inc-lock'); }); }
    });
    document.addEventListener('keydown', function (ev) {
        if (ev.key === 'Escape' && detBackdrop && !detBackdrop.hidden) { detBackdrop.hidden = true; document.body.classList.remove('inc-lock'); }
    });

    loadList();
})();

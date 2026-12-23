/**
 * JUDICIAL TRACK — Super Admin District-Wide Monitoring Dashboard Controller
 * Strictly Vanilla JS, CSP script-src 'self' compliant, XSS-safe DOM rendering.
 * Features:
 * - 30-second auto-refresh (pauses when tab is hidden, ignores stale responses)
 * - Global case search with pagination
 * - Expandable court -> section -> work table hierarchy
 * - Right-side drawer (full-screen on mobile) for bundles, documents, tables & read-only details
 * - Filtered Excel (.xlsx) & PDF (.pdf) downloads exporting ALL matching records
 */
(function () {
    'use strict';

    var root = document.getElementById('mon-dashboard');
    if (!root) {
        return;
    }

    var apiUrl = root.getAttribute('data-api-url') || '/admin/api/monitoring.php';
    var exportUrl = root.getAttribute('data-export-url') || '/admin/reports/monitoring_export.php';

    var state = {
        courtSearch: '',
        courtStatus: 'all',
        expandedCourts: {},
        expandedSections: {},
        drawerOpen: false,
        drawerMode: '', // 'bundles' | 'documents' | 'tables' | 'bundle_detail'
        drawerParams: {},
        drawerPage: 1,
        drawerPageSize: 25,
        drawerSearch: '',
        drawerStatus: '',
        lastFocus: null,
        pollTimer: null,
        pollBusy: false,
        requestSeq: 0,
    };

    var updatedEl = document.getElementById('mon-last-updated');
    var staleBanner = document.getElementById('mon-stale-banner');
    var refreshBtn = document.getElementById('mon-refresh-btn');
    var courtsTbody = document.getElementById('mon-courts-tbody');
    var courtsMobile = document.getElementById('mon-courts-mobile');
    var courtSearchInput = document.getElementById('mon-court-search');
    var courtStatusSelect = document.getElementById('mon-court-status');
    var exportBtn = document.getElementById('mon-district-export-btn');
    var exportMenu = document.getElementById('mon-district-export-menu');
    var exportXlsx = document.getElementById('mon-export-district-xlsx');
    var exportPdf = document.getElementById('mon-export-district-pdf');

    var gsForm = document.getElementById('mon-global-search-form');
    var gsInput = document.getElementById('mon-global-search-input');
    var gsClear = document.getElementById('mon-global-search-clear');
    var gsResults = document.getElementById('mon-global-search-results');

    var backdrop = document.getElementById('mon-drawer-backdrop');
    var drawerTitle = document.getElementById('mon-drawer-title');
    var drawerContext = document.getElementById('mon-drawer-context');
    var drawerClose = document.getElementById('mon-drawer-close');
    var drawerToolbar = document.getElementById('mon-drawer-toolbar');
    var drawerBody = document.getElementById('mon-drawer-body');
    var drawerFoot = document.getElementById('mon-drawer-foot');

    function el(tag, attrs, text) {
        var node = document.createElement(tag);
        if (attrs) {
            Object.keys(attrs).forEach(function (k) {
                if (k === 'className') {
                    node.className = attrs[k];
                } else {
                    node.setAttribute(k, attrs[k]);
                }
            });
        }
        if (text !== undefined && text !== null) {
            node.textContent = String(text);
        }
        return node;
    }

    function clearEl(node) {
        while (node.firstChild) {
            node.removeChild(node.firstChild);
        }
    }

    function buildQuery(params) {
        var qs = [];
        Object.keys(params).forEach(function (k) {
            var v = params[k];
            if (v !== undefined && v !== null && v !== '') {
                qs.push(encodeURIComponent(k) + '=' + encodeURIComponent(String(v)));
            }
        });
        return qs.join('&');
    }

    function fetchJson(params) {
        return fetch(apiUrl + '?' + buildQuery(params), {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json' },
            cache: 'no-store'
        }).then(function (resp) {
            return resp.json().then(function (data) {
                if (!resp.ok || !data || !data.ok) {
                    throw new Error((data && data.message) ? data.message : 'Request failed');
                }
                return data;
            });
        });
    }

    function setText(id, val) {
        var n = document.getElementById(id);
        if (n) {
            n.textContent = String(val);
        }
    }

    function permBadge(val) {
        if (!val) {
            return el('span', { className: 'mon-badge mon-badge-amber' }, 'Not Assigned');
        }
        return el('strong', null, val);
    }

    function statusBadge(status) {
        var cls = 'mon-badge mon-badge-navy';
        if (status === 'RECEIVED' || status === 'STORED' || status === 'Active') {
            cls = 'mon-badge mon-badge-active';
        } else if (status === 'IN_TRANSIT') {
            cls = 'mon-badge mon-badge-info';
        } else if (status === 'DISPATCHED_EXTERNAL' || status === 'RETURNED_PENDING_REINSERTION') {
            cls = 'mon-badge mon-badge-amber';
        } else if (status === 'Inactive') {
            cls = 'mon-badge mon-badge-inactive';
        }
        return el('span', { className: cls }, status);
    }

    function updateDistrictExportLinks() {
        var q = buildQuery({ type: 'district_summary', format: 'xlsx', q: state.courtSearch, status: state.courtStatus });
        var qPdf = buildQuery({ type: 'district_summary', format: 'pdf', q: state.courtSearch, status: state.courtStatus });
        if (exportXlsx) { exportXlsx.href = exportUrl + '?' + q; }
        if (exportPdf) { exportPdf.href = exportUrl + '?' + qPdf; }
    }

    // Export dropdown toggle
    if (exportBtn && exportMenu) {
        exportBtn.addEventListener('click', function (ev) {
            ev.stopPropagation();
            var isHidden = exportMenu.hidden;
            exportMenu.hidden = !isHidden;
            exportBtn.setAttribute('aria-expanded', String(isHidden));
        });
        document.addEventListener('click', function () {
            exportMenu.hidden = true;
            exportBtn.setAttribute('aria-expanded', 'false');
        });
    }

    // Refresh Snapshot + Courts List (preserving expanded courts & drawer)
    function refreshDashboard(manual) {
        if (state.pollBusy && !manual) {
            return;
        }
        var mySeq = ++state.requestSeq;
        state.pollBusy = true;
        if (manual && refreshBtn) {
            refreshBtn.disabled = true;
            refreshBtn.textContent = 'Refreshing...';
        }

        Promise.all([
            fetchJson({ action: 'snapshot' }),
            fetchJson({ action: 'courts', q: state.courtSearch, status: state.courtStatus })
        ]).then(function (results) {
            if (mySeq !== state.requestSeq) {
                return;
            }
            var snap = results[0].data;
            setText('stat-total-cases', snap.admin.total_cases);
            setText('stat-configured-courts', snap.admin.configured_courts);
            setText('stat-active-courts', snap.admin.active_courts);
            setText('stat-sections-total', snap.admin.sections_total);
            setText('stat-active-sections', snap.admin.active_sections);
            setText('stat-tables-total', snap.admin.tables_total);
            setText('stat-active-tables', snap.admin.active_tables);
            setText('stat-staff-total', snap.admin.staff_total);
            setText('stat-active-staff', snap.admin.active_staff);
            setText('stat-users-total', snap.admin.users_total);
            setText('stat-active-users', snap.admin.active_users);

            setText('stat-total-bundles', snap.bundles.total_bundles);
            setText('stat-in-custody', snap.bundles.in_section_custody);
            setText('stat-in-transit', snap.bundles.in_transit);
            setText('stat-stored', snap.bundles.stored_bundles);
            setText('stat-external', snap.bundles.external_dispatches);

            if (snap.common_filing) {
                setText('cf-tables', snap.common_filing.table_count);
                setText('cf-bundles', snap.common_filing.bundle_count);
                setText('cf-docs', snap.common_filing.separate_doc_count);
            }
            if (updatedEl) {
                updatedEl.textContent = 'Last updated: ' + snap.updated_at;
            }
            if (staleBanner) {
                staleBanner.hidden = true;
            }

            renderCourts(results[1].courts || []);
            updateDistrictExportLinks();
        }).catch(function () {
            if (staleBanner) {
                staleBanner.hidden = false;
            }
        }).finally(function () {
            state.pollBusy = false;
            if (refreshBtn) {
                refreshBtn.disabled = false;
                refreshBtn.textContent = 'Refresh';
            }
        });
    }

    function renderCourts(courts) {
        if (courtsTbody) {
            clearEl(courtsTbody);
            if (courts.length === 0) {
                var emptyTr = el('tr');
                emptyTr.appendChild(el('td', { colspan: '8', className: 'mon-empty' }, 'No configured courts match the current filter.'));
                courtsTbody.appendChild(emptyTr);
            } else {
                courts.forEach(function (c) {
                    var isExp = Boolean(state.expandedCourts[c.court_id]);
                    var tr = el('tr', { 'data-court-row': String(c.court_id) });

                    var tdName = el('td');
                    tdName.appendChild(el('strong', null, c.court_name));
                    tdName.appendChild(el('div', { className: 'mon-muted-mono' }, c.court_code + ' · ' + c.assigned_staff + ' assigned staff'));
                    tr.appendChild(tdName);

                    tr.appendChild(el('td', null, c.section_count));
                    tr.appendChild(el('td', null, c.table_count));
                    var tdCases = el('td');
                    tdCases.appendChild(el('strong', null, c.total_cases));
                    tr.appendChild(tdCases);

                    var tdB = el('td');
                    var btnB = el('button', { type: 'button', className: 'mon-link-count', 'data-open-court-bundles': String(c.court_id), 'data-label': c.court_name }, c.bundles_in_custody);
                    tdB.appendChild(btnB);
                    tr.appendChild(tdB);

                    var tdD = el('td');
                    var btnD = el('button', { type: 'button', className: 'mon-link-count', 'data-open-court-docs': String(c.court_id), 'data-label': c.court_name }, c.separate_documents);
                    tdD.appendChild(btnD);
                    tr.appendChild(tdD);

                    var tdS = el('td');
                    tdS.appendChild(statusBadge(c.is_active ? 'Active' : 'Inactive'));
                    tr.appendChild(tdS);

                    var tdAct = el('td');
                    var btnTgl = el('button', { type: 'button', className: 'mon-btn mon-btn-sm', 'data-toggle-court': String(c.court_id), 'aria-expanded': String(isExp) }, isExp ? 'Hide Sections' : 'View Sections');
                    tdAct.appendChild(btnTgl);
                    tr.appendChild(tdAct);

                    courtsTbody.appendChild(tr);

                    if (isExp) {
                        appendExpandedCourtRow(c.court_id, state.expandedCourts[c.court_id]);
                    }
                });
            }
        }

        if (courtsMobile) {
            clearEl(courtsMobile);
            if (courts.length === 0) {
                courtsMobile.appendChild(el('div', { className: 'mon-empty' }, 'No configured courts match the current filter.'));
            } else {
                courts.forEach(function (c) {
                    var card = el('div', { className: 'mon-mcard' });
                    var head = el('div', { className: 'mon-mcard-head' });
                    var titleBox = el('div');
                    titleBox.appendChild(el('strong', null, c.court_name));
                    titleBox.appendChild(el('div', { className: 'mon-muted-mono' }, c.court_code));
                    head.appendChild(titleBox);
                    head.appendChild(statusBadge(c.is_active ? 'Active' : 'Inactive'));
                    card.appendChild(head);

                    var grid = el('div', { className: 'mon-mcard-grid' });
                    var addKv = function (lbl, val) {
                        var sp = el('span');
                        sp.appendChild(document.createTextNode(lbl + ': '));
                        sp.appendChild(el('strong', null, val));
                        grid.appendChild(sp);
                    };
                    addKv('Sections', c.section_count);
                    addKv('Tables', c.table_count);
                    addKv('Cases', c.total_cases);
                    addKv('Bundles', c.bundles_in_custody);
                    addKv('Separate Docs', c.separate_documents);
                    addKv('Staff', c.assigned_staff);
                    card.appendChild(grid);

                    var acts = el('div', { className: 'mon-toolbar' });
                    acts.appendChild(el('button', { type: 'button', className: 'mon-btn mon-btn-sm mon-btn-primary', 'data-open-court-bundles': String(c.court_id), 'data-label': c.court_name }, 'Bundles'));
                    acts.appendChild(el('button', { type: 'button', className: 'mon-btn mon-btn-sm', 'data-open-court-docs': String(c.court_id), 'data-label': c.court_name }, 'Docs'));
                    acts.appendChild(el('button', { type: 'button', className: 'mon-btn mon-btn-sm', 'data-open-court-sections-drawer': String(c.court_id), 'data-label': c.court_name }, 'Sections'));
                    card.appendChild(acts);
                    courtsMobile.appendChild(card);
                });
            }
        }
    }

    function appendExpandedCourtRow(courtId, payload) {
        var expTr = el('tr', { className: 'mon-expand-row', 'data-expanded-for': String(courtId) });
        var td = el('td', { colspan: '8' });
        var box = el('div', { className: 'mon-expand-box' });

        var head = el('div', { className: 'mon-expand-head' });
        head.appendChild(el('strong', null, payload.court.court_name + ' — Section Custody Breakdown (Subtotal: ' + payload.subtotal_bundles + ' bundles, ' + payload.subtotal_docs + ' separate docs)'));
        var hActs = el('div', { className: 'mon-toolbar' });
        hActs.appendChild(el('a', { className: 'mon-btn mon-btn-sm', href: exportUrl + '?' + buildQuery({ type: 'sections', format: 'xlsx', court_id: courtId }) }, 'Excel'));
        hActs.appendChild(el('a', { className: 'mon-btn mon-btn-sm', href: exportUrl + '?' + buildQuery({ type: 'sections', format: 'pdf', court_id: courtId }) }, 'PDF'));
        hActs.appendChild(el('button', { type: 'button', className: 'mon-btn mon-btn-sm', 'data-toggle-court': String(courtId) }, 'Collapse'));
        head.appendChild(hActs);
        box.appendChild(head);

        var tbl = el('table', { className: 'mon-table' });
        var thead = el('thead');
        var hr = el('tr');
        ['Section Name', 'Work Tables', 'Assigned Staff', 'Current Bundles', 'Separate Docs', 'Actions'].forEach(function (h) {
            hr.appendChild(el('th', null, h));
        });
        thead.appendChild(hr);
        tbl.appendChild(thead);

        var tb = el('tbody');
        if (!payload.sections || payload.sections.length === 0) {
            var er = el('tr');
            er.appendChild(el('td', { colspan: '6', className: 'mon-empty' }, 'No sections configured for this court yet.'));
            tb.appendChild(er);
        } else {
            payload.sections.forEach(function (s) {
                var sr = el('tr');
                sr.appendChild(el('td', null, s.section_name));
                sr.appendChild(el('td', null, s.table_count));
                sr.appendChild(el('td', null, s.assigned_staff));
                var tdCb = el('td');
                tdCb.appendChild(el('button', { type: 'button', className: 'mon-link-count', 'data-open-section-bundles': String(s.section_id), 'data-court-id': String(courtId), 'data-label': payload.court.court_name + ' > ' + s.section_name }, s.current_bundles));
                sr.appendChild(tdCb);
                var tdCd = el('td');
                tdCd.appendChild(el('button', { type: 'button', className: 'mon-link-count', 'data-open-section-docs': String(s.section_id), 'data-court-id': String(courtId), 'data-label': payload.court.court_name + ' > ' + s.section_name }, s.separate_documents));
                sr.appendChild(tdCd);
                var tdA = el('td');
                var bar = el('div', { className: 'mon-toolbar' });
                bar.appendChild(el('button', { type: 'button', className: 'mon-btn mon-btn-sm', 'data-open-section-tables': String(s.section_id), 'data-court-id': String(courtId), 'data-label': payload.court.court_name + ' > ' + s.section_name }, 'Work Tables'));
                bar.appendChild(el('button', { type: 'button', className: 'mon-btn mon-btn-sm', 'data-open-section-bundles': String(s.section_id), 'data-court-id': String(courtId), 'data-label': payload.court.court_name + ' > ' + s.section_name }, 'Bundles'));
                bar.appendChild(el('button', { type: 'button', className: 'mon-btn mon-btn-sm', 'data-open-section-docs': String(s.section_id), 'data-court-id': String(courtId), 'data-label': payload.court.court_name + ' > ' + s.section_name }, 'Documents'));
                tdA.appendChild(bar);
                sr.appendChild(tdA);
                tb.appendChild(sr);
            });
        }
        tbl.appendChild(tb);
        box.appendChild(tbl);
        td.appendChild(box);
        expTr.appendChild(td);
        courtsTbody.appendChild(expTr);
    }

    // Drawer Management
    function openDrawer(mode, title, context, params, page) {
        if (!state.drawerOpen) {
            state.lastFocus = document.activeElement;
        }
        state.drawerOpen = true;
        state.drawerMode = mode;
        state.drawerParams = params || {};
        state.drawerPage = page || 1;
        drawerTitle.textContent = title;
        drawerContext.textContent = context || '';
        backdrop.hidden = false;
        document.body.style.overflow = 'hidden';
        if (drawerClose) {
            drawerClose.focus();
        }
        loadDrawerContent();
    }

    function closeDrawer() {
        state.drawerOpen = false;
        backdrop.hidden = true;
        document.body.style.overflow = '';
        if (state.lastFocus && typeof state.lastFocus.focus === 'function') {
            state.lastFocus.focus();
        }
    }

    function loadDrawerContent() {
        clearEl(drawerBody);
        clearEl(drawerToolbar);
        clearEl(drawerFoot);
        drawerToolbar.hidden = true;
        drawerFoot.hidden = true;
        drawerBody.appendChild(el('div', { className: 'mon-empty' }, 'Loading...'));

        if (state.drawerMode === 'bundles') {
            var qParams = Object.assign({
                action: 'bundles',
                page: state.drawerPage,
                page_size: state.drawerPageSize,
                q: state.drawerSearch,
                status: state.drawerStatus
            }, state.drawerParams);

            fetchJson(qParams).then(function (res) {
                renderBundlesDrawer(res.data);
            }).catch(function (err) {
                clearEl(drawerBody);
                drawerBody.appendChild(el('div', { className: 'mon-empty' }, err.message));
            });
        } else if (state.drawerMode === 'documents') {
            var dParams = Object.assign({
                action: 'documents',
                page: state.drawerPage,
                page_size: state.drawerPageSize,
                q: state.drawerSearch
            }, state.drawerParams);

            fetchJson(dParams).then(function (res) {
                renderDocumentsDrawer(res.data);
            }).catch(function (err) {
                clearEl(drawerBody);
                drawerBody.appendChild(el('div', { className: 'mon-empty' }, err.message));
            });
        } else if (state.drawerMode === 'tables') {
            var tParams = Object.assign({ action: 'tables' }, state.drawerParams);
            fetchJson(tParams).then(function (res) {
                renderTablesDrawer(res.data);
            }).catch(function (err) {
                clearEl(drawerBody);
                drawerBody.appendChild(el('div', { className: 'mon-empty' }, err.message));
            });
        } else if (state.drawerMode === 'bundle_detail') {
            fetchJson({ action: 'bundle_detail', bundle_id: state.drawerParams.bundle_id }).then(function (res) {
                renderBundleDetailDrawer(res.data);
            }).catch(function (err) {
                clearEl(drawerBody);
                drawerBody.appendChild(el('div', { className: 'mon-empty' }, err.message));
            });
        }
    }

    function renderDrawerPager(total, page, pageSize, totalPages) {
        drawerFoot.hidden = false;
        clearEl(drawerFoot);
        var info = el('span', null, 'Total: ' + total + ' · Page ' + page + ' of ' + Math.max(1, totalPages));
        drawerFoot.appendChild(info);

        var controls = el('div', { className: 'mon-pager' });
        var sel = el('select', { className: 'mon-filter-select', 'aria-label': 'Records per page' });
        [10, 25, 50, 100].forEach(function (sz) {
            var opt = el('option', { value: String(sz) }, sz + ' / page');
            if (sz === pageSize) { opt.selected = true; }
            sel.appendChild(opt);
        });
        sel.addEventListener('change', function () {
            state.drawerPageSize = parseInt(sel.value, 10) || 25;
            state.drawerPage = 1;
            loadDrawerContent();
        });
        controls.appendChild(sel);

        var prev = el('button', { type: 'button', className: 'mon-btn mon-btn-sm' }, 'Prev');
        prev.disabled = page <= 1;
        prev.addEventListener('click', function () {
            state.drawerPage = Math.max(1, page - 1);
            loadDrawerContent();
        });
        var next = el('button', { type: 'button', className: 'mon-btn mon-btn-sm' }, 'Next');
        next.disabled = page >= totalPages;
        next.addEventListener('click', function () {
            state.drawerPage = page + 1;
            loadDrawerContent();
        });
        controls.appendChild(prev);
        controls.appendChild(next);
        drawerFoot.appendChild(controls);
    }

    function renderBundlesDrawer(data) {
        drawerToolbar.hidden = false;
        var sInput = el('input', { type: 'search', className: 'mon-filter-input', placeholder: 'Search temp / perm / bundle ref', value: state.drawerSearch });
        var stSel = el('select', { className: 'mon-filter-select', 'aria-label': 'Filter by status' });
        [['', 'All Status'], ['RECEIVED', 'RECEIVED'], ['IN_TRANSIT', 'IN_TRANSIT'], ['STORED', 'STORED'], ['DISPATCHED_EXTERNAL', 'DISPATCHED_EXTERNAL']].forEach(function (pair) {
            var o = el('option', { value: pair[0] }, pair[1]);
            if (state.drawerStatus === pair[0]) { o.selected = true; }
            stSel.appendChild(o);
        });
        var applyBtn = el('button', { type: 'button', className: 'mon-btn mon-btn-sm mon-btn-primary' }, 'Filter');
        applyBtn.addEventListener('click', function () {
            state.drawerSearch = sInput.value.trim();
            state.drawerStatus = stSel.value;
            state.drawerPage = 1;
            loadDrawerContent();
        });
        var expParams = Object.assign({ type: 'bundles', q: state.drawerSearch, status: state.drawerStatus }, state.drawerParams);
        var left = el('div', { className: 'mon-toolbar' });
        left.appendChild(sInput);
        left.appendChild(stSel);
        left.appendChild(applyBtn);
        var right = el('div', { className: 'mon-toolbar' });
        right.appendChild(el('a', { className: 'mon-btn mon-btn-sm', href: exportUrl + '?' + buildQuery(Object.assign({ format: 'xlsx' }, expParams)) }, 'Excel (.xlsx)'));
        right.appendChild(el('a', { className: 'mon-btn mon-btn-sm', href: exportUrl + '?' + buildQuery(Object.assign({ format: 'pdf' }, expParams)) }, 'PDF (.pdf)'));
        drawerToolbar.appendChild(left);
        drawerToolbar.appendChild(right);

        clearEl(drawerBody);
        if (!data.items || data.items.length === 0) {
            drawerBody.appendChild(el('div', { className: 'mon-empty' }, 'No physical case bundles match the selected criteria.'));
            renderDrawerPager(0, 1, state.drawerPageSize, 1);
            return;
        }

        var wrap = el('div', { className: 'mon-table-wrap' });
        var tbl = el('table', { className: 'mon-table' });
        var thead = el('thead');
        var hr = el('tr');
        ['#', 'Temp Case No', 'Permanent Case No', 'Bundle Ref', 'Work Table', 'Docs', 'Status', 'Action'].forEach(function (h) {
            hr.appendChild(el('th', null, h));
        });
        thead.appendChild(hr);
        tbl.appendChild(thead);

        var tb = el('tbody');
        data.items.forEach(function (b, idx) {
            var tr = el('tr');
            tr.appendChild(el('td', null, ((data.page - 1) * data.page_size) + idx + 1));
            tr.appendChild(el('td', { className: 'mon-muted-mono' }, b.temporary_case_number));
            var tdPerm = el('td');
            tdPerm.appendChild(permBadge(b.permanent_case_number));
            tr.appendChild(tdPerm);
            tr.appendChild(el('td', { className: 'mon-muted-mono' }, b.bundle_reference_number));
            tr.appendChild(el('td', null, b.current_table_name));
            tr.appendChild(el('td', null, b.doc_count));
            var tdSt = el('td');
            tdSt.appendChild(statusBadge(b.movement_status));
            tr.appendChild(tdSt);
            var tdA = el('td');
            tdA.appendChild(el('button', { type: 'button', className: 'mon-btn mon-btn-sm', 'data-open-bundle-detail': String(b.bundle_id) }, 'Details'));
            tr.appendChild(tdA);
            tb.appendChild(tr);
        });
        tbl.appendChild(tb);
        wrap.appendChild(tbl);
        drawerBody.appendChild(wrap);
        renderDrawerPager(data.total, data.page, data.page_size, data.total_pages);
    }

    function renderDocumentsDrawer(data) {
        drawerToolbar.hidden = false;
        var expParams = Object.assign({ type: 'documents', q: state.drawerSearch }, state.drawerParams);
        var right = el('div', { className: 'mon-toolbar' });
        right.appendChild(el('a', { className: 'mon-btn mon-btn-sm', href: exportUrl + '?' + buildQuery(Object.assign({ format: 'xlsx' }, expParams)) }, 'Excel (.xlsx)'));
        right.appendChild(el('a', { className: 'mon-btn mon-btn-sm', href: exportUrl + '?' + buildQuery(Object.assign({ format: 'pdf' }, expParams)) }, 'PDF (.pdf)'));
        drawerToolbar.appendChild(el('span', { className: 'mon-panel-sub' }, 'Showing separately held documents only (excludes attached bundle documents).'));
        drawerToolbar.appendChild(right);

        clearEl(drawerBody);
        if (!data.items || data.items.length === 0) {
            drawerBody.appendChild(el('div', { className: 'mon-empty' }, 'No separately held documents found.'));
            renderDrawerPager(0, 1, state.drawerPageSize, 1);
            return;
        }
        var wrap = el('div', { className: 'mon-table-wrap' });
        var tbl = el('table', { className: 'mon-table' });
        var thead = el('thead');
        var hr = el('tr');
        ['Temp Case No', 'Permanent Case No', 'Bundle Ref', 'Document', 'Type', 'Location', 'Status', 'History'].forEach(function (h) {
            hr.appendChild(el('th', null, h));
        });
        thead.appendChild(hr);
        tbl.appendChild(thead);
        var tb = el('tbody');
        data.items.forEach(function (d) {
            var tr = el('tr');
            tr.appendChild(el('td', { className: 'mon-muted-mono' }, d.temporary_case_number));
            var tdPerm = el('td');
            tdPerm.appendChild(permBadge(d.permanent_case_number));
            tr.appendChild(tdPerm);
            tr.appendChild(el('td', { className: 'mon-muted-mono' }, d.bundle_reference_number));
            tr.appendChild(el('td', null, d.document_title));
            tr.appendChild(el('td', null, d.document_type_name));
            tr.appendChild(el('td', null, d.current_section_name + ' (' + d.current_table_name + ')'));
            var tdSt = el('td');
            tdSt.appendChild(statusBadge(d.physical_presence_status));
            tr.appendChild(tdSt);
            var tdA = el('td');
            tdA.appendChild(el('button', { type: 'button', className: 'mon-btn mon-btn-sm', 'data-open-bundle-detail': String(d.bundle_id) }, 'Bundle'));
            tr.appendChild(tdA);
            tb.appendChild(tr);
        });
        tbl.appendChild(tb);
        wrap.appendChild(tbl);
        drawerBody.appendChild(wrap);
        renderDrawerPager(data.total, data.page, data.page_size, data.total_pages);
    }

    function renderTablesDrawer(data) {
        drawerToolbar.hidden = false;
        var expParams = Object.assign({ type: 'tables' }, state.drawerParams);
        drawerToolbar.appendChild(el('span', { className: 'mon-panel-sub' }, 'Section Total: ' + data.total_bundles + ' bundles · ' + data.total_docs + ' separate docs'));
        var right = el('div', { className: 'mon-toolbar' });
        right.appendChild(el('a', { className: 'mon-btn mon-btn-sm', href: exportUrl + '?' + buildQuery(Object.assign({ format: 'xlsx' }, expParams)) }, 'Excel (.xlsx)'));
        right.appendChild(el('a', { className: 'mon-btn mon-btn-sm', href: exportUrl + '?' + buildQuery(Object.assign({ format: 'pdf' }, expParams)) }, 'PDF (.pdf)'));
        drawerToolbar.appendChild(right);

        clearEl(drawerBody);
        if (!data.tables || data.tables.length === 0) {
            drawerBody.appendChild(el('div', { className: 'mon-empty' }, 'No work tables configured for this section.'));
            return;
        }
        var wrap = el('div', { className: 'mon-table-wrap' });
        var tbl = el('table', { className: 'mon-table' });
        var thead = el('thead');
        var hr = el('tr');
        ['Table Name', 'Code', 'Assigned Staff', 'Bundles', 'Separate Docs', 'Actions'].forEach(function (h) {
            hr.appendChild(el('th', null, h));
        });
        thead.appendChild(hr);
        tbl.appendChild(thead);
        var tb = el('tbody');
        data.tables.forEach(function (t) {
            var tr = el('tr');
            tr.appendChild(el('td', null, t.table_name));
            tr.appendChild(el('td', { className: 'mon-muted-mono' }, t.table_code));
            tr.appendChild(el('td', null, t.assigned_staff_names || 'Unassigned'));
            tr.appendChild(el('td', null, t.bundle_count));
            tr.appendChild(el('td', null, t.separate_documents));
            var tid = t.is_direct_section ? 'DIRECT' : String(t.table_id);
            var tdA = el('td');
            var bar = el('div', { className: 'mon-toolbar' });
            bar.appendChild(el('button', { type: 'button', className: 'mon-btn mon-btn-sm', 'data-open-table-bundles': tid, 'data-section-id': String(data.section.section_id), 'data-label': data.section.section_name + ' > ' + t.table_name }, 'Bundles'));
            bar.appendChild(el('button', { type: 'button', className: 'mon-btn mon-btn-sm', 'data-open-table-docs': tid, 'data-section-id': String(data.section.section_id), 'data-label': data.section.section_name + ' > ' + t.table_name }, 'Docs'));
            tdA.appendChild(bar);
            tr.appendChild(tdA);
            tb.appendChild(tr);
        });
        tbl.appendChild(tb);
        wrap.appendChild(tbl);
        drawerBody.appendChild(wrap);
    }

    function renderBundleDetailDrawer(data) {
        clearEl(drawerBody);
        var addSection = function (heading, pairs) {
            drawerBody.appendChild(el('p', { className: 'mon-kicker' }, heading));
            var g = el('div', { className: 'mon-detail-grid' });
            pairs.forEach(function (pair) {
                var box = el('div', { className: 'mon-detail-item' });
                box.appendChild(el('div', { className: 'mon-detail-label' }, pair[0]));
                var v = el('div', { className: 'mon-detail-value' });
                if (pair[1] instanceof Node) {
                    v.appendChild(pair[1]);
                } else {
                    v.textContent = pair[1] !== null && pair[1] !== undefined && pair[1] !== '' ? String(pair[1]) : '—';
                }
                box.appendChild(v);
                g.appendChild(box);
            });
            drawerBody.appendChild(g);
        };

        addSection('A. Case Information', [
            ['Temporary Case Number', data.case.temporary_case_number],
            ['Permanent Case Number', permBadge(data.case.permanent_case_number)],
            ['Bundle Reference', data.case.bundle_reference_number],
            ['Case Type', data.case.case_type],
            ['Registration Date', data.case.registration_date],
            ['Original Court', data.case.original_court_name],
            ['Current Responsible Court', data.case.responsible_court_name],
        ]);

        var locPairs = [
            ['Physical Court', data.location.physical_court_name],
            ['Current Section', data.location.current_section_name],
            ['Current Work Table', data.location.current_table_name],
            ['Movement Status', statusBadge(data.location.movement_status)],
            ['Last Confirmed Receipt (IST)', data.location.last_receipt_ist],
            ['Received By', data.location.received_by],
        ];
        if (data.location.movement_status === 'IN_TRANSIT') {
            locPairs.push(['Dispatch Source', data.location.latest_source]);
            locPairs.push(['Intended Destination', data.location.latest_destination]);
        }
        if (data.location.storage) {
            locPairs.push(['Storage Room / Rack', data.location.storage.room + ' / ' + data.location.storage.rack]);
            locPairs.push(['Shelf / Position', data.location.storage.shelf + ' / ' + data.location.storage.position]);
        }
        addSection('B. Physical Location', locPairs);

        drawerBody.appendChild(el('p', { className: 'mon-kicker' }, 'C. Document Summary'));
        var ds = el('div', { className: 'mon-doc-summary' });
        [
            ['Total Registered', data.document_summary.total_registered],
            ['Present in Bundle', data.document_summary.present_in_bundle],
            ['Separately Issued', data.document_summary.separately_issued],
            ['Pending Reinsertion', data.document_summary.pending_reinsertion],
        ].forEach(function (pair) {
            var it = el('div', { className: 'mon-detail-item' });
            it.appendChild(el('div', { className: 'mon-detail-label' }, pair[0]));
            it.appendChild(el('div', { className: 'mon-detail-value' }, pair[1]));
            ds.appendChild(it);
        });
        drawerBody.appendChild(ds);

        drawerBody.appendChild(el('p', { className: 'mon-kicker' }, 'D. Document List'));
        var dWrap = el('div', { className: 'mon-table-wrap', style: 'margin-bottom:16px;' });
        var dTbl = el('table', { className: 'mon-table' });
        var dHead = el('thead');
        var dHr = el('tr');
        ['Document Name', 'Type', 'Current Physical Location', 'Status'].forEach(function (h) { dHr.appendChild(el('th', null, h)); });
        dHead.appendChild(dHr);
        dTbl.appendChild(dHead);
        var dBody = el('tbody');
        data.documents.forEach(function (doc) {
            var r = el('tr');
            r.appendChild(el('td', null, doc.document_title));
            r.appendChild(el('td', null, doc.document_type_name));
            r.appendChild(el('td', null, doc.location_label));
            var stTd = el('td');
            stTd.appendChild(statusBadge(doc.physical_presence_status));
            r.appendChild(stTd);
            dBody.appendChild(r);
        });
        dTbl.appendChild(dBody);
        dWrap.appendChild(dTbl);
        drawerBody.appendChild(dWrap);

        drawerBody.appendChild(el('p', { className: 'mon-kicker' }, 'E. Movement History (IST)'));
        if (!data.movements || data.movements.length === 0) {
            drawerBody.appendChild(el('div', { className: 'mon-empty' }, 'No movements recorded yet.'));
        } else {
            var mWrap = el('div', { className: 'mon-table-wrap' });
            var mTbl = el('table', { className: 'mon-table' });
            var mHead = el('thead');
            var mHr = el('tr');
            ['Source → Destination', 'Dispatched By / Time', 'Received By / Time', 'Status'].forEach(function (h) { mHr.appendChild(el('th', null, h)); });
            mHead.appendChild(mHr);
            mTbl.appendChild(mHead);
            var mBody = el('tbody');
            data.movements.forEach(function (mv) {
                var r = el('tr');
                r.appendChild(el('td', null, mv.source_label + ' → ' + mv.destination_label));
                r.appendChild(el('td', null, mv.dispatched_by + ' (' + mv.dispatched_at_ist + ')'));
                r.appendChild(el('td', null, mv.received_by + ' (' + mv.received_at_ist + ')'));
                var stTd = el('td');
                stTd.appendChild(statusBadge(mv.status));
                r.appendChild(stTd);
                mBody.appendChild(r);
            });
            mTbl.appendChild(mBody);
            mWrap.appendChild(mTbl);
            drawerBody.appendChild(mWrap);
        }
    }

    // Delegated Click Handler for all interactive cards, rows, and drawer buttons
    document.addEventListener('click', function (ev) {
        var target = ev.target.closest('button');
        if (!target) {
            return;
        }

        if (target.hasAttribute('data-open-bundles-state')) {
            var bState = target.getAttribute('data-open-bundles-state');
            state.drawerSearch = '';
            state.drawerStatus = '';
            openDrawer('bundles', target.querySelector('.mon-track-title') ? target.querySelector('.mon-track-title').textContent : 'Physical Bundles', 'District-Wide Filter', { state: bState }, 1);
            return;
        }

        if (target.hasAttribute('data-toggle-court')) {
            var cid = target.getAttribute('data-toggle-court');
            if (state.expandedCourts[cid]) {
                delete state.expandedCourts[cid];
                refreshDashboard(true);
            } else {
                fetchJson({ action: 'sections', court_id: cid }).then(function (res) {
                    state.expandedCourts[cid] = res.data;
                    refreshDashboard(true);
                }).catch(function () {});
            }
            return;
        }

        if (target.hasAttribute('data-open-court-bundles')) {
            state.drawerSearch = '';
            state.drawerStatus = '';
            openDrawer('bundles', 'Court Bundles in Custody', target.getAttribute('data-label'), { court_id: target.getAttribute('data-open-court-bundles') }, 1);
            return;
        }

        if (target.hasAttribute('data-open-court-docs')) {
            state.drawerSearch = '';
            openDrawer('documents', 'Separately Held Documents', target.getAttribute('data-label'), { court_id: target.getAttribute('data-open-court-docs') }, 1);
            return;
        }

        if (target.hasAttribute('data-open-court-sections-drawer')) {
            var mcid = target.getAttribute('data-open-court-sections-drawer');
            fetchJson({ action: 'sections', court_id: mcid }).then(function (res) {
                state.drawerOpen = true;
                drawerTitle.textContent = 'Sections — ' + res.data.court.court_name;
                drawerContext.textContent = 'Subtotal: ' + res.data.subtotal_bundles + ' bundles · ' + res.data.subtotal_docs + ' separate docs';
                clearEl(drawerToolbar);
                drawerToolbar.hidden = true;
                clearEl(drawerFoot);
                drawerFoot.hidden = true;
                clearEl(drawerBody);
                res.data.sections.forEach(function (s) {
                    var c = el('div', { className: 'mon-mcard', style: 'margin-bottom:10px;' });
                    c.appendChild(el('strong', null, s.section_name));
                    var g = el('div', { className: 'mon-mcard-grid', style: 'margin-top:6px;' });
                    g.appendChild(el('span', null, 'Tables: ' + s.table_count));
                    g.appendChild(el('span', null, 'Staff: ' + s.assigned_staff));
                    g.appendChild(el('span', null, 'Bundles: ' + s.current_bundles));
                    g.appendChild(el('span', null, 'Docs: ' + s.separate_documents));
                    c.appendChild(g);
                    var bar = el('div', { className: 'mon-toolbar' });
                    bar.appendChild(el('button', { type: 'button', className: 'mon-btn mon-btn-sm mon-btn-primary', 'data-open-section-bundles': String(s.section_id), 'data-court-id': mcid, 'data-label': res.data.court.court_name + ' > ' + s.section_name }, 'Bundles'));
                    bar.appendChild(el('button', { type: 'button', className: 'mon-btn mon-btn-sm', 'data-open-section-docs': String(s.section_id), 'data-court-id': mcid, 'data-label': res.data.court.court_name + ' > ' + s.section_name }, 'Docs'));
                    bar.appendChild(el('button', { type: 'button', className: 'mon-btn mon-btn-sm', 'data-open-section-tables': String(s.section_id), 'data-court-id': mcid, 'data-label': res.data.court.court_name + ' > ' + s.section_name }, 'Tables'));
                    c.appendChild(bar);
                    drawerBody.appendChild(c);
                });
                backdrop.hidden = false;
                document.body.style.overflow = 'hidden';
            });
            return;
        }

        if (target.hasAttribute('data-open-section-bundles')) {
            state.drawerSearch = '';
            state.drawerStatus = '';
            openDrawer('bundles', 'Section Bundles', target.getAttribute('data-label'), {
                section_id: target.getAttribute('data-open-section-bundles'),
                court_id: target.getAttribute('data-court-id') || ''
            }, 1);
            return;
        }

        if (target.hasAttribute('data-open-section-docs')) {
            state.drawerSearch = '';
            openDrawer('documents', 'Section Separate Documents', target.getAttribute('data-label'), {
                section_id: target.getAttribute('data-open-section-docs'),
                court_id: target.getAttribute('data-court-id') || ''
            }, 1);
            return;
        }

        if (target.hasAttribute('data-open-section-tables')) {
            openDrawer('tables', 'Physical Work Tables', target.getAttribute('data-label'), {
                section_id: target.getAttribute('data-open-section-tables'),
                court_id: target.getAttribute('data-court-id') || ''
            }, 1);
            return;
        }

        if (target.hasAttribute('data-open-table-bundles')) {
            state.drawerSearch = '';
            state.drawerStatus = '';
            openDrawer('bundles', 'Work Table Bundles', target.getAttribute('data-label'), {
                section_id: target.getAttribute('data-section-id'),
                table_id: target.getAttribute('data-open-table-bundles')
            }, 1);
            return;
        }

        if (target.hasAttribute('data-open-table-docs')) {
            state.drawerSearch = '';
            openDrawer('documents', 'Work Table Separate Documents', target.getAttribute('data-label'), {
                section_id: target.getAttribute('data-section-id'),
                table_id: target.getAttribute('data-open-table-docs')
            }, 1);
            return;
        }

        if (target.hasAttribute('data-open-bundle-detail')) {
            openDrawer('bundle_detail', 'Bundle Details (Read-Only)', 'Case & Movement Record', {
                bundle_id: target.getAttribute('data-open-bundle-detail')
            }, 1);
        }
    });

    if (drawerClose) {
        drawerClose.addEventListener('click', closeDrawer);
    }
    if (backdrop) {
        backdrop.addEventListener('click', function (ev) {
            if (ev.target === backdrop) {
                closeDrawer();
            }
        });
    }
    document.addEventListener('keydown', function (ev) {
        if (ev.key === 'Escape' && state.drawerOpen) {
            closeDrawer();
        }
    });

    // Global Case Search
    function runGlobalSearch(page) {
        var q = gsInput ? gsInput.value.trim() : '';
        if (!q) {
            gsResults.hidden = true;
            clearEl(gsResults);
            return;
        }
        gsResults.hidden = false;
        clearEl(gsResults);
        gsResults.appendChild(el('div', { className: 'mon-empty' }, 'Searching across all configured courts...'));
        fetchJson({ action: 'search', q: q, page: page || 1, page_size: 10 }).then(function (res) {
            clearEl(gsResults);
            var d = res.data;
            if (!d.items || d.items.length === 0) {
                gsResults.appendChild(el('div', { className: 'mon-empty' }, 'No matching case bundles found for "' + q + '".'));
                return;
            }
            var wrap = el('div', { className: 'mon-table-wrap' });
            var tbl = el('table', { className: 'mon-table' });
            var head = el('thead');
            var hr = el('tr');
            ['Temp Case No', 'Permanent Case No', 'Bundle Ref', 'Original → Responsible Court', 'Current Location', 'Status', 'Last Movement (IST)', 'Action'].forEach(function (h) {
                hr.appendChild(el('th', null, h));
            });
            head.appendChild(hr);
            tbl.appendChild(head);
            var tb = el('tbody');
            d.items.forEach(function (item) {
                var r = el('tr');
                r.appendChild(el('td', { className: 'mon-muted-mono' }, item.temporary_case_number));
                var tp = el('td');
                tp.appendChild(permBadge(item.permanent_case_number));
                r.appendChild(tp);
                r.appendChild(el('td', { className: 'mon-muted-mono' }, item.bundle_reference_number));
                r.appendChild(el('td', null, item.original_court_name + ' → ' + item.current_court_name));
                var loc = item.movement_status === 'IN_TRANSIT'
                    ? 'From: ' + item.source_label + ' → To: ' + item.destination_label
                    : item.current_section_name + (item.current_table_name !== '—' ? ' (' + item.current_table_name + ')' : '');
                r.appendChild(el('td', null, loc));
                var tst = el('td');
                tst.appendChild(statusBadge(item.movement_status));
                r.appendChild(tst);
                r.appendChild(el('td', { className: 'mon-muted-mono' }, item.last_movement_ist));
                var ta = el('td');
                ta.appendChild(el('button', { type: 'button', className: 'mon-btn mon-btn-sm', 'data-open-bundle-detail': String(item.bundle_id) }, 'Details'));
                r.appendChild(ta);
                tb.appendChild(r);
            });
            tbl.appendChild(tb);
            wrap.appendChild(tbl);
            gsResults.appendChild(wrap);
        }).catch(function () {
            clearEl(gsResults);
            gsResults.appendChild(el('div', { className: 'mon-empty' }, 'Unable to complete search right now.'));
        });
    }

    if (gsForm) {
        gsForm.addEventListener('submit', function (ev) {
            ev.preventDefault();
            runGlobalSearch(1);
        });
    }
    if (gsClear) {
        gsClear.addEventListener('click', function () {
            if (gsInput) { gsInput.value = ''; }
            gsResults.hidden = true;
            clearEl(gsResults);
        });
    }

    // Court Filters
    var searchTimer = null;
    if (courtSearchInput) {
        courtSearchInput.addEventListener('input', function () {
            state.courtSearch = courtSearchInput.value.trim();
            clearTimeout(searchTimer);
            searchTimer = setTimeout(function () { refreshDashboard(true); }, 250);
        });
    }
    if (courtStatusSelect) {
        courtStatusSelect.addEventListener('change', function () {
            state.courtStatus = courtStatusSelect.value;
            refreshDashboard(true);
        });
    }
    if (refreshBtn) {
        refreshBtn.addEventListener('click', function () {
            refreshDashboard(true);
        });
    }

    // 30-second Auto-Refresh (pauses when browser tab is hidden)
    function startPolling() {
        stopPolling();
        state.pollTimer = setInterval(function () {
            if (!document.hidden) {
                refreshDashboard(false);
            }
        }, 30000);
    }

    function stopPolling() {
        if (state.pollTimer !== null) {
            clearInterval(state.pollTimer);
            state.pollTimer = null;
        }
    }

    document.addEventListener('visibilitychange', function () {
        if (!document.hidden) {
            refreshDashboard(false);
        }
    });

    // Initial mobile cards sync + start polling
    fetchJson({ action: 'courts', q: '', status: 'all' }).then(function (res) {
        renderCourts(res.courts || []);
    }).catch(function () {});
    startPolling();
})();

/**
 * JUDICIAL TRACK — Super Admin District-Wide Monitoring Dashboard Controller (UI Phase 03.1)
 * Strictly Vanilla JS, CSP script-src 'self' compliant, XSS-safe DOM rendering.
 * Features:
 * - 30-second auto-refresh (pauses when tab is hidden, preserves state & active tab)
 * - Global case search with pagination
 * - Expandable court -> section -> work table hierarchy
 * - Single controlled slide-over drawer (full-screen on mobile) with Back stack & scroll restore
 * - Status-specific bundle list columns (Custody, In Transit, Stored, External Dispatch)
 * - Responsive stacked mobile cards inside drawer & tracker
 * - Tabbed Bundle Details (Overview / Documents / Movement History vertical timeline)
 * - Filtered Excel (.xlsx) & PDF (.pdf) exports (all matching records across pagination)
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
        drawerOpen: false,
        drawerMode: '', // 'bundles' | 'documents' | 'tables' | 'bundle_detail' | 'sections_mobile'
        drawerTitle: '',
        drawerContext: '',
        drawerParams: {},
        drawerPage: 1,
        drawerPageSize: 25,
        drawerSearch: '',
        drawerStatus: '',
        drawerHistory: [], // stack of previous drawer views with scroll positions
        detailTab: 'overview', // 'overview' | 'documents' | 'history'
        timelineSort: 'desc', // 'desc' | 'asc'
        lastDetailData: null,
        lastFocus: null,
        pollTimer: null,
        pollBusy: false,
        requestSeq: 0,
    };

    var updatedEl = document.getElementById('mon-last-updated');
    var staleBanner = document.getElementById('mon-stale-banner');
    var refreshBtn = document.getElementById('mon-refresh-btn');
    var refreshLabel = refreshBtn ? refreshBtn.querySelector('.mon-refresh-label') : null;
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
    var drawerTitleEl = document.getElementById('mon-drawer-title');
    var drawerContextEl = document.getElementById('mon-drawer-context');
    var drawerReadonlyEl = document.getElementById('mon-drawer-readonly');
    var drawerBackBtn = document.getElementById('mon-drawer-back');
    var drawerBackLabel = document.getElementById('mon-drawer-back-label');
    var drawerClose = document.getElementById('mon-drawer-close');
    var drawerToolbar = document.getElementById('mon-drawer-toolbar');
    var drawerBody = document.getElementById('mon-drawer-body');
    var drawerFoot = document.getElementById('mon-drawer-foot');

    var SVG_NS = 'http://www.w3.org/2000/svg';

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

    function svgIcon(paths, size) {
        var sz = size || 16;
        var svg = document.createElementNS(SVG_NS, 'svg');
        svg.setAttribute('viewBox', '0 0 24 24');
        svg.setAttribute('width', String(sz));
        svg.setAttribute('height', String(sz));
        svg.setAttribute('fill', 'none');
        svg.setAttribute('aria-hidden', 'true');
        paths.forEach(function (d) {
            var p = document.createElementNS(SVG_NS, 'path');
            p.setAttribute('d', d);
            p.setAttribute('stroke', 'currentColor');
            p.setAttribute('stroke-width', '1.85');
            p.setAttribute('stroke-linecap', 'round');
            p.setAttribute('stroke-linejoin', 'round');
            svg.appendChild(p);
        });
        return svg;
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
        return el('strong', { className: 'mon-perm-code' }, val);
    }

    function humanDocStatus(code) {
        var map = {
            'IN_BUNDLE': 'Present in Bundle',
            'RETURNED_TO_BUNDLE': 'Present in Bundle',
            'DETACHED_AT_SECTION': 'Separately Issued',
            'DETACHED_IN_TRANSIT': 'In Transit',
            'RETURNED_PENDING_REINSERTION': 'Pending Reinsertion',
            'ARCHIVED': 'Archived',
            'MISSING_REPORTED': 'Missing Reported'
        };
        return map[code] || code;
    }

    function humanMoveStatus(code) {
        var map = {
            'RECEIVED': 'Received',
            'IN_TRANSIT': 'In Transit',
            'STORED': 'Stored',
            'DISPATCHED_EXTERNAL': 'External Dispatch',
            'DISPATCHED': 'Dispatched'
        };
        return map[code] || code;
    }

    function statusBadge(status, labelOverride) {
        var cls = 'mon-badge mon-badge-navy';
        if (status === 'RECEIVED' || status === 'STORED' || status === 'Active' || status === 'IN_BUNDLE' || status === 'RETURNED_TO_BUNDLE') {
            cls = 'mon-badge mon-badge-active';
        } else if (status === 'IN_TRANSIT' || status === 'DETACHED_IN_TRANSIT') {
            cls = 'mon-badge mon-badge-info';
        } else if (status === 'DISPATCHED_EXTERNAL' || status === 'RETURNED_PENDING_REINSERTION' || status === 'DETACHED_AT_SECTION') {
            cls = 'mon-badge mon-badge-amber';
        } else if (status === 'Inactive' || status === 'MISSING_REPORTED') {
            cls = 'mon-badge mon-badge-inactive';
        }
        return el('span', { className: cls }, labelOverride || humanMoveStatus(status));
    }

    function caseIdentityCell(tempNo, permNo, bundleRef) {
        var box = el('div', { className: 'mon-cell-stack' });
        var top = el('div', { className: 'mon-cell-primary' });
        top.appendChild(permBadge(permNo));
        box.appendChild(top);
        box.appendChild(el('div', { className: 'mon-cell-sub' }, 'Temp. ' + tempNo));
        if (bundleRef) {
            box.appendChild(el('div', { className: 'mon-cell-mono' }, bundleRef));
        }
        return box;
    }

    function locationCell(courtName, sectionName, tableName) {
        var box = el('div', { className: 'mon-cell-stack' });
        box.appendChild(el('div', { className: 'mon-cell-primary' }, courtName || '—'));
        if (sectionName && sectionName !== '—') {
            box.appendChild(el('div', { className: 'mon-cell-sub' }, sectionName));
        }
        if (tableName && tableName !== '—') {
            var tblLbl = tableName === 'No Work Table' ? 'Section Custody' : tableName;
            box.appendChild(el('div', { className: 'mon-cell-tertiary' }, tblLbl));
        }
        return box;
    }

    function updateDistrictExportLinks() {
        var q = buildQuery({ type: 'district_summary', format: 'xlsx', q: state.courtSearch, status: state.courtStatus });
        var qPdf = buildQuery({ type: 'district_summary', format: 'pdf', q: state.courtSearch, status: state.courtStatus });
        if (exportXlsx) { exportXlsx.href = exportUrl + '?' + q; }
        if (exportPdf) { exportPdf.href = exportUrl + '?' + qPdf; }
    }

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
        if (refreshBtn) {
            refreshBtn.classList.add('is-refreshing');
            if (manual) {
                refreshBtn.disabled = true;
                if (refreshLabel) { refreshLabel.textContent = 'Refreshing...'; }
            }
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
                refreshBtn.classList.remove('is-refreshing');
                refreshBtn.disabled = false;
                if (refreshLabel) { refreshLabel.textContent = 'Refresh'; }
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
                    var tr = el('tr', { className: 'mon-court-row' + (isExp ? ' is-expanded' : ''), 'data-court-row': String(c.court_id) });

                    var tdName = el('td');
                    var cell = el('div', { className: 'mon-court-cell' });
                    var ico = el('span', { className: 'mon-level-ico', 'aria-hidden': 'true' });
                    ico.appendChild(svgIcon(['M3 10L12 4L21 10H3ZM5 10V18M9.5 10V18M14.5 10V18M19 10V18M3 19.5H21'], 16));
                    cell.appendChild(ico);
                    var tx = el('div');
                    tx.appendChild(el('strong', { className: 'mon-court-name' }, c.court_name));
                    tx.appendChild(el('div', { className: 'mon-muted-mono' }, c.court_code + ' · ' + c.assigned_staff + ' assigned staff'));
                    cell.appendChild(tx);
                    tdName.appendChild(cell);
                    tr.appendChild(tdName);

                    var tdSec = el('td');
                    tdSec.appendChild(el('span', { className: 'mon-num-pill' }, c.section_count));
                    tr.appendChild(tdSec);
                    var tdTbl = el('td');
                    tdTbl.appendChild(el('span', { className: 'mon-num-pill' }, c.table_count));
                    tr.appendChild(tdTbl);
                    var tdCases = el('td');
                    tdCases.appendChild(el('strong', null, c.total_cases));
                    tr.appendChild(tdCases);

                    var tdB = el('td');
                    tdB.appendChild(el('button', { type: 'button', className: 'mon-link-count', 'data-open-court-bundles': String(c.court_id), 'data-label': c.court_name }, c.bundles_in_custody));
                    tr.appendChild(tdB);

                    var tdD = el('td');
                    tdD.appendChild(el('button', { type: 'button', className: 'mon-link-count', 'data-open-court-docs': String(c.court_id), 'data-label': c.court_name }, c.separate_documents));
                    tr.appendChild(tdD);

                    var tdS = el('td');
                    tdS.appendChild(statusBadge(c.is_active ? 'Active' : 'Inactive', c.is_active ? 'Active' : 'Inactive'));
                    tr.appendChild(tdS);

                    var tdAct = el('td');
                    var btnTgl = el('button', { type: 'button', className: 'mon-btn mon-btn-sm' + (isExp ? ' is-open' : ''), 'data-toggle-court': String(c.court_id), 'aria-expanded': String(isExp) }, isExp ? 'Hide Sections' : 'View Sections');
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
                    head.appendChild(statusBadge(c.is_active ? 'Active' : 'Inactive', c.is_active ? 'Active' : 'Inactive'));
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

                    var acts = el('div', { className: 'mon-mcard-actions' });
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
        head.appendChild(el('strong', null, payload.court.court_name + ' — Sections (' + payload.subtotal_bundles + ' bundles · ' + payload.subtotal_docs + ' separate docs)'));
        var hActs = el('div', { className: 'mon-toolbar' });
        hActs.appendChild(el('a', { className: 'mon-btn mon-btn-sm', href: exportUrl + '?' + buildQuery({ type: 'sections', format: 'xlsx', court_id: courtId }) }, 'Excel'));
        hActs.appendChild(el('a', { className: 'mon-btn mon-btn-sm', href: exportUrl + '?' + buildQuery({ type: 'sections', format: 'pdf', court_id: courtId }) }, 'PDF'));
        hActs.appendChild(el('button', { type: 'button', className: 'mon-btn mon-btn-sm', 'data-toggle-court': String(courtId) }, 'Collapse'));
        head.appendChild(hActs);
        box.appendChild(head);

        var tbl = el('table', { className: 'mon-table mon-table-nested' });
        var thead = el('thead');
        var hr = el('tr');
        ['Section', 'Work Tables', 'Assigned Staff', 'Bundles', 'Separate Docs', 'Actions'].forEach(function (h) {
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
                var sr = el('tr', { className: 'mon-section-row' });
                var sCell = el('td');
                var sWrap = el('div', { className: 'mon-sec-cell' });
                var sIco = el('span', { className: 'mon-level-ico is-sec', 'aria-hidden': 'true' });
                sIco.appendChild(svgIcon(['M4 20V5.5A1.5 1.5 0 0 1 5.5 4H14A1.5 1.5 0 0 1 15.5 5.5V20M15.5 9.5H18A1.5 1.5 0 0 1 19.5 11V20M3 20H21'], 14));
                sWrap.appendChild(sIco);
                sWrap.appendChild(el('strong', null, s.section_name));
                sCell.appendChild(sWrap);
                sr.appendChild(sCell);

                sr.appendChild(el('td', null, s.table_count));
                sr.appendChild(el('td', null, s.assigned_staff));
                var tdCb = el('td');
                tdCb.appendChild(el('button', { type: 'button', className: 'mon-link-count', 'data-open-section-bundles': String(s.section_id), 'data-court-id': String(courtId), 'data-label': payload.court.court_name + ' › ' + s.section_name }, s.current_bundles));
                sr.appendChild(tdCb);
                var tdCd = el('td');
                tdCd.appendChild(el('button', { type: 'button', className: 'mon-link-count', 'data-open-section-docs': String(s.section_id), 'data-court-id': String(courtId), 'data-label': payload.court.court_name + ' › ' + s.section_name }, s.separate_documents));
                sr.appendChild(tdCd);
                var tdA = el('td');
                var bar = el('div', { className: 'mon-toolbar' });
                bar.appendChild(el('button', { type: 'button', className: 'mon-btn mon-btn-sm', 'data-open-section-tables': String(s.section_id), 'data-court-id': String(courtId), 'data-label': payload.court.court_name + ' › ' + s.section_name }, 'Work Tables'));
                bar.appendChild(el('button', { type: 'button', className: 'mon-btn mon-btn-sm', 'data-open-section-bundles': String(s.section_id), 'data-court-id': String(courtId), 'data-label': payload.court.court_name + ' › ' + s.section_name }, 'Bundles'));
                bar.appendChild(el('button', { type: 'button', className: 'mon-btn mon-btn-sm', 'data-open-section-docs': String(s.section_id), 'data-court-id': String(courtId), 'data-label': payload.court.court_name + ' › ' + s.section_name }, 'Docs'));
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

    // Drawer Management with History Stack & Scroll Restoration
    function syncDrawerHeader() {
        drawerTitleEl.textContent = state.drawerTitle;
        drawerContextEl.textContent = state.drawerContext || '';
        if (drawerReadonlyEl) {
            drawerReadonlyEl.hidden = state.drawerMode !== 'bundle_detail';
        }
        if (drawerBackBtn) {
            if (state.drawerHistory.length > 0) {
                var prev = state.drawerHistory[state.drawerHistory.length - 1];
                drawerBackBtn.hidden = false;
                if (drawerBackLabel) {
                    drawerBackLabel.textContent = prev.mode === 'bundles'
                        ? 'Back to Bundle List'
                        : (prev.mode === 'documents' ? 'Back to Documents' : 'Back');
                }
            } else {
                drawerBackBtn.hidden = true;
            }
        }
    }

    function openDrawer(mode, title, context, params, page, pushHistory) {
        if (!state.drawerOpen) {
            state.lastFocus = document.activeElement;
            state.drawerHistory = [];
        } else if (pushHistory) {
            state.drawerHistory.push({
                mode: state.drawerMode,
                title: state.drawerTitle,
                context: state.drawerContext,
                params: Object.assign({}, state.drawerParams),
                page: state.drawerPage,
                pageSize: state.drawerPageSize,
                search: state.drawerSearch,
                status: state.drawerStatus,
                scrollTop: drawerBody ? drawerBody.scrollTop : 0
            });
        }
        state.drawerOpen = true;
        state.drawerMode = mode;
        state.drawerTitle = title;
        state.drawerContext = context || '';
        state.drawerParams = params || {};
        state.drawerPage = page || 1;
        if (mode === 'bundle_detail') {
            state.detailTab = 'overview';
        }
        syncDrawerHeader();
        backdrop.hidden = false;
        document.body.classList.add('mon-drawer-lock');
        if (drawerClose) {
            drawerClose.focus();
        }
        loadDrawerContent(0);
    }

    function goDrawerBack() {
        if (state.drawerHistory.length === 0) {
            closeDrawer();
            return;
        }
        var prev = state.drawerHistory.pop();
        state.drawerMode = prev.mode;
        state.drawerTitle = prev.title;
        state.drawerContext = prev.context;
        state.drawerParams = prev.params;
        state.drawerPage = prev.page;
        state.drawerPageSize = prev.pageSize;
        state.drawerSearch = prev.search;
        state.drawerStatus = prev.status;
        syncDrawerHeader();
        loadDrawerContent(prev.scrollTop || 0);
    }

    function closeDrawer() {
        state.drawerOpen = false;
        state.drawerHistory = [];
        backdrop.hidden = true;
        document.body.classList.remove('mon-drawer-lock');
        if (state.lastFocus && typeof state.lastFocus.focus === 'function') {
            state.lastFocus.focus();
        }
    }

    function loadDrawerContent(restoreScroll) {
        clearEl(drawerBody);
        clearEl(drawerToolbar);
        clearEl(drawerFoot);
        drawerToolbar.hidden = true;
        drawerFoot.hidden = true;
        drawerBody.appendChild(el('div', { className: 'mon-empty' }, 'Loading...'));

        var done = function () {
            if (drawerBody && restoreScroll > 0) {
                drawerBody.scrollTop = restoreScroll;
            } else if (drawerBody) {
                drawerBody.scrollTop = 0;
            }
        };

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
                done();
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
                done();
            }).catch(function (err) {
                clearEl(drawerBody);
                drawerBody.appendChild(el('div', { className: 'mon-empty' }, err.message));
            });
        } else if (state.drawerMode === 'tables') {
            var tParams = Object.assign({ action: 'tables' }, state.drawerParams);
            fetchJson(tParams).then(function (res) {
                renderTablesDrawer(res.data);
                done();
            }).catch(function (err) {
                clearEl(drawerBody);
                drawerBody.appendChild(el('div', { className: 'mon-empty' }, err.message));
            });
        } else if (state.drawerMode === 'bundle_detail') {
            fetchJson({ action: 'bundle_detail', bundle_id: state.drawerParams.bundle_id }).then(function (res) {
                state.lastDetailData = res.data;
                renderBundleDetailDrawer(res.data);
                done();
            }).catch(function (err) {
                clearEl(drawerBody);
                drawerBody.appendChild(el('div', { className: 'mon-empty' }, err.message));
            });
        } else if (state.drawerMode === 'sections_mobile') {
            fetchJson({ action: 'sections', court_id: state.drawerParams.court_id }).then(function (res) {
                renderMobileSectionsDrawer(res.data, state.drawerParams.court_id);
                done();
            }).catch(function (err) {
                clearEl(drawerBody);
                drawerBody.appendChild(el('div', { className: 'mon-empty' }, err.message));
            });
        }
    }

    function renderMobileSectionsDrawer(payload, courtId) {
        clearEl(drawerBody);
        if (!payload.sections || payload.sections.length === 0) {
            drawerBody.appendChild(el('div', { className: 'mon-empty' }, 'No sections configured for this court.'));
            return;
        }
        payload.sections.forEach(function (s) {
            var c = el('div', { className: 'mon-mcard mon-mb-10' });
            c.appendChild(el('strong', null, s.section_name));
            var g = el('div', { className: 'mon-mcard-grid mon-mt-6' });
            g.appendChild(el('span', null, 'Tables: ' + s.table_count));
            g.appendChild(el('span', null, 'Staff: ' + s.assigned_staff));
            g.appendChild(el('span', null, 'Bundles: ' + s.current_bundles));
            g.appendChild(el('span', null, 'Docs: ' + s.separate_documents));
            c.appendChild(g);
            var bar = el('div', { className: 'mon-mcard-actions' });
            bar.appendChild(el('button', { type: 'button', className: 'mon-btn mon-btn-sm mon-btn-primary', 'data-open-section-bundles': String(s.section_id), 'data-court-id': String(courtId), 'data-label': payload.court.court_name + ' › ' + s.section_name }, 'Bundles'));
            bar.appendChild(el('button', { type: 'button', className: 'mon-btn mon-btn-sm', 'data-open-section-docs': String(s.section_id), 'data-court-id': String(courtId), 'data-label': payload.court.court_name + ' › ' + s.section_name }, 'Docs'));
            bar.appendChild(el('button', { type: 'button', className: 'mon-btn mon-btn-sm', 'data-open-section-tables': String(s.section_id), 'data-court-id': String(courtId), 'data-label': payload.court.court_name + ' › ' + s.section_name }, 'Tables'));
            c.appendChild(bar);
            drawerBody.appendChild(c);
        });
    }

    function renderDrawerPager(total, page, pageSize, totalPages) {
        drawerFoot.hidden = false;
        clearEl(drawerFoot);
        drawerFoot.appendChild(el('span', { className: 'mon-pager-info' }, 'Total: ' + total + ' · Page ' + page + ' of ' + Math.max(1, totalPages)));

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
            loadDrawerContent(0);
        });
        controls.appendChild(sel);

        var prev = el('button', { type: 'button', className: 'mon-btn mon-btn-sm' }, 'Prev');
        prev.disabled = page <= 1;
        prev.addEventListener('click', function () {
            state.drawerPage = Math.max(1, page - 1);
            loadDrawerContent(0);
        });
        var next = el('button', { type: 'button', className: 'mon-btn mon-btn-sm' }, 'Next');
        next.disabled = page >= totalPages;
        next.addEventListener('click', function () {
            state.drawerPage = page + 1;
            loadDrawerContent(0);
        });
        controls.appendChild(prev);
        controls.appendChild(next);
        drawerFoot.appendChild(controls);
    }

    // Status-Specific Bundle List Drawer (Desktop Table + Mobile Cards)
    function renderBundlesDrawer(data) {
        drawerToolbar.hidden = false;
        var sWrap = el('div', { className: 'mon-input-icon-wrap mon-drawer-search-wrap' });
        sWrap.appendChild(svgIcon(['M11 17.5A6.5 6.5 0 1 0 11 4.5A6.5 6.5 0 0 0 11 17.5Z', 'M16 16L20.5 20.5'], 16));
        sWrap.firstChild.setAttribute('class', 'mon-input-ico');
        var sInput = el('input', { type: 'search', className: 'mon-filter-input has-ico', placeholder: 'Search case no. or bundle ref.', value: state.drawerSearch, 'aria-label': 'Search case number or bundle reference' });
        sWrap.appendChild(sInput);

        var stSel = el('select', { className: 'mon-filter-select', 'aria-label': 'Filter by status' });
        [['', 'All Status'], ['RECEIVED', 'Received'], ['IN_TRANSIT', 'In Transit'], ['STORED', 'Stored'], ['DISPATCHED_EXTERNAL', 'External Dispatch']].forEach(function (pair) {
            var o = el('option', { value: pair[0] }, pair[1]);
            if (state.drawerStatus === pair[0]) { o.selected = true; }
            stSel.appendChild(o);
        });

        var applyFilter = function () {
            state.drawerSearch = sInput.value.trim();
            state.drawerStatus = stSel.value;
            state.drawerPage = 1;
            loadDrawerContent(0);
        };
        var applyBtn = el('button', { type: 'button', className: 'mon-btn mon-btn-sm mon-btn-primary' }, 'Filter');
        applyBtn.addEventListener('click', applyFilter);
        sInput.addEventListener('keydown', function (ev) {
            if (ev.key === 'Enter') { ev.preventDefault(); applyFilter(); }
        });

        var left = el('div', { className: 'mon-toolbar' });
        left.appendChild(sWrap);
        left.appendChild(stSel);
        left.appendChild(applyBtn);
        if (state.drawerSearch !== '' || state.drawerStatus !== '') {
            var resetBtn = el('button', { type: 'button', className: 'mon-btn mon-btn-sm' }, 'Reset');
            resetBtn.addEventListener('click', function () {
                state.drawerSearch = '';
                state.drawerStatus = '';
                state.drawerPage = 1;
                loadDrawerContent(0);
            });
            left.appendChild(resetBtn);
        }

        var expParams = Object.assign({ type: 'bundles', q: state.drawerSearch, status: state.drawerStatus }, state.drawerParams);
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

        var listMode = String(state.drawerParams.state || 'IN_SECTION_CUSTODY').toUpperCase();
        var wrap = el('div', { className: 'mon-table-wrap mon-desktop-only' });
        var tbl = el('table', { className: 'mon-table' });
        var thead = el('thead');
        var hr = el('tr');

        var headers;
        if (listMode === 'IN_TRANSIT') {
            headers = ['#', 'Case Identity', 'Source Court & Section', 'Intended Destination', 'Dispatched By / Time', 'Status', 'Action'];
        } else if (listMode === 'STORED') {
            headers = ['#', 'Case Identity', 'Court & Section', 'Storage Location', 'Stored Date', 'Action'];
        } else if (listMode === 'EXTERNAL_DISPATCH') {
            headers = ['#', 'Case Identity', 'Source Court & Section', 'External Destination', 'Dispatched By / Time', 'Status', 'Action'];
        } else {
            headers = ['#', 'Case Identity', 'Current Court & Section', 'Work Table', 'Docs', 'Status', 'Action'];
        }
        headers.forEach(function (h) { hr.appendChild(el('th', null, h)); });
        thead.appendChild(hr);
        tbl.appendChild(thead);

        var tb = el('tbody');
        var mobileList = el('div', { className: 'mon-mobile-cards mon-drawer-mcards' });

        data.items.forEach(function (b, idx) {
            var serial = ((data.page - 1) * data.page_size) + idx + 1;
            var tr = el('tr');
            tr.appendChild(el('td', null, serial));

            var tdCase = el('td');
            tdCase.appendChild(caseIdentityCell(b.temporary_case_number, b.permanent_case_number, b.bundle_reference_number));
            tr.appendChild(tdCase);

            if (listMode === 'IN_TRANSIT') {
                var tdSrc = el('td');
                tdSrc.appendChild(locationCell(b.source_court_name, b.source_section_name, null));
                tr.appendChild(tdSrc);

                var tdDst = el('td');
                tdDst.appendChild(locationCell(b.destination_court_name || b.destination_label, b.destination_section_name || 'Intended Destination', null));
                tr.appendChild(tdDst);

                var tdDisp = el('td');
                tdDisp.appendChild(el('div', { className: 'mon-cell-primary' }, b.dispatched_by || '—'));
                tdDisp.appendChild(el('div', { className: 'mon-cell-sub' }, b.dispatched_at_ist || '—'));
                tr.appendChild(tdDisp);

                var tdSt = el('td');
                tdSt.appendChild(statusBadge('IN_TRANSIT', 'In Transit'));
                tr.appendChild(tdSt);
            } else if (listMode === 'STORED') {
                var tdSC = el('td');
                tdSC.appendChild(locationCell(b.physical_court_name, b.current_section_name, null));
                tr.appendChild(tdSC);

                var tdLoc = el('td');
                tdLoc.appendChild(el('div', { className: 'mon-cell-primary' }, b.storage_location_label || '—'));
                tr.appendChild(tdLoc);

                tr.appendChild(el('td', { className: 'mon-cell-sub' }, b.stored_at_ist || '—'));
            } else if (listMode === 'EXTERNAL_DISPATCH') {
                var tdESrc = el('td');
                tdESrc.appendChild(locationCell(b.source_court_name, b.source_section_name, null));
                tr.appendChild(tdESrc);

                var tdExt = el('td');
                tdExt.appendChild(el('div', { className: 'mon-cell-primary' }, b.external_destination || 'Other'));
                tr.appendChild(tdExt);

                var tdEDisp = el('td');
                tdEDisp.appendChild(el('div', { className: 'mon-cell-primary' }, b.dispatched_by || '—'));
                tdEDisp.appendChild(el('div', { className: 'mon-cell-sub' }, b.dispatched_at_ist || '—'));
                tr.appendChild(tdEDisp);

                var tdESt = el('td');
                tdESt.appendChild(statusBadge('DISPATCHED_EXTERNAL', 'External Dispatch'));
                tr.appendChild(tdESt);
            } else {
                var tdLocC = el('td');
                tdLocC.appendChild(locationCell(b.physical_court_name, b.current_section_name, null));
                tr.appendChild(tdLocC);

                var tblLbl = (!b.current_table_name || b.current_table_name === 'No Work Table') ? 'Section Custody' : b.current_table_name;
                tr.appendChild(el('td', null, tblLbl));
                tr.appendChild(el('td', null, b.doc_count));

                var tdCSt = el('td');
                tdCSt.appendChild(statusBadge(b.movement_status));
                tr.appendChild(tdCSt);
            }

            var tdA = el('td');
            tdA.appendChild(el('button', { type: 'button', className: 'mon-btn mon-btn-sm mon-btn-primary', 'data-open-bundle-detail': String(b.bundle_id) }, 'Details'));
            tr.appendChild(tdA);
            tb.appendChild(tr);

            // Responsive Mobile Card
            var mc = el('div', { className: 'mon-mcard' });
            var mh = el('div', { className: 'mon-mcard-head' });
            mh.appendChild(caseIdentityCell(b.temporary_case_number, b.permanent_case_number, b.bundle_reference_number));
            mh.appendChild(statusBadge(b.tracking_category === 'STORED' ? 'STORED' : b.movement_status));
            mc.appendChild(mh);

            var mg = el('div', { className: 'mon-mcard-lines' });
            if (listMode === 'IN_TRANSIT') {
                mg.appendChild(el('div', { className: 'mon-mcard-line' }, 'From: ' + b.source_label));
                mg.appendChild(el('div', { className: 'mon-mcard-line' }, 'To (Intended): ' + b.destination_label));
                mg.appendChild(el('div', { className: 'mon-mcard-line mon-muted-mono' }, b.dispatched_by + ' · ' + b.dispatched_at_ist));
            } else if (listMode === 'STORED') {
                mg.appendChild(el('div', { className: 'mon-mcard-line' }, b.physical_court_name + ' · ' + b.current_section_name));
                mg.appendChild(el('div', { className: 'mon-mcard-line' }, 'Storage: ' + (b.storage_location_label || '—')));
                mg.appendChild(el('div', { className: 'mon-mcard-line mon-muted-mono' }, 'Stored: ' + (b.stored_at_ist || '—')));
            } else if (listMode === 'EXTERNAL_DISPATCH') {
                mg.appendChild(el('div', { className: 'mon-mcard-line' }, 'Source: ' + b.source_label));
                mg.appendChild(el('div', { className: 'mon-mcard-line' }, 'External: ' + (b.external_destination || 'Other')));
                mg.appendChild(el('div', { className: 'mon-mcard-line mon-muted-mono' }, b.dispatched_by + ' · ' + b.dispatched_at_ist));
            } else {
                var mTbl = (!b.current_table_name || b.current_table_name === 'No Work Table') ? 'Section Custody' : b.current_table_name;
                mg.appendChild(el('div', { className: 'mon-mcard-line' }, b.physical_court_name));
                mg.appendChild(el('div', { className: 'mon-mcard-line' }, b.current_section_name + ' · ' + mTbl));
                mg.appendChild(el('div', { className: 'mon-mcard-line mon-muted-mono' }, 'Documents: ' + b.doc_count));
            }
            mc.appendChild(mg);
            mc.appendChild(el('button', { type: 'button', className: 'mon-btn mon-btn-sm mon-btn-primary mon-w-full', 'data-open-bundle-detail': String(b.bundle_id) }, 'View Details'));
            mobileList.appendChild(mc);
        });

        tbl.appendChild(tb);
        wrap.appendChild(tbl);
        drawerBody.appendChild(wrap);
        drawerBody.appendChild(mobileList);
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
        var wrap = el('div', { className: 'mon-table-wrap mon-desktop-only' });
        var tbl = el('table', { className: 'mon-table' });
        var thead = el('thead');
        var hr = el('tr');
        ['Case Identity', 'Document & Type', 'Current Location', 'Status', 'History'].forEach(function (h) { hr.appendChild(el('th', null, h)); });
        thead.appendChild(hr);
        tbl.appendChild(thead);
        var tb = el('tbody');
        var mList = el('div', { className: 'mon-mobile-cards mon-drawer-mcards' });

        data.items.forEach(function (d) {
            var tr = el('tr');
            var tdCase = el('td');
            tdCase.appendChild(caseIdentityCell(d.temporary_case_number, d.permanent_case_number, d.bundle_reference_number));
            tr.appendChild(tdCase);

            var tdDoc = el('td');
            tdDoc.appendChild(el('div', { className: 'mon-cell-primary' }, d.document_title));
            tdDoc.appendChild(el('div', { className: 'mon-cell-sub' }, d.document_type_name));
            tr.appendChild(tdDoc);

            var tdLoc = el('td');
            tdLoc.appendChild(locationCell(d.current_court_name, d.current_section_name, d.current_table_name));
            tr.appendChild(tdLoc);

            var tdSt = el('td');
            tdSt.appendChild(statusBadge(d.physical_presence_status, humanDocStatus(d.physical_presence_status)));
            tr.appendChild(tdSt);

            var tdA = el('td');
            tdA.appendChild(el('button', { type: 'button', className: 'mon-btn mon-btn-sm', 'data-open-bundle-detail': String(d.bundle_id) }, 'Bundle'));
            tr.appendChild(tdA);
            tb.appendChild(tr);

            var mc = el('div', { className: 'mon-mcard' });
            var mh = el('div', { className: 'mon-mcard-head' });
            mh.appendChild(el('strong', null, d.document_title));
            mh.appendChild(statusBadge(d.physical_presence_status, humanDocStatus(d.physical_presence_status)));
            mc.appendChild(mh);
            mc.appendChild(el('div', { className: 'mon-mcard-line mon-muted-mono' }, d.document_type_name + ' · Temp. ' + d.temporary_case_number));
            mc.appendChild(el('div', { className: 'mon-mcard-line' }, d.current_court_name + ' · ' + d.current_section_name));
            mc.appendChild(el('button', { type: 'button', className: 'mon-btn mon-btn-sm mon-w-full', 'data-open-bundle-detail': String(d.bundle_id) }, 'View Parent Bundle'));
            mList.appendChild(mc);
        });
        tbl.appendChild(tb);
        wrap.appendChild(tbl);
        drawerBody.appendChild(wrap);
        drawerBody.appendChild(mList);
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
        ['Table Name', 'Code', 'Assigned Staff', 'Bundles', 'Separate Docs', 'Actions'].forEach(function (h) { hr.appendChild(el('th', null, h)); });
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
            bar.appendChild(el('button', { type: 'button', className: 'mon-btn mon-btn-sm mon-btn-primary', 'data-open-table-bundles': tid, 'data-section-id': String(data.section.section_id), 'data-label': data.section.section_name + ' › ' + t.table_name }, 'Bundles'));
            bar.appendChild(el('button', { type: 'button', className: 'mon-btn mon-btn-sm', 'data-open-table-docs': tid, 'data-section-id': String(data.section.section_id), 'data-label': data.section.section_name + ' › ' + t.table_name }, 'Docs'));
            tdA.appendChild(bar);
            tr.appendChild(tdA);
            tb.appendChild(tr);
        });
        tbl.appendChild(tb);
        wrap.appendChild(tbl);
        drawerBody.appendChild(wrap);
    }

    // Redesigned Tabbed Bundle Details Drawer
    function renderBundleDetailDrawer(data) {
        clearEl(drawerBody);

        // A. Highlighted Case Identity Summary
        var hero = el('div', { className: 'mon-detail-hero' });
        var heroLeft = el('div');
        var primaryNo = data.case.permanent_case_number || data.case.temporary_case_number;
        heroLeft.appendChild(el('div', { className: 'mon-detail-eyebrow' }, data.case.permanent_case_number ? 'Permanent Case Number' : 'Temporary Case Number (Permanent Not Assigned)'));
        heroLeft.appendChild(el('h3', { className: 'mon-detail-caseno' }, primaryNo));
        var meta = el('div', { className: 'mon-detail-meta-row' });
        if (data.case.permanent_case_number) {
            meta.appendChild(el('span', null, 'Temp. ' + data.case.temporary_case_number));
        } else {
            meta.appendChild(el('span', { className: 'mon-badge mon-badge-amber' }, 'Permanent: Not Assigned'));
        }
        meta.appendChild(el('span', { className: 'mon-muted-mono' }, 'Bundle: ' + data.case.bundle_reference_number));
        heroLeft.appendChild(meta);
        hero.appendChild(heroLeft);
        hero.appendChild(statusBadge(data.location.storage ? 'STORED' : data.location.movement_status));
        drawerBody.appendChild(hero);

        // B. Prominent Current Location Highlight Card
        var locCard = el('div', { className: 'mon-loc-card' });
        var locCls = 'mon-loc-pin';
        if (data.location.movement_status === 'IN_TRANSIT') {
            locCard.classList.add('is-transit');
        } else if (data.location.movement_status === 'DISPATCHED_EXTERNAL') {
            locCard.classList.add('is-external');
        } else if (data.location.storage) {
            locCard.classList.add('is-stored');
        }
        var pin = el('span', { className: locCls, 'aria-hidden': 'true' });
        pin.appendChild(svgIcon(['M12 21S19 14.8 19 9.5A7 7 0 0 0 5 9.5C5 14.8 12 21 12 21Z', 'M12 12A2.5 2.5 0 1 0 12 7A2.5 2.5 0 0 0 12 12Z'], 20));
        locCard.appendChild(pin);

        var locInfo = el('div', { className: 'mon-loc-body' });
        if (data.location.movement_status === 'IN_TRANSIT') {
            locInfo.appendChild(el('div', { className: 'mon-loc-kicker' }, 'Currently In Transit — Receipt Pending'));
            locInfo.appendChild(el('div', { className: 'mon-loc-primary' }, data.location.latest_source + ' → ' + data.location.latest_destination));
            locInfo.appendChild(el('div', { className: 'mon-loc-sub' }, 'Dispatched by ' + (data.location.latest_dispatched_by || '—') + ' · ' + (data.location.latest_dispatched_at || '—')));
        } else if (data.location.movement_status === 'DISPATCHED_EXTERNAL') {
            locInfo.appendChild(el('div', { className: 'mon-loc-kicker' }, 'Dispatched Externally'));
            locInfo.appendChild(el('div', { className: 'mon-loc-primary' }, data.location.latest_destination || 'Other'));
            locInfo.appendChild(el('div', { className: 'mon-loc-sub' }, 'Last Source: ' + data.location.latest_source + ' · ' + (data.location.latest_dispatched_at || '—')));
        } else if (data.location.storage) {
            locInfo.appendChild(el('div', { className: 'mon-loc-kicker' }, 'Confirmed Storage Location'));
            locInfo.appendChild(el('div', { className: 'mon-loc-primary' }, data.location.physical_court_name + ' · ' + data.location.current_section_name));
            locInfo.appendChild(el('div', { className: 'mon-loc-sub' }, data.location.storage.room + ' / ' + data.location.storage.rack + ' / ' + data.location.storage.shelf + ' / ' + data.location.storage.position));
        } else {
            var tblText = (!data.location.current_table_name || data.location.current_table_name === 'No Work Table') ? 'Section Custody' : data.location.current_table_name;
            locInfo.appendChild(el('div', { className: 'mon-loc-kicker' }, 'Current Confirmed Physical Location'));
            locInfo.appendChild(el('div', { className: 'mon-loc-primary' }, data.location.physical_court_name + ' · ' + data.location.current_section_name));
            locInfo.appendChild(el('div', { className: 'mon-loc-sub' }, tblText + ' · Received by ' + data.location.received_by + ' · ' + data.location.last_receipt_ist));
        }
        locCard.appendChild(locInfo);
        drawerBody.appendChild(locCard);

        // C. Accessible Tab Bar
        var tabList = el('div', { className: 'mon-tabs', role: 'tablist', 'aria-label': 'Bundle Details Sections' });
        var tabs = [
            { id: 'overview', label: 'Overview', paths: ['M4 5H20V19H4Z', 'M8 9H16M8 13H13'] },
            { id: 'documents', label: 'Documents (' + data.document_summary.total_registered + ')', paths: ['M7 3.5H14L18.5 8V20.5H7Z', 'M14 3.5V8H18.5'] },
            { id: 'history', label: 'Movement History (' + (data.movements ? data.movements.length : 0) + ')', paths: ['M12 7V12L15.5 14', 'M12 20.5A8.5 8.5 0 1 0 12 3.5A8.5 8.5 0 0 0 12 20.5Z'] }
        ];
        tabs.forEach(function (t, i) {
            var isSel = state.detailTab === t.id;
            var btn = el('button', {
                type: 'button',
                role: 'tab',
                id: 'mon-tab-' + t.id,
                'aria-selected': String(isSel),
                'aria-controls': 'mon-tabpanel-' + t.id,
                tabindex: isSel ? '0' : '-1',
                className: 'mon-tab' + (isSel ? ' is-active' : '')
            });
            btn.appendChild(svgIcon(t.paths, 15));
            btn.appendChild(el('span', null, t.label));
            btn.addEventListener('click', function () {
                state.detailTab = t.id;
                renderBundleDetailDrawer(data);
            });
            btn.addEventListener('keydown', function (ev) {
                if (ev.key === 'ArrowRight' || ev.key === 'ArrowLeft') {
                    ev.preventDefault();
                    var dir = ev.key === 'ArrowRight' ? 1 : -1;
                    var nextIdx = (i + dir + tabs.length) % tabs.length;
                    state.detailTab = tabs[nextIdx].id;
                    renderBundleDetailDrawer(data);
                    var nextEl = document.getElementById('mon-tab-' + state.detailTab);
                    if (nextEl) { nextEl.focus(); }
                }
            });
            tabList.appendChild(btn);
        });
        drawerBody.appendChild(tabList);

        var panel = el('div', {
            role: 'tabpanel',
            id: 'mon-tabpanel-' + state.detailTab,
            'aria-labelledby': 'mon-tab-' + state.detailTab,
            className: 'mon-tabpanel'
        });

        if (state.detailTab === 'overview') {
            renderOverviewTab(panel, data);
        } else if (state.detailTab === 'documents') {
            renderDocumentsTab(panel, data);
        } else {
            renderHistoryTab(panel, data);
        }
        drawerBody.appendChild(panel);
    }

    function addKvGroup(parent, heading, pairs) {
        var grp = el('div', { className: 'mon-kv-group' });
        grp.appendChild(el('h4', { className: 'mon-kv-title' }, heading));
        var dl = el('dl', { className: 'mon-kv-grid' });
        pairs.forEach(function (pair) {
            var item = el('div', { className: 'mon-kv-item' });
            item.appendChild(el('dt', null, pair[0]));
            var dd = el('dd');
            if (pair[1] instanceof Node) {
                dd.appendChild(pair[1]);
            } else {
                dd.textContent = (pair[1] !== null && pair[1] !== undefined && pair[1] !== '') ? String(pair[1]) : '—';
            }
            item.appendChild(dd);
            dl.appendChild(item);
        });
        grp.appendChild(dl);
        parent.appendChild(grp);
    }

    function renderOverviewTab(panel, data) {
        addKvGroup(panel, 'Case Information', [
            ['Temporary Case Number', data.case.temporary_case_number],
            ['Permanent Case Number', permBadge(data.case.permanent_case_number)],
            ['Bundle Reference', data.case.bundle_reference_number],
            ['Case Type', data.case.case_type],
            ['Registration Date', data.case.registration_date],
            ['Original Court', data.case.original_court_name],
            ['Current Responsible Court', data.case.responsible_court_name]
        ]);

        var tblName = (!data.location.current_table_name || data.location.current_table_name === 'No Work Table') ? 'Section Custody' : data.location.current_table_name;
        addKvGroup(panel, 'Physical Custody', [
            ['Physical Court', data.location.physical_court_name],
            ['Current Section', data.location.current_section_name],
            ['Current Work Table', tblName],
            ['Movement Status', statusBadge(data.location.movement_status)],
            ['Last Confirmed Receipt', data.location.last_receipt_ist],
            ['Received By', data.location.received_by]
        ]);

        if (data.location.storage) {
            addKvGroup(panel, 'Storage Information', [
                ['Storage Room', data.location.storage.room],
                ['Rack', data.location.storage.rack],
                ['Shelf', data.location.storage.shelf],
                ['Position', data.location.storage.position],
                ['Stored Date', data.location.storage.stored_at_ist || '—']
            ]);
        }
    }

    function renderDocumentsTab(panel, data) {
        var ds = el('div', { className: 'mon-doc-sum-grid' });
        [
            ['Total Registered', data.document_summary.total_registered, 'is-navy'],
            ['Present in Bundle', data.document_summary.present_in_bundle, 'is-green'],
            ['Separately Issued', data.document_summary.separately_issued, 'is-blue'],
            ['Pending Reinsertion', data.document_summary.pending_reinsertion, 'is-amber']
        ].forEach(function (card) {
            var it = el('div', { className: 'mon-doc-sum-card ' + card[2] });
            it.appendChild(el('span', { className: 'mon-doc-sum-lbl' }, card[0]));
            it.appendChild(el('strong', { className: 'mon-doc-sum-val' }, card[1]));
            ds.appendChild(it);
        });
        panel.appendChild(ds);

        if (!data.documents || data.documents.length === 0) {
            panel.appendChild(el('div', { className: 'mon-empty' }, 'No individual documents are registered in this bundle.'));
            return;
        }

        var wrap = el('div', { className: 'mon-table-wrap mon-desktop-only' });
        var tbl = el('table', { className: 'mon-table' });
        var thead = el('thead');
        var hr = el('tr');
        ['#', 'Document Name', 'Document Type', 'Current Physical Location', 'Status'].forEach(function (h) { hr.appendChild(el('th', null, h)); });
        thead.appendChild(hr);
        tbl.appendChild(thead);
        var tb = el('tbody');
        var mList = el('div', { className: 'mon-mobile-cards mon-drawer-mcards' });

        data.documents.forEach(function (doc, i) {
            var r = el('tr');
            r.appendChild(el('td', null, i + 1));
            r.appendChild(el('td', null, doc.document_title));
            r.appendChild(el('td', null, doc.document_type_name));
            r.appendChild(el('td', null, doc.location_label));
            var stTd = el('td');
            stTd.appendChild(statusBadge(doc.physical_presence_status, humanDocStatus(doc.physical_presence_status)));
            r.appendChild(stTd);
            tb.appendChild(r);

            var mc = el('div', { className: 'mon-mcard' });
            var mh = el('div', { className: 'mon-mcard-head' });
            mh.appendChild(el('strong', null, doc.document_title));
            mh.appendChild(statusBadge(doc.physical_presence_status, humanDocStatus(doc.physical_presence_status)));
            mc.appendChild(mh);
            mc.appendChild(el('div', { className: 'mon-mcard-line mon-muted-mono' }, doc.document_type_name));
            mc.appendChild(el('div', { className: 'mon-mcard-line' }, doc.location_label));
            mList.appendChild(mc);
        });
        tbl.appendChild(tb);
        wrap.appendChild(tbl);
        panel.appendChild(wrap);
        panel.appendChild(mList);
    }

    function renderHistoryTab(panel, data) {
        if (!data.movements || data.movements.length === 0) {
            panel.appendChild(el('div', { className: 'mon-empty' }, 'No physical movements recorded for this bundle yet.'));
            return;
        }

        var bar = el('div', { className: 'mon-tl-toolbar' });
        bar.appendChild(el('span', { className: 'mon-panel-sub' }, data.movements.length + ' recorded movement(s) in IST'));
        var sortBtn = el('button', { type: 'button', className: 'mon-btn mon-btn-sm' }, state.timelineSort === 'desc' ? 'Order: Newest First' : 'Order: Oldest First');
        sortBtn.addEventListener('click', function () {
            state.timelineSort = state.timelineSort === 'desc' ? 'asc' : 'desc';
            renderBundleDetailDrawer(data);
        });
        bar.appendChild(sortBtn);
        panel.appendChild(bar);

        var items = data.movements.slice();
        if (state.timelineSort === 'asc') {
            items.reverse();
        }

        var tl = el('ol', { className: 'mon-timeline' });
        items.forEach(function (mv) {
            var dotCls = 'mon-tl-dot';
            if (mv.status === 'RECEIVED') {
                dotCls += ' is-green';
            } else if (mv.status === 'IN_TRANSIT') {
                dotCls += ' is-blue';
            } else if (mv.status === 'DISPATCHED_EXTERNAL') {
                dotCls += ' is-amber';
            }

            var li = el('li', { className: 'mon-tl-item' });
            li.appendChild(el('span', { className: dotCls, 'aria-hidden': 'true' }));

            var card = el('div', { className: 'mon-tl-card' });
            var head = el('div', { className: 'mon-tl-head' });
            var route = el('div', { className: 'mon-tl-route' });
            var srcTxt = mv.is_inter_court_transfer ? (mv.source_court_name + ' · ' + mv.source_section_name) : mv.source_section_name;
            if (mv.source_table_name) { srcTxt += ' (' + mv.source_table_name + ')'; }
            var dstTxt = mv.destination_type === 'OTHER'
                ? mv.destination_label
                : (mv.is_inter_court_transfer ? (mv.destination_court_name + ' · ' + mv.destination_section_name) : mv.destination_section_name);
            if (mv.destination_table_name && mv.destination_type !== 'OTHER') { dstTxt += ' (' + mv.destination_table_name + ')'; }
            route.appendChild(el('strong', null, srcTxt));
            route.appendChild(el('span', { className: 'mon-tl-arrow', 'aria-hidden': 'true' }, '↓'));
            route.appendChild(el('strong', null, dstTxt));
            head.appendChild(route);

            var badges = el('div', { className: 'mon-tl-badges' });
            if (mv.is_inter_court_transfer) {
                badges.appendChild(el('span', { className: 'mon-badge mon-badge-info' }, 'Inter-Court Transfer'));
            }
            badges.appendChild(statusBadge(mv.status));
            head.appendChild(badges);
            card.appendChild(head);

            var meta = el('div', { className: 'mon-tl-meta' });
            meta.appendChild(el('div', null, 'Dispatched by: ' + mv.dispatched_by + ' · ' + mv.dispatched_at_ist));
            if (mv.received_at_ist && mv.received_at_ist !== 'Pending') {
                meta.appendChild(el('div', null, 'Received by: ' + mv.received_by + ' · ' + mv.received_at_ist));
            } else {
                meta.appendChild(el('div', { className: 'mon-tl-pending' }, 'Receipt: Pending confirmation'));
            }
            if (mv.remarks) {
                meta.appendChild(el('div', { className: 'mon-tl-remarks' }, 'Remarks: ' + mv.remarks));
            }
            card.appendChild(meta);
            li.appendChild(card);
            tl.appendChild(li);
        });
        panel.appendChild(tl);
    }

    // Delegated Click Handler for all interactive cards, rows & drawer buttons
    document.addEventListener('click', function (ev) {
        var target = ev.target.closest('button');
        if (!target) {
            return;
        }

        if (target.id === 'mon-drawer-back') {
            goDrawerBack();
            return;
        }

        if (target.hasAttribute('data-open-bundles-state')) {
            var bState = target.getAttribute('data-open-bundles-state');
            state.drawerSearch = '';
            state.drawerStatus = '';
            openDrawer('bundles', target.querySelector('.mon-track-title') ? target.querySelector('.mon-track-title').textContent : 'Physical Bundles', 'District-Wide Filter', { state: bState }, 1, false);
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
            openDrawer('bundles', 'Court Bundles in Custody', target.getAttribute('data-label'), { court_id: target.getAttribute('data-open-court-bundles') }, 1, false);
            return;
        }

        if (target.hasAttribute('data-open-court-docs')) {
            state.drawerSearch = '';
            openDrawer('documents', 'Separately Held Documents', target.getAttribute('data-label'), { court_id: target.getAttribute('data-open-court-docs') }, 1, false);
            return;
        }

        if (target.hasAttribute('data-open-court-sections-drawer')) {
            var mcid = target.getAttribute('data-open-court-sections-drawer');
            openDrawer('sections_mobile', 'Sections', target.getAttribute('data-label'), { court_id: mcid }, 1, false);
            return;
        }

        if (target.hasAttribute('data-open-section-bundles')) {
            state.drawerSearch = '';
            state.drawerStatus = '';
            openDrawer('bundles', 'Section Bundles', target.getAttribute('data-label'), {
                section_id: target.getAttribute('data-open-section-bundles'),
                court_id: target.getAttribute('data-court-id') || ''
            }, 1, state.drawerOpen);
            return;
        }

        if (target.hasAttribute('data-open-section-docs')) {
            state.drawerSearch = '';
            openDrawer('documents', 'Section Separate Documents', target.getAttribute('data-label'), {
                section_id: target.getAttribute('data-open-section-docs'),
                court_id: target.getAttribute('data-court-id') || ''
            }, 1, state.drawerOpen);
            return;
        }

        if (target.hasAttribute('data-open-section-tables')) {
            openDrawer('tables', 'Physical Work Tables', target.getAttribute('data-label'), {
                section_id: target.getAttribute('data-open-section-tables'),
                court_id: target.getAttribute('data-court-id') || ''
            }, 1, state.drawerOpen);
            return;
        }

        if (target.hasAttribute('data-open-table-bundles')) {
            state.drawerSearch = '';
            state.drawerStatus = '';
            openDrawer('bundles', 'Work Table Bundles', target.getAttribute('data-label'), {
                section_id: target.getAttribute('data-section-id'),
                table_id: target.getAttribute('data-open-table-bundles')
            }, 1, state.drawerOpen);
            return;
        }

        if (target.hasAttribute('data-open-table-docs')) {
            state.drawerSearch = '';
            openDrawer('documents', 'Work Table Separate Documents', target.getAttribute('data-label'), {
                section_id: target.getAttribute('data-section-id'),
                table_id: target.getAttribute('data-open-table-docs')
            }, 1, state.drawerOpen);
            return;
        }

        if (target.hasAttribute('data-open-bundle-detail')) {
            openDrawer('bundle_detail', 'Bundle Details', 'Complete Case & Custody Record', {
                bundle_id: target.getAttribute('data-open-bundle-detail')
            }, 1, state.drawerOpen);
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
            if (state.drawerHistory.length > 0) {
                goDrawerBack();
            } else {
                closeDrawer();
            }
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
            var wrap = el('div', { className: 'mon-table-wrap mon-desktop-only' });
            var tbl = el('table', { className: 'mon-table' });
            var head = el('thead');
            var hr = el('tr');
            ['Case Identity', 'Current Court', 'Current Section & Table', 'Status', 'Last Movement (IST)', 'Action'].forEach(function (h) { hr.appendChild(el('th', null, h)); });
            head.appendChild(hr);
            tbl.appendChild(head);
            var tb = el('tbody');
            var mList = el('div', { className: 'mon-mobile-cards' });

            d.items.forEach(function (item) {
                var r = el('tr');
                var tdC = el('td');
                tdC.appendChild(caseIdentityCell(item.temporary_case_number, item.permanent_case_number, item.bundle_reference_number));
                r.appendChild(tdC);
                r.appendChild(el('td', null, item.current_court_name));
                var loc = item.movement_status === 'IN_TRANSIT'
                    ? 'From: ' + item.source_label + ' → To: ' + item.destination_label
                    : item.current_section_name + (item.current_table_name !== '—' && item.current_table_name !== 'No Work Table' ? ' · ' + item.current_table_name : ' · Section Custody');
                r.appendChild(el('td', null, loc));
                var tst = el('td');
                tst.appendChild(statusBadge(item.movement_status));
                r.appendChild(tst);
                r.appendChild(el('td', { className: 'mon-muted-mono' }, item.last_movement_ist));
                var ta = el('td');
                ta.appendChild(el('button', { type: 'button', className: 'mon-btn mon-btn-sm mon-btn-primary', 'data-open-bundle-detail': String(item.bundle_id) }, 'View Details'));
                r.appendChild(ta);
                tb.appendChild(r);

                var mc = el('div', { className: 'mon-mcard' });
                var mh = el('div', { className: 'mon-mcard-head' });
                mh.appendChild(caseIdentityCell(item.temporary_case_number, item.permanent_case_number, item.bundle_reference_number));
                mh.appendChild(statusBadge(item.movement_status));
                mc.appendChild(mh);
                mc.appendChild(el('div', { className: 'mon-mcard-line' }, item.current_court_name));
                mc.appendChild(el('div', { className: 'mon-mcard-line mon-muted-mono' }, loc));
                mc.appendChild(el('button', { type: 'button', className: 'mon-btn mon-btn-sm mon-btn-primary mon-w-full', 'data-open-bundle-detail': String(item.bundle_id) }, 'View Details'));
                mList.appendChild(mc);
            });
            tbl.appendChild(tb);
            wrap.appendChild(tbl);
            gsResults.appendChild(wrap);
            gsResults.appendChild(mList);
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

    fetchJson({ action: 'courts', q: '', status: 'all' }).then(function (res) {
        renderCourts(res.courts || []);
    }).catch(function () {});
    startPolling();
})();

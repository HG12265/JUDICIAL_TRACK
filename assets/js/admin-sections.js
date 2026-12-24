/**
 * JUDICIAL TRACK — Super Admin Section Management Controller (UI Phase 05)
 * Strictly Vanilla JS, CSP script-src 'self' compliant, XSS-safe DOM rendering.
 */
(function () {
    'use strict';

    var root = document.getElementById('sec-page');
    if (!root) {
        return;
    }

    var apiUrl = root.getAttribute('data-api-url') || '/admin/api/sections.php';
    var preselectCourt = root.getAttribute('data-preselect-court') || '';
    var reopenMode = root.getAttribute('data-reopen-drawer') || '';

    var formBackdrop = document.getElementById('sec-form-backdrop');
    var formTitle = document.getElementById('sec-form-drawer-title');
    var formSub = document.getElementById('sec-form-drawer-sub');
    var formEl = document.getElementById('sec-section-form');
    var formAction = document.getElementById('sec-form-action');
    var formSectionId = document.getElementById('sec-form-section-id');
    var formSubmit = document.getElementById('sec-form-submit');
    var formClose = document.getElementById('sec-form-close');
    var formCancel = document.getElementById('sec-form-cancel');

    var createOnlyBox = document.getElementById('sec-create-only-fields');
    var editReadonlyBox = document.getElementById('sec-edit-readonly-fields');
    var roCourt = document.getElementById('sec-ro-court');
    var roType = document.getElementById('sec-ro-type');
    var hiddenCourtLbl = document.getElementById('sec-form-court-label-hidden');
    var hiddenTypeLbl = document.getElementById('sec-form-type-label-hidden');

    var inCourt = document.getElementById('court_id');
    var inType = document.getElementById('section_type_id');
    var inName = document.getElementById('section_name');
    var inCode = document.getElementById('section_code');
    var regenBtn = document.getElementById('sec-regen-code');
    var codeHelp = document.getElementById('sec-code-help');

    var detailBackdrop = document.getElementById('sec-detail-backdrop');
    var detailBack = document.getElementById('sec-detail-back');
    var detailBackLabel = document.getElementById('sec-detail-back-label');
    var detailTitle = document.getElementById('sec-detail-title');
    var detailSub = document.getElementById('sec-detail-sub');
    var detailBody = document.getElementById('sec-detail-body');
    var detailClose = document.getElementById('sec-detail-close');
    var detailCloseBtn = document.getElementById('sec-detail-close-btn');
    var detailEditBtn = document.getElementById('sec-detail-edit-btn');

    var confirmBackdrop = document.getElementById('sec-confirm-backdrop');
    var confirmTitle = document.getElementById('sec-confirm-title');
    var confirmDesc = document.getElementById('sec-confirm-desc');
    var confirmSecId = document.getElementById('sec-confirm-section-id');
    var confirmTarget = document.getElementById('sec-confirm-target-status');
    var confirmSubmit = document.getElementById('sec-confirm-submit');
    var confirmCancel = document.getElementById('sec-confirm-cancel');

    var discardBackdrop = document.getElementById('sec-discard-backdrop');
    var discardStay = document.getElementById('sec-discard-stay');
    var discardConfirm = document.getElementById('sec-discard-confirm');

    var lastFocus = null;
    var initialFormSnapshot = '';
    var nameEdited = false;
    var codeEdited = false;
    var suggestSeq = 0;

    var currentDetailSection = null;
    var detailTab = 'overview';
    var detailStack = [];
    var activeDetailView = null;
    var returnToDetailAfterEdit = false;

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

    function fetchJson(params) {
        var qs = [];
        Object.keys(params).forEach(function (k) {
            if (params[k] !== undefined && params[k] !== null && params[k] !== '') {
                qs.push(encodeURIComponent(k) + '=' + encodeURIComponent(String(params[k])));
            }
        });
        return fetch(apiUrl + '?' + qs.join('&'), {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json' },
            cache: 'no-store'
        }).then(function (resp) {
            return resp.json().then(function (json) {
                if (!resp.ok || !json || !json.ok) {
                    throw new Error((json && json.message) ? json.message : 'Unable to load data.');
                }
                return json;
            });
        });
    }

    function lockBody() { document.body.classList.add('sec-lock'); }
    function syncBodyLock() {
        var anyOpen = (formBackdrop && !formBackdrop.hidden)
            || (detailBackdrop && !detailBackdrop.hidden)
            || (confirmBackdrop && !confirmBackdrop.hidden)
            || (discardBackdrop && !discardBackdrop.hidden);
        if (!anyOpen) { document.body.classList.remove('sec-lock'); }
    }

    function closeAllMenus() {
        document.querySelectorAll('.sec-more-menu').forEach(function (m) { m.hidden = true; });
        document.querySelectorAll('[data-more-toggle]').forEach(function (b) { b.setAttribute('aria-expanded', 'false'); });
    }

    function snapshotForm() {
        return JSON.stringify([inCourt ? inCourt.value : '', inType ? inType.value : '', inName ? inName.value : '', inCode ? inCode.value : '']);
    }

    function isFormDirty() {
        return formBackdrop && !formBackdrop.hidden && snapshotForm() !== initialFormSnapshot;
    }

    function requestSuggestion(forceCode) {
        if (formAction.value !== 'create_section' || !inCourt || !inType || !inCourt.value || !inType.value) {
            return;
        }
        var seq = ++suggestSeq;
        fetchJson({ action: 'suggest', court_id: inCourt.value, section_type_id: inType.value }).then(function (json) {
            if (seq !== suggestSeq || formAction.value !== 'create_section') {
                return;
            }
            if (!nameEdited && inName && json.data.section_name) {
                inName.value = json.data.section_name;
            }
            if ((forceCode || !codeEdited) && inCode && json.data.section_code) {
                inCode.value = json.data.section_code;
            }
        }).catch(function () {});
    }

    if (inCourt) { inCourt.addEventListener('change', function () { requestSuggestion(false); }); }
    if (inType) { inType.addEventListener('change', function () { requestSuggestion(false); }); }
    if (inName) { inName.addEventListener('input', function () { nameEdited = true; }); }
    if (inCode) { inCode.addEventListener('input', function () { codeEdited = true; }); }
    if (regenBtn) {
        regenBtn.addEventListener('click', function () {
            codeEdited = false;
            requestSuggestion(true);
        });
    }

    function openAddDrawer(preserveValues) {
        closeAllMenus();
        lastFocus = document.activeElement;
        returnToDetailAfterEdit = false;
        formTitle.textContent = 'Add Section';
        formSub.textContent = 'Create a section under a configured court.';
        formAction.value = 'create_section';
        formSectionId.value = '';
        formSubmit.textContent = 'Create Section';
        createOnlyBox.hidden = false;
        editReadonlyBox.hidden = true;
        inCourt.required = true;
        inType.required = true;
        if (regenBtn) { regenBtn.hidden = false; }
        if (codeHelp) { codeHelp.textContent = 'Automatically suggested. You can edit this code.'; }

        if (!preserveValues) {
            var errEl = document.getElementById('sec-form-error');
            if (errEl) { errEl.remove(); }
            nameEdited = false;
            codeEdited = false;
            inCourt.value = preselectCourt !== '0' ? preselectCourt : '';
            inType.value = '';
            inName.value = '';
            inCode.value = '';
        } else {
            nameEdited = inName.value.trim() !== '';
            codeEdited = inCode.value.trim() !== '';
        }
        initialFormSnapshot = snapshotForm();
        formBackdrop.hidden = false;
        lockBody();
        if (inCourt && !inCourt.value) { inCourt.focus(); } else if (inType) { inType.focus(); }
    }

    function openEditDrawer(data, preserveValues, fromDetail) {
        closeAllMenus();
        if (!fromDetail) { lastFocus = document.activeElement; }
        returnToDetailAfterEdit = Boolean(fromDetail);
        if (detailBackdrop) { detailBackdrop.hidden = true; }
        formTitle.textContent = 'Edit Section';
        formSub.textContent = data.name || '';
        formAction.value = 'update_section';
        formSectionId.value = String(data.id || '');
        formSubmit.textContent = 'Save Changes';
        createOnlyBox.hidden = true;
        editReadonlyBox.hidden = false;
        inCourt.required = false;
        inType.required = false;
        roCourt.textContent = data.courtLabel || '—';
        roType.textContent = data.typeLabel || '—';
        hiddenCourtLbl.value = data.courtLabel || '';
        hiddenTypeLbl.value = data.typeLabel || '';
        nameEdited = true;
        codeEdited = true;
        if (regenBtn) { regenBtn.hidden = true; }
        if (codeHelp) { codeHelp.textContent = 'Court and Section Type are read-only to protect workflow routing.'; }
        if (!preserveValues) {
            var errEl = document.getElementById('sec-form-error');
            if (errEl) { errEl.remove(); }
            inName.value = data.name || '';
            inCode.value = data.code || '';
        }
        initialFormSnapshot = snapshotForm();
        formBackdrop.hidden = false;
        lockBody();
        inName.focus();
    }

    function actuallyCloseFormDrawer() {
        formBackdrop.hidden = true;
        if (returnToDetailAfterEdit && currentDetailSection) {
            returnToDetailAfterEdit = false;
            detailBackdrop.hidden = false;
            lockBody();
            if (detailClose) { detailClose.focus(); }
            return;
        }
        syncBodyLock();
        if (lastFocus && typeof lastFocus.focus === 'function') { lastFocus.focus(); }
    }

    function requestCloseFormDrawer() {
        if (isFormDirty()) {
            discardBackdrop.hidden = false;
            if (discardStay) { discardStay.focus(); }
            return;
        }
        actuallyCloseFormDrawer();
    }

    // Context-aware Back Navigation Stack
    function syncDetailHeader() {
        if (detailBack) {
            if (detailStack.length > 0) {
                var prev = detailStack[detailStack.length - 1];
                detailBack.hidden = false;
                if (prev.type === 'section') {
                    detailBackLabel.textContent = 'Back to Section Details';
                } else if (prev.type === 'bundles') {
                    detailBackLabel.textContent = 'Back to Bundle List';
                } else if (prev.type === 'documents') {
                    detailBackLabel.textContent = 'Back to Document List';
                } else {
                    detailBackLabel.textContent = 'Back to Sections';
                }
            } else {
                detailBack.hidden = false;
                detailBackLabel.textContent = 'Back to Sections';
            }
        }
        if (detailEditBtn) {
            detailEditBtn.hidden = !activeDetailView || activeDetailView.type !== 'section';
        }
    }

    function pushDetailView(view) {
        if (activeDetailView) {
            activeDetailView.scrollTop = detailBody.scrollTop || 0;
            detailStack.push(activeDetailView);
        }
        activeDetailView = view;
        syncDetailHeader();
        loadActiveDetailView(0);
    }

    function popDetailView() {
        if (detailStack.length === 0) {
            closeDetailDrawer();
            return;
        }
        activeDetailView = detailStack.pop();
        syncDetailHeader();
        loadActiveDetailView(activeDetailView.scrollTop || 0);
    }

    function openDetailDrawer(sectionId) {
        closeAllMenus();
        lastFocus = document.activeElement;
        currentDetailSection = null;
        detailTab = 'overview';
        detailStack = [];
        activeDetailView = { type: 'section', sectionId: sectionId, scrollTop: 0 };
        detailEditBtn.disabled = true;
        detailBackdrop.hidden = false;
        lockBody();
        syncDetailHeader();
        if (detailClose) { detailClose.focus(); }
        loadActiveDetailView(0);
    }

    function openBundlesList(courtId, courtName, sectionId, sectionName, tableId) {
        closeAllMenus();
        if (!detailBackdrop.hidden && activeDetailView) {
            pushDetailView({ type: 'bundles', courtId: courtId, courtName: courtName, sectionId: sectionId, sectionName: sectionName, tableId: tableId || '' });
            return;
        }
        lastFocus = document.activeElement;
        detailStack = [];
        activeDetailView = { type: 'bundles', courtId: courtId, courtName: courtName, sectionId: sectionId, sectionName: sectionName, tableId: tableId || '', scrollTop: 0 };
        detailBackdrop.hidden = false;
        lockBody();
        syncDetailHeader();
        if (detailClose) { detailClose.focus(); }
        loadActiveDetailView(0);
    }

    function openDocsList(courtId, courtName, sectionId, sectionName, tableId) {
        closeAllMenus();
        if (!detailBackdrop.hidden && activeDetailView) {
            pushDetailView({ type: 'documents', courtId: courtId, courtName: courtName, sectionId: sectionId, sectionName: sectionName, tableId: tableId || '' });
            return;
        }
        lastFocus = document.activeElement;
        detailStack = [];
        activeDetailView = { type: 'documents', courtId: courtId, courtName: courtName, sectionId: sectionId, sectionName: sectionName, tableId: tableId || '', scrollTop: 0 };
        detailBackdrop.hidden = false;
        lockBody();
        syncDetailHeader();
        if (detailClose) { detailClose.focus(); }
        loadActiveDetailView(0);
    }

    function loadActiveDetailView(restoreScroll) {
        clearEl(detailBody);
        detailBody.appendChild(el('div', { className: 'sec-empty' }, 'Loading...'));
        var finishScroll = function () { detailBody.scrollTop = restoreScroll > 0 ? restoreScroll : 0; };

        if (activeDetailView.type === 'section') {
            detailTitle.textContent = 'Section Details';
            detailSub.textContent = 'View section configuration and current custody.';
            fetchJson({ action: 'details', section_id: activeDetailView.sectionId }).then(function (json) {
                var data = json.data;
                currentDetailSection = {
                    id: data.section.section_id,
                    name: data.section.section_name,
                    code: data.section.section_code,
                    courtLabel: data.section.court_name + ' (' + data.section.court_code + ')',
                    typeLabel: data.section.type_name
                };
                detailTitle.textContent = 'Section Details';
                detailSub.textContent = 'View section configuration and current custody.';
                detailEditBtn.disabled = false;
                renderSectionDetails(data);
                finishScroll();
            }).catch(function (err) {
                clearEl(detailBody);
                detailBody.appendChild(el('div', { className: 'sec-notice sec-notice-error' }, err.message));
            });
        } else if (activeDetailView.type === 'bundles') {
            detailTitle.textContent = activeDetailView.sectionName + ' — Physical Bundles';
            detailSub.textContent = activeDetailView.courtName;
            fetchJson({ action: 'section_bundles', court_id: activeDetailView.courtId, section_id: activeDetailView.sectionId, table_id: activeDetailView.tableId || '', page: 1, page_size: 50 }).then(function (json) {
                renderBundlesList(json.data);
                finishScroll();
            }).catch(function (err) {
                clearEl(detailBody);
                detailBody.appendChild(el('div', { className: 'sec-notice sec-notice-error' }, err.message));
            });
        } else if (activeDetailView.type === 'documents') {
            detailTitle.textContent = activeDetailView.sectionName + ' — Separate Documents';
            detailSub.textContent = activeDetailView.courtName;
            fetchJson({ action: 'section_documents', court_id: activeDetailView.courtId, section_id: activeDetailView.sectionId, table_id: activeDetailView.tableId || '', page: 1, page_size: 50 }).then(function (json) {
                renderDocumentsList(json.data);
                finishScroll();
            }).catch(function (err) {
                clearEl(detailBody);
                detailBody.appendChild(el('div', { className: 'sec-notice sec-notice-error' }, err.message));
            });
        } else if (activeDetailView.type === 'bundle_detail') {
            detailTitle.textContent = 'Bundle Details';
            detailSub.textContent = 'Read-only case & custody record';
            fetchJson({ action: 'bundle_detail', bundle_id: activeDetailView.bundleId }).then(function (json) {
                renderBundleDetail(json.data);
                finishScroll();
            }).catch(function (err) {
                clearEl(detailBody);
                detailBody.appendChild(el('div', { className: 'sec-notice sec-notice-error' }, err.message));
            });
        }
    }

    function permBadge(val) {
        return val ? el('strong', null, val) : el('span', { className: 'sec-badge is-amber' }, 'Not Assigned');
    }

    function renderSectionDetails(data) {
        clearEl(detailBody);
        var hero = el('div', { className: 'sec-det-hero' });
        var left = el('div');
        left.appendChild(el('h3', { className: 'sec-det-name' }, data.section.section_name));
        left.appendChild(el('div', { className: 'sec-det-meta' }, data.section.section_code + ' · ' + data.section.court_name + ' · ' + data.section.type_name));
        hero.appendChild(left);
        var badge = el('span', { className: 'sec-badge ' + (data.section.is_active ? 'is-active' : 'is-inactive') });
        badge.appendChild(el('span', { className: 'sec-dot', 'aria-hidden': 'true' }));
        badge.appendChild(document.createTextNode(data.section.is_active ? 'Active' : 'Inactive'));
        hero.appendChild(badge);
        detailBody.appendChild(hero);

        var stats = el('div', { className: 'sec-det-stats' });
        [
            ['Physical Work Tables', data.stats.table_count],
            ['Assigned Staff', data.stats.assigned_staff],
            ['Current Bundles', data.stats.bundle_count],
            ['Separate Documents', data.stats.separate_documents]
        ].forEach(function (pair) {
            var c = el('div', { className: 'sec-det-stat' });
            c.appendChild(el('span', null, pair[0]));
            c.appendChild(el('strong', null, pair[1]));
            stats.appendChild(c);
        });
        detailBody.appendChild(stats);

        var tabs = el('div', { className: 'sec-tabs', role: 'tablist', 'aria-label': 'Section details tabs' });
        [
            ['overview', 'Overview'],
            ['tables', 'Work Tables (' + data.stats.table_count + ')'],
            ['staff', 'Assigned Staff (' + data.staff.length + ')']
        ].forEach(function (t) {
            var btn = el('button', {
                type: 'button',
                role: 'tab',
                'aria-selected': String(detailTab === t[0]),
                className: 'sec-tab' + (detailTab === t[0] ? ' is-active' : '')
            }, t[1]);
            btn.addEventListener('click', function () {
                detailTab = t[0];
                renderSectionDetails(data);
            });
            tabs.appendChild(btn);
        });
        detailBody.appendChild(tabs);

        if (detailTab === 'overview') {
            var box = el('div', { className: 'sec-det-box' });
            box.appendChild(el('h4', { className: 'sec-det-box-title' }, 'Section Information'));
            var dl = el('dl', { className: 'sec-meta-grid' });
            [
                ['Section Name', data.section.section_name],
                ['Section Code', data.section.section_code],
                ['Section Type', data.section.type_name],
                ['Court Name', data.section.court_name],
                ['Court Code', data.section.court_code],
                ['Status', data.section.is_active ? 'Active' : 'Inactive'],
                ['Created Date', data.section.created_at_ist],
                ['Last Updated Date', data.section.updated_at_ist]
            ].forEach(function (pair) {
                var w = el('div');
                w.appendChild(el('dt', null, pair[0]));
                w.appendChild(el('dd', null, pair[1]));
                dl.appendChild(w);
            });
            box.appendChild(dl);
            var acts = el('div', { className: 'sec-det-actions' });
            acts.appendChild(el('button', { type: 'button', className: 'sec-btn sec-btn-sm sec-btn-primary', 'data-sec-bundles': String(data.section.section_id), 'data-court-id': String(data.section.court_id), 'data-court-name': data.section.court_name, 'data-section-name': data.section.section_name }, 'View Bundles'));
            acts.appendChild(el('button', { type: 'button', className: 'sec-btn sec-btn-sm', 'data-sec-docs': String(data.section.section_id), 'data-court-id': String(data.section.court_id), 'data-court-name': data.section.court_name, 'data-section-name': data.section.section_name }, 'View Documents'));
            box.appendChild(acts);
            detailBody.appendChild(box);
        } else if (detailTab === 'tables') {
            var realTables = [];
            var directCustody = null;
            (data.tables || []).forEach(function (t) {
                if (t.is_direct_section) {
                    directCustody = t;
                } else {
                    realTables.push(t);
                }
            });

            var tBox = el('div', { className: 'sec-det-box' });
            tBox.appendChild(el('h4', { className: 'sec-det-box-title' }, 'Physical Work Tables (' + data.stats.table_count + ')'));
            if (realTables.length === 0) {
                tBox.appendChild(el('div', { className: 'sec-empty' }, 'No physical work tables configured for this section.'));
            } else {
                var wrap = el('div', { className: 'sec-table-wrap' });
                var tbl = el('table', { className: 'sec-table' });
                var thead = el('thead');
                var hr = el('tr');
                ['Work Table', 'Code', 'Staff', 'Bundles', 'Docs', 'Status'].forEach(function (h) { hr.appendChild(el('th', null, h)); });
                thead.appendChild(hr);
                tbl.appendChild(thead);
                var tb = el('tbody');
                realTables.forEach(function (t) {
                    var tr = el('tr');
                    tr.appendChild(el('td', null, t.table_name));
                    tr.appendChild(el('td', { className: 'sec-mono' }, t.table_code || '—'));
                    tr.appendChild(el('td', null, t.assigned_staff_count));
                    var tdB = el('td');
                    if (parseInt(t.bundle_count, 10) > 0) {
                        tdB.appendChild(el('button', { type: 'button', className: 'sec-count-btn', 'data-sec-bundles': String(data.section.section_id), 'data-court-id': String(data.section.court_id), 'data-court-name': data.section.court_name, 'data-section-name': data.section.section_name + ' · ' + t.table_name, 'data-table-id': String(t.table_id) }, t.bundle_count));
                    } else {
                        tdB.appendChild(el('span', { className: 'sec-count-zero' }, '0'));
                    }
                    tr.appendChild(tdB);
                    var tdD = el('td');
                    if (parseInt(t.separate_documents, 10) > 0) {
                        tdD.appendChild(el('button', { type: 'button', className: 'sec-count-btn', 'data-sec-docs': String(data.section.section_id), 'data-court-id': String(data.section.court_id), 'data-court-name': data.section.court_name, 'data-section-name': data.section.section_name + ' · ' + t.table_name, 'data-table-id': String(t.table_id) }, t.separate_documents));
                    } else {
                        tdD.appendChild(el('span', { className: 'sec-count-zero' }, '0'));
                    }
                    tr.appendChild(tdD);
                    var tdS = el('td');
                    tdS.appendChild(el('span', { className: 'sec-badge ' + (t.is_active ? 'is-active' : 'is-inactive') }, t.is_active ? 'Active' : 'Inactive'));
                    tr.appendChild(tdS);
                    tb.appendChild(tr);
                });
                tbl.appendChild(tb);
                wrap.appendChild(tbl);
                tBox.appendChild(wrap);
            }

            if (directCustody && (parseInt(directCustody.bundle_count, 10) > 0 || parseInt(directCustody.separate_documents, 10) > 0)) {
                var dBox = el('div', { className: 'sec-direct-box' });
                var dInfo = el('div', { className: 'sec-direct-info' });
                dInfo.appendChild(el('strong', null, 'Direct Section Custody'));
                dInfo.appendChild(el('span', null, 'Held directly in this section without a physical work table'));
                dBox.appendChild(dInfo);
                var dCounts = el('div', { className: 'sec-direct-counts' });
                if (parseInt(directCustody.bundle_count, 10) > 0) {
                    var bCnt = parseInt(directCustody.bundle_count, 10);
                    dCounts.appendChild(el('button', {
                        type: 'button',
                        className: 'sec-btn sec-btn-sm sec-btn-primary',
                        'data-sec-bundles': String(data.section.section_id),
                        'data-court-id': String(data.section.court_id),
                        'data-court-name': data.section.court_name,
                        'data-section-name': data.section.section_name + ' · Direct Section Custody',
                        'data-table-id': 'DIRECT'
                    }, bCnt + (bCnt === 1 ? ' Bundle' : ' Bundles')));
                }
                if (parseInt(directCustody.separate_documents, 10) > 0) {
                    var dCnt = parseInt(directCustody.separate_documents, 10);
                    dCounts.appendChild(el('button', {
                        type: 'button',
                        className: 'sec-btn sec-btn-sm',
                        'data-sec-docs': String(data.section.section_id),
                        'data-court-id': String(data.section.court_id),
                        'data-court-name': data.section.court_name,
                        'data-section-name': data.section.section_name + ' · Direct Section Custody',
                        'data-table-id': 'DIRECT'
                    }, dCnt + (dCnt === 1 ? ' Document' : ' Documents')));
                }
                dBox.appendChild(dCounts);
                tBox.appendChild(dBox);
            }

            detailBody.appendChild(tBox);
        } else {
            var sBox = el('div', { className: 'sec-det-box' });
            sBox.appendChild(el('h4', { className: 'sec-det-box-title' }, 'Assigned Staff'));
            if (!data.staff || data.staff.length === 0) {
                sBox.appendChild(el('div', { className: 'sec-empty' }, 'No active staff are currently assigned to this section.'));
            } else {
                var sw = el('div', { className: 'sec-table-wrap' });
                var st = el('table', { className: 'sec-table' });
                var sh = el('thead');
                var shr = el('tr');
                ['Staff Name', 'Employee Code', 'Role', 'Level', 'Work Table', 'Status'].forEach(function (h) { shr.appendChild(el('th', null, h)); });
                sh.appendChild(shr);
                st.appendChild(sh);
                var sb = el('tbody');
                data.staff.forEach(function (u) {
                    var r = el('tr');
                    r.appendChild(el('td', null, u.full_name));
                    r.appendChild(el('td', { className: 'sec-mono' }, u.employee_code || '—'));
                    r.appendChild(el('td', null, u.role_name));
                    r.appendChild(el('td', null, u.assignment_scope));
                    r.appendChild(el('td', null, u.table_name));
                    var ts = el('td');
                    ts.appendChild(el('span', { className: 'sec-badge is-active' }, 'Active'));
                    r.appendChild(ts);
                    sb.appendChild(r);
                });
                st.appendChild(sb);
                sw.appendChild(st);
                sBox.appendChild(sw);
            }
            detailBody.appendChild(sBox);
        }
    }

    function renderBundlesList(data) {
        clearEl(detailBody);
        if (!data.items || data.items.length === 0) {
            detailBody.appendChild(el('div', { className: 'sec-empty' }, 'No bundles currently held in this section.'));
            return;
        }
        var wrap = el('div', { className: 'sec-drawer-list-wrap' });
        data.items.forEach(function (b) {
            var card = el('div', { className: 'sec-det-box' });
            var top = el('div', { className: 'sec-mcard-head' });
            var left = el('div', { className: 'sec-cell-stack' });
            left.appendChild(permBadge(b.permanent_case_number));
            left.appendChild(el('span', { className: 'sec-cell-sub' }, 'Temp. ' + b.temporary_case_number));
            left.appendChild(el('span', { className: 'sec-code' }, b.bundle_reference_number));
            top.appendChild(left);
            top.appendChild(el('span', { className: 'sec-badge ' + (b.movement_status === 'RECEIVED' ? 'is-active' : 'is-info') }, b.movement_status));
            card.appendChild(top);
            var tblLbl = (!b.current_table_name || b.current_table_name === 'No Work Table') ? 'Section Custody' : b.current_table_name;
            card.appendChild(el('div', { className: 'sec-cell-sub' }, b.physical_court_name + ' · ' + b.current_section_name + ' · ' + tblLbl + ' · Docs: ' + b.doc_count));
            var acts = el('div', { className: 'sec-mt-8' });
            acts.appendChild(el('button', { type: 'button', className: 'sec-btn sec-btn-sm sec-btn-primary', 'data-open-bundle': String(b.bundle_id) }, 'View Details'));
            card.appendChild(acts);
            wrap.appendChild(card);
        });
        detailBody.appendChild(wrap);
    }

    function renderDocumentsList(data) {
        clearEl(detailBody);
        if (!data.items || data.items.length === 0) {
            detailBody.appendChild(el('div', { className: 'sec-empty' }, 'No separately held documents in this section.'));
            return;
        }
        var wrap = el('div', { className: 'sec-drawer-list-wrap' });
        data.items.forEach(function (d) {
            var card = el('div', { className: 'sec-det-box' });
            var top = el('div', { className: 'sec-mcard-head' });
            var left = el('div', { className: 'sec-cell-stack' });
            left.appendChild(el('strong', null, d.document_title));
            left.appendChild(el('span', { className: 'sec-cell-sub' }, d.document_type_name + ' · Temp. ' + d.temporary_case_number));
            top.appendChild(left);
            top.appendChild(el('span', { className: 'sec-badge is-amber' }, d.physical_presence_status));
            card.appendChild(top);
            var acts = el('div', { className: 'sec-mt-8' });
            acts.appendChild(el('button', { type: 'button', className: 'sec-btn sec-btn-sm', 'data-open-bundle': String(d.bundle_id) }, 'View Parent Bundle'));
            card.appendChild(acts);
            wrap.appendChild(card);
        });
        detailBody.appendChild(wrap);
    }

    function renderBundleDetail(data) {
        clearEl(detailBody);
        var hero = el('div', { className: 'sec-det-hero' });
        var hLeft = el('div');
        hLeft.appendChild(el('h3', { className: 'sec-det-name' }, data.case.permanent_case_number || data.case.temporary_case_number));
        hLeft.appendChild(el('div', { className: 'sec-det-meta' }, 'Temp. ' + data.case.temporary_case_number + ' · ' + data.case.bundle_reference_number));
        hero.appendChild(hLeft);
        hero.appendChild(el('span', { className: 'sec-badge is-active' }, data.location.movement_status));
        detailBody.appendChild(hero);

        var locBox = el('div', { className: 'sec-det-box' });
        locBox.appendChild(el('h4', { className: 'sec-det-box-title' }, 'Current Physical Location'));
        var dl = el('dl', { className: 'sec-meta-grid' });
        var tblTxt = (!data.location.current_table_name || data.location.current_table_name === 'No Work Table') ? 'Section Custody' : data.location.current_table_name;
        [
            ['Physical Court', data.location.physical_court_name],
            ['Section', data.location.current_section_name],
            ['Work Table', tblTxt],
            ['Last Receipt', data.location.last_receipt_ist],
            ['Received By', data.location.received_by],
            ['Registered Documents', data.document_summary.total_registered]
        ].forEach(function (pair) {
            var w = el('div');
            w.appendChild(el('dt', null, pair[0]));
            w.appendChild(el('dd', null, pair[1]));
            dl.appendChild(w);
        });
        locBox.appendChild(dl);
        detailBody.appendChild(locBox);
    }

    function closeDetailDrawer() {
        detailBackdrop.hidden = true;
        currentDetailSection = null;
        detailStack = [];
        activeDetailView = null;
        returnToDetailAfterEdit = false;
        syncBodyLock();
        if (lastFocus && typeof lastFocus.focus === 'function') { lastFocus.focus(); }
    }

    function openStatusDialog(btn) {
        closeAllMenus();
        lastFocus = btn;
        var id = btn.getAttribute('data-toggle-status');
        var target = btn.getAttribute('data-target-status');
        var name = btn.getAttribute('data-section-name') || '';
        var code = btn.getAttribute('data-section-code') || '';
        var court = btn.getAttribute('data-court-name') || '';
        var actTbl = parseInt(btn.getAttribute('data-active-tables') || '0', 10);
        var actAsgn = parseInt(btn.getAttribute('data-active-assignments') || '0', 10);
        var bCnt = parseInt(btn.getAttribute('data-bundle-count') || '0', 10);
        var isDeact = target === '0';

        confirmSecId.value = id;
        confirmTarget.value = target;
        confirmTitle.textContent = isDeact ? 'Deactivate Section?' : 'Activate Section?';
        clearEl(confirmDesc);
        confirmDesc.appendChild(el('p', { className: 'sec-dialog-text' }, name + ' (' + code + ') — ' + court));

        if (isDeact) {
            var depTxt = 'Deactivating pauses operational use without deleting work tables, staff records, bundles, or movement history.';
            if (actTbl > 0 || actAsgn > 0 || bCnt > 0) {
                depTxt += ' Dependencies detected: ' + actTbl + ' active table(s), ' + actAsgn + ' active assignment(s), ' + bCnt + ' bundle(s). Server-side checks will block deactivation if active work tables or assignments remain.';
            }
            confirmDesc.appendChild(el('p', { className: 'sec-dialog-text' }, depTxt));
            confirmSubmit.textContent = 'Deactivate Section';
            confirmSubmit.className = 'sec-btn sec-btn-danger';
        } else {
            confirmDesc.appendChild(el('p', { className: 'sec-dialog-text' }, 'Activating restores this section as operational under its court.'));
            confirmSubmit.textContent = 'Activate Section';
            confirmSubmit.className = 'sec-btn sec-btn-primary';
        }
        confirmBackdrop.hidden = false;
        lockBody();
        confirmCancel.focus();
    }

    function closeConfirmDialog() {
        confirmBackdrop.hidden = true;
        syncBodyLock();
        if (lastFocus && typeof lastFocus.focus === 'function') { lastFocus.focus(); }
    }

    ['sec-open-add-btn', 'sec-empty-add-btn', 'sec-empty-court-add-btn'].forEach(function (id) {
        var b = document.getElementById(id);
        if (b) { b.addEventListener('click', function () { openAddDrawer(false); }); }
    });

    if (formClose) { formClose.addEventListener('click', requestCloseFormDrawer); }
    if (formCancel) { formCancel.addEventListener('click', requestCloseFormDrawer); }
    if (formBackdrop) { formBackdrop.addEventListener('click', function (ev) { if (ev.target === formBackdrop) { requestCloseFormDrawer(); } }); }
    if (formEl) {
        formEl.addEventListener('submit', function () {
            if (formSubmit) {
                formSubmit.disabled = true;
                formSubmit.textContent = formAction.value === 'update_section' ? 'Saving...' : 'Creating...';
            }
        });
    }

    if (detailBack) { detailBack.addEventListener('click', popDetailView); }
    if (detailClose) { detailClose.addEventListener('click', closeDetailDrawer); }
    if (detailCloseBtn) { detailCloseBtn.addEventListener('click', closeDetailDrawer); }
    if (detailBackdrop) { detailBackdrop.addEventListener('click', function (ev) { if (ev.target === detailBackdrop) { closeDetailDrawer(); } }); }
    if (detailEditBtn) {
        detailEditBtn.addEventListener('click', function () {
            if (currentDetailSection) { openEditDrawer(currentDetailSection, false, true); }
        });
    }

    if (confirmCancel) { confirmCancel.addEventListener('click', closeConfirmDialog); }
    if (confirmBackdrop) { confirmBackdrop.addEventListener('click', function (ev) { if (ev.target === confirmBackdrop) { closeConfirmDialog(); } }); }
    if (discardStay) { discardStay.addEventListener('click', function () { discardBackdrop.hidden = true; if (inName) { inName.focus(); } }); }
    if (discardConfirm) { discardConfirm.addEventListener('click', function () { discardBackdrop.hidden = true; actuallyCloseFormDrawer(); }); }

    var pageSizeSel = document.getElementById('sec-pagesize-select');
    if (pageSizeSel && pageSizeSel.form) {
        pageSizeSel.addEventListener('change', function () { pageSizeSel.form.submit(); });
    }

    document.addEventListener('click', function (ev) {
        var moreBtn = ev.target.closest('[data-more-toggle]');
        if (moreBtn) {
            ev.stopPropagation();
            var menu = moreBtn.parentElement ? moreBtn.parentElement.querySelector('.sec-more-menu') : null;
            var wasHidden = menu ? menu.hidden : true;
            closeAllMenus();
            if (menu && wasHidden) {
                menu.hidden = false;
                moreBtn.setAttribute('aria-expanded', 'true');
            }
            return;
        }
        if (!ev.target.closest('.sec-more-wrap')) { closeAllMenus(); }

        var viewBtn = ev.target.closest('[data-view-section]');
        if (viewBtn) { openDetailDrawer(viewBtn.getAttribute('data-view-section')); return; }

        var bBtn = ev.target.closest('[data-sec-bundles]');
        if (bBtn) {
            openBundlesList(bBtn.getAttribute('data-court-id'), bBtn.getAttribute('data-court-name'), bBtn.getAttribute('data-sec-bundles'), bBtn.getAttribute('data-section-name'), bBtn.getAttribute('data-table-id'));
            return;
        }

        var dBtn = ev.target.closest('[data-sec-docs]');
        if (dBtn) {
            openDocsList(dBtn.getAttribute('data-court-id'), dBtn.getAttribute('data-court-name'), dBtn.getAttribute('data-sec-docs'), dBtn.getAttribute('data-section-name'), dBtn.getAttribute('data-table-id'));
            return;
        }

        var openB = ev.target.closest('[data-open-bundle]');
        if (openB) {
            pushDetailView({ type: 'bundle_detail', bundleId: openB.getAttribute('data-open-bundle') });
            return;
        }

        var editBtn = ev.target.closest('[data-edit-section]');
        if (editBtn) {
            openEditDrawer({
                id: editBtn.getAttribute('data-edit-section'),
                courtLabel: editBtn.getAttribute('data-court-label'),
                typeLabel: editBtn.getAttribute('data-type-label'),
                name: editBtn.getAttribute('data-section-name'),
                code: editBtn.getAttribute('data-section-code')
            }, false, false);
            return;
        }

        var stBtn = ev.target.closest('[data-toggle-status]');
        if (stBtn) { openStatusDialog(stBtn); }
    });

    document.addEventListener('keydown', function (ev) {
        if (ev.key !== 'Escape') { return; }
        closeAllMenus();
        if (discardBackdrop && !discardBackdrop.hidden) { discardBackdrop.hidden = true; return; }
        if (confirmBackdrop && !confirmBackdrop.hidden) { closeConfirmDialog(); return; }
        if (formBackdrop && !formBackdrop.hidden) { requestCloseFormDrawer(); return; }
        if (detailBackdrop && !detailBackdrop.hidden) {
            if (detailStack.length > 0) { popDetailView(); } else { closeDetailDrawer(); }
        }
    });

    if (reopenMode === 'create') {
        openAddDrawer(true);
    } else if (reopenMode === 'edit') {
        openEditDrawer({
            id: formSectionId.value,
            courtLabel: hiddenCourtLbl.value,
            typeLabel: hiddenTypeLbl.value,
            name: inName.value,
            code: inCode.value
        }, true, false);
    }
})();

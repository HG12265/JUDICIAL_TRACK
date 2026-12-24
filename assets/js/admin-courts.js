/**
 * JUDICIAL TRACK — Super Admin Court Management Controller (UI Phase 04.1)
 * Strictly Vanilla JS, CSP script-src 'self' compliant, XSS-safe DOM rendering.
 * Handles:
 * - Simplified 2-field Add / Edit Court drawer (Official Court Name + Court Code)
 * - Automatic unique Court Code suggestion on Add (preserves manual edits; never overwrites on Edit)
 * - Unsaved-changes discard guard & duplicate-submit lock
 * - Read-only View Court Details drawer with clickable section-wise bundle & document drill-down
 * - Single controlled drawer Back stack: Court Details -> Section Bundles/Docs -> Bundle Details
 * - Accessible More Actions menu & Activation / Deactivation alertdialog
 */
(function () {
    'use strict';

    var root = document.getElementById('crt-page');
    if (!root) {
        return;
    }

    var apiUrl = root.getAttribute('data-api-url') || '/admin/api/courts.php';
    var reopenMode = root.getAttribute('data-reopen-drawer') || '';

    var formBackdrop = document.getElementById('crt-form-backdrop');
    var formTitle = document.getElementById('crt-form-drawer-title');
    var formSub = document.getElementById('crt-form-drawer-sub');
    var formEl = document.getElementById('crt-court-form');
    var formAction = document.getElementById('crt-form-action');
    var formCourtId = document.getElementById('crt-form-court-id');
    var formSubmit = document.getElementById('crt-form-submit');
    var formClose = document.getElementById('crt-form-close');
    var formCancel = document.getElementById('crt-form-cancel');

    var inName = document.getElementById('court_name');
    var inCode = document.getElementById('court_code');
    var codeHelp = document.getElementById('crt-code-help');

    var detailBackdrop = document.getElementById('crt-detail-backdrop');
    var detailBack = document.getElementById('crt-detail-back');
    var detailBackLabel = document.getElementById('crt-detail-back-label');
    var detailTitle = document.getElementById('crt-detail-title');
    var detailSub = document.getElementById('crt-detail-sub');
    var detailBody = document.getElementById('crt-detail-body');
    var detailClose = document.getElementById('crt-detail-close');
    var detailCloseBtn = document.getElementById('crt-detail-close-btn');
    var detailEditBtn = document.getElementById('crt-detail-edit-btn');

    var confirmBackdrop = document.getElementById('crt-confirm-backdrop');
    var confirmTitle = document.getElementById('crt-confirm-title');
    var confirmDesc = document.getElementById('crt-confirm-desc');
    var confirmCourtId = document.getElementById('crt-confirm-court-id');
    var confirmTarget = document.getElementById('crt-confirm-target-status');
    var confirmSubmit = document.getElementById('crt-confirm-submit');
    var confirmCancel = document.getElementById('crt-confirm-cancel');

    var discardBackdrop = document.getElementById('crt-discard-backdrop');
    var discardStay = document.getElementById('crt-discard-stay');
    var discardConfirm = document.getElementById('crt-discard-confirm');

    var lastFocus = null;
    var initialFormSnapshot = '';
    var codeManuallyEdited = false;
    var suggestTimer = null;
    var suggestSeq = 0;

    var currentDetailCourt = null;
    var returnToDetailAfterEdit = false;
    var detailStack = []; // history of views inside detail drawer
    var activeDetailView = null;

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

    function lockBody() {
        document.body.classList.add('crt-lock');
    }

    function syncBodyLock() {
        var anyOpen = (formBackdrop && !formBackdrop.hidden)
            || (detailBackdrop && !detailBackdrop.hidden)
            || (confirmBackdrop && !confirmBackdrop.hidden)
            || (discardBackdrop && !discardBackdrop.hidden);
        if (!anyOpen) {
            document.body.classList.remove('crt-lock');
        }
    }

    function closeAllMenus() {
        document.querySelectorAll('.crt-more-menu').forEach(function (m) {
            m.hidden = true;
        });
        document.querySelectorAll('[data-more-toggle]').forEach(function (b) {
            b.setAttribute('aria-expanded', 'false');
        });
    }

    function snapshotForm() {
        return JSON.stringify([
            inName ? inName.value : '',
            inCode ? inCode.value : ''
        ]);
    }

    function isFormDirty() {
        return formBackdrop && !formBackdrop.hidden && snapshotForm() !== initialFormSnapshot;
    }

    // Automatic Court Code Suggestion (Add Court only; preserves manual edits)
    function triggerCodeSuggestion() {
        if (!inName || !inCode || formAction.value !== 'create_court' || codeManuallyEdited) {
            return;
        }
        var nm = inName.value.trim();
        if (!nm) {
            inCode.value = '';
            return;
        }
        var seq = ++suggestSeq;
        clearTimeout(suggestTimer);
        suggestTimer = setTimeout(function () {
            fetchJson({ action: 'suggest_code', name: nm }).then(function (json) {
                if (seq === suggestSeq && formAction.value === 'create_court' && !codeManuallyEdited) {
                    inCode.value = json.court_code || '';
                }
            }).catch(function () {});
        }, 220);
    }

    if (inName) {
        inName.addEventListener('input', triggerCodeSuggestion);
    }
    if (inCode) {
        inCode.addEventListener('input', function () {
            codeManuallyEdited = true;
        });
    }

    function openAddDrawer(preserveValues) {
        closeAllMenus();
        lastFocus = document.activeElement;
        returnToDetailAfterEdit = false;
        codeManuallyEdited = Boolean(preserveValues && inCode.value.trim() !== '');
        formTitle.textContent = 'Add Court';
        formSub.textContent = 'Enter the official court name; the code is suggested automatically.';
        formAction.value = 'create_court';
        formCourtId.value = '';
        formSubmit.textContent = 'Create Court';
        if (codeHelp) {
            codeHelp.textContent = 'Automatically suggested. You can edit this code.';
        }
        if (!preserveValues) {
            var errEl = document.getElementById('crt-form-error');
            if (errEl) { errEl.remove(); }
            inName.value = '';
            inCode.value = '';
        }
        initialFormSnapshot = snapshotForm();
        formBackdrop.hidden = false;
        lockBody();
        inName.focus();
    }

    function openEditDrawer(data, preserveValues, fromDetail) {
        closeAllMenus();
        if (!fromDetail) {
            lastFocus = document.activeElement;
        }
        returnToDetailAfterEdit = Boolean(fromDetail);
        if (detailBackdrop) {
            detailBackdrop.hidden = true;
        }
        codeManuallyEdited = true; // never regenerate existing code when editing
        formTitle.textContent = 'Edit Court';
        formSub.textContent = (data.name || '') + (data.code ? ' (' + data.code + ')' : '');
        formAction.value = 'update_court';
        formCourtId.value = String(data.id || '');
        formSubmit.textContent = 'Save Changes';
        if (codeHelp) {
            codeHelp.textContent = 'Uppercase letters, digits, hyphens, or underscores. Must be unique.';
        }
        if (!preserveValues) {
            var errEl = document.getElementById('crt-form-error');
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
        if (returnToDetailAfterEdit && currentDetailCourt) {
            returnToDetailAfterEdit = false;
            detailBackdrop.hidden = false;
            lockBody();
            if (detailClose) { detailClose.focus(); }
            return;
        }
        syncBodyLock();
        if (lastFocus && typeof lastFocus.focus === 'function') {
            lastFocus.focus();
        }
    }

    function requestCloseFormDrawer() {
        if (isFormDirty()) {
            discardBackdrop.hidden = false;
            if (discardStay) { discardStay.focus(); }
            return;
        }
        actuallyCloseFormDrawer();
    }

    // Detail Drawer Navigation Stack
    function syncDetailHeader() {
        if (detailBack) {
            if (detailStack.length > 0) {
                var prev = detailStack[detailStack.length - 1];
                detailBack.hidden = false;
                if (detailBackLabel) {
                    detailBackLabel.textContent = prev.type === 'court'
                        ? 'Back to Court Details'
                        : (prev.type === 'section_bundles' ? 'Back to Bundle List' : 'Back');
                }
            } else {
                detailBack.hidden = true;
            }
        }
        if (detailEditBtn) {
            detailEditBtn.hidden = !activeDetailView || activeDetailView.type !== 'court';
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

    function openDetailDrawer(courtId) {
        closeAllMenus();
        lastFocus = document.activeElement;
        currentDetailCourt = null;
        detailStack = [];
        activeDetailView = { type: 'court', courtId: courtId, scrollTop: 0 };
        detailEditBtn.disabled = true;
        detailBackdrop.hidden = false;
        lockBody();
        syncDetailHeader();
        if (detailClose) { detailClose.focus(); }
        loadActiveDetailView(0);
    }

    function loadActiveDetailView(restoreScroll) {
        clearEl(detailBody);
        detailBody.appendChild(el('div', { className: 'crt-empty' }, 'Loading...'));
        var finishScroll = function () {
            detailBody.scrollTop = restoreScroll > 0 ? restoreScroll : 0;
        };

        if (activeDetailView.type === 'court') {
            detailTitle.textContent = 'Court Details';
            detailSub.textContent = 'Read-only organisational and custody summary';
            fetchJson({ action: 'details', court_id: activeDetailView.courtId }).then(function (json) {
                var data = json.data;
                currentDetailCourt = {
                    id: data.court.court_id,
                    code: data.court.court_code,
                    name: data.court.court_name
                };
                detailTitle.textContent = data.court.court_name;
                detailEditBtn.disabled = false;
                renderCourtDetails(data);
                finishScroll();
            }).catch(function (err) {
                clearEl(detailBody);
                detailBody.appendChild(el('div', { className: 'crt-notice crt-notice-error' }, err.message));
            });
        } else if (activeDetailView.type === 'section_bundles') {
            detailTitle.textContent = activeDetailView.sectionName + ' — Bundles';
            detailSub.textContent = activeDetailView.courtName;
            fetchJson({
                action: 'section_bundles',
                court_id: activeDetailView.courtId,
                section_id: activeDetailView.sectionId,
                page: 1,
                page_size: 50
            }).then(function (json) {
                renderSectionBundles(json.data);
                finishScroll();
            }).catch(function (err) {
                clearEl(detailBody);
                detailBody.appendChild(el('div', { className: 'crt-notice crt-notice-error' }, err.message));
            });
        } else if (activeDetailView.type === 'section_documents') {
            detailTitle.textContent = activeDetailView.sectionName + ' — Separate Documents';
            detailSub.textContent = activeDetailView.courtName;
            fetchJson({
                action: 'section_documents',
                court_id: activeDetailView.courtId,
                section_id: activeDetailView.sectionId,
                page: 1,
                page_size: 50
            }).then(function (json) {
                renderSectionDocuments(json.data);
                finishScroll();
            }).catch(function (err) {
                clearEl(detailBody);
                detailBody.appendChild(el('div', { className: 'crt-notice crt-notice-error' }, err.message));
            });
        } else if (activeDetailView.type === 'bundle_detail') {
            detailTitle.textContent = 'Bundle Details';
            detailSub.textContent = 'Read-only case & custody record';
            fetchJson({ action: 'bundle_detail', bundle_id: activeDetailView.bundleId }).then(function (json) {
                renderBundleDetail(json.data);
                finishScroll();
            }).catch(function (err) {
                clearEl(detailBody);
                detailBody.appendChild(el('div', { className: 'crt-notice crt-notice-error' }, err.message));
            });
        }
    }

    function permBadge(val) {
        if (!val) {
            return el('span', { className: 'crt-badge is-amber' }, 'Not Assigned');
        }
        return el('strong', null, val);
    }

    function renderCourtDetails(data) {
        clearEl(detailBody);

        var hero = el('div', { className: 'crt-det-hero' });
        var hLeft = el('div');
        hLeft.appendChild(el('h3', { className: 'crt-det-name' }, data.court.court_name));
        hLeft.appendChild(el('div', { className: 'crt-det-code' }, data.court.court_code));
        hero.appendChild(hLeft);
        var badge = el('span', { className: 'crt-badge ' + (data.court.is_active ? 'is-active' : 'is-inactive') });
        badge.appendChild(el('span', { className: 'crt-dot', 'aria-hidden': 'true' }));
        badge.appendChild(document.createTextNode(data.court.is_active ? 'Active' : 'Inactive'));
        hero.appendChild(badge);
        detailBody.appendChild(hero);

        var sGrid = el('div', { className: 'crt-det-stats' });
        [
            ['Total Sections', data.stats.section_count],
            ['Work Tables', data.stats.table_count],
            ['Assigned Staff', data.stats.assigned_staff],
            ['Total Cases', data.stats.total_cases],
            ['Physical Bundles', data.stats.bundles_in_custody],
            ['Separate Documents', data.stats.separate_documents]
        ].forEach(function (pair) {
            var c = el('div', { className: 'crt-det-stat' });
            c.appendChild(el('span', null, pair[0]));
            c.appendChild(el('strong', null, pair[1]));
            sGrid.appendChild(c);
        });
        detailBody.appendChild(sGrid);

        var infoBox = el('div', { className: 'crt-det-box' });
        infoBox.appendChild(el('h4', { className: 'crt-det-box-title' }, 'Court Information'));
        var dl = el('dl', { className: 'crt-meta-grid' });
        [
            ['Court Status', data.court.is_active ? 'Active' : 'Inactive'],
            ['Court Code', data.court.court_code],
            ['Created Date', data.court.created_at_ist],
            ['Last Updated Date', data.court.updated_at_ist]
        ].forEach(function (pair) {
            var w = el('div');
            w.appendChild(el('dt', null, pair[0]));
            w.appendChild(el('dd', null, pair[1]));
            dl.appendChild(w);
        });
        infoBox.appendChild(dl);
        var linkRow = el('div', { className: 'crt-det-link-row' });
        linkRow.appendChild(el('a', { className: 'crt-btn crt-btn-sm', href: '/admin/dashboard.php' }, 'View Bundle Tracker'));
        infoBox.appendChild(linkRow);
        detailBody.appendChild(infoBox);

        var secBox = el('div', { className: 'crt-det-box' });
        secBox.appendChild(el('h4', { className: 'crt-det-box-title' }, 'Section-Wise Summary (' + data.sections.length + ')'));
        if (!data.sections || data.sections.length === 0) {
            secBox.appendChild(el('p', { className: 'crt-panel-sub' }, 'No sections have been configured for this court yet.'));
        } else {
            var wrap = el('div', { className: 'crt-table-wrap' });
            var tbl = el('table', { className: 'crt-table' });
            var thead = el('thead');
            var hr = el('tr');
            ['Section', 'Tables', 'Staff', 'Bundles', 'Docs', 'Status'].forEach(function (h) { hr.appendChild(el('th', null, h)); });
            thead.appendChild(hr);
            tbl.appendChild(thead);
            var tb = el('tbody');
            data.sections.forEach(function (s) {
                var tr = el('tr');
                tr.appendChild(el('td', null, s.section_name));
                tr.appendChild(el('td', null, s.table_count));
                tr.appendChild(el('td', null, s.assigned_staff));

                var tdB = el('td');
                if (parseInt(s.current_bundles, 10) > 0) {
                    tdB.appendChild(el('button', {
                        type: 'button',
                        className: 'crt-count-btn',
                        'data-sec-bundles': String(s.section_id),
                        'data-court-id': String(data.court.court_id),
                        'data-court-name': data.court.court_name,
                        'data-section-name': s.section_name
                    }, s.current_bundles));
                } else {
                    tdB.appendChild(el('span', { className: 'crt-count-zero' }, '0'));
                }
                tr.appendChild(tdB);

                var tdD = el('td');
                if (parseInt(s.separate_documents, 10) > 0) {
                    tdD.appendChild(el('button', {
                        type: 'button',
                        className: 'crt-count-btn',
                        'data-sec-docs': String(s.section_id),
                        'data-court-id': String(data.court.court_id),
                        'data-court-name': data.court.court_name,
                        'data-section-name': s.section_name
                    }, s.separate_documents));
                } else {
                    tdD.appendChild(el('span', { className: 'crt-count-zero' }, '0'));
                }
                tr.appendChild(tdD);

                var tdS = el('td');
                tdS.appendChild(el('span', { className: 'crt-badge ' + (s.is_active ? 'is-active' : 'is-inactive') }, s.is_active ? 'Active' : 'Inactive'));
                tr.appendChild(tdS);
                tb.appendChild(tr);
            });
            tbl.appendChild(tb);
            wrap.appendChild(tbl);
            secBox.appendChild(wrap);
        }
        detailBody.appendChild(secBox);
    }

    function renderSectionBundles(data) {
        clearEl(detailBody);
        if (!data.items || data.items.length === 0) {
            detailBody.appendChild(el('div', { className: 'crt-empty' }, 'No bundles currently held in this section.'));
            return;
        }
        var wrap = el('div', { className: 'crt-drawer-list-wrap' });
        data.items.forEach(function (b) {
            var card = el('div', { className: 'crt-det-box' });
            var top = el('div', { className: 'crt-mcard-head' });
            var left = el('div', { className: 'crt-cell-stack' });
            left.appendChild(permBadge(b.permanent_case_number));
            left.appendChild(el('span', { className: 'crt-cell-sub' }, 'Temp. ' + b.temporary_case_number));
            left.appendChild(el('span', { className: 'crt-court-code' }, b.bundle_reference_number));
            top.appendChild(left);
            top.appendChild(el('span', { className: 'crt-badge ' + (b.movement_status === 'RECEIVED' ? 'is-active' : 'is-info') }, b.movement_status));
            card.appendChild(top);
            var tblLbl = (!b.current_table_name || b.current_table_name === 'No Work Table') ? 'Section Custody' : b.current_table_name;
            card.appendChild(el('div', { className: 'crt-cell-sub' }, b.physical_court_name + ' · ' + b.current_section_name + ' · ' + tblLbl));
            var acts = el('div', { className: 'crt-mt-8' });
            acts.appendChild(el('button', { type: 'button', className: 'crt-btn crt-btn-sm crt-btn-primary', 'data-open-bundle': String(b.bundle_id) }, 'View Details'));
            card.appendChild(acts);
            wrap.appendChild(card);
        });
        detailBody.appendChild(wrap);
    }

    function renderSectionDocuments(data) {
        clearEl(detailBody);
        if (!data.items || data.items.length === 0) {
            detailBody.appendChild(el('div', { className: 'crt-empty' }, 'No separately held documents in this section.'));
            return;
        }
        var wrap = el('div', { className: 'crt-drawer-list-wrap' });
        data.items.forEach(function (d) {
            var card = el('div', { className: 'crt-det-box' });
            var top = el('div', { className: 'crt-mcard-head' });
            var left = el('div', { className: 'crt-cell-stack' });
            left.appendChild(el('strong', null, d.document_title));
            left.appendChild(el('span', { className: 'crt-cell-sub' }, d.document_type_name + ' · Temp. ' + d.temporary_case_number));
            top.appendChild(left);
            top.appendChild(el('span', { className: 'crt-badge is-amber' }, d.physical_presence_status));
            card.appendChild(top);
            var acts = el('div', { className: 'crt-mt-8' });
            acts.appendChild(el('button', { type: 'button', className: 'crt-btn crt-btn-sm', 'data-open-bundle': String(d.bundle_id) }, 'View Parent Bundle'));
            card.appendChild(acts);
            wrap.appendChild(card);
        });
        detailBody.appendChild(wrap);
    }

    function renderBundleDetail(data) {
        clearEl(detailBody);
        var hero = el('div', { className: 'crt-det-hero' });
        var hLeft = el('div');
        hLeft.appendChild(el('h3', { className: 'crt-det-name' }, data.case.permanent_case_number || data.case.temporary_case_number));
        hLeft.appendChild(el('div', { className: 'crt-det-code' }, 'Temp. ' + data.case.temporary_case_number + ' · ' + data.case.bundle_reference_number));
        hero.appendChild(hLeft);
        hero.appendChild(el('span', { className: 'crt-badge is-active' }, data.location.movement_status));
        detailBody.appendChild(hero);

        var locBox = el('div', { className: 'crt-det-box' });
        locBox.appendChild(el('h4', { className: 'crt-det-box-title' }, 'Current Physical Location'));
        var dl = el('dl', { className: 'crt-meta-grid' });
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
        currentDetailCourt = null;
        returnToDetailAfterEdit = false;
        detailStack = [];
        activeDetailView = null;
        syncBodyLock();
        if (lastFocus && typeof lastFocus.focus === 'function') {
            lastFocus.focus();
        }
    }

    function openStatusDialog(btn) {
        closeAllMenus();
        lastFocus = btn;
        var id = btn.getAttribute('data-toggle-status');
        var target = btn.getAttribute('data-target-status');
        var name = btn.getAttribute('data-court-name') || '';
        var code = btn.getAttribute('data-court-code') || '';
        var actSec = parseInt(btn.getAttribute('data-active-sections') || '0', 10);
        var actAsgn = parseInt(btn.getAttribute('data-active-assignments') || '0', 10);
        var isDeact = target === '0';

        confirmCourtId.value = id;
        confirmTarget.value = target;
        confirmTitle.textContent = isDeact ? 'Deactivate Court?' : 'Activate Court?';
        clearEl(confirmDesc);
        confirmDesc.appendChild(el('p', { className: 'crt-dialog-text' }, name + ' (' + code + ')'));

        if (isDeact) {
            var depTxt = 'Deactivating pauses operational use without deleting court records, sections, cases, bundles, or audit history.';
            if (actSec > 0 || actAsgn > 0) {
                depTxt += ' Active dependencies detected: ' + actSec + ' active section(s), ' + actAsgn + ' active assignment(s). The server will block deactivation until these are reassigned or deactivated.';
            }
            confirmDesc.appendChild(el('p', { className: 'crt-dialog-text' }, depTxt));
            confirmSubmit.textContent = 'Deactivate Court';
            confirmSubmit.className = 'crt-btn crt-btn-danger';
        } else {
            confirmDesc.appendChild(el('p', { className: 'crt-dialog-text' }, 'Activating restores this court as operational within the district capacity limit.'));
            confirmSubmit.textContent = 'Activate Court';
            confirmSubmit.className = 'crt-btn crt-btn-primary';
        }

        confirmBackdrop.hidden = false;
        lockBody();
        confirmCancel.focus();
    }

    function closeConfirmDialog() {
        confirmBackdrop.hidden = true;
        syncBodyLock();
        if (lastFocus && typeof lastFocus.focus === 'function') {
            lastFocus.focus();
        }
    }

    var addBtn = document.getElementById('crt-open-add-btn');
    var emptyAddBtn = document.getElementById('crt-empty-add-btn');
    if (addBtn) { addBtn.addEventListener('click', function () { openAddDrawer(false); }); }
    if (emptyAddBtn) { emptyAddBtn.addEventListener('click', function () { openAddDrawer(false); }); }

    if (formClose) { formClose.addEventListener('click', requestCloseFormDrawer); }
    if (formCancel) { formCancel.addEventListener('click', requestCloseFormDrawer); }
    if (formBackdrop) {
        formBackdrop.addEventListener('click', function (ev) {
            if (ev.target === formBackdrop) { requestCloseFormDrawer(); }
        });
    }
    if (formEl) {
        formEl.addEventListener('submit', function () {
            if (formSubmit) {
                formSubmit.disabled = true;
                formSubmit.textContent = formAction.value === 'update_court' ? 'Saving...' : 'Creating...';
            }
        });
    }

    if (detailBack) { detailBack.addEventListener('click', popDetailView); }
    if (detailClose) { detailClose.addEventListener('click', closeDetailDrawer); }
    if (detailCloseBtn) { detailCloseBtn.addEventListener('click', closeDetailDrawer); }
    if (detailBackdrop) {
        detailBackdrop.addEventListener('click', function (ev) {
            if (ev.target === detailBackdrop) { closeDetailDrawer(); }
        });
    }
    if (detailEditBtn) {
        detailEditBtn.addEventListener('click', function () {
            if (currentDetailCourt) {
                openEditDrawer(currentDetailCourt, false, true);
            }
        });
    }

    if (confirmCancel) { confirmCancel.addEventListener('click', closeConfirmDialog); }
    if (confirmBackdrop) {
        confirmBackdrop.addEventListener('click', function (ev) {
            if (ev.target === confirmBackdrop) { closeConfirmDialog(); }
        });
    }

    if (discardStay) {
        discardStay.addEventListener('click', function () {
            discardBackdrop.hidden = true;
            if (inName) { inName.focus(); }
        });
    }
    if (discardConfirm) {
        discardConfirm.addEventListener('click', function () {
            discardBackdrop.hidden = true;
            actuallyCloseFormDrawer();
        });
    }

    var pageSizeSel = document.getElementById('crt-pagesize-select');
    if (pageSizeSel && pageSizeSel.form) {
        pageSizeSel.addEventListener('change', function () {
            pageSizeSel.form.submit();
        });
    }

    document.addEventListener('click', function (ev) {
        var moreBtn = ev.target.closest('[data-more-toggle]');
        if (moreBtn) {
            ev.stopPropagation();
            var menu = moreBtn.parentElement ? moreBtn.parentElement.querySelector('.crt-more-menu') : null;
            var wasHidden = menu ? menu.hidden : true;
            closeAllMenus();
            if (menu && wasHidden) {
                menu.hidden = false;
                moreBtn.setAttribute('aria-expanded', 'true');
            }
            return;
        }
        if (!ev.target.closest('.crt-more-wrap')) {
            closeAllMenus();
        }

        var viewBtn = ev.target.closest('[data-view-court]');
        if (viewBtn) {
            openDetailDrawer(viewBtn.getAttribute('data-view-court'));
            return;
        }

        var secBundlesBtn = ev.target.closest('[data-sec-bundles]');
        if (secBundlesBtn) {
            pushDetailView({
                type: 'section_bundles',
                courtId: secBundlesBtn.getAttribute('data-court-id'),
                courtName: secBundlesBtn.getAttribute('data-court-name'),
                sectionId: secBundlesBtn.getAttribute('data-sec-bundles'),
                sectionName: secBundlesBtn.getAttribute('data-section-name')
            });
            return;
        }

        var secDocsBtn = ev.target.closest('[data-sec-docs]');
        if (secDocsBtn) {
            pushDetailView({
                type: 'section_documents',
                courtId: secDocsBtn.getAttribute('data-court-id'),
                courtName: secDocsBtn.getAttribute('data-court-name'),
                sectionId: secDocsBtn.getAttribute('data-sec-docs'),
                sectionName: secDocsBtn.getAttribute('data-section-name')
            });
            return;
        }

        var openBundleBtn = ev.target.closest('[data-open-bundle]');
        if (openBundleBtn) {
            pushDetailView({
                type: 'bundle_detail',
                bundleId: openBundleBtn.getAttribute('data-open-bundle')
            });
            return;
        }

        var editBtn = ev.target.closest('[data-edit-court]');
        if (editBtn) {
            openEditDrawer({
                id: editBtn.getAttribute('data-edit-court'),
                code: editBtn.getAttribute('data-court-code'),
                name: editBtn.getAttribute('data-court-name')
            }, false, false);
            return;
        }

        var stBtn = ev.target.closest('[data-toggle-status]');
        if (stBtn) {
            openStatusDialog(stBtn);
        }
    });

    document.addEventListener('keydown', function (ev) {
        if (ev.key !== 'Escape') {
            return;
        }
        closeAllMenus();
        if (discardBackdrop && !discardBackdrop.hidden) {
            discardBackdrop.hidden = true;
            return;
        }
        if (confirmBackdrop && !confirmBackdrop.hidden) {
            closeConfirmDialog();
            return;
        }
        if (formBackdrop && !formBackdrop.hidden) {
            requestCloseFormDrawer();
            return;
        }
        if (detailBackdrop && !detailBackdrop.hidden) {
            if (detailStack.length > 0) {
                popDetailView();
            } else {
                closeDetailDrawer();
            }
        }
    });

    if (reopenMode === 'create') {
        openAddDrawer(true);
    } else if (reopenMode === 'edit') {
        openEditDrawer({
            id: formCourtId.value,
            code: inCode.value,
            name: inName.value
        }, true, false);
    }
})();

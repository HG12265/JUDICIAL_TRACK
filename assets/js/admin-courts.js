/**
 * JUDICIAL TRACK — Super Admin Court Management Controller (UI Phase 04)
 * Strictly Vanilla JS, CSP script-src 'self' compliant, XSS-safe DOM rendering.
 * Handles:
 * - Add / Edit Court drawer with unsaved-changes discard guard & duplicate-submit lock
 * - Read-only View Court Details drawer (loaded on demand via /admin/api/courts.php)
 * - Returning to Court Details when Edit is opened from Details
 * - Accessible More Actions menu
 * - Activation / Deactivation confirmation alertdialog with dependency info
 * - Auto-submit page size selector & Escape key handling
 */
(function () {
    'use strict';

    var root = document.getElementById('crt-page');
    if (!root) {
        return;
    }

    var apiUrl = root.getAttribute('data-api-url') || '/admin/api/courts.php';
    var nextOrder = root.getAttribute('data-next-order') || '1';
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
    var inCat = document.getElementById('court_category');
    var inOrder = document.getElementById('display_order');

    var detailBackdrop = document.getElementById('crt-detail-backdrop');
    var detailTitle = document.getElementById('crt-detail-title');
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
    var currentDetailCourt = null;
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
            inCode ? inCode.value : '',
            inCat ? inCat.value : '',
            inOrder ? inOrder.value : ''
        ]);
    }

    function isFormDirty() {
        return formBackdrop && !formBackdrop.hidden && snapshotForm() !== initialFormSnapshot;
    }

    function openAddDrawer(preserveValues) {
        closeAllMenus();
        lastFocus = document.activeElement;
        returnToDetailAfterEdit = false;
        formTitle.textContent = 'Add Court';
        formSub.textContent = 'Configure an official court within Salem District Judiciary.';
        formAction.value = 'create_court';
        formCourtId.value = '';
        formSubmit.textContent = 'Create Court';
        if (!preserveValues) {
            var errEl = document.getElementById('crt-form-error');
            if (errEl) { errEl.remove(); }
            inName.value = '';
            inCode.value = '';
            inCat.value = 'DISTRICT_COURT';
            inOrder.value = nextOrder;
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
        formTitle.textContent = 'Edit Court';
        formSub.textContent = (data.name || '') + (data.code ? ' (' + data.code + ')' : '');
        formAction.value = 'update_court';
        formCourtId.value = String(data.id || '');
        formSubmit.textContent = 'Save Changes';
        if (!preserveValues) {
            var errEl = document.getElementById('crt-form-error');
            if (errEl) { errEl.remove(); }
            inName.value = data.name || '';
            inCode.value = data.code || '';
            inCat.value = data.category || 'DISTRICT_COURT';
            inOrder.value = data.order || '1';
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

    function openDetailDrawer(courtId) {
        closeAllMenus();
        lastFocus = document.activeElement;
        currentDetailCourt = null;
        detailTitle.textContent = 'Court Details';
        detailEditBtn.disabled = true;
        clearEl(detailBody);
        detailBody.appendChild(el('div', { className: 'crt-empty' }, 'Loading court details...'));
        detailBackdrop.hidden = false;
        lockBody();
        if (detailClose) { detailClose.focus(); }

        fetch(apiUrl + '?court_id=' + encodeURIComponent(String(courtId)), {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json' },
            cache: 'no-store'
        }).then(function (resp) {
            return resp.json().then(function (json) {
                if (!resp.ok || !json || !json.ok) {
                    throw new Error((json && json.message) ? json.message : 'Unable to load court details.');
                }
                return json.data;
            });
        }).then(function (data) {
            currentDetailCourt = {
                id: data.court.court_id,
                code: data.court.court_code,
                name: data.court.court_name,
                category: data.court.court_category,
                order: data.court.display_order
            };
            detailTitle.textContent = data.court.court_name;
            detailEditBtn.disabled = false;
            renderCourtDetails(data);
        }).catch(function (err) {
            clearEl(detailBody);
            detailBody.appendChild(el('div', { className: 'crt-notice crt-notice-error' }, err.message));
        });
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
            ['Court Category', data.court.court_category],
            ['Display Order', data.court.display_order],
            ['Created', data.court.created_at_ist],
            ['Last Updated', data.court.updated_at_ist]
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
                tr.appendChild(el('td', null, s.current_bundles));
                tr.appendChild(el('td', null, s.separate_documents));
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

    function closeDetailDrawer() {
        detailBackdrop.hidden = true;
        currentDetailCourt = null;
        returnToDetailAfterEdit = false;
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

    // Bind buttons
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

    // Delegated clicks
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

        var editBtn = ev.target.closest('[data-edit-court]');
        if (editBtn) {
            openEditDrawer({
                id: editBtn.getAttribute('data-edit-court'),
                code: editBtn.getAttribute('data-court-code'),
                name: editBtn.getAttribute('data-court-name'),
                category: editBtn.getAttribute('data-court-category'),
                order: editBtn.getAttribute('data-display-order')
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
            closeDetailDrawer();
        }
    });

    // Reopen drawer on server-side validation error with preserved values
    if (reopenMode === 'create') {
        openAddDrawer(true);
    } else if (reopenMode === 'edit') {
        openEditDrawer({
            id: formCourtId.value,
            code: inCode.value,
            name: inName.value,
            category: inCat.value,
            order: inOrder.value
        }, true, false);
    }
})();

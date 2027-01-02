/**
 * JUDICIAL TRACK — Super Admin Physical Work Table Management (UI Phase 06)
 * Strictly CSP script-src 'self' compliant. Zero external calls.
 * Handles dependent court→section filters, auto table name/code suggestions,
 * Add/Edit/Details drawers, context-aware Back navigation, and accessible dialogs.
 */
(function () {
    'use strict';

    var app = document.getElementById('tbl-app');
    if (!app) { return; }

    var apiUrl = app.getAttribute('data-api-url') || '/admin/api/tables.php';
    var assignmentsUrl = app.getAttribute('data-assignments-url') || '/admin/users/index.php';
    var allSections = [];
    try {
        allSections = JSON.parse(app.getAttribute('data-sections-json') || '[]') || [];
    } catch (e) {
        allSections = [];
    }

    function esc(val) {
        return String(val == null ? '' : val)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function lockBody(lock) {
        document.body.classList.toggle('tbl-lock', !!lock);
    }

    function anyOverlayOpen() {
        var ids = ['tbl-form-backdrop', 'tbl-detail-backdrop', 'tbl-confirm-backdrop', 'tbl-discard-backdrop'];
        return ids.some(function (id) {
            var el = document.getElementById(id);
            return el && !el.hidden;
        });
    }

    var lastFocused = null;
    function saveFocus() { lastFocused = document.activeElement; }
    function restoreFocus() {
        if (lastFocused && typeof lastFocused.focus === 'function') {
            try { lastFocused.focus(); } catch (e) {}
        }
        lastFocused = null;
    }

    // ------------------------------------------------------------------
    // 1. Mobile Filter Toggle & Auto-submit Page Size
    // ------------------------------------------------------------------
    var moreFiltersBtn = document.getElementById('tbl-more-filters-btn');
    var extraFilters = document.getElementById('tbl-extra-filters');
    if (moreFiltersBtn && extraFilters) {
        moreFiltersBtn.addEventListener('click', function () {
            var open = extraFilters.classList.toggle('is-open');
            moreFiltersBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
        });
    }

    var autoSubmitSelects = document.querySelectorAll('[data-auto-submit]');
    autoSubmitSelects.forEach(function (sel) {
        sel.addEventListener('change', function () {
            if (sel.form) { sel.form.submit(); }
        });
    });

    // ------------------------------------------------------------------
    // 2. Dependent Court → Section Filter Toolbar (Auto-refresh)
    // ------------------------------------------------------------------
    var filterForm = document.getElementById('tbl-filter-form');
    var filterCourt = document.getElementById('filter-court');
    var filterSection = document.getElementById('filter-section');

    function rebuildFilterSections(courtIdVal, selectedSectionVal) {
        if (!filterSection) { return; }
        var cid = parseInt(courtIdVal || '0', 10) || 0;
        var html = '<option value="">All Sections</option>';
        var matched = false;
        allSections.forEach(function (sec) {
            if (cid > 0 && sec.court_id !== cid) { return; }
            var label = cid > 0
                ? (sec.section_name + ' (' + sec.section_code + ')')
                : (sec.section_name + ' — ' + (sec.court_name || 'Court'));
            var isSel = String(sec.section_id) === String(selectedSectionVal || '');
            if (isSel) { matched = true; }
            html += '<option value="' + esc(sec.section_id) + '"' + (isSel ? ' selected' : '') + '>' + esc(label) + '</option>';
        });
        filterSection.innerHTML = html;
        if (!matched) { filterSection.value = ''; }
    }

    if (filterCourt && filterSection && filterForm) {
        filterCourt.addEventListener('change', function () {
            rebuildFilterSections(filterCourt.value, '');
            filterForm.submit();
        });
        filterSection.addEventListener('change', function () {
            filterForm.submit();
        });
    }

    // ------------------------------------------------------------------
    // 3. Row "More Actions" Kebab Menus
    // ------------------------------------------------------------------
    function closeAllMenus() {
        document.querySelectorAll('.tbl-more-menu').forEach(function (m) { m.hidden = true; });
        document.querySelectorAll('.tbl-more-btn').forEach(function (b) { b.setAttribute('aria-expanded', 'false'); });
    }

    document.addEventListener('click', function (ev) {
        var btn = ev.target.closest('.tbl-more-btn');
        if (btn) {
            var wrap = btn.closest('.tbl-more-wrap');
            var menu = wrap ? wrap.querySelector('.tbl-more-menu') : null;
            if (!menu) { return; }
            var wasHidden = menu.hidden;
            closeAllMenus();
            menu.hidden = !wasHidden;
            btn.setAttribute('aria-expanded', wasHidden ? 'true' : 'false');
            return;
        }
        if (!ev.target.closest('.tbl-more-menu')) {
            closeAllMenus();
        }
    });

    // ------------------------------------------------------------------
    // 4. Add / Edit Work Table Drawer & Auto Name/Code Suggestions
    // ------------------------------------------------------------------
    var formBackdrop = document.getElementById('tbl-form-backdrop');
    var formEl = document.getElementById('tbl-form');
    var formTitle = document.getElementById('tbl-form-title');
    var formSub = document.getElementById('tbl-form-sub');
    var formAction = document.getElementById('tbl-form-action');
    var formId = document.getElementById('tbl-form-id');
    var formCourtRo = document.getElementById('tbl-form-court-ro');
    var formSectionRo = document.getElementById('tbl-form-section-ro');
    var createHier = document.getElementById('tbl-create-hierarchy');
    var editHier = document.getElementById('tbl-edit-hierarchy');
    var editCourtVal = document.getElementById('tbl-edit-court-val');
    var editSectionVal = document.getElementById('tbl-edit-section-val');
    var inputCourt = document.getElementById('tbl-input-court');
    var inputSection = document.getElementById('tbl-input-section');
    var secEmptyHelp = document.getElementById('tbl-section-empty-help');
    var inputName = document.getElementById('tbl-input-name');
    var inputCode = document.getElementById('tbl-input-code');
    var regenBtn = document.getElementById('tbl-regen-code');
    var codeHelp = document.getElementById('tbl-code-help');
    var submitBtn = document.getElementById('tbl-form-submit');

    var discardBackdrop = document.getElementById('tbl-discard-backdrop');
    var discardStay = document.getElementById('tbl-discard-stay');
    var discardConfirm = document.getElementById('tbl-discard-confirm');

    var formMode = 'create'; // 'create' | 'edit'
    var formDirty = false;
    var nameEditedManually = false;
    var codeEditedManually = false;
    var suggestSeq = 0;

    function populateCreateSections(courtIdVal, preselectSectionVal) {
        if (!inputSection) { return 0; }
        var cid = parseInt(courtIdVal || '0', 10) || 0;
        if (cid <= 0) {
            inputSection.innerHTML = '<option value="">Select court first</option>';
            inputSection.disabled = true;
            if (secEmptyHelp) { secEmptyHelp.hidden = true; }
            return 0;
        }
        var eligible = allSections.filter(function (sec) {
            return sec.court_id === cid && sec.is_active;
        });
        if (eligible.length === 0) {
            inputSection.innerHTML = '<option value="">No active sections available</option>';
            inputSection.disabled = true;
            if (secEmptyHelp) { secEmptyHelp.hidden = false; }
            return 0;
        }
        if (secEmptyHelp) { secEmptyHelp.hidden = true; }
        var html = '<option value="">Select active section</option>';
        var matched = false;
        eligible.forEach(function (sec) {
            var isSel = String(sec.section_id) === String(preselectSectionVal || '');
            if (isSel) { matched = true; }
            html += '<option value="' + esc(sec.section_id) + '"' + (isSel ? ' selected' : '') + '>' + esc(sec.section_name + ' (' + sec.section_code + ')') + '</option>';
        });
        inputSection.innerHTML = html;
        inputSection.disabled = false;
        if (!matched) { inputSection.value = ''; }
        return eligible.length;
    }

    function fetchSuggestion(force) {
        if (formMode !== 'create' || !inputCourt || !inputSection) { return; }
        var cid = parseInt(inputCourt.value || '0', 10) || 0;
        var sid = parseInt(inputSection.value || '0', 10) || 0;
        if (cid <= 0 || sid <= 0) { return; }
        var mySeq = ++suggestSeq;
        if (codeHelp) { codeHelp.textContent = 'Suggesting next available code...'; }
        fetch(apiUrl + '?action=suggest&court_id=' + encodeURIComponent(cid) + '&section_id=' + encodeURIComponent(sid), {
            credentials: 'same-origin'
        }).then(function (r) { return r.json(); }).then(function (json) {
            if (mySeq !== suggestSeq) { return; }
            if (json && json.ok && json.data) {
                if (force || !nameEditedManually) {
                    inputName.value = json.data.table_name || '';
                    nameEditedManually = false;
                }
                if (force || !codeEditedManually) {
                    inputCode.value = json.data.table_code || '';
                    codeEditedManually = false;
                }
                if (codeHelp) { codeHelp.textContent = 'Automatically suggested. You can edit this code.'; }
            }
        }).catch(function () {
            if (mySeq !== suggestSeq) { return; }
            if (codeHelp) { codeHelp.textContent = 'Enter a unique work table code for this section.'; }
        });
    }

    function openAddDrawer(preCourt, preSec) {
        saveFocus();
        closeDetailDrawer(true);
        formMode = 'create';
        formDirty = false;
        nameEditedManually = false;
        codeEditedManually = false;
        if (formTitle) { formTitle.textContent = 'Add Work Table'; }
        if (formSub) { formSub.textContent = 'Create a physical work table under a court section.'; }
        if (formAction) { formAction.value = 'create_table'; }
        if (formId) { formId.value = ''; }
        if (createHier) { createHier.hidden = false; }
        if (editHier) { editHier.hidden = true; }
        if (inputCourt) { inputCourt.required = true; }
        if (inputSection) { inputSection.required = true; }
        if (regenBtn) { regenBtn.hidden = false; }
        if (submitBtn) { submitBtn.textContent = 'Create Work Table'; submitBtn.disabled = false; }

        var cid = String(preCourt || app.getAttribute('data-preselect-court') || '');
        var sid = String(preSec || app.getAttribute('data-preselect-section') || '');
        if (inputCourt) { inputCourt.value = cid === '0' ? '' : cid; }
        populateCreateSections(inputCourt ? inputCourt.value : '', sid === '0' ? '' : sid);
        if (inputName) { inputName.value = ''; }
        if (inputCode) { inputCode.value = ''; }
        if (formBackdrop) { formBackdrop.hidden = false; }
        lockBody(true);
        if (inputCourt && inputCourt.value && inputSection && inputSection.value) {
            fetchSuggestion(true);
        }
        if (inputCourt) { inputCourt.focus(); }
    }

    function openEditDrawer(data) {
        saveFocus();
        closeDetailDrawer(true);
        formMode = 'edit';
        formDirty = false;
        nameEditedManually = true;
        codeEditedManually = true;
        if (formTitle) { formTitle.textContent = 'Edit Work Table'; }
        if (formSub) { formSub.textContent = 'Update the work table name or code. Court and section cannot be changed.'; }
        if (formAction) { formAction.value = 'update_table'; }
        if (formId) { formId.value = String(data.tableId || ''); }
        if (createHier) { createHier.hidden = true; }
        if (editHier) { editHier.hidden = false; }
        if (inputCourt) { inputCourt.required = false; }
        if (inputSection) { inputSection.required = false; }
        if (regenBtn) { regenBtn.hidden = true; }
        if (editCourtVal) { editCourtVal.textContent = data.courtLabel || ''; }
        if (editSectionVal) { editSectionVal.textContent = data.sectionLabel || ''; }
        if (formCourtRo) { formCourtRo.value = data.courtLabel || ''; }
        if (formSectionRo) { formSectionRo.value = data.sectionLabel || ''; }
        if (inputName) { inputName.value = data.tableName || ''; }
        if (inputCode) { inputCode.value = data.tableCode || ''; }
        if (codeHelp) { codeHelp.textContent = 'Unique within the parent section.'; }
        if (submitBtn) { submitBtn.textContent = 'Save Changes'; submitBtn.disabled = false; }
        if (formBackdrop) { formBackdrop.hidden = false; }
        lockBody(true);
        if (inputName) { inputName.focus(); }
    }

    function closeFormDrawer(force) {
        if (!force && formDirty && discardBackdrop) {
            discardBackdrop.hidden = false;
            if (discardStay) { discardStay.focus(); }
            return;
        }
        if (formBackdrop) { formBackdrop.hidden = true; }
        formDirty = false;
        if (!anyOverlayOpen()) { lockBody(false); restoreFocus(); }
    }

    if (inputCourt) {
        inputCourt.addEventListener('change', function () {
            formDirty = true;
            populateCreateSections(inputCourt.value, '');
            if (!nameEditedManually && inputName) { inputName.value = ''; }
            if (!codeEditedManually && inputCode) { inputCode.value = ''; }
        });
    }
    if (inputSection) {
        inputSection.addEventListener('change', function () {
            formDirty = true;
            fetchSuggestion(false);
        });
    }
    if (inputName) {
        inputName.addEventListener('input', function () {
            formDirty = true;
            nameEditedManually = true;
        });
    }
    if (inputCode) {
        inputCode.addEventListener('input', function () {
            formDirty = true;
            codeEditedManually = true;
        });
    }
    if (regenBtn) {
        regenBtn.addEventListener('click', function () {
            fetchSuggestion(true);
        });
    }
    if (formEl) {
        formEl.addEventListener('submit', function () {
            if (submitBtn) {
                submitBtn.disabled = true;
                submitBtn.textContent = formMode === 'edit' ? 'Saving...' : 'Creating...';
            }
        });
    }

    var openAddBtn = document.getElementById('tbl-open-add');
    if (openAddBtn) {
        openAddBtn.addEventListener('click', function () { openAddDrawer(); });
    }
    var emptyAddBtn = document.getElementById('tbl-empty-add');
    if (emptyAddBtn) {
        emptyAddBtn.addEventListener('click', function () {
            openAddDrawer(emptyAddBtn.getAttribute('data-preselect-court'), emptyAddBtn.getAttribute('data-preselect-section'));
        });
    }
    ['tbl-form-close', 'tbl-form-cancel'].forEach(function (id) {
        var el = document.getElementById(id);
        if (el) { el.addEventListener('click', function () { closeFormDrawer(false); }); }
    });
    if (discardStay) {
        discardStay.addEventListener('click', function () { discardBackdrop.hidden = true; });
    }
    if (discardConfirm) {
        discardConfirm.addEventListener('click', function () {
            discardBackdrop.hidden = true;
            closeFormDrawer(true);
        });
    }

    // Reopen drawer after server-side validation error
    var reopen = app.getAttribute('data-reopen-drawer') || '';
    if (reopen === 'create') {
        if (formBackdrop) { formBackdrop.hidden = false; }
        if (createHier) { createHier.hidden = false; }
        if (editHier) { editHier.hidden = true; }
        if (inputCourt) {
            populateCreateSections(inputCourt.value, app.getAttribute('data-preselect-section') || '');
        }
        nameEditedManually = true;
        codeEditedManually = true;
        lockBody(true);
    } else if (reopen === 'edit') {
        formMode = 'edit';
        if (formTitle) { formTitle.textContent = 'Edit Work Table'; }
        if (createHier) { createHier.hidden = true; }
        if (editHier) { editHier.hidden = false; }
        if (regenBtn) { regenBtn.hidden = true; }
        if (submitBtn) { submitBtn.textContent = 'Save Changes'; }
        if (formBackdrop) { formBackdrop.hidden = false; }
        lockBody(true);
    }

    // ------------------------------------------------------------------
    // 5. Work Table Details Drawer (Tabs: Overview, Staff, Bundles, Docs)
    // ------------------------------------------------------------------
    var detailBackdrop = document.getElementById('tbl-detail-backdrop');
    var detailTitle = document.getElementById('tbl-detail-title');
    var detailSub = document.getElementById('tbl-detail-sub');
    var detailBody = document.getElementById('tbl-detail-body');
    var detailBack = document.getElementById('tbl-detail-back');
    var detailBackLabel = document.getElementById('tbl-detail-back-label');
    var detailEditBtn = document.getElementById('tbl-detail-edit-btn');

    var detailSeq = 0;
    var activeDetail = null;
    var activeTab = 'overview';
    var bundleReturnTab = 'bundles';
    var currentBundleSearch = '';
    var currentDocSearch = '';

    function closeDetailDrawer(silent) {
        if (detailBackdrop) { detailBackdrop.hidden = true; }
        if (detailBack) { detailBack.hidden = true; }
        if (!silent && !anyOverlayOpen()) { lockBody(false); restoreFocus(); }
    }

    function openDetailDrawer(tableId, initialTab) {
        saveFocus();
        activeTab = initialTab || 'overview';
        currentBundleSearch = '';
        currentDocSearch = '';
        if (detailBack) { detailBack.hidden = true; }
        if (detailTitle) { detailTitle.textContent = 'Work Table Details'; }
        if (detailSub) { detailSub.textContent = 'Read-only overview, assigned staff and desk custody'; }
        if (detailBody) { detailBody.innerHTML = '<div class="tbl-loading">Loading work table details...</div>'; }
        if (detailBackdrop) { detailBackdrop.hidden = false; }
        lockBody(true);

        var mySeq = ++detailSeq;
        fetch(apiUrl + '?action=details&table_id=' + encodeURIComponent(tableId), {
            credentials: 'same-origin'
        }).then(function (r) { return r.json(); }).then(function (json) {
            if (mySeq !== detailSeq) { return; }
            if (!json || !json.ok || !json.data) {
                detailBody.innerHTML = '<div class="tbl-alert tbl-alert-err">Unable to load work table details.</div>';
                return;
            }
            activeDetail = json.data;
            renderDetailView();
        }).catch(function () {
            if (mySeq !== detailSeq) { return; }
            detailBody.innerHTML = '<div class="tbl-alert tbl-alert-err">Unable to load work table details right now.</div>';
        });
    }

    function renderDetailView() {
        if (!activeDetail || !detailBody) { return; }
        var t = activeDetail.table;
        var st = activeDetail.stats;
        if (detailBack) { detailBack.hidden = true; }
        if (detailTitle) { detailTitle.textContent = 'Work Table Details'; }
        if (detailSub) { detailSub.textContent = t.court_name + ' \u2192 ' + t.section_name; }
        if (detailEditBtn) {
            detailEditBtn.hidden = false;
            detailEditBtn.onclick = function () {
                openEditDrawer({
                    tableId: t.table_id,
                    tableName: t.table_name,
                    tableCode: t.table_code,
                    courtLabel: t.court_name + ' (' + t.court_code + ')',
                    sectionLabel: t.section_name + ' (' + t.section_code + ')'
                });
            };
        }

        var badgeCls = t.is_active ? 'tbl-pill-active' : 'tbl-pill-inactive';
        var html = ''
            + '<div class="tbl-identity">'
            +   '<div>'
            +     '<h3 class="tbl-identity-name">' + esc(t.table_name) + '</h3>'
            +     '<div class="tbl-identity-code mono">' + esc(t.table_code) + '</div>'
            +     '<div class="tbl-identity-path">' + esc(t.court_name) + ' &rarr; ' + esc(t.section_name) + '</div>'
            +   '</div>'
            +   '<span class="tbl-pill ' + badgeCls + '">' + (t.is_active ? 'Active' : 'Inactive') + '</span>'
            + '</div>'
            + '<div class="tbl-detail-stats">'
            +   '<div class="tbl-dstat"><span class="tbl-dstat-val">' + esc(st.assigned_staff) + '</span><span class="tbl-dstat-lbl">Assigned Staff</span></div>'
            +   '<div class="tbl-dstat"><span class="tbl-dstat-val">' + esc(st.bundle_count) + '</span><span class="tbl-dstat-lbl">Physical Bundles</span></div>'
            +   '<div class="tbl-dstat"><span class="tbl-dstat-val">' + esc(st.separate_documents) + '</span><span class="tbl-dstat-lbl">Separate Documents</span></div>'
            + '</div>'
            + '<div class="tbl-tabs" role="tablist">'
            +   tabBtn('overview', 'Overview', null)
            +   tabBtn('staff', 'Assigned Staff', st.assigned_staff)
            +   tabBtn('bundles', 'Bundles', st.bundle_count)
            +   tabBtn('documents', 'Documents', st.separate_documents)
            + '</div>'
            + '<div id="tbl-tab-content"></div>';

        detailBody.innerHTML = html;

        detailBody.querySelectorAll('.tbl-tab').forEach(function (btn) {
            btn.addEventListener('click', function () {
                activeTab = btn.getAttribute('data-tab') || 'overview';
                renderDetailView();
            });
        });

        var container = document.getElementById('tbl-tab-content');
        if (!container) { return; }
        if (activeTab === 'overview') {
            container.innerHTML = ''
                + '<div class="tbl-kv-grid">'
                +   kv('Work Table Name', t.table_name)
                +   kv('Work Table Code', t.table_code, true)
                +   kv('Court Name', t.court_name)
                +   kv('Court Code', t.court_code, true)
                +   kv('Section Name', t.section_name)
                +   kv('Section Code', t.section_code, true)
                +   kv('Section Type', t.section_type_name)
                +   kv('Status', t.is_active ? 'Active' : 'Inactive')
                +   kv('Created Date', t.created_at_ist, true)
                +   kv('Last Updated Date', t.updated_at_ist, true)
                + '</div>';
        } else if (activeTab === 'staff') {
            renderStaffTab(container, activeDetail.staff || []);
        } else if (activeTab === 'bundles') {
            loadBundlesTab(container, t.table_id, 1, currentBundleSearch);
        } else if (activeTab === 'documents') {
            loadDocsTab(container, t.table_id, 1, currentDocSearch);
        }
    }

    function tabBtn(key, label, cnt) {
        var active = activeTab === key ? ' is-active' : '';
        return '<button type="button" role="tab" aria-selected="' + (active ? 'true' : 'false') + '" class="tbl-tab' + active + '" data-tab="' + esc(key) + '">'
            + esc(label) + (cnt !== null ? ' <span class="tbl-tab-cnt">' + esc(cnt) + '</span>' : '')
            + '</button>';
    }

    function kv(label, val, mono) {
        return '<div class="tbl-kv"><div class="tbl-kv-k">' + esc(label) + '</div><div class="tbl-kv-v' + (mono ? ' mono' : '') + '">' + esc(val || '—') + '</div></div>';
    }

    function renderStaffTab(container, rows) {
        var html = '';
        if (rows.length === 0) {
            html = '<div class="tbl-tab-empty">No staff assigned to this work table.</div>';
        } else {
            html = '<div class="tbl-table-wrap" style="display:block;"><table class="tbl-sub-table"><thead><tr>'
                + '<th>Staff Name</th><th>Employee Code</th><th>Username</th><th>Current Role</th><th>Status</th><th>Assigned Date</th>'
                + '</tr></thead><tbody>';
            rows.forEach(function (r) {
                html += '<tr>'
                    + '<td><strong>' + esc(r.full_name) + '</strong></td>'
                    + '<td class="mono">' + esc(r.employee_code) + '</td>'
                    + '<td class="mono">' + esc(r.username) + '</td>'
                    + '<td>' + esc(r.role_name) + '</td>'
                    + '<td><span class="tbl-pill tbl-pill-active">Active</span></td>'
                    + '<td class="mono">' + esc(r.assigned_at_ist) + '</td>'
                    + '</tr>';
            });
            html += '</tbody></table></div>';
        }
        html += '<div class="tbl-tab-actions"><a class="tbl-btn tbl-btn-sm" href="' + esc(assignmentsUrl) + '">Manage Assignments</a></div>';
        container.innerHTML = html;
    }

    function loadBundlesTab(container, tableId, page, search) {
        var mySeq = ++detailSeq;
        container.innerHTML = '<div class="tbl-loading">Loading physical bundles...</div>';
        var qs = '?action=table_bundles&table_id=' + encodeURIComponent(tableId)
            + '&page=' + encodeURIComponent(page) + '&page_size=10'
            + '&search=' + encodeURIComponent(search || '');
        fetch(apiUrl + qs, { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (json) {
            if (mySeq !== detailSeq) { return; }
            if (!json || !json.ok || !json.data) {
                container.innerHTML = '<div class="tbl-alert tbl-alert-err">Unable to load physical bundles.</div>';
                return;
            }
            var data = json.data;
            var items = data.items || [];
            var html = '<form class="tbl-sub-search" id="tbl-bundle-search-form">'
                + '<input class="tbl-input" type="search" id="tbl-bundle-search-input" value="' + esc(search || '') + '" placeholder="Search case no. or bundle ref...">'
                + '<button class="tbl-btn tbl-btn-sm tbl-btn-primary" type="submit">Search</button>'
                + '</form>';
            if (items.length === 0) {
                html += '<div class="tbl-tab-empty">No physical bundles are currently held at this work table.</div>';
            } else {
                html += '<div class="tbl-table-wrap" style="display:block;"><table class="tbl-sub-table"><thead><tr>'
                    + '<th>Temp Case No.</th><th>Permanent No.</th><th>Bundle Ref</th><th>Docs</th><th>Status</th><th>Action</th>'
                    + '</tr></thead><tbody>';
                items.forEach(function (b) {
                    html += '<tr>'
                        + '<td class="mono"><strong>' + esc(b.temporary_case_number) + '</strong></td>'
                        + '<td class="mono">' + esc(b.permanent_case_number || 'Not Assigned') + '</td>'
                        + '<td class="mono">' + esc(b.bundle_reference_number) + '</td>'
                        + '<td>' + esc(b.document_count) + '</td>'
                        + '<td><span class="tbl-pill tbl-pill-muted">' + esc(b.current_movement_status) + '</span></td>'
                        + '<td><button type="button" class="tbl-act-btn" data-open-bundle="' + esc(b.bundle_id) + '">View Details</button></td>'
                        + '</tr>';
                });
                html += '</tbody></table></div>';
            }
            if ((data.total_pages || 1) > 1) {
                html += '<div class="tbl-tab-actions" style="gap:8px;">'
                    + (data.page > 1 ? '<button type="button" class="tbl-btn tbl-btn-sm" data-bpage="' + esc(data.page - 1) + '">&laquo; Prev</button>' : '')
                    + '<span class="tbl-page-cur" style="align-self:center;">Page ' + esc(data.page) + ' / ' + esc(data.total_pages) + '</span>'
                    + (data.page < data.total_pages ? '<button type="button" class="tbl-btn tbl-btn-sm" data-bpage="' + esc(data.page + 1) + '">Next &raquo;</button>' : '')
                    + '</div>';
            }
            container.innerHTML = html;

            var sForm = document.getElementById('tbl-bundle-search-form');
            if (sForm) {
                sForm.addEventListener('submit', function (ev) {
                    ev.preventDefault();
                    currentBundleSearch = (document.getElementById('tbl-bundle-search-input') || {}).value || '';
                    loadBundlesTab(container, tableId, 1, currentBundleSearch);
                });
            }
            container.querySelectorAll('[data-bpage]').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    loadBundlesTab(container, tableId, parseInt(btn.getAttribute('data-bpage'), 10) || 1, currentBundleSearch);
                });
            });
            container.querySelectorAll('[data-open-bundle]').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    bundleReturnTab = 'bundles';
                    openBundleDetail(btn.getAttribute('data-open-bundle'), 'Back to Bundle List');
                });
            });
        }).catch(function () {
            if (mySeq !== detailSeq) { return; }
            container.innerHTML = '<div class="tbl-alert tbl-alert-err">Unable to load physical bundles right now.</div>';
        });
    }

    function loadDocsTab(container, tableId, page, search) {
        var mySeq = ++detailSeq;
        container.innerHTML = '<div class="tbl-loading">Loading separate documents...</div>';
        var qs = '?action=table_documents&table_id=' + encodeURIComponent(tableId)
            + '&page=' + encodeURIComponent(page) + '&page_size=10'
            + '&search=' + encodeURIComponent(search || '');
        fetch(apiUrl + qs, { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (json) {
            if (mySeq !== detailSeq) { return; }
            if (!json || !json.ok || !json.data) {
                container.innerHTML = '<div class="tbl-alert tbl-alert-err">Unable to load separate documents.</div>';
                return;
            }
            var data = json.data;
            var items = data.items || [];
            var html = '<form class="tbl-sub-search" id="tbl-doc-search-form">'
                + '<input class="tbl-input" type="search" id="tbl-doc-search-input" value="' + esc(search || '') + '" placeholder="Search document or case no...">'
                + '<button class="tbl-btn tbl-btn-sm tbl-btn-primary" type="submit">Search</button>'
                + '</form>';
            if (items.length === 0) {
                html += '<div class="tbl-tab-empty">No separate documents are currently held at this work table.</div>';
            } else {
                html += '<div class="tbl-table-wrap" style="display:block;"><table class="tbl-sub-table"><thead><tr>'
                    + '<th>Document</th><th>Type</th><th>Temp Case No.</th><th>Permanent No.</th><th>Status</th><th>Action</th>'
                    + '</tr></thead><tbody>';
                items.forEach(function (d) {
                    html += '<tr>'
                        + '<td><strong>' + esc(d.document_title) + '</strong></td>'
                        + '<td>' + esc(d.document_type_name) + '</td>'
                        + '<td class="mono">' + esc(d.temporary_case_number) + '</td>'
                        + '<td class="mono">' + esc(d.permanent_case_number || 'Not Assigned') + '</td>'
                        + '<td><span class="tbl-pill tbl-pill-inactive">' + esc(d.physical_presence_status) + '</span></td>'
                        + '<td><button type="button" class="tbl-act-btn" data-open-doc-bundle="' + esc(d.bundle_id) + '">View History</button></td>'
                        + '</tr>';
                });
                html += '</tbody></table></div>';
            }
            if ((data.total_pages || 1) > 1) {
                html += '<div class="tbl-tab-actions" style="gap:8px;">'
                    + (data.page > 1 ? '<button type="button" class="tbl-btn tbl-btn-sm" data-dpage="' + esc(data.page - 1) + '">&laquo; Prev</button>' : '')
                    + '<span class="tbl-page-cur" style="align-self:center;">Page ' + esc(data.page) + ' / ' + esc(data.total_pages) + '</span>'
                    + (data.page < data.total_pages ? '<button type="button" class="tbl-btn tbl-btn-sm" data-dpage="' + esc(data.page + 1) + '">Next &raquo;</button>' : '')
                    + '</div>';
            }
            container.innerHTML = html;

            var dForm = document.getElementById('tbl-doc-search-form');
            if (dForm) {
                dForm.addEventListener('submit', function (ev) {
                    ev.preventDefault();
                    currentDocSearch = (document.getElementById('tbl-doc-search-input') || {}).value || '';
                    loadDocsTab(container, tableId, 1, currentDocSearch);
                });
            }
            container.querySelectorAll('[data-dpage]').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    loadDocsTab(container, tableId, parseInt(btn.getAttribute('data-dpage'), 10) || 1, currentDocSearch);
                });
            });
            container.querySelectorAll('[data-open-doc-bundle]').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    bundleReturnTab = 'documents';
                    openBundleDetail(btn.getAttribute('data-open-doc-bundle'), 'Back to Document List');
                });
            });
        }).catch(function () {
            if (mySeq !== detailSeq) { return; }
            container.innerHTML = '<div class="tbl-alert tbl-alert-err">Unable to load separate documents right now.</div>';
        });
    }

    function openBundleDetail(bundleId, backLabelText) {
        var mySeq = ++detailSeq;
        if (detailBack) { detailBack.hidden = false; }
        if (detailBackLabel) { detailBackLabel.textContent = backLabelText || 'Back to Work Table Details'; }
        if (detailEditBtn) { detailEditBtn.hidden = true; }
        detailBody.innerHTML = '<div class="tbl-loading">Loading bundle details &amp; timeline...</div>';

        fetch(apiUrl + '?action=bundle_detail&bundle_id=' + encodeURIComponent(bundleId), {
            credentials: 'same-origin'
        }).then(function (r) { return r.json(); }).then(function (json) {
            if (mySeq !== detailSeq) { return; }
            if (!json || !json.ok || !json.data) {
                detailBody.innerHTML = '<div class="tbl-alert tbl-alert-err">Unable to load bundle details.</div>';
                return;
            }
            var bd = json.data.bundle || {};
            var history = json.data.timeline || [];
            if (detailTitle) { detailTitle.textContent = (bd.temporary_case_number || 'Bundle') + ' \u00B7 ' + (bd.bundle_reference_number || ''); }
            var html = '<div class="tbl-kv-grid">'
                + kv('Temporary Case No.', bd.temporary_case_number, true)
                + kv('Permanent Case No.', bd.permanent_case_number || 'Not Assigned', true)
                + kv('Bundle Reference', bd.bundle_reference_number, true)
                + kv('Movement Status', bd.current_movement_status)
                + kv('Current Court', bd.current_court_name)
                + kv('Current Section / Table', (bd.current_section_name || '—') + ' / ' + (bd.current_table_name || 'Direct Section'))
                + '</div>'
                + '<h3 style="margin:6px 0 0;font-size:14px;color:#10213D;">Movement Timeline (' + esc(history.length) + ')</h3>';
            if (history.length === 0) {
                html += '<div class="tbl-tab-empty">No movement records recorded yet.</div>';
            } else {
                html += '<div class="tbl-timeline">';
                history.forEach(function (ev) {
                    html += '<div class="tbl-tl-item">'
                        + '<div class="tbl-tl-route">' + esc(ev.from_label || ev.source_label || 'Origin') + ' &rarr; ' + esc(ev.to_label || ev.destination_label || 'Destination') + '</div>'
                        + '<div class="tbl-tl-meta">' + esc(ev.movement_status || ev.status || '') + ' &middot; ' + esc(ev.event_time_ist || ev.dispatched_at_ist || '') + '</div>'
                        + '</div>';
                });
                html += '</div>';
            }
            detailBody.innerHTML = html;
        }).catch(function () {
            if (mySeq !== detailSeq) { return; }
            detailBody.innerHTML = '<div class="tbl-alert tbl-alert-err">Unable to load bundle details right now.</div>';
        });
    }

    if (detailBack) {
        detailBack.addEventListener('click', function () {
            activeTab = bundleReturnTab || 'overview';
            renderDetailView();
        });
    }
    ['tbl-detail-close', 'tbl-detail-close-btn'].forEach(function (id) {
        var el = document.getElementById(id);
        if (el) { el.addEventListener('click', function () { closeDetailDrawer(false); }); }
    });

    // Delegate open-detail & open-edit clicks from table & mobile cards
    app.addEventListener('click', function (ev) {
        var detBtn = ev.target.closest('[data-open-detail]');
        if (detBtn) {
            closeAllMenus();
            openDetailDrawer(detBtn.getAttribute('data-open-detail'), detBtn.getAttribute('data-detail-tab') || 'overview');
            return;
        }
        var editBtn = ev.target.closest('[data-open-edit]');
        if (editBtn) {
            closeAllMenus();
            openEditDrawer({
                tableId: editBtn.getAttribute('data-open-edit'),
                tableName: editBtn.getAttribute('data-table-name') || '',
                tableCode: editBtn.getAttribute('data-table-code') || '',
                courtLabel: editBtn.getAttribute('data-court-label') || '',
                sectionLabel: editBtn.getAttribute('data-section-label') || ''
            });
            return;
        }
        var togBtn = ev.target.closest('[data-toggle-status]');
        if (togBtn) {
            closeAllMenus();
            openConfirmDialog({
                tableId: togBtn.getAttribute('data-toggle-status'),
                targetStatus: togBtn.getAttribute('data-target-status'),
                tableName: togBtn.getAttribute('data-table-name') || '',
                courtName: togBtn.getAttribute('data-court-name') || '',
                sectionName: togBtn.getAttribute('data-section-name') || '',
                staffCount: parseInt(togBtn.getAttribute('data-staff-count') || '0', 10) || 0,
                bundleCount: parseInt(togBtn.getAttribute('data-bundle-count') || '0', 10) || 0,
                docCount: parseInt(togBtn.getAttribute('data-doc-count') || '0', 10) || 0
            });
        }
    });

    // ------------------------------------------------------------------
    // 6. Accessible Activation / Deactivation Confirmation Dialog
    // ------------------------------------------------------------------
    var confirmBackdrop = document.getElementById('tbl-confirm-backdrop');
    var confirmTitle = document.getElementById('tbl-confirm-title');
    var confirmDesc = document.getElementById('tbl-confirm-desc');
    var confirmTableId = document.getElementById('tbl-confirm-table-id');
    var confirmTarget = document.getElementById('tbl-confirm-target-status');
    var confirmSubmit = document.getElementById('tbl-confirm-submit');
    var confirmCancel = document.getElementById('tbl-confirm-cancel');

    function openConfirmDialog(info) {
        saveFocus();
        var activating = info.targetStatus === '1';
        if (confirmTitle) { confirmTitle.textContent = activating ? 'Activate Work Table?' : 'Deactivate Work Table?'; }
        var body = '<p style="margin:0;"><strong>' + esc(info.tableName) + '</strong><br>'
            + esc(info.courtName) + ' &rarr; ' + esc(info.sectionName) + '</p>';
        if (!activating) {
            var warnings = [];
            if (info.staffCount > 0) {
                warnings.push(info.staffCount + ' active staff assignment(s) will block deactivation until reassigned.');
            }
            if (info.bundleCount > 0) {
                warnings.push(info.bundleCount + ' physical bundle(s) are currently held at this table.');
            }
            if (info.docCount > 0) {
                warnings.push(info.docCount + ' separate document(s) are currently held at this table.');
            }
            if (warnings.length > 0) {
                body += '<div class="tbl-dialog-warn">' + warnings.map(esc).join('<br>') + '</div>';
            }
        }
        if (confirmDesc) { confirmDesc.innerHTML = body; }
        if (confirmTableId) { confirmTableId.value = String(info.tableId || ''); }
        if (confirmTarget) { confirmTarget.value = String(info.targetStatus || '0'); }
        if (confirmSubmit) {
            confirmSubmit.textContent = activating ? 'Activate Work Table' : 'Deactivate Work Table';
            confirmSubmit.className = 'tbl-btn ' + (activating ? 'tbl-btn-primary' : 'tbl-btn-danger');
        }
        if (confirmBackdrop) { confirmBackdrop.hidden = false; }
        lockBody(true);
        if (confirmCancel) { confirmCancel.focus(); }
    }

    function closeConfirmDialog() {
        if (confirmBackdrop) { confirmBackdrop.hidden = true; }
        if (!anyOverlayOpen()) { lockBody(false); restoreFocus(); }
    }
    if (confirmCancel) { confirmCancel.addEventListener('click', closeConfirmDialog); }

    // Escape key closes topmost open overlay
    document.addEventListener('keydown', function (ev) {
        if (ev.key !== 'Escape') { return; }
        if (discardBackdrop && !discardBackdrop.hidden) {
            discardBackdrop.hidden = true;
            return;
        }
        if (confirmBackdrop && !confirmBackdrop.hidden) {
            closeConfirmDialog();
            return;
        }
        if (formBackdrop && !formBackdrop.hidden) {
            closeFormDrawer(false);
            return;
        }
        if (detailBackdrop && !detailBackdrop.hidden) {
            closeDetailDrawer(false);
            return;
        }
        closeAllMenus();
    });
})();

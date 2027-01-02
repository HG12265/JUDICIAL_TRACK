/**
 * JUDICIAL TRACK — Super Admin Staff Management (UI Phase 08)
 * Strictly CSP script-src 'self' compliant. Zero external calls.
 * Handles Add/Edit drawers, EMP-SLM-001 auto-suggestion, 4-tab Staff Profile,
 * dependent filters, More Actions menus, and accessible confirmation dialogs.
 */
(function () {
    'use strict';

    var app = document.getElementById('stf-app');
    if (!app) { return; }

    var apiUrl = app.getAttribute('data-api-url') || '/admin/api/staff.php';
    var usersUrl = app.getAttribute('data-users-url') || '/admin/users/index.php';
    var assignmentsUrl = app.getAttribute('data-assignments-url') || '/admin/roles/assignments.php';
    var allSections = [];
    try { allSections = JSON.parse(app.getAttribute('data-sections-json') || '[]') || []; } catch (e) { allSections = []; }

    function esc(v) {
        return String(v == null ? '' : v)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }
    function initials(name) {
        var parts = String(name || '').trim().split(/\s+/);
        var out = '';
        for (var i = 0; i < parts.length && out.length < 2; i++) {
            if (parts[i]) { out += parts[i].charAt(0).toUpperCase(); }
        }
        return out || 'ST';
    }
    function lockBody(lock) { document.body.classList.toggle('stf-lock', !!lock); }
    function anyOpen() {
        return ['stf-form-backdrop', 'stf-profile-backdrop', 'stf-confirm-backdrop', 'stf-discard-backdrop'].some(function (id) {
            var el = document.getElementById(id);
            return el && !el.hidden;
        });
    }

    // Dismiss registration success banner
    var dismissBtn = document.getElementById('stf-dismiss-created');
    var createdBanner = document.getElementById('stf-created-banner');
    if (dismissBtn && createdBanner) {
        dismissBtn.addEventListener('click', function () { createdBanner.hidden = true; });
    }

    // Auto-submit page size
    document.querySelectorAll('[data-auto-submit]').forEach(function (sel) {
        sel.addEventListener('change', function () { if (sel.form) { sel.form.submit(); } });
    });

    // Expandable More Filters
    var moreFiltersBtn = document.getElementById('stf-more-filters-btn');
    var extraFilters = document.getElementById('stf-extra-filters');
    if (moreFiltersBtn && extraFilters) {
        moreFiltersBtn.addEventListener('click', function () {
            var open = extraFilters.classList.toggle('is-open');
            moreFiltersBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
        });
    }

    // Dependent Court → Section filter options
    var filterCourt = document.getElementById('filter-court');
    var filterSection = document.getElementById('filter-section');
    if (filterCourt && filterSection) {
        filterCourt.addEventListener('change', function () {
            var val = filterCourt.value;
            var isNum = /^\d+$/.test(val);
            var cid = isNum ? parseInt(val, 10) : 0;
            var html = '<option value="">All Sections</option>';
            allSections.forEach(function (sc) {
                if (isNum && sc.court_id !== cid) { return; }
                html += '<option value="' + esc(sc.section_id) + '">' + esc(sc.section_name + (!isNum ? ' — ' + sc.court_name : '')) + '</option>';
            });
            filterSection.innerHTML = html;
        });
    }

    // Row kebab menus
    function closeAllMenus() {
        document.querySelectorAll('.stf-more-menu').forEach(function (m) { m.hidden = true; });
        document.querySelectorAll('.stf-more-btn').forEach(function (b) { b.setAttribute('aria-expanded', 'false'); });
    }
    document.addEventListener('click', function (ev) {
        var btn = ev.target.closest('.stf-more-btn');
        if (btn) {
            var menu = btn.closest('.stf-more-wrap').querySelector('.stf-more-menu');
            var wasHidden = menu.hidden;
            closeAllMenus();
            menu.hidden = !wasHidden;
            btn.setAttribute('aria-expanded', wasHidden ? 'true' : 'false');
            return;
        }
        if (!ev.target.closest('.stf-more-menu')) { closeAllMenus(); }
    });

    // Add / Edit Staff Drawer
    var formBackdrop = document.getElementById('stf-form-backdrop');
    var formEl = document.getElementById('stf-form');
    var formTitle = document.getElementById('stf-form-title');
    var formSub = document.getElementById('stf-form-sub');
    var formAction = document.getElementById('stf-form-action');
    var formId = document.getElementById('stf-form-id');
    var inputName = document.getElementById('stf-input-name');
    var inputCode = document.getElementById('stf-input-code');
    var inputDesig = document.getElementById('stf-input-desig');
    var inputEmail = document.getElementById('stf-input-email');
    var inputPhone = document.getElementById('stf-input-phone');
    var contactDetails = document.getElementById('stf-contact-details');
    var regenBtn = document.getElementById('stf-regen-code');
    var submitBtn = document.getElementById('stf-form-submit');
    var discardBackdrop = document.getElementById('stf-discard-backdrop');

    var formMode = 'create';
    var formDirty = false;
    var codeEdited = false;

    function fetchEmployeeCode() {
        fetch(apiUrl + '?action=suggest_code', { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (json) {
                if (json && json.ok && json.data && json.data.employee_code) {
                    inputCode.value = json.data.employee_code;
                    codeEdited = false;
                }
            }).catch(function () {});
    }

    function openAddDrawer() {
        formMode = 'create';
        formDirty = false;
        codeEdited = false;
        formTitle.textContent = 'Add Staff Member';
        formSub.textContent = 'Register an employee in the district staff directory.';
        formAction.value = 'create_staff';
        formId.value = '';
        inputName.value = '';
        inputCode.value = '';
        inputDesig.value = '';
        inputEmail.value = '';
        inputPhone.value = '';
        contactDetails.open = false;
        regenBtn.hidden = false;
        submitBtn.textContent = 'Register Staff';
        submitBtn.disabled = false;
        formBackdrop.hidden = false;
        lockBody(true);
        fetchEmployeeCode();
        inputName.focus();
    }

    function openEditDrawer(d) {
        formMode = 'edit';
        formDirty = false;
        codeEdited = true;
        formTitle.textContent = 'Edit Staff Member';
        formSub.textContent = d.name + ' (' + d.code + ')';
        formAction.value = 'update_staff';
        formId.value = String(d.staffId || '');
        inputName.value = d.name || '';
        inputCode.value = d.code || '';
        inputDesig.value = d.designation || '';
        inputEmail.value = d.email || '';
        inputPhone.value = d.phone || '';
        contactDetails.open = !!(d.email || d.phone);
        regenBtn.hidden = true;
        submitBtn.textContent = 'Save Changes';
        submitBtn.disabled = false;
        formBackdrop.hidden = false;
        lockBody(true);
        inputName.focus();
    }

    function closeFormDrawer(force) {
        if (!force && formDirty && discardBackdrop) {
            discardBackdrop.hidden = false;
            return;
        }
        formBackdrop.hidden = true;
        formDirty = false;
        if (!anyOpen()) { lockBody(false); }
    }

    [inputName, inputDesig, inputEmail, inputPhone].forEach(function (el) {
        if (el) { el.addEventListener('input', function () { formDirty = true; }); }
    });
    if (inputCode) {
        inputCode.addEventListener('input', function () { formDirty = true; codeEdited = true; });
    }
    if (regenBtn) { regenBtn.addEventListener('click', fetchEmployeeCode); }
    if (formEl) {
        formEl.addEventListener('submit', function () {
            submitBtn.disabled = true;
            submitBtn.textContent = formMode === 'edit' ? 'Saving...' : 'Registering...';
        });
    }

    var openAddBtn = document.getElementById('stf-open-add');
    if (openAddBtn) { openAddBtn.addEventListener('click', openAddDrawer); }
    var emptyAddBtn = document.getElementById('stf-empty-add');
    if (emptyAddBtn) { emptyAddBtn.addEventListener('click', openAddDrawer); }
    ['stf-form-close', 'stf-form-cancel'].forEach(function (id) {
        var el = document.getElementById(id);
        if (el) { el.addEventListener('click', function () { closeFormDrawer(false); }); }
    });
    var dStay = document.getElementById('stf-discard-stay');
    var dConfirm = document.getElementById('stf-discard-confirm');
    if (dStay) { dStay.addEventListener('click', function () { discardBackdrop.hidden = true; }); }
    if (dConfirm) { dConfirm.addEventListener('click', function () { discardBackdrop.hidden = true; closeFormDrawer(true); }); }

    // 4-Tab Staff Profile Drawer
    var profileBackdrop = document.getElementById('stf-profile-backdrop');
    var profileBody = document.getElementById('stf-profile-body');
    var profileEditBtn = document.getElementById('stf-profile-edit-btn');
    var activeProfile = null;
    var activeProfileTab = 'overview';
    var profileSeq = 0;

    function openProfileDrawer(staffId) {
        activeProfileTab = 'overview';
        profileBody.innerHTML = '<div class="stf-loading">Loading staff profile...</div>';
        profileBackdrop.hidden = false;
        lockBody(true);
        var mySeq = ++profileSeq;
        fetch(apiUrl + '?action=profile&staff_id=' + encodeURIComponent(staffId), { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (json) {
                if (mySeq !== profileSeq) { return; }
                if (!json || !json.ok || !json.data) {
                    profileBody.innerHTML = '<div class="stf-alert stf-alert-err">Unable to load staff profile.</div>';
                    return;
                }
                activeProfile = json.data;
                renderProfile();
            }).catch(function () {
                if (mySeq !== profileSeq) { return; }
                profileBody.innerHTML = '<div class="stf-alert stf-alert-err">Unable to load staff profile right now.</div>';
            });
    }

    function kv(k, v) {
        return '<div class="stf-kv"><div class="stf-kv-k">' + esc(k) + '</div><div class="stf-kv-v">' + esc(v || 'Not Provided') + '</div></div>';
    }

    function renderProfile() {
        if (!activeProfile) { return; }
        var sf = activeProfile.staff;
        var ua = activeProfile.user_account;
        var ca = activeProfile.current_assignment;
        var hist = activeProfile.assignment_history || [];

        if (profileEditBtn) {
            profileEditBtn.onclick = function () {
                profileBackdrop.hidden = true;
                openEditDrawer({
                    staffId: sf.staff_id, code: sf.employee_code, name: sf.full_name,
                    designation: sf.designation, email: sf.official_email, phone: sf.official_phone
                });
            };
        }

        var html = '<div class="stf-identity">'
            + '<div class="stf-identity-main">'
            +   '<span class="stf-avatar stf-avatar-lg">' + esc(initials(sf.full_name)) + '</span>'
            +   '<div><h3 class="stf-identity-name">' + esc(sf.full_name) + '</h3>'
            +   '<div class="stf-identity-sub">' + esc(sf.employee_code) + ' &middot; ' + esc(sf.designation) + '</div></div>'
            + '</div>'
            + '<span class="stf-pill ' + (sf.is_active ? 'stf-pill-active' : 'stf-pill-slate') + '">' + (sf.is_active ? 'Active' : 'Inactive') + '</span>'
            + '</div>'
            + '<div class="stf-tabs" role="tablist">'
            +   tabBtn('overview', 'Overview')
            +   tabBtn('account', 'User Account')
            +   tabBtn('current', 'Current Assignment')
            +   tabBtn('history', 'Assignment History')
            + '</div><div id="stf-profile-tab-content"></div>';
        profileBody.innerHTML = html;

        profileBody.querySelectorAll('.stf-tab').forEach(function (b) {
            b.addEventListener('click', function () {
                activeProfileTab = b.getAttribute('data-ptab');
                renderProfile();
            });
        });

        var cont = document.getElementById('stf-profile-tab-content');
        if (activeProfileTab === 'overview') {
            cont.innerHTML = '<div class="stf-kv-grid">'
                + kv('Employee Code', sf.employee_code)
                + kv('Full Name', sf.full_name)
                + kv('Designation', sf.designation)
                + kv('Official Email', sf.official_email || 'Not Provided')
                + kv('Official Phone', sf.official_phone || 'Not Provided')
                + kv('Staff Status', sf.is_active ? 'Active' : 'Inactive')
                + kv('Created Date', sf.created_at_ist)
                + kv('Last Updated Date', sf.updated_at_ist)
                + '</div>';
        } else if (activeProfileTab === 'account') {
            if (!ua) {
                cont.innerHTML = '<div class="stf-tab-empty"><p style="margin:0 0 10px;">No user account has been created for this staff member.</p>'
                    + (sf.is_active ? '<a class="stf-btn stf-btn-sm stf-btn-primary" href="' + esc(usersUrl + '?staff_id=' + sf.staff_id) + '">Create User Account</a>' : '')
                    + '</div>';
            } else {
                cont.innerHTML = '<div class="stf-kv-grid">'
                    + kv('Username', ua.username)
                    + kv('Account Status', ua.account_status)
                    + kv('Account Created Date', ua.created_at_ist)
                    + kv('Last Successful Login', ua.last_login_ist)
                    + kv('Password Change Required', ua.must_change_password ? 'Yes' : 'No')
                    + kv('Staff QR Credential Status', ua.qr_status)
                    + kv('Secret PIN Setup', ua.pin_is_set ? 'Configured' : 'Not Configured')
                    + '</div><div style="margin-top:12px;text-align:right;"><a class="stf-btn stf-btn-sm" href="' + esc(usersUrl + '?user_id=' + ua.user_id) + '">Manage User Account</a></div>';
            }
        } else if (activeProfileTab === 'current') {
            if (!ca) {
                cont.innerHTML = '<div class="stf-tab-empty"><p style="margin:0 0 10px;">No active assignment.</p>'
                    + (ua ? '<a class="stf-btn stf-btn-sm" href="' + esc(assignmentsUrl + '?user_id=' + ua.user_id) + '">Manage Assignment</a>' : '')
                    + '</div>';
            } else {
                cont.innerHTML = '<div class="stf-kv-grid">'
                    + kv('Current Role', ca.role_name)
                    + kv('Assignment Scope', ca.scope)
                    + kv('Court', ca.court_name)
                    + kv('Section', ca.section_name)
                    + kv('Work Table', ca.table_name)
                    + kv('Assigned Date', ca.assigned_at)
                    + kv('Assignment Status', ca.status_label)
                    + '</div><div style="margin-top:12px;text-align:right;"><a class="stf-btn stf-btn-sm" href="' + esc(assignmentsUrl + '?user_id=' + ua.user_id) + '">Manage Assignment</a></div>';
            }
        } else if (activeProfileTab === 'history') {
            if (hist.length === 0) {
                cont.innerHTML = '<div class="stf-tab-empty">No previous assignments.</div>';
            } else {
                var thtml = '<div style="overflow-x:auto;"><table class="stf-sub-table"><thead><tr>'
                    + '<th>Previous Role</th><th>Court</th><th>Section</th><th>Work Table</th><th>Assigned</th><th>Ended</th><th>Status</th>'
                    + '</tr></thead><tbody>';
                hist.forEach(function (h) {
                    thtml += '<tr><td>' + esc(h.role_name) + '</td><td>' + esc(h.court_name) + '</td><td>' + esc(h.section_name) + '</td>'
                        + '<td>' + esc(h.table_name) + '</td><td class="mono">' + esc(h.assigned_at) + '</td><td class="mono">' + esc(h.ended_at) + '</td>'
                        + '<td>' + esc(h.status_label) + '</td></tr>';
                });
                thtml += '</tbody></table></div>';
                cont.innerHTML = thtml;
            }
        }
    }

    function tabBtn(key, label) {
        return '<button type="button" role="tab" class="stf-tab' + (activeProfileTab === key ? ' is-active' : '') + '" data-ptab="' + esc(key) + '">' + esc(label) + '</button>';
    }

    ['stf-profile-close', 'stf-profile-close-btn'].forEach(function (id) {
        var el = document.getElementById(id);
        if (el) { el.addEventListener('click', function () { profileBackdrop.hidden = true; if (!anyOpen()) { lockBody(false); } }); }
    });

    // Confirmation Dialog
    var confirmBackdrop = document.getElementById('stf-confirm-backdrop');
    function openConfirm(d) {
        var activating = d.target === '1';
        document.getElementById('stf-confirm-title').textContent = activating ? 'Activate Staff Member?' : 'Deactivate Staff Member?';
        var html = '<p style="margin:0;"><strong>' + esc(d.name) + '</strong> (<span class="mono">' + esc(d.code) + '</span>)<br>'
            + 'Account Status: ' + esc(d.accountStatus) + '<br>Current Role / Scope: ' + esc(d.roleScope) + '</p>';
        if (!activating) {
            html += '<div class="stf-dialog-warn">Deactivating this employee profile immediately blocks sign-in for any linked user account. Historical records and assignments are preserved. Final active Super Admin protection applies.</div>';
        }
        document.getElementById('stf-confirm-body').innerHTML = html;
        document.getElementById('stf-confirm-staff-id').value = String(d.staffId);
        document.getElementById('stf-confirm-target-status').value = d.target;
        var sub = document.getElementById('stf-confirm-submit');
        sub.textContent = activating ? 'Activate Staff' : 'Deactivate Staff';
        sub.className = 'stf-btn ' + (activating ? 'stf-btn-primary' : 'stf-btn-danger');
        confirmBackdrop.hidden = false;
        lockBody(true);
    }
    var cCancel = document.getElementById('stf-confirm-cancel');
    if (cCancel) { cCancel.addEventListener('click', function () { confirmBackdrop.hidden = true; if (!anyOpen()) { lockBody(false); } }); }

    // Delegated click handler on main app
    app.addEventListener('click', function (ev) {
        var pBtn = ev.target.closest('[data-open-profile]');
        if (pBtn) { closeAllMenus(); openProfileDrawer(pBtn.getAttribute('data-open-profile')); return; }
        var eBtn = ev.target.closest('[data-open-edit]');
        if (eBtn) {
            closeAllMenus();
            openEditDrawer({
                staffId: eBtn.getAttribute('data-open-edit'),
                code: eBtn.getAttribute('data-code') || '',
                name: eBtn.getAttribute('data-name') || '',
                designation: eBtn.getAttribute('data-designation') || '',
                email: eBtn.getAttribute('data-email') || '',
                phone: eBtn.getAttribute('data-phone') || ''
            });
            return;
        }
        var tBtn = ev.target.closest('[data-toggle-status]');
        if (tBtn) {
            closeAllMenus();
            openConfirm({
                staffId: tBtn.getAttribute('data-toggle-status'),
                target: tBtn.getAttribute('data-target-status'),
                name: tBtn.getAttribute('data-name') || '',
                code: tBtn.getAttribute('data-code') || '',
                accountStatus: tBtn.getAttribute('data-account-status') || '',
                roleScope: tBtn.getAttribute('data-role-scope') || ''
            });
        }
    });

    // Escape closes topmost overlay
    document.addEventListener('keydown', function (ev) {
        if (ev.key !== 'Escape') { return; }
        if (discardBackdrop && !discardBackdrop.hidden) { discardBackdrop.hidden = true; }
        else if (confirmBackdrop && !confirmBackdrop.hidden) { confirmBackdrop.hidden = true; }
        else if (formBackdrop && !formBackdrop.hidden) { closeFormDrawer(false); return; }
        else if (profileBackdrop && !profileBackdrop.hidden) { profileBackdrop.hidden = true; }
        else { closeAllMenus(); }
        if (!anyOpen()) { lockBody(false); }
    });

    // Reopen drawer on server validation error
    var reopen = app.getAttribute('data-reopen-drawer') || '';
    if (reopen === 'create' || reopen === 'edit') {
        formMode = reopen;
        if (reopen === 'edit') {
            formTitle.textContent = 'Edit Staff Member';
            regenBtn.hidden = true;
            submitBtn.textContent = 'Save Changes';
        }
        formBackdrop.hidden = false;
        lockBody(true);
    }
})();

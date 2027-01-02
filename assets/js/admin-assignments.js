/**
 * JUDICIAL TRACK — Super Admin Access Assignment Management (UI Phase 11)
 * Strictly CSP script-src 'self' compliant. Zero external calls.
 */
(function () {
    'use strict';

    var app = document.getElementById('asg-app');
    if (!app) { return; }

    var apiUrl = app.getAttribute('data-api-url') || '/admin/api/assignments.php';
    var allSections = [];
    var allTables = [];
    try { allSections = JSON.parse(app.getAttribute('data-sections-json') || '[]') || []; } catch (e) {}
    try { allTables = JSON.parse(app.getAttribute('data-tables-json') || '[]') || []; } catch (e) {}

    function esc(v) {
        return String(v == null ? '' : v)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }
    function lockBody(l) { document.body.classList.toggle('asg-lock', !!l); }
    function anyOpen() {
        return ['asg-form-backdrop', 'asg-detail-backdrop', 'asg-revoke-backdrop'].some(function (id) {
            var el = document.getElementById(id);
            return el && !el.hidden;
        });
    }

    // More Filters toggle
    var moreBtn = document.getElementById('asg-more-btn');
    var extra = document.getElementById('asg-extra-filters');
    if (moreBtn && extra) {
        moreBtn.addEventListener('click', function () {
            var open = extra.classList.toggle('is-open');
            moreBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
        });
    }

    // Row kebab menus
    function closeMenus() {
        document.querySelectorAll('.asg-more-menu').forEach(function (m) { m.hidden = true; });
        document.querySelectorAll('.asg-more-btn').forEach(function (b) { b.setAttribute('aria-expanded', 'false'); });
    }
    document.addEventListener('click', function (ev) {
        var btn = ev.target.closest('.asg-more-btn');
        if (btn) {
            var menu = btn.closest('.asg-more-wrap').querySelector('.asg-more-menu');
            var wasHidden = menu.hidden;
            closeMenus();
            menu.hidden = !wasHidden;
            btn.setAttribute('aria-expanded', wasHidden ? 'true' : 'false');
            return;
        }
        if (!ev.target.closest('.asg-more-menu')) { closeMenus(); }
    });

    // Assign / Change Drawer
    var formBackdrop = document.getElementById('asg-form-backdrop');
    var formTitle = document.getElementById('asg-form-title');
    var formSub = document.getElementById('asg-form-sub');
    var formAction = document.getElementById('asg-form-action');
    var hiddenUid = document.getElementById('asg-hidden-uid');
    var step1 = document.getElementById('asg-step-1');
    var step2 = document.getElementById('asg-step-2');
    var userSel = document.getElementById('asg-user-select');
    var sumName = document.getElementById('asg-sum-name');
    var sumMeta = document.getElementById('asg-sum-meta');
    var changeWarn = document.getElementById('asg-change-warn');
    var roleSel = document.getElementById('asg-role-select');
    var scopeInfo = document.getElementById('asg-scope-info');
    var wrapCourt = document.getElementById('asg-wrap-court');
    var wrapSection = document.getElementById('asg-wrap-section');
    var wrapTable = document.getElementById('asg-wrap-table');
    var courtSel = document.getElementById('asg-court');
    var sectionSel = document.getElementById('asg-section');
    var tableSel = document.getElementById('asg-table');
    var tableLbl = document.getElementById('asg-table-label');
    var btnCancel = document.getElementById('asg-btn-cancel');
    var btnBack = document.getElementById('asg-btn-back');
    var btnNext = document.getElementById('asg-btn-next');
    var btnSubmit = document.getElementById('asg-btn-submit');

    function updateRoleFields() {
        var opt = roleSel.options[roleSel.selectedIndex];
        var scope = opt ? (opt.getAttribute('data-scope') || '') : '';
        scopeInfo.hidden = true;
        wrapCourt.hidden = true;
        wrapSection.hidden = true;
        wrapTable.hidden = true;
        courtSel.required = false; courtSel.disabled = true; courtSel.value = '';
        sectionSel.required = false; sectionSel.disabled = true; sectionSel.value = '';
        tableSel.required = false; tableSel.disabled = true; tableSel.value = '';

        if (scope === 'DISTRICT') {
            scopeInfo.textContent = 'District-wide administrative access across all courts.';
            scopeInfo.hidden = false;
        } else if (scope === 'COURT') {
            wrapCourt.hidden = false; courtSel.disabled = false; courtSel.required = true;
        } else if (scope === 'SECTION') {
            wrapCourt.hidden = false; courtSel.disabled = false; courtSel.required = true;
            wrapSection.hidden = false; sectionSel.required = true;
        } else if (scope === 'TABLE') {
            wrapCourt.hidden = false; courtSel.disabled = false; courtSel.required = true;
            wrapSection.hidden = false; sectionSel.required = true;
            wrapTable.hidden = false; tableSel.required = true;
            tableLbl.innerHTML = 'Assigned Physical Work Table <span class="asg-req">*</span>';
        } else if (scope === 'COMMON_FILING') {
            scopeInfo.textContent = 'Automatically assigned to the district Common Filing Section (DIST-COMMON-FILING).';
            scopeInfo.hidden = false;
            wrapTable.hidden = false; tableSel.disabled = false; tableSel.required = false;
            tableLbl.textContent = 'Optional Common Filing Work Table';
            var html = '<option value="">Section-Wide Common Filing</option>';
            allTables.filter(function (t) { return t.scope_level === 'DISTRICT'; }).forEach(function (t) {
                html += '<option value="' + esc(t.table_id) + '">' + esc(t.table_name + ' (' + t.table_code + ')') + '</option>';
            });
            tableSel.innerHTML = html;
        }
    }

    if (roleSel) { roleSel.addEventListener('change', updateRoleFields); }
    if (courtSel) {
        courtSel.addEventListener('change', function () {
            var cid = parseInt(courtSel.value || '0', 10) || 0;
            tableSel.innerHTML = '<option value="">Select section first</option>'; tableSel.disabled = true;
            var secs = allSections.filter(function (s) { return s.court_id === cid && s.scope_level === 'COURT'; });
            var html = '<option value="">Select active section</option>';
            secs.forEach(function (s) { html += '<option value="' + esc(s.section_id) + '">' + esc(s.section_name) + '</option>'; });
            sectionSel.innerHTML = html;
            sectionSel.disabled = secs.length === 0;
        });
    }
    if (sectionSel) {
        sectionSel.addEventListener('change', function () {
            var sid = parseInt(sectionSel.value || '0', 10) || 0;
            var tbls = allTables.filter(function (t) { return t.section_id === sid; });
            var html = '<option value="">Select active work table</option>';
            tbls.forEach(function (t) { html += '<option value="' + esc(t.table_id) + '">' + esc(t.table_name) + '</option>'; });
            tableSel.innerHTML = html;
            tableSel.disabled = tbls.length === 0;
        });
    }

    function openAssignMode(preUid) {
        formTitle.textContent = 'Assign Access';
        formSub.textContent = 'Grant an initial role and organisational scope.';
        formAction.value = 'assign_role';
        changeWarn.hidden = true;
        roleSel.value = '';
        updateRoleFields();
        if (preUid && userSel) {
            userSel.value = String(preUid);
            hiddenUid.value = String(preUid);
            var opt = userSel.options[userSel.selectedIndex];
            sumName.textContent = opt ? (opt.getAttribute('data-name') || '—') : '—';
            sumMeta.textContent = opt ? ((opt.getAttribute('data-code') || '') + ' · ' + (opt.getAttribute('data-username') || '')) : '—';
            step1.hidden = true; step2.hidden = false;
            btnCancel.hidden = true; btnNext.hidden = true; btnBack.hidden = false; btnSubmit.hidden = false;
            btnSubmit.textContent = 'Assign Access';
        } else {
            step1.hidden = false; step2.hidden = true;
            btnCancel.hidden = false; btnNext.hidden = false; btnBack.hidden = true; btnSubmit.hidden = true;
        }
        formBackdrop.hidden = false;
        lockBody(true);
    }

    function openChangeMode(d) {
        formTitle.textContent = 'Change Assignment';
        formSub.textContent = 'Replace role or location atomically.';
        formAction.value = 'replace_assignment';
        hiddenUid.value = String(d.userId);
        sumName.textContent = d.name;
        sumMeta.textContent = d.username + ' · Current: ' + d.currRole + ' (' + d.currLoc + ')';
        changeWarn.hidden = false;
        roleSel.value = String(d.currRoleId || '');
        updateRoleFields();
        step1.hidden = true; step2.hidden = false;
        btnCancel.hidden = false; btnNext.hidden = true; btnBack.hidden = true; btnSubmit.hidden = false;
        btnSubmit.textContent = 'Confirm Change';
        formBackdrop.hidden = false;
        lockBody(true);
    }

    if (btnNext) {
        btnNext.addEventListener('click', function () {
            if (!userSel || !userSel.value) { return; }
            hiddenUid.value = userSel.value;
            var opt = userSel.options[userSel.selectedIndex];
            sumName.textContent = opt ? (opt.getAttribute('data-name') || '—') : '—';
            sumMeta.textContent = opt ? ((opt.getAttribute('data-code') || '') + ' · ' + (opt.getAttribute('data-username') || '')) : '—';
            step1.hidden = true; step2.hidden = false;
            btnCancel.hidden = true; btnNext.hidden = true; btnBack.hidden = false; btnSubmit.hidden = false;
            btnSubmit.textContent = 'Assign Access';
        });
    }
    if (btnBack) {
        btnBack.addEventListener('click', function () {
            step1.hidden = false; step2.hidden = true;
            btnCancel.hidden = false; btnNext.hidden = false; btnBack.hidden = true; btnSubmit.hidden = true;
        });
    }
    ['asg-open-assign'].forEach(function (id) {
        var el = document.getElementById(id);
        if (el) { el.addEventListener('click', function () { openAssignMode(''); }); }
    });
    ['asg-form-close', 'asg-btn-cancel'].forEach(function (id) {
        var el = document.getElementById(id);
        if (el) { el.addEventListener('click', function () { formBackdrop.hidden = true; if (!anyOpen()) { lockBody(false); } }); }
    });

    // 4-Tab Details Drawer
    var detBackdrop = document.getElementById('asg-detail-backdrop');
    var detBody = document.getElementById('asg-detail-body');
    var activeDet = null;
    var activeTab = 'overview';

    function openDetail(uid) {
        activeTab = 'overview';
        detBody.innerHTML = '<div class="asg-empty">Loading...</div>';
        detBackdrop.hidden = false;
        lockBody(true);
        fetch(apiUrl + '?action=details&user_id=' + encodeURIComponent(uid), { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (json) {
                if (!json || !json.ok || !json.data) {
                    detBody.innerHTML = '<div class="asg-empty">Unable to load details.</div>';
                    return;
                }
                activeDet = json.data;
                renderDetail();
            });
    }
    function kv(k, v) { return '<div class="asg-kv"><div class="asg-kv-k">' + esc(k) + '</div><div class="asg-kv-v">' + esc(v || '—') + '</div></div>'; }
    function dtab(k, lbl) { return '<button type="button" class="asg-dtab' + (activeTab === k ? ' is-active' : '') + '" data-dtab="' + esc(k) + '">' + esc(lbl) + '</button>'; }

    function renderDetail() {
        var u = activeDet.user, c = activeDet.current_assignment, perms = activeDet.permission_modules || [], hist = activeDet.history || [];
        var h = '<div class="asg-identity"><div><h3>' + esc(u.full_name) + '</h3><p>' + esc(u.employee_code) + ' · ' + esc(u.username) + (c ? ' · ' + esc(c.role_name) : '') + '</p></div><span class="asg-pill asg-pill-active">' + (c ? 'Active' : 'Unassigned') + '</span></div>'
            + '<div class="asg-dtabs">' + dtab('overview', 'Overview') + dtab('current', 'Current Assignment') + dtab('perms', 'Permissions') + dtab('history', 'History') + '</div><div id="asg-dtab-cont"></div>';
        detBody.innerHTML = h;
        detBody.querySelectorAll('.asg-dtab').forEach(function (b) {
            b.addEventListener('click', function () { activeTab = b.getAttribute('data-dtab'); renderDetail(); });
        });
        var cont = document.getElementById('asg-dtab-cont');
        if (activeTab === 'overview') {
            cont.innerHTML = '<div class="asg-kv-grid">' + kv('Staff Name', u.full_name) + kv('Employee Code', u.employee_code) + kv('Designation', u.designation) + kv('Username', u.username) + kv('Staff Status', u.staff_is_active ? 'Active' : 'Inactive') + kv('Account Status', u.account_status) + kv('Effective From', c ? c.effective_from : '—') + '</div>';
        } else if (activeTab === 'current') {
            cont.innerHTML = c ? '<div class="asg-kv-grid">' + kv('Role', c.role_name) + kv('Scope', c.scope_label) + kv('Court', c.court_name) + kv('Section', c.section_name) + kv('Work Table', c.table_name) + kv('Effective From', c.effective_from) + kv('Assigned By', c.assigned_by) + '</div>' : '<div class="asg-empty">No active assignment.</div>';
        } else if (activeTab === 'perms') {
            if (perms.length === 0) { cont.innerHTML = '<div class="asg-empty">No permissions mapped.</div>'; return; }
            var ph = '<div class="asg-info-box" style="margin-bottom:10px;">Operational access depends on assigned organisational scope and workflow rules.</div>';
            perms.forEach(function (m) {
                ph += '<div class="asg-tl-item"><strong>' + esc(m.module_name) + '</strong> (' + m.permissions.length + ')<div class="asg-sub">' + m.permissions.map(function (p) { return esc(p.permission_name); }).join(', ') + '</div></div>';
            });
            cont.innerHTML = ph;
        } else {
            cont.innerHTML = hist.length === 0 ? '<div class="asg-empty">No history records.</div>' : hist.map(function (hr) {
                return '<div class="asg-tl-item"><strong>' + esc(hr.role_name) + '</strong> — ' + esc(hr.location) + '<div class="asg-sub">' + esc(hr.effective_from) + ' → ' + esc(hr.effective_until) + ' · ' + esc(hr.status_label) + '</div></div>';
            }).join('');
        }
    }
    ['asg-detail-close', 'asg-detail-close-btn'].forEach(function (id) {
        var el = document.getElementById(id);
        if (el) { el.addEventListener('click', function () { detBackdrop.hidden = true; if (!anyOpen()) { lockBody(false); } }); }
    });

    // Revoke dialog
    var revBackdrop = document.getElementById('asg-revoke-backdrop');
    var revCancel = document.getElementById('asg-revoke-cancel');
    if (revCancel) { revCancel.addEventListener('click', function () { revBackdrop.hidden = true; if (!anyOpen()) { lockBody(false); } }); }

    app.addEventListener('click', function (ev) {
        var aBtn = ev.target.closest('[data-assign-user]');
        if (aBtn) { openAssignMode(aBtn.getAttribute('data-assign-user')); return; }
        var dBtn = ev.target.closest('[data-open-detail]');
        if (dBtn) { closeMenus(); openDetail(dBtn.getAttribute('data-open-detail')); return; }
        var cBtn = ev.target.closest('[data-open-change]');
        if (cBtn) {
            closeMenus();
            openChangeMode({
                userId: cBtn.getAttribute('data-open-change'),
                name: cBtn.getAttribute('data-name'),
                username: cBtn.getAttribute('data-username'),
                currRole: cBtn.getAttribute('data-curr-role'),
                currLoc: cBtn.getAttribute('data-curr-loc'),
                currRoleId: cBtn.getAttribute('data-curr-role-id')
            });
            return;
        }
        var rBtn = ev.target.closest('[data-open-revoke]');
        if (rBtn) {
            closeMenus();
            document.getElementById('asg-revoke-id').value = rBtn.getAttribute('data-open-revoke');
            document.getElementById('asg-revoke-body').innerHTML = '<strong>' + esc(rBtn.getAttribute('data-name')) + '</strong><br>' + esc(rBtn.getAttribute('data-role')) + ' — ' + esc(rBtn.getAttribute('data-loc'))
                + '<div class="asg-warn-box" style="margin-top:10px;margin-bottom:0;">This user will lose access to their assigned workspace. Previous assignment records will remain available in assignment history.</div>';
            revBackdrop.hidden = false;
            lockBody(true);
        }
    });

    document.addEventListener('keydown', function (ev) {
        if (ev.key !== 'Escape') { return; }
        if (revBackdrop && !revBackdrop.hidden) { revBackdrop.hidden = true; }
        else if (formBackdrop && !formBackdrop.hidden) { formBackdrop.hidden = true; }
        else if (detBackdrop && !detBackdrop.hidden) { detBackdrop.hidden = true; }
        else { closeMenus(); }
        if (!anyOpen()) { lockBody(false); }
    });
})();

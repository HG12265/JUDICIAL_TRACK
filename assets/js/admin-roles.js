/**
 * JUDICIAL TRACK — Super Admin Roles & Permissions (UI Phase 10)
 * Strictly CSP script-src 'self' compliant, strictly read-only.
 * Handles expandable module matrix, search/filters, mobile permission cards,
 * and on-demand 3-tab Role Details drawer (Overview, Permissions, Assigned Users).
 */
(function () {
    'use strict';

    var app = document.getElementById('rls-app');
    if (!app) { return; }

    var apiUrl = app.getAttribute('data-api-url') || '/admin/api/roles.php';
    var usersUrl = app.getAttribute('data-users-url') || '/admin/users/index.php';
    var assignUrl = app.getAttribute('data-assign-url') || '/admin/roles/assignments.php';
    var matrixData = { roles: [], modules: [] };
    try { matrixData = JSON.parse(app.getAttribute('data-matrix-json') || '{}') || matrixData; } catch (e) {}

    var roles = matrixData.roles || [];
    var modules = matrixData.modules || [];

    function esc(v) {
        return String(v == null ? '' : v)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }
    function lockBody(l) { document.body.classList.toggle('rls-lock', !!l); }

    var container = document.getElementById('rls-matrix-container');
    var searchInp = document.getElementById('rls-perm-search');
    var roleSel = document.getElementById('rls-filter-role');
    var modSel = document.getElementById('rls-filter-module');
    var mapSel = document.getElementById('rls-filter-map');
    var expandedMods = {};
    // Expand first module by default
    if (modules.length > 0) { expandedMods[modules[0].module_code] = true; }

    function renderMatrix() {
        if (!container) { return; }
        var q = (searchInp ? searchInp.value : '').trim().toLowerCase();
        var selectedRoleId = roleSel ? roleSel.value : '';
        var selectedMod = modSel ? modSel.value : '';
        var mapFilter = selectedRoleId && mapSel ? mapSel.value : '';
        var visibleRoles = selectedRoleId
            ? roles.filter(function (r) { return String(r.role_id) === String(selectedRoleId); })
            : roles;

        var html = '';
        var totalShown = 0;

        modules.forEach(function (mod) {
            if (selectedMod && mod.module_code !== selectedMod) { return; }
            var perms = mod.permissions.filter(function (p) {
                var matchQ = q === ''
                    || p.permission_name.toLowerCase().indexOf(q) !== -1
                    || p.permission_code.toLowerCase().indexOf(q) !== -1
                    || mod.module_name.toLowerCase().indexOf(q) !== -1;
                if (!matchQ) { return false; }
                if (selectedRoleId && mapFilter) {
                    var isMapped = !!p.roles[String(selectedRoleId)];
                    if (mapFilter === 'mapped' && !isMapped) { return false; }
                    if (mapFilter === 'unmapped' && isMapped) { return false; }
                }
                return true;
            });
            if (perms.length === 0) { return; }
            totalShown += perms.length;
            var isOpen = q !== '' || !!expandedMods[mod.module_code];

            html += '<div class="rls-mod">'
                + '<button type="button" class="rls-mod-head" data-toggle-mod="' + esc(mod.module_code) + '" aria-expanded="' + (isOpen ? 'true' : 'false') + '">'
                +   '<span class="rls-mod-title">' + esc(mod.module_name) + ' <span class="rls-mod-cnt">(' + esc(perms.length) + ')</span></span>'
                +   '<span class="rls-mod-chev">' + (isOpen ? '&#9650;' : '&#9660;') + '</span>'
                + '</button>';

            if (isOpen) {
                // Desktop comparison table
                html += '<div class="rls-table-wrap"><table class="rls-table"><thead><tr><th>Permission</th>';
                visibleRoles.forEach(function (rl) {
                    html += '<th>' + esc(rl.role_name) + '</th>';
                });
                html += '</tr></thead><tbody>';
                perms.forEach(function (p) {
                    html += '<tr><td>'
                        + '<div class="rls-perm-name">' + (p.conditional_note ? '<span class="rls-cond-dot" title="' + esc(p.conditional_note) + '"></span>' : '') + esc(p.permission_name) + '</div>'
                        + '<div class="rls-perm-code mono">' + esc(p.permission_code) + '</div>'
                        + (p.conditional_note ? '<div class="rls-perm-note">' + esc(p.conditional_note) + '</div>' : '')
                        + '</td>';
                    visibleRoles.forEach(function (rl) {
                        var has = !!p.roles[String(rl.role_id)];
                        html += '<td>' + (has
                            ? '<span class="rls-check" aria-label="Mapped">&#10003;</span>'
                            : '<span class="rls-dash" aria-label="Not mapped">&mdash;</span>') + '</td>';
                    });
                    html += '</tr>';
                });
                html += '</tbody></table></div>';

                // Mobile-friendly permission cards
                html += '<div class="rls-mperm-list">';
                perms.forEach(function (p) {
                    html += '<div class="rls-mperm">'
                        + '<div class="rls-perm-name">' + (p.conditional_note ? '<span class="rls-cond-dot"></span>' : '') + esc(p.permission_name) + '</div>'
                        + '<div class="rls-perm-code mono">' + esc(p.permission_code) + '</div>'
                        + (p.conditional_note ? '<div class="rls-perm-note">' + esc(p.conditional_note) + '</div>' : '');
                    visibleRoles.forEach(function (rl) {
                        var has = !!p.roles[String(rl.role_id)];
                        html += '<div class="rls-mperm-row"><span>' + esc(rl.role_name) + '</span>'
                            + '<span class="rls-mstate ' + (has ? 'is-yes' : 'is-no') + '">' + (has ? 'Mapped' : 'Not mapped') + '</span></div>';
                    });
                    html += '</div>';
                });
                html += '</div>';
            }
            html += '</div>';
        });

        container.innerHTML = totalShown === 0
            ? '<div class="rls-empty">No permissions match your current search or filter.</div>'
            : html;
    }

    if (searchInp) { searchInp.addEventListener('input', renderMatrix); }
    if (roleSel) {
        roleSel.addEventListener('change', function () {
            if (mapSel) {
                mapSel.disabled = !roleSel.value;
                if (!roleSel.value) { mapSel.value = ''; }
            }
            renderMatrix();
        });
    }
    if (modSel) { modSel.addEventListener('change', renderMatrix); }
    if (mapSel) { mapSel.addEventListener('change', renderMatrix); }

    document.getElementById('rls-expand-all').addEventListener('click', function () {
        modules.forEach(function (m) { expandedMods[m.module_code] = true; });
        renderMatrix();
    });
    document.getElementById('rls-collapse-all').addEventListener('click', function () {
        expandedMods = {};
        renderMatrix();
    });
    document.getElementById('rls-reset-filters').addEventListener('click', function () {
        if (searchInp) { searchInp.value = ''; }
        if (roleSel) { roleSel.value = ''; }
        if (modSel) { modSel.value = ''; }
        if (mapSel) { mapSel.value = ''; mapSel.disabled = true; }
        expandedMods = {};
        if (modules.length > 0) { expandedMods[modules[0].module_code] = true; }
        renderMatrix();
    });
    if (container) {
        container.addEventListener('click', function (ev) {
            var btn = ev.target.closest('[data-toggle-mod]');
            if (btn) {
                var code = btn.getAttribute('data-toggle-mod');
                expandedMods[code] = !expandedMods[code];
                renderMatrix();
            }
        });
    }

    // ------------------------------------------------------------------
    // Role Details Drawer (Overview, Permissions, Assigned Users)
    // ------------------------------------------------------------------
    var backdrop = document.getElementById('rls-drawer-backdrop');
    var drawerBody = document.getElementById('rls-drawer-body');
    var activeRoleData = null;
    var activeTab = 'overview';
    var detailSeq = 0;

    function openRoleDrawer(roleId) {
        activeTab = 'overview';
        drawerBody.innerHTML = '<div class="rls-loading">Loading role details...</div>';
        backdrop.hidden = false;
        lockBody(true);
        var mySeq = ++detailSeq;
        fetch(apiUrl + '?action=role_details&role_id=' + encodeURIComponent(roleId), { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (json) {
                if (mySeq !== detailSeq) { return; }
                if (!json || !json.ok || !json.data) {
                    drawerBody.innerHTML = '<div class="rls-empty">Unable to load role details.</div>';
                    return;
                }
                activeRoleData = json.data;
                renderRoleDrawer();
            }).catch(function () {
                if (mySeq !== detailSeq) { return; }
                drawerBody.innerHTML = '<div class="rls-empty">Unable to load role details right now.</div>';
            });
    }

    function kv(k, v) {
        return '<div class="rls-kv"><div class="rls-kv-k">' + esc(k) + '</div><div class="rls-kv-v">' + esc(v || '—') + '</div></div>';
    }
    function tabBtn(k, lbl) {
        return '<button type="button" role="tab" class="rls-tab' + (activeTab === k ? ' is-active' : '') + '" data-rtab="' + esc(k) + '">' + esc(lbl) + '</button>';
    }

    function renderRoleDrawer() {
        if (!activeRoleData) { return; }
        var r = activeRoleData.role;
        var html = '<div class="rls-identity">'
            + '<div><h3 class="rls-id-name">' + esc(r.role_name) + '</h3>'
            + '<div class="rls-id-sub mono">' + esc(r.role_code) + ' &middot; ' + esc(r.scope_label) + '</div></div>'
            + '<span class="rls-pill-active">Active</span>'
            + '</div>'
            + '<div class="rls-dstat-grid">'
            +   '<div class="rls-dstat"><div class="rls-dstat-val">' + esc(r.permission_count) + '</div><div class="rls-dstat-lbl">Mapped Permissions</div></div>'
            +   '<div class="rls-dstat"><div class="rls-dstat-val">' + esc(r.assigned_users) + '</div><div class="rls-dstat-lbl">Assigned Users</div></div>'
            +   '<div class="rls-dstat"><div class="rls-dstat-val">' + esc(r.module_count) + '</div><div class="rls-dstat-lbl">Permission Modules</div></div>'
            + '</div>'
            + '<div class="rls-tabs" role="tablist">'
            +   tabBtn('overview', 'Overview')
            +   tabBtn('permissions', 'Permissions')
            +   tabBtn('users', 'Assigned Users')
            + '</div><div id="rls-drawer-tab-content"></div>';
        drawerBody.innerHTML = html;

        drawerBody.querySelectorAll('.rls-tab').forEach(function (b) {
            b.addEventListener('click', function () {
                activeTab = b.getAttribute('data-rtab');
                renderRoleDrawer();
            });
        });

        var cont = document.getElementById('rls-drawer-tab-content');
        if (activeTab === 'overview') {
            cont.innerHTML = '<div class="rls-kv-grid">'
                + kv('Role Name', r.role_name)
                + kv('Role Code', r.role_code)
                + kv('Access Scope', r.scope_label)
                + kv('Required Assignment', r.required_assignment)
                + kv('Authentication Methods', (r.auth_methods || []).join(', '))
                + kv('QR Login Eligibility', r.qr_eligible ? 'Eligible (when issued & PIN set)' : 'Password-only')
                + '</div><p style="margin:12px 0 0;font-size:13.5px;color:#64748B;">' + esc(r.description) + '</p>';
        } else if (activeTab === 'permissions') {
            var mods = activeRoleData.modules || [];
            if (mods.length === 0) {
                cont.innerHTML = '<div class="rls-empty">No permissions are currently mapped to this role.</div>';
            } else {
                var phtml = '';
                mods.forEach(function (m) {
                    phtml += '<div class="rls-mod" style="margin-bottom:10px;"><div class="rls-mod-head" style="cursor:default;"><span class="rls-mod-title">' + esc(m.module_name) + ' <span class="rls-mod-cnt">(' + esc(m.permissions.length) + ')</span></span></div>'
                        + '<div class="rls-mperm-list" style="display:flex;">';
                    m.permissions.forEach(function (p) {
                        phtml += '<div class="rls-mperm"><div class="rls-mperm-row"><span class="rls-perm-name">' + esc(p.permission_name) + '</span><span class="rls-check">&#10003;</span></div>'
                            + '<div class="rls-perm-code mono">' + esc(p.permission_code) + '</div>'
                            + (p.conditional_note ? '<div class="rls-perm-note">' + esc(p.conditional_note) + '</div>' : '')
                            + '</div>';
                    });
                    phtml += '</div></div>';
                });
                cont.innerHTML = phtml;
            }
        } else if (activeTab === 'users') {
            loadRoleUsers(cont, r.role_id, 1);
        }
    }

    function loadRoleUsers(cont, roleId, page) {
        cont.innerHTML = '<div class="rls-loading">Loading assigned users...</div>';
        fetch(apiUrl + '?action=assigned_users&role_id=' + encodeURIComponent(roleId) + '&page=' + encodeURIComponent(page), { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (json) {
                if (!json || !json.ok || !json.data) {
                    cont.innerHTML = '<div class="rls-empty">Unable to load assigned users.</div>';
                    return;
                }
                var items = json.data.items || [];
                if (items.length === 0) {
                    cont.innerHTML = '<div class="rls-empty"><p style="margin:0 0 10px;">No users are currently assigned to this role.</p>'
                        + '<a class="rls-btn rls-btn-sm" href="' + esc(assignUrl) + '">Manage Access Assignments</a></div>';
                    return;
                }
                var h = '<div style="overflow-x:auto;"><table class="rls-sub-table"><thead><tr><th>Staff Name</th><th>Username</th><th>Court</th><th>Section</th><th>Work Table</th><th>Status</th><th>Action</th></tr></thead><tbody>';
                items.forEach(function (u) {
                    h += '<tr><td><strong>' + esc(u.full_name) + '</strong><div class="rls-perm-code mono">' + esc(u.employee_code) + '</div></td>'
                        + '<td class="mono">' + esc(u.username) + '</td>'
                        + '<td>' + esc(u.court_label) + '</td><td>' + esc(u.section_label) + '</td><td>' + esc(u.table_label) + '</td>'
                        + '<td><span class="' + (u.account_status === 'ACTIVE' ? 'rls-pill-active' : 'rls-pill-slate') + '">' + esc(u.account_status) + '</span></td>'
                        + '<td><a class="rls-act-btn" href="' + esc(usersUrl + '?view=' + u.user_id) + '">View Account</a></td></tr>';
                });
                h += '</tbody></table></div>';
                cont.innerHTML = h;
            }).catch(function () {
                cont.innerHTML = '<div class="rls-empty">Unable to load assigned users right now.</div>';
            });
    }

    app.addEventListener('click', function (ev) {
        var openBtn = ev.target.closest('[data-open-role]');
        if (openBtn) { openRoleDrawer(openBtn.getAttribute('data-open-role')); }
    });
    ['rls-drawer-close', 'rls-drawer-close-btn'].forEach(function (id) {
        var el = document.getElementById(id);
        if (el) { el.addEventListener('click', function () { backdrop.hidden = true; lockBody(false); }); }
    });
    document.addEventListener('keydown', function (ev) {
        if (ev.key === 'Escape' && backdrop && !backdrop.hidden) {
            backdrop.hidden = true;
            lockBody(false);
        }
    });

    renderMatrix();
})();

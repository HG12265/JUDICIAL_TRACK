/**
 * JUDICIAL TRACK — Super Admin User Account Management (UI Phase 09)
 * Strictly CSP script-src 'self' compliant. Zero external calls.
 * Web Crypto API secure password generator (no Math.random()), two-step create drawer,
 * dynamic role-dependent selectors, 4-tab account details, QR & PIN management,
 * login history, reset password drawer, and accessible confirmation dialogs.
 */
(function () {
    'use strict';

    var app = document.getElementById('usr-app');
    if (!app) { return; }

    var apiUrl = app.getAttribute('data-api-url') || '/admin/api/users.php';
    var printUrl = app.getAttribute('data-print-url') || '/admin/users/print_qr.php';
    var assignUrl = app.getAttribute('data-assign-url') || '/admin/roles/assignments.php';
    var csrfInput = document.querySelector('input[name="csrf_token"]');
    var csrfToken = csrfInput ? csrfInput.value : '';

    var allSections = [];
    var allTables = [];
    try { allSections = JSON.parse(app.getAttribute('data-sections-json') || '[]') || []; } catch (e) {}
    try { allTables = JSON.parse(app.getAttribute('data-tables-json') || '[]') || []; } catch (e) {}

    function esc(v) {
        return String(v == null ? '' : v)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }
    function initials(name) {
        var parts = String(name || '').trim().split(/\s+/);
        var out = '';
        for (var i = 0; i < parts.length && out.length < 2; i++) {
            if (parts[i]) { out += parts[i].charAt(0).toUpperCase(); }
        }
        return out || 'US';
    }
    function lockBody(l) { document.body.classList.toggle('usr-lock', !!l); }
    function anyOpen() {
        return ['usr-create-backdrop', 'usr-detail-backdrop', 'usr-reset-backdrop', 'usr-confirm-backdrop'].some(function (id) {
            var el = document.getElementById(id);
            return el && !el.hidden;
        });
    }

    // Cryptographically secure 16-char password generator (Web Crypto API)
    function generateSecurePassword() {
        var upper = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
        var lower = 'abcdefghijkmnopqrstuvwxyz';
        var digits = '23456789';
        var syms = '!@#$%^&*()-_=+';
        var all = upper + lower + digits + syms;
        var buf = new Uint32Array(20);
        window.crypto.getRandomValues(buf);
        var chars = [
            upper[buf[0] % upper.length],
            lower[buf[1] % lower.length],
            digits[buf[2] % digits.length],
            syms[buf[3] % syms.length]
        ];
        for (var i = 4; i < 16; i++) {
            chars.push(all[buf[i] % all.length]);
        }
        for (var j = chars.length - 1; j > 0; j--) {
            var k = buf[j % buf.length] % (j + 1);
            var tmp = chars[j]; chars[j] = chars[k]; chars[k] = tmp;
        }
        return chars.join('');
    }

    // Dismiss created banner
    var dismissCreated = document.getElementById('usr-dismiss-created');
    var createdCard = document.getElementById('usr-created-card');
    if (dismissCreated && createdCard) {
        dismissCreated.addEventListener('click', function () { createdCard.hidden = true; });
    }

    // More Filters toggle
    var moreBtn = document.getElementById('usr-more-filters-btn');
    var extraFilters = document.getElementById('usr-extra-filters');
    if (moreBtn && extraFilters) {
        moreBtn.addEventListener('click', function () {
            var open = extraFilters.classList.toggle('is-open');
            moreBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
        });
    }

    // Password Show/Hide toggles
    document.addEventListener('click', function (ev) {
        var tBtn = ev.target.closest('[data-toggle-pw]');
        if (tBtn) {
            var inp = document.getElementById(tBtn.getAttribute('data-toggle-pw'));
            if (!inp) { return; }
            var show = inp.type === 'password';
            inp.type = show ? 'text' : 'password';
            tBtn.textContent = show ? 'Hide' : 'Show';
        }
    });

    // Row kebab menus
    function closeAllMenus() {
        document.querySelectorAll('.usr-more-menu').forEach(function (m) { m.hidden = true; });
        document.querySelectorAll('.usr-more-btn').forEach(function (b) { b.setAttribute('aria-expanded', 'false'); });
    }
    document.addEventListener('click', function (ev) {
        var btn = ev.target.closest('.usr-more-btn');
        if (btn) {
            var menu = btn.closest('.usr-more-wrap').querySelector('.usr-more-menu');
            var wasHidden = menu.hidden;
            closeAllMenus();
            menu.hidden = !wasHidden;
            btn.setAttribute('aria-expanded', wasHidden ? 'true' : 'false');
            return;
        }
        if (!ev.target.closest('.usr-more-menu')) { closeAllMenus(); }
    });

    // ------------------------------------------------------------------
    // Two-Step Create User Account Drawer
    // ------------------------------------------------------------------
    var createBackdrop = document.getElementById('usr-create-backdrop');
    var step1 = document.getElementById('usr-step-1');
    var step2 = document.getElementById('usr-step-2');
    var stepInd1 = document.getElementById('usr-step-ind-1');
    var stepInd2 = document.getElementById('usr-step-ind-2');
    var stepNext = document.getElementById('usr-step-next');
    var stepBack = document.getElementById('usr-step-back');
    var createSubmit = document.getElementById('usr-create-submit');
    var step1Err = document.getElementById('usr-step1-err');

    var staffSel = document.getElementById('usr-staff-select');
    var usernameInp = document.getElementById('usr-input-username');
    var regenUserBtn = document.getElementById('usr-regen-username');
    var pwInp = document.getElementById('usr-input-password');
    var cfInp = document.getElementById('usr-input-confirm');
    var genPwBtn = document.getElementById('usr-gen-password');
    var genBar = document.getElementById('usr-gen-bar');
    var copyPwBtn = document.getElementById('usr-copy-password');

    var roleSel = document.getElementById('usr-role-select');
    var scopeInfo = document.getElementById('usr-scope-info');
    var wrapCourt = document.getElementById('usr-wrap-court');
    var wrapSection = document.getElementById('usr-wrap-section');
    var wrapTable = document.getElementById('usr-wrap-table');
    var assignCourt = document.getElementById('usr-assign-court');
    var assignSection = document.getElementById('usr-assign-section');
    var assignTable = document.getElementById('usr-assign-table');
    var assignTableLbl = document.getElementById('usr-assign-table-label');
    var tableHelp = document.getElementById('usr-table-help');

    var usernameEdited = false;
    var usernameSeq = 0;

    function suggestUsername(force) {
        if (!staffSel || !usernameInp) { return; }
        var sid = parseInt(staffSel.value || '0', 10) || 0;
        if (sid <= 0) { return; }
        var mySeq = ++usernameSeq;
        fetch(apiUrl + '?action=suggest_username&staff_id=' + encodeURIComponent(sid), { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (json) {
                if (mySeq !== usernameSeq) { return; }
                if (json && json.ok && json.data && json.data.username && (force || !usernameEdited)) {
                    usernameInp.value = json.data.username;
                    usernameEdited = false;
                }
            }).catch(function () {});
    }

    function clearSensitiveCreateFields() {
        if (pwInp) { pwInp.value = ''; pwInp.type = 'password'; }
        if (cfInp) { cfInp.value = ''; cfInp.type = 'password'; }
        if (genBar) { genBar.hidden = true; }
    }

    function formatStatus(code) {
        var map = {
            PENDING_PIN_SETUP: 'PIN Setup Pending',
            ACTIVE: 'Active',
            ENABLED: 'Enabled',
            DISABLED: 'Disabled',
            REVOKED: 'Revoked',
            LOCKED: 'Locked',
            NOT_ISSUED: 'Not Issued',
            NOT_ELIGIBLE: 'Not Eligible',
            PENDING_ACTIVATION: 'Pending Activation',
            SUSPENDED: 'Suspended',
            DEACTIVATED: 'Deactivated',
            SUCCESS: 'Successful',
            INVALID_CREDENTIALS: 'Invalid Credentials',
            ACCOUNT_LOCKED: 'Account Locked',
            ACCOUNT_INACTIVE: 'Account Inactive',
            LOGOUT: 'Signed Out'
        };
        var k = String(code || '').toUpperCase();
        return map[k] || String(code || '—').replace(/_/g, ' ');
    }
    function statusBadge(code) {
        var k = String(code || '').toUpperCase();
        var cls = 'usr-pill-slate';
        if (k === 'ACTIVE' || k === 'ENABLED' || k === 'SUCCESS') { cls = 'usr-pill-active'; }
        else if (k === 'PENDING_PIN_SETUP' || k === 'PENDING_ACTIVATION' || k === 'LOCKED' || k === 'ACCOUNT_LOCKED' || k === 'SUSPENDED') { cls = 'usr-pill-warn'; }
        else if (k === 'REVOKED' || k === 'INVALID_CREDENTIALS' || k === 'ACCOUNT_INACTIVE') { cls = 'usr-pill-danger'; }
        return '<span class="usr-pill ' + cls + '">' + esc(formatStatus(k)) + '</span>';
    }
    function kvHtml(k, htmlVal) {
        return '<div class="usr-kv"><div class="usr-kv-k">' + esc(k) + '</div><div class="usr-kv-v">' + htmlVal + '</div></div>';
    }

    var createForm = document.getElementById('usr-create-form');
    var createCancelBtn = document.getElementById('usr-create-cancel');
    var currentStep = 1;

    function showStep(num) {
        if (!step1 || !step2) { return; }
        var is2 = num === 2;
        currentStep = is2 ? 2 : 1;
        step1.hidden = is2;
        step2.hidden = !is2;
        stepInd1.classList.toggle('is-active', !is2);
        stepInd1.classList.toggle('is-done', is2);
        stepInd2.classList.toggle('is-active', is2);
        // Step 1: Cancel + Next | Step 2: Back + Create User Account
        if (createCancelBtn) { createCancelBtn.hidden = is2; }
        if (stepNext) { stepNext.hidden = is2; }
        if (stepBack) { stepBack.hidden = !is2; }
        if (createSubmit) { createSubmit.hidden = !is2; }
        if (is2 && staffSel) {
            var opt = staffSel.options[staffSel.selectedIndex];
            document.getElementById('usr-sum-name').textContent = opt ? (opt.getAttribute('data-name') || '—') : '—';
            document.getElementById('usr-sum-meta').textContent = (opt ? (opt.getAttribute('data-code') || '') : '') + ' · ' + (usernameInp ? usernameInp.value.trim() : '');
            updateRoleFields();
        }
    }

    if (createForm) {
        createForm.addEventListener('keydown', function (ev) {
            if (ev.key === 'Enter' && currentStep === 1 && ev.target.tagName !== 'TEXTAREA') {
                ev.preventDefault();
                if (stepNext && !stepNext.hidden) { stepNext.click(); }
            }
        });
    }

    function openCreateDrawer() {
        if (!createBackdrop) { return; }
        showStep(1);
        if (step1Err) { step1Err.hidden = true; }
        createBackdrop.hidden = false;
        lockBody(true);
        if (staffSel && staffSel.value) { suggestUsername(false); }
    }

    function closeCreateDrawer() {
        if (!createBackdrop) { return; }
        createBackdrop.hidden = true;
        clearSensitiveCreateFields();
        if (!anyOpen()) { lockBody(false); }
    }

    if (staffSel) {
        staffSel.addEventListener('change', function () {
            usernameEdited = false;
            suggestUsername(true);
        });
    }
    if (usernameInp) {
        usernameInp.addEventListener('input', function () { usernameEdited = true; });
    }
    if (regenUserBtn) {
        regenUserBtn.addEventListener('click', function () { suggestUsername(true); });
    }
    if (genPwBtn) {
        genPwBtn.addEventListener('click', function () {
            var pw = generateSecurePassword();
            pwInp.value = pw;
            cfInp.value = pw;
            if (genBar) { genBar.hidden = false; }
        });
    }
    if (copyPwBtn) {
        copyPwBtn.addEventListener('click', function () {
            if (navigator.clipboard && pwInp.value) {
                navigator.clipboard.writeText(pwInp.value).then(function () {
                    copyPwBtn.textContent = 'Copied';
                    setTimeout(function () { copyPwBtn.textContent = 'Copy'; }, 1600);
                }).catch(function () {});
            }
        });
    }

    if (stepNext) {
        stepNext.addEventListener('click', function () {
            var err = '';
            if (!staffSel || !staffSel.value) { err = 'Please select an eligible staff member.'; }
            else if (!usernameInp || usernameInp.value.trim().length < 3) { err = 'Please enter a valid username (min 3 characters).'; }
            else if (!pwInp || pwInp.value.length < 10) { err = 'Initial password must be at least 10 characters.'; }
            else if (pwInp.value !== cfInp.value) { err = 'Initial password and confirmation do not match.'; }
            if (err) {
                step1Err.textContent = err;
                step1Err.hidden = false;
                return;
            }
            step1Err.hidden = true;
            showStep(2);
        });
    }
    if (stepBack) { stepBack.addEventListener('click', function () { showStep(1); }); }

    // Role-dependent organisational fields
    function updateRoleFields() {
        if (!roleSel) { return; }
        var opt = roleSel.options[roleSel.selectedIndex];
        var scope = opt ? (opt.getAttribute('data-scope') || '') : '';
        scopeInfo.hidden = true;
        wrapCourt.hidden = true;
        wrapSection.hidden = true;
        wrapTable.hidden = true;
        assignCourt.required = false;
        assignSection.required = false;
        assignTable.required = false;
        assignCourt.value = '';
        assignSection.value = '';
        assignTable.value = '';
        assignSection.disabled = true;
        assignTable.disabled = true;
        tableHelp.hidden = true;

        if (scope === 'DISTRICT') {
            scopeInfo.textContent = 'District-wide administrative access across all courts. Password-only role (QR login disabled).';
            scopeInfo.hidden = false;
            assignCourt.disabled = true;
            assignSection.disabled = true;
            assignTable.disabled = true;
        } else if (scope === 'COURT') {
            scopeInfo.textContent = 'Court Administrator role is password-only (QR login disabled).';
            scopeInfo.hidden = false;
            wrapCourt.hidden = false;
            assignCourt.disabled = false;
            assignCourt.required = true;
            assignSection.disabled = true;
            assignTable.disabled = true;
        } else if (scope === 'SECTION') {
            wrapCourt.hidden = false;
            wrapSection.hidden = false;
            assignCourt.disabled = false;
            assignCourt.required = true;
            assignSection.required = true;
            assignTable.disabled = true;
        } else if (scope === 'TABLE') {
            wrapCourt.hidden = false;
            wrapSection.hidden = false;
            wrapTable.hidden = false;
            assignTableLbl.innerHTML = 'Assigned Physical Work Table <span class="usr-req">*</span>';
            assignCourt.disabled = false;
            assignCourt.required = true;
            assignSection.required = true;
            assignTable.required = true;
        } else if (scope === 'COMMON_FILING') {
            scopeInfo.textContent = 'Automatically linked to the district-level Common Filing Section (DIST-COMMON-FILING).';
            scopeInfo.hidden = false;
            wrapTable.hidden = false;
            assignTableLbl.textContent = 'Optional Common Filing Work Table';
            assignCourt.disabled = true;
            assignSection.disabled = true;
            assignTable.required = false;
            var cfTbls = allTables.filter(function (t) { return t.scope_level === 'DISTRICT'; });
            var html = '<option value="">Section-Wide Common Filing</option>';
            cfTbls.forEach(function (t) {
                html += '<option value="' + esc(t.table_id) + '">' + esc(t.table_name + ' (' + t.table_code + ')') + '</option>';
            });
            assignTable.innerHTML = html;
            assignTable.disabled = false;
        } else {
            assignCourt.disabled = true;
            assignSection.disabled = true;
            assignTable.disabled = true;
        }
    }

    if (roleSel) { roleSel.addEventListener('change', updateRoleFields); }
    if (assignCourt) {
        assignCourt.addEventListener('change', function () {
            var cid = parseInt(assignCourt.value || '0', 10) || 0;
            assignTable.innerHTML = '<option value="">Select section first</option>';
            assignTable.disabled = true;
            tableHelp.hidden = true;
            if (cid <= 0) {
                assignSection.innerHTML = '<option value="">Select court first</option>';
                assignSection.disabled = true;
                return;
            }
            var secs = allSections.filter(function (s) { return s.court_id === cid && s.scope_level === 'COURT'; });
            var html = '<option value="">Select active section</option>';
            secs.forEach(function (s) {
                html += '<option value="' + esc(s.section_id) + '">' + esc(s.section_name + ' (' + s.section_code + ')') + '</option>';
            });
            assignSection.innerHTML = html;
            assignSection.disabled = secs.length === 0;
        });
    }
    if (assignSection) {
        assignSection.addEventListener('change', function () {
            var sid = parseInt(assignSection.value || '0', 10) || 0;
            if (sid <= 0) {
                assignTable.innerHTML = '<option value="">Select section first</option>';
                assignTable.disabled = true;
                tableHelp.hidden = true;
                return;
            }
            var tbls = allTables.filter(function (t) { return t.section_id === sid; });
            if (tbls.length === 0) {
                assignTable.innerHTML = '<option value="">No active work tables</option>';
                assignTable.disabled = true;
                tableHelp.hidden = false;
                return;
            }
            tableHelp.hidden = true;
            var html = '<option value="">Select active work table</option>';
            tbls.forEach(function (t) {
                html += '<option value="' + esc(t.table_id) + '">' + esc(t.table_name + ' (' + t.table_code + ')') + '</option>';
            });
            assignTable.innerHTML = html;
            assignTable.disabled = false;
        });
    }

    var openCreateBtn = document.getElementById('usr-open-create');
    if (openCreateBtn) { openCreateBtn.addEventListener('click', openCreateDrawer); }
    ['usr-create-close', 'usr-create-cancel'].forEach(function (id) {
        var el = document.getElementById(id);
        if (el) { el.addEventListener('click', closeCreateDrawer); }
    });

    // ------------------------------------------------------------------
    // 4-Tab User Account Details Drawer
    // ------------------------------------------------------------------
    var detailBackdrop = document.getElementById('usr-detail-backdrop');
    var detailBody = document.getElementById('usr-detail-body');
    var activeDetail = null;
    var activeTab = 'overview';
    var detailSeq = 0;

    function openDetailDrawer(userId, tab) {
        activeTab = tab || 'overview';
        detailBody.innerHTML = '<div class="usr-loading">Loading account details...</div>';
        detailBackdrop.hidden = false;
        lockBody(true);
        var mySeq = ++detailSeq;
        fetch(apiUrl + '?action=details&user_id=' + encodeURIComponent(userId), { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (json) {
                if (mySeq !== detailSeq) { return; }
                if (!json || !json.ok || !json.data) {
                    detailBody.innerHTML = '<div class="usr-alert usr-alert-err">Unable to load account details.</div>';
                    return;
                }
                activeDetail = json.data;
                renderDetail();
            }).catch(function () {
                if (mySeq !== detailSeq) { return; }
                detailBody.innerHTML = '<div class="usr-alert usr-alert-err">Unable to load account details right now.</div>';
            });
    }

    function kv(k, v) {
        return '<div class="usr-kv"><div class="usr-kv-k">' + esc(k) + '</div><div class="usr-kv-v">' + esc(v || '—') + '</div></div>';
    }
    function tabBtn(k, lbl) {
        return '<button type="button" role="tab" class="usr-tab' + (activeTab === k ? ' is-active' : '') + '" data-dtab="' + esc(k) + '">' + esc(lbl) + '</button>';
    }

    function renderDetail() {
        if (!activeDetail) { return; }
        var u = activeDetail.user;
        var qr = activeDetail.qr;
        var ca = activeDetail.current_assignment;
        var hist = activeDetail.assignment_history || [];

        var html = '<div class="usr-identity">'
            + '<div class="usr-identity-main">'
            +   '<span class="usr-avatar usr-avatar-lg">' + esc(initials(u.full_name)) + '</span>'
            +   '<div><h3 class="usr-identity-name">' + esc(u.full_name) + '</h3>'
            +   '<div class="usr-identity-sub">' + esc(u.employee_code) + ' &middot; ' + esc(u.username) + (ca ? ' &middot; ' + esc(ca.role_name) : '') + '</div></div>'
            + '</div>'
            + '<span class="usr-pill ' + (u.is_locked ? 'usr-pill-warn' : (u.account_status === 'ACTIVE' ? 'usr-pill-active' : 'usr-pill-slate')) + '">' + esc(u.is_locked ? 'Locked' : u.account_status) + '</span>'
            + '</div>'
            + '<div class="usr-tabs" role="tablist">'
            +   tabBtn('overview', 'Overview')
            +   tabBtn('qr', 'Staff QR & PIN')
            +   tabBtn('assignment', 'Access Assignment')
            +   tabBtn('history', 'Login History')
            + '</div><div id="usr-detail-tab-content"></div>';
        detailBody.innerHTML = html;

        detailBody.querySelectorAll('.usr-tab').forEach(function (b) {
            b.addEventListener('click', function () {
                activeTab = b.getAttribute('data-dtab');
                renderDetail();
            });
        });

        var cont = document.getElementById('usr-detail-tab-content');
        if (activeTab === 'overview') {
            var methodReadable = u.last_login_method === 'Staff QR and PIN' ? 'QR and PIN'
                : (u.last_login_method === 'Username and Password' ? 'Username and Password' : 'Never signed in');
            var ovHtml = '<div class="usr-kv-grid">'
                + kv('Staff Name', u.full_name)
                + kv('Employee Code', u.employee_code)
                + kv('Designation', u.designation)
                + kv('Username', u.username)
                + kvHtml('Account Status', statusBadge(u.is_locked ? 'LOCKED' : u.account_status))
                + kvHtml('Staff Status', statusBadge(u.staff_is_active ? 'ACTIVE' : 'DEACTIVATED').replace('Deactivated', 'Inactive'))
                + kv('Account Created Date', u.created_at_ist)
                + kv('Last Successful Login', u.last_login_ist || 'Never signed in')
                + kv('Last Login Method', methodReadable)
                + kvHtml('Password Change Required', '<span class="usr-pill ' + (u.must_change_password ? 'usr-pill-warn' : 'usr-pill-slate') + '">' + (u.must_change_password ? 'Yes' : 'No') + '</span>')
                + (u.is_locked ? kv('Account Lock Expiry', u.locked_until_ist) : '')
                + '</div>'
                + '<div class="usr-qr-actions">'
                +   '<button type="button" class="usr-btn usr-btn-sm" data-open-reset="' + esc(u.user_id) + '" data-name="' + esc(u.full_name) + '" data-username="' + esc(u.username) + '">Reset Password</button>'
                + '</div>';
            cont.innerHTML = ovHtml;
        } else if (activeTab === 'qr') {
            if (!qr.eligible) {
                cont.innerHTML = '<div class="usr-tab-empty">QR login is unavailable for this account role.</div>';
            } else {
                var qDisplayStatus = qr.is_pin_locked ? 'LOCKED' : qr.credential_status;
                var qhtml = '<div class="usr-kv-grid">'
                    + kvHtml('QR Credential Status', statusBadge(qDisplayStatus))
                    + kvHtml('PIN Setup Status', '<span class="usr-pill ' + (qr.has_pin ? 'usr-pill-active' : 'usr-pill-warn') + '">' + (qr.has_pin ? 'Configured' : 'PIN Setup Pending') + '</span>')
                    + kv('QR Issued Date', qr.issued_at_ist)
                    + kv('Last Successful QR Sign-In', qr.last_used_ist)
                    + kv('Failed PIN Attempts', String(qr.failed_pin_attempts))
                    + kv('PIN Lock Status', qr.is_pin_locked ? ('Locked until ' + qr.locked_until_ist) : 'Not Locked')
                    + '</div><div class="usr-qr-actions">';
                if (qr.credential_status === 'NOT_ISSUED' || qr.credential_status === 'REVOKED') {
                    qhtml += qrPostBtn('qr_generate', u.user_id, 'Generate & Enable Staff QR', 'usr-btn-primary');
                } else {
                    if (qr.has_valid_print) {
                        qhtml += '<a class="usr-btn usr-btn-sm usr-btn-primary" href="' + esc(printUrl + '?user_id=' + u.user_id) + '" target="_blank" rel="noopener">Print QR Card</a>';
                    }
                    qhtml += '<button type="button" class="usr-btn usr-btn-sm" data-qr-confirm="qr_replace" data-uid="' + esc(u.user_id) + '">Reissue QR</button>';
                    qhtml += '<div class="usr-qr-menu-wrap">'
                        + '<button type="button" class="usr-btn usr-btn-sm usr-qr-more-btn" aria-haspopup="menu" aria-expanded="false">More Actions &#9662;</button>'
                        + '<div class="usr-qr-menu" role="menu" hidden>';
                    if (qr.credential_status === 'DISABLED') {
                        qhtml += qrMenuPost('qr_enable', u.user_id, 'Enable QR', 'is-success');
                    } else {
                        qhtml += '<button type="button" role="menuitem" class="usr-menu-item" data-qr-confirm="qr_disable" data-uid="' + esc(u.user_id) + '">Temporarily Disable QR</button>';
                    }
                    if (qr.has_pin) {
                        qhtml += '<button type="button" role="menuitem" class="usr-menu-item" data-qr-confirm="qr_reset_pin" data-uid="' + esc(u.user_id) + '">Reset PIN Enrolment</button>';
                    }
                    if (qr.is_pin_locked || qr.failed_pin_attempts > 0) {
                        qhtml += qrMenuPost('qr_unlock', u.user_id, 'Unlock PIN', '');
                    }
                    qhtml += '<button type="button" role="menuitem" class="usr-menu-item is-danger" data-qr-confirm="qr_revoke" data-uid="' + esc(u.user_id) + '">Revoke QR</button>';
                    qhtml += '</div></div>';
                }
                qhtml += '</div>';
                if (qr.credential_status === 'PENDING_PIN_SETUP') {
                    qhtml += '<div class="usr-qr-info" role="note">'
                        + '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" aria-hidden="true"><circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="1.8"/><path d="M12 10.5V16M12 7.5V8" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>'
                        + '<span>The staff member can scan this QR code and use their account password to set a secret PIN.</span></div>';
                }
                cont.innerHTML = qhtml;
            }
        } else if (activeTab === 'assignment') {
            var ahtml = '';
            if (!ca) {
                ahtml = '<div class="usr-tab-empty">No active assignment.</div>';
            } else {
                ahtml = '<div class="usr-kv-grid">'
                    + kv('Current Role', ca.role_name)
                    + kv('Assignment Scope', ca.scope)
                    + kv('Court', ca.court_name)
                    + kv('Section', ca.section_name)
                    + kv('Work Table', ca.table_name)
                    + kv('Assigned Date', ca.assigned_at)
                    + kv('Status', ca.status_label)
                    + '</div>';
            }
            ahtml += '<div class="usr-qr-actions"><a class="usr-btn usr-btn-sm" href="' + esc(assignUrl + '?change_user=' + u.user_id) + '">Change Role / Assignment</a></div>';
            if (hist.length > 0) {
                ahtml += '<details style="margin-top:14px;"><summary style="cursor:pointer;font-weight:700;font-size:13px;color:#10213D;">Assignment History (' + esc(hist.length) + ')</summary>'
                    + '<div style="overflow-x:auto;margin-top:8px;"><table class="usr-sub-table"><thead><tr><th>Role</th><th>Court</th><th>Section</th><th>Table</th><th>Assigned</th><th>Ended</th></tr></thead><tbody>';
                hist.forEach(function (h) {
                    ahtml += '<tr><td>' + esc(h.role_name) + '</td><td>' + esc(h.court_name) + '</td><td>' + esc(h.section_name) + '</td><td>' + esc(h.table_name) + '</td><td class="mono">' + esc(h.assigned_at) + '</td><td class="mono">' + esc(h.ended_at) + '</td></tr>';
                });
                ahtml += '</tbody></table></div></details>';
            }
            cont.innerHTML = ahtml;
        } else if (activeTab === 'history') {
            loadLoginHistory(cont, u.user_id, 1);
        }
    }

    function qrPostBtn(action, uid, label, cls) {
        return '<form method="post" action="/admin/users/index.php" style="display:inline;">'
            + '<input type="hidden" name="csrf_token" value="' + esc(csrfToken) + '">'
            + '<input type="hidden" name="action" value="' + esc(action) + '">'
            + '<input type="hidden" name="user_id" value="' + esc(uid) + '">'
            + '<button type="submit" class="usr-btn usr-btn-sm ' + esc(cls) + '">' + esc(label) + '</button></form>';
    }

    function qrMenuPost(action, uid, label, cls) {
        return '<form method="post" action="/admin/users/index.php" style="margin:0;">'
            + '<input type="hidden" name="csrf_token" value="' + esc(csrfToken) + '">'
            + '<input type="hidden" name="action" value="' + esc(action) + '">'
            + '<input type="hidden" name="user_id" value="' + esc(uid) + '">'
            + '<button type="submit" role="menuitem" class="usr-menu-item ' + esc(cls) + '">' + esc(label) + '</button></form>';
    }

    document.addEventListener('click', function (ev) {
        var qm = ev.target.closest('.usr-qr-more-btn');
        if (qm) {
            var menu = qm.closest('.usr-qr-menu-wrap').querySelector('.usr-qr-menu');
            var wasHidden = menu.hidden;
            document.querySelectorAll('.usr-qr-menu').forEach(function (m) { m.hidden = true; });
            menu.hidden = !wasHidden;
            qm.setAttribute('aria-expanded', wasHidden ? 'true' : 'false');
            return;
        }
        if (!ev.target.closest('.usr-qr-menu')) {
            document.querySelectorAll('.usr-qr-menu').forEach(function (m) { m.hidden = true; });
        }
    });

    function loadLoginHistory(container, userId, page) {
        container.innerHTML = '<div class="usr-loading">Loading login history...</div>';
        fetch(apiUrl + '?action=login_history&user_id=' + encodeURIComponent(userId) + '&page=' + encodeURIComponent(page), { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (json) {
                if (!json || !json.ok || !json.data) {
                    container.innerHTML = '<div class="usr-alert usr-alert-err">Unable to load login history.</div>';
                    return;
                }
                var items = json.data.items || [];
                if (items.length === 0) {
                    container.innerHTML = '<div class="usr-tab-empty">No login history recorded yet.</div>';
                    return;
                }
                var h = '<div style="overflow-x:auto;"><table class="usr-sub-table"><thead><tr><th>Date &amp; Time (IST)</th><th>Authentication Method</th><th>Result</th></tr></thead><tbody>';
                items.forEach(function (ev) {
                    h += '<tr><td class="mono">' + esc(ev.occurred_at_ist) + '</td><td>' + esc(ev.method_label) + '</td><td>' + statusBadge(ev.outcome) + '</td></tr>';
                });
                h += '</tbody></table></div>';
                container.innerHTML = h;
            }).catch(function () {
                container.innerHTML = '<div class="usr-alert usr-alert-err">Unable to load login history right now.</div>';
            });
    }

    ['usr-detail-close', 'usr-detail-close-btn'].forEach(function (id) {
        var el = document.getElementById(id);
        if (el) { el.addEventListener('click', function () { detailBackdrop.hidden = true; if (!anyOpen()) { lockBody(false); } }); }
    });

    // Reset Password Drawer
    var resetBackdrop = document.getElementById('usr-reset-backdrop');
    var resetGen = document.getElementById('usr-reset-gen');
    if (resetGen) {
        resetGen.addEventListener('click', function () {
            var pw = generateSecurePassword();
            document.getElementById('usr-reset-pw').value = pw;
            document.getElementById('usr-reset-confirm').value = pw;
        });
    }
    ['usr-reset-close', 'usr-reset-cancel'].forEach(function (id) {
        var el = document.getElementById(id);
        if (el) {
            el.addEventListener('click', function () {
                document.getElementById('usr-reset-pw').value = '';
                document.getElementById('usr-reset-confirm').value = '';
                resetBackdrop.hidden = true;
                if (!anyOpen()) { lockBody(false); }
            });
        }
    });

    // Shared Confirmation Dialog
    var confirmBackdrop = document.getElementById('usr-confirm-backdrop');
    function openConfirm(cfg) {
        document.getElementById('usr-confirm-title').textContent = cfg.title;
        document.getElementById('usr-confirm-body').innerHTML = cfg.body;
        document.getElementById('usr-confirm-action').value = cfg.action;
        document.getElementById('usr-confirm-user-id').value = cfg.userId;
        document.getElementById('usr-confirm-target-status').value = cfg.target || '';
        var sub = document.getElementById('usr-confirm-submit');
        sub.textContent = cfg.btnText;
        sub.className = 'usr-btn ' + (cfg.danger ? 'usr-btn-danger' : 'usr-btn-primary');
        confirmBackdrop.hidden = false;
        lockBody(true);
    }
    var confirmCancel = document.getElementById('usr-confirm-cancel');
    if (confirmCancel) { confirmCancel.addEventListener('click', function () { confirmBackdrop.hidden = true; if (!anyOpen()) { lockBody(false); } }); }

    // Delegated clicks
    document.addEventListener('click', function (ev) {
        var dBtn = ev.target.closest('[data-open-detail]');
        if (dBtn) { closeAllMenus(); openDetailDrawer(dBtn.getAttribute('data-open-detail'), dBtn.getAttribute('data-tab') || 'overview'); return; }
        var rBtn = ev.target.closest('[data-open-reset]');
        if (rBtn) {
            closeAllMenus();
            document.getElementById('usr-reset-user-id').value = rBtn.getAttribute('data-open-reset');
            document.getElementById('usr-reset-sub').textContent = rBtn.getAttribute('data-name') + ' (' + rBtn.getAttribute('data-username') + ')';
            document.getElementById('usr-reset-pw').value = '';
            document.getElementById('usr-reset-confirm').value = '';
            resetBackdrop.hidden = false;
            lockBody(true);
            return;
        }
        var sBtn = ev.target.closest('[data-acct-status]');
        if (sBtn) {
            closeAllMenus();
            var target = sBtn.getAttribute('data-target');
            var deact = target === 'DEACTIVATED';
            openConfirm({
                title: deact ? 'Deactivate Account?' : 'Activate / Unlock Account?',
                body: '<strong>' + esc(sBtn.getAttribute('data-name')) + '</strong> (<span class="mono">' + esc(sBtn.getAttribute('data-username')) + '</span>)<br>Role: ' + esc(sBtn.getAttribute('data-role')),
                action: 'change_status',
                userId: sBtn.getAttribute('data-acct-status'),
                target: target,
                btnText: deact ? 'Deactivate' : 'Activate',
                danger: deact
            });
            return;
        }
        var qBtn = ev.target.closest('[data-qr-confirm]');
        if (qBtn) {
            var qAct = qBtn.getAttribute('data-qr-confirm');
            var map = {
                qr_replace: { t: 'Replace Staff QR?', b: 'The previous QR card will stop working immediately and a new card must be issued.', l: 'Replace QR', d: true },
                qr_disable: { t: 'Disable QR Login?', b: 'Staff QR authentication will be temporarily unavailable for this user.', l: 'Disable QR', d: false },
                qr_reset_pin: { t: 'Reset Secret PIN Enrolment?', b: 'The staff member must complete PIN setup again using the approved flow.', l: 'Reset PIN', d: false },
                qr_revoke: { t: 'Revoke Staff QR?', b: 'The current QR credential will no longer be usable.', l: 'Revoke QR', d: true }
            };
            var m = map[qAct];
            if (m) {
                openConfirm({ title: m.t, body: m.b, action: qAct, userId: qBtn.getAttribute('data-uid'), target: '', btnText: m.l, danger: m.d });
            }
        }
    });

    // Escape key
    document.addEventListener('keydown', function (ev) {
        if (ev.key !== 'Escape') { return; }
        if (confirmBackdrop && !confirmBackdrop.hidden) { confirmBackdrop.hidden = true; }
        else if (resetBackdrop && !resetBackdrop.hidden) { resetBackdrop.hidden = true; }
        else if (createBackdrop && !createBackdrop.hidden) { closeCreateDrawer(); return; }
        else if (detailBackdrop && !detailBackdrop.hidden) { detailBackdrop.hidden = true; }
        else { closeAllMenus(); }
        if (!anyOpen()) { lockBody(false); }
    });

    // Auto-open Create drawer when coming from Staff Management (?staff_id=X) or on validation error
    var preStaff = parseInt(app.getAttribute('data-preselect-staff') || '0', 10) || 0;
    if (preStaff > 0 || app.getAttribute('data-reopen-create') === '1') {
        openCreateDrawer();
    }
    var autoView = parseInt(app.getAttribute('data-auto-view') || '0', 10) || 0;
    if (autoView > 0) {
        openDetailDrawer(autoView, app.getAttribute('data-auto-tab') || 'overview');
    }
})();

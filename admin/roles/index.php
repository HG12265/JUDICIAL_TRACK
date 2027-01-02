<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once dirname(__DIR__, 2) . '/includes/auth/SessionManager.php';
require_once dirname(__DIR__, 2) . '/includes/validation/Validator.php';
require_once dirname(__DIR__, 2) . '/includes/services/AuditService.php';
require_once dirname(__DIR__, 2) . '/includes/auth/AuthService.php';
require_once dirname(__DIR__, 2) . '/includes/middleware/AccessControl.php';
require_once dirname(__DIR__, 2) . '/includes/services/StaffQrCredentialService.php';
require_once dirname(__DIR__, 2) . '/includes/services/RolesAdminService.php';
require_once dirname(__DIR__, 2) . '/includes/layout/AdminLayout.php';

jt_send_security_headers();
$pdo = jt_db();
$authUser = AccessControl::requireSuperAdmin($pdo);

$stats = RolesAdminService::getStats($pdo);
$data = RolesAdminService::getOverviewAndMatrix($pdo);
$roles = $data['roles'];
$modules = $data['modules'];

$roleIconSvg = static function (string $code): string {
    return match ($code) {
        'SUPER_ADMIN' => '<svg viewBox="0 0 24 24" width="20" height="20" fill="none"><path d="M12 3L4.5 6.5V12C4.5 16.5 7.7 20.4 12 21.5C16.3 20.4 19.5 16.5 19.5 12V6.5L12 3Z" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/><path d="M9 12L11 14L15 10" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"/></svg>',
        'COURT_ADMIN' => '<svg viewBox="0 0 24 24" width="20" height="20" fill="none"><path d="M3 10L12 4L21 10H3ZM5 10V18M9.5 10V18M14.5 10V18M19 10V18M3 19.5H21" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>',
        'COMMON_FILING_STAFF' => '<svg viewBox="0 0 24 24" width="20" height="20" fill="none"><path d="M3.5 7.5A2 2 0 0 1 5.5 5.5H9.5L11.5 8H18.5A2 2 0 0 1 20.5 10V17A2 2 0 0 1 18.5 19H5.5A2 2 0 0 1 3.5 17V7.5Z" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/><path d="M12 11V16M9.5 13.5H14.5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>',
        'TABLE_STAFF' => '<svg viewBox="0 0 24 24" width="20" height="20" fill="none"><rect x="3.5" y="4.5" width="17" height="15" rx="2" stroke="currentColor" stroke-width="1.8"/><path d="M3.5 9.5H20.5M9.5 9.5V19.5M14.5 9.5V19.5" stroke="currentColor" stroke-width="1.8"/></svg>',
        default => '<svg viewBox="0 0 24 24" width="20" height="20" fill="none"><path d="M4.5 20V5.5A1.5 1.5 0 0 1 6 4H14A1.5 1.5 0 0 1 15.5 5.5V20M15.5 9.5H18A1.5 1.5 0 0 1 19.5 11V20M3 20H21" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>',
    };
};

AdminLayout::begin('Roles & Permissions', 'roles', $authUser, [
    ['label' => 'Roles & Permissions', 'href' => null],
]);
?>
<link rel="stylesheet" href="/assets/css/admin-roles.css?v=10.1">

<div class="rls-root"
     id="rls-app"
     data-api-url="/admin/api/roles.php"
     data-users-url="/admin/users/index.php"
     data-assign-url="/admin/roles/assignments.php"
     data-matrix-json="<?= e(json_encode($data, JSON_UNESCAPED_UNICODE)) ?>">

    <!-- Page Header -->
    <div class="rls-head">
        <div>
            <p class="rls-eyebrow">User Management</p>
            <div class="rls-title-row">
                <h1 class="rls-title">Roles &amp; Permissions</h1>
                <span class="rls-readonly-pill">Read-Only</span>
            </div>
            <p class="rls-subtitle">Review system roles, permissions and organisational access across the district.</p>
        </div>
        <a class="rls-btn rls-btn-primary" href="/admin/roles/assignments.php">Manage Access Assignments</a>
    </div>

    <!-- 4 Statistics Cards -->
    <section aria-label="Role and permission statistics">
        <div class="rls-stat-grid">
            <a class="rls-stat" href="#rls-overview">
                <span class="rls-stat-head"><span class="rls-stat-label">Total Roles</span><span class="rls-stat-ico ico-navy" aria-hidden="true"><svg viewBox="0 0 24 24" width="18" height="18" fill="none"><path d="M12 3L4.5 6.5V12C4.5 16.5 7.7 20.4 12 21.5C16.3 20.4 19.5 16.5 19.5 12V6.5L12 3Z" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/></svg></span></span>
                <span class="rls-stat-val"><?= e($stats['total_roles']) ?></span>
                <span class="rls-stat-note">Active system roles</span>
            </a>
            <a class="rls-stat" href="#rls-matrix">
                <span class="rls-stat-head"><span class="rls-stat-label">Total Permissions</span><span class="rls-stat-ico ico-blue" aria-hidden="true"><svg viewBox="0 0 24 24" width="18" height="18" fill="none"><circle cx="8.5" cy="12" r="3.5" stroke="currentColor" stroke-width="1.8"/><path d="M12 12H20M17.5 12V15" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg></span></span>
                <span class="rls-stat-val"><?= e($stats['total_permissions']) ?></span>
                <span class="rls-stat-note">Active permissions</span>
            </a>
            <a class="rls-stat" href="/admin/roles/assignments.php">
                <span class="rls-stat-head"><span class="rls-stat-label">Assigned Users</span><span class="rls-stat-ico ico-green" aria-hidden="true"><svg viewBox="0 0 24 24" width="18" height="18" fill="none"><circle cx="9.5" cy="8.5" r="3" stroke="currentColor" stroke-width="1.8"/><path d="M4 18.5C4.7 15.6 6.8 14 9.5 14C12.2 14 14.3 15.6 15 18.5M16 7.5A2.5 2.5 0 0 1 16 12.2M17 14.4C18.8 14.9 20 16.3 20.5 18.5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg></span></span>
                <span class="rls-stat-val"><?= e($stats['assigned_users']) ?></span>
                <span class="rls-stat-note">Users with active role</span>
            </a>
            <a class="rls-stat" href="#rls-matrix">
                <span class="rls-stat-head"><span class="rls-stat-label">Modules</span><span class="rls-stat-ico ico-gold" aria-hidden="true"><svg viewBox="0 0 24 24" width="18" height="18" fill="none"><path d="M12 4L4 8L12 12L20 8L12 4ZM4 12L12 16L20 12M4 16L12 20L20 16" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg></span></span>
                <span class="rls-stat-val"><?= e($stats['total_modules']) ?></span>
                <span class="rls-stat-note">Permission modules</span>
            </a>
        </div>
    </section>

    <!-- Role Overview Cards -->
    <section id="rls-overview" aria-labelledby="rls-overview-title">
        <h2 class="rls-section-title" id="rls-overview-title">Role Overview</h2>
        <div class="rls-role-grid">
            <?php foreach ($roles as $r): ?>
                <article class="rls-role-card">
                    <div class="rls-role-top">
                        <span class="rls-role-ico" aria-hidden="true"><?= $roleIconSvg($r['role_code']) ?></span>
                        <span class="rls-scope-pill"><?= e($r['scope_label']) ?></span>
                    </div>
                    <h3 class="rls-role-name"><?= e($r['role_name']) ?></h3>
                    <p class="rls-role-desc"><?= e($r['description']) ?></p>
                    <div class="rls-role-metrics">
                        <div><strong><?= e($r['assigned_users']) ?></strong> <span>Assigned Users</span></div>
                        <div><strong><?= e($r['permission_count']) ?></strong> <span>Permissions</span></div>
                    </div>
                    <button type="button" class="rls-btn rls-btn-sm rls-role-btn" data-open-role="<?= e($r['role_id']) ?>">View Permissions</button>
                </article>
            <?php endforeach; ?>
        </div>
    </section>

    <!-- Expandable Module-Based Permission Matrix -->
    <section class="rls-panel" id="rls-matrix" aria-labelledby="rls-matrix-title">
        <div class="rls-panel-head">
            <div>
                <h2 class="rls-panel-title" id="rls-matrix-title">Permission Matrix</h2>
                <p class="rls-panel-sub">Compare permissions mapped to each role. Operational access also depends on the assigned location and workflow rules.</p>
            </div>
            <div class="rls-legend" aria-label="Permission indicator legend">
                <span class="rls-leg-item"><span class="rls-check" aria-hidden="true">&#10003;</span> Mapped</span>
                <span class="rls-leg-item"><span class="rls-dash" aria-hidden="true">&mdash;</span> Not mapped</span>
                <span class="rls-leg-item"><span class="rls-cond-dot" aria-hidden="true"></span> Scope restricted</span>
            </div>
        </div>

        <div class="rls-toolbar">
            <div class="rls-search-wrap">
                <svg class="rls-search-ico" viewBox="0 0 24 24" width="16" height="16" fill="none" aria-hidden="true"><circle cx="11" cy="11" r="6.5" stroke="currentColor" stroke-width="1.9"/><path d="M16 16L20 20" stroke="currentColor" stroke-width="1.9" stroke-linecap="round"/></svg>
                <input class="rls-input rls-search-input" type="search" id="rls-perm-search" placeholder="Search permissions or modules" aria-label="Search permissions or modules">
            </div>
            <select class="rls-select" id="rls-filter-role" aria-label="Filter by role">
                <option value="">All Roles</option>
                <?php foreach ($roles as $r): ?>
                    <option value="<?= e($r['role_id']) ?>"><?= e($r['role_name']) ?></option>
                <?php endforeach; ?>
            </select>
            <select class="rls-select" id="rls-filter-module" aria-label="Filter by module">
                <option value="">All Modules</option>
                <?php foreach ($modules as $m): ?>
                    <option value="<?= e($m['module_code']) ?>"><?= e($m['module_name']) ?> (<?= e(count($m['permissions'])) ?>)</option>
                <?php endforeach; ?>
            </select>
            <select class="rls-select" id="rls-filter-map" aria-label="Filter mapping state" disabled>
                <option value="">All Permissions</option>
                <option value="mapped">Mapped Only</option>
                <option value="unmapped">Unmapped Only</option>
            </select>
            <div class="rls-toolbar-btns">
                <button type="button" class="rls-btn rls-btn-sm" id="rls-expand-all">Expand All</button>
                <button type="button" class="rls-btn rls-btn-sm" id="rls-collapse-all">Collapse All</button>
                <button type="button" class="rls-btn rls-btn-sm" id="rls-reset-filters">Reset</button>
            </div>
        </div>

        <div class="rls-matrix-container" id="rls-matrix-container"></div>
    </section>
</div>

<!-- Read-Only Role Details Drawer -->
<div class="rls-backdrop" id="rls-drawer-backdrop" hidden>
    <div class="rls-drawer" role="dialog" aria-modal="true" aria-labelledby="rls-drawer-title">
        <div class="rls-drawer-head">
            <div>
                <h2 class="rls-drawer-title" id="rls-drawer-title">Role Details</h2>
                <p class="rls-drawer-sub">Read-only role overview, permissions and assigned users</p>
            </div>
            <button type="button" class="rls-close" id="rls-drawer-close" aria-label="Close role details">&times;</button>
        </div>
        <div class="rls-drawer-body" id="rls-drawer-body">
            <div class="rls-loading">Loading role details...</div>
        </div>
        <div class="rls-drawer-foot">
            <button type="button" class="rls-btn" id="rls-drawer-close-btn">Close</button>
            <a class="rls-btn rls-btn-primary" href="/admin/roles/assignments.php">Manage Access Assignments</a>
        </div>
    </div>
</div>

<script src="/assets/js/admin-roles.js?v=10.0" defer></script>
<?php
AdminLayout::end();

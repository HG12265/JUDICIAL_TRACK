<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once dirname(__DIR__, 2) . '/includes/auth/SessionManager.php';
require_once dirname(__DIR__, 2) . '/includes/validation/Validator.php';
require_once dirname(__DIR__, 2) . '/includes/services/AuditService.php';
require_once dirname(__DIR__, 2) . '/includes/auth/AuthService.php';
require_once dirname(__DIR__, 2) . '/includes/middleware/AccessControl.php';
require_once dirname(__DIR__, 2) . '/includes/services/OrganisationService.php';
require_once dirname(__DIR__, 2) . '/includes/services/UserAdminService.php';
require_once dirname(__DIR__, 2) . '/includes/services/StaffQrCredentialService.php';
require_once dirname(__DIR__, 2) . '/includes/services/RolesAdminService.php';
require_once dirname(__DIR__, 2) . '/includes/services/AccessAssignmentAdminService.php';
require_once dirname(__DIR__, 2) . '/includes/layout/AdminLayout.php';

jt_send_security_headers();
$pdo = jt_db();
$authUser = AccessControl::requireSuperAdmin($pdo);

$initialsOf = static function (string $name): string {
    $parts = preg_split('/\s+/', trim($name)) ?: [];
    $init = '';
    foreach ($parts as $p) {
        if ($p !== '') {
            $init .= mb_strtoupper(mb_substr($p, 0, 1, 'UTF-8'), 'UTF-8');
            if (mb_strlen($init, 'UTF-8') >= 2) { break; }
        }
    }
    return $init !== '' ? $init : 'ST';
};

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    AccessControl::verifyCsrfOrAbort();
    $action = (string) ($_POST['action'] ?? '');

    try {
        if ($action === 'assign_role') {
            UserAdminService::assignRole($pdo, $_POST, (int) $authUser['user_id'], jt_client_ip());
            SessionManager::setFlash('success', 'Access assignment granted successfully.');
            jt_redirect('/admin/roles/assignments.php');
        } elseif ($action === 'replace_assignment') {
            $targetUserId = Validator::validatePositiveInt($_POST['user_id'] ?? null, 'User Account');
            UserAdminService::replaceUserAssignment($pdo, $targetUserId, $_POST, (int) $authUser['user_id'], jt_client_ip());
            SessionManager::setFlash('success', 'Assignment replaced atomically. Previous assignment retained in history and prior sessions invalidated.');
            jt_redirect('/admin/roles/assignments.php?history_user=' . $targetUserId);
        } elseif ($action === 'revoke_assignment') {
            $assignmentId = Validator::validatePositiveInt($_POST['assignment_id'] ?? null, 'Assignment ID');
            UserAdminService::deactivateAssignment($pdo, $assignmentId, (int) $authUser['user_id'], jt_client_ip());
            SessionManager::setFlash('success', 'Access assignment revoked and archived to history.');
            jt_redirect('/admin/roles/assignments.php');
        }
    } catch (Throwable $e) {
        $error = $e instanceof InvalidArgumentException || $e instanceof RuntimeException
            ? $e->getMessage()
            : 'Unable to update access assignment.';
    }
}

$changeUserId = Validator::validateOptionalPositiveInt($_GET['change_user'] ?? null, 'User') ?? 0;
$historyUserId = Validator::validateOptionalPositiveInt($_GET['history_user'] ?? null, 'User') ?? 0;
$activeTab = strtolower(trim((string) ($_GET['tab'] ?? ($historyUserId > 0 ? 'history' : 'active'))));
if (!in_array($activeTab, ['active', 'awaiting', 'history'], true)) { $activeTab = 'active'; }

$search = trim(Validator::cleanString($_GET['search'] ?? '', 100));
$roleFilter = trim(Validator::cleanString($_GET['role_code'] ?? '', 50));
$scopeFilter = strtoupper(trim(Validator::cleanString($_GET['scope'] ?? '', 30)));
$courtFilter = (int) ($_GET['court_id'] ?? 0);
$sectionFilter = (int) ($_GET['section_id'] ?? 0);
$tableFilter = (int) ($_GET['table_id'] ?? 0);
$page = max(1, (int) ($_GET['page'] ?? 1));
$pageSize = (int) ($_GET['page_size'] ?? 10);
if (!in_array($pageSize, [10, 25, 50], true)) { $pageSize = 10; }

$conflicts = UserAdminService::listConflictingUsers($pdo);
$unassignedUsers = UserAdminService::listUsersWithoutActiveAssignment($pdo);
$stats = AccessAssignmentAdminService::getStats($pdo, count($unassignedUsers));

$roles = UserAdminService::listRolesWithPermissions($pdo);
$courts = OrganisationService::listCourts($pdo, '', 'active');
$sections = OrganisationService::listSections($pdo, null, '', 'active', false);
$tables = OrganisationService::listTables($pdo, null, null, '', 'active');

$activeDir = AccessAssignmentAdminService::listActiveAssignments($pdo, [
    'search'     => $search,
    'role_code'  => $roleFilter,
    'scope'      => $scopeFilter,
    'court_id'   => $courtFilter,
    'section_id' => $sectionFilter,
    'table_id'   => $tableFilter,
], $page, $pageSize);

$historyDir = AccessAssignmentAdminService::listHistory($pdo, [
    'user_id'   => $historyUserId,
    'search'    => $search,
    'role_code' => $roleFilter,
    'court_id'  => $courtFilter,
], $page, $pageSize);

$sectionsJson = [];
foreach ($sections as $sc) {
    $sectionsJson[] = [
        'section_id'   => (int) $sc['section_id'],
        'court_id'     => $sc['court_id'] !== null ? (int) $sc['court_id'] : null,
        'scope_level'  => (string) $sc['scope_level'],
        'section_name' => (string) $sc['section_name'],
        'section_code' => (string) $sc['section_code'],
    ];
}
$tablesJson = [];
foreach ($tables as $tb) {
    $tablesJson[] = [
        'table_id'    => (int) $tb['table_id'],
        'section_id'  => (int) $tb['section_id'],
        'court_id'    => $tb['court_id'] !== null ? (int) $tb['court_id'] : null,
        'table_name'  => (string) $tb['table_name'],
        'table_code'  => (string) $tb['table_code'],
        'scope_level' => (string) $tb['scope_level'],
    ];
}

$buildUrl = static function (array $override = []) use ($activeTab, $search, $roleFilter, $scopeFilter, $courtFilter, $sectionFilter, $tableFilter, $pageSize): string {
    $p = array_merge([
        'tab'        => $activeTab !== 'active' ? $activeTab : '',
        'search'     => $search,
        'role_code'  => $roleFilter,
        'scope'      => $scopeFilter,
        'court_id'   => $courtFilter > 0 ? $courtFilter : '',
        'section_id' => $sectionFilter > 0 ? $sectionFilter : '',
        'table_id'   => $tableFilter > 0 ? $tableFilter : '',
        'page_size'  => $pageSize !== 10 ? $pageSize : '',
    ], $override);
    $clean = array_filter($p, static fn ($v): bool => $v !== '' && $v !== null && $v !== 0);
    return '/admin/roles/assignments.php' . (count($clean) > 0 ? '?' . http_build_query($clean) : '');
};

$extraCount = ($roleFilter !== '' ? 1 : 0) + ($scopeFilter !== '' ? 1 : 0)
    + ($courtFilter > 0 ? 1 : 0) + ($sectionFilter > 0 ? 1 : 0) + ($tableFilter > 0 ? 1 : 0);

AdminLayout::begin('Access Assignments', 'assignments', $authUser, [
    ['label' => 'Access Assignments', 'href' => null],
]);
?>
<link rel="stylesheet" href="/assets/css/admin-assignments.css?v=11.0">

<div class="asg-root"
     id="asg-app"
     data-api-url="/admin/api/assignments.php"
     data-users-url="/admin/users/index.php"
     data-sections-json="<?= e(json_encode($sectionsJson, JSON_UNESCAPED_UNICODE)) ?>"
     data-tables-json="<?= e(json_encode($tablesJson, JSON_UNESCAPED_UNICODE)) ?>"
     data-change-user="<?= e($changeUserId) ?>">

    <!-- Page Header -->
    <div class="asg-head">
        <div>
            <p class="asg-eyebrow">User Management</p>
            <h1 class="asg-title">Access Assignment Management</h1>
            <p class="asg-subtitle">Manage staff roles, organisational access and assignment history across the district.</p>
        </div>
        <div class="asg-head-actions">
            <?php if (count($conflicts) > 0): ?>
                <a class="asg-btn asg-btn-danger-outline" href="/admin/roles/reconcile.php">Reconcile Conflicts (<?= e(count($conflicts)) ?>)</a>
            <?php endif; ?>
            <a class="asg-btn" href="/admin/roles/index.php">View Permissions</a>
            <button type="button" class="asg-btn asg-btn-primary" id="asg-open-assign">+ Assign Access</button>
        </div>
    </div>

    <?php if ($error !== ''): ?>
        <div class="asg-alert asg-alert-err" role="alert"><?= e($error) ?></div>
    <?php endif; ?>

    <!-- 5 Summary Cards -->
    <section aria-label="Access assignment summary">
        <div class="asg-stat-grid">
            <a class="asg-stat <?= ($activeTab === 'active' && $scopeFilter === '') ? 'is-selected' : '' ?>" href="<?= e($buildUrl(['tab' => 'active', 'scope' => '', 'page' => 1])) ?>">
                <span class="asg-stat-label">Active Assignments</span>
                <span class="asg-stat-val"><?= e($stats['active_assignments']) ?></span>
                <span class="asg-stat-note">Distinct assigned users</span>
            </a>
            <a class="asg-stat <?= $activeTab === 'awaiting' ? 'is-selected' : '' ?>" href="<?= e($buildUrl(['tab' => 'awaiting', 'scope' => '', 'page' => 1])) ?>">
                <span class="asg-stat-label">Awaiting Assignment</span>
                <span class="asg-stat-val"><?= e($stats['awaiting_assignment']) ?></span>
                <span class="asg-stat-note">Eligible unassigned accounts</span>
            </a>
            <a class="asg-stat <?= $scopeFilter === 'DISTRICT_GROUP' ? 'is-selected' : '' ?>" href="<?= e($buildUrl(['tab' => 'active', 'scope' => 'DISTRICT_GROUP', 'page' => 1])) ?>">
                <span class="asg-stat-label">District-Level Access</span>
                <span class="asg-stat-val"><?= e($stats['district_level']) ?></span>
                <span class="asg-stat-note">Super Admin &amp; Common Filing</span>
            </a>
            <a class="asg-stat <?= $scopeFilter === 'COURT_GROUP' ? 'is-selected' : '' ?>" href="<?= e($buildUrl(['tab' => 'active', 'scope' => 'COURT_GROUP', 'page' => 1])) ?>">
                <span class="asg-stat-label">Court-Level Access</span>
                <span class="asg-stat-val"><?= e($stats['court_level']) ?></span>
                <span class="asg-stat-note">Court Administrators</span>
            </a>
            <a class="asg-stat <?= $scopeFilter === 'SEC_TBL_GROUP' ? 'is-selected' : '' ?>" href="<?= e($buildUrl(['tab' => 'active', 'scope' => 'SEC_TBL_GROUP', 'page' => 1])) ?>">
                <span class="asg-stat-label">Section &amp; Table Access</span>
                <span class="asg-stat-val"><?= e($stats['section_table_level']) ?></span>
                <span class="asg-stat-note">Section &amp; Table Staff</span>
            </a>
        </div>
    </section>

    <!-- Main 3-Tab Directory Card -->
    <section class="asg-panel">
        <div class="asg-tabs" role="tablist">
            <a class="asg-tab <?= $activeTab === 'active' ? 'is-active' : '' ?>" href="<?= e($buildUrl(['tab' => 'active', 'page' => 1])) ?>">
                Active Assignments <span class="asg-tab-cnt"><?= e($stats['active_assignments']) ?></span>
            </a>
            <a class="asg-tab <?= $activeTab === 'awaiting' ? 'is-active' : '' ?>" href="<?= e($buildUrl(['tab' => 'awaiting', 'page' => 1])) ?>">
                Awaiting Assignment <span class="asg-tab-cnt"><?= e($stats['awaiting_assignment']) ?></span>
            </a>
            <a class="asg-tab <?= $activeTab === 'history' ? 'is-active' : '' ?>" href="<?= e($buildUrl(['tab' => 'history', 'page' => 1])) ?>">
                Assignment History
            </a>
        </div>

        <?php if ($activeTab !== 'awaiting'): ?>
            <form method="get" action="/admin/roles/assignments.php" class="asg-toolbar">
                <input type="hidden" name="tab" value="<?= e($activeTab) ?>">
                <input type="hidden" name="page_size" value="<?= e($pageSize) ?>">
                <div class="asg-toolbar-primary">
                    <input class="asg-input asg-search" type="search" name="search" value="<?= e($search) ?>" placeholder="Search staff name, employee code or username">
                    <button type="button" class="asg-btn" id="asg-more-btn" aria-expanded="<?= $extraCount > 0 ? 'true' : 'false' ?>">More Filters</button>
                    <button type="submit" class="asg-btn asg-btn-primary">Apply</button>
                    <a class="asg-btn" href="/admin/roles/assignments.php?tab=<?= e($activeTab) ?>">Reset</a>
                </div>
                <div class="asg-toolbar-extra <?= $extraCount > 0 ? 'is-open' : '' ?>" id="asg-extra-filters">
                    <select class="asg-select" name="role_code" aria-label="Authorised role">
                        <option value="">All Roles</option>
                        <?php foreach ($roles as $rl): ?>
                            <option value="<?= e($rl['role_code']) ?>" <?= $roleFilter === $rl['role_code'] ? 'selected' : '' ?>><?= e($rl['role_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <select class="asg-select" name="scope" aria-label="Access scope">
                        <option value="">All Scopes</option>
                        <option value="DISTRICT_GROUP" <?= $scopeFilter === 'DISTRICT_GROUP' ? 'selected' : '' ?>>District-Level (Admin + CF)</option>
                        <option value="COURT_GROUP" <?= $scopeFilter === 'COURT_GROUP' ? 'selected' : '' ?>>Court-Level</option>
                        <option value="SEC_TBL_GROUP" <?= $scopeFilter === 'SEC_TBL_GROUP' ? 'selected' : '' ?>>Section &amp; Table</option>
                    </select>
                    <select class="asg-select" name="court_id" aria-label="Court">
                        <option value="">All Courts</option>
                        <?php foreach ($courts as $c): ?>
                            <option value="<?= e($c['court_id']) ?>" <?= $courtFilter === (int) $c['court_id'] ? 'selected' : '' ?>><?= e($c['court_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </form>
        <?php endif; ?>

        <?php if ($activeTab === 'active'): ?>
            <?php if (count($activeDir['items']) === 0): ?>
                <div class="asg-empty">No active assignments match the current filters.</div>
            <?php else: ?>
                <div class="asg-table-wrap">
                    <table class="asg-table">
                        <thead><tr><th>Staff Member</th><th>Authorised Role</th><th>Assigned Location</th><th>Effective From</th><th>Status</th><th class="actions-col">Actions</th></tr></thead>
                        <tbody>
                            <?php foreach ($activeDir['items'] as $a): ?>
                                <tr>
                                    <td>
                                        <div class="asg-person">
                                            <span class="asg-avatar"><?= e($initialsOf($a['full_name'])) ?></span>
                                            <div>
                                                <div class="asg-name"><?= e($a['full_name']) ?></div>
                                                <div class="asg-sub mono"><?= e($a['employee_code']) ?> &middot; <?= e($a['username']) ?></div>
                                            </div>
                                        </div>
                                    </td>
                                    <td><strong><?= e($a['role_name']) ?></strong></td>
                                    <td><?= e($a['location']) ?></td>
                                    <td class="mono"><?= e($a['effective_from']) ?></td>
                                    <td><span class="asg-pill asg-pill-active">Active</span></td>
                                    <td class="actions-col">
                                        <div class="asg-row-actions">
                                            <button type="button" class="asg-act-btn" data-open-detail="<?= e($a['user_id']) ?>">View</button>
                                            <button type="button" class="asg-act-btn"
                                                    data-open-change="<?= e($a['user_id']) ?>"
                                                    data-name="<?= e($a['full_name']) ?>"
                                                    data-username="<?= e($a['username']) ?>"
                                                    data-curr-role="<?= e($a['role_name']) ?>"
                                                    data-curr-loc="<?= e($a['location']) ?>"
                                                    data-curr-role-id="<?= e($a['role_id']) ?>">Change Assignment</button>
                                            <div class="asg-more-wrap">
                                                <button type="button" class="asg-act-btn asg-more-btn" aria-haspopup="menu" aria-expanded="false">&#8942;</button>
                                                <div class="asg-more-menu" role="menu" hidden>
                                                    <a role="menuitem" class="asg-menu-item" href="/admin/roles/assignments.php?history_user=<?= e($a['user_id']) ?>">Assignment History</a>
                                                    <a role="menuitem" class="asg-menu-item" href="/admin/users/index.php?view=<?= e($a['user_id']) ?>">View User Account</a>
                                                    <button type="button" role="menuitem" class="asg-menu-item is-danger"
                                                            data-open-revoke="<?= e($a['assignment_id']) ?>"
                                                            data-name="<?= e($a['full_name']) ?>"
                                                            data-role="<?= e($a['role_name']) ?>"
                                                            data-loc="<?= e($a['location']) ?>">Revoke Access</button>
                                                </div>
                                            </div>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <div class="asg-pagination">
                    <span>Showing <?= e(count($activeDir['items'])) ?> of <?= e($activeDir['total']) ?></span>
                    <div class="asg-page-nav">
                        <?php if ($activeDir['page'] > 1): ?><a class="asg-act-btn" href="<?= e($buildUrl(['page' => $activeDir['page'] - 1])) ?>">&laquo; Prev</a><?php endif; ?>
                        <span>Page <?= e($activeDir['page']) ?> / <?= e($activeDir['total_pages']) ?></span>
                        <?php if ($activeDir['page'] < $activeDir['total_pages']): ?><a class="asg-act-btn" href="<?= e($buildUrl(['page' => $activeDir['page'] + 1])) ?>">Next &raquo;</a><?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>

        <?php elseif ($activeTab === 'awaiting'): ?>
            <?php if (count($unassignedUsers) === 0): ?>
                <div class="asg-empty asg-empty-ok">All eligible accounts have an active assignment.</div>
            <?php else: ?>
                <div class="asg-table-wrap">
                    <table class="asg-table">
                        <thead><tr><th>Staff Member</th><th>Employee Code</th><th>Username</th><th>Designation</th><th>Account Status</th><th class="actions-col">Action</th></tr></thead>
                        <tbody>
                            <?php foreach ($unassignedUsers as $u): ?>
                                <tr>
                                    <td><strong><?= e($u['full_name']) ?></strong></td>
                                    <td class="mono"><?= e($u['employee_code'] ?? '—') ?></td>
                                    <td class="mono"><?= e($u['username']) ?></td>
                                    <td><?= e($u['designation'] ?? '—') ?></td>
                                    <td><span class="asg-pill asg-pill-active"><?= e($u['account_status']) ?></span></td>
                                    <td class="actions-col">
                                        <button type="button" class="asg-btn asg-btn-sm asg-btn-primary" data-assign-user="<?= e($u['user_id']) ?>">Assign Access</button>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>

        <?php else: ?>
            <?php if (count($historyDir['items']) === 0): ?>
                <div class="asg-empty">No assignment history records match the current filters.</div>
            <?php else: ?>
                <div class="asg-table-wrap">
                    <table class="asg-table">
                        <thead><tr><th>Staff Member</th><th>Role</th><th>Assigned Location</th><th>Effective From</th><th>Effective Until</th><th>Assigned By</th><th>Status</th></tr></thead>
                        <tbody>
                            <?php foreach ($historyDir['items'] as $hr): ?>
                                <tr>
                                    <td><strong><?= e($hr['full_name']) ?></strong><div class="asg-sub mono"><?= e($hr['username']) ?></div></td>
                                    <td><?= e($hr['role_name']) ?></td>
                                    <td><?= e($hr['location']) ?></td>
                                    <td class="mono"><?= e($hr['effective_from']) ?></td>
                                    <td class="mono"><?= e($hr['effective_until']) ?></td>
                                    <td><?= e($hr['assigned_by']) ?></td>
                                    <td><span class="asg-pill <?= $hr['is_active'] ? 'asg-pill-active' : 'asg-pill-slate' ?>"><?= e($hr['status_label']) ?></span></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </section>
</div>

<!-- Assign / Change Assignment Drawer -->
<div class="asg-backdrop" id="asg-form-backdrop" hidden>
    <div class="asg-drawer" role="dialog" aria-modal="true" aria-labelledby="asg-form-title">
        <div class="asg-drawer-head">
            <div>
                <h2 class="asg-drawer-title" id="asg-form-title">Assign Access</h2>
                <p class="asg-drawer-sub" id="asg-form-sub">Grant an initial role and organisational scope.</p>
            </div>
            <button type="button" class="asg-close" id="asg-form-close" aria-label="Close">&times;</button>
        </div>

        <form method="post" action="/admin/roles/assignments.php" class="asg-drawer-form" id="asg-form" novalidate>
            <?= SessionManager::csrfField() ?>
            <input type="hidden" name="action" id="asg-form-action" value="assign_role">
            <input type="hidden" name="user_id" id="asg-hidden-uid" value="">

            <div class="asg-drawer-body">
                <!-- Step 1: Select User (Assign Mode) -->
                <div id="asg-step-1">
                    <?php if (count($unassignedUsers) === 0): ?>
                        <div class="asg-empty asg-empty-ok">All eligible accounts have an active assignment.</div>
                    <?php else: ?>
                        <div class="asg-field">
                            <label class="asg-label" for="asg-user-select">Select Eligible User Account <span class="asg-req">*</span></label>
                            <select class="asg-select" id="asg-user-select">
                                <option value="">Select unassigned active account</option>
                                <?php foreach ($unassignedUsers as $u): ?>
                                    <option value="<?= e($u['user_id']) ?>"
                                            data-name="<?= e($u['full_name']) ?>"
                                            data-code="<?= e($u['employee_code'] ?? '') ?>"
                                            data-username="<?= e($u['username']) ?>">
                                        <?= e($u['full_name']) ?> (<?= e($u['username']) ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- Step 2: Role & Location (Assign & Change Mode) -->
                <div id="asg-step-2" hidden>
                    <div class="asg-summary-box" id="asg-selected-summary">
                        <strong id="asg-sum-name">—</strong>
                        <span class="mono" id="asg-sum-meta">—</span>
                    </div>
                    <div class="asg-warn-box" id="asg-change-warn" hidden>
                        Previous assignment will be closed and retained in history. Active sessions under the old role will be invalidated.
                    </div>
                    <div class="asg-field">
                        <label class="asg-label" for="asg-role-select">Authorised Role <span class="asg-req">*</span></label>
                        <select class="asg-select" id="asg-role-select" name="role_id" required>
                            <option value="">Select role</option>
                            <?php foreach ($roles as $rl): ?>
                                <option value="<?= e($rl['role_id']) ?>" data-scope="<?= e($rl['scope_type']) ?>"><?= e($rl['role_name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="asg-info-box" id="asg-scope-info" hidden></div>
                    <div class="asg-field" id="asg-wrap-court" hidden>
                        <label class="asg-label" for="asg-court">Court <span class="asg-req">*</span></label>
                        <select class="asg-select" id="asg-court" name="court_id">
                            <option value="">Select active court</option>
                            <?php foreach ($courts as $c): ?>
                                <option value="<?= e($c['court_id']) ?>"><?= e($c['court_name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="asg-field" id="asg-wrap-section" hidden>
                        <label class="asg-label" for="asg-section">Section <span class="asg-req">*</span></label>
                        <select class="asg-select" id="asg-section" name="section_id" disabled><option value="">Select court first</option></select>
                    </div>
                    <div class="asg-field" id="asg-wrap-table" hidden>
                        <label class="asg-label" for="asg-table" id="asg-table-label">Assigned Physical Work Table <span class="asg-req">*</span></label>
                        <select class="asg-select" id="asg-table" name="table_id" disabled><option value="">Select section first</option></select>
                    </div>
                </div>
            </div>

            <div class="asg-drawer-foot">
                <button type="button" class="asg-btn" id="asg-btn-cancel">Cancel</button>
                <button type="button" class="asg-btn" id="asg-btn-back" hidden>Back</button>
                <button type="button" class="asg-btn asg-btn-primary" id="asg-btn-next">Next</button>
                <button type="submit" class="asg-btn asg-btn-primary" id="asg-btn-submit" hidden>Assign Access</button>
            </div>
        </form>
    </div>
</div>

<!-- 4-Tab Assignment Details Drawer -->
<div class="asg-backdrop" id="asg-detail-backdrop" hidden>
    <div class="asg-drawer asg-drawer-detail" role="dialog" aria-modal="true" aria-labelledby="asg-detail-title">
        <div class="asg-drawer-head">
            <div>
                <h2 class="asg-drawer-title" id="asg-detail-title">Assignment Details</h2>
                <p class="asg-drawer-sub">Read-only overview, permissions and history</p>
            </div>
            <button type="button" class="asg-close" id="asg-detail-close" aria-label="Close">&times;</button>
        </div>
        <div class="asg-drawer-body" id="asg-detail-body"><div class="asg-empty">Loading...</div></div>
        <div class="asg-drawer-foot">
            <button type="button" class="asg-btn" id="asg-detail-close-btn">Close</button>
        </div>
    </div>
</div>

<!-- Revoke Access Confirmation Dialog -->
<div class="asg-backdrop asg-dialog-backdrop" id="asg-revoke-backdrop" hidden>
    <div class="asg-dialog" role="alertdialog" aria-modal="true" aria-labelledby="asg-revoke-title">
        <h2 class="asg-dialog-title" id="asg-revoke-title">Revoke Access?</h2>
        <div class="asg-dialog-body" id="asg-revoke-body"></div>
        <form method="post" action="/admin/roles/assignments.php" class="asg-dialog-foot">
            <?= SessionManager::csrfField() ?>
            <input type="hidden" name="action" value="revoke_assignment">
            <input type="hidden" name="assignment_id" id="asg-revoke-id" value="">
            <button type="button" class="asg-btn" id="asg-revoke-cancel">Cancel</button>
            <button type="submit" class="asg-btn asg-btn-danger">Revoke Access</button>
        </form>
    </div>
</div>

<script src="/assets/js/admin-assignments.js?v=11.0" defer></script>
<?php
AdminLayout::end();

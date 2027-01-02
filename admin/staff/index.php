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
require_once dirname(__DIR__, 2) . '/includes/services/StaffAdminService.php';
require_once dirname(__DIR__, 2) . '/includes/layout/AdminLayout.php';

jt_send_security_headers();
$pdo = jt_db();
$authUser = AccessControl::requireSuperAdmin($pdo);

$buildReturnUrl = static function (array $src): string {
    $params = [];
    $q = trim((string) ($src['search'] ?? ''));
    $cid = trim((string) ($src['court_id'] ?? ''));
    $sid = isset($src['section_id']) ? (int) $src['section_id'] : 0;
    $sst = trim((string) ($src['staff_status'] ?? ''));
    $ast = trim((string) ($src['account_status'] ?? ''));
    $asg = trim((string) ($src['assignment_status'] ?? ''));
    $sort = trim((string) ($src['sort'] ?? ''));
    $page = isset($src['page']) ? (int) $src['page'] : 1;
    $ps = isset($src['page_size']) ? (int) $src['page_size'] : 10;
    if ($q !== '') { $params['search'] = $q; }
    if ($cid !== '') { $params['court_id'] = $cid; }
    if ($sid > 0) { $params['section_id'] = $sid; }
    if (in_array($sst, ['active', 'inactive'], true)) { $params['staff_status'] = $sst; }
    if ($ast !== '') { $params['account_status'] = $ast; }
    if (in_array($asg, ['assigned', 'unassigned'], true)) { $params['assignment_status'] = $asg; }
    if (in_array($sort, ['name_asc', 'name_desc', 'code_asc', 'recent'], true) && $sort !== 'name_asc') { $params['sort'] = $sort; }
    if ($page > 1) { $params['page'] = $page; }
    if (in_array($ps, [10, 25, 50, 100], true) && $ps !== 10) { $params['page_size'] = $ps; }
    return '/admin/staff/index.php' . (count($params) > 0 ? '?' . http_build_query($params) : '');
};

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
$reopenDrawer = ''; // 'create' | 'edit'
$contactHasError = false;
$formValues = [
    'staff_id'       => '',
    'employee_code'  => '',
    'full_name'      => '',
    'designation'    => '',
    'official_email' => '',
    'official_phone' => '',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    AccessControl::verifyCsrfOrAbort();
    $action = (string) ($_POST['action'] ?? '');
    $returnUrl = $buildReturnUrl([
        'search'            => $_POST['return_search'] ?? '',
        'court_id'          => $_POST['return_court_id'] ?? '',
        'section_id'        => $_POST['return_section_id'] ?? 0,
        'staff_status'      => $_POST['return_staff_status'] ?? '',
        'account_status'    => $_POST['return_account_status'] ?? '',
        'assignment_status' => $_POST['return_assignment_status'] ?? '',
        'sort'              => $_POST['return_sort'] ?? '',
        'page'              => $_POST['return_page'] ?? 1,
        'page_size'         => $_POST['return_page_size'] ?? 10,
    ]);

    try {
        if ($action === 'create_staff') {
            $newStaffId = UserAdminService::createStaff($pdo, $_POST, (int) $authUser['user_id'], jt_client_ip());
            $_SESSION['jt_last_created_staff'] = [
                'staff_id'      => $newStaffId,
                'full_name'     => trim((string) ($_POST['full_name'] ?? '')),
                'employee_code' => strtoupper(trim((string) ($_POST['employee_code'] ?? ''))),
            ];
            jt_redirect($returnUrl);
        } elseif ($action === 'update_staff') {
            $staffId = Validator::validatePositiveInt($_POST['staff_id'] ?? null, 'Staff ID');
            UserAdminService::updateStaff($pdo, $staffId, $_POST, (int) $authUser['user_id'], jt_client_ip());
            SessionManager::setFlash('success', 'Staff profile updated successfully.');
            jt_redirect($returnUrl);
        } elseif ($action === 'toggle_staff_status') {
            $staffId = Validator::validatePositiveInt($_POST['staff_id'] ?? null, 'Staff ID');
            $targetActive = ($_POST['target_status'] ?? '') === '1';
            UserAdminService::setStaffActive($pdo, $staffId, $targetActive, (int) $authUser['user_id'], jt_client_ip());
            SessionManager::setFlash('success', $targetActive ? 'Staff member activated successfully.' : 'Staff member deactivated successfully.');
            jt_redirect($returnUrl);
        }
    } catch (Throwable $e) {
        $error = $e instanceof InvalidArgumentException || $e instanceof RuntimeException
            ? $e->getMessage()
            : 'Unable to complete staff operation.';
        if (stripos($error, 'email') !== false || stripos($error, 'phone') !== false) {
            $contactHasError = true;
        }
        if ($action === 'create_staff' || $action === 'update_staff') {
            $reopenDrawer = $action === 'update_staff' ? 'edit' : 'create';
            $formValues = [
                'staff_id'       => (string) ($_POST['staff_id'] ?? ''),
                'employee_code'  => (string) ($_POST['employee_code'] ?? ''),
                'full_name'      => (string) ($_POST['full_name'] ?? ''),
                'designation'    => (string) ($_POST['designation'] ?? ''),
                'official_email' => (string) ($_POST['official_email'] ?? ''),
                'official_phone' => (string) ($_POST['official_phone'] ?? ''),
            ];
        }
    }
}

$lastCreatedStaff = $_SESSION['jt_last_created_staff'] ?? null;
unset($_SESSION['jt_last_created_staff']);

$search = trim(Validator::cleanString($_GET['search'] ?? ($_POST['return_search'] ?? ''), 100));
$courtFilter = trim(Validator::cleanString($_GET['court_id'] ?? ($_POST['return_court_id'] ?? ''), 30));
$sectionIdFilter = (int) ($_GET['section_id'] ?? ($_POST['return_section_id'] ?? 0));
$staffStatusFilter = trim(Validator::cleanString($_GET['staff_status'] ?? ($_POST['return_staff_status'] ?? ''), 20));
if (!in_array($staffStatusFilter, ['active', 'inactive'], true)) { $staffStatusFilter = ''; }
$accountStatusFilter = trim(Validator::cleanString($_GET['account_status'] ?? ($_POST['return_account_status'] ?? ''), 30));
$assignmentStatusFilter = trim(Validator::cleanString($_GET['assignment_status'] ?? ($_POST['return_assignment_status'] ?? ''), 20));
if (!in_array($assignmentStatusFilter, ['assigned', 'unassigned'], true)) { $assignmentStatusFilter = ''; }
$sort = trim(Validator::cleanString($_GET['sort'] ?? ($_POST['return_sort'] ?? 'name_asc'), 20));
if (!in_array($sort, ['name_asc', 'name_desc', 'code_asc', 'recent'], true)) { $sort = 'name_asc'; }
$page = max(1, (int) ($_GET['page'] ?? ($_POST['return_page'] ?? 1)));
$pageSize = (int) ($_GET['page_size'] ?? ($_POST['return_page_size'] ?? 10));
if (!in_array($pageSize, [10, 25, 50, 100], true)) { $pageSize = 10; }

$courts = OrganisationService::listCourts($pdo);
$allCourtSections = OrganisationService::listSections($pdo, null, '', '', true);
$designations = StaffAdminService::listDesignations($pdo);
$stats = StaffAdminService::getStats($pdo);

$dir = StaffAdminService::listStaffDirectory($pdo, [
    'search'            => $search,
    'court_id'          => $courtFilter,
    'section_id'        => $sectionIdFilter,
    'staff_status'      => $staffStatusFilter,
    'account_status'    => $accountStatusFilter,
    'assignment_status' => $assignmentStatusFilter,
    'sort'              => $sort,
], $page, $pageSize);
$staffRows = $dir['items'];

$sectionsJson = [];
foreach ($allCourtSections as $sc) {
    $sectionsJson[] = [
        'section_id'   => (int) $sc['section_id'],
        'court_id'     => (int) $sc['court_id'],
        'court_name'   => (string) ($sc['court_name'] ?? ''),
        'section_name' => (string) $sc['section_name'],
    ];
}

$extraFilterCount = ($courtFilter !== '' ? 1 : 0)
    + ($sectionIdFilter > 0 ? 1 : 0)
    + ($staffStatusFilter !== '' ? 1 : 0)
    + ($accountStatusFilter !== '' ? 1 : 0)
    + ($assignmentStatusFilter !== '' ? 1 : 0)
    + ($sort !== 'name_asc' ? 1 : 0);

$hasAnyFilter = $search !== '' || $extraFilterCount > 0;

$statLink = static function (string $sst, string $ast, string $asg) use ($buildReturnUrl, $sort, $pageSize): string {
    return $buildReturnUrl([
        'staff_status'      => $sst,
        'account_status'    => $ast,
        'assignment_status' => $asg,
        'sort'              => $sort,
        'page'              => 1,
        'page_size'         => $pageSize,
    ]);
};

$pageLink = static function (int $targetPage) use ($buildReturnUrl, $search, $courtFilter, $sectionIdFilter, $staffStatusFilter, $accountStatusFilter, $assignmentStatusFilter, $sort, $pageSize): string {
    return $buildReturnUrl([
        'search'            => $search,
        'court_id'          => $courtFilter,
        'section_id'        => $sectionIdFilter,
        'staff_status'      => $staffStatusFilter,
        'account_status'    => $accountStatusFilter,
        'assignment_status' => $assignmentStatusFilter,
        'sort'              => $sort,
        'page'              => $targetPage,
        'page_size'         => $pageSize,
    ]);
};

AdminLayout::begin('Staff Management', 'staff', $authUser, [
    ['label' => 'Staff Management', 'href' => null],
]);
?>
<link rel="stylesheet" href="/assets/css/admin-staff.css?v=8.0">

<div class="stf-root"
     id="stf-app"
     data-api-url="/admin/api/staff.php"
     data-users-url="/admin/users/index.php"
     data-assignments-url="/admin/roles/assignments.php"
     data-sections-json="<?= e(json_encode($sectionsJson, JSON_UNESCAPED_UNICODE)) ?>"
     data-reopen-drawer="<?= e($reopenDrawer) ?>"
     data-contact-error="<?= $contactHasError ? '1' : '0' ?>">

    <!-- Page Header -->
    <div class="stf-head">
        <div>
            <p class="stf-eyebrow">User Management</p>
            <h1 class="stf-title">Staff Management</h1>
            <p class="stf-subtitle">Manage staff profiles, account status and organisational assignments across the district.</p>
        </div>
        <div class="stf-head-actions">
            <a class="stf-btn" href="/admin/users/index.php">Manage User Accounts</a>
            <button type="button" class="stf-btn stf-btn-primary" id="stf-open-add">
                <svg viewBox="0 0 24 24" width="16" height="16" fill="none" aria-hidden="true">
                    <path d="M12 5V19M5 12H19" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"/>
                </svg>
                <span>Add Staff</span>
            </button>
        </div>
    </div>

    <?php if ($error !== '' && $reopenDrawer === ''): ?>
        <div class="stf-alert stf-alert-err" role="alert"><?= e($error) ?></div>
    <?php endif; ?>

    <!-- Registration Success State with Create User Account Shortcut -->
    <?php if (is_array($lastCreatedStaff)): ?>
        <div class="stf-success-card" role="status" id="stf-created-banner">
            <div class="stf-success-main">
                <span class="stf-success-ico" aria-hidden="true">
                    <svg viewBox="0 0 24 24" width="20" height="20" fill="none">
                        <circle cx="12" cy="12" r="8.5" stroke="currentColor" stroke-width="1.9"/>
                        <path d="M8.5 12.5L10.8 14.8L15.8 9.6" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                    </svg>
                </span>
                <div>
                    <div class="stf-success-title">Staff registered successfully.</div>
                    <div class="stf-success-sub">
                        <strong><?= e($lastCreatedStaff['full_name']) ?></strong> &middot;
                        <span class="mono"><?= e($lastCreatedStaff['employee_code']) ?></span>
                    </div>
                </div>
            </div>
            <div class="stf-success-actions">
                <a class="stf-btn stf-btn-sm stf-btn-primary" href="/admin/users/index.php?staff_id=<?= e($lastCreatedStaff['staff_id']) ?>">Create User Account</a>
                <button type="button" class="stf-btn stf-btn-sm" id="stf-dismiss-created">Done</button>
            </div>
        </div>
    <?php endif; ?>

    <!-- 5 Interactive Statistics Cards -->
    <section aria-label="Staff statistics">
        <div class="stf-stat-grid">
            <a class="stf-stat <?= ($staffStatusFilter === '' && $accountStatusFilter === '' && $assignmentStatusFilter === '') ? 'is-selected' : '' ?>"
               href="<?= e($statLink('', '', '')) ?>">
                <div class="stf-stat-head">
                    <span class="stf-stat-label">Total Staff</span>
                    <span class="stf-stat-ico ico-navy" aria-hidden="true">
                        <svg viewBox="0 0 24 24" width="18" height="18" fill="none"><circle cx="9.5" cy="8.5" r="3" stroke="currentColor" stroke-width="1.8"/><path d="M4 18.5C4.7 15.6 6.8 14 9.5 14C12.2 14 14.3 15.6 15 18.5M16 7.5A2.5 2.5 0 0 1 16 12.2M17 14.4C18.8 14.9 20 16.3 20.5 18.5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
                    </span>
                </div>
                <span class="stf-stat-val"><?= e($stats['total_staff']) ?></span>
                <span class="stf-stat-note">Registered employees</span>
            </a>

            <a class="stf-stat <?= ($staffStatusFilter === 'active' && $accountStatusFilter === '' && $assignmentStatusFilter === '') ? 'is-selected' : '' ?>"
               href="<?= e($statLink('active', '', '')) ?>">
                <div class="stf-stat-head">
                    <span class="stf-stat-label">Active Staff</span>
                    <span class="stf-stat-ico ico-green" aria-hidden="true">
                        <svg viewBox="0 0 24 24" width="18" height="18" fill="none"><circle cx="9.5" cy="8.5" r="3" stroke="currentColor" stroke-width="1.8"/><path d="M4 18.5C4.7 15.6 6.8 14 9.5 14C12.2 14 14.3 15.6 15 18.5M15.5 12L17.5 14L21 10.5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
                    </span>
                </div>
                <span class="stf-stat-val"><?= e($stats['active_staff']) ?></span>
                <span class="stf-stat-note">Active profiles</span>
            </a>

            <a class="stf-stat <?= ($staffStatusFilter === 'inactive' && $accountStatusFilter === '' && $assignmentStatusFilter === '') ? 'is-selected' : '' ?>"
               href="<?= e($statLink('inactive', '', '')) ?>">
                <div class="stf-stat-head">
                    <span class="stf-stat-label">Inactive Staff</span>
                    <span class="stf-stat-ico ico-slate" aria-hidden="true">
                        <svg viewBox="0 0 24 24" width="18" height="18" fill="none"><circle cx="9.5" cy="8.5" r="3" stroke="currentColor" stroke-width="1.8"/><path d="M4 18.5C4.7 15.6 6.8 14 9.5 14C12.2 14 14.3 15.6 15 18.5M16 12H20.5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
                    </span>
                </div>
                <span class="stf-stat-val"><?= e($stats['inactive_staff']) ?></span>
                <span class="stf-stat-note">Deactivated profiles</span>
            </a>

            <a class="stf-stat <?= ($staffStatusFilter === 'active' && $accountStatusFilter === 'not_created') ? 'is-selected' : '' ?>"
               href="<?= e($statLink('active', 'not_created', '')) ?>">
                <div class="stf-stat-head">
                    <span class="stf-stat-label">Without User Account</span>
                    <span class="stf-stat-ico ico-blue" aria-hidden="true">
                        <svg viewBox="0 0 24 24" width="18" height="18" fill="none"><circle cx="9.5" cy="8.5" r="3" stroke="currentColor" stroke-width="1.8"/><path d="M4 18.5C4.7 15.6 6.8 14 9.5 14C12.2 14 14.3 15.6 15 18.5M18 9.5V14.5M15.5 12H20.5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
                    </span>
                </div>
                <span class="stf-stat-val"><?= e($stats['without_account']) ?></span>
                <span class="stf-stat-note">Eligible for provisioning</span>
            </a>

            <a class="stf-stat <?= ($staffStatusFilter === 'active' && $accountStatusFilter === 'created' && $assignmentStatusFilter === 'unassigned') ? 'is-selected' : '' ?>"
               href="<?= e($statLink('active', 'created', 'unassigned')) ?>">
                <div class="stf-stat-head">
                    <span class="stf-stat-label">Awaiting Assignment</span>
                    <span class="stf-stat-ico ico-gold" aria-hidden="true">
                        <svg viewBox="0 0 24 24" width="18" height="18" fill="none"><circle cx="10" cy="8.5" r="3" stroke="currentColor" stroke-width="1.8"/><path d="M4.5 18.5C5.2 15.6 7.3 14 10 14C11.3 14 12.5 14.4 13.5 15M18 14.5V17.5L20 18.5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/><circle cx="18" cy="17" r="4" stroke="currentColor" stroke-width="1.6"/></svg>
                    </span>
                </div>
                <span class="stf-stat-val"><?= e($stats['awaiting_assignment']) ?></span>
                <span class="stf-stat-note">Account active, no role</span>
            </a>
        </div>
    </section>

    <!-- Staff Directory Panel -->
    <section class="stf-panel" aria-labelledby="stf-dir-title">
        <div class="stf-panel-head">
            <h2 class="stf-panel-title" id="stf-dir-title">
                Staff Directory
                <span class="stf-count-pill"><?= e($dir['total']) ?></span>
            </h2>
        </div>

        <!-- Search & Expandable More Filters Toolbar -->
        <form method="get" action="/admin/staff/index.php" class="stf-toolbar" id="stf-filter-form">
            <input type="hidden" name="page_size" value="<?= e($pageSize) ?>">
            <div class="stf-toolbar-primary">
                <div class="stf-search-wrap">
                    <svg class="stf-search-ico" viewBox="0 0 24 24" width="16" height="16" fill="none" aria-hidden="true">
                        <circle cx="11" cy="11" r="6.5" stroke="currentColor" stroke-width="1.9"/>
                        <path d="M16 16L20 20" stroke="currentColor" stroke-width="1.9" stroke-linecap="round"/>
                    </svg>
                    <label class="stf-sr-only" for="filter-search">Search name, employee code or username</label>
                    <input class="stf-input stf-search-input" type="search" id="filter-search" name="search"
                           value="<?= e($search) ?>" placeholder="Search name, employee code or username" maxlength="100">
                </div>
                <button type="button" class="stf-btn" id="stf-more-filters-btn" aria-expanded="<?= $extraFilterCount > 0 ? 'true' : 'false' ?>" aria-controls="stf-extra-filters">
                    <span>More Filters</span>
                    <?php if ($extraFilterCount > 0): ?>
                        <span class="stf-filter-badge"><?= e($extraFilterCount) ?></span>
                    <?php endif; ?>
                </button>
                <button type="submit" class="stf-btn stf-btn-primary">Apply</button>
                <?php if ($hasAnyFilter): ?>
                    <a class="stf-btn" href="/admin/staff/index.php">Reset Filters</a>
                <?php endif; ?>
            </div>

            <div class="stf-toolbar-extra <?= $extraFilterCount > 0 ? 'is-open' : '' ?>" id="stf-extra-filters">
                <select class="stf-select" id="filter-court" name="court_id" aria-label="Filter by court">
                    <option value="">All Courts</option>
                    <option value="DISTRICT" <?= $courtFilter === 'DISTRICT' ? 'selected' : '' ?>>District-wide Scope</option>
                    <option value="COMMON_FILING" <?= $courtFilter === 'COMMON_FILING' ? 'selected' : '' ?>>Common Filing</option>
                    <option value="UNASSIGNED" <?= $courtFilter === 'UNASSIGNED' ? 'selected' : '' ?>>Unassigned</option>
                    <?php foreach ($courts as $c): ?>
                        <option value="<?= e($c['court_id']) ?>" <?= $courtFilter === (string) $c['court_id'] ? 'selected' : '' ?>>
                            <?= e($c['court_name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <select class="stf-select" id="filter-section" name="section_id" aria-label="Filter by section">
                    <option value="">All Sections</option>
                    <?php foreach ($allCourtSections as $sc): ?>
                        <?php if (ctype_digit($courtFilter) && (int) $courtFilter > 0 && (int) $sc['court_id'] !== (int) $courtFilter) { continue; } ?>
                        <option value="<?= e($sc['section_id']) ?>" <?= $sectionIdFilter === (int) $sc['section_id'] ? 'selected' : '' ?>>
                            <?= e($sc['section_name']) ?><?= (!ctype_digit($courtFilter) ? ' — ' . e($sc['court_name'] ?? '') : '') ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <select class="stf-select" name="staff_status" aria-label="Filter by staff status">
                    <option value="">All Staff</option>
                    <option value="active" <?= $staffStatusFilter === 'active' ? 'selected' : '' ?>>Active</option>
                    <option value="inactive" <?= $staffStatusFilter === 'inactive' ? 'selected' : '' ?>>Inactive</option>
                </select>

                <select class="stf-select" name="account_status" aria-label="Filter by account status">
                    <option value="">All Accounts</option>
                    <option value="created" <?= $accountStatusFilter === 'created' ? 'selected' : '' ?>>Account Created</option>
                    <option value="not_created" <?= $accountStatusFilter === 'not_created' ? 'selected' : '' ?>>Account Not Created</option>
                    <option value="ACTIVE" <?= $accountStatusFilter === 'ACTIVE' ? 'selected' : '' ?>>Active Account</option>
                    <option value="PENDING_ACTIVATION" <?= $accountStatusFilter === 'PENDING_ACTIVATION' ? 'selected' : '' ?>>Pending Activation</option>
                    <option value="LOCKED" <?= $accountStatusFilter === 'LOCKED' ? 'selected' : '' ?>>Locked</option>
                    <option value="SUSPENDED" <?= $accountStatusFilter === 'SUSPENDED' ? 'selected' : '' ?>>Suspended</option>
                    <option value="DEACTIVATED" <?= $accountStatusFilter === 'DEACTIVATED' ? 'selected' : '' ?>>Deactivated Account</option>
                </select>

                <select class="stf-select" name="assignment_status" aria-label="Filter by assignment status">
                    <option value="">All Assignments</option>
                    <option value="assigned" <?= $assignmentStatusFilter === 'assigned' ? 'selected' : '' ?>>Assigned</option>
                    <option value="unassigned" <?= $assignmentStatusFilter === 'unassigned' ? 'selected' : '' ?>>Unassigned</option>
                </select>

                <select class="stf-select" name="sort" aria-label="Sort staff">
                    <option value="name_asc" <?= $sort === 'name_asc' ? 'selected' : '' ?>>Staff Name A–Z</option>
                    <option value="name_desc" <?= $sort === 'name_desc' ? 'selected' : '' ?>>Staff Name Z–A</option>
                    <option value="code_asc" <?= $sort === 'code_asc' ? 'selected' : '' ?>>Employee Code A–Z</option>
                    <option value="recent" <?= $sort === 'recent' ? 'selected' : '' ?>>Recently Registered</option>
                </select>
            </div>
        </form>

        <!-- Directory Body -->
        <?php if (count($staffRows) === 0): ?>
            <div class="stf-empty">
                <h3 class="stf-empty-title">No staff members found</h3>
                <p class="stf-empty-sub"><?= $hasAnyFilter ? 'Try adjusting or resetting your filters.' : 'Click Add Staff to register the first employee profile.' ?></p>
                <?php if ($hasAnyFilter): ?>
                    <a class="stf-btn" href="/admin/staff/index.php">Reset Filters</a>
                <?php else: ?>
                    <button type="button" class="stf-btn stf-btn-primary" id="stf-empty-add">Add Staff</button>
                <?php endif; ?>
            </div>
        <?php else: ?>
            <!-- Desktop Table View -->
            <div class="stf-table-wrap">
                <table class="stf-table">
                    <thead>
                        <tr>
                            <th>Staff Member</th>
                            <th>Designation</th>
                            <th>User Account</th>
                            <th>Current Assignment</th>
                            <th>Staff Status</th>
                            <th class="actions-col">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($staffRows as $st): ?>
                            <?php
                            $sid = (int) $st['staff_id'];
                            $isActive = (bool) $st['is_active'];
                            $hasAccount = $st['user_id'] !== null;
                            $init = $initialsOf($st['full_name']);
                            $acctBadge = $st['account_status'] === 'ACTIVE' ? 'stf-pill-active' : 'stf-pill-inactive';
                            ?>
                            <tr>
                                <td>
                                    <div class="stf-person">
                                        <span class="stf-avatar" aria-hidden="true"><?= e($init) ?></span>
                                        <div>
                                            <div class="stf-name"><?= e($st['full_name']) ?></div>
                                            <div class="stf-code mono"><?= e($st['employee_code']) ?></div>
                                        </div>
                                    </div>
                                </td>
                                <td class="stf-desig"><?= e($st['designation']) ?></td>
                                <td>
                                    <?php if ($hasAccount): ?>
                                        <div class="mono stf-cell-primary"><?= e($st['username']) ?></div>
                                        <span class="stf-pill <?= e($acctBadge) ?>"><?= e(ucwords(strtolower(str_replace('_', ' ', $st['account_status'])))) ?></span>
                                    <?php else: ?>
                                        <div class="stf-muted-txt">Not Created</div>
                                        <?php if ($isActive): ?>
                                            <a class="stf-inline-link" href="/admin/users/index.php?staff_id=<?= e($sid) ?>">Create Account</a>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($st['has_assignment']): ?>
                                        <div class="stf-cell-primary"><?= e($st['role_name']) ?></div>
                                        <div class="stf-sub-txt"><?= e($st['assignment_location']) ?></div>
                                    <?php else: ?>
                                        <span class="stf-pill stf-pill-muted"><?= $hasAccount ? 'Unassigned' : 'No Account' ?></span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <span class="stf-pill <?= $isActive ? 'stf-pill-active' : 'stf-pill-slate' ?>">
                                        <?= $isActive ? 'Active' : 'Inactive' ?>
                                    </span>
                                </td>
                                <td class="actions-col">
                                    <div class="stf-row-actions">
                                        <button type="button" class="stf-act-btn" data-open-profile="<?= e($sid) ?>">View</button>
                                        <button type="button" class="stf-act-btn"
                                                data-open-edit="<?= e($sid) ?>"
                                                data-code="<?= e($st['employee_code']) ?>"
                                                data-name="<?= e($st['full_name']) ?>"
                                                data-designation="<?= e($st['designation']) ?>"
                                                data-email="<?= e($st['official_email']) ?>"
                                                data-phone="<?= e($st['official_phone']) ?>">Edit</button>
                                        <div class="stf-more-wrap">
                                            <button type="button" class="stf-act-btn stf-more-btn" aria-haspopup="menu" aria-expanded="false" aria-label="More actions for <?= e($st['full_name']) ?>">&#8942;</button>
                                            <div class="stf-more-menu" role="menu" hidden>
                                                <?php if (!$hasAccount && $isActive): ?>
                                                    <a role="menuitem" class="stf-menu-item" href="/admin/users/index.php?staff_id=<?= e($sid) ?>">Create User Account</a>
                                                <?php elseif ($hasAccount): ?>
                                                    <a role="menuitem" class="stf-menu-item" href="/admin/users/index.php?user_id=<?= e($st['user_id']) ?>">Manage User Account</a>
                                                    <a role="menuitem" class="stf-menu-item" href="/admin/roles/assignments.php?user_id=<?= e($st['user_id']) ?>">Manage Assignment</a>
                                                <?php endif; ?>
                                                <button type="button" role="menuitem" class="stf-menu-item <?= $isActive ? 'is-danger' : 'is-success' ?>"
                                                        data-toggle-status="<?= e($sid) ?>"
                                                        data-target-status="<?= $isActive ? '0' : '1' ?>"
                                                        data-name="<?= e($st['full_name']) ?>"
                                                        data-code="<?= e($st['employee_code']) ?>"
                                                        data-account-status="<?= e($hasAccount ? $st['account_status'] : 'Not Created') ?>"
                                                        data-role-scope="<?= e($st['has_assignment'] ? ($st['role_name'] . ' — ' . $st['assignment_location']) : 'Unassigned') ?>">
                                                    <?= $isActive ? 'Deactivate Staff' : 'Activate Staff' ?>
                                                </button>
                                            </div>
                                        </div>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <!-- Mobile Card View -->
            <div class="stf-card-list">
                <?php foreach ($staffRows as $st): ?>
                    <?php
                    $sid = (int) $st['staff_id'];
                    $isActive = (bool) $st['is_active'];
                    $hasAccount = $st['user_id'] !== null;
                    $init = $initialsOf($st['full_name']);
                    ?>
                    <article class="stf-mcard">
                        <div class="stf-mcard-top">
                            <div class="stf-person">
                                <span class="stf-avatar" aria-hidden="true"><?= e($init) ?></span>
                                <div>
                                    <h3 class="stf-name"><?= e($st['full_name']) ?></h3>
                                    <div class="stf-code mono"><?= e($st['employee_code']) ?></div>
                                </div>
                            </div>
                            <span class="stf-pill <?= $isActive ? 'stf-pill-active' : 'stf-pill-slate' ?>">
                                <?= $isActive ? 'Active' : 'Inactive' ?>
                            </span>
                        </div>
                        <div class="stf-mcard-meta">
                            <div><span>Designation:</span> <?= e($st['designation']) ?></div>
                            <div><span>Account:</span> <?= $hasAccount ? e($st['username'] . ' (' . $st['account_status'] . ')') : 'Not Created' ?></div>
                            <div><span>Assignment:</span> <?= $st['has_assignment'] ? e($st['role_name'] . ' — ' . $st['assignment_location']) : 'Unassigned' ?></div>
                        </div>
                        <div class="stf-mcard-actions">
                            <button type="button" class="stf-btn stf-btn-sm" data-open-profile="<?= e($sid) ?>">View</button>
                            <button type="button" class="stf-btn stf-btn-sm"
                                    data-open-edit="<?= e($sid) ?>"
                                    data-code="<?= e($st['employee_code']) ?>"
                                    data-name="<?= e($st['full_name']) ?>"
                                    data-designation="<?= e($st['designation']) ?>"
                                    data-email="<?= e($st['official_email']) ?>"
                                    data-phone="<?= e($st['official_phone']) ?>">Edit</button>
                            <button type="button" class="stf-btn stf-btn-sm <?= $isActive ? 'stf-btn-danger-outline' : 'stf-btn-success-outline' ?>"
                                    data-toggle-status="<?= e($sid) ?>"
                                    data-target-status="<?= $isActive ? '0' : '1' ?>"
                                    data-name="<?= e($st['full_name']) ?>"
                                    data-code="<?= e($st['employee_code']) ?>"
                                    data-account-status="<?= e($hasAccount ? $st['account_status'] : 'Not Created') ?>"
                                    data-role-scope="<?= e($st['has_assignment'] ? ($st['role_name'] . ' — ' . $st['assignment_location']) : 'Unassigned') ?>">
                                <?= $isActive ? 'Deactivate' : 'Activate' ?>
                            </button>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>

            <!-- Pagination -->
            <div class="stf-pagination">
                <div>
                    Showing <strong><?= e(($dir['page'] - 1) * $dir['page_size'] + 1) ?></strong>–<strong><?= e(min($dir['total'], $dir['page'] * $dir['page_size'])) ?></strong>
                    of <strong><?= e($dir['total']) ?></strong> staff member(s)
                </div>
                <div class="stf-page-controls">
                    <form method="get" action="/admin/staff/index.php">
                        <?php if ($search !== ''): ?><input type="hidden" name="search" value="<?= e($search) ?>"><?php endif; ?>
                        <?php if ($courtFilter !== ''): ?><input type="hidden" name="court_id" value="<?= e($courtFilter) ?>"><?php endif; ?>
                        <?php if ($sectionIdFilter > 0): ?><input type="hidden" name="section_id" value="<?= e($sectionIdFilter) ?>"><?php endif; ?>
                        <?php if ($staffStatusFilter !== ''): ?><input type="hidden" name="staff_status" value="<?= e($staffStatusFilter) ?>"><?php endif; ?>
                        <?php if ($accountStatusFilter !== ''): ?><input type="hidden" name="account_status" value="<?= e($accountStatusFilter) ?>"><?php endif; ?>
                        <?php if ($assignmentStatusFilter !== ''): ?><input type="hidden" name="assignment_status" value="<?= e($assignmentStatusFilter) ?>"><?php endif; ?>
                        <?php if ($sort !== 'name_asc'): ?><input type="hidden" name="sort" value="<?= e($sort) ?>"><?php endif; ?>
                        <select class="stf-select stf-select-sm" name="page_size" data-auto-submit aria-label="Rows per page">
                            <?php foreach ([10, 25, 50, 100] as $sz): ?>
                                <option value="<?= e($sz) ?>" <?= $pageSize === $sz ? 'selected' : '' ?>><?= e($sz) ?> / page</option>
                            <?php endforeach; ?>
                        </select>
                    </form>
                    <?php if ($dir['total_pages'] > 1): ?>
                        <nav class="stf-page-nav" aria-label="Staff pagination">
                            <?php if ($dir['page'] > 1): ?><a class="stf-page-link" href="<?= e($pageLink($dir['page'] - 1)) ?>">&laquo; Prev</a><?php endif; ?>
                            <span class="stf-page-cur">Page <?= e($dir['page']) ?> / <?= e($dir['total_pages']) ?></span>
                            <?php if ($dir['page'] < $dir['total_pages']): ?><a class="stf-page-link" href="<?= e($pageLink($dir['page'] + 1)) ?>">Next &raquo;</a><?php endif; ?>
                        </nav>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>
    </section>
</div>

<!-- Add / Edit Staff Drawer -->
<div class="stf-backdrop" id="stf-form-backdrop" hidden>
    <div class="stf-drawer" role="dialog" aria-modal="true" aria-labelledby="stf-form-title">
        <div class="stf-drawer-head">
            <div>
                <h2 class="stf-drawer-title" id="stf-form-title">Add Staff Member</h2>
                <p class="stf-drawer-sub" id="stf-form-sub">Register an employee in the district staff directory.</p>
            </div>
            <button type="button" class="stf-close" id="stf-form-close" aria-label="Close staff form">&times;</button>
        </div>

        <form method="post" action="/admin/staff/index.php" class="stf-drawer-form" id="stf-form" novalidate>
            <?= SessionManager::csrfField() ?>
            <input type="hidden" name="action" id="stf-form-action" value="<?= $reopenDrawer === 'edit' ? 'update_staff' : 'create_staff' ?>">
            <input type="hidden" name="staff_id" id="stf-form-id" value="<?= e($formValues['staff_id']) ?>">
            <input type="hidden" name="return_search" value="<?= e($search) ?>">
            <input type="hidden" name="return_court_id" value="<?= e($courtFilter) ?>">
            <input type="hidden" name="return_section_id" value="<?= e($sectionIdFilter) ?>">
            <input type="hidden" name="return_staff_status" value="<?= e($staffStatusFilter) ?>">
            <input type="hidden" name="return_account_status" value="<?= e($accountStatusFilter) ?>">
            <input type="hidden" name="return_assignment_status" value="<?= e($assignmentStatusFilter) ?>">
            <input type="hidden" name="return_sort" value="<?= e($sort) ?>">
            <input type="hidden" name="return_page" value="<?= e($page) ?>">
            <input type="hidden" name="return_page_size" value="<?= e($pageSize) ?>">

            <div class="stf-drawer-body">
                <?php if ($error !== '' && $reopenDrawer !== ''): ?>
                    <div class="stf-alert stf-alert-err" role="alert"><?= e($error) ?></div>
                <?php endif; ?>

                <div class="stf-field">
                    <label class="stf-label" for="stf-input-name">Full Name <span class="stf-req">*</span></label>
                    <input class="stf-input" type="text" id="stf-input-name" name="full_name" maxlength="150" required
                           value="<?= e($formValues['full_name']) ?>" placeholder="Enter full name">
                </div>

                <div class="stf-field">
                    <div class="stf-label-row">
                        <label class="stf-label" for="stf-input-code">Employee Code <span class="stf-req">*</span></label>
                        <button type="button" class="stf-link-btn" id="stf-regen-code">Regenerate Code</button>
                    </div>
                    <input class="stf-input mono" type="text" id="stf-input-code" name="employee_code" maxlength="50" required
                           value="<?= e($formValues['employee_code']) ?>" placeholder="e.g. EMP-SLM-001">
                    <p class="stf-help" id="stf-code-help">Automatically suggested. You can enter an official employee code.</p>
                </div>

                <div class="stf-field">
                    <label class="stf-label" for="stf-input-desig">Designation <span class="stf-req">*</span></label>
                    <input class="stf-input" type="text" id="stf-input-desig" name="designation" maxlength="120" required
                           list="stf-designation-list" value="<?= e($formValues['designation']) ?>" placeholder="e.g. Bench Clerk / Sheristadar">
                    <datalist id="stf-designation-list">
                        <?php foreach ($designations as $des): ?>
                            <option value="<?= e($des) ?>"></option>
                        <?php endforeach; ?>
                    </datalist>
                    <p class="stf-help">Descriptive employee title only. Permissions are managed via role assignments.</p>
                </div>

                <details class="stf-details" id="stf-contact-details" <?= ($contactHasError || $formValues['official_email'] !== '' || $formValues['official_phone'] !== '') ? 'open' : '' ?>>
                    <summary class="stf-details-sum">Contact Details (Optional)</summary>
                    <div class="stf-details-body">
                        <div class="stf-field">
                            <label class="stf-label" for="stf-input-email">Official Email</label>
                            <input class="stf-input" type="email" id="stf-input-email" name="official_email" maxlength="180"
                                   value="<?= e($formValues['official_email']) ?>" placeholder="name@example.gov.in">
                        </div>
                        <div class="stf-field">
                            <label class="stf-label" for="stf-input-phone">Official Phone</label>
                            <input class="stf-input" type="tel" id="stf-input-phone" name="official_phone" maxlength="30"
                                   value="<?= e($formValues['official_phone']) ?>" placeholder="Office landline or mobile">
                        </div>
                    </div>
                </details>
            </div>

            <div class="stf-drawer-foot">
                <button type="button" class="stf-btn" id="stf-form-cancel">Cancel</button>
                <button type="submit" class="stf-btn stf-btn-primary" id="stf-form-submit">Register Staff</button>
            </div>
        </form>
    </div>
</div>

<!-- 4-Tab Staff Profile Drawer -->
<div class="stf-backdrop" id="stf-profile-backdrop" hidden>
    <div class="stf-drawer stf-drawer-profile" role="dialog" aria-modal="true" aria-labelledby="stf-profile-title">
        <div class="stf-drawer-head">
            <div>
                <h2 class="stf-drawer-title" id="stf-profile-title">Staff Profile</h2>
                <p class="stf-drawer-sub">Employee overview, account status and assignments</p>
            </div>
            <button type="button" class="stf-close" id="stf-profile-close" aria-label="Close staff profile">&times;</button>
        </div>
        <div class="stf-drawer-body" id="stf-profile-body">
            <div class="stf-loading">Loading staff profile...</div>
        </div>
        <div class="stf-drawer-foot">
            <button type="button" class="stf-btn" id="stf-profile-close-btn">Close</button>
            <button type="button" class="stf-btn stf-btn-primary" id="stf-profile-edit-btn">Edit Staff</button>
        </div>
    </div>
</div>

<!-- Activation / Deactivation Confirmation Dialog -->
<div class="stf-backdrop stf-dialog-backdrop" id="stf-confirm-backdrop" hidden>
    <div class="stf-dialog" role="alertdialog" aria-modal="true" aria-labelledby="stf-confirm-title">
        <h2 class="stf-dialog-title" id="stf-confirm-title">Confirm Action</h2>
        <div class="stf-dialog-body" id="stf-confirm-body"></div>
        <form method="post" action="/admin/staff/index.php" class="stf-dialog-foot">
            <?= SessionManager::csrfField() ?>
            <input type="hidden" name="action" value="toggle_staff_status">
            <input type="hidden" name="staff_id" id="stf-confirm-staff-id" value="">
            <input type="hidden" name="target_status" id="stf-confirm-target-status" value="">
            <input type="hidden" name="return_search" value="<?= e($search) ?>">
            <input type="hidden" name="return_court_id" value="<?= e($courtFilter) ?>">
            <input type="hidden" name="return_section_id" value="<?= e($sectionIdFilter) ?>">
            <input type="hidden" name="return_staff_status" value="<?= e($staffStatusFilter) ?>">
            <input type="hidden" name="return_account_status" value="<?= e($accountStatusFilter) ?>">
            <input type="hidden" name="return_assignment_status" value="<?= e($assignmentStatusFilter) ?>">
            <input type="hidden" name="return_sort" value="<?= e($sort) ?>">
            <input type="hidden" name="return_page" value="<?= e($page) ?>">
            <input type="hidden" name="return_page_size" value="<?= e($pageSize) ?>">
            <button type="button" class="stf-btn" id="stf-confirm-cancel">Cancel</button>
            <button type="submit" class="stf-btn stf-btn-primary" id="stf-confirm-submit">Confirm</button>
        </form>
    </div>
</div>

<!-- Unsaved Changes Discard Dialog -->
<div class="stf-backdrop stf-dialog-backdrop" id="stf-discard-backdrop" hidden>
    <div class="stf-dialog" role="alertdialog" aria-modal="true" aria-labelledby="stf-discard-title">
        <h2 class="stf-dialog-title" id="stf-discard-title">Discard unsaved changes?</h2>
        <p class="stf-dialog-body">You have unsaved changes in the staff form. Closing now will discard them.</p>
        <div class="stf-dialog-foot">
            <button type="button" class="stf-btn" id="stf-discard-stay">Keep Editing</button>
            <button type="button" class="stf-btn stf-btn-danger" id="stf-discard-confirm">Discard Changes</button>
        </div>
    </div>
</div>

<script src="/assets/js/admin-staff.js?v=8.0" defer></script>
<?php
AdminLayout::end();

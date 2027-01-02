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
require_once dirname(__DIR__, 2) . '/includes/services/UserAccountAdminService.php';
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
    return $init !== '' ? $init : 'US';
};

$error = '';
$reopenCreate = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    AccessControl::verifyCsrfOrAbort();
    $action = (string) ($_POST['action'] ?? '');

    try {
        if ($action === 'create_user') {
            $newUserId = UserAdminService::createUserWithAssignment($pdo, $_POST, (int) $authUser['user_id'], jt_client_ip());
            $createdDet = UserAccountAdminService::getAccountDetailsData($pdo, (int) $authUser['user_id'], $newUserId);
            if ($createdDet !== null) {
                // Never stash password in session — strictly non-secret metadata only
                $_SESSION['jt_last_created_user'] = [
                    'user_id'             => $newUserId,
                    'full_name'           => $createdDet['user']['full_name'],
                    'employee_code'       => $createdDet['user']['employee_code'],
                    'username'            => $createdDet['user']['username'],
                    'role_name'           => $createdDet['current_assignment']['role_name'] ?? '—',
                    'role_code'           => $createdDet['current_assignment']['role_code'] ?? '',
                    'court_name'          => $createdDet['current_assignment']['court_name'] ?? '',
                    'section_name'        => $createdDet['current_assignment']['section_name'] ?? '',
                    'table_name'          => $createdDet['current_assignment']['table_name'] ?? '',
                    'qr_eligible'         => (bool) $createdDet['qr']['eligible'],
                ];
            }
            jt_redirect('/admin/users/index.php');
        } elseif ($action === 'change_status') {
            $userId = Validator::validatePositiveInt($_POST['user_id'] ?? null, 'User ID');
            $targetStatus = (string) ($_POST['target_status'] ?? '');
            UserAdminService::setUserAccountStatus($pdo, $userId, $targetStatus, (int) $authUser['user_id'], jt_client_ip());
            SessionManager::setFlash('success', 'User account status updated to ' . $targetStatus . '.');
            jt_redirect('/admin/users/index.php');
        } elseif ($action === 'reset_password') {
            $userId = Validator::validatePositiveInt($_POST['user_id'] ?? null, 'User ID');
            $newPwd = (string) ($_POST['new_password'] ?? '');
            $confirmPwd = (string) ($_POST['confirm_password'] ?? '');
            $requireChange = !isset($_POST['require_change']) || $_POST['require_change'] === '1';
            UserAdminService::resetUserPassword($pdo, $userId, $newPwd, $confirmPwd, $requireChange, (int) $authUser['user_id'], jt_client_ip());
            SessionManager::setFlash('success', 'User password reset securely.');
            jt_redirect('/admin/users/index.php?view=' . $userId);
        } elseif (in_array($action, ['qr_generate', 'qr_replace', 'qr_revoke', 'qr_disable', 'qr_enable', 'qr_reset_pin', 'qr_unlock'], true)) {
            $userId = Validator::validatePositiveInt($_POST['user_id'] ?? null, 'User ID');
            $reason = Validator::cleanString($_POST['qr_reason'] ?? '', 200);
            if ($action === 'qr_generate' || $action === 'qr_replace') {
                $res = StaffQrCredentialService::generateOrReplaceCredential(
                    $pdo,
                    (int) $authUser['user_id'],
                    $userId,
                    $reason !== '' ? $reason : ($action === 'qr_replace' ? 'Administrative reissue' : 'Initial issuance'),
                    jt_client_ip()
                );
                if (!$res['ok']) {
                    throw new RuntimeException($res['message']);
                }
                StaffQrCredentialService::stashPrintSession(
                    (int) $authUser['user_id'],
                    $userId,
                    (int) $res['credential_id'],
                    (string) $res['raw_token'],
                    (string) $res['target_name'],
                    (string) $res['employee_code']
                );
                SessionManager::setFlash('success', $res['message']);
                jt_redirect('/admin/users/index.php?view=' . $userId . '&tab=qr');
            } elseif ($action === 'qr_revoke') {
                $res = StaffQrCredentialService::revokeCredential($pdo, (int) $authUser['user_id'], $userId, $reason !== '' ? $reason : 'Administrative revocation', jt_client_ip());
                StaffQrCredentialService::clearPrintSession();
                if (!$res['ok']) { throw new RuntimeException($res['message']); }
                SessionManager::setFlash('success', $res['message']);
                jt_redirect('/admin/users/index.php?view=' . $userId . '&tab=qr');
            } elseif ($action === 'qr_disable') {
                $res = StaffQrCredentialService::setEnabled($pdo, (int) $authUser['user_id'], $userId, false, jt_client_ip());
                if (!$res['ok']) { throw new RuntimeException($res['message']); }
                SessionManager::setFlash('success', $res['message']);
                jt_redirect('/admin/users/index.php?view=' . $userId . '&tab=qr');
            } elseif ($action === 'qr_enable') {
                $res = StaffQrCredentialService::setEnabled($pdo, (int) $authUser['user_id'], $userId, true, jt_client_ip());
                if (!$res['ok']) { throw new RuntimeException($res['message']); }
                SessionManager::setFlash('success', $res['message']);
                jt_redirect('/admin/users/index.php?view=' . $userId . '&tab=qr');
            } elseif ($action === 'qr_reset_pin') {
                $res = StaffQrCredentialService::resetPinEnrolment($pdo, (int) $authUser['user_id'], $userId, jt_client_ip());
                if (!$res['ok']) { throw new RuntimeException($res['message']); }
                SessionManager::setFlash('success', $res['message']);
                jt_redirect('/admin/users/index.php?view=' . $userId . '&tab=qr');
            } elseif ($action === 'qr_unlock') {
                $res = StaffQrCredentialService::unlockCredential($pdo, (int) $authUser['user_id'], $userId, jt_client_ip());
                if (!$res['ok']) { throw new RuntimeException($res['message']); }
                SessionManager::setFlash('success', $res['message']);
                jt_redirect('/admin/users/index.php?view=' . $userId . '&tab=qr');
            }
        }
    } catch (Throwable $e) {
        $error = $e instanceof InvalidArgumentException || $e instanceof RuntimeException
            ? $e->getMessage()
            : 'Unable to complete user account operation.';
        if ($action === 'create_user') {
            $reopenCreate = true;
        }
    }
}

$lastCreatedUser = $_SESSION['jt_last_created_user'] ?? null;
unset($_SESSION['jt_last_created_user']);

$search = trim(Validator::cleanString($_GET['search'] ?? '', 100));
$acctStatus = strtoupper(trim(Validator::cleanString($_GET['account_status'] ?? ($_GET['status'] ?? ''), 30)));
$roleFilter = trim(Validator::cleanString($_GET['role_code'] ?? '', 50));
$courtFilter = trim(Validator::cleanString($_GET['court_id'] ?? '', 30));
$sectionIdFilter = (int) ($_GET['section_id'] ?? 0);
$tableIdFilter = (int) ($_GET['table_id'] ?? 0);
$qrStatusFilter = strtoupper(trim(Validator::cleanString($_GET['qr_status'] ?? '', 30)));
$assignStatusFilter = strtolower(trim(Validator::cleanString($_GET['assignment_status'] ?? '', 20)));
$sort = trim(Validator::cleanString($_GET['sort'] ?? 'name_asc', 20));
$page = max(1, (int) ($_GET['page'] ?? 1));
$pageSize = (int) ($_GET['page_size'] ?? 10);
if (!in_array($pageSize, [10, 25, 50, 100], true)) { $pageSize = 10; }

$preselectStaffId = (int) ($_GET['staff_id'] ?? 0);
$autoOpenUserId = (int) ($_GET['view'] ?? ($_GET['user_id'] ?? 0));
$autoOpenTab = strtolower(trim((string) ($_GET['tab'] ?? 'overview')));

$stats = UserAccountAdminService::getStats($pdo);
$dir = UserAccountAdminService::listUsersDirectory($pdo, [
    'search'            => $search,
    'account_status'    => $acctStatus,
    'role_code'         => $roleFilter,
    'court_id'          => $courtFilter,
    'section_id'        => $sectionIdFilter,
    'table_id'          => $tableIdFilter,
    'qr_status'         => $qrStatusFilter,
    'assignment_status' => $assignStatusFilter,
    'sort'              => $sort,
], $page, $pageSize);
$userRows = $dir['items'];

$unassignedStaff = UserAdminService::listStaffWithoutUser($pdo);
$roles = UserAdminService::listRolesWithPermissions($pdo);
$courts = OrganisationService::listCourts($pdo, '', 'active');
$sections = OrganisationService::listSections($pdo, null, '', 'active', false);
$tables = OrganisationService::listTables($pdo, null, null, '', 'active');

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

$extraCount = ($acctStatus !== '' ? 1 : 0) + ($roleFilter !== '' ? 1 : 0)
    + ($courtFilter !== '' ? 1 : 0) + ($sectionIdFilter > 0 ? 1 : 0)
    + ($tableIdFilter > 0 ? 1 : 0) + ($qrStatusFilter !== '' ? 1 : 0)
    + ($assignStatusFilter !== '' ? 1 : 0) + ($sort !== 'name_asc' ? 1 : 0);
$hasAnyFilter = $search !== '' || $extraCount > 0;

$buildUrl = static function (array $override = []) use ($search, $acctStatus, $roleFilter, $courtFilter, $sectionIdFilter, $tableIdFilter, $qrStatusFilter, $assignStatusFilter, $sort, $pageSize): string {
    $p = array_merge([
        'search'            => $search,
        'account_status'    => $acctStatus,
        'role_code'         => $roleFilter,
        'court_id'          => $courtFilter,
        'section_id'        => $sectionIdFilter > 0 ? $sectionIdFilter : '',
        'table_id'          => $tableIdFilter > 0 ? $tableIdFilter : '',
        'qr_status'         => $qrStatusFilter,
        'assignment_status' => $assignStatusFilter,
        'sort'              => $sort !== 'name_asc' ? $sort : '',
        'page_size'         => $pageSize !== 10 ? $pageSize : '',
    ], $override);
    $clean = array_filter($p, static fn ($v): bool => $v !== '' && $v !== null && $v !== 0);
    return '/admin/users/index.php' . (count($clean) > 0 ? '?' . http_build_query($clean) : '');
};

AdminLayout::begin('User Account Management', 'users', $authUser, [
    ['label' => 'User Accounts', 'href' => null],
]);
?>
<link rel="stylesheet" href="/assets/css/admin-users.css?v=9.1">

<div class="usr-root"
     id="usr-app"
     data-api-url="/admin/api/users.php"
     data-print-url="/admin/users/print_qr.php"
     data-assign-url="/admin/roles/assignments.php"
     data-sections-json="<?= e(json_encode($sectionsJson, JSON_UNESCAPED_UNICODE)) ?>"
     data-tables-json="<?= e(json_encode($tablesJson, JSON_UNESCAPED_UNICODE)) ?>"
     data-preselect-staff="<?= e($preselectStaffId) ?>"
     data-reopen-create="<?= $reopenCreate ? '1' : '0' ?>"
     data-auto-view="<?= e($autoOpenUserId) ?>"
     data-auto-tab="<?= e($autoOpenTab) ?>">

    <!-- Page Header -->
    <div class="usr-head">
        <div>
            <p class="usr-eyebrow">User Management</p>
            <h1 class="usr-title">User Account Management</h1>
            <p class="usr-subtitle">Manage staff login accounts, access assignments and QR authentication.</p>
        </div>
        <div class="usr-head-actions">
            <a class="usr-btn" href="/admin/roles/assignments.php">Manage Access Assignments</a>
            <button type="button" class="usr-btn usr-btn-primary" id="usr-open-create">
                <svg viewBox="0 0 24 24" width="16" height="16" fill="none" aria-hidden="true"><path d="M12 5V19M5 12H19" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"/></svg>
                <span>Create User Account</span>
            </button>
        </div>
    </div>

    <?php if ($error !== '' && !$reopenCreate): ?>
        <div class="usr-alert usr-alert-err" role="alert"><?= e($error) ?></div>
    <?php endif; ?>

    <!-- Account Created Success Card with Direct QR Generation -->
    <?php if (is_array($lastCreatedUser)): ?>
        <div class="usr-success-card" role="status" id="usr-created-card">
            <div class="usr-success-main">
                <span class="usr-success-ico" aria-hidden="true">
                    <svg viewBox="0 0 24 24" width="22" height="22" fill="none"><circle cx="12" cy="12" r="8.5" stroke="currentColor" stroke-width="1.9"/><path d="M8.5 12.5L10.8 14.8L15.8 9.6" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>
                </span>
                <div>
                    <div class="usr-success-title">User Account Created Successfully</div>
                    <div class="usr-success-sub">
                        <strong><?= e($lastCreatedUser['full_name']) ?></strong> (<span class="mono"><?= e($lastCreatedUser['employee_code']) ?></span>)
                        &middot; Username: <strong class="mono"><?= e($lastCreatedUser['username']) ?></strong>
                        &middot; Role: <strong><?= e($lastCreatedUser['role_name']) ?></strong>
                    </div>
                </div>
            </div>
            <div class="usr-success-actions">
                <?php if (!empty($lastCreatedUser['qr_eligible'])): ?>
                    <form method="post" action="/admin/users/index.php" style="display:inline;">
                        <?= SessionManager::csrfField() ?>
                        <input type="hidden" name="action" value="qr_generate">
                        <input type="hidden" name="user_id" value="<?= e($lastCreatedUser['user_id']) ?>">
                        <button type="submit" class="usr-btn usr-btn-sm usr-btn-primary">Generate Staff QR</button>
                    </form>
                <?php else: ?>
                    <button type="button" class="usr-btn usr-btn-sm usr-btn-primary" data-open-detail="<?= e($lastCreatedUser['user_id']) ?>" data-tab="overview">View Account</button>
                <?php endif; ?>
                <button type="button" class="usr-btn usr-btn-sm" id="usr-dismiss-created">Done</button>
            </div>
        </div>
    <?php endif; ?>

    <!-- 6 Interactive Statistics Cards -->
    <section aria-label="Account statistics">
        <div class="usr-stat-grid">
            <a class="usr-stat <?= ($acctStatus === '' && $qrStatusFilter === '') ? 'is-selected' : '' ?>" href="<?= e($buildUrl(['account_status' => '', 'qr_status' => '', 'page' => 1])) ?>">
                <span class="usr-stat-head"><span class="usr-stat-label">Total Accounts</span><span class="usr-stat-ico ico-navy" aria-hidden="true"><svg viewBox="0 0 24 24" width="18" height="18" fill="none"><circle cx="9.5" cy="8.5" r="3" stroke="currentColor" stroke-width="1.8"/><path d="M4 18.5C4.7 15.6 6.8 14 9.5 14C12.2 14 14.3 15.6 15 18.5M16 7.5A2.5 2.5 0 0 1 16 12.2M17 14.4C18.8 14.9 20 16.3 20.5 18.5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg></span></span>
                <span class="usr-stat-val"><?= e($stats['total_accounts']) ?></span>
                <span class="usr-stat-note">Registered login accounts</span>
            </a>
            <a class="usr-stat <?= $acctStatus === 'ACTIVE' && $qrStatusFilter === '' ? 'is-selected' : '' ?>" href="<?= e($buildUrl(['account_status' => 'ACTIVE', 'qr_status' => '', 'page' => 1])) ?>">
                <span class="usr-stat-head"><span class="usr-stat-label">Active Accounts</span><span class="usr-stat-ico ico-green" aria-hidden="true"><svg viewBox="0 0 24 24" width="18" height="18" fill="none"><circle cx="9.5" cy="8.5" r="3" stroke="currentColor" stroke-width="1.8"/><path d="M4 18.5C4.7 15.6 6.8 14 9.5 14C12.2 14 14.3 15.6 15 18.5M15.5 12L17.5 14L21 10.5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg></span></span>
                <span class="usr-stat-val"><?= e($stats['active_accounts']) ?></span>
                <span class="usr-stat-note">Authorised active status</span>
            </a>
            <a class="usr-stat <?= $acctStatus === 'LOCKED' ? 'is-selected' : '' ?>" href="<?= e($buildUrl(['account_status' => 'LOCKED', 'qr_status' => '', 'page' => 1])) ?>">
                <span class="usr-stat-head"><span class="usr-stat-label">Locked Accounts</span><span class="usr-stat-ico ico-amber" aria-hidden="true"><svg viewBox="0 0 24 24" width="18" height="18" fill="none"><rect x="5" y="10.5" width="14" height="9" rx="2" stroke="currentColor" stroke-width="1.8"/><path d="M8.5 10.5V7.5A3.5 3.5 0 0 1 15.5 7.5V10.5" stroke="currentColor" stroke-width="1.8"/></svg></span></span>
                <span class="usr-stat-val"><?= e($stats['locked_accounts']) ?></span>
                <span class="usr-stat-note">Effective login locks</span>
            </a>
            <a class="usr-stat <?= $acctStatus === 'DEACTIVATED' ? 'is-selected' : '' ?>" href="<?= e($buildUrl(['account_status' => 'DEACTIVATED', 'qr_status' => '', 'page' => 1])) ?>">
                <span class="usr-stat-head"><span class="usr-stat-label">Deactivated</span><span class="usr-stat-ico ico-slate" aria-hidden="true"><svg viewBox="0 0 24 24" width="18" height="18" fill="none"><circle cx="9.5" cy="8.5" r="3" stroke="currentColor" stroke-width="1.8"/><path d="M4 18.5C4.7 15.6 6.8 14 9.5 14C12.2 14 14.3 15.6 15 18.5M16 12H20.5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg></span></span>
                <span class="usr-stat-val"><?= e($stats['deactivated_accounts']) ?></span>
                <span class="usr-stat-note">Deactivated accounts</span>
            </a>
            <a class="usr-stat <?= $qrStatusFilter === 'ENABLED' ? 'is-selected' : '' ?>" href="<?= e($buildUrl(['account_status' => '', 'qr_status' => 'ENABLED', 'page' => 1])) ?>">
                <span class="usr-stat-head"><span class="usr-stat-label">QR Enabled</span><span class="usr-stat-ico ico-blue" aria-hidden="true"><svg viewBox="0 0 24 24" width="18" height="18" fill="none"><rect x="4" y="4" width="6" height="6" rx="1" stroke="currentColor" stroke-width="1.8"/><rect x="14" y="4" width="6" height="6" rx="1" stroke="currentColor" stroke-width="1.8"/><rect x="4" y="14" width="6" height="6" rx="1" stroke="currentColor" stroke-width="1.8"/><path d="M14 14H17V17H14V14ZM18 18H20V20H18V18Z" stroke="currentColor" stroke-width="1.6"/></svg></span></span>
                <span class="usr-stat-val"><?= e($stats['qr_enabled']) ?></span>
                <span class="usr-stat-note">Active QR + PIN set</span>
            </a>
            <a class="usr-stat <?= $qrStatusFilter === 'PENDING_PIN_SETUP' ? 'is-selected' : '' ?>" href="<?= e($buildUrl(['account_status' => '', 'qr_status' => 'PENDING_PIN_SETUP', 'page' => 1])) ?>">
                <span class="usr-stat-head"><span class="usr-stat-label">PIN Setup Pending</span><span class="usr-stat-ico ico-gold" aria-hidden="true"><svg viewBox="0 0 24 24" width="18" height="18" fill="none"><circle cx="8.5" cy="12" r="3.5" stroke="currentColor" stroke-width="1.8"/><path d="M12 12H20M17.5 12V15" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg></span></span>
                <span class="usr-stat-val"><?= e($stats['pin_pending']) ?></span>
                <span class="usr-stat-note">Issued QR awaiting PIN</span>
            </a>
        </div>
    </section>

    <!-- User Account Directory Panel -->
    <section class="usr-panel" aria-labelledby="usr-dir-title">
        <div class="usr-panel-head">
            <h2 class="usr-panel-title" id="usr-dir-title">User Accounts <span class="usr-count-pill"><?= e($dir['total']) ?></span></h2>
        </div>

        <form method="get" action="/admin/users/index.php" class="usr-toolbar">
            <input type="hidden" name="page_size" value="<?= e($pageSize) ?>">
            <div class="usr-toolbar-primary">
                <div class="usr-search-wrap">
                    <svg class="usr-search-ico" viewBox="0 0 24 24" width="16" height="16" fill="none" aria-hidden="true"><circle cx="11" cy="11" r="6.5" stroke="currentColor" stroke-width="1.9"/><path d="M16 16L20 20" stroke="currentColor" stroke-width="1.9" stroke-linecap="round"/></svg>
                    <input class="usr-input usr-search-input" type="search" name="search" value="<?= e($search) ?>" placeholder="Search staff name, username or employee code" maxlength="100">
                </div>
                <button type="button" class="usr-btn" id="usr-more-filters-btn" aria-expanded="<?= $extraCount > 0 ? 'true' : 'false' ?>" aria-controls="usr-extra-filters">
                    <span>More Filters</span>
                    <?php if ($extraCount > 0): ?><span class="usr-filter-badge"><?= e($extraCount) ?></span><?php endif; ?>
                </button>
                <button type="submit" class="usr-btn usr-btn-primary">Apply</button>
                <?php if ($hasAnyFilter): ?><a class="usr-btn" href="/admin/users/index.php">Reset</a><?php endif; ?>
            </div>

            <div class="usr-toolbar-extra <?= $extraCount > 0 ? 'is-open' : '' ?>" id="usr-extra-filters">
                <select class="usr-select" name="account_status" aria-label="Account status">
                    <option value="">All Account Statuses</option>
                    <option value="ACTIVE" <?= $acctStatus === 'ACTIVE' ? 'selected' : '' ?>>Active</option>
                    <option value="LOCKED" <?= $acctStatus === 'LOCKED' ? 'selected' : '' ?>>Locked</option>
                    <option value="DEACTIVATED" <?= $acctStatus === 'DEACTIVATED' ? 'selected' : '' ?>>Deactivated</option>
                    <option value="SUSPENDED" <?= $acctStatus === 'SUSPENDED' ? 'selected' : '' ?>>Suspended</option>
                    <option value="PENDING_ACTIVATION" <?= $acctStatus === 'PENDING_ACTIVATION' ? 'selected' : '' ?>>Pending Activation</option>
                </select>
                <select class="usr-select" name="role_code" aria-label="Current role">
                    <option value="">All Roles</option>
                    <?php foreach ($roles as $rl): ?>
                        <option value="<?= e($rl['role_code']) ?>" <?= $roleFilter === $rl['role_code'] ? 'selected' : '' ?>><?= e($rl['role_name']) ?></option>
                    <?php endforeach; ?>
                </select>
                <select class="usr-select" name="court_id" aria-label="Court scope">
                    <option value="">All Courts</option>
                    <option value="DISTRICT" <?= $courtFilter === 'DISTRICT' ? 'selected' : '' ?>>District-wide</option>
                    <option value="COMMON_FILING" <?= $courtFilter === 'COMMON_FILING' ? 'selected' : '' ?>>Common Filing</option>
                    <option value="UNASSIGNED" <?= $courtFilter === 'UNASSIGNED' ? 'selected' : '' ?>>Unassigned</option>
                    <?php foreach ($courts as $c): ?>
                        <option value="<?= e($c['court_id']) ?>" <?= $courtFilter === (string) $c['court_id'] ? 'selected' : '' ?>><?= e($c['court_name']) ?></option>
                    <?php endforeach; ?>
                </select>
                <select class="usr-select" name="qr_status" aria-label="Staff QR status">
                    <option value="">All QR Statuses</option>
                    <option value="ENABLED" <?= $qrStatusFilter === 'ENABLED' ? 'selected' : '' ?>>Enabled</option>
                    <option value="PENDING_PIN_SETUP" <?= $qrStatusFilter === 'PENDING_PIN_SETUP' ? 'selected' : '' ?>>PIN Pending</option>
                    <option value="NOT_ISSUED" <?= $qrStatusFilter === 'NOT_ISSUED' ? 'selected' : '' ?>>Not Issued</option>
                    <option value="DISABLED" <?= $qrStatusFilter === 'DISABLED' ? 'selected' : '' ?>>Disabled</option>
                    <option value="PIN_LOCKED" <?= $qrStatusFilter === 'PIN_LOCKED' ? 'selected' : '' ?>>PIN Locked</option>
                    <option value="NOT_ELIGIBLE" <?= $qrStatusFilter === 'NOT_ELIGIBLE' ? 'selected' : '' ?>>Not Eligible</option>
                </select>
                <select class="usr-select" name="assignment_status" aria-label="Assignment status">
                    <option value="">All Assignments</option>
                    <option value="assigned" <?= $assignStatusFilter === 'assigned' ? 'selected' : '' ?>>Assigned</option>
                    <option value="unassigned" <?= $assignStatusFilter === 'unassigned' ? 'selected' : '' ?>>Unassigned</option>
                </select>
                <select class="usr-select" name="sort" aria-label="Sort by">
                    <option value="name_asc" <?= $sort === 'name_asc' ? 'selected' : '' ?>>Staff Name A–Z</option>
                    <option value="name_desc" <?= $sort === 'name_desc' ? 'selected' : '' ?>>Staff Name Z–A</option>
                    <option value="username_asc" <?= $sort === 'username_asc' ? 'selected' : '' ?>>Username A–Z</option>
                    <option value="recent" <?= $sort === 'recent' ? 'selected' : '' ?>>Recently Created</option>
                </select>
            </div>
        </form>

        <?php if (count($userRows) === 0): ?>
            <div class="usr-empty">
                <h3 class="usr-empty-title">No user accounts found</h3>
                <p class="usr-empty-sub"><?= $hasAnyFilter ? 'Try adjusting or resetting your filters.' : 'Create the first user account to grant system access.' ?></p>
                <?php if ($hasAnyFilter): ?><a class="usr-btn" href="/admin/users/index.php">Reset Filters</a><?php endif; ?>
            </div>
        <?php else: ?>
            <div class="usr-table-wrap">
                <table class="usr-table">
                    <thead>
                        <tr>
                            <th>Staff Member</th>
                            <th>Username</th>
                            <th>Current Role &amp; Assignment</th>
                            <th>Staff QR Status</th>
                            <th>Account Status</th>
                            <th class="actions-col">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($userRows as $u): ?>
                            <?php
                            $uid = (int) $u['user_id'];
                            $init = $initialsOf($u['full_name']);
                            $isActive = $u['account_status'] === 'ACTIVE';
                            $acctCls = $u['is_locked'] ? 'usr-pill-warn' : ($isActive ? 'usr-pill-active' : 'usr-pill-slate');
                            $acctLbl = $u['is_locked'] ? 'Locked' : ucwords(strtolower(str_replace('_', ' ', $u['account_status'])));
                            $qrCls = match ($u['qr_code']) {
                                'ENABLED' => 'usr-pill-active',
                                'PENDING_PIN_SETUP', 'PIN_LOCKED' => 'usr-pill-warn',
                                'NOT_ELIGIBLE' => 'usr-pill-slate',
                                default => 'usr-pill-info',
                            };
                            ?>
                            <tr>
                                <td>
                                    <div class="usr-person">
                                        <span class="usr-avatar" aria-hidden="true"><?= e($init) ?></span>
                                        <div>
                                            <div class="usr-name"><?= e($u['full_name']) ?></div>
                                            <div class="usr-sub-txt mono"><?= e($u['employee_code']) ?></div>
                                        </div>
                                    </div>
                                </td>
                                <td>
                                    <div class="mono usr-cell-primary"><?= e($u['username']) ?></div>
                                    <div class="usr-sub-txt"><?= e($u['last_login_ist']) ?></div>
                                </td>
                                <td>
                                    <?php if ($u['has_assignment']): ?>
                                        <div class="usr-cell-primary"><?= e($u['role_name']) ?></div>
                                        <div class="usr-sub-txt"><?= e($u['assignment_location']) ?></div>
                                    <?php else: ?>
                                        <span class="usr-pill usr-pill-slate">Unassigned</span>
                                    <?php endif; ?>
                                </td>
                                <td><span class="usr-pill <?= e($qrCls) ?>"><?= e($u['qr_label']) ?></span></td>
                                <td><span class="usr-pill <?= e($acctCls) ?>"><?= e($acctLbl) ?></span></td>
                                <td class="actions-col">
                                    <div class="usr-row-actions">
                                        <button type="button" class="usr-act-btn" data-open-detail="<?= e($uid) ?>" data-tab="overview">View</button>
                                        <div class="usr-more-wrap">
                                            <button type="button" class="usr-act-btn usr-more-btn" aria-haspopup="menu" aria-expanded="false">&#8942;</button>
                                            <div class="usr-more-menu" role="menu" hidden>
                                                <button type="button" role="menuitem" class="usr-menu-item" data-open-reset="<?= e($uid) ?>" data-name="<?= e($u['full_name']) ?>" data-username="<?= e($u['username']) ?>">Reset Password</button>
                                                <?php if ($u['qr_eligible']): ?>
                                                    <button type="button" role="menuitem" class="usr-menu-item" data-open-detail="<?= e($uid) ?>" data-tab="qr">Manage Staff QR</button>
                                                <?php endif; ?>
                                                <a role="menuitem" class="usr-menu-item" href="/admin/roles/assignments.php?change_user=<?= e($uid) ?>">Change Role / Assignment</a>
                                                <?php if ($isActive && !$u['is_locked']): ?>
                                                    <button type="button" role="menuitem" class="usr-menu-item is-danger" data-acct-status="<?= e($uid) ?>" data-target="DEACTIVATED" data-name="<?= e($u['full_name']) ?>" data-username="<?= e($u['username']) ?>" data-role="<?= e($u['role_name'] ?: 'Unassigned') ?>">Deactivate Account</button>
                                                <?php else: ?>
                                                    <button type="button" role="menuitem" class="usr-menu-item is-success" data-acct-status="<?= e($uid) ?>" data-target="ACTIVE" data-name="<?= e($u['full_name']) ?>" data-username="<?= e($u['username']) ?>" data-role="<?= e($u['role_name'] ?: 'Unassigned') ?>"><?= $u['is_locked'] ? 'Unlock Account' : 'Activate Account' ?></button>
                                                <?php endif; ?>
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
            <div class="usr-card-list">
                <?php foreach ($userRows as $u): ?>
                    <?php
                    $uid = (int) $u['user_id'];
                    $init = $initialsOf($u['full_name']);
                    $isActive = $u['account_status'] === 'ACTIVE';
                    $acctCls = $u['is_locked'] ? 'usr-pill-warn' : ($isActive ? 'usr-pill-active' : 'usr-pill-slate');
                    $acctLbl = $u['is_locked'] ? 'Locked' : ucwords(strtolower(str_replace('_', ' ', $u['account_status'])));
                    ?>
                    <article class="usr-mcard">
                        <div class="usr-mcard-top">
                            <div class="usr-person">
                                <span class="usr-avatar" aria-hidden="true"><?= e($init) ?></span>
                                <div>
                                    <h3 class="usr-name"><?= e($u['full_name']) ?></h3>
                                    <div class="usr-sub-txt mono"><?= e($u['employee_code']) ?> &middot; <?= e($u['username']) ?></div>
                                </div>
                            </div>
                            <span class="usr-pill <?= e($acctCls) ?>"><?= e($acctLbl) ?></span>
                        </div>
                        <div class="usr-mcard-meta">
                            <div><span>Role:</span> <?= e($u['has_assignment'] ? $u['role_name'] . ' — ' . $u['assignment_location'] : 'Unassigned') ?></div>
                            <div><span>QR Status:</span> <?= e($u['qr_label']) ?></div>
                        </div>
                        <div class="usr-mcard-actions">
                            <button type="button" class="usr-btn usr-btn-sm" data-open-detail="<?= e($uid) ?>" data-tab="overview">View Details</button>
                            <button type="button" class="usr-btn usr-btn-sm" data-open-reset="<?= e($uid) ?>" data-name="<?= e($u['full_name']) ?>" data-username="<?= e($u['username']) ?>">Reset Password</button>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>

            <!-- Pagination -->
            <div class="usr-pagination">
                <div>Showing <strong><?= e(($dir['page'] - 1) * $dir['page_size'] + 1) ?></strong>–<strong><?= e(min($dir['total'], $dir['page'] * $dir['page_size'])) ?></strong> of <strong><?= e($dir['total']) ?></strong> account(s)</div>
                <div class="usr-page-nav">
                    <?php if ($dir['page'] > 1): ?><a class="usr-page-link" href="<?= e($buildUrl(['page' => $dir['page'] - 1])) ?>">&laquo; Prev</a><?php endif; ?>
                    <span class="usr-page-cur">Page <?= e($dir['page']) ?> / <?= e($dir['total_pages']) ?></span>
                    <?php if ($dir['page'] < $dir['total_pages']): ?><a class="usr-page-link" href="<?= e($buildUrl(['page' => $dir['page'] + 1])) ?>">Next &raquo;</a><?php endif; ?>
                </div>
            </div>
        <?php endif; ?>
    </section>
</div>

<!-- Two-Step Create User Account Drawer -->
<div class="usr-backdrop" id="usr-create-backdrop" hidden>
    <div class="usr-drawer usr-drawer-create" role="dialog" aria-modal="true" aria-labelledby="usr-create-title">
        <div class="usr-drawer-head">
            <div>
                <h2 class="usr-drawer-title" id="usr-create-title">Create User Account</h2>
                <p class="usr-drawer-sub">Create login credentials and assign access.</p>
            </div>
            <button type="button" class="usr-close" id="usr-create-close" aria-label="Close">&times;</button>
        </div>

        <div class="usr-steps">
            <div class="usr-step is-active" id="usr-step-ind-1"><span>1</span> Login Credentials</div>
            <div class="usr-step" id="usr-step-ind-2"><span>2</span> Access Assignment</div>
        </div>

        <form method="post" action="/admin/users/index.php" class="usr-drawer-form" id="usr-create-form" autocomplete="off" novalidate>
            <?= SessionManager::csrfField() ?>
            <input type="hidden" name="action" value="create_user">

            <div class="usr-drawer-body">
                <?php if ($error !== '' && $reopenCreate): ?>
                    <div class="usr-alert usr-alert-err" role="alert"><?= e($error) ?></div>
                <?php endif; ?>

                <!-- Step 1: Login Credentials (NO DB write) -->
                <div id="usr-step-1">
                    <?php if (count($unassignedStaff) === 0): ?>
                        <div class="usr-tab-empty">
                            <p style="margin:0 0 10px;">All active staff members already have linked user accounts.</p>
                            <a class="usr-btn usr-btn-sm" href="/admin/staff/index.php">Open Staff Management</a>
                        </div>
                    <?php else: ?>
                        <div class="usr-field">
                            <label class="usr-label" for="usr-staff-select">Staff Member <span class="usr-req">*</span></label>
                            <select class="usr-select" id="usr-staff-select" name="staff_id" required>
                                <option value="">Select eligible staff member</option>
                                <?php foreach ($unassignedStaff as $sf): ?>
                                    <option value="<?= e($sf['staff_id']) ?>" data-name="<?= e($sf['full_name']) ?>" data-code="<?= e($sf['employee_code']) ?>" <?= $preselectStaffId === (int) $sf['staff_id'] ? 'selected' : '' ?>>
                                        <?= e($sf['full_name']) ?> — <?= e($sf['employee_code']) ?> · <?= e($sf['designation']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="usr-field">
                            <div class="usr-label-row">
                                <label class="usr-label" for="usr-input-username">Username <span class="usr-req">*</span></label>
                                <button type="button" class="usr-link-btn" id="usr-regen-username">Regenerate Username</button>
                            </div>
                            <input class="usr-input mono" type="text" id="usr-input-username" name="username" maxlength="80" required placeholder="e.g. gowtham001">
                        </div>

                        <div class="usr-field">
                            <div class="usr-label-row">
                                <label class="usr-label" for="usr-input-password">Initial Password <span class="usr-req">*</span></label>
                                <button type="button" class="usr-link-btn" id="usr-gen-password">Generate Secure Password</button>
                            </div>
                            <div class="usr-pw-wrap">
                                <input class="usr-input mono" type="password" id="usr-input-password" name="password" required minlength="10" autocomplete="new-password" placeholder="Min 10 chars, upper, lower, digit, symbol">
                                <button type="button" class="usr-pw-toggle" data-toggle-pw="usr-input-password">Show</button>
                            </div>
                            <div id="usr-gen-bar" class="usr-gen-bar" hidden>
                                <span>Secure password generated.</span>
                                <button type="button" class="usr-link-btn" id="usr-copy-password">Copy</button>
                            </div>
                        </div>

                        <div class="usr-field">
                            <label class="usr-label" for="usr-input-confirm">Confirm Initial Password <span class="usr-req">*</span></label>
                            <div class="usr-pw-wrap">
                                <input class="usr-input mono" type="password" id="usr-input-confirm" name="confirm_password" required minlength="10" autocomplete="new-password" placeholder="Re-enter initial password">
                                <button type="button" class="usr-pw-toggle" data-toggle-pw="usr-input-confirm">Show</button>
                            </div>
                        </div>

                        <label class="usr-check">
                            <input type="checkbox" name="must_change_password" value="1" checked>
                            <span>Require password change on first login</span>
                        </label>
                        <div id="usr-step1-err" class="usr-alert usr-alert-err" hidden></div>
                    <?php endif; ?>
                </div>

                <!-- Step 2: Access Assignment -->
                <div id="usr-step-2" hidden>
                    <div class="usr-summary-box">
                        <strong id="usr-sum-name">—</strong>
                        <span class="mono" id="usr-sum-meta">—</span>
                    </div>

                    <div class="usr-field">
                        <label class="usr-label" for="usr-role-select">Authorised Role <span class="usr-req">*</span></label>
                        <select class="usr-select" id="usr-role-select" name="role_id" required>
                            <option value="">Select role</option>
                            <?php foreach ($roles as $rl): ?>
                                <option value="<?= e($rl['role_id']) ?>" data-role-code="<?= e($rl['role_code']) ?>" data-scope="<?= e($rl['scope_type']) ?>">
                                    <?= e($rl['role_name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div id="usr-scope-info" class="usr-info-box" hidden></div>

                    <div class="usr-field" id="usr-wrap-court" hidden>
                        <label class="usr-label" for="usr-assign-court">Assigned Court <span class="usr-req">*</span></label>
                        <select class="usr-select" id="usr-assign-court" name="court_id">
                            <option value="">Select active court</option>
                            <?php foreach ($courts as $c): ?>
                                <option value="<?= e($c['court_id']) ?>"><?= e($c['court_name']) ?> (<?= e($c['court_code']) ?>)</option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="usr-field" id="usr-wrap-section" hidden>
                        <label class="usr-label" for="usr-assign-section">Assigned Section <span class="usr-req">*</span></label>
                        <select class="usr-select" id="usr-assign-section" name="section_id" disabled>
                            <option value="">Select court first</option>
                        </select>
                    </div>

                    <div class="usr-field" id="usr-wrap-table" hidden>
                        <label class="usr-label" for="usr-assign-table" id="usr-assign-table-label">Assigned Physical Work Table <span class="usr-req">*</span></label>
                        <select class="usr-select" id="usr-assign-table" name="table_id" disabled>
                            <option value="">Select section first</option>
                        </select>
                        <p class="usr-help" id="usr-table-help" hidden>No active work tables are available for this section.</p>
                    </div>
                </div>
            </div>

            <div class="usr-drawer-foot">
                <button type="button" class="usr-btn" id="usr-create-cancel">Cancel</button>
                <button type="button" class="usr-btn" id="usr-step-back" hidden>Back</button>
                <?php if (count($unassignedStaff) > 0): ?>
                    <button type="button" class="usr-btn usr-btn-primary" id="usr-step-next">Next</button>
                    <button type="submit" class="usr-btn usr-btn-primary" id="usr-create-submit" hidden>Create User Account</button>
                <?php endif; ?>
            </div>
        </form>
    </div>
</div>

<!-- 4-Tab User Account Details Drawer -->
<div class="usr-backdrop" id="usr-detail-backdrop" hidden>
    <div class="usr-drawer usr-drawer-detail" role="dialog" aria-modal="true" aria-labelledby="usr-detail-title">
        <div class="usr-drawer-head">
            <div>
                <h2 class="usr-drawer-title" id="usr-detail-title">User Account Details</h2>
                <p class="usr-drawer-sub">Overview, Staff QR &amp; PIN, assignment and login history</p>
            </div>
            <button type="button" class="usr-close" id="usr-detail-close" aria-label="Close">&times;</button>
        </div>
        <div class="usr-drawer-body" id="usr-detail-body">
            <div class="usr-loading">Loading account details...</div>
        </div>
        <div class="usr-drawer-foot">
            <button type="button" class="usr-btn" id="usr-detail-close-btn">Close</button>
        </div>
    </div>
</div>

<!-- Reset Password Drawer -->
<div class="usr-backdrop" id="usr-reset-backdrop" hidden>
    <div class="usr-drawer" role="dialog" aria-modal="true" aria-labelledby="usr-reset-title">
        <div class="usr-drawer-head">
            <div>
                <h2 class="usr-drawer-title" id="usr-reset-title">Reset Password</h2>
                <p class="usr-drawer-sub" id="usr-reset-sub">Set a new temporary password</p>
            </div>
            <button type="button" class="usr-close" id="usr-reset-close" aria-label="Close">&times;</button>
        </div>
        <form method="post" action="/admin/users/index.php" class="usr-drawer-form" autocomplete="off">
            <?= SessionManager::csrfField() ?>
            <input type="hidden" name="action" value="reset_password">
            <input type="hidden" name="user_id" id="usr-reset-user-id" value="">
            <div class="usr-drawer-body">
                <div class="usr-field">
                    <div class="usr-label-row">
                        <label class="usr-label" for="usr-reset-pw">New Temporary Password <span class="usr-req">*</span></label>
                        <button type="button" class="usr-link-btn" id="usr-reset-gen">Generate Secure Password</button>
                    </div>
                    <div class="usr-pw-wrap">
                        <input class="usr-input mono" type="password" id="usr-reset-pw" name="new_password" required minlength="10" autocomplete="new-password">
                        <button type="button" class="usr-pw-toggle" data-toggle-pw="usr-reset-pw">Show</button>
                    </div>
                </div>
                <div class="usr-field">
                    <label class="usr-label" for="usr-reset-confirm">Confirm Temporary Password <span class="usr-req">*</span></label>
                    <div class="usr-pw-wrap">
                        <input class="usr-input mono" type="password" id="usr-reset-confirm" name="confirm_password" required minlength="10" autocomplete="new-password">
                        <button type="button" class="usr-pw-toggle" data-toggle-pw="usr-reset-confirm">Show</button>
                    </div>
                </div>
                <label class="usr-check">
                    <input type="checkbox" name="require_change" value="1" checked>
                    <span>Require password change on next login</span>
                </label>
            </div>
            <div class="usr-drawer-foot">
                <button type="button" class="usr-btn" id="usr-reset-cancel">Cancel</button>
                <button type="submit" class="usr-btn usr-btn-primary">Confirm Reset</button>
            </div>
        </form>
    </div>
</div>

<!-- Shared Confirmation Dialog (Account Status / QR Actions) -->
<div class="usr-backdrop usr-dialog-backdrop" id="usr-confirm-backdrop" hidden>
    <div class="usr-dialog" role="alertdialog" aria-modal="true" aria-labelledby="usr-confirm-title">
        <h2 class="usr-dialog-title" id="usr-confirm-title">Confirm Action</h2>
        <div class="usr-dialog-body" id="usr-confirm-body"></div>
        <form method="post" action="/admin/users/index.php" class="usr-dialog-foot">
            <?= SessionManager::csrfField() ?>
            <input type="hidden" name="action" id="usr-confirm-action" value="">
            <input type="hidden" name="user_id" id="usr-confirm-user-id" value="">
            <input type="hidden" name="target_status" id="usr-confirm-target-status" value="">
            <button type="button" class="usr-btn" id="usr-confirm-cancel">Cancel</button>
            <button type="submit" class="usr-btn usr-btn-primary" id="usr-confirm-submit">Confirm</button>
        </form>
    </div>
</div>

<script src="/assets/js/admin-users.js?v=9.1" defer></script>
<?php
AdminLayout::end();

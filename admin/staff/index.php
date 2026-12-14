<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once dirname(__DIR__, 2) . '/includes/auth/SessionManager.php';
require_once dirname(__DIR__, 2) . '/includes/validation/Validator.php';
require_once dirname(__DIR__, 2) . '/includes/services/AuditService.php';
require_once dirname(__DIR__, 2) . '/includes/auth/AuthService.php';
require_once dirname(__DIR__, 2) . '/includes/middleware/AccessControl.php';
require_once dirname(__DIR__, 2) . '/includes/services/UserAdminService.php';
require_once dirname(__DIR__, 2) . '/includes/layout/AdminLayout.php';

jt_send_security_headers();
$pdo = jt_db();
$authUser = AccessControl::requireSuperAdmin($pdo);

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    AccessControl::verifyCsrfOrAbort();
    $action = (string) ($_POST['action'] ?? '');

    try {
        if ($action === 'create_staff') {
            UserAdminService::createStaff($pdo, $_POST, (int) $authUser['user_id'], jt_client_ip());
            SessionManager::setFlash('success', 'Staff member registered successfully.');
            jt_redirect('/admin/staff/index.php');
        } elseif ($action === 'update_staff') {
            $staffId = Validator::validatePositiveInt($_POST['staff_id'] ?? null, 'Staff ID');
            UserAdminService::updateStaff($pdo, $staffId, $_POST, (int) $authUser['user_id'], jt_client_ip());
            SessionManager::setFlash('success', 'Staff profile updated successfully.');
            jt_redirect('/admin/staff/index.php');
        } elseif ($action === 'toggle_staff_status') {
            $staffId = Validator::validatePositiveInt($_POST['staff_id'] ?? null, 'Staff ID');
            $targetActive = ($_POST['target_status'] ?? '') === '1';
            UserAdminService::setStaffActive($pdo, $staffId, $targetActive, (int) $authUser['user_id'], jt_client_ip());
            SessionManager::setFlash('success', $targetActive ? 'Staff member activated.' : 'Staff member deactivated.');
            jt_redirect('/admin/staff/index.php');
        }
    } catch (Throwable $e) {
        $error = $e instanceof InvalidArgumentException || $e instanceof RuntimeException
            ? $e->getMessage()
            : 'Unable to complete staff operation.';
    }
}

$search = Validator::cleanString($_GET['search'] ?? '', 100);
$statusFilter = Validator::cleanString($_GET['status'] ?? '', 20);
$editId = isset($_GET['edit']) ? (int) $_GET['edit'] : 0;
$viewId = isset($_GET['view']) ? (int) $_GET['view'] : 0;

$staffList = UserAdminService::listStaff($pdo, $search, $statusFilter);
$editStaff = $editId > 0 ? UserAdminService::getStaff($pdo, $editId) : null;
$viewStaff = $viewId > 0 ? UserAdminService::getStaff($pdo, $viewId) : null;
$viewAssignments = ($viewStaff !== null && !empty($viewStaff['user_id']))
    ? UserAdminService::listAssignments($pdo, (int) $viewStaff['user_id'], null, true)
    : [];

AdminLayout::begin('Staff Management', 'staff', $authUser, [
    ['label' => 'User Management', 'href' => null],
    ['label' => 'Staff', 'href' => null],
]);
?>
<div class="page-header">
    <div>
        <h1 class="page-title">Staff Management</h1>
        <p class="page-subtitle">
            Register and maintain employee directory profiles separately from authentication accounts.
        </p>
    </div>
    <a class="btn btn-secondary btn-sm" href="/admin/users/index.php">Provision User Accounts &rarr;</a>
</div>

<?php if ($error !== ''): ?>
    <div class="alert alert-error" role="alert"><?= e($error) ?></div>
<?php endif; ?>

<?php if ($viewStaff !== null): ?>
    <section class="panel" aria-labelledby="staff-profile-title">
        <div class="panel-header">
            <h2 class="panel-title" id="staff-profile-title">
                Staff Profile: <?= e($viewStaff['full_name']) ?> (<?= e($viewStaff['employee_code']) ?>)
            </h2>
            <a class="btn btn-secondary btn-sm" href="/admin/staff/index.php">Close Profile</a>
        </div>
        <div class="panel-body">
            <p class="form-help" style="margin-bottom: 14px;">
                Designation: <strong><?= e($viewStaff['designation']) ?></strong> &middot;
                Email: <strong><?= e($viewStaff['official_email'] ?? 'Not provided') ?></strong> &middot;
                Phone: <strong><?= e($viewStaff['official_phone'] ?? 'Not provided') ?></strong> &middot;
                Login Account: <strong><?= e($viewStaff['username'] ?? 'Not provisioned') ?></strong>
            </p>
            <h3 class="panel-title" style="margin-bottom: 10px;">Assignment History</h3>
            <?php if (count($viewAssignments) === 0): ?>
                <p class="form-help">No role or organisational assignments recorded yet.</p>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="data-table">
                        <thead><tr><th>Role</th><th>Scope</th><th>Court</th><th>Section</th><th>Table</th><th>Status</th></tr></thead>
                        <tbody>
                            <?php foreach ($viewAssignments as $a): ?>
                                <tr>
                                    <td><?= e($a['role_name']) ?></td>
                                    <td><span class="badge badge-navy"><?= e($a['assignment_scope']) ?></span></td>
                                    <td><?= e($a['court_name'] ?? 'District') ?></td>
                                    <td><?= e($a['section_name'] ?? '—') ?></td>
                                    <td><?= e($a['table_name'] ?? '—') ?></td>
                                    <td><span class="badge <?= $a['is_active'] ? 'badge-active' : 'badge-inactive' ?>"><?= $a['is_active'] ? 'Active' : 'Inactive' ?></span></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </section>
<?php endif; ?>

<section class="panel" aria-labelledby="staff-form-title">
    <div class="panel-header">
        <h2 class="panel-title" id="staff-form-title">
            <?= $editStaff !== null ? 'Edit Staff Profile' : 'Register Staff Member' ?>
        </h2>
        <?php if ($editStaff !== null): ?>
            <a class="btn btn-secondary btn-sm" href="/admin/staff/index.php">Cancel Edit</a>
        <?php endif; ?>
    </div>
    <div class="panel-body">
        <form method="post" action="/admin/staff/index.php" class="form-grid">
            <?= SessionManager::csrfField() ?>
            <input type="hidden" name="action" value="<?= $editStaff !== null ? 'update_staff' : 'create_staff' ?>">
            <?php if ($editStaff !== null): ?>
                <input type="hidden" name="staff_id" value="<?= e($editStaff['staff_id']) ?>">
            <?php endif; ?>

            <div class="form-field">
                <label class="form-label" for="employee_code">Employee Code <span class="form-required">*</span></label>
                <input class="form-input" type="text" id="employee_code" name="employee_code" maxlength="50" required
                       value="<?= e($editStaff['employee_code'] ?? '') ?>" placeholder="e.g. EMP-SLM-001">
            </div>

            <div class="form-field">
                <label class="form-label" for="full_name">Full Name <span class="form-required">*</span></label>
                <input class="form-input" type="text" id="full_name" name="full_name" maxlength="150" required
                       value="<?= e($editStaff['full_name'] ?? '') ?>">
            </div>

            <div class="form-field">
                <label class="form-label" for="designation">Designation <span class="form-required">*</span></label>
                <input class="form-input" type="text" id="designation" name="designation" maxlength="120" required
                       value="<?= e($editStaff['designation'] ?? '') ?>" placeholder="e.g. Sheristadar / Bench Clerk">
            </div>

            <div class="form-field">
                <label class="form-label" for="official_email">Official Email</label>
                <input class="form-input" type="email" id="official_email" name="official_email" maxlength="180"
                       value="<?= e($editStaff['official_email'] ?? '') ?>">
            </div>

            <div class="form-field">
                <label class="form-label" for="official_phone">Official Phone</label>
                <input class="form-input" type="text" id="official_phone" name="official_phone" maxlength="30"
                       value="<?= e($editStaff['official_phone'] ?? '') ?>">
            </div>

            <div class="form-field-full">
                <button type="submit" class="btn btn-primary">
                    <?= $editStaff !== null ? 'Save Staff Profile' : 'Register Staff Member' ?>
                </button>
            </div>
        </form>
    </div>
</section>

<section class="panel" aria-labelledby="staff-list-title">
    <div class="panel-header">
        <h2 class="panel-title" id="staff-list-title">Staff Directory (<?= e(count($staffList)) ?>)</h2>
    </div>
    <div class="panel-body">
        <form method="get" action="/admin/staff/index.php" class="filter-bar">
            <div class="form-field">
                <label class="form-label" for="search">Search</label>
                <input class="form-input" type="text" id="search" name="search" value="<?= e($search) ?>" placeholder="Employee code, name, designation, or username...">
            </div>
            <div class="form-field">
                <label class="form-label" for="status">Status</label>
                <select class="form-select" id="status" name="status">
                    <option value="">All</option>
                    <option value="active" <?= $statusFilter === 'active' ? 'selected' : '' ?>>Active</option>
                    <option value="inactive" <?= $statusFilter === 'inactive' ? 'selected' : '' ?>>Inactive</option>
                </select>
            </div>
            <div class="table-actions">
                <button type="submit" class="btn btn-primary">Filter</button>
                <a class="btn btn-secondary" href="/admin/staff/index.php">Reset</a>
            </div>
        </form>

        <?php if (count($staffList) === 0): ?>
            <div class="empty-state">
                <p class="empty-state-title">No staff members found</p>
                <p>Register judicial staff members above to prepare user accounts and assignments.</p>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Employee Code</th>
                            <th>Full Name</th>
                            <th>Designation</th>
                            <th>User Account</th>
                            <th>Active Assignments</th>
                            <th>Status</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($staffList as $st): ?>
                            <tr>
                                <td class="mono"><?= e($st['employee_code']) ?></td>
                                <td><strong><?= e($st['full_name']) ?></strong></td>
                                <td><?= e($st['designation']) ?></td>
                                <td>
                                    <?php if (!empty($st['username'])): ?>
                                        <span class="mono"><?= e($st['username']) ?></span>
                                        <span class="badge <?= $st['account_status'] === 'ACTIVE' ? 'badge-active' : 'badge-inactive' ?>"><?= e($st['account_status']) ?></span>
                                    <?php else: ?>
                                        <span class="form-help">No account</span>
                                    <?php endif; ?>
                                </td>
                                <td><?= e($st['active_assignments']) ?></td>
                                <td>
                                    <span class="badge <?= $st['is_active'] ? 'badge-active' : 'badge-inactive' ?>">
                                        <?= $st['is_active'] ? 'Active' : 'Inactive' ?>
                                    </span>
                                </td>
                                <td>
                                    <div class="table-actions">
                                        <a class="btn btn-secondary btn-sm" href="/admin/staff/index.php?view=<?= e($st['staff_id']) ?>">Profile</a>
                                        <a class="btn btn-secondary btn-sm" href="/admin/staff/index.php?edit=<?= e($st['staff_id']) ?>">Edit</a>
                                        <form method="post" action="/admin/staff/index.php"
                                              data-confirm="<?= e($st['is_active'] ? 'Deactivate staff profile for ' . $st['full_name'] . '? Any linked login account will lose access immediately.' : 'Activate staff profile for ' . $st['full_name'] . '?') ?>">
                                            <?= SessionManager::csrfField() ?>
                                            <input type="hidden" name="action" value="toggle_staff_status">
                                            <input type="hidden" name="staff_id" value="<?= e($st['staff_id']) ?>">
                                            <input type="hidden" name="target_status" value="<?= $st['is_active'] ? '0' : '1' ?>">
                                            <button type="submit" class="btn btn-sm <?= $st['is_active'] ? 'btn-danger-outline' : 'btn-primary' ?>">
                                                <?= $st['is_active'] ? 'Deactivate' : 'Activate' ?>
                                            </button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</section>
<?php
AdminLayout::end();

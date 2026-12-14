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
require_once dirname(__DIR__, 2) . '/includes/layout/AdminLayout.php';

jt_send_security_headers();
$pdo = jt_db();
$authUser = AccessControl::requireSuperAdmin($pdo);

$commonFiling = OrganisationService::getCommonFilingSection($pdo);
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $commonFiling !== null) {
    AccessControl::verifyCsrfOrAbort();
    $action = (string) ($_POST['action'] ?? '');

    try {
        if ($action === 'create_cf_table') {
            OrganisationService::createTable($pdo, [
                'court_id'   => null,
                'section_id' => $commonFiling['section_id'],
                'table_code' => $_POST['table_code'] ?? '',
                'table_name' => $_POST['table_name'] ?? '',
            ], (int) $authUser['user_id'], jt_client_ip());
            SessionManager::setFlash('success', 'Common Filing physical work table added.');
            jt_redirect('/admin/common-filing/index.php');
        } elseif ($action === 'toggle_cf_table') {
            $tableId = Validator::validatePositiveInt($_POST['table_id'] ?? null, 'Table ID');
            $targetActive = ($_POST['target_status'] ?? '') === '1';
            OrganisationService::setTableActive($pdo, $tableId, $targetActive, (int) $authUser['user_id'], jt_client_ip());
            SessionManager::setFlash('success', $targetActive ? 'Work table activated.' : 'Work table deactivated.');
            jt_redirect('/admin/common-filing/index.php');
        } elseif ($action === 'assign_cf_staff') {
            $cfRoleId = $pdo->query("SELECT role_id FROM roles WHERE role_code = 'COMMON_FILING_STAFF' LIMIT 1")->fetchColumn();
            if ($cfRoleId === false) {
                throw new RuntimeException('COMMON_FILING_STAFF role definition not found.');
            }
            UserAdminService::assignRole($pdo, [
                'user_id'    => $_POST['user_id'] ?? null,
                'role_id'    => (int) $cfRoleId,
                'table_id'   => $_POST['table_id'] ?? null,
                'is_primary' => isset($_POST['is_primary']) ? '1' : '0',
            ], (int) $authUser['user_id'], jt_client_ip());
            SessionManager::setFlash('success', 'User assigned to Common Filing Section.');
            jt_redirect('/admin/common-filing/index.php');
        } elseif ($action === 'revoke_cf_assignment') {
            $assignmentId = Validator::validatePositiveInt($_POST['assignment_id'] ?? null, 'Assignment ID');
            UserAdminService::deactivateAssignment($pdo, $assignmentId, (int) $authUser['user_id'], jt_client_ip());
            SessionManager::setFlash('success', 'Common Filing assignment revoked.');
            jt_redirect('/admin/common-filing/index.php');
        }
    } catch (Throwable $e) {
        $error = $e instanceof InvalidArgumentException || $e instanceof RuntimeException
            ? $e->getMessage()
            : 'Unable to complete Common Filing administration operation.';
    }
}

$cfTables = $commonFiling !== null
    ? OrganisationService::listTables($pdo, null, (int) $commonFiling['section_id'])
    : [];
$cfStaff = $commonFiling !== null
    ? OrganisationService::listAssignedEmployeesForSectionOrTable($pdo, (int) $commonFiling['section_id'])
    : [];
$allUsers = UserAdminService::listUsers($pdo, '', 'ACTIVE');

AdminLayout::begin('Common Filing Section', 'common_filing', $authUser, [
    ['label' => 'Organisation Management', 'href' => null],
    ['label' => 'Common Filing Section', 'href' => null],
]);
?>
<div class="page-header">
    <div>
        <h1 class="page-title">Common Filing Section Administration</h1>
        <p class="page-subtitle">
            Single district-level filing intake section serving all 33 courts (never duplicated per court).
        </p>
    </div>
</div>

<?php if ($error !== ''): ?>
    <div class="alert alert-error" role="alert"><?= e($error) ?></div>
<?php endif; ?>

<?php if ($commonFiling === null): ?>
    <div class="alert alert-error">
        The district-level Common Filing Section was not found. Run reference seed <code>001_seed_reference_data.sql</code>.
    </div>
<?php else: ?>
    <section class="panel" aria-labelledby="cf-overview-title">
        <div class="panel-header">
            <h2 class="panel-title" id="cf-overview-title"><?= e($commonFiling['section_name']) ?></h2>
            <span class="badge badge-gold">DISTRICT-LEVEL &middot; <?= e($commonFiling['section_code']) ?></span>
        </div>
        <div class="panel-body">
            <p class="form-help">
                Type: <strong><?= e($commonFiling['type_name']) ?></strong> &middot;
                Scope Level: <strong><?= e($commonFiling['scope_level']) ?></strong> &middot;
                Status: <span class="badge <?= $commonFiling['is_active'] ? 'badge-active' : 'badge-inactive' ?>"><?= $commonFiling['is_active'] ? 'Active' : 'Inactive' ?></span>
            </p>
            <p style="margin-top: 8px;"><?= e($commonFiling['description']) ?></p>
        </div>
    </section>

    <div class="two-col-panels">
        <section class="panel" aria-labelledby="cf-tables-title">
            <div class="panel-header">
                <h2 class="panel-title" id="cf-tables-title">Common Filing Work Tables (<?= e(count($cfTables)) ?>)</h2>
            </div>
            <div class="panel-body">
                <form method="post" action="/admin/common-filing/index.php" class="form-grid" style="margin-bottom: 18px;">
                    <?= SessionManager::csrfField() ?>
                    <input type="hidden" name="action" value="create_cf_table">

                    <div class="form-field">
                        <label class="form-label" for="cf_table_code">Table Code <span class="form-required">*</span></label>
                        <input class="form-input" type="text" id="cf_table_code" name="table_code" maxlength="50" required placeholder="e.g. CF-DESK-01">
                    </div>

                    <div class="form-field">
                        <label class="form-label" for="cf_table_name">Table Name <span class="form-required">*</span></label>
                        <input class="form-input" type="text" id="cf_table_name" name="table_name" maxlength="120" required placeholder="e.g. Filing Counter 01">
                    </div>

                    <div class="form-field-full">
                        <button type="submit" class="btn btn-primary btn-sm">Add Common Filing Work Table</button>
                    </div>
                </form>

                <?php if (count($cfTables) === 0): ?>
                    <p class="form-help">No physical work tables configured under Common Filing Section yet.</p>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="data-table">
                            <thead><tr><th>Code</th><th>Table Name</th><th>Status</th><th>Action</th></tr></thead>
                            <tbody>
                                <?php foreach ($cfTables as $tbl): ?>
                                    <tr>
                                        <td class="mono"><?= e($tbl['table_code']) ?></td>
                                        <td><strong><?= e($tbl['table_name']) ?></strong></td>
                                        <td><span class="badge <?= $tbl['is_active'] ? 'badge-active' : 'badge-inactive' ?>"><?= $tbl['is_active'] ? 'Active' : 'Inactive' ?></span></td>
                                        <td>
                                            <form method="post" action="/admin/common-filing/index.php"
                                                  data-confirm="<?= e($tbl['is_active'] ? 'Deactivate ' . $tbl['table_name'] . '?' : 'Activate ' . $tbl['table_name'] . '?') ?>">
                                                <?= SessionManager::csrfField() ?>
                                                <input type="hidden" name="action" value="toggle_cf_table">
                                                <input type="hidden" name="table_id" value="<?= e($tbl['table_id']) ?>">
                                                <input type="hidden" name="target_status" value="<?= $tbl['is_active'] ? '0' : '1' ?>">
                                                <button type="submit" class="btn btn-sm <?= $tbl['is_active'] ? 'btn-danger-outline' : 'btn-primary' ?>">
                                                    <?= $tbl['is_active'] ? 'Deactivate' : 'Activate' ?>
                                                </button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </section>

        <section class="panel" aria-labelledby="cf-staff-title">
            <div class="panel-header">
                <h2 class="panel-title" id="cf-staff-title">Assign Common Filing Staff</h2>
            </div>
            <div class="panel-body">
                <form method="post" action="/admin/common-filing/index.php" class="form-grid">
                    <?= SessionManager::csrfField() ?>
                    <input type="hidden" name="action" value="assign_cf_staff">

                    <div class="form-field">
                        <label class="form-label" for="cf_user_id">Active User Account <span class="form-required">*</span></label>
                        <select class="form-select" id="cf_user_id" name="user_id" required>
                            <option value="">Select User</option>
                            <?php foreach ($allUsers as $u): ?>
                                <option value="<?= e($u['user_id']) ?>">
                                    <?= e($u['full_name']) ?> (<?= e($u['username']) ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="form-field">
                        <label class="form-label" for="cf_assign_table">Optional Work Table</label>
                        <select class="form-select" id="cf_assign_table" name="table_id">
                            <option value="">Section-Wide Common Filing</option>
                            <?php foreach ($cfTables as $tbl): ?>
                                <?php if ($tbl['is_active']): ?>
                                    <option value="<?= e($tbl['table_id']) ?>"><?= e($tbl['table_name']) ?> (<?= e($tbl['table_code']) ?>)</option>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="form-field-full">
                        <label><input type="checkbox" name="is_primary" value="1"> Mark as primary assignment</label>
                    </div>

                    <div class="form-field-full">
                        <button type="submit" class="btn btn-primary btn-sm">Assign to Common Filing</button>
                    </div>
                </form>
            </div>
        </section>
    </div>

    <section class="panel" aria-labelledby="cf-active-staff-title">
        <div class="panel-header">
            <h2 class="panel-title" id="cf-active-staff-title">Authorised Common Filing Personnel (<?= e(count($cfStaff)) ?>)</h2>
        </div>
        <div class="panel-body">
            <?php if (count($cfStaff) === 0): ?>
                <div class="empty-state">
                    <p class="empty-state-title">No staff assigned to Common Filing Section</p>
                    <p>Use the assignment panel above to grant Common Filing Staff access.</p>
                </div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>Employee</th>
                                <th>Username</th>
                                <th>Role</th>
                                <th>Work Table</th>
                                <th>Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($cfStaff as $st): ?>
                                <tr>
                                    <td>
                                        <strong><?= e($st['full_name']) ?></strong>
                                        <div class="form-help mono"><?= e($st['employee_code']) ?> &middot; <?= e($st['designation']) ?></div>
                                    </td>
                                    <td class="mono"><?= e($st['username']) ?></td>
                                    <td><span class="badge badge-navy"><?= e($st['role_name']) ?></span></td>
                                    <td><?= e($st['table_name'] ?? 'Section-Wide') ?></td>
                                    <td>
                                        <form method="post" action="/admin/common-filing/index.php"
                                              data-confirm="<?= e('Revoke Common Filing assignment for ' . $st['username'] . '?') ?>">
                                            <?= SessionManager::csrfField() ?>
                                            <input type="hidden" name="action" value="revoke_cf_assignment">
                                            <input type="hidden" name="assignment_id" value="<?= e($st['assignment_id']) ?>">
                                            <button type="submit" class="btn btn-danger-outline btn-sm">Revoke</button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </section>
<?php endif; ?>
<?php
AdminLayout::end();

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

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    AccessControl::verifyCsrfOrAbort();
    $action = (string) ($_POST['action'] ?? '');

    try {
        if ($action === 'assign_role') {
            UserAdminService::assignRole($pdo, $_POST, (int) $authUser['user_id'], jt_client_ip());
            SessionManager::setFlash('success', 'Access assignment granted and audited successfully.');
            jt_redirect('/admin/roles/assignments.php');
        } elseif ($action === 'revoke_assignment') {
            $assignmentId = Validator::validatePositiveInt($_POST['assignment_id'] ?? null, 'Assignment ID');
            UserAdminService::deactivateAssignment($pdo, $assignmentId, (int) $authUser['user_id'], jt_client_ip());
            SessionManager::setFlash('success', 'Access assignment revoked.');
            jt_redirect('/admin/roles/assignments.php');
        }
    } catch (Throwable $e) {
        $error = $e instanceof InvalidArgumentException || $e instanceof RuntimeException
            ? $e->getMessage()
            : 'Unable to update role assignment.';
    }
}

$filterUserId = Validator::validateOptionalPositiveInt($_GET['user_id'] ?? null, 'User');
$filterCourtId = Validator::validateOptionalPositiveInt($_GET['court_id'] ?? null, 'Court');

$users = UserAdminService::listUsers($pdo);
$roles = UserAdminService::listRolesWithPermissions($pdo);
$courts = OrganisationService::listCourts($pdo, '', 'active');
$sections = OrganisationService::listSections($pdo, null, '', 'active', false);
$tables = OrganisationService::listTables($pdo, null, null, '', 'active');
$assignments = UserAdminService::listAssignments($pdo, $filterUserId, $filterCourtId, true);

AdminLayout::begin('Access Assignments', 'assignments', $authUser, [
    ['label' => 'User Management', 'href' => null],
    ['label' => 'Access Assignments', 'href' => null],
]);
?>
<div class="page-header">
    <div>
        <h1 class="page-title">Role &amp; Access Assignments</h1>
        <p class="page-subtitle">
            Bind user accounts to hierarchical organisational scopes (District, Court, Section, Physical Work Table, or Common Filing).
        </p>
    </div>
    <a class="btn btn-secondary btn-sm" href="/admin/roles/index.php">View Permission Matrix</a>
</div>

<?php if ($error !== ''): ?>
    <div class="alert alert-error" role="alert"><?= e($error) ?></div>
<?php endif; ?>

<section class="panel" aria-labelledby="assign-form-title">
    <div class="panel-header">
        <h2 class="panel-title" id="assign-form-title">Assign Organisational Access</h2>
    </div>
    <div class="panel-body">
        <form method="post" action="/admin/roles/assignments.php" class="form-grid" data-dependent-hierarchy>
            <?= SessionManager::csrfField() ?>
            <input type="hidden" name="action" value="assign_role">

            <div class="form-field">
                <label class="form-label" for="user_id">User Account <span class="form-required">*</span></label>
                <select class="form-select" id="user_id" name="user_id" required>
                    <option value="">Select User Account</option>
                    <?php foreach ($users as $u): ?>
                        <option value="<?= e($u['user_id']) ?>">
                            <?= e($u['full_name']) ?> (<?= e($u['username']) ?> &mdash; <?= e($u['account_status']) ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-field">
                <label class="form-label" for="role_id">Role <span class="form-required">*</span></label>
                <select class="form-select" id="role_id" name="role_id" data-role-select required>
                    <option value="">Select Role</option>
                    <?php foreach ($roles as $r): ?>
                        <option value="<?= e($r['role_id']) ?>" data-scope-type="<?= e($r['scope_type']) ?>">
                            <?= e($r['role_name']) ?> (<?= e($r['scope_type']) ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-field" data-scope-wrap="court" hidden>
                <label class="form-label" for="court_id">Court</label>
                <select class="form-select" id="court_id" name="court_id" data-court-select>
                    <option value="">Select Court</option>
                    <?php foreach ($courts as $c): ?>
                        <option value="<?= e($c['court_id']) ?>"><?= e($c['court_name']) ?> (<?= e($c['court_code']) ?>)</option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-field" data-scope-wrap="section" hidden>
                <label class="form-label" for="section_id">Section</label>
                <select class="form-select" id="section_id" name="section_id" data-section-select>
                    <option value="">Select Section</option>
                    <?php foreach ($sections as $sec): ?>
                        <option value="<?= e($sec['section_id']) ?>" data-court-id="<?= e($sec['court_id'] ?? '') ?>">
                            <?= e($sec['section_name']) ?> (<?= e($sec['section_code']) ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-field" data-scope-wrap="table" hidden>
                <label class="form-label" for="table_id">Physical Work Table</label>
                <select class="form-select" id="table_id" name="table_id" data-table-select>
                    <option value="">Select Physical Work Table</option>
                    <?php foreach ($tables as $tbl): ?>
                        <option value="<?= e($tbl['table_id']) ?>" data-section-id="<?= e($tbl['section_id']) ?>">
                            <?= e($tbl['table_name']) ?> (<?= e($tbl['table_code']) ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-field-full" data-scope-wrap="common-filing-note" hidden>
                <div class="alert alert-warning" style="margin-bottom: 0;">
                    Assigns district-level Common Filing Section access without granting Super Admin permissions.
                </div>
            </div>

            <div class="form-field-full">
                <label>
                    <input type="checkbox" name="is_primary" value="1">
                    Mark as primary assignment
                </label>
            </div>

            <div class="form-field-full">
                <button type="submit" class="btn btn-primary">Grant Access Assignment</button>
            </div>
        </form>
    </div>
</section>

<section class="panel" aria-labelledby="assignments-list-title">
    <div class="panel-header">
        <h2 class="panel-title" id="assignments-list-title">Assignment Records (<?= e(count($assignments)) ?>)</h2>
    </div>
    <div class="panel-body">
        <form method="get" action="/admin/roles/assignments.php" class="filter-bar">
            <div class="form-field">
                <label class="form-label" for="filter_user">User</label>
                <select class="form-select" id="filter_user" name="user_id">
                    <option value="">All Users</option>
                    <?php foreach ($users as $u): ?>
                        <option value="<?= e($u['user_id']) ?>" <?= $filterUserId === (int) $u['user_id'] ? 'selected' : '' ?>>
                            <?= e($u['full_name']) ?> (<?= e($u['username']) ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-field">
                <label class="form-label" for="filter_court">Court</label>
                <select class="form-select" id="filter_court" name="court_id">
                    <option value="">All Courts</option>
                    <?php foreach ($courts as $c): ?>
                        <option value="<?= e($c['court_id']) ?>" <?= $filterCourtId === (int) $c['court_id'] ? 'selected' : '' ?>>
                            <?= e($c['court_name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="table-actions">
                <button type="submit" class="btn btn-primary">Filter</button>
                <a class="btn btn-secondary" href="/admin/roles/assignments.php">Reset</a>
            </div>
        </form>

        <div class="table-responsive">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>User</th>
                        <th>Role</th>
                        <th>Scope</th>
                        <th>Court</th>
                        <th>Section</th>
                        <th>Work Table</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($assignments as $a): ?>
                        <tr>
                            <td>
                                <strong><?= e($a['full_name']) ?></strong>
                                <div class="form-help mono"><?= e($a['username']) ?></div>
                            </td>
                            <td><?= e($a['role_name']) ?></td>
                            <td><span class="badge badge-navy"><?= e($a['assignment_scope']) ?></span></td>
                            <td><?= e($a['court_name'] ?? 'District / Common Filing') ?></td>
                            <td><?= e($a['section_name'] ?? '—') ?></td>
                            <td><?= e($a['table_name'] ?? '—') ?></td>
                            <td>
                                <span class="badge <?= $a['is_active'] ? 'badge-active' : 'badge-inactive' ?>">
                                    <?= $a['is_active'] ? 'Active' : 'Revoked' ?>
                                </span>
                            </td>
                            <td>
                                <?php if ($a['is_active']): ?>
                                    <form method="post" action="/admin/roles/assignments.php"
                                          data-confirm="<?= e('Revoke ' . $a['role_name'] . ' assignment from ' . $a['username'] . '?') ?>">
                                        <?= SessionManager::csrfField() ?>
                                        <input type="hidden" name="action" value="revoke_assignment">
                                        <input type="hidden" name="assignment_id" value="<?= e($a['assignment_id']) ?>">
                                        <button type="submit" class="btn btn-danger-outline btn-sm">Revoke</button>
                                    </form>
                                <?php else: ?>
                                    <span class="form-help">Inactive</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</section>
<?php
AdminLayout::end();

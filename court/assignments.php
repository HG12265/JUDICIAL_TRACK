<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/includes/auth/SessionManager.php';
require_once dirname(__DIR__) . '/includes/validation/Validator.php';
require_once dirname(__DIR__) . '/includes/services/AuditService.php';
require_once dirname(__DIR__) . '/includes/auth/AuthService.php';
require_once dirname(__DIR__) . '/includes/middleware/AccessControl.php';
require_once dirname(__DIR__) . '/includes/services/OrganisationService.php';
require_once dirname(__DIR__) . '/includes/services/UserAdminService.php';
require_once dirname(__DIR__) . '/includes/services/WorkspaceScopeService.php';
require_once dirname(__DIR__) . '/includes/workspace/WorkspaceNav.php';
require_once dirname(__DIR__) . '/includes/layout/WorkspaceLayout.php';

jt_send_security_headers();
$pdo = jt_db();
$authUser = AccessControl::requireActiveWorkspace($pdo, 'COURT_ADMIN', 'COURT');
AccessControl::requirePermission($pdo, $authUser, 'USER_MANAGE_ACCOUNTS');

$active = $authUser['active_assignment'];
$courtId = (int) $active['court_id'];

$error = '';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    AccessControl::verifyCsrfOrAbort();
    $action = (string) ($_POST['action'] ?? '');

    try {
        if ($action === 'assign_court_role') {
            WorkspaceScopeService::courtAdminAssignRole($pdo, $courtId, $_POST, (int) $authUser['user_id'], jt_client_ip());
            SessionManager::setFlash('success', 'Court assignment granted successfully.');
            jt_redirect('/court/assignments.php');
        } elseif ($action === 'revoke_court_assignment') {
            $assignmentId = Validator::validatePositiveInt($_POST['assignment_id'] ?? null, 'Assignment ID');
            WorkspaceScopeService::courtAdminRevokeAssignment($pdo, $courtId, $assignmentId, (int) $authUser['user_id'], jt_client_ip());
            SessionManager::setFlash('success', 'Court assignment revoked.');
            jt_redirect('/court/assignments.php');
        }
    } catch (Throwable $e) {
        $error = $e instanceof InvalidArgumentException || $e instanceof RuntimeException
            ? $e->getMessage()
            : 'Unable to complete court assignment operation.';
    }
}

$eligibleUsers = WorkspaceScopeService::listCourtEligibleUsers($pdo, $courtId);
$courtRoles = WorkspaceScopeService::listCourtAssignableRoles($pdo);
$courtSections = OrganisationService::listSections($pdo, $courtId, '', 'active', true);
$courtTables = OrganisationService::listTables($pdo, $courtId, null, '', 'active');
$assignments = WorkspaceScopeService::listCourtAssignments($pdo, $courtId);

WorkspaceLayout::begin('Court Access Assignments', 'assignments', $authUser, WorkspaceNav::courtNav($authUser), [
    ['label' => 'Access Assignments', 'href' => null],
]);
?>
<div class="page-header">
    <div>
        <h1 class="page-title">Access Assignments &mdash; <?= e($active['court_name']) ?></h1>
        <p class="page-subtitle">
            Manage section and physical work table assignments strictly within your assigned court.
        </p>
    </div>
</div>

<?php if ($error !== ''): ?>
    <div class="alert alert-error" role="alert"><?= e($error) ?></div>
<?php endif; ?>

<section class="panel" aria-labelledby="court-assign-form-title">
    <div class="panel-header">
        <h2 class="panel-title" id="court-assign-form-title">Grant Court-Scoped Assignment</h2>
    </div>
    <div class="panel-body">
        <form method="post" action="/court/assignments.php" class="form-grid" data-dependent-hierarchy>
            <?= SessionManager::csrfField() ?>
            <input type="hidden" name="action" value="assign_court_role">

            <div class="form-field">
                <label class="form-label" for="user_id">Staff Account <span class="form-required">*</span></label>
                <select class="form-select" id="user_id" name="user_id" required>
                    <option value="">Select Staff Account</option>
                    <?php foreach ($eligibleUsers as $u): ?>
                        <option value="<?= e($u['user_id']) ?>">
                            <?= e($u['full_name']) ?> (<?= e($u['username']) ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-field">
                <label class="form-label" for="role_id">Court Role <span class="form-required">*</span></label>
                <select class="form-select" id="role_id" name="role_id" data-role-select required>
                    <option value="">Select Role</option>
                    <?php foreach ($courtRoles as $r): ?>
                        <option value="<?= e($r['role_id']) ?>" data-scope-type="<?= e($r['scope_type']) ?>">
                            <?= e($r['role_name']) ?> (<?= e($r['scope_type']) ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <input type="hidden" name="court_id" value="<?= e($courtId) ?>" data-court-select>

            <div class="form-field" data-scope-wrap="section" hidden>
                <label class="form-label" for="section_id">Court Section</label>
                <select class="form-select" id="section_id" name="section_id" data-section-select>
                    <option value="">Select Section</option>
                    <?php foreach ($courtSections as $sec): ?>
                        <option value="<?= e($sec['section_id']) ?>" data-court-id="<?= e($courtId) ?>">
                            <?= e($sec['section_name']) ?> (<?= e($sec['section_code']) ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-field" data-scope-wrap="table" hidden>
                <label class="form-label" for="table_id">Physical Work Table</label>
                <select class="form-select" id="table_id" name="table_id" data-table-select>
                    <option value="">Select Work Table</option>
                    <?php foreach ($courtTables as $tbl): ?>
                        <option value="<?= e($tbl['table_id']) ?>" data-section-id="<?= e($tbl['section_id']) ?>">
                            <?= e($tbl['table_name']) ?> (<?= e($tbl['table_code']) ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-field-full">
                <label><input type="checkbox" name="is_primary" value="1"> Mark as primary assignment</label>
            </div>

            <div class="form-field-full">
                <button type="submit" class="btn btn-primary">Assign Role in Court</button>
            </div>
        </form>
    </div>
</section>

<section class="panel" aria-labelledby="court-assign-list-title">
    <div class="panel-header">
        <h2 class="panel-title" id="court-assign-list-title">Court Assignments (<?= e(count($assignments)) ?>)</h2>
    </div>
    <div class="panel-body">
        <?php if (count($assignments) === 0): ?>
            <div class="empty-state">
                <p class="empty-state-title">No assignments recorded for this court</p>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Staff Member</th>
                            <th>Role</th>
                            <th>Scope</th>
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
                                <td><?= e($a['section_name'] ?? '—') ?></td>
                                <td><?= e($a['table_name'] ?? '—') ?></td>
                                <td>
                                    <span class="badge <?= $a['is_active'] ? 'badge-active' : 'badge-inactive' ?>">
                                        <?= $a['is_active'] ? 'Active' : 'Revoked' ?>
                                    </span>
                                </td>
                                <td>
                                    <?php if ($a['is_active'] && (int) $a['assignment_id'] !== (int) $active['assignment_id']): ?>
                                        <form method="post" action="/court/assignments.php"
                                              data-confirm="<?= e('Revoke ' . $a['role_name'] . ' assignment from ' . $a['username'] . '?') ?>">
                                            <?= SessionManager::csrfField() ?>
                                            <input type="hidden" name="action" value="revoke_court_assignment">
                                            <input type="hidden" name="assignment_id" value="<?= e($a['assignment_id']) ?>">
                                            <button type="submit" class="btn btn-danger-outline btn-sm">Revoke</button>
                                        </form>
                                    <?php elseif ((int) $a['assignment_id'] === (int) $active['assignment_id']): ?>
                                        <span class="form-help">Current session</span>
                                    <?php else: ?>
                                        <span class="form-help">Inactive</span>
                                    <?php endif; ?>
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
WorkspaceLayout::end();

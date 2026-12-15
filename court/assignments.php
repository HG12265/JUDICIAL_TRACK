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
$changeUserId = Validator::validateOptionalPositiveInt($_GET['change_user'] ?? null, 'User') ?? 0;

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    AccessControl::verifyCsrfOrAbort();
    $action = (string) ($_POST['action'] ?? '');

    try {
        if ($action === 'assign_court_role') {
            WorkspaceScopeService::courtAdminAssignRole($pdo, $courtId, $_POST, (int) $authUser['user_id'], jt_client_ip());
            SessionManager::setFlash('success', 'Court assignment granted successfully.');
            jt_redirect('/court/assignments.php');
        } elseif ($action === 'replace_court_assignment') {
            $targetUserId = Validator::validatePositiveInt($_POST['user_id'] ?? null, 'User Account');
            $changeUserId = $targetUserId;
            WorkspaceScopeService::courtAdminReplaceAssignment($pdo, $courtId, $targetUserId, $_POST, (int) $authUser['user_id'], jt_client_ip());
            SessionManager::setFlash('success', 'Court role and assignment replaced atomically.');
            jt_redirect('/court/assignments.php');
        } elseif ($action === 'revoke_court_assignment') {
            $assignmentId = Validator::validatePositiveInt($_POST['assignment_id'] ?? null, 'Assignment ID');
            WorkspaceScopeService::courtAdminRevokeAssignment($pdo, $courtId, $assignmentId, (int) $authUser['user_id'], jt_client_ip());
            SessionManager::setFlash('success', 'Court assignment revoked and archived to history.');
            jt_redirect('/court/assignments.php');
        }
    } catch (Throwable $e) {
        $error = $e instanceof InvalidArgumentException || $e instanceof RuntimeException
            ? $e->getMessage()
            : 'Unable to complete court assignment operation.';
    }
}

$eligibleUsers = WorkspaceScopeService::listCourtEligibleUsers($pdo, $courtId);
$courtAssignedUsers = WorkspaceScopeService::listCourtAssignedUsers($pdo, $courtId);
$courtRoles = WorkspaceScopeService::listCourtAssignableRoles($pdo);
$courtSections = OrganisationService::listSections($pdo, $courtId, '', 'active', true);
$courtTables = OrganisationService::listTables($pdo, $courtId, null, '', 'active');
$assignments = WorkspaceScopeService::listCourtAssignments($pdo, $courtId);

$changeTarget = null;
if ($changeUserId > 0) {
    foreach ($courtAssignedUsers as $cu) {
        if ((int) $cu['user_id'] === $changeUserId && (int) $cu['user_id'] !== (int) $authUser['user_id']) {
            $changeTarget = $cu;
            break;
        }
    }
}

WorkspaceLayout::begin('Court Access Assignments', 'assignments', $authUser, WorkspaceNav::courtNav($authUser), [
    ['label' => 'Access Assignments', 'href' => null],
]);
?>
<div class="page-header">
    <div>
        <h1 class="page-title">Access Assignments &mdash; <?= e($active['court_name']) ?></h1>
        <p class="page-subtitle">
            Manage single-role court, section, and physical work table assignments strictly within your assigned court.
        </p>
    </div>
</div>

<?php if ($error !== ''): ?>
    <div class="alert alert-error" role="alert"><?= e($error) ?></div>
<?php endif; ?>

<?php if ($changeTarget !== null): ?>
    <section class="panel" aria-labelledby="court-change-title">
        <div class="panel-header">
            <h2 class="panel-title" id="court-change-title">
                Change Court Role: <?= e($changeTarget['full_name']) ?> (<?= e($changeTarget['username']) ?>)
            </h2>
            <a class="btn btn-secondary btn-sm" href="/court/assignments.php">Cancel Change</a>
        </div>
        <div class="panel-body">
            <p class="form-help" style="margin-bottom: 14px;">
                Current Assignment: <strong><?= e($changeTarget['role_name']) ?></strong>
                <?php if (!empty($changeTarget['section_name'])): ?> &rarr; <?= e($changeTarget['section_name']) ?><?php endif; ?>
                <?php if (!empty($changeTarget['table_name'])): ?> &rarr; <?= e($changeTarget['table_name']) ?><?php endif; ?>
            </p>
            <form method="post" action="/court/assignments.php?change_user=<?= e($changeTarget['user_id']) ?>" class="form-grid" data-dependent-hierarchy
                  data-confirm="<?= e('Replace active court role for ' . $changeTarget['username'] . '?') ?>">
                <?= SessionManager::csrfField() ?>
                <input type="hidden" name="action" value="replace_court_assignment">
                <input type="hidden" name="user_id" value="<?= e($changeTarget['user_id']) ?>">
                <input type="hidden" name="court_id" value="<?= e($courtId) ?>" data-court-select>

                <div class="form-field">
                    <label class="form-label" for="replace_role_id">New Court Role <span class="form-required">*</span></label>
                    <select class="form-select" id="replace_role_id" name="role_id" data-role-select required>
                        <option value="">Select New Role</option>
                        <?php foreach ($courtRoles as $r): ?>
                            <option value="<?= e($r['role_id']) ?>" data-scope-type="<?= e($r['scope_type']) ?>">
                                <?= e($r['role_name']) ?> (<?= e($r['scope_type']) ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-field" data-scope-wrap="section" hidden>
                    <label class="form-label" for="replace_section_id">New Court Section</label>
                    <select class="form-select" id="replace_section_id" name="section_id" data-section-select>
                        <option value="">Select Section</option>
                        <?php foreach ($courtSections as $sec): ?>
                            <option value="<?= e($sec['section_id']) ?>" data-court-id="<?= e($courtId) ?>">
                                <?= e($sec['section_name']) ?> (<?= e($sec['section_code']) ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-field" data-scope-wrap="table" hidden>
                    <label class="form-label" for="replace_table_id">New Physical Work Table</label>
                    <select class="form-select" id="replace_table_id" name="table_id" data-table-select>
                        <option value="">Select Work Table</option>
                        <?php foreach ($courtTables as $tbl): ?>
                            <option value="<?= e($tbl['table_id']) ?>" data-section-id="<?= e($tbl['section_id']) ?>">
                                <?= e($tbl['table_name']) ?> (<?= e($tbl['table_code']) ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-field-full">
                    <button type="submit" class="btn btn-gold">Confirm Court Role Change</button>
                </div>
            </form>
        </div>
    </section>
<?php endif; ?>

<section class="panel" aria-labelledby="court-assign-form-title">
    <div class="panel-header">
        <h2 class="panel-title" id="court-assign-form-title">Grant Court-Scoped Assignment</h2>
    </div>
    <div class="panel-body">
        <?php if (count($eligibleUsers) === 0): ?>
            <div class="alert alert-warning" style="margin-bottom: 0;">
                No unassigned active staff accounts are currently available. Users who already hold an active role cannot receive a second assignment; use <strong>Change Role</strong> in the table below instead.
            </div>
        <?php else: ?>
            <form method="post" action="/court/assignments.php" class="form-grid" data-dependent-hierarchy>
                <?= SessionManager::csrfField() ?>
                <input type="hidden" name="action" value="assign_court_role">

                <div class="form-field">
                    <label class="form-label" for="user_id">Unassigned Staff Account <span class="form-required">*</span></label>
                    <select class="form-select" id="user_id" name="user_id" required>
                        <option value="">Select Unassigned Staff Account</option>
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
                    <button type="submit" class="btn btn-primary">Assign Role in Court</button>
                </div>
            </form>
        <?php endif; ?>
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
                                        <?= $a['is_active'] ? 'Active' : 'Historical' ?>
                                    </span>
                                </td>
                                <td>
                                    <?php if ($a['is_active'] && (int) $a['assignment_id'] !== (int) $active['assignment_id']): ?>
                                        <div class="table-actions">
                                            <a class="btn btn-secondary btn-sm" href="/court/assignments.php?change_user=<?= e($a['user_id']) ?>">Change Role</a>
                                            <form method="post" action="/court/assignments.php"
                                                  data-confirm="<?= e('Revoke ' . $a['role_name'] . ' assignment from ' . $a['username'] . '?') ?>">
                                                <?= SessionManager::csrfField() ?>
                                                <input type="hidden" name="action" value="revoke_court_assignment">
                                                <input type="hidden" name="assignment_id" value="<?= e($a['assignment_id']) ?>">
                                                <button type="submit" class="btn btn-danger-outline btn-sm">Revoke</button>
                                            </form>
                                        </div>
                                    <?php elseif ((int) $a['assignment_id'] === (int) $active['assignment_id']): ?>
                                        <span class="form-help">Current session</span>
                                    <?php else: ?>
                                        <span class="form-help">Historical</span>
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

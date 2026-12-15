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
$changeUserId = Validator::validateOptionalPositiveInt($_GET['change_user'] ?? null, 'User') ?? 0;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    AccessControl::verifyCsrfOrAbort();
    $action = (string) ($_POST['action'] ?? '');

    try {
        if ($action === 'assign_role') {
            UserAdminService::assignRole($pdo, $_POST, (int) $authUser['user_id'], jt_client_ip());
            SessionManager::setFlash('success', 'Access assignment granted and audited successfully.');
            jt_redirect('/admin/roles/assignments.php');
        } elseif ($action === 'replace_assignment') {
            $targetUserId = Validator::validatePositiveInt($_POST['user_id'] ?? null, 'User Account');
            $changeUserId = $targetUserId;
            UserAdminService::replaceUserAssignment($pdo, $targetUserId, $_POST, (int) $authUser['user_id'], jt_client_ip());
            SessionManager::setFlash('success', 'Role and organisational assignment replaced atomically. Previous assignment preserved in history and prior sessions invalidated.');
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
            : 'Unable to update role assignment.';
    }
}

$filterUserId = Validator::validateOptionalPositiveInt($_GET['user_id'] ?? null, 'User');
$filterCourtId = Validator::validateOptionalPositiveInt($_GET['court_id'] ?? null, 'Court');
$statusView = Validator::cleanString($_GET['status'] ?? 'active', 20);
$includeInactive = $statusView === 'all' || $filterUserId !== null;
$historyUserId = Validator::validateOptionalPositiveInt($_GET['history_user'] ?? null, 'User') ?? 0;

$conflicts = UserAdminService::listConflictingUsers($pdo);
$unassignedUsers = UserAdminService::listUsersWithoutActiveAssignment($pdo);
$allUsers = UserAdminService::listUsers($pdo);
$roles = UserAdminService::listRolesWithPermissions($pdo);
$courts = OrganisationService::listCourts($pdo, '', 'active');
$sections = OrganisationService::listSections($pdo, null, '', 'active', false);
$tables = OrganisationService::listTables($pdo, null, null, '', 'active');
$assignments = UserAdminService::listAssignments($pdo, $filterUserId, $filterCourtId, $includeInactive);

$changeUser = $changeUserId > 0 ? UserAdminService::getUser($pdo, $changeUserId) : null;
$changeUserActive = [];
if ($changeUser !== null) {
    $changeUserActive = UserAdminService::listAssignments($pdo, (int) $changeUser['user_id'], null, false);
}

$historyUser = $historyUserId > 0 ? UserAdminService::getUser($pdo, $historyUserId) : null;
$historyRows = $historyUser !== null ? UserAdminService::listAssignments($pdo, (int) $historyUser['user_id'], null, true) : [];

AdminLayout::begin('Access Assignments', 'assignments', $authUser, [
    ['label' => 'User Management', 'href' => null],
    ['label' => 'Access Assignments', 'href' => null],
]);
?>
<div class="page-header">
    <div>
        <h1 class="page-title">Role &amp; Access Assignments</h1>
        <p class="page-subtitle">
            Strict single-role model (One User = One Role = One Active Organisational Assignment). Historical changes are retained for audit.
        </p>
    </div>
    <div class="table-actions">
        <?php if (count($conflicts) > 0): ?>
            <a class="btn btn-danger-outline btn-sm" href="/admin/roles/reconcile.php">Reconcile Conflicts (<?= e(count($conflicts)) ?>)</a>
        <?php endif; ?>
        <a class="btn btn-secondary btn-sm" href="/admin/roles/index.php">View Permission Matrix</a>
    </div>
</div>

<?php if ($error !== ''): ?>
    <div class="alert alert-error" role="alert"><?= e($error) ?></div>
<?php endif; ?>

<?php if (count($conflicts) > 0): ?>
    <div class="alert alert-error" role="alert">
        <strong>Action Required:</strong> <?= e(count($conflicts)) ?> user account(s) currently hold multiple legacy active assignments and are blocked from operational access until reconciled.
        <a href="/admin/roles/reconcile.php"><strong>Open Explicit Conflict Reconciliation &rarr;</strong></a>
    </div>
<?php endif; ?>

<?php if ($changeUser !== null): ?>
    <section class="panel" aria-labelledby="change-role-title">
        <div class="panel-header">
            <h2 class="panel-title" id="change-role-title">
                Change Role / Assignment: <?= e($changeUser['full_name']) ?> (<?= e($changeUser['username']) ?>)
            </h2>
            <a class="btn btn-secondary btn-sm" href="/admin/roles/assignments.php">Cancel Change</a>
        </div>
        <div class="panel-body">
            <?php if (count($changeUserActive) > 1): ?>
                <div class="alert alert-error">
                    This user has <?= e(count($changeUserActive)) ?> conflicting active assignments. Resolve them explicitly in
                    <a href="/admin/roles/reconcile.php?user_id=<?= e($changeUser['user_id']) ?>"><strong>Conflict Reconciliation</strong></a> before replacing the role.
                </div>
            <?php elseif (count($changeUserActive) === 0): ?>
                <div class="alert alert-warning">
                    This user currently has no active assignment. Use the <strong>Grant Initial Access Assignment</strong> form below.
                </div>
            <?php else: ?>
                <?php $curr = $changeUserActive[0]; ?>
                <div class="meta-list" style="margin-bottom: 18px;">
                    <div class="meta-item">
                        <span class="meta-item-label">Current Role</span>
                        <span class="meta-item-value"><?= e($curr['role_name']) ?></span>
                    </div>
                    <div class="meta-item">
                        <span class="meta-item-label">Current Scope</span>
                        <span class="meta-item-value"><?= e($curr['assignment_scope']) ?></span>
                    </div>
                    <div class="meta-item">
                        <span class="meta-item-label">Current Court</span>
                        <span class="meta-item-value"><?= e($curr['court_name'] ?? ($curr['assignment_scope'] === 'DISTRICT' ? 'District-Wide' : 'Common Filing Section')) ?></span>
                    </div>
                    <div class="meta-item">
                        <span class="meta-item-label">Current Section / Work Table</span>
                        <span class="meta-item-value">
                            <?= e($curr['section_name'] ?? '—') ?>
                            <?php if (!empty($curr['table_name'])): ?>
                                &rarr; <?= e($curr['table_name']) ?>
                            <?php endif; ?>
                        </span>
                    </div>
                </div>

                <form method="post" action="/admin/roles/assignments.php?change_user=<?= e($changeUser['user_id']) ?>" class="form-grid" data-dependent-hierarchy
                      data-confirm="<?= e('Replace ' . $curr['role_name'] . ' for ' . $changeUser['username'] . '? The previous active assignment will become historical/inactive and any session under the old role will be invalidated.') ?>">
                    <?= SessionManager::csrfField() ?>
                    <input type="hidden" name="action" value="replace_assignment">
                    <input type="hidden" name="user_id" value="<?= e($changeUser['user_id']) ?>">

                    <div class="form-field">
                        <label class="form-label" for="change_role_id">New Authorised Role <span class="form-required">*</span></label>
                        <select class="form-select" id="change_role_id" name="role_id" data-role-select required>
                            <option value="">Select New Role</option>
                            <?php foreach ($roles as $r): ?>
                                <option value="<?= e($r['role_id']) ?>" data-scope-type="<?= e($r['scope_type']) ?>">
                                    <?= e($r['role_name']) ?> (<?= e($r['scope_type']) ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="form-field" data-scope-wrap="court" hidden>
                        <label class="form-label" for="change_court_id">New Court</label>
                        <select class="form-select" id="change_court_id" name="court_id" data-court-select>
                            <option value="">Select Court</option>
                            <?php foreach ($courts as $c): ?>
                                <option value="<?= e($c['court_id']) ?>"><?= e($c['court_name']) ?> (<?= e($c['court_code']) ?>)</option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="form-field" data-scope-wrap="section" hidden>
                        <label class="form-label" for="change_section_id">New Section</label>
                        <select class="form-select" id="change_section_id" name="section_id" data-section-select>
                            <option value="">Select Section</option>
                            <?php foreach ($sections as $sec): ?>
                                <option value="<?= e($sec['section_id']) ?>" data-court-id="<?= e($sec['court_id'] ?? '') ?>">
                                    <?= e($sec['section_name']) ?> (<?= e($sec['section_code']) ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="form-field" data-scope-wrap="table" hidden>
                        <label class="form-label" for="change_table_id">New Physical Work Table</label>
                        <select class="form-select" id="change_table_id" name="table_id" data-table-select>
                            <option value="">Select Physical Work Table (Optional for Common Filing)</option>
                            <?php foreach ($tables as $tbl): ?>
                                <option value="<?= e($tbl['table_id']) ?>" data-section-id="<?= e($tbl['section_id']) ?>" data-court-id="<?= e($tbl['court_id'] ?? '') ?>">
                                    <?= e($tbl['table_name']) ?> (<?= e($tbl['table_code']) ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="form-field-full" data-scope-wrap="common-filing-note" hidden>
                        <div class="alert alert-warning" style="margin-bottom: 0;">
                            Assigns district-level Common Filing Section access and revokes the previous role atomically.
                        </div>
                    </div>

                    <div class="form-field-full">
                        <button type="submit" class="btn btn-gold">Confirm Role / Assignment Replacement</button>
                    </div>
                </form>
            <?php endif; ?>
        </div>
    </section>
<?php endif; ?>

<?php if ($historyUser !== null): ?>
    <section class="panel" aria-labelledby="history-panel-title">
        <div class="panel-header">
            <h2 class="panel-title" id="history-panel-title">
                Assignment History: <?= e($historyUser['full_name']) ?> (<?= e($historyUser['username']) ?>)
            </h2>
            <a class="btn btn-secondary btn-sm" href="/admin/roles/assignments.php">Close History</a>
        </div>
        <div class="panel-body">
            <?php if (count($historyRows) === 0): ?>
                <p class="form-help">No assignment records found for this user.</p>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>Role</th>
                                <th>Scope</th>
                                <th>Court</th>
                                <th>Section</th>
                                <th>Work Table</th>
                                <th>Effective From</th>
                                <th>Effective Until</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($historyRows as $hr): ?>
                                <tr>
                                    <td><?= e($hr['role_name']) ?></td>
                                    <td><span class="badge badge-navy"><?= e($hr['assignment_scope']) ?></span></td>
                                    <td><?= e($hr['court_name'] ?? ($hr['assignment_scope'] === 'DISTRICT' ? 'District-Wide' : 'Common Filing Section')) ?></td>
                                    <td><?= e($hr['section_name'] ?? '—') ?></td>
                                    <td><?= e($hr['table_name'] ?? '—') ?></td>
                                    <td class="mono"><?= e(substr((string) $hr['effective_from'], 0, 19)) ?></td>
                                    <td class="mono"><?= e($hr['effective_until'] ? substr((string) $hr['effective_until'], 0, 19) : 'Current') ?></td>
                                    <td>
                                        <span class="badge <?= $hr['is_active'] ? 'badge-active' : 'badge-inactive' ?>">
                                            <?= $hr['is_active'] ? 'Active' : 'Historical' ?>
                                        </span>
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

<section class="panel" aria-labelledby="assign-form-title">
    <div class="panel-header">
        <h2 class="panel-title" id="assign-form-title">Grant Initial Access Assignment</h2>
    </div>
    <div class="panel-body">
        <?php if (count($unassignedUsers) === 0): ?>
            <div class="alert alert-warning" style="margin-bottom: 0;">
                All active user accounts already hold an active role assignment. Under the single-role policy, each user may hold only one active role.
                Use <strong>Change Role</strong> on an active row below to replace a user&rsquo;s existing assignment.
            </div>
        <?php else: ?>
            <form method="post" action="/admin/roles/assignments.php" class="form-grid" data-dependent-hierarchy>
                <?= SessionManager::csrfField() ?>
                <input type="hidden" name="action" value="assign_role">

                <div class="form-field">
                    <label class="form-label" for="user_id">Unassigned Active User Account <span class="form-required">*</span></label>
                    <select class="form-select" id="user_id" name="user_id" required>
                        <option value="">Select Unassigned User Account</option>
                        <?php foreach ($unassignedUsers as $u): ?>
                            <option value="<?= e($u['user_id']) ?>">
                                <?= e($u['full_name']) ?> (<?= e($u['username']) ?>)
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
                        <option value="">Select Physical Work Table (Optional for Common Filing)</option>
                        <?php foreach ($tables as $tbl): ?>
                            <option value="<?= e($tbl['table_id']) ?>" data-section-id="<?= e($tbl['section_id']) ?>" data-court-id="<?= e($tbl['court_id'] ?? '') ?>">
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
                    <button type="submit" class="btn btn-primary">Grant Single Access Assignment</button>
                </div>
            </form>
        <?php endif; ?>
    </div>
</section>

<section class="panel" aria-labelledby="assignments-list-title">
    <div class="panel-header">
        <h2 class="panel-title" id="assignments-list-title">
            <?= $includeInactive ? 'Assignment Records' : 'Current Active Assignments' ?> (<?= e(count($assignments)) ?>)
        </h2>
    </div>
    <div class="panel-body">
        <form method="get" action="/admin/roles/assignments.php" class="filter-bar">
            <div class="form-field">
                <label class="form-label" for="filter_user">User</label>
                <select class="form-select" id="filter_user" name="user_id">
                    <option value="">All Users</option>
                    <?php foreach ($allUsers as $u): ?>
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
            <div class="form-field">
                <label class="form-label" for="filter_status">View</label>
                <select class="form-select" id="filter_status" name="status">
                    <option value="active" <?= $statusView === 'active' ? 'selected' : '' ?>>Active Assignments Only</option>
                    <option value="all" <?= $statusView === 'all' ? 'selected' : '' ?>>All (Include Historical)</option>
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
                            <td><?= e($a['court_name'] ?? ($a['assignment_scope'] === 'DISTRICT' ? 'District-Wide' : 'Common Filing Section')) ?></td>
                            <td><?= e($a['section_name'] ?? '—') ?></td>
                            <td><?= e($a['table_name'] ?? '—') ?></td>
                            <td>
                                <span class="badge <?= $a['is_active'] ? 'badge-active' : 'badge-inactive' ?>">
                                    <?= $a['is_active'] ? 'Active' : 'Historical / Revoked' ?>
                                </span>
                            </td>
                            <td>
                                <div class="table-actions">
                                    <?php if ($a['is_active']): ?>
                                        <a class="btn btn-secondary btn-sm" href="/admin/roles/assignments.php?change_user=<?= e($a['user_id']) ?>">Change Role</a>
                                        <form method="post" action="/admin/roles/assignments.php"
                                              data-confirm="<?= e('Revoke ' . $a['role_name'] . ' assignment from ' . $a['username'] . '?') ?>">
                                            <?= SessionManager::csrfField() ?>
                                            <input type="hidden" name="action" value="revoke_assignment">
                                            <input type="hidden" name="assignment_id" value="<?= e($a['assignment_id']) ?>">
                                            <button type="submit" class="btn btn-danger-outline btn-sm">Revoke</button>
                                        </form>
                                    <?php endif; ?>
                                    <a class="btn btn-secondary btn-sm" href="/admin/roles/assignments.php?history_user=<?= e($a['user_id']) ?>">History</a>
                                </div>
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

<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Explicit Administrative Reconciliation of Conflicting Active Assignments
 * Allows a Super Administrator to inspect any user holding >1 active assignments and explicitly
 * choose the single active assignment to retain while archiving the remaining ones to history.
 */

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

    if ($action === 'reconcile_user') {
        try {
            $targetUserId = Validator::validatePositiveInt($_POST['user_id'] ?? null, 'User Account');
            $keepAssignmentId = Validator::validatePositiveInt($_POST['keep_assignment_id'] ?? null, 'Retained Assignment');
            UserAdminService::reconcileUserAssignments(
                $pdo,
                $targetUserId,
                $keepAssignmentId,
                (int) $authUser['user_id'],
                jt_client_ip()
            );
            SessionManager::setFlash(
                'success',
                'Conflicting assignments reconciled cleanly. The selected single assignment remains active and revoked assignments are preserved in history.'
            );
            jt_redirect('/admin/roles/reconcile.php');
        } catch (Throwable $e) {
            $error = $e instanceof InvalidArgumentException || $e instanceof RuntimeException
                ? $e->getMessage()
                : 'Unable to reconcile user assignments.';
        }
    }
}

$filterUserId = Validator::validateOptionalPositiveInt($_GET['user_id'] ?? null, 'User');
$conflicts = UserAdminService::listConflictingUsers($pdo);
if ($filterUserId !== null) {
    $conflicts = array_values(array_filter(
        $conflicts,
        static fn (array $c): bool => (int) $c['user_id'] === $filterUserId
    ));
}

$uniqueIndexCheck = $pdo->query(
    "SELECT 1 FROM pg_indexes
     WHERE schemaname = 'public'
       AND tablename = 'user_assignments'
       AND indexname = 'uq_user_assignments_one_active_per_user'
     LIMIT 1"
)->fetchColumn() !== false;

AdminLayout::begin('Assignment Conflict Reconciliation', 'assignments', $authUser, [
    ['label' => 'User Management', 'href' => null],
    ['label' => 'Access Assignments', 'href' => '/admin/roles/assignments.php'],
    ['label' => 'Conflict Reconciliation', 'href' => null],
]);
?>
<div class="page-header">
    <div>
        <h1 class="page-title">Explicit Conflict Reconciliation</h1>
        <p class="page-subtitle">
            Inspect accounts holding multiple active assignments and explicitly select the single role and organisational assignment to retain.
        </p>
    </div>
    <a class="btn btn-secondary btn-sm" href="/admin/roles/assignments.php">&larr; Back to Access Assignments</a>
</div>

<?php if ($error !== ''): ?>
    <div class="alert alert-error" role="alert"><?= e($error) ?></div>
<?php endif; ?>

<section class="panel" aria-labelledby="db-rule-status-title">
    <div class="panel-header">
        <h2 class="panel-title" id="db-rule-status-title">Single Active Assignment Enforcement Status</h2>
        <span class="badge <?= $uniqueIndexCheck ? 'badge-active' : 'badge-warning' ?>">
            <?= $uniqueIndexCheck ? 'PostgreSQL Unique Index Active' : 'Pending Unique Index' ?>
        </span>
    </div>
    <div class="panel-body">
        <p class="form-help" style="margin: 0;">
            PostgreSQL partial unique index <code class="mono">uq_user_assignments_one_active_per_user</code> guarantees one active assignment row per user while preserving historical inactive rows for auditability.
        </p>
    </div>
</section>

<?php if (count($conflicts) === 0): ?>
    <section class="panel" aria-labelledby="no-conflicts-title">
        <div class="panel-header">
            <h2 class="panel-title" id="no-conflicts-title">Conflict Diagnostic Result</h2>
            <span class="badge badge-active">Compliant</span>
        </div>
        <div class="panel-body">
            <div class="empty-state">
                <p class="empty-state-title">No conflicting multi-role active assignments detected</p>
                <p>Every active user holds at most one active role and organisational assignment.</p>
            </div>
        </div>
    </section>
<?php else: ?>
    <?php foreach ($conflicts as $c): ?>
        <section class="panel" aria-labelledby="conflict-user-<?= e($c['user_id']) ?>">
            <div class="panel-header">
                <h2 class="panel-title" id="conflict-user-<?= e($c['user_id']) ?>">
                    <?= e($c['full_name']) ?> (<span class="mono"><?= e($c['username']) ?></span> &middot; <?= e($c['employee_code']) ?>)
                </h2>
                <span class="badge badge-deactivated"><?= e(count($c['assignments'])) ?> Active Assignments (Blocked)</span>
            </div>
            <div class="panel-body">
                <p class="form-help" style="margin-bottom: 14px;">
                    Select the single active assignment to retain. All unchecked active assignments for this user will be marked inactive (<code class="mono">is_active = FALSE</code>) and preserved in assignment history.
                </p>
                <form method="post" action="/admin/roles/reconcile.php"
                      data-confirm="<?= e('Reconcile active assignments for ' . $c['username'] . '? Only the explicitly selected assignment will remain active.') ?>">
                    <?= SessionManager::csrfField() ?>
                    <input type="hidden" name="action" value="reconcile_user">
                    <input type="hidden" name="user_id" value="<?= e($c['user_id']) ?>">

                    <div class="table-responsive" style="margin-bottom: 16px;">
                        <table class="data-table">
                            <thead>
                                <tr>
                                    <th>Retain</th>
                                    <th>Assignment ID</th>
                                    <th>Role</th>
                                    <th>Scope</th>
                                    <th>Court</th>
                                    <th>Section</th>
                                    <th>Work Table</th>
                                    <th>Created</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($c['assignments'] as $a): ?>
                                    <tr>
                                        <td>
                                            <input type="radio" name="keep_assignment_id" value="<?= e($a['assignment_id']) ?>" required
                                                   aria-label="<?= e('Retain ' . $a['role_name'] . ' (ID ' . $a['assignment_id'] . ')') ?>">
                                        </td>
                                        <td class="mono">#<?= e($a['assignment_id']) ?></td>
                                        <td><strong><?= e($a['role_name']) ?></strong></td>
                                        <td><span class="badge badge-navy"><?= e($a['assignment_scope']) ?></span></td>
                                        <td><?= e($a['court_name'] ?? ($a['assignment_scope'] === 'DISTRICT' ? 'District-Wide' : 'Common Filing Section')) ?></td>
                                        <td><?= e($a['section_name'] ?? '—') ?></td>
                                        <td><?= e($a['table_name'] ?? '—') ?></td>
                                        <td class="mono"><?= e(substr((string) $a['created_at'], 0, 19)) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                    <button type="submit" class="btn btn-primary">Retain Selected Assignment &amp; Archive Others</button>
                </form>
            </div>
        </section>
    <?php endforeach; ?>
<?php endif; ?>
<?php
AdminLayout::end();

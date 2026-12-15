<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/includes/auth/SessionManager.php';
require_once dirname(__DIR__) . '/includes/validation/Validator.php';
require_once dirname(__DIR__) . '/includes/services/AuditService.php';
require_once dirname(__DIR__) . '/includes/auth/AuthService.php';
require_once dirname(__DIR__) . '/includes/middleware/AccessControl.php';
require_once dirname(__DIR__) . '/includes/services/WorkspaceScopeService.php';
require_once dirname(__DIR__) . '/includes/workspace/WorkspaceNav.php';
require_once dirname(__DIR__) . '/includes/layout/WorkspaceLayout.php';

jt_send_security_headers();
$pdo = jt_db();
$authUser = AccessControl::requireActiveWorkspace($pdo, 'TABLE_STAFF', 'TABLE');

$active = $authUser['active_assignment'];
$courtId = (int) $active['court_id'];
$sectionId = (int) $active['section_id'];
$tableId = (int) $active['table_id'];

$table = WorkspaceScopeService::getScopedSectionTable($pdo, $courtId, $sectionId, $tableId);
$coAssigned = WorkspaceScopeService::listCoAssignedTableStaff($pdo, $tableId);

WorkspaceLayout::begin('My Work Table', 'details', $authUser, WorkspaceNav::tableNav($authUser), [
    ['label' => 'My Work Table', 'href' => null],
]);
?>
<div class="page-header">
    <div>
        <h1 class="page-title">My Work Table &mdash; <?= e($table['table_name']) ?></h1>
        <p class="page-subtitle"><?= e($table['court_name']) ?> &middot; <?= e($table['section_name']) ?></p>
    </div>
    <span class="badge <?= !empty($table['is_active']) ? 'badge-active' : 'badge-inactive' ?>">
        <?= !empty($table['is_active']) ? 'Active' : 'Inactive' ?>
    </span>
</div>

<section class="panel" aria-labelledby="my-table-meta">
    <div class="panel-header">
        <h2 class="panel-title" id="my-table-meta">Physical Work Table Record</h2>
    </div>
    <div class="panel-body">
        <div class="meta-list">
            <div class="meta-item">
                <div class="meta-label">Table Code</div>
                <div class="meta-value mono"><?= e($table['table_code']) ?></div>
            </div>
            <div class="meta-item">
                <div class="meta-label">Table Name</div>
                <div class="meta-value"><?= e($table['table_name']) ?></div>
            </div>
            <div class="meta-item">
                <div class="meta-label">Parent Section</div>
                <div class="meta-value"><?= e($table['section_name']) ?> (<?= e($table['section_code']) ?>)</div>
            </div>
            <div class="meta-item">
                <div class="meta-label">Court</div>
                <div class="meta-value"><?= e($table['court_name']) ?> (<?= e($table['court_code']) ?>)</div>
            </div>
        </div>
    </div>
</section>

<section class="panel" aria-labelledby="table-roster-title">
    <div class="panel-header">
        <h2 class="panel-title" id="table-roster-title">Individual Staff Assigned to This Table (<?= e(count($coAssigned)) ?>)</h2>
    </div>
    <div class="panel-body">
        <div class="table-responsive">
            <table class="data-table">
                <thead><tr><th>Employee Code</th><th>Full Name</th><th>Designation</th><th>Username</th><th>Role</th></tr></thead>
                <tbody>
                    <?php foreach ($coAssigned as $st): ?>
                        <tr>
                            <td class="mono"><?= e($st['employee_code']) ?></td>
                            <td><strong><?= e($st['full_name']) ?></strong></td>
                            <td><?= e($st['designation']) ?></td>
                            <td class="mono"><?= e($st['username']) ?></td>
                            <td><?= e($st['role_name']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</section>
<?php
WorkspaceLayout::end();

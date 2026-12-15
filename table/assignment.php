<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/includes/auth/SessionManager.php';
require_once dirname(__DIR__) . '/includes/validation/Validator.php';
require_once dirname(__DIR__) . '/includes/services/AuditService.php';
require_once dirname(__DIR__) . '/includes/auth/AuthService.php';
require_once dirname(__DIR__) . '/includes/middleware/AccessControl.php';
require_once dirname(__DIR__) . '/includes/workspace/WorkspaceNav.php';
require_once dirname(__DIR__) . '/includes/layout/WorkspaceLayout.php';

jt_send_security_headers();
$pdo = jt_db();
$authUser = AccessControl::requireActiveWorkspace($pdo, 'TABLE_STAFF', 'TABLE');

$active = $authUser['active_assignment'];

WorkspaceLayout::begin('My Assignment', 'assignment', $authUser, WorkspaceNav::tableNav($authUser), [
    ['label' => 'My Assignment', 'href' => null],
]);
?>
<div class="page-header">
    <div>
        <h1 class="page-title">My Current Assignment</h1>
        <p class="page-subtitle">Authorised role, scope, and permitted capabilities for your active work table session.</p>
    </div>
</div>

<section class="panel" aria-labelledby="assign-meta-title">
    <div class="panel-header">
        <h2 class="panel-title" id="assign-meta-title">Assignment Metadata</h2>
        <span class="badge badge-navy"><?= e($active['assignment_scope']) ?></span>
    </div>
    <div class="panel-body">
        <div class="meta-list">
            <div class="meta-item">
                <div class="meta-label">Staff Member</div>
                <div class="meta-value"><?= e($authUser['full_name']) ?> (<?= e($authUser['employee_code']) ?>)</div>
            </div>
            <div class="meta-item">
                <div class="meta-label">Username</div>
                <div class="meta-value mono"><?= e($authUser['username']) ?></div>
            </div>
            <div class="meta-item">
                <div class="meta-label">Assigned Role</div>
                <div class="meta-value"><?= e($active['role_name']) ?></div>
            </div>
            <div class="meta-item">
                <div class="meta-label">Court &amp; Section</div>
                <div class="meta-value"><?= e($active['court_name']) ?> &middot; <?= e($active['section_name']) ?></div>
            </div>
            <div class="meta-item">
                <div class="meta-label">Physical Work Table</div>
                <div class="meta-value"><?= e($active['table_name']) ?> (<?= e($active['table_code']) ?>)</div>
            </div>
            <div class="meta-item">
                <div class="meta-label">Effective From (UTC)</div>
                <div class="meta-value mono"><?= e(substr((string) $active['effective_from'], 0, 19)) ?></div>
            </div>
        </div>
    </div>
</section>

<section class="panel" aria-labelledby="assign-perms-title">
    <div class="panel-header">
        <h2 class="panel-title" id="assign-perms-title">Authorised Role Permissions</h2>
    </div>
    <div class="panel-body">
        <?php if (count($authUser['permissions']) === 0): ?>
            <p class="form-help">No permissions assigned to this role.</p>
        <?php else: ?>
            <div class="table-actions">
                <?php foreach ($authUser['permissions'] as $permCode): ?>
                    <span class="badge badge-gold mono"><?= e($permCode) ?></span>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</section>
<?php
WorkspaceLayout::end();

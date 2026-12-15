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
$authUser = AccessControl::requireActiveWorkspace($pdo, 'COMMON_FILING_STAFF', 'COMMON_FILING');

$active = $authUser['active_assignment'];

WorkspaceLayout::begin('My Assignment', 'assignment', $authUser, WorkspaceNav::filingNav($authUser), [
    ['label' => 'My Assignment', 'href' => null],
]);
?>
<div class="page-header">
    <div>
        <h1 class="page-title">My Common Filing Assignment</h1>
        <p class="page-subtitle">Authorised role, scope, and permissions for your Common Filing workspace session.</p>
    </div>
</div>

<section class="panel" aria-labelledby="cf-assign-meta">
    <div class="panel-header">
        <h2 class="panel-title" id="cf-assign-meta">Assignment Details</h2>
        <span class="badge badge-gold"><?= e($active['assignment_scope']) ?></span>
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
                <div class="meta-label">Section</div>
                <div class="meta-value"><?= e($active['section_name']) ?> (<?= e($active['section_code']) ?>)</div>
            </div>
            <div class="meta-item">
                <div class="meta-label">Assigned Work Table</div>
                <div class="meta-value"><?= e(!empty($active['table_name']) ? $active['table_name'] . ' (' . $active['table_code'] . ')' : 'Section-Wide') ?></div>
            </div>
            <div class="meta-item">
                <div class="meta-label">Effective From (UTC)</div>
                <div class="meta-value mono"><?= e(substr((string) $active['effective_from'], 0, 19)) ?></div>
            </div>
        </div>
    </div>
</section>

<section class="panel" aria-labelledby="cf-assign-perms">
    <div class="panel-header">
        <h2 class="panel-title" id="cf-assign-perms">Authorised Role Permissions</h2>
    </div>
    <div class="panel-body">
        <div class="table-actions">
            <?php foreach ($authUser['permissions'] as $permCode): ?>
                <span class="badge badge-gold mono"><?= e($permCode) ?></span>
            <?php endforeach; ?>
        </div>
    </div>
</section>
<?php
WorkspaceLayout::end();

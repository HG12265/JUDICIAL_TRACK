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

$roles = UserAdminService::listRolesWithPermissions($pdo);
$allPermissions = UserAdminService::listAllPermissions($pdo);

$rolePermLookup = [];
foreach ($roles as $role) {
    $codes = [];
    foreach ($role['permissions'] as $p) {
        $codes[$p['permission_code']] = true;
    }
    $rolePermLookup[(int) $role['role_id']] = $codes;
}

AdminLayout::begin('Roles & Permissions', 'roles', $authUser, [
    ['label' => 'User Management', 'href' => null],
    ['label' => 'Roles & Permissions', 'href' => null],
]);
?>
<div class="page-header">
    <div>
        <h1 class="page-title">Roles &amp; Permissions Matrix</h1>
        <p class="page-subtitle">
            System-defined judicial access hierarchy and PostgreSQL permission mappings. Security role definitions are protected from modification.
        </p>
    </div>
    <a class="btn btn-primary btn-sm" href="/admin/roles/assignments.php">Manage Access Assignments &rarr;</a>
</div>

<section class="panel" aria-labelledby="roles-overview-title">
    <div class="panel-header">
        <h2 class="panel-title" id="roles-overview-title">System Roles (<?= e(count($roles)) ?>)</h2>
    </div>
    <div class="panel-body">
        <div class="table-responsive">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Level</th>
                        <th>Role Name</th>
                        <th>Role Code</th>
                        <th>Scope Type</th>
                        <th>Active Users</th>
                        <th>Description</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($roles as $r): ?>
                        <tr>
                            <td><?= e($r['hierarchy_level']) ?></td>
                            <td><strong><?= e($r['role_name']) ?></strong></td>
                            <td class="mono"><?= e($r['role_code']) ?></td>
                            <td><span class="badge badge-navy"><?= e($r['scope_type']) ?></span></td>
                            <td><?= e($r['active_users']) ?></td>
                            <td><?= e($r['description']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</section>

<section class="panel" aria-labelledby="matrix-title">
    <div class="panel-header">
        <h2 class="panel-title" id="matrix-title">Role-Permission Matrix (<?= e(count($allPermissions)) ?> Permissions)</h2>
    </div>
    <div class="panel-body">
        <div class="table-responsive">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Module</th>
                        <th>Permission</th>
                        <?php foreach ($roles as $r): ?>
                            <th><?= e($r['role_name']) ?></th>
                        <?php endforeach; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($allPermissions as $perm): ?>
                        <tr>
                            <td><span class="badge badge-gold"><?= e($perm['module_code']) ?></span></td>
                            <td>
                                <strong class="mono"><?= e($perm['permission_code']) ?></strong>
                                <div class="form-help"><?= e($perm['description']) ?></div>
                            </td>
                            <?php foreach ($roles as $r): ?>
                                <?php $granted = !empty($rolePermLookup[(int) $r['role_id']][$perm['permission_code']]); ?>
                                <td>
                                    <?php if ($granted): ?>
                                        <span class="badge badge-active">Granted</span>
                                    <?php else: ?>
                                        <span class="badge badge-inactive">&mdash;</span>
                                    <?php endif; ?>
                                </td>
                            <?php endforeach; ?>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</section>
<?php
AdminLayout::end();

<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/includes/auth/SessionManager.php';
require_once dirname(__DIR__) . '/includes/validation/Validator.php';
require_once dirname(__DIR__) . '/includes/services/AuditService.php';
require_once dirname(__DIR__) . '/includes/auth/AuthService.php';
require_once dirname(__DIR__) . '/includes/middleware/AccessControl.php';
require_once dirname(__DIR__) . '/includes/services/WorkspaceScopeService.php';
require_once dirname(__DIR__) . '/includes/services/CustodyService.php';
require_once dirname(__DIR__) . '/includes/workspace/WorkspaceNav.php';
require_once dirname(__DIR__) . '/includes/layout/WorkspaceLayout.php';

jt_send_security_headers();
$pdo = jt_db();
$authUser = AccessControl::requireActiveWorkspace($pdo, 'COURT_ADMIN', 'COURT');

$active = $authUser['active_assignment'];
$courtId = (int) $active['court_id'];
$court = WorkspaceScopeService::getCourtDetails($pdo, $courtId);
$metrics = WorkspaceScopeService::getCourtMetrics($pdo, $courtId);
$sectionsPage = WorkspaceScopeService::listCourtSectionsPaginated($pdo, $courtId, '', '', 1, 10);
$canViewAccounts = AccessControl::hasPermission($authUser, 'USER_MANAGE_ACCOUNTS');
$canViewAudit = AccessControl::hasPermission($authUser, 'AUDIT_VIEW_REPORTS');
$mvStats = CustodyService::getDashboardMovementStats($pdo, $authUser);
$recentActivity = $canViewAudit
    ? WorkspaceScopeService::getScopedActivityLogs($pdo, $active, '', '', 1, 8)['rows']
    : [];

WorkspaceLayout::begin('Court Admin Dashboard', 'dashboard', $authUser, WorkspaceNav::courtNav($authUser), [
    ['label' => 'Dashboard', 'href' => null],
]);
?>
<div class="page-header">
    <div>
        <h1 class="page-title"><?= e($court['court_name'] ?? $active['court_name']) ?></h1>
        <p class="page-subtitle">
            Court Administration Workspace &middot; <span class="mono"><?= e($court['court_code'] ?? $active['court_code']) ?></span>
            &middot; Category: <?= e($court['court_category'] ?? 'DISTRICT_COURT') ?>
        </p>
    </div>
    <?php if (AccessControl::hasPermission($authUser, 'ORG_MANAGE_COURTS')): ?>
        <div class="table-actions">
            <a class="btn btn-primary btn-sm" href="/court/sections/index.php">Manage Court Sections</a>
            <a class="btn btn-secondary btn-sm" href="/court/tables/index.php">Manage Work Tables</a>
        </div>
    <?php endif; ?>
</div>

<section class="stats-grid" aria-label="Court Configuration Counts">
    <article class="stat-card">
        <div class="stat-label">Configured Sections</div>
        <div class="stat-value"><?= e($metrics['configured_sections']) ?></div>
        <div class="stat-note">Sections configured in this court</div>
    </article>

    <article class="stat-card">
        <div class="stat-label">Active Sections</div>
        <div class="stat-value"><?= e($metrics['active_sections']) ?></div>
        <div class="stat-note">Currently operational</div>
    </article>

    <article class="stat-card">
        <div class="stat-label">Physical Work Tables</div>
        <div class="stat-value"><?= e($metrics['tables_total']) ?></div>
        <div class="stat-note"><?= e($metrics['active_tables']) ?> active workspaces</div>
    </article>

    <article class="stat-card">
        <div class="stat-label">Assigned Staff</div>
        <div class="stat-value"><?= e($metrics['assigned_staff']) ?></div>
        <div class="stat-note">Active staff in this court</div>
    </article>

    <?php if ($canViewAccounts): ?>
        <article class="stat-card">
            <div class="stat-label">Associated User Accounts</div>
            <div class="stat-value"><?= e($metrics['associated_accounts']) ?></div>
            <div class="stat-note"><?= e($metrics['active_accounts']) ?> active accounts</div>
        </article>
    <?php endif; ?>

    <article class="stat-card">
        <div class="stat-label">Court File Movements</div>
        <div class="stat-value"><?= e($mvStats['incoming_count']) ?> / <?= e($mvStats['received_count']) ?></div>
        <div class="stat-note">Incoming in transit / received &middot; <a href="/movement/history.php">History</a></div>
    </article>
</section>

<div class="<?= $canViewAudit ? 'two-col-panels' : '' ?>">
    <section class="panel" aria-labelledby="court-sections-overview">
        <div class="panel-header">
            <h2 class="panel-title" id="court-sections-overview">Court Sections Overview</h2>
            <a class="btn btn-secondary btn-sm" href="/court/sections/index.php">View All</a>
        </div>
        <div class="panel-body">
            <?php if (count($sectionsPage['rows']) === 0): ?>
                <div class="empty-state">
                    <p class="empty-state-title">No sections configured in this court</p>
                    <p>Sections configured for <?= e($court['court_name'] ?? 'this court') ?> will appear here.</p>
                </div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>Section</th>
                                <th>Type</th>
                                <th>Tables</th>
                                <th>Staff</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($sectionsPage['rows'] as $sec): ?>
                                <tr>
                                    <td>
                                        <a href="/court/sections/index.php?view=<?= e($sec['section_id']) ?>">
                                            <strong><?= e($sec['section_name']) ?></strong>
                                        </a>
                                        <div class="form-help mono"><?= e($sec['section_code']) ?></div>
                                    </td>
                                    <td><?= e($sec['type_name']) ?></td>
                                    <td><?= e($sec['table_count']) ?></td>
                                    <td><?= e($sec['active_assignments']) ?></td>
                                    <td>
                                        <span class="badge <?= $sec['is_active'] ? 'badge-active' : 'badge-inactive' ?>">
                                            <?= $sec['is_active'] ? 'Active' : 'Inactive' ?>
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

    <?php if ($canViewAudit): ?>
        <section class="panel" aria-labelledby="court-recent-activity">
            <div class="panel-header">
                <h2 class="panel-title" id="court-recent-activity">Recent Court Activity</h2>
                <a class="btn btn-secondary btn-sm" href="/court/activity/index.php">View All</a>
            </div>
            <div class="panel-body">
                <?php if (count($recentActivity) === 0): ?>
                    <div class="empty-state">
                        <p class="empty-state-title">No recent court activity</p>
                        <p>Scoped administrative and authentication activity for this court will appear here.</p>
                    </div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="data-table">
                            <thead>
                                <tr>
                                    <th>Timestamp (UTC)</th>
                                    <th>Actor</th>
                                    <th>Action</th>
                                    <th>Target</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($recentActivity as $log): ?>
                                    <tr>
                                        <td class="mono"><?= e(substr((string) $log['occurred_at'], 0, 19)) ?></td>
                                        <td><?= e($log['actor_username'] ?? 'system') ?></td>
                                        <td><strong><?= e($log['action_type']) ?></strong></td>
                                        <td class="mono"><?= e($log['target_table'] . '#' . $log['target_record_id']) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </section>
    <?php endif; ?>
</div>
<?php
WorkspaceLayout::end();

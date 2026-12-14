<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/includes/auth/SessionManager.php';
require_once dirname(__DIR__) . '/includes/validation/Validator.php';
require_once dirname(__DIR__) . '/includes/services/AuditService.php';
require_once dirname(__DIR__) . '/includes/auth/AuthService.php';
require_once dirname(__DIR__) . '/includes/middleware/AccessControl.php';
require_once dirname(__DIR__) . '/includes/services/DashboardService.php';
require_once dirname(__DIR__) . '/includes/layout/AdminLayout.php';

jt_send_security_headers();
$pdo = jt_db();
$authUser = AccessControl::requireSuperAdmin($pdo);

$metrics = DashboardService::getMetrics($pdo);
$accountStatusSummary = DashboardService::getAccountStatusSummary($pdo);
$courtOverview = DashboardService::getCourtOverview($pdo, 12);
$recentAudits = DashboardService::getRecentAuditLogs($pdo, 10);

AdminLayout::begin('Dashboard', 'dashboard', $authUser, [
    ['label' => 'Dashboard', 'href' => null],
]);
?>
<div class="page-header">
    <div>
        <h1 class="page-title">District Administration Dashboard</h1>
        <p class="page-subtitle">
            Live configuration and access-control overview across Salem District Judiciary.
        </p>
    </div>
    <div class="table-actions">
        <a class="btn btn-primary btn-sm" href="/admin/courts/index.php">+ Configure Court</a>
        <a class="btn btn-secondary btn-sm" href="/admin/users/index.php">Manage Users</a>
    </div>
</div>

<section class="stats-grid" aria-label="System Configuration Counts">
    <article class="stat-card">
        <div class="stat-label">Configured Courts</div>
        <div class="stat-value"><?= e($metrics['configured_courts']) ?></div>
        <div class="stat-note"><?= e($metrics['active_courts']) ?> active &middot; 33 court capacity</div>
    </article>

    <article class="stat-card">
        <div class="stat-label">Sections</div>
        <div class="stat-value"><?= e($metrics['sections_total']) ?></div>
        <div class="stat-note"><?= e($metrics['active_sections']) ?> active (incl. Common Filing)</div>
    </article>

    <article class="stat-card">
        <div class="stat-label">Physical Work Tables</div>
        <div class="stat-value"><?= e($metrics['tables_total']) ?></div>
        <div class="stat-note"><?= e($metrics['active_tables']) ?> active workspaces</div>
    </article>

    <article class="stat-card">
        <div class="stat-label">Staff Members</div>
        <div class="stat-value"><?= e($metrics['staff_total']) ?></div>
        <div class="stat-note"><?= e($metrics['active_staff']) ?> active employees</div>
    </article>

    <article class="stat-card">
        <div class="stat-label">User Accounts</div>
        <div class="stat-value"><?= e($metrics['users_total']) ?></div>
        <div class="stat-note"><?= e($metrics['active_users']) ?> active accounts</div>
    </article>
</section>

<div class="two-col-panels">
    <section class="panel" aria-labelledby="court-overview-title">
        <div class="panel-header">
            <h2 class="panel-title" id="court-overview-title">Court Configuration Overview</h2>
            <a class="btn btn-secondary btn-sm" href="/admin/courts/index.php">View All</a>
        </div>
        <div class="panel-body">
            <?php if (count($courtOverview) === 0): ?>
                <div class="empty-state">
                    <p class="empty-state-title">No courts configured yet</p>
                    <p>Use Court Management to add official courts under Salem District Judiciary.</p>
                </div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>Court</th>
                                <th>Sections</th>
                                <th>Tables</th>
                                <th>Assigned Staff</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($courtOverview as $court): ?>
                                <tr>
                                    <td>
                                        <a href="/admin/courts/index.php?view=<?= e($court['court_id']) ?>">
                                            <strong><?= e($court['court_name']) ?></strong>
                                        </a>
                                        <div class="form-help mono"><?= e($court['court_code']) ?></div>
                                    </td>
                                    <td><?= e($court['section_count']) ?></td>
                                    <td><?= e($court['table_count']) ?></td>
                                    <td><?= e($court['assigned_users']) ?></td>
                                    <td>
                                        <span class="badge <?= $court['is_active'] ? 'badge-active' : 'badge-inactive' ?>">
                                            <?= $court['is_active'] ? 'Active' : 'Inactive' ?>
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

    <section class="panel" aria-labelledby="account-summary-title">
        <div class="panel-header">
            <h2 class="panel-title" id="account-summary-title">Account Status Summary</h2>
            <a class="btn btn-secondary btn-sm" href="/admin/users/index.php">User Directory</a>
        </div>
        <div class="panel-body">
            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Account Status</th>
                            <th>Count</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            <td><span class="badge badge-active">ACTIVE</span></td>
                            <td><strong><?= e($accountStatusSummary['ACTIVE']) ?></strong></td>
                        </tr>
                        <tr>
                            <td><span class="badge badge-pending">PENDING_ACTIVATION</span></td>
                            <td><strong><?= e($accountStatusSummary['PENDING_ACTIVATION']) ?></strong></td>
                        </tr>
                        <tr>
                            <td><span class="badge badge-locked">LOCKED</span></td>
                            <td><strong><?= e($accountStatusSummary['LOCKED']) ?></strong></td>
                        </tr>
                        <tr>
                            <td><span class="badge badge-warning">SUSPENDED</span></td>
                            <td><strong><?= e($accountStatusSummary['SUSPENDED']) ?></strong></td>
                        </tr>
                        <tr>
                            <td><span class="badge badge-deactivated">DEACTIVATED</span></td>
                            <td><strong><?= e($accountStatusSummary['DEACTIVATED']) ?></strong></td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </section>
</div>

<section class="panel" aria-labelledby="recent-activity-title">
    <div class="panel-header">
        <h2 class="panel-title" id="recent-activity-title">Recent Administrative Activities</h2>
        <a class="btn btn-secondary btn-sm" href="/admin/audit/index.php">Full Audit Log</a>
    </div>
    <div class="panel-body">
        <?php if (count($recentAudits) === 0): ?>
            <div class="empty-state">
                <p class="empty-state-title">No administrative audit entries yet</p>
                <p>Administrative actions and sign-in events will appear here.</p>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Timestamp (UTC)</th>
                            <th>Actor</th>
                            <th>Module</th>
                            <th>Action</th>
                            <th>Target</th>
                            <th>Result</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($recentAudits as $log): ?>
                            <?php
                            $after = !empty($log['after_state']) ? json_decode((string) $log['after_state'], true) : [];
                            $resultText = is_array($after) && isset($after['result']) ? (string) $after['result'] : 'RECORDED';
                            ?>
                            <tr>
                                <td class="mono"><?= e(substr((string) $log['occurred_at'], 0, 19)) ?></td>
                                <td><?= e($log['actor_username'] ?? 'anonymous') ?></td>
                                <td><span class="badge badge-navy"><?= e($log['module_code']) ?></span></td>
                                <td><strong><?= e($log['action_type']) ?></strong></td>
                                <td class="mono"><?= e($log['target_table'] . '#' . $log['target_record_id']) ?></td>
                                <td><span class="badge badge-gold"><?= e($resultText) ?></span></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</section>
<?php
AdminLayout::end();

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

$formatIst = static function (?string $ts): string {
    if ($ts === null || trim($ts) === '') {
        return '—';
    }
    try {
        $dt = new DateTimeImmutable($ts);
        return $dt->setTimezone(new DateTimeZone('Asia/Kolkata'))->format('Y-m-d H:i IST');
    } catch (Throwable) {
        return substr($ts, 0, 19);
    }
};

AdminLayout::begin('Dashboard', 'dashboard', $authUser, [
    ['label' => 'Dashboard', 'href' => null],
]);
?>
<div class="dash-head">
    <div>
        <p class="dash-eyebrow">Salem District Judiciary &middot; District-Wide Administration</p>
        <h1 class="dash-title">District Administration Dashboard</h1>
        <p class="dash-sub">Live organisational configuration, accounts, and administrative audit activity.</p>
    </div>
    <div class="table-actions">
        <a class="btn btn-primary btn-sm" href="/admin/courts/index.php">+ Add Court</a>
        <a class="btn btn-secondary btn-sm" href="/admin/users/index.php">Manage Users</a>
    </div>
</div>

<!-- Statistics Cards (real PostgreSQL data) -->
<section class="dash-stats" aria-label="System Configuration Counts">
    <a class="dash-stat-card" href="/admin/courts/index.php">
        <div class="dash-stat-top">
            <span class="dash-stat-label">Configured Courts</span>
            <span class="dash-stat-icon tone-navy" aria-hidden="true">
                <svg viewBox="0 0 24 24" width="19" height="19" fill="none"><path d="M3 9.5L12 4L21 9.5M5 10V18M9.5 10V18M14.5 10V18M19 10V18M3 19.5H21" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"/></svg>
            </span>
        </div>
        <div class="dash-stat-value"><?= e($metrics['configured_courts']) ?></div>
        <div class="dash-stat-note"><?= e($metrics['active_courts']) ?> active</div>
    </a>

    <a class="dash-stat-card" href="/admin/sections/index.php">
        <div class="dash-stat-top">
            <span class="dash-stat-label">Sections</span>
            <span class="dash-stat-icon tone-gold" aria-hidden="true">
                <svg viewBox="0 0 24 24" width="19" height="19" fill="none"><rect x="3.5" y="4.5" width="17" height="15" rx="2" stroke="currentColor" stroke-width="1.75"/><path d="M3.5 9.5H20.5M10 9.5V19.5" stroke="currentColor" stroke-width="1.75"/></svg>
            </span>
        </div>
        <div class="dash-stat-value"><?= e($metrics['sections_total']) ?></div>
        <div class="dash-stat-note"><?= e($metrics['active_sections']) ?> active</div>
    </a>

    <a class="dash-stat-card" href="/admin/tables/index.php">
        <div class="dash-stat-top">
            <span class="dash-stat-label">Work Tables</span>
            <span class="dash-stat-icon tone-slate" aria-hidden="true">
                <svg viewBox="0 0 24 24" width="19" height="19" fill="none"><rect x="3.5" y="5" width="17" height="14" rx="1.5" stroke="currentColor" stroke-width="1.75"/><path d="M3.5 10H20.5M3.5 14.5H20.5M9.5 10V19" stroke="currentColor" stroke-width="1.75"/></svg>
            </span>
        </div>
        <div class="dash-stat-value"><?= e($metrics['tables_total']) ?></div>
        <div class="dash-stat-note"><?= e($metrics['active_tables']) ?> active workspaces</div>
    </a>

    <a class="dash-stat-card" href="/admin/staff/index.php">
        <div class="dash-stat-top">
            <span class="dash-stat-label">Staff Members</span>
            <span class="dash-stat-icon tone-indigo" aria-hidden="true">
                <svg viewBox="0 0 24 24" width="19" height="19" fill="none"><circle cx="9.5" cy="8.5" r="3.2" stroke="currentColor" stroke-width="1.75"/><path d="M3.5 19C4.4 15.8 6.8 14 9.5 14C12.2 14 14.6 15.8 15.5 19M16 11A2.5 2.5 0 1 0 16 6" stroke="currentColor" stroke-width="1.75" stroke-linecap="round"/></svg>
            </span>
        </div>
        <div class="dash-stat-value"><?= e($metrics['staff_total']) ?></div>
        <div class="dash-stat-note"><?= e($metrics['active_staff']) ?> active employees</div>
    </a>

    <a class="dash-stat-card" href="/admin/users/index.php">
        <div class="dash-stat-top">
            <span class="dash-stat-label">User Accounts</span>
            <span class="dash-stat-icon tone-green" aria-hidden="true">
                <svg viewBox="0 0 24 24" width="19" height="19" fill="none"><circle cx="12" cy="8.5" r="3.5" stroke="currentColor" stroke-width="1.75"/><path d="M5 19.5C5.9 16 8.7 14 12 14C15.3 14 18.1 16 19 19.5" stroke="currentColor" stroke-width="1.75" stroke-linecap="round"/></svg>
            </span>
        </div>
        <div class="dash-stat-value"><?= e($metrics['users_total']) ?></div>
        <div class="dash-stat-note"><?= e($metrics['active_users']) ?> active accounts</div>
    </a>
</section>

<!-- Compact Quick Actions -->
<section class="dash-actions-card" aria-label="Quick Actions">
    <div class="dash-section-label">Quick Actions</div>
    <div class="dash-actions-grid">
        <a class="dash-action-btn" href="/admin/courts/index.php">
            <svg viewBox="0 0 24 24" width="17" height="17" fill="none" aria-hidden="true"><path d="M12 5V19M5 12H19" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
            <span>Add Court</span>
        </a>
        <a class="dash-action-btn" href="/admin/sections/index.php">
            <svg viewBox="0 0 24 24" width="17" height="17" fill="none" aria-hidden="true"><rect x="3.5" y="4.5" width="17" height="15" rx="2" stroke="currentColor" stroke-width="1.75"/><path d="M3.5 9.5H20.5" stroke="currentColor" stroke-width="1.75"/></svg>
            <span>Add Section</span>
        </a>
        <a class="dash-action-btn" href="/admin/tables/index.php">
            <svg viewBox="0 0 24 24" width="17" height="17" fill="none" aria-hidden="true"><rect x="3.5" y="5" width="17" height="14" rx="1.5" stroke="currentColor" stroke-width="1.75"/><path d="M3.5 10H20.5" stroke="currentColor" stroke-width="1.75"/></svg>
            <span>Add Work Table</span>
        </a>
        <a class="dash-action-btn" href="/admin/staff/index.php">
            <svg viewBox="0 0 24 24" width="17" height="17" fill="none" aria-hidden="true"><circle cx="10" cy="8.5" r="3.2" stroke="currentColor" stroke-width="1.75"/><path d="M4 19C5 15.8 7.3 14 10 14C12.7 14 15 15.8 16 19M18.5 8V14M15.5 11H21.5" stroke="currentColor" stroke-width="1.75" stroke-linecap="round"/></svg>
            <span>Add Staff</span>
        </a>
        <a class="dash-action-btn" href="/admin/users/index.php">
            <svg viewBox="0 0 24 24" width="17" height="17" fill="none" aria-hidden="true"><circle cx="12" cy="8.5" r="3.5" stroke="currentColor" stroke-width="1.75"/><path d="M5 19.5C5.9 16 8.7 14 12 14C15.3 14 18.1 16 19 19.5" stroke="currentColor" stroke-width="1.75" stroke-linecap="round"/></svg>
            <span>Create User</span>
        </a>
        <a class="dash-action-btn" href="/admin/roles/assignments.php">
            <svg viewBox="0 0 24 24" width="17" height="17" fill="none" aria-hidden="true"><path d="M4 8.5H17.5M14 5L17.5 8.5L14 12M20 15.5H6.5M10 12L6.5 15.5L10 19" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"/></svg>
            <span>Assign Access</span>
        </a>
    </div>
</section>

<!-- Two-Column Overview -->
<div class="dash-two-col">
    <section class="dash-panel" aria-labelledby="court-overview-title">
        <div class="dash-panel-head">
            <h2 class="dash-panel-title" id="court-overview-title">Court Configuration Overview</h2>
            <a class="btn btn-secondary btn-sm" href="/admin/courts/index.php">View All Courts</a>
        </div>
        <div class="dash-panel-body">
            <?php if (count($courtOverview) === 0): ?>
                <div class="empty-state">
                    <p class="empty-state-title">No courts configured yet</p>
                    <p>Use Court Management to add official courts under Salem District Judiciary.</p>
                </div>
            <?php else: ?>
                <div class="table-responsive dash-desktop-table">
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

                <div class="dash-mobile-list">
                    <?php foreach ($courtOverview as $court): ?>
                        <div class="dash-mcard">
                            <div class="dash-mcard-head">
                                <a href="/admin/courts/index.php?view=<?= e($court['court_id']) ?>"><strong><?= e($court['court_name']) ?></strong></a>
                                <span class="badge <?= $court['is_active'] ? 'badge-active' : 'badge-inactive' ?>">
                                    <?= $court['is_active'] ? 'Active' : 'Inactive' ?>
                                </span>
                            </div>
                            <div class="dash-mcard-grid">
                                <span>Code: <strong class="mono"><?= e($court['court_code']) ?></strong></span>
                                <span>Sections: <strong><?= e($court['section_count']) ?></strong></span>
                                <span>Tables: <strong><?= e($court['table_count']) ?></strong></span>
                                <span>Staff: <strong><?= e($court['assigned_users']) ?></strong></span>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </section>

    <section class="dash-panel" aria-labelledby="account-summary-title">
        <div class="dash-panel-head">
            <h2 class="dash-panel-title" id="account-summary-title">Account Status Summary</h2>
            <a class="btn btn-secondary btn-sm" href="/admin/users/index.php">User Directory</a>
        </div>
        <div class="dash-panel-body">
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

<!-- Recent Administrative Activities -->
<section class="dash-panel" aria-labelledby="recent-activity-title">
    <div class="dash-panel-head">
        <h2 class="dash-panel-title" id="recent-activity-title">Recent Administrative Activities</h2>
        <a class="btn btn-secondary btn-sm" href="/admin/audit/index.php">View All Audit Logs</a>
    </div>
    <div class="dash-panel-body">
        <?php if (count($recentAudits) === 0): ?>
            <div class="empty-state">
                <p class="empty-state-title">No administrative audit entries yet</p>
                <p>Administrative actions and sign-in events will appear here.</p>
            </div>
        <?php else: ?>
            <div class="table-responsive dash-desktop-table">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Timestamp (IST)</th>
                            <th>Performed By</th>
                            <th>Module</th>
                            <th>Action</th>
                            <th>Target</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($recentAudits as $log): ?>
                            <?php
                            $after = !empty($log['after_state']) ? json_decode((string) $log['after_state'], true) : [];
                            $resultText = is_array($after) && isset($after['result']) ? (string) $after['result'] : 'RECORDED';
                            ?>
                            <tr>
                                <td class="mono"><?= e($formatIst((string) $log['occurred_at'])) ?></td>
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

            <div class="dash-mobile-list">
                <?php foreach ($recentAudits as $log): ?>
                    <?php
                    $after = !empty($log['after_state']) ? json_decode((string) $log['after_state'], true) : [];
                    $resultText = is_array($after) && isset($after['result']) ? (string) $after['result'] : 'RECORDED';
                    ?>
                    <div class="dash-mcard">
                        <div class="dash-mcard-head">
                            <strong><?= e($log['action_type']) ?></strong>
                            <span class="badge badge-gold"><?= e($resultText) ?></span>
                        </div>
                        <div class="dash-mcard-grid">
                            <span>By: <strong><?= e($log['actor_username'] ?? 'anonymous') ?></strong></span>
                            <span>Module: <strong><?= e($log['module_code']) ?></strong></span>
                            <span>Target: <strong class="mono"><?= e($log['target_table'] . '#' . $log['target_record_id']) ?></strong></span>
                            <span>Time: <strong class="mono"><?= e($formatIst((string) $log['occurred_at'])) ?></strong></span>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</section>
<?php
AdminLayout::end();

<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/includes/auth/SessionManager.php';
require_once dirname(__DIR__) . '/includes/validation/Validator.php';
require_once dirname(__DIR__) . '/includes/services/AuditService.php';
require_once dirname(__DIR__) . '/includes/auth/AuthService.php';
require_once dirname(__DIR__) . '/includes/middleware/AccessControl.php';
require_once dirname(__DIR__) . '/includes/services/OrganisationService.php';
require_once dirname(__DIR__) . '/includes/services/WorkspaceScopeService.php';
require_once dirname(__DIR__) . '/includes/workspace/WorkspaceNav.php';
require_once dirname(__DIR__) . '/includes/layout/WorkspaceLayout.php';

jt_send_security_headers();
$pdo = jt_db();
$authUser = AccessControl::requireActiveWorkspace($pdo, 'COMMON_FILING_STAFF', 'COMMON_FILING');

$active = $authUser['active_assignment'];
$cfSectionId = (int) $active['section_id'];

$commonFiling = OrganisationService::getCommonFilingSection($pdo);
$metrics = WorkspaceScopeService::getCommonFilingMetrics($pdo, $cfSectionId);
$courtsPreview = WorkspaceScopeService::listActiveCourtDestinations($pdo, '', '', 1, 10);
$cfTables = WorkspaceScopeService::listCommonFilingWorkTables($pdo, $cfSectionId);

WorkspaceLayout::begin('Common Filing Dashboard', 'dashboard', $authUser, WorkspaceNav::filingNav($authUser), [
    ['label' => 'Dashboard', 'href' => null],
]);
?>
<div class="page-header">
    <div>
        <h1 class="page-title"><?= e($commonFiling['section_name'] ?? 'Common Filing Section') ?></h1>
        <p class="page-subtitle">
            District-Level Filing Intake &amp; Dispatch Scope &middot;
            <span class="mono"><?= e($commonFiling['section_code'] ?? 'DIST-COMMON-FILING') ?></span>
            <?php if (!empty($active['table_name'])): ?>
                &middot; Assigned Desk: <strong><?= e($active['table_name']) ?></strong> (<span class="mono"><?= e($active['table_code']) ?></span>)
            <?php endif; ?>
        </p>
    </div>
    <span class="badge badge-gold">DISTRICT COMMON FILING</span>
</div>

<section class="stats-grid" aria-label="Common Filing Scope Summary">
    <article class="stat-card">
        <div class="stat-label">Available Courts</div>
        <div class="stat-value"><?= e($metrics['active_courts']) ?></div>
        <div class="stat-note">Active court destinations configured</div>
    </article>

    <article class="stat-card">
        <div class="stat-label">Common Filing Tables</div>
        <div class="stat-value"><?= e($metrics['cf_tables_active']) ?></div>
        <div class="stat-note"><?= e($metrics['cf_tables_total']) ?> configured filing desks</div>
    </article>

    <article class="stat-card">
        <div class="stat-label">Common Filing Staff</div>
        <div class="stat-value"><?= e($metrics['cf_active_staff']) ?></div>
        <div class="stat-note">Active assigned filing personnel</div>
    </article>

    <article class="stat-card">
        <div class="stat-label">Assigned Desk</div>
        <div class="stat-value" style="font-size: 1.15rem;"><?= e(!empty($active['table_name']) ? $active['table_name'] : 'Section-Wide') ?></div>
        <div class="stat-note"><?= e($authUser['full_name']) ?></div>
    </article>
</section>

<div class="two-col-panels">
    <section class="panel" aria-labelledby="cf-dest-courts-title">
        <div class="panel-header">
            <h2 class="panel-title" id="cf-dest-courts-title">Active Court Destinations</h2>
            <a class="btn btn-secondary btn-sm" href="/filing/courts.php">View All Courts</a>
        </div>
        <div class="panel-body">
            <?php if (count($courtsPreview['rows']) === 0): ?>
                <div class="empty-state">
                    <p class="empty-state-title">No active courts configured</p>
                    <p>Active courts configured by Super Administration will appear here as destination options.</p>
                </div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="data-table">
                        <thead><tr><th>Order</th><th>Court Code</th><th>Court Name</th><th>Category</th></tr></thead>
                        <tbody>
                            <?php foreach ($courtsPreview['rows'] as $c): ?>
                                <tr>
                                    <td><?= e($c['display_order']) ?></td>
                                    <td class="mono"><?= e($c['court_code']) ?></td>
                                    <td><strong><?= e($c['court_name']) ?></strong></td>
                                    <td><?= e($c['court_category']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </section>

    <section class="panel" aria-labelledby="cf-tables-panel">
        <div class="panel-header">
            <h2 class="panel-title" id="cf-tables-panel">Common Filing Work Tables</h2>
            <a class="btn btn-secondary btn-sm" href="/filing/overview.php">Overview</a>
        </div>
        <div class="panel-body">
            <?php if (count($cfTables) === 0): ?>
                <div class="empty-state">
                    <p class="empty-state-title">No work tables configured under Common Filing</p>
                </div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="data-table">
                        <thead><tr><th>Table Code</th><th>Table Name</th><th>Status</th></tr></thead>
                        <tbody>
                            <?php foreach ($cfTables as $tbl): ?>
                                <tr>
                                    <td class="mono"><?= e($tbl['table_code']) ?></td>
                                    <td><strong><?= e($tbl['table_name']) ?></strong></td>
                                    <td><span class="badge badge-active">Active</span></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
            <p class="form-help" style="margin-top: 14px;">
                Case registration and initial sealing dispatch workflows for Common Filing Section will be enabled in the next operational phase.
            </p>
        </div>
    </section>
</div>
<?php
WorkspaceLayout::end();

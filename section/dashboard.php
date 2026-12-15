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
$authUser = AccessControl::requireActiveWorkspace($pdo, 'SECTION_STAFF', 'SECTION');

$active = $authUser['active_assignment'];
$courtId = (int) $active['court_id'];
$sectionId = (int) $active['section_id'];

$section = WorkspaceScopeService::getScopedCourtSection($pdo, $courtId, $sectionId);
$tablesPage = WorkspaceScopeService::listSectionTablesPaginated($pdo, $courtId, $sectionId, '', '', 1, 10);
$activeTablesCount = WorkspaceScopeService::listSectionTablesPaginated($pdo, $courtId, $sectionId, '', 'active', 1, 1)['total'];
$staffPage = WorkspaceScopeService::listSectionStaffPaginated($pdo, $sectionId, '', 1, 10);
$subUnits = WorkspaceScopeService::listSectionSubUnits($pdo, $sectionId);
$canViewAudit = AccessControl::hasPermission($authUser, 'AUDIT_VIEW_REPORTS');
$recentActivity = $canViewAudit
    ? WorkspaceScopeService::getScopedActivityLogs($pdo, $active, '', '', 1, 8)['rows']
    : [];

$typeCapabilities = [
    'SEALING'        => 'Configured to receive initial case bundles dispatched from Common Filing Section and forward verified bundles to Scrutiny.',
    'SCRUTINY'       => 'Configured for filing verification, permanent case number assignment, inter-court transfers, and PDJ/CJM transmissions.',
    'BENCH_CLERK'    => 'Configured as the central working custody hub for court hearings, Copy/Steno/Miscellaneous routing, and requisitions.',
    'COPY'           => 'Configured to track individual document copy requests and return original documents to the Bench Clerk.',
    'STENO'          => 'Configured for Civil Judgement, Crime Questioning, and Crime Judgement workflow routing.',
    'MISCELLANEOUS'  => 'Configured for court-specific miscellaneous workflows, ADR referrals, and perusal coordination.',
    'COURT_HALL'     => 'Configured for active hearing and judicial sitting custody tracking.',
    'RECORD_SECTION' => 'Configured for structured archival record storage, retrieval, and disposed-case perusal handling.',
    'STORE_ROOM'     => 'Configured for physical storage room inventory, shelf placement, and case property management.',
];
$typeCode = (string) ($section['type_code'] ?? '');
$readinessText = $typeCapabilities[$typeCode] ?? 'Configured section workspace ready for future operational modules.';

WorkspaceLayout::begin('Section Staff Dashboard', 'dashboard', $authUser, WorkspaceNav::sectionNav($authUser), [
    ['label' => 'Dashboard', 'href' => null],
]);
?>
<div class="page-header">
    <div>
        <h1 class="page-title"><?= e($section['section_name'] ?? $active['section_name']) ?></h1>
        <p class="page-subtitle">
            <?= e($section['court_name'] ?? $active['court_name']) ?> &middot;
            <span class="mono"><?= e($section['section_code'] ?? $active['section_code']) ?></span> &middot;
            Type: <?= e($section['type_name'] ?? '') ?>
        </p>
    </div>
    <span class="badge <?= !empty($section['is_active']) ? 'badge-active' : 'badge-inactive' ?>">
        <?= !empty($section['is_active']) ? 'Section Active' : 'Section Inactive' ?>
    </span>
</div>

<section class="stats-grid" aria-label="Section Summary">
    <article class="stat-card">
        <div class="stat-label">Section Status</div>
        <div class="stat-value"><?= !empty($section['is_active']) ? 'Active' : 'Inactive' ?></div>
        <div class="stat-note"><?= e($section['type_name'] ?? '') ?></div>
    </article>

    <article class="stat-card">
        <div class="stat-label">Physical Work Tables</div>
        <div class="stat-value"><?= e($tablesPage['total']) ?></div>
        <div class="stat-note"><?= e($activeTablesCount) ?> active workspaces</div>
    </article>

    <article class="stat-card">
        <div class="stat-label">Assigned Staff</div>
        <div class="stat-value"><?= e($staffPage['total']) ?></div>
        <div class="stat-note">Active assignments in this section</div>
    </article>

    <article class="stat-card">
        <div class="stat-label">Section Sub-Units</div>
        <div class="stat-value"><?= e(count($subUnits)) ?></div>
        <div class="stat-note">Configured functional sub-units</div>
    </article>
</section>

<section class="panel" aria-labelledby="section-extension-title">
    <div class="panel-header">
        <h2 class="panel-title" id="section-extension-title">Section Operational Scope</h2>
        <span class="badge badge-gold"><?= e($typeCode) ?></span>
    </div>
    <div class="panel-body">
        <p><?= e($readinessText) ?></p>
        <p class="form-help" style="margin-top: 8px;">
            Operational case bundle, document QR, and dispatch/receipt actions for this section will be enabled in upcoming operational phases.
        </p>
    </div>
</section>

<div class="<?= $canViewAudit ? 'two-col-panels' : '' ?>">
    <section class="panel" aria-labelledby="section-tables-overview">
        <div class="panel-header">
            <h2 class="panel-title" id="section-tables-overview">Section Work Tables</h2>
            <a class="btn btn-secondary btn-sm" href="/section/tables.php">View All</a>
        </div>
        <div class="panel-body">
            <?php if (count($tablesPage['rows']) === 0): ?>
                <div class="empty-state">
                    <p class="empty-state-title">No physical work tables configured</p>
                    <p>No work tables are currently registered under this section.</p>
                </div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="data-table">
                        <thead><tr><th>Code</th><th>Work Table</th><th>Assigned Staff</th><th>Status</th></tr></thead>
                        <tbody>
                            <?php foreach ($tablesPage['rows'] as $tbl): ?>
                                <tr>
                                    <td class="mono"><?= e($tbl['table_code']) ?></td>
                                    <td><a href="/section/tables.php?view=<?= e($tbl['table_id']) ?>"><strong><?= e($tbl['table_name']) ?></strong></a></td>
                                    <td><?= e($tbl['assigned_users']) ?></td>
                                    <td><span class="badge <?= $tbl['is_active'] ? 'badge-active' : 'badge-inactive' ?>"><?= $tbl['is_active'] ? 'Active' : 'Inactive' ?></span></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </section>

    <?php if ($canViewAudit): ?>
        <section class="panel" aria-labelledby="section-recent-activity">
            <div class="panel-header">
                <h2 class="panel-title" id="section-recent-activity">Recent Section Activity</h2>
                <a class="btn btn-secondary btn-sm" href="/section/activity.php">View All</a>
            </div>
            <div class="panel-body">
                <?php if (count($recentActivity) === 0): ?>
                    <div class="empty-state">
                        <p class="empty-state-title">No recent section activity</p>
                        <p>Scoped activity recorded for this section will appear here.</p>
                    </div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="data-table">
                            <thead><tr><th>Timestamp (UTC)</th><th>Actor</th><th>Action</th></tr></thead>
                            <tbody>
                                <?php foreach ($recentActivity as $log): ?>
                                    <tr>
                                        <td class="mono"><?= e(substr((string) $log['occurred_at'], 0, 19)) ?></td>
                                        <td><?= e($log['actor_username'] ?? 'system') ?></td>
                                        <td><strong><?= e($log['action_type']) ?></strong></td>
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

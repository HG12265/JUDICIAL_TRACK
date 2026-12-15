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
require_once dirname(__DIR__) . '/includes/services/DocumentIndexService.php';
require_once dirname(__DIR__) . '/includes/services/CaseRegistrationService.php';
require_once dirname(__DIR__) . '/includes/services/QrCodeService.php';
require_once dirname(__DIR__) . '/includes/services/CustodyService.php';
require_once dirname(__DIR__) . '/includes/workspace/WorkspaceNav.php';
require_once dirname(__DIR__) . '/includes/layout/WorkspaceLayout.php';

jt_send_security_headers();
$pdo = jt_db();
$authUser = AccessControl::requireActiveWorkspace($pdo, 'COMMON_FILING_STAFF', 'COMMON_FILING');

$active = $authUser['active_assignment'];
$cfSectionId = (int) $active['section_id'];

$commonFiling = OrganisationService::getCommonFilingSection($pdo);
$orgMetrics = WorkspaceScopeService::getCommonFilingMetrics($pdo, $cfSectionId);
$caseMetrics = CaseRegistrationService::getDashboardMetrics($pdo, $cfSectionId);
$qrMetrics = QrCodeService::getDashboardQrMetrics($pdo, $cfSectionId);
$mvStats = CustodyService::getDashboardMovementStats($pdo, $authUser);
$recentCases = CaseRegistrationService::listRegisteredCases($pdo, $cfSectionId, [], 1, 8);
$courtsPreview = WorkspaceScopeService::listActiveCourtDestinations($pdo, '', '', 1, 8);

WorkspaceLayout::begin('Common Filing Dashboard', 'dashboard', $authUser, WorkspaceNav::filingNav($authUser), [
    ['label' => 'Dashboard', 'href' => null],
]);
?>
<div class="page-header">
    <div>
        <h1 class="page-title"><?= e($commonFiling['section_name'] ?? 'Common Filing Section') ?></h1>
        <p class="page-subtitle">
            District-Level Case Filing, Bundle &amp; Document Index Workspace &middot;
            <span class="mono"><?= e($commonFiling['section_code'] ?? 'DIST-COMMON-FILING') ?></span>
            <?php if (!empty($active['table_name'])): ?>
                &middot; Assigned Desk: <strong><?= e($active['table_name']) ?></strong> (<span class="mono"><?= e($active['table_code']) ?></span>)
            <?php endif; ?>
        </p>
    </div>
    <div class="table-actions">
        <a class="btn btn-primary" href="/filing/cases/create.php">+ Register New Case</a>
        <?php if (AccessControl::hasPermission($authUser, 'MOVEMENT_DISPATCH')): ?>
            <a class="btn btn-gold" href="/movement/dispatch.php">Dispatch (QR Scan)</a>
        <?php endif; ?>
        <?php if (AccessControl::hasPermission($authUser, 'MOVEMENT_RECEIVE')): ?>
            <a class="btn btn-secondary" href="/movement/receive.php">Receive (QR Scan)</a>
        <?php endif; ?>
        <a class="btn btn-secondary" href="/filing/cases/index.php">Registered Cases</a>
    </div>
</div>

<section class="stats-grid" aria-label="Common Filing Registration Statistics">
    <article class="stat-card">
        <div class="stat-label">Total Registered Cases</div>
        <div class="stat-value"><?= e($caseMetrics['total_cases']) ?></div>
        <div class="stat-note">Registered via Common Filing Section</div>
    </article>

    <article class="stat-card">
        <div class="stat-label">Registered Today (IST)</div>
        <div class="stat-value"><?= e($caseMetrics['registered_today']) ?></div>
        <div class="stat-note">Date: <?= e(CaseRegistrationService::todayKolkata()) ?></div>
    </article>

    <article class="stat-card">
        <div class="stat-label">Physical Bundles</div>
        <div class="stat-value"><?= e($caseMetrics['registered_bundles']) ?></div>
        <div class="stat-note">One physical bundle per case (Common Filing custody)</div>
    </article>

    <article class="stat-card">
        <div class="stat-label">Individual Documents</div>
        <div class="stat-value"><?= e($caseMetrics['registered_documents']) ?></div>
        <div class="stat-note">Indexed inside single case bundles</div>
    </article>

    <article class="stat-card">
        <div class="stat-label">Bundles &amp; Docs With QR</div>
        <div class="stat-value"><?= e($qrMetrics['bundles_with_qr']) ?> / <?= e($qrMetrics['docs_with_qr']) ?></div>
        <div class="stat-note">
            <?= e($qrMetrics['cases_awaiting_qr']) ?> cases awaiting bundle QR &middot;
            <?= e($qrMetrics['docs_awaiting_qr']) ?> docs pending QR
        </div>
    </article>

    <article class="stat-card">
        <div class="stat-label">Dispatched &mdash; In Transit</div>
        <div class="stat-value"><?= e($mvStats['dispatched_in_transit']) ?></div>
        <div class="stat-note"><?= e($mvStats['bundles_in_custody']) ?> bundles currently in Common Filing custody</div>
    </article>

    <article class="stat-card">
        <div class="stat-label">Incoming Files / Received</div>
        <div class="stat-value"><?= e($mvStats['incoming_count']) ?> / <?= e($mvStats['received_count']) ?></div>
        <div class="stat-note"><?= e($orgMetrics['active_courts']) ?> active courts configured</div>
    </article>
</section>

<section class="panel" aria-labelledby="recent-cases-title">
    <div class="panel-header">
        <h2 class="panel-title" id="recent-cases-title">Recently Registered Cases</h2>
        <div class="table-actions">
            <a class="btn btn-secondary btn-sm" href="/filing/documents/index.php">Document Index</a>
            <a class="btn btn-secondary btn-sm" href="/filing/cases/index.php">View All Cases &rarr;</a>
        </div>
    </div>
    <div class="panel-body">
        <?php if (count($recentCases['rows']) === 0): ?>
            <div class="empty-state">
                <p class="empty-state-title">No cases registered yet</p>
                <p>Use <a href="/filing/cases/create.php"><strong>Register New Case</strong></a> to record a temporary case number, physical bundle, and initial document index.</p>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Temp Case No.</th>
                            <th>Case Type</th>
                            <th>Filing Date</th>
                            <th>Intended Destination</th>
                            <th>Bundle Ref</th>
                            <th>Documents</th>
                            <th>Status</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($recentCases['rows'] as $row): ?>
                            <tr>
                                <td class="mono"><strong><?= e($row['temporary_case_number']) ?></strong></td>
                                <td><?= e(CaseRegistrationService::SUPPORTED_CASE_TYPES[$row['case_type']] ?? $row['case_type']) ?></td>
                                <td class="mono"><?= e($row['filing_date']) ?></td>
                                <td>
                                    <?= e($row['destination_court_name']) ?>
                                    <?php if (!empty($row['destination_sealing_name'])): ?>
                                        <div class="form-help">&rarr; <?= e($row['destination_sealing_name']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td class="mono"><?= e($row['bundle_reference_number']) ?></td>
                                <td><?= e($row['document_count']) ?></td>
                                <td><span class="badge badge-gold"><?= e($row['current_movement_status']) ?></span></td>
                                <td><a class="btn btn-secondary btn-sm" href="/filing/cases/view.php?id=<?= e($row['case_id']) ?>">View Details</a></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</section>

<section class="panel" aria-labelledby="cf-dest-courts-title">
    <div class="panel-header">
        <h2 class="panel-title" id="cf-dest-courts-title">Active Destination Courts</h2>
        <a class="btn btn-secondary btn-sm" href="/filing/courts.php">Full Court Directory &rarr;</a>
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
<?php
WorkspaceLayout::end();

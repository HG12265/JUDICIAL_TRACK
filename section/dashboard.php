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
require_once dirname(__DIR__) . '/includes/services/SealingService.php';
require_once dirname(__DIR__) . '/includes/services/ScrutinyService.php';
require_once dirname(__DIR__) . '/includes/services/BenchClerkService.php';
require_once dirname(__DIR__) . '/includes/services/CopyDocumentService.php';
require_once dirname(__DIR__) . '/includes/services/CourtTransferService.php';
require_once dirname(__DIR__) . '/includes/services/StorageService.php';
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
$mvStats = CustodyService::getDashboardMovementStats($pdo, $authUser);
$canViewAudit = AccessControl::hasPermission($authUser, 'AUDIT_VIEW_REPORTS');
$recentActivity = $canViewAudit
    ? WorkspaceScopeService::getScopedActivityLogs($pdo, $active, '', '', 1, 8)['rows']
    : [];

$typeCapabilities = [
    'SEALING'        => 'Configured to receive initial case bundles dispatched from Common Filing Section and forward verified bundles to Scrutiny.',
    'SCRUTINY'       => 'Configured for filing verification, permanent case number assignment, inter-court transfers, and PDJ/CJM transmissions.',
    'BENCH_CLERK'    => 'Configured as the central working custody hub for court hearings, Copy/Steno/Miscellaneous routing, and requisitions.',
    'COPY'           => 'Configured to track individual document copy requests and return original documents to the Bench Clerk.',
    'STENO'          => 'Configured to receive physical case bundles via QR scan and return them to the concerned Bench Clerk.',
    'MISCELLANEOUS'  => 'Configured for court-specific miscellaneous workflows, ADR referrals, and perusal coordination.',
    'COURT_HALL'     => 'Configured as a physical destination to receive case bundles via QR scan and return them to the concerned Bench Clerk.',
    'RECORD_SECTION' => 'Configured for structured archival record storage, retrieval, and disposed-case perusal handling.',
    'STORE_ROOM'     => 'Configured for physical storage room inventory, shelf placement, and case property management.',
];
$typeCode = (string) ($section['type_code'] ?? '');
$sealStats = $typeCode === 'SEALING' ? SealingService::getSealingDashboardStats($pdo, $authUser) : null;
$scrutStats = $typeCode === 'SCRUTINY' ? ScrutinyService::getScrutinyDashboardStats($pdo, $authUser) : null;
$scrutTransferStats = $typeCode === 'SCRUTINY' ? CourtTransferService::getScrutinyTransferStats($pdo, $authUser) : null;
$benchStats = $typeCode === 'BENCH_CLERK' ? BenchClerkService::getBenchClerkDashboardStats($pdo, $authUser) : null;
$copyStats = $typeCode === 'COPY' ? CopyDocumentService::getCopyDashboardStats($pdo, $authUser) : null;
$isStorageSec = StorageLocationService::isStorageSectionType($typeCode);
$storageStats = $isStorageSec ? StorageService::getStorageDashboardStats($pdo, $authUser) : null;
$isCourtHall = $typeCode === 'COURT_HALL';
$isSteno = $typeCode === 'STENO';
$isWorkflowStage = in_array($typeCode, ['SEALING', 'SCRUTINY', 'BENCH_CLERK', 'COURT_HALL', 'COPY', 'STENO'], true);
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
    <div class="table-actions">
        <?php if (AccessControl::hasPermission($authUser, 'MOVEMENT_RECEIVE')): ?>
            <a class="btn btn-gold btn-sm" href="/movement/receive.php"><?= ($isCourtHall || $isSteno || $copyStats !== null) ? 'Receive' : ($isWorkflowStage ? 'Receive File' : 'Receive (QR Scan)') ?></a>
        <?php endif; ?>
        <?php if (AccessControl::hasPermission($authUser, 'MOVEMENT_DISPATCH')): ?>
            <a class="btn btn-primary btn-sm" href="/movement/dispatch.php"><?= ($isCourtHall || $isSteno || $copyStats !== null) ? 'Dispatch' : ($isWorkflowStage ? 'Dispatch File' : 'Dispatch (QR Scan)') ?></a>
        <?php endif; ?>
        <span class="badge <?= !empty($section['is_active']) ? 'badge-active' : 'badge-inactive' ?>">
            <?= !empty($section['is_active']) ? 'Section Active' : 'Section Inactive' ?>
        </span>
    </div>
</div>

<?php if ($sealStats !== null): ?>
    <?php if ($sealStats['legacy_unsealed_count'] > 0): ?>
        <div class="alert alert-warning" role="status">
            <strong>Legacy Unsealed Review:</strong> <?= e($sealStats['legacy_unsealed_count']) ?> bundle(s) received prior to Phase 08 do not have a sealing completion record. Inspect them under <a href="/sealing/pending.php">Pending Sealing</a>.
        </div>
    <?php endif; ?>

    <section class="stats-grid" aria-label="Sealing Section Summary">
        <article class="stat-card">
            <div class="stat-label">Incoming Files</div>
            <div class="stat-value"><?= e($mvStats['incoming_count']) ?></div>
            <div class="stat-note">Pending QR receipt scan</div>
        </article>

        <article class="stat-card">
            <div class="stat-label">Pending Sealing</div>
            <div class="stat-value"><?= e($sealStats['pending_sealing_count']) ?></div>
            <div class="stat-note">Received and awaiting Mark Sealed</div>
        </article>

        <article class="stat-card">
            <div class="stat-label">Sealed &mdash; Ready for Dispatch</div>
            <div class="stat-value"><?= e($sealStats['sealed_ready_count']) ?></div>
            <div class="stat-note">Prepared to scan &amp; dispatch to Scrutiny</div>
        </article>

        <article class="stat-card">
            <div class="stat-label">Outgoing &mdash; In Transit</div>
            <div class="stat-value"><?= e($sealStats['sealed_in_transit_count']) ?></div>
            <div class="stat-note"><?= e($sealStats['sealed_total_count']) ?> total sealed &middot; <?= e($mvStats['dispatched_in_transit']) ?> active outgoing</div>
        </article>
    </section>

    <section class="panel" aria-labelledby="section-extension-title">
        <div class="panel-header">
            <h2 class="panel-title" id="section-extension-title">Sealing Section Operations</h2>
            <span class="badge badge-gold">SEALING WORKFLOW</span>
        </div>
        <div class="panel-body">
            <p>Workflow: <strong>Receive</strong> (scan arriving Common Filing bundle QR) &rarr; <strong>Mark Sealed</strong> &rarr; <strong>Dispatch</strong> (scan sealed bundle QR to Scrutiny).</p>
            <div class="table-actions" style="margin-top: 10px;">
                <a class="btn btn-secondary btn-sm" href="/movement/incoming.php">Incoming Files (<?= e($mvStats['incoming_count']) ?>)</a>
                <a class="btn btn-primary btn-sm" href="/sealing/pending.php">Pending Sealing (<?= e($sealStats['pending_sealing_count']) ?>)</a>
                <a class="btn btn-secondary btn-sm" href="/sealing/sealed.php">Sealed Bundles (<?= e($sealStats['sealed_total_count']) ?>)</a>
                <a class="btn btn-secondary btn-sm" href="/movement/dispatched.php">Dispatched Files</a>
                <a class="btn btn-secondary btn-sm" href="/movement/history.php">Movement History</a>
            </div>
        </div>
    </section>
<?php elseif ($scrutStats !== null): ?>
    <?php if ($scrutStats['discrepancy_open_count'] > 0): ?>
        <div class="alert alert-warning" role="status">
            <strong>Open Discrepancies:</strong> <?= e($scrutStats['discrepancy_open_count']) ?> case bundle(s) currently have open verification discrepancies requiring resolution before permanent number assignment and dispatch.
            Inspect them under <a href="/scrutiny/pending.php">Pending Scrutiny</a>.
        </div>
    <?php endif; ?>

    <section class="stats-grid" aria-label="Scrutiny Section Summary">
        <article class="stat-card">
            <div class="stat-label">Incoming Files</div>
            <div class="stat-value"><?= e($mvStats['incoming_count']) ?></div>
            <div class="stat-note">Sealed arrivals pending QR receipt</div>
        </article>

        <article class="stat-card">
            <div class="stat-label">Pending Scrutiny</div>
            <div class="stat-value"><?= e($scrutStats['pending_scrutiny_count']) ?></div>
            <div class="stat-note"><?= e($scrutStats['discrepancy_open_count']) ?> with open discrepancies</div>
        </article>

        <article class="stat-card">
            <div class="stat-label">Completed Scrutiny</div>
            <div class="stat-value"><?= e($scrutStats['completed_scrutiny_count']) ?></div>
            <div class="stat-note">Verified &amp; assigned permanent numbers</div>
        </article>

        <article class="stat-card">
            <div class="stat-label">Ready for Dispatch</div>
            <div class="stat-value"><?= e($scrutStats['ready_for_dispatch_count']) ?></div>
            <div class="stat-note">Verified bundles awaiting Bench Clerk dispatch</div>
        </article>

        <article class="stat-card">
            <div class="stat-label">Outgoing &mdash; In Transit</div>
            <div class="stat-value"><?= e($scrutStats['outgoing_in_transit_count']) ?></div>
            <div class="stat-note"><?= e($mvStats['dispatched_in_transit']) ?> active outgoing movements</div>
        </article>
    </section>

    <section class="panel" aria-labelledby="section-extension-title">
        <div class="panel-header">
            <h2 class="panel-title" id="section-extension-title">Scrutiny (Sheristadar) Operations</h2>
            <span class="badge badge-gold">SCRUTINY WORKFLOW</span>
        </div>
        <div class="panel-body">
            <p>Workflow: <strong>Receive</strong> (scan arriving sealed bundle QR) &rarr; <strong>Verify Documents &amp; Assign Permanent Case Number</strong> &rarr; <strong>Dispatch</strong> (scan verified bundle QR to Bench Clerk Section).</p>
            <div class="table-actions" style="margin-top: 10px;">
                <a class="btn btn-secondary btn-sm" href="/movement/incoming.php">Incoming Files (<?= e($mvStats['incoming_count']) ?>)</a>
                <a class="btn btn-primary btn-sm" href="/scrutiny/pending.php">Pending Scrutiny (<?= e($scrutStats['pending_scrutiny_count']) ?>)</a>
                <a class="btn btn-secondary btn-sm" href="/scrutiny/completed.php">Completed Scrutiny (<?= e($scrutStats['completed_scrutiny_count']) ?>)</a>
                <a class="btn btn-secondary btn-sm" href="/movement/dispatched.php">Dispatched Files</a>
                <a class="btn btn-secondary btn-sm" href="/movement/history.php">Movement History</a>
            </div>
        </div>
    </section>

    <section class="panel" aria-labelledby="scrutiny-transfers-panel-title">
        <div class="panel-header">
            <h2 class="panel-title" id="scrutiny-transfers-panel-title">Court Transfers</h2>
            <a class="btn btn-secondary btn-sm" href="/transfers/index.php">Transfer History</a>
        </div>
        <div class="panel-body">
            <div class="stats-grid" style="margin-bottom: 0;">
                <article class="stat-card">
                    <div class="stat-label">Ready for Court Transfer</div>
                    <div class="stat-value"><?= e($scrutTransferStats['ready_for_transfer'] ?? 0) ?></div>
                    <div class="stat-note"><a href="/scrutiny/transfers.php?queue=READY">Open queue</a></div>
                </article>
                <article class="stat-card">
                    <div class="stat-label">Incoming Court Transfers</div>
                    <div class="stat-value"><?= e($scrutTransferStats['incoming_transfers'] ?? 0) ?></div>
                    <div class="stat-note"><a href="/movement/incoming.php">Receive (QR)</a></div>
                </article>
                <article class="stat-card">
                    <div class="stat-label">Pending Transfer Verification</div>
                    <div class="stat-value"><?= e($scrutTransferStats['pending_verification'] ?? 0) ?></div>
                    <div class="stat-note"><a href="/scrutiny/transfers.php?queue=PENDING_VERIFICATION">Verify bundles</a></div>
                </article>
                <article class="stat-card">
                    <div class="stat-label">Verified Transfers Ready</div>
                    <div class="stat-value"><?= e($scrutTransferStats['verified_ready'] ?? 0) ?></div>
                    <div class="stat-note"><a href="/scrutiny/transfers.php?queue=VERIFIED">Dispatch to Bench</a></div>
                </article>
            </div>
        </div>
    </section>
<?php elseif ($benchStats !== null): ?>
    <section class="stats-grid" aria-label="Bench Clerk Summary">
        <article class="stat-card">
            <div class="stat-label">Active Cases</div>
            <div class="stat-value"><?= e($benchStats['active_cases_count']) ?></div>
            <div class="stat-note">Assigned working responsibility cases</div>
        </article>

        <article class="stat-card">
            <div class="stat-label">In My Custody</div>
            <div class="stat-value"><?= e($benchStats['in_my_custody_count']) ?></div>
            <div class="stat-note">Physical bundles currently at desk</div>
        </article>

        <article class="stat-card">
            <div class="stat-label">Temporarily Issued</div>
            <div class="stat-value"><?= e($benchStats['temporarily_issued_count']) ?></div>
            <div class="stat-note">Issued to Court Hall / awaiting return</div>
        </article>

        <article class="stat-card">
            <div class="stat-label">Incoming Files</div>
            <div class="stat-value"><?= e($mvStats['incoming_count']) ?></div>
            <div class="stat-note">Scrutiny arrivals &amp; pending returns</div>
        </article>
    </section>

    <section class="panel" aria-labelledby="section-extension-title">
        <div class="panel-header">
            <h2 class="panel-title" id="section-extension-title">Bench Clerk Working Custody Operations</h2>
            <span class="badge badge-gold">CENTRAL WORKING HUB</span>
        </div>
        <div class="panel-body">
            <p>Workflow: <strong>Receive</strong> (from Scrutiny or Court Hall return) &rarr; <strong>Manage Active Cases</strong> &rarr; <strong>Dispatch</strong> (issue bundle QR temporarily to Court Hall or return acknowledgement).</p>
            <div class="table-actions" style="margin-top: 10px;">
                <a class="btn btn-primary btn-sm" href="/bench/cases.php">My Cases (<?= e($benchStats['active_cases_count']) ?>)</a>
                <a class="btn btn-secondary btn-sm" href="/bench/custody.php">In My Custody (<?= e($benchStats['in_my_custody_count']) ?>)</a>
                <a class="btn btn-secondary btn-sm" href="/bench/issues.php">Temporary Issues (<?= e($benchStats['temporarily_issued_count']) ?>)</a>
                <a class="btn btn-secondary btn-sm" href="/movement/incoming.php">Incoming Files (<?= e($mvStats['incoming_count']) ?>)</a>
                <a class="btn btn-secondary btn-sm" href="/movement/history.php">Movement History</a>
            </div>
        </div>
    </section>
<?php elseif ($storageStats !== null): ?>
    <section class="stats-grid" aria-label="Storage Section Summary">
        <article class="stat-card">
            <div class="stat-label">Incoming Files</div>
            <div class="stat-value"><?= e($storageStats['incoming_count']) ?></div>
            <div class="stat-note">Pending QR receipt scan</div>
        </article>
        <article class="stat-card">
            <div class="stat-label">Pending Storage Location</div>
            <div class="stat-value"><?= e($storageStats['pending_storage_count']) ?></div>
            <div class="stat-note">Received, awaiting shelf placement</div>
        </article>
        <article class="stat-card">
            <div class="stat-label">Stored Bundles</div>
            <div class="stat-value"><?= e($storageStats['stored_bundles_count']) ?></div>
            <div class="stat-note">Assigned active storage location</div>
        </article>
        <article class="stat-card">
            <div class="stat-label">Dispatched Files in Transit</div>
            <div class="stat-value"><?= e($storageStats['dispatched_in_transit']) ?></div>
            <div class="stat-note">Retrieved bundles awaiting receipt</div>
        </article>
    </section>

    <section class="panel" aria-labelledby="storage-ops-title">
        <div class="panel-header">
            <h2 class="panel-title" id="storage-ops-title">Physical Bundle Storage Operations</h2>
            <span class="badge badge-gold"><?= e($typeCode === 'STORE_ROOM' ? 'STORE ROOM' : 'RECORD SECTION') ?></span>
        </div>
        <div class="panel-body">
            <div class="table-actions">
                <a class="btn btn-gold btn-sm" href="/movement/receive.php">Receive</a>
                <a class="btn btn-primary btn-sm" href="/movement/dispatch.php">Dispatch</a>
                <a class="btn btn-secondary btn-sm" href="/storage/stored.php">Search Stored Bundles</a>
                <a class="btn btn-secondary btn-sm" href="/storage/pending.php">Pending Storage (<?= e($storageStats['pending_storage_count']) ?>)</a>
                <a class="btn btn-secondary btn-sm" href="/storage/locations.php">Storage Locations</a>
                <a class="btn btn-secondary btn-sm" href="/storage/retrieved.php">Retrieved Bundles</a>
            </div>
        </div>
    </section>
<?php elseif ($copyStats !== null): ?>
    <section class="stats-grid" aria-label="Copy Section Document Movement Summary">
        <article class="stat-card">
            <div class="stat-label">Incoming Documents</div>
            <div class="stat-value"><?= e($copyStats['incoming_docs_count']) ?></div>
            <div class="stat-note">Pending individual document QR receipt</div>
        </article>

        <article class="stat-card">
            <div class="stat-label">Documents in Current Custody</div>
            <div class="stat-value"><?= e($copyStats['custody_docs_count']) ?></div>
            <div class="stat-note">Individual documents currently held here</div>
        </article>

        <article class="stat-card">
            <div class="stat-label">Dispatched Documents in Transit</div>
            <div class="stat-value"><?= e($copyStats['dispatched_docs_count']) ?></div>
            <div class="stat-note">Return dispatches awaiting Bench Clerk receipt</div>
        </article>
    </section>

    <section class="panel" aria-labelledby="section-extension-title">
        <div class="panel-header">
            <h2 class="panel-title" id="section-extension-title">Physical Document Movement</h2>
            <span class="badge badge-gold">COPY SECTION TRACKING</span>
        </div>
        <div class="panel-body">
            <p>Workflow: <strong>Receive</strong> (scan incoming document QR) &rarr; <strong>Hold in Current Custody</strong> &rarr; <strong>Dispatch</strong> (scan document QR back to concerned Bench Clerk).</p>
            <div class="table-actions" style="margin-top: 10px;">
                <a class="btn btn-secondary btn-sm" href="/movement/incoming.php">Incoming Files (<?= e($copyStats['incoming_docs_count']) ?>)</a>
                <a class="btn btn-primary btn-sm" href="/movement/custody.php">In My Custody (<?= e($copyStats['custody_docs_count']) ?>)</a>
                <a class="btn btn-secondary btn-sm" href="/movement/dispatched.php">Dispatched Files</a>
                <a class="btn btn-secondary btn-sm" href="/movement/history.php">Movement History</a>
            </div>
        </div>
    </section>
<?php elseif ($isCourtHall || $isSteno): ?>
    <section class="stats-grid" aria-label="<?= $isSteno ? 'Steno Section Physical Movement Summary' : 'Court Hall Physical Movement Summary' ?>">
        <article class="stat-card">
            <div class="stat-label">Incoming Files</div>
            <div class="stat-value"><?= e($mvStats['incoming_count']) ?></div>
            <div class="stat-note">Pending QR receipt scan</div>
        </article>

        <article class="stat-card">
            <div class="stat-label">Files in Current Custody</div>
            <div class="stat-value"><?= e($mvStats['bundles_in_custody']) ?></div>
            <div class="stat-note">Physical bundles currently held here</div>
        </article>

        <article class="stat-card">
            <div class="stat-label">Dispatched Files in Transit</div>
            <div class="stat-value"><?= e($mvStats['dispatched_in_transit']) ?></div>
            <div class="stat-note">Outgoing dispatches awaiting receipt scan</div>
        </article>
    </section>

    <section class="panel" aria-labelledby="section-extension-title">
        <div class="panel-header">
            <h2 class="panel-title" id="section-extension-title">Physical File Movement</h2>
            <span class="badge badge-gold"><?= $isSteno ? 'STENO TRACKING' : 'QR CUSTODY TRACKING' ?></span>
        </div>
        <div class="panel-body">
            <?php if ($isSteno): ?>
                <p>Physical case bundle tracking only.</p>
            <?php endif; ?>
            <p>Workflow: <strong>Receive</strong> (scan arriving bundle QR) &rarr; <strong>Hold in Current Custody</strong> &rarr; <strong>Dispatch</strong> (scan bundle QR back to the concerned Bench Clerk).</p>
            <div class="table-actions" style="margin-top: 10px;">
                <a class="btn btn-secondary btn-sm" href="/movement/incoming.php">Incoming Files (<?= e($mvStats['incoming_count']) ?>)</a>
                <a class="btn btn-primary btn-sm" href="/movement/custody.php">In My Custody (<?= e($mvStats['bundles_in_custody']) ?>)</a>
                <a class="btn btn-secondary btn-sm" href="/movement/dispatched.php">Dispatched Files</a>
                <a class="btn btn-secondary btn-sm" href="/movement/history.php">Movement History</a>
            </div>
        </div>
    </section>
<?php else: ?>
    <section class="stats-grid" aria-label="Section Summary">
        <article class="stat-card">
            <div class="stat-label">Incoming Files</div>
            <div class="stat-value"><?= e($mvStats['incoming_count']) ?></div>
            <div class="stat-note">Pending QR receipt scan</div>
        </article>

        <article class="stat-card">
            <div class="stat-label">Dispatched &mdash; In Transit</div>
            <div class="stat-value"><?= e($mvStats['dispatched_in_transit']) ?></div>
            <div class="stat-note">Outgoing items awaiting receipt</div>
        </article>

        <article class="stat-card">
            <div class="stat-label">Files Received</div>
            <div class="stat-value"><?= e($mvStats['received_count']) ?></div>
            <div class="stat-note">Acknowledged receipts in section</div>
        </article>

        <article class="stat-card">
            <div class="stat-label">In Verified Custody</div>
            <div class="stat-value"><?= e($mvStats['bundles_in_custody']) ?></div>
            <div class="stat-note"><?= e($activeTablesCount) ?> active tables &middot; <?= e($staffPage['total']) ?> staff</div>
        </article>
    </section>

    <section class="panel" aria-labelledby="section-extension-title">
        <div class="panel-header">
            <h2 class="panel-title" id="section-extension-title">Section Operational Scope</h2>
            <span class="badge badge-gold"><?= e($typeCode) ?></span>
        </div>
        <div class="panel-body">
            <p><?= e($readinessText) ?></p>
            <div class="table-actions" style="margin-top: 10px;">
                <a class="btn btn-secondary btn-sm" href="/movement/incoming.php">Incoming Files (<?= e($mvStats['incoming_count']) ?>)</a>
                <a class="btn btn-secondary btn-sm" href="/movement/dispatched.php">Dispatched Files</a>
                <a class="btn btn-secondary btn-sm" href="/movement/history.php">Movement History</a>
            </div>
        </div>
    </section>
<?php endif; ?>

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

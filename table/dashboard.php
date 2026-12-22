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
$authUser = AccessControl::requireActiveWorkspace($pdo, 'TABLE_STAFF', 'TABLE');

$active = $authUser['active_assignment'];
$courtId = (int) $active['court_id'];
$sectionId = (int) $active['section_id'];
$tableId = (int) $active['table_id'];

$table = WorkspaceScopeService::getScopedSectionTable($pdo, $courtId, $sectionId, $tableId);
$coAssigned = WorkspaceScopeService::listCoAssignedTableStaff($pdo, $tableId);
$mvStats = CustodyService::getDashboardMovementStats($pdo, $authUser);
$sectionTypeCode = (string) ($active['section_type_code'] ?? '');
$isSealingTable = $sectionTypeCode === 'SEALING';
$isScrutinyTable = $sectionTypeCode === 'SCRUTINY';
$isBenchTable = $sectionTypeCode === 'BENCH_CLERK';
$isHallTable = $sectionTypeCode === 'COURT_HALL';
$isCopyTable = $sectionTypeCode === 'COPY';
$isStenoTable = $sectionTypeCode === 'STENO';
$sealStats = $isSealingTable ? SealingService::getSealingDashboardStats($pdo, $authUser) : null;
$scrutStats = $isScrutinyTable ? ScrutinyService::getScrutinyDashboardStats($pdo, $authUser) : null;
$scrutTransferStats = $isScrutinyTable ? CourtTransferService::getScrutinyTransferStats($pdo, $authUser) : null;
$benchStats = $isBenchTable ? BenchClerkService::getBenchClerkDashboardStats($pdo, $authUser) : null;
$copyStats = $isCopyTable ? CopyDocumentService::getCopyDashboardStats($pdo, $authUser) : null;
$isStorageTable = StorageLocationService::isStorageSectionType($sectionTypeCode);
$storageStats = $isStorageTable ? StorageService::getStorageDashboardStats($pdo, $authUser) : null;

WorkspaceLayout::begin('Work Table Dashboard', 'dashboard', $authUser, WorkspaceNav::tableNav($authUser), [
    ['label' => 'Dashboard', 'href' => null],
]);
?>
<div class="page-header">
    <div>
        <h1 class="page-title"><?= e($table['table_name'] ?? $active['table_name']) ?></h1>
        <p class="page-subtitle">
            <?= e($table['court_name'] ?? $active['court_name']) ?> &middot;
            <?= e($table['section_name'] ?? $active['section_name']) ?> &middot;
            Table Code: <span class="mono"><?= e($table['table_code'] ?? $active['table_code']) ?></span>
        </p>
    </div>
    <div class="table-actions">
        <?php if (AccessControl::hasPermission($authUser, 'MOVEMENT_RECEIVE')): ?>
            <a class="btn btn-gold btn-sm" href="/movement/receive.php"><?= ($isHallTable || $isCopyTable || $isStenoTable) ? 'Receive' : (($isSealingTable || $isScrutinyTable || $isBenchTable) ? 'Receive File' : 'Receive (QR Scan)') ?></a>
        <?php endif; ?>
        <?php if (AccessControl::hasPermission($authUser, 'MOVEMENT_DISPATCH')): ?>
            <a class="btn btn-primary btn-sm" href="/movement/dispatch.php"><?= ($isHallTable || $isCopyTable || $isStenoTable) ? 'Dispatch' : (($isSealingTable || $isScrutinyTable || $isBenchTable) ? 'Dispatch File' : 'Dispatch (QR Scan)') ?></a>
        <?php endif; ?>
        <span class="badge <?= !empty($table['is_active']) ? 'badge-active' : 'badge-inactive' ?>">
            <?= !empty($table['is_active']) ? 'Table Active' : 'Table Inactive' ?>
        </span>
    </div>
</div>

<?php if ($sealStats !== null): ?>
    <section class="stats-grid" aria-label="Sealing Work Table Summary">
        <article class="stat-card">
            <div class="stat-label">Incoming Files</div>
            <div class="stat-value"><?= e($mvStats['incoming_count']) ?></div>
            <div class="stat-note">Addressed to this Sealing work table</div>
        </article>

        <article class="stat-card">
            <div class="stat-label">Pending Sealing</div>
            <div class="stat-value"><?= e($sealStats['pending_sealing_count']) ?></div>
            <div class="stat-note">Received and awaiting Mark Sealed</div>
        </article>

        <article class="stat-card">
            <div class="stat-label">Sealed &mdash; Ready for Dispatch</div>
            <div class="stat-value"><?= e($sealStats['sealed_ready_count']) ?></div>
            <div class="stat-note">Ready to scan &amp; dispatch to Scrutiny</div>
        </article>

        <article class="stat-card">
            <div class="stat-label">Outgoing &mdash; In Transit</div>
            <div class="stat-value"><?= e($sealStats['sealed_in_transit_count']) ?></div>
            <div class="stat-note"><?= e($sealStats['sealed_total_count']) ?> total sealed &middot; <?= e($mvStats['dispatched_in_transit']) ?> outgoing</div>
        </article>
    </section>
<?php elseif ($scrutStats !== null): ?>
    <?php if ($scrutStats['discrepancy_open_count'] > 0): ?>
        <div class="alert alert-warning" role="status">
            <strong>Open Discrepancies:</strong> <?= e($scrutStats['discrepancy_open_count']) ?> case bundle(s) at this table have open verification discrepancies.
            Review under <a href="/scrutiny/pending.php">Pending Scrutiny</a>.
        </div>
    <?php endif; ?>
    <section class="stats-grid" aria-label="Scrutiny Work Table Summary">
        <article class="stat-card">
            <div class="stat-label">Incoming Files</div>
            <div class="stat-value"><?= e($mvStats['incoming_count']) ?></div>
            <div class="stat-note">Addressed to this Scrutiny work table</div>
        </article>

        <article class="stat-card">
            <div class="stat-label">Pending Scrutiny</div>
            <div class="stat-value"><?= e($scrutStats['pending_scrutiny_count']) ?></div>
            <div class="stat-note"><?= e($scrutStats['discrepancy_open_count']) ?> with open discrepancies</div>
        </article>

        <article class="stat-card">
            <div class="stat-label">Completed Scrutiny</div>
            <div class="stat-value"><?= e($scrutStats['completed_scrutiny_count']) ?></div>
            <div class="stat-note">Verified &amp; permanently numbered</div>
        </article>

        <article class="stat-card">
            <div class="stat-label">Ready for Dispatch</div>
            <div class="stat-value"><?= e($scrutStats['ready_for_dispatch_count']) ?></div>
            <div class="stat-note">Ready to scan &amp; dispatch to Bench Clerk</div>
        </article>

        <article class="stat-card">
            <div class="stat-label">Outgoing &mdash; In Transit</div>
            <div class="stat-value"><?= e($scrutStats['outgoing_in_transit_count']) ?></div>
            <div class="stat-note"><?= e($mvStats['dispatched_in_transit']) ?> active outgoing</div>
        </article>
    </section>

    <section class="panel" aria-labelledby="table-scrutiny-transfers-title">
        <div class="panel-header">
            <h2 class="panel-title" id="table-scrutiny-transfers-title">Court Transfers</h2>
            <a class="btn btn-secondary btn-sm" href="/transfers/index.php">Transfer History</a>
        </div>
        <div class="panel-body">
            <div class="stats-grid" style="margin-bottom: 0;">
                <article class="stat-card"><div class="stat-label">Ready for Court Transfer</div><div class="stat-value"><?= e($scrutTransferStats['ready_for_transfer'] ?? 0) ?></div><div class="stat-note"><a href="/scrutiny/transfers.php?queue=READY">Open queue</a></div></article>
                <article class="stat-card"><div class="stat-label">Incoming Court Transfers</div><div class="stat-value"><?= e($scrutTransferStats['incoming_transfers'] ?? 0) ?></div><div class="stat-note"><a href="/movement/incoming.php">Receive (QR)</a></div></article>
                <article class="stat-card"><div class="stat-label">Pending Verification</div><div class="stat-value"><?= e($scrutTransferStats['pending_verification'] ?? 0) ?></div><div class="stat-note"><a href="/scrutiny/transfers.php?queue=PENDING_VERIFICATION">Verify</a></div></article>
                <article class="stat-card"><div class="stat-label">Verified Ready</div><div class="stat-value"><?= e($scrutTransferStats['verified_ready'] ?? 0) ?></div><div class="stat-note"><a href="/scrutiny/transfers.php?queue=VERIFIED">Dispatch</a></div></article>
            </div>
        </div>
    </section>
<?php elseif ($benchStats !== null): ?>
    <section class="stats-grid" aria-label="Bench Clerk Work Table Summary">
        <article class="stat-card">
            <div class="stat-label">Active Cases</div>
            <div class="stat-value"><?= e($benchStats['active_cases_count']) ?></div>
            <div class="stat-note">Assigned cases at this desk</div>
        </article>

        <article class="stat-card">
            <div class="stat-label">In My Custody</div>
            <div class="stat-value"><?= e($benchStats['in_my_custody_count']) ?></div>
            <div class="stat-note">Physical bundles currently held</div>
        </article>

        <article class="stat-card">
            <div class="stat-label">Temporarily Issued</div>
            <div class="stat-value"><?= e($benchStats['temporarily_issued_count']) ?></div>
            <div class="stat-note">Issued to Court Hall / awaiting return</div>
        </article>

        <article class="stat-card">
            <div class="stat-label">Incoming Files</div>
            <div class="stat-value"><?= e($mvStats['incoming_count']) ?></div>
            <div class="stat-note">Addressed to this Bench Clerk desk</div>
        </article>
    </section>
<?php elseif ($storageStats !== null): ?>
    <section class="stats-grid" aria-label="Storage Work Table Summary">
        <article class="stat-card"><div class="stat-label">Incoming Files</div><div class="stat-value"><?= e($storageStats['incoming_count']) ?></div><div class="stat-note">Addressed to this table</div></article>
        <article class="stat-card"><div class="stat-label">Pending Storage Location</div><div class="stat-value"><?= e($storageStats['pending_storage_count']) ?></div><div class="stat-note">Awaiting shelf placement</div></article>
        <article class="stat-card"><div class="stat-label">Stored Bundles</div><div class="stat-value"><?= e($storageStats['stored_bundles_count']) ?></div><div class="stat-note">Assigned active storage location</div></article>
        <article class="stat-card"><div class="stat-label">Dispatched Files in Transit</div><div class="stat-value"><?= e($storageStats['dispatched_in_transit']) ?></div><div class="stat-note">Outgoing retrievals</div></article>
    </section>
<?php elseif ($copyStats !== null): ?>
    <section class="stats-grid" aria-label="Copy Work Table Document Summary">
        <article class="stat-card">
            <div class="stat-label">Incoming Documents</div>
            <div class="stat-value"><?= e($copyStats['incoming_docs_count']) ?></div>
            <div class="stat-note">Pending QR receipt at this desk</div>
        </article>

        <article class="stat-card">
            <div class="stat-label">Documents in Current Custody</div>
            <div class="stat-value"><?= e($copyStats['custody_docs_count']) ?></div>
            <div class="stat-note">Physical documents currently at this desk</div>
        </article>

        <article class="stat-card">
            <div class="stat-label">Dispatched Documents in Transit</div>
            <div class="stat-value"><?= e($copyStats['dispatched_docs_count']) ?></div>
            <div class="stat-note">Return dispatches awaiting receipt</div>
        </article>
    </section>
<?php elseif ($isHallTable || $isStenoTable): ?>
    <section class="stats-grid" aria-label="<?= $isStenoTable ? 'Steno Work Table Movement Summary' : 'Court Hall Work Table Movement Summary' ?>">
        <article class="stat-card">
            <div class="stat-label">Incoming Files</div>
            <div class="stat-value"><?= e($mvStats['incoming_count']) ?></div>
            <div class="stat-note">Pending QR receipt scan</div>
        </article>

        <article class="stat-card">
            <div class="stat-label">Files in Current Custody</div>
            <div class="stat-value"><?= e($mvStats['bundles_in_custody']) ?></div>
            <div class="stat-note">Physical bundles currently at this desk</div>
        </article>

        <article class="stat-card">
            <div class="stat-label">Dispatched Files in Transit</div>
            <div class="stat-value"><?= e($mvStats['dispatched_in_transit']) ?></div>
            <div class="stat-note">Outgoing dispatches awaiting receipt scan</div>
        </article>
    </section>
<?php else: ?>
    <section class="stats-grid" aria-label="Work Table Movement Summary">
        <article class="stat-card">
            <div class="stat-label">Incoming Files</div>
            <div class="stat-value"><?= e($mvStats['incoming_count']) ?></div>
            <div class="stat-note">Addressed to this work table</div>
        </article>

        <article class="stat-card">
            <div class="stat-label">Dispatched &mdash; In Transit</div>
            <div class="stat-value"><?= e($mvStats['dispatched_in_transit']) ?></div>
            <div class="stat-note">Outgoing dispatches awaiting receipt</div>
        </article>

        <article class="stat-card">
            <div class="stat-label">Files Received</div>
            <div class="stat-value"><?= e($mvStats['received_count']) ?></div>
            <div class="stat-note">Verified receipts at this table</div>
        </article>

        <article class="stat-card">
            <div class="stat-label">In Verified Custody</div>
            <div class="stat-value"><?= e($mvStats['bundles_in_custody']) ?></div>
            <div class="stat-note">Bundles currently held at table</div>
        </article>
    </section>
<?php endif; ?>

<section class="panel" aria-labelledby="table-identity-title">
    <div class="panel-header">
        <h2 class="panel-title" id="table-identity-title">Assigned Work Table &amp; Staff Identity</h2>
        <a class="btn btn-secondary btn-sm" href="/table/assignment.php">View Assignment Details</a>
    </div>
    <div class="panel-body">
        <div class="meta-list">
            <div class="meta-item">
                <div class="meta-label">Court Name</div>
                <div class="meta-value"><?= e($table['court_name'] ?? $active['court_name']) ?></div>
            </div>
            <div class="meta-item">
                <div class="meta-label">Section Name</div>
                <div class="meta-value"><?= e($table['section_name'] ?? $active['section_name']) ?></div>
            </div>
            <div class="meta-item">
                <div class="meta-label">Physical Work Table</div>
                <div class="meta-value"><?= e($table['table_name'] ?? $active['table_name']) ?></div>
            </div>
            <div class="meta-item">
                <div class="meta-label">Table Code</div>
                <div class="meta-value mono"><?= e($table['table_code'] ?? $active['table_code']) ?></div>
            </div>
            <div class="meta-item">
                <div class="meta-label">Table Status</div>
                <div class="meta-value"><?= !empty($table['is_active']) ? 'Active' : 'Inactive' ?></div>
            </div>
            <div class="meta-item">
                <div class="meta-label">Staff Identity</div>
                <div class="meta-value"><?= e($authUser['full_name']) ?> (<?= e($authUser['employee_code']) ?>)</div>
            </div>
        </div>
    </div>
</section>

<div class="two-col-panels">
    <section class="panel" aria-labelledby="table-readiness-title">
        <div class="panel-header">
            <h2 class="panel-title" id="table-readiness-title">Operational Module Readiness</h2>
            <span class="badge badge-gold">TABLE SCOPE</span>
        </div>
        <div class="panel-body">
            <p>
                Your workspace is strictly isolated to <strong><?= e($table['table_name'] ?? $active['table_name']) ?></strong>
                (<span class="mono"><?= e($table['table_code'] ?? $active['table_code']) ?></span>).
            </p>
            <div class="table-actions" style="margin-top: 10px;">
                <a class="btn btn-secondary btn-sm" href="/movement/incoming.php">Incoming Files (<?= e($mvStats['incoming_count']) ?>)</a>
                <?php if ($sealStats !== null): ?>
                    <a class="btn btn-primary btn-sm" href="/sealing/pending.php">Pending Sealing (<?= e($sealStats['pending_sealing_count']) ?>)</a>
                    <a class="btn btn-secondary btn-sm" href="/sealing/sealed.php">Sealed Bundles (<?= e($sealStats['sealed_total_count']) ?>)</a>
                <?php elseif ($scrutStats !== null): ?>
                    <a class="btn btn-primary btn-sm" href="/scrutiny/pending.php">Pending Scrutiny (<?= e($scrutStats['pending_scrutiny_count']) ?>)</a>
                    <a class="btn btn-secondary btn-sm" href="/scrutiny/completed.php">Completed Scrutiny (<?= e($scrutStats['completed_scrutiny_count']) ?>)</a>
                <?php elseif ($benchStats !== null): ?>
                    <a class="btn btn-primary btn-sm" href="/bench/cases.php">My Cases (<?= e($benchStats['active_cases_count']) ?>)</a>
                    <a class="btn btn-secondary btn-sm" href="/bench/custody.php">In My Custody (<?= e($benchStats['in_my_custody_count']) ?>)</a>
                    <a class="btn btn-secondary btn-sm" href="/bench/issues.php">Temporary Issues (<?= e($benchStats['temporarily_issued_count']) ?>)</a>
                <?php endif; ?>
                <a class="btn btn-secondary btn-sm" href="/movement/dispatched.php">Dispatched Files</a>
                <a class="btn btn-secondary btn-sm" href="/movement/history.php">Movement History</a>
            </div>
        </div>
    </section>

    <section class="panel" aria-labelledby="table-staff-title">
        <div class="panel-header">
            <h2 class="panel-title" id="table-staff-title">Personnel Assigned to This Table (<?= e(count($coAssigned)) ?>)</h2>
            <a class="btn btn-secondary btn-sm" href="/table/details.php">Table Details</a>
        </div>
        <div class="panel-body">
            <div class="table-responsive">
                <table class="data-table">
                    <thead><tr><th>Employee Code</th><th>Name</th><th>Designation</th><th>Username</th></tr></thead>
                    <tbody>
                        <?php foreach ($coAssigned as $st): ?>
                            <tr>
                                <td class="mono"><?= e($st['employee_code']) ?></td>
                                <td><strong><?= e($st['full_name']) ?></strong></td>
                                <td><?= e($st['designation']) ?></td>
                                <td class="mono"><?= e($st['username']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </section>
</div>
<?php
WorkspaceLayout::end();

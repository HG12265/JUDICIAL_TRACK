<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/includes/auth/SessionManager.php';
require_once dirname(__DIR__) . '/includes/validation/Validator.php';
require_once dirname(__DIR__) . '/includes/services/AuditService.php';
require_once dirname(__DIR__) . '/includes/auth/AuthService.php';
require_once dirname(__DIR__) . '/includes/middleware/AccessControl.php';
require_once dirname(__DIR__) . '/includes/services/SealingService.php';
require_once dirname(__DIR__) . '/includes/services/WorkflowValidationService.php';
require_once dirname(__DIR__) . '/includes/workspace/WorkspaceNav.php';
require_once dirname(__DIR__) . '/includes/layout/WorkspaceLayout.php';

jt_send_security_headers();
$pdo = jt_db();
$authUser = AccessControl::requireAuth($pdo);

try {
    $actor = SealingService::assertSealingActor($pdo, $authUser, null, jt_client_ip());
} catch (RuntimeException $e) {
    AccessControl::renderForbiddenPage($authUser);
}

$bundleId = Validator::validateOptionalPositiveInt($_GET['id'] ?? null, 'Bundle ID');
$bundle = $bundleId !== null ? SealingService::getBundleDetailsForSealingWorkspace($pdo, $authUser, $bundleId) : null;
if ($bundle === null) {
    AccessControl::renderForbiddenPage($authUser);
}

$canSeal = AccessControl::hasPermission($authUser, 'BUNDLE_SEAL');
$canDispatch = AccessControl::hasPermission($authUser, 'MOVEMENT_DISPATCH');
$timeline = $bundle['movement_timeline'];
$dashHref = WorkspaceContext::dashboardUrlForUser($authUser);

$sealingBadgeCls = match ($bundle['sealing_status'] ?? 'NOT_APPLICABLE') {
    'SEALED'          => 'badge-active',
    'PENDING_SEALING' => 'badge-gold',
    default           => 'badge-navy',
};
$sealingStatusText = match ($bundle['sealing_status'] ?? 'NOT_APPLICABLE') {
    'SEALED'          => 'Sealed',
    'PENDING_SEALING' => 'Pending Sealing',
    default           => 'Not Applicable / Legacy Review',
};

WorkspaceLayout::begin('Bundle & Sealing Details', 'sealing_pending', $authUser, WorkspaceNav::navForUser($authUser), [
    ['label' => 'Pending Sealing', 'href' => '/sealing/pending.php'],
    ['label' => $bundle['bundle_reference_number'], 'href' => null],
]);
?>
<div class="page-header">
    <div>
        <h1 class="page-title"><?= e($bundle['temporary_case_number']) ?> &middot; <?= e($bundle['bundle_reference_number']) ?></h1>
        <p class="page-subtitle">
            <?= e($bundle['case_type_label']) ?> &middot;
            Responsible Court: <?= e($bundle['responsible_court_name']) ?>
        </p>
    </div>
    <div class="table-actions">
        <?php if ($canSeal && !empty($bundle['can_seal_now'])): ?>
            <a class="btn btn-primary btn-sm" href="/sealing/confirm.php?id=<?= e($bundle['bundle_id']) ?>">Mark Sealed</a>
        <?php endif; ?>
        <?php if ($canDispatch && !empty($bundle['can_dispatch_now'])): ?>
            <a class="btn btn-gold btn-sm" href="/movement/dispatch.php">Dispatch (QR Scan)</a>
        <?php endif; ?>
        <a class="btn btn-secondary btn-sm" href="/sealing/pending.php">Pending Sealing</a>
        <a class="btn btn-secondary btn-sm" href="/sealing/sealed.php">Sealed Bundles</a>
        <a class="btn btn-secondary btn-sm" href="<?= e($dashHref) ?>">&larr; Dashboard</a>
    </div>
</div>

<div class="two-col-panels">
    <section class="panel" aria-labelledby="seal-case-info-title">
        <div class="panel-header">
            <h2 class="panel-title" id="seal-case-info-title">Case &amp; Bundle Overview</h2>
            <span class="badge badge-navy"><?= e($bundle['current_movement_status']) ?></span>
        </div>
        <div class="panel-body">
            <div class="meta-list">
                <div class="meta-item">
                    <div class="meta-label">Temporary Case Number</div>
                    <div class="meta-value mono"><?= e($bundle['temporary_case_number']) ?></div>
                </div>
                <div class="meta-item">
                    <div class="meta-label">Permanent Case Number</div>
                    <div class="meta-value mono"><?= e($bundle['permanent_case_number'] ?: 'Not Assigned') ?></div>
                </div>
                <div class="meta-item">
                    <div class="meta-label">Bundle Reference</div>
                    <div class="meta-value mono"><?= e($bundle['bundle_reference_number']) ?></div>
                </div>
                <div class="meta-item">
                    <div class="meta-label">Last Verified Physical Custody</div>
                    <div class="meta-value">
                        <?= e($bundle['custody_label']) ?>
                        <?php if (!empty($bundle['last_verified_at'])): ?>
                            <div class="form-help mono"><?= e(CustodyService::formatKolkata((string) $bundle['last_verified_at'])) ?></div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <section class="panel" aria-labelledby="seal-status-card-title">
        <div class="panel-header">
            <h2 class="panel-title" id="seal-status-card-title">Sealing Processing Status</h2>
            <span class="badge <?= e($sealingBadgeCls) ?>"><?= e($sealingStatusText) ?></span>
        </div>
        <div class="panel-body">
            <?php if (!empty($bundle['sealing_record_id'])): ?>
                <div class="meta-list">
                    <div class="meta-item">
                        <div class="meta-label">Sealed By</div>
                        <div class="meta-value"><?= e($bundle['sealed_by_name']) ?> (<span class="mono"><?= e($bundle['sealed_by_username']) ?></span>)</div>
                    </div>
                    <div class="meta-item">
                        <div class="meta-label">Sealed Date &amp; Time</div>
                        <div class="meta-value mono"><?= e(CustodyService::formatKolkata((string) $bundle['sealed_at'])) ?></div>
                    </div>
                    <?php if (!empty($bundle['sealing_remarks'])): ?>
                        <div class="meta-item">
                            <div class="meta-label">Sealing Remarks</div>
                            <div class="meta-value"><?= e($bundle['sealing_remarks']) ?></div>
                        </div>
                    <?php endif; ?>
                </div>
            <?php else: ?>
                <p>Physical sealing confirmation has not been recorded yet for this bundle inside <?= e($actor['section_name']) ?>.</p>
                <?php if ($canSeal && !empty($bundle['can_seal_now'])): ?>
                    <div style="margin-top: 10px;">
                        <a class="btn btn-primary btn-sm" href="/sealing/confirm.php?id=<?= e($bundle['bundle_id']) ?>">Confirm Sealing</a>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </section>
</div>

<section class="panel" aria-labelledby="seal-docs-title">
    <div class="panel-header">
        <h2 class="panel-title" id="seal-docs-title">Registered Physical Documents (<?= e(count($bundle['documents'])) ?>)</h2>
    </div>
    <div class="panel-body">
        <?php if (count($bundle['documents']) === 0): ?>
            <p class="form-help">No individual documents are recorded in this bundle.</p>
        <?php else: ?>
            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Order</th>
                            <th>Document Reference</th>
                            <th>Document Type</th>
                            <th>Document Title</th>
                            <th>Pages</th>
                            <th>Presence Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($bundle['documents'] as $doc): ?>
                            <tr>
                                <td><?= e($doc['bundle_order_index']) ?></td>
                                <td class="mono"><?= e($doc['document_reference']) ?></td>
                                <td><?= e($doc['document_type_name']) ?></td>
                                <td><?= e($doc['document_title']) ?></td>
                                <td><?= e($doc['page_count'] ?? '—') ?></td>
                                <td><span class="badge badge-navy"><?= e($doc['physical_presence_status']) ?></span></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</section>

<section class="panel" aria-labelledby="seal-mv-timeline-title">
    <div class="panel-header">
        <h2 class="panel-title" id="seal-mv-timeline-title">Chronological Movement &amp; Custody History</h2>
        <span class="badge badge-navy"><?= e(count($timeline['bundle_movements'])) ?> bundle events</span>
    </div>
    <div class="panel-body">
        <?php if (count($timeline['bundle_movements']) === 0): ?>
            <p class="form-help">No physical dispatch or receipt events recorded yet.</p>
        <?php else: ?>
            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Route (Sent From &rarr; Sent To)</th>
                            <th>Dispatched By &amp; Time</th>
                            <th>Received By &amp; Time</th>
                            <th>Status</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($timeline['bundle_movements'] as $bm): ?>
                            <?php
                            $srcTxt = CustodyService::buildLocationLabel($bm['source_court_name'] ?? null, (string) $bm['source_section_name'], $bm['source_table_name'] ?? null);
                            $dstTxt = ($bm['destination_type'] === 'OTHER')
                                ? WorkflowValidationService::formatOtherDestinationLabel($bm['other_destination_text'] ?? null)
                                : CustodyService::buildLocationLabel($bm['destination_court_name'] ?? null, (string) ($bm['destination_section_name'] ?? ''), $bm['destination_table_name'] ?? null);
                            ?>
                            <tr>
                                <td><?= e($srcTxt) ?> &rarr; <strong><?= e($dstTxt) ?></strong></td>
                                <td>
                                    <?= e($bm['dispatching_staff_name']) ?>
                                    <div class="form-help mono"><?= e(CustodyService::formatKolkata((string) $bm['dispatched_at'])) ?></div>
                                </td>
                                <td>
                                    <?php if (!empty($bm['received_at'])): ?>
                                        <?= e($bm['receiving_staff_name']) ?>
                                        <div class="form-help mono"><?= e(CustodyService::formatKolkata((string) $bm['received_at'])) ?></div>
                                    <?php else: ?>
                                        <span class="form-help">Awaiting receipt</span>
                                    <?php endif; ?>
                                </td>
                                <td><span class="badge <?= $bm['movement_status_code'] === 'RECEIVED' ? 'badge-active' : 'badge-gold' ?>"><?= e($bm['movement_status_code']) ?></span></td>
                                <td><a class="btn btn-secondary btn-sm" href="/movement/view.php?id=<?= e($bm['movement_id']) ?>">Details</a></td>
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

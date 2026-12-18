<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/includes/auth/SessionManager.php';
require_once dirname(__DIR__) . '/includes/validation/Validator.php';
require_once dirname(__DIR__) . '/includes/services/AuditService.php';
require_once dirname(__DIR__) . '/includes/auth/AuthService.php';
require_once dirname(__DIR__) . '/includes/middleware/AccessControl.php';
require_once dirname(__DIR__) . '/includes/services/ScrutinyService.php';
require_once dirname(__DIR__) . '/includes/services/WorkflowValidationService.php';
require_once dirname(__DIR__) . '/includes/workspace/WorkspaceNav.php';
require_once dirname(__DIR__) . '/includes/layout/WorkspaceLayout.php';

jt_send_security_headers();
$pdo = jt_db();
$authUser = AccessControl::requireAuth($pdo);

try {
    $actor = ScrutinyService::assertScrutinyActor($pdo, $authUser, null, jt_client_ip());
} catch (RuntimeException $e) {
    AccessControl::renderForbiddenPage($authUser);
}

$bundleId = Validator::validateOptionalPositiveInt($_GET['id'] ?? null, 'Bundle ID');
$bundle = $bundleId !== null ? ScrutinyService::getBundleDetailsForScrutinyWorkspace($pdo, $authUser, $bundleId) : null;
if ($bundle === null) {
    AccessControl::renderForbiddenPage($authUser);
}

$canVerify = AccessControl::hasPermission($authUser, 'CASE_VERIFY_PERMANENT');
$canDispatch = AccessControl::hasPermission($authUser, 'MOVEMENT_DISPATCH');
$timeline = $bundle['movement_timeline'];
$dashHref = WorkspaceContext::dashboardUrlForUser($authUser);

$scrutBadgeCls = match ($bundle['scrutiny_status'] ?? 'NOT_APPLICABLE') {
    'VERIFIED'             => 'badge-active',
    'DISCREPANCY_RECORDED' => 'badge-warning',
    'PENDING_SCRUTINY'     => 'badge-gold',
    default                => 'badge-navy',
};
$scrutStatusText = match ($bundle['scrutiny_status'] ?? 'NOT_APPLICABLE') {
    'VERIFIED'             => 'Verified',
    'DISCREPANCY_RECORDED' => 'Discrepancy Recorded',
    'PENDING_SCRUTINY'     => 'Pending Scrutiny',
    default                => 'Not Applicable',
};

WorkspaceLayout::begin('Bundle & Scrutiny Details', 'scrutiny_pending', $authUser, WorkspaceNav::navForUser($authUser), [
    ['label' => 'Pending Scrutiny', 'href' => '/scrutiny/pending.php'],
    ['label' => $bundle['bundle_reference_number'], 'href' => null],
]);
?>
<div class="page-header">
    <div>
        <h1 class="page-title">
            <?= e($bundle['permanent_case_number'] ?: $bundle['temporary_case_number']) ?> &middot; <?= e($bundle['bundle_reference_number']) ?>
        </h1>
        <p class="page-subtitle">
            <?= e($bundle['case_type_label']) ?> &middot;
            Responsible Court: <?= e($bundle['responsible_court_name']) ?>
        </p>
    </div>
    <div class="table-actions">
        <?php if ($canVerify && !empty($bundle['can_verify_now'])): ?>
            <a class="btn btn-primary btn-sm" href="/scrutiny/verify.php?id=<?= e($bundle['bundle_id']) ?>">Verify Case</a>
        <?php endif; ?>
        <?php if ($canDispatch && !empty($bundle['can_dispatch_now'])): ?>
            <a class="btn btn-gold btn-sm" href="/movement/dispatch.php">Dispatch (QR Scan)</a>
        <?php endif; ?>
        <a class="btn btn-secondary btn-sm" href="/scrutiny/pending.php">Pending Scrutiny</a>
        <a class="btn btn-secondary btn-sm" href="/scrutiny/completed.php">Completed Scrutiny</a>
        <a class="btn btn-secondary btn-sm" href="<?= e($dashHref) ?>">&larr; Dashboard</a>
    </div>
</div>

<div class="two-col-panels">
    <section class="panel" aria-labelledby="scrut-case-info-title">
        <div class="panel-header">
            <h2 class="panel-title" id="scrut-case-info-title">Case &amp; Bundle Overview</h2>
            <span class="badge badge-navy"><?= e($bundle['current_movement_status']) ?></span>
        </div>
        <div class="panel-body">
            <div class="meta-list">
                <div class="meta-item">
                    <div class="meta-label">Permanent Case Number</div>
                    <div class="meta-value mono"><strong><?= e($bundle['permanent_case_number'] ?: 'Not Assigned') ?></strong></div>
                </div>
                <div class="meta-item">
                    <div class="meta-label">Temporary Case Number</div>
                    <div class="meta-value mono"><?= e($bundle['temporary_case_number']) ?></div>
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

    <section class="panel" aria-labelledby="scrut-status-card-title">
        <div class="panel-header">
            <h2 class="panel-title" id="scrut-status-card-title">Sealing &amp; Scrutiny Status</h2>
            <span class="badge <?= e($scrutBadgeCls) ?>"><?= e($scrutStatusText) ?></span>
        </div>
        <div class="panel-body">
            <div class="meta-list">
                <div class="meta-item">
                    <div class="meta-label">Sealing Status</div>
                    <div class="meta-value">
                        <?= e($bundle['sealing_status'] === 'SEALED' ? 'Sealed' : ($bundle['sealing_status'] ?? 'Not Applicable')) ?>
                        <?php if (!empty($bundle['sealed_at'])): ?>
                            <div class="form-help mono"><?= e(CustodyService::formatKolkata((string) $bundle['sealed_at'])) ?> (<?= e($bundle['sealed_by_name'] ?? '') ?>)</div>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="meta-item">
                    <div class="meta-label">Scrutiny Completion</div>
                    <div class="meta-value">
                        <?php if (($bundle['verification_result'] ?? '') === 'VERIFIED'): ?>
                            Verified by <?= e($bundle['scrutiny_verified_by_name'] ?? '') ?> (<span class="mono"><?= e($bundle['scrutiny_verified_by_username'] ?? '') ?></span>)
                            <div class="form-help mono"><?= e(CustodyService::formatKolkata((string) $bundle['scrutiny_verified_at'])) ?></div>
                        <?php else: ?>
                            <?= e($scrutStatusText) ?>
                        <?php endif; ?>
                    </div>
                </div>
                <?php if (!empty($bundle['scrutiny_remarks'])): ?>
                    <div class="meta-item">
                        <div class="meta-label">Scrutiny Remarks</div>
                        <div class="meta-value"><?= e($bundle['scrutiny_remarks']) ?></div>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </section>
</div>

<section class="panel" aria-labelledby="scrut-docs-title">
    <div class="panel-header">
        <h2 class="panel-title" id="scrut-docs-title">Registered Physical Documents (<?= e(count($bundle['documents'])) ?>)</h2>
    </div>
    <div class="panel-body">
        <div class="table-responsive">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Order</th>
                        <th>Document Ref</th>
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
    </div>
</section>

<section class="panel" aria-labelledby="scrut-mv-timeline-title">
    <div class="panel-header">
        <h2 class="panel-title" id="scrut-mv-timeline-title">Chronological Movement &amp; Custody History</h2>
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

<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/includes/auth/SessionManager.php';
require_once dirname(__DIR__) . '/includes/validation/Validator.php';
require_once dirname(__DIR__) . '/includes/services/AuditService.php';
require_once dirname(__DIR__) . '/includes/auth/AuthService.php';
require_once dirname(__DIR__) . '/includes/middleware/AccessControl.php';
require_once dirname(__DIR__) . '/includes/services/MovementService.php';
require_once dirname(__DIR__) . '/includes/workspace/WorkspaceNav.php';
require_once dirname(__DIR__) . '/includes/layout/WorkspaceLayout.php';
require_once dirname(__DIR__) . '/includes/layout/AdminLayout.php';

jt_send_security_headers();
$pdo = jt_db();
$authUser = AccessControl::requireAuth($pdo);

try {
    $ctx = CustodyService::assertMonitoringContext($authUser);
} catch (RuntimeException $e) {
    AccessControl::renderForbiddenPage($authUser);
}

$movementId = Validator::validateOptionalPositiveInt($_GET['id'] ?? null, 'Movement ID') ?? 0;
$mv = $movementId > 0 ? MovementService::getAuthorizedMovementDetails($pdo, $authUser, $movementId) : null;

if ($mv === null) {
    AuditService::log(
        $pdo,
        (int) $authUser['user_id'],
        'AUTHORIZATION',
        'UNAUTHORISED_MOVEMENT_VIEW_DENIED',
        'movements',
        (string) $movementId,
        null,
        ['scope' => $ctx['scope_label'], 'result' => 'DENIED_403'],
        jt_client_ip()
    );
    AccessControl::renderForbiddenPage($authUser);
}

if (!empty($authUser['is_super_admin'])) {
    AdminLayout::begin('Movement Details: MV-' . $movementId, 'mv_history', $authUser, [
        ['label' => 'Movement History', 'href' => '/movement/history.php'],
        ['label' => 'MV-' . $movementId, 'href' => null],
    ]);
} else {
    WorkspaceLayout::begin('Movement Details: MV-' . $movementId, 'mv_history', $authUser, WorkspaceNav::navForUser($authUser), [
        ['label' => 'Movement History', 'href' => '/movement/history.php'],
        ['label' => 'MV-' . $movementId, 'href' => null],
    ]);
}
?>
<div class="page-header">
    <div>
        <h1 class="page-title">Movement MV-<?= e($mv['movement_id']) ?> &mdash; <?= e($mv['item_reference']) ?></h1>
        <p class="page-subtitle">
            Case: <strong class="mono"><?= e($mv['display_case_number']) ?></strong>
            <?php if (!empty($mv['permanent_case_number'])): ?>
                (Temp: <span class="mono"><?= e($mv['temporary_case_number']) ?></span>)
            <?php endif; ?>
            &middot; Purpose: <?= e($mv['purpose_name']) ?>
            <?php if (($mv['scrutiny_status'] ?? 'NOT_APPLICABLE') !== 'NOT_APPLICABLE'): ?>
                &middot; Scrutiny: <strong><?= e($mv['scrutiny_status'] === 'VERIFIED' ? 'Verified' : $mv['scrutiny_status']) ?></strong>
            <?php endif; ?>
        </p>
    </div>
    <div class="table-actions">
        <?php if ($ctx['role_code'] === 'COMMON_FILING_STAFF'): ?>
            <a class="btn btn-secondary btn-sm" href="/filing/cases/view.php?id=<?= e($mv['case_id']) ?>">View Case Details</a>
        <?php elseif (!empty($mv['permanent_case_number']) && (
            !empty($authUser['is_super_admin'])
            || $ctx['role_code'] === 'COURT_ADMIN'
            || ($authUser['active_assignment']['section_type_code'] ?? '') === 'BENCH_CLERK'
        )): ?>
            <a class="btn btn-secondary btn-sm" href="/bench/view.php?id=<?= e($mv['case_id']) ?>">View Case Details</a>
        <?php endif; ?>
        <a class="btn btn-secondary btn-sm" href="/movement/history.php">&larr; Movement History</a>
    </div>
</div>

<div class="two-col-panels">
    <section class="panel" aria-labelledby="mv-dispatch-card-title">
        <div class="panel-header">
            <h2 class="panel-title" id="mv-dispatch-card-title">Dispatch Record</h2>
            <span class="badge <?= $mv['movement_status_code'] === 'RECEIVED' ? 'badge-active' : 'badge-gold' ?>">
                <?= e($mv['movement_status_code'] === 'IN_TRANSIT' ? 'IN TRANSIT' : $mv['movement_status_code']) ?>
            </span>
        </div>
        <div class="panel-body">
            <div class="meta-list">
                <div class="meta-item">
                    <div class="meta-label">Tracked Item</div>
                    <div class="meta-value">
                        <?= e($mv['entity_kind'] === 'CASE_BUNDLE' ? 'Case Bundle' : 'Individual Document') ?>
                        (<span class="mono"><?= e($mv['item_reference']) ?></span>)
                    </div>
                </div>
                <div class="meta-item">
                    <div class="meta-label">Sent From</div>
                    <div class="meta-value"><?= e($mv['source_label']) ?></div>
                </div>
                <div class="meta-item">
                    <div class="meta-label">Sent To Destination</div>
                    <div class="meta-value">
                        <strong><?= e($mv['destination_label']) ?></strong>
                        <?php if ($mv['destination_type'] === 'OTHER'): ?>
                            <div class="form-help">Custom Other destination (pending external acknowledgement)</div>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="meta-item">
                    <div class="meta-label">Dispatched By &amp; Time</div>
                    <div class="meta-value">
                        <?= e($mv['dispatching_staff_name']) ?> (<span class="mono"><?= e($mv['dispatched_by_username']) ?></span>)
                        <div class="form-help mono"><?= e(CustodyService::formatKolkata((string) $mv['dispatched_at'])) ?></div>
                    </div>
                </div>
            </div>
            <?php if (!empty($mv['dispatch_remarks'])): ?>
                <p style="margin-top: 12px;"><strong>Dispatch Remarks:</strong> <?= e($mv['dispatch_remarks']) ?></p>
            <?php endif; ?>
        </div>
    </section>

    <section class="panel" aria-labelledby="mv-receipt-card-title">
        <div class="panel-header">
            <h2 class="panel-title" id="mv-receipt-card-title">Receipt &amp; Verified Custody</h2>
            <span class="badge badge-navy"><?= e($mv['item_current_status']) ?></span>
        </div>
        <div class="panel-body">
            <div class="meta-list">
                <div class="meta-item">
                    <div class="meta-label">Last Verified Physical Custody</div>
                    <div class="meta-value">
                        <strong><?= e($mv['custody_label']) ?></strong>
                        <div class="form-help mono"><?= e(CustodyService::formatKolkata($mv['item_last_verified_at'] ?? null)) ?></div>
                    </div>
                </div>
                <div class="meta-item">
                    <div class="meta-label">Receipt Status</div>
                    <div class="meta-value">
                        <?php if (!empty($mv['receipt_id'])): ?>
                            Acknowledged via QR Scan
                        <?php else: ?>
                            Pending Receipt Acknowledgement
                        <?php endif; ?>
                    </div>
                </div>
                <?php if (!empty($mv['receipt_id'])): ?>
                    <div class="meta-item">
                        <div class="meta-label">Received By &amp; Time</div>
                        <div class="meta-value">
                            <?= e($mv['receiving_staff_name']) ?> (<span class="mono"><?= e($mv['received_by_username']) ?></span>)
                            <div class="form-help mono"><?= e(CustodyService::formatKolkata((string) $mv['received_at'])) ?></div>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
            <?php if (!empty($mv['condition_notes'])): ?>
                <p style="margin-top: 12px;"><strong>Receipt Notes:</strong> <?= e($mv['condition_notes']) ?></p>
            <?php endif; ?>
        </div>
    </section>
</div>

<?php if ($mv['entity_kind'] === 'CASE_BUNDLE'): ?>
    <section class="panel" aria-labelledby="mv-snap-title">
        <div class="panel-header">
            <h2 class="panel-title" id="mv-snap-title">Documents Included in Bundle Dispatch Snapshot (<?= e(count($mv['snapshot_documents'])) ?>)</h2>
        </div>
        <div class="panel-body">
            <?php if (count($mv['snapshot_documents']) === 0): ?>
                <div class="empty-state">
                    <p class="empty-state-title">No attached documents in snapshot</p>
                    <p>Any detached documents travelled independently of the bundle.</p>
                </div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="data-table">
                        <thead><tr><th>Document Ref</th><th>Document Type</th><th>Document Name</th><th>Presence at Dispatch</th></tr></thead>
                        <tbody>
                            <?php foreach ($mv['snapshot_documents'] as $sd): ?>
                                <tr>
                                    <td class="mono"><?= e($sd['document_reference']) ?></td>
                                    <td><?= e($sd['type_name']) ?></td>
                                    <td><?= e($sd['document_title']) ?></td>
                                    <td><span class="badge badge-navy"><?= e($sd['presence_at_dispatch']) ?></span></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </section>
<?php endif; ?>
<?php
if (!empty($authUser['is_super_admin'])) {
    AdminLayout::end();
} else {
    WorkspaceLayout::end();
}

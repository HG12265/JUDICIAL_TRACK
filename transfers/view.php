<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/includes/auth/SessionManager.php';
require_once dirname(__DIR__) . '/includes/validation/Validator.php';
require_once dirname(__DIR__) . '/includes/services/AuditService.php';
require_once dirname(__DIR__) . '/includes/auth/AuthService.php';
require_once dirname(__DIR__) . '/includes/middleware/AccessControl.php';
require_once dirname(__DIR__) . '/includes/services/QrCodeService.php';
require_once dirname(__DIR__) . '/includes/services/CustodyService.php';
require_once dirname(__DIR__) . '/includes/services/CourtTransferService.php';
require_once dirname(__DIR__) . '/includes/workspace/WorkspaceNav.php';
require_once dirname(__DIR__) . '/includes/layout/WorkspaceLayout.php';
require_once dirname(__DIR__) . '/includes/layout/AdminLayout.php';

jt_send_security_headers();
$pdo = jt_db();
$authUser = AccessControl::requireAuth($pdo);

$transferId = Validator::validateOptionalPositiveInt($_GET['id'] ?? null, 'Transfer ID') ?? 0;
$details = $transferId > 0 ? CourtTransferService::getTransferDetails($pdo, $authUser, $transferId) : null;
if ($details === null) {
    AccessControl::renderForbiddenPage($authUser);
}

$tr = $details['transfer'];
$isSuperAdmin = !empty($authUser['is_super_admin']);
$timelineSteps = [
    ['label' => '1. Source Bench Clerk Dispatch', 'actor' => $tr['initiated_by_name'] ?? '—', 'time' => $tr['initiated_at'] ?? null, 'detail' => $tr['source_bench_name'] ?? '—'],
    ['label' => '2. Source Scrutiny Receipt', 'actor' => $tr['source_received_by_name'] ?? 'Pending', 'time' => $tr['source_received_at'] ?? null, 'detail' => $tr['sending_scrutiny_name'] ?? '—'],
    ['label' => '3. Inter-Court Dispatch', 'actor' => $tr['intercourt_dispatched_by_name'] ?? 'Pending', 'time' => $tr['intercourt_dispatched_at'] ?? null, 'detail' => ($tr['from_court_name'] ?? '') . ' → ' . ($tr['to_court_name'] ?? 'Pending')],
    ['label' => '4. Destination Scrutiny Receipt', 'actor' => $tr['dest_received_by_name'] ?? 'Pending', 'time' => $tr['destination_received_at'] ?? null, 'detail' => $tr['receiving_scrutiny_name'] ?? 'Pending'],
    ['label' => '5. Receiving Document Verification', 'actor' => $tr['verified_by_name'] ?? 'Pending', 'time' => $tr['verified_at'] ?? null, 'detail' => $tr['verified_at'] ? 'All documents verified' : 'Pending'],
    ['label' => '6. Destination Bench Clerk Dispatch', 'actor' => $tr['bench_dispatched_by_name'] ?? 'Pending', 'time' => $tr['bench_dispatched_at'] ?? null, 'detail' => $tr['dest_bench_name'] ?? 'Pending'],
    ['label' => '7. Destination Bench Clerk Receipt (Completed)', 'actor' => $tr['completed_by_name'] ?? 'Pending', 'time' => $tr['completed_at'] ?? null, 'detail' => $tr['completed_at'] ? 'Transfer Completed' : 'Pending'],
];

if ($isSuperAdmin) {
    AdminLayout::begin('Transfer Details', 'transfers', $authUser, [['label' => 'Transfer History', 'href' => '/transfers/index.php'], ['label' => 'Details', 'href' => null]]);
} else {
    WorkspaceLayout::begin('Transfer Details', 'transfers', $authUser, WorkspaceNav::navForUser($authUser), [['label' => 'Transfer History', 'href' => '/transfers/index.php'], ['label' => 'Details', 'href' => null]]);
}
?>
<div class="page-header">
    <div>
        <h1 class="page-title">Court Transfer Details &mdash; <span class="mono"><?= e($tr['transfer_reference'] ?? '—') ?></span></h1>
        <p class="page-subtitle">
            Permanent Case No.: <strong class="mono"><?= e($tr['permanent_case_number'] ?? $tr['temporary_case_number']) ?></strong> &middot;
            Status: <span class="badge badge-gold"><?= e($tr['transfer_status_label']) ?></span>
        </p>
    </div>
    <a class="btn btn-secondary btn-sm" href="/transfers/index.php">&larr; Transfer History</a>
</div>

<section class="panel">
    <div class="panel-header"><h2 class="panel-title">Transfer Summary</h2></div>
    <div class="panel-body">
        <div class="meta-list">
            <div class="meta-item"><div class="meta-label">Permanent Case Number</div><div class="meta-value mono"><?= e($tr['permanent_case_number'] ?? '—') ?></div></div>
            <div class="meta-item"><div class="meta-label">Temporary Case Number</div><div class="meta-value mono"><?= e($tr['temporary_case_number']) ?></div></div>
            <div class="meta-item"><div class="meta-label">Original Court</div><div class="meta-value"><?= e($tr['original_court_name']) ?></div></div>
            <div class="meta-item"><div class="meta-label">Current Responsible Court</div><div class="meta-value"><?= e($tr['current_court_name']) ?></div></div>
            <div class="meta-item"><div class="meta-label">From Court</div><div class="meta-value"><?= e($tr['from_court_name']) ?></div></div>
            <div class="meta-item"><div class="meta-label">To Court</div><div class="meta-value"><?= e($tr['to_court_name'] ?? 'Pending Selection') ?></div></div>
            <div class="meta-item"><div class="meta-label">Bundle Reference</div><div class="meta-value mono"><?= e($tr['bundle_reference_number'] ?? '—') ?></div></div>
            <div class="meta-item"><div class="meta-label">Transfer Reason</div><div class="meta-value"><?= e($tr['transfer_reason'] ?? '—') ?></div></div>
        </div>
    </div>
</section>

<section class="panel">
    <div class="panel-header"><h2 class="panel-title">Chronological Transfer Timeline</h2></div>
    <div class="panel-body">
        <div class="table-responsive">
            <table class="data-table">
                <thead><tr><th>Step</th><th>Details</th><th>Actor</th><th>Timestamp (IST)</th></tr></thead>
                <tbody>
                    <?php foreach ($timelineSteps as $s): ?>
                        <tr>
                            <td><strong><?= e($s['label']) ?></strong></td>
                            <td><?= e($s['detail']) ?></td>
                            <td><?= e($s['actor']) ?></td>
                            <td class="mono"><?= e($s['time'] ? CustodyService::formatKolkata((string) $s['time']) : '—') ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</section>
<?php
if ($isSuperAdmin) {
    AdminLayout::end();
} else {
    WorkspaceLayout::end();
}

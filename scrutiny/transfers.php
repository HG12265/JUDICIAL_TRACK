<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/includes/auth/SessionManager.php';
require_once dirname(__DIR__) . '/includes/validation/Validator.php';
require_once dirname(__DIR__) . '/includes/services/AuditService.php';
require_once dirname(__DIR__) . '/includes/auth/AuthService.php';
require_once dirname(__DIR__) . '/includes/middleware/AccessControl.php';
require_once dirname(__DIR__) . '/includes/services/CustodyService.php';
require_once dirname(__DIR__) . '/includes/services/ScrutinyService.php';
require_once dirname(__DIR__) . '/includes/services/CourtTransferService.php';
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

$queue = strtoupper(Validator::cleanString((string) ($_GET['queue'] ?? 'READY'), 40));
if (!in_array($queue, ['READY', 'PENDING_VERIFICATION', 'VERIFIED'], true)) {
    $queue = 'READY';
}
$search = Validator::cleanString((string) ($_GET['q'] ?? ''), 120);
$page = Validator::validateOptionalPositiveInt($_GET['page'] ?? null, 'Page') ?? 1;

$listing = CourtTransferService::listTransfersPaginated($pdo, $authUser, ['queue' => $queue, 'q' => $search], $page, 15);
$canVerify = AccessControl::hasPermission($authUser, 'CASE_VERIFY_PERMANENT');
$dashHref = WorkspaceContext::dashboardUrlForUser($authUser);

$meta = match ($queue) {
    'PENDING_VERIFICATION' => ['title' => 'Pending Transfer Verification', 'nav' => 'tr_pending', 'sub' => 'Transferred bundles received from another court awaiting physical document verification.'],
    'VERIFIED'             => ['title' => 'Verified Transfers', 'nav' => 'tr_verified', 'sub' => 'Verified transferred bundles ready to scan and dispatch to this court\'s Bench Clerk.'],
    default                => ['title' => 'Ready for Court Transfer', 'nav' => 'tr_ready', 'sub' => 'Permanently numbered bundles received from this court\'s Bench Clerk ready for inter-court dispatch.'],
};

WorkspaceLayout::begin($meta['title'], $meta['nav'], $authUser, WorkspaceNav::navForUser($authUser), [
    ['label' => 'Court Transfers', 'href' => '/transfers/index.php'],
    ['label' => $meta['title'], 'href' => null],
]);
?>
<div class="page-header">
    <div>
        <h1 class="page-title"><?= e($meta['title']) ?></h1>
        <p class="page-subtitle"><?= e($meta['sub']) ?></p>
    </div>
    <div class="table-actions">
        <a class="btn btn-gold btn-sm" href="/movement/receive.php">Receive (QR Scan)</a>
        <a class="btn btn-primary btn-sm" href="/movement/dispatch.php">Dispatch (QR Scan)</a>
        <a class="btn btn-secondary btn-sm" href="/transfers/index.php">Transfer History</a>
        <a class="btn btn-secondary btn-sm" href="<?= e($dashHref) ?>">&larr; Dashboard</a>
    </div>
</div>

<section class="panel" aria-labelledby="scrutiny-transfers-title">
    <div class="panel-header">
        <h2 class="panel-title" id="scrutiny-transfers-title"><?= e($meta['title']) ?> (<?= e($listing['total']) ?>)</h2>
        <div class="table-actions">
            <a class="btn btn-sm <?= $queue === 'READY' ? 'btn-primary' : 'btn-secondary' ?>" href="/scrutiny/transfers.php?queue=READY">Ready</a>
            <a class="btn btn-sm <?= $queue === 'PENDING_VERIFICATION' ? 'btn-primary' : 'btn-secondary' ?>" href="/scrutiny/transfers.php?queue=PENDING_VERIFICATION">Pending Verification</a>
            <a class="btn btn-sm <?= $queue === 'VERIFIED' ? 'btn-primary' : 'btn-secondary' ?>" href="/scrutiny/transfers.php?queue=VERIFIED">Verified</a>
        </div>
    </div>
    <div class="panel-body">
        <form method="get" action="/scrutiny/transfers.php" class="filter-bar">
            <input type="hidden" name="queue" value="<?= e($queue) ?>">
            <input class="form-input filter-input" type="search" name="q" value="<?= e($search) ?>"
                   placeholder="Search Transfer Ref, Permanent Case No., Bundle Ref, or Reason...">
            <button type="submit" class="btn btn-primary btn-sm">Filter</button>
            <?php if ($search !== ''): ?>
                <a class="btn btn-secondary btn-sm" href="/scrutiny/transfers.php?queue=<?= e($queue) ?>">Reset</a>
            <?php endif; ?>
        </form>

        <?php if (count($listing['rows']) === 0): ?>
            <div class="empty-state">
                <p class="empty-state-title">No records in <?= e($meta['title']) ?></p>
                <p>Use Receive (QR Scan) to acknowledge arriving bundles or view complete history under Transfer History.</p>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Transfer Ref</th>
                            <th>Permanent Case No.</th>
                            <th>Bundle Ref</th>
                            <th>From &rarr; To Court</th>
                            <th>Docs</th>
                            <th>Transfer Reason</th>
                            <th>Status</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($listing['rows'] as $row): ?>
                            <tr>
                                <td class="mono"><strong><?= e($row['transfer_reference'] ?? '—') ?></strong></td>
                                <td>
                                    <strong class="mono"><?= e($row['permanent_case_number'] ?? $row['temporary_case_number']) ?></strong>
                                    <div class="form-help">Orig: <?= e($row['original_court_name']) ?></div>
                                </td>
                                <td class="mono"><?= e($row['bundle_reference_number'] ?? '—') ?></td>
                                <td>
                                    <?= e($row['from_court_name']) ?> &rarr;
                                    <?= e($row['to_court_name'] ?? 'Pending Selection') ?>
                                </td>
                                <td><?= e($row['expected_document_count'] ?? '—') ?></td>
                                <td><?= e($row['transfer_reason'] ?? 'Entered at inter-court dispatch') ?></td>
                                <td>
                                    <span class="badge <?= ($row['transfer_status'] ?? '') === 'DISCREPANCY_RECORDED' ? 'badge-warning' : 'badge-gold' ?>">
                                        <?= e($row['transfer_status_label']) ?>
                                    </span>
                                </td>
                                <td class="table-actions">
                                    <a class="btn btn-secondary btn-sm" href="/transfers/view.php?id=<?= e($row['transfer_id']) ?>">Details</a>
                                    <?php if ($queue === 'PENDING_VERIFICATION' && $canVerify): ?>
                                        <a class="btn btn-primary btn-sm" href="/scrutiny/transfer_verify.php?id=<?= e($row['transfer_id']) ?>">Verify Bundle</a>
                                    <?php elseif ($queue === 'READY' || $queue === 'VERIFIED'): ?>
                                        <a class="btn btn-primary btn-sm" href="/movement/dispatch.php">Dispatch (QR)</a>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>

        <?php if ($listing['total_pages'] > 1): ?>
            <div class="pagination">
                <?php for ($p = 1; $p <= $listing['total_pages']; $p++): ?>
                    <a class="page-link <?= $p === $listing['page'] ? 'is-active' : '' ?>"
                       href="/scrutiny/transfers.php?queue=<?= e($queue) ?>&q=<?= e(urlencode($search)) ?>&page=<?= e($p) ?>"><?= e($p) ?></a>
                <?php endfor; ?>
            </div>
        <?php endif; ?>
    </div>
</section>
<?php
WorkspaceLayout::end();

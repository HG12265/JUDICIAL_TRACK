<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/includes/auth/SessionManager.php';
require_once dirname(__DIR__) . '/includes/validation/Validator.php';
require_once dirname(__DIR__) . '/includes/services/AuditService.php';
require_once dirname(__DIR__) . '/includes/auth/AuthService.php';
require_once dirname(__DIR__) . '/includes/middleware/AccessControl.php';
require_once dirname(__DIR__) . '/includes/services/ScrutinyService.php';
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

$search = Validator::cleanString((string) ($_GET['q'] ?? ''), 120);
$page = Validator::validateOptionalPositiveInt($_GET['page'] ?? null, 'Page') ?? 1;
$listing = ScrutinyService::listPendingScrutinyPaginated($pdo, $authUser, $search, $page, 15);
$canVerify = AccessControl::hasPermission($authUser, 'CASE_VERIFY_PERMANENT');
$dashHref = WorkspaceContext::dashboardUrlForUser($authUser);

WorkspaceLayout::begin('Pending Scrutiny', 'scrutiny_pending', $authUser, WorkspaceNav::navForUser($authUser), [
    ['label' => 'Pending Scrutiny', 'href' => null],
]);
?>
<div class="page-header">
    <div>
        <h1 class="page-title">Pending Scrutiny</h1>
        <p class="page-subtitle">
            Sealed physical case bundles received into <strong><?= e($actor['scope_label']) ?></strong> awaiting document verification and permanent case number assignment.
        </p>
    </div>
    <div class="table-actions">
        <?php if (AccessControl::hasPermission($authUser, 'MOVEMENT_RECEIVE')): ?>
            <a class="btn btn-gold btn-sm" href="/movement/receive.php">Receive File (QR Scan)</a>
        <?php endif; ?>
        <a class="btn btn-secondary btn-sm" href="/scrutiny/completed.php">Completed Scrutiny</a>
        <a class="btn btn-secondary btn-sm" href="<?= e($dashHref) ?>">&larr; Dashboard</a>
    </div>
</div>

<section class="panel" aria-labelledby="pending-scrutiny-title">
    <div class="panel-header">
        <h2 class="panel-title" id="pending-scrutiny-title">Bundles Awaiting Initial Scrutiny (<?= e($listing['total']) ?>)</h2>
        <span class="badge badge-navy"><?= e($actor['court_name'] ?? 'Court Scope') ?></span>
    </div>
    <div class="panel-body">
        <form class="filter-bar" method="get" action="/scrutiny/pending.php">
            <div class="form-field">
                <label class="form-label" for="q">Search Temporary Case No., Bundle Ref, or Type</label>
                <input class="form-input" type="text" id="q" name="q" value="<?= e($search) ?>"
                       placeholder="Temp case no, bundle ref, case type...">
            </div>
            <button class="btn btn-primary" type="submit">Search</button>
            <?php if ($search !== ''): ?>
                <a class="btn btn-secondary" href="/scrutiny/pending.php">Reset</a>
            <?php endif; ?>
        </form>

        <?php if (count($listing['rows']) === 0): ?>
            <div class="empty-state">
                <p class="empty-state-title">No sealed bundles pending Scrutiny verification</p>
                <p>Bundles appear here once Sealing Section dispatches a sealed bundle and your Scrutiny scope acknowledges receipt via QR scan.</p>
                <?php if (AccessControl::hasPermission($authUser, 'MOVEMENT_RECEIVE')): ?>
                    <div style="margin-top: 10px;">
                        <a class="btn btn-gold btn-sm" href="/movement/receive.php">Open Receive QR Scanner</a>
                    </div>
                <?php endif; ?>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Temporary Case No.</th>
                            <th>Case Type</th>
                            <th>Bundle Reference</th>
                            <th>Documents</th>
                            <th>Received From</th>
                            <th>Received Date &amp; Time</th>
                            <th>Scrutiny Status</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($listing['rows'] as $row): ?>
                            <?php $hasDisc = ((int) ($row['open_discrepancy_count'] ?? 0)) > 0 || ($row['scrutiny_status'] ?? '') === 'DISCREPANCY_RECORDED'; ?>
                            <tr>
                                <td class="mono"><strong><?= e($row['temporary_case_number']) ?></strong></td>
                                <td><?= e($row['case_type_label']) ?></td>
                                <td class="mono"><?= e($row['bundle_reference_number']) ?></td>
                                <td><?= e($row['document_count']) ?></td>
                                <td><?= e($row['received_from_label']) ?></td>
                                <td class="mono">
                                    <?= e(CustodyService::formatKolkata((string) $row['received_at'])) ?>
                                    <div class="form-help"><?= e($row['receiving_staff_name']) ?></div>
                                </td>
                                <td>
                                    <span class="badge <?= $hasDisc ? 'badge-warning' : 'badge-gold' ?>">
                                        <?= e($row['scrutiny_status_label']) ?>
                                    </span>
                                    <?php if (((int) ($row['open_discrepancy_count'] ?? 0)) > 0): ?>
                                        <div class="form-help"><?= e($row['open_discrepancy_count']) ?> open discrepancy</div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div class="table-actions">
                                        <a class="btn btn-secondary btn-sm" href="/scrutiny/view.php?id=<?= e($row['bundle_id']) ?>">Details</a>
                                        <?php if ($canVerify): ?>
                                            <a class="btn btn-primary btn-sm" href="/scrutiny/verify.php?id=<?= e($row['bundle_id']) ?>">Verify Case</a>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <?php if ($listing['total_pages'] > 1): ?>
                <div class="pagination-bar" style="margin-top: 14px;">
                    <span>Page <?= e($listing['page']) ?> of <?= e($listing['total_pages']) ?> (<?= e($listing['total']) ?> bundles)</span>
                    <div class="pagination-links">
                        <?php if ($listing['page'] > 1): ?>
                            <a class="page-link" href="/scrutiny/pending.php?q=<?= urlencode($search) ?>&amp;page=<?= e($listing['page'] - 1) ?>">Previous</a>
                        <?php endif; ?>
                        <?php if ($listing['page'] < $listing['total_pages']): ?>
                            <a class="page-link" href="/scrutiny/pending.php?q=<?= urlencode($search) ?>&amp;page=<?= e($listing['page'] + 1) ?>">Next</a>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</section>
<?php
WorkspaceLayout::end();

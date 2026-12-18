<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/includes/auth/SessionManager.php';
require_once dirname(__DIR__) . '/includes/validation/Validator.php';
require_once dirname(__DIR__) . '/includes/services/AuditService.php';
require_once dirname(__DIR__) . '/includes/auth/AuthService.php';
require_once dirname(__DIR__) . '/includes/middleware/AccessControl.php';
require_once dirname(__DIR__) . '/includes/services/SealingService.php';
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

$sealedConfirm = null;
$sealedId = Validator::validateOptionalPositiveInt($_GET['sealed'] ?? null, 'Sealing Record ID');
if ($sealedId !== null && !empty($_SESSION['jt_last_sealing_result']) && (int) $_SESSION['jt_last_sealing_result']['sealing_record_id'] === $sealedId) {
    $sealedConfirm = $_SESSION['jt_last_sealing_result'];
    unset($_SESSION['jt_last_sealing_result']);
}

$search = Validator::cleanString((string) ($_GET['q'] ?? ''), 120);
$readinessFilter = Validator::cleanString((string) ($_GET['readiness'] ?? ''), 40);
$page = Validator::validateOptionalPositiveInt($_GET['page'] ?? null, 'Page') ?? 1;

$listing = SealingService::listSealedBundlesPaginated($pdo, $authUser, $search, $readinessFilter, $page, 15);
$canDispatch = AccessControl::hasPermission($authUser, 'MOVEMENT_DISPATCH');
$dashHref = WorkspaceContext::dashboardUrlForUser($authUser);

WorkspaceLayout::begin('Sealed Bundles', 'sealing_sealed', $authUser, WorkspaceNav::navForUser($authUser), [
    ['label' => 'Sealed Bundles', 'href' => null],
]);
?>
<div class="page-header">
    <div>
        <h1 class="page-title">Sealed Bundles</h1>
        <p class="page-subtitle">
            Completed physical sealing records inside <strong><?= e($actor['scope_label']) ?></strong> and current dispatch/receipt readiness.
        </p>
    </div>
    <div class="table-actions">
        <?php if ($canDispatch): ?>
            <a class="btn btn-primary btn-sm" href="/movement/dispatch.php">Dispatch (QR Scan)</a>
        <?php endif; ?>
        <a class="btn btn-secondary btn-sm" href="/sealing/pending.php">Pending Sealing</a>
        <a class="btn btn-secondary btn-sm" href="<?= e($dashHref) ?>">&larr; Dashboard</a>
    </div>
</div>

<?php if ($sealedConfirm !== null): ?>
    <section class="panel movement-success-card" aria-labelledby="seal-success-title">
        <div class="panel-header">
            <h2 class="panel-title" id="seal-success-title">Sealing Confirmed &mdash; <?= e($sealedConfirm['bundle_ref']) ?></h2>
            <span class="badge badge-active">SEALED &mdash; READY FOR DISPATCH</span>
        </div>
        <div class="panel-body">
            <div class="meta-list">
                <div class="meta-item">
                    <div class="meta-label">Temporary Case Number</div>
                    <div class="meta-value mono"><?= e($sealedConfirm['temporary_case_number']) ?></div>
                </div>
                <div class="meta-item">
                    <div class="meta-label">Bundle Reference</div>
                    <div class="meta-value mono"><?= e($sealedConfirm['bundle_ref']) ?></div>
                </div>
                <div class="meta-item">
                    <div class="meta-label">Sealed By</div>
                    <div class="meta-value"><?= e($sealedConfirm['sealed_by']) ?></div>
                </div>
                <div class="meta-item">
                    <div class="meta-label">Sealed Timestamp</div>
                    <div class="meta-value mono"><?= e($sealedConfirm['sealed_at_ist']) ?></div>
                </div>
            </div>
            <div class="table-actions" style="margin-top: 14px;">
                <?php if ($canDispatch): ?>
                    <a class="btn btn-primary" href="/movement/dispatch.php">Scan QR &amp; Dispatch to Scrutiny</a>
                <?php endif; ?>
                <a class="btn btn-secondary" href="/sealing/view.php?id=<?= e($sealedConfirm['bundle_id']) ?>">View Details</a>
                <a class="btn btn-secondary" href="/sealing/pending.php">Back to Pending Sealing</a>
            </div>
        </div>
    </section>
<?php endif; ?>

<section class="panel" aria-labelledby="sealed-bundles-list-title">
    <div class="panel-header">
        <h2 class="panel-title" id="sealed-bundles-list-title">Completed Sealing Records (<?= e($listing['total']) ?>)</h2>
        <span class="badge badge-navy"><?= e($actor['court_name'] ?? 'Court Scope') ?></span>
    </div>
    <div class="panel-body">
        <form class="filter-bar" method="get" action="/sealing/sealed.php">
            <div class="form-field">
                <label class="form-label" for="q">Search Case No., Bundle Ref, or Staff</label>
                <input class="form-input" type="text" id="q" name="q" value="<?= e($search) ?>"
                       placeholder="Temp case no, bundle ref, sealing staff...">
            </div>
            <div class="form-field">
                <label class="form-label" for="readiness">Readiness Status</label>
                <select class="form-select" id="readiness" name="readiness">
                    <option value="">All Statuses</option>
                    <option value="READY_FOR_DISPATCH" <?= $readinessFilter === 'READY_FOR_DISPATCH' ? 'selected' : '' ?>>Sealed — Ready for Dispatch</option>
                    <option value="IN_TRANSIT" <?= $readinessFilter === 'IN_TRANSIT' ? 'selected' : '' ?>>Sealed — In Transit</option>
                    <option value="RECEIVED_BY_NEXT_SECTION" <?= $readinessFilter === 'RECEIVED_BY_NEXT_SECTION' ? 'selected' : '' ?>>Sealed — Received by Next Section</option>
                </select>
            </div>
            <button class="btn btn-primary" type="submit">Apply</button>
            <?php if ($search !== '' || $readinessFilter !== ''): ?>
                <a class="btn btn-secondary" href="/sealing/sealed.php">Reset</a>
            <?php endif; ?>
        </form>

        <?php if (count($listing['rows']) === 0): ?>
            <div class="empty-state">
                <p class="empty-state-title">No sealed bundles match your filter</p>
                <p>Completed physical sealing confirmations recorded inside this Sealing Section will appear here.</p>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Temporary Case No.</th>
                            <th>Bundle Reference</th>
                            <th>Sealed By</th>
                            <th>Sealed Date &amp; Time</th>
                            <th>Current Custody</th>
                            <th>Status</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($listing['rows'] as $row): ?>
                            <?php
                            $badgeCls = match ($row['readiness_code']) {
                                'READY_FOR_DISPATCH'       => 'badge-active',
                                'IN_TRANSIT'               => 'badge-gold',
                                'RECEIVED_BY_NEXT_SECTION' => 'badge-navy',
                                default                    => 'badge-navy',
                            };
                            ?>
                            <tr>
                                <td class="mono"><strong><?= e($row['temporary_case_number']) ?></strong></td>
                                <td class="mono"><?= e($row['bundle_reference_number']) ?></td>
                                <td>
                                    <?= e($row['sealed_by_name']) ?>
                                    <div class="form-help mono"><?= e($row['sealed_by_username']) ?></div>
                                </td>
                                <td class="mono"><?= e(CustodyService::formatKolkata((string) $row['sealed_at'])) ?></td>
                                <td><?= e($row['custody_label']) ?></td>
                                <td><span class="badge <?= e($badgeCls) ?>"><?= e($row['readiness_label']) ?></span></td>
                                <td>
                                    <div class="table-actions">
                                        <a class="btn btn-secondary btn-sm" href="/sealing/view.php?id=<?= e($row['bundle_id']) ?>">Details</a>
                                        <?php if ($canDispatch && $row['readiness_code'] === 'READY_FOR_DISPATCH'): ?>
                                            <a class="btn btn-primary btn-sm" href="/movement/dispatch.php">Dispatch (QR Scan)</a>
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
                    <span>Page <?= e($listing['page']) ?> of <?= e($listing['total_pages']) ?> (<?= e($listing['total']) ?> records)</span>
                    <div class="pagination-links">
                        <?php if ($listing['page'] > 1): ?>
                            <a class="page-link" href="/sealing/sealed.php?q=<?= urlencode($search) ?>&amp;readiness=<?= urlencode($readinessFilter) ?>&amp;page=<?= e($listing['page'] - 1) ?>">Previous</a>
                        <?php endif; ?>
                        <?php if ($listing['page'] < $listing['total_pages']): ?>
                            <a class="page-link" href="/sealing/sealed.php?q=<?= urlencode($search) ?>&amp;readiness=<?= urlencode($readinessFilter) ?>&amp;page=<?= e($listing['page'] + 1) ?>">Next</a>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</section>
<?php
WorkspaceLayout::end();

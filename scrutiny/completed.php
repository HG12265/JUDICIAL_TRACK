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

$verifyConfirm = null;
$verifiedId = Validator::validateOptionalPositiveInt($_GET['verified'] ?? null, 'Scrutiny Record ID');
if ($verifiedId !== null && !empty($_SESSION['jt_last_scrutiny_result']) && (int) $_SESSION['jt_last_scrutiny_result']['scrutiny_record_id'] === $verifiedId) {
    $verifyConfirm = $_SESSION['jt_last_scrutiny_result'];
    unset($_SESSION['jt_last_scrutiny_result']);
}

$search = Validator::cleanString((string) ($_GET['q'] ?? ''), 120);
$readinessFilter = Validator::cleanString((string) ($_GET['readiness'] ?? ''), 40);
$page = Validator::validateOptionalPositiveInt($_GET['page'] ?? null, 'Page') ?? 1;

$listing = ScrutinyService::listCompletedScrutinyPaginated($pdo, $authUser, $search, $readinessFilter, $page, 15);
$canDispatch = AccessControl::hasPermission($authUser, 'MOVEMENT_DISPATCH');
$dashHref = WorkspaceContext::dashboardUrlForUser($authUser);

WorkspaceLayout::begin('Completed Scrutiny', 'scrutiny_completed', $authUser, WorkspaceNav::navForUser($authUser), [
    ['label' => 'Completed Scrutiny', 'href' => null],
]);
?>
<div class="page-header">
    <div>
        <h1 class="page-title">Completed Scrutiny</h1>
        <p class="page-subtitle">
            Verified case bundles with assigned Permanent Case Numbers under <strong><?= e($actor['scope_label']) ?></strong>.
        </p>
    </div>
    <div class="table-actions">
        <?php if ($canDispatch): ?>
            <a class="btn btn-primary btn-sm" href="/movement/dispatch.php">Dispatch (QR Scan)</a>
        <?php endif; ?>
        <a class="btn btn-secondary btn-sm" href="/scrutiny/pending.php">Pending Scrutiny</a>
        <a class="btn btn-secondary btn-sm" href="<?= e($dashHref) ?>">&larr; Dashboard</a>
    </div>
</div>

<?php if ($verifyConfirm !== null): ?>
    <section class="panel movement-success-card" aria-labelledby="scrutiny-success-title">
        <div class="panel-header">
            <h2 class="panel-title" id="scrutiny-success-title">Scrutiny Completed &mdash; <?= e($verifyConfirm['permanent_case_number']) ?></h2>
            <span class="badge badge-active">VERIFIED &mdash; READY FOR DISPATCH</span>
        </div>
        <div class="panel-body">
            <div class="meta-list">
                <div class="meta-item">
                    <div class="meta-label">Permanent Case Number</div>
                    <div class="meta-value mono"><strong><?= e($verifyConfirm['permanent_case_number']) ?></strong></div>
                </div>
                <div class="meta-item">
                    <div class="meta-label">Temporary Case Number (Historical)</div>
                    <div class="meta-value mono"><?= e($verifyConfirm['temporary_case_number']) ?></div>
                </div>
                <div class="meta-item">
                    <div class="meta-label">Bundle Reference &amp; Verified Docs</div>
                    <div class="meta-value mono"><?= e($verifyConfirm['bundle_ref']) ?> &middot; <?= e($verifyConfirm['verified_docs_count']) ?> verified</div>
                </div>
                <div class="meta-item">
                    <div class="meta-label">Verified By &amp; Time</div>
                    <div class="meta-value">
                        <?= e($verifyConfirm['verified_by']) ?>
                        <div class="form-help mono"><?= e($verifyConfirm['verified_at_ist']) ?></div>
                    </div>
                </div>
            </div>
            <div class="table-actions" style="margin-top: 14px;">
                <?php if ($canDispatch): ?>
                    <a class="btn btn-primary" href="/movement/dispatch.php">Scan QR &amp; Dispatch to Bench Clerk</a>
                <?php endif; ?>
                <a class="btn btn-secondary" href="/scrutiny/view.php?id=<?= e($verifyConfirm['bundle_id']) ?>">View Details</a>
                <a class="btn btn-secondary" href="/scrutiny/pending.php">Back to Pending Scrutiny</a>
            </div>
        </div>
    </section>
<?php endif; ?>

<section class="panel" aria-labelledby="completed-scrutiny-list-title">
    <div class="panel-header">
        <h2 class="panel-title" id="completed-scrutiny-list-title">Completed Scrutiny Records (<?= e($listing['total']) ?>)</h2>
        <span class="badge badge-navy"><?= e($actor['court_name'] ?? 'Court Scope') ?></span>
    </div>
    <div class="panel-body">
        <form class="filter-bar" method="get" action="/scrutiny/completed.php">
            <div class="form-field">
                <label class="form-label" for="q">Search Permanent/Temporary No., Bundle Ref, or Staff</label>
                <input class="form-input" type="text" id="q" name="q" value="<?= e($search) ?>"
                       placeholder="Permanent no, temp no, bundle ref, staff...">
            </div>
            <div class="form-field">
                <label class="form-label" for="readiness">Readiness Status</label>
                <select class="form-select" id="readiness" name="readiness">
                    <option value="">All Statuses</option>
                    <option value="READY_FOR_DISPATCH" <?= $readinessFilter === 'READY_FOR_DISPATCH' ? 'selected' : '' ?>>Verified — Ready for Dispatch</option>
                    <option value="IN_TRANSIT" <?= $readinessFilter === 'IN_TRANSIT' ? 'selected' : '' ?>>Verified — In Transit</option>
                    <option value="RECEIVED_BY_NEXT_SECTION" <?= $readinessFilter === 'RECEIVED_BY_NEXT_SECTION' ? 'selected' : '' ?>>Verified — Received by Next Section</option>
                </select>
            </div>
            <button class="btn btn-primary" type="submit">Apply</button>
            <?php if ($search !== '' || $readinessFilter !== ''): ?>
                <a class="btn btn-secondary" href="/scrutiny/completed.php">Reset</a>
            <?php endif; ?>
        </form>

        <?php if (count($listing['rows']) === 0): ?>
            <div class="empty-state">
                <p class="empty-state-title">No completed Scrutiny records match your filter</p>
                <p>Bundles verified with assigned Permanent Case Numbers in this Scrutiny Section appear here.</p>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Permanent Case No.</th>
                            <th>Temporary Case No.</th>
                            <th>Bundle Reference</th>
                            <th>Verified Docs</th>
                            <th>Verified By</th>
                            <th>Verification Date &amp; Time</th>
                            <th>Readiness Status</th>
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
                                <td class="mono"><strong><?= e($row['assigned_permanent_number']) ?></strong></td>
                                <td class="mono"><?= e($row['temporary_case_number']) ?></td>
                                <td class="mono"><?= e($row['bundle_reference_number']) ?></td>
                                <td><?= e($row['verified_doc_count']) ?></td>
                                <td>
                                    <?= e($row['verified_by_name']) ?>
                                    <div class="form-help mono"><?= e($row['verified_by_username']) ?></div>
                                </td>
                                <td class="mono">
                                    <?= e(CustodyService::formatKolkata((string) $row['verified_at'])) ?>
                                    <div class="form-help"><?= e($row['custody_label']) ?></div>
                                </td>
                                <td><span class="badge <?= e($badgeCls) ?>"><?= e($row['readiness_label']) ?></span></td>
                                <td>
                                    <div class="table-actions">
                                        <a class="btn btn-secondary btn-sm" href="/scrutiny/view.php?id=<?= e($row['bundle_id']) ?>">Details</a>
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
                            <a class="page-link" href="/scrutiny/completed.php?q=<?= urlencode($search) ?>&amp;readiness=<?= urlencode($readinessFilter) ?>&amp;page=<?= e($listing['page'] - 1) ?>">Previous</a>
                        <?php endif; ?>
                        <?php if ($listing['page'] < $listing['total_pages']): ?>
                            <a class="page-link" href="/scrutiny/completed.php?q=<?= urlencode($search) ?>&amp;readiness=<?= urlencode($readinessFilter) ?>&amp;page=<?= e($listing['page'] + 1) ?>">Next</a>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</section>
<?php
WorkspaceLayout::end();

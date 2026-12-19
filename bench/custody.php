<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/includes/auth/SessionManager.php';
require_once dirname(__DIR__) . '/includes/validation/Validator.php';
require_once dirname(__DIR__) . '/includes/services/AuditService.php';
require_once dirname(__DIR__) . '/includes/auth/AuthService.php';
require_once dirname(__DIR__) . '/includes/middleware/AccessControl.php';
require_once dirname(__DIR__) . '/includes/services/BenchClerkService.php';
require_once dirname(__DIR__) . '/includes/workspace/WorkspaceNav.php';
require_once dirname(__DIR__) . '/includes/layout/WorkspaceLayout.php';

jt_send_security_headers();
$pdo = jt_db();
$authUser = AccessControl::requireAuth($pdo);

try {
    $actor = BenchClerkService::assertBenchClerkActor($pdo, $authUser, null, jt_client_ip());
} catch (RuntimeException $e) {
    AccessControl::renderForbiddenPage($authUser);
}

$search = Validator::cleanString((string) ($_GET['q'] ?? ''), 100);
$page = Validator::validateOptionalPositiveInt($_GET['page'] ?? null, 'Page') ?? 1;

$listing = BenchClerkService::listInMyCustodyPaginated($pdo, $authUser, $search, $page, 15);
$canDispatch = AccessControl::hasPermission($authUser, 'MOVEMENT_DISPATCH');
$dashHref = WorkspaceContext::dashboardUrlForUser($authUser);

WorkspaceLayout::begin('In My Custody — Bench Clerk', 'bench_custody', $authUser, WorkspaceNav::navForUser($authUser), [
    ['label' => 'In My Custody', 'href' => null],
]);
?>
<div class="page-header">
    <div>
        <h1 class="page-title">Bundles Currently in My Custody</h1>
        <p class="page-subtitle">
            Verified physical case bundles currently present in <strong><?= e($actor['scope_label']) ?></strong> (excludes in-transit and externally held items).
        </p>
    </div>
    <div class="table-actions">
        <?php if ($canDispatch): ?>
            <a class="btn btn-primary btn-sm" href="/movement/dispatch.php">Dispatch (QR Scan)</a>
        <?php endif; ?>
        <a class="btn btn-secondary btn-sm" href="/bench/cases.php">My Cases</a>
        <a class="btn btn-secondary btn-sm" href="<?= e($dashHref) ?>">&larr; Dashboard</a>
    </div>
</div>

<section class="panel" aria-labelledby="bench-custody-title">
    <div class="panel-header">
        <h2 class="panel-title" id="bench-custody-title">Physically Present Bundles (<?= e($listing['total']) ?>)</h2>
        <span class="badge badge-active">VERIFIED CUSTODY</span>
    </div>
    <div class="panel-body">
        <form method="get" action="/bench/custody.php" class="filter-bar">
            <input class="form-input filter-input" type="search" name="q" value="<?= e($search) ?>"
                   placeholder="Search Permanent No., Historical Temp No., or Bundle Ref...">
            <button type="submit" class="btn btn-primary btn-sm">Filter</button>
            <?php if ($search !== ''): ?>
                <a class="btn btn-secondary btn-sm" href="/bench/custody.php">Reset</a>
            <?php endif; ?>
        </form>

        <?php if (count($listing['rows']) === 0): ?>
            <div class="empty-state">
                <p class="empty-state-title">No physical bundles are currently held in your Bench Clerk custody</p>
                <p>Use <strong>Receive</strong> to scan arriving bundles from Scrutiny or returned bundles from Court Hall.</p>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Permanent Case No.</th>
                            <th>Bundle Reference</th>
                            <th>Verified Custody Location</th>
                            <th>Document Presence</th>
                            <th>Hearing / Lifecycle</th>
                            <th>Last Receipt (IST)</th>
                            <th>Movement Status</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($listing['rows'] as $row): ?>
                            <tr>
                                <td>
                                    <strong class="mono"><?= e($row['permanent_case_number']) ?></strong>
                                    <div class="form-help mono">Temp: <?= e($row['temporary_case_number']) ?></div>
                                </td>
                                <td class="mono"><?= e($row['bundle_reference_number']) ?></td>
                                <td><?= e($row['custody_label']) ?></td>
                                <td>
                                    <?= e($row['in_bundle_docs']) ?> / <?= e($row['total_docs']) ?> in bundle
                                    <?php if ((int) $row['detached_docs'] > 0): ?>
                                        <div class="form-help"><?= e($row['detached_docs']) ?> detached/absent</div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if (!empty($row['is_pending_storage']) && $row['is_pending_storage'] !== 'f'): ?>
                                        <span class="badge badge-gold">Disposed &mdash; Pending Storage</span>
                                    <?php elseif (!empty($row['latest_hearing_outcome_name'])): ?>
                                        <div><strong><?= e($row['latest_hearing_outcome_name']) ?></strong></div>
                                        <?php if (!empty($row['next_hearing_date'])): ?>
                                            <div class="form-help">Next: <span class="mono"><?= e($row['next_hearing_date']) ?></span></div>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span class="badge badge-navy"><?= e($row['case_status_name']) ?></span>
                                    <?php endif; ?>
                                </td>
                                <td class="mono"><?= e(CustodyService::formatKolkata($row['last_verified_at'] ?? null)) ?></td>
                                <td><span class="badge badge-active"><?= e($row['current_movement_status']) ?></span></td>
                                <td class="table-actions">
                                    <a class="btn btn-secondary btn-sm" href="/bench/view.php?id=<?= e($row['case_id']) ?>">Details</a>
                                    <?php if ($canDispatch): ?>
                                        <a class="btn btn-primary btn-sm" href="/movement/dispatch.php">Dispatch (QR Scan)</a>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <?php if ($listing['total_pages'] > 1): ?>
                <div class="pagination">
                    <?php for ($p = 1; $p <= $listing['total_pages']; $p++): ?>
                        <a class="page-link <?= $p === $listing['page'] ? 'is-active' : '' ?>"
                           href="/bench/custody.php?q=<?= e(urlencode($search)) ?>&page=<?= e($p) ?>"><?= e($p) ?></a>
                    <?php endfor; ?>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</section>
<?php
WorkspaceLayout::end();

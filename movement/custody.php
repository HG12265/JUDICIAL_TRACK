<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/includes/auth/SessionManager.php';
require_once dirname(__DIR__) . '/includes/validation/Validator.php';
require_once dirname(__DIR__) . '/includes/services/AuditService.php';
require_once dirname(__DIR__) . '/includes/auth/AuthService.php';
require_once dirname(__DIR__) . '/includes/middleware/AccessControl.php';
require_once dirname(__DIR__) . '/includes/services/CustodyService.php';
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

$search = Validator::cleanString((string) ($_GET['q'] ?? ''), 100);
$page = Validator::validateOptionalPositiveInt($_GET['page'] ?? null, 'Page') ?? 1;
$listing = CustodyService::listBundlesInCustodyPaginated($pdo, $authUser, $search, $page, 15);
$canDispatch = $ctx['can_dispatch'];
$canReceive = $ctx['can_receive'];
$dashHref = WorkspaceContext::dashboardUrlForUser($authUser);

if (!empty($authUser['is_super_admin'])) {
    AdminLayout::begin('In My Custody', 'mv_custody', $authUser, [
        ['label' => 'In My Custody', 'href' => null],
    ]);
} else {
    WorkspaceLayout::begin('In My Custody', 'mv_custody', $authUser, WorkspaceNav::navForUser($authUser), [
        ['label' => 'In My Custody', 'href' => null],
    ]);
}
?>
<div class="page-header">
    <div>
        <h1 class="page-title">Files Currently in My Custody</h1>
        <p class="page-subtitle">
            Verified physical case bundles currently held within your authorised scope (excludes bundles in transit or dispatched externally).
        </p>
    </div>
    <div class="table-actions">
        <?php if ($canReceive): ?>
            <a class="btn btn-gold btn-sm" href="/movement/receive.php">Receive (QR Scan)</a>
        <?php endif; ?>
        <?php if ($canDispatch): ?>
            <a class="btn btn-primary btn-sm" href="/movement/dispatch.php">Dispatch (QR Scan)</a>
        <?php endif; ?>
        <a class="btn btn-secondary btn-sm" href="<?= e($dashHref) ?>">&larr; Dashboard</a>
    </div>
</div>

<section class="panel" aria-labelledby="mv-custody-title">
    <div class="panel-header">
        <h2 class="panel-title" id="mv-custody-title">Verified Physical Bundles in Custody (<?= e($listing['total']) ?>)</h2>
        <span class="badge badge-active">VERIFIED CUSTODY</span>
    </div>
    <div class="panel-body">
        <form method="get" action="/movement/custody.php" class="filter-bar">
            <input class="form-input filter-input" type="search" name="q" value="<?= e($search) ?>"
                   placeholder="Search Permanent No., Historical Temp No., or Bundle Ref...">
            <button type="submit" class="btn btn-primary btn-sm">Filter</button>
            <?php if ($search !== ''): ?>
                <a class="btn btn-secondary btn-sm" href="/movement/custody.php">Reset</a>
            <?php endif; ?>
        </form>

        <?php if (count($listing['rows']) === 0): ?>
            <div class="empty-state">
                <p class="empty-state-title">No physical bundles are currently held in your custody</p>
                <p>Use <strong>Receive</strong> to scan incoming case bundles and acknowledge physical receipt.</p>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Case Number</th>
                            <th>Bundle Reference</th>
                            <th>Verified Custody Location</th>
                            <th>Responsible Bench Clerk</th>
                            <th>Documents</th>
                            <th>Last Receipt (IST)</th>
                            <th>Movement Status</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($listing['rows'] as $row): ?>
                            <tr>
                                <td>
                                    <strong class="mono"><?= e(!empty($row['permanent_case_number']) ? $row['permanent_case_number'] : $row['temporary_case_number']) ?></strong>
                                    <?php if (!empty($row['permanent_case_number'])): ?>
                                        <div class="form-help mono">Temp: <?= e($row['temporary_case_number']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td class="mono"><?= e($row['bundle_reference_number']) ?></td>
                                <td><?= e($row['custody_label']) ?></td>
                                <td><?= e($row['responsible_bench_label'] ?? '—') ?></td>
                                <td>
                                    <?= e($row['in_bundle_docs']) ?> / <?= e($row['total_docs']) ?> in bundle
                                    <?php if ((int) $row['detached_docs'] > 0): ?>
                                        <div class="form-help"><?= e($row['detached_docs']) ?> detached/absent</div>
                                    <?php endif; ?>
                                </td>
                                <td class="mono"><?= e(CustodyService::formatKolkata($row['last_verified_at'] ?? null)) ?></td>
                                <td><span class="badge badge-active"><?= e($row['current_movement_status']) ?></span></td>
                                <td class="table-actions">
                                    <?php if ($canDispatch): ?>
                                        <a class="btn btn-primary btn-sm" href="/movement/dispatch.php">Dispatch</a>
                                    <?php endif; ?>
                                    <a class="btn btn-secondary btn-sm" href="/movement/history.php?search=<?= e(urlencode((string) $row['bundle_reference_number'])) ?>">History</a>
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
                           href="/movement/custody.php?q=<?= e(urlencode($search)) ?>&page=<?= e($p) ?>"><?= e($p) ?></a>
                    <?php endfor; ?>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</section>
<?php
if (!empty($authUser['is_super_admin'])) {
    AdminLayout::end();
} else {
    WorkspaceLayout::end();
}

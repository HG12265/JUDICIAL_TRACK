<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/includes/auth/SessionManager.php';
require_once dirname(__DIR__) . '/includes/validation/Validator.php';
require_once dirname(__DIR__) . '/includes/services/AuditService.php';
require_once dirname(__DIR__) . '/includes/auth/AuthService.php';
require_once dirname(__DIR__) . '/includes/middleware/AccessControl.php';
require_once dirname(__DIR__) . '/includes/services/CustodyService.php';
require_once dirname(__DIR__) . '/includes/services/CourtTransferService.php';
require_once dirname(__DIR__) . '/includes/workspace/WorkspaceNav.php';
require_once dirname(__DIR__) . '/includes/layout/WorkspaceLayout.php';
require_once dirname(__DIR__) . '/includes/layout/AdminLayout.php';

jt_send_security_headers();
$pdo = jt_db();
$authUser = AccessControl::requireAuth($pdo);

$isSuperAdmin = !empty($authUser['is_super_admin']);
$active = $authUser['active_assignment'] ?? null;
$roleCode = is_array($active) ? (string) ($active['role_code'] ?? '') : '';
$secType = is_array($active) ? (string) ($active['section_type_code'] ?? '') : '';
if (!$isSuperAdmin && $roleCode !== 'COURT_ADMIN' && !in_array($secType, ['SCRUTINY', 'BENCH_CLERK'], true)) {
    AccessControl::renderForbiddenPage($authUser);
}

$search = Validator::cleanString((string) ($_GET['q'] ?? ''), 120);
$page = Validator::validateOptionalPositiveInt($_GET['page'] ?? null, 'Page') ?? 1;
$listing = CourtTransferService::listTransfersPaginated($pdo, $authUser, ['q' => $search], $page, 15);
$dashHref = WorkspaceContext::dashboardUrlForUser($authUser);

if ($isSuperAdmin) {
    AdminLayout::begin('Court Transfer History', 'transfers', $authUser, [['label' => 'Transfer History', 'href' => null]]);
} else {
    WorkspaceLayout::begin('Court Transfer History', 'transfers', $authUser, WorkspaceNav::navForUser($authUser), [['label' => 'Transfer History', 'href' => null]]);
}
?>
<div class="page-header">
    <div>
        <h1 class="page-title">Court Transfer History</h1>
        <p class="page-subtitle">Read-only, scoped history of court-to-court physical case bundle transfers.</p>
    </div>
    <a class="btn btn-secondary btn-sm" href="<?= e($dashHref) ?>">&larr; Dashboard</a>
</div>

<section class="panel" aria-labelledby="tr-history-title">
    <div class="panel-header">
        <h2 class="panel-title" id="tr-history-title">Transfers (<?= e($listing['total']) ?>)</h2>
    </div>
    <div class="panel-body">
        <form method="get" action="/transfers/index.php" class="filter-bar">
            <input class="form-input filter-input" type="search" name="q" value="<?= e($search) ?>"
                   placeholder="Search Transfer Ref, Permanent Case No., Bundle Ref, or Reason...">
            <button type="submit" class="btn btn-primary btn-sm">Filter</button>
            <?php if ($search !== ''): ?>
                <a class="btn btn-secondary btn-sm" href="/transfers/index.php">Reset</a>
            <?php endif; ?>
        </form>

        <?php if (count($listing['rows']) === 0): ?>
            <div class="empty-state">
                <p class="empty-state-title">No court transfers recorded within your scope</p>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>S.No</th>
                            <th>Transfer Reference</th>
                            <th>Permanent Case No.</th>
                            <th>Original Court</th>
                            <th>From Court</th>
                            <th>To Court</th>
                            <th>Transfer Reason</th>
                            <th>Dispatch (IST)</th>
                            <th>Receipt (IST)</th>
                            <th>Status</th>
                            <th>Details</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php $start = ($listing['page'] - 1) * $listing['per_page']; ?>
                        <?php foreach ($listing['rows'] as $i => $row): ?>
                            <tr>
                                <td><?= e($start + $i + 1) ?></td>
                                <td class="mono"><strong><?= e($row['transfer_reference'] ?? '—') ?></strong></td>
                                <td class="mono"><?= e($row['permanent_case_number'] ?? $row['temporary_case_number']) ?></td>
                                <td><?= e($row['original_court_name']) ?></td>
                                <td><?= e($row['from_court_name']) ?></td>
                                <td><?= e($row['to_court_name'] ?? 'Pending') ?></td>
                                <td><?= e($row['transfer_reason'] ?? '—') ?></td>
                                <td class="mono"><?= e(CustodyService::formatKolkata($row['intercourt_dispatched_at'] ?? $row['initiated_at'])) ?></td>
                                <td class="mono"><?= e(CustodyService::formatKolkata($row['destination_received_at'] ?? null)) ?></td>
                                <td><span class="badge badge-gold"><?= e($row['transfer_status_label']) ?></span></td>
                                <td><a class="btn btn-secondary btn-sm" href="/transfers/view.php?id=<?= e($row['transfer_id']) ?>">Details</a></td>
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
                       href="/transfers/index.php?q=<?= e(urlencode($search)) ?>&page=<?= e($p) ?>"><?= e($p) ?></a>
                <?php endfor; ?>
            </div>
        <?php endif; ?>
    </div>
</section>
<?php
if ($isSuperAdmin) {
    AdminLayout::end();
} else {
    WorkspaceLayout::end();
}

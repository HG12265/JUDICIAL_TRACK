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
$issueStatus = strtoupper(Validator::cleanString((string) ($_GET['issue_status'] ?? ''), 40));
$page = Validator::validateOptionalPositiveInt($_GET['page'] ?? null, 'Page') ?? 1;

$listing = BenchClerkService::listTemporaryIssuesPaginated($pdo, $authUser, [
    'search'       => $search,
    'issue_status' => $issueStatus,
], $page, 15);
$dashHref = WorkspaceContext::dashboardUrlForUser($authUser);

WorkspaceLayout::begin('Temporary Issues — Bench Clerk', 'bench_issues', $authUser, WorkspaceNav::navForUser($authUser), [
    ['label' => 'Temporary Issues', 'href' => null],
]);
?>
<div class="page-header">
    <div>
        <h1 class="page-title">Temporary Bundle Issues &amp; Returns</h1>
        <p class="page-subtitle">
            Track Court Hall temporary bundle dispatches, destination receipt acknowledgements, and confirmed returns to <strong><?= e($actor['scope_label']) ?></strong>.
        </p>
    </div>
    <div class="table-actions">
        <a class="btn btn-primary btn-sm" href="/movement/dispatch.php">Dispatch (QR Scan)</a>
        <a class="btn btn-gold btn-sm" href="/movement/receive.php">Receive Return (QR Scan)</a>
        <a class="btn btn-secondary btn-sm" href="<?= e($dashHref) ?>">&larr; Dashboard</a>
    </div>
</div>

<section class="panel" aria-labelledby="bench-issues-title">
    <div class="panel-header">
        <h2 class="panel-title" id="bench-issues-title">Temporary Issue Ledger (<?= e($listing['total']) ?>)</h2>
        <span class="badge badge-navy">NON-TRANSFERABLE CUSTODY</span>
    </div>
    <div class="panel-body">
        <form method="get" action="/bench/issues.php" class="filter-bar">
            <input class="form-input filter-input" type="search" name="q" value="<?= e($search) ?>"
                   placeholder="Search Permanent No., Bundle Ref, or Destination...">
            <select class="form-select" name="issue_status" style="max-width: 240px;">
                <option value="">All Temporary Issues</option>
                <option value="OPEN" <?= $issueStatus === 'OPEN' ? 'selected' : '' ?>>Open (Awaiting Confirmed Return)</option>
                <?php foreach (BenchClerkService::ISSUE_STATUS_LABELS as $code => $label): ?>
                    <option value="<?= e($code) ?>" <?= $issueStatus === $code ? 'selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
            <button type="submit" class="btn btn-primary btn-sm">Filter</button>
            <?php if ($search !== '' || $issueStatus !== ''): ?>
                <a class="btn btn-secondary btn-sm" href="/bench/issues.php">Reset</a>
            <?php endif; ?>
        </form>

        <?php if (count($listing['rows']) === 0): ?>
            <div class="empty-state">
                <p class="empty-state-title">No temporary issue records match the current filter</p>
                <p>When bundles in Bench Clerk custody are scanned and dispatched to a same-court Court Hall, they are tracked here until returned and acknowledged.</p>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Permanent Case No.</th>
                            <th>Bundle Reference</th>
                            <th>Destination</th>
                            <th>Issued Date &amp; Time (IST)</th>
                            <th>Current Location</th>
                            <th>Return Status</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($listing['rows'] as $row): ?>
                            <?php
                            $badgeCls = match ((string) $row['issue_status']) {
                                'RETURNED_TO_BENCH_CLERK' => 'badge-active',
                                'RECEIVED_AT_DESTINATION' => 'badge-navy',
                                default                   => 'badge-gold',
                            };
                            ?>
                            <tr>
                                <td>
                                    <strong class="mono"><?= e($row['permanent_case_number']) ?></strong>
                                    <div class="form-help mono">Temp: <?= e($row['temporary_case_number']) ?></div>
                                </td>
                                <td class="mono"><?= e($row['bundle_reference_number']) ?></td>
                                <td>
                                    <?= e($row['destination_label']) ?>
                                    <div class="form-help"><?= e($row['purpose_name']) ?></div>
                                </td>
                                <td>
                                    <div class="mono"><?= e(CustodyService::formatKolkata((string) $row['issued_at'])) ?></div>
                                    <div class="form-help">By <?= e($row['issued_by_name']) ?></div>
                                </td>
                                <td><?= e($row['current_location_label']) ?></td>
                                <td>
                                    <span class="badge <?= e($badgeCls) ?>"><?= e($row['issue_status_label']) ?></span>
                                    <?php if (!empty($row['returned_at'])): ?>
                                        <div class="form-help mono"><?= e(CustodyService::formatKolkata((string) $row['returned_at'])) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td class="table-actions">
                                    <a class="btn btn-secondary btn-sm" href="/bench/view.php?id=<?= e($row['case_id']) ?>">Details</a>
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
                           href="/bench/issues.php?q=<?= e(urlencode($search)) ?>&issue_status=<?= e(urlencode($issueStatus)) ?>&page=<?= e($p) ?>"><?= e($p) ?></a>
                    <?php endfor; ?>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</section>
<?php
WorkspaceLayout::end();

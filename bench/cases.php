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
$caseStatus = strtoupper(Validator::cleanString((string) ($_GET['case_status'] ?? ''), 40));
$mvFilter = strtoupper(Validator::cleanString((string) ($_GET['movement_filter'] ?? ''), 40));
$page = Validator::validateOptionalPositiveInt($_GET['page'] ?? null, 'Page') ?? 1;

$listing = BenchClerkService::listMyCasesPaginated($pdo, $authUser, [
    'search'          => $search,
    'case_status'     => $caseStatus,
    'movement_filter' => $mvFilter,
], $page, 15);
$dashHref = WorkspaceContext::dashboardUrlForUser($authUser);

WorkspaceLayout::begin('My Cases — Bench Clerk', 'bench_cases', $authUser, WorkspaceNav::navForUser($authUser), [
    ['label' => 'My Cases', 'href' => null],
]);
?>
<div class="page-header">
    <div>
        <h1 class="page-title">My Cases</h1>
        <p class="page-subtitle">
            Permanently numbered cases assigned to <strong><?= e($actor['scope_label']) ?></strong>, including bundles temporarily issued elsewhere.
        </p>
    </div>
    <div class="table-actions">
        <a class="btn btn-secondary btn-sm" href="/bench/custody.php">In My Custody</a>
        <a class="btn btn-secondary btn-sm" href="/bench/issues.php">Temporary Issues</a>
        <a class="btn btn-secondary btn-sm" href="<?= e($dashHref) ?>">&larr; Dashboard</a>
    </div>
</div>

<section class="panel" aria-labelledby="bench-cases-title">
    <div class="panel-header">
        <h2 class="panel-title" id="bench-cases-title">Assigned Case Bundles (<?= e($listing['total']) ?>)</h2>
        <span class="badge badge-gold">BENCH CLERK RESPONSIBILITY</span>
    </div>
    <div class="panel-body">
        <form method="get" action="/bench/cases.php" class="filter-bar">
            <input class="form-input filter-input" type="search" name="q" value="<?= e($search) ?>"
                   placeholder="Search Permanent No., Historical Temp No., or Bundle Ref...">
            <select class="form-select" name="case_status" style="max-width: 190px;">
                <option value="">All Case Statuses</option>
                <option value="ACTIVE_PENDING" <?= $caseStatus === 'ACTIVE_PENDING' ? 'selected' : '' ?>>Active / Pending</option>
                <option value="DISPOSED" <?= $caseStatus === 'DISPOSED' ? 'selected' : '' ?>>Disposed (Pending Storage)</option>
            </select>
            <select class="form-select" name="movement_filter" style="max-width: 210px;">
                <option value="">All Custody &amp; Movement States</option>
                <option value="IN_MY_CUSTODY" <?= $mvFilter === 'IN_MY_CUSTODY' ? 'selected' : '' ?>>In My Custody</option>
                <option value="TEMPORARILY_ISSUED" <?= $mvFilter === 'TEMPORARILY_ISSUED' ? 'selected' : '' ?>>Temporarily Issued</option>
                <option value="IN_TRANSIT" <?= $mvFilter === 'IN_TRANSIT' ? 'selected' : '' ?>>In Transit</option>
                <option value="DISPATCHED_EXTERNAL" <?= $mvFilter === 'DISPATCHED_EXTERNAL' ? 'selected' : '' ?>>Dispatched External (Other)</option>
            </select>
            <button type="submit" class="btn btn-primary btn-sm">Filter</button>
            <?php if ($search !== '' || $caseStatus !== '' || $mvFilter !== ''): ?>
                <a class="btn btn-secondary btn-sm" href="/bench/cases.php">Reset</a>
            <?php endif; ?>
        </form>

        <?php if (count($listing['rows']) === 0): ?>
            <div class="empty-state">
                <p class="empty-state-title">No assigned Bench Clerk cases match the current criteria</p>
                <p>Verified cases appear here once received via QR scan from Scrutiny (Sheristadar) Section.</p>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Permanent Case No.</th>
                            <th>Case Type</th>
                            <th>Bundle Reference</th>
                            <th>Documents</th>
                            <th>Current Location</th>
                            <th>Hearing / Next Date</th>
                            <th>Movement Status</th>
                            <th>Case Status</th>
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
                                <td><?= e($row['case_type_label']) ?></td>
                                <td class="mono"><?= e($row['bundle_reference_number']) ?></td>
                                <td><?= e($row['document_count']) ?></td>
                                <td>
                                    <?= e($row['current_location_label']) ?>
                                    <?php if (!empty($row['open_temp_status_label'])): ?>
                                        <div class="form-help">Temp Issue: <?= e($row['open_temp_status_label']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if (!empty($row['latest_hearing_outcome_name'])): ?>
                                        <div><strong><?= e($row['latest_hearing_outcome_name']) ?></strong></div>
                                        <div class="form-help mono"><?= e($row['latest_hearing_date'] ?? '') ?></div>
                                    <?php else: ?>
                                        <span class="form-help">No hearings yet</span>
                                    <?php endif; ?>
                                    <?php if (!empty($row['next_hearing_date'])): ?>
                                        <div class="form-help">Next: <span class="mono"><?= e($row['next_hearing_date']) ?></span></div>
                                    <?php elseif (!empty($row['next_hearing_date_pending']) && $row['next_hearing_date_pending'] !== 'f'): ?>
                                        <div class="form-help">Next: Pending Fixation</div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php
                                    $mvCls = match ((string) $row['current_movement_status']) {
                                        'IN_TRANSIT', 'DISPATCHED_EXTERNAL' => 'badge-gold',
                                        default => !empty($row['in_my_custody']) ? 'badge-active' : 'badge-navy',
                                    };
                                    ?>
                                    <span class="badge <?= e($mvCls) ?>">
                                        <?= e($row['current_movement_status'] === 'IN_TRANSIT' ? 'IN TRANSIT' : $row['current_movement_status']) ?>
                                    </span>
                                </td>
                                <td>
                                    <span class="badge <?= ($row['case_status_code'] ?? '') === 'DISPOSED' ? 'badge-gold' : 'badge-navy' ?>">
                                        <?= e($row['case_status_name']) ?>
                                    </span>
                                    <?php if (!empty($row['is_pending_storage']) && $row['is_pending_storage'] !== 'f'): ?>
                                        <div class="form-help">Pending Storage</div>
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
                        <?php $href = '/bench/cases.php?q=' . urlencode($search) . '&case_status=' . urlencode($caseStatus) . '&movement_filter=' . urlencode($mvFilter) . '&page=' . $p; ?>
                        <a class="page-link <?= $p === $listing['page'] ? 'is-active' : '' ?>" href="<?= e($href) ?>"><?= e($p) ?></a>
                    <?php endfor; ?>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</section>
<?php
WorkspaceLayout::end();

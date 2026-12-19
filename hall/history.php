<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/includes/auth/SessionManager.php';
require_once dirname(__DIR__) . '/includes/validation/Validator.php';
require_once dirname(__DIR__) . '/includes/services/AuditService.php';
require_once dirname(__DIR__) . '/includes/auth/AuthService.php';
require_once dirname(__DIR__) . '/includes/middleware/AccessControl.php';
require_once dirname(__DIR__) . '/includes/services/CustodyService.php';
require_once dirname(__DIR__) . '/includes/services/CourtHallService.php';
require_once dirname(__DIR__) . '/includes/workspace/WorkspaceNav.php';
require_once dirname(__DIR__) . '/includes/layout/WorkspaceLayout.php';

jt_send_security_headers();
$pdo = jt_db();
$authUser = AccessControl::requireAuth($pdo);

try {
    $viewer = CourtHallService::assertHearingViewer($pdo, $authUser, jt_client_ip());
} catch (RuntimeException $e) {
    AccessControl::renderForbiddenPage($authUser);
}

$search = Validator::cleanString((string) ($_GET['q'] ?? ''), 100);
$outcomeCode = strtoupper(Validator::cleanString((string) ($_GET['outcome_code'] ?? ''), 40));
$fromDate = trim((string) ($_GET['from_date'] ?? ''));
$toDate = trim((string) ($_GET['to_date'] ?? ''));
$page = Validator::validateOptionalPositiveInt($_GET['page'] ?? null, 'Page') ?? 1;

$outcomes = CourtHallService::listHearingOutcomes($pdo);
$errorMsg = null;

try {
    $listing = CourtHallService::listHearingHistoryPaginated($pdo, $authUser, [
        'search'       => $search,
        'outcome_code' => $outcomeCode,
        'from_date'    => $fromDate,
        'to_date'      => $toDate,
    ], $page, 15);
} catch (InvalidArgumentException $e) {
    $errorMsg = $e->getMessage();
    $listing = CourtHallService::listHearingHistoryPaginated($pdo, $authUser, [], 1, 15);
    $fromDate = '';
    $toDate = '';
}

$dashHref = WorkspaceContext::dashboardUrlForUser($authUser);

WorkspaceLayout::begin('Hearing History — Court Hall', 'hall_history', $authUser, WorkspaceNav::navForUser($authUser), [
    ['label' => 'Hearing History', 'href' => null],
]);
?>
<div class="page-header">
    <div>
        <h1 class="page-title">Hearing Proceedings History</h1>
        <p class="page-subtitle">
            Immutable audit-linked register of judicial hearings, adjournments, administrative returns, and final disposal confirmations within your scope.
        </p>
    </div>
    <div class="table-actions">
        <a class="btn btn-secondary btn-sm" href="/hall/hearings.php">Today's Hearings</a>
        <a class="btn btn-secondary btn-sm" href="<?= e($dashHref) ?>">&larr; Dashboard</a>
    </div>
</div>

<?php if ($errorMsg !== null): ?>
    <div class="alert alert-error" role="alert"><?= e($errorMsg) ?></div>
<?php endif; ?>

<section class="panel" aria-labelledby="hall-hist-title">
    <div class="panel-header">
        <h2 class="panel-title" id="hall-hist-title">Recorded Proceedings (<?= e($listing['total']) ?>)</h2>
        <span class="badge badge-navy">IMMUTABLE LEDGER</span>
    </div>
    <div class="panel-body">
        <form method="get" action="/hall/history.php" class="filter-bar">
            <input class="form-input filter-input" type="search" name="q" value="<?= e($search) ?>"
                   placeholder="Search Case No., Bundle Ref, or Order Reference...">
            <select class="form-select" name="outcome_code" style="max-width:220px;">
                <option value="">All Outcomes</option>
                <?php foreach ($outcomes as $o): ?>
                    <option value="<?= e($o['outcome_code']) ?>" <?= $outcomeCode === $o['outcome_code'] ? 'selected' : '' ?>>
                        <?= e($o['outcome_name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <input class="form-input" type="date" name="from_date" value="<?= e($fromDate) ?>" title="From Date" style="max-width:155px;">
            <input class="form-input" type="date" name="to_date" value="<?= e($toDate) ?>" title="To Date" style="max-width:155px;">
            <button type="submit" class="btn btn-primary btn-sm">Filter</button>
            <?php if ($search !== '' || $outcomeCode !== '' || $fromDate !== '' || $toDate !== ''): ?>
                <a class="btn btn-secondary btn-sm" href="/hall/history.php">Reset</a>
            <?php endif; ?>
        </form>

        <?php if (count($listing['rows']) === 0): ?>
            <div class="empty-state">
                <p class="empty-state-title">No recorded hearing proceedings match the current criteria</p>
                <p>Proceedings appear here after a Court Hall staff member saves a hearing outcome.</p>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Hearing Date</th>
                            <th>Case &amp; Bundle</th>
                            <th>Outcome</th>
                            <th>Next Hearing Date</th>
                            <th>Order Ref &amp; Remarks</th>
                            <th>Court Hall</th>
                            <th>Recorded By &amp; Time (IST)</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($listing['rows'] as $row): ?>
                            <tr>
                                <td class="mono">
                                    <strong><?= e($row['actual_hearing_date']) ?></strong>
                                    <div class="form-help">Seq #<?= e($row['hearing_sequence']) ?></div>
                                </td>
                                <td>
                                    <strong class="mono"><?= e($row['permanent_case_number']) ?></strong>
                                    <div class="form-help mono"><?= e($row['bundle_reference_number']) ?></div>
                                </td>
                                <td>
                                    <?php
                                    $cls = !empty($row['is_disposal_confirmed']) && $row['is_disposal_confirmed'] !== 'f'
                                        ? 'badge-gold'
                                        : (!empty($row['is_administrative_only']) && $row['is_administrative_only'] !== 'f' ? 'badge-navy' : 'badge-active');
                                    ?>
                                    <span class="badge <?= e($cls) ?>"><?= e($row['outcome_name']) ?></span>
                                    <?php if (!empty($row['is_disposal_confirmed']) && $row['is_disposal_confirmed'] !== 'f'): ?>
                                        <div class="form-help">Confirmed: <?= e($row['confirmed_disposal_date'] ?? '') ?></div>
                                    <?php endif; ?>
                                </td>
                                <td class="mono">
                                    <?php if (!empty($row['next_hearing_date'])): ?>
                                        <?= e($row['next_hearing_date']) ?>
                                    <?php elseif (!empty($row['next_date_pending']) && $row['next_date_pending'] !== 'f'): ?>
                                        Pending Fixation
                                    <?php else: ?>
                                        &mdash;
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if (!empty($row['order_reference'])): ?>
                                        <div class="mono"><strong><?= e($row['order_reference']) ?></strong></div>
                                    <?php endif; ?>
                                    <div class="form-help"><?= e($row['remarks'] ?? '—') ?></div>
                                </td>
                                <td><?= e($row['court_hall_label']) ?></td>
                                <td>
                                    <?= e($row['recorded_by_name']) ?> (<span class="mono"><?= e($row['recorded_by_username']) ?></span>)
                                    <div class="form-help mono"><?= e(CustodyService::formatKolkata((string) $row['recorded_at'])) ?></div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <?php if ($listing['total_pages'] > 1): ?>
                <div class="pagination">
                    <?php for ($p = 1; $p <= $listing['total_pages']; $p++): ?>
                        <?php $href = '/hall/history.php?q=' . urlencode($search) . '&outcome_code=' . urlencode($outcomeCode) . '&from_date=' . urlencode($fromDate) . '&to_date=' . urlencode($toDate) . '&page=' . $p; ?>
                        <a class="page-link <?= $p === $listing['page'] ? 'is-active' : '' ?>" href="<?= e($href) ?>"><?= e($p) ?></a>
                    <?php endfor; ?>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</section>
<?php
WorkspaceLayout::end();

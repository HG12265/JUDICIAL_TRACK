<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/includes/auth/SessionManager.php';
require_once dirname(__DIR__) . '/includes/validation/Validator.php';
require_once dirname(__DIR__) . '/includes/services/AuditService.php';
require_once dirname(__DIR__) . '/includes/auth/AuthService.php';
require_once dirname(__DIR__) . '/includes/middleware/AccessControl.php';
require_once dirname(__DIR__) . '/includes/services/CaseRegistrationService.php';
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

$todayIst = CaseRegistrationService::todayKolkata();
$targetDate = trim((string) ($_GET['target_date'] ?? $todayIst));
$dateMode = strtoupper(Validator::cleanString((string) ($_GET['date_mode'] ?? 'SELECTED_DATE'), 30));
$custodyFilter = strtoupper(Validator::cleanString((string) ($_GET['custody_filter'] ?? ''), 30));
$search = Validator::cleanString((string) ($_GET['q'] ?? ''), 100);
$page = Validator::validateOptionalPositiveInt($_GET['page'] ?? null, 'Page') ?? 1;

$errorMsg = null;
try {
    $listing = CourtHallService::listScheduledAndTodayHearingsPaginated($pdo, $authUser, [
        'target_date'    => $targetDate,
        'date_mode'      => $dateMode,
        'custody_filter' => $custodyFilter,
        'search'         => $search,
    ], $page, 15);
} catch (InvalidArgumentException $e) {
    $errorMsg = $e->getMessage();
    $listing = CourtHallService::listScheduledAndTodayHearingsPaginated($pdo, $authUser, [
        'target_date' => $todayIst,
    ], 1, 15);
    $targetDate = $todayIst;
}

$isHallActor = str_starts_with($viewer['mode'], 'COURT_HALL_');
$canRecord = $isHallActor && AccessControl::hasPermission($authUser, 'HEARING_RECORD');
$dashHref = WorkspaceContext::dashboardUrlForUser($authUser);

WorkspaceLayout::begin("Today's & Scheduled Hearings", 'hall_hearings', $authUser, WorkspaceNav::navForUser($authUser), [
    ['label' => "Today's Hearings", 'href' => null],
]);
?>
<div class="page-header">
    <div>
        <h1 class="page-title">Today's &amp; Scheduled Hearings</h1>
        <p class="page-subtitle">
            Distinguishes scheduled next hearing dates from confirmed proceeding entries and physical bundle custody.
        </p>
    </div>
    <div class="table-actions">
        <?php if ($isHallActor): ?>
            <a class="btn btn-primary btn-sm" href="/hall/custody.php">Cases in Custody</a>
        <?php endif; ?>
        <a class="btn btn-secondary btn-sm" href="/hall/history.php">Hearing History</a>
        <a class="btn btn-secondary btn-sm" href="<?= e($dashHref) ?>">&larr; Dashboard</a>
    </div>
</div>

<?php if ($errorMsg !== null): ?>
    <div class="alert alert-error" role="alert"><?= e($errorMsg) ?></div>
<?php endif; ?>

<section class="panel" aria-labelledby="hall-sched-title">
    <div class="panel-header">
        <h2 class="panel-title" id="hall-sched-title">
            <?= $dateMode === 'UPCOMING' ? 'Upcoming Scheduled Hearings' : ('Hearings for ' . e($listing['target_date'])) ?> (<?= e($listing['total']) ?>)
        </h2>
        <span class="badge badge-gold">SCHEDULE VS RECORDED STATUS</span>
    </div>
    <div class="panel-body">
        <form method="get" action="/hall/hearings.php" class="filter-bar">
            <input class="form-input filter-input" type="search" name="q" value="<?= e($search) ?>"
                   placeholder="Search Permanent No., Temp No., or Bundle Ref...">
            <input class="form-input" type="date" name="target_date" value="<?= e($targetDate) ?>" style="max-width:170px;">
            <select class="form-select" name="date_mode" style="max-width:190px;">
                <option value="SELECTED_DATE" <?= $dateMode !== 'UPCOMING' ? 'selected' : '' ?>>Selected Date</option>
                <option value="UPCOMING" <?= $dateMode === 'UPCOMING' ? 'selected' : '' ?>>Upcoming &amp; Pending</option>
            </select>
            <select class="form-select" name="custody_filter" style="max-width:190px;">
                <option value="">All Custody Locations</option>
                <option value="IN_HALL" <?= $custodyFilter === 'IN_HALL' ? 'selected' : '' ?>>In Court Hall Custody</option>
                <option value="IN_BENCH" <?= $custodyFilter === 'IN_BENCH' ? 'selected' : '' ?>>With Bench Clerk</option>
                <option value="RETURNED" <?= $custodyFilter === 'RETURNED' ? 'selected' : '' ?>>Returned to Bench Clerk</option>
            </select>
            <button type="submit" class="btn btn-primary btn-sm">Filter</button>
            <a class="btn btn-secondary btn-sm" href="/hall/hearings.php">Reset</a>
        </form>

        <?php if (count($listing['rows']) === 0): ?>
            <div class="empty-state">
                <p class="empty-state-title">No scheduled or recorded hearings match this date/filter</p>
                <p>Switch to <strong>Upcoming &amp; Pending</strong> or clear date filters to view all scheduled adjournments.</p>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Permanent Case No.</th>
                            <th>Bundle Reference</th>
                            <th>Scheduled Next Date</th>
                            <th>Recorded on <?= e($listing['target_date']) ?></th>
                            <th>Latest Outcome</th>
                            <th>Current Bundle Location</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($listing['rows'] as $row): ?>
                            <tr>
                                <td>
                                    <strong class="mono"><?= e($row['permanent_case_number']) ?></strong>
                                    <div class="form-help">Bench: <?= e($row['bench_label']) ?></div>
                                </td>
                                <td class="mono"><?= e($row['bundle_reference_number']) ?></td>
                                <td class="mono">
                                    <?php if (!empty($row['next_hearing_date'])): ?>
                                        <strong><?= e($row['next_hearing_date']) ?></strong>
                                    <?php elseif (!empty($row['next_hearing_date_pending']) && $row['next_hearing_date_pending'] !== 'f'): ?>
                                        Pending Fixation
                                    <?php else: ?>
                                        &mdash;
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ((int) $row['recorded_on_date_cnt'] > 0): ?>
                                        <span class="badge badge-active">Recorded (<?= e($row['recorded_on_date_cnt']) ?>)</span>
                                    <?php else: ?>
                                        <span class="badge badge-navy">Not Recorded</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if (!empty($row['latest_outcome_name'])): ?>
                                        <?= e($row['latest_outcome_name']) ?>
                                        <div class="form-help mono"><?= e($row['latest_hearing_date'] ?? '') ?></div>
                                    <?php else: ?>
                                        &mdash;
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?= e($row['current_location_label']) ?>
                                    <div class="form-help"><?= e($row['current_movement_status']) ?></div>
                                </td>
                                <td class="table-actions">
                                    <?php if ($canRecord && ($row['cust_section_type_code'] ?? '') === 'COURT_HALL' && ($row['open_temp_status'] ?? '') === 'RECEIVED_AT_DESTINATION'): ?>
                                        <a class="btn btn-primary btn-sm" href="/hall/record.php?bundle_id=<?= e($row['bundle_id']) ?>">Record Outcome</a>
                                    <?php elseif (!$isHallActor): ?>
                                        <a class="btn btn-secondary btn-sm" href="/bench/view.php?id=<?= e($row['case_id']) ?>">Case Details</a>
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
                        <?php $href = '/hall/hearings.php?q=' . urlencode($search) . '&target_date=' . urlencode($targetDate) . '&date_mode=' . urlencode($dateMode) . '&custody_filter=' . urlencode($custodyFilter) . '&page=' . $p; ?>
                        <a class="page-link <?= $p === $listing['page'] ? 'is-active' : '' ?>" href="<?= e($href) ?>"><?= e($p) ?></a>
                    <?php endfor; ?>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</section>
<?php
WorkspaceLayout::end();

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
    $actor = CourtHallService::assertCourtHallActor($pdo, $authUser, null, jt_client_ip());
} catch (RuntimeException $e) {
    AccessControl::renderForbiddenPage($authUser);
}

$search = Validator::cleanString((string) ($_GET['q'] ?? ''), 100);
$page = Validator::validateOptionalPositiveInt($_GET['page'] ?? null, 'Page') ?? 1;

$listing = CourtHallService::listCasesInCustodyPaginated($pdo, $authUser, $search, $page, 15);
$canRecord = AccessControl::hasPermission($authUser, 'HEARING_RECORD');
$canDispatch = AccessControl::hasPermission($authUser, 'MOVEMENT_DISPATCH');
$canReceive = AccessControl::hasPermission($authUser, 'MOVEMENT_RECEIVE');
$dashHref = WorkspaceContext::dashboardUrlForUser($authUser);

WorkspaceLayout::begin('Cases in Court Hall Custody', 'hall_custody', $authUser, WorkspaceNav::navForUser($authUser), [
    ['label' => 'Cases in Custody', 'href' => null],
]);
?>
<div class="page-header">
    <div>
        <h1 class="page-title">Cases Currently in Court Hall Custody</h1>
        <p class="page-subtitle">
            Verified physical case bundles currently held in <strong><?= e($actor['scope_label']) ?></strong> for sitting / proceedings and return to the concerned Bench Clerk.
        </p>
    </div>
    <div class="table-actions">
        <?php if ($canReceive): ?>
            <a class="btn btn-gold btn-sm" href="/movement/receive.php">Receive File</a>
        <?php endif; ?>
        <?php if ($canDispatch): ?>
            <a class="btn btn-primary btn-sm" href="/movement/dispatch.php">Dispatch Return (QR Scan)</a>
        <?php endif; ?>
        <a class="btn btn-secondary btn-sm" href="/hall/hearings.php">Today's Hearings</a>
        <a class="btn btn-secondary btn-sm" href="<?= e($dashHref) ?>">&larr; Dashboard</a>
    </div>
</div>

<section class="panel" aria-labelledby="hall-custody-title">
    <div class="panel-header">
        <h2 class="panel-title" id="hall-custody-title">Physical Bundles in Court Hall Custody (<?= e($listing['total']) ?>)</h2>
        <span class="badge badge-active">VERIFIED CUSTODY</span>
    </div>
    <div class="panel-body">
        <form method="get" action="/hall/custody.php" class="filter-bar">
            <input class="form-input filter-input" type="search" name="q" value="<?= e($search) ?>"
                   placeholder="Search Permanent Case No., Historical Temp No., or Bundle Ref...">
            <button type="submit" class="btn btn-primary btn-sm">Filter</button>
            <?php if ($search !== ''): ?>
                <a class="btn btn-secondary btn-sm" href="/hall/custody.php">Reset</a>
            <?php endif; ?>
        </form>

        <?php if (count($listing['rows']) === 0): ?>
            <div class="empty-state">
                <p class="empty-state-title">No physical bundles are currently in Court Hall custody</p>
                <p>Use <strong>Receive File</strong> to acknowledge incoming case bundles dispatched by Bench Clerk Section.</p>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Permanent Case No.</th>
                            <th>Case Type</th>
                            <th>Bundle Reference</th>
                            <th>Concerned Bench Clerk</th>
                            <th>Received in Hall (IST)</th>
                            <th>Latest / Next Date</th>
                            <th>Proceeding &amp; Return Status</th>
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
                                <td><?= e($row['bench_label']) ?></td>
                                <td class="mono">
                                    <?= e(CustodyService::formatKolkata($row['destination_received_at'] ?? $row['last_verified_at'] ?? null)) ?>
                                </td>
                                <td>
                                    <?php if (!empty($row['latest_outcome_name'])): ?>
                                        <div><strong><?= e($row['latest_outcome_name']) ?></strong></div>
                                        <div class="form-help mono"><?= e($row['latest_hearing_date'] ?? '') ?></div>
                                    <?php else: ?>
                                        <span class="form-help">No prior hearings</span>
                                    <?php endif; ?>
                                    <?php if (!empty($row['next_hearing_date'])): ?>
                                        <div class="form-help">Next: <span class="mono"><?= e($row['next_hearing_date']) ?></span></div>
                                    <?php elseif (!empty($row['next_hearing_date_pending']) && $row['next_hearing_date_pending'] !== 'f'): ?>
                                        <div class="form-help">Next: Pending Fixation</div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php
                                    $statusCls = !empty($row['visit_outcome_code']) ? 'badge-active' : 'badge-gold';
                                    ?>
                                    <span class="badge <?= e($statusCls) ?>"><?= e($row['hearing_or_return_label']) ?></span>
                                    <?php if (!empty($row['is_pending_storage']) && $row['is_pending_storage'] !== 'f'): ?>
                                        <div class="form-help"><span class="badge badge-navy">Disposed &mdash; Pending Storage</span></div>
                                    <?php endif; ?>
                                </td>
                                <td class="table-actions">
                                    <?php if ($canRecord && !empty($row['can_record_hearing'])): ?>
                                        <a class="btn btn-primary btn-sm" href="/hall/record.php?bundle_id=<?= e($row['bundle_id']) ?>">
                                            <?= !empty($row['visit_outcome_code']) ? 'Add / Amend Outcome' : 'Record Outcome' ?>
                                        </a>
                                    <?php endif; ?>
                                    <?php if ($canDispatch): ?>
                                        <a class="btn btn-secondary btn-sm" href="/movement/dispatch.php">Dispatch Return</a>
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
                           href="/hall/custody.php?q=<?= e(urlencode($search)) ?>&page=<?= e($p) ?>"><?= e($p) ?></a>
                    <?php endfor; ?>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</section>
<?php
WorkspaceLayout::end();

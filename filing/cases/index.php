<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once dirname(__DIR__, 2) . '/includes/auth/SessionManager.php';
require_once dirname(__DIR__, 2) . '/includes/validation/Validator.php';
require_once dirname(__DIR__, 2) . '/includes/services/AuditService.php';
require_once dirname(__DIR__, 2) . '/includes/auth/AuthService.php';
require_once dirname(__DIR__, 2) . '/includes/middleware/AccessControl.php';
require_once dirname(__DIR__, 2) . '/includes/services/DocumentIndexService.php';
require_once dirname(__DIR__, 2) . '/includes/services/CaseRegistrationService.php';
require_once dirname(__DIR__, 2) . '/includes/workspace/WorkspaceNav.php';
require_once dirname(__DIR__, 2) . '/includes/layout/WorkspaceLayout.php';

jt_send_security_headers();
$pdo = jt_db();
$authUser = AccessControl::requireActiveWorkspace($pdo, 'COMMON_FILING_STAFF', 'COMMON_FILING');

$active = $authUser['active_assignment'];
$cfSectionId = (int) $active['section_id'];
$canQrPrint = AccessControl::hasPermission($authUser, 'QR_ISSUE_AND_PRINT');

$filters = [
    'search'    => Validator::cleanString($_GET['search'] ?? '', 100),
    'court_id'  => Validator::validateOptionalPositiveInt($_GET['court_id'] ?? null, 'Court'),
    'status'    => Validator::cleanString($_GET['status'] ?? '', 40),
    'date_from' => Validator::cleanString($_GET['date_from'] ?? '', 10),
    'date_to'   => Validator::cleanString($_GET['date_to'] ?? '', 10),
];
$page = isset($_GET['page']) ? max(1, (int) $_GET['page']) : 1;

$result = CaseRegistrationService::listRegisteredCases($pdo, $cfSectionId, $filters, $page, 15);
$courts = CaseRegistrationService::listActiveCourtsWithSealing($pdo);
$statuses = $pdo->query('SELECT status_code, status_name FROM case_statuses ORDER BY display_order ASC')->fetchAll();

$buildPageUrl = static function (int $targetPage) use ($filters): string {
    return '/filing/cases/index.php?' . http_build_query([
        'search'    => $filters['search'],
        'court_id'  => $filters['court_id'] ?? '',
        'status'    => $filters['status'],
        'date_from' => $filters['date_from'],
        'date_to'   => $filters['date_to'],
        'page'      => $targetPage,
    ]);
};

WorkspaceLayout::begin('Registered Cases', 'cases', $authUser, WorkspaceNav::filingNav($authUser), [
    ['label' => 'Registered Cases', 'href' => null],
]);
?>
<div class="page-header">
    <div>
        <h1 class="page-title">Common Filing Registered Cases</h1>
        <p class="page-subtitle">Search registered Common Filing cases, inspect full case details, or open printable Bundle &amp; Document QR sheets in one click.</p>
    </div>
    <a class="btn btn-primary btn-sm" href="/filing/cases/create.php">+ Register New Case</a>
</div>

<section class="panel" aria-labelledby="cases-list-title">
    <div class="panel-header">
        <h2 class="panel-title" id="cases-list-title">Registered Case Records (<?= e($result['total']) ?>)</h2>
    </div>
    <div class="panel-body">
        <form method="get" action="/filing/cases/index.php" class="filter-bar">
            <div class="form-field">
                <label class="form-label" for="search">Search</label>
                <input class="form-input" type="text" id="search" name="search" value="<?= e($filters['search']) ?>"
                       placeholder="Temp case no., title, party, or bundle ref...">
            </div>

            <div class="form-field">
                <label class="form-label" for="court_id">Destination Court</label>
                <select class="form-select" id="court_id" name="court_id">
                    <option value="">All Destination Courts</option>
                    <?php foreach ($courts as $c): ?>
                        <option value="<?= e($c['court_id']) ?>" <?= ($filters['court_id'] ?? 0) === (int) $c['court_id'] ? 'selected' : '' ?>>
                            <?= e($c['court_name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-field">
                <label class="form-label" for="status">Case Status</label>
                <select class="form-select" id="status" name="status">
                    <option value="">All Statuses</option>
                    <?php foreach ($statuses as $st): ?>
                        <option value="<?= e($st['status_code']) ?>" <?= $filters['status'] === $st['status_code'] ? 'selected' : '' ?>>
                            <?= e($st['status_name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-field">
                <label class="form-label" for="date_from">Filing From</label>
                <input class="form-input mono" type="date" id="date_from" name="date_from" value="<?= e($filters['date_from']) ?>">
            </div>

            <div class="form-field">
                <label class="form-label" for="date_to">Filing To</label>
                <input class="form-input mono" type="date" id="date_to" name="date_to" value="<?= e($filters['date_to']) ?>">
            </div>

            <div class="table-actions">
                <button type="submit" class="btn btn-primary">Filter</button>
                <a class="btn btn-secondary" href="/filing/cases/index.php">Reset</a>
            </div>
        </form>

        <?php if (count($result['rows']) === 0): ?>
            <div class="empty-state">
                <p class="empty-state-title">No matching registered cases found</p>
                <p>Adjust search filters or register a new case.</p>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Temp Case Number</th>
                            <th>Case Type</th>
                            <th>Filing Date</th>
                            <th>Intended Destination</th>
                            <th>Bundle Reference</th>
                            <th>Documents</th>
                            <th>Registration Status</th>
                            <th>Registered By</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($result['rows'] as $row): ?>
                            <tr>
                                <td class="mono">
                                    <strong><?= e($row['temporary_case_number']) ?></strong>
                                    <div class="form-help"><?= e($row['case_title']) ?></div>
                                </td>
                                <td><?= e(CaseRegistrationService::SUPPORTED_CASE_TYPES[$row['case_type']] ?? $row['case_type']) ?></td>
                                <td class="mono"><?= e($row['filing_date']) ?></td>
                                <td>
                                    <?= e($row['destination_court_name']) ?>
                                    <?php if (!empty($row['destination_sealing_name'])): ?>
                                        <div class="form-help">&rarr; <?= e($row['destination_sealing_name']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td class="mono"><?= e($row['bundle_reference_number']) ?></td>
                                <td><?= e($row['document_count']) ?></td>
                                <td>
                                    <span class="badge badge-gold"><?= e($row['current_movement_status']) ?></span>
                                    <div class="form-help"><?= e($row['status_name']) ?></div>
                                </td>
                                <td>
                                    <?= e($row['registered_by_name']) ?>
                                    <div class="form-help mono"><?= e($row['registered_by_username']) ?></div>
                                </td>
                                <td>
                                    <div class="table-actions">
                                        <a class="btn btn-secondary btn-sm" href="/filing/cases/view.php?id=<?= e($row['case_id']) ?>">Details</a>
                                        <?php if ($canQrPrint): ?>
                                            <?php
                                            $bundleHasQr = !empty($row['bundle_has_qr']) && $row['bundle_has_qr'] !== 'f';
                                            $needsPrep = !$bundleHasQr || ((int) ($row['missing_doc_qr_count'] ?? 0) > 0);
                                            ?>
                                            <form method="post" action="/filing/qr/print.php" class="inline-form">
                                                <?= SessionManager::csrfField() ?>
                                                <input type="hidden" name="case_id" value="<?= e($row['case_id']) ?>">
                                                <input type="hidden" name="mode" value="all_case">
                                                <?php if ($needsPrep): ?>
                                                    <input type="hidden" name="prepare_missing" value="1">
                                                <?php endif; ?>
                                                <button type="submit" class="btn btn-gold btn-sm">QR Print</button>
                                            </form>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <div class="pagination">
                <span>Page <?= e($result['page']) ?> of <?= e($result['total_pages']) ?></span>
                <div class="pagination-links">
                    <?php if ($result['page'] > 1): ?>
                        <a class="btn btn-secondary btn-sm" href="<?= e($buildPageUrl($result['page'] - 1)) ?>">&larr; Previous</a>
                    <?php endif; ?>
                    <?php if ($result['page'] < $result['total_pages']): ?>
                        <a class="btn btn-secondary btn-sm" href="<?= e($buildPageUrl($result['page'] + 1)) ?>">Next &rarr;</a>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>
    </div>
</section>
<?php
WorkspaceLayout::end();

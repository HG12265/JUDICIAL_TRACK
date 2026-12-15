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
require_once dirname(__DIR__, 2) . '/includes/services/QrCodeService.php';
require_once dirname(__DIR__, 2) . '/includes/workspace/WorkspaceNav.php';
require_once dirname(__DIR__, 2) . '/includes/layout/WorkspaceLayout.php';

jt_send_security_headers();
$pdo = jt_db();
$authUser = AccessControl::requireActiveWorkspace($pdo, 'COMMON_FILING_STAFF', 'COMMON_FILING');
AccessControl::requirePermission($pdo, $authUser, 'QR_ISSUE_AND_PRINT');

$active = $authUser['active_assignment'];
$cfSectionId = (int) $active['section_id'];

$caseId = Validator::validateOptionalPositiveInt($_GET['case_id'] ?? null, 'Case ID');
$search = Validator::cleanString($_GET['search'] ?? '', 100);
$page = isset($_GET['page']) ? max(1, (int) $_GET['page']) : 1;

$result = QrCodeService::listPrintHistory($pdo, $cfSectionId, $caseId, $search, $page, 25);

$buildPageUrl = static function (int $targetPage) use ($caseId, $search): string {
    return '/filing/qr/history.php?' . http_build_query([
        'case_id' => $caseId ?? '',
        'search'  => $search,
        'page'    => $targetPage,
    ]);
};

WorkspaceLayout::begin('QR Print & Label History', 'qr_history', $authUser, WorkspaceNav::filingNav($authUser), [
    ['label' => 'QR Code Management', 'href' => '/filing/qr/index.php'],
    ['label' => 'Print & Label History', 'href' => null],
]);
?>
<div class="page-header">
    <div>
        <h1 class="page-title">QR Print, Reprint &amp; Affixation History</h1>
        <p class="page-subtitle">Immutable log of Common Filing print requests, reprint justifications, and confirmed physical label placements.</p>
    </div>
    <a class="btn btn-secondary btn-sm" href="/filing/qr/index.php">&larr; Back to QR Code Management</a>
</div>

<section class="panel" aria-labelledby="qr-history-title">
    <div class="panel-header">
        <h2 class="panel-title" id="qr-history-title">Recorded Events (<?= e($result['total']) ?>)</h2>
    </div>
    <div class="panel-body">
        <form method="get" action="/filing/qr/history.php" class="filter-bar">
            <?php if ($caseId !== null): ?>
                <input type="hidden" name="case_id" value="<?= e($caseId) ?>">
            <?php endif; ?>
            <div class="form-field">
                <label class="form-label" for="search">Search</label>
                <input class="form-input" type="text" id="search" name="search" value="<?= e($search) ?>"
                       placeholder="Temp case no., bundle ref, document title, or user...">
            </div>
            <div class="table-actions">
                <button type="submit" class="btn btn-primary">Filter</button>
                <a class="btn btn-secondary" href="/filing/qr/history.php">Reset</a>
            </div>
        </form>

        <?php if (count($result['rows']) === 0): ?>
            <div class="empty-state">
                <p class="empty-state-title">No QR print or label events recorded yet</p>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Timestamp (IST)</th>
                            <th>Temp Case No.</th>
                            <th>Item Type &amp; Reference</th>
                            <th>Event Kind</th>
                            <th>Seq #</th>
                            <th>Reason / Notes</th>
                            <th>Acting User</th>
                            <th>Case</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($result['rows'] as $row): ?>
                            <?php
                            $badgeCls = match ($row['event_kind']) {
                                'LABEL_AFFIXED_CONFIRMED' => 'badge-active',
                                'REPRINT_REQUESTED'       => 'badge-warning',
                                default                   => 'badge-navy',
                            };
                            ?>
                            <tr>
                                <td class="mono"><?= e(CaseRegistrationService::formatKolkata((string) $row['printed_at'])) ?></td>
                                <td class="mono"><strong><?= e($row['temporary_case_number']) ?></strong></td>
                                <td>
                                    <span class="mono"><?= e($row['item_reference']) ?></span>
                                    <div class="form-help"><?= e($row['entity_kind'] === 'CASE_BUNDLE' ? 'Case Bundle' : ($row['document_title'] ?? 'Document')) ?></div>
                                </td>
                                <td><span class="badge <?= e($badgeCls) ?>"><?= e($row['event_kind']) ?></span></td>
                                <td class="mono">#<?= e($row['print_sequence']) ?></td>
                                <td><?= e($row['print_reason']) ?></td>
                                <td>
                                    <?= e($row['actor_name']) ?>
                                    <div class="form-help mono"><?= e($row['actor_username']) ?></div>
                                </td>
                                <td><a class="btn btn-secondary btn-sm" href="/filing/cases/view.php?id=<?= e($row['case_id']) ?>">Case Details</a></td>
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

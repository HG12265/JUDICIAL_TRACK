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

$active = $authUser['active_assignment'];
$cfSectionId = (int) $active['section_id'];
$canQr = AccessControl::hasPermission($authUser, 'QR_ISSUE_AND_PRINT');

$filters = [
    'search'           => Validator::cleanString($_GET['search'] ?? '', 100),
    'document_type_id' => Validator::validateOptionalPositiveInt($_GET['document_type_id'] ?? null, 'Document Type'),
    'court_id'         => Validator::validateOptionalPositiveInt($_GET['court_id'] ?? null, 'Court'),
    'date_from'        => Validator::cleanString($_GET['date_from'] ?? '', 10),
    'date_to'          => Validator::cleanString($_GET['date_to'] ?? '', 10),
];
$page = isset($_GET['page']) ? max(1, (int) $_GET['page']) : 1;

$result = DocumentIndexService::listPaginatedDocumentIndexEntries($pdo, $cfSectionId, $filters, $page, 20);
$docTypes = CaseRegistrationService::listActiveDocumentTypes($pdo);
$courts = CaseRegistrationService::listActiveCourtsWithSealing($pdo);

$buildPageUrl = static function (int $targetPage) use ($filters): string {
    return '/filing/documents/index.php?' . http_build_query([
        'search'           => $filters['search'],
        'document_type_id' => $filters['document_type_id'] ?? '',
        'court_id'         => $filters['court_id'] ?? '',
        'date_from'        => $filters['date_from'],
        'date_to'          => $filters['date_to'],
        'page'             => $targetPage,
    ]);
};

WorkspaceLayout::begin('Document Index', 'documents', $authUser, WorkspaceNav::filingNav($authUser), [
    ['label' => 'Document Index', 'href' => null],
]);
?>
<div class="page-header">
    <div>
        <h1 class="page-title">Common Filing Document Index</h1>
        <p class="page-subtitle">Browse current indexed documents across registered physical case bundles and manage individual document QR identities.</p>
    </div>
    <div class="table-actions">
        <?php if ($canQr): ?>
            <a class="btn btn-gold btn-sm" href="/filing/qr/index.php">QR Code Management</a>
        <?php endif; ?>
        <a class="btn btn-primary btn-sm" href="/filing/cases/create.php">+ Register New Case</a>
    </div>
</div>

<section class="panel" aria-labelledby="doc-index-browser-title">
    <div class="panel-header">
        <h2 class="panel-title" id="doc-index-browser-title">Indexed Documents (<?= e($result['total']) ?>)</h2>
    </div>
    <div class="panel-body">
        <form method="get" action="/filing/documents/index.php" class="filter-bar">
            <div class="form-field">
                <label class="form-label" for="search">Search</label>
                <input class="form-input" type="text" id="search" name="search" value="<?= e($filters['search']) ?>"
                       placeholder="Temp case no., bundle ref, or document name...">
            </div>

            <div class="form-field">
                <label class="form-label" for="document_type_id">Document Type</label>
                <select class="form-select" id="document_type_id" name="document_type_id">
                    <option value="">All Document Types</option>
                    <?php foreach ($docTypes as $dt): ?>
                        <option value="<?= e($dt['document_type_id']) ?>" <?= ($filters['document_type_id'] ?? 0) === (int) $dt['document_type_id'] ? 'selected' : '' ?>>
                            <?= e($dt['type_name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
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
                <label class="form-label" for="date_from">From</label>
                <input class="form-input mono" type="date" id="date_from" name="date_from" value="<?= e($filters['date_from']) ?>">
            </div>

            <div class="form-field">
                <label class="form-label" for="date_to">To</label>
                <input class="form-input mono" type="date" id="date_to" name="date_to" value="<?= e($filters['date_to']) ?>">
            </div>

            <div class="table-actions">
                <button type="submit" class="btn btn-primary">Filter</button>
                <a class="btn btn-secondary" href="/filing/documents/index.php">Reset</a>
            </div>
        </form>

        <?php if (count($result['rows']) === 0): ?>
            <div class="empty-state">
                <p class="empty-state-title">No indexed documents found</p>
                <p>Documents registered under Common Filing cases appear here automatically.</p>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Case &amp; Bundle Ref</th>
                            <th>Index Ver.</th>
                            <th>S.No / Order</th>
                            <th>Document Type</th>
                            <th>Document Name</th>
                            <th>Document Ref</th>
                            <th>Pages</th>
                            <th>Registered At (IST)</th>
                            <th>Registered By</th>
                            <th>QR Status</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($result['rows'] as $row): ?>
                            <tr>
                                <td>
                                    <strong class="mono"><?= e($row['temporary_case_number']) ?></strong>
                                    <div class="form-help mono"><?= e($row['bundle_reference_number']) ?> &middot; <?= e($row['court_code']) ?></div>
                                </td>
                                <td><span class="badge badge-navy">v<?= e($row['index_version_number']) ?></span></td>
                                <td class="mono">#<?= e($row['sequence_no']) ?> / Ord <?= e($row['bundle_order_index']) ?></td>
                                <td><?= e($row['type_name']) ?></td>
                                <td><strong><?= e($row['document_title']) ?></strong></td>
                                <td class="mono"><?= e($row['document_reference']) ?></td>
                                <td class="mono"><?= e($row['page_count'] ?? 'N/A') ?></td>
                                <td class="mono"><?= e(CaseRegistrationService::formatKolkata((string) $row['created_at'])) ?></td>
                                <td><?= e($row['registered_by_name']) ?></td>
                                <td>
                                    <span class="badge <?= $row['qr_status'] === 'GENERATED' ? 'badge-active' : 'badge-warning' ?>">
                                        <?= e($row['qr_status']) ?>
                                    </span>
                                    <?php if ($row['qr_status'] === 'GENERATED'): ?>
                                        <div class="form-help">
                                            <?= $row['label_affixed'] ? 'Label Affixed' : 'Label Pending' ?>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div class="table-actions">
                                        <a class="btn btn-secondary btn-sm" href="/filing/cases/view.php?id=<?= e($row['case_id']) ?>">Case</a>
                                        <?php if ($canQr && $row['qr_status'] === 'GENERATED'): ?>
                                            <a class="btn btn-secondary btn-sm" href="/filing/qr/preview.php?type=document&amp;id=<?= e($row['document_id']) ?>">View QR</a>
                                            <form method="post" action="/filing/qr/print.php" class="inline-form">
                                                <?= SessionManager::csrfField() ?>
                                                <input type="hidden" name="case_id" value="<?= e($row['case_id']) ?>">
                                                <input type="hidden" name="mode" value="document">
                                                <input type="hidden" name="document_id" value="<?= e($row['document_id']) ?>">
                                                <button type="submit" class="btn btn-gold btn-sm">Print</button>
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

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

$error = '';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    AccessControl::verifyCsrfOrAbort();
    $action = (string) ($_POST['action'] ?? '');

    try {
        if ($action === 'generate_all') {
            $caseId = Validator::validatePositiveInt($_POST['case_id'] ?? null, 'Case ID');
            $summary = QrCodeService::generateAllPendingForCase($pdo, $authUser, $caseId, jt_client_ip());
            SessionManager::setFlash(
                'success',
                'Batch QR generation completed: Bundle QR ' . $summary['bundle_status']
                . ', Newly Generated Docs: ' . $summary['newly_generated_docs']
                . ', Existing Docs: ' . $summary['existing_docs']
                . ', Pending Docs: ' . $summary['pending_docs'] . '.'
            );
            jt_redirect('/filing/qr/index.php');
        }
    } catch (Throwable $e) {
        $error = $e instanceof InvalidArgumentException || $e instanceof RuntimeException
            ? $e->getMessage()
            : 'Unable to complete QR generation operation.';
    }
}

$search = Validator::cleanString($_GET['search'] ?? '', 100);
$qrFilter = Validator::cleanString($_GET['qr_status'] ?? '', 30);
$page = isset($_GET['page']) ? max(1, (int) $_GET['page']) : 1;

$metrics = QrCodeService::getDashboardQrMetrics($pdo, $cfSectionId);
$result = QrCodeService::listCasesQrStatus($pdo, $cfSectionId, $search, $qrFilter, $page, 15);

$buildPageUrl = static function (int $targetPage) use ($search, $qrFilter): string {
    return '/filing/qr/index.php?' . http_build_query([
        'search'    => $search,
        'qr_status' => $qrFilter,
        'page'      => $targetPage,
    ]);
};

WorkspaceLayout::begin('QR Code Management', 'qr_management', $authUser, WorkspaceNav::filingNav($authUser), [
    ['label' => 'QR Code Management', 'href' => null],
]);
?>
<div class="page-header">
    <div>
        <h1 class="page-title">Bundle &amp; Document QR Code Management</h1>
        <p class="page-subtitle">
            Generate opaque cryptographic QR identities, review label sheets, and confirm physical labelling for registered Common Filing cases.
        </p>
    </div>
    <div class="table-actions">
        <a class="btn btn-secondary btn-sm" href="/filing/qr/history.php">QR Print History</a>
        <a class="btn btn-secondary btn-sm" href="/filing/cases/index.php">Registered Cases</a>
    </div>
</div>

<?php if ($error !== ''): ?>
    <div class="alert alert-error" role="alert"><?= e($error) ?></div>
<?php endif; ?>

<section class="stats-grid" aria-label="QR Preparation Summary">
    <article class="stat-card">
        <div class="stat-label">Cases Awaiting QR</div>
        <div class="stat-value"><?= e($metrics['cases_awaiting_qr']) ?></div>
        <div class="stat-note">Zero QR identities issued yet</div>
    </article>

    <article class="stat-card">
        <div class="stat-label">Incomplete QR Prep</div>
        <div class="stat-value"><?= e($metrics['cases_incomplete_qr']) ?></div>
        <div class="stat-note">Cases missing bundle or document QR</div>
    </article>

    <article class="stat-card">
        <div class="stat-label">Bundles With QR</div>
        <div class="stat-value"><?= e($metrics['bundles_with_qr']) ?></div>
        <div class="stat-note">Active single-bundle QR identities</div>
    </article>

    <article class="stat-card">
        <div class="stat-label">Documents With QR</div>
        <div class="stat-value"><?= e($metrics['docs_with_qr']) ?></div>
        <div class="stat-note">Independent document QR identities</div>
    </article>

    <article class="stat-card">
        <div class="stat-label">Docs Awaiting QR</div>
        <div class="stat-value"><?= e($metrics['docs_awaiting_qr']) ?></div>
        <div class="stat-note">Pending individual QR generation</div>
    </article>
</section>

<section class="panel" aria-labelledby="qr-cases-list-title">
    <div class="panel-header">
        <h2 class="panel-title" id="qr-cases-list-title">Case QR Preparation Queue (<?= e($result['total']) ?>)</h2>
    </div>
    <div class="panel-body">
        <form method="get" action="/filing/qr/index.php" class="filter-bar">
            <div class="form-field">
                <label class="form-label" for="search">Search</label>
                <input class="form-input" type="text" id="search" name="search" value="<?= e($search) ?>"
                       placeholder="Temp case no., title, or bundle ref...">
            </div>

            <div class="form-field">
                <label class="form-label" for="qr_status">QR Preparation Status</label>
                <select class="form-select" id="qr_status" name="qr_status">
                    <option value="">All Cases</option>
                    <option value="pending" <?= $qrFilter === 'pending' ? 'selected' : '' ?>>Pending / Incomplete QR</option>
                    <option value="generated" <?= $qrFilter === 'generated' ? 'selected' : '' ?>>All QRs Generated</option>
                    <option value="affixed" <?= $qrFilter === 'affixed' ? 'selected' : '' ?>>Physically Labelled (Affixed)</option>
                </select>
            </div>

            <div class="table-actions">
                <button type="submit" class="btn btn-primary">Filter</button>
                <a class="btn btn-secondary" href="/filing/qr/index.php">Reset</a>
            </div>
        </form>

        <?php if (count($result['rows']) === 0): ?>
            <div class="empty-state">
                <p class="empty-state-title">No matching registered cases found</p>
                <p>Register a case first or adjust search filters.</p>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Temp Case No.</th>
                            <th>Bundle Reference</th>
                            <th>Destination Court</th>
                            <th>Bundle QR</th>
                            <th>Document QRs</th>
                            <th>Physical Labelling</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($result['rows'] as $row): ?>
                            <?php
                            $bundleReady = !empty($row['bundle_qr_id']);
                            $bundleAffixed = (bool) ($row['bundle_label_affixed'] ?? false);
                            $totalDocs = (int) $row['total_documents'];
                            $docsReady = (int) $row['docs_with_qr'];
                            $docsAffixed = (int) $row['docs_affixed'];
                            $allGen = $bundleReady && $totalDocs > 0 && $docsReady === $totalDocs;
                            $allAffixed = $bundleAffixed && $totalDocs > 0 && $docsAffixed === $totalDocs;
                            ?>
                            <tr>
                                <td class="mono">
                                    <strong><?= e($row['temporary_case_number']) ?></strong>
                                    <div class="form-help"><?= e($row['case_title']) ?></div>
                                </td>
                                <td class="mono"><?= e($row['bundle_reference_number']) ?></td>
                                <td><?= e($row['destination_court_name']) ?></td>
                                <td>
                                    <span class="badge <?= $bundleReady ? 'badge-active' : 'badge-warning' ?>">
                                        <?= $bundleReady ? 'GENERATED' : 'PENDING' ?>
                                    </span>
                                </td>
                                <td class="mono"><?= e($docsReady) ?> / <?= e($totalDocs) ?></td>
                                <td>
                                    <?php if ($allAffixed): ?>
                                        <span class="badge badge-active">Confirmed Affixed</span>
                                    <?php elseif ($allGen): ?>
                                        <span class="badge badge-navy"><?= e(($bundleAffixed ? 1 : 0) + $docsAffixed) ?> / <?= e(1 + $totalDocs) ?> Affixed</span>
                                    <?php else: ?>
                                        <span class="badge badge-inactive">Awaiting QR</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div class="table-actions">
                                        <a class="btn btn-secondary btn-sm" href="/filing/cases/view.php?id=<?= e($row['case_id']) ?>">Manage Case QR</a>
                                        <?php if (!$allGen): ?>
                                            <form method="post" action="/filing/qr/index.php">
                                                <?= SessionManager::csrfField() ?>
                                                <input type="hidden" name="action" value="generate_all">
                                                <input type="hidden" name="case_id" value="<?= e($row['case_id']) ?>">
                                                <button type="submit" class="btn btn-gold btn-sm">Generate All Pending</button>
                                            </form>
                                        <?php else: ?>
                                            <form method="post" action="/filing/qr/print.php">
                                                <?= SessionManager::csrfField() ?>
                                                <input type="hidden" name="case_id" value="<?= e($row['case_id']) ?>">
                                                <input type="hidden" name="mode" value="all_case">
                                                <button type="submit" class="btn btn-primary btn-sm">Print All Labels</button>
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

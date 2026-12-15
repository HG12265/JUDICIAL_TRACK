<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/includes/auth/SessionManager.php';
require_once dirname(__DIR__) . '/includes/validation/Validator.php';
require_once dirname(__DIR__) . '/includes/services/AuditService.php';
require_once dirname(__DIR__) . '/includes/auth/AuthService.php';
require_once dirname(__DIR__) . '/includes/middleware/AccessControl.php';
require_once dirname(__DIR__) . '/includes/services/MovementService.php';
require_once dirname(__DIR__) . '/includes/workspace/WorkspaceNav.php';
require_once dirname(__DIR__) . '/includes/layout/WorkspaceLayout.php';
require_once dirname(__DIR__) . '/includes/layout/AdminLayout.php';

jt_send_security_headers();
$pdo = jt_db();
$authUser = AccessControl::requireAuth($pdo);

try {
    $ctx = CustodyService::assertMonitoringContext($authUser);
} catch (RuntimeException $e) {
    AccessControl::renderForbiddenPage($authUser);
}

$filters = [
    'search'    => Validator::cleanString($_GET['search'] ?? '', 100),
    'item_type' => Validator::cleanString($_GET['item_type'] ?? '', 20),
];
$page = isset($_GET['page']) ? max(1, (int) $_GET['page']) : 1;
$result = MovementService::listMovementsForUser($pdo, $authUser, 'incoming', $filters, $page, 15);

$buildPageUrl = static function (int $targetPage) use ($filters): string {
    return '/movement/incoming.php?' . http_build_query([
        'search'    => $filters['search'],
        'item_type' => $filters['item_type'],
        'page'      => $targetPage,
    ]);
};

if (!empty($authUser['is_super_admin'])) {
    AdminLayout::begin('Incoming Files', 'mv_incoming', $authUser, [
        ['label' => 'Incoming Files', 'href' => null],
    ]);
} else {
    WorkspaceLayout::begin('Incoming Files', 'mv_incoming', $authUser, WorkspaceNav::navForUser($authUser), [
        ['label' => 'Incoming Files', 'href' => null],
    ]);
}
?>
<div class="page-header">
    <div>
        <h1 class="page-title">Incoming Files Pending Receipt Scan</h1>
        <p class="page-subtitle">
            Physical case bundles and documents currently IN TRANSIT to your authorised scope. Receipt must be acknowledged via physical QR scan.
        </p>
    </div>
    <?php if ($ctx['can_receive']): ?>
        <a class="btn btn-primary btn-sm" href="/movement/receive.php">Open Receive QR Scanner &rarr;</a>
    <?php endif; ?>
</div>

<section class="panel" aria-labelledby="incoming-title">
    <div class="panel-header">
        <h2 class="panel-title" id="incoming-title">Pending Incoming Queue (<?= e($result['total']) ?>)</h2>
    </div>
    <div class="panel-body">
        <form method="get" action="/movement/incoming.php" class="filter-bar">
            <div class="form-field">
                <label class="form-label" for="search">Search</label>
                <input class="form-input" type="text" id="search" name="search" value="<?= e($filters['search']) ?>"
                       placeholder="Case no., bundle ref, or document...">
            </div>

            <div class="form-field">
                <label class="form-label" for="item_type">Item Type</label>
                <select class="form-select" id="item_type" name="item_type">
                    <option value="">All Item Types</option>
                    <option value="CASE_BUNDLE" <?= $filters['item_type'] === 'CASE_BUNDLE' ? 'selected' : '' ?>>Case Bundle</option>
                    <option value="DOCUMENT" <?= $filters['item_type'] === 'DOCUMENT' ? 'selected' : '' ?>>Individual Document</option>
                </select>
            </div>

            <div class="table-actions">
                <button type="submit" class="btn btn-primary">Filter</button>
                <a class="btn btn-secondary" href="/movement/incoming.php">Reset</a>
            </div>
        </form>

        <?php if (count($result['rows']) === 0): ?>
            <div class="empty-state">
                <p class="empty-state-title">No incoming files pending acknowledgement</p>
                <p>Dispatches addressed to your scope with IN TRANSIT status appear here until scanned and received.</p>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Case Number</th>
                            <th>Item Type</th>
                            <th>Reference</th>
                            <th>Sent From</th>
                            <th>Dispatched By</th>
                            <th>Dispatch Time (IST)</th>
                            <th>Status</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($result['rows'] as $row): ?>
                            <tr>
                                <td class="mono"><strong><?= e($row['display_case_number']) ?></strong></td>
                                <td>
                                    <span class="badge badge-navy"><?= e($row['entity_kind'] === 'CASE_BUNDLE' ? 'Case Bundle' : 'Individual Document') ?></span>
                                </td>
                                <td class="mono">
                                    <?= e($row['item_reference']) ?>
                                    <?php if (!empty($row['document_title'])): ?>
                                        <div class="form-help"><?= e($row['document_title']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td><?= e($row['source_label']) ?></td>
                                <td>
                                    <?= e($row['dispatching_staff_name']) ?>
                                    <div class="form-help mono"><?= e($row['dispatched_by_username']) ?></div>
                                </td>
                                <td class="mono"><?= e(CustodyService::formatKolkata((string) $row['dispatched_at'])) ?></td>
                                <td><span class="badge badge-gold">IN TRANSIT</span></td>
                                <td>
                                    <a class="btn btn-secondary btn-sm" href="/movement/view.php?id=<?= e($row['movement_id']) ?>">Details</a>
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
if (!empty($authUser['is_super_admin'])) {
    AdminLayout::end();
} else {
    WorkspaceLayout::end();
}

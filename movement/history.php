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
    CustodyService::assertMonitoringContext($authUser);
} catch (RuntimeException $e) {
    AccessControl::renderForbiddenPage($authUser);
}

$filters = [
    'search'    => Validator::cleanString($_GET['search'] ?? '', 100),
    'item_type' => Validator::cleanString($_GET['item_type'] ?? '', 20),
    'status'    => Validator::cleanString($_GET['status'] ?? '', 30),
];
$page = isset($_GET['page']) ? max(1, (int) $_GET['page']) : 1;
$result = MovementService::listMovementsForUser($pdo, $authUser, 'history', $filters, $page, 20);

$buildPageUrl = static function (int $targetPage) use ($filters): string {
    return '/movement/history.php?' . http_build_query([
        'search'    => $filters['search'],
        'item_type' => $filters['item_type'],
        'status'    => $filters['status'],
        'page'      => $targetPage,
    ]);
};

if (!empty($authUser['is_super_admin'])) {
    AdminLayout::begin('Movement History', 'mv_history', $authUser, [
        ['label' => 'Movement History', 'href' => null],
    ]);
} else {
    WorkspaceLayout::begin('Movement History', 'mv_history', $authUser, WorkspaceNav::navForUser($authUser), [
        ['label' => 'Movement History', 'href' => null],
    ]);
}
?>
<div class="page-header">
    <div>
        <h1 class="page-title">Scoped Physical Movement History</h1>
        <p class="page-subtitle">
            Append-only ledger of physical bundle and independent document movements within your authorised judicial scope.
        </p>
    </div>
</div>

<section class="panel" aria-labelledby="history-title">
    <div class="panel-header">
        <h2 class="panel-title" id="history-title">Movement Timeline (<?= e($result['total']) ?>)</h2>
    </div>
    <div class="panel-body">
        <form method="get" action="/movement/history.php" class="filter-bar">
            <div class="form-field">
                <label class="form-label" for="search">Search</label>
                <input class="form-input" type="text" id="search" name="search" value="<?= e($filters['search']) ?>"
                       placeholder="Case no., bundle ref, doc title, or Other...">
            </div>

            <div class="form-field">
                <label class="form-label" for="item_type">Item Type</label>
                <select class="form-select" id="item_type" name="item_type">
                    <option value="">All Item Types</option>
                    <option value="CASE_BUNDLE" <?= $filters['item_type'] === 'CASE_BUNDLE' ? 'selected' : '' ?>>Case Bundle</option>
                    <option value="DOCUMENT" <?= $filters['item_type'] === 'DOCUMENT' ? 'selected' : '' ?>>Individual Document</option>
                </select>
            </div>

            <div class="form-field">
                <label class="form-label" for="status">Status</label>
                <select class="form-select" id="status" name="status">
                    <option value="">All Statuses</option>
                    <option value="IN_TRANSIT" <?= $filters['status'] === 'IN_TRANSIT' ? 'selected' : '' ?>>IN TRANSIT</option>
                    <option value="DISPATCHED_EXTERNAL" <?= $filters['status'] === 'DISPATCHED_EXTERNAL' ? 'selected' : '' ?>>OTHER (Pending)</option>
                    <option value="RECEIVED" <?= $filters['status'] === 'RECEIVED' ? 'selected' : '' ?>>RECEIVED</option>
                </select>
            </div>

            <div class="table-actions">
                <button type="submit" class="btn btn-primary">Filter</button>
                <a class="btn btn-secondary" href="/movement/history.php">Reset</a>
            </div>
        </form>

        <?php if (count($result['rows']) === 0): ?>
            <div class="empty-state">
                <p class="empty-state-title">No movements recorded in this scope</p>
                <p>Dispatch and receipt records for this court, section, or work table will be listed here permanently.</p>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Case &amp; Reference</th>
                            <th>Item Type</th>
                            <th>Route (Source &rarr; Destination)</th>
                            <th>Dispatched</th>
                            <th>Received</th>
                            <th>Status</th>
                            <th>Remarks</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($result['rows'] as $row): ?>
                            <?php
                            $st = (string) $row['movement_status_code'];
                            $badgeCls = $st === 'RECEIVED' ? 'badge-active' : ($st === 'DISPATCHED_EXTERNAL' ? 'badge-warning' : 'badge-gold');
                            ?>
                            <tr>
                                <td>
                                    <strong class="mono"><?= e($row['display_case_number']) ?></strong>
                                    <div class="form-help mono"><?= e($row['item_reference']) ?></div>
                                </td>
                                <td><span class="badge badge-navy"><?= e($row['entity_kind'] === 'CASE_BUNDLE' ? 'Case Bundle' : 'Document') ?></span></td>
                                <td>
                                    <?= e($row['source_label']) ?>
                                    <span class="timeline-arrow">&rarr;</span>
                                    <strong><?= e($row['destination_label']) ?></strong>
                                </td>
                                <td>
                                    <?= e($row['dispatching_staff_name']) ?>
                                    <div class="form-help mono"><?= e(CustodyService::formatKolkata((string) $row['dispatched_at'])) ?></div>
                                </td>
                                <td>
                                    <?php if (!empty($row['received_at'])): ?>
                                        <?= e($row['receiving_staff_name']) ?>
                                        <div class="form-help mono"><?= e(CustodyService::formatKolkata((string) $row['received_at'])) ?></div>
                                    <?php else: ?>
                                        <span class="form-help">&mdash;</span>
                                    <?php endif; ?>
                                </td>
                                <td><span class="badge <?= e($badgeCls) ?>"><?= e($st === 'IN_TRANSIT' ? 'IN TRANSIT' : $st) ?></span></td>
                                <td><?= e($row['dispatch_remarks'] ?? '—') ?></td>
                                <td><a class="btn btn-secondary btn-sm" href="/movement/view.php?id=<?= e($row['movement_id']) ?>">Details</a></td>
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

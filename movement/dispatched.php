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
    'status'    => Validator::cleanString($_GET['status'] ?? '', 30),
];
$page = isset($_GET['page']) ? max(1, (int) $_GET['page']) : 1;
$result = MovementService::listMovementsForUser($pdo, $authUser, 'dispatched', $filters, $page, 15);

$buildPageUrl = static function (int $targetPage) use ($filters): string {
    return '/movement/dispatched.php?' . http_build_query([
        'search'    => $filters['search'],
        'item_type' => $filters['item_type'],
        'status'    => $filters['status'],
        'page'      => $targetPage,
    ]);
};

if (!empty($authUser['is_super_admin'])) {
    AdminLayout::begin('Dispatched Files', 'mv_dispatched', $authUser, [
        ['label' => 'Dispatched Files', 'href' => null],
    ]);
} else {
    WorkspaceLayout::begin('Dispatched Files', 'mv_dispatched', $authUser, WorkspaceNav::navForUser($authUser), [
        ['label' => 'Dispatched Files', 'href' => null],
    ]);
}
?>
<div class="page-header">
    <div>
        <h1 class="page-title">Dispatched Files &amp; Outgoing Movements</h1>
        <p class="page-subtitle">
            Outgoing bundle and individual document dispatches initiated from your authorised scope, including Other destination records.
        </p>
    </div>
    <?php if ($ctx['can_dispatch']): ?>
        <a class="btn btn-primary btn-sm" href="/movement/dispatch.php">Open Dispatch QR Scanner &rarr;</a>
    <?php endif; ?>
</div>

<section class="panel" aria-labelledby="dispatched-title">
    <div class="panel-header">
        <h2 class="panel-title" id="dispatched-title">Outgoing Dispatches (<?= e($result['total']) ?>)</h2>
    </div>
    <div class="panel-body">
        <form method="get" action="/movement/dispatched.php" class="filter-bar">
            <div class="form-field">
                <label class="form-label" for="search">Search</label>
                <input class="form-input" type="text" id="search" name="search" value="<?= e($filters['search']) ?>"
                       placeholder="Case no., reference, or destination...">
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
                    <option value="DISPATCHED_EXTERNAL" <?= $filters['status'] === 'DISPATCHED_EXTERNAL' ? 'selected' : '' ?>>OTHER (Pending Acknowledgement)</option>
                    <option value="RECEIVED" <?= $filters['status'] === 'RECEIVED' ? 'selected' : '' ?>>RECEIVED</option>
                </select>
            </div>

            <div class="table-actions">
                <button type="submit" class="btn btn-primary">Filter</button>
                <a class="btn btn-secondary" href="/movement/dispatched.php">Reset</a>
            </div>
        </form>

        <?php if (count($result['rows']) === 0): ?>
            <div class="empty-state">
                <p class="empty-state-title">No outgoing dispatches recorded</p>
                <p>Dispatches initiated through the QR scanner will appear here with transit and receipt status.</p>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Case Number</th>
                            <th>Item Type</th>
                            <th>Reference</th>
                            <th>Sent To</th>
                            <th>Dispatched By / Time</th>
                            <th>Received By / Time</th>
                            <th>Status</th>
                            <th>Details</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($result['rows'] as $row): ?>
                            <?php
                            $st = (string) $row['movement_status_code'];
                            $badgeCls = $st === 'RECEIVED' ? 'badge-active' : ($st === 'DISPATCHED_EXTERNAL' ? 'badge-warning' : 'badge-gold');
                            $statusLabel = $st === 'IN_TRANSIT' ? 'IN TRANSIT' : ($st === 'DISPATCHED_EXTERNAL' ? 'OTHER (Pending)' : $st);
                            ?>
                            <tr>
                                <td class="mono"><strong><?= e($row['display_case_number']) ?></strong></td>
                                <td><span class="badge badge-navy"><?= e($row['entity_kind'] === 'CASE_BUNDLE' ? 'Case Bundle' : 'Individual Document') ?></span></td>
                                <td class="mono">
                                    <?= e($row['item_reference']) ?>
                                    <?php if (!empty($row['document_title'])): ?>
                                        <div class="form-help"><?= e($row['document_title']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?= e($row['destination_label']) ?>
                                    <?php if ($row['destination_type'] === 'OTHER'): ?>
                                        <div class="form-help">Custom Other destination &middot; Pending acknowledgement</div>
                                    <?php endif; ?>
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
                                        <span class="form-help">Awaiting receipt</span>
                                    <?php endif; ?>
                                </td>
                                <td><span class="badge <?= e($badgeCls) ?>"><?= e($statusLabel) ?></span></td>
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

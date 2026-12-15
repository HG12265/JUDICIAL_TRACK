<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once dirname(__DIR__, 2) . '/includes/auth/SessionManager.php';
require_once dirname(__DIR__, 2) . '/includes/validation/Validator.php';
require_once dirname(__DIR__, 2) . '/includes/services/AuditService.php';
require_once dirname(__DIR__, 2) . '/includes/auth/AuthService.php';
require_once dirname(__DIR__, 2) . '/includes/middleware/AccessControl.php';
require_once dirname(__DIR__, 2) . '/includes/services/WorkspaceScopeService.php';
require_once dirname(__DIR__, 2) . '/includes/workspace/WorkspaceNav.php';
require_once dirname(__DIR__, 2) . '/includes/layout/WorkspaceLayout.php';

jt_send_security_headers();
$pdo = jt_db();
$authUser = AccessControl::requireActiveWorkspace($pdo, 'COURT_ADMIN', 'COURT');
AccessControl::requirePermission($pdo, $authUser, 'AUDIT_VIEW_REPORTS');

$active = $authUser['active_assignment'];
$search = Validator::cleanString($_GET['search'] ?? '', 100);
$actionType = Validator::cleanString($_GET['action_type'] ?? '', 60);
$page = isset($_GET['page']) ? max(1, (int) $_GET['page']) : 1;

$result = WorkspaceScopeService::getScopedActivityLogs($pdo, $active, $search, $actionType, $page, 20);

$buildPageUrl = static function (int $targetPage) use ($search, $actionType): string {
    return '/court/activity/index.php?' . http_build_query([
        'search'      => $search,
        'action_type' => $actionType,
        'page'        => $targetPage,
    ]);
};

WorkspaceLayout::begin('Court Activity Logs', 'activity', $authUser, WorkspaceNav::courtNav($authUser), [
    ['label' => 'Court Activity', 'href' => null],
]);
?>
<div class="page-header">
    <div>
        <h1 class="page-title">Court Activity &mdash; <?= e($active['court_name']) ?></h1>
        <p class="page-subtitle">
            Read-only activity log strictly scoped to events within your assigned court.
        </p>
    </div>
    <span class="badge badge-navy">Scoped Read-Only &middot; <?= e($result['total']) ?> Events</span>
</div>

<section class="panel" aria-labelledby="court-audit-title">
    <div class="panel-header">
        <h2 class="panel-title" id="court-audit-title">Scoped Court Events</h2>
    </div>
    <div class="panel-body">
        <form method="get" action="/court/activity/index.php" class="filter-bar">
            <div class="form-field">
                <label class="form-label" for="search">Search</label>
                <input class="form-input" type="text" id="search" name="search" value="<?= e($search) ?>" placeholder="Actor, action, or target...">
            </div>
            <div class="form-field">
                <label class="form-label" for="action_type">Action Type</label>
                <input class="form-input" type="text" id="action_type" name="action_type" value="<?= e($actionType) ?>" placeholder="e.g. SECTION_CREATED">
            </div>
            <div class="table-actions">
                <button type="submit" class="btn btn-primary">Filter</button>
                <a class="btn btn-secondary" href="/court/activity/index.php">Reset</a>
            </div>
        </form>

        <?php if (count($result['rows']) === 0): ?>
            <div class="empty-state">
                <p class="empty-state-title">No court-scoped activity events found</p>
                <p>Activity recorded for sections, tables, and staff inside <?= e($active['court_name']) ?> will appear here.</p>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Timestamp (UTC)</th>
                            <th>Acting User</th>
                            <th>Module</th>
                            <th>Action</th>
                            <th>Target</th>
                            <th>Scope</th>
                            <th>Result</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($result['rows'] as $row): ?>
                            <?php
                            $after = !empty($row['after_state']) ? json_decode((string) $row['after_state'], true) : [];
                            $scope = is_array($after) && isset($after['scope']) ? (string) $after['scope'] : '—';
                            $outcome = is_array($after) && isset($after['result']) ? (string) $after['result'] : 'RECORDED';
                            ?>
                            <tr>
                                <td class="mono"><?= e(substr((string) $row['occurred_at'], 0, 19)) ?></td>
                                <td><?= e($row['actor_username'] ?? 'system') ?></td>
                                <td><span class="badge badge-navy"><?= e($row['module_code']) ?></span></td>
                                <td><strong><?= e($row['action_type']) ?></strong></td>
                                <td class="mono"><?= e($row['target_table'] . '#' . $row['target_record_id']) ?></td>
                                <td class="mono"><?= e($scope) ?></td>
                                <td><span class="badge badge-gold"><?= e($outcome) ?></span></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <div class="pagination">
                <span>Page <?= e($result['page']) ?> of <?= e($result['total_pages']) ?> (<?= e($result['total']) ?> total)</span>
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

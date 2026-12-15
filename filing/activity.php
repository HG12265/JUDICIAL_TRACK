<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/includes/auth/SessionManager.php';
require_once dirname(__DIR__) . '/includes/validation/Validator.php';
require_once dirname(__DIR__) . '/includes/services/AuditService.php';
require_once dirname(__DIR__) . '/includes/auth/AuthService.php';
require_once dirname(__DIR__) . '/includes/middleware/AccessControl.php';
require_once dirname(__DIR__) . '/includes/services/WorkspaceScopeService.php';
require_once dirname(__DIR__) . '/includes/services/CaseRegistrationService.php';
require_once dirname(__DIR__) . '/includes/workspace/WorkspaceNav.php';
require_once dirname(__DIR__) . '/includes/layout/WorkspaceLayout.php';

jt_send_security_headers();
$pdo = jt_db();
$authUser = AccessControl::requireActiveWorkspace($pdo, 'COMMON_FILING_STAFF', 'COMMON_FILING');
AccessControl::requirePermission($pdo, $authUser, 'AUDIT_VIEW_REPORTS');

$active = $authUser['active_assignment'];
$search = Validator::cleanString($_GET['search'] ?? '', 100);
$page = isset($_GET['page']) ? max(1, (int) $_GET['page']) : 1;

$result = WorkspaceScopeService::getScopedActivityLogs($pdo, $active, $search, '', $page, 20);

$buildPageUrl = static function (int $targetPage) use ($search): string {
    return '/filing/activity.php?' . http_build_query([
        'search' => $search,
        'page'   => $targetPage,
    ]);
};

WorkspaceLayout::begin('Common Filing Activity', 'activity', $authUser, WorkspaceNav::filingNav($authUser), [
    ['label' => 'Common Filing Activity', 'href' => null],
]);
?>
<div class="page-header">
    <div>
        <h1 class="page-title">Common Filing Activity</h1>
        <p class="page-subtitle">Read-only activity log restricted to the district-level Common Filing Section.</p>
    </div>
    <span class="badge badge-navy"><?= e($result['total']) ?> Events</span>
</div>

<section class="panel" aria-labelledby="cf-activity-title">
    <div class="panel-header">
        <h2 class="panel-title" id="cf-activity-title">Scoped Common Filing Events</h2>
    </div>
    <div class="panel-body">
        <form method="get" action="/filing/activity.php" class="filter-bar">
            <div class="form-field">
                <label class="form-label" for="search">Search</label>
                <input class="form-input" type="text" id="search" name="search" value="<?= e($search) ?>" placeholder="Actor or action...">
            </div>
            <div class="table-actions">
                <button type="submit" class="btn btn-primary">Filter</button>
                <a class="btn btn-secondary" href="/filing/activity.php">Reset</a>
            </div>
        </form>

        <?php if (count($result['rows']) === 0): ?>
            <div class="empty-state">
                <p class="empty-state-title">No Common Filing activity recorded</p>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="data-table">
                    <thead><tr><th>Timestamp (IST)</th><th>Actor</th><th>Module</th><th>Action</th><th>Target</th><th>Result</th></tr></thead>
                    <tbody>
                        <?php foreach ($result['rows'] as $row): ?>
                            <?php $after = !empty($row['after_state']) ? json_decode((string) $row['after_state'], true) : []; ?>
                            <tr>
                                <td class="mono"><?= e(CaseRegistrationService::formatKolkata((string) $row['occurred_at'])) ?></td>
                                <td><?= e($row['actor_username'] ?? 'system') ?></td>
                                <td><span class="badge badge-navy"><?= e($row['module_code']) ?></span></td>
                                <td><strong><?= e($row['action_type']) ?></strong></td>
                                <td class="mono"><?= e($row['target_table'] . '#' . $row['target_record_id']) ?></td>
                                <td><span class="badge badge-gold"><?= e(is_array($after) && isset($after['result']) ? (string) $after['result'] : 'RECORDED') ?></span></td>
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

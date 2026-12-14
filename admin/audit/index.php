<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once dirname(__DIR__, 2) . '/includes/auth/SessionManager.php';
require_once dirname(__DIR__, 2) . '/includes/validation/Validator.php';
require_once dirname(__DIR__, 2) . '/includes/services/AuditService.php';
require_once dirname(__DIR__, 2) . '/includes/auth/AuthService.php';
require_once dirname(__DIR__, 2) . '/includes/middleware/AccessControl.php';
require_once dirname(__DIR__, 2) . '/includes/services/AuditViewerService.php';
require_once dirname(__DIR__, 2) . '/includes/layout/AdminLayout.php';

jt_send_security_headers();
$pdo = jt_db();
$authUser = AccessControl::requireSuperAdmin($pdo);

$search = Validator::cleanString($_GET['search'] ?? '', 100);
$moduleCode = Validator::cleanString($_GET['module'] ?? '', 50);
$actionType = Validator::cleanString($_GET['action_type'] ?? '', 60);
$dateFrom = Validator::cleanString($_GET['date_from'] ?? '', 20);
$dateTo = Validator::cleanString($_GET['date_to'] ?? '', 20);
$page = isset($_GET['page']) ? max(1, (int) $_GET['page']) : 1;

$result = AuditViewerService::search($pdo, $search, $moduleCode, $actionType, $dateFrom, $dateTo, $page, 25);
$modules = AuditViewerService::listModules($pdo);
$actions = AuditViewerService::listActions($pdo);

$buildPageUrl = static function (int $targetPage) use ($search, $moduleCode, $actionType, $dateFrom, $dateTo): string {
    return '/admin/audit/index.php?' . http_build_query([
        'search'      => $search,
        'module'      => $moduleCode,
        'action_type' => $actionType,
        'date_from'   => $dateFrom,
        'date_to'     => $dateTo,
        'page'        => $targetPage,
    ]);
};

AdminLayout::begin('Administrative Audit Logs', 'audit', $authUser, [
    ['label' => 'Administration', 'href' => null],
    ['label' => 'Audit Logs', 'href' => null],
]);
?>
<div class="page-header">
    <div>
        <h1 class="page-title">Administrative Audit Logs</h1>
        <p class="page-subtitle">
            Read-only immutable ledger of authentication and administrative events. Editing or deletion is blocked at the database layer.
        </p>
    </div>
    <span class="badge badge-navy">Immutable Ledger &middot; <?= e($result['total']) ?> Events</span>
</div>

<section class="panel" aria-labelledby="audit-filter-title">
    <div class="panel-header">
        <h2 class="panel-title" id="audit-filter-title">Search &amp; Filter Audit Events</h2>
    </div>
    <div class="panel-body">
        <form method="get" action="/admin/audit/index.php" class="filter-bar">
            <div class="form-field">
                <label class="form-label" for="search">Search</label>
                <input class="form-input" type="text" id="search" name="search" value="<?= e($search) ?>" placeholder="Actor, target, action, or scope...">
            </div>

            <div class="form-field">
                <label class="form-label" for="module">Module</label>
                <select class="form-select" id="module" name="module">
                    <option value="">All Modules</option>
                    <?php foreach ($modules as $mod): ?>
                        <option value="<?= e($mod) ?>" <?= $moduleCode === $mod ? 'selected' : '' ?>><?= e($mod) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-field">
                <label class="form-label" for="action_type">Action</label>
                <select class="form-select" id="action_type" name="action_type">
                    <option value="">All Actions</option>
                    <?php foreach ($actions as $act): ?>
                        <option value="<?= e($act) ?>" <?= $actionType === $act ? 'selected' : '' ?>><?= e($act) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-field">
                <label class="form-label" for="date_from">From (UTC)</label>
                <input class="form-input" type="date" id="date_from" name="date_from" value="<?= e($dateFrom) ?>">
            </div>

            <div class="form-field">
                <label class="form-label" for="date_to">To (UTC)</label>
                <input class="form-input" type="date" id="date_to" name="date_to" value="<?= e($dateTo) ?>">
            </div>

            <div class="table-actions">
                <button type="submit" class="btn btn-primary">Apply</button>
                <a class="btn btn-secondary" href="/admin/audit/index.php">Reset</a>
            </div>
        </form>

        <?php if (count($result['rows']) === 0): ?>
            <div class="empty-state">
                <p class="empty-state-title">No matching audit entries</p>
                <p>Adjust your filters or date range to view recorded administrative events.</p>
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
                            <th>Target Entity</th>
                            <th>Organisational Scope</th>
                            <th>Result</th>
                            <th>Source IP</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($result['rows'] as $row): ?>
                            <?php
                            $after = !empty($row['after_state']) ? json_decode((string) $row['after_state'], true) : [];
                            $scope = is_array($after) && isset($after['scope']) ? (string) $after['scope'] : '—';
                            $outcome = is_array($after) && isset($after['result']) ? (string) $after['result'] : 'RECORDED';
                            $outcomeBadge = str_contains($outcome, 'DENIED') || str_contains($outcome, 'FAIL') || str_contains($outcome, 'LOCK') || str_contains($outcome, 'RATE')
                                ? 'badge-danger'
                                : 'badge-active';
                            ?>
                            <tr>
                                <td class="mono"><?= e(substr((string) $row['occurred_at'], 0, 19)) ?></td>
                                <td>
                                    <strong><?= e($row['actor_username'] ?? 'anonymous') ?></strong>
                                    <?php if (!empty($row['actor_name'])): ?>
                                        <div class="form-help"><?= e($row['actor_name']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td><span class="badge badge-navy"><?= e($row['module_code']) ?></span></td>
                                <td><strong><?= e($row['action_type']) ?></strong></td>
                                <td class="mono"><?= e($row['target_table'] . '#' . $row['target_record_id']) ?></td>
                                <td class="mono"><?= e($scope) ?></td>
                                <td><span class="badge <?= e($outcomeBadge) ?>"><?= e($outcome) ?></span></td>
                                <td class="mono"><?= e($row['source_ip'] ?? 'CLI / Local') ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <div class="pagination">
                <span>Page <?= e($result['page']) ?> of <?= e($result['total_pages']) ?> (<?= e($result['total']) ?> total records)</span>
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
AdminLayout::end();

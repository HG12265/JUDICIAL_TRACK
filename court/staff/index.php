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

$active = $authUser['active_assignment'];
$courtId = (int) $active['court_id'];

$search = Validator::cleanString($_GET['search'] ?? '', 100);
$statusFilter = Validator::cleanString($_GET['status'] ?? '', 20);
$page = isset($_GET['page']) ? max(1, (int) $_GET['page']) : 1;

$staffPage = WorkspaceScopeService::listCourtStaffPaginated($pdo, $courtId, $search, $statusFilter, $page, 15);

$buildPageUrl = static function (int $targetPage) use ($search, $statusFilter): string {
    return '/court/staff/index.php?' . http_build_query([
        'search' => $search,
        'status' => $statusFilter,
        'page'   => $targetPage,
    ]);
};

WorkspaceLayout::begin('Court Staff Directory', 'staff', $authUser, WorkspaceNav::courtNav($authUser), [
    ['label' => 'Staff Directory', 'href' => null],
]);
?>
<div class="page-header">
    <div>
        <h1 class="page-title">Staff Directory &mdash; <?= e($active['court_name']) ?></h1>
        <p class="page-subtitle">
            Personnel assigned within your court across sections and physical work tables.
        </p>
    </div>
    <?php if (AccessControl::hasPermission($authUser, 'USER_MANAGE_ACCOUNTS')): ?>
        <a class="btn btn-primary btn-sm" href="/court/assignments.php">Manage Court Assignments</a>
    <?php endif; ?>
</div>

<section class="panel" aria-labelledby="court-staff-list-title">
    <div class="panel-header">
        <h2 class="panel-title" id="court-staff-list-title">Assigned Court Staff (<?= e($staffPage['total']) ?>)</h2>
    </div>
    <div class="panel-body">
        <form method="get" action="/court/staff/index.php" class="filter-bar">
            <div class="form-field">
                <label class="form-label" for="search">Search</label>
                <input class="form-input" type="text" id="search" name="search" value="<?= e($search) ?>" placeholder="Employee code, name, designation, or username...">
            </div>
            <div class="form-field">
                <label class="form-label" for="status">Status</label>
                <select class="form-select" id="status" name="status">
                    <option value="">All</option>
                    <option value="active" <?= $statusFilter === 'active' ? 'selected' : '' ?>>Active</option>
                    <option value="inactive" <?= $statusFilter === 'inactive' ? 'selected' : '' ?>>Inactive</option>
                </select>
            </div>
            <div class="table-actions">
                <button type="submit" class="btn btn-primary">Filter</button>
                <a class="btn btn-secondary" href="/court/staff/index.php">Reset</a>
            </div>
        </form>

        <?php if (count($staffPage['rows']) === 0): ?>
            <div class="empty-state">
                <p class="empty-state-title">No court staff found</p>
                <p>No personnel match your current search criteria within this court.</p>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Employee Code</th>
                            <th>Full Name</th>
                            <th>Designation</th>
                            <th>Username</th>
                            <th>Court Assignments</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($staffPage['rows'] as $row): ?>
                            <tr>
                                <td class="mono"><?= e($row['employee_code']) ?></td>
                                <td><strong><?= e($row['full_name']) ?></strong></td>
                                <td><?= e($row['designation']) ?></td>
                                <td class="mono"><?= e($row['username']) ?></td>
                                <td><?= e($row['court_assignments']) ?></td>
                                <td>
                                    <?php $isAct = (bool) $row['staff_is_active'] && $row['account_status'] === 'ACTIVE'; ?>
                                    <span class="badge <?= $isAct ? 'badge-active' : 'badge-inactive' ?>">
                                        <?= $isAct ? 'Active' : e($row['account_status']) ?>
                                    </span>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <div class="pagination">
                <span>Page <?= e($staffPage['page']) ?> of <?= e($staffPage['total_pages']) ?> (<?= e($staffPage['total']) ?> total)</span>
                <div class="pagination-links">
                    <?php if ($staffPage['page'] > 1): ?>
                        <a class="btn btn-secondary btn-sm" href="<?= e($buildPageUrl($staffPage['page'] - 1)) ?>">&larr; Previous</a>
                    <?php endif; ?>
                    <?php if ($staffPage['page'] < $staffPage['total_pages']): ?>
                        <a class="btn btn-secondary btn-sm" href="<?= e($buildPageUrl($staffPage['page'] + 1)) ?>">Next &rarr;</a>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>
    </div>
</section>
<?php
WorkspaceLayout::end();

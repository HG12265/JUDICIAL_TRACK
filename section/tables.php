<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/includes/auth/SessionManager.php';
require_once dirname(__DIR__) . '/includes/validation/Validator.php';
require_once dirname(__DIR__) . '/includes/services/AuditService.php';
require_once dirname(__DIR__) . '/includes/auth/AuthService.php';
require_once dirname(__DIR__) . '/includes/middleware/AccessControl.php';
require_once dirname(__DIR__) . '/includes/services/OrganisationService.php';
require_once dirname(__DIR__) . '/includes/services/WorkspaceScopeService.php';
require_once dirname(__DIR__) . '/includes/workspace/WorkspaceNav.php';
require_once dirname(__DIR__) . '/includes/layout/WorkspaceLayout.php';

jt_send_security_headers();
$pdo = jt_db();
$authUser = AccessControl::requireActiveWorkspace($pdo, 'SECTION_STAFF', 'SECTION');

$active = $authUser['active_assignment'];
$courtId = (int) $active['court_id'];
$sectionId = (int) $active['section_id'];

$search = Validator::cleanString($_GET['search'] ?? '', 100);
$statusFilter = Validator::cleanString($_GET['status'] ?? '', 20);
$page = isset($_GET['page']) ? max(1, (int) $_GET['page']) : 1;

$viewTable = null;
if (isset($_GET['view']) && $_GET['view'] !== '') {
    $viewId = Validator::validateOptionalPositiveInt($_GET['view'], 'Table ID');
    $viewTable = $viewId !== null ? WorkspaceScopeService::getScopedSectionTable($pdo, $courtId, $sectionId, $viewId) : null;
    if ($viewTable === null) {
        http_response_code(403);
        AccessControl::renderForbiddenPage($authUser);
    }
}

$tablesPage = WorkspaceScopeService::listSectionTablesPaginated($pdo, $courtId, $sectionId, $search, $statusFilter, $page, 15);
$viewEmployees = $viewTable !== null
    ? OrganisationService::listAssignedEmployeesForSectionOrTable($pdo, null, (int) $viewTable['table_id'])
    : [];

$buildPageUrl = static function (int $targetPage) use ($search, $statusFilter): string {
    return '/section/tables.php?' . http_build_query([
        'search' => $search,
        'status' => $statusFilter,
        'page'   => $targetPage,
    ]);
};

WorkspaceLayout::begin('Section Work Tables', 'tables', $authUser, WorkspaceNav::sectionNav($authUser), [
    ['label' => 'Physical Work Tables', 'href' => null],
]);
?>
<div class="page-header">
    <div>
        <h1 class="page-title">Physical Work Tables &mdash; <?= e($active['section_name']) ?></h1>
        <p class="page-subtitle"><?= e($active['court_name']) ?> &middot; Work desks within your assigned section.</p>
    </div>
</div>

<?php if ($viewTable !== null): ?>
    <section class="panel" aria-labelledby="sec-tbl-detail-title">
        <div class="panel-header">
            <h2 class="panel-title" id="sec-tbl-detail-title">
                <?= e($viewTable['table_name']) ?> (<?= e($viewTable['table_code']) ?>)
            </h2>
            <a class="btn btn-secondary btn-sm" href="/section/tables.php">Close</a>
        </div>
        <div class="panel-body">
            <?php if (count($viewEmployees) === 0): ?>
                <p class="form-help">No staff assigned to this physical work table.</p>
            <?php else: ?>
                <table class="data-table">
                    <thead><tr><th>Employee Code</th><th>Name</th><th>Designation</th><th>Username</th></tr></thead>
                    <tbody>
                        <?php foreach ($viewEmployees as $emp): ?>
                            <tr>
                                <td class="mono"><?= e($emp['employee_code']) ?></td>
                                <td><strong><?= e($emp['full_name']) ?></strong></td>
                                <td><?= e($emp['designation']) ?></td>
                                <td class="mono"><?= e($emp['username']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
    </section>
<?php endif; ?>

<section class="panel" aria-labelledby="sec-tbl-list-title">
    <div class="panel-header">
        <h2 class="panel-title" id="sec-tbl-list-title">Section Work Tables (<?= e($tablesPage['total']) ?>)</h2>
    </div>
    <div class="panel-body">
        <form method="get" action="/section/tables.php" class="filter-bar">
            <div class="form-field">
                <label class="form-label" for="search">Search</label>
                <input class="form-input" type="text" id="search" name="search" value="<?= e($search) ?>" placeholder="Table code or name...">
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
                <a class="btn btn-secondary" href="/section/tables.php">Reset</a>
            </div>
        </form>

        <?php if (count($tablesPage['rows']) === 0): ?>
            <div class="empty-state">
                <p class="empty-state-title">No physical work tables found</p>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="data-table">
                    <thead><tr><th>Table Code</th><th>Table Name</th><th>Assigned Staff</th><th>Status</th><th>Action</th></tr></thead>
                    <tbody>
                        <?php foreach ($tablesPage['rows'] as $tbl): ?>
                            <tr>
                                <td class="mono"><?= e($tbl['table_code']) ?></td>
                                <td><strong><?= e($tbl['table_name']) ?></strong></td>
                                <td><?= e($tbl['assigned_users']) ?></td>
                                <td><span class="badge <?= $tbl['is_active'] ? 'badge-active' : 'badge-inactive' ?>"><?= $tbl['is_active'] ? 'Active' : 'Inactive' ?></span></td>
                                <td><a class="btn btn-secondary btn-sm" href="/section/tables.php?view=<?= e($tbl['table_id']) ?>">Inspect</a></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <div class="pagination">
                <span>Page <?= e($tablesPage['page']) ?> of <?= e($tablesPage['total_pages']) ?> (<?= e($tablesPage['total']) ?> total)</span>
                <div class="pagination-links">
                    <?php if ($tablesPage['page'] > 1): ?>
                        <a class="btn btn-secondary btn-sm" href="<?= e($buildPageUrl($tablesPage['page'] - 1)) ?>">&larr; Previous</a>
                    <?php endif; ?>
                    <?php if ($tablesPage['page'] < $tablesPage['total_pages']): ?>
                        <a class="btn btn-secondary btn-sm" href="<?= e($buildPageUrl($tablesPage['page'] + 1)) ?>">Next &rarr;</a>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>
    </div>
</section>
<?php
WorkspaceLayout::end();

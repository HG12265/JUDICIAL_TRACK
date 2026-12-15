<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/includes/auth/SessionManager.php';
require_once dirname(__DIR__) . '/includes/validation/Validator.php';
require_once dirname(__DIR__) . '/includes/services/AuditService.php';
require_once dirname(__DIR__) . '/includes/auth/AuthService.php';
require_once dirname(__DIR__) . '/includes/middleware/AccessControl.php';
require_once dirname(__DIR__) . '/includes/services/WorkspaceScopeService.php';
require_once dirname(__DIR__) . '/includes/workspace/WorkspaceNav.php';
require_once dirname(__DIR__) . '/includes/layout/WorkspaceLayout.php';

jt_send_security_headers();
$pdo = jt_db();
$authUser = AccessControl::requireActiveWorkspace($pdo, 'SECTION_STAFF', 'SECTION');

$active = $authUser['active_assignment'];
$sectionId = (int) $active['section_id'];

$search = Validator::cleanString($_GET['search'] ?? '', 100);
$page = isset($_GET['page']) ? max(1, (int) $_GET['page']) : 1;

$staffPage = WorkspaceScopeService::listSectionStaffPaginated($pdo, $sectionId, $search, $page, 15);

$buildPageUrl = static function (int $targetPage) use ($search): string {
    return '/section/staff.php?' . http_build_query([
        'search' => $search,
        'page'   => $targetPage,
    ]);
};

WorkspaceLayout::begin('Section Staff Directory', 'staff', $authUser, WorkspaceNav::sectionNav($authUser), [
    ['label' => 'Section Staff Directory', 'href' => null],
]);
?>
<div class="page-header">
    <div>
        <h1 class="page-title">Section Staff Directory &mdash; <?= e($active['section_name']) ?></h1>
        <p class="page-subtitle"><?= e($active['court_name']) ?> &middot; Personnel assigned to this section.</p>
    </div>
</div>

<section class="panel" aria-labelledby="sec-staff-list-title">
    <div class="panel-header">
        <h2 class="panel-title" id="sec-staff-list-title">Assigned Personnel (<?= e($staffPage['total']) ?>)</h2>
    </div>
    <div class="panel-body">
        <form method="get" action="/section/staff.php" class="filter-bar">
            <div class="form-field">
                <label class="form-label" for="search">Search</label>
                <input class="form-input" type="text" id="search" name="search" value="<?= e($search) ?>" placeholder="Employee code, name, or username...">
            </div>
            <div class="table-actions">
                <button type="submit" class="btn btn-primary">Filter</button>
                <a class="btn btn-secondary" href="/section/staff.php">Reset</a>
            </div>
        </form>

        <?php if (count($staffPage['rows']) === 0): ?>
            <div class="empty-state">
                <p class="empty-state-title">No staff members found in this section</p>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="data-table">
                    <thead><tr><th>Employee Code</th><th>Full Name</th><th>Designation</th><th>Role</th><th>Work Table</th></tr></thead>
                    <tbody>
                        <?php foreach ($staffPage['rows'] as $row): ?>
                            <tr>
                                <td class="mono"><?= e($row['employee_code']) ?></td>
                                <td><strong><?= e($row['full_name']) ?></strong></td>
                                <td><?= e($row['designation']) ?></td>
                                <td><?= e($row['role_name']) ?></td>
                                <td><?= e(!empty($row['table_name']) ? $row['table_name'] . ' (' . $row['table_code'] . ')' : 'Section-Wide') ?></td>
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

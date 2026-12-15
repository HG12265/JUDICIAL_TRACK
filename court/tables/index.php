<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once dirname(__DIR__, 2) . '/includes/auth/SessionManager.php';
require_once dirname(__DIR__, 2) . '/includes/validation/Validator.php';
require_once dirname(__DIR__, 2) . '/includes/services/AuditService.php';
require_once dirname(__DIR__, 2) . '/includes/auth/AuthService.php';
require_once dirname(__DIR__, 2) . '/includes/middleware/AccessControl.php';
require_once dirname(__DIR__, 2) . '/includes/services/OrganisationService.php';
require_once dirname(__DIR__, 2) . '/includes/services/WorkspaceScopeService.php';
require_once dirname(__DIR__, 2) . '/includes/workspace/WorkspaceNav.php';
require_once dirname(__DIR__, 2) . '/includes/layout/WorkspaceLayout.php';

jt_send_security_headers();
$pdo = jt_db();
$authUser = AccessControl::requireActiveWorkspace($pdo, 'COURT_ADMIN', 'COURT');

$active = $authUser['active_assignment'];
$courtId = (int) $active['court_id'];
$canManageOrg = AccessControl::hasPermission($authUser, 'ORG_MANAGE_COURTS');

$error = '';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    AccessControl::verifyCsrfOrAbort();
    AccessControl::requirePermission($pdo, $authUser, 'ORG_MANAGE_COURTS');

    $action = (string) ($_POST['action'] ?? '');
    try {
        if ($action === 'create_table') {
            $sectionId = Validator::validatePositiveInt($_POST['section_id'] ?? null, 'Section');
            if (WorkspaceScopeService::getScopedCourtSection($pdo, $courtId, $sectionId) === null) {
                throw new RuntimeException('Selected section does not belong to your assigned court.');
            }
            OrganisationService::createTable($pdo, [
                'court_id'   => $courtId,
                'section_id' => $sectionId,
                'table_code' => $_POST['table_code'] ?? '',
                'table_name' => $_POST['table_name'] ?? '',
            ], (int) $authUser['user_id'], jt_client_ip());
            SessionManager::setFlash('success', 'Physical work table created successfully.');
            jt_redirect('/court/tables/index.php');
        } elseif ($action === 'update_table') {
            $tableId = Validator::validatePositiveInt($_POST['table_id'] ?? null, 'Table ID');
            if (WorkspaceScopeService::getScopedCourtTable($pdo, $courtId, $tableId) === null) {
                throw new RuntimeException('Selected work table does not belong to your assigned court.');
            }
            OrganisationService::updateTable($pdo, $tableId, $_POST, (int) $authUser['user_id'], jt_client_ip());
            SessionManager::setFlash('success', 'Physical work table updated successfully.');
            jt_redirect('/court/tables/index.php');
        } elseif ($action === 'toggle_table_status') {
            $tableId = Validator::validatePositiveInt($_POST['table_id'] ?? null, 'Table ID');
            if (WorkspaceScopeService::getScopedCourtTable($pdo, $courtId, $tableId) === null) {
                throw new RuntimeException('Selected work table does not belong to your assigned court.');
            }
            $targetActive = ($_POST['target_status'] ?? '') === '1';
            OrganisationService::setTableActive($pdo, $tableId, $targetActive, (int) $authUser['user_id'], jt_client_ip());
            SessionManager::setFlash('success', $targetActive ? 'Work table activated.' : 'Work table deactivated.');
            jt_redirect('/court/tables/index.php');
        }
    } catch (Throwable $e) {
        $error = $e instanceof InvalidArgumentException || $e instanceof RuntimeException
            ? $e->getMessage()
            : 'Unable to complete work table operation.';
    }
}

$filterSectionId = Validator::validateOptionalPositiveInt($_GET['section_id'] ?? null, 'Section');
if ($filterSectionId !== null && WorkspaceScopeService::getScopedCourtSection($pdo, $courtId, $filterSectionId) === null) {
    http_response_code(403);
    AccessControl::renderForbiddenPage($authUser);
}

$search = Validator::cleanString($_GET['search'] ?? '', 100);
$statusFilter = Validator::cleanString($_GET['status'] ?? '', 20);
$page = isset($_GET['page']) ? max(1, (int) $_GET['page']) : 1;

$viewTable = null;
if (isset($_GET['view']) && $_GET['view'] !== '') {
    $viewId = Validator::validateOptionalPositiveInt($_GET['view'], 'Table ID');
    $viewTable = $viewId !== null ? WorkspaceScopeService::getScopedCourtTable($pdo, $courtId, $viewId) : null;
    if ($viewTable === null) {
        http_response_code(403);
        AccessControl::renderForbiddenPage($authUser);
    }
}

$editTable = null;
if ($canManageOrg && isset($_GET['edit']) && $_GET['edit'] !== '') {
    $editId = Validator::validateOptionalPositiveInt($_GET['edit'], 'Table ID');
    $editTable = $editId !== null ? WorkspaceScopeService::getScopedCourtTable($pdo, $courtId, $editId) : null;
    if ($editTable === null) {
        http_response_code(403);
        AccessControl::renderForbiddenPage($authUser);
    }
}

$courtSections = OrganisationService::listSections($pdo, $courtId, '', 'active', true);
$tablesPage = WorkspaceScopeService::listCourtTablesPaginated($pdo, $courtId, $filterSectionId, $search, $statusFilter, $page, 15);
$viewEmployees = $viewTable !== null
    ? OrganisationService::listAssignedEmployeesForSectionOrTable($pdo, null, (int) $viewTable['table_id'])
    : [];

$buildPageUrl = static function (int $targetPage) use ($filterSectionId, $search, $statusFilter): string {
    return '/court/tables/index.php?' . http_build_query([
        'section_id' => $filterSectionId,
        'search'     => $search,
        'status'     => $statusFilter,
        'page'       => $targetPage,
    ]);
};

WorkspaceLayout::begin('Court Work Tables', 'tables', $authUser, WorkspaceNav::courtNav($authUser), [
    ['label' => 'Physical Work Tables', 'href' => null],
]);
?>
<div class="page-header">
    <div>
        <h1 class="page-title">Physical Work Tables &mdash; <?= e($active['court_name']) ?></h1>
        <p class="page-subtitle">
            Physical work desks configured within sections of your assigned court.
        </p>
    </div>
</div>

<?php if ($error !== ''): ?>
    <div class="alert alert-error" role="alert"><?= e($error) ?></div>
<?php endif; ?>

<?php if ($viewTable !== null): ?>
    <section class="panel" aria-labelledby="court-tbl-detail-title">
        <div class="panel-header">
            <h2 class="panel-title" id="court-tbl-detail-title">
                <?= e($viewTable['table_name']) ?> (<?= e($viewTable['table_code']) ?>) &mdash; Assigned Staff
            </h2>
            <a class="btn btn-secondary btn-sm" href="/court/tables/index.php">Close</a>
        </div>
        <div class="panel-body">
            <p class="form-help" style="margin-bottom: 12px;">Section: <strong><?= e($viewTable['section_name']) ?></strong></p>
            <?php if (count($viewEmployees) === 0): ?>
                <p class="form-help">No staff assigned to this work table.</p>
            <?php else: ?>
                <table class="data-table">
                    <thead><tr><th>Employee Code</th><th>Name</th><th>Designation</th><th>Username</th><th>Role</th></tr></thead>
                    <tbody>
                        <?php foreach ($viewEmployees as $emp): ?>
                            <tr>
                                <td class="mono"><?= e($emp['employee_code']) ?></td>
                                <td><strong><?= e($emp['full_name']) ?></strong></td>
                                <td><?= e($emp['designation']) ?></td>
                                <td class="mono"><?= e($emp['username']) ?></td>
                                <td><?= e($emp['role_name']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
    </section>
<?php endif; ?>

<?php if ($canManageOrg): ?>
    <section class="panel" aria-labelledby="court-tbl-form-title">
        <div class="panel-header">
            <h2 class="panel-title" id="court-tbl-form-title">
                <?= $editTable !== null ? 'Edit Physical Work Table' : 'Add Physical Work Table' ?>
            </h2>
            <?php if ($editTable !== null): ?>
                <a class="btn btn-secondary btn-sm" href="/court/tables/index.php">Cancel Edit</a>
            <?php endif; ?>
        </div>
        <div class="panel-body">
            <?php if ($editTable === null && count($courtSections) === 0): ?>
                <div class="alert alert-warning">Add an active section in <a href="/court/sections/index.php"><strong>Court Sections</strong></a> first.</div>
            <?php else: ?>
                <form method="post" action="/court/tables/index.php" class="form-grid">
                    <?= SessionManager::csrfField() ?>
                    <input type="hidden" name="action" value="<?= $editTable !== null ? 'update_table' : 'create_table' ?>">
                    <?php if ($editTable !== null): ?>
                        <input type="hidden" name="table_id" value="<?= e($editTable['table_id']) ?>">
                    <?php endif; ?>

                    <?php if ($editTable === null): ?>
                        <div class="form-field form-field-full">
                            <label class="form-label" for="section_id">Court Section <span class="form-required">*</span></label>
                            <select class="form-select" id="section_id" name="section_id" required>
                                <option value="">Select Section in <?= e($active['court_name']) ?></option>
                                <?php foreach ($courtSections as $sec): ?>
                                    <option value="<?= e($sec['section_id']) ?>"><?= e($sec['section_name']) ?> (<?= e($sec['section_code']) ?>)</option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    <?php endif; ?>

                    <div class="form-field">
                        <label class="form-label" for="table_code">Work Table Code <span class="form-required">*</span></label>
                        <input class="form-input" type="text" id="table_code" name="table_code" maxlength="50" required
                               value="<?= e($editTable['table_code'] ?? '') ?>">
                    </div>

                    <div class="form-field">
                        <label class="form-label" for="table_name">Work Table Name <span class="form-required">*</span></label>
                        <input class="form-input" type="text" id="table_name" name="table_name" maxlength="120" required
                               value="<?= e($editTable['table_name'] ?? '') ?>">
                    </div>

                    <div class="form-field-full">
                        <button type="submit" class="btn btn-primary">
                            <?= $editTable !== null ? 'Save Table Changes' : 'Add Physical Work Table' ?>
                        </button>
                    </div>
                </form>
            <?php endif; ?>
        </div>
    </section>
<?php endif; ?>

<section class="panel" aria-labelledby="court-tbl-list-title">
    <div class="panel-header">
        <h2 class="panel-title" id="court-tbl-list-title">Physical Work Tables (<?= e($tablesPage['total']) ?>)</h2>
    </div>
    <div class="panel-body">
        <form method="get" action="/court/tables/index.php" class="filter-bar">
            <div class="form-field">
                <label class="form-label" for="filter_section">Section</label>
                <select class="form-select" id="filter_section" name="section_id">
                    <option value="">All Sections in Court</option>
                    <?php foreach ($courtSections as $sec): ?>
                        <option value="<?= e($sec['section_id']) ?>" <?= $filterSectionId === (int) $sec['section_id'] ? 'selected' : '' ?>>
                            <?= e($sec['section_name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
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
                <a class="btn btn-secondary" href="/court/tables/index.php">Reset</a>
            </div>
        </form>

        <?php if (count($tablesPage['rows']) === 0): ?>
            <div class="empty-state">
                <p class="empty-state-title">No physical work tables found</p>
                <p>No tables match your current filters within this court.</p>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Section</th>
                            <th>Table Code</th>
                            <th>Table Name</th>
                            <th>Assigned Staff</th>
                            <th>Status</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($tablesPage['rows'] as $tbl): ?>
                            <tr>
                                <td><?= e($tbl['section_name']) ?></td>
                                <td class="mono"><?= e($tbl['table_code']) ?></td>
                                <td><strong><?= e($tbl['table_name']) ?></strong></td>
                                <td><?= e($tbl['assigned_users']) ?></td>
                                <td>
                                    <span class="badge <?= $tbl['is_active'] ? 'badge-active' : 'badge-inactive' ?>">
                                        <?= $tbl['is_active'] ? 'Active' : 'Inactive' ?>
                                    </span>
                                </td>
                                <td>
                                    <div class="table-actions">
                                        <a class="btn btn-secondary btn-sm" href="/court/tables/index.php?view=<?= e($tbl['table_id']) ?>">Staff</a>
                                        <?php if ($canManageOrg): ?>
                                            <a class="btn btn-secondary btn-sm" href="/court/tables/index.php?edit=<?= e($tbl['table_id']) ?>">Edit</a>
                                            <form method="post" action="/court/tables/index.php"
                                                  data-confirm="<?= e($tbl['is_active'] ? 'Deactivate ' . $tbl['table_name'] . '?' : 'Activate ' . $tbl['table_name'] . '?') ?>">
                                                <?= SessionManager::csrfField() ?>
                                                <input type="hidden" name="action" value="toggle_table_status">
                                                <input type="hidden" name="table_id" value="<?= e($tbl['table_id']) ?>">
                                                <input type="hidden" name="target_status" value="<?= $tbl['is_active'] ? '0' : '1' ?>">
                                                <button type="submit" class="btn btn-sm <?= $tbl['is_active'] ? 'btn-danger-outline' : 'btn-primary' ?>">
                                                    <?= $tbl['is_active'] ? 'Deactivate' : 'Activate' ?>
                                                </button>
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

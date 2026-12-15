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
        if ($action === 'create_section') {
            OrganisationService::createSection($pdo, [
                'court_id'        => $courtId,
                'section_type_id' => $_POST['section_type_id'] ?? null,
                'section_code'    => $_POST['section_code'] ?? '',
                'section_name'    => $_POST['section_name'] ?? '',
            ], (int) $authUser['user_id'], jt_client_ip());
            SessionManager::setFlash('success', 'Court section created successfully.');
            jt_redirect('/court/sections/index.php');
        } elseif ($action === 'update_section') {
            $sectionId = Validator::validatePositiveInt($_POST['section_id'] ?? null, 'Section ID');
            if (WorkspaceScopeService::getScopedCourtSection($pdo, $courtId, $sectionId) === null) {
                throw new RuntimeException('Selected section does not belong to your assigned court.');
            }
            OrganisationService::updateSection($pdo, $sectionId, $_POST, (int) $authUser['user_id'], jt_client_ip());
            SessionManager::setFlash('success', 'Court section updated successfully.');
            jt_redirect('/court/sections/index.php');
        } elseif ($action === 'toggle_section_status') {
            $sectionId = Validator::validatePositiveInt($_POST['section_id'] ?? null, 'Section ID');
            if (WorkspaceScopeService::getScopedCourtSection($pdo, $courtId, $sectionId) === null) {
                throw new RuntimeException('Selected section does not belong to your assigned court.');
            }
            $targetActive = ($_POST['target_status'] ?? '') === '1';
            OrganisationService::setSectionActive($pdo, $sectionId, $targetActive, (int) $authUser['user_id'], jt_client_ip());
            SessionManager::setFlash('success', $targetActive ? 'Section activated.' : 'Section deactivated.');
            jt_redirect('/court/sections/index.php');
        }
    } catch (Throwable $e) {
        $error = $e instanceof InvalidArgumentException || $e instanceof RuntimeException
            ? $e->getMessage()
            : 'Unable to complete court section operation.';
    }
}

$search = Validator::cleanString($_GET['search'] ?? '', 100);
$statusFilter = Validator::cleanString($_GET['status'] ?? '', 20);
$page = isset($_GET['page']) ? max(1, (int) $_GET['page']) : 1;

$viewSection = null;
if (isset($_GET['view']) && $_GET['view'] !== '') {
    $viewId = Validator::validateOptionalPositiveInt($_GET['view'], 'Section ID');
    $viewSection = $viewId !== null ? WorkspaceScopeService::getScopedCourtSection($pdo, $courtId, $viewId) : null;
    if ($viewSection === null) {
        http_response_code(403);
        AccessControl::renderForbiddenPage($authUser);
    }
}

$editSection = null;
if ($canManageOrg && isset($_GET['edit']) && $_GET['edit'] !== '') {
    $editId = Validator::validateOptionalPositiveInt($_GET['edit'], 'Section ID');
    $editSection = $editId !== null ? WorkspaceScopeService::getScopedCourtSection($pdo, $courtId, $editId) : null;
    if ($editSection === null) {
        http_response_code(403);
        AccessControl::renderForbiddenPage($authUser);
    }
}

$sectionTypes = OrganisationService::listCourtSectionTypes($pdo);
$sectionsPage = WorkspaceScopeService::listCourtSectionsPaginated($pdo, $courtId, $search, $statusFilter, $page, 15);
$viewTables = $viewSection !== null
    ? WorkspaceScopeService::listCourtTablesPaginated($pdo, $courtId, (int) $viewSection['section_id'], '', '', 1, 50)['rows']
    : [];
$viewStaff = $viewSection !== null
    ? OrganisationService::listAssignedEmployeesForSectionOrTable($pdo, (int) $viewSection['section_id'])
    : [];

$buildPageUrl = static function (int $targetPage) use ($search, $statusFilter): string {
    return '/court/sections/index.php?' . http_build_query([
        'search' => $search,
        'status' => $statusFilter,
        'page'   => $targetPage,
    ]);
};

WorkspaceLayout::begin('Court Sections', 'sections', $authUser, WorkspaceNav::courtNav($authUser), [
    ['label' => 'Court Sections', 'href' => null],
]);
?>
<div class="page-header">
    <div>
        <h1 class="page-title">Court Sections &mdash; <?= e($active['court_name']) ?></h1>
        <p class="page-subtitle">
            Manage and monitor sections within your assigned court.
        </p>
    </div>
</div>

<?php if ($error !== ''): ?>
    <div class="alert alert-error" role="alert"><?= e($error) ?></div>
<?php endif; ?>

<?php if ($viewSection !== null): ?>
    <section class="panel" aria-labelledby="court-sec-detail-title">
        <div class="panel-header">
            <h2 class="panel-title" id="court-sec-detail-title">
                <?= e($viewSection['section_name']) ?> (<?= e($viewSection['section_code']) ?>)
            </h2>
            <a class="btn btn-secondary btn-sm" href="/court/sections/index.php">Close Details</a>
        </div>
        <div class="panel-body">
            <p class="form-help" style="margin-bottom: 14px;">
                Type: <strong><?= e($viewSection['type_name']) ?></strong> &middot;
                Status: <strong><?= $viewSection['is_active'] ? 'Active' : 'Inactive' ?></strong>
            </p>
            <div class="two-col-panels">
                <div>
                    <h3 class="panel-title" style="margin-bottom: 10px;">Physical Work Tables (<?= e(count($viewTables)) ?>)</h3>
                    <?php if (count($viewTables) === 0): ?>
                        <p class="form-help">No physical work tables in this section.</p>
                    <?php else: ?>
                        <table class="data-table">
                            <thead><tr><th>Code</th><th>Name</th><th>Status</th></tr></thead>
                            <tbody>
                                <?php foreach ($viewTables as $t): ?>
                                    <tr>
                                        <td class="mono"><?= e($t['table_code']) ?></td>
                                        <td><?= e($t['table_name']) ?></td>
                                        <td><span class="badge <?= $t['is_active'] ? 'badge-active' : 'badge-inactive' ?>"><?= $t['is_active'] ? 'Active' : 'Inactive' ?></span></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>
                </div>
                <div>
                    <h3 class="panel-title" style="margin-bottom: 10px;">Assigned Section Staff (<?= e(count($viewStaff)) ?>)</h3>
                    <?php if (count($viewStaff) === 0): ?>
                        <p class="form-help">No staff assigned to this section.</p>
                    <?php else: ?>
                        <table class="data-table">
                            <thead><tr><th>Name</th><th>Role</th><th>Work Table</th></tr></thead>
                            <tbody>
                                <?php foreach ($viewStaff as $st): ?>
                                    <tr>
                                        <td><?= e($st['full_name']) ?> <span class="form-help mono">(<?= e($st['username']) ?>)</span></td>
                                        <td><?= e($st['role_name']) ?></td>
                                        <td><?= e($st['table_name'] ?? 'Section-Wide') ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </section>
<?php endif; ?>

<?php if ($canManageOrg): ?>
    <section class="panel" aria-labelledby="court-sec-form-title">
        <div class="panel-header">
            <h2 class="panel-title" id="court-sec-form-title">
                <?= $editSection !== null ? 'Edit Section' : 'Add Section to ' . $active['court_name'] ?>
            </h2>
            <?php if ($editSection !== null): ?>
                <a class="btn btn-secondary btn-sm" href="/court/sections/index.php">Cancel Edit</a>
            <?php endif; ?>
        </div>
        <div class="panel-body">
            <form method="post" action="/court/sections/index.php" class="form-grid">
                <?= SessionManager::csrfField() ?>
                <input type="hidden" name="action" value="<?= $editSection !== null ? 'update_section' : 'create_section' ?>">
                <?php if ($editSection !== null): ?>
                    <input type="hidden" name="section_id" value="<?= e($editSection['section_id']) ?>">
                <?php endif; ?>

                <div class="form-field">
                    <label class="form-label" for="section_type_id">Section Type <span class="form-required">*</span></label>
                    <select class="form-select" id="section_type_id" name="section_type_id" required>
                        <option value="">Select Section Type</option>
                        <?php foreach ($sectionTypes as $st): ?>
                            <option value="<?= e($st['section_type_id']) ?>"
                                <?= ($editSection !== null && (int) $editSection['section_type_id'] === (int) $st['section_type_id']) ? 'selected' : '' ?>>
                                <?= e($st['type_name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-field">
                    <label class="form-label" for="section_code">Section Code <span class="form-required">*</span></label>
                    <input class="form-input" type="text" id="section_code" name="section_code" maxlength="50" required
                           value="<?= e($editSection['section_code'] ?? '') ?>">
                </div>

                <div class="form-field form-field-full">
                    <label class="form-label" for="section_name">Section Name <span class="form-required">*</span></label>
                    <input class="form-input" type="text" id="section_name" name="section_name" maxlength="120" required
                           value="<?= e($editSection['section_name'] ?? '') ?>">
                </div>

                <div class="form-field-full">
                    <button type="submit" class="btn btn-primary">
                        <?= $editSection !== null ? 'Save Section Changes' : 'Add Section' ?>
                    </button>
                </div>
            </form>
        </div>
    </section>
<?php endif; ?>

<section class="panel" aria-labelledby="court-sec-list-title">
    <div class="panel-header">
        <h2 class="panel-title" id="court-sec-list-title">Court Sections (<?= e($sectionsPage['total']) ?>)</h2>
    </div>
    <div class="panel-body">
        <form method="get" action="/court/sections/index.php" class="filter-bar">
            <div class="form-field">
                <label class="form-label" for="search">Search</label>
                <input class="form-input" type="text" id="search" name="search" value="<?= e($search) ?>" placeholder="Section code, name, or type...">
            </div>
            <div class="form-field">
                <label class="form-label" for="status">Status</label>
                <select class="form-select" id="status" name="status">
                    <option value="">All Statuses</option>
                    <option value="active" <?= $statusFilter === 'active' ? 'selected' : '' ?>>Active</option>
                    <option value="inactive" <?= $statusFilter === 'inactive' ? 'selected' : '' ?>>Inactive</option>
                </select>
            </div>
            <div class="table-actions">
                <button type="submit" class="btn btn-primary">Filter</button>
                <a class="btn btn-secondary" href="/court/sections/index.php">Reset</a>
            </div>
        </form>

        <?php if (count($sectionsPage['rows']) === 0): ?>
            <div class="empty-state">
                <p class="empty-state-title">No sections found</p>
                <p>No sections match your current filters within this court.</p>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Code</th>
                            <th>Section Name</th>
                            <th>Type</th>
                            <th>Work Tables</th>
                            <th>Staff</th>
                            <th>Status</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($sectionsPage['rows'] as $sec): ?>
                            <tr>
                                <td class="mono"><?= e($sec['section_code']) ?></td>
                                <td><strong><?= e($sec['section_name']) ?></strong></td>
                                <td><?= e($sec['type_name']) ?></td>
                                <td><?= e($sec['table_count']) ?></td>
                                <td><?= e($sec['active_assignments']) ?></td>
                                <td>
                                    <span class="badge <?= $sec['is_active'] ? 'badge-active' : 'badge-inactive' ?>">
                                        <?= $sec['is_active'] ? 'Active' : 'Inactive' ?>
                                    </span>
                                </td>
                                <td>
                                    <div class="table-actions">
                                        <a class="btn btn-secondary btn-sm" href="/court/sections/index.php?view=<?= e($sec['section_id']) ?>">Inspect</a>
                                        <?php if ($canManageOrg): ?>
                                            <a class="btn btn-secondary btn-sm" href="/court/sections/index.php?edit=<?= e($sec['section_id']) ?>">Edit</a>
                                            <form method="post" action="/court/sections/index.php"
                                                  data-confirm="<?= e($sec['is_active'] ? 'Deactivate ' . $sec['section_name'] . '?' : 'Activate ' . $sec['section_name'] . '?') ?>">
                                                <?= SessionManager::csrfField() ?>
                                                <input type="hidden" name="action" value="toggle_section_status">
                                                <input type="hidden" name="section_id" value="<?= e($sec['section_id']) ?>">
                                                <input type="hidden" name="target_status" value="<?= $sec['is_active'] ? '0' : '1' ?>">
                                                <button type="submit" class="btn btn-sm <?= $sec['is_active'] ? 'btn-danger-outline' : 'btn-primary' ?>">
                                                    <?= $sec['is_active'] ? 'Deactivate' : 'Activate' ?>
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
                <span>Page <?= e($sectionsPage['page']) ?> of <?= e($sectionsPage['total_pages']) ?> (<?= e($sectionsPage['total']) ?> total)</span>
                <div class="pagination-links">
                    <?php if ($sectionsPage['page'] > 1): ?>
                        <a class="btn btn-secondary btn-sm" href="<?= e($buildPageUrl($sectionsPage['page'] - 1)) ?>">&larr; Previous</a>
                    <?php endif; ?>
                    <?php if ($sectionsPage['page'] < $sectionsPage['total_pages']): ?>
                        <a class="btn btn-secondary btn-sm" href="<?= e($buildPageUrl($sectionsPage['page'] + 1)) ?>">Next &rarr;</a>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>
    </div>
</section>
<?php
WorkspaceLayout::end();

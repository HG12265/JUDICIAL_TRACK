<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once dirname(__DIR__, 2) . '/includes/auth/SessionManager.php';
require_once dirname(__DIR__, 2) . '/includes/validation/Validator.php';
require_once dirname(__DIR__, 2) . '/includes/services/AuditService.php';
require_once dirname(__DIR__, 2) . '/includes/auth/AuthService.php';
require_once dirname(__DIR__, 2) . '/includes/middleware/AccessControl.php';
require_once dirname(__DIR__, 2) . '/includes/services/OrganisationService.php';
require_once dirname(__DIR__, 2) . '/includes/layout/AdminLayout.php';

jt_send_security_headers();
$pdo = jt_db();
$authUser = AccessControl::requireSuperAdmin($pdo);

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    AccessControl::verifyCsrfOrAbort();
    $action = (string) ($_POST['action'] ?? '');

    try {
        if ($action === 'create_table') {
            OrganisationService::createTable($pdo, $_POST, (int) $authUser['user_id'], jt_client_ip());
            SessionManager::setFlash('success', 'Physical work table created successfully.');
            jt_redirect('/admin/tables/index.php');
        } elseif ($action === 'update_table') {
            $tableId = Validator::validatePositiveInt($_POST['table_id'] ?? null, 'Table ID');
            OrganisationService::updateTable($pdo, $tableId, $_POST, (int) $authUser['user_id'], jt_client_ip());
            SessionManager::setFlash('success', 'Physical work table updated successfully.');
            jt_redirect('/admin/tables/index.php');
        } elseif ($action === 'toggle_table_status') {
            $tableId = Validator::validatePositiveInt($_POST['table_id'] ?? null, 'Table ID');
            $targetActive = ($_POST['target_status'] ?? '') === '1';
            OrganisationService::setTableActive($pdo, $tableId, $targetActive, (int) $authUser['user_id'], jt_client_ip());
            SessionManager::setFlash('success', $targetActive ? 'Work table activated.' : 'Work table deactivated.');
            jt_redirect('/admin/tables/index.php');
        }
    } catch (Throwable $e) {
        $error = $e instanceof InvalidArgumentException || $e instanceof RuntimeException
            ? $e->getMessage()
            : 'Unable to complete physical work table operation.';
    }
}

$filterCourtId = Validator::validateOptionalPositiveInt($_GET['court_id'] ?? null, 'Court');
$filterSectionId = Validator::validateOptionalPositiveInt($_GET['section_id'] ?? null, 'Section');
$search = Validator::cleanString($_GET['search'] ?? '', 100);
$statusFilter = Validator::cleanString($_GET['status'] ?? '', 20);
$editId = isset($_GET['edit']) ? (int) $_GET['edit'] : 0;
$viewId = isset($_GET['view']) ? (int) $_GET['view'] : 0;

$courts = OrganisationService::listCourts($pdo);
$courtSections = OrganisationService::listSections($pdo, null, '', '', true);
$tables = OrganisationService::listTables($pdo, $filterCourtId, $filterSectionId, $search, $statusFilter);
$editTable = $editId > 0 ? OrganisationService::getTable($pdo, $editId) : null;
$viewTable = $viewId > 0 ? OrganisationService::getTable($pdo, $viewId) : null;
$viewEmployees = $viewTable !== null ? OrganisationService::listAssignedEmployeesForSectionOrTable($pdo, null, (int) $viewTable['table_id']) : [];

AdminLayout::begin('Physical Work Tables', 'tables', $authUser, [
    ['label' => 'Organisation Management', 'href' => null],
    ['label' => 'Physical Work Tables', 'href' => null],
]);
?>
<div class="page-header">
    <div>
        <h1 class="page-title">Physical Work Table Management</h1>
        <p class="page-subtitle">
            Manage physical operational desks within court sections. Dependent selection prevents invalid court-section pairings.
        </p>
    </div>
</div>

<?php if ($error !== ''): ?>
    <div class="alert alert-error" role="alert"><?= e($error) ?></div>
<?php endif; ?>

<?php if ($viewTable !== null): ?>
    <section class="panel" aria-labelledby="table-detail-title">
        <div class="panel-header">
            <h2 class="panel-title" id="table-detail-title">
                <?= e($viewTable['table_name']) ?> (<?= e($viewTable['table_code']) ?>) &mdash; Assigned Staff
            </h2>
            <a class="btn btn-secondary btn-sm" href="/admin/tables/index.php">Close</a>
        </div>
        <div class="panel-body">
            <?php if (count($viewEmployees) === 0): ?>
                <p class="form-help">No staff currently assigned to this physical work table.</p>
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

<section class="panel" aria-labelledby="table-form-title">
    <div class="panel-header">
        <h2 class="panel-title" id="table-form-title">
            <?= $editTable !== null ? 'Edit Physical Work Table' : 'Add Physical Work Table' ?>
        </h2>
        <?php if ($editTable !== null): ?>
            <a class="btn btn-secondary btn-sm" href="/admin/tables/index.php">Cancel Edit</a>
        <?php endif; ?>
    </div>
    <div class="panel-body">
        <?php if ($editTable === null && count($courtSections) === 0): ?>
            <div class="alert alert-warning">
                Create a court section in <a href="/admin/sections/index.php"><strong>Section Management</strong></a> first (or manage Common Filing tables in <a href="/admin/common-filing/index.php"><strong>Common Filing Section</strong></a>).
            </div>
        <?php else: ?>
            <form method="post" action="/admin/tables/index.php" class="form-grid" data-dependent-hierarchy>
                <?= SessionManager::csrfField() ?>
                <input type="hidden" name="action" value="<?= $editTable !== null ? 'update_table' : 'create_table' ?>">
                <?php if ($editTable !== null): ?>
                    <input type="hidden" name="table_id" value="<?= e($editTable['table_id']) ?>">
                <?php endif; ?>

                <?php if ($editTable === null): ?>
                    <div class="form-field">
                        <label class="form-label" for="court_id">Court <span class="form-required">*</span></label>
                        <select class="form-select" id="court_id" name="court_id" data-court-select required>
                            <option value="">Select Court</option>
                            <?php foreach ($courts as $court): ?>
                                <option value="<?= e($court['court_id']) ?>">
                                    <?= e($court['court_name']) ?> (<?= e($court['court_code']) ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="form-field">
                        <label class="form-label" for="section_id">Section <span class="form-required">*</span></label>
                        <select class="form-select" id="section_id" name="section_id" data-section-select required>
                            <option value="">Select Section</option>
                            <?php foreach ($courtSections as $sec): ?>
                                <option value="<?= e($sec['section_id']) ?>" data-court-id="<?= e($sec['court_id'] ?? '') ?>">
                                    <?= e($sec['section_name']) ?> (<?= e($sec['section_code']) ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                <?php else: ?>
                    <div class="form-field">
                        <label class="form-label">Court &amp; Section</label>
                        <input class="form-input" type="text" disabled
                               value="<?= e(($editTable['court_name'] ?? 'District Common Filing') . ' — ' . $editTable['section_name']) ?>">
                    </div>
                <?php endif; ?>

                <div class="form-field">
                    <label class="form-label" for="table_code">Work Table Code <span class="form-required">*</span></label>
                    <input class="form-input" type="text" id="table_code" name="table_code" maxlength="50" required
                           value="<?= e($editTable['table_code'] ?? '') ?>" placeholder="e.g. TBL-BENCH-01">
                </div>

                <div class="form-field">
                    <label class="form-label" for="table_name">Work Table Name <span class="form-required">*</span></label>
                    <input class="form-input" type="text" id="table_name" name="table_name" maxlength="120" required
                           value="<?= e($editTable['table_name'] ?? '') ?>" placeholder="e.g. Bench Clerk Table 01">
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

<section class="panel" aria-labelledby="tables-list-title">
    <div class="panel-header">
        <h2 class="panel-title" id="tables-list-title">Configured Physical Work Tables (<?= e(count($tables)) ?>)</h2>
    </div>
    <div class="panel-body">
        <form method="get" action="/admin/tables/index.php" class="filter-bar" data-dependent-hierarchy>
            <div class="form-field">
                <label class="form-label" for="filter_court">Court</label>
                <select class="form-select" id="filter_court" name="court_id" data-court-select>
                    <option value="">All Courts</option>
                    <?php foreach ($courts as $court): ?>
                        <option value="<?= e($court['court_id']) ?>" <?= $filterCourtId === (int) $court['court_id'] ? 'selected' : '' ?>>
                            <?= e($court['court_name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-field">
                <label class="form-label" for="filter_section">Section</label>
                <select class="form-select" id="filter_section" name="section_id" data-section-select>
                    <option value="">All Sections</option>
                    <?php foreach ($courtSections as $sec): ?>
                        <option value="<?= e($sec['section_id']) ?>" data-court-id="<?= e($sec['court_id'] ?? '') ?>"
                            <?= $filterSectionId === (int) $sec['section_id'] ? 'selected' : '' ?>>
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
                <a class="btn btn-secondary" href="/admin/tables/index.php">Reset</a>
            </div>
        </form>

        <?php if (count($tables) === 0): ?>
            <div class="empty-state">
                <p class="empty-state-title">No physical work tables found</p>
                <p>Select a court and section above to register physical work tables.</p>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Court / Scope</th>
                            <th>Section</th>
                            <th>Table Code</th>
                            <th>Table Name</th>
                            <th>Assigned Staff</th>
                            <th>Status</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($tables as $tbl): ?>
                            <tr>
                                <td><?= e($tbl['court_name'] ?? 'District Common Filing') ?></td>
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
                                        <a class="btn btn-secondary btn-sm" href="/admin/tables/index.php?view=<?= e($tbl['table_id']) ?>">Staff</a>
                                        <a class="btn btn-secondary btn-sm" href="/admin/tables/index.php?edit=<?= e($tbl['table_id']) ?>">Edit</a>
                                        <form method="post" action="/admin/tables/index.php"
                                              data-confirm="<?= e($tbl['is_active'] ? 'Deactivate work table ' . $tbl['table_name'] . '?' : 'Activate work table ' . $tbl['table_name'] . '?') ?>">
                                            <?= SessionManager::csrfField() ?>
                                            <input type="hidden" name="action" value="toggle_table_status">
                                            <input type="hidden" name="table_id" value="<?= e($tbl['table_id']) ?>">
                                            <input type="hidden" name="target_status" value="<?= $tbl['is_active'] ? '0' : '1' ?>">
                                            <button type="submit" class="btn btn-sm <?= $tbl['is_active'] ? 'btn-danger-outline' : 'btn-primary' ?>">
                                                <?= $tbl['is_active'] ? 'Deactivate' : 'Activate' ?>
                                            </button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</section>
<?php
AdminLayout::end();

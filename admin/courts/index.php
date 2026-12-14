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
        if ($action === 'create_court') {
            OrganisationService::createCourt($pdo, $_POST, (int) $authUser['user_id'], jt_client_ip());
            SessionManager::setFlash('success', 'Court configured successfully.');
            jt_redirect('/admin/courts/index.php');
        } elseif ($action === 'update_court') {
            $courtId = Validator::validatePositiveInt($_POST['court_id'] ?? null, 'Court ID');
            OrganisationService::updateCourt($pdo, $courtId, $_POST, (int) $authUser['user_id'], jt_client_ip());
            SessionManager::setFlash('success', 'Court details updated successfully.');
            jt_redirect('/admin/courts/index.php');
        } elseif ($action === 'toggle_court_status') {
            $courtId = Validator::validatePositiveInt($_POST['court_id'] ?? null, 'Court ID');
            $targetActive = ($_POST['target_status'] ?? '') === '1';
            OrganisationService::setCourtActive($pdo, $courtId, $targetActive, (int) $authUser['user_id'], jt_client_ip());
            SessionManager::setFlash('success', $targetActive ? 'Court activated.' : 'Court deactivated.');
            jt_redirect('/admin/courts/index.php');
        }
    } catch (Throwable $e) {
        $error = $e instanceof InvalidArgumentException || $e instanceof RuntimeException
            ? $e->getMessage()
            : 'Unable to complete court operation.';
    }
}

$search = Validator::cleanString($_GET['search'] ?? '', 100);
$statusFilter = Validator::cleanString($_GET['status'] ?? '', 20);
$editId = isset($_GET['edit']) ? (int) $_GET['edit'] : 0;
$viewId = isset($_GET['view']) ? (int) $_GET['view'] : 0;

$courts = OrganisationService::listCourts($pdo, $search, $statusFilter);
$editCourt = $editId > 0 ? OrganisationService::getCourt($pdo, $editId) : null;
$viewCourt = $viewId > 0 ? OrganisationService::getCourt($pdo, $viewId) : null;
$viewSections = $viewCourt !== null ? OrganisationService::listSections($pdo, (int) $viewCourt['court_id']) : [];
$viewTables = $viewCourt !== null ? OrganisationService::listTables($pdo, (int) $viewCourt['court_id']) : [];

$nextOrder = min(100, count($courts) + 1);

AdminLayout::begin('Court Management', 'courts', $authUser, [
    ['label' => 'Organisation Management', 'href' => null],
    ['label' => 'Courts', 'href' => null],
]);
?>
<div class="page-header">
    <div>
        <h1 class="page-title">Court Management</h1>
        <p class="page-subtitle">
            Configure official Salem District Judiciary courts (capacity: <?= e(OrganisationService::MAX_COURTS) ?> courts).
        </p>
    </div>
</div>

<?php if ($error !== ''): ?>
    <div class="alert alert-error" role="alert"><?= e($error) ?></div>
<?php endif; ?>

<?php if ($viewCourt !== null): ?>
    <section class="panel" aria-labelledby="court-detail-heading">
        <div class="panel-header">
            <h2 class="panel-title" id="court-detail-heading">
                <?= e($viewCourt['court_name']) ?> (<?= e($viewCourt['court_code']) ?>)
            </h2>
            <a class="btn btn-secondary btn-sm" href="/admin/courts/index.php">Close Details</a>
        </div>
        <div class="panel-body">
            <p class="form-help">
                Category: <strong><?= e($viewCourt['court_category']) ?></strong> &middot;
                Display Order: <strong><?= e($viewCourt['display_order']) ?></strong> &middot;
                Status: <strong><?= $viewCourt['is_active'] ? 'Active' : 'Inactive' ?></strong>
            </p>
            <div class="two-col-panels" style="margin-top: 16px;">
                <div>
                    <h3 class="panel-title" style="margin-bottom: 10px;">Court Sections (<?= e(count($viewSections)) ?>)</h3>
                    <?php if (count($viewSections) === 0): ?>
                        <p class="form-help">No sections configured for this court yet.</p>
                    <?php else: ?>
                        <table class="data-table">
                            <thead><tr><th>Code</th><th>Name</th><th>Type</th><th>Status</th></tr></thead>
                            <tbody>
                                <?php foreach ($viewSections as $sec): ?>
                                    <tr>
                                        <td class="mono"><?= e($sec['section_code']) ?></td>
                                        <td><?= e($sec['section_name']) ?></td>
                                        <td><?= e($sec['type_name']) ?></td>
                                        <td><span class="badge <?= $sec['is_active'] ? 'badge-active' : 'badge-inactive' ?>"><?= $sec['is_active'] ? 'Active' : 'Inactive' ?></span></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>
                </div>
                <div>
                    <h3 class="panel-title" style="margin-bottom: 10px;">Physical Work Tables (<?= e(count($viewTables)) ?>)</h3>
                    <?php if (count($viewTables) === 0): ?>
                        <p class="form-help">No physical work tables configured for this court yet.</p>
                    <?php else: ?>
                        <table class="data-table">
                            <thead><tr><th>Code</th><th>Table Name</th><th>Section</th><th>Status</th></tr></thead>
                            <tbody>
                                <?php foreach ($viewTables as $tbl): ?>
                                    <tr>
                                        <td class="mono"><?= e($tbl['table_code']) ?></td>
                                        <td><?= e($tbl['table_name']) ?></td>
                                        <td><?= e($tbl['section_name']) ?></td>
                                        <td><span class="badge <?= $tbl['is_active'] ? 'badge-active' : 'badge-inactive' ?>"><?= $tbl['is_active'] ? 'Active' : 'Inactive' ?></span></td>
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

<section class="panel" aria-labelledby="court-form-heading">
    <div class="panel-header">
        <h2 class="panel-title" id="court-form-heading">
            <?= $editCourt !== null ? 'Edit Court Details' : 'Add Official Court' ?>
        </h2>
        <?php if ($editCourt !== null): ?>
            <a class="btn btn-secondary btn-sm" href="/admin/courts/index.php">Cancel Edit</a>
        <?php endif; ?>
    </div>
    <div class="panel-body">
        <form method="post" action="/admin/courts/index.php" class="form-grid">
            <?= SessionManager::csrfField() ?>
            <input type="hidden" name="action" value="<?= $editCourt !== null ? 'update_court' : 'create_court' ?>">
            <?php if ($editCourt !== null): ?>
                <input type="hidden" name="court_id" value="<?= e($editCourt['court_id']) ?>">
            <?php endif; ?>

            <div class="form-field">
                <label class="form-label" for="court_code">Court Code <span class="form-required">*</span></label>
                <input class="form-input" type="text" id="court_code" name="court_code" maxlength="30" required
                       value="<?= e($editCourt['court_code'] ?? '') ?>" placeholder="e.g. SLM-CRT-01">
                <span class="form-help">Uppercase letters, digits, hyphens, or underscores.</span>
            </div>

            <div class="form-field">
                <label class="form-label" for="court_name">Official Court Name <span class="form-required">*</span></label>
                <input class="form-input" type="text" id="court_name" name="court_name" maxlength="150" required
                       value="<?= e($editCourt['court_name'] ?? '') ?>">
            </div>

            <div class="form-field">
                <label class="form-label" for="court_category">Court Category <span class="form-required">*</span></label>
                <input class="form-input" type="text" id="court_category" name="court_category" maxlength="50" required
                       value="<?= e($editCourt['court_category'] ?? 'DISTRICT_COURT') ?>">
            </div>

            <div class="form-field">
                <label class="form-label" for="display_order">Display Order <span class="form-required">*</span></label>
                <input class="form-input" type="number" id="display_order" name="display_order" min="1" max="100" required
                       value="<?= e($editCourt['display_order'] ?? $nextOrder) ?>">
            </div>

            <div class="form-field-full">
                <button type="submit" class="btn btn-primary">
                    <?= $editCourt !== null ? 'Save Court Changes' : 'Add Court' ?>
                </button>
            </div>
        </form>
    </div>
</section>

<section class="panel" aria-labelledby="courts-list-heading">
    <div class="panel-header">
        <h2 class="panel-title" id="courts-list-heading">Configured Courts (<?= e(count($courts)) ?>)</h2>
    </div>
    <div class="panel-body">
        <form method="get" action="/admin/courts/index.php" class="filter-bar">
            <div class="form-field">
                <label class="form-label" for="search">Search</label>
                <input class="form-input" type="text" id="search" name="search" value="<?= e($search) ?>" placeholder="Code, name, or category...">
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
                <a class="btn btn-secondary" href="/admin/courts/index.php">Reset</a>
            </div>
        </form>

        <?php if (count($courts) === 0): ?>
            <div class="empty-state">
                <p class="empty-state-title">No matching courts found</p>
                <p>Add official courts above or adjust your search filters.</p>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Order</th>
                            <th>Code</th>
                            <th>Court Name</th>
                            <th>Category</th>
                            <th>Sections</th>
                            <th>Tables</th>
                            <th>Status</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($courts as $court): ?>
                            <tr>
                                <td><?= e($court['display_order']) ?></td>
                                <td class="mono"><?= e($court['court_code']) ?></td>
                                <td><strong><?= e($court['court_name']) ?></strong></td>
                                <td><?= e($court['court_category']) ?></td>
                                <td><?= e($court['section_count']) ?></td>
                                <td><?= e($court['table_count']) ?></td>
                                <td>
                                    <span class="badge <?= $court['is_active'] ? 'badge-active' : 'badge-inactive' ?>">
                                        <?= $court['is_active'] ? 'Active' : 'Inactive' ?>
                                    </span>
                                </td>
                                <td>
                                    <div class="table-actions">
                                        <a class="btn btn-secondary btn-sm" href="/admin/courts/index.php?view=<?= e($court['court_id']) ?>">Inspect</a>
                                        <a class="btn btn-secondary btn-sm" href="/admin/courts/index.php?edit=<?= e($court['court_id']) ?>">Edit</a>
                                        <form method="post" action="/admin/courts/index.php"
                                              data-confirm="<?= e($court['is_active'] ? 'Deactivate ' . $court['court_name'] . '?' : 'Activate ' . $court['court_name'] . '?') ?>">
                                            <?= SessionManager::csrfField() ?>
                                            <input type="hidden" name="action" value="toggle_court_status">
                                            <input type="hidden" name="court_id" value="<?= e($court['court_id']) ?>">
                                            <input type="hidden" name="target_status" value="<?= $court['is_active'] ? '0' : '1' ?>">
                                            <button type="submit" class="btn btn-sm <?= $court['is_active'] ? 'btn-danger-outline' : 'btn-primary' ?>">
                                                <?= $court['is_active'] ? 'Deactivate' : 'Activate' ?>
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

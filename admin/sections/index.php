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
        if ($action === 'create_section') {
            OrganisationService::createSection($pdo, $_POST, (int) $authUser['user_id'], jt_client_ip());
            SessionManager::setFlash('success', 'Court section created successfully.');
            jt_redirect('/admin/sections/index.php');
        } elseif ($action === 'update_section') {
            $sectionId = Validator::validatePositiveInt($_POST['section_id'] ?? null, 'Section ID');
            OrganisationService::updateSection($pdo, $sectionId, $_POST, (int) $authUser['user_id'], jt_client_ip());
            SessionManager::setFlash('success', 'Court section updated successfully.');
            jt_redirect('/admin/sections/index.php');
        } elseif ($action === 'toggle_section_status') {
            $sectionId = Validator::validatePositiveInt($_POST['section_id'] ?? null, 'Section ID');
            $targetActive = ($_POST['target_status'] ?? '') === '1';
            OrganisationService::setSectionActive($pdo, $sectionId, $targetActive, (int) $authUser['user_id'], jt_client_ip());
            SessionManager::setFlash('success', $targetActive ? 'Section activated.' : 'Section deactivated.');
            jt_redirect('/admin/sections/index.php');
        }
    } catch (Throwable $e) {
        $error = $e instanceof InvalidArgumentException || $e instanceof RuntimeException
            ? $e->getMessage()
            : 'Unable to complete section operation.';
    }
}

$filterCourtId = Validator::validateOptionalPositiveInt($_GET['court_id'] ?? null, 'Court');
$search = Validator::cleanString($_GET['search'] ?? '', 100);
$statusFilter = Validator::cleanString($_GET['status'] ?? '', 20);
$editId = isset($_GET['edit']) ? (int) $_GET['edit'] : 0;
$viewId = isset($_GET['view']) ? (int) $_GET['view'] : 0;

$courts = OrganisationService::listCourts($pdo);
$sectionTypes = OrganisationService::listCourtSectionTypes($pdo);
$sections = OrganisationService::listSections($pdo, $filterCourtId, $search, $statusFilter, true);
$editSection = $editId > 0 ? OrganisationService::getSection($pdo, $editId) : null;
if ($editSection !== null && $editSection['scope_level'] !== 'COURT') {
    $editSection = null;
}
$viewSection = $viewId > 0 ? OrganisationService::getSection($pdo, $viewId) : null;
$viewTables = $viewSection !== null ? OrganisationService::listTables($pdo, null, (int) $viewSection['section_id']) : [];
$viewStaff = $viewSection !== null ? OrganisationService::listAssignedEmployeesForSectionOrTable($pdo, (int) $viewSection['section_id']) : [];

AdminLayout::begin('Section Management', 'sections', $authUser, [
    ['label' => 'Organisation Management', 'href' => null],
    ['label' => 'Sections', 'href' => null],
]);
?>
<div class="page-header">
    <div>
        <h1 class="page-title">Court Section Management</h1>
        <p class="page-subtitle">
            Manage court-specific sections. The single district-level Common Filing Section is managed separately.
        </p>
    </div>
    <a class="btn btn-secondary btn-sm" href="/admin/common-filing/index.php">Go to Common Filing Section</a>
</div>

<?php if ($error !== ''): ?>
    <div class="alert alert-error" role="alert"><?= e($error) ?></div>
<?php endif; ?>

<?php if ($viewSection !== null): ?>
    <section class="panel" aria-labelledby="sec-detail-title">
        <div class="panel-header">
            <h2 class="panel-title" id="sec-detail-title">
                <?= e($viewSection['section_name']) ?> &mdash; <?= e($viewSection['court_name'] ?? 'District') ?>
            </h2>
            <a class="btn btn-secondary btn-sm" href="/admin/sections/index.php">Close Details</a>
        </div>
        <div class="panel-body">
            <div class="two-col-panels">
                <div>
                    <h3 class="panel-title" style="margin-bottom: 10px;">Physical Work Tables (<?= e(count($viewTables)) ?>)</h3>
                    <?php if (count($viewTables) === 0): ?>
                        <p class="form-help">No physical work tables created under this section.</p>
                    <?php else: ?>
                        <table class="data-table">
                            <thead><tr><th>Code</th><th>Table Name</th><th>Status</th></tr></thead>
                            <tbody>
                                <?php foreach ($viewTables as $tbl): ?>
                                    <tr>
                                        <td class="mono"><?= e($tbl['table_code']) ?></td>
                                        <td><?= e($tbl['table_name']) ?></td>
                                        <td><span class="badge <?= $tbl['is_active'] ? 'badge-active' : 'badge-inactive' ?>"><?= $tbl['is_active'] ? 'Active' : 'Inactive' ?></span></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>
                </div>
                <div>
                    <h3 class="panel-title" style="margin-bottom: 10px;">Assigned Staff (<?= e(count($viewStaff)) ?>)</h3>
                    <?php if (count($viewStaff) === 0): ?>
                        <p class="form-help">No active staff assigned to this section.</p>
                    <?php else: ?>
                        <table class="data-table">
                            <thead><tr><th>Name</th><th>Role</th><th>Table</th></tr></thead>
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

<section class="panel" aria-labelledby="section-form-title">
    <div class="panel-header">
        <h2 class="panel-title" id="section-form-title">
            <?= $editSection !== null ? 'Edit Court Section' : 'Add Court Section' ?>
        </h2>
        <?php if ($editSection !== null): ?>
            <a class="btn btn-secondary btn-sm" href="/admin/sections/index.php">Cancel Edit</a>
        <?php endif; ?>
    </div>
    <div class="panel-body">
        <?php if (count($courts) === 0): ?>
            <div class="alert alert-warning">Configure at least one court in <a href="/admin/courts/index.php"><strong>Court Management</strong></a> before creating court sections.</div>
        <?php else: ?>
            <form method="post" action="/admin/sections/index.php" class="form-grid">
                <?= SessionManager::csrfField() ?>
                <input type="hidden" name="action" value="<?= $editSection !== null ? 'update_section' : 'create_section' ?>">
                <?php if ($editSection !== null): ?>
                    <input type="hidden" name="section_id" value="<?= e($editSection['section_id']) ?>">
                <?php endif; ?>

                <div class="form-field">
                    <label class="form-label" for="court_id">Court <span class="form-required">*</span></label>
                    <select class="form-select" id="court_id" name="court_id" <?= $editSection !== null ? 'disabled' : 'required' ?>>
                        <option value="">Select Court</option>
                        <?php foreach ($courts as $court): ?>
                            <option value="<?= e($court['court_id']) ?>"
                                <?= ($editSection !== null && (int) $editSection['court_id'] === (int) $court['court_id']) ? 'selected' : '' ?>>
                                <?= e($court['court_name']) ?> (<?= e($court['court_code']) ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-field">
                    <label class="form-label" for="section_type_id">Section Type <span class="form-required">*</span></label>
                    <select class="form-select" id="section_type_id" name="section_type_id" required>
                        <option value="">Select Section Type</option>
                        <?php foreach ($sectionTypes as $st): ?>
                            <option value="<?= e($st['section_type_id']) ?>"
                                    data-type-code="<?= e($st['type_code']) ?>"
                                <?= ($editSection !== null && (int) $editSection['section_type_id'] === (int) $st['section_type_id']) ? 'selected' : '' ?>>
                                <?= e($st['type_name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-field" id="steno_division_field" style="<?= ($editSection !== null && ($editSection['type_code'] ?? '') === 'STENO') ? '' : 'display:none;' ?>">
                    <label class="form-label" for="steno_division">Steno Division</label>
                    <select class="form-select" id="steno_division" name="steno_division">
                        <option value="">Select Division (Civil / Crime)</option>
                        <option value="CIVIL" <?= ($editSection !== null && ($editSection['steno_division'] ?? '') === 'CIVIL') ? 'selected' : '' ?>>Civil Steno &mdash; Civil Judgement</option>
                        <option value="CRIME" <?= ($editSection !== null && ($editSection['steno_division'] ?? '') === 'CRIME') ? 'selected' : '' ?>>Crime Steno &mdash; Criminal Questioning / Judgement</option>
                    </select>
                    <span class="form-help">Optional division classification for separate Civil and Crime Steno sections within a court.</span>
                </div>

                <div class="form-field">
                    <label class="form-label" for="section_code">Section Code <span class="form-required">*</span></label>
                    <input class="form-input" type="text" id="section_code" name="section_code" maxlength="50" required
                           value="<?= e($editSection['section_code'] ?? '') ?>" placeholder="e.g. C1-BENCH">
                </div>

                <div class="form-field">
                    <label class="form-label" for="section_name">Section Name <span class="form-required">*</span></label>
                    <input class="form-input" type="text" id="section_name" name="section_name" maxlength="120" required
                           value="<?= e($editSection['section_name'] ?? '') ?>" placeholder="e.g. Bench Clerk Section">
                </div>

                <div class="form-field-full">
                    <button type="submit" class="btn btn-primary">
                        <?= $editSection !== null ? 'Save Section Changes' : 'Add Section' ?>
                    </button>
                </div>
            </form>
        <?php endif; ?>
    </div>
</section>

<section class="panel" aria-labelledby="sections-list-title">
    <div class="panel-header">
        <h2 class="panel-title" id="sections-list-title">Court Sections (<?= e(count($sections)) ?>)</h2>
    </div>
    <div class="panel-body">
        <form method="get" action="/admin/sections/index.php" class="filter-bar">
            <div class="form-field">
                <label class="form-label" for="filter_court">Court</label>
                <select class="form-select" id="filter_court" name="court_id">
                    <option value="">All Courts</option>
                    <?php foreach ($courts as $court): ?>
                        <option value="<?= e($court['court_id']) ?>" <?= $filterCourtId === (int) $court['court_id'] ? 'selected' : '' ?>>
                            <?= e($court['court_name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-field">
                <label class="form-label" for="search">Search</label>
                <input class="form-input" type="text" id="search" name="search" value="<?= e($search) ?>" placeholder="Code, name, or type...">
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
                <a class="btn btn-secondary" href="/admin/sections/index.php">Reset</a>
            </div>
        </form>

        <?php if (count($sections) === 0): ?>
            <div class="empty-state">
                <p class="empty-state-title">No court sections configured</p>
                <p>Select a court above to create its sections (Sealing, Scrutiny, Bench Clerk, Miscellaneous, etc.).</p>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Court</th>
                            <th>Code</th>
                            <th>Section Name</th>
                            <th>Type</th>
                            <th>Tables</th>
                            <th>Staff</th>
                            <th>Status</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($sections as $sec): ?>
                            <tr>
                                <td><?= e($sec['court_name']) ?></td>
                                <td class="mono"><?= e($sec['section_code']) ?></td>
                                <td><strong><?= e($sec['section_name']) ?></strong></td>
                                <td>
                                    <?= e($sec['type_name']) ?>
                                    <?php if (($sec['type_code'] ?? '') === 'STENO' && !empty($sec['steno_division'])): ?>
                                        <div class="form-help">
                                            <span class="badge badge-gold"><?= e($sec['steno_division'] === 'CRIME' ? 'Crime Steno' : 'Civil Steno') ?></span>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td><?= e($sec['table_count']) ?></td>
                                <td><?= e($sec['active_assignments']) ?></td>
                                <td>
                                    <span class="badge <?= $sec['is_active'] ? 'badge-active' : 'badge-inactive' ?>">
                                        <?= $sec['is_active'] ? 'Active' : 'Inactive' ?>
                                    </span>
                                </td>
                                <td>
                                    <div class="table-actions">
                                        <a class="btn btn-secondary btn-sm" href="/admin/sections/index.php?view=<?= e($sec['section_id']) ?>">Inspect</a>
                                        <a class="btn btn-secondary btn-sm" href="/admin/sections/index.php?edit=<?= e($sec['section_id']) ?>">Edit</a>
                                        <form method="post" action="/admin/sections/index.php"
                                              data-confirm="<?= e($sec['is_active'] ? 'Deactivate section ' . $sec['section_name'] . '?' : 'Activate section ' . $sec['section_name'] . '?') ?>">
                                            <?= SessionManager::csrfField() ?>
                                            <input type="hidden" name="action" value="toggle_section_status">
                                            <input type="hidden" name="section_id" value="<?= e($sec['section_id']) ?>">
                                            <input type="hidden" name="target_status" value="<?= $sec['is_active'] ? '0' : '1' ?>">
                                            <button type="submit" class="btn btn-sm <?= $sec['is_active'] ? 'btn-danger-outline' : 'btn-primary' ?>">
                                                <?= $sec['is_active'] ? 'Deactivate' : 'Activate' ?>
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
<script>
(function () {
    var typeSel = document.getElementById('section_type_id');
    var divField = document.getElementById('steno_division_field');
    var divSel = document.getElementById('steno_division');
    if (!typeSel || !divField || !divSel) return;
    function syncStenoDiv() {
        var opt = typeSel.options[typeSel.selectedIndex];
        var isSteno = opt && opt.getAttribute('data-type-code') === 'STENO';
        divField.style.display = isSteno ? '' : 'none';
        if (!isSteno) divSel.value = '';
    }
    typeSel.addEventListener('change', syncStenoDiv);
    syncStenoDiv();
})();
</script>
<?php
AdminLayout::end();

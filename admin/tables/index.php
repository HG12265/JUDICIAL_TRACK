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

$buildReturnUrl = static function (array $src): string {
    $params = [];
    $cid = isset($src['court_id']) ? (int) $src['court_id'] : 0;
    $sid = isset($src['section_id']) ? (int) $src['section_id'] : 0;
    $q = trim((string) ($src['search'] ?? ''));
    $st = trim((string) ($src['status'] ?? ''));
    $asg = trim((string) ($src['assignment'] ?? ''));
    $sort = trim((string) ($src['sort'] ?? ''));
    $page = isset($src['page']) ? (int) $src['page'] : 1;
    $ps = isset($src['page_size']) ? (int) $src['page_size'] : 10;
    if ($cid > 0) { $params['court_id'] = $cid; }
    if ($sid > 0) { $params['section_id'] = $sid; }
    if ($q !== '') { $params['search'] = $q; }
    if (in_array($st, ['active', 'inactive'], true)) { $params['status'] = $st; }
    if (in_array($asg, ['assigned', 'unassigned'], true)) { $params['assignment'] = $asg; }
    if (in_array($sort, ['name_asc', 'name_desc', 'court_asc', 'section_asc', 'code_asc'], true) && $sort !== 'name_asc') { $params['sort'] = $sort; }
    if ($page > 1) { $params['page'] = $page; }
    if (in_array($ps, [10, 25, 50, 100], true) && $ps !== 10) { $params['page_size'] = $ps; }
    return '/admin/tables/index.php' . (count($params) > 0 ? '?' . http_build_query($params) : '');
};

$error = '';
$reopenDrawer = ''; // 'create' | 'edit'
$formValues = [
    'table_id'      => '',
    'court_id'      => '',
    'court_label'   => '',
    'section_id'    => '',
    'section_label' => '',
    'table_name'    => '',
    'table_code'    => '',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    AccessControl::verifyCsrfOrAbort();
    $action = (string) ($_POST['action'] ?? '');
    $returnUrl = $buildReturnUrl([
        'court_id'   => $_POST['return_court_id'] ?? 0,
        'section_id' => $_POST['return_section_id'] ?? 0,
        'search'     => $_POST['return_search'] ?? '',
        'status'     => $_POST['return_status'] ?? '',
        'assignment' => $_POST['return_assignment'] ?? '',
        'sort'       => $_POST['return_sort'] ?? '',
        'page'       => $_POST['return_page'] ?? 1,
        'page_size'  => $_POST['return_page_size'] ?? 10,
    ]);

    try {
        if ($action === 'create_table') {
            OrganisationService::createTable($pdo, $_POST, (int) $authUser['user_id'], jt_client_ip());
            SessionManager::setFlash('success', 'Physical work table created successfully.');
            jt_redirect($returnUrl);
        } elseif ($action === 'update_table') {
            $tableId = Validator::validatePositiveInt($_POST['table_id'] ?? null, 'Table ID');
            OrganisationService::updateTable($pdo, $tableId, $_POST, (int) $authUser['user_id'], jt_client_ip());
            SessionManager::setFlash('success', 'Physical work table updated successfully.');
            jt_redirect($returnUrl);
        } elseif ($action === 'toggle_table_status') {
            $tableId = Validator::validatePositiveInt($_POST['table_id'] ?? null, 'Table ID');
            $targetActive = ($_POST['target_status'] ?? '') === '1';
            OrganisationService::setTableActive($pdo, $tableId, $targetActive, (int) $authUser['user_id'], jt_client_ip());
            SessionManager::setFlash('success', $targetActive ? 'Physical work table activated successfully.' : 'Physical work table deactivated successfully.');
            jt_redirect($returnUrl);
        }
    } catch (Throwable $e) {
        $error = $e instanceof InvalidArgumentException || $e instanceof RuntimeException
            ? $e->getMessage()
            : 'Unable to complete physical work table operation.';
        if ($action === 'create_table' || $action === 'update_table') {
            $reopenDrawer = $action === 'update_table' ? 'edit' : 'create';
            $formValues = [
                'table_id'      => (string) ($_POST['table_id'] ?? ''),
                'court_id'      => (string) ($_POST['court_id'] ?? ''),
                'court_label'   => (string) ($_POST['court_label_readonly'] ?? ''),
                'section_id'    => (string) ($_POST['section_id'] ?? ''),
                'section_label' => (string) ($_POST['section_label_readonly'] ?? ''),
                'table_name'    => (string) ($_POST['table_name'] ?? ''),
                'table_code'    => (string) ($_POST['table_code'] ?? ''),
            ];
        }
    }
}

$filterCourtId = Validator::validateOptionalPositiveInt($_GET['court_id'] ?? ($_POST['return_court_id'] ?? null), 'Court');
$filterSectionId = Validator::validateOptionalPositiveInt($_GET['section_id'] ?? ($_POST['return_section_id'] ?? null), 'Section');
$search = trim(Validator::cleanString($_GET['search'] ?? ($_POST['return_search'] ?? ''), 100));
$statusFilter = Validator::cleanString($_GET['status'] ?? ($_POST['return_status'] ?? ''), 20);
if (!in_array($statusFilter, ['active', 'inactive'], true)) {
    $statusFilter = '';
}
$assignmentFilter = Validator::cleanString($_GET['assignment'] ?? ($_POST['return_assignment'] ?? ''), 20);
if (!in_array($assignmentFilter, ['assigned', 'unassigned'], true)) {
    $assignmentFilter = '';
}
$sort = Validator::cleanString($_GET['sort'] ?? ($_POST['return_sort'] ?? 'name_asc'), 20);
if (!in_array($sort, ['name_asc', 'name_desc', 'court_asc', 'section_asc', 'code_asc'], true)) {
    $sort = 'name_asc';
}
$page = max(1, (int) ($_GET['page'] ?? ($_POST['return_page'] ?? 1)));
$pageSize = (int) ($_GET['page_size'] ?? ($_POST['return_page_size'] ?? 10));
if (!in_array($pageSize, [10, 25, 50, 100], true)) {
    $pageSize = 10;
}

$courts = OrganisationService::listCourts($pdo);
$activeCourts = array_values(array_filter($courts, static fn (array $c): bool => (bool) $c['is_active']));
$allCourtSections = OrganisationService::listSections($pdo, null, '', '', true);

// Enforce strict court-section hierarchy validation on GET/POST filters
$sectionCourtNotice = '';
if ($filterCourtId !== null && $filterSectionId !== null) {
    $matchedSec = null;
    foreach ($allCourtSections as $sc) {
        if ((int) $sc['section_id'] === $filterSectionId) {
            $matchedSec = $sc;
            break;
        }
    }
    if ($matchedSec === null || (int) $matchedSec['court_id'] !== $filterCourtId) {
        $filterSectionId = null;
        $sectionCourtNotice = 'The selected section did not belong to the chosen court and was reset.';
    }
}

$filterSections = $filterCourtId !== null
    ? array_values(array_filter($allCourtSections, static fn (array $s): bool => (int) $s['court_id'] === $filterCourtId))
    : $allCourtSections;

$selectedSectionRow = null;
if ($filterSectionId !== null) {
    foreach ($allCourtSections as $sc) {
        if ((int) $sc['section_id'] === $filterSectionId) {
            $selectedSectionRow = $sc;
            break;
        }
    }
}

$stats = OrganisationService::getTableStats($pdo, $filterCourtId, $filterSectionId);
$dir = OrganisationService::listTablesDirectory(
    $pdo,
    $filterCourtId,
    $filterSectionId,
    $search,
    $statusFilter,
    $assignmentFilter,
    $sort,
    $page,
    $pageSize
);
$tables = $dir['items'];

$activeExtraFilters = ($search !== '' ? 1 : 0)
    + ($statusFilter !== '' ? 1 : 0)
    + ($assignmentFilter !== '' ? 1 : 0)
    + ($sort !== 'name_asc' ? 1 : 0);

$hasAnyFilters = $filterCourtId !== null || $filterSectionId !== null || $search !== '' || $statusFilter !== '' || $assignmentFilter !== '';

$statLink = static function (string $status, string $assignment) use ($buildReturnUrl, $filterCourtId, $filterSectionId, $search, $sort, $pageSize): string {
    return $buildReturnUrl([
        'court_id'   => $filterCourtId ?? 0,
        'section_id' => $filterSectionId ?? 0,
        'search'     => $search,
        'status'     => $status,
        'assignment' => $assignment,
        'sort'       => $sort,
        'page'       => 1,
        'page_size'  => $pageSize,
    ]);
};

$pageLink = static function (int $targetPage) use ($buildReturnUrl, $filterCourtId, $filterSectionId, $search, $statusFilter, $assignmentFilter, $sort, $pageSize): string {
    return $buildReturnUrl([
        'court_id'   => $filterCourtId ?? 0,
        'section_id' => $filterSectionId ?? 0,
        'search'     => $search,
        'status'     => $statusFilter,
        'assignment' => $assignmentFilter,
        'sort'       => $sort,
        'page'       => $targetPage,
        'page_size'  => $pageSize,
    ]);
};

$allSectionsJson = [];
foreach ($allCourtSections as $sc) {
    $allSectionsJson[] = [
        'section_id'   => (int) $sc['section_id'],
        'court_id'     => (int) $sc['court_id'],
        'court_name'   => (string) ($sc['court_name'] ?? ''),
        'section_code' => (string) $sc['section_code'],
        'section_name' => (string) $sc['section_name'],
        'is_active'    => (bool) $sc['is_active'],
    ];
}

$preselectCourtId = 0;
$preselectSectionId = 0;
if ($filterCourtId !== null) {
    foreach ($activeCourts as $ac) {
        if ((int) $ac['court_id'] === $filterCourtId) {
            $preselectCourtId = $filterCourtId;
            break;
        }
    }
}
if ($preselectCourtId > 0 && $selectedSectionRow !== null && (bool) $selectedSectionRow['is_active']) {
    $preselectSectionId = (int) $selectedSectionRow['section_id'];
}

AdminLayout::begin('Physical Work Tables', 'tables', $authUser, [
    ['label' => 'Physical Work Tables', 'href' => null],
]);
?>
<link rel="stylesheet" href="/assets/css/admin-tables.css?v=6.0">

<div class="tbl-root"
     id="tbl-app"
     data-api-url="/admin/api/tables.php"
     data-sections-json="<?= e(json_encode($allSectionsJson, JSON_UNESCAPED_UNICODE)) ?>"
     data-preselect-court="<?= e($preselectCourtId) ?>"
     data-preselect-section="<?= e($preselectSectionId) ?>"
     data-reopen-drawer="<?= e($reopenDrawer) ?>"
     data-assignments-url="/admin/users/index.php">

    <!-- Page Header -->
    <div class="tbl-head">
        <div>
            <p class="tbl-eyebrow">Organisation Management</p>
            <h1 class="tbl-title">Physical Work Table Management</h1>
            <p class="tbl-subtitle">Manage physical work tables, assigned staff and current file custody across court sections.</p>
        </div>
        <div class="tbl-head-actions">
            <a class="tbl-btn" href="/admin/common-filing/index.php">Common Filing</a>
            <button type="button" class="tbl-btn tbl-btn-primary tbl-btn-add" id="tbl-open-add">
                <svg viewBox="0 0 24 24" width="16" height="16" fill="none" aria-hidden="true">
                    <path d="M12 5V19M5 12H19" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"/>
                </svg>
                <span>Add Work Table</span>
            </button>
        </div>
    </div>

    <?php if ($error !== '' && $reopenDrawer === ''): ?>
        <div class="tbl-alert tbl-alert-err" role="alert"><?= e($error) ?></div>
    <?php endif; ?>
    <?php if ($sectionCourtNotice !== ''): ?>
        <div class="tbl-alert tbl-alert-warn" role="status"><?= e($sectionCourtNotice) ?></div>
    <?php endif; ?>

    <!-- 4 Interactive Statistics Cards -->
    <section aria-label="Physical work table statistics">
        <div class="tbl-stat-grid">
            <a class="tbl-stat <?= ($statusFilter === '' && $assignmentFilter === '') ? 'is-selected' : '' ?>"
               href="<?= e($statLink('', '')) ?>">
                <div class="tbl-stat-head">
                    <span class="tbl-stat-label">Total Work Tables</span>
                    <span class="tbl-stat-ico ico-navy" aria-hidden="true">
                        <svg viewBox="0 0 24 24" width="18" height="18" fill="none">
                            <rect x="3.5" y="4.5" width="17" height="15" rx="2" stroke="currentColor" stroke-width="1.8"/>
                            <path d="M3.5 9.5H20.5M9.5 9.5V19.5M14.5 9.5V19.5" stroke="currentColor" stroke-width="1.8"/>
                        </svg>
                    </span>
                </div>
                <span class="tbl-stat-val"><?= e($stats['total_tables']) ?></span>
                <span class="tbl-stat-note">Court-section work tables</span>
            </a>

            <a class="tbl-stat <?= ($statusFilter === 'active' && $assignmentFilter === '') ? 'is-selected' : '' ?>"
               href="<?= e($statLink('active', '')) ?>">
                <div class="tbl-stat-head">
                    <span class="tbl-stat-label">Active Tables</span>
                    <span class="tbl-stat-ico ico-green" aria-hidden="true">
                        <svg viewBox="0 0 24 24" width="18" height="18" fill="none">
                            <circle cx="12" cy="12" r="8.5" stroke="currentColor" stroke-width="1.8"/>
                            <path d="M8.5 12.5L10.8 14.8L15.8 9.6" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"/>
                        </svg>
                    </span>
                </div>
                <span class="tbl-stat-val"><?= e($stats['active_tables']) ?></span>
                <span class="tbl-stat-note">Operational work tables</span>
            </a>

            <a class="tbl-stat <?= ($statusFilter === 'inactive' && $assignmentFilter === '') ? 'is-selected' : '' ?>"
               href="<?= e($statLink('inactive', '')) ?>">
                <div class="tbl-stat-head">
                    <span class="tbl-stat-label">Inactive Tables</span>
                    <span class="tbl-stat-ico ico-amber" aria-hidden="true">
                        <svg viewBox="0 0 24 24" width="18" height="18" fill="none">
                            <circle cx="12" cy="12" r="8.5" stroke="currentColor" stroke-width="1.8"/>
                            <path d="M10 9.5V14.5M14 9.5V14.5" stroke="currentColor" stroke-width="1.9" stroke-linecap="round"/>
                        </svg>
                    </span>
                </div>
                <span class="tbl-stat-val"><?= e($stats['inactive_tables']) ?></span>
                <span class="tbl-stat-note">Deactivated / paused</span>
            </a>

            <a class="tbl-stat <?= ($statusFilter === 'active' && $assignmentFilter === 'unassigned') ? 'is-selected' : '' ?>"
               href="<?= e($statLink('active', 'unassigned')) ?>">
                <div class="tbl-stat-head">
                    <span class="tbl-stat-label">Unassigned Tables</span>
                    <span class="tbl-stat-ico ico-gold" aria-hidden="true">
                        <svg viewBox="0 0 24 24" width="18" height="18" fill="none">
                            <circle cx="9.5" cy="8.5" r="3" stroke="currentColor" stroke-width="1.8"/>
                            <path d="M4 18.5C4.7 15.6 6.8 14 9.5 14C12.2 14 14.3 15.6 15 18.5M16 11.5H20.5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/>
                        </svg>
                    </span>
                </div>
                <span class="tbl-stat-val"><?= e($stats['unassigned_tables']) ?></span>
                <span class="tbl-stat-note">Active with no table staff</span>
            </a>
        </div>
    </section>

    <!-- Physical Work Table Directory Panel -->
    <section class="tbl-panel" aria-labelledby="tbl-dir-title">
        <div class="tbl-panel-head">
            <div>
                <h2 class="tbl-panel-title" id="tbl-dir-title">
                    Physical Work Table Directory
                    <span class="tbl-count-pill"><?= e($dir['total']) ?></span>
                </h2>
                <p class="tbl-panel-sub">Direct section custody and district Common Filing tables are excluded from work table counts.</p>
            </div>
        </div>

        <!-- Adaptive 2-row Filter Toolbar -->
        <form method="get" action="/admin/tables/index.php" class="tbl-toolbar" id="tbl-filter-form">
            <input type="hidden" name="page_size" value="<?= e($pageSize) ?>">

            <div class="tbl-toolbar-row tbl-toolbar-primary">
                <div class="tbl-field-wrap">
                    <label class="tbl-sr-only" for="filter-court">Court</label>
                    <select class="tbl-select" id="filter-court" name="court_id">
                        <option value="">All Courts</option>
                        <?php foreach ($courts as $court): ?>
                            <option value="<?= e($court['court_id']) ?>" <?= $filterCourtId === (int) $court['court_id'] ? 'selected' : '' ?>>
                                <?= e($court['court_name']) ?> (<?= e($court['court_code']) ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="tbl-field-wrap">
                    <label class="tbl-sr-only" for="filter-section">Section</label>
                    <select class="tbl-select" id="filter-section" name="section_id">
                        <option value="">All Sections</option>
                        <?php foreach ($filterSections as $sec): ?>
                            <?php
                            $secLabel = $filterCourtId !== null
                                ? $sec['section_name'] . ' (' . $sec['section_code'] . ')'
                                : $sec['section_name'] . ' — ' . ($sec['court_name'] ?? 'Court');
                            ?>
                            <option value="<?= e($sec['section_id']) ?>"
                                    data-court-id="<?= e($sec['court_id']) ?>"
                                <?= $filterSectionId === (int) $sec['section_id'] ? 'selected' : '' ?>>
                                <?= e($secLabel) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <button type="button" class="tbl-btn tbl-mobile-filter-toggle" id="tbl-more-filters-btn" aria-expanded="false" aria-controls="tbl-extra-filters">
                    <span>Filters</span>
                    <?php if ($activeExtraFilters > 0): ?>
                        <span class="tbl-filter-badge"><?= e($activeExtraFilters) ?></span>
                    <?php endif; ?>
                </button>
            </div>

            <div class="tbl-toolbar-row tbl-toolbar-extra" id="tbl-extra-filters">
                <div class="tbl-search-wrap">
                    <svg class="tbl-search-ico" viewBox="0 0 24 24" width="16" height="16" fill="none" aria-hidden="true">
                        <circle cx="11" cy="11" r="6.5" stroke="currentColor" stroke-width="1.9"/>
                        <path d="M16 16L20 20" stroke="currentColor" stroke-width="1.9" stroke-linecap="round"/>
                    </svg>
                    <label class="tbl-sr-only" for="filter-search">Search table name or code</label>
                    <input class="tbl-input tbl-search-input" type="search" id="filter-search" name="search"
                           value="<?= e($search) ?>" placeholder="Search table name or code" maxlength="100">
                </div>

                <div class="tbl-field-wrap">
                    <label class="tbl-sr-only" for="filter-status">Status</label>
                    <select class="tbl-select" id="filter-status" name="status">
                        <option value="">All Statuses</option>
                        <option value="active" <?= $statusFilter === 'active' ? 'selected' : '' ?>>Active</option>
                        <option value="inactive" <?= $statusFilter === 'inactive' ? 'selected' : '' ?>>Inactive</option>
                    </select>
                </div>

                <div class="tbl-field-wrap">
                    <label class="tbl-sr-only" for="filter-assignment">Assignment</label>
                    <select class="tbl-select" id="filter-assignment" name="assignment">
                        <option value="">All Assignments</option>
                        <option value="assigned" <?= $assignmentFilter === 'assigned' ? 'selected' : '' ?>>Assigned</option>
                        <option value="unassigned" <?= $assignmentFilter === 'unassigned' ? 'selected' : '' ?>>Unassigned</option>
                    </select>
                </div>

                <div class="tbl-field-wrap">
                    <label class="tbl-sr-only" for="filter-sort">Sort by</label>
                    <select class="tbl-select" id="filter-sort" name="sort">
                        <option value="name_asc" <?= $sort === 'name_asc' ? 'selected' : '' ?>>Table Name A–Z</option>
                        <option value="name_desc" <?= $sort === 'name_desc' ? 'selected' : '' ?>>Table Name Z–A</option>
                        <option value="court_asc" <?= $sort === 'court_asc' ? 'selected' : '' ?>>Court Name A–Z</option>
                        <option value="section_asc" <?= $sort === 'section_asc' ? 'selected' : '' ?>>Section Name A–Z</option>
                        <option value="code_asc" <?= $sort === 'code_asc' ? 'selected' : '' ?>>Table Code A–Z</option>
                    </select>
                </div>

                <div class="tbl-toolbar-btns">
                    <button type="submit" class="tbl-btn tbl-btn-primary">Apply</button>
                    <?php if ($hasAnyFilters || $sort !== 'name_asc'): ?>
                        <a class="tbl-btn" href="/admin/tables/index.php">Reset Filters</a>
                    <?php endif; ?>
                </div>
            </div>
        </form>

        <!-- Directory Body -->
        <?php if (count($tables) === 0): ?>
            <div class="tbl-empty">
                <span class="tbl-empty-ico" aria-hidden="true">
                    <svg viewBox="0 0 24 24" width="24" height="24" fill="none">
                        <rect x="3.5" y="4.5" width="17" height="15" rx="2" stroke="currentColor" stroke-width="1.7"/>
                        <path d="M3.5 9.5H20.5M9.5 9.5V19.5M14.5 9.5V19.5" stroke="currentColor" stroke-width="1.7"/>
                    </svg>
                </span>
                <?php if ($search !== '' || $statusFilter !== '' || $assignmentFilter !== ''): ?>
                    <h3 class="tbl-empty-title">No matching work tables found</h3>
                    <p class="tbl-empty-sub">Adjust or reset your filters to view configured physical work tables.</p>
                    <a class="tbl-btn" href="/admin/tables/index.php">Reset Filters</a>
                <?php elseif ($filterSectionId !== null && $selectedSectionRow !== null): ?>
                    <h3 class="tbl-empty-title">No work tables configured for this section</h3>
                    <p class="tbl-empty-sub">Create the first physical work table under <?= e($selectedSectionRow['section_name']) ?>.</p>
                    <button type="button" class="tbl-btn tbl-btn-primary" id="tbl-empty-add"
                            data-preselect-court="<?= e($preselectCourtId) ?>"
                            data-preselect-section="<?= e($preselectSectionId) ?>">Add Work Table</button>
                <?php else: ?>
                    <h3 class="tbl-empty-title">No physical work tables configured</h3>
                    <p class="tbl-empty-sub">Create a work table under an existing court section to begin tracking desk custody.</p>
                    <button type="button" class="tbl-btn tbl-btn-primary" id="tbl-empty-add">Add Work Table</button>
                <?php endif; ?>
            </div>
        <?php else: ?>
            <!-- Desktop Table View -->
            <div class="tbl-table-wrap">
                <table class="tbl-table">
                    <thead>
                        <tr>
                            <th>Work Table</th>
                            <th>Court</th>
                            <th>Section</th>
                            <th class="num">Assigned Staff</th>
                            <th class="num">Physical Bundles</th>
                            <th class="num">Separate Documents</th>
                            <th>Status</th>
                            <th class="actions-col">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($tables as $t): ?>
                            <?php
                            $tid = (int) $t['table_id'];
                            $isActive = (bool) $t['is_active'];
                            $staffCnt = (int) $t['assigned_staff_count'];
                            $bundleCnt = (int) $t['bundle_count'];
                            $docCnt = (int) $t['separate_doc_count'];
                            ?>
                            <tr>
                                <td>
                                    <div class="tbl-name-cell">
                                        <span class="tbl-desk-ico" aria-hidden="true">
                                            <svg viewBox="0 0 24 24" width="16" height="16" fill="none">
                                                <rect x="3.5" y="5" width="17" height="14" rx="2" stroke="currentColor" stroke-width="1.8"/>
                                                <path d="M3.5 9.5H20.5M9.5 9.5V19M14.5 9.5V19" stroke="currentColor" stroke-width="1.8"/>
                                            </svg>
                                        </span>
                                        <div>
                                            <div class="tbl-name"><?= e($t['table_name']) ?></div>
                                            <div class="tbl-code mono"><?= e($t['table_code']) ?></div>
                                        </div>
                                    </div>
                                </td>
                                <td>
                                    <div class="tbl-cell-primary"><?= e($t['court_name'] ?? '—') ?></div>
                                    <?php if (!empty($t['court_code'])): ?>
                                        <div class="tbl-cell-sub mono"><?= e($t['court_code']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div class="tbl-cell-primary"><?= e($t['section_name']) ?></div>
                                    <div class="tbl-cell-sub mono"><?= e($t['section_code']) ?></div>
                                </td>
                                <td class="num">
                                    <?php if ($staffCnt > 0): ?>
                                        <span class="tbl-metric-num"><?= e($staffCnt) ?></span>
                                    <?php else: ?>
                                        <span class="tbl-pill tbl-pill-muted">Unassigned</span>
                                    <?php endif; ?>
                                </td>
                                <td class="num">
                                    <?php if ($bundleCnt > 0): ?>
                                        <button type="button" class="tbl-count-btn"
                                                data-open-detail="<?= e($tid) ?>" data-detail-tab="bundles"
                                                aria-label="View <?= e($bundleCnt) ?> physical bundles at <?= e($t['table_name']) ?>">
                                            <?= e($bundleCnt) ?>
                                        </button>
                                    <?php else: ?>
                                        <span class="tbl-zero">0</span>
                                    <?php endif; ?>
                                </td>
                                <td class="num">
                                    <?php if ($docCnt > 0): ?>
                                        <button type="button" class="tbl-count-btn"
                                                data-open-detail="<?= e($tid) ?>" data-detail-tab="documents"
                                                aria-label="View <?= e($docCnt) ?> separate documents at <?= e($t['table_name']) ?>">
                                            <?= e($docCnt) ?>
                                        </button>
                                    <?php else: ?>
                                        <span class="tbl-zero">0</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <span class="tbl-pill <?= $isActive ? 'tbl-pill-active' : 'tbl-pill-inactive' ?>">
                                        <?= $isActive ? 'Active' : 'Inactive' ?>
                                    </span>
                                </td>
                                <td class="actions-col">
                                    <div class="tbl-row-actions">
                                        <button type="button" class="tbl-act-btn" data-open-detail="<?= e($tid) ?>" data-detail-tab="overview">View</button>
                                        <button type="button" class="tbl-act-btn"
                                                data-open-edit="<?= e($tid) ?>"
                                                data-table-name="<?= e($t['table_name']) ?>"
                                                data-table-code="<?= e($t['table_code']) ?>"
                                                data-court-label="<?= e(($t['court_name'] ?? '') . ' (' . ($t['court_code'] ?? '') . ')') ?>"
                                                data-section-label="<?= e($t['section_name'] . ' (' . $t['section_code'] . ')') ?>">Edit</button>
                                        <div class="tbl-more-wrap">
                                            <button type="button" class="tbl-act-btn tbl-more-btn" aria-haspopup="menu" aria-expanded="false" aria-label="More actions for <?= e($t['table_name']) ?>">&#8942;</button>
                                            <div class="tbl-more-menu" role="menu" hidden>
                                                <button type="button" role="menuitem" class="tbl-menu-item <?= $isActive ? 'is-danger' : 'is-success' ?>"
                                                        data-toggle-status="<?= e($tid) ?>"
                                                        data-target-status="<?= $isActive ? '0' : '1' ?>"
                                                        data-table-name="<?= e($t['table_name']) ?>"
                                                        data-court-name="<?= e($t['court_name'] ?? '') ?>"
                                                        data-section-name="<?= e($t['section_name']) ?>"
                                                        data-staff-count="<?= e($staffCnt) ?>"
                                                        data-bundle-count="<?= e($bundleCnt) ?>"
                                                        data-doc-count="<?= e($docCnt) ?>">
                                                    <?= $isActive ? 'Deactivate Work Table' : 'Activate Work Table' ?>
                                                </button>
                                            </div>
                                        </div>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <!-- Mobile Card View -->
            <div class="tbl-card-list">
                <?php foreach ($tables as $t): ?>
                    <?php
                    $tid = (int) $t['table_id'];
                    $isActive = (bool) $t['is_active'];
                    $staffCnt = (int) $t['assigned_staff_count'];
                    $bundleCnt = (int) $t['bundle_count'];
                    $docCnt = (int) $t['separate_doc_count'];
                    ?>
                    <article class="tbl-mcard">
                        <div class="tbl-mcard-top">
                            <div class="tbl-name-cell">
                                <span class="tbl-desk-ico" aria-hidden="true">
                                    <svg viewBox="0 0 24 24" width="16" height="16" fill="none">
                                        <rect x="3.5" y="5" width="17" height="14" rx="2" stroke="currentColor" stroke-width="1.8"/>
                                        <path d="M3.5 9.5H20.5M9.5 9.5V19M14.5 9.5V19" stroke="currentColor" stroke-width="1.8"/>
                                    </svg>
                                </span>
                                <div>
                                    <h3 class="tbl-name"><?= e($t['table_name']) ?></h3>
                                    <div class="tbl-code mono"><?= e($t['table_code']) ?></div>
                                </div>
                            </div>
                            <span class="tbl-pill <?= $isActive ? 'tbl-pill-active' : 'tbl-pill-inactive' ?>">
                                <?= $isActive ? 'Active' : 'Inactive' ?>
                            </span>
                        </div>
                        <div class="tbl-mcard-hierarchy">
                            <div><span>Court:</span> <?= e($t['court_name'] ?? '—') ?></div>
                            <div><span>Section:</span> <?= e($t['section_name']) ?></div>
                        </div>
                        <div class="tbl-mcard-metrics">
                            <div class="tbl-mmetric">
                                <span class="tbl-mmetric-val"><?= $staffCnt > 0 ? e($staffCnt) : '0' ?></span>
                                <span class="tbl-mmetric-lbl"><?= $staffCnt > 0 ? 'Staff' : 'Unassigned' ?></span>
                            </div>
                            <div class="tbl-mmetric">
                                <?php if ($bundleCnt > 0): ?>
                                    <button type="button" class="tbl-count-btn" data-open-detail="<?= e($tid) ?>" data-detail-tab="bundles"><?= e($bundleCnt) ?></button>
                                <?php else: ?>
                                    <span class="tbl-mmetric-val tbl-zero">0</span>
                                <?php endif; ?>
                                <span class="tbl-mmetric-lbl">Bundles</span>
                            </div>
                            <div class="tbl-mmetric">
                                <?php if ($docCnt > 0): ?>
                                    <button type="button" class="tbl-count-btn" data-open-detail="<?= e($tid) ?>" data-detail-tab="documents"><?= e($docCnt) ?></button>
                                <?php else: ?>
                                    <span class="tbl-mmetric-val tbl-zero">0</span>
                                <?php endif; ?>
                                <span class="tbl-mmetric-lbl">Documents</span>
                            </div>
                        </div>
                        <div class="tbl-mcard-actions">
                            <button type="button" class="tbl-btn tbl-btn-sm" data-open-detail="<?= e($tid) ?>" data-detail-tab="overview">View Details</button>
                            <button type="button" class="tbl-btn tbl-btn-sm"
                                    data-open-edit="<?= e($tid) ?>"
                                    data-table-name="<?= e($t['table_name']) ?>"
                                    data-table-code="<?= e($t['table_code']) ?>"
                                    data-court-label="<?= e(($t['court_name'] ?? '') . ' (' . ($t['court_code'] ?? '') . ')') ?>"
                                    data-section-label="<?= e($t['section_name'] . ' (' . $t['section_code'] . ')') ?>">Edit</button>
                            <button type="button" class="tbl-btn tbl-btn-sm <?= $isActive ? 'tbl-btn-danger-outline' : 'tbl-btn-success-outline' ?>"
                                    data-toggle-status="<?= e($tid) ?>"
                                    data-target-status="<?= $isActive ? '0' : '1' ?>"
                                    data-table-name="<?= e($t['table_name']) ?>"
                                    data-court-name="<?= e($t['court_name'] ?? '') ?>"
                                    data-section-name="<?= e($t['section_name']) ?>"
                                    data-staff-count="<?= e($staffCnt) ?>"
                                    data-bundle-count="<?= e($bundleCnt) ?>"
                                    data-doc-count="<?= e($docCnt) ?>">
                                <?= $isActive ? 'Deactivate' : 'Activate' ?>
                            </button>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>

            <!-- Pagination Footer -->
            <div class="tbl-pagination">
                <div class="tbl-page-info">
                    Showing <strong><?= e(($dir['page'] - 1) * $dir['page_size'] + 1) ?></strong>–<strong><?= e(min($dir['total'], $dir['page'] * $dir['page_size'])) ?></strong>
                    of <strong><?= e($dir['total']) ?></strong> work table(s)
                </div>
                <div class="tbl-page-controls">
                    <form method="get" action="/admin/tables/index.php" class="tbl-page-size-form">
                        <?php if ($filterCourtId !== null): ?><input type="hidden" name="court_id" value="<?= e($filterCourtId) ?>"><?php endif; ?>
                        <?php if ($filterSectionId !== null): ?><input type="hidden" name="section_id" value="<?= e($filterSectionId) ?>"><?php endif; ?>
                        <?php if ($search !== ''): ?><input type="hidden" name="search" value="<?= e($search) ?>"><?php endif; ?>
                        <?php if ($statusFilter !== ''): ?><input type="hidden" name="status" value="<?= e($statusFilter) ?>"><?php endif; ?>
                        <?php if ($assignmentFilter !== ''): ?><input type="hidden" name="assignment" value="<?= e($assignmentFilter) ?>"><?php endif; ?>
                        <?php if ($sort !== 'name_asc'): ?><input type="hidden" name="sort" value="<?= e($sort) ?>"><?php endif; ?>
                        <label class="tbl-sr-only" for="page-size-sel">Rows per page</label>
                        <select class="tbl-select tbl-select-sm" id="page-size-sel" name="page_size" data-auto-submit>
                            <?php foreach ([10, 25, 50, 100] as $sz): ?>
                                <option value="<?= e($sz) ?>" <?= $pageSize === $sz ? 'selected' : '' ?>><?= e($sz) ?> / page</option>
                            <?php endforeach; ?>
                        </select>
                    </form>
                    <?php if ($dir['total_pages'] > 1): ?>
                        <nav class="tbl-page-nav" aria-label="Directory pagination">
                            <?php if ($dir['page'] > 1): ?>
                                <a class="tbl-page-link" href="<?= e($pageLink($dir['page'] - 1)) ?>">&laquo; Prev</a>
                            <?php endif; ?>
                            <span class="tbl-page-cur">Page <?= e($dir['page']) ?> / <?= e($dir['total_pages']) ?></span>
                            <?php if ($dir['page'] < $dir['total_pages']): ?>
                                <a class="tbl-page-link" href="<?= e($pageLink($dir['page'] + 1)) ?>">Next &raquo;</a>
                            <?php endif; ?>
                        </nav>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>
    </section>
</div>

<!-- Add / Edit Work Table Drawer -->
<div class="tbl-backdrop" id="tbl-form-backdrop" hidden>
    <div class="tbl-drawer tbl-drawer-form" role="dialog" aria-modal="true" aria-labelledby="tbl-form-title">
        <div class="tbl-drawer-head">
            <div>
                <h2 class="tbl-drawer-title" id="tbl-form-title">Add Work Table</h2>
                <p class="tbl-drawer-sub" id="tbl-form-sub">Create a physical work table under a court section.</p>
            </div>
            <button type="button" class="tbl-close" id="tbl-form-close" aria-label="Close work table form">&times;</button>
        </div>

        <form method="post" action="/admin/tables/index.php" class="tbl-drawer-form-el" id="tbl-form" novalidate>
            <?= SessionManager::csrfField() ?>
            <input type="hidden" name="action" id="tbl-form-action" value="<?= $reopenDrawer === 'edit' ? 'update_table' : 'create_table' ?>">
            <input type="hidden" name="table_id" id="tbl-form-id" value="<?= e($formValues['table_id']) ?>">
            <input type="hidden" name="court_label_readonly" id="tbl-form-court-ro" value="<?= e($formValues['court_label']) ?>">
            <input type="hidden" name="section_label_readonly" id="tbl-form-section-ro" value="<?= e($formValues['section_label']) ?>">
            <input type="hidden" name="return_court_id" value="<?= e($filterCourtId ?? 0) ?>">
            <input type="hidden" name="return_section_id" value="<?= e($filterSectionId ?? 0) ?>">
            <input type="hidden" name="return_search" value="<?= e($search) ?>">
            <input type="hidden" name="return_status" value="<?= e($statusFilter) ?>">
            <input type="hidden" name="return_assignment" value="<?= e($assignmentFilter) ?>">
            <input type="hidden" name="return_sort" value="<?= e($sort) ?>">
            <input type="hidden" name="return_page" value="<?= e($page) ?>">
            <input type="hidden" name="return_page_size" value="<?= e($pageSize) ?>">

            <div class="tbl-drawer-body">
                <?php if ($error !== '' && $reopenDrawer !== ''): ?>
                    <div class="tbl-alert tbl-alert-err" role="alert"><?= e($error) ?></div>
                <?php endif; ?>

                <!-- Create Mode: Court & Section selectors -->
                <div id="tbl-create-hierarchy">
                    <div class="tbl-field">
                        <label class="tbl-label" for="tbl-input-court">Select Court <span class="tbl-req">*</span></label>
                        <select class="tbl-select" id="tbl-input-court" name="court_id" required>
                            <option value="">Select active court</option>
                            <?php foreach ($activeCourts as $ac): ?>
                                <option value="<?= e($ac['court_id']) ?>" <?= $formValues['court_id'] === (string) $ac['court_id'] ? 'selected' : '' ?>>
                                    <?= e($ac['court_name']) ?> (<?= e($ac['court_code']) ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="tbl-field">
                        <label class="tbl-label" for="tbl-input-section">Select Section <span class="tbl-req">*</span></label>
                        <select class="tbl-select" id="tbl-input-section" name="section_id" required disabled>
                            <option value="">Select court first</option>
                        </select>
                        <p class="tbl-help" id="tbl-section-empty-help" hidden>No active sections are available for this court.</p>
                    </div>
                </div>

                <!-- Edit Mode: Read-only Court & Section -->
                <div id="tbl-edit-hierarchy" hidden>
                    <div class="tbl-ro-box">
                        <div class="tbl-ro-item">
                            <span class="tbl-ro-label">Court</span>
                            <span class="tbl-ro-val" id="tbl-edit-court-val"><?= e($formValues['court_label']) ?></span>
                        </div>
                        <div class="tbl-ro-item">
                            <span class="tbl-ro-label">Section</span>
                            <span class="tbl-ro-val" id="tbl-edit-section-val"><?= e($formValues['section_label']) ?></span>
                        </div>
                    </div>
                </div>

                <div class="tbl-field">
                    <label class="tbl-label" for="tbl-input-name">Work Table Name <span class="tbl-req">*</span></label>
                    <input class="tbl-input" type="text" id="tbl-input-name" name="table_name" maxlength="120" required
                           value="<?= e($formValues['table_name']) ?>" placeholder="e.g. Table 01">
                </div>

                <div class="tbl-field">
                    <div class="tbl-label-row">
                        <label class="tbl-label" for="tbl-input-code">Work Table Code <span class="tbl-req">*</span></label>
                        <button type="button" class="tbl-link-btn" id="tbl-regen-code">Regenerate Code</button>
                    </div>
                    <input class="tbl-input mono" type="text" id="tbl-input-code" name="table_code" maxlength="50" required
                           value="<?= e($formValues['table_code']) ?>" placeholder="e.g. BCK-001-T01">
                    <p class="tbl-help" id="tbl-code-help">Automatically suggested. You can edit this code.</p>
                </div>
            </div>

            <div class="tbl-drawer-foot">
                <button type="button" class="tbl-btn" id="tbl-form-cancel">Cancel</button>
                <button type="submit" class="tbl-btn tbl-btn-primary" id="tbl-form-submit">Create Work Table</button>
            </div>
        </form>
    </div>
</div>

<!-- View Work Table Details Drawer -->
<div class="tbl-backdrop" id="tbl-detail-backdrop" hidden>
    <div class="tbl-drawer tbl-drawer-detail" role="dialog" aria-modal="true" aria-labelledby="tbl-detail-title">
        <div class="tbl-drawer-head">
            <div class="tbl-detail-head-left">
                <button type="button" class="tbl-back-btn" id="tbl-detail-back" hidden>
                    &larr; <span id="tbl-detail-back-label">Back to Work Table Details</span>
                </button>
                <div>
                    <h2 class="tbl-drawer-title" id="tbl-detail-title">Work Table Details</h2>
                    <p class="tbl-drawer-sub" id="tbl-detail-sub">Read-only overview, assigned staff and desk custody</p>
                </div>
            </div>
            <button type="button" class="tbl-close" id="tbl-detail-close" aria-label="Close work table details">&times;</button>
        </div>
        <div class="tbl-drawer-body" id="tbl-detail-body">
            <div class="tbl-loading">Loading work table details...</div>
        </div>
        <div class="tbl-drawer-foot">
            <button type="button" class="tbl-btn" id="tbl-detail-close-btn">Close</button>
            <button type="button" class="tbl-btn tbl-btn-primary" id="tbl-detail-edit-btn">Edit Work Table</button>
        </div>
    </div>
</div>

<!-- Activation / Deactivation Confirmation Dialog -->
<div class="tbl-backdrop tbl-dialog-backdrop" id="tbl-confirm-backdrop" hidden>
    <div class="tbl-dialog" role="alertdialog" aria-modal="true" aria-labelledby="tbl-confirm-title" aria-describedby="tbl-confirm-desc">
        <h2 class="tbl-dialog-title" id="tbl-confirm-title">Confirm Action</h2>
        <div class="tbl-dialog-body" id="tbl-confirm-desc"></div>
        <form method="post" action="/admin/tables/index.php" class="tbl-dialog-foot">
            <?= SessionManager::csrfField() ?>
            <input type="hidden" name="action" value="toggle_table_status">
            <input type="hidden" name="table_id" id="tbl-confirm-table-id" value="">
            <input type="hidden" name="target_status" id="tbl-confirm-target-status" value="">
            <input type="hidden" name="return_court_id" value="<?= e($filterCourtId ?? 0) ?>">
            <input type="hidden" name="return_section_id" value="<?= e($filterSectionId ?? 0) ?>">
            <input type="hidden" name="return_search" value="<?= e($search) ?>">
            <input type="hidden" name="return_status" value="<?= e($statusFilter) ?>">
            <input type="hidden" name="return_assignment" value="<?= e($assignmentFilter) ?>">
            <input type="hidden" name="return_sort" value="<?= e($sort) ?>">
            <input type="hidden" name="return_page" value="<?= e($page) ?>">
            <input type="hidden" name="return_page_size" value="<?= e($pageSize) ?>">
            <button type="button" class="tbl-btn" id="tbl-confirm-cancel">Cancel</button>
            <button type="submit" class="tbl-btn tbl-btn-primary" id="tbl-confirm-submit">Confirm</button>
        </form>
    </div>
</div>

<!-- Unsaved Changes Discard Dialog -->
<div class="tbl-backdrop tbl-dialog-backdrop" id="tbl-discard-backdrop" hidden>
    <div class="tbl-dialog" role="alertdialog" aria-modal="true" aria-labelledby="tbl-discard-title">
        <h2 class="tbl-dialog-title" id="tbl-discard-title">Discard unsaved changes?</h2>
        <p class="tbl-dialog-text">You have unsaved changes in the work table form. Closing now will discard them.</p>
        <div class="tbl-dialog-foot">
            <button type="button" class="tbl-btn" id="tbl-discard-stay">Keep Editing</button>
            <button type="button" class="tbl-btn tbl-btn-danger" id="tbl-discard-confirm">Discard Changes</button>
        </div>
    </div>
</div>

<script src="/assets/js/admin-tables.js?v=6.0" defer></script>
<?php
AdminLayout::end();

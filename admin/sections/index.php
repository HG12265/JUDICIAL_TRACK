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
    $tid = isset($src['type_id']) ? (int) $src['type_id'] : 0;
    $q = trim((string) ($src['search'] ?? ''));
    $st = trim((string) ($src['status'] ?? ''));
    $sort = trim((string) ($src['sort'] ?? ''));
    $page = isset($src['page']) ? (int) $src['page'] : 1;
    $ps = isset($src['page_size']) ? (int) $src['page_size'] : 10;
    if ($cid > 0) { $params['court_id'] = $cid; }
    if ($tid > 0) { $params['type_id'] = $tid; }
    if ($q !== '') { $params['search'] = $q; }
    if (in_array($st, ['active', 'inactive'], true)) { $params['status'] = $st; }
    if (in_array($sort, ['name_asc', 'name_desc', 'court_asc', 'order_asc'], true) && $sort !== 'name_asc') { $params['sort'] = $sort; }
    if ($page > 1) { $params['page'] = $page; }
    if (in_array($ps, [10, 25, 50, 100], true) && $ps !== 10) { $params['page_size'] = $ps; }
    return '/admin/sections/index.php' . (count($params) > 0 ? '?' . http_build_query($params) : '');
};

$error = '';
$reopenDrawer = ''; // 'create' | 'edit'
$formValues = [
    'section_id'      => '',
    'court_id'        => '',
    'court_label'     => '',
    'section_type_id' => '',
    'type_label'      => '',
    'section_name'    => '',
    'section_code'    => '',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    AccessControl::verifyCsrfOrAbort();
    $action = (string) ($_POST['action'] ?? '');
    $returnUrl = $buildReturnUrl([
        'court_id'  => $_POST['return_court_id'] ?? 0,
        'type_id'   => $_POST['return_type_id'] ?? 0,
        'search'    => $_POST['return_search'] ?? '',
        'status'    => $_POST['return_status'] ?? '',
        'sort'      => $_POST['return_sort'] ?? '',
        'page'      => $_POST['return_page'] ?? 1,
        'page_size' => $_POST['return_page_size'] ?? 10,
    ]);

    try {
        if ($action === 'create_section') {
            OrganisationService::createSection($pdo, $_POST, (int) $authUser['user_id'], jt_client_ip());
            SessionManager::setFlash('success', 'Section created successfully.');
            jt_redirect($returnUrl);
        } elseif ($action === 'update_section') {
            $sectionId = Validator::validatePositiveInt($_POST['section_id'] ?? null, 'Section ID');
            OrganisationService::updateSection($pdo, $sectionId, $_POST, (int) $authUser['user_id'], jt_client_ip());
            SessionManager::setFlash('success', 'Section details updated successfully.');
            jt_redirect($returnUrl);
        } elseif ($action === 'toggle_section_status') {
            $sectionId = Validator::validatePositiveInt($_POST['section_id'] ?? null, 'Section ID');
            $targetActive = ($_POST['target_status'] ?? '') === '1';
            OrganisationService::setSectionActive($pdo, $sectionId, $targetActive, (int) $authUser['user_id'], jt_client_ip());
            SessionManager::setFlash('success', $targetActive ? 'Section activated successfully.' : 'Section deactivated successfully.');
            jt_redirect($returnUrl);
        }
    } catch (Throwable $e) {
        $error = $e instanceof InvalidArgumentException || $e instanceof RuntimeException
            ? $e->getMessage()
            : 'Unable to complete section operation.';
        if ($action === 'create_section' || $action === 'update_section') {
            $reopenDrawer = $action === 'update_section' ? 'edit' : 'create';
            $formValues = [
                'section_id'      => (string) ($_POST['section_id'] ?? ''),
                'court_id'        => (string) ($_POST['court_id'] ?? ''),
                'court_label'     => (string) ($_POST['court_label_readonly'] ?? ''),
                'section_type_id' => (string) ($_POST['section_type_id'] ?? ''),
                'type_label'      => (string) ($_POST['type_label_readonly'] ?? ''),
                'section_name'    => (string) ($_POST['section_name'] ?? ''),
                'section_code'    => (string) ($_POST['section_code'] ?? ''),
            ];
        }
    }
}

$filterCourtId = Validator::validateOptionalPositiveInt($_GET['court_id'] ?? ($_POST['return_court_id'] ?? null), 'Court');
$filterTypeId = Validator::validateOptionalPositiveInt($_GET['type_id'] ?? ($_POST['return_type_id'] ?? null), 'Section Type');
$search = trim(Validator::cleanString($_GET['search'] ?? ($_POST['return_search'] ?? ''), 100));
$statusFilter = Validator::cleanString($_GET['status'] ?? ($_POST['return_status'] ?? ''), 20);
if (!in_array($statusFilter, ['active', 'inactive'], true)) {
    $statusFilter = '';
}
$sort = Validator::cleanString($_GET['sort'] ?? ($_POST['return_sort'] ?? 'name_asc'), 20);
if (!in_array($sort, ['name_asc', 'name_desc', 'court_asc', 'order_asc'], true)) {
    $sort = 'name_asc';
}
$page = max(1, (int) ($_GET['page'] ?? ($_POST['return_page'] ?? 1)));
$pageSize = (int) ($_GET['page_size'] ?? ($_POST['return_page_size'] ?? 10));
if (!in_array($pageSize, [10, 25, 50, 100], true)) {
    $pageSize = 10;
}

$courts = OrganisationService::listCourts($pdo);
$activeCourts = array_values(array_filter($courts, static fn (array $c): bool => (bool) $c['is_active']));
$sectionTypes = OrganisationService::listCourtSectionTypes($pdo);

$stats = OrganisationService::getSectionStats($pdo, $filterCourtId);
$dir = OrganisationService::listSectionsDirectory($pdo, $filterCourtId, $filterTypeId, $search, $statusFilter, $sort, $page, $pageSize);
$sections = $dir['items'];
$totalFiltered = (int) $dir['total'];
$page = (int) $dir['page'];
$totalPages = (int) $dir['total_pages'];

$preselectCourtId = 0;
if ($filterCourtId !== null) {
    foreach ($activeCourts as $ac) {
        if ((int) $ac['court_id'] === $filterCourtId) {
            $preselectCourtId = $filterCourtId;
            break;
        }
    }
}

$hasActiveFilters = ($filterCourtId !== null || $filterTypeId !== null || $search !== '' || $statusFilter !== '' || $sort !== 'name_asc');
$showStart = $totalFiltered === 0 ? 0 : (($page - 1) * $pageSize) + 1;
$showEnd = min($totalFiltered, $page * $pageSize);

$filterUrl = static function (array $overrides) use ($filterCourtId, $filterTypeId, $search, $statusFilter, $sort, $page, $pageSize): string {
    $merged = array_merge([
        'court_id'  => $filterCourtId ?? 0,
        'type_id'   => $filterTypeId ?? 0,
        'search'    => $search,
        'status'    => $statusFilter,
        'sort'      => $sort,
        'page'      => $page,
        'page_size' => $pageSize,
    ], $overrides);
    $clean = [];
    if ((int) $merged['court_id'] > 0) { $clean['court_id'] = (int) $merged['court_id']; }
    if ((int) $merged['type_id'] > 0) { $clean['type_id'] = (int) $merged['type_id']; }
    if ($merged['search'] !== '') { $clean['search'] = $merged['search']; }
    if (in_array($merged['status'], ['active', 'inactive'], true)) { $clean['status'] = $merged['status']; }
    if ($merged['sort'] !== 'name_asc') { $clean['sort'] = $merged['sort']; }
    if ((int) $merged['page'] > 1) { $clean['page'] = (int) $merged['page']; }
    if ((int) $merged['page_size'] !== 10) { $clean['page_size'] = (int) $merged['page_size']; }
    return '/admin/sections/index.php' . (count($clean) > 0 ? '?' . http_build_query($clean) : '');
};

$sectionIcon = static function (string $typeCode): array {
    return match (strtoupper($typeCode)) {
        'SEALING'        => ['cls' => 'sec-ico-sealing',  'svg' => '<path d="M9 12V7.5A3 3 0 0 1 15 7.5V12M5 17.5H19M6.5 14.5H17.5L18.5 17.5H5.5L6.5 14.5ZM8 20H16" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>'],
        'SCRUTINY'       => ['cls' => 'sec-ico-scrutiny', 'svg' => '<rect x="5" y="4.5" width="14" height="16" rx="2" stroke="currentColor" stroke-width="1.8"/><path d="M9 4.5H15V6.5H9Z" stroke="currentColor" stroke-width="1.6"/><path d="M8.5 13L11 15.5L15.5 10.5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>'],
        'BENCH_CLERK'    => ['cls' => 'sec-ico-bench',    'svg' => '<path d="M3.5 7.5A2 2 0 0 1 5.5 5.5H9.5L11.5 8H18.5A2 2 0 0 1 20.5 10V11M4 18.5L5.8 11H21L19 18.5H4Z" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/>'],
        'COURT_HALL'     => ['cls' => 'sec-ico-hall',     'svg' => '<path d="M3 10L12 4L21 10H3ZM5 10V18M9.5 10V18M14.5 10V18M19 10V18M3 19.5H21" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>'],
        'COPY'           => ['cls' => 'sec-ico-copy',     'svg' => '<rect x="8" y="8" width="11.5" height="12.5" rx="1.5" stroke="currentColor" stroke-width="1.8"/><path d="M16 8V5.5A1.5 1.5 0 0 0 14.5 4H6A1.5 1.5 0 0 0 4.5 5.5V15A1.5 1.5 0 0 0 6 16.5H8" stroke="currentColor" stroke-width="1.8"/>'],
        'STENO'          => ['cls' => 'sec-ico-steno',    'svg' => '<path d="M7 3.5H14L18.5 8V20.5H7Z" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/><path d="M14 3.5V8H18.5M9.5 12H15.5M9.5 15.5H14" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/>'],
        'MISCELLANEOUS'  => ['cls' => 'sec-ico-misc',     'svg' => '<path d="M12 4L20 8L12 12L4 8L12 4ZM4 12L12 16L20 12M4 16L12 20L20 16" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>'],
        'RECORD_SECTION' => ['cls' => 'sec-ico-record',   'svg' => '<rect x="3.5" y="4.5" width="17" height="4.5" rx="1" stroke="currentColor" stroke-width="1.8"/><path d="M5 9V18A1.5 1.5 0 0 0 6.5 19.5H17.5A1.5 1.5 0 0 0 19 18V9M9.5 13H14.5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/>'],
        'STORE_ROOM'     => ['cls' => 'sec-ico-store',    'svg' => '<path d="M3 10L12 5L21 10V19.5H3V10ZM8 19.5V14H16V19.5M8 16.8H16" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>'],
        default          => ['cls' => 'ico-navy',         'svg' => '<path d="M4.5 20V5.5A1.5 1.5 0 0 1 6 4H14A1.5 1.5 0 0 1 15.5 5.5V20M15.5 9.5H18A1.5 1.5 0 0 1 19.5 11V20M3 20H21" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/>'],
    };
};

$secMetaText = static function (string $name, string $code, string $typeName): string {
    $normName = strtolower((string) preg_replace('/\s+/', ' ', trim($name)));
    $normType = strtolower((string) preg_replace('/\s+/', ' ', trim($typeName)));
    if ($normType === '' || $normName === $normType) {
        return $code;
    }
    return $code . ' · ' . $typeName;
};

AdminLayout::begin('Section Management', 'sections', $authUser, [
    ['label' => 'Section Management', 'href' => null],
]);
?>
<link rel="stylesheet" href="/assets/css/admin-sections.css?v=5.1">

<div class="sec-root"
     id="sec-page"
     data-api-url="/admin/api/sections.php"
     data-preselect-court="<?= e($preselectCourtId) ?>"
     data-reopen-drawer="<?= e($reopenDrawer) ?>"
     data-has-error="<?= $error !== '' ? '1' : '0' ?>">

    <!-- 1. Page Header -->
    <div class="sec-head">
        <div>
            <p class="sec-eyebrow">Organisation Management</p>
            <h1 class="sec-title">Section Management</h1>
            <p class="sec-subtitle">Manage court sections, physical work tables and assigned staff across Salem District Judiciary.</p>
        </div>
        <div class="sec-head-actions">
            <a class="sec-btn" href="/admin/common-filing/index.php">Common Filing</a>
            <button type="button" class="sec-btn sec-btn-primary sec-btn-add" id="sec-open-add-btn" <?= count($activeCourts) === 0 ? 'disabled aria-disabled="true"' : '' ?>>
                <svg viewBox="0 0 24 24" width="17" height="17" fill="none" aria-hidden="true">
                    <path d="M12 5V19M5 12H19" stroke="currentColor" stroke-width="2.1" stroke-linecap="round"/>
                </svg>
                <span>Add Section</span>
            </button>
        </div>
    </div>

    <?php if (count($activeCourts) === 0): ?>
        <div class="sec-notice sec-notice-warn" role="status">
            <span>Configure at least one active court in <a href="/admin/courts/index.php"><strong>Court Management</strong></a> before adding court sections.</span>
        </div>
    <?php endif; ?>

    <?php if ($error !== '' && $reopenDrawer === ''): ?>
        <div class="sec-notice sec-notice-error" role="alert"><?= e($error) ?></div>
    <?php endif; ?>

    <!-- 2. Statistics Cards (Scoped to Selected Court or District-wide; excludes Common Filing) -->
    <section class="sec-stats-grid" aria-label="Section Statistics">
        <a class="sec-stat-card<?= $statusFilter === '' ? ' is-selected' : '' ?>" href="<?= e($filterUrl(['status' => '', 'page' => 1])) ?>">
            <div class="sec-stat-top">
                <span class="sec-stat-label">Total Sections</span>
                <span class="sec-stat-ico ico-navy" aria-hidden="true">
                    <svg viewBox="0 0 24 24" width="19" height="19" fill="none"><path d="M4.5 20V5.5A1.5 1.5 0 0 1 6 4H14A1.5 1.5 0 0 1 15.5 5.5V20M15.5 9.5H18A1.5 1.5 0 0 1 19.5 11V20M3 20H21M8 8H12M8 12H12M8 16H12" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
                </span>
            </div>
            <div class="sec-stat-val"><?= e($stats['total_sections']) ?></div>
            <div class="sec-stat-note"><?= $filterCourtId !== null ? 'Selected court sections' : 'Court-specific sections' ?></div>
        </a>

        <a class="sec-stat-card is-active<?= $statusFilter === 'active' ? ' is-selected' : '' ?>" href="<?= e($filterUrl(['status' => 'active', 'page' => 1])) ?>">
            <div class="sec-stat-top">
                <span class="sec-stat-label">Active Sections</span>
                <span class="sec-stat-ico ico-green" aria-hidden="true">
                    <svg viewBox="0 0 24 24" width="19" height="19" fill="none"><circle cx="12" cy="12" r="8.5" stroke="currentColor" stroke-width="1.8"/><path d="M8.5 12.2L11 14.7L15.8 9.6" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"/></svg>
                </span>
            </div>
            <div class="sec-stat-val"><?= e($stats['active_sections']) ?></div>
            <div class="sec-stat-note">Operational sections</div>
        </a>

        <a class="sec-stat-card is-inactive<?= $statusFilter === 'inactive' ? ' is-selected' : '' ?>" href="<?= e($filterUrl(['status' => 'inactive', 'page' => 1])) ?>">
            <div class="sec-stat-top">
                <span class="sec-stat-label">Inactive Sections</span>
                <span class="sec-stat-ico ico-amber" aria-hidden="true">
                    <svg viewBox="0 0 24 24" width="19" height="19" fill="none"><circle cx="12" cy="12" r="8.5" stroke="currentColor" stroke-width="1.8"/><path d="M9.5 9V15M14.5 9V15" stroke="currentColor" stroke-width="1.9" stroke-linecap="round"/></svg>
                </span>
            </div>
            <div class="sec-stat-val"><?= e($stats['inactive_sections']) ?></div>
            <div class="sec-stat-note">Deactivated / paused</div>
        </a>

        <div class="sec-stat-card">
            <div class="sec-stat-top">
                <span class="sec-stat-label">Physical Work Tables</span>
                <span class="sec-stat-ico ico-gold" aria-hidden="true">
                    <svg viewBox="0 0 24 24" width="19" height="19" fill="none"><rect x="3.5" y="4.5" width="17" height="15" rx="2" stroke="currentColor" stroke-width="1.8"/><path d="M3.5 9.5H20.5M9.5 9.5V19.5M14.5 9.5V19.5" stroke="currentColor" stroke-width="1.8"/></svg>
                </span>
            </div>
            <div class="sec-stat-val"><?= e($stats['work_tables']) ?></div>
            <div class="sec-stat-note"><?= $filterCourtId !== null ? 'Tables in selected court' : 'Across court sections' ?></div>
        </div>
    </section>

    <!-- 3. Section Directory Panel -->
    <section class="sec-panel" aria-labelledby="sec-dir-heading">
        <div class="sec-panel-head">
            <div>
                <h2 class="sec-panel-title" id="sec-dir-heading">
                    Section Directory <span class="sec-count-pill"><?= e($totalFiltered) ?></span>
                </h2>
                <p class="sec-panel-sub">Shared district Common Filing Section is managed separately and excluded here.</p>
            </div>
        </div>

        <!-- Court Selection & Filters -->
        <div class="sec-toolbar-wrap">
            <form method="get" action="/admin/sections/index.php" class="sec-toolbar" id="sec-filter-form">
                <select name="court_id" id="sec-filter-court" class="sec-select sec-select-court" aria-label="Select court">
                    <option value="">All Courts</option>
                    <?php foreach ($courts as $court): ?>
                        <option value="<?= e($court['court_id']) ?>" <?= $filterCourtId === (int) $court['court_id'] ? 'selected' : '' ?>>
                            <?= e($court['court_name']) ?> (<?= e($court['court_code']) ?>)
                        </option>
                    <?php endforeach; ?>
                </select>

                <div class="sec-search-wrap">
                    <svg class="sec-search-ico" viewBox="0 0 24 24" width="17" height="17" fill="none" aria-hidden="true">
                        <circle cx="11" cy="11" r="6.5" stroke="currentColor" stroke-width="1.9"/>
                        <path d="M16 16L20.5 20.5" stroke="currentColor" stroke-width="1.9" stroke-linecap="round"/>
                    </svg>
                    <input type="search"
                           id="sec-search-input"
                           name="search"
                           class="sec-input sec-search-input"
                           value="<?= e($search) ?>"
                           placeholder="Search section name or code"
                           aria-label="Search section name or code">
                </div>

                <select name="type_id" id="sec-filter-type" class="sec-select" aria-label="Filter by section type">
                    <option value="">All Section Types</option>
                    <?php foreach ($sectionTypes as $st): ?>
                        <option value="<?= e($st['section_type_id']) ?>" <?= $filterTypeId === (int) $st['section_type_id'] ? 'selected' : '' ?>>
                            <?= e($st['type_name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <select name="status" id="sec-filter-status" class="sec-select" aria-label="Filter by status">
                    <option value="">All Statuses</option>
                    <option value="active" <?= $statusFilter === 'active' ? 'selected' : '' ?>>Active</option>
                    <option value="inactive" <?= $statusFilter === 'inactive' ? 'selected' : '' ?>>Inactive</option>
                </select>

                <select name="sort" id="sec-filter-sort" class="sec-select" aria-label="Sort sections">
                    <option value="name_asc" <?= $sort === 'name_asc' ? 'selected' : '' ?>>Section Name A–Z</option>
                    <option value="name_desc" <?= $sort === 'name_desc' ? 'selected' : '' ?>>Section Name Z–A</option>
                    <option value="court_asc" <?= $sort === 'court_asc' ? 'selected' : '' ?>>Court Name A–Z</option>
                    <option value="order_asc" <?= $sort === 'order_asc' ? 'selected' : '' ?>>Display Order</option>
                </select>

                <input type="hidden" name="page_size" value="<?= e($pageSize) ?>">

                <div class="sec-toolbar-btns">
                    <button type="submit" class="sec-btn sec-btn-primary">Apply</button>
                    <?php if ($hasActiveFilters): ?>
                        <a class="sec-btn" href="/admin/sections/index.php">Reset Filters</a>
                    <?php endif; ?>
                </div>
            </form>
        </div>

        <div class="sec-panel-body">
            <?php if ($stats['total_sections'] === 0 && !$hasActiveFilters): ?>
                <div class="sec-empty">
                    <div class="sec-empty-ico" aria-hidden="true">
                        <svg viewBox="0 0 24 24" width="28" height="28" fill="none"><path d="M4.5 20V5.5A1.5 1.5 0 0 1 6 4H14A1.5 1.5 0 0 1 15.5 5.5V20M15.5 9.5H18A1.5 1.5 0 0 1 19.5 11V20M3 20H21" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
                    </div>
                    <h3 class="sec-empty-title">No sections configured</h3>
                    <p class="sec-empty-desc">Create a section under an existing court to begin tracking files.</p>
                    <button type="button" class="sec-btn sec-btn-primary" id="sec-empty-add-btn" <?= count($activeCourts) === 0 ? 'disabled' : '' ?>>Add Section</button>
                </div>
            <?php elseif ($stats['total_sections'] === 0 && $filterCourtId !== null && $search === '' && $filterTypeId === null && $statusFilter === ''): ?>
                <div class="sec-empty">
                    <div class="sec-empty-ico" aria-hidden="true">
                        <svg viewBox="0 0 24 24" width="28" height="28" fill="none"><path d="M4.5 20V5.5A1.5 1.5 0 0 1 6 4H14A1.5 1.5 0 0 1 15.5 5.5V20M3 20H21" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
                    </div>
                    <h3 class="sec-empty-title">No sections configured for this court</h3>
                    <p class="sec-empty-desc">Add a section to start organising physical work tables and custody.</p>
                    <button type="button" class="sec-btn sec-btn-primary" id="sec-empty-court-add-btn">Add Section</button>
                </div>
            <?php elseif ($totalFiltered === 0): ?>
                <div class="sec-empty">
                    <div class="sec-empty-ico" aria-hidden="true">
                        <svg viewBox="0 0 24 24" width="28" height="28" fill="none"><circle cx="11" cy="11" r="6.5" stroke="currentColor" stroke-width="1.8"/><path d="M16 16L20.5 20.5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
                    </div>
                    <h3 class="sec-empty-title">No matching sections found</h3>
                    <p class="sec-empty-desc">Try adjusting your search or filter selections.</p>
                    <a class="sec-btn sec-btn-primary" href="/admin/sections/index.php">Reset Filters</a>
                </div>
            <?php else: ?>
                <!-- Desktop Table -->
                <div class="sec-table-wrap sec-desktop-only">
                    <table class="sec-table">
                        <thead>
                            <tr>
                                <th>Section Name &amp; Code</th>
                                <th>Court</th>
                                <th>Work Tables</th>
                                <th>Assigned Staff</th>
                                <th>Physical Bundles</th>
                                <th>Separate Docs</th>
                                <th>Status</th>
                                <th class="sec-col-actions">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($sections as $s): ?>
                                <?php $isAct = (bool) $s['is_active']; ?>
                                <tr>
                                    <td>
                                        <div class="sec-name-cell">
                                            <?php $ico = $sectionIcon((string) $s['type_code']); ?>
                                            <span class="sec-row-ico <?= e($ico['cls']) ?>" aria-hidden="true">
                                                <svg viewBox="0 0 24 24" width="16" height="16" fill="none"><?= $ico['svg'] ?></svg>
                                            </span>
                                            <div>
                                                <strong class="sec-name"><?= e($s['section_name']) ?></strong>
                                                <div class="sec-code"><?= e($secMetaText((string) $s['section_name'], (string) $s['section_code'], (string) $s['type_name'])) ?></div>
                                            </div>
                                        </div>
                                    </td>
                                    <td>
                                        <strong class="sec-court-name"><?= e($s['court_name'] ?? '—') ?></strong>
                                        <div class="sec-code"><?= e($s['court_code'] ?? '') ?></div>
                                    </td>
                                    <td><span class="sec-num-pill"><?= e($s['table_count']) ?></span></td>
                                    <td><span class="sec-num-text"><?= e($s['assigned_staff']) ?></span></td>
                                    <td>
                                        <?php if ((int) $s['bundle_count'] > 0): ?>
                                            <button type="button"
                                                    class="sec-count-btn"
                                                    data-sec-bundles="<?= e($s['section_id']) ?>"
                                                    data-court-id="<?= e($s['court_id']) ?>"
                                                    data-court-name="<?= e($s['court_name'] ?? '') ?>"
                                                    data-section-name="<?= e($s['section_name']) ?>">
                                                <?= e($s['bundle_count']) ?>
                                            </button>
                                        <?php else: ?>
                                            <span class="sec-count-zero">0</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ((int) $s['separate_documents'] > 0): ?>
                                            <button type="button"
                                                    class="sec-count-btn"
                                                    data-sec-docs="<?= e($s['section_id']) ?>"
                                                    data-court-id="<?= e($s['court_id']) ?>"
                                                    data-court-name="<?= e($s['court_name'] ?? '') ?>"
                                                    data-section-name="<?= e($s['section_name']) ?>">
                                                <?= e($s['separate_documents']) ?>
                                            </button>
                                        <?php else: ?>
                                            <span class="sec-count-zero">0</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <span class="sec-badge <?= $isAct ? 'is-active' : 'is-inactive' ?>">
                                            <span class="sec-dot" aria-hidden="true"></span>
                                            <?= $isAct ? 'Active' : 'Inactive' ?>
                                        </span>
                                    </td>
                                    <td class="sec-col-actions">
                                        <div class="sec-actions">
                                            <button type="button" class="sec-btn sec-btn-sm" data-view-section="<?= e($s['section_id']) ?>">View</button>
                                            <button type="button"
                                                    class="sec-btn sec-btn-sm"
                                                    data-edit-section="<?= e($s['section_id']) ?>"
                                                    data-court-label="<?= e(($s['court_name'] ?? '') . ' (' . ($s['court_code'] ?? '') . ')') ?>"
                                                    data-type-label="<?= e($s['type_name']) ?>"
                                                    data-section-name="<?= e($s['section_name']) ?>"
                                                    data-section-code="<?= e($s['section_code']) ?>">Edit</button>
                                            <div class="sec-more-wrap">
                                                <button type="button"
                                                        class="sec-btn sec-btn-sm sec-btn-icon"
                                                        data-more-toggle="<?= e($s['section_id']) ?>"
                                                        aria-haspopup="menu"
                                                        aria-expanded="false"
                                                        aria-label="More actions for <?= e($s['section_name']) ?>">
                                                    <svg viewBox="0 0 24 24" width="16" height="16" fill="currentColor" aria-hidden="true">
                                                        <circle cx="5" cy="12" r="1.8"/><circle cx="12" cy="12" r="1.8"/><circle cx="19" cy="12" r="1.8"/>
                                                    </svg>
                                                </button>
                                                <div class="sec-more-menu" role="menu" hidden>
                                                    <button type="button"
                                                            class="sec-more-item <?= $isAct ? 'is-danger' : 'is-success' ?>"
                                                            role="menuitem"
                                                            data-toggle-status="<?= e($s['section_id']) ?>"
                                                            data-target-status="<?= $isAct ? '0' : '1' ?>"
                                                            data-section-name="<?= e($s['section_name']) ?>"
                                                            data-section-code="<?= e($s['section_code']) ?>"
                                                            data-court-name="<?= e($s['court_name'] ?? '') ?>"
                                                            data-active-tables="<?= e($s['active_tables']) ?>"
                                                            data-active-assignments="<?= e($s['active_assignments']) ?>"
                                                            data-bundle-count="<?= e($s['bundle_count']) ?>">
                                                        <?= $isAct ? 'Deactivate Section' : 'Activate Section' ?>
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

                <!-- Mobile Section Cards -->
                <div class="sec-mobile-cards">
                    <?php foreach ($sections as $s): ?>
                        <?php $isAct = (bool) $s['is_active']; ?>
                        <div class="sec-mcard">
                            <div class="sec-mcard-head">
                                <div>
                                    <strong class="sec-name"><?= e($s['section_name']) ?></strong>
                                    <div class="sec-code"><?= e($secMetaText((string) $s['section_name'], (string) $s['section_code'], (string) $s['type_name'])) ?></div>
                                    <div class="sec-mcard-court"><?= e($s['court_name'] ?? '—') ?></div>
                                </div>
                                <span class="sec-badge <?= $isAct ? 'is-active' : 'is-inactive' ?>">
                                    <span class="sec-dot" aria-hidden="true"></span>
                                    <?= $isAct ? 'Active' : 'Inactive' ?>
                                </span>
                            </div>
                            <div class="sec-mcard-grid">
                                <div><span>Work Tables</span><strong><?= e($s['table_count']) ?></strong></div>
                                <div><span>Assigned Staff</span><strong><?= e($s['assigned_staff']) ?></strong></div>
                                <div><span>Physical Bundles</span><strong><?= e($s['bundle_count']) ?></strong></div>
                                <div><span>Separate Docs</span><strong><?= e($s['separate_documents']) ?></strong></div>
                            </div>
                            <div class="sec-mcard-actions">
                                <button type="button" class="sec-btn sec-btn-sm sec-btn-primary" data-view-section="<?= e($s['section_id']) ?>">View Details</button>
                                <button type="button"
                                        class="sec-btn sec-btn-sm"
                                        data-edit-section="<?= e($s['section_id']) ?>"
                                        data-court-label="<?= e(($s['court_name'] ?? '') . ' (' . ($s['court_code'] ?? '') . ')') ?>"
                                        data-type-label="<?= e($s['type_name']) ?>"
                                        data-section-name="<?= e($s['section_name']) ?>"
                                        data-section-code="<?= e($s['section_code']) ?>">Edit</button>
                                <button type="button"
                                        class="sec-btn sec-btn-sm <?= $isAct ? 'sec-btn-danger-outline' : 'sec-btn-success-outline' ?>"
                                        data-toggle-status="<?= e($s['section_id']) ?>"
                                        data-target-status="<?= $isAct ? '0' : '1' ?>"
                                        data-section-name="<?= e($s['section_name']) ?>"
                                        data-section-code="<?= e($s['section_code']) ?>"
                                        data-court-name="<?= e($s['court_name'] ?? '') ?>"
                                        data-active-tables="<?= e($s['active_tables']) ?>"
                                        data-active-assignments="<?= e($s['active_assignments']) ?>"
                                        data-bundle-count="<?= e($s['bundle_count']) ?>">
                                    <?= $isAct ? 'Deactivate' : 'Activate' ?>
                                </button>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>

                <!-- Pagination -->
                <div class="sec-pager-bar">
                    <span class="sec-pager-info">
                        Showing <?= e($showStart) ?>–<?= e($showEnd) ?> of <?= e($totalFiltered) ?> section<?= $totalFiltered === 1 ? '' : 's' ?>
                    </span>
                    <div class="sec-pager-controls">
                        <form method="get" action="/admin/sections/index.php" class="sec-pagesize-form">
                            <?php if ($filterCourtId !== null): ?><input type="hidden" name="court_id" value="<?= e($filterCourtId) ?>"><?php endif; ?>
                            <?php if ($filterTypeId !== null): ?><input type="hidden" name="type_id" value="<?= e($filterTypeId) ?>"><?php endif; ?>
                            <?php if ($search !== ''): ?><input type="hidden" name="search" value="<?= e($search) ?>"><?php endif; ?>
                            <?php if ($statusFilter !== ''): ?><input type="hidden" name="status" value="<?= e($statusFilter) ?>"><?php endif; ?>
                            <?php if ($sort !== 'name_asc'): ?><input type="hidden" name="sort" value="<?= e($sort) ?>"><?php endif; ?>
                            <select name="page_size" class="sec-select sec-select-sm" aria-label="Sections per page" id="sec-pagesize-select">
                                <?php foreach ([10, 25, 50, 100] as $sz): ?>
                                    <option value="<?= e($sz) ?>" <?= $pageSize === $sz ? 'selected' : '' ?>><?= e($sz) ?> / page</option>
                                <?php endforeach; ?>
                            </select>
                        </form>
                        <?php if ($totalPages > 1): ?>
                            <nav class="sec-pager" aria-label="Section directory pagination">
                                <a class="sec-btn sec-btn-sm<?= $page <= 1 ? ' is-disabled' : '' ?>"
                                   href="<?= e($filterUrl(['page' => max(1, $page - 1)])) ?>"
                                   <?= $page <= 1 ? 'aria-disabled="true" tabindex="-1"' : '' ?>>Previous</a>
                                <?php for ($p = 1; $p <= $totalPages; $p++): ?>
                                    <a class="sec-btn sec-btn-sm<?= $p === $page ? ' sec-btn-primary' : '' ?>"
                                       href="<?= e($filterUrl(['page' => $p])) ?>"
                                       <?= $p === $page ? 'aria-current="page"' : '' ?>><?= e($p) ?></a>
                                <?php endfor; ?>
                                <a class="sec-btn sec-btn-sm<?= $page >= $totalPages ? ' is-disabled' : '' ?>"
                                   href="<?= e($filterUrl(['page' => min($totalPages, $page + 1)])) ?>"
                                   <?= $page >= $totalPages ? 'aria-disabled="true" tabindex="-1"' : '' ?>>Next</a>
                            </nav>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>
        </div>
    </section>
</div>

<!-- Add / Edit Section Drawer -->
<div class="sec-backdrop" id="sec-form-backdrop" hidden>
    <div class="sec-drawer sec-drawer-form" role="dialog" aria-modal="true" aria-labelledby="sec-form-drawer-title">
        <div class="sec-drawer-head">
            <div class="sec-drawer-head-left">
                <span class="sec-drawer-ico ico-navy" aria-hidden="true">
                    <svg viewBox="0 0 24 24" width="20" height="20" fill="none"><path d="M4.5 20V5.5A1.5 1.5 0 0 1 6 4H14A1.5 1.5 0 0 1 15.5 5.5V20M15.5 9.5H18A1.5 1.5 0 0 1 19.5 11V20M3 20H21" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
                </span>
                <div>
                    <h2 class="sec-drawer-title" id="sec-form-drawer-title">Add Section</h2>
                    <p class="sec-drawer-sub" id="sec-form-drawer-sub">Create a section under a configured court.</p>
                </div>
            </div>
            <button type="button" class="sec-close" id="sec-form-close" aria-label="Close drawer">&times;</button>
        </div>

        <form method="post" action="/admin/sections/index.php" class="sec-drawer-form-el" id="sec-section-form" novalidate>
            <div class="sec-drawer-body">
                <?php if ($error !== '' && $reopenDrawer !== ''): ?>
                    <div class="sec-notice sec-notice-error sec-mb-14" role="alert" id="sec-form-error"><?= e($error) ?></div>
                <?php endif; ?>

                <?= SessionManager::csrfField() ?>
                <input type="hidden" name="action" id="sec-form-action" value="<?= $reopenDrawer === 'edit' ? 'update_section' : 'create_section' ?>">
                <input type="hidden" name="section_id" id="sec-form-section-id" value="<?= e($formValues['section_id']) ?>">
                <input type="hidden" name="court_label_readonly" id="sec-form-court-label-hidden" value="<?= e($formValues['court_label']) ?>">
                <input type="hidden" name="type_label_readonly" id="sec-form-type-label-hidden" value="<?= e($formValues['type_label']) ?>">
                <input type="hidden" name="return_court_id" value="<?= e($filterCourtId ?? 0) ?>">
                <input type="hidden" name="return_type_id" value="<?= e($filterTypeId ?? 0) ?>">
                <input type="hidden" name="return_search" value="<?= e($search) ?>">
                <input type="hidden" name="return_status" value="<?= e($statusFilter) ?>">
                <input type="hidden" name="return_sort" value="<?= e($sort) ?>">
                <input type="hidden" name="return_page" value="<?= e($page) ?>">
                <input type="hidden" name="return_page_size" value="<?= e($pageSize) ?>">

                <!-- Editable Court & Section Type (Add mode only) -->
                <div id="sec-create-only-fields">
                    <div class="sec-field">
                        <label class="sec-label" for="court_id">Select Court <span class="sec-req">*</span></label>
                        <select class="sec-input sec-input-lg" id="court_id" name="court_id" required>
                            <option value="">Select Court</option>
                            <?php foreach ($activeCourts as $court): ?>
                                <option value="<?= e($court['court_id']) ?>"
                                    <?= ((int) $formValues['court_id'] === (int) $court['court_id']) ? 'selected' : '' ?>>
                                    <?= e($court['court_name']) ?> (<?= e($court['court_code']) ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="sec-field">
                        <label class="sec-label" for="section_type_id">Section Type <span class="sec-req">*</span></label>
                        <select class="sec-input sec-input-lg" id="section_type_id" name="section_type_id" required>
                            <option value="">Select Section Type</option>
                            <?php foreach ($sectionTypes as $st): ?>
                                <option value="<?= e($st['section_type_id']) ?>"
                                    <?= ((int) $formValues['section_type_id'] === (int) $st['section_type_id']) ? 'selected' : '' ?>>
                                    <?= e($st['type_name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <span class="sec-help" id="sec-type-help" hidden></span>
                    </div>
                </div>

                <!-- Read-only Court & Section Type (Edit mode only — protects workflows & custody) -->
                <div id="sec-edit-readonly-fields" class="sec-readonly-box" hidden>
                    <div><span>Court</span><strong id="sec-ro-court">—</strong></div>
                    <div><span>Section Type</span><strong id="sec-ro-type">—</strong></div>
                </div>

                <div class="sec-field">
                    <label class="sec-label" for="section_name">Section Name <span class="sec-req">*</span></label>
                    <input class="sec-input sec-input-lg" type="text" id="section_name" name="section_name" maxlength="120" required
                           value="<?= e($formValues['section_name']) ?>" placeholder="e.g. Bench Clerk Section">
                </div>

                <div class="sec-field">
                    <div class="sec-label-row">
                        <label class="sec-label" for="section_code">Section Code <span class="sec-req">*</span></label>
                        <button type="button" class="sec-link-btn" id="sec-regen-code">Regenerate Code</button>
                    </div>
                    <input class="sec-input sec-input-lg sec-mono" type="text" id="section_code" name="section_code" maxlength="50" required
                           value="<?= e($formValues['section_code']) ?>" placeholder="e.g. SLM-FMY-001-BC-01">
                    <span class="sec-help" id="sec-code-help">Automatically suggested. You can edit this code.</span>
                </div>
            </div>

            <div class="sec-drawer-foot">
                <button type="button" class="sec-btn" id="sec-form-cancel">Cancel</button>
                <button type="submit" class="sec-btn sec-btn-primary" id="sec-form-submit">Create Section</button>
            </div>
        </form>
    </div>
</div>

<!-- View Section Details Drawer (Tabbed + Drill-Down Back Stack) -->
<div class="sec-backdrop" id="sec-detail-backdrop" hidden>
    <div class="sec-drawer sec-drawer-detail" role="dialog" aria-modal="true" aria-labelledby="sec-detail-title">
        <div class="sec-drawer-head">
            <div class="sec-drawer-head-left">
                <button type="button" class="sec-btn sec-btn-sm" id="sec-detail-back" hidden>
                    <span aria-hidden="true">&larr;</span>
                    <span id="sec-detail-back-label">Back</span>
                </button>
                <div>
                    <h2 class="sec-drawer-title" id="sec-detail-title">Section Details</h2>
                    <p class="sec-drawer-sub" id="sec-detail-sub">Read-only section overview and custody summary</p>
                </div>
            </div>
            <button type="button" class="sec-close" id="sec-detail-close" aria-label="Close section details">&times;</button>
        </div>
        <div class="sec-drawer-body" id="sec-detail-body">
            <div class="sec-empty">Loading section details...</div>
        </div>
        <div class="sec-drawer-foot">
            <button type="button" class="sec-btn" id="sec-detail-close-btn">Close</button>
            <button type="button" class="sec-btn sec-btn-primary" id="sec-detail-edit-btn">Edit Section</button>
        </div>
    </div>
</div>

<!-- Activation / Deactivation Confirmation Dialog -->
<div class="sec-backdrop sec-dialog-backdrop" id="sec-confirm-backdrop" hidden>
    <div class="sec-dialog" role="alertdialog" aria-modal="true" aria-labelledby="sec-confirm-title" aria-describedby="sec-confirm-desc">
        <h2 class="sec-dialog-title" id="sec-confirm-title">Confirm Action</h2>
        <div class="sec-dialog-body" id="sec-confirm-desc"></div>
        <form method="post" action="/admin/sections/index.php" class="sec-dialog-foot">
            <?= SessionManager::csrfField() ?>
            <input type="hidden" name="action" value="toggle_section_status">
            <input type="hidden" name="section_id" id="sec-confirm-section-id" value="">
            <input type="hidden" name="target_status" id="sec-confirm-target-status" value="">
            <input type="hidden" name="return_court_id" value="<?= e($filterCourtId ?? 0) ?>">
            <input type="hidden" name="return_type_id" value="<?= e($filterTypeId ?? 0) ?>">
            <input type="hidden" name="return_search" value="<?= e($search) ?>">
            <input type="hidden" name="return_status" value="<?= e($statusFilter) ?>">
            <input type="hidden" name="return_sort" value="<?= e($sort) ?>">
            <input type="hidden" name="return_page" value="<?= e($page) ?>">
            <input type="hidden" name="return_page_size" value="<?= e($pageSize) ?>">
            <button type="button" class="sec-btn" id="sec-confirm-cancel">Cancel</button>
            <button type="submit" class="sec-btn sec-btn-primary" id="sec-confirm-submit">Confirm</button>
        </form>
    </div>
</div>

<!-- Unsaved Changes Discard Dialog -->
<div class="sec-backdrop sec-dialog-backdrop" id="sec-discard-backdrop" hidden>
    <div class="sec-dialog" role="alertdialog" aria-modal="true" aria-labelledby="sec-discard-title">
        <h2 class="sec-dialog-title" id="sec-discard-title">Discard unsaved changes?</h2>
        <p class="sec-dialog-text">You have unsaved changes in the section form. Closing now will discard them.</p>
        <div class="sec-dialog-foot">
            <button type="button" class="sec-btn" id="sec-discard-stay">Keep Editing</button>
            <button type="button" class="sec-btn sec-btn-danger" id="sec-discard-confirm">Discard Changes</button>
        </div>
    </div>
</div>

<script src="/assets/js/admin-sections.js?v=5.1" defer></script>
<?php
AdminLayout::end();

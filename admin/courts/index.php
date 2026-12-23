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
    $q = trim((string) ($src['search'] ?? ''));
    $st = trim((string) ($src['status'] ?? ''));
    $sort = trim((string) ($src['sort'] ?? ''));
    $page = isset($src['page']) ? (int) $src['page'] : 1;
    $ps = isset($src['page_size']) ? (int) $src['page_size'] : 10;
    if ($q !== '') {
        $params['search'] = $q;
    }
    if (in_array($st, ['active', 'inactive'], true)) {
        $params['status'] = $st;
    }
    if (in_array($sort, ['name_asc', 'name_desc', 'code_asc', 'order_asc'], true) && $sort !== 'name_asc') {
        $params['sort'] = $sort;
    }
    if ($page > 1) {
        $params['page'] = $page;
    }
    if (in_array($ps, [10, 20, 33], true) && $ps !== 10) {
        $params['page_size'] = $ps;
    }
    return '/admin/courts/index.php' . (count($params) > 0 ? '?' . http_build_query($params) : '');
};

$error = '';
$reopenDrawer = ''; // 'create' | 'edit'
$formValues = [
    'court_id'       => '',
    'court_code'     => '',
    'court_name'     => '',
    'court_category' => 'DISTRICT_COURT',
    'display_order'  => '',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    AccessControl::verifyCsrfOrAbort();
    $action = (string) ($_POST['action'] ?? '');
    $returnUrl = $buildReturnUrl([
        'search'    => $_POST['return_search'] ?? '',
        'status'    => $_POST['return_status'] ?? '',
        'sort'      => $_POST['return_sort'] ?? '',
        'page'      => $_POST['return_page'] ?? 1,
        'page_size' => $_POST['return_page_size'] ?? 10,
    ]);

    try {
        if ($action === 'create_court') {
            $newId = OrganisationService::createCourt($pdo, $_POST, (int) $authUser['user_id'], jt_client_ip());
            SessionManager::setFlash('success', 'Court created successfully.');
            jt_redirect($returnUrl);
        } elseif ($action === 'update_court') {
            $courtId = Validator::validatePositiveInt($_POST['court_id'] ?? null, 'Court ID');
            OrganisationService::updateCourt($pdo, $courtId, $_POST, (int) $authUser['user_id'], jt_client_ip());
            SessionManager::setFlash('success', 'Court details updated successfully.');
            jt_redirect($returnUrl);
        } elseif ($action === 'toggle_court_status') {
            $courtId = Validator::validatePositiveInt($_POST['court_id'] ?? null, 'Court ID');
            $targetActive = ($_POST['target_status'] ?? '') === '1';
            OrganisationService::setCourtActive($pdo, $courtId, $targetActive, (int) $authUser['user_id'], jt_client_ip());
            SessionManager::setFlash('success', $targetActive ? 'Court activated successfully.' : 'Court deactivated successfully.');
            jt_redirect($returnUrl);
        }
    } catch (Throwable $e) {
        $error = $e instanceof InvalidArgumentException || $e instanceof RuntimeException
            ? $e->getMessage()
            : 'Unable to complete court operation.';
        if ($action === 'create_court' || $action === 'update_court') {
            $reopenDrawer = $action === 'update_court' ? 'edit' : 'create';
            $formValues = [
                'court_id'       => (string) ($_POST['court_id'] ?? ''),
                'court_code'     => (string) ($_POST['court_code'] ?? ''),
                'court_name'     => (string) ($_POST['court_name'] ?? ''),
                'court_category' => (string) ($_POST['court_category'] ?? 'DISTRICT_COURT'),
                'display_order'  => (string) ($_POST['display_order'] ?? ''),
            ];
        }
    }
}

$search = trim(Validator::cleanString($_GET['search'] ?? ($_POST['return_search'] ?? ''), 100));
$statusFilter = Validator::cleanString($_GET['status'] ?? ($_POST['return_status'] ?? ''), 20);
if (!in_array($statusFilter, ['active', 'inactive'], true)) {
    $statusFilter = '';
}
$sort = Validator::cleanString($_GET['sort'] ?? ($_POST['return_sort'] ?? 'name_asc'), 20);
if (!in_array($sort, ['name_asc', 'name_desc', 'code_asc', 'order_asc'], true)) {
    $sort = 'name_asc';
}
$page = max(1, (int) ($_GET['page'] ?? ($_POST['return_page'] ?? 1)));
$pageSize = (int) ($_GET['page_size'] ?? ($_POST['return_page_size'] ?? 10));
if (!in_array($pageSize, [10, 20, 33], true)) {
    $pageSize = 10;
}

$stats = OrganisationService::getCourtStats($pdo);
$dir = OrganisationService::listCourtsDirectory($pdo, $search, $statusFilter, $sort, $page, $pageSize);
$courts = $dir['items'];
$totalFiltered = (int) $dir['total'];
$page = (int) $dir['page'];
$totalPages = (int) $dir['total_pages'];

$capacityReached = $stats['remaining_capacity'] <= 0;
$nextOrder = min(100, $stats['total_courts'] + 1);
$hasActiveFilters = ($search !== '' || $statusFilter !== '' || $sort !== 'name_asc');

$filterUrl = static function (array $overrides) use ($search, $statusFilter, $sort, $page, $pageSize): string {
    $merged = array_merge([
        'search'    => $search,
        'status'    => $statusFilter,
        'sort'      => $sort,
        'page'      => $page,
        'page_size' => $pageSize,
    ], $overrides);
    $clean = [];
    if ($merged['search'] !== '') { $clean['search'] = $merged['search']; }
    if (in_array($merged['status'], ['active', 'inactive'], true)) { $clean['status'] = $merged['status']; }
    if ($merged['sort'] !== 'name_asc') { $clean['sort'] = $merged['sort']; }
    if ((int) $merged['page'] > 1) { $clean['page'] = (int) $merged['page']; }
    if ((int) $merged['page_size'] !== 10) { $clean['page_size'] = (int) $merged['page_size']; }
    return '/admin/courts/index.php' . (count($clean) > 0 ? '?' . http_build_query($clean) : '');
};

$showStart = $totalFiltered === 0 ? 0 : (($page - 1) * $pageSize) + 1;
$showEnd = min($totalFiltered, $page * $pageSize);

AdminLayout::begin('Court Management', 'courts', $authUser, [
    ['label' => 'Court Management', 'href' => null],
]);
?>
<link rel="stylesheet" href="/assets/css/admin-courts.css?v=4.0">

<div class="crt-root"
     id="crt-page"
     data-api-url="/admin/api/courts.php"
     data-next-order="<?= e($nextOrder) ?>"
     data-capacity-reached="<?= $capacityReached ? '1' : '0' ?>"
     data-reopen-drawer="<?= e($reopenDrawer) ?>"
     data-has-error="<?= $error !== '' ? '1' : '0' ?>">

    <!-- 1. Page Header -->
    <div class="crt-head">
        <div>
            <p class="crt-eyebrow">Organisation Management</p>
            <h1 class="crt-title">Court Management</h1>
            <p class="crt-subtitle">Manage courts and their organisational configuration across Salem District Judiciary.</p>
        </div>
        <div class="crt-head-actions">
            <button type="button"
                    class="crt-btn crt-btn-primary crt-btn-add"
                    id="crt-open-add-btn"
                    <?= $capacityReached ? 'disabled aria-disabled="true"' : '' ?>>
                <svg viewBox="0 0 24 24" width="17" height="17" fill="none" aria-hidden="true">
                    <path d="M12 5V19M5 12H19" stroke="currentColor" stroke-width="2.1" stroke-linecap="round"/>
                </svg>
                <span>Add Court</span>
            </button>
        </div>
    </div>

    <?php if ($capacityReached): ?>
        <div class="crt-notice crt-notice-warn" role="status">
            <svg viewBox="0 0 24 24" width="18" height="18" fill="none" aria-hidden="true">
                <circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="1.9"/>
                <path d="M12 8V12.5M12 16H12.01" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>
            </svg>
            <span>The maximum capacity of <?= e($stats['max_courts']) ?> courts has been reached. Existing courts can still be viewed, edited, or managed below.</span>
        </div>
    <?php endif; ?>

    <?php if ($error !== '' && $reopenDrawer === ''): ?>
        <div class="crt-notice crt-notice-error" role="alert">
            <span><?= e($error) ?></span>
        </div>
    <?php endif; ?>

    <!-- 2. Court Statistics Cards (Always district-wide, unfiltered) -->
    <section class="crt-stats-grid" aria-label="Court Statistics">
        <a class="crt-stat-card<?= $statusFilter === '' ? ' is-selected' : '' ?>" href="<?= e($filterUrl(['status' => '', 'page' => 1])) ?>">
            <div class="crt-stat-top">
                <span class="crt-stat-label">Total Courts</span>
                <span class="crt-stat-ico ico-navy" aria-hidden="true">
                    <svg viewBox="0 0 24 24" width="19" height="19" fill="none"><path d="M3 10L12 4L21 10H3ZM5 10V18M9.5 10V18M14.5 10V18M19 10V18M3 19.5H21" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
                </span>
            </div>
            <div class="crt-stat-val"><?= e($stats['total_courts']) ?> <span class="crt-stat-cap">/ <?= e($stats['max_courts']) ?></span></div>
            <div class="crt-stat-note">Configured across district</div>
        </a>

        <a class="crt-stat-card is-active<?= $statusFilter === 'active' ? ' is-selected' : '' ?>" href="<?= e($filterUrl(['status' => 'active', 'page' => 1])) ?>">
            <div class="crt-stat-top">
                <span class="crt-stat-label">Active Courts</span>
                <span class="crt-stat-ico ico-green" aria-hidden="true">
                    <svg viewBox="0 0 24 24" width="19" height="19" fill="none"><circle cx="12" cy="12" r="8.5" stroke="currentColor" stroke-width="1.8"/><path d="M8.5 12.2L11 14.7L15.8 9.6" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"/></svg>
                </span>
            </div>
            <div class="crt-stat-val"><?= e($stats['active_courts']) ?></div>
            <div class="crt-stat-note">Operational in directory</div>
        </a>

        <a class="crt-stat-card is-inactive<?= $statusFilter === 'inactive' ? ' is-selected' : '' ?>" href="<?= e($filterUrl(['status' => 'inactive', 'page' => 1])) ?>">
            <div class="crt-stat-top">
                <span class="crt-stat-label">Inactive Courts</span>
                <span class="crt-stat-ico ico-amber" aria-hidden="true">
                    <svg viewBox="0 0 24 24" width="19" height="19" fill="none"><circle cx="12" cy="12" r="8.5" stroke="currentColor" stroke-width="1.8"/><path d="M9.5 9V15M14.5 9V15" stroke="currentColor" stroke-width="1.9" stroke-linecap="round"/></svg>
                </span>
            </div>
            <div class="crt-stat-val"><?= e($stats['inactive_courts']) ?></div>
            <div class="crt-stat-note">Deactivated / paused</div>
        </a>

        <div class="crt-stat-card is-capacity">
            <div class="crt-stat-top">
                <span class="crt-stat-label">Remaining Capacity</span>
                <span class="crt-stat-ico ico-gold" aria-hidden="true">
                    <svg viewBox="0 0 24 24" width="19" height="19" fill="none"><rect x="3.5" y="4" width="7" height="7" rx="1.5" stroke="currentColor" stroke-width="1.8"/><rect x="13.5" y="4" width="7" height="7" rx="1.5" stroke="currentColor" stroke-width="1.8"/><rect x="3.5" y="13" width="7" height="7" rx="1.5" stroke="currentColor" stroke-width="1.8"/><rect x="13.5" y="13" width="7" height="7" rx="1.5" stroke="currentColor" stroke-width="1.8"/></svg>
                </span>
            </div>
            <div class="crt-stat-val"><?= e($stats['remaining_capacity']) ?></div>
            <div class="crt-stat-note">Slots available of <?= e($stats['max_courts']) ?></div>
        </div>
    </section>

    <!-- 3. Court Directory Panel -->
    <section class="crt-panel" aria-labelledby="crt-dir-heading">
        <div class="crt-panel-head">
            <div>
                <h2 class="crt-panel-title" id="crt-dir-heading">
                    Court Directory <span class="crt-count-pill"><?= e($totalFiltered) ?></span>
                </h2>
                <p class="crt-panel-sub">Shared district Common Filing Section is excluded from individual court section counts.</p>
            </div>
        </div>

        <!-- Search, Filter & Sort Toolbar -->
        <div class="crt-toolbar-wrap">
            <form method="get" action="/admin/courts/index.php" class="crt-toolbar" id="crt-filter-form">
                <div class="crt-search-wrap">
                    <svg class="crt-search-ico" viewBox="0 0 24 24" width="17" height="17" fill="none" aria-hidden="true">
                        <circle cx="11" cy="11" r="6.5" stroke="currentColor" stroke-width="1.9"/>
                        <path d="M16 16L20.5 20.5" stroke="currentColor" stroke-width="1.9" stroke-linecap="round"/>
                    </svg>
                    <input type="search"
                           id="crt-search-input"
                           name="search"
                           class="crt-input crt-search-input"
                           value="<?= e($search) ?>"
                           placeholder="Search court name or code"
                           aria-label="Search court name or code">
                </div>

                <select name="status" id="crt-status-select" class="crt-select" aria-label="Filter by status">
                    <option value="">All Statuses</option>
                    <option value="active" <?= $statusFilter === 'active' ? 'selected' : '' ?>>Active</option>
                    <option value="inactive" <?= $statusFilter === 'inactive' ? 'selected' : '' ?>>Inactive</option>
                </select>

                <select name="sort" id="crt-sort-select" class="crt-select" aria-label="Sort courts">
                    <option value="name_asc" <?= $sort === 'name_asc' ? 'selected' : '' ?>>Court Name A–Z</option>
                    <option value="name_desc" <?= $sort === 'name_desc' ? 'selected' : '' ?>>Court Name Z–A</option>
                    <option value="code_asc" <?= $sort === 'code_asc' ? 'selected' : '' ?>>Court Code A–Z</option>
                    <option value="order_asc" <?= $sort === 'order_asc' ? 'selected' : '' ?>>Display Order</option>
                </select>

                <input type="hidden" name="page_size" value="<?= e($pageSize) ?>">

                <div class="crt-toolbar-btns">
                    <button type="submit" class="crt-btn crt-btn-primary">Apply</button>
                    <?php if ($hasActiveFilters): ?>
                        <a class="crt-btn" href="/admin/courts/index.php">Reset Filters</a>
                    <?php endif; ?>
                </div>
            </form>
        </div>

        <div class="crt-panel-body">
            <?php if ($stats['total_courts'] === 0): ?>
                <div class="crt-empty">
                    <div class="crt-empty-ico" aria-hidden="true">
                        <svg viewBox="0 0 24 24" width="28" height="28" fill="none"><path d="M3 10L12 4L21 10H3ZM5 10V18M9.5 10V18M14.5 10V18M19 10V18M3 19.5H21" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
                    </div>
                    <h3 class="crt-empty-title">No courts configured</h3>
                    <p class="crt-empty-desc">Add your first court to begin configuring the district organisation.</p>
                    <button type="button" class="crt-btn crt-btn-primary" id="crt-empty-add-btn">Add Court</button>
                </div>
            <?php elseif ($totalFiltered === 0): ?>
                <div class="crt-empty">
                    <div class="crt-empty-ico" aria-hidden="true">
                        <svg viewBox="0 0 24 24" width="28" height="28" fill="none"><circle cx="11" cy="11" r="6.5" stroke="currentColor" stroke-width="1.8"/><path d="M16 16L20.5 20.5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
                    </div>
                    <h3 class="crt-empty-title">No matching courts found</h3>
                    <p class="crt-empty-desc">Try another court name or code, or reset your filters.</p>
                    <a class="crt-btn crt-btn-primary" href="/admin/courts/index.php">Reset Filters</a>
                </div>
            <?php else: ?>
                <!-- Desktop Table -->
                <div class="crt-table-wrap crt-desktop-only">
                    <table class="crt-table">
                        <thead>
                            <tr>
                                <th>Court Name &amp; Code</th>
                                <th>Sections</th>
                                <th>Work Tables</th>
                                <th>Assigned Staff</th>
                                <th>Total Cases</th>
                                <th>Status</th>
                                <th class="crt-col-actions">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($courts as $c): ?>
                                <?php $isAct = (bool) $c['is_active']; ?>
                                <tr>
                                    <td>
                                        <div class="crt-name-cell">
                                            <span class="crt-row-ico" aria-hidden="true">
                                                <svg viewBox="0 0 24 24" width="16" height="16" fill="none"><path d="M3 10L12 4L21 10H3ZM5 10V18M9.5 10V18M14.5 10V18M19 10V18M3 19.5H21" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
                                            </span>
                                            <div>
                                                <strong class="crt-court-name"><?= e($c['court_name']) ?></strong>
                                                <div class="crt-court-code"><?= e($c['court_code']) ?></div>
                                            </div>
                                        </div>
                                    </td>
                                    <td><span class="crt-num-pill"><?= e($c['section_count']) ?></span></td>
                                    <td><span class="crt-num-pill"><?= e($c['table_count']) ?></span></td>
                                    <td><span class="crt-num-text"><?= e($c['assigned_staff']) ?></span></td>
                                    <td><strong><?= e($c['total_cases']) ?></strong></td>
                                    <td>
                                        <span class="crt-badge <?= $isAct ? 'is-active' : 'is-inactive' ?>">
                                            <span class="crt-dot" aria-hidden="true"></span>
                                            <?= $isAct ? 'Active' : 'Inactive' ?>
                                        </span>
                                    </td>
                                    <td class="crt-col-actions">
                                        <div class="crt-actions">
                                            <button type="button"
                                                    class="crt-btn crt-btn-sm"
                                                    data-view-court="<?= e($c['court_id']) ?>">View</button>
                                            <button type="button"
                                                    class="crt-btn crt-btn-sm"
                                                    data-edit-court="<?= e($c['court_id']) ?>"
                                                    data-court-code="<?= e($c['court_code']) ?>"
                                                    data-court-name="<?= e($c['court_name']) ?>"
                                                    data-court-category="<?= e($c['court_category']) ?>"
                                                    data-display-order="<?= e($c['display_order']) ?>">Edit</button>
                                            <div class="crt-more-wrap">
                                                <button type="button"
                                                        class="crt-btn crt-btn-sm crt-btn-icon"
                                                        data-more-toggle="<?= e($c['court_id']) ?>"
                                                        aria-haspopup="menu"
                                                        aria-expanded="false"
                                                        aria-label="More actions for <?= e($c['court_name']) ?>">
                                                    <svg viewBox="0 0 24 24" width="16" height="16" fill="currentColor" aria-hidden="true">
                                                        <circle cx="5" cy="12" r="1.8"/><circle cx="12" cy="12" r="1.8"/><circle cx="19" cy="12" r="1.8"/>
                                                    </svg>
                                                </button>
                                                <div class="crt-more-menu" role="menu" hidden>
                                                    <button type="button"
                                                            class="crt-more-item <?= $isAct ? 'is-danger' : 'is-success' ?>"
                                                            role="menuitem"
                                                            data-toggle-status="<?= e($c['court_id']) ?>"
                                                            data-target-status="<?= $isAct ? '0' : '1' ?>"
                                                            data-court-name="<?= e($c['court_name']) ?>"
                                                            data-court-code="<?= e($c['court_code']) ?>"
                                                            data-active-sections="<?= e($c['active_sections']) ?>"
                                                            data-active-assignments="<?= e($c['active_assignments']) ?>">
                                                        <?= $isAct ? 'Deactivate Court' : 'Activate Court' ?>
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

                <!-- Mobile Court Cards -->
                <div class="crt-mobile-cards">
                    <?php foreach ($courts as $c): ?>
                        <?php $isAct = (bool) $c['is_active']; ?>
                        <div class="crt-mcard">
                            <div class="crt-mcard-head">
                                <div>
                                    <strong class="crt-court-name"><?= e($c['court_name']) ?></strong>
                                    <div class="crt-court-code"><?= e($c['court_code']) ?></div>
                                </div>
                                <span class="crt-badge <?= $isAct ? 'is-active' : 'is-inactive' ?>">
                                    <span class="crt-dot" aria-hidden="true"></span>
                                    <?= $isAct ? 'Active' : 'Inactive' ?>
                                </span>
                            </div>
                            <div class="crt-mcard-grid">
                                <div><span>Sections</span><strong><?= e($c['section_count']) ?></strong></div>
                                <div><span>Work Tables</span><strong><?= e($c['table_count']) ?></strong></div>
                                <div><span>Assigned Staff</span><strong><?= e($c['assigned_staff']) ?></strong></div>
                                <div><span>Total Cases</span><strong><?= e($c['total_cases']) ?></strong></div>
                            </div>
                            <div class="crt-mcard-actions">
                                <button type="button" class="crt-btn crt-btn-sm crt-btn-primary" data-view-court="<?= e($c['court_id']) ?>">View Details</button>
                                <button type="button"
                                        class="crt-btn crt-btn-sm"
                                        data-edit-court="<?= e($c['court_id']) ?>"
                                        data-court-code="<?= e($c['court_code']) ?>"
                                        data-court-name="<?= e($c['court_name']) ?>"
                                        data-court-category="<?= e($c['court_category']) ?>"
                                        data-display-order="<?= e($c['display_order']) ?>">Edit</button>
                                <button type="button"
                                        class="crt-btn crt-btn-sm <?= $isAct ? 'crt-btn-danger-outline' : 'crt-btn-success-outline' ?>"
                                        data-toggle-status="<?= e($c['court_id']) ?>"
                                        data-target-status="<?= $isAct ? '0' : '1' ?>"
                                        data-court-name="<?= e($c['court_name']) ?>"
                                        data-court-code="<?= e($c['court_code']) ?>"
                                        data-active-sections="<?= e($c['active_sections']) ?>"
                                        data-active-assignments="<?= e($c['active_assignments']) ?>">
                                    <?= $isAct ? 'Deactivate' : 'Activate' ?>
                                </button>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>

                <!-- Pagination -->
                <div class="crt-pager-bar">
                    <span class="crt-pager-info">
                        Showing <?= e($showStart) ?>–<?= e($showEnd) ?> of <?= e($totalFiltered) ?> court<?= $totalFiltered === 1 ? '' : 's' ?>
                    </span>
                    <div class="crt-pager-controls">
                        <form method="get" action="/admin/courts/index.php" class="crt-pagesize-form">
                            <?php if ($search !== ''): ?><input type="hidden" name="search" value="<?= e($search) ?>"><?php endif; ?>
                            <?php if ($statusFilter !== ''): ?><input type="hidden" name="status" value="<?= e($statusFilter) ?>"><?php endif; ?>
                            <?php if ($sort !== 'name_asc'): ?><input type="hidden" name="sort" value="<?= e($sort) ?>"><?php endif; ?>
                            <select name="page_size" class="crt-select crt-select-sm" aria-label="Courts per page" id="crt-pagesize-select">
                                <?php foreach ([10, 20, 33] as $sz): ?>
                                    <option value="<?= e($sz) ?>" <?= $pageSize === $sz ? 'selected' : '' ?>><?= e($sz) ?> / page</option>
                                <?php endforeach; ?>
                            </select>
                        </form>
                        <?php if ($totalPages > 1): ?>
                            <nav class="crt-pager" aria-label="Court directory pagination">
                                <a class="crt-btn crt-btn-sm<?= $page <= 1 ? ' is-disabled' : '' ?>"
                                   href="<?= e($filterUrl(['page' => max(1, $page - 1)])) ?>"
                                   <?= $page <= 1 ? 'aria-disabled="true" tabindex="-1"' : '' ?>>Previous</a>
                                <?php for ($p = 1; $p <= $totalPages; $p++): ?>
                                    <a class="crt-btn crt-btn-sm<?= $p === $page ? ' crt-btn-primary' : '' ?>"
                                       href="<?= e($filterUrl(['page' => $p])) ?>"
                                       <?= $p === $page ? 'aria-current="page"' : '' ?>><?= e($p) ?></a>
                                <?php endfor; ?>
                                <a class="crt-btn crt-btn-sm<?= $page >= $totalPages ? ' is-disabled' : '' ?>"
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

<!-- Add / Edit Court Drawer -->
<div class="crt-backdrop" id="crt-form-backdrop" hidden>
    <div class="crt-drawer crt-drawer-form" role="dialog" aria-modal="true" aria-labelledby="crt-form-drawer-title">
        <div class="crt-drawer-head">
            <div class="crt-drawer-head-left">
                <span class="crt-drawer-ico ico-navy" aria-hidden="true">
                    <svg viewBox="0 0 24 24" width="20" height="20" fill="none"><path d="M3 10L12 4L21 10H3ZM5 10V18M9.5 10V18M14.5 10V18M19 10V18M3 19.5H21" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
                </span>
                <div>
                    <h2 class="crt-drawer-title" id="crt-form-drawer-title">Add Court</h2>
                    <p class="crt-drawer-sub" id="crt-form-drawer-sub">Configure an official court within Salem District Judiciary.</p>
                </div>
            </div>
            <button type="button" class="crt-close" id="crt-form-close" aria-label="Close drawer">&times;</button>
        </div>

        <form method="post" action="/admin/courts/index.php" class="crt-drawer-form-el" id="crt-court-form" novalidate>
            <div class="crt-drawer-body">
                <?php if ($error !== '' && $reopenDrawer !== ''): ?>
                    <div class="crt-notice crt-notice-error crt-mb-14" role="alert" id="crt-form-error"><?= e($error) ?></div>
                <?php endif; ?>

                <?= SessionManager::csrfField() ?>
                <input type="hidden" name="action" id="crt-form-action" value="<?= $reopenDrawer === 'edit' ? 'update_court' : 'create_court' ?>">
                <input type="hidden" name="court_id" id="crt-form-court-id" value="<?= e($formValues['court_id']) ?>">
                <input type="hidden" name="return_search" value="<?= e($search) ?>">
                <input type="hidden" name="return_status" value="<?= e($statusFilter) ?>">
                <input type="hidden" name="return_sort" value="<?= e($sort) ?>">
                <input type="hidden" name="return_page" value="<?= e($page) ?>">
                <input type="hidden" name="return_page_size" value="<?= e($pageSize) ?>">

                <div class="crt-field">
                    <label class="crt-label" for="court_name">Official Court Name <span class="crt-req">*</span></label>
                    <input class="crt-input crt-input-lg" type="text" id="court_name" name="court_name" maxlength="150" required
                           value="<?= e($formValues['court_name']) ?>" placeholder="e.g. Salem Family Court">
                </div>

                <div class="crt-field">
                    <label class="crt-label" for="court_code">Court Code <span class="crt-req">*</span></label>
                    <input class="crt-input crt-input-lg crt-mono" type="text" id="court_code" name="court_code" maxlength="30" required
                           value="<?= e($formValues['court_code']) ?>" placeholder="e.g. SLM-CRT-01">
                    <span class="crt-help">Uppercase letters, digits, hyphens, or underscores. Must be unique.</span>
                </div>

                <div class="crt-field">
                    <label class="crt-label" for="court_category">Court Category <span class="crt-req">*</span></label>
                    <input class="crt-input crt-input-lg crt-mono" type="text" id="court_category" name="court_category" maxlength="50" required
                           value="<?= e($formValues['court_category']) ?>" placeholder="DISTRICT_COURT">
                    <span class="crt-help">Uppercase identifier such as DISTRICT_COURT, CIVIL, or CRIMINAL.</span>
                </div>

                <div class="crt-field">
                    <label class="crt-label" for="display_order">Display Order <span class="crt-req">*</span></label>
                    <input class="crt-input crt-input-lg" type="number" id="display_order" name="display_order" min="1" max="100" required
                           value="<?= e($formValues['display_order'] !== '' ? $formValues['display_order'] : (string) $nextOrder) ?>">
                    <span class="crt-help">Controls listing order (1–100).</span>
                </div>
            </div>

            <div class="crt-drawer-foot">
                <button type="button" class="crt-btn" id="crt-form-cancel">Cancel</button>
                <button type="submit" class="crt-btn crt-btn-primary" id="crt-form-submit">Create Court</button>
            </div>
        </form>
    </div>
</div>

<!-- View Court Details Drawer (Read-Only, loaded via /admin/api/courts.php) -->
<div class="crt-backdrop" id="crt-detail-backdrop" hidden>
    <div class="crt-drawer crt-drawer-detail" role="dialog" aria-modal="true" aria-labelledby="crt-detail-title">
        <div class="crt-drawer-head">
            <div class="crt-drawer-head-left">
                <div>
                    <h2 class="crt-drawer-title" id="crt-detail-title">Court Details</h2>
                    <p class="crt-drawer-sub">Read-only organisational and custody summary</p>
                </div>
            </div>
            <button type="button" class="crt-close" id="crt-detail-close" aria-label="Close court details">&times;</button>
        </div>
        <div class="crt-drawer-body" id="crt-detail-body">
            <div class="crt-empty">Loading court details...</div>
        </div>
        <div class="crt-drawer-foot">
            <button type="button" class="crt-btn" id="crt-detail-close-btn">Close</button>
            <button type="button" class="crt-btn crt-btn-primary" id="crt-detail-edit-btn">Edit Court</button>
        </div>
    </div>
</div>

<!-- Activation / Deactivation Confirmation Dialog -->
<div class="crt-backdrop crt-dialog-backdrop" id="crt-confirm-backdrop" hidden>
    <div class="crt-dialog" role="alertdialog" aria-modal="true" aria-labelledby="crt-confirm-title" aria-describedby="crt-confirm-desc">
        <h2 class="crt-dialog-title" id="crt-confirm-title">Confirm Action</h2>
        <div class="crt-dialog-body" id="crt-confirm-desc"></div>
        <form method="post" action="/admin/courts/index.php" class="crt-dialog-foot" id="crt-confirm-form">
            <?= SessionManager::csrfField() ?>
            <input type="hidden" name="action" value="toggle_court_status">
            <input type="hidden" name="court_id" id="crt-confirm-court-id" value="">
            <input type="hidden" name="target_status" id="crt-confirm-target-status" value="">
            <input type="hidden" name="return_search" value="<?= e($search) ?>">
            <input type="hidden" name="return_status" value="<?= e($statusFilter) ?>">
            <input type="hidden" name="return_sort" value="<?= e($sort) ?>">
            <input type="hidden" name="return_page" value="<?= e($page) ?>">
            <input type="hidden" name="return_page_size" value="<?= e($pageSize) ?>">
            <button type="button" class="crt-btn" id="crt-confirm-cancel">Cancel</button>
            <button type="submit" class="crt-btn crt-btn-primary" id="crt-confirm-submit">Confirm</button>
        </form>
    </div>
</div>

<!-- Unsaved Changes Discard Dialog -->
<div class="crt-backdrop crt-dialog-backdrop" id="crt-discard-backdrop" hidden>
    <div class="crt-dialog" role="alertdialog" aria-modal="true" aria-labelledby="crt-discard-title">
        <h2 class="crt-dialog-title" id="crt-discard-title">Discard unsaved changes?</h2>
        <p class="crt-dialog-text">You have unsaved changes in the court form. Closing now will discard them.</p>
        <div class="crt-dialog-foot">
            <button type="button" class="crt-btn" id="crt-discard-stay">Keep Editing</button>
            <button type="button" class="crt-btn crt-btn-danger" id="crt-discard-confirm">Discard Changes</button>
        </div>
    </div>
</div>

<script src="/assets/js/admin-courts.js?v=4.0" defer></script>
<?php
AdminLayout::end();

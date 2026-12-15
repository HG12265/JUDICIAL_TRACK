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
$authUser = AccessControl::requireActiveWorkspace($pdo, 'COMMON_FILING_STAFF', 'COMMON_FILING');

$search = Validator::cleanString($_GET['search'] ?? '', 100);
$category = Validator::cleanString($_GET['category'] ?? '', 50);
$page = isset($_GET['page']) ? max(1, (int) $_GET['page']) : 1;

$categories = WorkspaceScopeService::listActiveCourtCategories($pdo);
$courtsPage = WorkspaceScopeService::listActiveCourtDestinations($pdo, $search, $category, $page, 20);

$buildPageUrl = static function (int $targetPage) use ($search, $category): string {
    return '/filing/courts.php?' . http_build_query([
        'search'   => $search,
        'category' => $category,
        'page'     => $targetPage,
    ]);
};

WorkspaceLayout::begin('Available Courts', 'courts', $authUser, WorkspaceNav::filingNav($authUser), [
    ['label' => 'Available Courts', 'href' => null],
]);
?>
<div class="page-header">
    <div>
        <h1 class="page-title">Available Court Destinations</h1>
        <p class="page-subtitle">
            Read-only destination directory of active courts configured under Salem District Judiciary.
        </p>
    </div>
    <span class="badge badge-navy"><?= e($courtsPage['total']) ?> Active Courts</span>
</div>

<section class="panel" aria-labelledby="cf-courts-dir-title">
    <div class="panel-header">
        <h2 class="panel-title" id="cf-courts-dir-title">Active Courts Directory</h2>
    </div>
    <div class="panel-body">
        <form method="get" action="/filing/courts.php" class="filter-bar">
            <div class="form-field">
                <label class="form-label" for="search">Search</label>
                <input class="form-input" type="text" id="search" name="search" value="<?= e($search) ?>" placeholder="Court code or court name...">
            </div>
            <div class="form-field">
                <label class="form-label" for="category">Category</label>
                <select class="form-select" id="category" name="category">
                    <option value="">All Categories</option>
                    <?php foreach ($categories as $cat): ?>
                        <option value="<?= e($cat) ?>" <?= $category === $cat ? 'selected' : '' ?>><?= e($cat) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="table-actions">
                <button type="submit" class="btn btn-primary">Filter</button>
                <a class="btn btn-secondary" href="/filing/courts.php">Reset</a>
            </div>
        </form>

        <?php if (count($courtsPage['rows']) === 0): ?>
            <div class="empty-state">
                <p class="empty-state-title">No active courts found</p>
                <p>Active courts configured by Super Administration will appear here.</p>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Order</th>
                            <th>Court Code</th>
                            <th>Court Name</th>
                            <th>Category</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($courtsPage['rows'] as $c): ?>
                            <tr>
                                <td><?= e($c['display_order']) ?></td>
                                <td class="mono"><?= e($c['court_code']) ?></td>
                                <td><strong><?= e($c['court_name']) ?></strong></td>
                                <td><?= e($c['court_category']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <div class="pagination">
                <span>Page <?= e($courtsPage['page']) ?> of <?= e($courtsPage['total_pages']) ?> (<?= e($courtsPage['total']) ?> total)</span>
                <div class="pagination-links">
                    <?php if ($courtsPage['page'] > 1): ?>
                        <a class="btn btn-secondary btn-sm" href="<?= e($buildPageUrl($courtsPage['page'] - 1)) ?>">&larr; Previous</a>
                    <?php endif; ?>
                    <?php if ($courtsPage['page'] < $courtsPage['total_pages']): ?>
                        <a class="btn btn-secondary btn-sm" href="<?= e($buildPageUrl($courtsPage['page'] + 1)) ?>">Next &rarr;</a>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>
    </div>
</section>
<?php
WorkspaceLayout::end();

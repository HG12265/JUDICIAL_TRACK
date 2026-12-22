<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/includes/auth/SessionManager.php';
require_once dirname(__DIR__) . '/includes/validation/Validator.php';
require_once dirname(__DIR__) . '/includes/services/AuditService.php';
require_once dirname(__DIR__) . '/includes/auth/AuthService.php';
require_once dirname(__DIR__) . '/includes/middleware/AccessControl.php';
require_once dirname(__DIR__) . '/includes/services/CustodyService.php';
require_once dirname(__DIR__) . '/includes/services/StorageService.php';
require_once dirname(__DIR__) . '/includes/workspace/WorkspaceNav.php';
require_once dirname(__DIR__) . '/includes/layout/WorkspaceLayout.php';
require_once dirname(__DIR__) . '/includes/layout/AdminLayout.php';

jt_send_security_headers();
$pdo = jt_db();
$authUser = AccessControl::requireAuth($pdo);
$isSuperAdmin = !empty($authUser['is_super_admin']);
$active = $authUser['active_assignment'] ?? null;
$secType = is_array($active) ? (string) ($active['section_type_code'] ?? '') : '';
$roleCode = is_array($active) ? (string) ($active['role_code'] ?? '') : '';
if (!$isSuperAdmin && !StorageLocationService::isStorageSectionType($secType) && $roleCode !== 'COURT_ADMIN') {
    AccessControl::renderForbiddenPage($authUser);
}

$q = Validator::cleanString((string) ($_GET['q'] ?? ''), 120);
$page = Validator::validateOptionalPositiveInt($_GET['page'] ?? null, 'Page') ?? 1;
$listing = StorageService::listBundlesPaginated($pdo, $authUser, 'STORED', ['q' => $q], $page, 15);
$canOperate = StorageLocationService::isStorageSectionType($secType);

if ($isSuperAdmin) { AdminLayout::begin('Stored Bundles', 'st_stored', $authUser, [['label' => 'Stored Bundles', 'href' => null]]); }
else { WorkspaceLayout::begin('Stored Bundles', 'st_stored', $authUser, WorkspaceNav::navForUser($authUser), [['label' => 'Stored Bundles', 'href' => null]]); }
?>
<div class="page-header">
    <div>
        <h1 class="page-title">Stored Bundles &amp; Location Search</h1>
        <p class="page-subtitle">Search physical case bundles by Case Number, Bundle Ref, Room, Rack, Shelf, or Position.</p>
    </div>
    <div class="table-actions">
        <a class="btn btn-secondary btn-sm" href="/storage/pending.php">Pending Storage</a>
        <a class="btn btn-secondary btn-sm" href="/storage/retrieved.php">Retrieved Bundles</a>
        <?php if ($canOperate): ?><a class="btn btn-primary btn-sm" href="/movement/dispatch.php">Retrieve / Dispatch (QR)</a><?php endif; ?>
    </div>
</div>
<section class="panel">
    <div class="panel-header"><h2 class="panel-title">Stored Bundles (<?= e($listing['total']) ?>)</h2></div>
    <div class="panel-body">
        <form method="get" action="/storage/stored.php" class="filter-bar">
            <input class="form-input filter-input" type="search" name="q" value="<?= e($q) ?>" placeholder="Search Case No., Bundle Ref, Room, Rack, Shelf, Position...">
            <button type="submit" class="btn btn-primary btn-sm">Search</button>
            <?php if ($q !== ''): ?><a class="btn btn-secondary btn-sm" href="/storage/stored.php">Reset</a><?php endif; ?>
        </form>
        <?php if (count($listing['rows']) === 0): ?>
            <div class="empty-state"><p class="empty-state-title">No stored bundles match your search</p></div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="data-table">
                    <thead><tr><th>S.No</th><th>Permanent Case No.</th><th>Bundle Ref</th><th>Court</th><th>Room</th><th>Rack</th><th>Shelf</th><th>Position</th><th>Stored (IST)</th><th>Actions</th></tr></thead>
                    <tbody>
                        <?php $start = ($listing['page'] - 1) * $listing['per_page']; ?>
                        <?php foreach ($listing['rows'] as $i => $row): ?>
                            <tr>
                                <td><?= e($start + $i + 1) ?></td>
                                <td><strong class="mono"><?= e($row['permanent_case_number'] ?? $row['temporary_case_number']) ?></strong><div class="form-help">Orig: <?= e($row['original_court_name']) ?></div></td>
                                <td class="mono"><?= e($row['bundle_reference_number']) ?></td>
                                <td><?= e($row['current_court_name']) ?></td>
                                <td><?= e($row['room_name'] ?? '—') ?></td>
                                <td><?= e($row['rack_label'] ?? '—') ?></td>
                                <td><?= e($row['shelf_label'] ?? '—') ?></td>
                                <td><?= e($row['position_display']) ?></td>
                                <td class="mono"><?= e(CustodyService::formatKolkata($row['stored_at'] ?? null)) ?></td>
                                <td class="table-actions">
                                    <?php if ($canOperate): ?>
                                        <a class="btn btn-secondary btn-sm" href="/storage/assign.php?bundle_id=<?= e($row['bundle_id']) ?>&mode=relocate">Relocate</a>
                                        <a class="btn btn-primary btn-sm" href="/movement/dispatch.php">Retrieve / Dispatch</a>
                                    <?php else: ?>
                                        <a class="btn btn-secondary btn-sm" href="/movement/history.php?search=<?= e(urlencode((string) $row['bundle_reference_number'])) ?>">History</a>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</section>
<?php if ($isSuperAdmin) { AdminLayout::end(); } else { WorkspaceLayout::end(); }

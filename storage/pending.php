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
$listing = StorageService::listBundlesPaginated($pdo, $authUser, 'PENDING', ['q' => $q], $page, 15);
$canAssign = StorageLocationService::isStorageSectionType($secType);

if ($isSuperAdmin) { AdminLayout::begin('Pending Storage', 'st_pending', $authUser, [['label' => 'Pending Storage', 'href' => null]]); }
else { WorkspaceLayout::begin('Pending Storage', 'st_pending', $authUser, WorkspaceNav::navForUser($authUser), [['label' => 'Pending Storage', 'href' => null]]); }
?>
<div class="page-header">
    <div>
        <h1 class="page-title">Pending Storage Location</h1>
        <p class="page-subtitle">Bundles received in storage custody awaiting physical shelf placement.</p>
    </div>
    <div class="table-actions">
        <?php if ($canAssign): ?><a class="btn btn-gold btn-sm" href="/movement/receive.php">Receive (QR Scan)</a><?php endif; ?>
        <a class="btn btn-secondary btn-sm" href="/storage/stored.php">Stored Bundles</a>
    </div>
</div>
<section class="panel">
    <div class="panel-header"><h2 class="panel-title">Awaiting Shelf Placement (<?= e($listing['total']) ?>)</h2></div>
    <div class="panel-body">
        <form method="get" action="/storage/pending.php" class="filter-bar">
            <input class="form-input filter-input" type="search" name="q" value="<?= e($q) ?>" placeholder="Search Case No. or Bundle Ref...">
            <button type="submit" class="btn btn-primary btn-sm">Filter</button>
        </form>
        <?php if (count($listing['rows']) === 0): ?>
            <div class="empty-state"><p class="empty-state-title">No bundles awaiting storage location</p></div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="data-table">
                    <thead><tr><th>S.No</th><th>Permanent Case No.</th><th>Temp Case No.</th><th>Bundle Ref</th><th>Docs</th><th>Received (IST)</th><th>Status</th><th>Action</th></tr></thead>
                    <tbody>
                        <?php $start = ($listing['page'] - 1) * $listing['per_page']; ?>
                        <?php foreach ($listing['rows'] as $i => $row): ?>
                            <tr>
                                <td><?= e($start + $i + 1) ?></td>
                                <td class="mono"><strong><?= e($row['permanent_case_number'] ?? '—') ?></strong></td>
                                <td class="mono"><?= e($row['temporary_case_number']) ?></td>
                                <td class="mono"><?= e($row['bundle_reference_number']) ?></td>
                                <td><?= e($row['document_count']) ?></td>
                                <td class="mono"><?= e(CustodyService::formatKolkata($row['last_verified_at'] ?? null)) ?><div class="form-help"><?= e($row['custodian_name'] ?? '') ?></div></td>
                                <td><span class="badge badge-gold"><?= e($row['storage_status_label']) ?></span></td>
                                <td><?php if ($canAssign): ?><a class="btn btn-primary btn-sm" href="/storage/assign.php?bundle_id=<?= e($row['bundle_id']) ?>">Assign Storage Location</a><?php else: ?>—<?php endif; ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</section>
<?php if ($isSuperAdmin) { AdminLayout::end(); } else { WorkspaceLayout::end(); }

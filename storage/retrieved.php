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
$listing = StorageService::listBundlesPaginated($pdo, $authUser, 'RETRIEVED', ['q' => $q], $page, 15);

if ($isSuperAdmin) { AdminLayout::begin('Retrieved Bundles', 'st_retrieved', $authUser, [['label' => 'Retrieved Bundles', 'href' => null]]); }
else { WorkspaceLayout::begin('Retrieved Bundles', 'st_retrieved', $authUser, WorkspaceNav::navForUser($authUser), [['label' => 'Retrieved Bundles', 'href' => null]]); }
?>
<div class="page-header">
    <div>
        <h1 class="page-title">Retrieved Bundles</h1>
        <p class="page-subtitle">Bundles retrieved from storage shelves, in transit, or returning to storage.</p>
    </div>
    <a class="btn btn-secondary btn-sm" href="/storage/stored.php">Stored Bundles</a>
</div>
<section class="panel">
    <div class="panel-header"><h2 class="panel-title">Retrieved / Returning Bundles (<?= e($listing['total']) ?>)</h2></div>
    <div class="panel-body">
        <?php if (count($listing['rows']) === 0): ?>
            <div class="empty-state"><p class="empty-state-title">No retrieved bundles currently active</p></div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="data-table">
                    <thead><tr><th>S.No</th><th>Permanent Case No.</th><th>Bundle Ref</th><th>Previous Shelf</th><th>Current Status</th><th>Retrieved (IST)</th></tr></thead>
                    <tbody>
                        <?php $start = ($listing['page'] - 1) * $listing['per_page']; ?>
                        <?php foreach ($listing['rows'] as $i => $row): ?>
                            <tr>
                                <td><?= e($start + $i + 1) ?></td>
                                <td class="mono"><strong><?= e($row['permanent_case_number'] ?? $row['temporary_case_number']) ?></strong></td>
                                <td class="mono"><?= e($row['bundle_reference_number']) ?></td>
                                <td><?= e(implode(' / ', array_filter([$row['room_name'] ?? '', $row['rack_label'] ?? '', $row['shelf_label'] ?? '']))) ?: '—' ?></td>
                                <td><span class="badge badge-gold"><?= e($row['storage_status_label']) ?></span></td>
                                <td class="mono"><?= e(CustodyService::formatKolkata($row['retrieved_at'] ?? null)) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</section>
<?php if ($isSuperAdmin) { AdminLayout::end(); } else { WorkspaceLayout::end(); }

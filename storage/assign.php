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

jt_send_security_headers();
$pdo = jt_db();
$authUser = AccessControl::requireAuth($pdo);

try {
    $actor = StorageService::assertStorageActor($pdo, $authUser, 'MOVEMENT_RECEIVE', jt_client_ip());
} catch (RuntimeException $e) {
    AccessControl::renderForbiddenPage($authUser);
}

$bundleId = Validator::validateOptionalPositiveInt($_GET['bundle_id'] ?? ($_POST['bundle_id'] ?? null), 'Bundle ID') ?? 0;
$mode = ($_GET['mode'] ?? ($_POST['mode'] ?? '')) === 'relocate' ? 'relocate' : 'assign';
if ($bundleId <= 0) {
    jt_redirect('/storage/pending.php');
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    AccessControl::verifyCsrfOrAbort();
    try {
        $roomId = Validator::validatePositiveInt($_POST['room_id'] ?? null, 'Room');
        $rackId = Validator::validatePositiveInt($_POST['rack_id'] ?? null, 'Rack');
        $shelfId = Validator::validatePositiveInt($_POST['shelf_id'] ?? null, 'Shelf');
        $posId = Validator::validateOptionalPositiveInt($_POST['position_id'] ?? null, 'Position');
        $notes = (string) ($_POST['notes'] ?? '');
        if ($mode === 'relocate') {
            $res = StorageService::relocateBundle($pdo, $authUser, $bundleId, $roomId, $rackId, $shelfId, $posId, $notes, jt_client_ip());
            SessionManager::setFlash('success', 'Bundle relocated to ' . $res['location_label'] . '.');
        } else {
            $res = StorageService::assignStorageLocation($pdo, $authUser, $bundleId, $roomId, $rackId, $shelfId, $posId, $notes, jt_client_ip());
            SessionManager::setFlash('success', 'Bundle stored at ' . $res['location_label'] . '.');
        }
        jt_redirect('/storage/stored.php');
    } catch (Throwable $e) {
        $error = ($e instanceof InvalidArgumentException || $e instanceof RuntimeException) ? $e->getMessage() : 'Unable to save storage location.';
    }
}

$details = StorageService::getBundleStorageDetails($pdo, $authUser, $bundleId);
if ($details === null) {
    AccessControl::renderForbiddenPage($authUser);
}
$bundle = $details['bundle'];
$prev = $details['previous_assignment'];
$hierarchy = StorageLocationService::getHierarchyForSection($pdo, (int) $actor['section_id'], true);
$pageTitle = $mode === 'relocate' ? 'Relocate Stored Bundle' : 'Assign Storage Location';

WorkspaceLayout::begin($pageTitle, $mode === 'relocate' ? 'st_stored' : 'st_pending', $authUser, WorkspaceNav::navForUser($authUser), [
    ['label' => $mode === 'relocate' ? 'Stored Bundles' : 'Pending Storage', 'href' => $mode === 'relocate' ? '/storage/stored.php' : '/storage/pending.php'],
    ['label' => $pageTitle, 'href' => null],
]);
?>
<div class="page-header">
    <div>
        <h1 class="page-title"><?= e($pageTitle) ?></h1>
        <p class="page-subtitle">Bundle Ref: <strong class="mono"><?= e($bundle['bundle_reference_number']) ?></strong></p>
    </div>
    <a class="btn btn-secondary btn-sm" href="<?= $mode === 'relocate' ? '/storage/stored.php' : '/storage/pending.php' ?>">&larr; Back</a>
</div>
<?php if ($error !== ''): ?><div class="alert alert-error" role="alert"><?= e($error) ?></div><?php endif; ?>

<section class="panel">
    <div class="panel-header"><h2 class="panel-title">Case Bundle Details</h2></div>
    <div class="panel-body">
        <div class="meta-list">
            <div class="meta-item"><div class="meta-label">Permanent Case Number</div><div class="meta-value mono"><strong><?= e($bundle['permanent_case_number'] ?? '—') ?></strong></div></div>
            <div class="meta-item"><div class="meta-label">Temporary Case Number</div><div class="meta-value mono"><?= e($bundle['temporary_case_number']) ?></div></div>
            <div class="meta-item"><div class="meta-label">Current Court</div><div class="meta-value"><?= e($bundle['current_court_name']) ?></div></div>
            <div class="meta-item"><div class="meta-label">Current Storage Section</div><div class="meta-value"><?= e($bundle['current_section_name'] ?? '—') ?></div></div>
            <div class="meta-item"><div class="meta-label">Total Registered Documents</div><div class="meta-value"><?= e($bundle['document_count']) ?></div></div>
            <div class="meta-item"><div class="meta-label">Storage Status</div><div class="meta-value"><?= e($bundle['storage_status_label']) ?></div></div>
        </div>
        <?php if ($prev !== null && $mode === 'assign'): ?>
            <div class="alert alert-warning" style="margin-top: 12px;">
                <strong>Previous Storage Location Suggestion:</strong>
                <?= e($prev['room_name'] . ' / ' . $prev['rack_label'] . ' / ' . $prev['shelf_label']) ?>
                <?= !empty($prev['loc_active']) ? '(Available — you may select it below or choose another location.)' : '(No longer active — select another location.)' ?>
            </div>
        <?php endif; ?>
    </div>
</section>

<section class="panel">
    <div class="panel-header"><h2 class="panel-title">Select Physical Location</h2></div>
    <div class="panel-body">
        <?php if (count($hierarchy['shelves']) === 0): ?>
            <div class="alert alert-warning">No active storage rooms, racks, and shelves are configured for this section. Configure them in <a href="/storage/locations.php"><strong>Storage Locations</strong></a> first.</div>
        <?php else: ?>
            <form method="post" action="/storage/assign.php?bundle_id=<?= e($bundleId) ?>&mode=<?= e($mode) ?>"
                  class="form-grid" id="jt-storage-assign-form"
                  data-hierarchy="<?= e(json_encode($hierarchy, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)) ?>">
                <?= SessionManager::csrfField() ?>
                <input type="hidden" name="bundle_id" value="<?= e($bundleId) ?>">
                <input type="hidden" name="mode" value="<?= e($mode) ?>">
                <div class="form-field"><label class="form-label" for="room_id">Room <span class="form-required">*</span></label>
                    <select class="form-select" id="room_id" name="room_id" required>
                        <option value="">Select Room</option>
                        <?php $singleRoom = count($hierarchy['rooms']) === 1; ?>
                        <?php foreach ($hierarchy['rooms'] as $rmOpt): ?>
                            <option value="<?= e($rmOpt['room_id']) ?>" <?= $singleRoom ? 'selected' : '' ?>><?= e($rmOpt['room_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-field"><label class="form-label" for="rack_id">Rack <span class="form-required">*</span></label>
                    <select class="form-select" id="rack_id" name="rack_id" required><option value="">Select Rack</option></select>
                </div>
                <div class="form-field"><label class="form-label" for="shelf_id">Shelf <span class="form-required">*</span></label>
                    <select class="form-select" id="shelf_id" name="shelf_id" required><option value="">Select Shelf</option></select>
                </div>
                <div class="form-field"><label class="form-label" for="position_id">Position (Optional)</label>
                    <select class="form-select" id="position_id" name="position_id"><option value="">Shared Shelf (No specific position)</option></select>
                </div>
                <div class="form-field form-field-full"><label class="form-label" for="notes">Remarks (Optional)</label>
                    <textarea class="form-textarea" id="notes" name="notes" rows="2" maxlength="500"></textarea>
                </div>
                <div class="form-field-full">
                    <button class="btn btn-primary" type="submit"><?= $mode === 'relocate' ? 'Confirm Relocation' : 'Confirm Storage Location' ?></button>
                </div>
            </form>
            <script src="/assets/js/storage.js" defer></script>
        <?php endif; ?>
    </div>
</section>
<?php WorkspaceLayout::end();

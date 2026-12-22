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

$storageSections = $pdo->query(
    "SELECT s.section_id, s.court_id, s.section_name, s.section_code, c.court_name, st.type_code
     FROM sections s
     JOIN section_types st ON st.section_type_id = s.section_type_id
     JOIN courts c ON c.court_id = s.court_id
     WHERE s.is_active = TRUE AND st.type_code IN ('RECORD_SECTION', 'STORE_ROOM')
     ORDER BY c.court_name ASC, s.section_name ASC"
)->fetchAll();

if (!$isSuperAdmin) {
    $cid = is_array($active) ? (int) ($active['court_id'] ?? 0) : 0;
    $sid = is_array($active) ? (int) ($active['section_id'] ?? 0) : 0;
    $storageSections = array_values(array_filter($storageSections, static function (array $s) use ($roleCode, $cid, $sid): bool {
        if ($roleCode === 'COURT_ADMIN') {
            return (int) $s['court_id'] === $cid;
        }
        return (int) $s['section_id'] === $sid;
    }));
}

$selectedSectionId = Validator::validateOptionalPositiveInt($_GET['section_id'] ?? ($_POST['section_id'] ?? null), 'Storage Section')
    ?? (isset($storageSections[0]) ? (int) $storageSections[0]['section_id'] : 0);
$selectedSection = null;
foreach ($storageSections as $ss) {
    if ((int) $ss['section_id'] === $selectedSectionId) {
        $selectedSection = $ss;
        break;
    }
}

$canManage = $isSuperAdmin || StorageLocationService::isStorageSectionType($secType);
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $canManage && $selectedSection !== null) {
    AccessControl::verifyCsrfOrAbort();
    $action = (string) ($_POST['action'] ?? '');
    $uid = (int) $authUser['user_id'];
    $ip = jt_client_ip();
    try {
        if ($action === 'add_room') {
            StorageLocationService::createRoom($pdo, (int) $selectedSection['court_id'], (int) $selectedSection['section_id'], (string) ($_POST['room_code'] ?? ''), (string) ($_POST['room_name'] ?? ''), $uid, $ip);
            SessionManager::setFlash('success', 'Storage room created.');
        } elseif ($action === 'add_rack') {
            StorageLocationService::createRack($pdo, Validator::validatePositiveInt($_POST['room_id'] ?? null, 'Room'), (string) ($_POST['rack_code'] ?? ''), (string) ($_POST['rack_label'] ?? ''), $uid, $ip);
            SessionManager::setFlash('success', 'Storage rack created.');
        } elseif ($action === 'add_shelf') {
            StorageLocationService::createShelf($pdo, Validator::validatePositiveInt($_POST['rack_id'] ?? null, 'Rack'), (string) ($_POST['shelf_code'] ?? ''), (string) ($_POST['shelf_label'] ?? ''), $uid, $ip);
            SessionManager::setFlash('success', 'Storage shelf created.');
        } elseif ($action === 'add_position') {
            $excl = !empty($_POST['is_exclusive']);
            StorageLocationService::createPosition($pdo, Validator::validatePositiveInt($_POST['shelf_id'] ?? null, 'Shelf'), (string) ($_POST['position_code'] ?? ''), (string) ($_POST['position_label'] ?? ''), $excl, $uid, $ip);
            SessionManager::setFlash('success', 'Storage position created.');
        } elseif ($action === 'toggle_active') {
            StorageLocationService::setLocationActive($pdo, strtoupper((string) ($_POST['level'] ?? '')), Validator::validatePositiveInt($_POST['id'] ?? null, 'Location ID'), ($_POST['target'] ?? '') === '1', $uid, $ip);
            SessionManager::setFlash('success', 'Location status updated.');
        }
        jt_redirect('/storage/locations.php?section_id=' . (int) $selectedSection['section_id']);
    } catch (Throwable $e) {
        $error = ($e instanceof InvalidArgumentException || $e instanceof RuntimeException) ? $e->getMessage() : 'Unable to update storage location.';
    }
}

$hierarchy = $selectedSection !== null ? StorageLocationService::getHierarchyForSection($pdo, (int) $selectedSection['section_id'], false) : ['rooms' => [], 'racks' => [], 'shelves' => [], 'positions' => []];
if ($isSuperAdmin) {
    AdminLayout::begin('Storage Locations', 'st_locations', $authUser, [['label' => 'Storage Locations', 'href' => null]]);
} else {
    WorkspaceLayout::begin('Storage Locations', 'st_locations', $authUser, WorkspaceNav::navForUser($authUser), [['label' => 'Storage Locations', 'href' => null]]);
}
?>
<div class="page-header">
    <div>
        <h1 class="page-title">Physical Storage Locations</h1>
        <p class="page-subtitle">Configure Room &rarr; Rack &rarr; Shelf &rarr; Optional Position hierarchy.</p>
    </div>
    <a class="btn btn-secondary btn-sm" href="/storage/stored.php">Stored Bundles</a>
</div>

<?php if ($error !== ''): ?><div class="alert alert-error" role="alert"><?= e($error) ?></div><?php endif; ?>

<?php if (count($storageSections) === 0): ?>
    <div class="alert alert-warning">No active Record Section or Store Room is configured within your scope.</div>
<?php else: ?>
    <?php if (count($storageSections) > 1): ?>
        <form method="get" action="/storage/locations.php" class="filter-bar" style="margin-bottom: 16px;">
            <select class="form-select" name="section_id" data-auto-submit="1">
                <?php foreach ($storageSections as $ss): ?>
                    <option value="<?= e($ss['section_id']) ?>" <?= (int) $ss['section_id'] === $selectedSectionId ? 'selected' : '' ?>>
                        <?= e($ss['court_name'] . ' — ' . $ss['section_name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </form>
    <?php endif; ?>

    <?php if ($canManage && $selectedSection !== null): ?>
        <div class="two-col-panels" style="margin-bottom: 16px;">
            <section class="panel">
                <div class="panel-header"><h2 class="panel-title">Add Room</h2></div>
                <div class="panel-body">
                    <form method="post" action="/storage/locations.php?section_id=<?= e($selectedSectionId) ?>" class="form-grid">
                        <?= SessionManager::csrfField() ?>
                        <input type="hidden" name="action" value="add_room">
                        <div class="form-field"><label class="form-label">Room Code</label><input class="form-input" name="room_code" required placeholder="e.g. RM-01"></div>
                        <div class="form-field"><label class="form-label">Room Name</label><input class="form-input" name="room_name" required placeholder="e.g. Room 01"></div>
                        <div class="form-field-full"><button class="btn btn-primary btn-sm" type="submit">Add Room</button></div>
                    </form>
                </div>
            </section>
            <section class="panel">
                <div class="panel-header"><h2 class="panel-title">Add Rack</h2></div>
                <div class="panel-body">
                    <form method="post" action="/storage/locations.php?section_id=<?= e($selectedSectionId) ?>" class="form-grid">
                        <?= SessionManager::csrfField() ?>
                        <input type="hidden" name="action" value="add_rack">
                        <div class="form-field form-field-full"><label class="form-label">Room</label>
                            <select class="form-select" name="room_id" required>
                                <option value="">Select Room</option>
                                <?php foreach ($hierarchy['rooms'] as $rm): if (empty($rm['is_active'])) continue; ?>
                                    <option value="<?= e($rm['room_id']) ?>"><?= e($rm['room_name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-field"><label class="form-label">Rack Code</label><input class="form-input" name="rack_code" required placeholder="e.g. RK-01"></div>
                        <div class="form-field"><label class="form-label">Rack Label</label><input class="form-input" name="rack_label" required placeholder="e.g. Rack 01"></div>
                        <div class="form-field-full"><button class="btn btn-primary btn-sm" type="submit">Add Rack</button></div>
                    </form>
                </div>
            </section>
            <section class="panel">
                <div class="panel-header"><h2 class="panel-title">Add Shelf</h2></div>
                <div class="panel-body">
                    <form method="post" action="/storage/locations.php?section_id=<?= e($selectedSectionId) ?>" class="form-grid">
                        <?= SessionManager::csrfField() ?>
                        <input type="hidden" name="action" value="add_shelf">
                        <div class="form-field form-field-full"><label class="form-label">Rack</label>
                            <select class="form-select" name="rack_id" required>
                                <option value="">Select Rack</option>
                                <?php foreach ($hierarchy['racks'] as $rk): if (empty($rk['is_active'])) continue; ?>
                                    <option value="<?= e($rk['rack_id']) ?>"><?= e($rk['rack_label'] . ' (' . $rk['rack_code'] . ')') ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-field"><label class="form-label">Shelf Code</label><input class="form-input" name="shelf_code" required placeholder="e.g. SH-01"></div>
                        <div class="form-field"><label class="form-label">Shelf Label</label><input class="form-input" name="shelf_label" required placeholder="e.g. Shelf 01"></div>
                        <div class="form-field-full"><button class="btn btn-primary btn-sm" type="submit">Add Shelf</button></div>
                    </form>
                </div>
            </section>
            <section class="panel">
                <div class="panel-header"><h2 class="panel-title">Add Position (Optional)</h2></div>
                <div class="panel-body">
                    <form method="post" action="/storage/locations.php?section_id=<?= e($selectedSectionId) ?>" class="form-grid">
                        <?= SessionManager::csrfField() ?>
                        <input type="hidden" name="action" value="add_position">
                        <div class="form-field form-field-full"><label class="form-label">Shelf</label>
                            <select class="form-select" name="shelf_id" required>
                                <option value="">Select Shelf</option>
                                <?php foreach ($hierarchy['shelves'] as $sh): if (empty($sh['is_active'])) continue; ?>
                                    <option value="<?= e($sh['shelf_id']) ?>"><?= e($sh['shelf_label'] . ' (' . $sh['shelf_code'] . ')') ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-field"><label class="form-label">Position Code</label><input class="form-input" name="position_code" required placeholder="e.g. POS-01"></div>
                        <div class="form-field"><label class="form-label">Label</label><input class="form-input" name="position_label" placeholder="e.g. Position 01"></div>
                        <div class="form-field-full"><label><input type="checkbox" name="is_exclusive" value="1" checked> Exclusive position (1 bundle max)</label></div>
                        <div class="form-field-full"><button class="btn btn-primary btn-sm" type="submit">Add Position</button></div>
                    </form>
                </div>
            </section>
        </div>
    <?php endif; ?>

    <section class="panel">
        <div class="panel-header"><h2 class="panel-title">Configured Hierarchy (<?= e(count($hierarchy['rooms'])) ?> Rooms, <?= e(count($hierarchy['racks'])) ?> Racks, <?= e(count($hierarchy['shelves'])) ?> Shelves, <?= e(count($hierarchy['positions'])) ?> Positions)</h2></div>
        <div class="panel-body">
            <?php if (count($hierarchy['rooms']) === 0): ?>
                <div class="empty-state"><p class="empty-state-title">No storage locations configured yet</p></div>
            <?php else: ?>
                <table class="data-table">
                    <thead><tr><th>Level</th><th>Code</th><th>Label</th><th>Status</th><th>Action</th></tr></thead>
                    <tbody>
                        <?php foreach ($hierarchy['rooms'] as $rm): ?>
                            <tr>
                                <td><strong>Room</strong></td><td class="mono"><?= e($rm['room_code']) ?></td><td><?= e($rm['room_name']) ?></td>
                                <td><span class="badge <?= !empty($rm['is_active']) ? 'badge-active' : 'badge-inactive' ?>"><?= !empty($rm['is_active']) ? 'Active' : 'Inactive' ?></span></td>
                                <td><?php if ($canManage): ?><form method="post" action="/storage/locations.php?section_id=<?= e($selectedSectionId) ?>"><?= SessionManager::csrfField() ?><input type="hidden" name="action" value="toggle_active"><input type="hidden" name="level" value="ROOM"><input type="hidden" name="id" value="<?= e($rm['room_id']) ?>"><input type="hidden" name="target" value="<?= !empty($rm['is_active']) ? '0' : '1' ?>"><button class="btn btn-secondary btn-sm" type="submit"><?= !empty($rm['is_active']) ? 'Deactivate' : 'Activate' ?></button></form><?php endif; ?></td>
                            </tr>
                        <?php endforeach; ?>
                        <?php foreach ($hierarchy['racks'] as $rk): ?>
                            <tr>
                                <td>Rack</td><td class="mono"><?= e($rk['rack_code']) ?></td><td><?= e($rk['rack_label']) ?></td>
                                <td><span class="badge <?= !empty($rk['is_active']) ? 'badge-active' : 'badge-inactive' ?>"><?= !empty($rk['is_active']) ? 'Active' : 'Inactive' ?></span></td>
                                <td><?php if ($canManage): ?><form method="post" action="/storage/locations.php?section_id=<?= e($selectedSectionId) ?>"><?= SessionManager::csrfField() ?><input type="hidden" name="action" value="toggle_active"><input type="hidden" name="level" value="RACK"><input type="hidden" name="id" value="<?= e($rk['rack_id']) ?>"><input type="hidden" name="target" value="<?= !empty($rk['is_active']) ? '0' : '1' ?>"><button class="btn btn-secondary btn-sm" type="submit"><?= !empty($rk['is_active']) ? 'Deactivate' : 'Activate' ?></button></form><?php endif; ?></td>
                            </tr>
                        <?php endforeach; ?>
                        <?php foreach ($hierarchy['shelves'] as $sh): ?>
                            <tr>
                                <td>Shelf</td><td class="mono"><?= e($sh['shelf_code']) ?></td><td><?= e($sh['shelf_label']) ?></td>
                                <td><span class="badge <?= !empty($sh['is_active']) ? 'badge-active' : 'badge-inactive' ?>"><?= !empty($sh['is_active']) ? 'Active' : 'Inactive' ?></span></td>
                                <td><?php if ($canManage): ?><form method="post" action="/storage/locations.php?section_id=<?= e($selectedSectionId) ?>"><?= SessionManager::csrfField() ?><input type="hidden" name="action" value="toggle_active"><input type="hidden" name="level" value="SHELF"><input type="hidden" name="id" value="<?= e($sh['shelf_id']) ?>"><input type="hidden" name="target" value="<?= !empty($sh['is_active']) ? '0' : '1' ?>"><button class="btn btn-secondary btn-sm" type="submit"><?= !empty($sh['is_active']) ? 'Deactivate' : 'Activate' ?></button></form><?php endif; ?></td>
                            </tr>
                        <?php endforeach; ?>
                        <?php foreach ($hierarchy['positions'] as $pos): ?>
                            <tr>
                                <td>Position <?= !empty($pos['is_exclusive']) ? '(Excl)' : '(Shared)' ?></td><td class="mono"><?= e($pos['position_code']) ?></td><td><?= e($pos['position_label']) ?></td>
                                <td><span class="badge <?= !empty($pos['is_active']) ? 'badge-active' : 'badge-inactive' ?>"><?= !empty($pos['is_active']) ? 'Active' : 'Inactive' ?></span></td>
                                <td><?php if ($canManage): ?><form method="post" action="/storage/locations.php?section_id=<?= e($selectedSectionId) ?>"><?= SessionManager::csrfField() ?><input type="hidden" name="action" value="toggle_active"><input type="hidden" name="level" value="POSITION"><input type="hidden" name="id" value="<?= e($pos['location_id']) ?>"><input type="hidden" name="target" value="<?= !empty($pos['is_active']) ? '0' : '1' ?>"><button class="btn btn-secondary btn-sm" type="submit"><?= !empty($pos['is_active']) ? 'Deactivate' : 'Activate' ?></button></form><?php endif; ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
    </section>
<?php endif; ?>
<script src="/assets/js/storage.js" defer></script>
<?php
if ($isSuperAdmin) { AdminLayout::end(); } else { WorkspaceLayout::end(); }

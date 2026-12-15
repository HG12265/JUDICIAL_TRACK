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
$authUser = AccessControl::requireActiveWorkspace($pdo, 'SECTION_STAFF', 'SECTION');

$active = $authUser['active_assignment'];
$courtId = (int) $active['court_id'];
$sectionId = (int) $active['section_id'];

$section = WorkspaceScopeService::getScopedCourtSection($pdo, $courtId, $sectionId);
$subUnits = WorkspaceScopeService::listSectionSubUnits($pdo, $sectionId);

WorkspaceLayout::begin('My Section', 'details', $authUser, WorkspaceNav::sectionNav($authUser), [
    ['label' => 'My Section', 'href' => null],
]);
?>
<div class="page-header">
    <div>
        <h1 class="page-title">My Section Details</h1>
        <p class="page-subtitle">Organisational record for your currently assigned court section.</p>
    </div>
</div>

<section class="panel" aria-labelledby="my-section-info">
    <div class="panel-header">
        <h2 class="panel-title" id="my-section-info"><?= e($section['section_name']) ?></h2>
        <span class="badge <?= !empty($section['is_active']) ? 'badge-active' : 'badge-inactive' ?>">
            <?= !empty($section['is_active']) ? 'Active' : 'Inactive' ?>
        </span>
    </div>
    <div class="panel-body">
        <div class="meta-list">
            <div class="meta-item">
                <div class="meta-label">Assigned Court</div>
                <div class="meta-value"><?= e($section['court_name']) ?> (<?= e($section['court_code']) ?>)</div>
            </div>
            <div class="meta-item">
                <div class="meta-label">Section Code</div>
                <div class="meta-value mono"><?= e($section['section_code']) ?></div>
            </div>
            <div class="meta-item">
                <div class="meta-label">Section Type</div>
                <div class="meta-value"><?= e($section['type_name']) ?></div>
            </div>
            <div class="meta-item">
                <div class="meta-label">Assigned Role</div>
                <div class="meta-value"><?= e($active['role_name']) ?></div>
            </div>
        </div>
        <?php if (!empty($section['type_description'])): ?>
            <p style="margin-top: 16px;"><?= e($section['type_description']) ?></p>
        <?php endif; ?>
    </div>
</section>

<?php if (count($subUnits) > 0): ?>
    <section class="panel" aria-labelledby="section-subunits-title">
        <div class="panel-header">
            <h2 class="panel-title" id="section-subunits-title">Configured Section Sub-Units (<?= e(count($subUnits)) ?>)</h2>
        </div>
        <div class="panel-body">
            <div class="table-responsive">
                <table class="data-table">
                    <thead><tr><th>Sub-Unit Code</th><th>Sub-Unit Name</th><th>Status</th></tr></thead>
                    <tbody>
                        <?php foreach ($subUnits as $su): ?>
                            <tr>
                                <td class="mono"><?= e($su['sub_unit_code']) ?></td>
                                <td><strong><?= e($su['sub_unit_name']) ?></strong></td>
                                <td><span class="badge <?= $su['is_active'] ? 'badge-active' : 'badge-inactive' ?>"><?= $su['is_active'] ? 'Active' : 'Inactive' ?></span></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </section>
<?php endif; ?>
<?php
WorkspaceLayout::end();

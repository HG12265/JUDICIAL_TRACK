<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/includes/auth/SessionManager.php';
require_once dirname(__DIR__) . '/includes/validation/Validator.php';
require_once dirname(__DIR__) . '/includes/services/AuditService.php';
require_once dirname(__DIR__) . '/includes/auth/AuthService.php';
require_once dirname(__DIR__) . '/includes/middleware/AccessControl.php';
require_once dirname(__DIR__) . '/includes/services/OrganisationService.php';
require_once dirname(__DIR__) . '/includes/services/WorkspaceScopeService.php';
require_once dirname(__DIR__) . '/includes/workspace/WorkspaceNav.php';
require_once dirname(__DIR__) . '/includes/layout/WorkspaceLayout.php';

jt_send_security_headers();
$pdo = jt_db();
$authUser = AccessControl::requireActiveWorkspace($pdo, 'COMMON_FILING_STAFF', 'COMMON_FILING');

$active = $authUser['active_assignment'];
$cfSectionId = (int) $active['section_id'];
$commonFiling = OrganisationService::getCommonFilingSection($pdo);
$cfTables = WorkspaceScopeService::listCommonFilingWorkTables($pdo, $cfSectionId);

WorkspaceLayout::begin('Common Filing Overview', 'overview', $authUser, WorkspaceNav::filingNav($authUser), [
    ['label' => 'Common Filing Overview', 'href' => null],
]);
?>
<div class="page-header">
    <div>
        <h1 class="page-title">Common Filing Section Overview</h1>
        <p class="page-subtitle">Single district-level central filing unit serving all Salem District Judiciary courts.</p>
    </div>
</div>

<section class="panel" aria-labelledby="cf-meta-title">
    <div class="panel-header">
        <h2 class="panel-title" id="cf-meta-title"><?= e($commonFiling['section_name'] ?? 'Common Filing Section') ?></h2>
        <span class="badge badge-gold"><?= e($commonFiling['section_code'] ?? 'DIST-COMMON-FILING') ?></span>
    </div>
    <div class="panel-body">
        <div class="meta-list">
            <div class="meta-item">
                <div class="meta-label">Organisational Scope</div>
                <div class="meta-value">District-Level (All Active Courts)</div>
            </div>
            <div class="meta-item">
                <div class="meta-label">Section Type</div>
                <div class="meta-value"><?= e($commonFiling['type_name'] ?? 'Common Filing Section') ?></div>
            </div>
            <div class="meta-item">
                <div class="meta-label">Assigned Staff Member</div>
                <div class="meta-value"><?= e($authUser['full_name']) ?> (<?= e($authUser['employee_code']) ?>)</div>
            </div>
            <div class="meta-item">
                <div class="meta-label">Assigned Work Table</div>
                <div class="meta-value"><?= e(!empty($active['table_name']) ? $active['table_name'] . ' (' . $active['table_code'] . ')' : 'Section-Wide') ?></div>
            </div>
        </div>
        <?php if (!empty($commonFiling['description'])): ?>
            <p style="margin-top: 16px;"><?= e($commonFiling['description']) ?></p>
        <?php endif; ?>
    </div>
</section>

<section class="panel" aria-labelledby="cf-desk-list-title">
    <div class="panel-header">
        <h2 class="panel-title" id="cf-desk-list-title">Active Common Filing Work Tables (<?= e(count($cfTables)) ?>)</h2>
    </div>
    <div class="panel-body">
        <?php if (count($cfTables) === 0): ?>
            <div class="empty-state">
                <p class="empty-state-title">No physical work tables configured</p>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="data-table">
                    <thead><tr><th>Table Code</th><th>Table Name</th><th>Status</th></tr></thead>
                    <tbody>
                        <?php foreach ($cfTables as $tbl): ?>
                            <tr>
                                <td class="mono"><?= e($tbl['table_code']) ?></td>
                                <td><strong><?= e($tbl['table_name']) ?></strong></td>
                                <td><span class="badge badge-active">Active</span></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</section>
<?php
WorkspaceLayout::end();

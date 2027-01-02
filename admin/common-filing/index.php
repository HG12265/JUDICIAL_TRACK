<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once dirname(__DIR__, 2) . '/includes/auth/SessionManager.php';
require_once dirname(__DIR__, 2) . '/includes/validation/Validator.php';
require_once dirname(__DIR__, 2) . '/includes/services/AuditService.php';
require_once dirname(__DIR__, 2) . '/includes/auth/AuthService.php';
require_once dirname(__DIR__, 2) . '/includes/middleware/AccessControl.php';
require_once dirname(__DIR__, 2) . '/includes/services/OrganisationService.php';
require_once dirname(__DIR__, 2) . '/includes/services/UserAdminService.php';
require_once dirname(__DIR__, 2) . '/includes/services/CommonFilingAdminService.php';
require_once dirname(__DIR__, 2) . '/includes/layout/AdminLayout.php';

jt_send_security_headers();
$pdo = jt_db();
$authUser = AccessControl::requireSuperAdmin($pdo);

$commonFiling = OrganisationService::getCommonFilingSection($pdo);
$error = '';
$reopenDrawer = ''; // 'add_table' | 'edit_table' | 'assign_staff'

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $commonFiling !== null) {
    AccessControl::verifyCsrfOrAbort();
    $action = (string) ($_POST['action'] ?? '');
    $cfId = (int) $commonFiling['section_id'];

    try {
        if ($action === 'create_cf_table') {
            OrganisationService::createTable($pdo, [
                'court_id'   => null,
                'section_id' => $cfId,
                'table_code' => $_POST['table_code'] ?? '',
                'table_name' => $_POST['table_name'] ?? '',
            ], (int) $authUser['user_id'], jt_client_ip());
            SessionManager::setFlash('success', 'Common Filing physical work table created successfully.');
            jt_redirect('/admin/common-filing/index.php?tab=tables');
        } elseif ($action === 'update_cf_table') {
            $tableId = Validator::validatePositiveInt($_POST['table_id'] ?? null, 'Table ID');
            $chk = $pdo->prepare('SELECT 1 FROM section_tables WHERE table_id = :tid AND section_id = :sid');
            $chk->execute([':tid' => $tableId, ':sid' => $cfId]);
            if ($chk->fetchColumn() === false) {
                throw new RuntimeException('Work table does not belong to the district Common Filing Section.');
            }
            OrganisationService::updateTable($pdo, $tableId, [
                'table_code' => $_POST['table_code'] ?? '',
                'table_name' => $_POST['table_name'] ?? '',
            ], (int) $authUser['user_id'], jt_client_ip());
            SessionManager::setFlash('success', 'Common Filing work table updated successfully.');
            jt_redirect('/admin/common-filing/index.php?tab=tables');
        } elseif ($action === 'toggle_cf_table') {
            $tableId = Validator::validatePositiveInt($_POST['table_id'] ?? null, 'Table ID');
            $chk = $pdo->prepare('SELECT 1 FROM section_tables WHERE table_id = :tid AND section_id = :sid');
            $chk->execute([':tid' => $tableId, ':sid' => $cfId]);
            if ($chk->fetchColumn() === false) {
                throw new RuntimeException('Work table does not belong to the district Common Filing Section.');
            }
            $targetActive = ($_POST['target_status'] ?? '') === '1';
            OrganisationService::setTableActive($pdo, $tableId, $targetActive, (int) $authUser['user_id'], jt_client_ip());
            SessionManager::setFlash('success', $targetActive ? 'Work table activated successfully.' : 'Work table deactivated successfully.');
            jt_redirect('/admin/common-filing/index.php?tab=tables');
        } elseif ($action === 'assign_cf_staff') {
            $rawTableId = trim((string) ($_POST['table_id'] ?? ''));
            $validatedTableId = null;
            if ($rawTableId !== '') {
                $validatedTableId = Validator::validatePositiveInt($rawTableId, 'Work Table');
                $tChk = $pdo->prepare('SELECT is_active FROM section_tables WHERE table_id = :tid AND section_id = :sid LIMIT 1');
                $tChk->execute([':tid' => $validatedTableId, ':sid' => $cfId]);
                $tActive = $tChk->fetchColumn();
                if ($tActive === false) {
                    throw new RuntimeException('Selected work table does not belong to the district Common Filing Section.');
                }
                if (!(bool) $tActive) {
                    throw new RuntimeException('Cannot assign staff to an inactive work table.');
                }
            }
            $cfRoleId = $pdo->query("SELECT role_id FROM roles WHERE role_code = 'COMMON_FILING_STAFF' LIMIT 1")->fetchColumn();
            if ($cfRoleId === false) {
                throw new RuntimeException('COMMON_FILING_STAFF role definition not found.');
            }
            UserAdminService::assignRole($pdo, [
                'user_id'  => $_POST['user_id'] ?? null,
                'role_id'  => (int) $cfRoleId,
                'table_id' => $validatedTableId,
            ], (int) $authUser['user_id'], jt_client_ip());
            SessionManager::setFlash('success', 'Staff account assigned to Common Filing Section.');
            jt_redirect('/admin/common-filing/index.php?tab=staff');
        } elseif ($action === 'revoke_cf_assignment') {
            $assignmentId = Validator::validatePositiveInt($_POST['assignment_id'] ?? null, 'Assignment ID');
            $aChk = $pdo->prepare('SELECT 1 FROM user_assignments WHERE assignment_id = :aid AND section_id = :sid');
            $aChk->execute([':aid' => $assignmentId, ':sid' => $cfId]);
            if ($aChk->fetchColumn() === false) {
                throw new RuntimeException('Assignment does not belong to the district Common Filing Section.');
            }
            UserAdminService::deactivateAssignment($pdo, $assignmentId, (int) $authUser['user_id'], jt_client_ip());
            SessionManager::setFlash('success', 'Common Filing assignment revoked.');
            jt_redirect('/admin/common-filing/index.php?tab=staff');
        }
    } catch (Throwable $e) {
        $error = $e instanceof InvalidArgumentException || $e instanceof RuntimeException
            ? $e->getMessage()
            : 'Unable to complete Common Filing administration operation.';
        if ($action === 'create_cf_table') { $reopenDrawer = 'add_table'; }
        elseif ($action === 'update_cf_table') { $reopenDrawer = 'edit_table'; }
        elseif ($action === 'assign_cf_staff') { $reopenDrawer = 'assign_staff'; }
    }
}

$allowedTabs = ['staff', 'tables', 'registered', 'custody', 'dispatches'];
$initialTab = strtolower(trim((string) ($_GET['tab'] ?? 'staff')));
if (!in_array($initialTab, $allowedTabs, true)) {
    $initialTab = 'staff';
}

$stats = $commonFiling !== null
    ? CommonFilingAdminService::getStats($pdo, (int) $commonFiling['section_id'])
    : [
        'assigned_staff' => 0, 'work_tables' => 0, 'active_work_tables' => 0,
        'registered_cases' => 0, 'bundles_in_custody' => 0, 'in_transit' => 0,
        'received_by_sealing' => 0, 'direct_custody_bundles' => 0, 'direct_custody_docs' => 0,
    ];

$cfTablesAll = $commonFiling !== null
    ? OrganisationService::listTables($pdo, null, (int) $commonFiling['section_id'])
    : [];
$courts = OrganisationService::listCourts($pdo);
$unassignedUsers = UserAdminService::listUsersWithoutActiveAssignment($pdo);

AdminLayout::begin('Common Filing Administration', 'common_filing', $authUser, [
    ['label' => 'Common Filing Administration', 'href' => null],
]);
?>
<link rel="stylesheet" href="/assets/css/admin-common-filing.css?v=7.0">

<div class="cf-root"
     id="cf-app"
     data-api-url="/admin/api/common_filing.php"
     data-export-url="/admin/reports/common_filing_export.php"
     data-initial-tab="<?= e($initialTab) ?>"
     data-reopen-drawer="<?= e($reopenDrawer) ?>"
     data-assignments-url="/admin/users/index.php"
     data-direct-bundles="<?= e($stats['direct_custody_bundles']) ?>"
     data-direct-docs="<?= e($stats['direct_custody_docs']) ?>">

    <!-- Page Header -->
    <div class="cf-head">
        <div>
            <p class="cf-eyebrow">Organisation Management</p>
            <h1 class="cf-title">Common Filing Administration</h1>
            <p class="cf-subtitle">Manage district-wide filing staff, work tables and physical case bundles.</p>
        </div>
        <?php if ($commonFiling !== null): ?>
            <div class="cf-head-actions">
                <button type="button" class="cf-btn cf-btn-outline" id="cf-open-add-table">
                    <svg viewBox="0 0 24 24" width="16" height="16" fill="none" aria-hidden="true">
                        <path d="M12 5V19M5 12H19" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"/>
                    </svg>
                    <span>Add Work Table</span>
                </button>
                <button type="button" class="cf-btn cf-btn-primary" id="cf-open-assign-staff">
                    <svg viewBox="0 0 24 24" width="16" height="16" fill="none" aria-hidden="true">
                        <path d="M12 5V19M5 12H19" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"/>
                    </svg>
                    <span>Assign Staff</span>
                </button>
            </div>
        <?php endif; ?>
    </div>

    <?php if ($error !== '' && $reopenDrawer === ''): ?>
        <div class="cf-alert cf-alert-err" role="alert"><?= e($error) ?></div>
    <?php endif; ?>

    <?php if ($commonFiling === null): ?>
        <div class="cf-alert cf-alert-err" role="alert">
            The district-level Common Filing Section was not found. Run reference seed <code>001_seed_reference_data.sql</code>.
        </div>
    <?php else: ?>
        <!-- Compact Navy Identity Panel -->
        <section class="cf-identity" aria-label="Common Filing Section identity">
            <div class="cf-identity-main">
                <span class="cf-identity-ico" aria-hidden="true">
                    <svg viewBox="0 0 24 24" width="22" height="22" fill="none">
                        <path d="M3.5 7.5A2 2 0 0 1 5.5 5.5H9.5L11.5 8H18.5A2 2 0 0 1 20.5 10V17A2 2 0 0 1 18.5 19H5.5A2 2 0 0 1 3.5 17V7.5Z" stroke="currentColor" stroke-width="1.9" stroke-linejoin="round"/>
                    </svg>
                </span>
                <div>
                    <div class="cf-identity-title-row">
                        <h2 class="cf-identity-name"><?= e($commonFiling['section_name']) ?></h2>
                        <span class="cf-id-code mono"><?= e($commonFiling['section_code']) ?></span>
                    </div>
                    <p class="cf-identity-desc">Central filing section serving all 33 courts &middot; District-Level Scope</p>
                </div>
            </div>
            <span class="cf-pill <?= $commonFiling['is_active'] ? 'cf-pill-active' : 'cf-pill-inactive' ?>">
                <?= $commonFiling['is_active'] ? 'Active' : 'Inactive' ?>
            </span>
        </section>

        <!-- 6 Interactive Statistics Cards -->
        <section aria-label="Common Filing statistics">
            <div class="cf-stat-grid">
                <button type="button" class="cf-stat" data-stat-tab="staff">
                    <span class="cf-stat-head">
                        <span class="cf-stat-label">Assigned Staff</span>
                        <span class="cf-stat-ico ico-navy" aria-hidden="true">
                            <svg viewBox="0 0 24 24" width="18" height="18" fill="none"><circle cx="9.5" cy="8.5" r="3" stroke="currentColor" stroke-width="1.8"/><path d="M4 18.5C4.7 15.6 6.8 14 9.5 14C12.2 14 14.3 15.6 15 18.5M16 7.5A2.5 2.5 0 0 1 16 12.2M17 14.4C18.8 14.9 20 16.3 20.5 18.5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
                        </span>
                    </span>
                    <span class="cf-stat-val" id="cf-stat-staff"><?= e($stats['assigned_staff']) ?></span>
                    <span class="cf-stat-note">Active eligible personnel</span>
                </button>

                <button type="button" class="cf-stat" data-stat-tab="tables">
                    <span class="cf-stat-head">
                        <span class="cf-stat-label">Work Tables</span>
                        <span class="cf-stat-ico ico-gold" aria-hidden="true">
                            <svg viewBox="0 0 24 24" width="18" height="18" fill="none"><rect x="3.5" y="4.5" width="17" height="15" rx="2" stroke="currentColor" stroke-width="1.8"/><path d="M3.5 9.5H20.5M9.5 9.5V19.5M14.5 9.5V19.5" stroke="currentColor" stroke-width="1.8"/></svg>
                        </span>
                    </span>
                    <span class="cf-stat-val" id="cf-stat-tables"><?= e($stats['work_tables']) ?></span>
                    <span class="cf-stat-note"><span id="cf-stat-tables-active"><?= e($stats['active_work_tables']) ?></span> active desks</span>
                </button>

                <button type="button" class="cf-stat" data-stat-tab="registered">
                    <span class="cf-stat-head">
                        <span class="cf-stat-label">Registered Cases</span>
                        <span class="cf-stat-ico ico-blue" aria-hidden="true">
                            <svg viewBox="0 0 24 24" width="18" height="18" fill="none"><path d="M4.5 7.5A2 2 0 0 1 6.5 5.5H10L12 7.5H17.5A2 2 0 0 1 19.5 9.5V17A2 2 0 0 1 17.5 19H6.5A2 2 0 0 1 4.5 17V7.5Z" stroke="currentColor" stroke-width="1.8"/></svg>
                        </span>
                    </span>
                    <span class="cf-stat-val" id="cf-stat-registered"><?= e($stats['registered_cases']) ?></span>
                    <span class="cf-stat-note">Cumulative distinct cases</span>
                </button>

                <button type="button" class="cf-stat" data-stat-tab="custody">
                    <span class="cf-stat-head">
                        <span class="cf-stat-label">Bundles in Custody</span>
                        <span class="cf-stat-ico ico-navy" aria-hidden="true">
                            <svg viewBox="0 0 24 24" width="18" height="18" fill="none"><path d="M4 9.5L12 5L20 9.5L12 14L4 9.5ZM4 14.5L12 19L20 14.5" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/></svg>
                        </span>
                    </span>
                    <span class="cf-stat-val" id="cf-stat-custody"><?= e($stats['bundles_in_custody']) ?></span>
                    <span class="cf-stat-note">Currently at Common Filing</span>
                </button>

                <button type="button" class="cf-stat" data-stat-tab="dispatches" data-dispatch-view="in_transit">
                    <span class="cf-stat-head">
                        <span class="cf-stat-label">In Transit</span>
                        <span class="cf-stat-ico ico-amber" aria-hidden="true">
                            <svg viewBox="0 0 24 24" width="18" height="18" fill="none"><path d="M4 8H19M15 4L19 8L15 12M20 16H5M9 12L5 16L9 20" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
                        </span>
                    </span>
                    <span class="cf-stat-val" id="cf-stat-transit"><?= e($stats['in_transit']) ?></span>
                    <span class="cf-stat-note">Awaiting internal receipt</span>
                </button>

                <button type="button" class="cf-stat" data-stat-tab="dispatches" data-dispatch-view="initial_sealing">
                    <span class="cf-stat-head">
                        <span class="cf-stat-label">Received by Sealing</span>
                        <span class="cf-stat-ico ico-green" aria-hidden="true">
                            <svg viewBox="0 0 24 24" width="18" height="18" fill="none"><circle cx="12" cy="12" r="8.5" stroke="currentColor" stroke-width="1.8"/><path d="M8.5 12.5L10.8 14.8L15.8 9.6" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"/></svg>
                        </span>
                    </span>
                    <span class="cf-stat-val" id="cf-stat-sealing"><?= e($stats['received_by_sealing']) ?></span>
                    <span class="cf-stat-note">Cumulative initial handoffs</span>
                </button>
            </div>
        </section>

        <!-- Main 5-Tab Workspace Panel -->
        <section class="cf-panel" aria-label="Common Filing directory and monitoring">
            <div class="cf-tabs" role="tablist" aria-label="Common Filing sections">
                <button type="button" role="tab" class="cf-tab" data-tab="staff" id="tab-staff" aria-controls="cf-tab-body" aria-selected="false">
                    Assigned Staff <span class="cf-tab-cnt" id="cnt-staff"><?= e($stats['assigned_staff']) ?></span>
                </button>
                <button type="button" role="tab" class="cf-tab" data-tab="tables" id="tab-tables" aria-controls="cf-tab-body" aria-selected="false">
                    Work Tables <span class="cf-tab-cnt" id="cnt-tables"><?= e($stats['work_tables']) ?></span>
                </button>
                <button type="button" role="tab" class="cf-tab" data-tab="registered" id="tab-registered" aria-controls="cf-tab-body" aria-selected="false">
                    Registered Cases <span class="cf-tab-cnt" id="cnt-registered"><?= e($stats['registered_cases']) ?></span>
                </button>
                <button type="button" role="tab" class="cf-tab" data-tab="custody" id="tab-custody" aria-controls="cf-tab-body" aria-selected="false">
                    In Custody <span class="cf-tab-cnt" id="cnt-custody"><?= e($stats['bundles_in_custody']) ?></span>
                </button>
                <button type="button" role="tab" class="cf-tab" data-tab="dispatches" id="tab-dispatches" aria-controls="cf-tab-body" aria-selected="false">
                    Dispatch History
                </button>
            </div>

            <div class="cf-tab-body" id="cf-tab-body" role="tabpanel">
                <div class="cf-loading">Loading Common Filing data...</div>
            </div>
        </section>

        <!-- Templates for filter dropdown options (Courts & CF Tables) -->
        <select id="cf-courts-options" hidden>
            <option value="">All Courts</option>
            <?php foreach ($courts as $c): ?>
                <option value="<?= e($c['court_id']) ?>"><?= e($c['court_name']) ?></option>
            <?php endforeach; ?>
        </select>

        <select id="cf-tables-options" hidden>
            <option value="">All Locations</option>
            <option value="DIRECT">Section-Wide</option>
            <?php foreach ($cfTablesAll as $tbl): ?>
                <option value="<?= e($tbl['table_id']) ?>"><?= e($tbl['table_name']) ?> (<?= e($tbl['table_code']) ?>)</option>
            <?php endforeach; ?>
        </select>
    <?php endif; ?>
</div>

<?php if ($commonFiling !== null): ?>
<!-- Add / Edit Common Filing Work Table Drawer -->
<div class="cf-backdrop" id="cf-table-backdrop" hidden>
    <div class="cf-drawer" role="dialog" aria-modal="true" aria-labelledby="cf-table-drawer-title">
        <div class="cf-drawer-head">
            <div>
                <h2 class="cf-drawer-title" id="cf-table-drawer-title">Add Filing Work Table</h2>
                <p class="cf-drawer-sub" id="cf-table-drawer-sub">Create a physical work table for Common Filing.</p>
            </div>
            <button type="button" class="cf-close" id="cf-table-close" aria-label="Close work table drawer">&times;</button>
        </div>
        <form method="post" action="/admin/common-filing/index.php" class="cf-drawer-form" id="cf-table-form">
            <?= SessionManager::csrfField() ?>
            <input type="hidden" name="action" id="cf-table-action" value="<?= $reopenDrawer === 'edit_table' ? 'update_cf_table' : 'create_cf_table' ?>">
            <input type="hidden" name="table_id" id="cf-table-id" value="<?= e($_POST['table_id'] ?? '') ?>">
            <div class="cf-drawer-body">
                <?php if ($error !== '' && ($reopenDrawer === 'add_table' || $reopenDrawer === 'edit_table')): ?>
                    <div class="cf-alert cf-alert-err" role="alert"><?= e($error) ?></div>
                <?php endif; ?>
                <div class="cf-field">
                    <label class="cf-label" for="cf-input-table-name">Work Table Name <span class="cf-req">*</span></label>
                    <input class="cf-input" type="text" id="cf-input-table-name" name="table_name" maxlength="120" required
                           value="<?= e($_POST['table_name'] ?? '') ?>" placeholder="e.g. Filing Counter 01">
                </div>
                <div class="cf-field">
                    <div class="cf-label-row">
                        <label class="cf-label" for="cf-input-table-code">Work Table Code <span class="cf-req">*</span></label>
                        <button type="button" class="cf-link-btn" id="cf-regen-table-code">Regenerate Code</button>
                    </div>
                    <input class="cf-input mono" type="text" id="cf-input-table-code" name="table_code" maxlength="50" required
                           value="<?= e($_POST['table_code'] ?? '') ?>" placeholder="e.g. CF-DESK-01">
                    <p class="cf-help">Automatically suggested. You can edit this code.</p>
                </div>
            </div>
            <div class="cf-drawer-foot">
                <button type="button" class="cf-btn" id="cf-table-cancel">Cancel</button>
                <button type="submit" class="cf-btn cf-btn-primary" id="cf-table-submit">Create Work Table</button>
            </div>
        </form>
    </div>
</div>

<!-- Assign Common Filing Staff Drawer -->
<div class="cf-backdrop" id="cf-assign-backdrop" hidden>
    <div class="cf-drawer" role="dialog" aria-modal="true" aria-labelledby="cf-assign-title">
        <div class="cf-drawer-head">
            <div>
                <h2 class="cf-drawer-title" id="cf-assign-title">Assign Common Filing Staff</h2>
                <p class="cf-drawer-sub">Assign an eligible staff account to the district Common Filing Section.</p>
            </div>
            <button type="button" class="cf-close" id="cf-assign-close" aria-label="Close staff assignment drawer">&times;</button>
        </div>
        <form method="post" action="/admin/common-filing/index.php" class="cf-drawer-form" id="cf-assign-form">
            <?= SessionManager::csrfField() ?>
            <input type="hidden" name="action" value="assign_cf_staff">
            <div class="cf-drawer-body">
                <?php if ($error !== '' && $reopenDrawer === 'assign_staff'): ?>
                    <div class="cf-alert cf-alert-err" role="alert"><?= e($error) ?></div>
                <?php endif; ?>

                <?php if (count($unassignedUsers) === 0): ?>
                    <div class="cf-tab-empty">
                        <p style="margin:0 0 10px;">No unassigned active staff accounts available.</p>
                        <a class="cf-btn cf-btn-sm" href="/admin/users/index.php">Open User Accounts</a>
                    </div>
                <?php else: ?>
                    <div class="cf-field">
                        <label class="cf-label" for="cf-user-search">Filter Staff Accounts</label>
                        <input class="cf-input" type="search" id="cf-user-search" placeholder="Search name, employee code, or username">
                    </div>
                    <div class="cf-field">
                        <label class="cf-label" for="cf-select-user">Select Staff Account <span class="cf-req">*</span></label>
                        <select class="cf-select" id="cf-select-user" name="user_id" required>
                            <option value="">Select unassigned active account</option>
                            <?php foreach ($unassignedUsers as $u): ?>
                                <option value="<?= e($u['user_id']) ?>">
                                    <?= e($u['full_name']) ?> (<?= e($u['employee_code'] ?? '') ?> &middot; <?= e($u['username']) ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="cf-field">
                        <label class="cf-label" for="cf-select-table">Work Table (Optional)</label>
                        <select class="cf-select" id="cf-select-table" name="table_id">
                            <option value="">Section-Wide Common Filing</option>
                            <?php foreach ($cfTablesAll as $tbl): ?>
                                <?php if (!empty($tbl['is_active'])): ?>
                                    <option value="<?= e($tbl['table_id']) ?>"><?= e($tbl['table_name']) ?> (<?= e($tbl['table_code']) ?>)</option>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </select>
                        <p class="cf-help">Leave as Section-Wide for direct Common Filing access without a specific desk.</p>
                    </div>
                <?php endif; ?>
            </div>
            <div class="cf-drawer-foot">
                <button type="button" class="cf-btn" id="cf-assign-cancel">Cancel</button>
                <?php if (count($unassignedUsers) > 0): ?>
                    <button type="submit" class="cf-btn cf-btn-primary" id="cf-assign-submit">Assign Staff</button>
                <?php endif; ?>
            </div>
        </form>
    </div>
</div>

<!-- Read-Only Details Drawer (Work Table / Bundle / Movement Timeline) -->
<div class="cf-backdrop" id="cf-detail-backdrop" hidden>
    <div class="cf-drawer cf-drawer-detail" role="dialog" aria-modal="true" aria-labelledby="cf-detail-title">
        <div class="cf-drawer-head">
            <div class="cf-detail-head-left">
                <button type="button" class="cf-back-btn" id="cf-detail-back" hidden>
                    &larr; <span id="cf-detail-back-label">Back</span>
                </button>
                <div>
                    <h2 class="cf-drawer-title" id="cf-detail-title">Details</h2>
                    <p class="cf-drawer-sub" id="cf-detail-sub">Read-only monitoring view</p>
                </div>
            </div>
            <button type="button" class="cf-close" id="cf-detail-close" aria-label="Close details">&times;</button>
        </div>
        <div class="cf-drawer-body" id="cf-detail-body">
            <div class="cf-loading">Loading details...</div>
        </div>
        <div class="cf-drawer-foot">
            <button type="button" class="cf-btn" id="cf-detail-close-btn">Close</button>
        </div>
    </div>
</div>

<!-- Confirmation Dialog (Table Status Toggle / Revoke Assignment) -->
<div class="cf-backdrop cf-dialog-backdrop" id="cf-confirm-backdrop" hidden>
    <div class="cf-dialog" role="alertdialog" aria-modal="true" aria-labelledby="cf-confirm-title">
        <h2 class="cf-dialog-title" id="cf-confirm-title">Confirm Action</h2>
        <div class="cf-dialog-body" id="cf-confirm-body"></div>
        <form method="post" action="/admin/common-filing/index.php" class="cf-dialog-foot">
            <?= SessionManager::csrfField() ?>
            <input type="hidden" name="action" id="cf-confirm-action" value="">
            <input type="hidden" name="table_id" id="cf-confirm-table-id" value="">
            <input type="hidden" name="target_status" id="cf-confirm-target-status" value="">
            <input type="hidden" name="assignment_id" id="cf-confirm-assignment-id" value="">
            <button type="button" class="cf-btn" id="cf-confirm-cancel">Cancel</button>
            <button type="submit" class="cf-btn cf-btn-primary" id="cf-confirm-submit">Confirm</button>
        </form>
    </div>
</div>
<?php endif; ?>

<script src="/assets/js/admin-common-filing.js?v=7.0" defer></script>
<?php
AdminLayout::end();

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
require_once dirname(__DIR__, 2) . '/includes/services/StaffQrCredentialService.php';
require_once dirname(__DIR__, 2) . '/includes/layout/AdminLayout.php';

jt_send_security_headers();
$pdo = jt_db();
$authUser = AccessControl::requireSuperAdmin($pdo);

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    AccessControl::verifyCsrfOrAbort();
    $action = (string) ($_POST['action'] ?? '');

    try {
        if ($action === 'create_user') {
            UserAdminService::createUserWithAssignment($pdo, $_POST, (int) $authUser['user_id'], jt_client_ip());
            SessionManager::setFlash('success', 'User account created and initial access assignment recorded.');
            jt_redirect('/admin/users/index.php');
        } elseif ($action === 'change_status') {
            $userId = Validator::validatePositiveInt($_POST['user_id'] ?? null, 'User ID');
            $targetStatus = (string) ($_POST['target_status'] ?? '');
            UserAdminService::setUserAccountStatus($pdo, $userId, $targetStatus, (int) $authUser['user_id'], jt_client_ip());
            SessionManager::setFlash('success', 'User account status updated to ' . $targetStatus . '.');
            jt_redirect('/admin/users/index.php');
        } elseif ($action === 'reset_password') {
            $userId = Validator::validatePositiveInt($_POST['user_id'] ?? null, 'User ID');
            $newPwd = (string) ($_POST['new_password'] ?? '');
            $confirmPwd = (string) ($_POST['confirm_password'] ?? '');
            $requireChange = !isset($_POST['require_change']) || $_POST['require_change'] === '1';
            UserAdminService::resetUserPassword($pdo, $userId, $newPwd, $confirmPwd, $requireChange, (int) $authUser['user_id'], jt_client_ip());
            SessionManager::setFlash('success', 'User password reset securely. Account must update password on next login if enforced.');
            jt_redirect('/admin/users/index.php');
        } elseif (in_array($action, ['qr_generate', 'qr_replace', 'qr_revoke', 'qr_disable', 'qr_enable', 'qr_reset_pin', 'qr_unlock'], true)) {
            $userId = Validator::validatePositiveInt($_POST['user_id'] ?? null, 'User ID');
            $adminPassword = (string) ($_POST['admin_password'] ?? '');
            $reauthOk = StaffQrCredentialService::hasRecentReauth();
            if (!$reauthOk && $adminPassword !== '') {
                $reauthOk = StaffQrCredentialService::confirmCurrentPasswordForReauth($pdo, (int) $authUser['user_id'], $adminPassword);
            }
            if (!$reauthOk) {
                throw new RuntimeException('Please confirm your Super Admin password to perform Staff QR credential changes.');
            }

            $reason = Validator::cleanString($_POST['qr_reason'] ?? '', 200);
            if ($action === 'qr_generate' || $action === 'qr_replace') {
                $res = StaffQrCredentialService::generateOrReplaceCredential(
                    $pdo,
                    (int) $authUser['user_id'],
                    $userId,
                    $reason !== '' ? $reason : ($action === 'qr_replace' ? 'Administrative reissue' : 'Initial issuance'),
                    jt_client_ip()
                );
                if (!$res['ok']) {
                    throw new RuntimeException($res['message']);
                }
                StaffQrCredentialService::stashPrintSession(
                    (int) $authUser['user_id'],
                    $userId,
                    (int) $res['credential_id'],
                    (string) $res['raw_token'],
                    (string) $res['target_name'],
                    (string) $res['employee_code']
                );
                SessionManager::setFlash('success', $res['message']);
                jt_redirect('/admin/users/index.php?view=' . $userId);
            } elseif ($action === 'qr_revoke') {
                $res = StaffQrCredentialService::revokeCredential($pdo, (int) $authUser['user_id'], $userId, $reason !== '' ? $reason : 'Administrative revocation', jt_client_ip());
                StaffQrCredentialService::clearPrintSession();
                if (!$res['ok']) {
                    throw new RuntimeException($res['message']);
                }
                SessionManager::setFlash('success', $res['message']);
                jt_redirect('/admin/users/index.php?view=' . $userId);
            } elseif ($action === 'qr_disable') {
                $res = StaffQrCredentialService::setEnabled($pdo, (int) $authUser['user_id'], $userId, false, jt_client_ip());
                if (!$res['ok']) {
                    throw new RuntimeException($res['message']);
                }
                SessionManager::setFlash('success', $res['message']);
                jt_redirect('/admin/users/index.php?view=' . $userId);
            } elseif ($action === 'qr_enable') {
                $res = StaffQrCredentialService::setEnabled($pdo, (int) $authUser['user_id'], $userId, true, jt_client_ip());
                if (!$res['ok']) {
                    throw new RuntimeException($res['message']);
                }
                SessionManager::setFlash('success', $res['message']);
                jt_redirect('/admin/users/index.php?view=' . $userId);
            } elseif ($action === 'qr_reset_pin') {
                $res = StaffQrCredentialService::resetPinEnrolment($pdo, (int) $authUser['user_id'], $userId, jt_client_ip());
                if (!$res['ok']) {
                    throw new RuntimeException($res['message']);
                }
                SessionManager::setFlash('success', $res['message']);
                jt_redirect('/admin/users/index.php?view=' . $userId);
            } elseif ($action === 'qr_unlock') {
                $res = StaffQrCredentialService::unlockCredential($pdo, (int) $authUser['user_id'], $userId, jt_client_ip());
                if (!$res['ok']) {
                    throw new RuntimeException($res['message']);
                }
                SessionManager::setFlash('success', $res['message']);
                jt_redirect('/admin/users/index.php?view=' . $userId);
            }
        }
    } catch (Throwable $e) {
        $error = $e instanceof InvalidArgumentException || $e instanceof RuntimeException
            ? $e->getMessage()
            : 'Unable to complete user account operation.';
    }
}

$search = Validator::cleanString($_GET['search'] ?? '', 100);
$statusFilter = Validator::cleanString($_GET['status'] ?? '', 30);
$viewId = isset($_GET['view']) ? (int) $_GET['view'] : 0;
$resetId = isset($_GET['reset']) ? (int) $_GET['reset'] : 0;

$users = UserAdminService::listUsers($pdo, $search, $statusFilter);
$unassignedStaff = UserAdminService::listStaffWithoutUser($pdo);
$roles = UserAdminService::listRolesWithPermissions($pdo);
$courts = OrganisationService::listCourts($pdo, '', 'active');
$sections = OrganisationService::listSections($pdo, null, '', 'active', false);
$tables = OrganisationService::listTables($pdo, null, null, '', 'active');

$viewUser = $viewId > 0 ? UserAdminService::getUser($pdo, $viewId) : null;
$viewAssignments = $viewUser !== null ? UserAdminService::listAssignments($pdo, (int) $viewUser['user_id']) : [];
$resetUser = $resetId > 0 ? UserAdminService::getUser($pdo, $resetId) : null;

AdminLayout::begin('User Account Management', 'users', $authUser, [
    ['label' => 'User Management', 'href' => null],
    ['label' => 'User Accounts', 'href' => null],
]);
?>
<div class="page-header">
    <div>
        <h1 class="page-title">User Account Management</h1>
        <p class="page-subtitle">
            Provision individual credentials for registered staff, manage active status, and perform secure password resets.
        </p>
    </div>
    <a class="btn btn-secondary btn-sm" href="/admin/roles/assignments.php">Manage Access Assignments &rarr;</a>
</div>

<?php if ($error !== ''): ?>
    <div class="alert alert-error" role="alert"><?= e($error) ?></div>
<?php endif; ?>

<?php if ($viewUser !== null): ?>
    <?php
    $activeViewAssignments = array_values(array_filter(
        $viewAssignments,
        static fn (array $a): bool => (bool) $a['is_active']
    ));
    $historicalViewAssignments = array_values(array_filter(
        $viewAssignments,
        static fn (array $a): bool => !(bool) $a['is_active']
    ));
    $currentSingle = count($activeViewAssignments) === 1 ? $activeViewAssignments[0] : null;
    ?>
    <section class="panel" aria-labelledby="user-detail-title">
        <div class="panel-header">
            <h2 class="panel-title" id="user-detail-title">
                User Details: <?= e($viewUser['username']) ?> (<?= e($viewUser['full_name']) ?>)
            </h2>
            <div class="table-actions">
                <?php if (count($activeViewAssignments) === 1): ?>
                    <a class="btn btn-gold btn-sm" href="/admin/roles/assignments.php?change_user=<?= e($viewUser['user_id']) ?>">Change Role / Assignment</a>
                <?php elseif (count($activeViewAssignments) > 1): ?>
                    <a class="btn btn-danger-outline btn-sm" href="/admin/roles/reconcile.php?user_id=<?= e($viewUser['user_id']) ?>">Reconcile Conflicting Roles</a>
                <?php endif; ?>
                <a class="btn btn-secondary btn-sm" href="/admin/users/index.php">Close Details</a>
            </div>
        </div>
        <div class="panel-body">
            <div class="meta-list" style="margin-bottom: 18px;">
                <div class="meta-item">
                    <span class="meta-item-label">Employee Code</span>
                    <span class="meta-item-value mono"><?= e($viewUser['employee_code']) ?></span>
                </div>
                <div class="meta-item">
                    <span class="meta-item-label">Account Status</span>
                    <span class="meta-item-value"><?= e($viewUser['account_status']) ?></span>
                </div>
                <div class="meta-item">
                    <span class="meta-item-label">Current Role</span>
                    <span class="meta-item-value">
                        <?php if (count($activeViewAssignments) > 1): ?>
                            CONFLICT (<?= e(count($activeViewAssignments)) ?> Active Roles)
                        <?php elseif ($currentSingle !== null): ?>
                            <?= e($currentSingle['role_name']) ?>
                        <?php else: ?>
                            No Active Role
                        <?php endif; ?>
                    </span>
                </div>
                <div class="meta-item">
                    <span class="meta-item-label">Current Court</span>
                    <span class="meta-item-value">
                        <?php if ($currentSingle !== null): ?>
                            <?= e($currentSingle['assignment_scope'] === 'DISTRICT' ? 'District-Wide' : ($currentSingle['assignment_scope'] === 'COMMON_FILING' ? 'District Common Filing' : ($currentSingle['court_name'] ?? '—'))) ?>
                        <?php else: ?>
                            &mdash;
                        <?php endif; ?>
                    </span>
                </div>
                <div class="meta-item">
                    <span class="meta-item-label">Current Section</span>
                    <span class="meta-item-value"><?= e($currentSingle['section_name'] ?? '—') ?></span>
                </div>
                <div class="meta-item">
                    <span class="meta-item-label">Current Physical Work Table</span>
                    <span class="meta-item-value"><?= e($currentSingle['table_name'] ?? '—') ?></span>
                </div>
            </div>
            <p class="form-help" style="margin-bottom: 14px;">
                Password Change Required: <strong><?= $viewUser['must_change_password'] ? 'Yes' : 'No' ?></strong> &middot;
                Last Sign-In: <strong class="mono"><?= e($viewUser['last_login_at'] ?? 'Never') ?></strong>
            </p>

            <?php if (count($activeViewAssignments) > 1): ?>
                <div class="alert alert-error" role="alert">
                    <strong>Conflict Detected:</strong> This user holds <?= e(count($activeViewAssignments)) ?> active assignments.
                    <a href="/admin/roles/reconcile.php?user_id=<?= e($viewUser['user_id']) ?>"><strong>Resolve conflict explicitly &rarr;</strong></a>
                </div>
            <?php endif; ?>

            <h3 class="panel-title" style="margin-bottom: 10px;">Staff QR Code &amp; Secret PIN Authentication</h3>
            <?php
            $qrEligibility = StaffQrCredentialService::checkUserEligibility($pdo, (int) $viewUser['user_id']);
            $qrCred = StaffQrCredentialService::getCredentialForUser($pdo, (int) $viewUser['user_id']);
            $hasValidPrint = StaffQrCredentialService::getValidPrintSession((int) $authUser['user_id'], (int) $viewUser['user_id']) !== null;
            $needsReauthPrompt = !StaffQrCredentialService::hasRecentReauth();
            ?>
            <?php if (!$qrEligibility['eligible']): ?>
                <div class="alert alert-warning" style="margin-bottom: 16px;">
                    <strong>Not Eligible for Staff QR Login:</strong> <?= e($qrEligibility['reason']) ?>
                </div>
            <?php else: ?>
                <div class="meta-list" style="margin-bottom: 12px;">
                    <div class="meta-item">
                        <span class="meta-item-label">QR Credential Status</span>
                        <span class="meta-item-value">
                            <?php if ($qrCred === null): ?>
                                <span class="badge badge-inactive">Not Issued</span>
                            <?php else: ?>
                                <span class="badge <?= $qrCred['credential_status'] === 'ACTIVE' ? 'badge-active' : ($qrCred['credential_status'] === 'REVOKED' ? 'badge-inactive' : 'badge-warning') ?>">
                                    <?= e($qrCred['credential_status']) ?>
                                </span>
                            <?php endif; ?>
                        </span>
                    </div>
                    <div class="meta-item">
                        <span class="meta-item-label">Issued At</span>
                        <span class="meta-item-value mono"><?= e($qrCred ? substr((string) $qrCred['issued_at'], 0, 19) : '—') ?></span>
                    </div>
                    <div class="meta-item">
                        <span class="meta-item-label">PIN Set</span>
                        <span class="meta-item-value"><?= ($qrCred && (bool) $qrCred['has_pin']) ? 'Yes' : 'Pending Setup' ?></span>
                    </div>
                    <div class="meta-item">
                        <span class="meta-item-label">Last QR Sign-In</span>
                        <span class="meta-item-value mono"><?= e(($qrCred && !empty($qrCred['last_used_at'])) ? substr((string) $qrCred['last_used_at'], 0, 19) : 'Never') ?></span>
                    </div>
                    <div class="meta-item">
                        <span class="meta-item-label">Failed PIN Attempts / Lock</span>
                        <span class="meta-item-value">
                            <?= e($qrCred ? (string) $qrCred['failed_pin_attempts'] : '0') ?>
                            <?php if ($qrCred && !empty($qrCred['locked_until']) && strtotime((string) $qrCred['locked_until']) > time()): ?>
                                &middot; <span class="badge badge-warning">Locked until <?= e(substr((string) $qrCred['locked_until'], 0, 19)) ?></span>
                            <?php endif; ?>
                        </span>
                    </div>
                </div>

                <div class="table-actions" style="flex-wrap: wrap; gap: 8px; margin-bottom: 18px;">
                    <?php if ($hasValidPrint): ?>
                        <a class="btn btn-gold btn-sm" href="/admin/users/print_qr.php?user_id=<?= e($viewUser['user_id']) ?>" target="_blank" rel="noopener">Print Newly Issued QR Card</a>
                    <?php endif; ?>

                    <?php if ($qrCred === null || $qrCred['credential_status'] === 'REVOKED'): ?>
                        <form method="post" action="/admin/users/index.php?view=<?= e($viewUser['user_id']) ?>" style="display:inline-flex; gap:6px; align-items:center;">
                            <?= SessionManager::csrfField() ?>
                            <input type="hidden" name="action" value="qr_generate">
                            <input type="hidden" name="user_id" value="<?= e($viewUser['user_id']) ?>">
                            <?php if ($needsReauthPrompt): ?>
                                <input class="form-input" type="password" name="admin_password" placeholder="Confirm Admin Password" required style="width:190px; padding:6px 8px;">
                            <?php endif; ?>
                            <button type="submit" class="btn btn-primary btn-sm">Generate &amp; Enable Staff QR</button>
                        </form>
                    <?php else: ?>
                        <form method="post" action="/admin/users/index.php?view=<?= e($viewUser['user_id']) ?>" style="display:inline-flex; gap:6px; align-items:center;">
                            <?= SessionManager::csrfField() ?>
                            <input type="hidden" name="action" value="qr_replace">
                            <input type="hidden" name="user_id" value="<?= e($viewUser['user_id']) ?>">
                            <?php if ($needsReauthPrompt): ?>
                                <input class="form-input" type="password" name="admin_password" placeholder="Confirm Admin Password" required style="width:190px; padding:6px 8px;">
                            <?php endif; ?>
                            <button type="submit" class="btn btn-primary btn-sm">Replace / Reissue QR</button>
                        </form>

                        <?php if ($qrCred['credential_status'] === 'DISABLED'): ?>
                            <form method="post" action="/admin/users/index.php?view=<?= e($viewUser['user_id']) ?>" style="display:inline;">
                                <?= SessionManager::csrfField() ?>
                                <input type="hidden" name="action" value="qr_enable">
                                <input type="hidden" name="user_id" value="<?= e($viewUser['user_id']) ?>">
                                <button type="submit" class="btn btn-secondary btn-sm">Re-enable QR</button>
                            </form>
                        <?php else: ?>
                            <form method="post" action="/admin/users/index.php?view=<?= e($viewUser['user_id']) ?>" style="display:inline;">
                                <?= SessionManager::csrfField() ?>
                                <input type="hidden" name="action" value="qr_disable">
                                <input type="hidden" name="user_id" value="<?= e($viewUser['user_id']) ?>">
                                <button type="submit" class="btn btn-secondary btn-sm">Temporarily Disable</button>
                            </form>
                        <?php endif; ?>

                        <form method="post" action="/admin/users/index.php?view=<?= e($viewUser['user_id']) ?>" style="display:inline;">
                            <?= SessionManager::csrfField() ?>
                            <input type="hidden" name="action" value="qr_reset_pin">
                            <input type="hidden" name="user_id" value="<?= e($viewUser['user_id']) ?>">
                            <button type="submit" class="btn btn-secondary btn-sm">Reset PIN Enrolment</button>
                        </form>

                        <?php if ((int) $qrCred['failed_pin_attempts'] > 0 || !empty($qrCred['locked_until'])): ?>
                            <form method="post" action="/admin/users/index.php?view=<?= e($viewUser['user_id']) ?>" style="display:inline;">
                                <?= SessionManager::csrfField() ?>
                                <input type="hidden" name="action" value="qr_unlock">
                                <input type="hidden" name="user_id" value="<?= e($viewUser['user_id']) ?>">
                                <button type="submit" class="btn btn-secondary btn-sm">Unlock QR Login</button>
                            </form>
                        <?php endif; ?>

                        <form method="post" action="/admin/users/index.php?view=<?= e($viewUser['user_id']) ?>" style="display:inline;">
                            <?= SessionManager::csrfField() ?>
                            <input type="hidden" name="action" value="qr_revoke">
                            <input type="hidden" name="user_id" value="<?= e($viewUser['user_id']) ?>">
                            <button type="submit" class="btn btn-danger-outline btn-sm">Revoke QR</button>
                        </form>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <h3 class="panel-title" style="margin-bottom: 10px;">Assignment History (<?= e(count($historicalViewAssignments)) ?>)</h3>
            <?php if (count($historicalViewAssignments) === 0): ?>
                <p class="form-help">No historical or revoked assignments recorded for this user.</p>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="data-table">
                        <thead><tr><th>Role</th><th>Scope</th><th>Court</th><th>Section</th><th>Work Table</th><th>Revoked / Ended</th><th>Status</th></tr></thead>
                        <tbody>
                            <?php foreach ($historicalViewAssignments as $a): ?>
                                <tr>
                                    <td><?= e($a['role_name']) ?></td>
                                    <td><span class="badge badge-navy"><?= e($a['assignment_scope']) ?></span></td>
                                    <td><?= e($a['court_name'] ?? ($a['assignment_scope'] === 'DISTRICT' ? 'District-Wide' : 'Common Filing')) ?></td>
                                    <td><?= e($a['section_name'] ?? '—') ?></td>
                                    <td><?= e($a['table_name'] ?? '—') ?></td>
                                    <td class="mono"><?= e($a['effective_until'] ? substr((string) $a['effective_until'], 0, 19) : substr((string) $a['created_at'], 0, 19)) ?></td>
                                    <td><span class="badge badge-inactive">Historical / Revoked</span></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </section>
<?php endif; ?>

<?php if ($resetUser !== null): ?>
    <section class="panel" aria-labelledby="reset-pwd-title">
        <div class="panel-header">
            <h2 class="panel-title" id="reset-pwd-title">
                Administrative Password Reset: <?= e($resetUser['username']) ?> (<?= e($resetUser['full_name']) ?>)
            </h2>
            <a class="btn btn-secondary btn-sm" href="/admin/users/index.php">Cancel Reset</a>
        </div>
        <div class="panel-body">
            <form method="post" action="/admin/users/index.php" class="form-grid">
                <?= SessionManager::csrfField() ?>
                <input type="hidden" name="action" value="reset_password">
                <input type="hidden" name="user_id" value="<?= e($resetUser['user_id']) ?>">

                <div class="form-field">
                    <label class="form-label" for="reset_new_password">New Temporary Password <span class="form-required">*</span></label>
                    <div class="password-input-wrap">
                        <input class="form-input" type="password" id="reset_new_password" name="new_password" minlength="10" maxlength="128" required>
                        <button type="button" class="password-toggle-btn" data-password-toggle="reset_new_password">Show</button>
                    </div>
                    <span class="form-help">Min 10 chars with upper, lower, digit, and special character.</span>
                </div>

                <div class="form-field">
                    <label class="form-label" for="reset_confirm_password">Confirm Password <span class="form-required">*</span></label>
                    <div class="password-input-wrap">
                        <input class="form-input" type="password" id="reset_confirm_password" name="confirm_password" minlength="10" maxlength="128" required>
                        <button type="button" class="password-toggle-btn" data-password-toggle="reset_confirm_password">Show</button>
                    </div>
                </div>

                <div class="form-field-full">
                    <label>
                        <input type="checkbox" name="require_change" value="1" checked>
                        Require user to change password on next sign-in
                    </label>
                </div>

                <div class="form-field-full">
                    <button type="submit" class="btn btn-primary">Reset Password Securely</button>
                </div>
            </form>
        </div>
    </section>
<?php endif; ?>

<section class="panel" aria-labelledby="create-user-title">
    <div class="panel-header">
        <h2 class="panel-title" id="create-user-title">Create User Account &amp; Initial Assignment</h2>
    </div>
    <div class="panel-body">
        <?php if (count($unassignedStaff) === 0): ?>
            <div class="alert alert-warning">
                All active staff members already have individual user accounts. Register new employees in
                <a href="/admin/staff/index.php"><strong>Staff Management</strong></a> first.
            </div>
        <?php else: ?>
            <form method="post" action="/admin/users/index.php" class="form-grid" data-dependent-hierarchy>
                <?= SessionManager::csrfField() ?>
                <input type="hidden" name="action" value="create_user">

                <div class="form-field">
                    <label class="form-label" for="staff_id">Staff Member <span class="form-required">*</span></label>
                    <select class="form-select" id="staff_id" name="staff_id" required>
                        <option value="">Select Registered Staff Member</option>
                        <?php foreach ($unassignedStaff as $st): ?>
                            <option value="<?= e($st['staff_id']) ?>">
                                <?= e($st['full_name']) ?> (<?= e($st['employee_code']) ?> &mdash; <?= e($st['designation']) ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-field">
                    <label class="form-label" for="username">Username <span class="form-required">*</span></label>
                    <input class="form-input" type="text" id="username" name="username" maxlength="80" required placeholder="e.g. bench.clerk01">
                </div>

                <div class="form-field">
                    <label class="form-label" for="create_password">Initial Password <span class="form-required">*</span></label>
                    <div class="password-input-wrap">
                        <input class="form-input" type="password" id="create_password" name="password" minlength="10" maxlength="128" required>
                        <button type="button" class="password-toggle-btn" data-password-toggle="create_password">Show</button>
                    </div>
                    <span class="form-help">Min 10 chars with uppercase, lowercase, digit, and special character.</span>
                </div>

                <div class="form-field">
                    <label class="form-label" for="create_confirm_password">Confirm Initial Password <span class="form-required">*</span></label>
                    <div class="password-input-wrap">
                        <input class="form-input" type="password" id="create_confirm_password" name="confirm_password" minlength="10" maxlength="128" required>
                        <button type="button" class="password-toggle-btn" data-password-toggle="create_confirm_password">Show</button>
                    </div>
                </div>

                <div class="form-field">
                    <label class="form-label" for="role_id">Authorised Role <span class="form-required">*</span></label>
                    <select class="form-select" id="role_id" name="role_id" data-role-select required>
                        <option value="">Select Role</option>
                        <?php foreach ($roles as $r): ?>
                            <option value="<?= e($r['role_id']) ?>" data-scope-type="<?= e($r['scope_type']) ?>">
                                <?= e($r['role_name']) ?> (<?= e($r['scope_type']) ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-field" data-scope-wrap="court" hidden>
                    <label class="form-label" for="court_id">Assigned Court</label>
                    <select class="form-select" id="court_id" name="court_id" data-court-select>
                        <option value="">Select Court</option>
                        <?php foreach ($courts as $c): ?>
                            <option value="<?= e($c['court_id']) ?>"><?= e($c['court_name']) ?> (<?= e($c['court_code']) ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-field" data-scope-wrap="section" hidden>
                    <label class="form-label" for="section_id">Assigned Section</label>
                    <select class="form-select" id="section_id" name="section_id" data-section-select>
                        <option value="">Select Section</option>
                        <?php foreach ($sections as $sec): ?>
                            <option value="<?= e($sec['section_id']) ?>" data-court-id="<?= e($sec['court_id'] ?? '') ?>">
                                <?= e($sec['section_name']) ?> (<?= e($sec['section_code']) ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-field" data-scope-wrap="table" hidden>
                    <label class="form-label" for="table_id">Assigned Physical Work Table</label>
                    <select class="form-select" id="table_id" name="table_id" data-table-select>
                        <option value="">Select Physical Work Table (Optional for Common Filing)</option>
                        <?php foreach ($tables as $tbl): ?>
                            <option value="<?= e($tbl['table_id']) ?>" data-section-id="<?= e($tbl['section_id']) ?>" data-court-id="<?= e($tbl['court_id'] ?? '') ?>">
                                <?= e($tbl['table_name']) ?> (<?= e($tbl['table_code']) ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-field-full" data-scope-wrap="common-filing-note" hidden>
                    <div class="alert alert-warning" style="margin-bottom: 0;">
                        Common Filing Staff will be scoped to the single district-level Common Filing Section.
                    </div>
                </div>

                <div class="form-field-full">
                    <label>
                        <input type="checkbox" name="must_change_password" value="1" checked>
                        Require password change on first login
                    </label>
                </div>

                <div class="form-field-full">
                    <button type="submit" class="btn btn-primary">Create User Account</button>
                </div>
            </form>
        <?php endif; ?>
    </div>
</section>

<section class="panel" aria-labelledby="users-list-title">
    <div class="panel-header">
        <h2 class="panel-title" id="users-list-title">User Accounts (<?= e(count($users)) ?>)</h2>
    </div>
    <div class="panel-body">
        <form method="get" action="/admin/users/index.php" class="filter-bar">
            <div class="form-field">
                <label class="form-label" for="search">Search</label>
                <input class="form-input" type="text" id="search" name="search" value="<?= e($search) ?>" placeholder="Username, staff name, or employee code...">
            </div>
            <div class="form-field">
                <label class="form-label" for="status">Account Status</label>
                <select class="form-select" id="status" name="status">
                    <option value="">All Statuses</option>
                    <?php foreach (['ACTIVE', 'PENDING_ACTIVATION', 'LOCKED', 'SUSPENDED', 'DEACTIVATED'] as $stOpt): ?>
                        <option value="<?= e($stOpt) ?>" <?= $statusFilter === $stOpt ? 'selected' : '' ?>><?= e($stOpt) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="table-actions">
                <button type="submit" class="btn btn-primary">Filter</button>
                <a class="btn btn-secondary" href="/admin/users/index.php">Reset</a>
            </div>
        </form>

        <div class="table-responsive">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Username</th>
                        <th>Staff Member</th>
                        <th>Current Role</th>
                        <th>Current Organisational Scope</th>
                        <th>Status</th>
                        <th>Last Login</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($users as $u): ?>
                        <tr>
                            <td class="mono"><strong><?= e($u['username']) ?></strong></td>
                            <td>
                                <?= e($u['full_name']) ?>
                                <div class="form-help mono"><?= e($u['employee_code']) ?> &middot; <?= e($u['designation']) ?></div>
                            </td>
                            <td>
                                <?php if ((int) ($u['active_assignment_count'] ?? 0) > 1): ?>
                                    <span class="badge badge-deactivated">Conflict (<?= e($u['active_assignment_count']) ?>)</span>
                                <?php elseif (!empty($u['active_role_name'])): ?>
                                    <span class="badge badge-navy"><?= e($u['active_role_name']) ?></span>
                                <?php else: ?>
                                    <span class="badge badge-inactive">Unassigned</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ((int) ($u['active_assignment_count'] ?? 0) > 1): ?>
                                    <a href="/admin/roles/reconcile.php?user_id=<?= e($u['user_id']) ?>"><strong>Reconcile Conflicting Roles &rarr;</strong></a>
                                <?php elseif (($u['active_assignment_scope'] ?? '') === 'DISTRICT'): ?>
                                    District-Wide
                                <?php elseif (($u['active_assignment_scope'] ?? '') === 'COMMON_FILING'): ?>
                                    Common Filing Section<?= !empty($u['active_table_name']) ? ' &middot; ' . e($u['active_table_name']) : '' ?>
                                <?php elseif (!empty($u['active_court_name'])): ?>
                                    <?= e($u['active_court_name']) ?>
                                    <?php if (!empty($u['active_section_name'])): ?>
                                        &rarr; <?= e($u['active_section_name']) ?>
                                    <?php endif; ?>
                                    <?php if (!empty($u['active_table_name'])): ?>
                                        &rarr; <?= e($u['active_table_name']) ?>
                                    <?php endif; ?>
                                <?php else: ?>
                                    <span class="form-help">No Active Assignment</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php $badgeClass = $u['account_status'] === 'ACTIVE' ? 'badge-active' : ($u['account_status'] === 'DEACTIVATED' ? 'badge-deactivated' : 'badge-warning'); ?>
                                <span class="badge <?= e($badgeClass) ?>"><?= e($u['account_status']) ?></span>
                            </td>
                            <td class="mono"><?= e($u['last_login_at'] ? substr((string) $u['last_login_at'], 0, 19) : 'Never') ?></td>
                            <td>
                                <div class="table-actions">
                                    <a class="btn btn-secondary btn-sm" href="/admin/users/index.php?view=<?= e($u['user_id']) ?>">Details</a>
                                    <a class="btn btn-secondary btn-sm" href="/admin/users/index.php?reset=<?= e($u['user_id']) ?>">Reset Password</a>
                                    <?php if ($u['account_status'] === 'ACTIVE'): ?>
                                        <form method="post" action="/admin/users/index.php"
                                              data-confirm="<?= e('Deactivate user account ' . $u['username'] . '? Active sessions will be blocked immediately.') ?>">
                                            <?= SessionManager::csrfField() ?>
                                            <input type="hidden" name="action" value="change_status">
                                            <input type="hidden" name="user_id" value="<?= e($u['user_id']) ?>">
                                            <input type="hidden" name="target_status" value="DEACTIVATED">
                                            <button type="submit" class="btn btn-danger-outline btn-sm">Deactivate</button>
                                        </form>
                                    <?php else: ?>
                                        <form method="post" action="/admin/users/index.php"
                                              data-confirm="<?= e('Activate user account ' . $u['username'] . '?') ?>">
                                            <?= SessionManager::csrfField() ?>
                                            <input type="hidden" name="action" value="change_status">
                                            <input type="hidden" name="user_id" value="<?= e($u['user_id']) ?>">
                                            <input type="hidden" name="target_status" value="ACTIVE">
                                            <button type="submit" class="btn btn-primary btn-sm">Activate</button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</section>
<?php
AdminLayout::end();

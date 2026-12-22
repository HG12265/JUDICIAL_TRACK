<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Account Settings: Staff QR Code & Secret PIN Management
 *
 * Supports:
 * 1. First-time Secret PIN Enrolment (current password + scan issued QR + set PIN).
 * 2. Change Secret PIN (current PIN + new/confirm PIN).
 * 3. Forgotten PIN Recovery (current password + scan issued QR + set new PIN).
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/includes/auth/SessionManager.php';
require_once dirname(__DIR__) . '/includes/validation/Validator.php';
require_once dirname(__DIR__) . '/includes/services/AuditService.php';
require_once dirname(__DIR__) . '/includes/services/StaffQrCredentialService.php';
require_once dirname(__DIR__) . '/includes/auth/AuthService.php';
require_once dirname(__DIR__) . '/includes/middleware/AccessControl.php';

jt_send_security_headers();
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

$pdo = jt_db();
$user = AccessControl::requireAuth($pdo, false);

$returnHref = WorkspaceContext::dashboardUrlForUser($user);
$eligibility = StaffQrCredentialService::checkUserEligibility($pdo, (int) $user['user_id']);
$credential = StaffQrCredentialService::getCredentialForUser($pdo, (int) $user['user_id']);
$errorMessage = '';
$successMessage = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    AccessControl::verifyCsrfOrAbort();
    $action = (string) ($_POST['action'] ?? '');

    try {
        if ($action === 'setup_or_recover_pin') {
            $res = StaffQrCredentialService::setupOrRecoverPin(
                $pdo,
                (int) $user['user_id'],
                (string) ($_POST['current_password'] ?? ''),
                (string) ($_POST['staff_qr_token'] ?? ''),
                (string) ($_POST['new_pin'] ?? ''),
                (string) ($_POST['confirm_pin'] ?? ''),
                jt_client_ip()
            );
            if ($res['ok']) {
                $successMessage = $res['message'];
                $credential = StaffQrCredentialService::getCredentialForUser($pdo, (int) $user['user_id']);
            } else {
                $errorMessage = $res['message'];
            }
        } elseif ($action === 'change_pin') {
            $res = StaffQrCredentialService::changePin(
                $pdo,
                (int) $user['user_id'],
                (string) ($_POST['current_pin'] ?? ''),
                (string) ($_POST['new_pin'] ?? ''),
                (string) ($_POST['confirm_pin'] ?? ''),
                jt_client_ip()
            );
            if ($res['ok']) {
                $successMessage = $res['message'];
                $credential = StaffQrCredentialService::getCredentialForUser($pdo, (int) $user['user_id']);
            } else {
                $errorMessage = $res['message'];
            }
        }
    } catch (Throwable $e) {
        $errorMessage = $e instanceof InvalidArgumentException || $e instanceof RuntimeException
            ? $e->getMessage()
            : 'Unable to update Secret PIN right now.';
    }
}

$flashes = SessionManager::consumeFlashes();
$credStatus = $credential ? (string) $credential['credential_status'] : 'NOT_ISSUED';
$qrImageUploadEnabled = StaffQrCredentialService::isImageUploadEnabled();
?><!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Staff QR &amp; Secret PIN — JUDICIAL TRACK</title>
    <link rel="icon" type="image/svg+xml" href="/assets/icons/brand-mark.svg">
    <link rel="stylesheet" href="/assets/css/portal.css">
</head>
<body class="auth-page">
    <header class="auth-header">
        <div class="auth-header-inner">
            <a class="brand-lockup" href="<?= e($returnHref) ?>">
                <img src="/assets/icons/brand-mark.svg" alt="" width="38" height="38">
                <span class="brand-text">
                    <span class="brand-name">JUDICIAL TRACK</span>
                    <span class="brand-subtitle">Salem District Judiciary</span>
                </span>
            </a>

            <div class="table-actions">
                <a class="btn btn-secondary btn-sm" href="/change-password.php">Change Password</a>
                <a class="btn btn-secondary btn-sm" href="<?= e($returnHref) ?>">Dashboard</a>
            </div>
        </div>
    </header>

    <main class="auth-main">
        <section class="auth-card auth-card-wide" aria-labelledby="qr-pin-heading">
            <div class="auth-eyebrow">ACCOUNT SECURITY</div>
            <h1 class="auth-title" id="qr-pin-heading">Staff QR &amp; Secret PIN</h1>
            <p class="auth-subtitle">
                Signed in as <strong><?= e($user['full_name']) ?></strong> (<?= e($user['username']) ?>) &middot;
                Credential Status:
                <span class="badge <?= $credStatus === 'ACTIVE' ? 'badge-active' : ($credStatus === 'PENDING_PIN_SETUP' ? 'badge-warning' : 'badge-inactive') ?>">
                    <?= e($credStatus) ?>
                </span>
            </p>

            <?php foreach ($flashes as $flash): ?>
                <?php $cls = $flash['type'] === 'success' ? 'alert-success' : ($flash['type'] === 'warning' ? 'alert-warning' : 'alert-error'); ?>
                <div class="alert <?= e($cls) ?>" role="alert"><?= e($flash['message']) ?></div>
            <?php endforeach; ?>

            <?php if ($successMessage !== ''): ?>
                <div class="alert alert-success" role="alert"><?= e($successMessage) ?></div>
            <?php endif; ?>

            <?php if ($errorMessage !== ''): ?>
                <div class="alert alert-error" role="alert"><?= e($errorMessage) ?></div>
            <?php endif; ?>

            <?php if (!$eligibility['eligible']): ?>
                <div class="alert alert-warning" role="alert">
                    <?= e($eligibility['reason']) ?>
                </div>
            <?php elseif ($credential === null || $credStatus === 'REVOKED'): ?>
                <div class="alert alert-warning" role="alert">
                    No active or pending Staff QR card has been issued for your account. Contact the Super Admin to generate and print your official Staff QR card.
                </div>
            <?php elseif ($credStatus === 'DISABLED'): ?>
                <div class="alert alert-warning" role="alert">
                    Your Staff QR credential is temporarily disabled. Contact the Super Admin to re-enable it.
                </div>
            <?php else: ?>
                <?php if ($credStatus === 'ACTIVE'): ?>
                    <div class="staff-qr-next-steps">
                        <div class="staff-qr-next-title">Setup Complete &mdash; Ready for QR + PIN Sign-In</div>
                        <p class="form-help" style="margin: 0 0 12px;">
                            Next time you sign in, open the <strong>QR Code &amp; PIN</strong> tab on the login page, scan or upload your Staff QR card, and enter your 6-digit Secret PIN.
                        </p>
                        <div class="table-actions" style="flex-wrap: wrap; gap: 10px;">
                            <a class="btn btn-primary" href="<?= e($returnHref) ?>">Go to Dashboard</a>
                            <form method="post" action="/logout.php" style="margin: 0;">
                                <?= SessionManager::csrfField() ?>
                                <button type="submit" class="btn btn-gold">Sign Out &amp; Test QR Login</button>
                            </form>
                        </div>
                    </div>

                    <details class="staff-qr-accordion">
                        <summary class="staff-qr-accordion-summary">Change Existing Secret PIN</summary>
                        <div class="staff-qr-accordion-body">
                            <form class="auth-form" method="post" action="/account/qr-pin.php" autocomplete="off">
                                <?= SessionManager::csrfField() ?>
                                <input type="hidden" name="action" value="change_pin">

                                <div class="form-field">
                                    <label class="form-label" for="current_pin">Current 6-Digit PIN <span class="form-required">*</span></label>
                                    <input class="form-input staff-pin-input" type="password" id="current_pin" name="current_pin" inputmode="numeric" maxlength="6" pattern="[0-9]{6}" required data-pin-field>
                                </div>
                                <div class="form-field">
                                    <label class="form-label" for="change_new_pin">New 6-Digit PIN <span class="form-required">*</span></label>
                                    <input class="form-input staff-pin-input" type="password" id="change_new_pin" name="new_pin" inputmode="numeric" maxlength="6" pattern="[0-9]{6}" required data-pin-field>
                                </div>
                                <div class="form-field">
                                    <label class="form-label" for="change_confirm_pin">Confirm New 6-Digit PIN <span class="form-required">*</span></label>
                                    <input class="form-input staff-pin-input" type="password" id="change_confirm_pin" name="confirm_pin" inputmode="numeric" maxlength="6" pattern="[0-9]{6}" required data-pin-field>
                                </div>

                                <button type="submit" class="btn btn-primary">Update Secret PIN</button>
                            </form>
                        </div>
                    </details>

                    <details class="staff-qr-accordion">
                        <summary class="staff-qr-accordion-summary">Forgotten PIN Recovery (Password + Staff QR)</summary>
                        <div class="staff-qr-accordion-body">
                <?php else: ?>
                    <h2 class="panel-title" style="margin-bottom: 10px;">Complete First-Time PIN Enrolment</h2>
                <?php endif; ?>
                <p class="form-help" style="margin-bottom: 14px;">
                    Confirm your current account password, scan your issued Staff QR card (via USB scanner or camera), and choose a 6-digit PIN. Avoid repeated digits or sequences like <code>123456</code>.
                </p>

                <form class="auth-form" method="post" action="/account/qr-pin.php" autocomplete="off">
                    <?= SessionManager::csrfField() ?>
                    <input type="hidden" name="action" value="setup_or_recover_pin">

                    <div class="form-field">
                        <label class="form-label" for="setup_current_password">Current Account Password <span class="form-required">*</span></label>
                        <input class="form-input" type="password" id="setup_current_password" name="current_password" autocomplete="current-password" required>
                    </div>

                    <div class="form-field">
                        <label class="form-label" for="setup_staff_qr_token">Scan Issued Staff QR Card <span class="form-required">*</span></label>
                        <input class="form-input" type="password" id="setup_staff_qr_token" name="staff_qr_token" placeholder="Focus here and scan Staff QR card" autocomplete="off" maxlength="128" required>
                        <div class="staff-qr-controls" style="margin-top: 8px; margin-bottom: 4px;">
                            <button type="button" id="acct-qr-start-btn" class="btn btn-secondary btn-sm">Scan with Camera</button>
                            <button type="button" id="acct-qr-stop-btn" class="btn btn-secondary btn-sm" disabled>Stop Camera</button>
                            <?php if ($qrImageUploadEnabled): ?>
                                <button type="button" id="acct-qr-choose-image-btn" class="btn btn-secondary btn-sm">Upload QR Code Image</button>
                            <?php endif; ?>
                        </div>
                        <?php if ($qrImageUploadEnabled): ?>
                            <input
                                type="file"
                                id="acct-qr-image-input"
                                class="staff-qr-file-input"
                                accept="image/png,image/jpeg,image/webp,.png,.jpg,.jpeg,.webp"
                                hidden
                            >
                            <p class="form-help" style="margin: 2px 0 4px;">
                                PNG, JPG, JPEG, or WEBP (max 5 MB). Decoded locally in your browser &mdash; images are never uploaded.
                            </p>
                            <p id="acct-qr-image-filename" class="staff-qr-file-name" hidden></p>
                            <div id="acct-qr-image-actions" class="staff-qr-upload-actions" hidden>
                                <button type="button" id="acct-qr-remove-image-btn" class="btn btn-danger-outline btn-sm">Remove Image</button>
                            </div>
                        <?php endif; ?>
                        <div id="acct-qr-status" class="staff-qr-status" hidden></div>
                        <div id="acct-qr-video-wrap" class="staff-qr-video-wrap" hidden>
                            <video id="acct-qr-video" class="staff-qr-video" muted playsinline></video>
                            <canvas id="acct-qr-canvas" class="staff-qr-canvas"></canvas>
                        </div>
                    </div>

                    <div class="form-field">
                        <label class="form-label" for="setup_new_pin">New 6-Digit Secret PIN <span class="form-required">*</span></label>
                        <input class="form-input staff-pin-input" type="password" id="setup_new_pin" name="new_pin" inputmode="numeric" maxlength="6" pattern="[0-9]{6}" required data-pin-field>
                    </div>

                    <div class="form-field">
                        <label class="form-label" for="setup_confirm_pin">Confirm 6-Digit Secret PIN <span class="form-required">*</span></label>
                        <input class="form-input staff-pin-input" type="password" id="setup_confirm_pin" name="confirm_pin" inputmode="numeric" maxlength="6" pattern="[0-9]{6}" required data-pin-field>
                    </div>

                    <div class="table-actions">
                        <button type="submit" class="btn btn-primary">
                            <?= $credStatus === 'ACTIVE' ? 'Recover &amp; Set New PIN' : 'Activate Staff QR &amp; PIN' ?>
                        </button>
                        <a class="btn btn-secondary" href="<?= e($returnHref) ?>">Cancel</a>
                    </div>
                </form>
                <?php if ($credStatus === 'ACTIVE'): ?>
                        </div>
                    </details>
                <?php endif; ?>
            <?php endif; ?>
        </section>
    </main>

    <script src="/assets/vendor/qr-decoder/jsQR.js" defer></script>
    <?php if ($qrImageUploadEnabled): ?>
        <script src="/assets/js/staff-qr-image-decode.js" defer></script>
    <?php endif; ?>
    <script src="/assets/js/account-qr-pin.js" defer></script>
</body>
</html>

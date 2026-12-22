<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/auth/SessionManager.php';
require_once __DIR__ . '/includes/validation/Validator.php';
require_once __DIR__ . '/includes/services/AuditService.php';
require_once __DIR__ . '/includes/services/StaffQrCredentialService.php';
require_once __DIR__ . '/includes/services/StaffQrAuthService.php';
require_once __DIR__ . '/includes/auth/AuthService.php';

jt_send_security_headers();
SessionManager::start();

$pdo = jt_db();

// Redirect already-authenticated sessions directly to their authorised destination
$existingUser = AuthService::resolveAuthenticatedUser($pdo);
if ($existingUser !== null) {
    if ($existingUser['must_change_password']) {
        jt_redirect('/change-password.php');
    }
    jt_redirect(WorkspaceContext::dashboardUrlForUser($existingUser));
}

$errorMessage = '';
$usernameValue = '';
$activeTab = 'password';
$qrImageUploadEnabled = StaffQrCredentialService::isImageUploadEnabled();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $submittedCsrf = isset($_POST['csrf_token']) && is_string($_POST['csrf_token']) ? $_POST['csrf_token'] : null;
    if (!SessionManager::verifyCsrfToken($submittedCsrf)) {
        http_response_code(403);
        $errorMessage = 'Invalid security token. Please refresh the page and try again.';
    } else {
        $loginMethod = (string) ($_POST['login_method'] ?? 'password');

        if (in_array($loginMethod, ['staff_qr_pin', 'staff_qr_setup', 'staff_qr_reset'], true)) {
            $activeTab = 'qr';
            $challengeToken = (string) ($_POST['challenge_token'] ?? '');

            if ($loginMethod === 'staff_qr_setup') {
                $result = StaffQrAuthService::activatePinAndLogin(
                    $pdo,
                    $challengeToken,
                    (string) ($_POST['account_password'] ?? ''),
                    (string) ($_POST['new_pin'] ?? ''),
                    (string) ($_POST['confirm_pin'] ?? ''),
                    jt_client_ip(),
                    jt_user_agent()
                );
            } elseif ($loginMethod === 'staff_qr_reset') {
                $result = StaffQrAuthService::resetPinAndLogin(
                    $pdo,
                    $challengeToken,
                    (string) ($_POST['account_password'] ?? ''),
                    (string) ($_POST['new_pin'] ?? ''),
                    (string) ($_POST['confirm_pin'] ?? ''),
                    jt_client_ip(),
                    jt_user_agent()
                );
            } else {
                $result = StaffQrAuthService::verifyChallengeAndLogin(
                    $pdo,
                    $challengeToken,
                    (string) ($_POST['secret_pin'] ?? ''),
                    jt_client_ip(),
                    jt_user_agent()
                );
            }

            if ($result['ok']) {
                if ($result['must_change_password']) {
                    jt_redirect('/change-password.php');
                }
                jt_redirect((string) ($result['redirect_url'] ?? '/workspace.php'));
            }

            $errorMessage = $result['message'];
        } else {
            $usernameValue = trim((string) ($_POST['username'] ?? ''));
            $password = (string) ($_POST['password'] ?? '');

            $result = AuthService::authenticate(
                $pdo,
                $usernameValue,
                $password,
                jt_client_ip(),
                jt_user_agent()
            );

            if ($result['ok']) {
                if ($result['must_change_password']) {
                    jt_redirect('/change-password.php');
                }
                jt_redirect((string) ($result['redirect_url'] ?? '/workspace.php'));
            }

            $errorMessage = $result['message'];
        }
    }
}

$flashes = SessionManager::consumeFlashes();
?><!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="Staff Login — JUDICIAL TRACK, Salem District Judiciary. Authorised Personnel Only.">
    <title>Staff Login — JUDICIAL TRACK</title>
    <link rel="icon" type="image/svg+xml" href="assets/icons/brand-mark.svg">
    <link rel="stylesheet" href="assets/css/portal.css">
</head>
<body class="auth-page">
    <header class="auth-header">
        <div class="auth-header-inner">
            <a class="brand-lockup" href="index.php" aria-label="JUDICIAL TRACK — Return to Homepage">
                <img src="assets/icons/brand-mark.svg" alt="" width="38" height="38">
                <span class="brand-text">
                    <span class="brand-name">JUDICIAL TRACK</span>
                    <span class="brand-subtitle">Salem District Judiciary</span>
                </span>
            </a>

            <a class="btn btn-secondary btn-sm" href="index.php">&larr; Back to Home</a>
        </div>
    </header>

    <main class="auth-main">
        <section class="auth-card" aria-labelledby="login-heading">
            <div class="auth-eyebrow">AUTHORISED PERSONNEL ONLY</div>
            <h1 class="auth-title" id="login-heading">Staff Portal Sign In</h1>
            <p class="auth-subtitle">
                Enter your assigned staff credentials to access your authorised judicial workspace.
            </p>

            <?php foreach ($flashes as $flash): ?>
                <?php $flashClass = $flash['type'] === 'success' ? 'alert-success' : ($flash['type'] === 'warning' ? 'alert-warning' : 'alert-error'); ?>
                <div class="alert <?= e($flashClass) ?>" role="alert">
                    <?= e($flash['message']) ?>
                </div>
            <?php endforeach; ?>

            <?php if ($errorMessage !== ''): ?>
                <div class="alert alert-error" role="alert" aria-live="polite">
                    <?= e($errorMessage) ?>
                </div>
            <?php endif; ?>

            <div class="auth-tabs" role="tablist" aria-label="Sign in method">
                <button
                    type="button"
                    id="tab-password-login"
                    class="auth-tab <?= $activeTab === 'password' ? 'is-active' : '' ?>"
                    role="tab"
                    aria-selected="<?= $activeTab === 'password' ? 'true' : 'false' ?>"
                    aria-controls="panel-password-login"
                >
                    Username &amp; Password
                </button>
                <button
                    type="button"
                    id="tab-qr-pin-login"
                    class="auth-tab <?= $activeTab === 'qr' ? 'is-active' : '' ?>"
                    role="tab"
                    aria-selected="<?= $activeTab === 'qr' ? 'true' : 'false' ?>"
                    aria-controls="panel-qr-pin-login"
                >
                    QR Code &amp; PIN
                </button>
            </div>

            <div id="panel-password-login" role="tabpanel" aria-labelledby="tab-password-login"<?= $activeTab === 'qr' ? ' hidden' : '' ?>>
                <form class="auth-form" method="post" action="login.php" novalidate>
                    <?= SessionManager::csrfField() ?>
                    <input type="hidden" name="login_method" value="password">

                    <div class="form-field">
                        <label class="form-label" for="username">
                            Username <span class="form-required" aria-hidden="true">*</span>
                        </label>
                        <input
                            class="form-input"
                            type="text"
                            id="username"
                            name="username"
                            value="<?= e($usernameValue) ?>"
                            autocomplete="username"
                            maxlength="80"
                            required
                            autofocus
                        >
                    </div>

                    <div class="form-field">
                        <label class="form-label" for="password">
                            Password <span class="form-required" aria-hidden="true">*</span>
                        </label>
                        <div class="password-input-wrap">
                            <input
                                class="form-input"
                                type="password"
                                id="password"
                                name="password"
                                autocomplete="current-password"
                                maxlength="128"
                                required
                            >
                            <button
                                type="button"
                                class="password-toggle-btn"
                                data-password-toggle="password"
                                aria-pressed="false"
                                aria-label="Show password"
                            >
                                Show
                            </button>
                        </div>
                    </div>

                    <button type="submit" class="btn btn-primary auth-submit-btn">
                        Sign In
                    </button>
                </form>
            </div>

            <div
                id="panel-qr-pin-login"
                role="tabpanel"
                aria-labelledby="tab-qr-pin-login"
                data-scan-url="/auth/qr_scan.php"
                data-initial-tab="<?= e($activeTab) ?>"
                <?= $activeTab === 'qr' ? '' : ' hidden' ?>
            >
                <div id="staff-qr-status" class="staff-qr-status" role="status" aria-live="polite">
                    Scan your official Staff QR card, then enter your 6-digit secret PIN.
                </div>

                <div id="staff-qr-scan-container">
                    <div class="staff-qr-video-wrap">
                        <video id="staff-qr-video" class="staff-qr-video" muted playsinline></video>
                        <canvas id="staff-qr-canvas" class="staff-qr-canvas"></canvas>
                    </div>

                    <div class="staff-qr-controls">
                        <button type="button" id="staff-qr-start-btn" class="btn btn-primary btn-sm">Start Camera</button>
                        <button type="button" id="staff-qr-stop-btn" class="btn btn-secondary btn-sm" disabled>Stop</button>
                        <button type="button" id="staff-qr-switch-btn" class="btn btn-secondary btn-sm" disabled>Switch Camera</button>
                    </div>

                    <div class="form-field">
                        <label class="form-label" for="staff-qr-camera-select">Camera Device</label>
                        <select id="staff-qr-camera-select" class="form-input" disabled>
                            <option value="">Start camera to detect devices</option>
                        </select>
                    </div>

                    <div class="staff-qr-divider">Or USB QR Scanner</div>

                    <form id="staff-qr-usb-form" autocomplete="off">
                        <?= SessionManager::csrfField() ?>
                        <div class="form-field">
                            <label class="form-label" for="staff-qr-usb-input">Scan with USB Scanner</label>
                            <input
                                type="password"
                                id="staff-qr-usb-input"
                                class="form-input"
                                placeholder="Focus here and scan Staff QR card"
                                autocomplete="off"
                                maxlength="128"
                            >
                        </div>
                        <button type="button" id="staff-qr-usb-submit" class="btn btn-secondary btn-sm">Continue with Scanned QR</button>
                    </form>

                    <?php if ($qrImageUploadEnabled): ?>
                        <div class="staff-qr-divider">Or Upload QR Code Image</div>

                        <div class="staff-qr-upload-box">
                            <input
                                type="file"
                                id="staff-qr-image-input"
                                class="staff-qr-file-input"
                                accept="image/png,image/jpeg,image/webp,.png,.jpg,.jpeg,.webp"
                                hidden
                            >
                            <div class="staff-qr-controls" style="margin-bottom: 6px;">
                                <button type="button" id="staff-qr-choose-image-btn" class="btn btn-secondary btn-sm">Upload QR Code Image</button>
                            </div>
                            <p class="form-help" style="margin: 0;">
                                PNG, JPG, JPEG, or WEBP (max 5 MB). Decoded locally in your browser &mdash; images are never uploaded.
                            </p>
                            <p id="staff-qr-image-filename" class="staff-qr-file-name" hidden></p>
                            <div id="staff-qr-image-actions" class="staff-qr-upload-actions" hidden>
                                <button type="button" id="staff-qr-remove-image-btn" class="btn btn-danger-outline btn-sm">Remove Image</button>
                            </div>
                        </div>
                    <?php endif; ?>
                </div>

                <div id="staff-qr-pin-section" hidden>
                    <form id="staff-qr-login-form" class="auth-form" method="post" action="login.php" autocomplete="off" novalidate data-loading-text="Signing in...">
                        <?= SessionManager::csrfField() ?>
                        <input type="hidden" name="login_method" value="staff_qr_pin">
                        <input type="hidden" name="challenge_token" id="staff-qr-challenge-token" value="">

                        <div class="form-field">
                            <label class="form-label" for="staff-secret-pin">
                                Enter Secret PIN <span class="form-required" aria-hidden="true">*</span>
                            </label>
                            <div class="password-input-wrap">
                                <input
                                    class="form-input staff-pin-input"
                                    type="password"
                                    id="staff-secret-pin"
                                    name="secret_pin"
                                    inputmode="numeric"
                                    pattern="[0-9]{6}"
                                    maxlength="6"
                                    autocomplete="off"
                                    placeholder="&bull;&bull;&bull;&bull;&bull;&bull;"
                                    data-pin-numeric
                                    required
                                >
                                <button type="button" class="password-toggle-btn" data-password-toggle="staff-secret-pin" aria-pressed="false" aria-label="Show PIN">Show</button>
                            </div>
                        </div>

                        <div class="staff-qr-pin-actions">
                            <button type="submit" class="btn btn-primary auth-submit-btn">Login</button>
                        </div>

                        <div class="staff-qr-links">
                            <button type="button" id="staff-qr-forgot-btn" class="staff-qr-link-btn">Forgot Secret PIN?</button>
                            <button type="button" id="staff-qr-cancel-btn" class="staff-qr-link-btn">Rescan QR</button>
                            <button type="button" id="staff-qr-back-login-btn" class="staff-qr-link-btn">Back to Login</button>
                        </div>
                    </form>
                </div>

                <div id="staff-qr-setup-section" hidden>
                    <h2 id="staff-qr-setup-heading" class="staff-qr-subhead">Set Your Secret PIN</h2>
                    <form id="staff-qr-setup-form" class="auth-form" method="post" action="login.php" autocomplete="off" novalidate data-loading-text="Processing...">
                        <?= SessionManager::csrfField() ?>
                        <input type="hidden" name="login_method" id="staff-qr-setup-method" value="staff_qr_setup">
                        <input type="hidden" name="challenge_token" id="staff-qr-setup-challenge-token" value="">

                        <div class="form-field">
                            <label class="form-label" for="staff-setup-password">
                                Account Password <span class="form-required" aria-hidden="true">*</span>
                            </label>
                            <div class="password-input-wrap">
                                <input
                                    class="form-input"
                                    type="password"
                                    id="staff-setup-password"
                                    name="account_password"
                                    autocomplete="current-password"
                                    maxlength="128"
                                    required
                                >
                                <button type="button" class="password-toggle-btn" data-password-toggle="staff-setup-password" aria-pressed="false" aria-label="Show password">Show</button>
                            </div>
                        </div>

                        <div class="form-field">
                            <label class="form-label" for="staff-setup-new-pin">
                                New 6-Digit Secret PIN <span class="form-required" aria-hidden="true">*</span>
                            </label>
                            <div class="password-input-wrap">
                                <input
                                    class="form-input staff-pin-input"
                                    type="password"
                                    id="staff-setup-new-pin"
                                    name="new_pin"
                                    inputmode="numeric"
                                    pattern="[0-9]{6}"
                                    maxlength="6"
                                    autocomplete="off"
                                    placeholder="&bull;&bull;&bull;&bull;&bull;&bull;"
                                    data-pin-numeric
                                    required
                                >
                                <button type="button" class="password-toggle-btn" data-password-toggle="staff-setup-new-pin" aria-pressed="false" aria-label="Show PIN">Show</button>
                            </div>
                            <span class="form-help">Avoid repeated digits or sequences like <code>123456</code>.</span>
                        </div>

                        <div class="form-field">
                            <label class="form-label" for="staff-setup-confirm-pin">
                                Confirm Secret PIN <span class="form-required" aria-hidden="true">*</span>
                            </label>
                            <div class="password-input-wrap">
                                <input
                                    class="form-input staff-pin-input"
                                    type="password"
                                    id="staff-setup-confirm-pin"
                                    name="confirm_pin"
                                    inputmode="numeric"
                                    pattern="[0-9]{6}"
                                    maxlength="6"
                                    autocomplete="off"
                                    placeholder="&bull;&bull;&bull;&bull;&bull;&bull;"
                                    data-pin-numeric
                                    required
                                >
                                <button type="button" class="password-toggle-btn" data-password-toggle="staff-setup-confirm-pin" aria-pressed="false" aria-label="Show confirmation PIN">Show</button>
                            </div>
                        </div>

                        <div class="staff-qr-pin-actions">
                            <button type="submit" id="staff-qr-setup-submit" class="btn btn-primary auth-submit-btn">Set PIN &amp; Login</button>
                        </div>

                        <div class="staff-qr-links">
                            <button type="button" id="staff-qr-setup-cancel-btn" class="staff-qr-link-btn">Rescan QR</button>
                            <button type="button" id="staff-qr-setup-back-btn" class="staff-qr-link-btn">Back to Login</button>
                        </div>
                    </form>
                </div>
            </div>

            <p class="auth-footer-note">
                Access scope and permissions are determined server-side from your assigned court, section, or physical work table.
                All sign-in attempts are audited.
            </p>
        </section>
    </main>

    <footer class="auth-footer">
        <div class="auth-footer-inner">
            <span><strong>JUDICIAL TRACK</strong> &mdash; Judicial Case Bundle &amp; Document Tracking System</span>
            <span>Salem District Judiciary &middot; Authorised Personnel Only</span>
        </div>
    </footer>

    <script src="assets/js/auth.js" defer></script>
    <script src="assets/vendor/qr-decoder/jsQR.js" defer></script>
    <?php if ($qrImageUploadEnabled): ?>
        <script src="assets/js/staff-qr-image-decode.js" defer></script>
    <?php endif; ?>
    <script src="assets/js/staff-qr-login.js" defer></script>
</body>
</html>

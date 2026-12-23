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
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="description" content="Staff Login — JUDICIAL TRACK, Salem District Judiciary. Authorised Personnel Only.">
    <title>Staff Login — JUDICIAL TRACK</title>
    <link rel="icon" type="image/png" href="assets/icons/salem-emblem.png">
    <link rel="stylesheet" href="assets/css/login.css?v=2.0">
</head>
<body class="lg-body">
    <a class="lg-skip-link" href="#main-content">Skip to sign in form</a>

    <header class="lg-header">
        <div class="lg-header-inner">
            <a class="lg-brand" href="index.php" aria-label="JUDICIAL TRACK — Return to Homepage">
                <img class="lg-brand-mark" src="assets/icons/salem-emblem.png" alt="Salem District Judiciary Emblem" width="46" height="46">
                <span class="lg-brand-text">
                    <span class="lg-brand-name">JUDICIAL TRACK</span>
                    <span class="lg-brand-sub">Salem District Judiciary</span>
                </span>
            </a>

            <a class="lg-back-btn" href="index.php">
                <svg viewBox="0 0 20 20" width="16" height="16" fill="none" aria-hidden="true">
                    <path d="M15.5 10H4.5M9 5.5L4.5 10L9 14.5" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                </svg>
                <span class="lg-back-label-long">Back to Home</span>
                <span class="lg-back-label-short">Home</span>
            </a>
        </div>
    </header>

    <main id="main-content" class="lg-main">
        <div class="lg-shell">
            <!-- Left Branding Panel (Desktop 900px+) -->
            <aside class="lg-aside" aria-label="Salem District Judiciary">
                <img class="lg-aside-img" src="assets/images/salem-court-arch.jpg" alt="Integrated Court Complex, Salem entrance arch." width="1408" height="928">
                <div class="lg-aside-overlay" aria-hidden="true"></div>
                <div class="lg-aside-content">
                    <div class="lg-aside-rule" aria-hidden="true"></div>
                    <p class="lg-aside-title">JUDICIAL TRACK</p>
                    <p class="lg-aside-sub">Judicial File Tracking System</p>
                    <p class="lg-aside-meta">Salem District Judiciary</p>
                </div>
            </aside>

            <!-- Right Authentication Panel -->
            <section class="lg-panel" aria-labelledby="login-heading">
                <div class="lg-panel-inner">
                    <p class="lg-eyebrow">Authorised Personnel Only</p>
                    <h1 class="lg-title" id="login-heading">Staff Portal Sign In</h1>
                    <p class="lg-subtitle">Sign in to your assigned workspace.</p>

                    <?php foreach ($flashes as $flash): ?>
                        <?php $flashClass = $flash['type'] === 'success' ? 'lg-alert-success' : ($flash['type'] === 'warning' ? 'lg-alert-warning' : 'lg-alert-error'); ?>
                        <div class="lg-alert <?= e($flashClass) ?>" role="alert">
                            <?= e($flash['message']) ?>
                        </div>
                    <?php endforeach; ?>

                    <?php if ($errorMessage !== ''): ?>
                        <div class="lg-alert lg-alert-error" role="alert" aria-live="polite">
                            <?= e($errorMessage) ?>
                        </div>
                    <?php endif; ?>

                    <div class="lg-tabs" role="tablist" aria-label="Sign in method">
                        <button
                            type="button"
                            id="tab-password-login"
                            class="lg-tab <?= $activeTab === 'password' ? 'is-active' : '' ?>"
                            role="tab"
                            aria-selected="<?= $activeTab === 'password' ? 'true' : 'false' ?>"
                            aria-controls="panel-password-login"
                        >
                            <svg viewBox="0 0 24 24" width="17" height="17" fill="none" aria-hidden="true">
                                <circle cx="12" cy="8.5" r="3.5" stroke="currentColor" stroke-width="1.8"/>
                                <path d="M5 19.5C5.9 16 8.7 14 12 14C15.3 14 18.1 16 19 19.5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/>
                            </svg>
                            <span>Username &amp; Password</span>
                        </button>
                        <button
                            type="button"
                            id="tab-qr-pin-login"
                            class="lg-tab <?= $activeTab === 'qr' ? 'is-active' : '' ?>"
                            role="tab"
                            aria-selected="<?= $activeTab === 'qr' ? 'true' : 'false' ?>"
                            aria-controls="panel-qr-pin-login"
                        >
                            <svg viewBox="0 0 24 24" width="17" height="17" fill="none" aria-hidden="true">
                                <rect x="4" y="4" width="6" height="6" rx="1" stroke="currentColor" stroke-width="1.8"/>
                                <rect x="14" y="4" width="6" height="6" rx="1" stroke="currentColor" stroke-width="1.8"/>
                                <rect x="4" y="14" width="6" height="6" rx="1" stroke="currentColor" stroke-width="1.8"/>
                                <path d="M14 14H17V17H14V14ZM20 14V17.5M14 20H20" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
                            </svg>
                            <span>QR Code &amp; PIN</span>
                        </button>
                    </div>

                    <!-- Tab 1: Username & Password -->
                    <div id="panel-password-login" role="tabpanel" aria-labelledby="tab-password-login"<?= $activeTab === 'qr' ? ' hidden' : '' ?>>
                        <form class="lg-form" method="post" action="login.php" novalidate>
                            <?= SessionManager::csrfField() ?>
                            <input type="hidden" name="login_method" value="password">

                            <div class="lg-field">
                                <label class="lg-label" for="username">
                                    Username <span class="lg-req" aria-hidden="true">*</span>
                                </label>
                                <div class="lg-input-wrap">
                                    <span class="lg-input-icon" aria-hidden="true">
                                        <svg viewBox="0 0 24 24" width="18" height="18" fill="none">
                                            <circle cx="12" cy="8.5" r="3.5" stroke="currentColor" stroke-width="1.75"/>
                                            <path d="M5 19.5C5.9 16 8.7 14 12 14C15.3 14 18.1 16 19 19.5" stroke="currentColor" stroke-width="1.75" stroke-linecap="round"/>
                                        </svg>
                                    </span>
                                    <input
                                        class="lg-input has-icon"
                                        type="text"
                                        id="username"
                                        name="username"
                                        value="<?= e($usernameValue) ?>"
                                        placeholder="Enter your username"
                                        autocomplete="username"
                                        maxlength="80"
                                        required
                                        autofocus
                                    >
                                </div>
                            </div>

                            <div class="lg-field">
                                <label class="lg-label" for="password">
                                    Password <span class="lg-req" aria-hidden="true">*</span>
                                </label>
                                <div class="lg-input-wrap">
                                    <span class="lg-input-icon" aria-hidden="true">
                                        <svg viewBox="0 0 24 24" width="18" height="18" fill="none">
                                            <rect x="5" y="10.5" width="14" height="9.5" rx="2" stroke="currentColor" stroke-width="1.75"/>
                                            <path d="M8.5 10.5V7.5A3.5 3.5 0 0 1 15.5 7.5V10.5" stroke="currentColor" stroke-width="1.75" stroke-linecap="round"/>
                                        </svg>
                                    </span>
                                    <input
                                        class="lg-input has-icon has-toggle"
                                        type="password"
                                        id="password"
                                        name="password"
                                        placeholder="Enter your password"
                                        autocomplete="current-password"
                                        maxlength="128"
                                        required
                                    >
                                    <button
                                        type="button"
                                        class="lg-toggle-btn"
                                        data-password-toggle="password"
                                        aria-pressed="false"
                                        aria-label="Show password"
                                    >
                                        Show
                                    </button>
                                </div>
                            </div>

                            <button type="submit" class="lg-btn lg-btn-primary">
                                <span>Sign In</span>
                                <svg viewBox="0 0 20 20" width="18" height="18" fill="none" aria-hidden="true">
                                    <path d="M4 10H16M11.2 5L16.2 10L11.2 15" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                                </svg>
                            </button>
                        </form>
                    </div>

                    <!-- Tab 2: Staff QR Code & Secret PIN -->
                    <div
                        id="panel-qr-pin-login"
                        role="tabpanel"
                        aria-labelledby="tab-qr-pin-login"
                        data-scan-url="/auth/qr_scan.php"
                        data-initial-tab="<?= e($activeTab) ?>"
                        <?= $activeTab === 'qr' ? '' : ' hidden' ?>
                    >
                        <div id="staff-qr-status" class="lg-qr-status" role="status" aria-live="polite">
                            Scan your Staff QR Code to continue.
                        </div>

                        <div id="staff-qr-scan-container">
                            <div class="lg-method-pills" role="tablist" aria-label="QR input method">
                                <button type="button" class="lg-method-pill is-active" data-qr-mode="camera" aria-selected="true">Camera</button>
                                <button type="button" class="lg-method-pill" data-qr-mode="usb" aria-selected="false">USB Scanner</button>
                                <?php if ($qrImageUploadEnabled): ?>
                                    <button type="button" class="lg-method-pill" data-qr-mode="upload" aria-selected="false">Upload Image</button>
                                <?php endif; ?>
                            </div>

                            <!-- Mode 1: Camera Scanner (Primary) -->
                            <div id="qr-mode-camera">
                                <div class="lg-scanner-box">
                                    <video id="staff-qr-video" class="lg-scanner-video" muted playsinline></video>
                                    <canvas id="staff-qr-canvas" class="lg-scanner-canvas"></canvas>
                                    <span class="lg-corner lg-corner-tl" aria-hidden="true"></span>
                                    <span class="lg-corner lg-corner-tr" aria-hidden="true"></span>
                                    <span class="lg-corner lg-corner-bl" aria-hidden="true"></span>
                                    <span class="lg-corner lg-corner-br" aria-hidden="true"></span>
                                </div>

                                <div class="lg-scanner-controls">
                                    <button type="button" id="staff-qr-start-btn" class="lg-btn lg-btn-primary">Start Camera</button>
                                    <button type="button" id="staff-qr-stop-btn" class="lg-btn lg-btn-secondary" disabled>Stop</button>
                                    <button type="button" id="staff-qr-switch-btn" class="lg-btn lg-btn-secondary" disabled>Switch</button>
                                </div>

                                <div class="lg-field">
                                    <label class="lg-label" for="staff-qr-camera-select">Camera Device</label>
                                    <select id="staff-qr-camera-select" class="lg-input" disabled>
                                        <option value="">Start camera to detect devices</option>
                                    </select>
                                </div>
                            </div>

                            <!-- Mode 2: USB Keyboard-Wedge Scanner -->
                            <div id="qr-mode-usb" hidden>
                                <form id="staff-qr-usb-form" class="lg-mode-box" autocomplete="off">
                                    <?= SessionManager::csrfField() ?>
                                    <div class="lg-mode-icon" aria-hidden="true">
                                        <svg viewBox="0 0 24 24" width="22" height="22" fill="none">
                                            <path d="M4 7V5H7M20 7V5H17M4 17V19H7M20 17V19H17M7 12H17" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/>
                                        </svg>
                                    </div>
                                    <p class="lg-mode-title">Ready to Scan</p>
                                    <p class="lg-mode-desc">Scan your Staff ID using the connected USB QR scanner.</p>
                                    <div class="lg-field" style="margin-bottom: 12px;">
                                        <label class="lg-label" for="staff-qr-usb-input">Scanner Input</label>
                                        <input
                                            type="password"
                                            id="staff-qr-usb-input"
                                            class="lg-input"
                                            placeholder="Focus here and scan"
                                            autocomplete="off"
                                            maxlength="128"
                                        >
                                    </div>
                                    <button type="button" id="staff-qr-usb-submit" class="lg-btn lg-btn-primary" style="min-height: 46px;">Continue with Scanned QR</button>
                                </form>
                            </div>

                            <!-- Mode 3: Upload QR Code Image (dev/test flag gated) -->
                            <?php if ($qrImageUploadEnabled): ?>
                                <div id="qr-mode-upload" hidden>
                                    <div class="lg-mode-box">
                                        <div class="lg-mode-icon" aria-hidden="true">
                                            <svg viewBox="0 0 24 24" width="22" height="22" fill="none">
                                                <path d="M12 16V6M8 10L12 6L16 10M4 16.5V18A2 2 0 0 0 6 20H18A2 2 0 0 0 20 18V16.5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
                                            </svg>
                                        </div>
                                        <p class="lg-mode-title">Upload QR Code Image</p>
                                        <p class="lg-mode-desc">PNG, JPG, JPEG, or WEBP (max 5 MB). Decoded locally in your browser.</p>
                                        <input
                                            type="file"
                                            id="staff-qr-image-input"
                                            accept="image/png,image/jpeg,image/webp,.png,.jpg,.jpeg,.webp"
                                            hidden
                                        >
                                        <button type="button" id="staff-qr-choose-image-btn" class="lg-btn lg-btn-secondary">Choose QR Image</button>
                                        <p id="staff-qr-image-filename" class="lg-file-name" hidden></p>
                                        <div id="staff-qr-image-actions" hidden>
                                            <button type="button" id="staff-qr-remove-image-btn" class="lg-btn lg-btn-danger-outline">Remove Image</button>
                                        </div>
                                    </div>
                                </div>
                            <?php endif; ?>
                        </div>

                        <!-- Regular Secret PIN Login -->
                        <div id="staff-qr-pin-section" hidden>
                            <form id="staff-qr-login-form" class="lg-form" method="post" action="login.php" autocomplete="off" novalidate data-loading-text="Signing in...">
                                <?= SessionManager::csrfField() ?>
                                <input type="hidden" name="login_method" value="staff_qr_pin">
                                <input type="hidden" name="challenge_token" id="staff-qr-challenge-token" value="">

                                <div class="lg-field">
                                    <label class="lg-label" for="staff-secret-pin">
                                        Enter Secret PIN <span class="lg-req" aria-hidden="true">*</span>
                                    </label>
                                    <div class="lg-input-wrap">
                                        <input
                                            class="lg-input lg-pin-input has-toggle"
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
                                        <button type="button" class="lg-toggle-btn" data-password-toggle="staff-secret-pin" aria-pressed="false" aria-label="Show PIN">Show</button>
                                    </div>
                                </div>

                                <button type="submit" class="lg-btn lg-btn-primary">Sign In</button>

                                <div class="lg-form-links">
                                    <button type="button" id="staff-qr-forgot-btn" class="lg-link-btn">Forgot Secret PIN?</button>
                                    <button type="button" id="staff-qr-cancel-btn" class="lg-link-btn">Rescan QR</button>
                                    <button type="button" id="staff-qr-back-login-btn" class="lg-link-btn">Back to Login</button>
                                </div>
                            </form>
                        </div>

                        <!-- First-Time Activation & Forgot PIN Recovery -->
                        <div id="staff-qr-setup-section" hidden>
                            <h2 id="staff-qr-setup-heading" class="lg-subhead">Set Your Secret PIN</h2>
                            <form id="staff-qr-setup-form" class="lg-form" method="post" action="login.php" autocomplete="off" novalidate data-loading-text="Processing...">
                                <?= SessionManager::csrfField() ?>
                                <input type="hidden" name="login_method" id="staff-qr-setup-method" value="staff_qr_setup">
                                <input type="hidden" name="challenge_token" id="staff-qr-setup-challenge-token" value="">

                                <div class="lg-field">
                                    <label class="lg-label" for="staff-setup-password">
                                        Account Password <span class="lg-req" aria-hidden="true">*</span>
                                    </label>
                                    <div class="lg-input-wrap">
                                        <input
                                            class="lg-input has-toggle"
                                            type="password"
                                            id="staff-setup-password"
                                            name="account_password"
                                            autocomplete="current-password"
                                            maxlength="128"
                                            required
                                        >
                                        <button type="button" class="lg-toggle-btn" data-password-toggle="staff-setup-password" aria-pressed="false" aria-label="Show password">Show</button>
                                    </div>
                                </div>

                                <div class="lg-field">
                                    <label class="lg-label" for="staff-setup-new-pin">
                                        New 6-Digit PIN <span class="lg-req" aria-hidden="true">*</span>
                                    </label>
                                    <div class="lg-input-wrap">
                                        <input
                                            class="lg-input lg-pin-input has-toggle"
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
                                        <button type="button" class="lg-toggle-btn" data-password-toggle="staff-setup-new-pin" aria-pressed="false" aria-label="Show PIN">Show</button>
                                    </div>
                                    <span class="lg-help">Avoid repeated digits or sequences like <code>123456</code>.</span>
                                </div>

                                <div class="lg-field">
                                    <label class="lg-label" for="staff-setup-confirm-pin">
                                        Confirm Secret PIN <span class="lg-req" aria-hidden="true">*</span>
                                    </label>
                                    <div class="lg-input-wrap">
                                        <input
                                            class="lg-input lg-pin-input has-toggle"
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
                                        <button type="button" class="lg-toggle-btn" data-password-toggle="staff-setup-confirm-pin" aria-pressed="false" aria-label="Show confirmation PIN">Show</button>
                                    </div>
                                </div>

                                <button type="submit" id="staff-qr-setup-submit" class="lg-btn lg-btn-primary">Set PIN &amp; Login</button>

                                <div class="lg-form-links">
                                    <button type="button" id="staff-qr-setup-cancel-btn" class="lg-link-btn">Rescan QR</button>
                                    <button type="button" id="staff-qr-setup-back-btn" class="lg-link-btn">Back to Login</button>
                                </div>
                            </form>
                        </div>
                    </div>

                    <p class="lg-foot-note">
                        Access scope is determined server-side from your assigned court, section, or physical work table. All sign-in attempts are audited.
                    </p>
                </div>
            </section>
        </div>
    </main>

    <footer class="lg-footer">
        <strong>JUDICIAL TRACK</strong> &middot; Salem District Judiciary &middot; Authorised Personnel Only
    </footer>

    <script src="assets/js/auth.js" defer></script>
    <script src="assets/vendor/qr-decoder/jsQR.js" defer></script>
    <?php if ($qrImageUploadEnabled): ?>
        <script src="assets/js/staff-qr-image-decode.js" defer></script>
    <?php endif; ?>
    <script src="assets/js/staff-qr-login.js?v=2.0" defer></script>
</body>
</html>

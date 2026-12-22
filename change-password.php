<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/auth/SessionManager.php';
require_once __DIR__ . '/includes/validation/Validator.php';
require_once __DIR__ . '/includes/services/AuditService.php';
require_once __DIR__ . '/includes/auth/AuthService.php';
require_once __DIR__ . '/includes/middleware/AccessControl.php';

jt_send_security_headers();
$pdo = jt_db();
$user = AccessControl::requireAuth($pdo, true);

$errorMessage = '';
$returnHref = WorkspaceContext::dashboardUrlForUser($user);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    AccessControl::verifyCsrfOrAbort();

    $currentPassword = (string) ($_POST['current_password'] ?? '');
    $newPassword = (string) ($_POST['new_password'] ?? '');
    $confirmPassword = (string) ($_POST['confirm_password'] ?? '');

    $result = AuthService::changeOwnPassword(
        $pdo,
        (int) $user['user_id'],
        $currentPassword,
        $newPassword,
        $confirmPassword,
        jt_client_ip()
    );

    if ($result['ok']) {
        SessionManager::setFlash('success', $result['message']);
        jt_redirect($returnHref);
    }

    $errorMessage = $result['message'];
}

$flashes = SessionManager::consumeFlashes();
?><!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Change Password — JUDICIAL TRACK</title>
    <link rel="icon" type="image/svg+xml" href="assets/icons/brand-mark.svg">
    <link rel="stylesheet" href="assets/css/portal.css">
</head>
<body class="auth-page">
    <header class="auth-header">
        <div class="auth-header-inner">
            <a class="brand-lockup" href="<?= e($returnHref) ?>">
                <img src="assets/icons/brand-mark.svg" alt="" width="38" height="38">
                <span class="brand-text">
                    <span class="brand-name">JUDICIAL TRACK</span>
                    <span class="brand-subtitle">Salem District Judiciary</span>
                </span>
            </a>

            <form method="post" action="/logout.php">
                <?= SessionManager::csrfField() ?>
                <button type="submit" class="btn btn-secondary btn-sm">Sign Out</button>
            </form>
        </div>
    </header>

    <main class="auth-main">
        <section class="auth-card auth-card-wide" aria-labelledby="change-pwd-heading">
            <div class="auth-eyebrow">ACCOUNT SECURITY</div>
            <h1 class="auth-title" id="change-pwd-heading">Change Password</h1>
            <p class="auth-subtitle">
                Signed in as <strong><?= e($user['full_name']) ?></strong> (<?= e($user['username']) ?>).
                <?php if ($user['must_change_password']): ?>
                    A password update is required before accessing your workspace.
                <?php endif; ?>
            </p>

            <?php foreach ($flashes as $flash): ?>
                <?php $cls = $flash['type'] === 'success' ? 'alert-success' : ($flash['type'] === 'warning' ? 'alert-warning' : 'alert-error'); ?>
                <div class="alert <?= e($cls) ?>" role="alert"><?= e($flash['message']) ?></div>
            <?php endforeach; ?>

            <?php if ($errorMessage !== ''): ?>
                <div class="alert alert-error" role="alert"><?= e($errorMessage) ?></div>
            <?php endif; ?>

            <form class="auth-form" method="post" action="/change-password.php">
                <?= SessionManager::csrfField() ?>

                <div class="form-field">
                    <label class="form-label" for="current_password">
                        Current Password <span class="form-required" aria-hidden="true">*</span>
                    </label>
                    <div class="password-input-wrap">
                        <input class="form-input" type="password" id="current_password" name="current_password" autocomplete="current-password" required>
                        <button type="button" class="password-toggle-btn" data-password-toggle="current_password" aria-pressed="false" aria-label="Show current password">Show</button>
                    </div>
                </div>

                <div class="form-field">
                    <label class="form-label" for="new_password">
                        New Password <span class="form-required" aria-hidden="true">*</span>
                    </label>
                    <div class="password-input-wrap">
                        <input class="form-input" type="password" id="new_password" name="new_password" autocomplete="new-password" minlength="10" maxlength="128" required>
                        <button type="button" class="password-toggle-btn" data-password-toggle="new_password" aria-pressed="false" aria-label="Show new password">Show</button>
                    </div>
                    <span class="form-help">Minimum 10 characters with uppercase, lowercase, digit, and special character.</span>
                </div>

                <div class="form-field">
                    <label class="form-label" for="confirm_password">
                        Confirm New Password <span class="form-required" aria-hidden="true">*</span>
                    </label>
                    <div class="password-input-wrap">
                        <input class="form-input" type="password" id="confirm_password" name="confirm_password" autocomplete="new-password" minlength="10" maxlength="128" required>
                        <button type="button" class="password-toggle-btn" data-password-toggle="confirm_password" aria-pressed="false" aria-label="Show confirm password">Show</button>
                    </div>
                </div>

                <div class="table-actions">
                    <button type="submit" class="btn btn-primary">Update Password</button>
                    <?php if (!$user['must_change_password']): ?>
                        <a class="btn btn-gold" href="/account/qr-pin.php">Staff QR &amp; Secret PIN</a>
                        <a class="btn btn-secondary" href="<?= e($returnHref) ?>">Cancel</a>
                    <?php endif; ?>
                </div>
            </form>
        </section>
    </main>

    <script src="assets/js/auth.js" defer></script>
</body>
</html>

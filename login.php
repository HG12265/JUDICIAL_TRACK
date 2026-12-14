<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/auth/SessionManager.php';
require_once __DIR__ . '/includes/validation/Validator.php';
require_once __DIR__ . '/includes/services/AuditService.php';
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
    jt_redirect($existingUser['is_super_admin'] ? '/admin/dashboard.php' : '/workspace.php');
}

$errorMessage = '';
$usernameValue = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $submittedCsrf = isset($_POST['csrf_token']) && is_string($_POST['csrf_token']) ? $_POST['csrf_token'] : null;
    if (!SessionManager::verifyCsrfToken($submittedCsrf)) {
        http_response_code(403);
        $errorMessage = 'Invalid security token. Please refresh the page and try again.';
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
            jt_redirect($result['is_super_admin'] ? '/admin/dashboard.php' : '/workspace.php');
        }

        $errorMessage = $result['message'];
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

            <form class="auth-form" method="post" action="login.php" novalidate>
                <?= SessionManager::csrfField() ?>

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
</body>
</html>

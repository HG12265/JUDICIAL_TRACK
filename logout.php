<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/auth/SessionManager.php';
require_once __DIR__ . '/includes/services/AuditService.php';
require_once __DIR__ . '/includes/auth/AuthService.php';

jt_send_security_headers();
SessionManager::start();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $token = isset($_POST['csrf_token']) && is_string($_POST['csrf_token']) ? $_POST['csrf_token'] : null;
    if (!SessionManager::verifyCsrfToken($token)) {
        http_response_code(403);
        exit('Invalid security token.');
    }

    $pdo = jt_db();
    AuthService::logout($pdo, jt_client_ip(), jt_user_agent());

    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    SessionManager::setFlash('success', 'You have been securely signed out.');
    jt_redirect('/login.php');
}

// Reject unverified GET logouts; if authenticated, present CSRF-protected sign-out form
if (empty($_SESSION['jt_user_id'])) {
    jt_redirect('/login.php');
}
?><!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Confirm Sign Out — JUDICIAL TRACK</title>
    <link rel="icon" type="image/svg+xml" href="assets/icons/brand-mark.svg">
    <link rel="stylesheet" href="assets/css/portal.css">
</head>
<body class="auth-page">
    <main class="auth-main">
        <section class="auth-card" aria-labelledby="logout-heading">
            <div class="auth-eyebrow">SESSION MANAGEMENT</div>
            <h1 class="auth-title" id="logout-heading">Confirm Sign Out</h1>
            <p class="auth-subtitle">Click below to securely end your current authenticated session.</p>
            <form method="post" action="logout.php" class="auth-form">
                <?= SessionManager::csrfField() ?>
                <button type="submit" class="btn btn-primary auth-submit-btn">Sign Out</button>
                <a class="btn btn-secondary auth-submit-btn" href="login.php">Cancel</a>
            </form>
        </section>
    </main>
</body>
</html>

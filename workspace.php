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
$user = AccessControl::requireAuth($pdo);

if ($user['is_super_admin']) {
    jt_redirect('/admin/dashboard.php');
}

$flashes = SessionManager::consumeFlashes();
?><!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Staff Workspace — JUDICIAL TRACK</title>
    <link rel="icon" type="image/svg+xml" href="assets/icons/brand-mark.svg">
    <link rel="stylesheet" href="assets/css/portal.css">
</head>
<body class="auth-page">
    <header class="auth-header">
        <div class="auth-header-inner">
            <a class="brand-lockup" href="/workspace.php">
                <img src="assets/icons/brand-mark.svg" alt="" width="38" height="38">
                <span class="brand-text">
                    <span class="brand-name">JUDICIAL TRACK</span>
                    <span class="brand-subtitle">Salem District Judiciary</span>
                </span>
            </a>

            <div class="table-actions">
                <a class="btn btn-secondary btn-sm" href="/change-password.php">Change Password</a>
                <form method="post" action="/logout.php">
                    <?= SessionManager::csrfField() ?>
                    <button type="submit" class="btn btn-primary btn-sm">Sign Out</button>
                </form>
            </div>
        </div>
    </header>

    <main class="workspace-main">
        <?php foreach ($flashes as $flash): ?>
            <?php $cls = $flash['type'] === 'success' ? 'alert-success' : ($flash['type'] === 'warning' ? 'alert-warning' : 'alert-error'); ?>
            <div class="alert <?= e($cls) ?>" role="alert"><?= e($flash['message']) ?></div>
        <?php endforeach; ?>

        <div class="page-header">
            <div>
                <h1 class="page-title">Authenticated Staff Workspace</h1>
                <p class="page-subtitle">
                    Welcome, <?= e($user['full_name']) ?> (<?= e($user['designation']) ?> &middot; <?= e($user['employee_code']) ?>)
                </p>
            </div>
            <span class="badge badge-gold">Phase 03 Access Verified</span>
        </div>

        <div class="alert alert-warning" role="status">
            <strong>Workspace Status:</strong> Your credentials and organisational assignments have been verified.
            Operational dashboards and judicial tracking modules for Court Admin, Section Staff, Physical Work Table Staff,
            and Common Filing Staff are scheduled for Phase 04 and have not yet been enabled.
        </div>

        <section class="panel" aria-labelledby="assignments-heading">
            <div class="panel-header">
                <h2 class="panel-title" id="assignments-heading">Your Active Organisational Assignments</h2>
            </div>
            <div class="panel-body">
                <div class="table-responsive">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>Role</th>
                                <th>Scope</th>
                                <th>Court</th>
                                <th>Section</th>
                                <th>Physical Work Table</th>
                                <th>Primary</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($user['assignments'] as $assignment): ?>
                                <tr>
                                    <td><strong><?= e($assignment['role_name']) ?></strong></td>
                                    <td><span class="badge badge-navy"><?= e($assignment['assignment_scope']) ?></span></td>
                                    <td><?= e($assignment['court_name'] ?? 'District-Wide / Common Filing') ?></td>
                                    <td><?= e($assignment['section_name'] ?? '—') ?></td>
                                    <td>
                                        <?php if (!empty($assignment['table_name'])): ?>
                                            <?= e($assignment['table_name']) ?> (<?= e($assignment['table_code']) ?>)
                                        <?php else: ?>
                                            —
                                        <?php endif; ?>
                                    </td>
                                    <td><?= !empty($assignment['is_primary']) ? 'Yes' : 'No' ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </section>
    </main>

    <footer class="auth-footer">
        <div class="auth-footer-inner">
            <span><strong>JUDICIAL TRACK</strong> &mdash; Salem District Judiciary</span>
            <span>Authorised Personnel Only</span>
        </div>
    </footer>
</body>
</html>

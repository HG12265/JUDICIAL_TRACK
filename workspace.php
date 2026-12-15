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

jt_redirect(WorkspaceContext::dashboardUrlForUser($user));

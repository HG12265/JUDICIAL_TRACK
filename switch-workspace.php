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
$authUser = AccessControl::requireAuth($pdo);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    jt_redirect(WorkspaceContext::dashboardUrlForUser($authUser));
}

AccessControl::verifyCsrfOrAbort();

$targetAssignmentId = filter_var($_POST['assignment_id'] ?? null, FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 1],
]);

if ($targetAssignmentId === false) {
    SessionManager::setFlash('error', 'Invalid workspace selection.');
    jt_redirect(WorkspaceContext::dashboardUrlForUser($authUser));
}

$result = WorkspaceContext::switchAssignment($pdo, $authUser, (int) $targetAssignmentId, jt_client_ip());

if (!$result['ok']) {
    http_response_code(403);
    SessionManager::setFlash('error', $result['message']);
    AccessControl::renderForbiddenPage($authUser);
}

SessionManager::setFlash('success', $result['message']);
jt_redirect($result['redirect']);

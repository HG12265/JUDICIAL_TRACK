<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Super Admin Access Assignments Read-Only JSON API (UI Phase 11)
 * Strictly SUPER_ADMIN only, GET-only, zero credential secrets.
 */

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once dirname(__DIR__, 2) . '/includes/auth/SessionManager.php';
require_once dirname(__DIR__, 2) . '/includes/validation/Validator.php';
require_once dirname(__DIR__, 2) . '/includes/services/AuditService.php';
require_once dirname(__DIR__, 2) . '/includes/auth/AuthService.php';
require_once dirname(__DIR__, 2) . '/includes/middleware/AccessControl.php';
require_once dirname(__DIR__, 2) . '/includes/services/StaffQrCredentialService.php';
require_once dirname(__DIR__, 2) . '/includes/services/RolesAdminService.php';
require_once dirname(__DIR__, 2) . '/includes/services/AccessAssignmentAdminService.php';

jt_send_security_headers();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

$pdo = jt_db();
SessionManager::start();
$user = AuthService::resolveAuthenticatedUser($pdo);
if ($user === null) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'message' => 'Authentication required.']);
    exit;
}
if (!empty($user['must_change_password'])) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'message' => 'Password change required before continuing.']);
    exit;
}
if (!$user['is_super_admin']) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'message' => 'Super Administrator access required.']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'message' => 'Read-only endpoint.']);
    exit;
}

$action = strtolower(trim((string) ($_GET['action'] ?? 'details')));

try {
    if ($action === 'history') {
        $page = max(1, (int) ($_GET['page'] ?? 1));
        $pageSize = (int) ($_GET['page_size'] ?? 10);
        $data = AccessAssignmentAdminService::listHistory($pdo, [
            'user_id'   => (int) ($_GET['user_id'] ?? 0),
            'search'    => (string) ($_GET['search'] ?? ''),
            'role_code' => (string) ($_GET['role_code'] ?? ''),
            'court_id'  => (int) ($_GET['court_id'] ?? 0),
            'status'    => (string) ($_GET['status'] ?? ''),
            'date_from' => (string) ($_GET['date_from'] ?? ''),
            'date_to'   => (string) ($_GET['date_to'] ?? ''),
        ], $page, $pageSize);
        echo json_encode(['ok' => true, 'data' => $data], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $userId = (int) ($_GET['user_id'] ?? 0);
    if ($userId < 1) {
        throw new InvalidArgumentException('Valid user_id is required.');
    }
    $details = AccessAssignmentAdminService::getAssignmentDetails($pdo, $userId);
    if ($details === null) {
        http_response_code(404);
        echo json_encode(['ok' => false, 'message' => 'User assignment details not found.']);
        exit;
    }
    echo json_encode(['ok' => true, 'data' => $details], JSON_UNESCAPED_UNICODE);
} catch (InvalidArgumentException $e) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'message' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('[JUDICIAL_TRACK][ADMIN_ASSIGN_API] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'message' => 'Unable to load assignment details right now.']);
}

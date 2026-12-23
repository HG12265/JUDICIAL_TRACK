<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Super Admin Court Details Read-Only JSON API
 * Strictly SUPER_ADMIN only, private no-store caching.
 */

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once dirname(__DIR__, 2) . '/includes/auth/SessionManager.php';
require_once dirname(__DIR__, 2) . '/includes/validation/Validator.php';
require_once dirname(__DIR__, 2) . '/includes/services/AuditService.php';
require_once dirname(__DIR__, 2) . '/includes/auth/AuthService.php';
require_once dirname(__DIR__, 2) . '/includes/middleware/AccessControl.php';
require_once dirname(__DIR__, 2) . '/includes/services/OrganisationService.php';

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

$courtId = (int) ($_GET['court_id'] ?? 0);
if ($courtId < 1 || $courtId > 32767) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'message' => 'Valid court_id is required.']);
    exit;
}

try {
    $data = OrganisationService::getCourtDetailsData($pdo, $courtId);
    if ($data === null) {
        http_response_code(404);
        echo json_encode(['ok' => false, 'message' => 'Court not found.']);
        exit;
    }
    echo json_encode(['ok' => true, 'data' => $data], JSON_UNESCAPED_UNICODE);
} catch (Throwable) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'message' => 'Unable to load court details right now.']);
}

<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Super Admin Staff Management Read-Only JSON API (UI Phase 08)
 * Strictly SUPER_ADMIN only, private no-store caching.
 * Never exposes passwords, PINs, QR tokens, digests, or session identifiers.
 */

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once dirname(__DIR__, 2) . '/includes/auth/SessionManager.php';
require_once dirname(__DIR__, 2) . '/includes/validation/Validator.php';
require_once dirname(__DIR__, 2) . '/includes/services/AuditService.php';
require_once dirname(__DIR__, 2) . '/includes/auth/AuthService.php';
require_once dirname(__DIR__, 2) . '/includes/middleware/AccessControl.php';
require_once dirname(__DIR__, 2) . '/includes/services/StaffAdminService.php';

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

$action = strtolower(trim((string) ($_GET['action'] ?? 'profile')));

try {
    if ($action === 'suggest_code') {
        echo json_encode([
            'ok'   => true,
            'data' => StaffAdminService::suggestEmployeeCode($pdo),
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $staffId = (int) ($_GET['staff_id'] ?? 0);
    if ($staffId < 1) {
        throw new InvalidArgumentException('Valid staff_id is required.');
    }
    $profile = StaffAdminService::getStaffProfileData($pdo, $staffId);
    if ($profile === null) {
        http_response_code(404);
        echo json_encode(['ok' => false, 'message' => 'Staff member not found.']);
        exit;
    }
    echo json_encode(['ok' => true, 'data' => $profile], JSON_UNESCAPED_UNICODE);
} catch (InvalidArgumentException $e) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'message' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('[JUDICIAL_TRACK][ADMIN_STAFF_API] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'message' => 'Unable to load staff profile right now.']);
}

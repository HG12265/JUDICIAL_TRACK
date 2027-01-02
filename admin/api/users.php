<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Super Admin User Account Management Read-Only JSON API (UI Phase 09)
 * Strictly SUPER_ADMIN only, private no-store caching.
 * Never exposes password hashes, PIN hashes, QR digests, raw tokens, or session IDs.
 */

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once dirname(__DIR__, 2) . '/includes/auth/SessionManager.php';
require_once dirname(__DIR__, 2) . '/includes/validation/Validator.php';
require_once dirname(__DIR__, 2) . '/includes/services/AuditService.php';
require_once dirname(__DIR__, 2) . '/includes/auth/AuthService.php';
require_once dirname(__DIR__, 2) . '/includes/middleware/AccessControl.php';
require_once dirname(__DIR__, 2) . '/includes/services/StaffQrCredentialService.php';
require_once dirname(__DIR__, 2) . '/includes/services/UserAccountAdminService.php';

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

$action = strtolower(trim((string) ($_GET['action'] ?? 'details')));

try {
    if ($action === 'suggest_username') {
        $staffId = (int) ($_GET['staff_id'] ?? 0);
        if ($staffId < 1) {
            throw new InvalidArgumentException('Valid staff_id is required.');
        }
        echo json_encode([
            'ok'   => true,
            'data' => UserAccountAdminService::suggestUsername($pdo, $staffId),
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'login_history') {
        $userId = (int) ($_GET['user_id'] ?? 0);
        if ($userId < 1) {
            throw new InvalidArgumentException('Valid user_id is required.');
        }
        $page = max(1, (int) ($_GET['page'] ?? 1));
        $data = UserAccountAdminService::listLoginHistory($pdo, $userId, [
            'auth_method' => (string) ($_GET['auth_method'] ?? ''),
            'outcome'     => (string) ($_GET['outcome'] ?? ''),
            'date_from'   => (string) ($_GET['date_from'] ?? ''),
            'date_to'     => (string) ($_GET['date_to'] ?? ''),
        ], $page, 10);
        echo json_encode(['ok' => true, 'data' => $data], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $userId = (int) ($_GET['user_id'] ?? 0);
    if ($userId < 1) {
        throw new InvalidArgumentException('Valid user_id is required.');
    }
    $details = UserAccountAdminService::getAccountDetailsData($pdo, (int) $user['user_id'], $userId);
    if ($details === null) {
        http_response_code(404);
        echo json_encode(['ok' => false, 'message' => 'User account not found.']);
        exit;
    }
    echo json_encode(['ok' => true, 'data' => $details], JSON_UNESCAPED_UNICODE);
} catch (InvalidArgumentException $e) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'message' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('[JUDICIAL_TRACK][ADMIN_USERS_API] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'message' => 'Unable to load user account data right now.']);
}

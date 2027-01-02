<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Super Admin Incoming Files Read-Only JSON API (UI Phase 12)
 * Strictly SUPER_ADMIN only, GET-only, zero credential secrets.
 */

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once dirname(__DIR__, 2) . '/includes/auth/SessionManager.php';
require_once dirname(__DIR__, 2) . '/includes/validation/Validator.php';
require_once dirname(__DIR__, 2) . '/includes/services/AuditService.php';
require_once dirname(__DIR__, 2) . '/includes/auth/AuthService.php';
require_once dirname(__DIR__, 2) . '/includes/middleware/AccessControl.php';
require_once dirname(__DIR__, 2) . '/includes/services/IncomingMonitoringService.php';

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
    echo json_encode(['ok' => false, 'message' => 'Read-only monitoring endpoint.']);
    exit;
}

$action = strtolower(trim((string) ($_GET['action'] ?? 'list')));

try {
    if ($action === 'snapshot') {
        echo json_encode([
            'ok'   => true,
            'data' => [
                'stats'      => IncomingMonitoringService::getStats($pdo),
                'breakdown'  => IncomingMonitoringService::getCourtSectionBreakdown($pdo),
                'updated_at' => IncomingMonitoringService::nowIstLabel(),
            ],
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'details') {
        $mid = (int) ($_GET['movement_id'] ?? 0);
        if ($mid < 1) {
            throw new InvalidArgumentException('Valid movement_id is required.');
        }
        $det = IncomingMonitoringService::getMovementDetails($pdo, $mid);
        if ($det === null) {
            http_response_code(404);
            echo json_encode(['ok' => false, 'message' => 'Movement record not found.']);
            exit;
        }
        echo json_encode(['ok' => true, 'data' => $det], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $page = max(1, (int) ($_GET['page'] ?? 1));
    $pageSize = (int) ($_GET['page_size'] ?? 10);
    $data = IncomingMonitoringService::listIncoming($pdo, [
        'item_type'       => (string) ($_GET['item_type'] ?? ''),
        'search'          => (string) ($_GET['search'] ?? ''),
        'src_court_id'    => (int) ($_GET['src_court_id'] ?? 0),
        'src_section_id'  => (int) ($_GET['src_section_id'] ?? 0),
        'dest_court_id'   => (string) ($_GET['dest_court_id'] ?? ''),
        'dest_section_id' => (int) ($_GET['dest_section_id'] ?? 0),
        'dest_table_id'   => (int) ($_GET['dest_table_id'] ?? 0),
        'date_from'       => (string) ($_GET['date_from'] ?? ''),
        'date_to'         => (string) ($_GET['date_to'] ?? ''),
        'duration'        => (string) ($_GET['duration'] ?? ''),
        'sort'            => (string) ($_GET['sort'] ?? 'oldest'),
    ], $page, $pageSize, false);
    echo json_encode([
        'ok'   => true,
        'data' => array_merge($data, ['updated_at' => IncomingMonitoringService::nowIstLabel()]),
    ], JSON_UNESCAPED_UNICODE);
} catch (InvalidArgumentException $e) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'message' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('[JUDICIAL_TRACK][ADMIN_INCOMING_API] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'message' => 'Unable to load incoming files right now.']);
}

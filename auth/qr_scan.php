<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Staff QR Code Scan Challenge Initiation Endpoint
 * Accepts POST JSON/form with CSRF token and scanned opaque JT-STAFF-... token.
 * Always returns neutral generic status with no-store headers to prevent
 * account enumeration or browser caching.
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/includes/auth/SessionManager.php';
require_once dirname(__DIR__) . '/includes/services/AuditService.php';
require_once dirname(__DIR__) . '/includes/services/StaffQrCredentialService.php';
require_once dirname(__DIR__) . '/includes/services/StaffQrAuthService.php';

jt_send_security_headers();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

SessionManager::start();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'message' => 'Method not allowed.']);
    exit;
}

$submittedCsrf = isset($_POST['csrf_token']) && is_string($_POST['csrf_token']) ? $_POST['csrf_token'] : null;
if ($submittedCsrf === null && isset($_SERVER['HTTP_X_CSRF_TOKEN'])) {
    $submittedCsrf = (string) $_SERVER['HTTP_X_CSRF_TOKEN'];
}

if (!SessionManager::verifyCsrfToken($submittedCsrf)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'message' => 'Invalid security token. Please refresh the page and try again.']);
    exit;
}

$rawToken = isset($_POST['qr_token']) && is_string($_POST['qr_token']) ? $_POST['qr_token'] : '';
if ($rawToken === '') {
    $rawBody = file_get_contents('php://input');
    if (is_string($rawBody) && $rawBody !== '') {
        $decoded = json_decode($rawBody, true);
        if (is_array($decoded) && isset($decoded['qr_token']) && is_string($decoded['qr_token'])) {
            $rawToken = $decoded['qr_token'];
        }
    }
}

$pdo = jt_db();
$result = StaffQrAuthService::initiateQrChallenge(
    $pdo,
    $rawToken,
    jt_client_ip()
);

http_response_code($result['ok'] ? 200 : 400);
echo json_encode($result, JSON_UNESCAPED_UNICODE);

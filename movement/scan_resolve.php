<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Authenticated JSON QR Token Resolution Endpoint
 * Rejects unauthenticated, cross-scope, CSRF-invalid, or raw-ID bypass attempts safely.
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/includes/auth/SessionManager.php';
require_once dirname(__DIR__) . '/includes/validation/Validator.php';
require_once dirname(__DIR__) . '/includes/services/AuditService.php';
require_once dirname(__DIR__) . '/includes/auth/AuthService.php';
require_once dirname(__DIR__) . '/includes/middleware/AccessControl.php';
require_once dirname(__DIR__) . '/includes/services/QrScannerService.php';

jt_send_security_headers();
header('Content-Type: application/json; charset=UTF-8');

SessionManager::start();
$pdo = jt_db();
$authUser = AuthService::resolveAuthenticatedUser($pdo);
if ($authUser === null || !empty($authUser['must_change_password'])) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'Authenticated active staff session required.']);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method Not Allowed.']);
    exit;
}

$csrf = $_POST['csrf_token'] ?? null;
if (!SessionManager::verifyCsrfToken(is_string($csrf) ? $csrf : null)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Invalid or expired security token.']);
    exit;
}

$rawToken = (string) ($_POST['qr_token'] ?? '');
$mode = (string) ($_POST['mode'] ?? 'lookup');

try {
    $payload = QrScannerService::resolveScannedQr($pdo, $authUser, $rawToken, $mode, jt_client_ip());
    echo json_encode(['ok' => true, 'payload' => $payload], JSON_UNESCAPED_UNICODE);
} catch (InvalidArgumentException $e) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
} catch (RuntimeException $e) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Unable to resolve QR identity at this time.'], JSON_UNESCAPED_UNICODE);
}

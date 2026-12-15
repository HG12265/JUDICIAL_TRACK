<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Authenticated QR Image Rendering Endpoint
 * Streams crisp local SVG or PNG QR images solely for authorised Common Filing items.
 */

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once dirname(__DIR__, 2) . '/includes/auth/SessionManager.php';
require_once dirname(__DIR__, 2) . '/includes/validation/Validator.php';
require_once dirname(__DIR__, 2) . '/includes/services/AuditService.php';
require_once dirname(__DIR__, 2) . '/includes/auth/AuthService.php';
require_once dirname(__DIR__, 2) . '/includes/middleware/AccessControl.php';
require_once dirname(__DIR__, 2) . '/includes/services/CaseRegistrationService.php';
require_once dirname(__DIR__, 2) . '/includes/services/QrCodeService.php';

jt_send_security_headers(true);
$pdo = jt_db();
$authUser = AccessControl::requireActiveWorkspace($pdo, 'COMMON_FILING_STAFF', 'COMMON_FILING');
AccessControl::requirePermission($pdo, $authUser, 'QR_ISSUE_AND_PRINT');

$active = $authUser['active_assignment'];
$cfSectionId = (int) $active['section_id'];

$typeParam = strtolower(Validator::cleanString($_GET['type'] ?? '', 20));
$entityKind = match ($typeParam) {
    'bundle'   => 'CASE_BUNDLE',
    'document' => 'DOCUMENT',
    default    => '',
};
$entityId = Validator::validateOptionalPositiveInt($_GET['id'] ?? null, 'Entity ID') ?? 0;
$format = strtolower(Validator::cleanString($_GET['format'] ?? 'svg', 10));
if (!in_array($format, ['svg', 'png'], true)) {
    $format = 'svg';
}

if ($entityKind === '' || $entityId <= 0) {
    http_response_code(400);
    exit('Invalid QR entity parameters.');
}

$record = QrCodeService::getAuthorizedEntityQr($pdo, $cfSectionId, $entityKind, $entityId);
if ($record === null) {
    AuditService::log(
        $pdo,
        (int) $authUser['user_id'],
        'AUTHORIZATION',
        'QR_ACCESS_DENIED',
        'qr_codes',
        $entityKind . '#' . $entityId,
        null,
        ['scope' => WorkspaceContext::formatAuditScope($active), 'result' => 'DENIED_403'],
        jt_client_ip()
    );
    http_response_code(403);
    exit('403 Forbidden: Access to requested QR identity is denied.');
}

if (empty($record['qr_token'])) {
    http_response_code(404);
    exit('QR identity has not been generated for this item yet.');
}

if ($format === 'png') {
    header('Content-Type: image/png');
    header('Content-Disposition: inline; filename="qr-' . $typeParam . '-' . $entityId . '.png"');
    echo QrCodeService::renderQrPng((string) $record['qr_token']);
    exit;
}

header('Content-Type: image/svg+xml; charset=UTF-8');
header('Content-Disposition: inline; filename="qr-' . $typeParam . '-' . $entityId . '.svg"');
echo QrCodeService::renderQrSvg((string) $record['qr_token'], false);

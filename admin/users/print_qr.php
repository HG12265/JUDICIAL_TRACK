<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Protected One-Time Staff QR ID Card Print View
 *
 * Security invariants:
 * - Super Admin only.
 * - Reads newly issued raw token strictly from short-lived server-side session
 *   ($_SESSION['jt_staff_qr_print']), never from query string or database.
 * - Sends Cache-Control: no-store to prevent browser caching.
 * - Displays ONLY brand, QR code, staff name, employee code, and handling note.
 *   Never displays usernames, passwords, or PINs.
 */

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once dirname(__DIR__, 2) . '/includes/auth/SessionManager.php';
require_once dirname(__DIR__, 2) . '/includes/validation/Validator.php';
require_once dirname(__DIR__, 2) . '/includes/services/AuditService.php';
require_once dirname(__DIR__, 2) . '/includes/auth/AuthService.php';
require_once dirname(__DIR__, 2) . '/includes/middleware/AccessControl.php';
require_once dirname(__DIR__, 2) . '/includes/services/QrCodeService.php';
require_once dirname(__DIR__, 2) . '/includes/services/StaffQrCredentialService.php';

jt_send_security_headers();
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');

$pdo = jt_db();
$authUser = AccessControl::requireSuperAdmin($pdo);

$targetUserId = isset($_GET['user_id']) ? (int) $_GET['user_id'] : 0;
$payload = StaffQrCredentialService::getValidPrintSession((int) $authUser['user_id'], $targetUserId);

if ($payload === null) {
    SessionManager::setFlash(
        'warning',
        'No newly issued Staff QR card is available for printing (print sessions expire after 5 minutes). Reissue a new QR card if needed.'
    );
    jt_redirect('/admin/users/index.php' . ($targetUserId > 0 ? '?view=' . $targetUserId : ''));
}

$qrSvg = '';
try {
    $qrSvg = QrCodeService::renderQrSvg((string) $payload['raw_token'], true);
} catch (Throwable $e) {
    // Log only safe metadata — never log raw QR tokens or stack traces containing arguments.
    error_log(sprintf(
        'JUDICIAL_TRACK: Staff QR SVG render failed for credential_id=%s (%s)',
        (string) ($payload['credential_id'] ?? 'unknown'),
        $e::class
    ));
    SessionManager::setFlash(
        'error',
        'Unable to render the Staff QR card right now. Your active 5-minute print session has been preserved — please try again.'
    );
    jt_redirect('/admin/users/index.php' . ($targetUserId > 0 ? '?view=' . $targetUserId : ''));
}

AuditService::log(
    $pdo,
    (int) $authUser['user_id'],
    'STAFF_QR_AUTH',
    'STAFF_QR_PRINTED',
    'staff_qr_credentials',
    (string) $payload['credential_id'],
    null,
    ['target_user_id' => $targetUserId, 'result' => 'PRINTED'],
    jt_client_ip()
);
?><!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Staff QR ID Card — JUDICIAL TRACK</title>
    <link rel="icon" type="image/svg+xml" href="/assets/icons/brand-mark.svg">
    <link rel="stylesheet" href="/assets/css/portal.css">
</head>
<body class="qr-print-sheet">
    <div class="qr-id-card">
        <div class="qr-id-card-header">
            <div class="qr-id-card-brand">JUDICIAL TRACK</div>
            <div class="qr-id-card-sub">Salem District Judiciary &middot; Staff Login Card</div>
        </div>
        <div class="qr-id-card-svg">
            <?= $qrSvg ?>
        </div>
        <div class="qr-id-card-name"><?= e($payload['full_name']) ?></div>
        <div class="qr-id-card-code"><?= e($payload['employee_code']) ?></div>
        <div class="qr-id-card-note">
            Official personal login credential. Must be used with your 6-digit Secret PIN.
            Do not share or copy. Report loss immediately to the Super Admin.
        </div>
    </div>

    <div class="qr-print-actions" style="margin-top: 20px; display: flex; gap: 10px;">
        <button type="button" class="btn btn-primary" id="btn-print-qr-card">Print QR Card</button>
        <a class="btn btn-secondary" href="/admin/users/index.php?view=<?= e($targetUserId) ?>">Back to User Details</a>
    </div>

    <script src="/assets/js/staff-qr-print.js" defer></script>
</body>
</html>

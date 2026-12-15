<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Authorised Printable QR Label Sheet Endpoint
 * Records PRINT_REQUESTED / REPRINT_REQUESTED via POST+CSRF without inferring physical placement.
 */

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once dirname(__DIR__, 2) . '/includes/auth/SessionManager.php';
require_once dirname(__DIR__, 2) . '/includes/validation/Validator.php';
require_once dirname(__DIR__, 2) . '/includes/services/AuditService.php';
require_once dirname(__DIR__, 2) . '/includes/auth/AuthService.php';
require_once dirname(__DIR__, 2) . '/includes/middleware/AccessControl.php';
require_once dirname(__DIR__, 2) . '/includes/services/CaseRegistrationService.php';
require_once dirname(__DIR__, 2) . '/includes/services/QrCodeService.php';
require_once dirname(__DIR__, 2) . '/includes/services/QrLabelService.php';

jt_send_security_headers(true);
$pdo = jt_db();
$authUser = AccessControl::requireActiveWorkspace($pdo, 'COMMON_FILING_STAFF', 'COMMON_FILING');
AccessControl::requirePermission($pdo, $authUser, 'QR_ISSUE_AND_PRINT');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    exit('Method Not Allowed: Initiate QR printing from Case Details or QR Preview.');
}

AccessControl::verifyCsrfOrAbort();

$active = $authUser['active_assignment'];
$cfSectionId = (int) $active['section_id'];

$caseId = Validator::validateOptionalPositiveInt($_POST['case_id'] ?? null, 'Case ID') ?? 0;
$mode = strtolower(Validator::cleanString($_POST['mode'] ?? '', 30));
$isReprint = (($_POST['is_reprint'] ?? '0') === '1');
$prepareMissing = (($_POST['prepare_missing'] ?? '0') === '1');
$reprintReason = (string) ($_POST['reprint_reason'] ?? '');
$preset = QrLabelService::resolvePreset($_POST['preset'] ?? 'a4_sheet');

$summary = $caseId > 0 ? QrCodeService::getCaseQrSummary($pdo, $cfSectionId, $caseId) : null;
if ($summary === null) {
    AuditService::log(
        $pdo,
        (int) $authUser['user_id'],
        'AUTHORIZATION',
        'QR_PRINT_DENIED',
        'cases',
        (string) $caseId,
        null,
        ['scope' => WorkspaceContext::formatAuditScope($active), 'result' => 'DENIED_403'],
        jt_client_ip()
    );
    AccessControl::renderForbiddenPage($authUser);
}

$targets = ['include_bundle' => false, 'document_ids' => []];
if ($mode === 'bundle') {
    $targets['include_bundle'] = true;
} elseif ($mode === 'document') {
    $did = Validator::validateOptionalPositiveInt($_POST['document_id'] ?? null, 'Document ID') ?? 0;
    if ($did > 0) {
        $targets['document_ids'] = [$did];
    }
} elseif ($mode === 'selected') {
    $rawIds = $_POST['document_ids'] ?? [];
    if (is_array($rawIds)) {
        $targets['document_ids'] = array_map('intval', $rawIds);
    }
} elseif ($mode === 'all_documents') {
    $targets['document_ids'] = array_map(
        static fn (array $d): int => (int) $d['document_id'],
        $summary['document_qrs']
    );
} elseif ($mode === 'all_case') {
    $targets['include_bundle'] = true;
    $targets['document_ids'] = array_map(
        static fn (array $d): int => (int) $d['document_id'],
        $summary['document_qrs']
    );
} else {
    http_response_code(400);
    exit('Unsupported QR print mode.');
}

try {
    if ($mode === 'all_case' && $prepareMissing) {
        $labels = QrCodeService::prepareMissingAndPrintAllForCase(
            $pdo,
            $authUser,
            $caseId,
            $isReprint,
            $reprintReason,
            jt_client_ip()
        );
    } else {
        $labels = QrCodeService::recordPrintAndBuildLabels(
            $pdo,
            $authUser,
            $caseId,
            $targets,
            $isReprint,
            $reprintReason,
            jt_client_ip()
        );
    }
} catch (Throwable $e) {
    $msg = $e instanceof InvalidArgumentException || $e instanceof RuntimeException
        ? $e->getMessage()
        : 'Unable to prepare QR print labels.';
    SessionManager::setFlash('error', $msg);
    jt_redirect('/filing/cases/view.php?id=' . $caseId);
}
?><!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Print QR Labels — JUDICIAL TRACK</title>
    <link rel="icon" type="image/svg+xml" href="/assets/icons/brand-mark.svg">
    <link rel="stylesheet" href="/assets/css/qr-print.css">
</head>
<body class="qr-print-page">
    <header class="print-toolbar no-print">
        <div>
            <h1 class="print-toolbar-title">
                JUDICIAL TRACK &mdash; <?= e($isReprint ? 'Reprint' : 'Print') ?> QR Labels (<?= e(count($labels)) ?>)
            </h1>
            <p class="print-toolbar-sub">
                Bundle Ref: <span class="mono"><?= e($summary['bundle_qr']['bundle_reference_number']) ?></span> &middot;
                Preset: <?= e($preset['label']) ?> &middot;
                Printed By: <?= e($authUser['full_name']) ?>
            </p>
        </div>
        <div class="print-toolbar-actions">
            <button type="button" class="print-btn print-btn-gold" id="trigger-window-print">Print / Save as PDF</button>
            <a class="print-btn print-btn-outline" href="/filing/cases/view.php?id=<?= e($caseId) ?>">&larr; Back to Case Details</a>
        </div>
    </header>

    <div class="print-notice-bar no-print">
        <strong>Print &amp; Physical Verification Notice:</strong> Browser printing records a <em>Print Requested</em> event only. Physical label dimensions shown here are development defaults awaiting court printer confirmation. After affixing labels to the physical bundle and documents, return to Case Details or QR Preview to confirm placement explicitly.
    </div>

    <main class="qr-print-sheet qr-sheet-<?= e($preset['key']) ?>" aria-label="Printable QR Labels">
        <?php foreach ($labels as $lbl): ?>
            <?= QrLabelService::renderLabelCardHtml($lbl) ?>
        <?php endforeach; ?>
    </main>

    <script src="/assets/js/qr-management.js" defer></script>
</body>
</html>

<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once dirname(__DIR__, 2) . '/includes/auth/SessionManager.php';
require_once dirname(__DIR__, 2) . '/includes/validation/Validator.php';
require_once dirname(__DIR__, 2) . '/includes/services/AuditService.php';
require_once dirname(__DIR__, 2) . '/includes/auth/AuthService.php';
require_once dirname(__DIR__, 2) . '/includes/middleware/AccessControl.php';
require_once dirname(__DIR__, 2) . '/includes/services/DocumentIndexService.php';
require_once dirname(__DIR__, 2) . '/includes/services/CaseRegistrationService.php';
require_once dirname(__DIR__, 2) . '/includes/services/QrCodeService.php';
require_once dirname(__DIR__, 2) . '/includes/services/QrLabelService.php';
require_once dirname(__DIR__, 2) . '/includes/services/CustodyService.php';
require_once dirname(__DIR__, 2) . '/includes/services/QrScannerService.php';
require_once dirname(__DIR__, 2) . '/includes/workspace/WorkspaceNav.php';
require_once dirname(__DIR__, 2) . '/includes/layout/WorkspaceLayout.php';

jt_send_security_headers();
$pdo = jt_db();
$authUser = AccessControl::requireActiveWorkspace($pdo, 'COMMON_FILING_STAFF', 'COMMON_FILING');

$active = $authUser['active_assignment'];
$cfSectionId = (int) $active['section_id'];
$caseId = Validator::validateOptionalPositiveInt($_GET['id'] ?? null, 'Case ID') ?? 0;

$details = $caseId > 0 ? CaseRegistrationService::getRegisteredCaseDetails($pdo, $cfSectionId, $caseId) : null;
if ($details === null) {
    AuditService::log(
        $pdo,
        (int) $authUser['user_id'],
        'AUTHORIZATION',
        'UNAUTHORISED_CASE_VIEW_DENIED',
        'cases',
        (string) $caseId,
        null,
        ['scope' => WorkspaceContext::formatAuditScope($active), 'result' => 'DENIED_403'],
        jt_client_ip()
    );
    AccessControl::renderForbiddenPage($authUser);
}

$case = $details['case'];
$bundle = $details['bundle'];
$documents = $details['documents'];
$indexVersions = $details['index_versions'];
$custodyHistory = $details['custody_history'];
$auditTrail = $details['audit_trail'];

$canQr = AccessControl::hasPermission($authUser, 'QR_ISSUE_AND_PRINT');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    AccessControl::verifyCsrfOrAbort();
    AccessControl::requirePermission($pdo, $authUser, 'QR_ISSUE_AND_PRINT');
    $action = (string) ($_POST['action'] ?? '');

    try {
        if ($action === 'generate_bundle_qr') {
            $res = QrCodeService::generateBundleQr($pdo, $authUser, $caseId, jt_client_ip());
            SessionManager::setFlash(
                'success',
                empty($res['already_existed'])
                    ? 'Unique Bundle QR identity generated cleanly.'
                    : 'Existing Bundle QR identity retained.'
            );
        } elseif ($action === 'generate_document_qr') {
            $docId = Validator::validateOptionalPositiveInt($_POST['document_id'] ?? null, 'Document ID') ?? 0;
            if ($docId <= 0) {
                throw new InvalidArgumentException('Valid Document ID is required.');
            }
            $res = QrCodeService::generateDocumentQr($pdo, $authUser, $caseId, $docId, jt_client_ip());
            SessionManager::setFlash(
                'success',
                empty($res['already_existed'])
                    ? 'Unique Document QR identity generated cleanly.'
                    : 'Existing Document QR identity retained.'
            );
        } elseif ($action === 'generate_all_qr') {
            $res = QrCodeService::generateAllPendingForCase($pdo, $authUser, $caseId, jt_client_ip());
            $msg = sprintf(
                'Batch QR summary — Bundle: %s | Total docs: %d | Newly generated: %d | Previously existing: %d | Pending: %d.',
                $res['bundle_status'],
                $res['total_documents'],
                $res['newly_generated_docs'],
                $res['existing_docs'],
                $res['pending_docs']
            );
            SessionManager::setFlash('success', $msg);
        } elseif ($action === 'confirm_bundle_affixed') {
            $notes = Validator::cleanString((string) ($_POST['affix_notes'] ?? ''), 255);
            QrCodeService::confirmLabelAffixed($pdo, $authUser, $caseId, 'CASE_BUNDLE', (int) $bundle['bundle_id'], $notes, jt_client_ip());
            SessionManager::setFlash('success', 'Bundle QR physical label affixation confirmed.');
        } elseif ($action === 'confirm_document_affixed') {
            $docId = Validator::validateOptionalPositiveInt($_POST['document_id'] ?? null, 'Document ID') ?? 0;
            if ($docId <= 0) {
                throw new InvalidArgumentException('Valid Document ID is required.');
            }
            $notes = Validator::cleanString((string) ($_POST['affix_notes'] ?? ''), 255);
            QrCodeService::confirmLabelAffixed($pdo, $authUser, $caseId, 'DOCUMENT', $docId, $notes, jt_client_ip());
            SessionManager::setFlash('success', 'Document QR physical label affixation confirmed.');
        } elseif ($action === 'confirm_all_affixed') {
            $notes = Validator::cleanString((string) ($_POST['affix_notes'] ?? ''), 255);
            $updatedCount = QrCodeService::confirmAllLabelsAffixedForCase($pdo, $authUser, $caseId, $notes, jt_client_ip());
            SessionManager::setFlash('success', $updatedCount . ' physical QR label(s) confirmed affixed.');
        } else {
            throw new InvalidArgumentException('Unsupported QR management action.');
        }
    } catch (Throwable $e) {
        $msg = $e instanceof InvalidArgumentException || $e instanceof RuntimeException
            ? $e->getMessage()
            : 'Unable to complete the requested QR operation.';
        SessionManager::setFlash('error', $msg);
    }

    jt_redirect('/filing/cases/view.php?id=' . $caseId);
}

$qrSummary = QrCodeService::getCaseQrSummary($pdo, $cfSectionId, $caseId) ?? [
    'bundle_qr'           => [],
    'document_qrs'        => [],
    'bundle_has_qr'       => false,
    'bundle_affixed'      => false,
    'total_documents'     => count($documents),
    'generated_doc_count' => 0,
    'pending_doc_count'   => count($documents),
    'affixed_doc_count'   => 0,
    'is_qr_complete'      => false,
    'is_fully_affixed'    => false,
];
$bundleQr = is_array($qrSummary['bundle_qr'] ?? null) ? $qrSummary['bundle_qr'] : [];
$docQrMap = [];
foreach ($qrSummary['document_qrs'] as $dq) {
    $docQrMap[(int) $dq['document_id']] = $dq;
}
$bundleAffixed = !empty($qrSummary['bundle_affixed']);
$bundlePrintCount = (int) ($bundleQr['print_count'] ?? 0);
$mvTimeline = CustodyService::getCaseMovementTimeline($pdo, $caseId);

WorkspaceLayout::begin('Case Details: ' . $case['temporary_case_number'], 'cases', $authUser, WorkspaceNav::filingNav($authUser), [
    ['label' => 'Registered Cases', 'href' => '/filing/cases/index.php'],
    ['label' => $case['temporary_case_number'], 'href' => null],
]);
?>
<div class="page-header">
    <div>
        <h1 class="page-title"><?= e($case['temporary_case_number']) ?></h1>
        <p class="page-subtitle"><?= e($case['case_title']) ?></p>
    </div>
    <div class="table-actions">
        <?php if ($details['can_correct']): ?>
            <a class="btn btn-secondary btn-sm" href="/filing/cases/edit.php?id=<?= e($case['case_id']) ?>">Correct Registration</a>
        <?php endif; ?>
        <?php if ($canQr): ?>
            <form method="post" action="/filing/qr/print.php" class="inline-form">
                <?= SessionManager::csrfField() ?>
                <input type="hidden" name="case_id" value="<?= e($case['case_id']) ?>">
                <input type="hidden" name="mode" value="all_case">
                <?php if (!$qrSummary['is_qr_complete']): ?>
                    <input type="hidden" name="prepare_missing" value="1">
                <?php endif; ?>
                <button type="submit" class="btn btn-gold btn-sm">QR Print</button>
            </form>
        <?php endif; ?>
        <a class="btn btn-secondary btn-sm" href="/filing/cases/index.php">&larr; Back to Registered Cases</a>
    </div>
</div>

<div class="two-col-panels">
    <section class="panel" aria-labelledby="case-info-title">
        <div class="panel-header">
            <h2 class="panel-title" id="case-info-title">Case Information</h2>
            <span class="badge badge-navy"><?= e($case['status_name']) ?></span>
        </div>
        <div class="panel-body">
            <div class="meta-list">
                <div class="meta-item">
                    <div class="meta-label">Temporary Case Number</div>
                    <div class="meta-value mono"><?= e($case['temporary_case_number']) ?></div>
                </div>
                <div class="meta-item">
                    <div class="meta-label">Permanent Case Number Status</div>
                    <div class="meta-value"><?= e($case['permanent_case_number'] ?? 'Not Assigned (Pending Scrutiny)') ?></div>
                </div>
                <div class="meta-item">
                    <div class="meta-label">Case Type</div>
                    <div class="meta-value"><?= e(CaseRegistrationService::SUPPORTED_CASE_TYPES[$case['case_type']] ?? $case['case_type']) ?></div>
                </div>
                <div class="meta-item">
                    <div class="meta-label">Filing Date</div>
                    <div class="meta-value mono"><?= e($case['filing_date']) ?></div>
                </div>
                <div class="meta-item">
                    <div class="meta-label">Registered By &amp; Time</div>
                    <div class="meta-value">
                        <?= e($case['filing_staff_name']) ?> (<span class="mono"><?= e($case['created_by_username']) ?></span>)
                        <div class="form-help mono"><?= e(CaseRegistrationService::formatKolkata((string) $case['created_at'])) ?></div>
                    </div>
                </div>
            </div>
            <?php if (!empty($case['party_summary'])): ?>
                <p style="margin-top: 14px;"><strong>Party Summary:</strong> <?= e($case['party_summary']) ?></p>
            <?php endif; ?>
            <?php if (!empty($case['registration_remarks'])): ?>
                <p style="margin-top: 8px;"><strong>Registration Remarks:</strong> <?= e($case['registration_remarks']) ?></p>
            <?php endif; ?>
        </div>
    </section>

    <section class="panel" aria-labelledby="dest-custody-title">
        <div class="panel-header">
            <h2 class="panel-title" id="dest-custody-title">Intended Destination vs. Physical Custody</h2>
            <span class="badge badge-gold"><?= e($bundle['current_movement_status']) ?></span>
        </div>
        <div class="panel-body">
            <div class="meta-list">
                <div class="meta-item">
                    <div class="meta-label">Intended Destination Court</div>
                    <div class="meta-value"><?= e($case['destination_court_name']) ?> (<span class="mono"><?= e($case['destination_court_code']) ?></span>)</div>
                </div>
                <div class="meta-item">
                    <div class="meta-label">Intended Sealing Section</div>
                    <div class="meta-value">
                        <?= e($case['destination_sealing_name'] ?? 'Not Specified') ?>
                        <?php if (!empty($case['destination_sealing_code'])): ?>
                            (<span class="mono"><?= e($case['destination_sealing_code']) ?></span>)
                        <?php endif; ?>
                    </div>
                </div>
                <div class="meta-item">
                    <div class="meta-label">Current Physical Custody</div>
                    <div class="meta-value">
                        <?= e($bundle['custody_section_name'] ?? 'Common Filing Section') ?>
                        <?php if (!empty($bundle['custody_table_name'])): ?>
                            &middot; <?= e($bundle['custody_table_name']) ?>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="meta-item">
                    <div class="meta-label">Current Custodian &amp; Verified Time</div>
                    <div class="meta-value">
                        <?= e($bundle['custodian_full_name'] ?? '—') ?>
                        <div class="form-help mono"><?= e(CaseRegistrationService::formatKolkata((string) $bundle['last_verified_at'])) ?></div>
                    </div>
                </div>
            </div>
            <p class="form-help" style="margin-top: 14px;">
                Operational Dispatch / Receipt Events Recorded: <strong><?= e($details['movement_count']) ?></strong>. Physical custody remains with Common Filing until authorised dispatch and destination receipt scan.
            </p>
        </div>
    </section>
</div>

<section class="panel" aria-labelledby="bundle-info-title">
    <div class="panel-header">
        <h2 class="panel-title" id="bundle-info-title">Physical Case Bundle Summary</h2>
        <div class="table-actions">
            <span class="badge <?= $qrSummary['bundle_has_qr'] ? 'badge-active' : 'badge-warning' ?>">
                BUNDLE QR: <?= $qrSummary['bundle_has_qr'] ? 'GENERATED' : 'PENDING' ?>
            </span>
            <?php if ($qrSummary['bundle_has_qr']): ?>
                <span class="badge <?= $bundleAffixed ? 'badge-active' : 'badge-gold' ?>">
                    <?= $bundleAffixed ? 'LABEL AFFIXED' : 'AFFIX PENDING' ?>
                </span>
            <?php endif; ?>
        </div>
    </div>
    <div class="panel-body">
        <div class="meta-list">
            <div class="meta-item">
                <div class="meta-label">Internal Bundle Reference</div>
                <div class="meta-value mono"><?= e($bundle['bundle_reference_number']) ?></div>
            </div>
            <div class="meta-item">
                <div class="meta-label">Current Physical Custody</div>
                <div class="meta-value">
                    <?= e($bundle['custody_section_name'] ?? 'Common Filing Section') ?>
                    <?php if (!empty($bundle['custody_table_name'])): ?>
                        &middot; <?= e($bundle['custody_table_name']) ?>
                    <?php endif; ?>
                </div>
            </div>
            <div class="meta-item">
                <div class="meta-label">Registered Documents</div>
                <div class="meta-value">
                    <?= e(count($documents)) ?> total &middot; <?= e($qrSummary['generated_doc_count']) ?>/<?= e($qrSummary['total_documents']) ?> QR generated
                </div>
            </div>
            <div class="meta-item">
                <div class="meta-label">Bundle QR Generation</div>
                <div class="meta-value">
                    <?php if ($qrSummary['bundle_has_qr']): ?>
                        Generated
                        <?php if (!empty($bundleQr['issued_at'])): ?>
                            <div class="form-help mono"><?= e(CaseRegistrationService::formatKolkata((string) $bundleQr['issued_at'])) ?></div>
                        <?php endif; ?>
                    <?php else: ?>
                        Pending Generation
                    <?php endif; ?>
                </div>
            </div>
            <div class="meta-item">
                <div class="meta-label">Physical Bundle Label Status</div>
                <div class="meta-value">
                    <?php if (!$qrSummary['bundle_has_qr']): ?>
                        Generate Bundle QR first
                    <?php elseif ($bundleAffixed): ?>
                        Affixed Physically
                        <?php if (!empty($bundleQr['label_affixed_at'])): ?>
                            <div class="form-help mono"><?= e(CaseRegistrationService::formatKolkata((string) $bundleQr['label_affixed_at'])) ?></div>
                        <?php endif; ?>
                    <?php else: ?>
                        Printed <?= e($bundlePrintCount) ?>x &middot; Awaiting Affix Confirmation
                    <?php endif; ?>
                </div>
            </div>
            <div class="meta-item">
                <div class="meta-label">Sealing Processing Status</div>
                <div class="meta-value">
                    <?php
                    $sealDisp = match ($bundle['sealing_status'] ?? 'NOT_APPLICABLE') {
                        'SEALED'          => 'Sealed',
                        'PENDING_SEALING' => 'Pending Sealing',
                        default           => 'Not Applicable (Common Filing / Pre-Sealing)',
                    };
                    ?>
                    <?= e($sealDisp) ?>
                </div>
            </div>
            <div class="meta-item">
                <div class="meta-label">Scrutiny Processing Status</div>
                <div class="meta-value">
                    <?php
                    $scrutDisp = match ($bundle['scrutiny_status'] ?? 'NOT_APPLICABLE') {
                        'VERIFIED'              => 'Verified (Permanent No: ' . (!empty($case['permanent_case_number']) ? (string) $case['permanent_case_number'] : 'Assigned') . ')',
                        'DISCREPANCY_RECORDED'  => 'Discrepancy Recorded (Under Scrutiny)',
                        'PENDING_SCRUTINY'      => 'Pending Scrutiny Verification',
                        default                 => 'Not Applicable (Pre-Scrutiny Stage)',
                    };
                    ?>
                    <?= e($scrutDisp) ?>
                </div>
            </div>
        </div>
    </div>
</section>

<section class="panel" aria-labelledby="doc-index-title">
    <div class="panel-header">
        <h2 class="panel-title" id="doc-index-title">Registered Individual Documents &amp; Active Index (<?= e(count($documents)) ?>)</h2>
        <?php if (count($indexVersions) > 0): ?>
            <span class="badge badge-active">Index Version v<?= e($indexVersions[0]['version_number']) ?> (Current)</span>
        <?php endif; ?>
    </div>
    <div class="panel-body">
        <div class="table-responsive">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>S.No</th>
                        <th>Order</th>
                        <th>Document Ref</th>
                        <th>Document Type</th>
                        <th>Document Name / Title</th>
                        <th>Pages</th>
                        <th>Presence Status</th>
                        <th>QR Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($documents as $dIdx => $doc): ?>
                        <?php
                        $docId = (int) $doc['document_id'];
                        $dq = $docQrMap[$docId] ?? null;
                        $docHasQr = $dq !== null && !empty($dq['qr_id']);
                        $docAffixed = $dq !== null && !empty($dq['label_affixed']) && $dq['label_affixed'] !== 'f';
                        $docPrintCount = $dq !== null ? (int) ($dq['print_count'] ?? 0) : 0;
                        $docRef = $dq['document_reference'] ?? QrCodeService::documentReferenceForId($docId);
                        ?>
                        <tr>
                            <td class="mono"><?= e($dIdx + 1) ?></td>
                            <td class="mono"><strong><?= e($doc['bundle_order_index']) ?></strong></td>
                            <td class="mono"><?= e($docRef) ?></td>
                            <td><?= e($doc['type_name']) ?></td>
                            <td>
                                <strong><?= e($doc['document_title']) ?></strong>
                                <?php if (!empty($doc['document_description'])): ?>
                                    <div class="form-help"><?= e($doc['document_description']) ?></div>
                                <?php endif; ?>
                            </td>
                            <td class="mono"><?= e($doc['page_count'] ?? 'N/A') ?></td>
                            <td><span class="badge badge-navy"><?= e($doc['physical_presence_status']) ?></span></td>
                            <td>
                                <span class="badge <?= $docHasQr ? 'badge-active' : 'badge-warning' ?>">
                                    <?= $docHasQr ? 'GENERATED' : 'PENDING' ?>
                                </span>
                                <?php if ($docHasQr): ?>
                                    <div class="form-help">
                                        <?= $docAffixed ? 'Label Affixed' : ('Printed ' . $docPrintCount . 'x · Affix Pending') ?>
                                    </div>
                                    <?php if (!empty($dq['issued_at'])): ?>
                                        <div class="form-help mono"><?= e(CaseRegistrationService::formatKolkata((string) $dq['issued_at'])) ?></div>
                                    <?php endif; ?>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</section>

<?php if ($canQr): ?>
    <details class="panel">
        <summary class="panel-header" style="cursor: pointer;">
            <span class="panel-title">QR Previews, Reprinting &amp; Physical Label Verification</span>
            <span class="badge <?= $qrSummary['is_fully_affixed'] ? 'badge-active' : 'badge-gold' ?>">
                <?= $qrSummary['is_fully_affixed'] ? 'ALL LABELS AFFIXED' : ($qrSummary['affixed_doc_count'] . '/' . $qrSummary['total_documents'] . ' DOC LABELS AFFIXED') ?>
            </span>
        </summary>
        <div class="panel-body">
            <p class="form-help" style="margin-top: 0; margin-bottom: 12px;">
                QR identity generation and browser print requests are tracked separately from physical label placement. Use individual preview pages to inspect an opaque QR, reprint a damaged label with a reason, or confirm physical placement.
            </p>
            <div class="table-actions" style="flex-wrap: wrap; margin-bottom: 14px;">
                <?php if ($qrSummary['bundle_has_qr']): ?>
                    <a class="btn btn-secondary btn-sm" href="/filing/qr/preview.php?type=bundle&amp;id=<?= e($bundle['bundle_id']) ?>">
                        Preview / Reprint Bundle QR
                    </a>
                <?php endif; ?>
                <a class="btn btn-secondary btn-sm" href="/filing/qr/history.php?case_id=<?= e($case['case_id']) ?>">
                    Case QR Print History
                </a>
                <?php if ($qrSummary['is_qr_complete'] && !$qrSummary['is_fully_affixed']): ?>
                    <form method="post" action="/filing/cases/view.php?id=<?= e($case['case_id']) ?>" class="inline-form">
                        <?= SessionManager::csrfField() ?>
                        <input type="hidden" name="action" value="confirm_all_affixed">
                        <button type="submit" class="btn btn-primary btn-sm"
                                data-confirm="Confirm that both the bundle label and all individual document QR labels for this case have been physically affixed?">
                            Confirm All Physical Labels Affixed
                        </button>
                    </form>
                <?php endif; ?>
            </div>

            <?php if ($qrSummary['generated_doc_count'] > 0): ?>
                <div class="table-responsive">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>Order</th>
                                <th>Document Ref</th>
                                <th>Document Name</th>
                                <th>Print / Affix Status</th>
                                <th>Secondary Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($documents as $doc): ?>
                                <?php
                                $docId = (int) $doc['document_id'];
                                $dq = $docQrMap[$docId] ?? null;
                                if ($dq === null || empty($dq['qr_id'])) {
                                    continue;
                                }
                                $docAffixed = !empty($dq['label_affixed']) && $dq['label_affixed'] !== 'f';
                                $docPrintCount = (int) ($dq['print_count'] ?? 0);
                                $docRef = $dq['document_reference'] ?? QrCodeService::documentReferenceForId($docId);
                                ?>
                                <tr>
                                    <td class="mono">#<?= e($doc['bundle_order_index']) ?></td>
                                    <td class="mono"><?= e($docRef) ?></td>
                                    <td><?= e($doc['document_title']) ?></td>
                                    <td>
                                        <?= $docAffixed ? 'Physically Affixed' : ('Printed ' . $docPrintCount . 'x · Affix Pending') ?>
                                    </td>
                                    <td>
                                        <a class="btn btn-secondary btn-sm" href="/filing/qr/preview.php?type=document&amp;id=<?= e($docId) ?>">
                                            Preview / Reprint / Confirm
                                        </a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </details>
<?php endif; ?>

<section class="panel" aria-labelledby="index-versions-title">
    <div class="panel-header">
        <h2 class="panel-title" id="index-versions-title">Document Index Version History (<?= e(count($indexVersions)) ?>)</h2>
    </div>
    <div class="panel-body">
        <?php foreach ($indexVersions as $ver): ?>
            <div style="margin-bottom: 18px; padding-bottom: 14px; border-bottom: 1px solid var(--color-border);">
                <p style="margin-bottom: 8px;">
                    <strong>Version v<?= e($ver['version_number']) ?></strong>
                    <span class="badge <?= $ver['is_current'] ? 'badge-active' : 'badge-inactive' ?>">
                        <?= $ver['is_current'] ? 'Current Active Index' : 'Historical Snapshot' ?>
                    </span>
                    &middot; Reason: <strong><?= e($ver['change_reason']) ?></strong>
                    &middot; Created by <?= e($ver['created_by_name']) ?> (<span class="mono"><?= e($ver['created_by_username']) ?></span>)
                    on <span class="mono"><?= e(CaseRegistrationService::formatKolkata((string) $ver['created_at'])) ?></span>
                </p>
                <div class="table-responsive">
                    <table class="data-table">
                        <thead><tr><th>Seq</th><th>Type</th><th>Title</th><th>Pages</th><th>Notes</th></tr></thead>
                        <tbody>
                            <?php foreach ($ver['entries'] as $ent): ?>
                                <tr>
                                    <td class="mono"><?= e($ent['sequence_no']) ?></td>
                                    <td><?= e($ent['type_name']) ?></td>
                                    <td><?= e($ent['document_title']) ?></td>
                                    <td class="mono"><?= e($ent['page_range_label'] ?? 'N/A') ?></td>
                                    <td><?= e($ent['entry_notes'] ?? '—') ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
</section>

<div class="two-col-panels">
    <section class="panel" aria-labelledby="custody-trail-title">
        <div class="panel-header">
            <h2 class="panel-title" id="custody-trail-title">Bundle Custody History</h2>
        </div>
        <div class="panel-body">
            <div class="table-responsive">
                <table class="data-table">
                    <thead><tr><th>Timestamp (IST)</th><th>Event</th><th>Custody Section</th><th>Notes</th></tr></thead>
                    <tbody>
                        <?php foreach ($custodyHistory as $ch): ?>
                            <tr>
                                <td class="mono"><?= e(CaseRegistrationService::formatKolkata((string) $ch['verified_at'])) ?></td>
                                <td><span class="badge badge-navy"><?= e($ch['event_type']) ?></span></td>
                                <td>
                                    <?= e($ch['custody_section_name'] ?? 'Common Filing Section') ?>
                                    <?php if (!empty($ch['custody_table_name'])): ?>
                                        &middot; <?= e($ch['custody_table_name']) ?>
                                    <?php endif; ?>
                                </td>
                                <td><?= e($ch['notes'] ?? '—') ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </section>

    <section class="panel" aria-labelledby="case-audit-title">
        <div class="panel-header">
            <h2 class="panel-title" id="case-audit-title">Registration &amp; Correction Audit Trail</h2>
        </div>
        <div class="panel-body">
            <div class="table-responsive">
                <table class="data-table">
                    <thead><tr><th>Timestamp (IST)</th><th>Actor</th><th>Action</th><th>Summary</th></tr></thead>
                    <tbody>
                        <?php foreach ($auditTrail as $al): ?>
                            <?php $after = !empty($al['after_state']) ? json_decode((string) $al['after_state'], true) : []; ?>
                            <tr>
                                <td class="mono"><?= e(CaseRegistrationService::formatKolkata((string) $al['occurred_at'])) ?></td>
                                <td><?= e($al['actor_username'] ?? 'system') ?></td>
                                <td><strong><?= e($al['action_type']) ?></strong></td>
                                <td><?= e(is_array($after) && isset($after['correction_reason']) ? $after['correction_reason'] : ($al['target_table'] . '#' . $al['target_record_id'])) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </section>
</div>

<section class="panel" aria-labelledby="case-mv-timeline-title">
    <div class="panel-header">
        <h2 class="panel-title" id="case-mv-timeline-title">
            Bundle &amp; Individual Document Movement History (<?= e(count($mvTimeline['bundle_movements']) + count($mvTimeline['document_movements'])) ?>)
        </h2>
        <a class="btn btn-secondary btn-sm" href="/movement/history.php">All Movements</a>
    </div>
    <div class="panel-body">
        <?php if (count($mvTimeline['bundle_movements']) === 0 && count($mvTimeline['document_movements']) === 0): ?>
            <div class="empty-state">
                <p class="empty-state-title">No dispatch or receipt movements recorded yet</p>
                <p>Dispatching the bundle or an individual document via QR scan will append its timeline here.</p>
            </div>
        <?php else: ?>
            <?php if (count($mvTimeline['bundle_movements']) > 0): ?>
                <h3 style="margin: 0 0 8px; font-size: 0.96rem; color: var(--color-primary);">Bundle Movements</h3>
                <div class="table-responsive" style="margin-bottom: 16px;">
                    <table class="data-table">
                        <thead><tr><th>Route (Source &rarr; Destination)</th><th>Dispatched</th><th>Received</th><th>Status</th><th>Action</th></tr></thead>
                        <tbody>
                            <?php foreach ($mvTimeline['bundle_movements'] as $bm): ?>
                                <?php
                                $srcTxt = QrScannerService::buildLocationLabel($bm['source_court_name'] ?? null, (string) $bm['source_section_name'], $bm['source_table_name'] ?? null);
                                $dstTxt = ($bm['destination_type'] === 'OTHER')
                                    ? WorkflowValidationService::formatOtherDestinationLabel($bm['other_destination_text'] ?? null)
                                    : QrScannerService::buildLocationLabel($bm['destination_court_name'] ?? null, (string) ($bm['destination_section_name'] ?? ''), $bm['destination_table_name'] ?? null);
                                ?>
                                <tr>
                                    <td><?= e($srcTxt) ?> &rarr; <strong><?= e($dstTxt) ?></strong></td>
                                    <td>
                                        <?= e($bm['dispatching_staff_name']) ?>
                                        <div class="form-help mono"><?= e(CustodyService::formatKolkata((string) $bm['dispatched_at'])) ?></div>
                                    </td>
                                    <td>
                                        <?php if (!empty($bm['received_at'])): ?>
                                            <?= e($bm['receiving_staff_name']) ?>
                                            <div class="form-help mono"><?= e(CustodyService::formatKolkata((string) $bm['received_at'])) ?></div>
                                        <?php else: ?>
                                            <span class="form-help">Awaiting receipt</span>
                                        <?php endif; ?>
                                    </td>
                                    <td><span class="badge <?= $bm['movement_status_code'] === 'RECEIVED' ? 'badge-active' : 'badge-gold' ?>"><?= e($bm['movement_status_code']) ?></span></td>
                                    <td><a class="btn btn-secondary btn-sm" href="/movement/view.php?id=<?= e($bm['movement_id']) ?>">Details</a></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>

            <?php if (count($mvTimeline['document_movements']) > 0): ?>
                <h3 style="margin: 0 0 8px; font-size: 0.96rem; color: var(--color-primary);">Individual Document Movements</h3>
                <div class="table-responsive">
                    <table class="data-table">
                        <thead><tr><th>Document</th><th>Route (Source &rarr; Destination)</th><th>Dispatched</th><th>Received</th><th>Status</th><th>Action</th></tr></thead>
                        <tbody>
                            <?php foreach ($mvTimeline['document_movements'] as $dm): ?>
                                <?php
                                $srcTxt = QrScannerService::buildLocationLabel($dm['source_court_name'] ?? null, (string) $dm['source_section_name'], $dm['source_table_name'] ?? null);
                                $dstTxt = ($dm['destination_type'] === 'OTHER')
                                    ? WorkflowValidationService::formatOtherDestinationLabel($dm['other_destination_text'] ?? null)
                                    : QrScannerService::buildLocationLabel($dm['destination_court_name'] ?? null, (string) ($dm['destination_section_name'] ?? ''), $dm['destination_table_name'] ?? null);
                                ?>
                                <tr>
                                    <td>
                                        <span class="mono"><?= e($dm['document_reference']) ?></span>
                                        <div class="form-help"><?= e($dm['document_title']) ?></div>
                                    </td>
                                    <td><?= e($srcTxt) ?> &rarr; <strong><?= e($dstTxt) ?></strong></td>
                                    <td>
                                        <?= e($dm['dispatching_staff_name']) ?>
                                        <div class="form-help mono"><?= e(CustodyService::formatKolkata((string) $dm['dispatched_at'])) ?></div>
                                    </td>
                                    <td>
                                        <?php if (!empty($dm['received_at'])): ?>
                                            <?= e($dm['receiving_staff_name']) ?>
                                            <div class="form-help mono"><?= e(CustodyService::formatKolkata((string) $dm['received_at'])) ?></div>
                                        <?php else: ?>
                                            <span class="form-help">Awaiting receipt</span>
                                        <?php endif; ?>
                                    </td>
                                    <td><span class="badge <?= $dm['movement_status_code'] === 'RECEIVED' ? 'badge-active' : 'badge-gold' ?>"><?= e($dm['movement_status_code']) ?></span></td>
                                    <td><a class="btn btn-secondary btn-sm" href="/movement/view.php?id=<?= e($dm['movement_id']) ?>">Details</a></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</section>
<?php
WorkspaceLayout::end();

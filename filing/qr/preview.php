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
require_once dirname(__DIR__, 2) . '/includes/workspace/WorkspaceNav.php';
require_once dirname(__DIR__, 2) . '/includes/layout/WorkspaceLayout.php';

jt_send_security_headers();
$pdo = jt_db();
$authUser = AccessControl::requireActiveWorkspace($pdo, 'COMMON_FILING_STAFF', 'COMMON_FILING');
AccessControl::requirePermission($pdo, $authUser, 'QR_ISSUE_AND_PRINT');

$active = $authUser['active_assignment'];
$cfSectionId = (int) $active['section_id'];

$typeParam = strtolower(Validator::cleanString($_GET['type'] ?? $_POST['type'] ?? '', 20));
$entityKind = match ($typeParam) {
    'bundle'   => 'CASE_BUNDLE',
    'document' => 'DOCUMENT',
    default    => '',
};
$entityId = Validator::validateOptionalPositiveInt($_GET['id'] ?? $_POST['id'] ?? null, 'Entity ID') ?? 0;

$record = $entityKind !== '' && $entityId > 0
    ? QrCodeService::getAuthorizedEntityQr($pdo, $cfSectionId, $entityKind, $entityId)
    : null;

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
    AccessControl::renderForbiddenPage($authUser);
}

$caseId = (int) $record['case_id'];
$error = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    AccessControl::verifyCsrfOrAbort();
    $action = (string) ($_POST['action'] ?? '');

    try {
        if ($action === 'confirm_affixed') {
            $notes = Validator::cleanString((string) ($_POST['affix_notes'] ?? ''), 255);
            QrCodeService::confirmLabelAffixed($pdo, $authUser, $caseId, $entityKind, $entityId, $notes, jt_client_ip());
            SessionManager::setFlash('success', 'Physical QR label affixation confirmed and recorded cleanly.');
            jt_redirect('/filing/qr/preview.php?type=' . $typeParam . '&id=' . $entityId);
        } elseif ($action === 'generate_single') {
            if ($entityKind === 'CASE_BUNDLE') {
                QrCodeService::generateBundleQr($pdo, $authUser, $caseId, jt_client_ip());
            } else {
                QrCodeService::generateDocumentQr($pdo, $authUser, $caseId, $entityId, jt_client_ip());
            }
            SessionManager::setFlash('success', 'Unique opaque QR identity generated.');
            jt_redirect('/filing/qr/preview.php?type=' . $typeParam . '&id=' . $entityId);
        }
    } catch (Throwable $e) {
        $error = $e instanceof InvalidArgumentException || $e instanceof RuntimeException
            ? $e->getMessage()
            : 'Unable to update QR label state.';
    }
}

$hasQr = !empty($record['qr_id']);
$isBundle = $entityKind === 'CASE_BUNDLE';
$itemRef = $isBundle ? (string) $record['bundle_reference_number'] : (string) $record['document_reference'];
$labelPreviewHtml = '';
if ($hasQr) {
    $labelPreviewHtml = QrLabelService::renderLabelCardHtml([
        'entity_kind'             => $entityKind,
        'qr_token'                => $record['qr_token'],
        'bundle_reference_number' => $record['bundle_reference_number'],
        'document_reference'      => $record['document_reference'] ?? null,
        'document_type_name'      => $record['type_name'] ?? null,
    ]);
}

WorkspaceLayout::begin('QR Preview: ' . $itemRef, 'qr_management', $authUser, WorkspaceNav::filingNav($authUser), [
    ['label' => 'Case Details', 'href' => '/filing/cases/view.php?id=' . $caseId],
    ['label' => 'QR Preview (' . $itemRef . ')', 'href' => null],
]);
?>
<div class="page-header">
    <div>
        <h1 class="page-title"><?= e($isBundle ? 'Case Bundle QR Preview' : 'Individual Document QR Preview') ?>: <span class="mono"><?= e($itemRef) ?></span></h1>
        <p class="page-subtitle">
            Case: <strong class="mono"><?= e($record['temporary_case_number']) ?></strong>
            <?php if (!$isBundle): ?>
                &middot; Document: <strong><?= e($record['document_title']) ?></strong> (<?= e($record['type_name']) ?>)
            <?php endif; ?>
        </p>
    </div>
    <div class="table-actions">
        <a class="btn btn-secondary btn-sm" href="/filing/qr/history.php?case_id=<?= e($caseId) ?>">Print History</a>
        <a class="btn btn-secondary btn-sm" href="/filing/cases/view.php?id=<?= e($caseId) ?>">&larr; Back to Case Details</a>
    </div>
</div>

<?php if ($error !== ''): ?>
    <div class="alert alert-error" role="alert"><?= e($error) ?></div>
<?php endif; ?>

<?php if (!$hasQr): ?>
    <section class="panel" aria-labelledby="qr-missing-title">
        <div class="panel-header">
            <h2 class="panel-title" id="qr-missing-title">QR Identity Pending Generation</h2>
            <span class="badge badge-warning">PENDING</span>
        </div>
        <div class="panel-body">
            <p>No active QR identity has been generated for <strong class="mono"><?= e($itemRef) ?></strong> yet.</p>
            <form method="post" action="/filing/qr/preview.php?type=<?= e($typeParam) ?>&id=<?= e($entityId) ?>">
                <?= SessionManager::csrfField() ?>
                <input type="hidden" name="action" value="generate_single">
                <button type="submit" class="btn btn-primary">Generate <?= e($isBundle ? 'Bundle' : 'Document') ?> QR Code</button>
            </form>
        </div>
    </section>
<?php else: ?>
    <div class="two-col-panels">
        <section class="panel" aria-labelledby="qr-visual-title">
            <div class="panel-header">
                <h2 class="panel-title" id="qr-visual-title">Machine-Readable QR &amp; Label Preview</h2>
                <span class="badge badge-active">ACTIVE QR</span>
            </div>
            <div class="panel-body">
                <div style="display: flex; flex-wrap: wrap; gap: 20px; align-items: center; margin-bottom: 16px;">
                    <img src="/filing/qr/image.php?type=<?= e($typeParam) ?>&id=<?= e($entityId) ?>&format=png"
                         alt="QR code for <?= e($itemRef) ?>" width="180" height="180"
                         style="border: 1px solid #cbd5e1; background: #ffffff; padding: 6px;">
                    <div>
                        <p class="form-help" style="margin-bottom: 8px;">
                            <strong>Printable Label Mockup (Black &amp; White):</strong><br>
                            Opaque token contains zero party names, case content, or mutable destination details.
                        </p>
                        <div class="qr-sheet-doc_compact" style="border: 1px dashed #94a3b8; padding: 10px; display: inline-block; background: #fff;">
                            <?= $labelPreviewHtml ?>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <section class="panel" aria-labelledby="qr-lifecycle-title">
            <div class="panel-header">
                <h2 class="panel-title" id="qr-lifecycle-title">QR Lifecycle &amp; Physical Labelling State</h2>
                <span class="badge <?= (bool) $record['label_affixed'] ? 'badge-active' : 'badge-warning' ?>">
                    <?= (bool) $record['label_affixed'] ? 'PHYSICALLY AFFIXED' : 'AWAITING AFFIXATION' ?>
                </span>
            </div>
            <div class="panel-body">
                <div class="meta-list" style="margin-bottom: 16px;">
                    <div class="meta-item">
                        <div class="meta-label">Stable Reference</div>
                        <div class="meta-value mono"><?= e($itemRef) ?></div>
                    </div>
                    <div class="meta-item">
                        <div class="meta-label">QR Token Status</div>
                        <div class="meta-value"><?= e($record['qr_status']) ?> (Stable / Immutable)</div>
                    </div>
                    <div class="meta-item">
                        <div class="meta-label">Generated By &amp; Time</div>
                        <div class="meta-value">
                            <?= e($record['issued_by_name'] ?? '—') ?> (<span class="mono"><?= e($record['issued_by_username'] ?? '—') ?></span>)
                            <div class="form-help mono"><?= e(CaseRegistrationService::formatKolkata((string) $record['issued_at'])) ?></div>
                        </div>
                    </div>
                    <div class="meta-item">
                        <div class="meta-label">Print Requests Recorded</div>
                        <div class="meta-value mono"><?= e($record['print_count']) ?></div>
                    </div>
                </div>

                <?php if ((bool) $record['label_affixed']): ?>
                    <div class="alert alert-success" style="margin-bottom: 14px;">
                        <strong>Physical Label Affixed:</strong> Confirmed by <?= e($record['affixed_by_name'] ?? 'Staff') ?>
                        (<span class="mono"><?= e($record['affixed_by_username'] ?? '') ?></span>)
                        on <span class="mono"><?= e(CaseRegistrationService::formatKolkata((string) $record['label_affixed_at'])) ?></span>.
                    </div>
                <?php else: ?>
                    <form method="post" action="/filing/qr/preview.php?type=<?= e($typeParam) ?>&id=<?= e($entityId) ?>"
                          style="padding: 12px; border: 1px solid var(--color-border); border-radius: var(--radius-sm); margin-bottom: 16px; background: var(--color-background);">
                        <?= SessionManager::csrfField() ?>
                        <input type="hidden" name="action" value="confirm_affixed">
                        <div class="form-field" style="margin-bottom: 10px;">
                            <label class="form-label" for="affix_notes">Physical Placement Confirmation Notes (Optional)</label>
                            <input class="form-input" type="text" id="affix_notes" name="affix_notes" maxlength="255"
                                   placeholder="e.g. Affixed cleanly on outer cover / top margin">
                        </div>
                        <button type="submit" class="btn btn-gold btn-sm">Confirm Physical Label Affixed</button>
                    </form>
                <?php endif; ?>

                <form method="post" action="/filing/qr/print.php" style="margin-bottom: 12px;">
                    <?= SessionManager::csrfField() ?>
                    <input type="hidden" name="case_id" value="<?= e($caseId) ?>">
                    <input type="hidden" name="mode" value="<?= e($typeParam) ?>">
                    <?php if (!$isBundle): ?>
                        <input type="hidden" name="document_id" value="<?= e($entityId) ?>">
                    <?php endif; ?>
                    <div class="filter-actions-row">
                        <select class="form-select" name="preset" aria-label="Label Size Preset" style="max-width: 280px;">
                            <?php foreach (QrLabelService::PRESETS as $pKey => $pInfo): ?>
                                <option value="<?= e($pKey) ?>"><?= e($pInfo['label']) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <button type="submit" class="btn btn-primary btn-sm">Print Label</button>
                    </div>
                </form>

                <form method="post" action="/filing/qr/print.php">
                    <?= SessionManager::csrfField() ?>
                    <input type="hidden" name="case_id" value="<?= e($caseId) ?>">
                    <input type="hidden" name="mode" value="<?= e($typeParam) ?>">
                    <?php if (!$isBundle): ?>
                        <input type="hidden" name="document_id" value="<?= e($entityId) ?>">
                    <?php endif; ?>
                    <input type="hidden" name="is_reprint" value="1">
                    <div class="filter-actions-row">
                        <input class="form-input" type="text" name="reprint_reason" required minlength="3" maxlength="150"
                               placeholder="Reprint reason (e.g. damaged label, faded print)..." style="max-width: 280px;">
                        <button type="submit" class="btn btn-secondary btn-sm">Reprint Original QR</button>
                    </div>
                </form>
            </div>
        </section>
    </div>
<?php endif; ?>
<?php
WorkspaceLayout::end();

<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/includes/auth/SessionManager.php';
require_once dirname(__DIR__) . '/includes/validation/Validator.php';
require_once dirname(__DIR__) . '/includes/services/AuditService.php';
require_once dirname(__DIR__) . '/includes/auth/AuthService.php';
require_once dirname(__DIR__) . '/includes/middleware/AccessControl.php';
require_once dirname(__DIR__) . '/includes/services/QrCodeService.php';
require_once dirname(__DIR__) . '/includes/services/CustodyService.php';
require_once dirname(__DIR__) . '/includes/services/ScrutinyService.php';
require_once dirname(__DIR__) . '/includes/services/CourtTransferService.php';
require_once dirname(__DIR__) . '/includes/workspace/WorkspaceNav.php';
require_once dirname(__DIR__) . '/includes/layout/WorkspaceLayout.php';

jt_send_security_headers();
$pdo = jt_db();
$authUser = AccessControl::requireAuth($pdo);

try {
    $actor = ScrutinyService::assertScrutinyActor($pdo, $authUser, 'CASE_VERIFY_PERMANENT', jt_client_ip());
} catch (RuntimeException $e) {
    AccessControl::renderForbiddenPage($authUser);
}

$transferId = Validator::validateOptionalPositiveInt($_GET['id'] ?? ($_POST['transfer_id'] ?? null), 'Transfer ID') ?? 0;
if ($transferId <= 0) {
    jt_redirect('/scrutiny/transfers.php?queue=PENDING_VERIFICATION');
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    AccessControl::verifyCsrfOrAbort();
    $action = (string) ($_POST['action'] ?? 'verify');
    try {
        if ($action === 'resolve_discrepancy') {
            $discId = Validator::validatePositiveInt($_POST['discrepancy_id'] ?? null, 'Discrepancy ID');
            $notes = (string) ($_POST['resolution_notes'] ?? '');
            CourtTransferService::resolveDiscrepancy($pdo, $authUser, $discId, $notes, jt_client_ip());
            SessionManager::setFlash('success', 'Discrepancy resolved. You may now complete physical document verification.');
            jt_redirect('/scrutiny/transfer_verify.php?id=' . $transferId);
        } else {
            $res = CourtTransferService::recordTransferVerification($pdo, $authUser, $transferId, $_POST, jt_client_ip());
            if (($res['result'] ?? '') === 'TRANSFER_VERIFIED') {
                SessionManager::setFlash('success', 'Document verification completed. Bundle is now Ready for Bench Clerk Dispatch.');
                jt_redirect('/scrutiny/transfers.php?queue=VERIFIED');
            } else {
                SessionManager::setFlash('warning', 'Transfer discrepancy recorded. Onward dispatch is blocked until resolved.');
                jt_redirect('/scrutiny/transfer_verify.php?id=' . $transferId);
            }
        }
    } catch (Throwable $e) {
        $error = ($e instanceof InvalidArgumentException || $e instanceof RuntimeException)
            ? $e->getMessage()
            : 'Unable to record verification. Please try again.';
    }
}

$details = CourtTransferService::getTransferDetails($pdo, $authUser, $transferId);
if ($details === null || (int) ($details['transfer']['to_court_id'] ?? 0) !== (int) $actor['court_id']) {
    AccessControl::renderForbiddenPage($authUser);
}

$tr = $details['transfer'];
$docs = $details['documents'];
$discrepancies = $details['discrepancies'];
$openDiscCount = 0;
foreach ($discrepancies as $d) {
    if (($d['resolution_status'] ?? '') === 'OPEN') {
        $openDiscCount++;
    }
}
$canEdit = in_array((string) $tr['transfer_status'], ['PENDING_TRANSFER_VERIFICATION', 'DISCREPANCY_RECORDED'], true);

WorkspaceLayout::begin('Verify Transferred Case Bundle', 'tr_pending', $authUser, WorkspaceNav::navForUser($authUser), [
    ['label' => 'Pending Transfer Verification', 'href' => '/scrutiny/transfers.php?queue=PENDING_VERIFICATION'],
    ['label' => 'Verify Bundle', 'href' => null],
]);
?>
<div class="page-header">
    <div>
        <h1 class="page-title">Verify Transferred Case Bundle</h1>
        <p class="page-subtitle">
            Transfer Ref: <strong class="mono"><?= e($tr['transfer_reference'] ?? '—') ?></strong> &middot;
            Status: <span class="badge <?= $openDiscCount > 0 ? 'badge-warning' : 'badge-gold' ?>"><?= e($tr['transfer_status_label']) ?></span>
        </p>
    </div>
    <div class="table-actions">
        <a class="btn btn-secondary btn-sm" href="/transfers/view.php?id=<?= e($transferId) ?>">Transfer Details</a>
        <a class="btn btn-secondary btn-sm" href="/scrutiny/transfers.php?queue=PENDING_VERIFICATION">&larr; Back</a>
    </div>
</div>

<?php if ($error !== ''): ?>
    <div class="alert alert-error" role="alert"><?= e($error) ?></div>
<?php endif; ?>

<section class="panel" aria-labelledby="sec-a-title">
    <div class="panel-header">
        <h2 class="panel-title" id="sec-a-title">Section A &mdash; Case Information</h2>
        <span class="badge badge-navy">READ-ONLY IDENTITY</span>
    </div>
    <div class="panel-body">
        <div class="meta-list">
            <div class="meta-item"><div class="meta-label">Permanent Case Number</div><div class="meta-value mono"><strong><?= e($tr['permanent_case_number'] ?? '—') ?></strong></div></div>
            <div class="meta-item"><div class="meta-label">Temporary Case Number</div><div class="meta-value mono"><?= e($tr['temporary_case_number']) ?></div></div>
            <div class="meta-item"><div class="meta-label">Original Court</div><div class="meta-value"><?= e($tr['original_court_name']) ?></div></div>
            <div class="meta-item"><div class="meta-label">Sending Court</div><div class="meta-value"><?= e($tr['from_court_name']) ?></div></div>
            <div class="meta-item"><div class="meta-label">Receiving Court</div><div class="meta-value"><?= e($tr['to_court_name'] ?? '—') ?></div></div>
            <div class="meta-item"><div class="meta-label">Bundle Reference</div><div class="meta-value mono"><?= e($tr['bundle_reference_number'] ?? '—') ?></div></div>
            <div class="meta-item"><div class="meta-label">Transfer Reason</div><div class="meta-value"><?= e($tr['transfer_reason'] ?? '—') ?></div></div>
            <div class="meta-item"><div class="meta-label">Received Date &amp; Time (IST)</div><div class="meta-value mono"><?= e(CustodyService::formatKolkata($tr['destination_received_at'] ?? null)) ?></div></div>
            <div class="meta-item"><div class="meta-label">Received By</div><div class="meta-value"><?= e($tr['dest_received_by_name'] ?? '—') ?></div></div>
        </div>
    </div>
</section>

<?php if (count($discrepancies) > 0): ?>
<section class="panel" aria-labelledby="disc-hist-title">
    <div class="panel-header">
        <h2 class="panel-title" id="disc-hist-title">Section C &mdash; Recorded Discrepancies (<?= e(count($discrepancies)) ?>)</h2>
    </div>
    <div class="panel-body">
        <div class="table-responsive">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Category</th>
                        <th>Document</th>
                        <th>Remarks</th>
                        <th>Status</th>
                        <th>Action / Resolution</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($discrepancies as $disc): ?>
                        <tr>
                            <td><?= e(CourtTransferService::DISCREPANCY_CATEGORIES[$disc['discrepancy_category']] ?? $disc['discrepancy_category']) ?></td>
                            <td><?= e($disc['document_title'] ?? 'Bundle-Level') ?></td>
                            <td><?= e($disc['discrepancy_remarks']) ?></td>
                            <td>
                                <span class="badge <?= ($disc['resolution_status'] ?? '') === 'OPEN' ? 'badge-warning' : 'badge-active' ?>">
                                    <?= e($disc['resolution_status']) ?>
                                </span>
                            </td>
                            <td>
                                <?php if (($disc['resolution_status'] ?? '') === 'OPEN'): ?>
                                    <form method="post" action="/scrutiny/transfer_verify.php?id=<?= e($transferId) ?>" class="table-actions">
                                        <?= SessionManager::csrfField() ?>
                                        <input type="hidden" name="action" value="resolve_discrepancy">
                                        <input type="hidden" name="transfer_id" value="<?= e($transferId) ?>">
                                        <input type="hidden" name="discrepancy_id" value="<?= e($disc['transfer_discrepancy_id']) ?>">
                                        <input class="form-input" type="text" name="resolution_notes" required placeholder="Resolution remarks...">
                                        <button type="submit" class="btn btn-primary btn-sm">Resolve</button>
                                    </form>
                                <?php else: ?>
                                    <div><?= e($disc['resolution_notes'] ?? 'Resolved') ?></div>
                                    <div class="form-help"><?= e($disc['resolved_by_name'] ?? '') ?> &middot; <?= e(CustodyService::formatKolkata($disc['resolved_at'] ?? null)) ?></div>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</section>
<?php endif; ?>

<?php if ($canEdit): ?>
<form method="post" action="/scrutiny/transfer_verify.php?id=<?= e($transferId) ?>">
    <?= SessionManager::csrfField() ?>
    <input type="hidden" name="transfer_id" value="<?= e($transferId) ?>">
    <input type="hidden" name="index_version_id" value="<?= e($details['active_index_version'] ?? '') ?>">

    <section class="panel" aria-labelledby="sec-b-title">
        <div class="panel-header">
            <h2 class="panel-title" id="sec-b-title">Section B &mdash; Physical Document Verification (<?= e(count($docs)) ?>)</h2>
            <span class="badge badge-gold">ALL UNCHECKED INITIALLY</span>
        </div>
        <div class="panel-body">
            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>S.No</th>
                            <th>Document Reference</th>
                            <th>Document Type</th>
                            <th>Document Name</th>
                            <th>Page Count</th>
                            <th>Verified</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($docs as $i => $d): ?>
                            <tr>
                                <td><?= e($i + 1) ?></td>
                                <td class="mono"><?= e($d['document_reference']) ?></td>
                                <td><?= e($d['document_type_name']) ?></td>
                                <td><?= e($d['document_title']) ?></td>
                                <td><?= e($d['page_count'] ?? 'N/A') ?></td>
                                <td>
                                    <label>
                                        <input type="checkbox" name="verified_document_ids[]" value="<?= e($d['document_id']) ?>">
                                        Physically Present
                                    </label>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </section>

    <section class="panel" aria-labelledby="sec-d-title">
        <div class="panel-header">
            <h2 class="panel-title" id="sec-d-title">Section D &mdash; Verification Confirmation or Record Discrepancy</h2>
        </div>
        <div class="panel-body">
            <div class="form-field form-field-full" style="margin-bottom: 14px;">
                <label class="form-label" for="verification_remarks">Verification Remarks (Optional)</label>
                <textarea class="form-textarea" id="verification_remarks" name="verification_remarks" rows="2" maxlength="1000"
                          placeholder="Optional verification notes..."></textarea>
            </div>
            <div class="table-actions" style="margin-bottom: 18px;">
                <button type="submit" name="submit_mode" value="VERIFY" class="btn btn-primary" <?= $openDiscCount > 0 ? 'disabled' : '' ?>>
                    Confirm Document Verification
                </button>
            </div>

            <hr style="border: 0; border-top: 1px solid var(--color-border); margin: 16px 0;">
            <h3 style="margin: 0 0 10px; font-size: 1rem;">Record Transfer Discrepancy (If Any)</h3>
            <div class="form-grid" style="margin-bottom: 12px;">
                <div class="form-field">
                    <label class="form-label" for="discrepancy_category">Discrepancy Category</label>
                    <select class="form-select" id="discrepancy_category" name="discrepancy_category">
                        <option value="">Select Category</option>
                        <?php foreach (CourtTransferService::DISCREPANCY_CATEGORIES as $code => $label): ?>
                            <option value="<?= e($code) ?>"><?= e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-field">
                    <label class="form-label" for="discrepancy_document_id">Affected Document (Optional)</label>
                    <select class="form-select" id="discrepancy_document_id" name="discrepancy_document_id">
                        <option value="">Bundle-Level / General</option>
                        <?php foreach ($docs as $d): ?>
                            <option value="<?= e($d['document_id']) ?>"><?= e($d['document_reference'] . ' — ' . $d['document_title']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-field form-field-full">
                    <label class="form-label" for="discrepancy_remarks">Discrepancy Details</label>
                    <textarea class="form-textarea" id="discrepancy_remarks" name="discrepancy_remarks" rows="2" maxlength="1000"
                              placeholder="Describe missing, incorrect, or mismatched pages..."></textarea>
                </div>
            </div>
            <button type="submit" name="submit_mode" value="DISCREPANCY" class="btn btn-danger-outline">
                Record Discrepancy &amp; Hold Bundle
            </button>
        </div>
    </section>
</form>
<?php endif; ?>
<?php
WorkspaceLayout::end();

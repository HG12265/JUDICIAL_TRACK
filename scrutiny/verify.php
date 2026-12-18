<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/includes/auth/SessionManager.php';
require_once dirname(__DIR__) . '/includes/validation/Validator.php';
require_once dirname(__DIR__) . '/includes/services/AuditService.php';
require_once dirname(__DIR__) . '/includes/auth/AuthService.php';
require_once dirname(__DIR__) . '/includes/middleware/AccessControl.php';
require_once dirname(__DIR__) . '/includes/services/ScrutinyService.php';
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

if (empty($_SESSION['jt_scrutiny_verify_sub_token'])) {
    $_SESSION['jt_scrutiny_verify_sub_token'] = bin2hex(random_bytes(20));
}

$bundleIdRaw = $_SERVER['REQUEST_METHOD'] === 'POST' ? ($_POST['bundle_id'] ?? null) : ($_GET['id'] ?? null);
$bundleId = Validator::validateOptionalPositiveInt($bundleIdRaw, 'Bundle ID');

$error = '';
$notice = '';
if (!empty($_GET['disc_saved'])) {
    $notice = 'Document discrepancy recorded and verification history updated. Resolve the discrepancy before completing verification.';
} elseif (!empty($_GET['disc_resolved'])) {
    $notice = 'Discrepancy marked as resolved. You may now physically verify all documents and assign the Permanent Case Number.';
}

$postedPermNumber = '';
$postedRemarks = '';
$postedCheckedIds = [];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    AccessControl::verifyCsrfOrAbort();
    $action = (string) ($_POST['action'] ?? 'verify_and_assign');
    $postedPermNumber = (string) ($_POST['permanent_case_number'] ?? '');
    $postedRemarks = (string) ($_POST['scrutiny_remarks'] ?? '');
    if (is_array($_POST['verified_document_ids'] ?? null)) {
        $postedCheckedIds = array_map('intval', $_POST['verified_document_ids']);
    }

    try {
        if ($bundleId === null) {
            throw new InvalidArgumentException('Invalid case bundle identifier.');
        }

        $postedSubToken = (string) ($_POST['submission_token'] ?? '');
        if (!hash_equals((string) $_SESSION['jt_scrutiny_verify_sub_token'], $postedSubToken)) {
            throw new RuntimeException('Duplicate or stale verification submission detected. Reload Verify Case or inspect Completed Scrutiny before retrying.');
        }

        if ($action === 'verify_and_assign') {
            $verified = ScrutinyService::verifyAndAssignPermanentNumber($pdo, $authUser, $bundleId, $_POST, jt_client_ip());
            $_SESSION['jt_scrutiny_verify_sub_token'] = bin2hex(random_bytes(20));
            $_SESSION['jt_last_scrutiny_result'] = $verified;
            jt_redirect('/scrutiny/completed.php?verified=' . (int) $verified['scrutiny_record_id']);
        } elseif ($action === 'record_discrepancy') {
            ScrutinyService::recordDiscrepancy($pdo, $authUser, $bundleId, $_POST, jt_client_ip());
            $_SESSION['jt_scrutiny_verify_sub_token'] = bin2hex(random_bytes(20));
            jt_redirect('/scrutiny/verify.php?id=' . $bundleId . '&disc_saved=1');
        } elseif ($action === 'resolve_discrepancy') {
            $discId = Validator::validatePositiveInt($_POST['discrepancy_id'] ?? null, 'Discrepancy ID');
            $resNotes = (string) ($_POST['resolution_notes'] ?? '');
            ScrutinyService::resolveDiscrepancy($pdo, $authUser, $bundleId, $discId, $resNotes, jt_client_ip());
            $_SESSION['jt_scrutiny_verify_sub_token'] = bin2hex(random_bytes(20));
            jt_redirect('/scrutiny/verify.php?id=' . $bundleId . '&disc_resolved=1');
        } else {
            throw new InvalidArgumentException('Unsupported Scrutiny action.');
        }
    } catch (Throwable $e) {
        $error = $e instanceof InvalidArgumentException || $e instanceof RuntimeException
            ? $e->getMessage()
            : 'Unable to process Scrutiny verification. Please verify details and retry.';
    }
}

$details = null;
if ($bundleId !== null) {
    try {
        $shouldAuditOpen = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && empty($_GET['disc_saved']) && empty($_GET['disc_resolved']);
        $details = ScrutinyService::getPendingScrutinyBundleDetails($pdo, $authUser, $bundleId, $shouldAuditOpen, jt_client_ip());
    } catch (Throwable $e) {
        if ($error === '') {
            $error = $e->getMessage();
        }
    }
} else {
    $error = 'Select a valid pending case bundle from Pending Scrutiny to verify documents and assign its Permanent Case Number.';
}

WorkspaceLayout::begin('Verify Case & Assign Permanent Number', 'scrutiny_pending', $authUser, WorkspaceNav::navForUser($authUser), [
    ['label' => 'Pending Scrutiny', 'href' => '/scrutiny/pending.php'],
    ['label' => 'Verify Case', 'href' => null],
]);
?>
<div class="page-header">
    <div>
        <h1 class="page-title">Verify Case &amp; Assign Permanent Case Number</h1>
        <p class="page-subtitle">
            Physically check all registered documents against the active index and assign the Permanent Case Number under <strong><?= e($actor['scope_label']) ?></strong>.
        </p>
    </div>
    <div class="table-actions">
        <a class="btn btn-secondary btn-sm" href="/scrutiny/pending.php">&larr; Pending Scrutiny</a>
    </div>
</div>

<?php if ($notice !== ''): ?>
    <div class="alert alert-success" role="status"><?= e($notice) ?></div>
<?php endif; ?>

<?php if ($error !== ''): ?>
    <div class="alert alert-error" role="alert"><?= e($error) ?></div>
<?php endif; ?>

<?php if ($details !== null): ?>
    <?php $hasOpenDisc = ((int) $details['open_discrepancy_count']) > 0; ?>

    <section class="panel" aria-labelledby="verify-summary-title">
        <div class="panel-header">
            <h2 class="panel-title" id="verify-summary-title">Case, Bundle &amp; Custody Summary (Read-Only)</h2>
            <div class="table-actions">
                <span class="badge badge-active">SEALED</span>
                <span class="badge <?= $hasOpenDisc ? 'badge-warning' : 'badge-gold' ?>">
                    <?= $hasOpenDisc ? 'DISCREPANCY OPEN' : 'PENDING SCRUTINY' ?>
                </span>
            </div>
        </div>
        <div class="panel-body">
            <div class="meta-list">
                <div class="meta-item">
                    <div class="meta-label">Temporary Case Number</div>
                    <div class="meta-value mono"><strong><?= e($details['temporary_case_number']) ?></strong></div>
                </div>
                <div class="meta-item">
                    <div class="meta-label">Permanent Case Number Status</div>
                    <div class="meta-value">Not Assigned</div>
                </div>
                <div class="meta-item">
                    <div class="meta-label">Case Type</div>
                    <div class="meta-value"><?= e($details['case_type_label']) ?></div>
                </div>
                <div class="meta-item">
                    <div class="meta-label">Bundle Reference</div>
                    <div class="meta-value mono"><?= e($details['bundle_reference_number']) ?></div>
                </div>
                <div class="meta-item">
                    <div class="meta-label">Current Verified Custody</div>
                    <div class="meta-value"><?= e($details['custody_label']) ?></div>
                </div>
                <div class="meta-item">
                    <div class="meta-label">Sealing Status</div>
                    <div class="meta-value">
                        Sealed
                        <?php if (!empty($details['sealed_at'])): ?>
                            <div class="form-help mono"><?= e(CustodyService::formatKolkata((string) $details['sealed_at'])) ?></div>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="meta-item">
                    <div class="meta-label">Receiving Movement Reference</div>
                    <div class="meta-value">
                        <span class="mono">MV-<?= e($details['receipt']['movement_id']) ?></span> &middot; <?= e($details['received_from_label']) ?>
                        <div class="form-help mono"><?= e(CustodyService::formatKolkata((string) $details['receipt']['received_at'])) ?></div>
                    </div>
                </div>
                <div class="meta-item">
                    <div class="meta-label">Active Document Index Version</div>
                    <div class="meta-value">
                        <strong>Version v<?= e($details['active_index']['version_number']) ?></strong>
                        <div class="form-help"><?= e($details['active_index']['change_reason']) ?></div>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <?php if ($hasOpenDisc): ?>
        <section class="panel" aria-labelledby="open-disc-title" style="border-color: var(--color-danger);">
            <div class="panel-header">
                <h2 class="panel-title" id="open-disc-title">Unresolved Verification Discrepancies (<?= e($details['open_discrepancy_count']) ?>)</h2>
                <span class="badge badge-warning">COMPLETION BLOCKED UNTIL RESOLVED</span>
            </div>
            <div class="panel-body">
                <?php foreach ($details['discrepancies'] as $disc): ?>
                    <?php if (($disc['resolution_status'] ?? '') !== 'OPEN') { continue; } ?>
                    <div class="alert alert-warning" style="margin-bottom: 12px;">
                        <p style="margin: 0 0 6px;">
                            <strong><?= e($disc['category_label']) ?></strong>
                            <?php if (!empty($disc['document_reference'])): ?>
                                &mdash; <span class="mono"><?= e($disc['document_reference']) ?></span> (<?= e($disc['document_title']) ?>)
                            <?php else: ?>
                                &mdash; Bundle Level
                            <?php endif; ?>
                        </p>
                        <p style="margin: 0 0 8px;"><?= e($disc['discrepancy_remarks']) ?></p>
                        <p class="form-help" style="margin: 0 0 10px;">
                            Recorded by <?= e($disc['recorded_by_name']) ?> on <span class="mono"><?= e(CustodyService::formatKolkata((string) $disc['recorded_at'])) ?></span>
                        </p>
                        <form method="post" action="/scrutiny/verify.php" class="filter-bar" style="margin: 0;">
                            <?= SessionManager::csrfField() ?>
                            <input type="hidden" name="submission_token" value="<?= e($_SESSION['jt_scrutiny_verify_sub_token']) ?>">
                            <input type="hidden" name="bundle_id" value="<?= e($details['bundle_id']) ?>">
                            <input type="hidden" name="discrepancy_id" value="<?= e($disc['discrepancy_id']) ?>">
                            <input type="hidden" name="action" value="resolve_discrepancy">
                            <div class="form-field" style="flex: 1 1 280px;">
                                <label class="form-label" for="res_notes_<?= e($disc['discrepancy_id']) ?>">Resolution Notes <span class="form-required">*</span></label>
                                <input class="form-input" type="text" id="res_notes_<?= e($disc['discrepancy_id']) ?>" name="resolution_notes" required maxlength="1000"
                                       placeholder="Describe physical/authorised resolution completed...">
                            </div>
                            <button type="submit" class="btn btn-secondary btn-sm">Resolve Discrepancy</button>
                        </form>
                    </div>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endif; ?>

    <section class="panel" aria-labelledby="verify-docs-form-title">
        <div class="panel-header">
            <h2 class="panel-title" id="verify-docs-form-title">Physical Document Verification &amp; Permanent Case Number Assignment</h2>
            <span class="badge badge-navy"><?= e(count($details['documents'])) ?> Documents</span>
        </div>
        <div class="panel-body">
            <form method="post" action="/scrutiny/verify.php" id="jt-scrutiny-verify-form">
                <?= SessionManager::csrfField() ?>
                <input type="hidden" name="submission_token" value="<?= e($_SESSION['jt_scrutiny_verify_sub_token']) ?>">
                <input type="hidden" name="bundle_id" value="<?= e($details['bundle_id']) ?>">
                <input type="hidden" name="index_version_id" value="<?= e($details['active_index']['index_version_id']) ?>">
                <input type="hidden" name="action" value="verify_and_assign">

                <div class="table-responsive" style="margin-bottom: 18px;">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>S.No</th>
                                <th>Document Ref</th>
                                <th>Document Type</th>
                                <th>Document Name</th>
                                <th>Pages</th>
                                <th>Presence</th>
                                <th>Physically Verified</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($details['documents'] as $doc): ?>
                                <?php $isChecked = in_array((int) $doc['document_id'], $postedCheckedIds, true); ?>
                                <tr>
                                    <td class="mono"><?= e($doc['sequence_no']) ?></td>
                                    <td class="mono"><?= e($doc['document_reference']) ?></td>
                                    <td><?= e($doc['document_type_name']) ?></td>
                                    <td><strong><?= e($doc['document_title']) ?></strong></td>
                                    <td class="mono"><?= e($doc['page_count'] ?? '—') ?></td>
                                    <td>
                                        <span class="badge <?= $doc['is_physically_present'] ? 'badge-active' : 'badge-warning' ?>">
                                            <?= e($doc['physical_presence_status']) ?>
                                        </span>
                                    </td>
                                    <td>
                                        <label style="display: inline-flex; align-items: center; gap: 6px; cursor: pointer;">
                                            <input type="checkbox"
                                                   name="verified_document_ids[]"
                                                   value="<?= e($doc['document_id']) ?>"
                                                   <?= $isChecked ? 'checked' : '' ?>>
                                            <span>Verified</span>
                                        </label>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <div class="form-grid" style="margin-bottom: 16px;">
                    <div class="form-field">
                        <label class="form-label" for="permanent_case_number">Permanent Case Number <span class="form-required">*</span></label>
                        <input class="form-input mono" type="text" id="permanent_case_number" name="permanent_case_number"
                               required maxlength="80" value="<?= e($postedPermNumber) ?>"
                               placeholder="Enter court Permanent Case Number...">
                        <span class="form-help">Assigned once during initial Scrutiny. Must be unique within the originating court.</span>
                    </div>

                    <div class="form-field">
                        <label class="form-label" for="scrutiny_remarks">Verification Remarks (Optional)</label>
                        <input class="form-input" type="text" id="scrutiny_remarks" name="scrutiny_remarks"
                               maxlength="1000" value="<?= e($postedRemarks) ?>"
                               placeholder="Optional scrutiny verification notes...">
                    </div>
                </div>

                <div class="table-actions">
                    <button type="submit" class="btn btn-primary" <?= $hasOpenDisc ? 'disabled' : '' ?>>
                        Verify &amp; Assign Permanent Case Number
                    </button>
                    <a class="btn btn-secondary" href="/scrutiny/pending.php">Cancel</a>
                </div>
                <?php if ($hasOpenDisc): ?>
                    <p class="form-help" style="margin-top: 8px; color: var(--color-danger);">
                        Resolve all open discrepancies above before completing verification and assigning the Permanent Case Number.
                    </p>
                <?php endif; ?>
            </form>
        </div>
    </section>

    <details class="panel">
        <summary class="panel-header" style="cursor: pointer;">
            <span class="panel-title">Optional: Report Physical Verification Discrepancy</span>
            <span class="badge badge-gold">DISCREPANCY REPORTING</span>
        </summary>
        <div class="panel-body">
            <p class="form-help" style="margin-top: 0; margin-bottom: 12px;">
                Use this only if physical inspection reveals a missing, incorrect, or mismatched document. Recording an unresolved discrepancy pauses permanent case number assignment until resolved.
            </p>
            <form method="post" action="/scrutiny/verify.php" id="jt-scrutiny-discrepancy-form">
                <?= SessionManager::csrfField() ?>
                <input type="hidden" name="submission_token" value="<?= e($_SESSION['jt_scrutiny_verify_sub_token']) ?>">
                <input type="hidden" name="bundle_id" value="<?= e($details['bundle_id']) ?>">
                <input type="hidden" name="action" value="record_discrepancy">

                <div class="form-grid" style="margin-bottom: 14px;">
                    <div class="form-field">
                        <label class="form-label" for="discrepancy_category">Discrepancy Category <span class="form-required">*</span></label>
                        <select class="form-select" id="discrepancy_category" name="discrepancy_category" required>
                            <?php foreach (ScrutinyService::DISCREPANCY_CATEGORIES as $catCode => $catLabel): ?>
                                <option value="<?= e($catCode) ?>"><?= e($catLabel) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="form-field">
                        <label class="form-label" for="disc_document_id">Affected Document (Optional)</label>
                        <select class="form-select" id="disc_document_id" name="document_id">
                            <option value="">Bundle-Level / Multiple Documents</option>
                            <?php foreach ($details['documents'] as $doc): ?>
                                <option value="<?= e($doc['document_id']) ?>">
                                    <?= e($doc['document_reference']) ?> &mdash; <?= e($doc['document_title']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="form-field form-field-full">
                        <label class="form-label" for="discrepancy_remarks">Discrepancy Details / Remarks <span class="form-required">*</span></label>
                        <textarea class="form-textarea" id="discrepancy_remarks" name="discrepancy_remarks" rows="2" required maxlength="1000"
                                  placeholder="Describe the missing/mismatched document or discrepancy found during physical scrutiny..."></textarea>
                    </div>
                </div>

                <button type="submit" class="btn btn-secondary">Record Discrepancy</button>
            </form>
        </div>
    </details>

    <?php if (count($details['discrepancies']) > 0): ?>
        <section class="panel" aria-labelledby="disc-history-title">
            <div class="panel-header">
                <h2 class="panel-title" id="disc-history-title">Discrepancy History (<?= e(count($details['discrepancies'])) ?>)</h2>
            </div>
            <div class="panel-body">
                <div class="table-responsive">
                    <table class="data-table">
                        <thead>
                            <tr><th>Category</th><th>Affected Document</th><th>Remarks</th><th>Recorded</th><th>Resolution</th></tr>
                        </thead>
                        <tbody>
                            <?php foreach ($details['discrepancies'] as $dItem): ?>
                                <tr>
                                    <td><strong><?= e($dItem['category_label']) ?></strong></td>
                                    <td><?= !empty($dItem['document_reference']) ? e($dItem['document_reference'] . ' — ' . $dItem['document_title']) : 'Bundle Level' ?></td>
                                    <td><?= e($dItem['discrepancy_remarks']) ?></td>
                                    <td>
                                        <?= e($dItem['recorded_by_name']) ?>
                                        <div class="form-help mono"><?= e(CustodyService::formatKolkata((string) $dItem['recorded_at'])) ?></div>
                                    </td>
                                    <td>
                                        <span class="badge <?= $dItem['resolution_status'] === 'RESOLVED' ? 'badge-active' : 'badge-warning' ?>">
                                            <?= e($dItem['resolution_status']) ?>
                                        </span>
                                        <?php if (!empty($dItem['resolution_notes'])): ?>
                                            <div class="form-help"><?= e($dItem['resolution_notes']) ?></div>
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
<?php else: ?>
    <section class="panel">
        <div class="panel-body">
            <div class="table-actions">
                <a class="btn btn-secondary" href="/scrutiny/pending.php">Return to Pending Scrutiny</a>
                <a class="btn btn-secondary" href="/scrutiny/completed.php">View Completed Scrutiny</a>
            </div>
        </div>
    </section>
<?php endif; ?>
<?php
WorkspaceLayout::end();

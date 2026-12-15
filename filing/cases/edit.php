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
require_once dirname(__DIR__, 2) . '/includes/workspace/WorkspaceNav.php';
require_once dirname(__DIR__, 2) . '/includes/layout/WorkspaceLayout.php';

jt_send_security_headers();
$pdo = jt_db();
$authUser = AccessControl::requireActiveWorkspace($pdo, 'COMMON_FILING_STAFF', 'COMMON_FILING');
AccessControl::requirePermission($pdo, $authUser, 'CASE_REGISTER_TEMPORARY');
AccessControl::requirePermission($pdo, $authUser, 'BUNDLE_MANAGE');
AccessControl::requirePermission($pdo, $authUser, 'DOCUMENT_MANAGE');

$active = $authUser['active_assignment'];
$cfSectionId = (int) $active['section_id'];
$caseId = Validator::validateOptionalPositiveInt($_GET['id'] ?? $_POST['case_id'] ?? null, 'Case ID') ?? 0;

$details = $caseId > 0 ? CaseRegistrationService::getRegisteredCaseDetails($pdo, $cfSectionId, $caseId) : null;
if ($details === null) {
    AccessControl::renderForbiddenPage($authUser);
}

$case = $details['case'];
$bundle = $details['bundle'];
$activeCourts = CaseRegistrationService::listActiveCourtsWithSealing($pdo);
$docTypes = CaseRegistrationService::listActiveDocumentTypes($pdo);

$error = '';
$correctionReason = (string) ($_POST['correction_reason'] ?? '');
$formValues = [
    'case_type'                   => (string) ($_POST['case_type'] ?? $case['case_type']),
    'filing_date'                 => (string) ($_POST['filing_date'] ?? $case['filing_date']),
    'case_title'                  => (string) ($_POST['case_title'] ?? $case['case_title']),
    'party_summary'               => (string) ($_POST['party_summary'] ?? ($case['party_summary'] ?? '')),
    'registration_remarks'        => (string) ($_POST['registration_remarks'] ?? ($case['registration_remarks'] ?? '')),
    'court_id'                    => (string) ($_POST['court_id'] ?? $case['original_court_id']),
    'intended_sealing_section_id' => (string) ($_POST['intended_sealing_section_id'] ?? ($case['intended_sealing_section_id'] ?? '')),
    'bundle_description'          => (string) ($_POST['bundle_description'] ?? ($bundle['bundle_description'] ?? '')),
];

$draftDocs = $_POST['documents'] ?? array_map(static fn (array $d): array => [
    'document_id'          => (string) $d['document_id'],
    'document_type_id'     => (string) $d['document_type_id'],
    'document_title'       => (string) $d['document_title'],
    'page_count'           => $d['page_count'] !== null ? (string) $d['page_count'] : '',
    'bundle_order_index'   => (string) $d['bundle_order_index'],
    'document_description' => (string) ($d['document_description'] ?? ''),
], $details['documents']);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    AccessControl::verifyCsrfOrAbort();
    try {
        $newVer = CaseRegistrationService::correctRegistration($pdo, $authUser, $caseId, $_POST, $draftDocs, jt_client_ip());
        SessionManager::setFlash(
            'success',
            'Registration corrected atomically. Document Index Version v' . $newVer . ' created and prior index history preserved.'
        );
        jt_redirect('/filing/cases/view.php?id=' . $caseId);
    } catch (Throwable $e) {
        $error = $e instanceof InvalidArgumentException || $e instanceof RuntimeException
            ? $e->getMessage()
            : 'Unable to apply registration correction.';
    }
}

WorkspaceLayout::begin('Correct Registration: ' . $case['temporary_case_number'], 'cases', $authUser, WorkspaceNav::filingNav($authUser), [
    ['label' => 'Registered Cases', 'href' => '/filing/cases/index.php'],
    ['label' => $case['temporary_case_number'], 'href' => '/filing/cases/view.php?id=' . $caseId],
    ['label' => 'Correct Registration', 'href' => null],
]);
?>
<div class="page-header">
    <div>
        <h1 class="page-title">Pre-Dispatch Registration Correction: <?= e($case['temporary_case_number']) ?></h1>
        <p class="page-subtitle">
            Controlled correction while bundle remains in Common Filing pre-dispatch custody. Prior document index versions and audit history are preserved.
        </p>
    </div>
    <a class="btn btn-secondary btn-sm" href="/filing/cases/view.php?id=<?= e($caseId) ?>">&larr; Back to Case Details</a>
</div>

<?php if ($error !== ''): ?>
    <div class="alert alert-error" role="alert"><?= e($error) ?></div>
<?php endif; ?>

<?php if (!$details['can_correct']): ?>
    <div class="alert alert-error" role="alert">
        This registration is locked against Common Filing edits because dispatch movements exist, custody moved out of Common Filing, or a permanent case number was already assigned.
    </div>
<?php else: ?>
    <div class="alert alert-warning">
        <strong>Provisional Identifier Policy:</strong> Immutable internal IDs (<span class="mono">case_id #<?= e($case['case_id']) ?></span>, <span class="mono">bundle_id #<?= e($bundle['bundle_id']) ?></span>), Temporary Case Number (<span class="mono"><?= e($case['temporary_case_number']) ?></span>), and Bundle Reference (<span class="mono"><?= e($bundle['bundle_reference_number']) ?></span>) remain locked against arbitrary overwriting pending official renumbering procedures, and registered documents cannot be hard-deleted.
    </div>

    <form method="post" action="/filing/cases/edit.php?id=<?= e($caseId) ?>" data-filing-form>
        <?= SessionManager::csrfField() ?>
        <input type="hidden" name="case_id" value="<?= e($caseId) ?>">

        <section class="panel" aria-labelledby="corr-reason-title">
            <div class="panel-header">
                <h2 class="panel-title" id="corr-reason-title">Authorised Correction Justification</h2>
            </div>
            <div class="panel-body">
                <div class="form-field form-field-full">
                    <label class="form-label" for="correction_reason">Correction Reason <span class="form-required">*</span></label>
                    <input class="form-input" type="text" id="correction_reason" name="correction_reason"
                           minlength="3" maxlength="255" required value="<?= e($correctionReason) ?>"
                           placeholder="State why the pre-dispatch registration or document index is being revised">
                </div>
            </div>
        </section>

        <section class="panel" aria-labelledby="corr-case-title">
            <div class="panel-header">
                <h2 class="panel-title" id="corr-case-title">Case &amp; Destination Allocation</h2>
            </div>
            <div class="panel-body">
                <div class="form-grid">
                    <div class="form-field">
                        <label class="form-label">Temporary Case Number (Locked)</label>
                        <input class="form-input mono" type="text" readonly value="<?= e($case['temporary_case_number']) ?>">
                    </div>

                    <div class="form-field">
                        <label class="form-label">Bundle Reference Number (Locked)</label>
                        <input class="form-input mono" type="text" readonly value="<?= e($bundle['bundle_reference_number']) ?>">
                    </div>

                    <div class="form-field">
                        <label class="form-label" for="case_type">Case Type <span class="form-required">*</span></label>
                        <select class="form-select" id="case_type" name="case_type" required>
                            <?php foreach (CaseRegistrationService::SUPPORTED_CASE_TYPES as $code => $label): ?>
                                <option value="<?= e($code) ?>" <?= $formValues['case_type'] === $code ? 'selected' : '' ?>><?= e($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="form-field">
                        <label class="form-label" for="filing_date">Filing Date (IST) <span class="form-required">*</span></label>
                        <input class="form-input mono" type="date" id="filing_date" name="filing_date"
                               max="<?= e(CaseRegistrationService::todayKolkata()) ?>" required value="<?= e($formValues['filing_date']) ?>">
                    </div>

                    <div class="form-field">
                        <label class="form-label" for="court_id">Intended Destination Court <span class="form-required">*</span></label>
                        <select class="form-select" id="court_id" name="court_id" required>
                            <option value="">Select Active Destination Court</option>
                            <?php foreach ($activeCourts as $c): ?>
                                <?php $sealingJson = json_encode($c['sealing_sections'], JSON_UNESCAPED_UNICODE); ?>
                                <option value="<?= e($c['court_id']) ?>"
                                        data-sealing-sections="<?= e($sealingJson !== false ? $sealingJson : '[]') ?>"
                                        <?= $formValues['court_id'] === (string) $c['court_id'] ? 'selected' : '' ?>>
                                    <?= e($c['court_name']) ?> (<?= e($c['court_code']) ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="form-field">
                        <label class="form-label" for="intended_sealing_section_id">Destination Sealing Section <span class="form-required">*</span></label>
                        <select class="form-select" id="intended_sealing_section_id" name="intended_sealing_section_id"
                                data-initial-sealing="<?= e($formValues['intended_sealing_section_id']) ?>" required>
                            <option value="">Select a destination court first</option>
                        </select>
                        <span class="form-help" id="sealing-help-text"></span>
                    </div>

                    <div class="form-field form-field-full">
                        <label class="form-label" for="case_title">Case Subject / Description <span class="form-required">*</span></label>
                        <input class="form-input" type="text" id="case_title" name="case_title" maxlength="255" required value="<?= e($formValues['case_title']) ?>">
                    </div>

                    <div class="form-field">
                        <label class="form-label" for="party_summary">Party Information (Optional)</label>
                        <input class="form-input" type="text" id="party_summary" name="party_summary" maxlength="255" value="<?= e($formValues['party_summary']) ?>">
                    </div>

                    <div class="form-field">
                        <label class="form-label" for="bundle_description">Bundle Description (Optional)</label>
                        <input class="form-input" type="text" id="bundle_description" name="bundle_description" maxlength="2000" value="<?= e($formValues['bundle_description']) ?>">
                    </div>

                    <div class="form-field form-field-full">
                        <label class="form-label" for="registration_remarks">Registration Remarks (Optional)</label>
                        <textarea class="form-textarea" id="registration_remarks" name="registration_remarks" rows="2" maxlength="2000"><?= e($formValues['registration_remarks']) ?></textarea>
                    </div>
                </div>
                <div class="alert alert-error" id="sealing-status-alert" role="alert" hidden style="margin-top: 12px; margin-bottom: 0;"></div>
            </div>
        </section>

        <section class="panel" aria-labelledby="corr-docs-title">
            <div class="panel-header">
                <h2 class="panel-title" id="corr-docs-title">Documents &amp; Next Index Revision</h2>
                <button type="button" class="btn btn-secondary btn-sm" id="add-document-btn">+ Add Document</button>
            </div>
            <div class="panel-body">
                <div class="table-responsive">
                    <table class="data-table doc-entry-table">
                        <thead>
                            <tr>
                                <th>S.No</th>
                                <th>Order</th>
                                <th>Document Type</th>
                                <th>Document Name / Title</th>
                                <th>Pages</th>
                                <th>Description</th>
                                <th>Action</th>
                            </tr>
                        </thead>
                        <tbody id="documents-tbody">
                            <?php foreach ($draftDocs as $idx => $docRow): ?>
                                <?php $isExisting = !empty($docRow['document_id']); ?>
                                <tr data-doc-row data-existing-doc="<?= $isExisting ? '1' : '0' ?>">
                                    <td class="mono" data-doc-serial><?= e($idx + 1) ?></td>
                                    <td>
                                        <?php if ($isExisting): ?>
                                            <input type="hidden" data-field="document_id" name="documents[<?= e($idx) ?>][document_id]" value="<?= e($docRow['document_id']) ?>">
                                        <?php endif; ?>
                                        <input class="form-input doc-order-input mono" type="number" min="1" max="10000" required
                                               data-field="bundle_order_index" name="documents[<?= e($idx) ?>][bundle_order_index]"
                                               value="<?= e($docRow['bundle_order_index'] ?? ($idx + 1)) ?>" aria-label="Bundle Order">
                                    </td>
                                    <td>
                                        <select class="form-select" required data-field="document_type_id"
                                                name="documents[<?= e($idx) ?>][document_type_id]" aria-label="Document Type">
                                            <option value="">Select Type</option>
                                            <?php foreach ($docTypes as $dt): ?>
                                                <option value="<?= e($dt['document_type_id']) ?>"
                                                    <?= (string) ($docRow['document_type_id'] ?? '') === (string) $dt['document_type_id'] ? 'selected' : '' ?>>
                                                    <?= e($dt['type_name']) ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </td>
                                    <td>
                                        <input class="form-input" type="text" maxlength="255" required
                                               data-field="document_title" name="documents[<?= e($idx) ?>][document_title]"
                                               value="<?= e($docRow['document_title'] ?? '') ?>" aria-label="Document Title">
                                    </td>
                                    <td>
                                        <input class="form-input doc-pages-input mono" type="number" min="1" max="100000"
                                               data-field="page_count" name="documents[<?= e($idx) ?>][page_count]"
                                               value="<?= e($docRow['page_count'] ?? '') ?>" aria-label="Page Count">
                                    </td>
                                    <td>
                                        <input class="form-input" type="text" maxlength="1000"
                                               data-field="document_description" name="documents[<?= e($idx) ?>][document_description]"
                                               value="<?= e($docRow['document_description'] ?? '') ?>" aria-label="Document Description">
                                    </td>
                                    <td>
                                        <?php if ($isExisting): ?>
                                            <span class="form-help mono">Doc #<?= e($docRow['document_id']) ?> (Locked)</span>
                                        <?php else: ?>
                                            <button type="button" class="btn btn-danger-outline btn-sm" data-remove-doc>Remove Draft</button>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <div style="margin-top: 16px;">
                    <label>
                        <input type="checkbox" id="confirm_registration_accuracy" name="confirm_correction" value="1" required>
                        Confirm pre-dispatch correction (creates a new active Document Index version while preserving all prior versions and audit records).
                    </label>
                </div>

                <div class="table-actions" style="margin-top: 14px;">
                    <button type="submit" class="btn btn-gold" id="final-submit-btn">Save Correction &amp; Create New Index Version</button>
                    <a class="btn btn-secondary" href="/filing/cases/view.php?id=<?= e($caseId) ?>">Cancel</a>
                </div>
            </div>
        </section>

        <template id="document-row-template">
            <tr data-doc-row data-existing-doc="0">
                <td class="mono" data-doc-serial>1</td>
                <td>
                    <input class="form-input doc-order-input mono" type="number" min="1" max="10000" required
                           data-field="bundle_order_index" value="1" aria-label="Bundle Order">
                </td>
                <td>
                    <select class="form-select" required data-field="document_type_id" aria-label="Document Type">
                        <option value="">Select Type</option>
                        <?php foreach ($docTypes as $dt): ?>
                            <option value="<?= e($dt['document_type_id']) ?>"><?= e($dt['type_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </td>
                <td>
                    <input class="form-input" type="text" maxlength="255" required data-field="document_title"
                           placeholder="Document name" aria-label="Document Title">
                </td>
                <td>
                    <input class="form-input doc-pages-input mono" type="number" min="1" max="100000"
                           data-field="page_count" placeholder="Optional" aria-label="Page Count">
                </td>
                <td>
                    <input class="form-input" type="text" maxlength="1000" data-field="document_description"
                           placeholder="Optional notes" aria-label="Document Description">
                </td>
                <td>
                    <button type="button" class="btn btn-danger-outline btn-sm" data-remove-doc>Remove Draft</button>
                </td>
            </tr>
        </template>
    </form>
<?php endif; ?>
<?php
WorkspaceLayout::end();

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
$activeCourts = CaseRegistrationService::listActiveCourtsWithSealing($pdo);
$docTypes = CaseRegistrationService::listActiveDocumentTypes($pdo);

if (empty($_SESSION['jt_case_form_token'])) {
    $_SESSION['jt_case_form_token'] = bin2hex(random_bytes(24));
}

$error = '';
$formValues = [
    'temporary_case_number'       => (string) ($_POST['temporary_case_number'] ?? ''),
    'case_type'                   => (string) ($_POST['case_type'] ?? 'CIVIL'),
    'filing_date'                 => (string) ($_POST['filing_date'] ?? CaseRegistrationService::todayKolkata()),
    'case_title'                  => (string) ($_POST['case_title'] ?? ''),
    'party_summary'               => (string) ($_POST['party_summary'] ?? ''),
    'registration_remarks'        => (string) ($_POST['registration_remarks'] ?? ''),
    'court_id'                    => (string) ($_POST['court_id'] ?? ''),
    'intended_sealing_section_id' => (string) ($_POST['intended_sealing_section_id'] ?? ''),
    'bundle_reference_number'     => (string) ($_POST['bundle_reference_number'] ?? ''),
    'bundle_description'          => (string) ($_POST['bundle_description'] ?? ''),
];

$draftDocs = $_POST['documents'] ?? [
    ['document_type_id' => '', 'document_title' => '', 'page_count' => '', 'bundle_order_index' => '1', 'document_description' => ''],
];
if (!is_array($draftDocs) || count($draftDocs) === 0) {
    $draftDocs = [
        ['document_type_id' => '', 'document_title' => '', 'page_count' => '', 'bundle_order_index' => '1', 'document_description' => ''],
    ];
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    AccessControl::verifyCsrfOrAbort();
    try {
        $postedSubToken = (string) ($_POST['submission_token'] ?? '');
        if (!hash_equals((string) $_SESSION['jt_case_form_token'], $postedSubToken)) {
            throw new RuntimeException('Duplicate or stale registration submission detected. Please verify Registered Cases before resubmitting.', 409);
        }

        $result = CaseRegistrationService::registerCase($pdo, $authUser, $_POST, $draftDocs, jt_client_ip());
        $_SESSION['jt_case_form_token'] = bin2hex(random_bytes(24));

        SessionManager::setFlash(
            'success',
            'Case "' . $result['temporary_case_number'] . '", Physical Bundle "' . $result['bundle_reference_number'] . '", and ' . count($result['document_ids']) . ' document(s) registered cleanly. Initial custody remains with Common Filing Section (QR generation pending Phase 06).'
        );
        jt_redirect('/filing/cases/view.php?id=' . $result['case_id']);
    } catch (Throwable $e) {
        $error = $e instanceof InvalidArgumentException || $e instanceof RuntimeException
            ? $e->getMessage()
            : 'Unable to complete case registration. Verify all entered fields and try again.';
    }
}

WorkspaceLayout::begin('Register New Case', 'cases_create', $authUser, WorkspaceNav::filingNav($authUser), [
    ['label' => 'Registered Cases', 'href' => '/filing/cases/index.php'],
    ['label' => 'Register New Case', 'href' => null],
]);
?>
<div class="page-header">
    <div>
        <h1 class="page-title">New Case, Physical Bundle &amp; Document Registration</h1>
        <p class="page-subtitle">
            Record temporary filing details, allocate an active destination court &amp; Sealing Section, register the initial physical bundle, and create Document Index Version 1.
        </p>
    </div>
    <a class="btn btn-secondary btn-sm" href="/filing/cases/index.php">&larr; Registered Cases</a>
</div>

<?php if ($error !== ''): ?>
    <div class="alert alert-error" role="alert"><?= e($error) ?></div>
<?php endif; ?>

<div class="alert alert-warning">
    <strong>Provisional Common Filing Rules:</strong> Enter the Temporary Case Number and Bundle Reference manually (official Salem District Judiciary numbering format and mandatory party schema fields await court confirmation). Permanent case numbers are assigned later by Scrutiny; QR generation occurs in Phase 06.
</div>

<form method="post" action="/filing/cases/create.php" data-filing-form>
    <?= SessionManager::csrfField() ?>
    <input type="hidden" name="submission_token" value="<?= e($_SESSION['jt_case_form_token']) ?>">

    <section class="panel" aria-labelledby="sec-basic-info">
        <div class="panel-header">
            <h2 class="panel-title" id="sec-basic-info">A. Basic Case Information</h2>
            <span class="badge badge-navy">PERMANENT NUMBER: NOT ASSIGNED</span>
        </div>
        <div class="panel-body">
            <div class="form-grid">
                <div class="form-field">
                    <label class="form-label" for="temporary_case_number">Temporary Case Number <span class="form-required">*</span></label>
                    <input class="form-input mono" type="text" id="temporary_case_number" name="temporary_case_number"
                           maxlength="80" required value="<?= e($formValues['temporary_case_number']) ?>"
                           placeholder="e.g. TMP/2026/CF-001">
                    <span class="form-help">Manual temporary filing identifier (3–80 chars: A–Z, 0–9, /, -, _). Must be unique.</span>
                </div>

                <div class="form-field">
                    <label class="form-label" for="case_type">Case Type <span class="form-required">*</span></label>
                    <select class="form-select" id="case_type" name="case_type" required>
                        <?php foreach (CaseRegistrationService::SUPPORTED_CASE_TYPES as $code => $label): ?>
                            <option value="<?= e($code) ?>" <?= $formValues['case_type'] === $code ? 'selected' : '' ?>>
                                <?= e($label) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-field">
                    <label class="form-label" for="filing_date">Filing Date (IST) <span class="form-required">*</span></label>
                    <input class="form-input mono" type="date" id="filing_date" name="filing_date"
                           max="<?= e(CaseRegistrationService::todayKolkata()) ?>"
                           required value="<?= e($formValues['filing_date']) ?>">
                </div>

                <div class="form-field">
                    <label class="form-label" for="party_summary">Party Information (Optional Summary)</label>
                    <input class="form-input" type="text" id="party_summary" name="party_summary"
                           maxlength="255" value="<?= e($formValues['party_summary']) ?>"
                           placeholder="e.g. Petitioner vs. Respondent (pending court field confirmation)">
                </div>

                <div class="form-field form-field-full">
                    <label class="form-label" for="case_title">Case Subject / Description <span class="form-required">*</span></label>
                    <input class="form-input" type="text" id="case_title" name="case_title"
                           maxlength="255" required value="<?= e($formValues['case_title']) ?>"
                           placeholder="Brief subject or cause of filing as recorded on intake register">
                </div>

                <div class="form-field form-field-full">
                    <label class="form-label" for="registration_remarks">Registration Remarks (Optional)</label>
                    <textarea class="form-textarea" id="registration_remarks" name="registration_remarks" rows="2" maxlength="2000"
                              placeholder="Optional intake remarks recorded by Common Filing Staff"><?= e($formValues['registration_remarks']) ?></textarea>
                </div>
            </div>
        </div>
    </section>

    <section class="panel" aria-labelledby="sec-destination-court">
        <div class="panel-header">
            <h2 class="panel-title" id="sec-destination-court">B. Destination Court Allocation</h2>
            <span class="badge badge-gold">PHYSICAL CUSTODY STAYS IN COMMON FILING</span>
        </div>
        <div class="panel-body">
            <?php if (count($activeCourts) === 0): ?>
                <div class="alert alert-error">
                    No active courts are configured. Ask Super Administration to configure courts and Sealing Sections first.
                </div>
            <?php endif; ?>

            <div class="form-grid">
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
                    <span class="form-help" id="sealing-help-text">
                        The selected court&rsquo;s active Sealing Section is allocated as the intended initial destination.
                    </span>
                </div>
            </div>

            <div class="alert alert-error" id="sealing-status-alert" role="alert" hidden style="margin-top: 12px; margin-bottom: 0;"></div>
        </div>
    </section>

    <section class="panel" aria-labelledby="sec-bundle-info">
        <div class="panel-header">
            <h2 class="panel-title" id="sec-bundle-info">C. Physical Bundle Information (Volume 1)</h2>
            <span class="badge badge-navy">QR GENERATION: PENDING (PHASE 06)</span>
        </div>
        <div class="panel-body">
            <div class="form-grid">
                <div class="form-field">
                    <label class="form-label" for="bundle_reference_number">Bundle Reference Number <span class="form-required">*</span></label>
                    <input class="form-input mono" type="text" id="bundle_reference_number" name="bundle_reference_number"
                           maxlength="100" required value="<?= e($formValues['bundle_reference_number']) ?>"
                           placeholder="e.g. BND-2026-CF-001">
                    <span class="form-help">Unique physical bundle reference (Volume 1).</span>
                </div>

                <div class="form-field">
                    <label class="form-label">Initial Physical Custody</label>
                    <input class="form-input" type="text" readonly
                           value="Common Filing Section<?= !empty($active['table_name']) ? ' (' . e($active['table_name']) . ')' : '' ?> — Status: REGISTERED">
                    <span class="form-help">Selecting a destination court does not dispatch or transfer physical custody.</span>
                </div>

                <div class="form-field form-field-full">
                    <label class="form-label" for="bundle_description">Bundle Description / Physical Condition Notes (Optional)</label>
                    <textarea class="form-textarea" id="bundle_description" name="bundle_description" rows="2" maxlength="2000"
                              placeholder="Optional physical bundle wrapper or packaging notes"><?= e($formValues['bundle_description']) ?></textarea>
                </div>
            </div>
        </div>
    </section>

    <section class="panel" aria-labelledby="sec-documents-entry">
        <div class="panel-header">
            <h2 class="panel-title" id="sec-documents-entry">D. Individual Physical Documents (Initial Document Index)</h2>
            <button type="button" class="btn btn-secondary btn-sm" id="add-document-btn">+ Add Document</button>
        </div>
        <div class="panel-body">
            <p class="form-help" style="margin-bottom: 12px;">
                Register each physical document enclosed in Volume 1. Individual document QR codes remain pending until Phase 06.
            </p>
            <div class="table-responsive">
                <table class="data-table doc-entry-table">
                    <thead>
                        <tr>
                            <th>S.No</th>
                            <th>Bundle Order <span class="form-required">*</span></th>
                            <th>Document Type <span class="form-required">*</span></th>
                            <th>Document Name / Title <span class="form-required">*</span></th>
                            <th>Pages</th>
                            <th>Description / Remarks</th>
                            <th>Draft Action</th>
                        </tr>
                    </thead>
                    <tbody id="documents-tbody">
                        <?php foreach ($draftDocs as $idx => $docRow): ?>
                            <tr data-doc-row>
                                <td class="mono" data-doc-serial><?= e($idx + 1) ?></td>
                                <td>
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
                                           value="<?= e($docRow['document_title'] ?? '') ?>"
                                           placeholder="Document name" aria-label="Document Title">
                                </td>
                                <td>
                                    <input class="form-input doc-pages-input mono" type="number" min="1" max="100000"
                                           data-field="page_count" name="documents[<?= e($idx) ?>][page_count]"
                                           value="<?= e($docRow['page_count'] ?? '') ?>"
                                           placeholder="Optional" aria-label="Page Count">
                                </td>
                                <td>
                                    <input class="form-input" type="text" maxlength="1000"
                                           data-field="document_description" name="documents[<?= e($idx) ?>][document_description]"
                                           value="<?= e($docRow['document_description'] ?? '') ?>"
                                           placeholder="Optional notes" aria-label="Document Description">
                                </td>
                                <td>
                                    <button type="button" class="btn btn-danger-outline btn-sm" data-remove-doc>Remove Draft</button>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </section>

    <template id="document-row-template">
        <tr data-doc-row>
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

    <section class="panel" aria-labelledby="sec-review-confirm">
        <div class="panel-header">
            <h2 class="panel-title" id="sec-review-confirm">E. Review and Final Registration Confirmation</h2>
            <button type="button" class="btn btn-secondary btn-sm" id="review-draft-btn">Preview Review Summary</button>
        </div>
        <div class="panel-body">
            <div class="review-summary-box" id="review-summary-box" hidden>
                <div class="review-summary-grid">
                    <div><strong>Temporary Case Number:</strong> <span class="mono" id="rev-temp-no"></span></div>
                    <div><strong>Case Type:</strong> <span id="rev-case-type"></span></div>
                    <div><strong>Filing Date:</strong> <span class="mono" id="rev-filing-date"></span></div>
                    <div><strong>Case Subject:</strong> <span id="rev-case-title"></span></div>
                    <div><strong>Party Summary:</strong> <span id="rev-party"></span></div>
                    <div><strong>Intended Destination Court:</strong> <span id="rev-court"></span></div>
                    <div><strong>Intended Sealing Section:</strong> <span id="rev-sealing"></span></div>
                    <div><strong>Bundle Reference:</strong> <span class="mono" id="rev-bundle-ref"></span></div>
                    <div><strong>Bundle Description:</strong> <span id="rev-bundle-desc"></span></div>
                </div>
                <div class="table-responsive">
                    <table class="data-table">
                        <thead><tr><th>#</th><th>Order</th><th>Type</th><th>Document Name</th><th>Pages</th><th>QR Status</th></tr></thead>
                        <tbody id="rev-docs-tbody"></tbody>
                    </table>
                </div>
            </div>

            <div class="form-field-full" style="margin-bottom: 16px;">
                <label>
                    <input type="checkbox" id="confirm_registration_accuracy" name="confirm_registration" value="1" required>
                    I confirm the entered case details, destination Sealing Section, physical bundle, and individual document list are accurate. Initial physical custody remains at Common Filing Section.
                </label>
            </div>

            <div class="table-actions">
                <button type="submit" class="btn btn-primary" id="final-submit-btn" disabled>Confirm &amp; Register Case</button>
                <a class="btn btn-secondary" href="/filing/dashboard.php">Cancel</a>
            </div>
        </div>
    </section>
</form>
<?php
WorkspaceLayout::end();

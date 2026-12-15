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
            <a class="btn btn-gold btn-sm" href="/filing/cases/edit.php?id=<?= e($case['case_id']) ?>">Correct Pre-Dispatch Registration</a>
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
                    <div class="meta-label">Internal Case ID</div>
                    <div class="meta-value mono">#<?= e($case['case_id']) ?></div>
                </div>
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
        <h2 class="panel-title" id="bundle-info-title">Physical Case Bundle Information</h2>
        <span class="badge badge-warning">QR GENERATION: <?= e($bundle['qr_status']) ?> (PHASE 06)</span>
    </div>
    <div class="panel-body">
        <div class="meta-list">
            <div class="meta-item">
                <div class="meta-label">Internal Bundle ID</div>
                <div class="meta-value mono">#<?= e($bundle['bundle_id']) ?></div>
            </div>
            <div class="meta-item">
                <div class="meta-label">Bundle Reference</div>
                <div class="meta-value mono"><?= e($bundle['bundle_reference_number']) ?></div>
            </div>
            <div class="meta-item">
                <div class="meta-label">Volume &amp; Status</div>
                <div class="meta-value">Volume <?= e($bundle['volume_number']) ?> &middot; <?= e($bundle['current_movement_status']) ?></div>
            </div>
            <div class="meta-item">
                <div class="meta-label">Bundle Description</div>
                <div class="meta-value"><?= e($bundle['bundle_description'] ?? '—') ?></div>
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
                        <th>Internal ID</th>
                        <th>Order</th>
                        <th>Document Type</th>
                        <th>Document Name / Title</th>
                        <th>Pages</th>
                        <th>Description</th>
                        <th>Presence Status</th>
                        <th>Individual QR</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($documents as $doc): ?>
                        <tr>
                            <td class="mono">#<?= e($doc['document_id']) ?></td>
                            <td class="mono"><strong><?= e($doc['bundle_order_index']) ?></strong></td>
                            <td><?= e($doc['type_name']) ?></td>
                            <td><strong><?= e($doc['document_title']) ?></strong></td>
                            <td class="mono"><?= e($doc['page_count'] ?? 'N/A') ?></td>
                            <td><?= e($doc['document_description'] ?? '—') ?></td>
                            <td><span class="badge badge-navy"><?= e($doc['physical_presence_status']) ?></span></td>
                            <td><span class="badge badge-warning"><?= e($doc['qr_status']) ?></span></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</section>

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
                        <thead><tr><th>Seq</th><th>Doc ID</th><th>Type</th><th>Title</th><th>Pages</th><th>Notes</th></tr></thead>
                        <tbody>
                            <?php foreach ($ver['entries'] as $ent): ?>
                                <tr>
                                    <td class="mono"><?= e($ent['sequence_no']) ?></td>
                                    <td class="mono">#<?= e($ent['document_id']) ?></td>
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
<?php
WorkspaceLayout::end();

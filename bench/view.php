<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/includes/auth/SessionManager.php';
require_once dirname(__DIR__) . '/includes/validation/Validator.php';
require_once dirname(__DIR__) . '/includes/services/AuditService.php';
require_once dirname(__DIR__) . '/includes/auth/AuthService.php';
require_once dirname(__DIR__) . '/includes/middleware/AccessControl.php';
require_once dirname(__DIR__) . '/includes/services/BenchClerkService.php';
require_once dirname(__DIR__) . '/includes/workspace/WorkspaceNav.php';
require_once dirname(__DIR__) . '/includes/layout/WorkspaceLayout.php';
require_once dirname(__DIR__) . '/includes/layout/AdminLayout.php';

jt_send_security_headers();
$pdo = jt_db();
$authUser = AccessControl::requireAuth($pdo);

$caseId = Validator::validateOptionalPositiveInt($_GET['id'] ?? null, 'Case ID') ?? 0;

try {
    $case = $caseId > 0 ? BenchClerkService::getCaseDetailsForWorkspace($pdo, $authUser, $caseId) : null;
} catch (RuntimeException $e) {
    AccessControl::renderForbiddenPage($authUser);
}

if ($case === null) {
    if (!empty($authUser['user_id'])) {
        AuditService::log(
            $pdo,
            (int) $authUser['user_id'],
            'AUTHORIZATION',
            'BENCH_CLERK_ACCESS_DENIED',
            'cases',
            (string) $caseId,
            null,
            ['result' => 'DENIED_403'],
            jt_client_ip()
        );
    }
    AccessControl::renderForbiddenPage($authUser);
}

$titleLabel = !empty($case['permanent_case_number'])
    ? (string) $case['permanent_case_number']
    : (string) $case['temporary_case_number'];

if (!empty($authUser['is_super_admin'])) {
    AdminLayout::begin('Case Details: ' . $titleLabel, 'cases', $authUser, [
        ['label' => 'Movement History', 'href' => '/movement/history.php'],
        ['label' => $titleLabel, 'href' => null],
    ]);
} else {
    $isBench = BenchClerkService::isBenchClerkAssignment($authUser);
    $breadcrumbs = $isBench
        ? [['label' => 'My Cases', 'href' => '/bench/cases.php'], ['label' => $titleLabel, 'href' => null]]
        : [['label' => 'Movement History', 'href' => '/movement/history.php'], ['label' => $titleLabel, 'href' => null]];
    WorkspaceLayout::begin('Case Details: ' . $titleLabel, $isBench ? 'bench_cases' : 'mv_history', $authUser, WorkspaceNav::navForUser($authUser), $breadcrumbs);
}

$canDispatch = AccessControl::hasPermission($authUser, 'MOVEMENT_DISPATCH') && !empty($case['can_dispatch_now']);
$timeline = $case['movement_timeline'];
$dashHref = WorkspaceContext::dashboardUrlForUser($authUser);
?>
<div class="page-header">
    <div>
        <h1 class="page-title"><?= e($titleLabel) ?> &mdash; <?= e($case['bundle_reference_number']) ?></h1>
        <p class="page-subtitle">
            <?= e($case['case_type_label']) ?> &middot;
            Responsible Court: <?= e($case['responsible_court_name']) ?>
            <?php if ($case['original_court_id'] !== $case['current_court_id']): ?>
                (Originated in <?= e($case['original_court_name']) ?>)
            <?php endif; ?>
        </p>
    </div>
    <div class="table-actions">
        <?php if ($canDispatch): ?>
            <a class="btn btn-primary btn-sm" href="/movement/dispatch.php">Dispatch (QR Scan)</a>
        <?php endif; ?>
        <?php if (BenchClerkService::isBenchClerkAssignment($authUser)): ?>
            <a class="btn btn-secondary btn-sm" href="/bench/cases.php">My Cases</a>
            <a class="btn btn-secondary btn-sm" href="/bench/custody.php">In My Custody</a>
            <a class="btn btn-secondary btn-sm" href="/bench/issues.php">Temporary Issues</a>
        <?php endif; ?>
        <a class="btn btn-secondary btn-sm" href="<?= e($dashHref) ?>">&larr; Dashboard</a>
    </div>
</div>

<div class="two-col-panels">
    <section class="panel" aria-labelledby="bc-case-info-title">
        <div class="panel-header">
            <h2 class="panel-title" id="bc-case-info-title">A. Case &amp; B. Bundle Information</h2>
            <span class="badge badge-navy"><?= e($case['case_status_name']) ?></span>
        </div>
        <div class="panel-body">
            <div class="meta-list">
                <div class="meta-item">
                    <div class="meta-label">Permanent Case Number</div>
                    <div class="meta-value mono"><strong><?= e($case['permanent_case_number'] ?: 'Not Assigned') ?></strong></div>
                </div>
                <div class="meta-item">
                    <div class="meta-label">Historical Temporary Case Number</div>
                    <div class="meta-value mono"><?= e($case['temporary_case_number']) ?></div>
                </div>
                <div class="meta-item">
                    <div class="meta-label">Case Type &amp; Status</div>
                    <div class="meta-value"><?= e($case['case_type_label']) ?> &middot; <?= e($case['case_status_name']) ?></div>
                </div>
                <div class="meta-item">
                    <div class="meta-label">Bundle Reference &amp; QR Status</div>
                    <div class="meta-value">
                        <span class="mono"><?= e($case['bundle_reference_number']) ?></span>
                        &middot;
                        <?= e($case['bundle_qr_status'] === 'ACTIVE' ? ($case['bundle_label_affixed'] ? 'QR Active (Affixed)' : 'QR Active') : 'Pending QR') ?>
                        (<?= e(count($case['documents'])) ?> registered docs)
                    </div>
                </div>
            </div>
        </div>
    </section>

    <section class="panel" aria-labelledby="bc-custody-title">
        <div class="panel-header">
            <h2 class="panel-title" id="bc-custody-title">C. Responsibility &amp; Physical Custody</h2>
            <span class="badge <?= $case['current_movement_status'] === 'RECEIVED' ? 'badge-active' : 'badge-gold' ?>">
                <?= e($case['current_movement_status'] === 'IN_TRANSIT' ? 'IN TRANSIT' : $case['current_movement_status']) ?>
            </span>
        </div>
        <div class="panel-body">
            <div class="meta-list">
                <div class="meta-item">
                    <div class="meta-label">Responsible Court</div>
                    <div class="meta-value"><?= e($case['responsible_court_name']) ?></div>
                </div>
                <div class="meta-item">
                    <div class="meta-label">Responsible Bench Clerk Scope</div>
                    <div class="meta-value"><strong><?= e($case['responsible_bench_label']) ?></strong></div>
                </div>
                <div class="meta-item">
                    <div class="meta-label">Last Verified Physical Custody</div>
                    <div class="meta-value">
                        <?= e($case['custody_label']) ?>
                        <?php if (!empty($case['last_verified_at'])): ?>
                            <div class="form-help mono"><?= e(CustodyService::formatKolkata((string) $case['last_verified_at'])) ?></div>
                        <?php endif; ?>
                    </div>
                </div>
                <?php if (!empty($case['active_movement'])): ?>
                    <div class="meta-item">
                        <div class="meta-label">Active / Intended Destination</div>
                        <div class="meta-value">
                            <strong><?= e($case['active_movement']['destination_label']) ?></strong>
                            <div class="form-help mono"><?= e(CustodyService::formatKolkata((string) $case['active_movement']['dispatched_at'])) ?></div>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </section>
</div>

<section class="panel" aria-labelledby="bc-proc-title">
    <div class="panel-header">
        <h2 class="panel-title" id="bc-proc-title">E. Prior Sealing &amp; Scrutiny Processing History</h2>
        <span class="badge badge-active"><?= e($case['scrutiny_status']) ?></span>
    </div>
    <div class="panel-body">
        <div class="meta-list">
            <div class="meta-item">
                <div class="meta-label">Sealing Section Completion</div>
                <div class="meta-value">
                    <?= e($case['sealing_status'] === 'SEALED' ? 'Sealed' : ($case['sealing_status'] ?? 'Not Applicable')) ?>
                    <?php if (!empty($case['sealed_at'])): ?>
                        <div class="form-help mono"><?= e(CustodyService::formatKolkata((string) $case['sealed_at'])) ?> (<?= e($case['sealed_by_name'] ?? '') ?>)</div>
                    <?php endif; ?>
                </div>
            </div>
            <div class="meta-item">
                <div class="meta-label">Scrutiny &amp; Permanent Number Assignment</div>
                <div class="meta-value">
                    <?php if (!empty($case['scrutiny_verified_at'])): ?>
                        Verified by <?= e($case['scrutiny_verified_by_name'] ?? '') ?> (<span class="mono"><?= e($case['scrutiny_verified_by_username'] ?? '') ?></span>)
                        <div class="form-help mono"><?= e(CustodyService::formatKolkata((string) $case['scrutiny_verified_at'])) ?></div>
                    <?php else: ?>
                        <?= e($case['scrutiny_status']) ?>
                    <?php endif; ?>
                </div>
            </div>
            <?php if (!empty($case['scrutiny_remarks'])): ?>
                <div class="meta-item">
                    <div class="meta-label">Scrutiny Remarks</div>
                    <div class="meta-value"><?= e($case['scrutiny_remarks']) ?></div>
                </div>
            <?php endif; ?>
        </div>
    </div>
</section>

<section class="panel" aria-labelledby="bc-hearings-title">
    <div class="panel-header">
        <h2 class="panel-title" id="bc-hearings-title">E2. Court Hall Hearing Proceedings &amp; Case Outcome (<?= e(count($case['hearings'] ?? [])) ?>)</h2>
        <?php if (!empty($case['is_pending_storage']) && $case['is_pending_storage'] !== 'f'): ?>
            <span class="badge badge-gold">DISPOSED &mdash; PENDING STORAGE</span>
        <?php elseif (!empty($case['latest_hearing_outcome_name'])): ?>
            <span class="badge badge-navy"><?= e($case['latest_hearing_outcome_name']) ?></span>
        <?php endif; ?>
    </div>
    <div class="panel-body">
        <?php if (!empty($case['is_pending_storage']) && $case['is_pending_storage'] !== 'f'): ?>
            <div class="alert alert-warning" role="status">
                <strong>Disposed &mdash; Pending Storage:</strong> Confirmed final disposal recorded on <span class="mono"><?= e($case['disposal_date'] ?? $case['latest_hearing_date'] ?? '') ?></span>. Physical archival / store room placement is handled in a future phase and is not automatically dispatched here.
            </div>
        <?php endif; ?>

        <div class="meta-list" style="margin-bottom: 14px;">
            <div class="meta-item">
                <div class="meta-label">Latest Recorded Outcome</div>
                <div class="meta-value">
                    <?php if (!empty($case['latest_hearing_outcome_name'])): ?>
                        <strong><?= e($case['latest_hearing_outcome_name']) ?></strong> (<?= e($case['latest_hearing_date'] ?? '') ?>)
                    <?php else: ?>
                        No hearing outcome recorded yet
                    <?php endif; ?>
                </div>
            </div>
            <div class="meta-item">
                <div class="meta-label">Next Scheduled Hearing Date</div>
                <div class="meta-value mono">
                    <?php if (!empty($case['next_hearing_date'])): ?>
                        <?= e($case['next_hearing_date']) ?>
                    <?php elseif (!empty($case['next_hearing_date_pending']) && $case['next_hearing_date_pending'] !== 'f'): ?>
                        Pending Fixation
                    <?php else: ?>
                        &mdash;
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <?php if (count($case['hearings'] ?? []) === 0): ?>
            <p class="form-help">No Court Hall hearing proceedings have been recorded for this case yet.</p>
        <?php else: ?>
            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Seq</th>
                            <th>Actual Date</th>
                            <th>Outcome</th>
                            <th>Next Date</th>
                            <th>Order Reference</th>
                            <th>Court Hall</th>
                            <th>Recorded By &amp; Time (IST)</th>
                            <th>Remarks</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($case['hearings'] as $h): ?>
                            <tr>
                                <td class="mono">#<?= e($h['hearing_sequence']) ?></td>
                                <td class="mono"><?= e($h['actual_hearing_date']) ?></td>
                                <td>
                                    <span class="badge <?= !empty($h['is_disposal_confirmed']) && $h['is_disposal_confirmed'] !== 'f' ? 'badge-gold' : 'badge-navy' ?>">
                                        <?= e($h['outcome_name']) ?>
                                    </span>
                                    <?php if (!empty($h['is_disposal_confirmed']) && $h['is_disposal_confirmed'] !== 'f'): ?>
                                        <div class="form-help">Confirmed: <?= e($h['confirmed_disposal_date'] ?? '') ?></div>
                                    <?php endif; ?>
                                </td>
                                <td class="mono">
                                    <?php if (!empty($h['next_hearing_date'])): ?>
                                        <?= e($h['next_hearing_date']) ?>
                                    <?php elseif (!empty($h['next_date_pending']) && $h['next_date_pending'] !== 'f'): ?>
                                        Pending Fixation
                                    <?php else: ?>
                                        &mdash;
                                    <?php endif; ?>
                                </td>
                                <td class="mono"><?= e($h['order_reference'] ?? '—') ?></td>
                                <td><?= e($h['court_hall_label']) ?></td>
                                <td>
                                    <?= e($h['recorded_by_name']) ?> (<span class="mono"><?= e($h['recorded_by_username']) ?></span>)
                                    <div class="form-help mono"><?= e($h['recorded_at_ist']) ?></div>
                                </td>
                                <td><?= e($h['remarks'] ?? '—') ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</section>

<section class="panel" aria-labelledby="bc-docs-title">
    <div class="panel-header">
        <h2 class="panel-title" id="bc-docs-title">D. Registered Individual Documents &amp; Independent Locations (<?= e(count($case['documents'])) ?>)</h2>
    </div>
    <div class="panel-body">
        <div class="table-responsive">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Order</th>
                        <th>Document Ref</th>
                        <th>Document Type</th>
                        <th>Document Name</th>
                        <th>Pages</th>
                        <th>Physical Presence</th>
                        <th>Last Verified Location</th>
                        <th>Movement Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($case['documents'] as $doc): ?>
                        <tr>
                            <td><?= e($doc['bundle_order_index']) ?></td>
                            <td class="mono"><?= e($doc['document_reference']) ?></td>
                            <td><?= e($doc['document_type_name']) ?></td>
                            <td><?= e($doc['document_title']) ?></td>
                            <td><?= e($doc['page_count'] ?? '—') ?></td>
                            <td><span class="badge badge-navy"><?= e($doc['physical_presence_status']) ?></span></td>
                            <td><?= e($doc['custody_label']) ?></td>
                            <td><span class="badge badge-gold"><?= e($doc['current_movement_status']) ?></span></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</section>

<section class="panel" aria-labelledby="bc-temp-title">
    <div class="panel-header">
        <h2 class="panel-title" id="bc-temp-title">F1. Temporary Issue &amp; Confirmed Return History (<?= e(count($case['temporary_issues'])) ?>)</h2>
    </div>
    <div class="panel-body">
        <?php if (count($case['temporary_issues']) === 0): ?>
            <p class="form-help">No temporary bundle issues recorded for this case yet.</p>
        <?php else: ?>
            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Destination</th>
                            <th>Expected Return Scope</th>
                            <th>Issued (IST)</th>
                            <th>Destination Receipt (IST)</th>
                            <th>Returned to Bench Clerk (IST)</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($case['temporary_issues'] as $ti): ?>
                            <tr>
                                <td>
                                    <?= e($ti['destination_label']) ?>
                                    <div class="form-help"><?= e($ti['purpose_name']) ?></div>
                                </td>
                                <td><?= e($ti['expected_return_label']) ?></td>
                                <td class="mono">
                                    <?= e(CustodyService::formatKolkata((string) $ti['issued_at'])) ?>
                                    <div class="form-help"><?= e($ti['issued_by_name']) ?></div>
                                </td>
                                <td class="mono"><?= !empty($ti['destination_received_at']) ? e(CustodyService::formatKolkata((string) $ti['destination_received_at'])) : 'Pending' ?></td>
                                <td class="mono"><?= !empty($ti['returned_at']) ? e(CustodyService::formatKolkata((string) $ti['returned_at'])) : 'Pending' ?></td>
                                <td><span class="badge <?= $ti['issue_status'] === 'RETURNED_TO_BENCH_CLERK' ? 'badge-active' : 'badge-gold' ?>"><?= e($ti['issue_status_label']) ?></span></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</section>

<section class="panel" aria-labelledby="bc-mv-title">
    <div class="panel-header">
        <h2 class="panel-title" id="bc-mv-title">F2. Chronological Bundle &amp; Document Movement Timeline</h2>
        <span class="badge badge-navy"><?= e(count($timeline['bundle_movements'])) ?> bundle events</span>
    </div>
    <div class="panel-body">
        <?php if (count($timeline['bundle_movements']) === 0): ?>
            <p class="form-help">No physical dispatch or receipt events recorded yet.</p>
        <?php else: ?>
            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Route (Sent From &rarr; Sent To)</th>
                            <th>Dispatched By &amp; Time</th>
                            <th>Received By &amp; Time</th>
                            <th>Status</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($timeline['bundle_movements'] as $bm): ?>
                            <tr>
                                <td>
                                    <?= e($bm['source_label'] ?? '—') ?> &rarr; <strong><?= e($bm['destination_label'] ?? '—') ?></strong>
                                    <div class="form-help"><?= e($bm['purpose_name']) ?></div>
                                </td>
                                <td>
                                    <?= e($bm['dispatching_staff_name']) ?>
                                    <div class="form-help mono"><?= e(CustodyService::formatKolkata((string) $bm['dispatched_at'])) ?></div>
                                </td>
                                <td>
                                    <?php if (!empty($bm['received_at'])): ?>
                                        <?= e($bm['receiving_staff_name']) ?>
                                        <div class="form-help mono"><?= e(CustodyService::formatKolkata((string) $bm['received_at'])) ?></div>
                                    <?php else: ?>
                                        <span class="form-help">Pending</span>
                                    <?php endif; ?>
                                </td>
                                <td><span class="badge <?= $bm['movement_status_code'] === 'RECEIVED' ? 'badge-active' : 'badge-gold' ?>"><?= e($bm['movement_status_code']) ?></span></td>
                                <td><a class="btn btn-secondary btn-sm" href="/movement/view.php?id=<?= e($bm['movement_id']) ?>">Movement Details</a></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
        <?php if (count($timeline['document_movements']) > 0): ?>
            <h3 style="margin: 18px 0 10px; font-size: 0.95rem; color: var(--color-primary);">
                Individual Document Movements (<?= e(count($timeline['document_movements'])) ?>)
            </h3>
            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Document</th>
                            <th>Route (Sent From &rarr; Sent To)</th>
                            <th>Dispatched &amp; Received (IST)</th>
                            <th>Status</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($timeline['document_movements'] as $dm): ?>
                            <tr>
                                <td>
                                    <span class="mono"><?= e($dm['document_reference'] ?? '') ?></span>
                                    <div class="form-help"><?= e($dm['document_title'] ?? '') ?></div>
                                </td>
                                <td>
                                    <?= e($dm['source_label'] ?? '—') ?> &rarr; <strong><?= e($dm['destination_label'] ?? '—') ?></strong>
                                    <div class="form-help"><?= e($dm['purpose_name']) ?></div>
                                </td>
                                <td>
                                    <div>Sent: <?= e($dm['dispatching_staff_name']) ?> (<span class="mono"><?= e(CustodyService::formatKolkata((string) $dm['dispatched_at'])) ?></span>)</div>
                                    <div class="form-help">
                                        <?= !empty($dm['received_at'])
                                            ? ('Received: ' . e($dm['receiving_staff_name']) . ' (' . e(CustodyService::formatKolkata((string) $dm['received_at'])) . ')')
                                            : 'Receipt pending' ?>
                                    </div>
                                </td>
                                <td><span class="badge <?= $dm['movement_status_code'] === 'RECEIVED' ? 'badge-active' : 'badge-gold' ?>"><?= e($dm['movement_status_code']) ?></span></td>
                                <td><a class="btn btn-secondary btn-sm" href="/movement/view.php?id=<?= e($dm['movement_id']) ?>">Movement Details</a></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</section>
<?php
if (!empty($authUser['is_super_admin'])) {
    AdminLayout::end();
} else {
    WorkspaceLayout::end();
}

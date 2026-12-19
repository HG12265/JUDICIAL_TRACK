<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/includes/auth/SessionManager.php';
require_once dirname(__DIR__) . '/includes/validation/Validator.php';
require_once dirname(__DIR__) . '/includes/services/AuditService.php';
require_once dirname(__DIR__) . '/includes/auth/AuthService.php';
require_once dirname(__DIR__) . '/includes/middleware/AccessControl.php';
require_once dirname(__DIR__) . '/includes/services/BenchClerkService.php';
require_once dirname(__DIR__) . '/includes/services/CopyDocumentService.php';
require_once dirname(__DIR__) . '/includes/workspace/WorkspaceNav.php';
require_once dirname(__DIR__) . '/includes/layout/WorkspaceLayout.php';
require_once dirname(__DIR__) . '/includes/layout/AdminLayout.php';

jt_send_security_headers();
$pdo = jt_db();
$authUser = AccessControl::requireAuth($pdo);

$caseId = Validator::validateOptionalPositiveInt($_GET['id'] ?? null, 'Case ID') ?? 0;

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['action'] ?? '') === 'confirm_reinsertion') {
    AccessControl::verifyCsrfOrAbort();
    $docId = Validator::validateOptionalPositiveInt($_POST['document_id'] ?? null, 'Document ID') ?? 0;
    try {
        CopyDocumentService::confirmPendingReinsertion($pdo, $authUser, $docId, (string) ($_POST['reinsertion_notes'] ?? ''), jt_client_ip());
        SessionManager::setFlash('success', 'Document physical reinsertion into the original case bundle confirmed.');
    } catch (Throwable $e) {
        SessionManager::setFlash('error', $e->getMessage());
    }
    jt_redirect('/bench/view.php?id=' . $caseId);
}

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

<section class="panel" aria-labelledby="bc-docs-title">
    <?php
    $docTotal = count($case['documents']);
    $docInBundle = 0;
    $docDetached = 0;
    $docPendingReins = 0;
    foreach ($case['documents'] as $dc) {
        $ps = (string) $dc['physical_presence_status'];
        if (in_array($ps, ['IN_BUNDLE', 'RETURNED_TO_BUNDLE'], true)) {
            $docInBundle++;
        } elseif ($ps === 'RETURNED_PENDING_REINSERTION') {
            $docPendingReins++;
        } elseif (in_array($ps, ['DETACHED_IN_TRANSIT', 'DETACHED_AT_SECTION'], true)) {
            $docDetached++;
        }
    }
    $bundleInMyCustody = !empty($case['can_dispatch_now']);
    ?>
    <div class="panel-header">
        <h2 class="panel-title" id="bc-docs-title">D. Registered Individual Documents &amp; Independent Locations (<?= e($docTotal) ?>)</h2>
    </div>
    <div class="panel-body">
        <div class="stats-grid" style="margin-bottom: 14px;">
            <article class="stat-card">
                <div class="stat-label">Total Registered</div>
                <div class="stat-value"><?= e($docTotal) ?></div>
            </article>
            <article class="stat-card">
                <div class="stat-label">Present in Bundle</div>
                <div class="stat-value"><?= e($docInBundle) ?></div>
            </article>
            <article class="stat-card">
                <div class="stat-label">Separately Issued</div>
                <div class="stat-value"><?= e($docDetached) ?></div>
            </article>
            <article class="stat-card">
                <div class="stat-label">Pending Reinsertion</div>
                <div class="stat-value"><?= e($docPendingReins) ?></div>
            </article>
        </div>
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
                        <th>Actions</th>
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
                            <td>
                                <span class="badge <?= in_array((string) $doc['physical_presence_status'], ['IN_BUNDLE', 'RETURNED_TO_BUNDLE'], true) ? 'badge-active' : 'badge-navy' ?>">
                                    <?= e($doc['physical_presence_status']) ?>
                                </span>
                            </td>
                            <td><?= e($doc['custody_label']) ?></td>
                            <td><span class="badge badge-gold"><?= e($doc['current_movement_status']) ?></span></td>
                            <td class="table-actions">
                                <a class="btn btn-secondary btn-sm" href="/movement/history.php?search=<?= e(urlencode((string) $doc['document_reference'])) ?>">History</a>
                                <?php if (
                                    (string) $doc['physical_presence_status'] === 'RETURNED_PENDING_REINSERTION'
                                    && $bundleInMyCustody
                                    && AccessControl::hasPermission($authUser, 'MOVEMENT_RECEIVE')
                                ): ?>
                                    <form method="post" action="/bench/view.php?id=<?= e($caseId) ?>" style="display:inline;">
                                        <?= SessionManager::csrfField() ?>
                                        <input type="hidden" name="action" value="confirm_reinsertion">
                                        <input type="hidden" name="document_id" value="<?= e($doc['document_id']) ?>">
                                        <button type="submit" class="btn btn-primary btn-sm">Confirm Reinserted</button>
                                    </form>
                                <?php endif; ?>
                            </td>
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

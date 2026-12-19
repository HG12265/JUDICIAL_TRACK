<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/includes/auth/SessionManager.php';
require_once dirname(__DIR__) . '/includes/validation/Validator.php';
require_once dirname(__DIR__) . '/includes/services/AuditService.php';
require_once dirname(__DIR__) . '/includes/auth/AuthService.php';
require_once dirname(__DIR__) . '/includes/middleware/AccessControl.php';
require_once dirname(__DIR__) . '/includes/services/CaseRegistrationService.php';
require_once dirname(__DIR__) . '/includes/services/CustodyService.php';
require_once dirname(__DIR__) . '/includes/services/CourtHallService.php';
require_once dirname(__DIR__) . '/includes/workspace/WorkspaceNav.php';
require_once dirname(__DIR__) . '/includes/layout/WorkspaceLayout.php';

jt_send_security_headers();
$pdo = jt_db();
$authUser = AccessControl::requireAuth($pdo);

try {
    $actor = CourtHallService::assertCourtHallActor($pdo, $authUser, 'HEARING_RECORD', jt_client_ip());
} catch (RuntimeException $e) {
    AccessControl::renderForbiddenPage($authUser);
}

$bundleId = Validator::validateOptionalPositiveInt($_GET['bundle_id'] ?? $_POST['bundle_id'] ?? null, 'Bundle ID');
if ($bundleId === null) {
    SessionManager::setFlash('error', 'Select a bundle currently in Court Hall custody to record a hearing outcome.');
    header('Location: /hall/custody.php');
    exit;
}

$errorMsg = null;
$todayIst = CaseRegistrationService::todayKolkata();
$form = [
    'actual_hearing_date'     => $todayIst,
    'outcome_code'            => 'ADJOURNED',
    'next_hearing_date'       => '',
    'next_date_pending'       => false,
    'order_reference'         => '',
    'remarks'                 => '',
    'confirm_final_disposal'  => false,
    'confirmed_disposal_date' => $todayIst,
    'supersedes_hearing_id'   => '',
];

if (empty($_SESSION['jt_hall_sub_token'])) {
    $_SESSION['jt_hall_sub_token'] = bin2hex(random_bytes(16));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedToken = (string) ($_POST['submission_token'] ?? '');
    $form = [
        'actual_hearing_date'     => trim((string) ($_POST['actual_hearing_date'] ?? $todayIst)),
        'outcome_code'            => strtoupper(Validator::cleanString((string) ($_POST['outcome_code'] ?? ''), 40)),
        'next_hearing_date'       => trim((string) ($_POST['next_hearing_date'] ?? '')),
        'next_date_pending'       => !empty($_POST['next_date_pending']),
        'order_reference'         => Validator::cleanString((string) ($_POST['order_reference'] ?? ''), 150),
        'remarks'                 => Validator::cleanString((string) ($_POST['remarks'] ?? ''), 2000),
        'confirm_final_disposal'  => !empty($_POST['confirm_final_disposal']),
        'confirmed_disposal_date' => trim((string) ($_POST['confirmed_disposal_date'] ?? $todayIst)),
        'supersedes_hearing_id'   => trim((string) ($_POST['supersedes_hearing_id'] ?? '')),
    ];

    if (!SessionManager::verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        $errorMsg = 'Security token validation failed. Please reload and try again.';
    } else {
        try {
            $res = CourtHallService::recordHearingOutcome($pdo, $authUser, $bundleId, [
                'submission_token'        => $submittedToken,
                'actual_hearing_date'     => $form['actual_hearing_date'],
                'outcome_code'            => $form['outcome_code'],
                'next_hearing_date'       => $form['next_hearing_date'],
                'next_date_pending'       => $form['next_date_pending'] ? '1' : '0',
                'order_reference'         => $form['order_reference'],
                'remarks'                 => $form['remarks'],
                'confirm_final_disposal'  => $form['confirm_final_disposal'] ? '1' : '0',
                'confirmed_disposal_date' => $form['confirmed_disposal_date'],
                'supersedes_hearing_id'   => $form['supersedes_hearing_id'],
            ], jt_client_ip());

            $_SESSION['jt_hall_sub_token'] = bin2hex(random_bytes(16));
            $msg = !empty($res['idempotent_replay'])
                ? 'Hearing outcome was already recorded for this submission.'
                : (!empty($res['is_disposal_confirmed'])
                    ? 'Hearing outcome and Final Disposal confirmed (Pending Storage). Please scan and return the bundle to the concerned Bench Clerk.'
                    : 'Hearing outcome recorded. Physical custody remains in Court Hall until returned to Bench Clerk via QR Dispatch.');
            SessionManager::setFlash('success', $msg);
            header('Location: /hall/record.php?bundle_id=' . $bundleId);
            exit;
        } catch (Throwable $e) {
            $errorMsg = $e->getMessage();
        }
    }
}

try {
    $ctx = CourtHallService::getHearingFormContext($pdo, $authUser, $bundleId);
} catch (RuntimeException $e) {
    SessionManager::setFlash('error', $e->getMessage());
    header('Location: /hall/custody.php');
    exit;
}

$canDispatch = AccessControl::hasPermission($authUser, 'MOVEMENT_DISPATCH');
$caseTypeLabel = CaseRegistrationService::SUPPORTED_CASE_TYPES[$ctx['case_type']] ?? (string) $ctx['case_type'];
$subToken = (string) $_SESSION['jt_hall_sub_token'];
$csrf = SessionManager::csrfToken();

WorkspaceLayout::begin('Record Hearing Outcome — Court Hall', 'hall_custody', $authUser, WorkspaceNav::navForUser($authUser), [
    ['label' => 'Cases in Custody', 'href' => '/hall/custody.php'],
    ['label' => (string) ($ctx['permanent_case_number'] ?? $ctx['bundle_reference_number']), 'href' => null],
]);
?>
<div class="page-header">
    <div>
        <h1 class="page-title">Record Court Hall Hearing Outcome</h1>
        <p class="page-subtitle">
            Case <strong class="mono"><?= e($ctx['permanent_case_number']) ?></strong> &middot;
            Bundle <span class="mono"><?= e($ctx['bundle_reference_number']) ?></span> &middot;
            <?= e($actor['scope_label']) ?>
        </p>
    </div>
    <div class="table-actions">
        <?php if ($canDispatch): ?>
            <a class="btn btn-gold btn-sm" href="/movement/dispatch.php">Dispatch Return (QR Scan)</a>
        <?php endif; ?>
        <a class="btn btn-secondary btn-sm" href="/hall/custody.php">&larr; Back to Custody List</a>
    </div>
</div>

<?php if ($errorMsg !== null): ?>
    <div class="alert alert-error" role="alert"><?= e($errorMsg) ?></div>
<?php endif; ?>

<section class="panel" aria-labelledby="hall-ctx-title">
    <div class="panel-header">
        <h2 class="panel-title" id="hall-ctx-title">Verified Bundle &amp; Custody Context</h2>
        <span class="badge <?= ($ctx['case_status_code'] ?? '') === 'DISPOSED' ? 'badge-gold' : 'badge-active' ?>">
            <?= e($ctx['case_status_name']) ?>
            <?php if (!empty($ctx['is_pending_storage']) && $ctx['is_pending_storage'] !== 'f'): ?>
                &mdash; Pending Storage
            <?php endif; ?>
        </span>
    </div>
    <div class="panel-body">
        <div class="meta-list">
            <div class="meta-item">
                <div class="meta-label">Permanent Case Number</div>
                <div class="meta-value mono"><strong><?= e($ctx['permanent_case_number']) ?></strong></div>
            </div>
            <div class="meta-item">
                <div class="meta-label">Historical Temp Number</div>
                <div class="meta-value mono"><?= e($ctx['temporary_case_number']) ?></div>
            </div>
            <div class="meta-item">
                <div class="meta-label">Case Type</div>
                <div class="meta-value"><?= e($caseTypeLabel) ?></div>
            </div>
            <div class="meta-item">
                <div class="meta-label">Concerned Bench Clerk</div>
                <div class="meta-value"><?= e($ctx['bench_label']) ?></div>
            </div>
            <div class="meta-item">
                <div class="meta-label">Verified Physical Custody</div>
                <div class="meta-value"><?= e($ctx['custody_label']) ?></div>
            </div>
            <div class="meta-item">
                <div class="meta-label">Latest Recorded Outcome</div>
                <div class="meta-value">
                    <?php if (!empty($ctx['latest_hearing_outcome_name'])): ?>
                        <?= e($ctx['latest_hearing_outcome_name']) ?> (<?= e($ctx['latest_hearing_date'] ?? '') ?>)
                    <?php else: ?>
                        None recorded yet
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</section>

<section class="panel" aria-labelledby="hall-record-form-title">
    <div class="panel-header">
        <h2 class="panel-title" id="hall-record-form-title">Record Judicial Proceeding Outcome</h2>
        <span class="badge badge-navy">IMMUTABLE PROCEEDING ENTRY</span>
    </div>
    <div class="panel-body">
        <?php if (!empty($ctx['case_status_code']) && $ctx['case_status_code'] === 'DISPOSED'): ?>
            <div class="alert alert-warning" role="status">
                <strong>Final Disposal Already Confirmed:</strong> This case is already marked Disposed (Pending Storage). Another Final Disposal confirmation is blocked; you may still dispatch the bundle back to the concerned Bench Clerk.
            </div>
        <?php endif; ?>

        <form method="post" action="/hall/record.php?bundle_id=<?= e($bundleId) ?>" id="jt-hearing-form" class="form-grid" novalidate>
            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
            <input type="hidden" name="bundle_id" value="<?= e($bundleId) ?>">
            <input type="hidden" name="submission_token" value="<?= e($subToken) ?>">

            <div class="form-row">
                <div class="form-group">
                    <label class="form-label" for="actual_hearing_date">Actual Hearing Date *</label>
                    <input class="form-input" type="date" id="actual_hearing_date" name="actual_hearing_date"
                           value="<?= e($form['actual_hearing_date']) ?>"
                           min="<?= e($ctx['filing_date']) ?>" max="<?= e($todayIst) ?>" required>
                    <div class="form-help">Between filing date (<?= e($ctx['filing_date']) ?>) and today (<?= e($todayIst) ?>).</div>
                </div>

                <div class="form-group">
                    <label class="form-label" for="outcome_code">Proceeding Outcome *</label>
                    <select class="form-select" id="outcome_code" name="outcome_code" required>
                        <?php foreach ($ctx['outcomes'] as $out): ?>
                            <?php
                            $oc = (string) $out['outcome_code'];
                            $isFinalOpt = $oc === 'FINAL_DISPOSAL';
                            $note = ($isFinalOpt && empty($ctx['can_confirm_disposal'])) ? ' [Section Staff Confirmation Required]' : '';
                            ?>
                            <option value="<?= e($oc) ?>"
                                    data-allows-next="<?= !empty($out['allows_next_hearing_date']) && $out['allows_next_hearing_date'] !== 'f' ? '1' : '0' ?>"
                                    data-requires-disposal="<?= !empty($out['requires_disposal_confirm']) && $out['requires_disposal_confirm'] !== 'f' ? '1' : '0' ?>"
                                    <?= $form['outcome_code'] === $oc ? 'selected' : '' ?>>
                                <?= e($out['outcome_name'] . $note) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="form-row" id="jt-next-date-section">
                <div class="form-group">
                    <label class="form-label" for="next_hearing_date">Next Hearing Date</label>
                    <input class="form-input" type="date" id="next_hearing_date" name="next_hearing_date"
                           value="<?= e($form['next_hearing_date']) ?>">
                    <div class="form-help">Required for Adjourned unless &ldquo;Date Pending / To Be Fixed&rdquo; is selected.</div>
                </div>

                <div class="form-group">
                    <label class="form-label" for="next_date_pending">Adjournment Date Status</label>
                    <label class="checkbox-label" style="display:flex;align-items:center;gap:8px;padding-top:8px;">
                        <input type="checkbox" id="next_date_pending" name="next_date_pending" value="1"
                               <?= $form['next_date_pending'] ? 'checked' : '' ?>>
                        <span>Next Hearing Date Pending / To Be Fixed</span>
                    </label>
                </div>
            </div>

            <div class="form-row">
                <div class="form-group">
                    <label class="form-label" for="order_reference">Order / Proceeding Reference</label>
                    <input class="form-input" type="text" id="order_reference" name="order_reference" maxlength="150"
                           value="<?= e($form['order_reference']) ?>"
                           placeholder="e.g., ORD-2026/114 or Docket Order Reference">
                    <div class="form-help" id="jt-order-ref-help">Optional for adjournment; mandatory for Final Disposal confirmation.</div>
                </div>

                <?php if (count($ctx['hearings']) > 0): ?>
                    <div class="form-group">
                        <label class="form-label" for="supersedes_hearing_id">Correction / Supersedes Prior Entry (Optional)</label>
                        <select class="form-select" id="supersedes_hearing_id" name="supersedes_hearing_id">
                            <option value="">New Proceeding Entry</option>
                            <?php foreach ($ctx['hearings'] as $prior): ?>
                                <option value="<?= e($prior['hearing_id']) ?>"
                                        <?= (string) $form['supersedes_hearing_id'] === (string) $prior['hearing_id'] ? 'selected' : '' ?>>
                                    #<?= e($prior['hearing_sequence']) ?> &mdash; <?= e($prior['actual_hearing_date']) ?> (<?= e($prior['outcome_name']) ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                <?php endif; ?>
            </div>

            <div class="form-group">
                <label class="form-label" for="remarks">Proceeding Remarks</label>
                <textarea class="form-textarea" id="remarks" name="remarks" rows="3" maxlength="2000"
                          placeholder="Brief judicial proceeding note or administrative return reason..."><?= e($form['remarks']) ?></textarea>
            </div>

            <div class="panel" id="jt-disposal-confirm-box" <?= $form['outcome_code'] === 'FINAL_DISPOSAL' ? '' : 'hidden' ?> style="border: 1px solid #b89b5e; background: #fffdf8;">
                <div class="panel-body">
                    <h3 style="margin-top:0;font-size:1rem;color:#0b1f3a;">Authorised Final Case Disposal Confirmation</h3>
                    <?php if (!empty($ctx['can_confirm_disposal'])): ?>
                        <div class="form-row">
                            <div class="form-group">
                                <label class="form-label" for="confirmed_disposal_date">Confirmed Disposal Date *</label>
                                <input class="form-input" type="date" id="confirmed_disposal_date" name="confirmed_disposal_date"
                                       value="<?= e($form['confirmed_disposal_date']) ?>"
                                       min="<?= e($ctx['filing_date']) ?>" max="<?= e($todayIst) ?>">
                            </div>
                            <div class="form-group" style="display:flex;align-items:flex-end;">
                                <label class="checkbox-label" style="display:flex;align-items:center;gap:8px;font-weight:600;">
                                    <input type="checkbox" id="confirm_final_disposal" name="confirm_final_disposal" value="1"
                                           <?= $form['confirm_final_disposal'] ? 'checked' : '' ?>>
                                    <span>Confirm Permanent Final Disposal (Marks case Disposed &mdash; Pending Storage)</span>
                                </label>
                            </div>
                        </div>
                    <?php else: ?>
                        <div class="alert alert-warning" role="status" style="margin-bottom:0;">
                            <strong>Restricted Action:</strong> Confirming Final Case Disposal requires <code>CASE_FINAL_DISPOSAL_CONFIRM</code> Section Staff authority. Work Table Staff cannot confirm final disposal.
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <div class="table-actions">
                <button type="submit" class="btn btn-primary" id="jt-hearing-submit-btn">Save Hearing Outcome</button>
                <a class="btn btn-secondary" href="/hall/custody.php">Cancel</a>
            </div>
        </form>
    </div>
</section>

<section class="panel" aria-labelledby="hall-prior-hearings-title">
    <div class="panel-header">
        <h2 class="panel-title" id="hall-prior-hearings-title">Prior Recorded Hearing Proceedings (<?= e(count($ctx['hearings'])) ?>)</h2>
    </div>
    <div class="panel-body">
        <?php if (count($ctx['hearings']) === 0): ?>
            <p class="form-help">No prior hearings have been recorded for this case yet.</p>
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
                            <th>Remarks</th>
                            <th>Recorded By &amp; Time (IST)</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($ctx['hearings'] as $h): ?>
                            <tr>
                                <td class="mono">#<?= e($h['hearing_sequence']) ?></td>
                                <td class="mono"><?= e($h['actual_hearing_date']) ?></td>
                                <td>
                                    <span class="badge <?= !empty($h['is_disposal_confirmed']) && $h['is_disposal_confirmed'] !== 'f' ? 'badge-gold' : 'badge-navy' ?>">
                                        <?= e($h['outcome_name']) ?>
                                    </span>
                                    <?php if (!empty($h['is_disposal_confirmed']) && $h['is_disposal_confirmed'] !== 'f'): ?>
                                        <div class="form-help">Disposed: <?= e($h['confirmed_disposal_date'] ?? $h['actual_hearing_date']) ?></div>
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
                                <td><?= e($h['remarks'] ?? '—') ?></td>
                                <td>
                                    <?= e($h['recorded_by_name']) ?> (<span class="mono"><?= e($h['recorded_by_username']) ?></span>)
                                    <div class="form-help mono"><?= e(CustodyService::formatKolkata((string) $h['recorded_at'])) ?></div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</section>
<?php
WorkspaceLayout::end();

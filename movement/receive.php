<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/includes/auth/SessionManager.php';
require_once dirname(__DIR__) . '/includes/validation/Validator.php';
require_once dirname(__DIR__) . '/includes/services/AuditService.php';
require_once dirname(__DIR__) . '/includes/auth/AuthService.php';
require_once dirname(__DIR__) . '/includes/middleware/AccessControl.php';
require_once dirname(__DIR__) . '/includes/services/MovementService.php';
require_once dirname(__DIR__) . '/includes/workspace/WorkspaceNav.php';
require_once dirname(__DIR__) . '/includes/layout/WorkspaceLayout.php';

jt_send_security_headers();
$pdo = jt_db();
$authUser = AccessControl::requireAuth($pdo);

try {
    $actor = CustodyService::assertOperationalActor($pdo, $authUser, 'MOVEMENT_RECEIVE');
} catch (RuntimeException $e) {
    AccessControl::renderForbiddenPage($authUser);
}

if (empty($_SESSION['jt_receive_sub_token'])) {
    $_SESSION['jt_receive_sub_token'] = bin2hex(random_bytes(20));
}

$error = '';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    AccessControl::verifyCsrfOrAbort();
    try {
        $postedSubToken = (string) ($_POST['submission_token'] ?? '');
        if (!hash_equals((string) $_SESSION['jt_receive_sub_token'], $postedSubToken)) {
            throw new RuntimeException('Duplicate or stale receipt request detected. Verify Incoming Files before retrying.');
        }

        $received = MovementService::acknowledgeReceiptByQrToken($pdo, $authUser, $_POST, jt_client_ip());
        $_SESSION['jt_receive_sub_token'] = bin2hex(random_bytes(20));
        $_SESSION['jt_last_receive_result'] = $received;

        jt_redirect('/movement/receive.php?received=' . (int) $received['movement_id']);
    } catch (Throwable $e) {
        $error = $e instanceof InvalidArgumentException || $e instanceof RuntimeException
            ? $e->getMessage()
            : 'Unable to acknowledge receipt. Please rescan the QR label and verify destination scope.';
    }
}

$successRec = null;
$receivedMvId = Validator::validateOptionalPositiveInt($_GET['received'] ?? null, 'Movement ID');
if ($receivedMvId !== null) {
    if (!empty($_SESSION['jt_last_receive_result']) && (int) $_SESSION['jt_last_receive_result']['movement_id'] === $receivedMvId) {
        $successRec = $_SESSION['jt_last_receive_result'];
        unset($_SESSION['jt_last_receive_result']);
    } else {
        $mvRow = MovementService::getAuthorizedMovementDetails($pdo, $authUser, $receivedMvId);
        if ($mvRow !== null && (string) $mvRow['movement_status_code'] === 'RECEIVED') {
            $successRec = [
                'movement_id'           => (int) $mvRow['movement_id'],
                'entity_kind'           => (string) $mvRow['entity_kind'],
                'case_number'           => (string) $mvRow['display_case_number'],
                'temporary_case_number' => (string) $mvRow['temporary_case_number'],
                'permanent_case_number' => !empty($mvRow['permanent_case_number']) ? (string) $mvRow['permanent_case_number'] : null,
                'item_reference'        => (string) $mvRow['item_reference'],
                'received_by'           => (string) $mvRow['receiving_staff_name'] . ' (' . (string) $mvRow['received_by_username'] . ')',
                'received_scope'        => (string) $mvRow['custody_label'],
                'received_at_ist'       => CustodyService::formatKolkata((string) $mvRow['received_at']),
                'movement_status'       => 'RECEIVED',
            ];
        }
    }
}

$dashHref = WorkspaceContext::dashboardUrlForUser($authUser);

WorkspaceLayout::begin('Receive File / Document', 'mv_receive', $authUser, WorkspaceNav::navForUser($authUser), [
    ['label' => 'Receive (QR Scan)', 'href' => null],
]);
?>
<div class="page-header">
    <div>
        <h1 class="page-title">Scan &amp; Acknowledge Physical Receipt</h1>
        <p class="page-subtitle">
            Scan the physical QR code on the arriving bundle or document to confirm receipt and update verified custody to your assigned workspace.
        </p>
    </div>
    <div class="table-actions">
        <a class="btn btn-secondary btn-sm" href="/movement/incoming.php">Incoming Files</a>
        <a class="btn btn-secondary btn-sm" href="<?= e($dashHref) ?>">&larr; Dashboard</a>
    </div>
</div>

<?php if ($error !== ''): ?>
    <div class="alert alert-error" role="alert"><?= e($error) ?></div>
<?php endif; ?>

<?php if ($successRec !== null): ?>
    <section class="panel movement-success-card" aria-labelledby="receive-success-title">
        <div class="panel-header">
            <h2 class="panel-title" id="receive-success-title">Receipt Acknowledged &mdash; <?= e($successRec['item_reference']) ?></h2>
            <span class="badge badge-active"><?= e($successRec['movement_status']) ?></span>
        </div>
        <div class="panel-body">
            <div class="meta-list">
                <div class="meta-item">
                    <div class="meta-label">Case Number / Reference</div>
                    <div class="meta-value mono">
                        <?= e($successRec['case_number']) ?> &middot; <?= e($successRec['item_reference']) ?>
                        <?php if (!empty($successRec['permanent_case_number']) && !empty($successRec['temporary_case_number'])): ?>
                            <div class="form-help">Temporary No: <?= e($successRec['temporary_case_number']) ?> &middot; Permanent No: <?= e($successRec['permanent_case_number']) ?></div>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="meta-item">
                    <div class="meta-label">Updated Verified Physical Custody</div>
                    <div class="meta-value"><strong><?= e($successRec['received_scope']) ?></strong></div>
                </div>
                <div class="meta-item">
                    <div class="meta-label">Received By &amp; Time</div>
                    <div class="meta-value">
                        <?= e($successRec['received_by']) ?>
                        <div class="form-help mono"><?= e($successRec['received_at_ist']) ?></div>
                    </div>
                </div>
                <?php if (!empty($successRec['physical_presence_status'])): ?>
                    <div class="meta-item">
                        <div class="meta-label">Document Physical Presence</div>
                        <div class="meta-value">
                            <span class="badge <?= $successRec['physical_presence_status'] === 'RETURNED_TO_BUNDLE' ? 'badge-active' : 'badge-gold' ?>">
                                <?= e($successRec['physical_presence_status']) ?>
                            </span>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
            <div class="table-actions" style="margin-top: 16px;">
                <a class="btn btn-primary" href="/movement/receive.php">Scan Another QR</a>
                <a class="btn btn-gold" href="/movement/view.php?id=<?= e($successRec['movement_id']) ?>">View Movement Details</a>
                <a class="btn btn-secondary" href="<?= e($dashHref) ?>">Back to Dashboard</a>
            </div>
        </div>
    </section>
<?php endif; ?>

<div class="scanner-grid">
    <section class="panel" aria-labelledby="receive-scanner-title">
        <div class="panel-header">
            <h2 class="panel-title" id="receive-scanner-title">1. Scan Arriving Physical QR Code</h2>
            <span class="badge badge-navy">LOCAL CAMERA</span>
        </div>
        <div class="panel-body" id="jt-qr-scanner" data-scan-mode="receive" data-resolve-url="/movement/scan_resolve.php" data-auto-start="<?= $successRec === null ? '1' : '0' ?>">
            <?= SessionManager::csrfField() ?>
            <div class="scanner-box">
                <div class="scanner-viewport">
                    <video id="qr-video" class="scanner-video" muted playsinline></video>
                    <div class="scanner-frame-guide" aria-hidden="true"></div>
                </div>
                <canvas id="qr-canvas" class="scanner-canvas-hidden"></canvas>
                <div class="scanner-controls">
                    <div class="scanner-status" id="qr-scan-status" role="status" aria-live="polite">
                        <?= $successRec === null ? 'Initializing camera scanner...' : 'Click Start Camera or Scan Another QR to verify next arrival.' ?>
                    </div>
                    <div class="scanner-controls-row">
                        <select class="form-select" id="qr-camera-select" aria-label="Select camera" style="flex: 1 1 180px;">
                            <option value="">Detecting cameras...</option>
                        </select>
                        <button type="button" class="btn btn-primary btn-sm" id="qr-start-btn">Start Camera</button>
                        <button type="button" class="btn btn-secondary btn-sm" id="qr-stop-btn" disabled>Pause</button>
                        <button type="button" class="btn btn-gold btn-sm" id="qr-rescan-btn" hidden>Scan Another QR</button>
                    </div>
                </div>
            </div>

            <div class="scanner-fallback-card">
                <div class="form-field">
                    <label class="form-label" for="qr-file-input">No Working Camera? Decode Local QR Image</label>
                    <input class="form-input" type="file" id="qr-file-input" accept="image/png,image/jpeg,image/webp,image/*">
                    <span class="form-help">Decoded locally inside your browser; images are never uploaded externally.</span>
                </div>
                <div class="form-field">
                    <label class="form-label" for="qr-manual-token">USB Scanner / Opaque QR Token Entry</label>
                    <div class="scanner-controls-row">
                        <input class="form-input mono" type="text" id="qr-manual-token" placeholder="JT1-..." autocomplete="off" style="flex: 1 1 180px;">
                        <button type="button" class="btn btn-secondary btn-sm" id="qr-manual-lookup-btn">Verify Incoming QR</button>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <div>
        <div class="alert alert-error" id="jt-resolve-error" role="alert" hidden></div>

        <section class="panel" id="jt-movement-action-panel" data-movement-mode="receive" hidden aria-labelledby="receive-details-title">
            <div class="panel-header">
                <h2 class="panel-title" id="receive-details-title">2. Verify Arriving Item &amp; Acknowledge Receipt</h2>
                <span class="badge badge-gold" id="jt-resolved-item-badge">ITEM</span>
            </div>
            <div class="panel-body">
                <div class="resolved-case-banner">
                    <div>
                        <div class="form-help">Primary Case Number</div>
                        <div class="resolved-case-no mono" id="jt-resolved-case-no">—</div>
                    </div>
                    <span class="badge badge-active">RECEIVING SCOPE: <?= e($actor['scope_label']) ?></span>
                </div>

                <div class="meta-list" id="jt-resolved-meta" style="margin-bottom: 16px;"></div>

                <div class="alert alert-info" style="margin-bottom: 14px;">
                    <strong>Receiving Staff Verification:</strong> Receipt will be recorded strictly under your authenticated identity
                    <strong><?= e($actor['full_name']) ?></strong> (<span class="mono"><?= e($actor['username']) ?></span>) for
                    <strong><?= e($actor['scope_label']) ?></strong>. Verify the physical item matches the displayed details before confirming.
                </div>

                <form method="post" action="/movement/receive.php" id="jt-movement-submit-form">
                    <?= SessionManager::csrfField() ?>
                    <input type="hidden" name="submission_token" value="<?= e($_SESSION['jt_receive_sub_token']) ?>">
                    <input type="hidden" name="qr_token" id="jt-resolved-token" value="">

                    <div class="form-field form-field-full" id="jt-reinsertion-box" hidden style="margin-bottom: 16px; padding: 12px 14px; border: 1px solid #b89b5e; border-radius: 6px; background: #fffdf8;">
                        <label style="display: flex; align-items: flex-start; gap: 8px; font-weight: 600; color: #0b1f3a;">
                            <input type="checkbox" id="confirm_bundle_reinsertion" name="confirm_bundle_reinsertion" value="1">
                            <span>Document placed back into the original case bundle.</span>
                        </label>
                        <div class="form-help" id="jt-reinsertion-note" style="margin-top: 6px;"></div>
                    </div>

                    <div class="form-field form-field-full" style="margin-bottom: 16px;">
                        <label class="form-label" for="condition_notes">Receipt Condition / Remarks (Optional)</label>
                        <textarea class="form-textarea" id="condition_notes" name="condition_notes" rows="2" maxlength="1000"
                                  placeholder="Optional condition check or physical verification remarks..."></textarea>
                    </div>

                    <div class="table-actions">
                        <button type="submit" class="btn btn-primary" id="jt-movement-submit-btn">Confirm Received</button>
                    </div>
                </form>
            </div>
        </section>
    </div>
</div>
<?php
WorkspaceLayout::end();

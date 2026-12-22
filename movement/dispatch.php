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
    $actor = CustodyService::assertOperationalActor($pdo, $authUser, 'MOVEMENT_DISPATCH');
} catch (RuntimeException $e) {
    AccessControl::renderForbiddenPage($authUser);
}

if (empty($_SESSION['jt_dispatch_sub_token'])) {
    $_SESSION['jt_dispatch_sub_token'] = bin2hex(random_bytes(20));
}

$error = '';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    AccessControl::verifyCsrfOrAbort();
    try {
        $postedSubToken = (string) ($_POST['submission_token'] ?? '');
        if (!hash_equals((string) $_SESSION['jt_dispatch_sub_token'], $postedSubToken)) {
            throw new RuntimeException('Duplicate or stale dispatch request detected. Verify Dispatched Files before retrying.');
        }

        $dispatched = MovementService::dispatchByQrToken($pdo, $authUser, $_POST, jt_client_ip());
        $_SESSION['jt_dispatch_sub_token'] = bin2hex(random_bytes(20));
        $_SESSION['jt_last_dispatch_result'] = $dispatched;

        jt_redirect('/movement/dispatch.php?dispatched=' . (int) $dispatched['movement_id']);
    } catch (Throwable $e) {
        $error = $e instanceof InvalidArgumentException || $e instanceof RuntimeException
            ? $e->getMessage()
            : 'Unable to complete dispatch. Please rescan the QR code and verify destination details.';
    }
}

$successMv = null;
$dispatchedId = Validator::validateOptionalPositiveInt($_GET['dispatched'] ?? null, 'Movement ID');
if ($dispatchedId !== null) {
    if (!empty($_SESSION['jt_last_dispatch_result']) && (int) $_SESSION['jt_last_dispatch_result']['movement_id'] === $dispatchedId) {
        $successMv = $_SESSION['jt_last_dispatch_result'];
        unset($_SESSION['jt_last_dispatch_result']);
    } else {
        $mvRow = MovementService::getAuthorizedMovementDetails($pdo, $authUser, $dispatchedId);
        if ($mvRow !== null) {
            $successMv = [
                'movement_id'       => (int) $mvRow['movement_id'],
                'entity_kind'       => (string) $mvRow['entity_kind'],
                'case_number'       => (string) $mvRow['display_case_number'],
                'item_reference'    => (string) $mvRow['item_reference'],
                'sent_from'         => (string) $mvRow['source_label'],
                'sent_to'           => (string) $mvRow['destination_label'],
                'dispatched_by'     => (string) $mvRow['dispatching_staff_name'] . ' (' . (string) $mvRow['dispatched_by_username'] . ')',
                'dispatched_at_ist' => CustodyService::formatKolkata((string) $mvRow['dispatched_at']),
                'movement_status'   => (string) $mvRow['movement_status_code'],
            ];
        }
    }
}

$dashHref = WorkspaceContext::dashboardUrlForUser($authUser);

WorkspaceLayout::begin('Dispatch File / Document', 'mv_dispatch', $authUser, WorkspaceNav::navForUser($authUser), [
    ['label' => 'Dispatch (QR Scan)', 'href' => null],
]);
?>
<div class="page-header">
    <div>
        <h1 class="page-title">Scan &amp; Dispatch Case Bundle or Document</h1>
        <p class="page-subtitle">
            Scan an active physical QR label to verify custody, choose Sent To destination (or Other), and dispatch cleanly as IN TRANSIT.
        </p>
    </div>
    <div class="table-actions">
        <a class="btn btn-secondary btn-sm" href="/movement/dispatched.php">Dispatched Files</a>
        <a class="btn btn-secondary btn-sm" href="<?= e($dashHref) ?>">&larr; Dashboard</a>
    </div>
</div>

<?php if ($error !== ''): ?>
    <div class="alert alert-error" role="alert"><?= e($error) ?></div>
<?php endif; ?>

<?php if ($successMv !== null): ?>
    <section class="panel movement-success-card" aria-labelledby="dispatch-success-title">
        <div class="panel-header">
            <h2 class="panel-title" id="dispatch-success-title">Dispatch Confirmed &mdash; <?= e($successMv['item_reference']) ?></h2>
            <span class="badge badge-gold"><?= e($successMv['movement_status'] === 'IN_TRANSIT' ? 'IN TRANSIT' : $successMv['movement_status']) ?></span>
        </div>
        <div class="panel-body">
            <div class="meta-list">
                <div class="meta-item">
                    <div class="meta-label">Case Number / Reference</div>
                    <div class="meta-value mono"><?= e($successMv['case_number']) ?> &middot; <?= e($successMv['item_reference']) ?></div>
                </div>
                <div class="meta-item">
                    <div class="meta-label">Sent From</div>
                    <div class="meta-value"><?= e($successMv['sent_from']) ?></div>
                </div>
                <div class="meta-item">
                    <div class="meta-label">Sent To</div>
                    <div class="meta-value"><strong><?= e($successMv['sent_to']) ?></strong></div>
                </div>
                <div class="meta-item">
                    <div class="meta-label">Dispatched By &amp; Time</div>
                    <div class="meta-value">
                        <?= e($successMv['dispatched_by']) ?>
                        <div class="form-help mono"><?= e($successMv['dispatched_at_ist']) ?></div>
                    </div>
                </div>
            </div>
            <div class="table-actions" style="margin-top: 16px;">
                <a class="btn btn-primary" href="/movement/dispatch.php">Scan Another QR</a>
                <a class="btn btn-gold" href="/movement/view.php?id=<?= e($successMv['movement_id']) ?>">View Movement Details</a>
                <a class="btn btn-secondary" href="<?= e($dashHref) ?>">Back to Dashboard</a>
            </div>
        </div>
    </section>
<?php endif; ?>

<div class="scanner-grid">
    <section class="panel" aria-labelledby="dispatch-scanner-title">
        <div class="panel-header">
            <h2 class="panel-title" id="dispatch-scanner-title">1. Scan Physical QR Code</h2>
            <span class="badge badge-navy">LOCAL CAMERA</span>
        </div>
        <div class="panel-body" id="jt-qr-scanner" data-scan-mode="dispatch" data-resolve-url="/movement/scan_resolve.php" data-auto-start="<?= $successMv === null ? '1' : '0' ?>">
            <?= SessionManager::csrfField() ?>
            <div class="scanner-box">
                <div class="scanner-viewport">
                    <video id="qr-video" class="scanner-video" muted playsinline></video>
                    <div class="scanner-frame-guide" aria-hidden="true"></div>
                </div>
                <canvas id="qr-canvas" class="scanner-canvas-hidden"></canvas>
                <div class="scanner-controls">
                    <div class="scanner-status" id="qr-scan-status" role="status" aria-live="polite">
                        <?= $successMv === null ? 'Initializing camera scanner...' : 'Click Start Camera or Scan Another QR to scan next item.' ?>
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
                        <button type="button" class="btn btn-secondary btn-sm" id="qr-manual-lookup-btn">Verify QR</button>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <div>
        <div class="alert alert-error" id="jt-resolve-error" role="alert" hidden></div>

        <section class="panel" id="jt-movement-action-panel" data-movement-mode="dispatch" hidden aria-labelledby="dispatch-details-title">
            <div class="panel-header">
                <h2 class="panel-title" id="dispatch-details-title">2. Verify Scanned Item &amp; Sent To Destination</h2>
                <span class="badge badge-gold" id="jt-resolved-item-badge">ITEM</span>
            </div>
            <div class="panel-body">
                <div class="resolved-case-banner">
                    <div>
                        <div class="form-help">Primary Case Number</div>
                        <div class="resolved-case-no mono" id="jt-resolved-case-no">—</div>
                    </div>
                    <span class="badge badge-navy">DISPATCH FROM: <?= e($actor['scope_label']) ?></span>
                </div>

                <div class="meta-list" id="jt-resolved-meta" style="margin-bottom: 18px;"></div>

                <form method="post" action="/movement/dispatch.php" id="jt-movement-submit-form">
                    <?= SessionManager::csrfField() ?>
                    <input type="hidden" name="submission_token" value="<?= e($_SESSION['jt_dispatch_sub_token']) ?>">
                    <input type="hidden" name="qr_token" id="jt-resolved-token" value="">

                    <h3 style="margin: 0 0 8px; font-size: 1rem; color: var(--color-primary);">Sent To Destination</h3>

                    <div class="dest-mode-group" role="radiogroup" aria-label="Destination Type">
                        <label class="dest-mode-option">
                            <input type="radio" name="destination_type" value="INTERNAL" checked>
                            Internal Court / Section / Table
                        </label>
                        <label class="dest-mode-option">
                            <input type="radio" name="destination_type" value="OTHER">
                            Other (External / Custom Destination)
                        </label>
                    </div>

                    <div class="alert alert-warning" id="jt-internal-blocked-note" hidden></div>

                    <div id="jt-internal-dest-box" class="form-grid" style="margin-bottom: 14px;">
                        <div class="form-field">
                            <label class="form-label" for="destination_court_id">Destination Court <span class="form-required">*</span></label>
                            <select class="form-select" id="destination_court_id" name="destination_court_id" required></select>
                        </div>

                        <div class="form-field">
                            <label class="form-label" for="destination_section_id">Destination Section <span class="form-required">*</span></label>
                            <select class="form-select" id="destination_section_id" name="destination_section_id" required></select>
                        </div>

                        <div class="form-field form-field-full">
                            <label class="form-label" for="destination_table_id">Destination Work Table (Optional)</label>
                            <select class="form-select" id="destination_table_id" name="destination_table_id"></select>
                        </div>

                        <div class="form-field form-field-full" id="jt-transfer-reason-box" hidden>
                            <label class="form-label" for="transfer_reason">Transfer Reason <span class="form-required">*</span></label>
                            <textarea class="form-textarea" id="transfer_reason" name="transfer_reason" rows="3" maxlength="1000"
                                      placeholder="Enter mandatory reason for court-to-court transfer..."></textarea>
                            <span class="form-help">Required when dispatching a case bundle to another court's Scrutiny (Sheristadar) Section.</span>
                        </div>
                    </div>

                    <div id="jt-other-dest-box" class="form-field form-field-full" style="margin-bottom: 14px;" hidden>
                        <label class="form-label" for="other_destination_text">Specify Destination (Optional)</label>
                        <input class="form-input" type="text" id="other_destination_text" name="other_destination_text"
                               maxlength="255" placeholder="Optional: external authority, camp destination, or office name...">
                        <span class="form-help">Optional custom destination note (leave blank to dispatch simply as Other); never modifies registered courts/sections.</span>
                    </div>

                    <div class="form-field form-field-full" style="margin-bottom: 16px;">
                        <label class="form-label" for="dispatch_remarks">Dispatch Remarks (Optional)</label>
                        <textarea class="form-textarea" id="dispatch_remarks" name="dispatch_remarks" rows="2" maxlength="1000"
                                  placeholder="Optional handoff notes..."></textarea>
                    </div>

                    <div class="table-actions">
                        <button type="submit" class="btn btn-primary" id="jt-movement-submit-btn">Confirm Dispatch</button>
                    </div>
                </form>
            </div>
        </section>
    </div>
</div>
<?php
WorkspaceLayout::end();

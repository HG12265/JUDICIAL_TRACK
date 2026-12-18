<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/includes/auth/SessionManager.php';
require_once dirname(__DIR__) . '/includes/validation/Validator.php';
require_once dirname(__DIR__) . '/includes/services/AuditService.php';
require_once dirname(__DIR__) . '/includes/auth/AuthService.php';
require_once dirname(__DIR__) . '/includes/middleware/AccessControl.php';
require_once dirname(__DIR__) . '/includes/services/SealingService.php';
require_once dirname(__DIR__) . '/includes/workspace/WorkspaceNav.php';
require_once dirname(__DIR__) . '/includes/layout/WorkspaceLayout.php';

jt_send_security_headers();
$pdo = jt_db();
$authUser = AccessControl::requireAuth($pdo);

try {
    $actor = SealingService::assertSealingActor($pdo, $authUser, 'BUNDLE_SEAL', jt_client_ip());
} catch (RuntimeException $e) {
    AccessControl::renderForbiddenPage($authUser);
}

if (empty($_SESSION['jt_sealing_confirm_sub_token'])) {
    $_SESSION['jt_sealing_confirm_sub_token'] = bin2hex(random_bytes(20));
}

$bundleIdRaw = $_SERVER['REQUEST_METHOD'] === 'POST' ? ($_POST['bundle_id'] ?? null) : ($_GET['id'] ?? null);
$bundleId = Validator::validateOptionalPositiveInt($bundleIdRaw, 'Bundle ID');

$error = '';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    AccessControl::verifyCsrfOrAbort();
    try {
        if ($bundleId === null) {
            throw new InvalidArgumentException('Invalid case bundle identifier.');
        }

        $postedSubToken = (string) ($_POST['submission_token'] ?? '');
        if (!hash_equals((string) $_SESSION['jt_sealing_confirm_sub_token'], $postedSubToken)) {
            throw new RuntimeException('Duplicate or stale sealing submission detected. Check Sealed Bundles before retrying.');
        }

        $remarks = (string) ($_POST['sealing_remarks'] ?? '');
        $confirmed = SealingService::confirmBundleSealing($pdo, $authUser, $bundleId, $remarks, jt_client_ip());

        $_SESSION['jt_sealing_confirm_sub_token'] = bin2hex(random_bytes(20));
        $_SESSION['jt_last_sealing_result'] = $confirmed;

        jt_redirect('/sealing/sealed.php?sealed=' . (int) $confirmed['sealing_record_id']);
    } catch (Throwable $e) {
        $error = $e instanceof InvalidArgumentException || $e instanceof RuntimeException
            ? $e->getMessage()
            : 'Unable to confirm physical sealing. Please return to Pending Sealing and verify bundle status.';
    }
}

$bundleDetails = null;
if ($bundleId !== null) {
    try {
        $bundleDetails = SealingService::getPendingSealingBundleDetails($pdo, $authUser, $bundleId, jt_client_ip());
    } catch (Throwable $e) {
        if ($error === '') {
            $error = $e->getMessage();
        }
    }
} else {
    $error = 'Select a valid pending case bundle from Pending Sealing to confirm sealing.';
}

WorkspaceLayout::begin('Physical Sealing Confirmation', 'sealing_pending', $authUser, WorkspaceNav::navForUser($authUser), [
    ['label' => 'Pending Sealing', 'href' => '/sealing/pending.php'],
    ['label' => 'Confirm Sealing', 'href' => null],
]);
?>
<div class="page-header">
    <div>
        <h1 class="page-title">Physical Sealing Confirmation</h1>
        <p class="page-subtitle">
            Record completion of physical sealing for an acknowledged bundle inside <strong><?= e($actor['scope_label']) ?></strong>.
        </p>
    </div>
    <div class="table-actions">
        <a class="btn btn-secondary btn-sm" href="/sealing/pending.php">&larr; Pending Sealing</a>
    </div>
</div>

<?php if ($error !== ''): ?>
    <div class="alert alert-error" role="alert"><?= e($error) ?></div>
<?php endif; ?>

<?php if ($bundleDetails !== null): ?>
    <section class="panel" aria-labelledby="seal-confirm-summary-title">
        <div class="panel-header">
            <h2 class="panel-title" id="seal-confirm-summary-title">Case Bundle &amp; Receipt Details (Read-Only)</h2>
            <span class="badge badge-gold">PENDING SEALING</span>
        </div>
        <div class="panel-body">
            <div class="meta-list" style="margin-bottom: 18px;">
                <div class="meta-item">
                    <div class="meta-label">Temporary Case Number</div>
                    <div class="meta-value mono"><strong><?= e($bundleDetails['temporary_case_number']) ?></strong></div>
                </div>
                <div class="meta-item">
                    <div class="meta-label">Bundle Reference</div>
                    <div class="meta-value mono"><?= e($bundleDetails['bundle_reference_number']) ?></div>
                </div>
                <div class="meta-item">
                    <div class="meta-label">Case Type</div>
                    <div class="meta-value"><?= e($bundleDetails['case_type_label']) ?></div>
                </div>
                <div class="meta-item">
                    <div class="meta-label">Registered Document Count</div>
                    <div class="meta-value"><?= e($bundleDetails['document_count']) ?></div>
                </div>
                <div class="meta-item">
                    <div class="meta-label">Current Verified Custody</div>
                    <div class="meta-value"><?= e($bundleDetails['custody_label']) ?></div>
                </div>
                <div class="meta-item">
                    <div class="meta-label">Received From &amp; Receipt Reference</div>
                    <div class="meta-value">
                        <?= e($bundleDetails['received_from_label']) ?>
                        <div class="form-help mono">
                            MV-<?= e($bundleDetails['receipt']['movement_id']) ?> &middot;
                            <?= e(CustodyService::formatKolkata((string) $bundleDetails['receipt']['received_at'])) ?>
                        </div>
                    </div>
                </div>
            </div>

            <div class="alert alert-info" style="margin-bottom: 16px;">
                <strong>Authorised Sealing Confirmation:</strong> Confirming physical sealing records your authenticated identity
                (<strong><?= e($actor['full_name']) ?></strong>, <span class="mono"><?= e($actor['username']) ?></span>),
                <strong><?= e($actor['scope_label']) ?></strong>, and the system timestamp automatically.
            </div>

            <form method="post" action="/sealing/confirm.php" id="jt-sealing-confirm-form">
                <?= SessionManager::csrfField() ?>
                <input type="hidden" name="submission_token" value="<?= e($_SESSION['jt_sealing_confirm_sub_token']) ?>">
                <input type="hidden" name="bundle_id" value="<?= e($bundleDetails['bundle_id']) ?>">

                <div class="form-field form-field-full" style="margin-bottom: 16px;">
                    <label class="form-label" for="sealing_remarks">Sealing Remarks (Optional)</label>
                    <textarea class="form-textarea" id="sealing_remarks" name="sealing_remarks" rows="3" maxlength="1000"
                              placeholder="Optional notes regarding physical sealing completion..."></textarea>
                </div>

                <div class="table-actions">
                    <button type="submit" class="btn btn-primary">Confirm Sealing</button>
                    <a class="btn btn-secondary" href="/sealing/pending.php">Cancel</a>
                </div>
            </form>
        </div>
    </section>
<?php else: ?>
    <section class="panel">
        <div class="panel-body">
            <div class="table-actions">
                <a class="btn btn-secondary" href="/sealing/pending.php">Return to Pending Sealing</a>
                <a class="btn btn-secondary" href="/sealing/sealed.php">View Sealed Bundles</a>
            </div>
        </div>
    </section>
<?php endif; ?>
<?php
WorkspaceLayout::end();

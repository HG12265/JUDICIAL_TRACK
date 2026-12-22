<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Staff QR Code Scan + Secret PIN Authentication Tests
 * Exercises database constraints, digest-only storage, PIN validation,
 * enrolment, challenge lifecycle, single-use/session/expiry checks,
 * persistent lockout, QR type separation, revocation invalidation,
 * audit redaction, and role eligibility against judicial_track_test.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden: CLI execution only.');
}

final class StaffQrPinAuthenticationTestRunner
{
    private string $root;
    private int $passed = 0;
    private int $failed = 0;

    public function __construct(string $root)
    {
        $this->root = $root;
    }

    public function run(): int
    {
        echo "=== Staff QR + Secret PIN Authentication Tests ===" . PHP_EOL;

        require_once $this->root . '/includes/bootstrap.php';
        require_once $this->root . '/includes/auth/SessionManager.php';
        require_once $this->root . '/includes/validation/Validator.php';
        require_once $this->root . '/includes/services/AuditService.php';
        require_once $this->root . '/includes/services/StaffQrCredentialService.php';
        require_once $this->root . '/includes/services/StaffQrAuthService.php';
        require_once $this->root . '/includes/auth/AuthService.php';
        require_once $this->root . '/includes/services/QrScannerService.php';

        $pdo = JudicialTrackDatabase::connect('test', $this->root);

        $tag = 'QRPIN' . bin2hex(random_bytes(4));
        $adminUserId = 0;
        $staffUserId = 0;
        $staffPassword = 'TestPassword#2026!';
        $staffUsername = strtolower('qrpin_' . $tag);
        $rawToken = '';
        $newRawToken = '';

        try {
            // Setup minimal isolated fixtures in judicial_track_test
            $adminUserId = $this->ensureUser($pdo, 'ADMIN_' . $tag, 'SUPER_ADMIN', 'DISTRICT', null, null, $staffPassword);
            $cfSectionId = (int) $pdo->query("SELECT section_id FROM sections WHERE scope_level = 'DISTRICT' LIMIT 1")->fetchColumn();
            $staffUserId = $this->ensureUser($pdo, $staffUsername, 'COMMON_FILING_STAFF', 'COMMON_FILING', null, $cfSectionId, $staffPassword);

            // 1. Token format, digest-only storage, and PIN validation rules
            $this->test('SQR-01: Token format, weak PIN rejection, leading-zero PIN support', function () {
                $tok = StaffQrCredentialService::generateStaffQrToken();
                $this->assert(StaffQrCredentialService::isValidStaffQrFormat($tok), 'Generated token matches JT-STAFF-<64 hex>');
                $this->assert(!StaffQrCredentialService::isCaseOrDocumentQr($tok), 'Staff QR is distinct from JT1- bundle/doc QR');

                // Valid leading-zero PIN accepted
                StaffQrCredentialService::validatePinFormat('048291');

                // Weak PINs rejected
                foreach (['12345', '1234567', 'abcdef', '000000', '111111', '123456', '654321', '345678', '876543'] as $badPin) {
                    $rejected = false;
                    try {
                        StaffQrCredentialService::validatePinFormat($badPin);
                    } catch (InvalidArgumentException) {
                        $rejected = true;
                    }
                    $this->assert($rejected, "Weak/invalid PIN '$badPin' must be rejected");
                }
            });

            // 2. Role eligibility: SUPER_ADMIN rejected, COMMON_FILING_STAFF allowed
            $this->test('SQR-02: Privileged roles excluded from Staff QR login', function () use ($pdo, $adminUserId, $staffUserId) {
                $adminElig = StaffQrCredentialService::checkUserEligibility($pdo, $adminUserId);
                $this->assert(!$adminElig['eligible'], 'SUPER_ADMIN must not be eligible for Staff QR login');

                $staffElig = StaffQrCredentialService::checkUserEligibility($pdo, $staffUserId);
                $this->assert($staffElig['eligible'], 'COMMON_FILING_STAFF must be eligible for Staff QR login');
            });

            // 3. Issue credential & verify ONLY digest is stored
            $this->test('SQR-03: Credential issuance stores SHA-256 digest only (never raw token)', function () use ($pdo, $adminUserId, $staffUserId, &$rawToken) {
                $res = StaffQrCredentialService::generateOrReplaceCredential($pdo, $adminUserId, $staffUserId, 'Initial test issue', '127.0.0.1');
                $this->assert($res['ok'] === true, 'Issuance succeeded');
                $rawToken = (string) $res['raw_token'];

                $row = $pdo->prepare('SELECT credential_digest, credential_status, pin_hash FROM staff_qr_credentials WHERE staff_qr_credential_id = :id');
                $row->execute([':id' => (int) $res['credential_id']]);
                $cred = $row->fetch();
                $this->assert($cred['credential_status'] === 'PENDING_PIN_SETUP', 'Initial status is PENDING_PIN_SETUP');
                $this->assert($cred['pin_hash'] === null, 'PIN hash is null before enrolment');
                $this->assert(hash_equals(hash('sha256', $rawToken), (string) $cred['credential_digest']), 'Stored digest matches SHA-256(rawToken)');
                $this->assert(!str_contains((string) $cred['credential_digest'], 'JT-STAFF-'), 'Raw prefix never stored in digest');
            });

            // 4. First-time PIN enrolment (requires current password + matching QR)
            $this->test('SQR-04: First-time PIN enrolment activates credential', function () use ($pdo, $staffUserId, $staffPassword, &$rawToken) {
                $badPwd = StaffQrCredentialService::setupOrRecoverPin($pdo, $staffUserId, 'WrongPass!1', $rawToken, '048291', '048291', '127.0.0.1');
                $this->assert(!$badPwd['ok'], 'Wrong password fails enrolment');

                $ok = StaffQrCredentialService::setupOrRecoverPin($pdo, $staffUserId, $staffPassword, $rawToken, '048291', '048291', '127.0.0.1');
                $this->assert($ok['ok'], 'Valid password + matching QR + valid leading-zero PIN activates credential');

                $cred = StaffQrCredentialService::getCredentialForUser($pdo, $staffUserId);
                $this->assert($cred['credential_status'] === 'ACTIVE', 'Status transitioned to ACTIVE');
                $this->assert((bool) $cred['has_pin'], 'PIN hash stored');
            });

            // 5. Full QR + PIN login, single-use challenge, session binding
            $this->test('SQR-05: Full QR + PIN login, single-use challenge & session binding', function () use ($pdo, $staffUserId, &$rawToken) {
                $_SESSION = [];
                $scan = StaffQrAuthService::initiateQrChallenge($pdo, $rawToken, '127.0.0.1', 'sess-a');
                $this->assert($scan['ok'] && $scan['message'] === StaffQrAuthService::GENERIC_SCAN_OK, 'Neutral scan message returned');
                $chToken = (string) $scan['challenge_token'];

                // Cross-session replay rejected
                $cross = StaffQrAuthService::verifyChallengeAndLogin($pdo, $chToken, '048291', '127.0.0.1', 'TestUA', 'sess-b');
                $this->assert(!$cross['ok'], 'Cross-session challenge rejected');

                // Fresh scan + valid PIN succeeds
                $scan2 = StaffQrAuthService::initiateQrChallenge($pdo, $rawToken, '127.0.0.1', 'sess-c');
                $chToken2 = (string) $scan2['challenge_token'];
                $login = StaffQrAuthService::verifyChallengeAndLogin($pdo, $chToken2, '048291', '127.0.0.1', 'TestUA', 'sess-c');
                $this->assert($login['ok'] === true, 'Valid QR + PIN login succeeded');
                $this->assert(($_SESSION['jt_auth_method'] ?? '') === 'STAFF_QR_PIN', 'Session auth_method set to STAFF_QR_PIN');

                // Check login_history auth_method
                $lh = $pdo->prepare("SELECT auth_method FROM login_history WHERE user_id = :uid AND event_outcome = 'SUCCESS' ORDER BY login_event_id DESC LIMIT 1");
                $lh->execute([':uid' => $staffUserId]);
                $this->assert((string) $lh->fetchColumn() === 'STAFF_QR_PIN', 'login_history records STAFF_QR_PIN');

                // Single-use replay rejected
                $replay = StaffQrAuthService::verifyChallengeAndLogin($pdo, $chToken2, '048291', '127.0.0.1', 'TestUA', 'sess-c');
                $this->assert(!$replay['ok'], 'Consumed challenge cannot be reused');
            });

            // 6. Strict QR type separation (bundle QR rejected at login; staff QR rejected at movement scanner)
            $this->test('SQR-06: Strict QR type separation between staff QR and bundle/doc QR', function () use ($pdo, $staffUserId, &$rawToken) {
                $fakeBundleQr = 'JT1-' . strtoupper(bin2hex(random_bytes(20)));
                $res = StaffQrAuthService::initiateQrChallenge($pdo, $fakeBundleQr, '127.0.0.1', 'sess-sep');
                $this->assert(!$res['ok'], 'Case bundle JT1- QR rejected at Staff QR login');

                // Staff QR rejected by QrScannerService::normalizeAndValidateToken()
                $rejected = false;
                try {
                    QrScannerService::normalizeAndValidateToken($rawToken);
                } catch (InvalidArgumentException) {
                    $rejected = true;
                }
                $this->assert($rejected, 'Staff QR JT-STAFF- rejected by movement QR scanner');
            });

            // 7. Persistent lockout after 5 failed PIN attempts & admin unlock
            $this->test('SQR-07: Persistent lockout after 5 failed PIN attempts and unlock', function () use ($pdo, $adminUserId, $staffUserId, &$rawToken) {
                for ($i = 1; $i <= 5; $i++) {
                    $scan = StaffQrAuthService::initiateQrChallenge($pdo, $rawToken, '10.0.0.' . $i, 'sess-lock-' . $i);
                    $fail = StaffQrAuthService::verifyChallengeAndLogin($pdo, (string) $scan['challenge_token'], '909090', '10.0.0.' . $i, 'TestUA', 'sess-lock-' . $i);
                    $this->assert(!$fail['ok'], "Wrong PIN attempt $i failed");
                }

                $cred = StaffQrCredentialService::getCredentialForUser($pdo, $staffUserId);
                $this->assert((int) $cred['failed_pin_attempts'] >= 5, 'Failed attempt counter persisted');
                $this->assert(!empty($cred['locked_until']), 'Credential temporarily locked');

                // Even correct PIN fails while locked
                $scanLocked = StaffQrAuthService::initiateQrChallenge($pdo, $rawToken, '10.0.0.9', 'sess-locked');
                $blocked = StaffQrAuthService::verifyChallengeAndLogin($pdo, (string) $scanLocked['challenge_token'], '048291', '10.0.0.9', 'TestUA', 'sess-locked');
                $this->assert(!$blocked['ok'], 'Locked credential blocks even valid PIN');

                // Super Admin unlock restores login
                $unlock = StaffQrCredentialService::unlockCredential($pdo, $adminUserId, $staffUserId, '127.0.0.1');
                $this->assert($unlock['ok'], 'Admin unlock succeeded');

                $scanOk = StaffQrAuthService::initiateQrChallenge($pdo, $rawToken, '10.0.0.10', 'sess-ok');
                $ok = StaffQrAuthService::verifyChallengeAndLogin($pdo, (string) $scanOk['challenge_token'], '048291', '10.0.0.10', 'TestUA', 'sess-ok');
                $this->assert($ok['ok'], 'Login works after admin unlock');
            });

            // 8. Reissue invalidates old QR & active QR session, audit redacts sensitive data
            $this->test('SQR-08: Reissue revokes previous QR & audit logs contain no raw secrets', function () use ($pdo, $adminUserId, $staffUserId, &$rawToken, &$newRawToken) {
                // Establish active QR session first
                $_SESSION = [];
                $scan = StaffQrAuthService::initiateQrChallenge($pdo, $rawToken, '127.0.0.1', 'sess-rev');
                StaffQrAuthService::verifyChallengeAndLogin($pdo, (string) $scan['challenge_token'], '048291', '127.0.0.1', 'TestUA', 'sess-rev');
                $this->assert(AuthService::resolveAuthenticatedUser($pdo) !== null, 'Active QR session resolves before revocation');

                // Reissue new QR
                $reissue = StaffQrCredentialService::generateOrReplaceCredential($pdo, $adminUserId, $staffUserId, 'Lost card', '127.0.0.1');
                $this->assert($reissue['ok'], 'Reissue succeeded');
                $newRawToken = (string) $reissue['raw_token'];

                // Old QR session immediately invalidated
                $this->assert(AuthService::resolveAuthenticatedUser($pdo) === null, 'Active QR session terminated after reissue/revocation');

                // Audit log redaction check
                $stmt = $pdo->prepare(
                    "SELECT COUNT(*) FROM audit_logs
                     WHERE module_code = 'STAFF_QR_AUTH'
                       AND (after_state::text LIKE :t1 OR after_state::text LIKE :t2 OR after_state::text LIKE '%048291%')"
                );
                $stmt->execute([':t1' => '%' . $rawToken . '%', ':t2' => '%' . $newRawToken . '%']);
                $this->assert((int) $stmt->fetchColumn() === 0, 'Audit logs contain zero raw QR tokens or plaintext PINs');
            });
        } finally {
            // Deactivate temporary test fixtures so P3-Admin-01 (last active Super Admin check) remains clean
            if ($adminUserId > 0) {
                $pdo->prepare("UPDATE user_assignments SET is_active = FALSE WHERE user_id = :uid")->execute([':uid' => $adminUserId]);
                $pdo->prepare("UPDATE users SET account_status = 'DEACTIVATED' WHERE user_id = :uid")->execute([':uid' => $adminUserId]);
            }
            if ($staffUserId > 0) {
                $pdo->prepare("UPDATE staff_qr_credentials SET credential_status = 'REVOKED', revoked_at = NOW(), revocation_reason = 'Test cleanup' WHERE user_id = :uid AND credential_status <> 'REVOKED'")->execute([':uid' => $staffUserId]);
                $pdo->prepare("UPDATE user_assignments SET is_active = FALSE WHERE user_id = :uid")->execute([':uid' => $staffUserId]);
                $pdo->prepare("UPDATE users SET account_status = 'DEACTIVATED' WHERE user_id = :uid")->execute([':uid' => $staffUserId]);
            }
            $_SESSION = [];
        }

        echo "Staff QR + PIN Summary: {$this->passed} passed, {$this->failed} failed." . PHP_EOL;
        return $this->failed === 0 ? 0 : 1;
    }

    private function ensureUser(
        PDO $pdo,
        string $username,
        string $roleCode,
        string $scope,
        ?int $courtId,
        ?int $sectionId,
        string $password
    ): int {
        $empCode = 'EMP-' . strtoupper(substr(hash('sha256', $username), 0, 10));
        $staffStmt = $pdo->prepare(
            "INSERT INTO staff (employee_code, full_name, designation, is_active)
             VALUES (:ec, :fn, 'Test Staff', TRUE)
             RETURNING staff_id"
        );
        $staffStmt->execute([':ec' => $empCode, ':fn' => 'Test ' . $username]);
        $staffId = (int) $staffStmt->fetchColumn();

        $userStmt = $pdo->prepare(
            "INSERT INTO users (staff_id, username, password_hash, account_status, must_change_password)
             VALUES (:sid, :un, :ph, 'ACTIVE', FALSE)
             RETURNING user_id"
        );
        $userStmt->execute([
            ':sid' => $staffId,
            ':un'  => strtolower($username),
            ':ph'  => password_hash($password, PASSWORD_DEFAULT),
        ]);
        $userId = (int) $userStmt->fetchColumn();

        $roleId = (int) $pdo->query("SELECT role_id FROM roles WHERE role_code = " . $pdo->quote($roleCode))->fetchColumn();
        $assignStmt = $pdo->prepare(
            "INSERT INTO user_assignments (user_id, role_id, assignment_scope, court_id, section_id, is_primary, is_active)
             VALUES (:uid, :rid, :sc, :cid, :sid, TRUE, TRUE)"
        );
        $assignStmt->execute([
            ':uid' => $userId,
            ':rid' => $roleId,
            ':sc'  => $scope,
            ':cid' => $courtId,
            ':sid' => $sectionId,
        ]);

        return $userId;
    }

    private function test(string $name, callable $fn): void
    {
        try {
            $fn();
            $this->passed++;
            echo "  [PASS] {$name}" . PHP_EOL;
        } catch (Throwable $e) {
            $this->failed++;
            echo "  [FAIL] {$name}: {$e->getMessage()}" . PHP_EOL;
        }
    }

    private function assert(bool $condition, string $message): void
    {
        if (!$condition) {
            throw new RuntimeException($message);
        }
    }
}

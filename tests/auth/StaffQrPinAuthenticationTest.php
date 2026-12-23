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

            // 9. Authenticated HTTP integration test: Generate -> Print QR Card -> Enrol PIN -> QR+PIN Login
            $this->test('SQR-09: HTTP end-to-end QR generate, print_qr.php valid SVG (200), PIN enrolment & QR login', function () use ($adminUserId, $staffUserId, $staffUsername, $staffPassword, $pdo) {
                $adminUsername = (string) $pdo->query('SELECT username FROM users WHERE user_id = ' . (int) $adminUserId)->fetchColumn();
                $port = random_int(19000, 19499);
                $baseUrl = 'http://127.0.0.1:' . $port;
                $env = getenv();
                $env['JUDICIAL_TRACK_DB_PROFILE'] = 'test';
                $proc = proc_open(
                    [PHP_BINARY, '-S', '127.0.0.1:' . $port, $this->root . '/router.php'],
                    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                    $pipes,
                    $this->root,
                    $env
                );
                $ready = false;
                for ($i = 0; $i < 30; $i++) {
                    $fp = @fsockopen('127.0.0.1', $port, $en, $es, 0.2);
                    if (is_resource($fp)) { fclose($fp); $ready = true; break; }
                    usleep(100000);
                }
                if (!$ready) {
                    if (is_resource($proc)) { proc_terminate($proc); proc_close($proc); }
                    throw new RuntimeException('Built-in PHP server failed to start for SQR-09.');
                }

                $http = static function (string $url, ?array $post, string &$ck): array {
                    $ch = curl_init($url);
                    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
                    curl_setopt($ch, CURLOPT_TIMEOUT, 15);
                    if ($ck !== '') { curl_setopt($ch, CURLOPT_COOKIE, $ck); }
                    $hdrs = [];
                    curl_setopt($ch, CURLOPT_HEADERFUNCTION, static function ($c, $l) use (&$hdrs): int {
                        $hdrs[] = trim($l);
                        return strlen($l);
                    });
                    if ($post !== null) {
                        curl_setopt($ch, CURLOPT_POST, true);
                        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
                    }
                    $body = (string) curl_exec($ch);
                    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                    curl_close($ch);
                    foreach ($hdrs as $h) {
                        if (stripos($h, 'Set-Cookie:') === 0) {
                            $ck = trim(explode(';', substr($h, 11), 2)[0]);
                        }
                    }
                    return ['code' => $code, 'body' => $body, 'headers' => implode("\n", $hdrs)];
                };

                try {
                    // a. Super Admin login via HTTP
                    $adminCk = '';
                    $loginPage = $http($baseUrl . '/login.php', null, $adminCk);
                    preg_match('/name="csrf_token"[^>]*value="([^"]+)"/', $loginPage['body'], $m);
                    $loginRes = $http($baseUrl . '/login.php', [
                        'csrf_token'   => $m[1] ?? '',
                        'login_method' => 'password',
                        'username'     => $adminUsername,
                        'password'     => $staffPassword,
                    ], $adminCk);
                    $this->assert($loginRes['code'] === 302, 'Super Admin HTTP login redirects cleanly');

                    // b. Open User Details & trigger Generate / Replace QR (no admin password field required)
                    $detailPage = $http($baseUrl . '/admin/users/index.php?view=' . $staffUserId, null, $adminCk);
                    $this->assert($detailPage['code'] === 200, 'User Details page renders HTTP 200');
                    $this->assert(!str_contains($detailPage['body'], 'Confirm Admin Password'), 'Confirm Admin Password field removed from Staff QR management UI');
                    $this->assert(!str_contains($detailPage['body'], 'name="admin_password"'), 'No admin_password input inside Staff QR management forms');
                    preg_match('/name="csrf_token"[^>]*value="([^"]+)"/', $detailPage['body'], $m2);
                    $genAction = str_contains($detailPage['body'], 'value="qr_replace"') ? 'qr_replace' : 'qr_generate';
                    $genRes = $http($baseUrl . '/admin/users/index.php?view=' . $staffUserId, [
                        'csrf_token' => $m2[1] ?? '',
                        'action'     => $genAction,
                        'user_id'    => (string) $staffUserId,
                    ], $adminCk);
                    $this->assert($genRes['code'] === 302, 'Generate/Replace Staff QR redirects cleanly without admin password');

                    // c. Open actual print endpoint /admin/users/print_qr.php
                    $printRes = $http($baseUrl . '/admin/users/print_qr.php?user_id=' . $staffUserId, null, $adminCk);
                    $hasPhpErr = (bool) preg_match('/(TypeError:|Fatal error:|Uncaught |Warning:|Notice:|Deprecated:|Stack trace:)/i', $printRes['body']);
                    $this->assert($printRes['code'] === 200, 'print_qr.php returns HTTP 200 (got ' . $printRes['code'] . ')');
                    $this->assert(!$hasPhpErr, 'print_qr.php contains zero PHP errors or stack traces');
                    $this->assert(str_contains($printRes['body'], '<svg') && str_contains($printRes['body'], '</svg>'), 'print_qr.php renders valid inline SVG');
                    $this->assert(!str_contains($printRes['body'], '<?xml'), 'Inline SVG XML header stripped cleanly');
                    $this->assert(!str_contains($printRes['body'], 'JT-STAFF-'), 'Raw Staff QR token never printed as HTML text');
                    $this->assert(!str_contains($printRes['body'], $staffUsername), 'Staff username not exposed on QR ID card');
                    $this->assert(stripos($printRes['headers'], 'no-store') !== false, 'print_qr.php sends Cache-Control: no-store');

                    // d. Verify Staff QR generation -> PIN enrolment -> HTTP QR+PIN login works end-to-end
                    $freshCred = StaffQrCredentialService::generateOrReplaceCredential($pdo, $adminUserId, $staffUserId, 'HTTP login check', '127.0.0.1');
                    $freshToken = (string) $freshCred['raw_token'];

                    $staffCk = '';
                    $sLoginPage = $http($baseUrl . '/login.php', null, $staffCk);
                    preg_match('/name="csrf_token"[^>]*value="([^"]+)"/', $sLoginPage['body'], $sm);
                    $http($baseUrl . '/login.php', [
                        'csrf_token'   => $sm[1] ?? '',
                        'login_method' => 'password',
                        'username'     => $staffUsername,
                        'password'     => $staffPassword,
                    ], $staffCk);

                    $pinPage = $http($baseUrl . '/account/qr-pin.php', null, $staffCk);
                    $this->assert($pinPage['code'] === 200, 'Account QR & PIN settings renders HTTP 200');
                    preg_match('/name="csrf_token"[^>]*value="([^"]+)"/', $pinPage['body'], $pm);
                    $enrolRes = $http($baseUrl . '/account/qr-pin.php', [
                        'csrf_token'       => $pm[1] ?? '',
                        'action'           => 'setup_or_recover_pin',
                        'current_password' => $staffPassword,
                        'staff_qr_token'   => $freshToken,
                        'new_pin'          => '059283',
                        'confirm_pin'      => '059283',
                    ], $staffCk);
                    $this->assert($enrolRes['code'] === 200 && str_contains($enrolRes['body'], 'now active'), 'Staff PIN enrolment succeeds via HTTP');

                    // Log in with fresh session via /auth/qr_scan.php + /login.php (QR+PIN)
                    $qrCk = '';
                    $qLoginPage = $http($baseUrl . '/login.php', null, $qrCk);
                    preg_match('/name="csrf_token"[^>]*value="([^"]+)"/', $qLoginPage['body'], $qm);
                    $qCsrf = $qm[1] ?? '';

                    $scanRes = $http($baseUrl . '/auth/qr_scan.php', [
                        'csrf_token' => $qCsrf,
                        'qr_token'   => $freshToken,
                    ], $qrCk);
                    $scanData = json_decode($scanRes['body'], true);
                    $this->assert($scanRes['code'] === 200 && is_array($scanData) && ($scanData['ok'] ?? false) === true, '/auth/qr_scan.php accepts newly issued Staff QR');

                    $qrLoginRes = $http($baseUrl . '/login.php', [
                        'csrf_token'      => $qCsrf,
                        'login_method'    => 'staff_qr_pin',
                        'challenge_token' => (string) ($scanData['challenge_token'] ?? ''),
                        'secret_pin'      => '059283',
                    ], $qrCk);
                    $this->assert($qrLoginRes['code'] === 302 && stripos($qrLoginRes['headers'], '/filing/dashboard.php') !== false, 'QR + PIN login redirects to Common Filing dashboard');

                    // e. Verify Upload QR Code Image UI renders when enabled in dev/test
                    $this->assert(str_contains($qLoginPage['body'], 'staff-qr-image-input'), 'login.php shows Upload QR Code Image input when flag enabled');
                    $this->assert(str_contains($qLoginPage['body'], 'staff-qr-image-decode.js'), 'login.php loads local staff-qr-image-decode.js when flag enabled');
                    $this->assert(str_contains($pinPage['body'], 'acct-qr-image-input'), 'account/qr-pin.php shows Upload QR Code Image input when flag enabled');
                } finally {
                    foreach ($pipes as $p) {
                        if (is_resource($p)) { fclose($p); }
                    }
                    proc_terminate($proc);
                    proc_close($proc);
                }
            });

            // 10. Upload QR Code Image flag, JS safety invariants, expired challenge & wrong PIN rejection
            $this->test('SQR-10: QR image upload flag, JS security checks, expired challenge & wrong PIN rejection', function () use ($pdo, $adminUserId, $staffUserId) {
                // Env flag toggle check
                $origFlag = getenv('STAFF_QR_IMAGE_UPLOAD_ENABLED');
                putenv('STAFF_QR_IMAGE_UPLOAD_ENABLED=false');
                $this->assert(!StaffQrCredentialService::isImageUploadEnabled(), 'Image upload disabled when flag is false');
                putenv('STAFF_QR_IMAGE_UPLOAD_ENABLED=true');
                $this->assert(StaffQrCredentialService::isImageUploadEnabled(), 'Image upload enabled when flag is true');
                if ($origFlag === false) {
                    putenv('STAFF_QR_IMAGE_UPLOAD_ENABLED');
                } else {
                    putenv('STAFF_QR_IMAGE_UPLOAD_ENABLED=' . $origFlag);
                }

                // Static JS security checks on staff-qr-image-decode.js
                $jsPath = $this->root . '/assets/js/staff-qr-image-decode.js';
                $js = (string) file_get_contents($jsPath);
                $this->assert($js !== '', 'staff-qr-image-decode.js exists and is readable');
                $this->assert(str_contains($js, '5 * 1024 * 1024'), 'JS enforces 5 MB file size limit');
                $this->assert(str_contains($js, '4096'), 'JS enforces safe dimension limit');
                $this->assert(str_contains($js, 'image/png') && str_contains($js, 'image/jpeg') && str_contains($js, 'image/webp'), 'JS allows PNG/JPEG/WEBP');
                $this->assert(str_contains($js, 'JT1-'), 'JS rejects bundle/document QR codes');
                $this->assert(!str_contains($js, 'console.log'), 'JS contains zero console.log calls');
                $this->assert(!str_contains($js, 'localStorage') && !str_contains($js, 'sessionStorage'), 'JS never writes to browser storage');

                // Issue fresh QR, enrol PIN, verify wrong PIN and expired challenge rejected
                $issued = StaffQrCredentialService::generateOrReplaceCredential($pdo, $adminUserId, $staffUserId, 'SQR-10 test', '127.0.0.1');
                $tok = (string) $issued['raw_token'];
                $enrol = StaffQrCredentialService::setupOrRecoverPin($pdo, $staffUserId, 'TestPassword#2026!', $tok, '074192', '074192', '127.0.0.1');
                $this->assert($enrol['ok'], 'PIN enrolled for SQR-10');

                // Wrong PIN rejected
                $s1 = StaffQrAuthService::initiateQrChallenge($pdo, $tok, '127.0.0.1', 'sqr10-wrong');
                $wrongRes = StaffQrAuthService::verifyChallengeAndLogin($pdo, (string) $s1['challenge_token'], '829304', '127.0.0.1', 'TestUA', 'sqr10-wrong');
                $this->assert(!$wrongRes['ok'], 'Wrong PIN rejected');

                // Expired challenge rejected
                $s2 = StaffQrAuthService::initiateQrChallenge($pdo, $tok, '127.0.0.1', 'sqr10-exp');
                $expDigest = hash('sha256', (string) $s2['challenge_token']);
                $pdo->prepare("UPDATE staff_qr_auth_challenges SET expires_at = NOW() - INTERVAL '5 minutes' WHERE challenge_token_digest = :cd")
                    ->execute([':cd' => $expDigest]);
                $expRes = StaffQrAuthService::verifyChallengeAndLogin($pdo, (string) $s2['challenge_token'], '074192', '127.0.0.1', 'TestUA', 'sqr10-exp');
                $this->assert(!$expRes['ok'], 'Expired challenge rejected');
            });

            // 11. Simplified first-time activation on login.php & Forgot Secret PIN recovery
            $this->test('SQR-11: Direct login.php first-time PIN activation, duplicate/expired/disabled/revoked guards, Forgot PIN reset & account-wide lock', function () use ($pdo, $adminUserId, $staffUserId, $staffPassword) {
                // Issue fresh PENDING_PIN_SETUP credential
                $issued = StaffQrCredentialService::generateOrReplaceCredential($pdo, $adminUserId, $staffUserId, 'SQR-11 activation', '127.0.0.1');
                $tok = (string) $issued['raw_token'];

                // Scan returns SETUP flow without exposing identity
                $scanSetup = StaffQrAuthService::initiateQrChallenge($pdo, $tok, '127.0.0.1', 'sqr11-s1');
                $this->assert($scanSetup['ok'] && ($scanSetup['flow'] ?? '') === 'SETUP', 'PENDING_PIN_SETUP scan returns SETUP flow');
                $this->assert(!isset($scanSetup['username']) && !isset($scanSetup['full_name']), 'No staff identity exposed before auth');

                // Wrong password rejected
                $badPwd = StaffQrAuthService::activatePinAndLogin($pdo, (string) $scanSetup['challenge_token'], 'WrongPwd!99', '083625', '083625', '127.0.0.1', 'TestUA', 'sqr11-s1');
                $this->assert(!$badPwd['ok'], 'Wrong password fails first-time activation');

                // Mismatch & weak PIN rejected
                $mismatch = StaffQrAuthService::activatePinAndLogin($pdo, (string) $scanSetup['challenge_token'], $staffPassword, '083625', '083626', '127.0.0.1', 'TestUA', 'sqr11-s1');
                $this->assert(!$mismatch['ok'], 'PIN mismatch rejected');
                $weak = StaffQrAuthService::activatePinAndLogin($pdo, (string) $scanSetup['challenge_token'], $staffPassword, '123456', '123456', '127.0.0.1', 'TestUA', 'sqr11-s1');
                $this->assert(!$weak['ok'], 'Weak PIN rejected');

                // Reset failed attempts counter from wrong-password check & complete activation
                $pdo->prepare('UPDATE users SET failed_login_attempts = 0, locked_until = NULL WHERE user_id = :uid')->execute([':uid' => $staffUserId]);
                $activate = StaffQrAuthService::activatePinAndLogin($pdo, (string) $scanSetup['challenge_token'], $staffPassword, '083625', '083625', '127.0.0.1', 'TestUA', 'sqr11-s1');
                $this->assert($activate['ok'] && ($activate['redirect_url'] ?? '') === '/filing/dashboard.php', 'First-time activation signs in and redirects directly to dashboard');

                // Duplicate activation on already-ACTIVE credential rejected
                $scanActive = StaffQrAuthService::initiateQrChallenge($pdo, $tok, '127.0.0.1', 'sqr11-dup');
                $this->assert(($scanActive['flow'] ?? '') === 'LOGIN', 'Activated credential returns LOGIN flow');
                $dup = StaffQrAuthService::activatePinAndLogin($pdo, (string) $scanActive['challenge_token'], $staffPassword, '094713', '094713', '127.0.0.1', 'TestUA', 'sqr11-dup');
                $this->assert(!$dup['ok'], 'Already-activated credential cannot repeat first-time setup');

                // Forgot Secret PIN recovery resets PIN and rejects old PIN (distinct test IPs avoid hitting shared 127.0.0.1 suite window)
                $scanReset = StaffQrAuthService::initiateQrChallenge($pdo, $tok, '10.1.0.1', 'sqr11-rst');
                $rstOk = StaffQrAuthService::resetPinAndLogin($pdo, (string) $scanReset['challenge_token'], $staffPassword, '094713', '094713', '10.1.0.1', 'TestUA', 'sqr11-rst');
                $this->assert($rstOk['ok'], 'Forgot Secret PIN recovery succeeds');

                $scanOldPin = StaffQrAuthService::initiateQrChallenge($pdo, $tok, '10.1.0.2', 'sqr11-old');
                $oldPinFail = StaffQrAuthService::verifyChallengeAndLogin($pdo, (string) $scanOldPin['challenge_token'], '083625', '10.1.0.2', 'TestUA', 'sqr11-old');
                $this->assert(!$oldPinFail['ok'], 'Previous PIN rejected after reset');

                $scanNewPin = StaffQrAuthService::initiateQrChallenge($pdo, $tok, '10.1.0.3', 'sqr11-new');
                $newPinOk = StaffQrAuthService::verifyChallengeAndLogin($pdo, (string) $scanNewPin['challenge_token'], '094713', '10.1.0.3', 'TestUA', 'sqr11-new');
                $this->assert($newPinOk['ok'], 'New PIN succeeds after reset');

                // Account-wide lock blocks regular PIN login too
                $pdo->prepare("UPDATE users SET locked_until = NOW() + INTERVAL '15 minutes' WHERE user_id = :uid")->execute([':uid' => $staffUserId]);
                $scanLocked = StaffQrAuthService::initiateQrChallenge($pdo, $tok, '10.1.0.4', 'sqr11-lock');
                $lockedRes = StaffQrAuthService::verifyChallengeAndLogin($pdo, (string) $scanLocked['challenge_token'], '094713', '10.1.0.4', 'TestUA', 'sqr11-lock');
                $this->assert(!$lockedRes['ok'], 'Account-wide lock cannot be bypassed via QR+PIN');
                $pdo->prepare('UPDATE users SET failed_login_attempts = 0, locked_until = NULL WHERE user_id = :uid')->execute([':uid' => $staffUserId]);

                // Disabled QR rejected
                StaffQrCredentialService::setEnabled($pdo, $adminUserId, $staffUserId, false, '10.1.0.5');
                $scanDis = StaffQrAuthService::initiateQrChallenge($pdo, $tok, '10.1.0.5', 'sqr11-dis');
                $disRes = StaffQrAuthService::verifyChallengeAndLogin($pdo, (string) $scanDis['challenge_token'], '094713', '10.1.0.5', 'TestUA', 'sqr11-dis');
                $this->assert(!$disRes['ok'], 'Disabled QR rejected');

                // Mandatory password change flag preserved on direct QR activation
                $pdo->prepare('UPDATE users SET must_change_password = TRUE WHERE user_id = :uid')->execute([':uid' => $staffUserId]);
                StaffQrCredentialService::setEnabled($pdo, $adminUserId, $staffUserId, true, '10.1.0.6');
                $scanMc = StaffQrAuthService::initiateQrChallenge($pdo, $tok, '10.1.0.6', 'sqr11-mc');
                $mcRes = StaffQrAuthService::verifyChallengeAndLogin($pdo, (string) $scanMc['challenge_token'], '094713', '10.1.0.6', 'TestUA', 'sqr11-mc');
                $this->assert($mcRes['ok'] && ($mcRes['must_change_password'] ?? false) === true, 'Mandatory password change flag preserved');
                $pdo->prepare('UPDATE users SET must_change_password = FALSE WHERE user_id = :uid')->execute([':uid' => $staffUserId]);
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
        $fullName = 'Test Staff ' . strtoupper(substr(hash('sha256', $username), 0, 6));
        $staffStmt = $pdo->prepare(
            "INSERT INTO staff (employee_code, full_name, designation, is_active)
             VALUES (:ec, :fn, 'Test Staff', TRUE)
             RETURNING staff_id"
        );
        $staffStmt->execute([':ec' => $empCode, ':fn' => $fullName]);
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

<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Staff QR Code Scan + Secret PIN Authentication Service
 *
 * Implements the two-step, single-use, session-bound challenge flow:
 * 1. initiateQrChallenge(): scans JT-STAFF-<64 hex>, validates format, stores
 *    single-use expiring DB challenge bound to the session hash, and returns
 *    a neutral generic response WITHOUT exposing staff identity.
 * 2. verifyChallengeAndLogin(): validates challenge, session binding, expiry,
 *    rate limit, secret PIN, and rechecks account/staff/assignment/role
 *    eligibility inside a row-locked transaction before establishing session.
 */

if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(403);
    exit('Access denied.');
}

require_once __DIR__ . '/StaffQrCredentialService.php';

final class StaffQrAuthService
{
    public const GENERIC_SCAN_OK = 'QR code detected. Please enter your secret PIN.';
    public const GENERIC_SCAN_SETUP = 'QR code detected. Please set your 6-digit secret PIN to activate.';
    public const GENERIC_LOGIN_FAILURE = 'Unable to sign in. Check your QR code and PIN.';
    public const GENERIC_ACTIVATION_FAILURE = 'Unable to activate your Staff QR. Please check your password and PIN.';
    public const GENERIC_RESET_FAILURE = 'Unable to reset your Secret PIN. Please check your password and PIN.';

    /**
     * Step 1: Validate scanned QR token and create a single-use challenge.
     * Always returns neutral status for valid-format staff QR codes to prevent
     * account/status enumeration before PIN verification.
     *
     * @return array{ok: bool, message: string, challenge_token?: string, expires_in?: int}
     */
    public static function initiateQrChallenge(
        PDO $pdo,
        string $rawToken,
        ?string $sourceIp = null,
        ?string $sessionId = null
    ): array {
        $trimmed = trim($rawToken);
        if (StaffQrCredentialService::isCaseOrDocumentQr($trimmed)) {
            AuditService::log(
                $pdo,
                null,
                'STAFF_QR_AUTH',
                'STAFF_QR_REJECTED_BUNDLE_DOC_QR',
                'staff_qr_credentials',
                'NON_STAFF_QR',
                null,
                ['result' => 'REJECTED_WRONG_QR_TYPE'],
                $sourceIp
            );
            return [
                'ok'      => false,
                'message' => self::GENERIC_LOGIN_FAILURE,
            ];
        }

        if (!StaffQrCredentialService::isValidStaffQrFormat($trimmed)) {
            AuditService::log(
                $pdo,
                null,
                'STAFF_QR_AUTH',
                'STAFF_QR_SCAN_INVALID_FORMAT',
                'staff_qr_credentials',
                'INVALID_FORMAT',
                null,
                ['result' => 'INVALID_FORMAT'],
                $sourceIp
            );
            return [
                'ok'      => false,
                'message' => self::GENERIC_LOGIN_FAILURE,
            ];
        }

        $digest = StaffQrCredentialService::digestToken($trimmed);
        $sessionHash = StaffQrCredentialService::hashSessionId($sessionId);
        $ttl = StaffQrCredentialService::getChallengeTtlSeconds();

        $stmt = $pdo->prepare(
            "SELECT staff_qr_credential_id, user_id, credential_version, credential_status
             FROM staff_qr_credentials
             WHERE credential_digest = :digest
             LIMIT 1"
        );
        $stmt->execute([':digest' => $digest]);
        $cred = $stmt->fetch();

        // To prevent enumeration, always issue a random challenge token to the client.
        // If no credential exists, we still return GENERIC_SCAN_OK without storing a DB row
        // (Step 2 will cleanly fail with GENERIC_LOGIN_FAILURE).
        $challengeToken = bin2hex(random_bytes(32));
        $challengeDigest = hash('sha256', $challengeToken);

        // Expire any previous pending challenges for this browser session
        $pdo->prepare(
            "UPDATE staff_qr_auth_challenges
             SET status = 'EXPIRED'
             WHERE session_hash = :sh AND status = 'PENDING'"
        )->execute([':sh' => $sessionHash]);

        if ($cred !== false) {
            $pdo->prepare(
                sprintf(
                    "INSERT INTO staff_qr_auth_challenges (
                        challenge_token_digest, credential_id, user_id, credential_version,
                        session_hash, status, source_ip, expires_at
                     ) VALUES (
                        :cd, :cid, :uid, :ver,
                        :sh, 'PENDING', :ip, NOW() + INTERVAL '%d seconds'
                     )",
                    $ttl
                )
            )->execute([
                ':cd'  => $challengeDigest,
                ':cid' => (int) $cred['staff_qr_credential_id'],
                ':uid' => (int) $cred['user_id'],
                ':ver' => (int) $cred['credential_version'],
                ':sh'  => $sessionHash,
                ':ip'  => $sourceIp,
            ]);
        }

        $_SESSION['jt_pending_qr_challenge'] = $challengeToken;

        $flow = 'LOGIN';
        $message = self::GENERIC_SCAN_OK;
        if ($cred !== false && (string) $cred['credential_status'] === 'PENDING_PIN_SETUP') {
            $flow = 'SETUP';
            $message = self::GENERIC_SCAN_SETUP;
        }

        return [
            'ok'              => true,
            'flow'            => $flow,
            'message'         => $message,
            'challenge_token' => $challengeToken,
            'expires_in'      => $ttl,
        ];
    }

    /**
     * Step 2: Verify single-use challenge + secret PIN and establish authenticated session.
     *
     * @return array{ok: bool, message: string, must_change_password: bool, is_super_admin: bool, redirect_url?: string}
     */
    public static function verifyChallengeAndLogin(
        PDO $pdo,
        string $submittedChallengeToken,
        string $pin,
        ?string $sourceIp = null,
        ?string $userAgent = null,
        ?string $sessionId = null
    ): array {
        $fail = [
            'ok'                   => false,
            'message'              => self::GENERIC_LOGIN_FAILURE,
            'must_change_password' => false,
            'is_super_admin'       => false,
        ];

        $challengeToken = trim($submittedChallengeToken);
        if ($challengeToken === '') {
            $challengeToken = (string) ($_SESSION['jt_pending_qr_challenge'] ?? '');
        }
        if ($challengeToken === '' || preg_match('/^[0-9a-f]{64}$/', $challengeToken) !== 1) {
            return $fail;
        }

        $challengeDigest = hash('sha256', $challengeToken);
        $sessionHash = StaffQrCredentialService::hashSessionId($sessionId);
        $maxAttempts = StaffQrCredentialService::getMaxFailedAttempts();
        $lockMinutes = StaffQrCredentialService::getLockMinutes();

        // IP sliding-window rate limit check (shared workstations get higher threshold)
        if ($sourceIp !== null && self::isIpRateLimited($pdo, $sourceIp, $maxAttempts * 3)) {
            self::recordLoginHistory($pdo, null, 'qr-auth', 'ACCOUNT_LOCKED', $sourceIp, $userAgent);
            return $fail;
        }

        $pdo->beginTransaction();
        try {
            $chStmt = $pdo->prepare(
                "SELECT challenge_id, credential_id, user_id, credential_version, session_hash, status, expires_at
                 FROM staff_qr_auth_challenges
                 WHERE challenge_token_digest = :cd
                 FOR UPDATE"
            );
            $chStmt->execute([':cd' => $challengeDigest]);
            $challenge = $chStmt->fetch();

            if ($challenge === false) {
                $pdo->rollBack();
                unset($_SESSION['jt_pending_qr_challenge']);
                self::recordLoginHistory($pdo, null, 'qr-auth', 'INVALID_CREDENTIALS', $sourceIp, $userAgent);
                return $fail;
            }

            $challengeId = (int) $challenge['challenge_id'];
            $credentialId = (int) $challenge['credential_id'];
            $userId = (int) $challenge['user_id'];

            // Verify single-use, session binding, and expiry
            if (
                (string) $challenge['status'] !== 'PENDING'
                || !hash_equals((string) $challenge['session_hash'], $sessionHash)
                || strtotime((string) $challenge['expires_at']) < time()
            ) {
                $newStatus = (string) $challenge['status'] === 'PENDING' ? 'EXPIRED' : (string) $challenge['status'];
                $pdo->prepare('UPDATE staff_qr_auth_challenges SET status = :st WHERE challenge_id = :id')
                    ->execute([':st' => $newStatus, ':id' => $challengeId]);
                $pdo->commit();
                unset($_SESSION['jt_pending_qr_challenge']);
                self::recordLoginHistory($pdo, $userId, 'qr-auth', 'INVALID_CREDENTIALS', $sourceIp, $userAgent);
                AuditService::log(
                    $pdo,
                    $userId,
                    'STAFF_QR_AUTH',
                    'STAFF_QR_CHALLENGE_REJECTED',
                    'staff_qr_auth_challenges',
                    (string) $challengeId,
                    null,
                    ['reason' => 'EXPIRED_OR_REUSED_OR_SESSION_MISMATCH', 'result' => 'DENIED'],
                    $sourceIp
                );
                return $fail;
            }

            // Lock and recheck credential row
            $credStmt = $pdo->prepare(
                "SELECT staff_qr_credential_id, user_id, credential_version, credential_status,
                        pin_hash, failed_pin_attempts, locked_until
                 FROM staff_qr_credentials
                 WHERE staff_qr_credential_id = :cid
                 FOR UPDATE"
            );
            $credStmt->execute([':cid' => $credentialId]);
            $cred = $credStmt->fetch();

            $uStmt = $pdo->prepare(
                "SELECT u.user_id, u.username, u.account_status, u.must_change_password,
                        u.locked_until, s.is_active AS staff_is_active
                 FROM users u
                 JOIN staff s ON s.staff_id = u.staff_id
                 WHERE u.user_id = :uid
                 LIMIT 1"
            );
            $uStmt->execute([':uid' => $userId]);
            $userRow = $uStmt->fetch();

            $username = $userRow !== false ? (string) $userRow['username'] : 'qr-auth';

            // Consume challenge unconditionally (single-use enforcement)
            $pdo->prepare(
                "UPDATE staff_qr_auth_challenges
                 SET status = 'CONSUMED', consumed_at = NOW()
                 WHERE challenge_id = :id"
            )->execute([':id' => $challengeId]);
            unset($_SESSION['jt_pending_qr_challenge']);

            // Recheck credential status & version
            if (
                $cred === false
                || $userRow === false
                || (string) $cred['credential_status'] !== 'ACTIVE'
                || (int) $cred['credential_version'] !== (int) $challenge['credential_version']
                || empty($cred['pin_hash'])
            ) {
                $pdo->commit();
                self::recordLoginHistory($pdo, $userId, $username, 'ACCOUNT_INACTIVE', $sourceIp, $userAgent);
                AuditService::log(
                    $pdo,
                    $userId,
                    'STAFF_QR_AUTH',
                    'STAFF_QR_LOGIN_FAILED_STATUS',
                    'staff_qr_credentials',
                    (string) $credentialId,
                    null,
                    ['result' => 'CREDENTIAL_NOT_ACTIVE'],
                    $sourceIp
                );
                return $fail;
            }

            // Check credential temporary lock AND account-wide lock
            $userLocked = !empty($userRow['locked_until']) && strtotime((string) $userRow['locked_until']) > time();
            if ($userLocked || (!empty($cred['locked_until']) && strtotime((string) $cred['locked_until']) > time())) {
                $pdo->commit();
                self::recordLoginHistory($pdo, $userId, $username, 'ACCOUNT_LOCKED', $sourceIp, $userAgent);
                AuditService::log(
                    $pdo,
                    $userId,
                    'STAFF_QR_AUTH',
                    'STAFF_QR_LOGIN_LOCKED',
                    'staff_qr_credentials',
                    (string) $credentialId,
                    null,
                    ['result' => 'LOCKED'],
                    $sourceIp
                );
                return $fail;
            }

            // Verify secret PIN
            if (!StaffQrCredentialService::verifyPin($pin, (string) $cred['pin_hash'])) {
                $newFailed = ((int) $cred['failed_pin_attempts']) + 1;
                $lockSql = $newFailed >= $maxAttempts
                    ? sprintf("NOW() + INTERVAL '%d minutes'", $lockMinutes)
                    : 'NULL';

                $pdo->prepare(
                    "UPDATE staff_qr_credentials
                     SET failed_pin_attempts = :attempts,
                         locked_until = $lockSql
                     WHERE staff_qr_credential_id = :cid"
                )->execute([':attempts' => $newFailed, ':cid' => $credentialId]);

                $outcome = $newFailed >= $maxAttempts ? 'ACCOUNT_LOCKED' : 'INVALID_CREDENTIALS';
                self::recordLoginHistory($pdo, $userId, $username, $outcome, $sourceIp, $userAgent);
                AuditService::log(
                    $pdo,
                    $userId,
                    'STAFF_QR_AUTH',
                    'STAFF_QR_LOGIN_FAILED',
                    'staff_qr_credentials',
                    (string) $credentialId,
                    null,
                    ['result' => $outcome, 'failed_attempts' => $newFailed],
                    $sourceIp
                );
                $pdo->commit();
                return $fail;
            }

            // Recheck account active, staff active, single active assignment & eligible role
            if ((string) $userRow['account_status'] !== 'ACTIVE' || !(bool) $userRow['staff_is_active']) {
                $pdo->commit();
                self::recordLoginHistory($pdo, $userId, $username, 'ACCOUNT_INACTIVE', $sourceIp, $userAgent);
                return $fail;
            }

            $assignments = AuthService::fetchActiveAssignments($pdo, $userId);
            if (count($assignments) !== 1) {
                $pdo->commit();
                self::recordLoginHistory($pdo, $userId, $username, 'ACCOUNT_INACTIVE', $sourceIp, $userAgent);
                return $fail;
            }

            $singleAssignment = $assignments[0];
            if (!StaffQrCredentialService::isRoleEligible((string) ($singleAssignment['role_code'] ?? ''))) {
                $pdo->commit();
                self::recordLoginHistory($pdo, $userId, $username, 'ACCOUNT_INACTIVE', $sourceIp, $userAgent);
                AuditService::log(
                    $pdo,
                    $userId,
                    'STAFF_QR_AUTH',
                    'STAFF_QR_ROLE_NOT_ELIGIBLE',
                    'staff_qr_credentials',
                    (string) $credentialId,
                    null,
                    ['role_code' => (string) ($singleAssignment['role_code'] ?? ''), 'result' => 'DENIED'],
                    $sourceIp
                );
                return $fail;
            }

            // Transparent PIN hash upgrade if algorithm parameters changed
            if (StaffQrCredentialService::pinNeedsRehash((string) $cred['pin_hash'])) {
                $rehashed = StaffQrCredentialService::hashPin($pin);
                $pdo->prepare('UPDATE staff_qr_credentials SET pin_hash = :h WHERE staff_qr_credential_id = :cid')
                    ->execute([':h' => $rehashed, ':cid' => $credentialId]);
            }

            // Reset counters and update last_used_at
            $pdo->prepare(
                "UPDATE staff_qr_credentials
                 SET failed_pin_attempts = 0,
                     locked_until = NULL,
                     last_used_at = NOW()
                 WHERE staff_qr_credential_id = :cid"
            )->execute([':cid' => $credentialId]);

            $pdo->prepare('UPDATE users SET last_login_at = NOW() WHERE user_id = :uid')
                ->execute([':uid' => $userId]);

            $mustChange = (bool) $userRow['must_change_password'];
            SessionManager::establishAuthenticatedSession($userId, $mustChange, (int) $singleAssignment['assignment_id']);
            $_SESSION['jt_auth_method'] = 'STAFF_QR_PIN';
            $_SESSION['jt_qr_cred_id'] = $credentialId;
            $_SESSION['jt_qr_cred_ver'] = (int) $cred['credential_version'];
            unset($_SESSION['jt_reauth_at']); // PIN login is NOT password reauth

            $scopeSummary = class_exists('WorkspaceContext')
                ? WorkspaceContext::formatAuditScope($singleAssignment)
                : AuthService::summarizeScopes($assignments);

            self::recordLoginHistory($pdo, $userId, $username, 'SUCCESS', $sourceIp, $userAgent);
            AuditService::log(
                $pdo,
                $userId,
                'STAFF_QR_AUTH',
                'STAFF_QR_LOGIN_SUCCESS',
                'staff_qr_credentials',
                (string) $credentialId,
                null,
                ['scope' => $scopeSummary, 'auth_method' => 'STAFF_QR_PIN', 'result' => 'SUCCESS'],
                $sourceIp
            );

            $pdo->commit();

            return [
                'ok'                   => true,
                'message'              => 'Authenticated.',
                'must_change_password' => $mustChange,
                'is_super_admin'       => false,
                'redirect_url'         => class_exists('WorkspaceContext')
                    ? WorkspaceContext::dashboardUrlForAssignment($singleAssignment)
                    : '/workspace.php',
            ];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * First-time PIN setup & direct login in a single atomic transaction.
     * Requires a PENDING_PIN_SETUP challenge + valid account password + valid 6-digit PIN.
     *
     * @return array{ok: bool, message: string, must_change_password: bool, is_super_admin: bool, redirect_url?: string}
     */
    public static function activatePinAndLogin(
        PDO $pdo,
        string $submittedChallengeToken,
        string $accountPassword,
        string $newPin,
        string $confirmPin,
        ?string $sourceIp = null,
        ?string $userAgent = null,
        ?string $sessionId = null
    ): array {
        return self::completePasswordBackedPinFlow(
            $pdo,
            'SETUP',
            $submittedChallengeToken,
            $accountPassword,
            $newPin,
            $confirmPin,
            $sourceIp,
            $userAgent,
            $sessionId
        );
    }

    /**
     * Forgotten PIN recovery & direct login in a single atomic transaction.
     * Requires an ACTIVE challenge + valid account password + new 6-digit PIN.
     * Increments credential_version to invalidate previous active QR sessions.
     *
     * @return array{ok: bool, message: string, must_change_password: bool, is_super_admin: bool, redirect_url?: string}
     */
    public static function resetPinAndLogin(
        PDO $pdo,
        string $submittedChallengeToken,
        string $accountPassword,
        string $newPin,
        string $confirmPin,
        ?string $sourceIp = null,
        ?string $userAgent = null,
        ?string $sessionId = null
    ): array {
        return self::completePasswordBackedPinFlow(
            $pdo,
            'RESET',
            $submittedChallengeToken,
            $accountPassword,
            $newPin,
            $confirmPin,
            $sourceIp,
            $userAgent,
            $sessionId
        );
    }

    /**
     * Shared atomic transaction for first-time activation ('SETUP') and forgotten PIN reset ('RESET').
     *
     * @return array{ok: bool, message: string, must_change_password: bool, is_super_admin: bool, redirect_url?: string}
     */
    private static function completePasswordBackedPinFlow(
        PDO $pdo,
        string $flow,
        string $submittedChallengeToken,
        string $accountPassword,
        string $newPin,
        string $confirmPin,
        ?string $sourceIp,
        ?string $userAgent,
        ?string $sessionId
    ): array {
        $isSetup = $flow === 'SETUP';
        $genericFail = $isSetup ? self::GENERIC_ACTIVATION_FAILURE : self::GENERIC_RESET_FAILURE;
        $fail = [
            'ok'                   => false,
            'message'              => $genericFail,
            'must_change_password' => false,
            'is_super_admin'       => false,
        ];

        if ($accountPassword === '') {
            return ['ok' => false, 'message' => 'Please enter your account password.', 'must_change_password' => false, 'is_super_admin' => false];
        }
        if ($newPin !== $confirmPin) {
            return ['ok' => false, 'message' => 'New PIN and confirmation PIN do not match.', 'must_change_password' => false, 'is_super_admin' => false];
        }
        try {
            StaffQrCredentialService::validatePinFormat($newPin);
        } catch (InvalidArgumentException $e) {
            return ['ok' => false, 'message' => $e->getMessage(), 'must_change_password' => false, 'is_super_admin' => false];
        }

        $challengeToken = trim($submittedChallengeToken);
        if ($challengeToken === '') {
            $challengeToken = (string) ($_SESSION['jt_pending_qr_challenge'] ?? '');
        }
        if ($challengeToken === '' || preg_match('/^[0-9a-f]{64}$/', $challengeToken) !== 1) {
            return $fail;
        }

        $challengeDigest = hash('sha256', $challengeToken);
        $sessionHash = StaffQrCredentialService::hashSessionId($sessionId);
        $maxAttempts = StaffQrCredentialService::getMaxFailedAttempts();
        $lockMinutes = StaffQrCredentialService::getLockMinutes();

        $pdo->beginTransaction();
        try {
            $chStmt = $pdo->prepare(
                "SELECT challenge_id, credential_id, user_id, credential_version, session_hash, status, expires_at
                 FROM staff_qr_auth_challenges
                 WHERE challenge_token_digest = :cd
                 FOR UPDATE"
            );
            $chStmt->execute([':cd' => $challengeDigest]);
            $challenge = $chStmt->fetch();

            if ($challenge === false) {
                $pdo->rollBack();
                unset($_SESSION['jt_pending_qr_challenge']);
                self::recordLoginHistory($pdo, null, 'qr-auth', 'INVALID_CREDENTIALS', $sourceIp, $userAgent);
                return $fail;
            }

            $challengeId = (int) $challenge['challenge_id'];
            $credentialId = (int) $challenge['credential_id'];
            $userId = (int) $challenge['user_id'];

            if (
                (string) $challenge['status'] !== 'PENDING'
                || !hash_equals((string) $challenge['session_hash'], $sessionHash)
                || strtotime((string) $challenge['expires_at']) < time()
            ) {
                $newStatus = (string) $challenge['status'] === 'PENDING' ? 'EXPIRED' : (string) $challenge['status'];
                $pdo->prepare('UPDATE staff_qr_auth_challenges SET status = :st WHERE challenge_id = :id')
                    ->execute([':st' => $newStatus, ':id' => $challengeId]);
                $pdo->commit();
                unset($_SESSION['jt_pending_qr_challenge']);
                self::recordLoginHistory($pdo, $userId, 'qr-auth', 'INVALID_CREDENTIALS', $sourceIp, $userAgent);
                return $fail;
            }

            // Lock credential & user rows to prevent concurrent activation/reset overwrites
            $credStmt = $pdo->prepare(
                "SELECT staff_qr_credential_id, user_id, credential_version, credential_status,
                        pin_hash, failed_pin_attempts, locked_until
                 FROM staff_qr_credentials
                 WHERE staff_qr_credential_id = :cid
                 FOR UPDATE"
            );
            $credStmt->execute([':cid' => $credentialId]);
            $cred = $credStmt->fetch();

            $uStmt = $pdo->prepare(
                "SELECT u.user_id, u.username, u.password_hash, u.account_status, u.must_change_password,
                        u.failed_login_attempts, u.locked_until, s.is_active AS staff_is_active
                 FROM users u
                 JOIN staff s ON s.staff_id = u.staff_id
                 WHERE u.user_id = :uid
                 FOR UPDATE"
            );
            $uStmt->execute([':uid' => $userId]);
            $userRow = $uStmt->fetch();
            $username = $userRow !== false ? (string) $userRow['username'] : 'qr-auth';

            // Validate expected credential state
            $stateValid = $cred !== false
                && $userRow !== false
                && (int) $cred['credential_version'] === (int) $challenge['credential_version']
                && (
                    ($isSetup && (string) $cred['credential_status'] === 'PENDING_PIN_SETUP' && empty($cred['pin_hash']))
                    || (!$isSetup && (string) $cred['credential_status'] === 'ACTIVE')
                );

            if (!$stateValid) {
                $pdo->prepare("UPDATE staff_qr_auth_challenges SET status = 'CONSUMED', consumed_at = NOW() WHERE challenge_id = :id")
                    ->execute([':id' => $challengeId]);
                $pdo->commit();
                unset($_SESSION['jt_pending_qr_challenge']);
                self::recordLoginHistory($pdo, $userId, $username, 'ACCOUNT_INACTIVE', $sourceIp, $userAgent);
                return $fail;
            }

            // Check existing account-wide lock or credential lock
            $userLocked = !empty($userRow['locked_until']) && strtotime((string) $userRow['locked_until']) > time();
            $credLocked = !empty($cred['locked_until']) && strtotime((string) $cred['locked_until']) > time();
            if ($userLocked || $credLocked) {
                $pdo->commit();
                self::recordLoginHistory($pdo, $userId, $username, 'ACCOUNT_LOCKED', $sourceIp, $userAgent);
                return $fail;
            }

            // Verify account password with persistent rate limiting
            if (!password_verify($accountPassword, (string) $userRow['password_hash'])) {
                $newFailed = ((int) $userRow['failed_login_attempts']) + 1;
                $lockSql = $newFailed >= $maxAttempts
                    ? sprintf("NOW() + INTERVAL '%d minutes'", $lockMinutes)
                    : 'NULL';

                $pdo->prepare(
                    "UPDATE users SET failed_login_attempts = :attempts, locked_until = $lockSql WHERE user_id = :uid"
                )->execute([':attempts' => $newFailed, ':uid' => $userId]);

                $outcome = $newFailed >= $maxAttempts ? 'ACCOUNT_LOCKED' : 'INVALID_CREDENTIALS';
                self::recordLoginHistory($pdo, $userId, $username, $outcome, $sourceIp, $userAgent);
                AuditService::log(
                    $pdo,
                    $userId,
                    'STAFF_QR_AUTH',
                    $isSetup ? 'STAFF_QR_SETUP_FAILED_PASSWORD' : 'STAFF_QR_RESET_FAILED_PASSWORD',
                    'staff_qr_credentials',
                    (string) $credentialId,
                    null,
                    ['result' => $outcome, 'failed_attempts' => $newFailed],
                    $sourceIp
                );
                $pdo->commit();
                return $fail;
            }

            // Active user, staff, single assignment & eligible role checks
            if ((string) $userRow['account_status'] !== 'ACTIVE' || !(bool) $userRow['staff_is_active']) {
                $pdo->prepare("UPDATE staff_qr_auth_challenges SET status = 'CONSUMED', consumed_at = NOW() WHERE challenge_id = :id")
                    ->execute([':id' => $challengeId]);
                $pdo->commit();
                unset($_SESSION['jt_pending_qr_challenge']);
                self::recordLoginHistory($pdo, $userId, $username, 'ACCOUNT_INACTIVE', $sourceIp, $userAgent);
                return $fail;
            }

            $assignments = AuthService::fetchActiveAssignments($pdo, $userId);
            if (count($assignments) !== 1) {
                $pdo->commit();
                self::recordLoginHistory($pdo, $userId, $username, 'ACCOUNT_INACTIVE', $sourceIp, $userAgent);
                return $fail;
            }
            $singleAssignment = $assignments[0];
            if (!StaffQrCredentialService::isRoleEligible((string) ($singleAssignment['role_code'] ?? ''))) {
                $pdo->commit();
                self::recordLoginHistory($pdo, $userId, $username, 'ACCOUNT_INACTIVE', $sourceIp, $userAgent);
                return $fail;
            }

            // Consume challenge & revoke any other pending challenges for this credential
            $pdo->prepare("UPDATE staff_qr_auth_challenges SET status = 'CONSUMED', consumed_at = NOW() WHERE challenge_id = :id")
                ->execute([':id' => $challengeId]);
            $pdo->prepare("UPDATE staff_qr_auth_challenges SET status = 'REVOKED' WHERE credential_id = :cid AND status = 'PENDING'")
                ->execute([':cid' => $credentialId]);
            unset($_SESSION['jt_pending_qr_challenge']);

            // Hash & persist new PIN, activate credential, increment credential_version
            $newPinHash = StaffQrCredentialService::hashPin($newPin);
            $newVer = ((int) $cred['credential_version']) + 1;
            $pdo->prepare(
                "UPDATE staff_qr_credentials
                 SET pin_hash = :hash,
                     credential_status = 'ACTIVE',
                     pin_created_at = COALESCE(pin_created_at, NOW()),
                     pin_changed_at = NOW(),
                     last_used_at = NOW(),
                     failed_pin_attempts = 0,
                     locked_until = NULL,
                     credential_version = :ver
                 WHERE staff_qr_credential_id = :cid"
            )->execute([':hash' => $newPinHash, ':ver' => $newVer, ':cid' => $credentialId]);

            $pdo->prepare(
                "UPDATE users
                 SET failed_login_attempts = 0,
                     locked_until = NULL,
                     last_login_at = NOW()
                 WHERE user_id = :uid"
            )->execute([':uid' => $userId]);

            $mustChange = (bool) $userRow['must_change_password'];
            SessionManager::establishAuthenticatedSession($userId, $mustChange, (int) $singleAssignment['assignment_id']);
            $_SESSION['jt_auth_method'] = 'STAFF_QR_PIN';
            $_SESSION['jt_qr_cred_id'] = $credentialId;
            $_SESSION['jt_qr_cred_ver'] = $newVer;
            $_SESSION['jt_reauth_at'] = time(); // Password was just verified in this transaction

            $scopeSummary = class_exists('WorkspaceContext')
                ? WorkspaceContext::formatAuditScope($singleAssignment)
                : AuthService::summarizeScopes($assignments);

            self::recordLoginHistory($pdo, $userId, $username, 'SUCCESS', $sourceIp, $userAgent);
            AuditService::log(
                $pdo,
                $userId,
                'STAFF_QR_AUTH',
                $isSetup ? 'STAFF_QR_FIRST_TIME_ACTIVATED' : 'STAFF_QR_PIN_RECOVERED_LOGIN',
                'staff_qr_credentials',
                (string) $credentialId,
                null,
                ['scope' => $scopeSummary, 'auth_method' => 'STAFF_QR_PIN', 'result' => 'SUCCESS', 'version' => $newVer],
                $sourceIp
            );

            $pdo->commit();

            return [
                'ok'                   => true,
                'message'              => $isSetup ? 'Secret PIN activated.' : 'Secret PIN reset.',
                'must_change_password' => $mustChange,
                'is_super_admin'       => false,
                'redirect_url'         => class_exists('WorkspaceContext')
                    ? WorkspaceContext::dashboardUrlForAssignment($singleAssignment)
                    : '/workspace.php',
            ];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    private static function isIpRateLimited(PDO $pdo, string $sourceIp, int $maxPerIp): bool
    {
        $stmt = $pdo->prepare(
            "SELECT COUNT(*) FROM login_history
             WHERE source_ip = CAST(:ip AS INET)
               AND auth_method = 'STAFF_QR_PIN'
               AND event_outcome = 'INVALID_CREDENTIALS'
               AND occurred_at >= NOW() - INTERVAL '15 minutes'"
        );
        $stmt->execute([':ip' => $sourceIp]);
        return (int) $stmt->fetchColumn() >= $maxPerIp;
    }

    private static function recordLoginHistory(
        PDO $pdo,
        ?int $userId,
        string $username,
        string $outcome,
        ?string $sourceIp,
        ?string $userAgent
    ): void {
        $stmt = $pdo->prepare(
            "INSERT INTO login_history (user_id, attempted_username, event_outcome, source_ip, user_agent, auth_method)
             VALUES (:uid, :username, :outcome, :ip, :ua, 'STAFF_QR_PIN')"
        );
        $stmt->execute([
            ':uid'      => $userId,
            ':username' => substr($username, 0, 80),
            ':outcome'  => $outcome,
            ':ip'       => $sourceIp,
            ':ua'       => $userAgent,
        ]);
    }
}

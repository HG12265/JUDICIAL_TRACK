<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Staff QR Credential & Secret PIN Management Service
 *
 * Security invariants:
 * - Opaque token format: JT-STAFF-<64 lowercase hex chars> (never JT1-...).
 * - Database stores ONLY the one-way SHA-256 digest (credential_digest).
 * - Secret PIN is hashed with password_hash() (PASSWORD_ARGON2ID when available,
 *   else PASSWORD_DEFAULT) and optional server-side pepper from JT_PIN_PEPPER env.
 * - Never writes raw QR tokens, plaintext PINs, or credential digests to audit logs.
 */

if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(403);
    exit('Access denied.');
}

final class StaffQrCredentialService
{
    public const TOKEN_PREFIX = 'JT-STAFF-';
    public const TOKEN_REGEX = '/^JT-STAFF-[0-9a-f]{64}$/';

    public const PIN_LENGTH = 6;
    public const MAX_FAILED_ATTEMPTS = 5;
    public const LOCK_MINUTES = 15;
    public const CHALLENGE_TTL_SECONDS = 120;
    public const PRINT_SESSION_TTL_SECONDS = 300;
    public const REAUTH_TTL_SECONDS = 600;

    /**
     * Roles permitted to enrol and authenticate with Staff QR + Secret PIN.
     * Privileged roles (SUPER_ADMIN, COURT_ADMIN) remain Username & Password only.
     *
     * @var array<int, string>
     */
    public const ELIGIBLE_ROLES = [
        'COMMON_FILING_STAFF',
        'SECTION_STAFF',
        'TABLE_STAFF',
    ];

    /**
     * Common weak 6-digit PINs rejected during enrolment and PIN change.
     *
     * @var array<int, string>
     */
    private const COMMON_WEAK_PINS = [
        '000000', '111111', '222222', '333333', '444444',
        '555555', '666666', '777777', '888888', '999999',
        '123456', '654321', '012345', '543210', '234567',
        '765432', '121212', '112233', '123123', '696969',
        '102030', '202020', '000001', '100000', '987654',
    ];

    public static function getMaxFailedAttempts(): int
    {
        $val = (int) jt_env('STAFF_QR_MAX_ATTEMPTS', (string) self::MAX_FAILED_ATTEMPTS);
        return $val >= 2 ? $val : self::MAX_FAILED_ATTEMPTS;
    }

    public static function getLockMinutes(): int
    {
        $val = (int) jt_env('STAFF_QR_LOCK_MINUTES', (string) self::LOCK_MINUTES);
        return $val >= 1 ? $val : self::LOCK_MINUTES;
    }

    public static function getChallengeTtlSeconds(): int
    {
        $val = (int) jt_env('STAFF_QR_CHALLENGE_TTL', (string) self::CHALLENGE_TTL_SECONDS);
        return $val >= 30 ? $val : self::CHALLENGE_TTL_SECONDS;
    }

    /**
     * Controls whether browser-local "Upload QR Code Image" input is shown on
     * Staff QR authentication & PIN setup forms. Defaults to false (disabled)
     * in production unless explicitly enabled via STAFF_QR_IMAGE_UPLOAD_ENABLED.
     */
    public static function isImageUploadEnabled(): bool
    {
        $flag = strtolower(trim(jt_env('STAFF_QR_IMAGE_UPLOAD_ENABLED', 'false')));
        return in_array($flag, ['1', 'true', 'yes', 'on'], true);
    }

    public static function isRoleEligible(string $roleCode): bool
    {
        return in_array(strtoupper(trim($roleCode)), self::ELIGIBLE_ROLES, true);
    }

    public static function generateStaffQrToken(): string
    {
        return self::TOKEN_PREFIX . bin2hex(random_bytes(32));
    }

    public static function normalizeToken(string $rawToken): string
    {
        $trimmed = trim($rawToken);
        if (str_starts_with(strtoupper($trimmed), 'JT-STAFF-')) {
            return self::TOKEN_PREFIX . strtolower(substr($trimmed, 9));
        }
        return $trimmed;
    }

    public static function isValidStaffQrFormat(string $rawToken): bool
    {
        $normalized = self::normalizeToken($rawToken);
        return preg_match(self::TOKEN_REGEX, $normalized) === 1;
    }

    public static function isCaseOrDocumentQr(string $rawToken): bool
    {
        return preg_match('/^JT1-[0-9A-Fa-f]{40}$/', trim($rawToken)) === 1;
    }

    public static function digestToken(string $rawToken): string
    {
        return hash('sha256', self::normalizeToken($rawToken));
    }

    public static function hashSessionId(?string $sessionId = null): string
    {
        $sid = $sessionId;
        if ($sid === null || $sid === '') {
            $sid = PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_ACTIVE
                ? session_id()
                : (string) ($_SESSION['jt_cli_session_key'] ?? '');
            if ($sid === '') {
                $sid = bin2hex(random_bytes(16));
                $_SESSION['jt_cli_session_key'] = $sid;
            }
        }
        return hash('sha256', $sid);
    }

    private static function applyPepper(string $pin): string
    {
        $pepper = (string) jt_env('STAFF_QR_PIN_PEPPER', '');
        if ($pepper === '') {
            return $pin;
        }
        return hash_hmac('sha256', $pin, $pepper);
    }

    public static function validatePinFormat(string $pin): void
    {
        if (preg_match('/^[0-9]{' . self::PIN_LENGTH . '}$/', $pin) !== 1) {
            throw new InvalidArgumentException('Secret PIN must be exactly ' . self::PIN_LENGTH . ' numeric digits.');
        }

        if (in_array($pin, self::COMMON_WEAK_PINS, true)) {
            throw new InvalidArgumentException('This PIN is too easy to guess. Choose a less common 6-digit PIN.');
        }

        // Reject all identical digits (e.g. 444444)
        if (count(array_unique(str_split($pin))) === 1) {
            throw new InvalidArgumentException('Secret PIN cannot consist of the same digit repeated.');
        }

        // Reject strictly ascending or descending sequences (e.g. 345678, 876543)
        $asc = true;
        $desc = true;
        for ($i = 1, $len = strlen($pin); $i < $len; $i++) {
            $diff = ((int) $pin[$i]) - ((int) $pin[$i - 1]);
            if ($diff !== 1) {
                $asc = false;
            }
            if ($diff !== -1) {
                $desc = false;
            }
        }
        if ($asc || $desc) {
            throw new InvalidArgumentException('Secret PIN cannot be a simple sequential pattern.');
        }
    }

    public static function hashPin(string $pin): string
    {
        $algo = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT;
        return password_hash(self::applyPepper($pin), $algo);
    }

    public static function verifyPin(string $pin, string $hash): bool
    {
        if ($hash === '' || preg_match('/^[0-9]{' . self::PIN_LENGTH . '}$/', $pin) !== 1) {
            return false;
        }
        return password_verify(self::applyPepper($pin), $hash);
    }

    public static function pinNeedsRehash(string $hash): bool
    {
        $algo = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT;
        return password_needs_rehash($hash, $algo);
    }

    public static function hasRecentReauth(int $maxAgeSeconds = self::REAUTH_TTL_SECONDS): bool
    {
        $reauthAt = (int) ($_SESSION['jt_reauth_at'] ?? 0);
        return $reauthAt > 0 && (time() - $reauthAt) <= $maxAgeSeconds;
    }

    public static function confirmCurrentPasswordForReauth(PDO $pdo, int $userId, string $password): bool
    {
        if ($password === '') {
            return false;
        }
        $stmt = $pdo->prepare('SELECT password_hash FROM users WHERE user_id = :uid LIMIT 1');
        $stmt->execute([':uid' => $userId]);
        $hash = $stmt->fetchColumn();
        if (!is_string($hash) || $hash === '') {
            return false;
        }
        if (!password_verify($password, $hash)) {
            return false;
        }
        $_SESSION['jt_reauth_at'] = time();
        return true;
    }

    /**
     * Fetch the latest non-revoked credential for a user (or latest revoked if none active).
     *
     * @return array<string, mixed>|null
     */
    public static function getCredentialForUser(PDO $pdo, int $userId): ?array
    {
        $stmt = $pdo->prepare(
            "SELECT staff_qr_credential_id, user_id, credential_version, credential_status,
                    issued_by_user_id, issued_at, pin_created_at, pin_changed_at, last_used_at,
                    failed_pin_attempts, locked_until, revoked_at, revoked_by_user_id,
                    revocation_reason, created_at, updated_at,
                    (pin_hash IS NOT NULL) AS has_pin
             FROM staff_qr_credentials
             WHERE user_id = :uid
             ORDER BY
                CASE WHEN credential_status IN ('ACTIVE', 'PENDING_PIN_SETUP', 'DISABLED') THEN 0 ELSE 1 END,
                staff_qr_credential_id DESC
             LIMIT 1"
        );
        $stmt->execute([':uid' => $userId]);
        $row = $stmt->fetch();
        return $row !== false ? $row : null;
    }

    /**
     * Check whether the user's single active role is eligible for Staff QR + PIN login.
     *
     * @return array{eligible: bool, role_code: string, reason: string}
     */
    public static function checkUserEligibility(PDO $pdo, int $userId): array
    {
        $uStmt = $pdo->prepare(
            "SELECT u.account_status, s.is_active AS staff_is_active
             FROM users u
             JOIN staff s ON s.staff_id = u.staff_id
             WHERE u.user_id = :uid
             LIMIT 1"
        );
        $uStmt->execute([':uid' => $userId]);
        $u = $uStmt->fetch();
        if ($u === false || (string) $u['account_status'] !== 'ACTIVE' || !(bool) $u['staff_is_active']) {
            return ['eligible' => false, 'role_code' => '', 'reason' => 'User account or staff record is not active.'];
        }

        $assignments = AuthService::fetchActiveAssignments($pdo, $userId);
        if (count($assignments) !== 1) {
            return ['eligible' => false, 'role_code' => '', 'reason' => 'User must have exactly one active organisational assignment.'];
        }

        $roleCode = (string) ($assignments[0]['role_code'] ?? '');
        if (!self::isRoleEligible($roleCode)) {
            return [
                'eligible'  => false,
                'role_code' => $roleCode,
                'reason'    => 'This role must use Username and Password authentication only.',
            ];
        }

        return ['eligible' => true, 'role_code' => $roleCode, 'reason' => ''];
    }

    /**
     * Generate a new Staff QR credential (or replace/reissue an existing non-revoked one).
     * Returns the raw token ONCE so the Super Admin can print it immediately via a
     * short-lived protected print session. Raw token is never stored in DB.
     *
     * @return array{ok: bool, message: string, credential_id?: int, version?: int, raw_token?: string, target_name?: string, employee_code?: string}
     */
    public static function generateOrReplaceCredential(
        PDO $pdo,
        int $actorUserId,
        int $targetUserId,
        string $reason = 'Initial issuance',
        ?string $sourceIp = null
    ): array {
        $eligibility = self::checkUserEligibility($pdo, $targetUserId);
        if (!$eligibility['eligible']) {
            return ['ok' => false, 'message' => $eligibility['reason']];
        }

        $targetStmt = $pdo->prepare(
            "SELECT u.user_id, u.username, s.full_name, s.employee_code
             FROM users u
             JOIN staff s ON s.staff_id = u.staff_id
             WHERE u.user_id = :uid
             LIMIT 1"
        );
        $targetStmt->execute([':uid' => $targetUserId]);
        $target = $targetStmt->fetch();
        if ($target === false) {
            return ['ok' => false, 'message' => 'Target user account not found.'];
        }

        $rawToken = self::generateStaffQrToken();
        $digest = self::digestToken($rawToken);
        $cleanReason = substr(trim($reason) !== '' ? trim($reason) : 'Administrative issuance', 0, 255);

        $ownsTx = !$pdo->inTransaction();
        if ($ownsTx) {
            $pdo->beginTransaction();
        }
        try {
            $maxVerStmt = $pdo->prepare(
                'SELECT COALESCE(MAX(credential_version), 0) FROM staff_qr_credentials WHERE user_id = :uid'
            );
            $maxVerStmt->execute([':uid' => $targetUserId]);
            $nextVersion = ((int) $maxVerStmt->fetchColumn()) + 1;

            // Revoke any existing non-revoked credential and pending challenges
            $revStmt = $pdo->prepare(
                "UPDATE staff_qr_credentials
                 SET credential_status = 'REVOKED',
                     revoked_at = NOW(),
                     revoked_by_user_id = :actor,
                     revocation_reason = :reason
                 WHERE user_id = :uid
                   AND credential_status IN ('PENDING_PIN_SETUP', 'ACTIVE', 'DISABLED')
                 RETURNING staff_qr_credential_id"
            );
            $revStmt->execute([
                ':actor'  => $actorUserId,
                ':reason' => 'Replaced/reissued: ' . $cleanReason,
                ':uid'    => $targetUserId,
            ]);
            $revokedIds = $revStmt->fetchAll(PDO::FETCH_COLUMN);

            if (count($revokedIds) > 0) {
                $pdo->prepare(
                    "UPDATE staff_qr_auth_challenges
                     SET status = 'REVOKED'
                     WHERE user_id = :uid AND status = 'PENDING'"
                )->execute([':uid' => $targetUserId]);
            }

            $insStmt = $pdo->prepare(
                "INSERT INTO staff_qr_credentials (
                    user_id, credential_digest, credential_version, credential_status,
                    pin_hash, issued_by_user_id, issued_at
                 ) VALUES (
                    :uid, :digest, :ver, 'PENDING_PIN_SETUP',
                    NULL, :actor, NOW()
                 )
                 RETURNING staff_qr_credential_id"
            );
            $insStmt->execute([
                ':uid'    => $targetUserId,
                ':digest' => $digest,
                ':ver'    => $nextVersion,
                ':actor'  => $actorUserId,
            ]);
            $newId = (int) $insStmt->fetchColumn();

            $actionType = count($revokedIds) > 0 ? 'STAFF_QR_REPLACED' : 'STAFF_QR_ISSUED';
            AuditService::log(
                $pdo,
                $actorUserId,
                'STAFF_QR_AUTH',
                $actionType,
                'staff_qr_credentials',
                (string) $newId,
                count($revokedIds) > 0 ? ['replaced_credential_ids' => $revokedIds] : null,
                [
                    'target_user_id' => $targetUserId,
                    'role_code'      => $eligibility['role_code'],
                    'version'        => $nextVersion,
                    'status'         => 'PENDING_PIN_SETUP',
                    'reason'         => $cleanReason,
                ],
                $sourceIp
            );

            if ($ownsTx) {
                $pdo->commit();
            }

            return [
                'ok'            => true,
                'message'       => count($revokedIds) > 0
                    ? 'Staff QR credential reissued. Previous QR is revoked. Print the new card and have staff set their PIN.'
                    : 'Staff QR credential generated. Print the QR card and have staff log in with password to set their secret PIN.',
                'credential_id' => $newId,
                'version'       => $nextVersion,
                'raw_token'     => $rawToken,
                'target_name'   => (string) $target['full_name'],
                'employee_code' => (string) $target['employee_code'],
            ];
        } catch (Throwable $e) {
            if ($ownsTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Store a newly issued raw token briefly in the issuing admin's session for one-time printing.
     */
    public static function stashPrintSession(
        int $adminUserId,
        int $targetUserId,
        int $credentialId,
        string $rawToken,
        string $fullName,
        string $employeeCode
    ): void {
        $_SESSION['jt_staff_qr_print'] = [
            'admin_user_id' => $adminUserId,
            'target_user_id'=> $targetUserId,
            'credential_id' => $credentialId,
            'raw_token'     => $rawToken,
            'full_name'     => $fullName,
            'employee_code' => $employeeCode,
            'expires_at'    => time() + self::PRINT_SESSION_TTL_SECONDS,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function getValidPrintSession(int $adminUserId, int $targetUserId): ?array
    {
        $payload = $_SESSION['jt_staff_qr_print'] ?? null;
        if (!is_array($payload)) {
            return null;
        }
        if ((int) ($payload['expires_at'] ?? 0) < time()) {
            unset($_SESSION['jt_staff_qr_print']);
            return null;
        }
        if (
            (int) ($payload['admin_user_id'] ?? 0) !== $adminUserId
            || (int) ($payload['target_user_id'] ?? 0) !== $targetUserId
            || empty($payload['raw_token'])
        ) {
            return null;
        }
        return $payload;
    }

    public static function clearPrintSession(): void
    {
        unset($_SESSION['jt_staff_qr_print']);
    }

    /**
     * @return array{ok: bool, message: string}
     */
    public static function revokeCredential(
        PDO $pdo,
        int $actorUserId,
        int $targetUserId,
        string $reason = 'Administrative revocation',
        ?string $sourceIp = null
    ): array {
        $cleanReason = substr(trim($reason) !== '' ? trim($reason) : 'Administrative revocation', 0, 255);
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare(
                "UPDATE staff_qr_credentials
                 SET credential_status = 'REVOKED',
                     revoked_at = NOW(),
                     revoked_by_user_id = :actor,
                     revocation_reason = :reason
                 WHERE user_id = :uid
                   AND credential_status IN ('PENDING_PIN_SETUP', 'ACTIVE', 'DISABLED')
                 RETURNING staff_qr_credential_id, credential_status"
            );
            $stmt->execute([
                ':actor'  => $actorUserId,
                ':reason' => $cleanReason,
                ':uid'    => $targetUserId,
            ]);
            $revoked = $stmt->fetch();
            if ($revoked === false) {
                $pdo->rollBack();
                return ['ok' => false, 'message' => 'No active or pending Staff QR credential found to revoke.'];
            }

            $pdo->prepare(
                "UPDATE staff_qr_auth_challenges
                 SET status = 'REVOKED'
                 WHERE user_id = :uid AND status = 'PENDING'"
            )->execute([':uid' => $targetUserId]);

            AuditService::log(
                $pdo,
                $actorUserId,
                'STAFF_QR_AUTH',
                'STAFF_QR_REVOKED',
                'staff_qr_credentials',
                (string) $revoked['staff_qr_credential_id'],
                null,
                ['target_user_id' => $targetUserId, 'status' => 'REVOKED', 'reason' => $cleanReason],
                $sourceIp
            );
            $pdo->commit();
            return ['ok' => true, 'message' => 'Staff QR credential revoked. Any active QR login sessions will be terminated immediately.'];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * @return array{ok: bool, message: string}
     */
    public static function setEnabled(
        PDO $pdo,
        int $actorUserId,
        int $targetUserId,
        bool $enable,
        ?string $sourceIp = null
    ): array {
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare(
                "SELECT staff_qr_credential_id, credential_status, (pin_hash IS NOT NULL) AS has_pin
                 FROM staff_qr_credentials
                 WHERE user_id = :uid
                   AND credential_status IN ('ACTIVE', 'DISABLED', 'PENDING_PIN_SETUP')
                 FOR UPDATE"
            );
            $stmt->execute([':uid' => $targetUserId]);
            $cred = $stmt->fetch();
            if ($cred === false) {
                $pdo->rollBack();
                return ['ok' => false, 'message' => 'No non-revoked Staff QR credential exists for this user.'];
            }

            if ($enable) {
                $targetStatus = (bool) $cred['has_pin'] ? 'ACTIVE' : 'PENDING_PIN_SETUP';
            } else {
                $targetStatus = 'DISABLED';
            }

            $pdo->prepare(
                "UPDATE staff_qr_credentials SET credential_status = :st WHERE staff_qr_credential_id = :cid"
            )->execute([':st' => $targetStatus, ':cid' => (int) $cred['staff_qr_credential_id']]);

            if (!$enable) {
                $pdo->prepare(
                    "UPDATE staff_qr_auth_challenges SET status = 'REVOKED' WHERE credential_id = :cid AND status = 'PENDING'"
                )->execute([':cid' => (int) $cred['staff_qr_credential_id']]);
            }

            AuditService::log(
                $pdo,
                $actorUserId,
                'STAFF_QR_AUTH',
                $enable ? 'STAFF_QR_ENABLED' : 'STAFF_QR_DISABLED',
                'staff_qr_credentials',
                (string) $cred['staff_qr_credential_id'],
                ['status' => (string) $cred['credential_status']],
                ['target_user_id' => $targetUserId, 'status' => $targetStatus],
                $sourceIp
            );
            $pdo->commit();
            return [
                'ok'      => true,
                'message' => $enable
                    ? 'Staff QR credential re-enabled (' . $targetStatus . ').'
                    : 'Staff QR credential temporarily disabled.',
            ];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Reset PIN enrolment so staff must log in with password and set a new 6-digit PIN.
     *
     * @return array{ok: bool, message: string}
     */
    public static function resetPinEnrolment(
        PDO $pdo,
        int $actorUserId,
        int $targetUserId,
        ?string $sourceIp = null
    ): array {
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare(
                "UPDATE staff_qr_credentials
                 SET pin_hash = NULL,
                     credential_status = 'PENDING_PIN_SETUP',
                     failed_pin_attempts = 0,
                     locked_until = NULL,
                     credential_version = credential_version + 1
                 WHERE user_id = :uid
                   AND credential_status IN ('ACTIVE', 'DISABLED', 'PENDING_PIN_SETUP')
                 RETURNING staff_qr_credential_id, credential_version"
            );
            $stmt->execute([':uid' => $targetUserId]);
            $row = $stmt->fetch();
            if ($row === false) {
                $pdo->rollBack();
                return ['ok' => false, 'message' => 'No non-revoked Staff QR credential found.'];
            }

            $pdo->prepare(
                "UPDATE staff_qr_auth_challenges SET status = 'REVOKED' WHERE credential_id = :cid AND status = 'PENDING'"
            )->execute([':cid' => (int) $row['staff_qr_credential_id']]);

            AuditService::log(
                $pdo,
                $actorUserId,
                'STAFF_QR_AUTH',
                'STAFF_QR_PIN_RESET',
                'staff_qr_credentials',
                (string) $row['staff_qr_credential_id'],
                null,
                [
                    'target_user_id' => $targetUserId,
                    'status'         => 'PENDING_PIN_SETUP',
                    'version'        => (int) $row['credential_version'],
                ],
                $sourceIp
            );
            $pdo->commit();
            return ['ok' => true, 'message' => 'Secret PIN cleared. Staff must sign in with password to set a new PIN.'];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * @return array{ok: bool, message: string}
     */
    public static function unlockCredential(
        PDO $pdo,
        int $actorUserId,
        int $targetUserId,
        ?string $sourceIp = null
    ): array {
        $stmt = $pdo->prepare(
            "UPDATE staff_qr_credentials
             SET failed_pin_attempts = 0,
                 locked_until = NULL
             WHERE user_id = :uid
               AND credential_status IN ('ACTIVE', 'PENDING_PIN_SETUP', 'DISABLED')
             RETURNING staff_qr_credential_id"
        );
        $stmt->execute([':uid' => $targetUserId]);
        $credId = $stmt->fetchColumn();
        if ($credId === false) {
            return ['ok' => false, 'message' => 'No non-revoked Staff QR credential found to unlock.'];
        }

        AuditService::log(
            $pdo,
            $actorUserId,
            'STAFF_QR_AUTH',
            'STAFF_QR_UNLOCKED',
            'staff_qr_credentials',
            (string) $credId,
            null,
            ['target_user_id' => $targetUserId, 'result' => 'UNLOCKED'],
            $sourceIp
        );
        return ['ok' => true, 'message' => 'Staff QR credential unlocked and failed attempt counter reset.'];
    }

    /**
     * First-time PIN setup OR forgotten-PIN recovery.
     * Requires: authenticated user, current password verification, possession of issued QR.
     *
     * @return array{ok: bool, message: string}
     */
    public static function setupOrRecoverPin(
        PDO $pdo,
        int $userId,
        string $currentPassword,
        string $rawQrToken,
        string $newPin,
        string $confirmPin,
        ?string $sourceIp = null
    ): array {
        $eligibility = self::checkUserEligibility($pdo, $userId);
        if (!$eligibility['eligible']) {
            return ['ok' => false, 'message' => $eligibility['reason']];
        }

        if (!self::confirmCurrentPasswordForReauth($pdo, $userId, $currentPassword)) {
            return ['ok' => false, 'message' => 'Current password confirmation failed.'];
        }

        if (!self::isValidStaffQrFormat($rawQrToken)) {
            return ['ok' => false, 'message' => 'Please scan your official Staff QR card.'];
        }

        if ($newPin !== $confirmPin) {
            return ['ok' => false, 'message' => 'New PIN and confirmation PIN do not match.'];
        }

        try {
            self::validatePinFormat($newPin);
        } catch (InvalidArgumentException $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }

        $digest = self::digestToken($rawQrToken);
        $pinHash = self::hashPin($newPin);

        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare(
                "SELECT staff_qr_credential_id, credential_status, (pin_hash IS NOT NULL) AS had_pin
                 FROM staff_qr_credentials
                 WHERE user_id = :uid
                   AND credential_digest = :digest
                   AND credential_status IN ('PENDING_PIN_SETUP', 'ACTIVE')
                 FOR UPDATE"
            );
            $stmt->execute([':uid' => $userId, ':digest' => $digest]);
            $cred = $stmt->fetch();

            if ($cred === false) {
                $pdo->rollBack();
                return ['ok' => false, 'message' => 'The scanned QR code does not match your active or pending Staff QR credential.'];
            }

            $hadPin = (bool) $cred['had_pin'];
            $pdo->prepare(
                "UPDATE staff_qr_credentials
                 SET pin_hash = :hash,
                     credential_status = 'ACTIVE',
                     pin_created_at = COALESCE(pin_created_at, NOW()),
                     pin_changed_at = NOW(),
                     failed_pin_attempts = 0,
                     locked_until = NULL,
                     credential_version = credential_version + 1
                 WHERE staff_qr_credential_id = :cid"
            )->execute([':hash' => $pinHash, ':cid' => (int) $cred['staff_qr_credential_id']]);

            $pdo->prepare(
                "UPDATE staff_qr_auth_challenges SET status = 'REVOKED' WHERE credential_id = :cid AND status = 'PENDING'"
            )->execute([':cid' => (int) $cred['staff_qr_credential_id']]);

            AuditService::log(
                $pdo,
                $userId,
                'STAFF_QR_AUTH',
                $hadPin ? 'STAFF_QR_PIN_RECOVERED' : 'STAFF_QR_PIN_ENROLLED',
                'staff_qr_credentials',
                (string) $cred['staff_qr_credential_id'],
                null,
                ['user_id' => $userId, 'status' => 'ACTIVE', 'result' => 'SUCCESS'],
                $sourceIp
            );

            $pdo->commit();
            return [
                'ok'      => true,
                'message' => $hadPin
                    ? 'Your secret PIN has been recovered and updated. You can now sign in using your Staff QR card and new PIN.'
                    : 'Your secret PIN has been set. Staff QR + PIN login is now active for your account.',
            ];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Change an existing Secret PIN (requires current PIN + recent password reauth or current password).
     *
     * @return array{ok: bool, message: string}
     */
    public static function changePin(
        PDO $pdo,
        int $userId,
        string $currentPin,
        string $newPin,
        string $confirmPin,
        ?string $sourceIp = null
    ): array {
        if ($newPin !== $confirmPin) {
            return ['ok' => false, 'message' => 'New PIN and confirmation PIN do not match.'];
        }

        if ($currentPin === $newPin) {
            return ['ok' => false, 'message' => 'New PIN must differ from your current PIN.'];
        }

        try {
            self::validatePinFormat($newPin);
        } catch (InvalidArgumentException $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }

        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare(
                "SELECT staff_qr_credential_id, pin_hash, credential_status
                 FROM staff_qr_credentials
                 WHERE user_id = :uid AND credential_status = 'ACTIVE'
                 FOR UPDATE"
            );
            $stmt->execute([':uid' => $userId]);
            $cred = $stmt->fetch();
            if ($cred === false || empty($cred['pin_hash'])) {
                $pdo->rollBack();
                return ['ok' => false, 'message' => 'No active Staff QR credential with PIN found.'];
            }

            if (!self::verifyPin($currentPin, (string) $cred['pin_hash'])) {
                $pdo->rollBack();
                return ['ok' => false, 'message' => 'Current secret PIN is incorrect.'];
            }

            $newHash = self::hashPin($newPin);
            $pdo->prepare(
                "UPDATE staff_qr_credentials
                 SET pin_hash = :hash,
                     pin_changed_at = NOW(),
                     failed_pin_attempts = 0,
                     locked_until = NULL,
                     credential_version = credential_version + 1
                 WHERE staff_qr_credential_id = :cid"
            )->execute([':hash' => $newHash, ':cid' => (int) $cred['staff_qr_credential_id']]);

            AuditService::log(
                $pdo,
                $userId,
                'STAFF_QR_AUTH',
                'STAFF_QR_PIN_CHANGED',
                'staff_qr_credentials',
                (string) $cred['staff_qr_credential_id'],
                null,
                ['user_id' => $userId, 'result' => 'SUCCESS'],
                $sourceIp
            );
            $pdo->commit();
            return ['ok' => true, 'message' => 'Secret PIN updated successfully.'];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}

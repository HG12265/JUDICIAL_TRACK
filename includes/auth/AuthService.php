<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — PostgreSQL Authentication, Rate Limiting & RBAC Resolution Service
 */

if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(403);
    exit('Access denied.');
}

final class AuthService
{
    public const GENERIC_AUTH_FAILURE = 'Invalid username or password, or account unavailable. Please verify your credentials or contact the system administrator.';

    public static function getMaxFailedAttempts(): int
    {
        $val = (int) jt_env('AUTH_MAX_ATTEMPTS', '5');
        return $val >= 2 ? $val : 5;
    }

    public static function getRateWindowMinutes(): int
    {
        $val = (int) jt_env('AUTH_WINDOW_MINUTES', '15');
        return $val >= 1 ? $val : 15;
    }

    public static function getLockoutMinutes(): int
    {
        $val = (int) jt_env('AUTH_LOCK_MINUTES', '15');
        return $val >= 1 ? $val : 15;
    }

    /**
     * Authenticate a staff user against PostgreSQL users/staff/assignments tables.
     *
     * @return array{ok: bool, message: string, must_change_password: bool, is_super_admin: bool}
     */
    public static function authenticate(
        PDO $pdo,
        string $rawUsername,
        string $password,
        ?string $sourceIp = null,
        ?string $userAgent = null
    ): array {
        $username = strtolower(trim($rawUsername));
        if ($username === '' || $password === '') {
            return [
                'ok'                   => false,
                'message'              => 'Please enter both username and password.',
                'must_change_password' => false,
                'is_super_admin'       => false,
            ];
        }

        $maxAttempts = self::getMaxFailedAttempts();
        $windowMinutes = self::getRateWindowMinutes();
        $lockMinutes = self::getLockoutMinutes();

        // Check IP / username sliding-window rate limit before verifying password
        if (self::isRateLimited($pdo, $username, $sourceIp, $maxAttempts, $windowMinutes)) {
            self::recordLoginHistory($pdo, null, $username, 'ACCOUNT_LOCKED', $sourceIp, $userAgent);
            AuditService::log(
                $pdo,
                null,
                'AUTHENTICATION',
                'LOGIN_RATE_LIMITED',
                'users',
                $username,
                null,
                ['scope' => 'AUTHENTICATION', 'result' => 'RATE_LIMITED', 'username' => $username],
                $sourceIp
            );
            return [
                'ok'                   => false,
                'message'              => self::GENERIC_AUTH_FAILURE,
                'must_change_password' => false,
                'is_super_admin'       => false,
            ];
        }

        $stmt = $pdo->prepare(
            'SELECT u.user_id, u.staff_id, u.username, u.password_hash, u.account_status,
                    u.must_change_password, u.failed_login_attempts, u.locked_until,
                    s.full_name, s.designation, s.is_active AS staff_is_active
             FROM users u
             JOIN staff s ON s.staff_id = u.staff_id
             WHERE u.username = :username
             LIMIT 1'
        );
        $stmt->execute([':username' => $username]);
        $userRow = $stmt->fetch();

        if ($userRow === false) {
            // Perform dummy verify to mitigate timing side-channel
            password_verify($password, '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG');
            self::recordLoginHistory($pdo, null, $username, 'INVALID_CREDENTIALS', $sourceIp, $userAgent);
            AuditService::log(
                $pdo,
                null,
                'AUTHENTICATION',
                'LOGIN_FAILED',
                'users',
                $username,
                null,
                ['scope' => 'AUTHENTICATION', 'result' => 'INVALID_CREDENTIALS', 'username' => $username],
                $sourceIp
            );
            return [
                'ok'                   => false,
                'message'              => self::GENERIC_AUTH_FAILURE,
                'must_change_password' => false,
                'is_super_admin'       => false,
            ];
        }

        $userId = (int) $userRow['user_id'];

        // Check temporary lock timestamp
        if (!empty($userRow['locked_until']) && strtotime((string) $userRow['locked_until']) > time()) {
            self::recordLoginHistory($pdo, $userId, $username, 'ACCOUNT_LOCKED', $sourceIp, $userAgent);
            AuditService::log(
                $pdo,
                $userId,
                'AUTHENTICATION',
                'LOGIN_FAILED_LOCKED',
                'users',
                (string) $userId,
                null,
                ['scope' => 'AUTHENTICATION', 'result' => 'LOCKED', 'username' => $username],
                $sourceIp
            );
            return [
                'ok'                   => false,
                'message'              => self::GENERIC_AUTH_FAILURE,
                'must_change_password' => false,
                'is_super_admin'       => false,
            ];
        }

        // Verify password hash first
        if (!password_verify($password, (string) $userRow['password_hash'])) {
            $newFailed = (int) $userRow['failed_login_attempts'] + 1;
            $lockUntilSql = $newFailed >= $maxAttempts
                ? sprintf("NOW() + INTERVAL '%d minutes'", $lockMinutes)
                : 'NULL';

            $pdo->prepare(
                "UPDATE users
                 SET failed_login_attempts = :attempts,
                     locked_until = $lockUntilSql
                 WHERE user_id = :user_id"
            )->execute([
                ':attempts' => $newFailed,
                ':user_id'  => $userId,
            ]);

            $outcome = $newFailed >= $maxAttempts ? 'ACCOUNT_LOCKED' : 'INVALID_CREDENTIALS';
            self::recordLoginHistory($pdo, $userId, $username, $outcome, $sourceIp, $userAgent);
            AuditService::log(
                $pdo,
                $userId,
                'AUTHENTICATION',
                'LOGIN_FAILED',
                'users',
                (string) $userId,
                null,
                ['scope' => 'AUTHENTICATION', 'result' => $outcome, 'username' => $username],
                $sourceIp
            );

            return [
                'ok'                   => false,
                'message'              => self::GENERIC_AUTH_FAILURE,
                'must_change_password' => false,
                'is_super_admin'       => false,
            ];
        }

        // Account status and staff active check
        if ($userRow['account_status'] !== 'ACTIVE' || !(bool) $userRow['staff_is_active']) {
            self::recordLoginHistory($pdo, $userId, $username, 'ACCOUNT_INACTIVE', $sourceIp, $userAgent);
            AuditService::log(
                $pdo,
                $userId,
                'AUTHENTICATION',
                'LOGIN_FAILED_INACTIVE',
                'users',
                (string) $userId,
                null,
                ['scope' => 'AUTHENTICATION', 'result' => 'ACCOUNT_INACTIVE', 'username' => $username],
                $sourceIp
            );
            return [
                'ok'                   => false,
                'message'              => self::GENERIC_AUTH_FAILURE,
                'must_change_password' => false,
                'is_super_admin'       => false,
            ];
        }

        // Verify exactly one active assignment exists (never silently choose among multiple conflicting roles)
        $assignments = self::fetchActiveAssignments($pdo, $userId);
        if (count($assignments) === 0) {
            self::recordLoginHistory($pdo, $userId, $username, 'ACCOUNT_INACTIVE', $sourceIp, $userAgent);
            AuditService::log(
                $pdo,
                $userId,
                'AUTHENTICATION',
                'LOGIN_FAILED_NO_ASSIGNMENT',
                'users',
                (string) $userId,
                null,
                ['scope' => 'AUTHENTICATION', 'result' => 'NO_ACTIVE_ASSIGNMENT', 'username' => $username],
                $sourceIp
            );
            return [
                'ok'                   => false,
                'message'              => self::GENERIC_AUTH_FAILURE,
                'must_change_password' => false,
                'is_super_admin'       => false,
            ];
        }

        if (count($assignments) > 1) {
            self::recordLoginHistory($pdo, $userId, $username, 'ACCOUNT_INACTIVE', $sourceIp, $userAgent);
            AuditService::log(
                $pdo,
                $userId,
                'AUTHENTICATION',
                'LOGIN_BLOCKED_CONFLICTING_ASSIGNMENTS',
                'users',
                (string) $userId,
                null,
                [
                    'scope'            => 'AUTHENTICATION',
                    'result'           => 'CONFLICTING_ASSIGNMENTS',
                    'username'         => $username,
                    'assignment_count' => count($assignments),
                ],
                $sourceIp
            );
            return [
                'ok'                   => false,
                'message'              => 'Access denied: your account has conflicting active role assignments that require administrator reconciliation.',
                'must_change_password' => false,
                'is_super_admin'       => false,
            ];
        }

        // Rehash password transparently if default algorithm parameters upgraded
        if (password_needs_rehash((string) $userRow['password_hash'], PASSWORD_DEFAULT)) {
            $rehashed = password_hash($password, PASSWORD_DEFAULT);
            $pdo->prepare('UPDATE users SET password_hash = :hash WHERE user_id = :uid')
                ->execute([':hash' => $rehashed, ':uid' => $userId]);
        }

        $pdo->prepare(
            'UPDATE users
             SET failed_login_attempts = 0,
                 locked_until = NULL,
                 last_login_at = NOW()
             WHERE user_id = :uid'
        )->execute([':uid' => $userId]);

        $singleAssignment = $assignments[0];
        $mustChange = (bool) $userRow['must_change_password'];
        SessionManager::establishAuthenticatedSession($userId, $mustChange, (int) $singleAssignment['assignment_id']);
        $_SESSION['jt_auth_method'] = 'PASSWORD';
        $_SESSION['jt_reauth_at'] = time();
        unset($_SESSION['jt_qr_cred_id'], $_SESSION['jt_qr_cred_ver'], $_SESSION['jt_pending_qr_challenge']);

        $isSuperAdmin = ($singleAssignment['role_code'] ?? '') === 'SUPER_ADMIN'
            && ($singleAssignment['assignment_scope'] ?? '') === 'DISTRICT';
        $scopeSummary = class_exists('WorkspaceContext')
            ? WorkspaceContext::formatAuditScope($singleAssignment)
            : self::summarizeScopes($assignments);

        self::recordLoginHistory($pdo, $userId, $username, 'SUCCESS', $sourceIp, $userAgent);
        AuditService::log(
            $pdo,
            $userId,
            'AUTHENTICATION',
            'LOGIN_SUCCESS',
            'users',
            (string) $userId,
            null,
            ['scope' => $scopeSummary, 'result' => 'SUCCESS', 'username' => $username],
            $sourceIp
        );

        return [
            'ok'                   => true,
            'message'              => 'Authenticated.',
            'must_change_password' => $mustChange,
            'is_super_admin'       => $isSuperAdmin,
            'redirect_url'         => class_exists('WorkspaceContext')
                ? WorkspaceContext::dashboardUrlForAssignment($singleAssignment)
                : ($isSuperAdmin ? '/admin/dashboard.php' : '/workspace.php'),
        ];
    }

    /**
     * Resolve the currently authenticated user directly from PostgreSQL.
     * Returns null (and terminates session) if user/staff became inactive or lost all active assignments.
     *
     * @return array<string, mixed>|null
     */
    public static function resolveAuthenticatedUser(PDO $pdo): ?array
    {
        $userId = isset($_SESSION['jt_user_id']) ? (int) $_SESSION['jt_user_id'] : 0;
        if ($userId <= 0) {
            return null;
        }

        $stmt = $pdo->prepare(
            'SELECT u.user_id, u.staff_id, u.username, u.account_status, u.must_change_password, u.last_login_at,
                    s.employee_code, s.full_name, s.designation, s.official_email, s.is_active AS staff_is_active
             FROM users u
             JOIN staff s ON s.staff_id = u.staff_id
             WHERE u.user_id = :uid
             LIMIT 1'
        );
        $stmt->execute([':uid' => $userId]);
        $row = $stmt->fetch();

        if ($row === false || $row['account_status'] !== 'ACTIVE' || !(bool) $row['staff_is_active']) {
            SessionManager::destroy();
            return null;
        }

        $assignments = self::fetchActiveAssignments($pdo, $userId);
        if (count($assignments) !== 1) {
            if (count($assignments) > 1) {
                AuditService::log(
                    $pdo,
                    $userId,
                    'AUTHENTICATION',
                    'SESSION_TERMINATED_CONFLICTING_ASSIGNMENTS',
                    'users',
                    (string) $userId,
                    null,
                    ['scope' => 'SESSION', 'assignment_count' => count($assignments), 'result' => 'TERMINATED'],
                    jt_client_ip()
                );
            }
            SessionManager::destroy();
            return null;
        }

        $activeAssignment = $assignments[0];

        // Invalidate existing session immediately if the user's active assignment was replaced/reassigned
        $sessionAssignmentId = isset($_SESSION['jt_assignment_id']) ? (int) $_SESSION['jt_assignment_id'] : 0;
        if ($sessionAssignmentId > 0 && $sessionAssignmentId !== (int) $activeAssignment['assignment_id']) {
            AuditService::log(
                $pdo,
                $userId,
                'AUTHENTICATION',
                'SESSION_INVALIDATED_ROLE_CHANGED',
                'user_assignments',
                (string) $activeAssignment['assignment_id'],
                ['session_assignment_id' => $sessionAssignmentId],
                ['current_assignment_id' => (int) $activeAssignment['assignment_id'], 'result' => 'INVALIDATED'],
                jt_client_ip()
            );
            SessionManager::destroy();
            return null;
        }

        $activeRoleId = (int) $activeAssignment['role_id'];
        $authMethod = (string) ($_SESSION['jt_auth_method'] ?? 'PASSWORD');

        // Revalidate active Staff QR + PIN session against credential status, version & role eligibility
        if ($authMethod === 'STAFF_QR_PIN') {
            $credId = (int) ($_SESSION['jt_qr_cred_id'] ?? 0);
            $credVer = (int) ($_SESSION['jt_qr_cred_ver'] ?? 0);
            $roleCode = (string) ($activeAssignment['role_code'] ?? '');
            $eligible = class_exists('StaffQrCredentialService')
                ? StaffQrCredentialService::isRoleEligible($roleCode)
                : in_array($roleCode, ['COMMON_FILING_STAFF', 'SECTION_STAFF', 'TABLE_STAFF'], true);

            $qrCheck = $pdo->prepare(
                "SELECT credential_status, credential_version
                 FROM staff_qr_credentials
                 WHERE staff_qr_credential_id = :cid AND user_id = :uid
                 LIMIT 1"
            );
            $qrCheck->execute([':cid' => $credId, ':uid' => $userId]);
            $qrRow = $qrCheck->fetch();

            if (
                !$eligible
                || $qrRow === false
                || (string) $qrRow['credential_status'] !== 'ACTIVE'
                || (int) $qrRow['credential_version'] !== $credVer
            ) {
                AuditService::log(
                    $pdo,
                    $userId,
                    'STAFF_QR_AUTH',
                    'STAFF_QR_SESSION_INVALIDATED',
                    'staff_qr_credentials',
                    (string) $credId,
                    null,
                    ['reason' => 'CREDENTIAL_REVOKED_OR_CHANGED_OR_INELIGIBLE', 'result' => 'INVALIDATED'],
                    jt_client_ip()
                );
                SessionManager::destroy();
                return null;
            }
        }

        $permissions = self::fetchPermissionsForRoles($pdo, [$activeRoleId]);
        $roleCodes = [(string) $activeAssignment['role_code']];

        $isActiveSuperAdmin = ($activeAssignment['role_code'] ?? '') === 'SUPER_ADMIN'
            && ($activeAssignment['assignment_scope'] ?? '') === 'DISTRICT';

        $_SESSION['jt_must_change_password'] = (bool) $row['must_change_password'];

        return [
            'user_id'              => (int) $row['user_id'],
            'staff_id'             => (int) $row['staff_id'],
            'username'             => (string) $row['username'],
            'employee_code'        => (string) $row['employee_code'],
            'full_name'            => (string) $row['full_name'],
            'designation'          => (string) $row['designation'],
            'official_email'       => $row['official_email'],
            'must_change_password' => (bool) $row['must_change_password'],
            'last_login_at'        => $row['last_login_at'],
            'assignments'          => $assignments,
            'active_assignment'    => $activeAssignment,
            'role_codes'           => $roleCodes,
            'permissions'          => $permissions,
            'is_super_admin'       => $isActiveSuperAdmin,
        ];
    }

    /**
     * Change password for the currently authenticated user.
     *
     * @return array{ok: bool, message: string}
     */
    public static function changeOwnPassword(
        PDO $pdo,
        int $userId,
        string $currentPassword,
        string $newPassword,
        string $confirmPassword,
        ?string $sourceIp = null
    ): array {
        if ($newPassword !== $confirmPassword) {
            return ['ok' => false, 'message' => 'New password and confirmation do not match.'];
        }

        try {
            Validator::validatePasswordPolicy($newPassword);
        } catch (InvalidArgumentException $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }

        $stmt = $pdo->prepare('SELECT username, password_hash FROM users WHERE user_id = :uid LIMIT 1');
        $stmt->execute([':uid' => $userId]);
        $row = $stmt->fetch();

        if ($row === false || !password_verify($currentPassword, (string) $row['password_hash'])) {
            return ['ok' => false, 'message' => 'Current password is incorrect.'];
        }

        if (password_verify($newPassword, (string) $row['password_hash'])) {
            return ['ok' => false, 'message' => 'New password must differ from your current password.'];
        }

        $newHash = password_hash($newPassword, PASSWORD_DEFAULT);

        $pdo->beginTransaction();
        try {
            $pdo->prepare(
                'UPDATE users SET password_hash = :hash, must_change_password = FALSE WHERE user_id = :uid'
            )->execute([':hash' => $newHash, ':uid' => $userId]);

            AuditService::log(
                $pdo,
                $userId,
                'AUTHENTICATION',
                'PASSWORD_CHANGED',
                'users',
                (string) $userId,
                null,
                ['scope' => 'SELF_ACCOUNT', 'result' => 'SUCCESS', 'username' => $row['username']],
                $sourceIp
            );
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        $_SESSION['jt_must_change_password'] = false;
        $_SESSION['jt_reauth_at'] = time();
        SessionManager::regenerate();

        return ['ok' => true, 'message' => 'Password updated successfully.'];
    }

    public static function logout(PDO $pdo, ?string $sourceIp = null, ?string $userAgent = null): void
    {
        $userId = isset($_SESSION['jt_user_id']) ? (int) $_SESSION['jt_user_id'] : null;
        if ($userId !== null && $userId > 0) {
            $stmt = $pdo->prepare('SELECT username FROM users WHERE user_id = :uid LIMIT 1');
            $stmt->execute([':uid' => $userId]);
            $username = (string) ($stmt->fetchColumn() ?: 'unknown');

            self::recordLoginHistory($pdo, $userId, $username, 'LOGOUT', $sourceIp, $userAgent);
            AuditService::log(
                $pdo,
                $userId,
                'AUTHENTICATION',
                'LOGOUT',
                'users',
                (string) $userId,
                null,
                ['scope' => 'SESSION', 'result' => 'SUCCESS', 'username' => $username],
                $sourceIp
            );
        }

        SessionManager::destroy();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function fetchActiveAssignments(PDO $pdo, int $userId): array
    {
        $stmt = $pdo->prepare(
            "SELECT ua.assignment_id, ua.role_id, ua.assignment_scope, ua.court_id, ua.section_id, ua.table_id,
                    ua.is_primary, ua.effective_from, ua.effective_until,
                    r.role_code, r.role_name, r.hierarchy_level,
                    c.court_code, c.court_name,
                    s.section_code, s.section_name, st_type.type_code AS section_type_code,
                    tbl.table_code, tbl.table_name
             FROM user_assignments ua
             JOIN roles r ON r.role_id = ua.role_id
             LEFT JOIN courts c ON c.court_id = ua.court_id
             LEFT JOIN sections s ON s.section_id = ua.section_id
             LEFT JOIN section_types st_type ON st_type.section_type_id = s.section_type_id
             LEFT JOIN section_tables tbl ON tbl.table_id = ua.table_id
             WHERE ua.user_id = :uid
               AND ua.is_active = TRUE
               AND r.is_active = TRUE
               AND (ua.effective_until IS NULL OR ua.effective_until > NOW())
               AND (ua.court_id IS NULL OR c.is_active = TRUE)
               AND (ua.section_id IS NULL OR s.is_active = TRUE)
               AND (ua.table_id IS NULL OR tbl.is_active = TRUE)
             ORDER BY ua.is_primary DESC, r.hierarchy_level ASC, ua.assignment_id ASC"
        );
        $stmt->execute([':uid' => $userId]);
        return $stmt->fetchAll();
    }

    /**
     * @param array<int, int> $roleIds
     * @return array<int, string>
     */
    private static function fetchPermissionsForRoles(PDO $pdo, array $roleIds): array
    {
        if (count($roleIds) === 0) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($roleIds), '?'));
        $stmt = $pdo->prepare(
            "SELECT DISTINCT p.permission_code
             FROM role_permissions rp
             JOIN permissions p ON p.permission_id = rp.permission_id
             WHERE rp.role_id IN ($placeholders)
             ORDER BY p.permission_code"
        );
        $stmt->execute($roleIds);
        return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * @param array<int, array<string, mixed>> $assignments
     */
    public static function assignmentsContainSuperAdmin(array $assignments): bool
    {
        foreach ($assignments as $a) {
            if (($a['role_code'] ?? '') === 'SUPER_ADMIN' && ($a['assignment_scope'] ?? '') === 'DISTRICT') {
                return true;
            }
        }
        return false;
    }

    /**
     * @param array<int, array<string, mixed>> $assignments
     */
    public static function summarizeScopes(array $assignments): string
    {
        $parts = [];
        foreach ($assignments as $a) {
            $scope = (string) ($a['assignment_scope'] ?? '');
            if ($scope === 'DISTRICT') {
                $parts[] = 'DISTRICT';
            } elseif ($scope === 'COMMON_FILING') {
                $parts[] = 'COMMON_FILING';
            } elseif ($scope === 'COURT') {
                $parts[] = 'COURT:' . ($a['court_code'] ?? $a['court_id']);
            } elseif ($scope === 'SECTION') {
                $parts[] = 'SECTION:' . ($a['section_code'] ?? $a['section_id']);
            } elseif ($scope === 'TABLE') {
                $parts[] = 'TABLE:' . ($a['table_code'] ?? $a['table_id']);
            }
        }
        return implode(', ', array_unique($parts));
    }

    private static function isRateLimited(
        PDO $pdo,
        string $username,
        ?string $sourceIp,
        int $maxAttempts,
        int $windowMinutes
    ): bool {
        $interval = sprintf('%d minutes', $windowMinutes);

        $clearStmt = $pdo->prepare(
            "SELECT GREATEST(
                COALESCE((SELECT MAX(occurred_at) FROM login_history WHERE attempted_username = :u1 AND event_outcome = 'SUCCESS'), '-infinity'::timestamptz),
                COALESCE((
                    SELECT MAX(a.occurred_at)
                    FROM audit_logs a
                    JOIN users u ON u.user_id::text = a.target_record_id
                    WHERE a.target_table = 'users'
                      AND a.action_type IN ('ADMIN_PASSWORD_RESET', 'PASSWORD_CHANGED', 'USER_ACTIVATED')
                      AND u.username = :u2
                ), '-infinity'::timestamptz)
             ) AS clear_since"
        );
        $clearStmt->execute([':u1' => $username, ':u2' => $username]);
        $clearSince = (string) ($clearStmt->fetchColumn() ?: '-infinity');

        $stmtUser = $pdo->prepare(
            "SELECT COUNT(*) FROM login_history
             WHERE attempted_username = :username
               AND event_outcome = 'INVALID_CREDENTIALS'
               AND occurred_at >= GREATEST(NOW() - CAST(:win AS INTERVAL), CAST(:clear_since AS TIMESTAMPTZ))"
        );
        $stmtUser->execute([
            ':username'    => $username,
            ':win'         => $interval,
            ':clear_since' => $clearSince,
        ]);
        if ((int) $stmtUser->fetchColumn() >= $maxAttempts) {
            return true;
        }

        if ($sourceIp !== null) {
            $stmtIp = $pdo->prepare(
                "SELECT COUNT(*) FROM login_history lh
                 WHERE lh.source_ip = CAST(:ip AS INET)
                   AND lh.event_outcome = 'INVALID_CREDENTIALS'
                   AND lh.occurred_at >= NOW() - CAST(:win AS INTERVAL)
                   AND lh.occurred_at > COALESCE((
                       SELECT MAX(a.occurred_at)
                       FROM audit_logs a
                       JOIN users u ON u.user_id::text = a.target_record_id
                       WHERE a.target_table = 'users'
                         AND a.action_type IN ('ADMIN_PASSWORD_RESET', 'PASSWORD_CHANGED', 'USER_ACTIVATED')
                         AND u.username = lh.attempted_username
                   ), '-infinity'::timestamptz)"
            );
            $stmtIp->execute([':ip' => $sourceIp, ':win' => $interval]);
            // Higher threshold per IP to allow shared court workstations without false lockouts
            if ((int) $stmtIp->fetchColumn() >= ($maxAttempts * 3)) {
                return true;
            }
        }

        return false;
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
            'INSERT INTO login_history (user_id, attempted_username, event_outcome, source_ip, user_agent)
             VALUES (:uid, :username, :outcome, :ip, :ua)'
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

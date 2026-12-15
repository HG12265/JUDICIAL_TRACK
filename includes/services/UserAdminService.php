<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Staff, User Account, Role & Access Assignment Service
 * Enforces server-side hierarchy validation, atomic transactions, password hashing,
 * audit logging, and final active Super Admin protection.
 */

if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(403);
    exit('Access denied.');
}

final class UserAdminService
{
    /**
     * @return array<int, array<string, mixed>>
     */
    public static function listStaff(PDO $pdo, string $search = '', string $status = ''): array
    {
        $where = [];
        $params = [];

        if ($search !== '') {
            $where[] = '(s.employee_code ILIKE :search OR s.full_name ILIKE :search OR s.designation ILIKE :search OR COALESCE(u.username, \'\') ILIKE :search)';
            $params[':search'] = '%' . $search . '%';
        }
        if ($status === 'active') {
            $where[] = 's.is_active = TRUE';
        } elseif ($status === 'inactive') {
            $where[] = 's.is_active = FALSE';
        }

        $whereSql = count($where) > 0 ? 'WHERE ' . implode(' AND ', $where) : '';

        $stmt = $pdo->prepare(
            "SELECT s.staff_id, s.employee_code, s.full_name, s.designation, s.official_email,
                    s.official_phone, s.is_active, s.created_at,
                    u.user_id, u.username, u.account_status,
                    COUNT(ua.assignment_id) FILTER (WHERE ua.is_active = TRUE) AS active_assignments
             FROM staff s
             LEFT JOIN users u ON u.staff_id = s.staff_id
             LEFT JOIN user_assignments ua ON ua.user_id = u.user_id
             $whereSql
             GROUP BY s.staff_id, u.user_id
             ORDER BY s.full_name ASC"
        );
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function getStaff(PDO $pdo, int $staffId): ?array
    {
        $stmt = $pdo->prepare(
            'SELECT s.*, u.user_id, u.username, u.account_status, u.must_change_password, u.last_login_at
             FROM staff s
             LEFT JOIN users u ON u.staff_id = s.staff_id
             WHERE s.staff_id = :sid
             LIMIT 1'
        );
        $stmt->execute([':sid' => $staffId]);
        $row = $stmt->fetch();
        return $row !== false ? $row : null;
    }

    public static function createStaff(PDO $pdo, array $input, int $actorUserId, ?string $ip): int
    {
        $employeeCode = Validator::validateCode($input['employee_code'] ?? '', 'Employee Code', 50);
        $fullName = Validator::requireNonEmpty($input['full_name'] ?? '', 'Full Name', 150);
        $designation = Validator::requireNonEmpty($input['designation'] ?? '', 'Designation', 120);
        $email = Validator::validateOptionalEmail($input['official_email'] ?? '');
        $phone = Validator::validateOptionalPhone($input['official_phone'] ?? '');

        $pdo->beginTransaction();
        try {
            $dup = $pdo->prepare('SELECT 1 FROM staff WHERE employee_code = :code LIMIT 1');
            $dup->execute([':code' => $employeeCode]);
            if ($dup->fetchColumn() !== false) {
                throw new RuntimeException('An employee with this employee code already exists.');
            }

            if ($email !== null) {
                $dupEmail = $pdo->prepare('SELECT 1 FROM staff WHERE LOWER(official_email) = LOWER(:email) LIMIT 1');
                $dupEmail->execute([':email' => $email]);
                if ($dupEmail->fetchColumn() !== false) {
                    throw new RuntimeException('An employee with this official email already exists.');
                }
            }

            $stmt = $pdo->prepare(
                'INSERT INTO staff (employee_code, full_name, designation, official_email, official_phone, is_active)
                 VALUES (:code, :name, :desig, :email, :phone, TRUE)
                 RETURNING staff_id'
            );
            $stmt->execute([
                ':code'  => $employeeCode,
                ':name'  => $fullName,
                ':desig' => $designation,
                ':email' => $email,
                ':phone' => $phone,
            ]);
            $staffId = (int) $stmt->fetchColumn();

            AuditService::log(
                $pdo,
                $actorUserId,
                'USER_MANAGEMENT',
                'STAFF_CREATED',
                'staff',
                (string) $staffId,
                null,
                [
                    'scope'         => 'STAFF:' . $employeeCode,
                    'employee_code' => $employeeCode,
                    'full_name'     => $fullName,
                    'designation'   => $designation,
                    'result'        => 'SUCCESS',
                ],
                $ip
            );

            $pdo->commit();
            return $staffId;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public static function updateStaff(PDO $pdo, int $staffId, array $input, int $actorUserId, ?string $ip): void
    {
        $employeeCode = Validator::validateCode($input['employee_code'] ?? '', 'Employee Code', 50);
        $fullName = Validator::requireNonEmpty($input['full_name'] ?? '', 'Full Name', 150);
        $designation = Validator::requireNonEmpty($input['designation'] ?? '', 'Designation', 120);
        $email = Validator::validateOptionalEmail($input['official_email'] ?? '');
        $phone = Validator::validateOptionalPhone($input['official_phone'] ?? '');

        $pdo->beginTransaction();
        try {
            $before = self::getStaff($pdo, $staffId);
            if ($before === null) {
                throw new RuntimeException('Staff member not found.');
            }

            $dup = $pdo->prepare('SELECT 1 FROM staff WHERE employee_code = :code AND staff_id <> :sid LIMIT 1');
            $dup->execute([':code' => $employeeCode, ':sid' => $staffId]);
            if ($dup->fetchColumn() !== false) {
                throw new RuntimeException('Another employee already uses this employee code.');
            }

            if ($email !== null) {
                $dupEmail = $pdo->prepare('SELECT 1 FROM staff WHERE LOWER(official_email) = LOWER(:email) AND staff_id <> :sid LIMIT 1');
                $dupEmail->execute([':email' => $email, ':sid' => $staffId]);
                if ($dupEmail->fetchColumn() !== false) {
                    throw new RuntimeException('Another employee already uses this official email.');
                }
            }

            $pdo->prepare(
                'UPDATE staff
                 SET employee_code = :code, full_name = :name, designation = :desig,
                     official_email = :email, official_phone = :phone
                 WHERE staff_id = :sid'
            )->execute([
                ':code'  => $employeeCode,
                ':name'  => $fullName,
                ':desig' => $designation,
                ':email' => $email,
                ':phone' => $phone,
                ':sid'   => $staffId,
            ]);

            AuditService::log(
                $pdo,
                $actorUserId,
                'USER_MANAGEMENT',
                'STAFF_UPDATED',
                'staff',
                (string) $staffId,
                ['employee_code' => $before['employee_code'], 'full_name' => $before['full_name']],
                [
                    'scope'         => 'STAFF:' . $employeeCode,
                    'employee_code' => $employeeCode,
                    'full_name'     => $fullName,
                    'designation'   => $designation,
                    'result'        => 'SUCCESS',
                ],
                $ip
            );

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public static function setStaffActive(PDO $pdo, int $staffId, bool $active, int $actorUserId, ?string $ip): void
    {
        $pdo->beginTransaction();
        try {
            $before = self::getStaff($pdo, $staffId);
            if ($before === null) {
                throw new RuntimeException('Staff member not found.');
            }

            if (!$active && !empty($before['user_id'])) {
                self::ensureOtherActiveSuperAdminRemains($pdo, (int) $before['user_id'], null);
            }

            $stmt = $pdo->prepare('UPDATE staff SET is_active = :active WHERE staff_id = :sid');
            $stmt->bindValue(':active', $active, PDO::PARAM_BOOL);
            $stmt->bindValue(':sid', $staffId, PDO::PARAM_INT);
            $stmt->execute();

            AuditService::log(
                $pdo,
                $actorUserId,
                'USER_MANAGEMENT',
                $active ? 'STAFF_ACTIVATED' : 'STAFF_DEACTIVATED',
                'staff',
                (string) $staffId,
                ['is_active' => (bool) $before['is_active']],
                ['scope' => 'STAFF:' . $before['employee_code'], 'is_active' => $active, 'result' => 'SUCCESS'],
                $ip
            );

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function listStaffWithoutUser(PDO $pdo): array
    {
        return $pdo->query(
            'SELECT s.staff_id, s.employee_code, s.full_name, s.designation
             FROM staff s
             LEFT JOIN users u ON u.staff_id = s.staff_id
             WHERE u.user_id IS NULL AND s.is_active = TRUE
             ORDER BY s.full_name ASC'
        )->fetchAll();
    }

    /**
     * Never returns password_hash.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function listUsers(PDO $pdo, string $search = '', string $status = ''): array
    {
        $where = [];
        $params = [];

        if ($search !== '') {
            $where[] = '(u.username ILIKE :search OR s.full_name ILIKE :search OR s.employee_code ILIKE :search)';
            $params[':search'] = '%' . $search . '%';
        }
        if ($status !== '') {
            $where[] = 'u.account_status = :status';
            $params[':status'] = $status;
        }

        $whereSql = count($where) > 0 ? 'WHERE ' . implode(' AND ', $where) : '';

        $stmt = $pdo->prepare(
            "SELECT u.user_id, u.staff_id, u.username, u.account_status, u.must_change_password,
                    u.failed_login_attempts, u.last_login_at, u.created_at,
                    s.employee_code, s.full_name, s.designation, s.is_active AS staff_is_active,
                    COUNT(ua.assignment_id) FILTER (WHERE ua.is_active = TRUE) AS active_assignment_count,
                    MAX(ua.assignment_id) FILTER (WHERE ua.is_active = TRUE) AS active_assignment_id,
                    MAX(r.role_code) FILTER (WHERE ua.is_active = TRUE) AS active_role_code,
                    MAX(r.role_name) FILTER (WHERE ua.is_active = TRUE) AS active_role_name,
                    MAX(ua.assignment_scope) FILTER (WHERE ua.is_active = TRUE) AS active_assignment_scope,
                    MAX(c.court_code) FILTER (WHERE ua.is_active = TRUE) AS active_court_code,
                    MAX(c.court_name) FILTER (WHERE ua.is_active = TRUE) AS active_court_name,
                    MAX(sec.section_code) FILTER (WHERE ua.is_active = TRUE) AS active_section_code,
                    MAX(sec.section_name) FILTER (WHERE ua.is_active = TRUE) AS active_section_name,
                    MAX(tbl.table_code) FILTER (WHERE ua.is_active = TRUE) AS active_table_code,
                    MAX(tbl.table_name) FILTER (WHERE ua.is_active = TRUE) AS active_table_name,
                    CASE
                        WHEN COUNT(ua.assignment_id) FILTER (WHERE ua.is_active = TRUE) = 0 THEN 'No Active Assignment'
                        WHEN COUNT(ua.assignment_id) FILTER (WHERE ua.is_active = TRUE) > 1 THEN 'CONFLICT: Multiple Active Assignments'
                        ELSE MAX(r.role_name || CASE
                            WHEN ua.assignment_scope = 'DISTRICT' THEN ' [District]'
                            WHEN ua.assignment_scope = 'COMMON_FILING' THEN ' [Common Filing]'
                            WHEN c.court_code IS NOT NULL AND tbl.table_name IS NOT NULL THEN ' [' || c.court_code || ' / ' || sec.section_name || ' / ' || tbl.table_name || ']'
                            WHEN c.court_code IS NOT NULL AND sec.section_name IS NOT NULL THEN ' [' || c.court_code || ' / ' || sec.section_name || ']'
                            WHEN c.court_code IS NOT NULL THEN ' [' || c.court_code || ']'
                            ELSE ''
                        END) FILTER (WHERE ua.is_active = TRUE)
                    END AS active_roles_summary
             FROM users u
             JOIN staff s ON s.staff_id = u.staff_id
             LEFT JOIN user_assignments ua ON ua.user_id = u.user_id
             LEFT JOIN roles r ON r.role_id = ua.role_id
             LEFT JOIN courts c ON c.court_id = ua.court_id
             LEFT JOIN sections sec ON sec.section_id = ua.section_id
             LEFT JOIN section_tables tbl ON tbl.table_id = ua.table_id
             $whereSql
             GROUP BY u.user_id, s.staff_id
             ORDER BY u.created_at DESC, u.username ASC"
        );
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    /**
     * Never returns password_hash.
     *
     * @return array<string, mixed>|null
     */
    public static function getUser(PDO $pdo, int $userId): ?array
    {
        $stmt = $pdo->prepare(
            'SELECT u.user_id, u.staff_id, u.username, u.account_status, u.must_change_password,
                    u.failed_login_attempts, u.locked_until, u.last_login_at, u.created_at,
                    s.employee_code, s.full_name, s.designation, s.official_email, s.is_active AS staff_is_active
             FROM users u
             JOIN staff s ON s.staff_id = u.staff_id
             WHERE u.user_id = :uid
             LIMIT 1'
        );
        $stmt->execute([':uid' => $userId]);
        $row = $stmt->fetch();
        return $row !== false ? $row : null;
    }

    public static function createUserWithAssignment(PDO $pdo, array $input, int $actorUserId, ?string $ip): int
    {
        $staffId = Validator::validatePositiveInt($input['staff_id'] ?? null, 'Staff Member');
        $username = Validator::validateUsername($input['username'] ?? '');
        $password = (string) ($input['password'] ?? '');
        $confirmPassword = (string) ($input['confirm_password'] ?? '');
        $mustChange = !isset($input['must_change_password']) || $input['must_change_password'] === '1';

        if ($password !== $confirmPassword) {
            throw new InvalidArgumentException('Password and confirmation do not match.');
        }
        Validator::validatePasswordPolicy($password);
        $passwordHash = password_hash($password, PASSWORD_DEFAULT);

        $pdo->beginTransaction();
        try {
            $staff = self::getStaff($pdo, $staffId);
            if ($staff === null || !(bool) $staff['is_active']) {
                throw new RuntimeException('Selected staff member does not exist or is inactive.');
            }
            if (!empty($staff['user_id'])) {
                throw new RuntimeException('Selected staff member already has an individual user account.');
            }

            $dupUser = $pdo->prepare('SELECT 1 FROM users WHERE username = :uname LIMIT 1');
            $dupUser->execute([':uname' => $username]);
            if ($dupUser->fetchColumn() !== false) {
                throw new RuntimeException('Username is already in use.');
            }

            $resolvedAssignment = self::validateAssignmentTarget($pdo, $input);

            $stmtUser = $pdo->prepare(
                'INSERT INTO users (staff_id, username, password_hash, account_status, must_change_password)
                 VALUES (:sid, :uname, :hash, \'ACTIVE\', :must_change)
                 RETURNING user_id'
            );
            $stmtUser->bindValue(':sid', $staffId, PDO::PARAM_INT);
            $stmtUser->bindValue(':uname', $username, PDO::PARAM_STR);
            $stmtUser->bindValue(':hash', $passwordHash, PDO::PARAM_STR);
            $stmtUser->bindValue(':must_change', $mustChange, PDO::PARAM_BOOL);
            $stmtUser->execute();
            $newUserId = (int) $stmtUser->fetchColumn();

            $assignmentId = self::insertAssignmentRow($pdo, $newUserId, $resolvedAssignment, true, $actorUserId);

            AuditService::log(
                $pdo,
                $actorUserId,
                'USER_MANAGEMENT',
                'USER_CREATED',
                'users',
                (string) $newUserId,
                null,
                [
                    'scope'         => $resolvedAssignment['scope_label'],
                    'username'      => $username,
                    'employee_code' => $staff['employee_code'],
                    'role_code'     => $resolvedAssignment['role_code'],
                    'assignment_id' => $assignmentId,
                    'result'        => 'SUCCESS',
                ],
                $ip
            );

            $pdo->commit();
            return $newUserId;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public static function setUserAccountStatus(PDO $pdo, int $userId, string $targetStatus, int $actorUserId, ?string $ip): void
    {
        if (!in_array($targetStatus, ['ACTIVE', 'DEACTIVATED', 'SUSPENDED'], true)) {
            throw new InvalidArgumentException('Invalid account status.');
        }

        $pdo->beginTransaction();
        try {
            $before = self::getUser($pdo, $userId);
            if ($before === null) {
                throw new RuntimeException('User account not found.');
            }

            if ($targetStatus !== 'ACTIVE') {
                self::ensureOtherActiveSuperAdminRemains($pdo, $userId, null);
            }

            $pdo->prepare(
                'UPDATE users
                 SET account_status = :status,
                     failed_login_attempts = CASE WHEN :status_chk = \'ACTIVE\' THEN 0 ELSE failed_login_attempts END,
                     locked_until = CASE WHEN :status_chk2 = \'ACTIVE\' THEN NULL ELSE locked_until END
                 WHERE user_id = :uid'
            )->execute([
                ':status'      => $targetStatus,
                ':status_chk'  => $targetStatus,
                ':status_chk2' => $targetStatus,
                ':uid'         => $userId,
            ]);

            $action = $targetStatus === 'ACTIVE' ? 'USER_ACTIVATED' : 'USER_DEACTIVATED';
            AuditService::log(
                $pdo,
                $actorUserId,
                'USER_MANAGEMENT',
                $action,
                'users',
                (string) $userId,
                ['account_status' => $before['account_status']],
                [
                    'scope'          => 'USER:' . $before['username'],
                    'username'       => $before['username'],
                    'account_status' => $targetStatus,
                    'result'         => 'SUCCESS',
                ],
                $ip
            );

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public static function resetUserPassword(
        PDO $pdo,
        int $userId,
        string $newPassword,
        string $confirmPassword,
        bool $requireChangeOnLogin,
        int $actorUserId,
        ?string $ip
    ): void {
        if ($newPassword !== $confirmPassword) {
            throw new InvalidArgumentException('New password and confirmation do not match.');
        }
        Validator::validatePasswordPolicy($newPassword);
        $hash = password_hash($newPassword, PASSWORD_DEFAULT);

        $pdo->beginTransaction();
        try {
            $user = self::getUser($pdo, $userId);
            if ($user === null) {
                throw new RuntimeException('User account not found.');
            }

            $stmt = $pdo->prepare(
                'UPDATE users
                 SET password_hash = :hash,
                     must_change_password = :must_change,
                     failed_login_attempts = 0,
                     locked_until = NULL
                 WHERE user_id = :uid'
            );
            $stmt->bindValue(':hash', $hash, PDO::PARAM_STR);
            $stmt->bindValue(':must_change', $requireChangeOnLogin, PDO::PARAM_BOOL);
            $stmt->bindValue(':uid', $userId, PDO::PARAM_INT);
            $stmt->execute();

            AuditService::log(
                $pdo,
                $actorUserId,
                'USER_MANAGEMENT',
                'ADMIN_PASSWORD_RESET',
                'users',
                (string) $userId,
                null,
                [
                    'scope'                => 'USER:' . $user['username'],
                    'username'             => $user['username'],
                    'must_change_password' => $requireChangeOnLogin,
                    'result'               => 'SUCCESS',
                ],
                $ip
            );

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function listRolesWithPermissions(PDO $pdo): array
    {
        $roles = $pdo->query(
            'SELECT r.role_id, r.role_code, r.role_name, r.hierarchy_level, r.scope_type, r.description, r.is_active,
                    COUNT(DISTINCT ua.user_id) FILTER (WHERE ua.is_active = TRUE) AS active_users
             FROM roles r
             LEFT JOIN user_assignments ua ON ua.role_id = r.role_id
             GROUP BY r.role_id
             ORDER BY r.hierarchy_level ASC, r.role_name ASC'
        )->fetchAll();

        $permStmt = $pdo->query(
            'SELECT rp.role_id, p.permission_code, p.module_code, p.description
             FROM role_permissions rp
             JOIN permissions p ON p.permission_id = rp.permission_id
             ORDER BY p.module_code ASC, p.permission_code ASC'
        );
        $permsByRole = [];
        foreach ($permStmt->fetchAll() as $p) {
            $permsByRole[(int) $p['role_id']][] = $p;
        }

        foreach ($roles as &$role) {
            $role['permissions'] = $permsByRole[(int) $role['role_id']] ?? [];
        }
        unset($role);

        return $roles;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function listAllPermissions(PDO $pdo): array
    {
        return $pdo->query(
            'SELECT permission_id, permission_code, module_code, description
             FROM permissions
             ORDER BY module_code ASC, permission_code ASC'
        )->fetchAll();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function listAssignments(PDO $pdo, ?int $userId = null, ?int $courtId = null, bool $includeInactive = true): array
    {
        $where = [];
        $params = [];

        if ($userId !== null) {
            $where[] = 'ua.user_id = :uid';
            $params[':uid'] = $userId;
        }
        if ($courtId !== null) {
            $where[] = 'ua.court_id = :cid';
            $params[':cid'] = $courtId;
        }
        if (!$includeInactive) {
            $where[] = 'ua.is_active = TRUE';
        }

        $whereSql = count($where) > 0 ? 'WHERE ' . implode(' AND ', $where) : '';

        $stmt = $pdo->prepare(
            "SELECT ua.assignment_id, ua.user_id, ua.role_id, ua.assignment_scope,
                    ua.court_id, ua.section_id, ua.table_id, ua.is_primary, ua.is_active,
                    ua.effective_from, ua.effective_until, ua.created_at,
                    u.username, u.account_status,
                    s.employee_code, s.full_name,
                    r.role_code, r.role_name,
                    c.court_code, c.court_name,
                    sec.section_code, sec.section_name,
                    tbl.table_code, tbl.table_name
             FROM user_assignments ua
             JOIN users u ON u.user_id = ua.user_id
             JOIN staff s ON s.staff_id = u.staff_id
             JOIN roles r ON r.role_id = ua.role_id
             LEFT JOIN courts c ON c.court_id = ua.court_id
             LEFT JOIN sections sec ON sec.section_id = ua.section_id
             LEFT JOIN section_tables tbl ON tbl.table_id = ua.table_id
             $whereSql
             ORDER BY ua.is_active DESC, ua.created_at DESC, ua.assignment_id DESC"
        );
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    /**
     * List active users who currently have zero active assignments (eligible for a new assignment).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function listUsersWithoutActiveAssignment(PDO $pdo): array
    {
        return $pdo->query(
            "SELECT u.user_id, u.username, u.account_status,
                    s.employee_code, s.full_name, s.designation
             FROM users u
             JOIN staff s ON s.staff_id = u.staff_id
             WHERE u.account_status = 'ACTIVE'
               AND s.is_active = TRUE
               AND NOT EXISTS (
                   SELECT 1 FROM user_assignments ua
                   WHERE ua.user_id = u.user_id AND ua.is_active = TRUE
               )
             ORDER BY s.full_name ASC, u.username ASC"
        )->fetchAll();
    }

    /**
     * Identify users holding more than one active assignment (legacy conflict diagnostic).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function listConflictingUsers(PDO $pdo): array
    {
        $rows = $pdo->query(
            "SELECT u.user_id, u.username, u.account_status,
                    s.employee_code, s.full_name, s.designation,
                    ua.assignment_id, ua.assignment_scope, ua.is_primary, ua.created_at,
                    r.role_id, r.role_code, r.role_name,
                    c.court_id, c.court_code, c.court_name,
                    sec.section_id, sec.section_code, sec.section_name,
                    tbl.table_id, tbl.table_code, tbl.table_name
             FROM user_assignments ua
             JOIN users u ON u.user_id = ua.user_id
             JOIN staff s ON s.staff_id = u.staff_id
             JOIN roles r ON r.role_id = ua.role_id
             LEFT JOIN courts c ON c.court_id = ua.court_id
             LEFT JOIN sections sec ON sec.section_id = ua.section_id
             LEFT JOIN section_tables tbl ON tbl.table_id = ua.table_id
             WHERE ua.is_active = TRUE
               AND ua.user_id IN (
                   SELECT user_id
                   FROM user_assignments
                   WHERE is_active = TRUE
                   GROUP BY user_id
                   HAVING COUNT(*) > 1
               )
             ORDER BY s.full_name ASC, ua.assignment_id ASC"
        )->fetchAll();

        $grouped = [];
        foreach ($rows as $row) {
            $uid = (int) $row['user_id'];
            if (!isset($grouped[$uid])) {
                $grouped[$uid] = [
                    'user_id'        => $uid,
                    'username'       => $row['username'],
                    'account_status' => $row['account_status'],
                    'employee_code'  => $row['employee_code'],
                    'full_name'      => $row['full_name'],
                    'designation'    => $row['designation'],
                    'assignments'    => [],
                ];
            }
            $grouped[$uid]['assignments'][] = $row;
        }

        return array_values($grouped);
    }

    public static function assignRole(PDO $pdo, array $input, int $actorUserId, ?string $ip): int
    {
        $userId = Validator::validatePositiveInt($input['user_id'] ?? null, 'User Account');

        $pdo->beginTransaction();
        try {
            $userStmt = $pdo->prepare(
                'SELECT u.user_id, u.username, u.account_status, s.is_active AS staff_is_active
                 FROM users u
                 JOIN staff s ON s.staff_id = u.staff_id
                 WHERE u.user_id = :uid
                 FOR UPDATE OF u'
            );
            $userStmt->execute([':uid' => $userId]);
            $user = $userStmt->fetch();
            if ($user === false) {
                throw new RuntimeException('Selected user account does not exist.');
            }

            $resolved = self::validateAssignmentTarget($pdo, $input);

            $existingStmt = $pdo->prepare(
                'SELECT ua.assignment_id, ua.assignment_scope, r.role_code, r.role_name
                 FROM user_assignments ua
                 JOIN roles r ON r.role_id = ua.role_id
                 WHERE ua.user_id = :uid AND ua.is_active = TRUE
                 FOR UPDATE OF ua'
            );
            $existingStmt->execute([':uid' => $userId]);
            $existing = $existingStmt->fetchAll();

            if (count($existing) > 0) {
                $pdo->rollBack();
                AuditService::log(
                    $pdo,
                    $actorUserId,
                    'USER_MANAGEMENT',
                    'DUPLICATE_ASSIGNMENT_ATTEMPTED',
                    'user_assignments',
                    (string) $userId,
                    ['active_assignment_count' => count($existing), 'existing_role' => $existing[0]['role_code']],
                    [
                        'username'       => $user['username'],
                        'attempted_role' => $resolved['role_code'],
                        'attempted_scope'=> $resolved['scope_label'],
                        'result'         => 'DENIED',
                    ],
                    $ip
                );
                throw new RuntimeException(
                    'Single-role policy violation: this user already holds an active assignment (' .
                    $existing[0]['role_name'] . '). Use Change Role / Assignment or revoke the active assignment first.'
                );
            }

            $assignmentId = self::insertAssignmentRow($pdo, $userId, $resolved, true, $actorUserId);

            AuditService::log(
                $pdo,
                $actorUserId,
                'USER_MANAGEMENT',
                'ROLE_ASSIGNMENT_CREATED',
                'user_assignments',
                (string) $assignmentId,
                null,
                [
                    'scope'         => $resolved['scope_label'],
                    'username'      => $user['username'],
                    'role_code'     => $resolved['role_code'],
                    'assignment_id' => $assignmentId,
                    'result'        => 'SUCCESS',
                ],
                $ip
            );

            $pdo->commit();
            return $assignmentId;
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ((string) $e->getCode() === '23505') {
                AuditService::log(
                    $pdo,
                    $actorUserId,
                    'USER_MANAGEMENT',
                    'DUPLICATE_ASSIGNMENT_ATTEMPTED',
                    'user_assignments',
                    (string) $userId,
                    null,
                    ['sqlstate' => '23505', 'result' => 'DENIED'],
                    $ip
                );
                throw new RuntimeException('Single-role policy violation: user already holds an active role assignment.');
            }
            throw $e;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Atomically replace a user's single active role and organisational assignment while preserving full history.
     */
    public static function replaceUserAssignment(PDO $pdo, int $userId, array $input, int $actorUserId, ?string $ip): int
    {
        $pdo->beginTransaction();
        try {
            $userStmt = $pdo->prepare(
                'SELECT u.user_id, u.username, u.account_status, s.is_active AS staff_is_active
                 FROM users u
                 JOIN staff s ON s.staff_id = u.staff_id
                 WHERE u.user_id = :uid
                 FOR UPDATE OF u'
            );
            $userStmt->execute([':uid' => $userId]);
            $user = $userStmt->fetch();
            if ($user === false) {
                throw new RuntimeException('Selected user account does not exist.');
            }

            $activeStmt = $pdo->prepare(
                'SELECT ua.*, r.role_code, r.role_name
                 FROM user_assignments ua
                 JOIN roles r ON r.role_id = ua.role_id
                 WHERE ua.user_id = :uid AND ua.is_active = TRUE
                 ORDER BY ua.assignment_id ASC
                 FOR UPDATE OF ua'
            );
            $activeStmt->execute([':uid' => $userId]);
            $activeRows = $activeStmt->fetchAll();

            if (count($activeRows) === 0) {
                throw new RuntimeException('This user currently has no active assignment to replace. Grant an initial assignment instead.');
            }
            if (count($activeRows) > 1) {
                throw new RuntimeException('This user holds conflicting active assignments that must be reconciled before changing their role.');
            }

            $old = $activeRows[0];
            $resolved = self::validateAssignmentTarget($pdo, $input);

            $sameAssignment = (int) $old['role_id'] === $resolved['role_id']
                && (string) $old['assignment_scope'] === $resolved['assignment_scope']
                && ($old['court_id'] === null ? null : (int) $old['court_id']) === $resolved['court_id']
                && ($old['section_id'] === null ? null : (int) $old['section_id']) === $resolved['section_id']
                && ($old['table_id'] === null ? null : (int) $old['table_id']) === $resolved['table_id'];

            if ($sameAssignment) {
                throw new RuntimeException('Selected role and organisational scope match the user\'s current active assignment.');
            }

            if ($old['role_code'] === 'SUPER_ADMIN' && $resolved['role_code'] !== 'SUPER_ADMIN') {
                self::ensureOtherActiveSuperAdminRemains($pdo, null, (int) $old['assignment_id']);
            }

            $pdo->prepare(
                'UPDATE user_assignments
                 SET is_active = FALSE, is_primary = FALSE, effective_until = NOW()
                 WHERE assignment_id = :aid'
            )->execute([':aid' => (int) $old['assignment_id']]);

            $newAssignmentId = self::insertAssignmentRow($pdo, $userId, $resolved, true, $actorUserId);

            $pdo->prepare('UPDATE users SET updated_at = NOW() WHERE user_id = :uid')
                ->execute([':uid' => $userId]);

            AuditService::log(
                $pdo,
                $actorUserId,
                'USER_MANAGEMENT',
                'ROLE_ASSIGNMENT_REPLACED',
                'user_assignments',
                (string) $newAssignmentId,
                [
                    'previous_assignment_id' => (int) $old['assignment_id'],
                    'previous_role_code'     => $old['role_code'],
                    'previous_role_name'     => $old['role_name'],
                    'previous_scope'         => $old['assignment_scope'],
                    'previous_court_id'      => $old['court_id'] !== null ? (int) $old['court_id'] : null,
                    'previous_section_id'    => $old['section_id'] !== null ? (int) $old['section_id'] : null,
                    'previous_table_id'      => $old['table_id'] !== null ? (int) $old['table_id'] : null,
                ],
                [
                    'scope'             => $resolved['scope_label'],
                    'username'          => $user['username'],
                    'assignment_id'     => $newAssignmentId,
                    'new_role_code'     => $resolved['role_code'],
                    'new_scope'         => $resolved['assignment_scope'],
                    'new_court_id'      => $resolved['court_id'],
                    'new_section_id'    => $resolved['section_id'],
                    'new_table_id'      => $resolved['table_id'],
                    'result'            => 'SUCCESS',
                ],
                $ip
            );

            $pdo->commit();
            return $newAssignmentId;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Explicitly reconcile a user holding >1 active assignments by retaining only $keepAssignmentId.
     */
    public static function reconcileUserAssignments(PDO $pdo, int $userId, int $keepAssignmentId, int $actorUserId, ?string $ip): void
    {
        $pdo->beginTransaction();
        try {
            $userStmt = $pdo->prepare(
                'SELECT user_id, username FROM users WHERE user_id = :uid FOR UPDATE'
            );
            $userStmt->execute([':uid' => $userId]);
            $user = $userStmt->fetch();
            if ($user === false) {
                throw new RuntimeException('Selected user account does not exist.');
            }

            $activeStmt = $pdo->prepare(
                'SELECT ua.assignment_id, ua.assignment_scope, ua.court_id, ua.section_id, ua.table_id, r.role_code, r.role_name
                 FROM user_assignments ua
                 JOIN roles r ON r.role_id = ua.role_id
                 WHERE ua.user_id = :uid AND ua.is_active = TRUE
                 ORDER BY ua.assignment_id ASC
                 FOR UPDATE OF ua'
            );
            $activeStmt->execute([':uid' => $userId]);
            $activeRows = $activeStmt->fetchAll();

            if (count($activeRows) <= 1) {
                throw new RuntimeException('This user does not have conflicting active assignments.');
            }

            $kept = null;
            $revoked = [];
            foreach ($activeRows as $row) {
                if ((int) $row['assignment_id'] === $keepAssignmentId) {
                    $kept = $row;
                } else {
                    $revoked[] = $row;
                }
            }

            if ($kept === null) {
                throw new RuntimeException('Selected assignment to retain does not belong to this user\'s active assignments.');
            }

            $revokingSuperAdmin = false;
            foreach ($revoked as $rRow) {
                if ($rRow['role_code'] === 'SUPER_ADMIN') {
                    $revokingSuperAdmin = true;
                }
            }
            if ($revokingSuperAdmin && $kept['role_code'] !== 'SUPER_ADMIN') {
                self::ensureOtherActiveSuperAdminRemains($pdo, $userId, null);
            }

            $revokeIds = array_map(static fn (array $r): int => (int) $r['assignment_id'], $revoked);
            $revokeStmt = $pdo->prepare(
                'UPDATE user_assignments
                 SET is_active = FALSE, is_primary = FALSE, effective_until = NOW()
                 WHERE user_id = :uid AND is_active = TRUE AND assignment_id <> :keep_aid'
            );
            $revokeStmt->execute([':uid' => $userId, ':keep_aid' => $keepAssignmentId]);

            $pdo->prepare(
                'UPDATE user_assignments SET is_primary = TRUE WHERE assignment_id = :keep_aid'
            )->execute([':keep_aid' => $keepAssignmentId]);

            $pdo->prepare('UPDATE users SET updated_at = NOW() WHERE user_id = :uid')
                ->execute([':uid' => $userId]);

            AuditService::log(
                $pdo,
                $actorUserId,
                'USER_MANAGEMENT',
                'CONFLICTING_ASSIGNMENTS_RECONCILED',
                'user_assignments',
                (string) $keepAssignmentId,
                [
                    'username'               => $user['username'],
                    'active_before_count'    => count($activeRows),
                    'revoked_assignment_ids' => $revokeIds,
                ],
                [
                    'username'            => $user['username'],
                    'kept_assignment_id'  => $keepAssignmentId,
                    'kept_role_code'      => $kept['role_code'],
                    'kept_scope'          => $kept['assignment_scope'],
                    'revoked_count'       => count($revoked),
                    'result'              => 'SUCCESS',
                ],
                $ip
            );

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public static function deactivateAssignment(PDO $pdo, int $assignmentId, int $actorUserId, ?string $ip): void
    {
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare(
                'SELECT ua.*, u.username, r.role_code
                 FROM user_assignments ua
                 JOIN users u ON u.user_id = ua.user_id
                 JOIN roles r ON r.role_id = ua.role_id
                 WHERE ua.assignment_id = :aid
                 FOR UPDATE'
            );
            $stmt->execute([':aid' => $assignmentId]);
            $row = $stmt->fetch();

            if ($row === false) {
                throw new RuntimeException('Assignment not found.');
            }
            if (!(bool) $row['is_active']) {
                throw new RuntimeException('Assignment is already inactive.');
            }

            if ($row['role_code'] === 'SUPER_ADMIN') {
                self::ensureOtherActiveSuperAdminRemains($pdo, null, $assignmentId);
            }

            $pdo->prepare(
                'UPDATE user_assignments
                 SET is_active = FALSE, is_primary = FALSE, effective_until = NOW()
                 WHERE assignment_id = :aid'
            )->execute([':aid' => $assignmentId]);

            $pdo->prepare('UPDATE users SET updated_at = NOW() WHERE user_id = :uid')
                ->execute([':uid' => (int) $row['user_id']]);

            AuditService::log(
                $pdo,
                $actorUserId,
                'USER_MANAGEMENT',
                'ROLE_ASSIGNMENT_REVOKED',
                'user_assignments',
                (string) $assignmentId,
                ['is_active' => true, 'role_code' => $row['role_code']],
                [
                    'scope'     => $row['assignment_scope'],
                    'username'  => $row['username'],
                    'role_code' => $row['role_code'],
                    'is_active' => false,
                    'result'    => 'SUCCESS',
                ],
                $ip
            );

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Strictly validate role, court, section, and physical work table relationships on the server.
     *
     * @return array{role_id: int, role_code: string, assignment_scope: string, court_id: ?int, section_id: ?int, table_id: ?int, scope_label: string}
     */
    private static function validateAssignmentTarget(PDO $pdo, array $input): array
    {
        $roleId = Validator::validatePositiveInt($input['role_id'] ?? null, 'Role');
        $roleStmt = $pdo->prepare(
            'SELECT role_id, role_code, scope_type, is_active FROM roles WHERE role_id = :rid LIMIT 1'
        );
        $roleStmt->execute([':rid' => $roleId]);
        $role = $roleStmt->fetch();

        if ($role === false || !(bool) $role['is_active']) {
            throw new RuntimeException('Selected role does not exist or is inactive.');
        }

        $scope = (string) $role['scope_type'];
        $roleCode = (string) $role['role_code'];

        if ($scope === 'DISTRICT') {
            return [
                'role_id'          => $roleId,
                'role_code'        => $roleCode,
                'assignment_scope' => 'DISTRICT',
                'court_id'         => null,
                'section_id'       => null,
                'table_id'         => null,
                'scope_label'      => 'DISTRICT',
            ];
        }

        if ($scope === 'COMMON_FILING') {
            $cf = $pdo->query(
                "SELECT s.section_id, s.section_code
                 FROM sections s
                 JOIN section_types st ON st.section_type_id = s.section_type_id
                 WHERE s.scope_level = 'DISTRICT' AND st.type_code = 'COMMON_FILING' AND s.is_active = TRUE
                 LIMIT 1"
            )->fetch();
            if ($cf === false) {
                throw new RuntimeException('District Common Filing Section is not configured or inactive.');
            }
            $tableId = Validator::validateOptionalPositiveInt($input['table_id'] ?? null, 'Work Table');
            if ($tableId !== null) {
                $tblStmt = $pdo->prepare(
                    'SELECT table_id FROM section_tables WHERE table_id = :tid AND section_id = :sid AND court_id IS NULL AND is_active = TRUE'
                );
                $tblStmt->execute([':tid' => $tableId, ':sid' => (int) $cf['section_id']]);
                if ($tblStmt->fetchColumn() === false) {
                    throw new RuntimeException('Selected work table does not belong to the Common Filing Section.');
                }
            }

            return [
                'role_id'          => $roleId,
                'role_code'        => $roleCode,
                'assignment_scope' => 'COMMON_FILING',
                'court_id'         => null,
                'section_id'       => (int) $cf['section_id'],
                'table_id'         => $tableId,
                'scope_label'      => 'COMMON_FILING',
            ];
        }

        $courtId = Validator::validatePositiveInt($input['court_id'] ?? null, 'Court');
        $courtStmt = $pdo->prepare('SELECT court_id, court_code, is_active FROM courts WHERE court_id = :cid LIMIT 1');
        $courtStmt->execute([':cid' => $courtId]);
        $court = $courtStmt->fetch();
        if ($court === false || !(bool) $court['is_active']) {
            throw new RuntimeException('Selected court does not exist or is inactive.');
        }

        if ($scope === 'COURT') {
            return [
                'role_id'          => $roleId,
                'role_code'        => $roleCode,
                'assignment_scope' => 'COURT',
                'court_id'         => $courtId,
                'section_id'       => null,
                'table_id'         => null,
                'scope_label'      => 'COURT:' . $court['court_code'],
            ];
        }

        $sectionId = Validator::validatePositiveInt($input['section_id'] ?? null, 'Section');
        $secStmt = $pdo->prepare(
            "SELECT section_id, section_code, court_id, is_active FROM sections WHERE section_id = :sid AND scope_level = 'COURT' LIMIT 1"
        );
        $secStmt->execute([':sid' => $sectionId]);
        $sec = $secStmt->fetch();
        if ($sec === false || !(bool) $sec['is_active'] || (int) $sec['court_id'] !== $courtId) {
            throw new RuntimeException('Selected section does not belong to the selected court or is inactive.');
        }

        if ($scope === 'SECTION') {
            return [
                'role_id'          => $roleId,
                'role_code'        => $roleCode,
                'assignment_scope' => 'SECTION',
                'court_id'         => $courtId,
                'section_id'       => $sectionId,
                'table_id'         => null,
                'scope_label'      => 'COURT:' . $court['court_code'] . '/SECTION:' . $sec['section_code'],
            ];
        }

        // TABLE scope
        $tableId = Validator::validatePositiveInt($input['table_id'] ?? null, 'Physical Work Table');
        $tblStmt = $pdo->prepare(
            'SELECT table_id, table_code, section_id, court_id, is_active FROM section_tables WHERE table_id = :tid LIMIT 1'
        );
        $tblStmt->execute([':tid' => $tableId]);
        $tbl = $tblStmt->fetch();
        if (
            $tbl === false
            || !(bool) $tbl['is_active']
            || (int) $tbl['section_id'] !== $sectionId
            || (int) $tbl['court_id'] !== $courtId
        ) {
            throw new RuntimeException('Selected physical work table does not belong to the selected court and section.');
        }

        return [
            'role_id'          => $roleId,
            'role_code'        => $roleCode,
            'assignment_scope' => 'TABLE',
            'court_id'         => $courtId,
            'section_id'       => $sectionId,
            'table_id'         => $tableId,
            'scope_label'      => 'COURT:' . $court['court_code'] . '/SECTION:' . $sec['section_code'] . '/TABLE:' . $tbl['table_code'],
        ];
    }

    /**
     * @param array{role_id: int, assignment_scope: string, court_id: ?int, section_id: ?int, table_id: ?int} $resolved
     */
    private static function insertAssignmentRow(
        PDO $pdo,
        int $userId,
        array $resolved,
        bool $isPrimary,
        int $actorUserId
    ): int {
        $stmt = $pdo->prepare(
            'INSERT INTO user_assignments (
                user_id, role_id, assignment_scope, court_id, section_id, table_id,
                is_primary, is_active, assigned_by
             ) VALUES (
                :uid, :rid, :scope, :cid, :sid, :tid,
                :primary, TRUE, :assigned_by
             )
             RETURNING assignment_id'
        );
        $stmt->bindValue(':uid', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':rid', $resolved['role_id'], PDO::PARAM_INT);
        $stmt->bindValue(':scope', $resolved['assignment_scope'], PDO::PARAM_STR);
        $stmt->bindValue(':cid', $resolved['court_id'], $resolved['court_id'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':sid', $resolved['section_id'], $resolved['section_id'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':tid', $resolved['table_id'], $resolved['table_id'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':primary', $isPrimary, PDO::PARAM_BOOL);
        $stmt->bindValue(':assigned_by', $actorUserId, PDO::PARAM_INT);
        $stmt->execute();
        return (int) $stmt->fetchColumn();
    }

    /**
     * Prevent disabling or stripping the last remaining active Super Administrator.
     */
    private static function ensureOtherActiveSuperAdminRemains(PDO $pdo, ?int $excludeUserId, ?int $excludeAssignmentId): void
    {
        $rows = $pdo->query(
            "SELECT u.user_id, ua.assignment_id
             FROM users u
             JOIN staff s ON s.staff_id = u.staff_id
             JOIN user_assignments ua ON ua.user_id = u.user_id
             JOIN roles r ON r.role_id = ua.role_id
             WHERE r.role_code = 'SUPER_ADMIN'
               AND ua.assignment_scope = 'DISTRICT'
               AND u.account_status = 'ACTIVE'
               AND s.is_active = TRUE
               AND ua.is_active = TRUE
               AND (ua.effective_until IS NULL OR ua.effective_until > NOW())
             FOR UPDATE OF u, ua"
        )->fetchAll();

        $remainingUsers = [];
        foreach ($rows as $row) {
            $uid = (int) $row['user_id'];
            $aid = (int) $row['assignment_id'];
            if ($excludeUserId !== null && $uid === $excludeUserId) {
                continue;
            }
            if ($excludeAssignmentId !== null && $aid === $excludeAssignmentId) {
                continue;
            }
            $remainingUsers[$uid] = true;
        }

        if (count($remainingUsers) === 0) {
            throw new RuntimeException(
                'Operation blocked: at least one active Super Administrator account must remain active.'
            );
        }
    }
}

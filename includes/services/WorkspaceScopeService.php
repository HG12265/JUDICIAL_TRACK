<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Server-Side Scoped Workspace Query & Administration Service
 * Enforces strict data isolation for Court Admin, Section Staff, Table Staff, and Common Filing Staff.
 */

if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(403);
    exit('Access denied.');
}

final class WorkspaceScopeService
{
    /**
     * Paginate helper returning safe page bounds.
     *
     * @return array{page: int, per_page: int, total_pages: int, offset: int}
     */
    private static function paginate(int $total, int $page, int $perPage): array
    {
        $perPage = max(5, min(100, $perPage));
        $totalPages = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($totalPages, $page));
        return [
            'page'        => $page,
            'per_page'    => $perPage,
            'total_pages' => $totalPages,
            'offset'      => ($page - 1) * $perPage,
        ];
    }

    // =========================================================================
    // COURT ADMIN SCOPE (Restricted to $courtId)
    // =========================================================================

    /**
     * @return array<string, mixed>|null
     */
    public static function getCourtDetails(PDO $pdo, int $courtId): ?array
    {
        $stmt = $pdo->prepare('SELECT * FROM courts WHERE court_id = :cid AND is_active = TRUE LIMIT 1');
        $stmt->execute([':cid' => $courtId]);
        $row = $stmt->fetch();
        return $row !== false ? $row : null;
    }

    /**
     * @return array<string, int>
     */
    public static function getCourtMetrics(PDO $pdo, int $courtId): array
    {
        $stmt = $pdo->prepare(
            "SELECT
                (SELECT COUNT(*) FROM sections WHERE court_id = :cid1 AND scope_level = 'COURT') AS configured_sections,
                (SELECT COUNT(*) FROM sections WHERE court_id = :cid2 AND scope_level = 'COURT' AND is_active = TRUE) AS active_sections,
                (SELECT COUNT(*) FROM section_tables WHERE court_id = :cid3) AS tables_total,
                (SELECT COUNT(*) FROM section_tables WHERE court_id = :cid4 AND is_active = TRUE) AS active_tables,
                (SELECT COUNT(DISTINCT s.staff_id)
                 FROM user_assignments ua
                 JOIN users u ON u.user_id = ua.user_id
                 JOIN staff s ON s.staff_id = u.staff_id
                 WHERE ua.court_id = :cid5 AND ua.is_active = TRUE AND s.is_active = TRUE) AS assigned_staff,
                (SELECT COUNT(DISTINCT u.user_id)
                 FROM user_assignments ua
                 JOIN users u ON u.user_id = ua.user_id
                 WHERE ua.court_id = :cid6 AND ua.is_active = TRUE) AS associated_accounts,
                (SELECT COUNT(DISTINCT u.user_id)
                 FROM user_assignments ua
                 JOIN users u ON u.user_id = ua.user_id
                 WHERE ua.court_id = :cid7 AND ua.is_active = TRUE AND u.account_status = 'ACTIVE') AS active_accounts"
        );
        for ($i = 1; $i <= 7; $i++) {
            $stmt->bindValue(':cid' . $i, $courtId, PDO::PARAM_INT);
        }
        $stmt->execute();
        $row = $stmt->fetch() ?: [];
        $out = [];
        foreach ($row as $k => $v) {
            $out[$k] = (int) $v;
        }
        return $out;
    }

    /**
     * @return array{rows: array<int, array<string, mixed>>, total: int, page: int, per_page: int, total_pages: int}
     */
    public static function listCourtSectionsPaginated(
        PDO $pdo,
        int $courtId,
        string $search = '',
        string $status = '',
        int $page = 1,
        int $perPage = 15
    ): array {
        $where = ["s.court_id = :cid", "s.scope_level = 'COURT'"];
        $params = [':cid' => $courtId];

        if ($search !== '') {
            $where[] = '(s.section_code ILIKE :search OR s.section_name ILIKE :search OR st.type_name ILIKE :search)';
            $params[':search'] = '%' . $search . '%';
        }
        if ($status === 'active') {
            $where[] = 's.is_active = TRUE';
        } elseif ($status === 'inactive') {
            $where[] = 's.is_active = FALSE';
        }

        $whereSql = 'WHERE ' . implode(' AND ', $where);
        $countStmt = $pdo->prepare(
            "SELECT COUNT(*) FROM sections s JOIN section_types st ON st.section_type_id = s.section_type_id $whereSql"
        );
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();
        $pg = self::paginate($total, $page, $perPage);

        $stmt = $pdo->prepare(
            "SELECT s.section_id, s.section_type_id, s.court_id, s.section_code, s.section_name,
                    s.is_active, s.created_at, st.type_code, st.type_name,
                    COUNT(DISTINCT tbl.table_id) AS table_count,
                    COUNT(DISTINCT ua.assignment_id) FILTER (WHERE ua.is_active = TRUE) AS active_assignments
             FROM sections s
             JOIN section_types st ON st.section_type_id = s.section_type_id
             LEFT JOIN section_tables tbl ON tbl.section_id = s.section_id
             LEFT JOIN user_assignments ua ON ua.section_id = s.section_id
             $whereSql
             GROUP BY s.section_id, st.type_code, st.type_name
             ORDER BY s.section_name ASC
             LIMIT :lim OFFSET :off"
        );
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->bindValue(':lim', $pg['per_page'], PDO::PARAM_INT);
        $stmt->bindValue(':off', $pg['offset'], PDO::PARAM_INT);
        $stmt->execute();

        return ['rows' => $stmt->fetchAll(), 'total' => $total] + $pg;
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function getScopedCourtSection(PDO $pdo, int $courtId, int $sectionId): ?array
    {
        $stmt = $pdo->prepare(
            "SELECT s.*, st.type_code, st.type_name, st.description AS type_description,
                    c.court_code, c.court_name
             FROM sections s
             JOIN section_types st ON st.section_type_id = s.section_type_id
             JOIN courts c ON c.court_id = s.court_id
             WHERE s.section_id = :sid AND s.court_id = :cid AND s.scope_level = 'COURT'
             LIMIT 1"
        );
        $stmt->execute([':sid' => $sectionId, ':cid' => $courtId]);
        $row = $stmt->fetch();
        return $row !== false ? $row : null;
    }

    /**
     * @return array{rows: array<int, array<string, mixed>>, total: int, page: int, per_page: int, total_pages: int}
     */
    public static function listCourtTablesPaginated(
        PDO $pdo,
        int $courtId,
        ?int $sectionId = null,
        string $search = '',
        string $status = '',
        int $page = 1,
        int $perPage = 15
    ): array {
        $where = ['st.court_id = :cid'];
        $params = [':cid' => $courtId];

        if ($sectionId !== null) {
            $where[] = 'st.section_id = :sid';
            $params[':sid'] = $sectionId;
        }
        if ($search !== '') {
            $where[] = '(st.table_code ILIKE :search OR st.table_name ILIKE :search OR s.section_name ILIKE :search)';
            $params[':search'] = '%' . $search . '%';
        }
        if ($status === 'active') {
            $where[] = 'st.is_active = TRUE';
        } elseif ($status === 'inactive') {
            $where[] = 'st.is_active = FALSE';
        }

        $whereSql = 'WHERE ' . implode(' AND ', $where);
        $countStmt = $pdo->prepare(
            "SELECT COUNT(*) FROM section_tables st JOIN sections s ON s.section_id = st.section_id $whereSql"
        );
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();
        $pg = self::paginate($total, $page, $perPage);

        $stmt = $pdo->prepare(
            "SELECT st.table_id, st.section_id, st.court_id, st.table_code, st.table_name, st.is_active,
                    s.section_code, s.section_name,
                    COUNT(DISTINCT ua.user_id) FILTER (WHERE ua.is_active = TRUE) AS assigned_users
             FROM section_tables st
             JOIN sections s ON s.section_id = st.section_id
             LEFT JOIN user_assignments ua ON ua.table_id = st.table_id
             $whereSql
             GROUP BY st.table_id, s.section_code, s.section_name
             ORDER BY s.section_name ASC, st.table_code ASC
             LIMIT :lim OFFSET :off"
        );
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->bindValue(':lim', $pg['per_page'], PDO::PARAM_INT);
        $stmt->bindValue(':off', $pg['offset'], PDO::PARAM_INT);
        $stmt->execute();

        return ['rows' => $stmt->fetchAll(), 'total' => $total] + $pg;
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function getScopedCourtTable(PDO $pdo, int $courtId, int $tableId): ?array
    {
        $stmt = $pdo->prepare(
            'SELECT st.*, s.section_code, s.section_name, c.court_code, c.court_name
             FROM section_tables st
             JOIN sections s ON s.section_id = st.section_id
             JOIN courts c ON c.court_id = st.court_id
             WHERE st.table_id = :tid AND st.court_id = :cid
             LIMIT 1'
        );
        $stmt->execute([':tid' => $tableId, ':cid' => $courtId]);
        $row = $stmt->fetch();
        return $row !== false ? $row : null;
    }

    /**
     * @return array{rows: array<int, array<string, mixed>>, total: int, page: int, per_page: int, total_pages: int}
     */
    public static function listCourtStaffPaginated(
        PDO $pdo,
        int $courtId,
        string $search = '',
        string $status = '',
        int $page = 1,
        int $perPage = 15
    ): array {
        $where = ['ua.court_id = :cid'];
        $params = [':cid' => $courtId];

        if ($search !== '') {
            $where[] = '(s.employee_code ILIKE :search OR s.full_name ILIKE :search OR s.designation ILIKE :search OR u.username ILIKE :search)';
            $params[':search'] = '%' . $search . '%';
        }
        if ($status === 'active') {
            $where[] = "ua.is_active = TRUE AND s.is_active = TRUE AND u.account_status = 'ACTIVE'";
        } elseif ($status === 'inactive') {
            $where[] = "(ua.is_active = FALSE OR s.is_active = FALSE OR u.account_status <> 'ACTIVE')";
        }

        $whereSql = 'WHERE ' . implode(' AND ', $where);
        $countStmt = $pdo->prepare(
            "SELECT COUNT(DISTINCT s.staff_id)
             FROM user_assignments ua
             JOIN users u ON u.user_id = ua.user_id
             JOIN staff s ON s.staff_id = u.staff_id
             $whereSql"
        );
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();
        $pg = self::paginate($total, $page, $perPage);

        $stmt = $pdo->prepare(
            "SELECT s.staff_id, s.employee_code, s.full_name, s.designation, s.is_active AS staff_is_active,
                    u.user_id, u.username, u.account_status,
                    STRING_AGG(
                        DISTINCT (r.role_name || COALESCE(' / ' || sec.section_name, '') || COALESCE(' / ' || tbl.table_name, '')),
                        ', '
                    ) AS court_assignments
             FROM user_assignments ua
             JOIN users u ON u.user_id = ua.user_id
             JOIN staff s ON s.staff_id = u.staff_id
             JOIN roles r ON r.role_id = ua.role_id
             LEFT JOIN sections sec ON sec.section_id = ua.section_id
             LEFT JOIN section_tables tbl ON tbl.table_id = ua.table_id
             $whereSql
             GROUP BY s.staff_id, u.user_id
             ORDER BY s.full_name ASC
             LIMIT :lim OFFSET :off"
        );
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->bindValue(':lim', $pg['per_page'], PDO::PARAM_INT);
        $stmt->bindValue(':off', $pg['offset'], PDO::PARAM_INT);
        $stmt->execute();

        return ['rows' => $stmt->fetchAll(), 'total' => $total] + $pg;
    }

    /**
     * List active unassigned user accounts eligible for a new court-scoped assignment.
     * Enforces ONE USER = ONE ACTIVE ASSIGNMENT by excluding users who already hold any active role.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function listCourtEligibleUsers(PDO $pdo, int $courtId): array
    {
        $stmt = $pdo->prepare(
            "SELECT u.user_id, u.username, s.employee_code, s.full_name, s.designation
             FROM users u
             JOIN staff s ON s.staff_id = u.staff_id
             WHERE u.account_status = 'ACTIVE'
               AND s.is_active = TRUE
               AND :cid > 0
               AND NOT EXISTS (
                   SELECT 1 FROM user_assignments ua_any
                   WHERE ua_any.user_id = u.user_id AND ua_any.is_active = TRUE
               )
             ORDER BY s.full_name ASC, u.username ASC"
        );
        $stmt->execute([':cid' => $courtId]);
        return $stmt->fetchAll();
    }

    /**
     * List active users currently holding a single court-scoped assignment within $courtId
     * (eligible for Change Role / Assignment within the court).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function listCourtAssignedUsers(PDO $pdo, int $courtId): array
    {
        $stmt = $pdo->prepare(
            "SELECT ua.assignment_id, ua.user_id, ua.role_id, ua.assignment_scope,
                    ua.section_id, ua.table_id,
                    u.username, s.employee_code, s.full_name, s.designation,
                    r.role_code, r.role_name,
                    sec.section_name, tbl.table_name
             FROM user_assignments ua
             JOIN users u ON u.user_id = ua.user_id
             JOIN staff s ON s.staff_id = u.staff_id
             JOIN roles r ON r.role_id = ua.role_id
             LEFT JOIN sections sec ON sec.section_id = ua.section_id
             LEFT JOIN section_tables tbl ON tbl.table_id = ua.table_id
             WHERE ua.court_id = :cid
               AND ua.is_active = TRUE
               AND r.role_code IN ('COURT_ADMIN', 'SECTION_STAFF', 'TABLE_STAFF')
               AND (
                   SELECT COUNT(*) FROM user_assignments ua2
                   WHERE ua2.user_id = ua.user_id AND ua2.is_active = TRUE
               ) = 1
             ORDER BY s.full_name ASC, u.username ASC"
        );
        $stmt->execute([':cid' => $courtId]);
        return $stmt->fetchAll();
    }

    /**
     * List court-scoped assignments only (never exposes district or other-court assignments).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function listCourtAssignments(PDO $pdo, int $courtId): array
    {
        $stmt = $pdo->prepare(
            "SELECT ua.assignment_id, ua.user_id, ua.role_id, ua.assignment_scope,
                    ua.section_id, ua.table_id, ua.is_primary, ua.is_active, ua.created_at,
                    u.username, u.account_status, s.employee_code, s.full_name,
                    r.role_code, r.role_name,
                    sec.section_code, sec.section_name,
                    tbl.table_code, tbl.table_name
             FROM user_assignments ua
             JOIN users u ON u.user_id = ua.user_id
             JOIN staff s ON s.staff_id = u.staff_id
             JOIN roles r ON r.role_id = ua.role_id
             LEFT JOIN sections sec ON sec.section_id = ua.section_id
             LEFT JOIN section_tables tbl ON tbl.table_id = ua.table_id
             WHERE ua.court_id = :cid
             ORDER BY ua.is_active DESC, ua.created_at DESC"
        );
        $stmt->execute([':cid' => $courtId]);
        return $stmt->fetchAll();
    }

    /**
     * List only court-assignable roles (COURT_ADMIN, SECTION_STAFF, TABLE_STAFF).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function listCourtAssignableRoles(PDO $pdo): array
    {
        return $pdo->query(
            "SELECT role_id, role_code, role_name, scope_type
             FROM roles
             WHERE role_code IN ('COURT_ADMIN', 'SECTION_STAFF', 'TABLE_STAFF')
               AND is_active = TRUE
             ORDER BY hierarchy_level ASC"
        )->fetchAll();
    }

    /**
     * Grant a court-scoped assignment strictly inside $courtId.
     * Prevents privilege escalation (rejects SUPER_ADMIN / COMMON_FILING_STAFF) and cross-court IDOR.
     */
    public static function courtAdminAssignRole(PDO $pdo, int $courtId, array $input, int $actorUserId, ?string $ip): int
    {
        $roleId = Validator::validatePositiveInt($input['role_id'] ?? null, 'Role');
        $roleStmt = $pdo->prepare('SELECT role_id, role_code, scope_type FROM roles WHERE role_id = :rid AND is_active = TRUE LIMIT 1');
        $roleStmt->execute([':rid' => $roleId]);
        $role = $roleStmt->fetch();

        if ($role === false || !in_array($role['role_code'], ['COURT_ADMIN', 'SECTION_STAFF', 'TABLE_STAFF'], true)) {
            throw new RuntimeException('Selected role cannot be assigned at the court level.');
        }

        // Force court_id from the authenticated Court Admin's active scope
        $scopedInput = [
            'user_id'    => $input['user_id'] ?? null,
            'role_id'    => $roleId,
            'court_id'   => $courtId,
            'section_id' => $input['section_id'] ?? null,
            'table_id'   => $input['table_id'] ?? null,
            'is_primary' => '1',
        ];

        return UserAdminService::assignRole($pdo, $scopedInput, $actorUserId, $ip);
    }

    /**
     * Atomically replace an employee's active court-scoped assignment within $courtId.
     */
    public static function courtAdminReplaceAssignment(PDO $pdo, int $courtId, int $userId, array $input, int $actorUserId, ?string $ip): int
    {
        $currentStmt = $pdo->prepare(
            "SELECT ua.assignment_id, ua.court_id, r.role_code
             FROM user_assignments ua
             JOIN roles r ON r.role_id = ua.role_id
             WHERE ua.user_id = :uid AND ua.is_active = TRUE"
        );
        $currentStmt->execute([':uid' => $userId]);
        $currentRows = $currentStmt->fetchAll();

        if (count($currentRows) !== 1 || (int) ($currentRows[0]['court_id'] ?? 0) !== $courtId) {
            throw new RuntimeException('Selected user does not hold a single active assignment within your assigned court.');
        }
        if (!in_array($currentRows[0]['role_code'], ['COURT_ADMIN', 'SECTION_STAFF', 'TABLE_STAFF'], true)) {
            throw new RuntimeException('You cannot modify a non-court-scoped administrative assignment.');
        }

        $roleId = Validator::validatePositiveInt($input['role_id'] ?? null, 'New Role');
        $roleStmt = $pdo->prepare('SELECT role_id, role_code FROM roles WHERE role_id = :rid AND is_active = TRUE LIMIT 1');
        $roleStmt->execute([':rid' => $roleId]);
        $role = $roleStmt->fetch();

        if ($role === false || !in_array($role['role_code'], ['COURT_ADMIN', 'SECTION_STAFF', 'TABLE_STAFF'], true)) {
            throw new RuntimeException('Selected role cannot be assigned at the court level.');
        }

        $scopedInput = [
            'role_id'    => $roleId,
            'court_id'   => $courtId,
            'section_id' => $input['section_id'] ?? null,
            'table_id'   => $input['table_id'] ?? null,
        ];

        return UserAdminService::replaceUserAssignment($pdo, $userId, $scopedInput, $actorUserId, $ip);
    }

    /**
     * Revoke an assignment strictly belonging to $courtId.
     */
    public static function courtAdminRevokeAssignment(PDO $pdo, int $courtId, int $assignmentId, int $actorUserId, ?string $ip): void
    {
        $check = $pdo->prepare('SELECT court_id FROM user_assignments WHERE assignment_id = :aid LIMIT 1');
        $check->execute([':aid' => $assignmentId]);
        $targetCourtId = $check->fetchColumn();

        if ($targetCourtId === false || (int) $targetCourtId !== $courtId) {
            throw new RuntimeException('Assignment not found within your assigned court.');
        }

        UserAdminService::deactivateAssignment($pdo, $assignmentId, $actorUserId, $ip);
    }

    // =========================================================================
    // SECTION STAFF SCOPE (Restricted to $sectionId within $courtId)
    // =========================================================================

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function listSectionSubUnits(PDO $pdo, int $sectionId): array
    {
        $stmt = $pdo->prepare(
            'SELECT sub_unit_id, sub_unit_code, sub_unit_name, is_active
             FROM section_sub_units
             WHERE section_id = :sid
             ORDER BY sub_unit_name ASC'
        );
        $stmt->execute([':sid' => $sectionId]);
        return $stmt->fetchAll();
    }

    /**
     * @return array{rows: array<int, array<string, mixed>>, total: int, page: int, per_page: int, total_pages: int}
     */
    public static function listSectionTablesPaginated(
        PDO $pdo,
        int $courtId,
        int $sectionId,
        string $search = '',
        string $status = '',
        int $page = 1,
        int $perPage = 15
    ): array {
        return self::listCourtTablesPaginated($pdo, $courtId, $sectionId, $search, $status, $page, $perPage);
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function getScopedSectionTable(PDO $pdo, int $courtId, int $sectionId, int $tableId): ?array
    {
        $stmt = $pdo->prepare(
            'SELECT st.*, s.section_code, s.section_name, s.steno_division, c.court_code, c.court_name
             FROM section_tables st
             JOIN sections s ON s.section_id = st.section_id
             JOIN courts c ON c.court_id = st.court_id
             WHERE st.table_id = :tid AND st.section_id = :sid AND st.court_id = :cid
             LIMIT 1'
        );
        $stmt->execute([':tid' => $tableId, ':sid' => $sectionId, ':cid' => $courtId]);
        $row = $stmt->fetch();
        return $row !== false ? $row : null;
    }

    /**
     * @return array{rows: array<int, array<string, mixed>>, total: int, page: int, per_page: int, total_pages: int}
     */
    public static function listSectionStaffPaginated(
        PDO $pdo,
        int $sectionId,
        string $search = '',
        int $page = 1,
        int $perPage = 15
    ): array {
        $where = ['ua.section_id = :sid', 'ua.is_active = TRUE'];
        $params = [':sid' => $sectionId];

        if ($search !== '') {
            $where[] = '(s.employee_code ILIKE :search OR s.full_name ILIKE :search OR s.designation ILIKE :search OR u.username ILIKE :search)';
            $params[':search'] = '%' . $search . '%';
        }

        $whereSql = 'WHERE ' . implode(' AND ', $where);
        $countStmt = $pdo->prepare(
            "SELECT COUNT(DISTINCT ua.assignment_id)
             FROM user_assignments ua
             JOIN users u ON u.user_id = ua.user_id
             JOIN staff s ON s.staff_id = u.staff_id
             $whereSql"
        );
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();
        $pg = self::paginate($total, $page, $perPage);

        $stmt = $pdo->prepare(
            "SELECT ua.assignment_id, ua.assignment_scope, ua.is_primary,
                    s.employee_code, s.full_name, s.designation,
                    u.username, u.account_status,
                    r.role_name,
                    tbl.table_code, tbl.table_name
             FROM user_assignments ua
             JOIN users u ON u.user_id = ua.user_id
             JOIN staff s ON s.staff_id = u.staff_id
             JOIN roles r ON r.role_id = ua.role_id
             LEFT JOIN section_tables tbl ON tbl.table_id = ua.table_id
             $whereSql
             ORDER BY s.full_name ASC, tbl.table_code ASC
             LIMIT :lim OFFSET :off"
        );
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->bindValue(':lim', $pg['per_page'], PDO::PARAM_INT);
        $stmt->bindValue(':off', $pg['offset'], PDO::PARAM_INT);
        $stmt->execute();

        return ['rows' => $stmt->fetchAll(), 'total' => $total] + $pg;
    }

    // =========================================================================
    // PHYSICAL WORK TABLE STAFF SCOPE (Restricted to $tableId)
    // =========================================================================

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function listCoAssignedTableStaff(PDO $pdo, int $tableId): array
    {
        $stmt = $pdo->prepare(
            "SELECT s.employee_code, s.full_name, s.designation, u.username, r.role_name, ua.is_primary
             FROM user_assignments ua
             JOIN users u ON u.user_id = ua.user_id
             JOIN staff s ON s.staff_id = u.staff_id
             JOIN roles r ON r.role_id = ua.role_id
             WHERE ua.table_id = :tid
               AND ua.is_active = TRUE
               AND u.account_status = 'ACTIVE'
               AND s.is_active = TRUE
             ORDER BY s.full_name ASC"
        );
        $stmt->execute([':tid' => $tableId]);
        return $stmt->fetchAll();
    }

    // =========================================================================
    // COMMON FILING STAFF SCOPE (District Common Filing Section + Active Court Destinations)
    // =========================================================================

    /**
     * @return array<string, int>
     */
    public static function getCommonFilingMetrics(PDO $pdo, int $cfSectionId): array
    {
        $stmt = $pdo->prepare(
            "SELECT
                (SELECT COUNT(*) FROM courts WHERE is_active = TRUE) AS active_courts,
                (SELECT COUNT(*) FROM section_tables WHERE section_id = :sid1 AND court_id IS NULL) AS cf_tables_total,
                (SELECT COUNT(*) FROM section_tables WHERE section_id = :sid2 AND court_id IS NULL AND is_active = TRUE) AS cf_tables_active,
                (SELECT COUNT(DISTINCT ua.user_id)
                 FROM user_assignments ua
                 JOIN users u ON u.user_id = ua.user_id
                 JOIN staff s ON s.staff_id = u.staff_id
                 WHERE ua.section_id = :sid3 AND ua.is_active = TRUE AND u.account_status = 'ACTIVE' AND s.is_active = TRUE) AS cf_active_staff"
        );
        $stmt->execute([':sid1' => $cfSectionId, ':sid2' => $cfSectionId, ':sid3' => $cfSectionId]);
        $row = $stmt->fetch() ?: [];
        $out = [];
        foreach ($row as $k => $v) {
            $out[$k] = (int) $v;
        }
        return $out;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function listCommonFilingWorkTables(PDO $pdo, int $cfSectionId): array
    {
        $stmt = $pdo->prepare(
            'SELECT table_id, table_code, table_name, is_active
             FROM section_tables
             WHERE section_id = :sid AND court_id IS NULL AND is_active = TRUE
             ORDER BY table_code ASC'
        );
        $stmt->execute([':sid' => $cfSectionId]);
        return $stmt->fetchAll();
    }

    /**
     * Destination directory of active courts ONLY (no staff, case records, or internal admin info).
     *
     * @return array{rows: array<int, array<string, mixed>>, total: int, page: int, per_page: int, total_pages: int}
     */
    public static function listActiveCourtDestinations(
        PDO $pdo,
        string $search = '',
        string $category = '',
        int $page = 1,
        int $perPage = 20
    ): array {
        $where = ['is_active = TRUE'];
        $params = [];

        if ($search !== '') {
            $where[] = '(court_code ILIKE :search OR court_name ILIKE :search OR court_category ILIKE :search)';
            $params[':search'] = '%' . $search . '%';
        }
        if ($category !== '') {
            $where[] = 'court_category = :cat';
            $params[':cat'] = $category;
        }

        $whereSql = 'WHERE ' . implode(' AND ', $where);
        $countStmt = $pdo->prepare("SELECT COUNT(*) FROM courts $whereSql");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();
        $pg = self::paginate($total, $page, $perPage);

        $stmt = $pdo->prepare(
            "SELECT court_id, court_code, court_name, court_category, display_order
             FROM courts
             $whereSql
             ORDER BY display_order ASC, court_name ASC
             LIMIT :lim OFFSET :off"
        );
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v, PDO::PARAM_STR);
        }
        $stmt->bindValue(':lim', $pg['per_page'], PDO::PARAM_INT);
        $stmt->bindValue(':off', $pg['offset'], PDO::PARAM_INT);
        $stmt->execute();

        return ['rows' => $stmt->fetchAll(), 'total' => $total] + $pg;
    }

    /**
     * @return array<int, string>
     */
    public static function listActiveCourtCategories(PDO $pdo): array
    {
        return array_map(
            'strval',
            $pdo->query('SELECT DISTINCT court_category FROM courts WHERE is_active = TRUE ORDER BY court_category ASC')->fetchAll(PDO::FETCH_COLUMN)
        );
    }

    // =========================================================================
    // ROLE-SCOPED READ-ONLY ACTIVITY LOGS
    // =========================================================================

    /**
     * Retrieve read-only audit activity strictly bounded to the caller's organisational scope.
     * Never exposes district-wide Super Admin provisioning, unrelated courts, passwords, or hashes.
     *
     * @param array<string, mixed> $activeAssignment
     * @return array{rows: array<int, array<string, mixed>>, total: int, page: int, per_page: int, total_pages: int}
     */
    public static function getScopedActivityLogs(
        PDO $pdo,
        array $activeAssignment,
        string $search = '',
        string $actionType = '',
        int $page = 1,
        int $perPage = 20
    ): array {
        $scope = (string) ($activeAssignment['assignment_scope'] ?? '');
        $where = ["al.action_type <> 'SUPER_ADMIN_PROVISIONED'"];
        $params = [];

        if ($scope === 'COURT') {
            $courtId = (int) $activeAssignment['court_id'];
            $courtCode = (string) ($activeAssignment['court_code'] ?? '');
            $where[] = "(
                COALESCE(al.after_state->>'scope', '') = :exact_court_scope
                OR COALESCE(al.after_state->>'scope', '') LIKE :prefix_court_scope
                OR (al.target_table = 'courts' AND al.target_record_id = :cid_str)
                OR (al.target_table = 'sections' AND al.target_record_id IN (
                    SELECT section_id::TEXT FROM sections WHERE court_id = :cid_sec
                ))
                OR (al.target_table = 'section_tables' AND al.target_record_id IN (
                    SELECT table_id::TEXT FROM section_tables WHERE court_id = :cid_tbl
                ))
                OR EXISTS (
                    SELECT 1 FROM sections s_ref
                    WHERE s_ref.court_id = :cid_sref
                      AND COALESCE(al.after_state->>'scope', '') ~ ('(^|/)SECTION:' || s_ref.section_code || '(/|$)')
                )
            )";
            $params[':exact_court_scope'] = 'COURT:' . $courtCode;
            $params[':prefix_court_scope'] = 'COURT:' . $courtCode . '/%';
            $params[':cid_str'] = (string) $courtId;
            $params[':cid_sec'] = $courtId;
            $params[':cid_tbl'] = $courtId;
            $params[':cid_sref'] = $courtId;
        } elseif ($scope === 'SECTION') {
            $sectionId = (int) $activeAssignment['section_id'];
            $sectionCode = (string) ($activeAssignment['section_code'] ?? '');
            $where[] = "(
                COALESCE(al.after_state->>'scope', '') ~ :sec_regex
                OR (al.target_table = 'sections' AND al.target_record_id = :sid_str)
                OR (al.target_table = 'section_tables' AND al.target_record_id IN (
                    SELECT table_id::TEXT FROM section_tables WHERE section_id = :sid_tbl
                ))
            )";
            $params[':sec_regex'] = '(^|/)SECTION:' . preg_quote($sectionCode, '/') . '(/|$)';
            $params[':sid_str'] = (string) $sectionId;
            $params[':sid_tbl'] = $sectionId;
        } elseif ($scope === 'TABLE') {
            $tableId = (int) $activeAssignment['table_id'];
            $tableCode = (string) ($activeAssignment['table_code'] ?? '');
            $where[] = "(
                COALESCE(al.after_state->>'scope', '') ~ :tbl_regex
                OR (al.target_table = 'section_tables' AND al.target_record_id = :tid_str)
            )";
            $params[':tbl_regex'] = '(^|/)TABLE:' . preg_quote($tableCode, '/') . '(/|$)';
            $params[':tid_str'] = (string) $tableId;
        } elseif ($scope === 'COMMON_FILING') {
            $cfSectionId = (int) $activeAssignment['section_id'];
            $cfSectionCode = (string) ($activeAssignment['section_code'] ?? '');
            $where[] = "(
                COALESCE(al.after_state->>'scope', '') ~ '(^|/)COMMON_FILING(/|$)'
                OR COALESCE(al.after_state->>'scope', '') ~ :cf_sec_regex
                OR (al.target_table = 'sections' AND al.target_record_id = :cf_sid_str)
                OR (al.target_table = 'section_tables' AND al.target_record_id IN (
                    SELECT table_id::TEXT FROM section_tables WHERE section_id = :cf_sid_tbl
                ))
            )";
            $params[':cf_sec_regex'] = '(^|/)SECTION:' . preg_quote($cfSectionCode, '/') . '(/|$)';
            $params[':cf_sid_str'] = (string) $cfSectionId;
            $params[':cf_sid_tbl'] = $cfSectionId;
        } else {
            return ['rows' => [], 'total' => 0, 'page' => 1, 'per_page' => $perPage, 'total_pages' => 1];
        }

        if ($search !== '') {
            $where[] = "(COALESCE(u.username, '') ILIKE :search
                         OR COALESCE(s.full_name, '') ILIKE :search
                         OR al.action_type ILIKE :search
                         OR al.target_table ILIKE :search)";
            $params[':search'] = '%' . $search . '%';
        }
        if ($actionType !== '') {
            $where[] = 'al.action_type = :act';
            $params[':act'] = $actionType;
        }

        $whereSql = 'WHERE ' . implode(' AND ', $where);

        $countStmt = $pdo->prepare(
            "SELECT COUNT(*)
             FROM audit_logs al
             LEFT JOIN users u ON u.user_id = al.actor_user_id
             LEFT JOIN staff s ON s.staff_id = u.staff_id
             $whereSql"
        );
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();
        $pg = self::paginate($total, $page, $perPage);

        $stmt = $pdo->prepare(
            "SELECT al.audit_log_id, al.module_code, al.action_type, al.target_table,
                    al.target_record_id, al.after_state, al.occurred_at,
                    u.username AS actor_username, s.full_name AS actor_name
             FROM audit_logs al
             LEFT JOIN users u ON u.user_id = al.actor_user_id
             LEFT JOIN staff s ON s.staff_id = u.staff_id
             $whereSql
             ORDER BY al.occurred_at DESC, al.audit_log_id DESC
             LIMIT :lim OFFSET :off"
        );
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->bindValue(':lim', $pg['per_page'], PDO::PARAM_INT);
        $stmt->bindValue(':off', $pg['offset'], PDO::PARAM_INT);
        $stmt->execute();

        return ['rows' => $stmt->fetchAll(), 'total' => $total] + $pg;
    }
}

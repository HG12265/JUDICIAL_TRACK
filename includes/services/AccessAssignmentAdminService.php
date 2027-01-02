<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Super Admin Access Assignment Management Service (UI Phase 11)
 * Read-only query & formatting layer preserving strict single-role model.
 * Reuses UserAdminService for all mutations and RolesAdminService for permissions.
 */

if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(403);
    exit('Access denied.');
}

final class AccessAssignmentAdminService
{
    public const ALLOWED_PAGE_SIZES = [10, 25, 50];

    public static function formatIst(?string $ts): string
    {
        if ($ts === null || trim($ts) === '') {
            return '—';
        }
        try {
            return (new DateTimeImmutable($ts))->setTimezone(new DateTimeZone('Asia/Kolkata'))->format('d M Y, h:i A') . ' IST';
        } catch (Throwable) {
            return substr($ts, 0, 19);
        }
    }

    /**
     * Format human-readable assigned location.
     *
     * @param array<string, mixed> $r
     */
    public static function formatLocation(array $r): string
    {
        $scope = (string) ($r['assignment_scope'] ?? '');
        if ($scope === 'DISTRICT') {
            return 'District-wide';
        }
        if ($scope === 'COMMON_FILING') {
            $tbl = trim((string) ($r['table_name'] ?? ''));
            return $tbl !== '' ? ('Common Filing Section → ' . $tbl) : 'Common Filing Section → Section-Wide';
        }
        $parts = [];
        if (!empty($r['court_name'])) { $parts[] = (string) $r['court_name']; }
        if (!empty($r['section_name'])) { $parts[] = (string) $r['section_name']; }
        if (!empty($r['table_name'])) { $parts[] = (string) $r['table_name']; }
        return count($parts) > 0 ? implode(' → ', $parts) : 'District-wide';
    }

    public static function formatScopeLabel(string $scope): string
    {
        return match (strtoupper(trim($scope))) {
            'DISTRICT'      => 'District-wide',
            'COMMON_FILING' => 'Common Filing',
            'COURT'         => 'Court',
            'SECTION'       => 'Section',
            'TABLE'         => 'Physical Work Table',
            default         => ucwords(strtolower(str_replace('_', ' ', $scope))),
        };
    }

    /**
     * 5 summary card counts backed by PostgreSQL.
     *
     * @return array{
     *   active_assignments: int,
     *   awaiting_assignment: int,
     *   district_level: int,
     *   court_level: int,
     *   section_table_level: int
     * }
     */
    public static function getStats(PDO $pdo, int $awaitingCount): array
    {
        $row = $pdo->query(
            "SELECT
                COUNT(DISTINCT ua.user_id)::INT AS active_assignments,
                COUNT(DISTINCT ua.user_id) FILTER (WHERE r.role_code IN ('SUPER_ADMIN', 'COMMON_FILING_STAFF'))::INT AS district_level,
                COUNT(DISTINCT ua.user_id) FILTER (WHERE r.role_code = 'COURT_ADMIN')::INT AS court_level,
                COUNT(DISTINCT ua.user_id) FILTER (WHERE r.role_code IN ('SECTION_STAFF', 'TABLE_STAFF'))::INT AS section_table_level
             FROM user_assignments ua
             JOIN roles r ON r.role_id = ua.role_id
             WHERE ua.is_active = TRUE
               AND (ua.effective_until IS NULL OR ua.effective_until > NOW())"
        )->fetch() ?: [];

        return [
            'active_assignments'  => (int) ($row['active_assignments'] ?? 0),
            'awaiting_assignment' => max(0, $awaitingCount),
            'district_level'      => (int) ($row['district_level'] ?? 0),
            'court_level'         => (int) ($row['court_level'] ?? 0),
            'section_table_level' => (int) ($row['section_table_level'] ?? 0),
        ];
    }

    /**
     * Tab 1: Active Assignments directory (paginated, server-filtered).
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, page_size: int, total_pages: int}
     */
    public static function listActiveAssignments(PDO $pdo, array $filters = [], int $page = 1, int $pageSize = 10): array
    {
        $where = [
            'ua.is_active = TRUE',
            '(ua.effective_until IS NULL OR ua.effective_until > NOW())',
        ];
        $params = [];

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $where[] = '(LOWER(sf.full_name) LIKE LOWER(:q) OR LOWER(sf.employee_code) LIKE LOWER(:q) OR LOWER(u.username) LIKE LOWER(:q))';
            $params[':q'] = '%' . $search . '%';
        }
        $roleCode = trim((string) ($filters['role_code'] ?? ''));
        if ($roleCode !== '') {
            $where[] = 'r.role_code = :rc';
            $params[':rc'] = $roleCode;
        }
        $scope = strtoupper(trim((string) ($filters['scope'] ?? '')));
        if ($scope === 'DISTRICT_GROUP') {
            $where[] = "r.role_code IN ('SUPER_ADMIN', 'COMMON_FILING_STAFF')";
        } elseif ($scope === 'COURT_GROUP') {
            $where[] = "r.role_code = 'COURT_ADMIN'";
        } elseif ($scope === 'SEC_TBL_GROUP') {
            $where[] = "r.role_code IN ('SECTION_STAFF', 'TABLE_STAFF')";
        } elseif (in_array($scope, ['DISTRICT', 'COURT', 'SECTION', 'TABLE', 'COMMON_FILING'], true)) {
            $where[] = 'ua.assignment_scope = :sc';
            $params[':sc'] = $scope;
        }

        $courtId = (int) ($filters['court_id'] ?? 0);
        if ($courtId > 0) {
            $where[] = 'ua.court_id = :cid';
            $params[':cid'] = $courtId;
        }
        $sectionId = (int) ($filters['section_id'] ?? 0);
        if ($sectionId > 0) {
            $where[] = 'ua.section_id = :sid';
            $params[':sid'] = $sectionId;
        }
        $tableId = (int) ($filters['table_id'] ?? 0);
        if ($tableId > 0) {
            $where[] = 'ua.table_id = :tid';
            $params[':tid'] = $tableId;
        }

        $whereSql = 'WHERE ' . implode(' AND ', $where);
        $cntStmt = $pdo->prepare(
            "SELECT COUNT(DISTINCT ua.assignment_id)::INT
             FROM user_assignments ua
             JOIN users u ON u.user_id = ua.user_id
             JOIN staff sf ON sf.staff_id = u.staff_id
             JOIN roles r ON r.role_id = ua.role_id
             {$whereSql}"
        );
        $cntStmt->execute($params);
        $total = (int) $cntStmt->fetchColumn();

        if (!in_array($pageSize, self::ALLOWED_PAGE_SIZES, true)) { $pageSize = 10; }
        $totalPages = max(1, (int) ceil($total / $pageSize));
        $page = max(1, min($page, $totalPages));
        $offset = ($page - 1) * $pageSize;

        $sql = "SELECT ua.assignment_id, ua.user_id, ua.role_id, ua.assignment_scope,
                       ua.court_id, ua.section_id, ua.table_id, ua.effective_from,
                       sf.full_name, sf.employee_code, sf.designation,
                       u.username, u.account_status,
                       r.role_code, r.role_name,
                       c.court_name, sec.section_name, tbl.table_name
                FROM user_assignments ua
                JOIN users u ON u.user_id = ua.user_id
                JOIN staff sf ON sf.staff_id = u.staff_id
                JOIN roles r ON r.role_id = ua.role_id
                LEFT JOIN courts c ON c.court_id = ua.court_id
                LEFT JOIN sections sec ON sec.section_id = ua.section_id
                LEFT JOIN section_tables tbl ON tbl.table_id = ua.table_id
                {$whereSql}
                ORDER BY LOWER(sf.full_name) ASC, ua.effective_from DESC
                LIMIT :lim OFFSET :off";
        $stmt = $pdo->prepare($sql);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        $stmt->bindValue(':lim', $pageSize, PDO::PARAM_INT);
        $stmt->bindValue(':off', $offset, PDO::PARAM_INT);
        $stmt->execute();

        $items = [];
        foreach ($stmt->fetchAll() as $r) {
            $items[] = [
                'assignment_id'    => (int) $r['assignment_id'],
                'user_id'          => (int) $r['user_id'],
                'role_id'          => (int) $r['role_id'],
                'role_code'        => (string) $r['role_code'],
                'role_name'        => (string) $r['role_name'],
                'assignment_scope' => (string) $r['assignment_scope'],
                'scope_label'      => self::formatScopeLabel((string) $r['assignment_scope']),
                'court_id'         => $r['court_id'] !== null ? (int) $r['court_id'] : null,
                'section_id'       => $r['section_id'] !== null ? (int) $r['section_id'] : null,
                'table_id'         => $r['table_id'] !== null ? (int) $r['table_id'] : null,
                'location'         => self::formatLocation($r),
                'effective_from'   => self::formatIst(isset($r['effective_from']) ? (string) $r['effective_from'] : null),
                'full_name'        => (string) $r['full_name'],
                'employee_code'    => (string) $r['employee_code'],
                'username'         => (string) $r['username'],
                'account_status'   => (string) $r['account_status'],
            ];
        }

        return [
            'items'       => $items,
            'total'       => $total,
            'page'        => $page,
            'page_size'   => $pageSize,
            'total_pages' => $totalPages,
        ];
    }

    /**
     * Tab 3: District-wide or individual user Assignment History (read-only).
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, page_size: int, total_pages: int}
     */
    public static function listHistory(PDO $pdo, array $filters = [], int $page = 1, int $pageSize = 10): array
    {
        $where = [];
        $params = [];

        $userId = (int) ($filters['user_id'] ?? 0);
        if ($userId > 0) {
            $where[] = 'ua.user_id = :uid';
            $params[':uid'] = $userId;
        }
        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $where[] = '(LOWER(sf.full_name) LIKE LOWER(:q) OR LOWER(sf.employee_code) LIKE LOWER(:q) OR LOWER(u.username) LIKE LOWER(:q))';
            $params[':q'] = '%' . $search . '%';
        }
        $roleCode = trim((string) ($filters['role_code'] ?? ''));
        if ($roleCode !== '') {
            $where[] = 'r.role_code = :rc';
            $params[':rc'] = $roleCode;
        }
        $courtId = (int) ($filters['court_id'] ?? 0);
        if ($courtId > 0) {
            $where[] = 'ua.court_id = :cid';
            $params[':cid'] = $courtId;
        }
        $status = strtolower(trim((string) ($filters['status'] ?? '')));
        if ($status === 'active') {
            $where[] = 'ua.is_active = TRUE AND (ua.effective_until IS NULL OR ua.effective_until > NOW())';
        } elseif ($status === 'historical') {
            $where[] = '(ua.is_active = FALSE OR (ua.effective_until IS NOT NULL AND ua.effective_until <= NOW()))';
        }
        $dFrom = trim((string) ($filters['date_from'] ?? ''));
        if ($dFrom !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dFrom)) {
            $where[] = 'ua.effective_from >= :df::DATE';
            $params[':df'] = $dFrom;
        }
        $dTo = trim((string) ($filters['date_to'] ?? ''));
        if ($dTo !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dTo)) {
            $where[] = "ua.effective_from < (:dt::DATE + INTERVAL '1 day')";
            $params[':dt'] = $dTo;
        }

        $whereSql = count($where) > 0 ? 'WHERE ' . implode(' AND ', $where) : '';
        $cntStmt = $pdo->prepare(
            "SELECT COUNT(*)::INT
             FROM user_assignments ua
             JOIN users u ON u.user_id = ua.user_id
             JOIN staff sf ON sf.staff_id = u.staff_id
             JOIN roles r ON r.role_id = ua.role_id
             {$whereSql}"
        );
        $cntStmt->execute($params);
        $total = (int) $cntStmt->fetchColumn();

        if (!in_array($pageSize, self::ALLOWED_PAGE_SIZES, true)) { $pageSize = 10; }
        $totalPages = max(1, (int) ceil($total / $pageSize));
        $page = max(1, min($page, $totalPages));
        $offset = ($page - 1) * $pageSize;

        $sql = "SELECT ua.assignment_id, ua.user_id, ua.assignment_scope, ua.is_active,
                       ua.effective_from, ua.effective_until,
                       sf.full_name, sf.employee_code, u.username,
                       r.role_name,
                       c.court_name, sec.section_name, tbl.table_name,
                       ab_sf.full_name AS assigned_by_name
                FROM user_assignments ua
                JOIN users u ON u.user_id = ua.user_id
                JOIN staff sf ON sf.staff_id = u.staff_id
                JOIN roles r ON r.role_id = ua.role_id
                LEFT JOIN courts c ON c.court_id = ua.court_id
                LEFT JOIN sections sec ON sec.section_id = ua.section_id
                LEFT JOIN section_tables tbl ON tbl.table_id = ua.table_id
                LEFT JOIN users ab_u ON ab_u.user_id = ua.assigned_by
                LEFT JOIN staff ab_sf ON ab_sf.staff_id = ab_u.staff_id
                {$whereSql}
                ORDER BY ua.effective_from DESC, ua.assignment_id DESC
                LIMIT :lim OFFSET :off";
        $stmt = $pdo->prepare($sql);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        $stmt->bindValue(':lim', $pageSize, PDO::PARAM_INT);
        $stmt->bindValue(':off', $offset, PDO::PARAM_INT);
        $stmt->execute();

        $items = [];
        foreach ($stmt->fetchAll() as $r) {
            $isActiveNow = (bool) $r['is_active'] && ($r['effective_until'] === null || strtotime((string) $r['effective_until']) > time());
            $items[] = [
                'full_name'      => (string) $r['full_name'],
                'employee_code'  => (string) $r['employee_code'],
                'username'       => (string) $r['username'],
                'role_name'      => (string) $r['role_name'],
                'location'       => self::formatLocation($r),
                'effective_from' => self::formatIst(isset($r['effective_from']) ? (string) $r['effective_from'] : null),
                'effective_until'=> $r['effective_until'] !== null ? self::formatIst((string) $r['effective_until']) : ($isActiveNow ? 'Current' : '—'),
                'status_label'   => $isActiveNow ? 'Active' : 'Historical',
                'is_active'      => $isActiveNow,
                'assigned_by'    => $r['assigned_by_name'] !== null ? (string) $r['assigned_by_name'] : '—',
            ];
        }

        return [
            'items'       => $items,
            'total'       => $total,
            'page'        => $page,
            'page_size'   => $pageSize,
            'total_pages' => $totalPages,
        ];
    }

    /**
     * On-demand 4-tab Assignment Details Drawer payload (zero secrets).
     *
     * @return array<string, mixed>|null
     */
    public static function getAssignmentDetails(PDO $pdo, int $userId): ?array
    {
        $stmt = $pdo->prepare(
            "SELECT u.user_id, u.username, u.account_status,
                    sf.full_name, sf.employee_code, sf.designation, sf.is_active AS staff_is_active
             FROM users u
             JOIN staff sf ON sf.staff_id = u.staff_id
             WHERE u.user_id = :uid
             LIMIT 1"
        );
        $stmt->execute([':uid' => $userId]);
        $u = $stmt->fetch();
        if ($u === false) {
            return null;
        }

        $histRes = self::listHistory($pdo, ['user_id' => $userId], 1, 50);
        $currentStmt = $pdo->prepare(
            "SELECT ua.assignment_id, ua.role_id, ua.assignment_scope, ua.court_id, ua.section_id, ua.table_id,
                    ua.effective_from, r.role_code, r.role_name,
                    c.court_name, sec.section_name, tbl.table_name,
                    ab_sf.full_name AS assigned_by_name
             FROM user_assignments ua
             JOIN roles r ON r.role_id = ua.role_id
             LEFT JOIN courts c ON c.court_id = ua.court_id
             LEFT JOIN sections sec ON sec.section_id = ua.section_id
             LEFT JOIN section_tables tbl ON tbl.table_id = ua.table_id
             LEFT JOIN users ab_u ON ab_u.user_id = ua.assigned_by
             LEFT JOIN staff ab_sf ON ab_sf.staff_id = ab_u.staff_id
             WHERE ua.user_id = :uid AND ua.is_active = TRUE
               AND (ua.effective_until IS NULL OR ua.effective_until > NOW())
             ORDER BY ua.effective_from DESC
             LIMIT 1"
        );
        $currentStmt->execute([':uid' => $userId]);
        $cur = $currentStmt->fetch();

        $currentData = null;
        $permModules = [];
        if ($cur !== false) {
            $currentData = [
                'assignment_id'    => (int) $cur['assignment_id'],
                'role_id'          => (int) $cur['role_id'],
                'role_code'        => (string) $cur['role_code'],
                'role_name'        => (string) $cur['role_name'],
                'assignment_scope' => (string) $cur['assignment_scope'],
                'scope_label'      => self::formatScopeLabel((string) $cur['assignment_scope']),
                'court_id'         => $cur['court_id'] !== null ? (int) $cur['court_id'] : null,
                'section_id'       => $cur['section_id'] !== null ? (int) $cur['section_id'] : null,
                'table_id'         => $cur['table_id'] !== null ? (int) $cur['table_id'] : null,
                'court_name'       => $cur['assignment_scope'] === 'DISTRICT' ? 'District-wide' : ($cur['assignment_scope'] === 'COMMON_FILING' ? 'Common Filing Section' : (string) ($cur['court_name'] ?? '—')),
                'section_name'     => (string) ($cur['section_name'] ?? '—'),
                'table_name'       => (string) ($cur['table_name'] ?? ($cur['assignment_scope'] === 'COMMON_FILING' ? 'Section-Wide' : '—')),
                'location'         => self::formatLocation($cur),
                'effective_from'   => self::formatIst(isset($cur['effective_from']) ? (string) $cur['effective_from'] : null),
                'assigned_by'      => $cur['assigned_by_name'] !== null ? (string) $cur['assigned_by_name'] : '—',
            ];
            $roleDet = RolesAdminService::getRoleDetails($pdo, (int) $cur['role_id']);
            if ($roleDet !== null) {
                $permModules = $roleDet['modules'];
            }
        }

        return [
            'user' => [
                'user_id'         => (int) $u['user_id'],
                'full_name'       => (string) $u['full_name'],
                'employee_code'   => (string) $u['employee_code'],
                'designation'     => (string) $u['designation'],
                'username'        => (string) $u['username'],
                'account_status'  => (string) $u['account_status'],
                'staff_is_active' => (bool) $u['staff_is_active'],
            ],
            'current_assignment' => $currentData,
            'permission_modules' => $permModules,
            'history'            => $histRes['items'],
        ];
    }
}

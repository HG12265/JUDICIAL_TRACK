<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Super Admin Staff Management Service (UI Phase 08)
 * Provides statistics, employee code suggestions, designation suggestions,
 * filtered paginated directory (zero duplicate joins), and on-demand
 * 4-tab Staff Profile details. Never exposes authentication secrets.
 */

if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(403);
    exit('Access denied.');
}

final class StaffAdminService
{
    public const ALLOWED_PAGE_SIZES = [10, 25, 50, 100];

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
     * Authoritative 5 statistics cards for Staff Management.
     * Ensures: total_staff = active_staff + inactive_staff.
     *
     * @return array{
     *   total_staff: int,
     *   active_staff: int,
     *   inactive_staff: int,
     *   without_account: int,
     *   awaiting_assignment: int
     * }
     */
    public static function getStats(PDO $pdo): array
    {
        $row = $pdo->query(
            "SELECT
                COUNT(*)::INT AS total_staff,
                COUNT(*) FILTER (WHERE sf.is_active = TRUE)::INT AS active_staff,
                COUNT(*) FILTER (WHERE sf.is_active = FALSE)::INT AS inactive_staff,
                COUNT(*) FILTER (
                    WHERE sf.is_active = TRUE
                      AND NOT EXISTS (SELECT 1 FROM users u WHERE u.staff_id = sf.staff_id)
                )::INT AS without_account,
                COUNT(*) FILTER (
                    WHERE sf.is_active = TRUE
                      AND EXISTS (
                          SELECT 1 FROM users u
                          WHERE u.staff_id = sf.staff_id
                            AND u.account_status IN ('ACTIVE', 'PENDING_ACTIVATION')
                            AND NOT EXISTS (
                                SELECT 1 FROM user_assignments ua
                                WHERE ua.user_id = u.user_id
                                  AND ua.is_active = TRUE
                                  AND (ua.effective_until IS NULL OR ua.effective_until > NOW())
                            )
                      )
                )::INT AS awaiting_assignment
             FROM staff sf"
        )->fetch() ?: [];

        return [
            'total_staff'         => (int) ($row['total_staff'] ?? 0),
            'active_staff'        => (int) ($row['active_staff'] ?? 0),
            'inactive_staff'      => (int) ($row['inactive_staff'] ?? 0),
            'without_account'     => (int) ($row['without_account'] ?? 0),
            'awaiting_assignment' => (int) ($row['awaiting_assignment'] ?? 0),
        ];
    }

    /**
     * Suggest next available employee code following EMP-SLM-001 convention.
     * Considers active and inactive staff records and fills numbering gaps.
     *
     * @return array{employee_code: string, sequence: int}
     */
    public static function suggestEmployeeCode(PDO $pdo): array
    {
        $rows = $pdo->query('SELECT employee_code FROM staff')->fetchAll(PDO::FETCH_COLUMN);
        $existing = [];
        foreach ($rows as $c) {
            $existing[strtoupper(trim((string) $c))] = true;
        }

        $seq = 1;
        while (true) {
            $candidate = 'EMP-SLM-' . str_pad((string) $seq, 3, '0', STR_PAD_LEFT);
            if (!isset($existing[$candidate])) {
                return ['employee_code' => $candidate, 'sequence' => $seq];
            }
            $seq++;
        }
    }

    /**
     * Distinct existing designations for combobox suggestions (custom values still allowed).
     *
     * @return array<int, string>
     */
    public static function listDesignations(PDO $pdo): array
    {
        $rows = $pdo->query(
            "SELECT btrim(designation) AS d
             FROM staff
             WHERE btrim(designation) <> ''
             GROUP BY btrim(designation)
             ORDER BY LOWER(btrim(designation)) ASC"
        )->fetchAll(PDO::FETCH_COLUMN);

        $out = [];
        foreach ($rows as $d) {
            $out[] = (string) $d;
        }
        return $out;
    }

    /**
     * Format current assignment location cleanly without repeating info.
     *
     * @param array<string, mixed> $row
     */
    public static function formatAssignmentLocation(array $row): string
    {
        $scope = (string) ($row['assignment_scope'] ?? '');
        if ($scope === 'DISTRICT') {
            return 'District-wide';
        }
        if ($scope === 'COMMON_FILING') {
            $tbl = trim((string) ($row['assign_table_name'] ?? ''));
            return $tbl !== '' ? ('Common Filing → ' . $tbl) : 'Common Filing → Section-Wide';
        }
        $parts = [];
        if (!empty($row['assign_court_name'])) {
            $parts[] = (string) $row['assign_court_name'];
        }
        if (!empty($row['assign_section_name'])) {
            $parts[] = (string) $row['assign_section_name'];
        }
        if (!empty($row['assign_table_name'])) {
            $parts[] = (string) $row['assign_table_name'];
        }
        return count($parts) > 0 ? implode(' → ', $parts) : 'District-wide';
    }

    /**
     * Filtered, sorted, paginated Staff Directory (LEFT JOIN LATERAL prevents duplicates).
     *
     * @return array{
     *   items: array<int, array<string, mixed>>,
     *   total: int,
     *   page: int,
     *   page_size: int,
     *   total_pages: int,
     *   sort: string
     * }
     */
    public static function listStaffDirectory(
        PDO $pdo,
        array $filters = [],
        int $page = 1,
        int $pageSize = 10
    ): array {
        $allowedSort = [
            'name_asc'  => 'LOWER(sf.full_name) ASC, LOWER(sf.employee_code) ASC',
            'name_desc' => 'LOWER(sf.full_name) DESC, LOWER(sf.employee_code) DESC',
            'code_asc'  => 'LOWER(sf.employee_code) ASC',
            'recent'    => 'sf.created_at DESC, sf.staff_id DESC',
        ];
        $sort = (string) ($filters['sort'] ?? 'name_asc');
        if (!array_key_exists($sort, $allowedSort)) {
            $sort = 'name_asc';
        }
        $orderSql = $allowedSort[$sort];

        if (!in_array($pageSize, self::ALLOWED_PAGE_SIZES, true)) {
            $pageSize = 10;
        }
        $page = max(1, $page);

        $where = [];
        $params = [];

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $where[] = "(LOWER(sf.full_name) LIKE LOWER(:q)
                         OR LOWER(sf.employee_code) LIKE LOWER(:q)
                         OR LOWER(sf.designation) LIKE LOWER(:q)
                         OR LOWER(COALESCE(u.username, '')) LIKE LOWER(:q))";
            $params[':q'] = '%' . $search . '%';
        }

        $staffStatus = strtolower(trim((string) ($filters['staff_status'] ?? '')));
        if ($staffStatus === 'active') {
            $where[] = 'sf.is_active = TRUE';
        } elseif ($staffStatus === 'inactive') {
            $where[] = 'sf.is_active = FALSE';
        }

        $accountStatus = trim((string) ($filters['account_status'] ?? ''));
        if ($accountStatus === 'created') {
            $where[] = 'u.user_id IS NOT NULL';
        } elseif ($accountStatus === 'not_created') {
            $where[] = 'u.user_id IS NULL';
        } elseif (in_array($accountStatus, ['ACTIVE', 'PENDING_ACTIVATION', 'LOCKED', 'SUSPENDED', 'DEACTIVATED'], true)) {
            $where[] = 'u.account_status = :astat';
            $params[':astat'] = $accountStatus;
        }

        $assignmentStatus = strtolower(trim((string) ($filters['assignment_status'] ?? '')));
        if ($assignmentStatus === 'assigned') {
            $where[] = 'cur.assignment_id IS NOT NULL';
        } elseif ($assignmentStatus === 'unassigned') {
            $where[] = 'cur.assignment_id IS NULL';
        }

        $courtFilter = trim((string) ($filters['court_id'] ?? ''));
        if ($courtFilter === 'DISTRICT') {
            $where[] = "cur.assignment_scope = 'DISTRICT'";
        } elseif ($courtFilter === 'COMMON_FILING') {
            $where[] = "cur.assignment_scope = 'COMMON_FILING'";
        } elseif ($courtFilter === 'UNASSIGNED') {
            $where[] = 'cur.assignment_id IS NULL';
        } elseif ($courtFilter !== '' && ctype_digit($courtFilter) && (int) $courtFilter > 0) {
            $where[] = 'cur.court_id = :cid';
            $params[':cid'] = (int) $courtFilter;
        }

        $sectionId = (int) ($filters['section_id'] ?? 0);
        if ($sectionId > 0) {
            $where[] = 'cur.section_id = :sid';
            $params[':sid'] = $sectionId;
        }

        $lateralJoin = "LEFT JOIN LATERAL (
            SELECT ua.assignment_id, ua.assignment_scope, ua.court_id, ua.section_id, ua.table_id,
                   r.role_name, r.role_code,
                   c.court_name AS assign_court_name,
                   sec.section_name AS assign_section_name,
                   tbl.table_name AS assign_table_name
            FROM user_assignments ua
            JOIN roles r ON r.role_id = ua.role_id
            LEFT JOIN courts c ON c.court_id = ua.court_id
            LEFT JOIN sections sec ON sec.section_id = ua.section_id
            LEFT JOIN section_tables tbl ON tbl.table_id = ua.table_id
            WHERE ua.user_id = u.user_id
              AND ua.is_active = TRUE
              AND (ua.effective_until IS NULL OR ua.effective_until > NOW())
            ORDER BY ua.is_primary DESC, ua.effective_from DESC
            LIMIT 1
        ) cur ON TRUE";

        $whereSql = count($where) > 0 ? 'WHERE ' . implode(' AND ', $where) : '';

        $cntStmt = $pdo->prepare(
            "SELECT COUNT(*)::INT
             FROM staff sf
             LEFT JOIN users u ON u.staff_id = sf.staff_id
             {$lateralJoin}
             {$whereSql}"
        );
        $cntStmt->execute($params);
        $total = (int) $cntStmt->fetchColumn();

        $totalPages = max(1, (int) ceil($total / $pageSize));
        if ($page > $totalPages) {
            $page = $totalPages;
        }
        $offset = ($page - 1) * $pageSize;

        $sql = "SELECT sf.staff_id, sf.employee_code, sf.full_name, sf.designation,
                       sf.official_email, sf.official_phone, sf.is_active,
                       u.user_id, u.username, u.account_status,
                       cur.assignment_id, cur.assignment_scope, cur.role_name, cur.role_code,
                       cur.assign_court_name, cur.assign_section_name, cur.assign_table_name
                FROM staff sf
                LEFT JOIN users u ON u.staff_id = sf.staff_id
                {$lateralJoin}
                {$whereSql}
                ORDER BY {$orderSql}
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
            $hasAssignment = $r['assignment_id'] !== null;
            $items[] = [
                'staff_id'            => (int) $r['staff_id'],
                'employee_code'       => (string) $r['employee_code'],
                'full_name'           => (string) $r['full_name'],
                'designation'         => (string) $r['designation'],
                'official_email'      => $r['official_email'] !== null ? (string) $r['official_email'] : '',
                'official_phone'      => $r['official_phone'] !== null ? (string) $r['official_phone'] : '',
                'is_active'           => (bool) $r['is_active'],
                'user_id'             => $r['user_id'] !== null ? (int) $r['user_id'] : null,
                'username'            => $r['username'] !== null ? (string) $r['username'] : '',
                'account_status'      => $r['account_status'] !== null ? (string) $r['account_status'] : '',
                'has_assignment'      => $hasAssignment,
                'role_name'           => $hasAssignment ? (string) $r['role_name'] : '',
                'role_code'           => $hasAssignment ? (string) $r['role_code'] : '',
                'assignment_scope'    => $hasAssignment ? (string) $r['assignment_scope'] : '',
                'assignment_location' => $hasAssignment ? self::formatAssignmentLocation($r) : '',
            ];
        }

        return [
            'items'       => $items,
            'total'       => $total,
            'page'        => $page,
            'page_size'   => $pageSize,
            'total_pages' => $totalPages,
            'sort'        => $sort,
        ];
    }

    /**
     * On-demand 4-tab Staff Profile data (strictly excludes passwords, PINs, QR tokens, digests).
     *
     * @return array<string, mixed>|null
     */
    public static function getStaffProfileData(PDO $pdo, int $staffId): ?array
    {
        $stmt = $pdo->prepare(
            "SELECT sf.staff_id, sf.employee_code, sf.full_name, sf.designation,
                    sf.official_email, sf.official_phone, sf.is_active,
                    sf.created_at AS staff_created_at, sf.updated_at AS staff_updated_at,
                    u.user_id, u.username, u.account_status, u.must_change_password,
                    u.last_login_at, u.created_at AS user_created_at
             FROM staff sf
             LEFT JOIN users u ON u.staff_id = sf.staff_id
             WHERE sf.staff_id = :sid
             LIMIT 1"
        );
        $stmt->execute([':sid' => $staffId]);
        $r = $stmt->fetch();
        if ($r === false) {
            return null;
        }

        $userAccount = null;
        $currentAssignment = null;
        $history = [];

        if ($r['user_id'] !== null) {
            $uid = (int) $r['user_id'];

            // Non-secret QR & PIN status check only (never selects pin_hash or credential_digest)
            $qrRow = $pdo->prepare(
                "SELECT credential_status, (pin_hash IS NOT NULL) AS pin_is_set
                 FROM staff_qr_credentials
                 WHERE user_id = :uid
                   AND credential_status IN ('PENDING_PIN_SETUP', 'ACTIVE', 'DISABLED')
                 ORDER BY staff_qr_credential_id DESC
                 LIMIT 1"
            );
            $qrRow->execute([':uid' => $uid]);
            $qr = $qrRow->fetch();

            $userAccount = [
                'user_id'              => $uid,
                'username'             => (string) $r['username'],
                'account_status'       => (string) $r['account_status'],
                'must_change_password' => (bool) $r['must_change_password'],
                'created_at_ist'       => self::formatIst(isset($r['user_created_at']) ? (string) $r['user_created_at'] : null),
                'last_login_ist'       => self::formatIst(isset($r['last_login_at']) ? (string) $r['last_login_at'] : null),
                'qr_status'            => $qr !== false ? (string) $qr['credential_status'] : 'NOT_ISSUED',
                'pin_is_set'           => $qr !== false ? (bool) $qr['pin_is_set'] : false,
            ];

            $aStmt = $pdo->prepare(
                "SELECT ua.assignment_id, ua.assignment_scope, ua.is_active,
                        ua.effective_from, ua.effective_until,
                        r.role_name, r.role_code,
                        c.court_name AS assign_court_name,
                        sec.section_name AS assign_section_name,
                        tbl.table_name AS assign_table_name
                 FROM user_assignments ua
                 JOIN roles r ON r.role_id = ua.role_id
                 LEFT JOIN courts c ON c.court_id = ua.court_id
                 LEFT JOIN sections sec ON sec.section_id = ua.section_id
                 LEFT JOIN section_tables tbl ON tbl.table_id = ua.table_id
                 WHERE ua.user_id = :uid
                 ORDER BY ua.is_active DESC, ua.effective_from DESC, ua.assignment_id DESC"
            );
            $aStmt->execute([':uid' => $uid]);
            foreach ($aStmt->fetchAll() as $a) {
                $isActiveNow = (bool) $a['is_active'] && ($a['effective_until'] === null || strtotime((string) $a['effective_until']) > time());
                $item = [
                    'role_name'     => (string) $a['role_name'],
                    'role_code'     => (string) $a['role_code'],
                    'scope'         => (string) $a['assignment_scope'],
                    'court_name'    => (string) ($a['assign_court_name'] ?? ($a['assignment_scope'] === 'DISTRICT' ? 'District-wide' : '—')),
                    'section_name'  => (string) ($a['assign_section_name'] ?? '—'),
                    'table_name'    => (string) ($a['assign_table_name'] ?? ($a['assignment_scope'] === 'COMMON_FILING' ? 'Section-Wide' : '—')),
                    'assigned_at'   => self::formatIst(isset($a['effective_from']) ? (string) $a['effective_from'] : null),
                    'ended_at'      => self::formatIst(isset($a['effective_until']) ? (string) $a['effective_until'] : null),
                    'status_label'  => $isActiveNow ? 'Active' : 'Ended / Revoked',
                ];
                if ($currentAssignment === null && $isActiveNow) {
                    $currentAssignment = $item;
                } else {
                    $history[] = $item;
                }
            }
        }

        return [
            'staff' => [
                'staff_id'       => (int) $r['staff_id'],
                'employee_code'  => (string) $r['employee_code'],
                'full_name'      => (string) $r['full_name'],
                'designation'    => (string) $r['designation'],
                'official_email' => $r['official_email'] !== null && $r['official_email'] !== '' ? (string) $r['official_email'] : '',
                'official_phone' => $r['official_phone'] !== null && $r['official_phone'] !== '' ? (string) $r['official_phone'] : '',
                'is_active'      => (bool) $r['is_active'],
                'created_at_ist' => self::formatIst(isset($r['staff_created_at']) ? (string) $r['staff_created_at'] : null),
                'updated_at_ist' => self::formatIst(isset($r['staff_updated_at']) ? (string) $r['staff_updated_at'] : null),
            ],
            'user_account'       => $userAccount,
            'current_assignment' => $currentAssignment,
            'assignment_history' => $history,
        ];
    }
}

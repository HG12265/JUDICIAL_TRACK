<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Super Admin Common Filing Administration Service (UI Phase 07)
 * Read-only monitoring & management queries for the single district-level
 * Common Filing Section (DIST-COMMON-FILING). Zero external dependencies.
 * Strictly preserves: ONE CASE = ONE PHYSICAL BUNDLE, zero Cartesian multiplication.
 */

if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(403);
    exit('Access denied.');
}

final class CommonFilingAdminService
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

    public static function formatDate(?string $ts): string
    {
        if ($ts === null || trim($ts) === '') {
            return '—';
        }
        try {
            return (new DateTimeImmutable($ts))->setTimezone(new DateTimeZone('Asia/Kolkata'))->format('d M Y');
        } catch (Throwable) {
            return substr($ts, 0, 10);
        }
    }

    private static function normPageSize(int $size): int
    {
        return in_array($size, self::ALLOWED_PAGE_SIZES, true) ? $size : 10;
    }

    /**
     * Authoritative 6 statistics for Common Filing Administration.
     *
     * @return array{
     *   assigned_staff: int,
     *   work_tables: int,
     *   active_work_tables: int,
     *   registered_cases: int,
     *   bundles_in_custody: int,
     *   in_transit: int,
     *   received_by_sealing: int,
     *   direct_custody_bundles: int,
     *   direct_custody_docs: int
     * }
     */
    public static function getStats(PDO $pdo, int $cfSectionId): array
    {
        $stmt = $pdo->prepare(
            "SELECT
                (SELECT COUNT(DISTINCT ua.user_id)::INT
                 FROM user_assignments ua
                 JOIN users u ON u.user_id = ua.user_id
                 JOIN staff sf ON sf.staff_id = u.staff_id
                 WHERE ua.section_id = :sid1
                   AND ua.is_active = TRUE
                   AND (ua.effective_until IS NULL OR ua.effective_until > NOW())
                   AND u.account_status = 'ACTIVE'
                   AND sf.is_active = TRUE
                ) AS assigned_staff,
                (SELECT COUNT(*)::INT FROM section_tables WHERE section_id = :sid2) AS work_tables,
                (SELECT COUNT(*)::INT FROM section_tables WHERE section_id = :sid3 AND is_active = TRUE) AS active_work_tables,
                (SELECT COUNT(DISTINCT c.case_id)::INT FROM cases c) AS registered_cases,
                (SELECT COUNT(DISTINCT cb.bundle_id)::INT
                 FROM case_bundles cb
                 WHERE cb.current_section_id = :sid4
                   AND cb.current_movement_status NOT IN ('IN_TRANSIT', 'DISPATCHED_EXTERNAL')
                ) AS bundles_in_custody,
                (SELECT COUNT(DISTINCT m.movement_id)::INT
                 FROM movements m
                 JOIN tracked_entities te ON te.tracked_entity_id = m.tracked_entity_id AND te.entity_kind = 'CASE_BUNDLE'
                 WHERE m.source_section_id = :sid5
                   AND m.destination_type = 'INTERNAL'
                   AND m.movement_status_code = 'IN_TRANSIT'
                ) AS in_transit,
                (SELECT COUNT(DISTINCT te.tracked_entity_id)::INT
                 FROM movements m
                 JOIN tracked_entities te ON te.tracked_entity_id = m.tracked_entity_id AND te.entity_kind = 'CASE_BUNDLE'
                 JOIN movement_receipts mr ON mr.movement_id = m.movement_id
                 JOIN sections ds ON ds.section_id = mr.receiving_section_id
                 JOIN section_types dst ON dst.section_type_id = ds.section_type_id
                 WHERE m.source_section_id = :sid6
                   AND mr.receipt_channel = 'INTERNAL_QR_SCAN'
                   AND dst.type_code = 'SEALING'
                ) AS received_by_sealing,
                (SELECT COUNT(DISTINCT cb.bundle_id)::INT
                 FROM case_bundles cb
                 WHERE cb.current_section_id = :sid7
                   AND cb.current_table_id IS NULL
                   AND cb.current_movement_status NOT IN ('IN_TRANSIT', 'DISPATCHED_EXTERNAL')
                ) AS direct_custody_bundles,
                (SELECT COUNT(DISTINCT d.document_id)::INT
                 FROM documents d
                 WHERE d.current_section_id = :sid8
                   AND d.current_table_id IS NULL
                   AND d.physical_presence_status IN ('DETACHED_AT_SECTION', 'RETURNED_PENDING_REINSERTION')
                   AND d.current_movement_status <> 'IN_TRANSIT'
                ) AS direct_custody_docs"
        );
        $stmt->execute([
            ':sid1' => $cfSectionId,
            ':sid2' => $cfSectionId,
            ':sid3' => $cfSectionId,
            ':sid4' => $cfSectionId,
            ':sid5' => $cfSectionId,
            ':sid6' => $cfSectionId,
            ':sid7' => $cfSectionId,
            ':sid8' => $cfSectionId,
        ]);
        $row = $stmt->fetch() ?: [];

        return [
            'assigned_staff'         => (int) ($row['assigned_staff'] ?? 0),
            'work_tables'            => (int) ($row['work_tables'] ?? 0),
            'active_work_tables'     => (int) ($row['active_work_tables'] ?? 0),
            'registered_cases'       => (int) ($row['registered_cases'] ?? 0),
            'bundles_in_custody'     => (int) ($row['bundles_in_custody'] ?? 0),
            'in_transit'             => (int) ($row['in_transit'] ?? 0),
            'received_by_sealing'    => (int) ($row['received_by_sealing'] ?? 0),
            'direct_custody_bundles' => (int) ($row['direct_custody_bundles'] ?? 0),
            'direct_custody_docs'    => (int) ($row['direct_custody_docs'] ?? 0),
        ];
    }

    /**
     * Suggest next available Common Filing work table name & code.
     * Example: Filing Counter 01 / CF-DESK-01. Handles numbering gaps & inactive tables.
     *
     * @return array{table_name: string, table_code: string, sequence: int}
     */
    public static function suggestTableIdentity(PDO $pdo, int $cfSectionId): array
    {
        $stmt = $pdo->prepare('SELECT table_code, table_name FROM section_tables WHERE section_id = :sid');
        $stmt->execute([':sid' => $cfSectionId]);
        $existingCodes = [];
        $existingNames = [];
        foreach ($stmt->fetchAll() as $r) {
            $existingCodes[strtoupper((string) $r['table_code'])] = true;
            $existingNames[strtolower(trim((string) $r['table_name']))] = true;
        }

        $seq = 1;
        while (true) {
            $padded = str_pad((string) $seq, 2, '0', STR_PAD_LEFT);
            $code = 'CF-DESK-' . $padded;
            $name = 'Filing Counter ' . $padded;
            if (!isset($existingCodes[$code]) && !isset($existingNames[strtolower($name)])) {
                return [
                    'table_name' => $name,
                    'table_code' => $code,
                    'sequence'   => $seq,
                ];
            }
            $seq++;
        }
    }

    /**
     * Tab 01: Assigned Staff directory (never exposes passwords, PINs, QR tokens, or secrets).
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, page_size: int, total_pages: int}
     */
    public static function listAssignedStaff(
        PDO $pdo,
        int $cfSectionId,
        array $filters = [],
        int $page = 1,
        int $pageSize = 10
    ): array {
        $where = [
            'ua.section_id = :sid',
            'ua.is_active = TRUE',
            '(ua.effective_until IS NULL OR ua.effective_until > NOW())',
            "u.account_status = 'ACTIVE'",
            'sf.is_active = TRUE',
        ];
        $params = [':sid' => $cfSectionId];

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $where[] = '(LOWER(sf.full_name) LIKE LOWER(:q) OR LOWER(sf.employee_code) LIKE LOWER(:q) OR LOWER(u.username) LIKE LOWER(:q))';
            $params[':q'] = '%' . $search . '%';
        }

        $tableFilter = trim((string) ($filters['table_id'] ?? ''));
        if ($tableFilter === 'DIRECT') {
            $where[] = 'ua.table_id IS NULL';
        } elseif ($tableFilter !== '' && ctype_digit($tableFilter) && (int) $tableFilter > 0) {
            $where[] = 'ua.table_id = :tid';
            $params[':tid'] = (int) $tableFilter;
        }

        $whereSql = 'WHERE ' . implode(' AND ', $where);
        $cntStmt = $pdo->prepare(
            "SELECT COUNT(DISTINCT ua.assignment_id)::INT
             FROM user_assignments ua
             JOIN users u ON u.user_id = ua.user_id
             JOIN staff sf ON sf.staff_id = u.staff_id
             {$whereSql}"
        );
        $cntStmt->execute($params);
        $total = (int) $cntStmt->fetchColumn();

        $pageSize = self::normPageSize($pageSize);
        $totalPages = max(1, (int) ceil($total / $pageSize));
        $page = max(1, min($page, $totalPages));
        $offset = ($page - 1) * $pageSize;

        $sql = "SELECT ua.assignment_id, ua.table_id, ua.effective_from, ua.is_active,
                       sf.full_name, sf.employee_code, sf.designation,
                       u.user_id, u.username,
                       r.role_name,
                       t.table_name, t.table_code
                FROM user_assignments ua
                JOIN users u ON u.user_id = ua.user_id
                JOIN staff sf ON sf.staff_id = u.staff_id
                JOIN roles r ON r.role_id = ua.role_id
                LEFT JOIN section_tables t ON t.table_id = ua.table_id
                {$whereSql}
                ORDER BY LOWER(sf.full_name) ASC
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
                'assignment_id'   => (int) $r['assignment_id'],
                'user_id'         => (int) $r['user_id'],
                'full_name'       => (string) $r['full_name'],
                'employee_code'   => (string) $r['employee_code'],
                'designation'     => (string) $r['designation'],
                'username'        => (string) $r['username'],
                'role_name'       => (string) $r['role_name'],
                'table_id'        => $r['table_id'] !== null ? (int) $r['table_id'] : null,
                'table_label'     => $r['table_name'] !== null ? (string) $r['table_name'] : 'Section-Wide',
                'is_active'       => (bool) $r['is_active'],
                'assigned_at_ist' => self::formatIst(isset($r['effective_from']) ? (string) $r['effective_from'] : null),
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
     * Tab 02: Common Filing Work Tables directory (actual section_tables rows only).
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, page_size: int, total_pages: int}
     */
    public static function listWorkTables(
        PDO $pdo,
        int $cfSectionId,
        array $filters = [],
        int $page = 1,
        int $pageSize = 10
    ): array {
        $where = ['st.section_id = :sid'];
        $params = [':sid' => $cfSectionId];

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $where[] = '(LOWER(st.table_name) LIKE LOWER(:q) OR LOWER(st.table_code) LIKE LOWER(:q))';
            $params[':q'] = '%' . $search . '%';
        }
        $status = trim((string) ($filters['status'] ?? ''));
        if ($status === 'active') {
            $where[] = 'st.is_active = TRUE';
        } elseif ($status === 'inactive') {
            $where[] = 'st.is_active = FALSE';
        }

        $assignedExists = "EXISTS (
            SELECT 1 FROM user_assignments ua
            JOIN users u ON u.user_id = ua.user_id
            JOIN staff sf ON sf.staff_id = u.staff_id
            WHERE ua.table_id = st.table_id
              AND ua.is_active = TRUE
              AND (ua.effective_until IS NULL OR ua.effective_until > NOW())
              AND u.account_status = 'ACTIVE'
              AND sf.is_active = TRUE
        )";
        $assignment = trim((string) ($filters['assignment'] ?? ''));
        if ($assignment === 'assigned') {
            $where[] = $assignedExists;
        } elseif ($assignment === 'unassigned') {
            $where[] = 'NOT ' . $assignedExists;
        }

        $whereSql = 'WHERE ' . implode(' AND ', $where);
        $cntStmt = $pdo->prepare("SELECT COUNT(*)::INT FROM section_tables st {$whereSql}");
        $cntStmt->execute($params);
        $total = (int) $cntStmt->fetchColumn();

        $pageSize = self::normPageSize($pageSize);
        $totalPages = max(1, (int) ceil($total / $pageSize));
        $page = max(1, min($page, $totalPages));
        $offset = ($page - 1) * $pageSize;

        $sql = "SELECT st.table_id, st.table_code, st.table_name, st.is_active, st.created_at, st.updated_at,
                       (SELECT COUNT(DISTINCT ua.user_id)::INT
                        FROM user_assignments ua
                        JOIN users u ON u.user_id = ua.user_id
                        JOIN staff sf ON sf.staff_id = u.staff_id
                        WHERE ua.table_id = st.table_id
                          AND ua.is_active = TRUE
                          AND (ua.effective_until IS NULL OR ua.effective_until > NOW())
                          AND u.account_status = 'ACTIVE'
                          AND sf.is_active = TRUE
                       ) AS assigned_staff_count,
                       (SELECT COUNT(DISTINCT cb.bundle_id)::INT
                        FROM case_bundles cb
                        WHERE cb.current_table_id = st.table_id
                          AND cb.current_movement_status NOT IN ('IN_TRANSIT', 'DISPATCHED_EXTERNAL')
                       ) AS bundle_count,
                       (SELECT COUNT(DISTINCT d.document_id)::INT
                        FROM documents d
                        WHERE d.current_table_id = st.table_id
                          AND d.physical_presence_status IN ('DETACHED_AT_SECTION', 'RETURNED_PENDING_REINSERTION')
                          AND d.current_movement_status <> 'IN_TRANSIT'
                       ) AS separate_doc_count
                FROM section_tables st
                {$whereSql}
                ORDER BY LOWER(st.table_code) ASC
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
                'table_id'             => (int) $r['table_id'],
                'table_code'           => (string) $r['table_code'],
                'table_name'           => (string) $r['table_name'],
                'is_active'            => (bool) $r['is_active'],
                'assigned_staff_count' => (int) $r['assigned_staff_count'],
                'bundle_count'         => (int) $r['bundle_count'],
                'separate_doc_count'   => (int) $r['separate_doc_count'],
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
     * District-scoped Common Filing table details (does NOT require court_id).
     *
     * @return array<string, mixed>|null
     */
    public static function getTableDetails(PDO $pdo, int $cfSectionId, int $tableId): ?array
    {
        $stmt = $pdo->prepare(
            "SELECT st.*, s.section_name, s.section_code
             FROM section_tables st
             JOIN sections s ON s.section_id = st.section_id
             WHERE st.table_id = :tid AND st.section_id = :sid
             LIMIT 1"
        );
        $stmt->execute([':tid' => $tableId, ':sid' => $cfSectionId]);
        $tbl = $stmt->fetch();
        if ($tbl === false) {
            return null;
        }

        $staffStmt = $pdo->prepare(
            "SELECT sf.full_name, sf.employee_code, u.username, r.role_name, ua.effective_from
             FROM user_assignments ua
             JOIN users u ON u.user_id = ua.user_id
             JOIN staff sf ON sf.staff_id = u.staff_id
             JOIN roles r ON r.role_id = ua.role_id
             WHERE ua.table_id = :tid
               AND ua.is_active = TRUE
               AND (ua.effective_until IS NULL OR ua.effective_until > NOW())
               AND u.account_status = 'ACTIVE'
               AND sf.is_active = TRUE
             ORDER BY sf.full_name ASC"
        );
        $staffStmt->execute([':tid' => $tableId]);
        $staff = [];
        foreach ($staffStmt->fetchAll() as $sr) {
            $staff[] = [
                'full_name'       => (string) $sr['full_name'],
                'employee_code'   => (string) $sr['employee_code'],
                'username'        => (string) $sr['username'],
                'role_name'       => (string) $sr['role_name'],
                'assigned_at_ist' => self::formatIst(isset($sr['effective_from']) ? (string) $sr['effective_from'] : null),
            ];
        }

        $bStmt = $pdo->prepare(
            "SELECT COUNT(DISTINCT bundle_id)::INT FROM case_bundles
             WHERE current_table_id = :tid AND current_movement_status NOT IN ('IN_TRANSIT', 'DISPATCHED_EXTERNAL')"
        );
        $bStmt->execute([':tid' => $tableId]);
        $dStmt = $pdo->prepare(
            "SELECT COUNT(DISTINCT document_id)::INT FROM documents
             WHERE current_table_id = :tid
               AND physical_presence_status IN ('DETACHED_AT_SECTION', 'RETURNED_PENDING_REINSERTION')
               AND current_movement_status <> 'IN_TRANSIT'"
        );
        $dStmt->execute([':tid' => $tableId]);

        return [
            'table' => [
                'table_id'       => (int) $tbl['table_id'],
                'table_code'     => (string) $tbl['table_code'],
                'table_name'     => (string) $tbl['table_name'],
                'section_name'   => (string) $tbl['section_name'],
                'section_code'   => (string) $tbl['section_code'],
                'scope_level'    => 'DISTRICT',
                'is_active'      => (bool) $tbl['is_active'],
                'created_at_ist' => self::formatIst(isset($tbl['created_at']) ? (string) $tbl['created_at'] : null),
                'updated_at_ist' => self::formatIst(isset($tbl['updated_at']) ? (string) $tbl['updated_at'] : null),
            ],
            'stats' => [
                'assigned_staff'     => count($staff),
                'bundle_count'       => (int) $bStmt->fetchColumn(),
                'separate_documents' => (int) $dStmt->fetchColumn(),
            ],
            'staff' => $staff,
        ];
    }

    /**
     * Tab 03: Registered Cases (read-only monitoring across all lifecycle stages).
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, page_size: int, total_pages: int}
     */
    public static function listRegisteredCases(
        PDO $pdo,
        array $filters = [],
        int $page = 1,
        int $pageSize = 10,
        bool $exportAll = false
    ): array {
        $where = [];
        $params = [];

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $where[] = "(LOWER(c.temporary_case_number) LIKE LOWER(:q)
                         OR LOWER(COALESCE(c.permanent_case_number, '')) LIKE LOWER(:q)
                         OR LOWER(cb.bundle_reference_number) LIKE LOWER(:q))";
            $params[':q'] = '%' . $search . '%';
        }
        $origCourt = (int) ($filters['original_court_id'] ?? 0);
        if ($origCourt > 0) {
            $where[] = 'c.original_court_id = :ocid';
            $params[':ocid'] = $origCourt;
        }
        $currCourt = (int) ($filters['current_court_id'] ?? 0);
        if ($currCourt > 0) {
            $where[] = 'c.current_court_id = :ccid';
            $params[':ccid'] = $currCourt;
        }
        $dateFrom = trim((string) ($filters['date_from'] ?? ''));
        if ($dateFrom !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
            $where[] = 'c.filing_date >= :dfrom';
            $params[':dfrom'] = $dateFrom;
        }
        $dateTo = trim((string) ($filters['date_to'] ?? ''));
        if ($dateTo !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
            $where[] = 'c.filing_date <= :dto';
            $params[':dto'] = $dateTo;
        }

        $whereSql = count($where) > 0 ? 'WHERE ' . implode(' AND ', $where) : '';
        $cntStmt = $pdo->prepare(
            "SELECT COUNT(*)::INT
             FROM cases c
             JOIN case_bundles cb ON cb.case_id = c.case_id
             {$whereSql}"
        );
        $cntStmt->execute($params);
        $total = (int) $cntStmt->fetchColumn();

        $pageSize = self::normPageSize($pageSize);
        $totalPages = max(1, (int) ceil($total / $pageSize));
        $page = max(1, min($page, $totalPages));
        $limitSql = '';
        if (!$exportAll) {
            $offset = ($page - 1) * $pageSize;
            $limitSql = sprintf('LIMIT %d OFFSET %d', $pageSize, $offset);
        }

        $sql = "SELECT c.case_id, c.temporary_case_number, c.permanent_case_number, c.filing_date,
                       cb.bundle_id, cb.bundle_reference_number, cb.current_movement_status,
                       oc.court_name AS original_court_name,
                       cc.court_name AS current_court_name,
                       COALESCE(sec.section_name, '—') AS current_section_name,
                       COALESCE(tbl.table_name, '') AS current_table_name,
                       sf.full_name AS registered_by_name
                FROM cases c
                JOIN case_bundles cb ON cb.case_id = c.case_id
                JOIN courts oc ON oc.court_id = c.original_court_id
                JOIN courts cc ON cc.court_id = c.current_court_id
                JOIN staff sf ON sf.staff_id = c.filing_staff_id
                LEFT JOIN sections sec ON sec.section_id = cb.current_section_id
                LEFT JOIN section_tables tbl ON tbl.table_id = cb.current_table_id
                {$whereSql}
                ORDER BY c.filing_date DESC, c.case_id DESC
                {$limitSql}";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        $items = [];
        foreach ($stmt->fetchAll() as $r) {
            $loc = (string) $r['current_section_name'];
            if ($r['current_table_name'] !== '') {
                $loc .= ' / ' . $r['current_table_name'];
            }
            $items[] = [
                'case_id'                 => (int) $r['case_id'],
                'bundle_id'               => (int) $r['bundle_id'],
                'temporary_case_number'   => (string) $r['temporary_case_number'],
                'permanent_case_number'   => $r['permanent_case_number'] !== null ? (string) $r['permanent_case_number'] : '',
                'bundle_reference_number' => (string) $r['bundle_reference_number'],
                'filing_date'             => self::formatDate((string) $r['filing_date']),
                'registered_by'           => (string) $r['registered_by_name'],
                'original_court_name'     => (string) $r['original_court_name'],
                'current_court_name'      => (string) $r['current_court_name'],
                'current_location'        => $loc,
                'movement_status'         => (string) $r['current_movement_status'],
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
     * Tab 04: Bundles currently in Common Filing custody (identical predicate to stat card).
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, page_size: int, total_pages: int}
     */
    public static function listBundlesInCustody(
        PDO $pdo,
        int $cfSectionId,
        array $filters = [],
        int $page = 1,
        int $pageSize = 10,
        bool $exportAll = false
    ): array {
        $where = [
            'cb.current_section_id = :sid',
            "cb.current_movement_status NOT IN ('IN_TRANSIT', 'DISPATCHED_EXTERNAL')",
        ];
        $params = [':sid' => $cfSectionId];

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $where[] = "(LOWER(c.temporary_case_number) LIKE LOWER(:q)
                         OR LOWER(COALESCE(c.permanent_case_number, '')) LIKE LOWER(:q)
                         OR LOWER(cb.bundle_reference_number) LIKE LOWER(:q))";
            $params[':q'] = '%' . $search . '%';
        }
        $destCourt = (int) ($filters['court_id'] ?? 0);
        if ($destCourt > 0) {
            $where[] = 'cb.responsible_court_id = :cid';
            $params[':cid'] = $destCourt;
        }
        $tblFilter = trim((string) ($filters['table_id'] ?? ''));
        if ($tblFilter === 'DIRECT') {
            $where[] = 'cb.current_table_id IS NULL';
        } elseif ($tblFilter !== '' && ctype_digit($tblFilter) && (int) $tblFilter > 0) {
            $where[] = 'cb.current_table_id = :tid';
            $params[':tid'] = (int) $tblFilter;
        }

        $whereSql = 'WHERE ' . implode(' AND ', $where);
        $cntStmt = $pdo->prepare(
            "SELECT COUNT(*)::INT
             FROM case_bundles cb
             JOIN cases c ON c.case_id = cb.case_id
             {$whereSql}"
        );
        $cntStmt->execute($params);
        $total = (int) $cntStmt->fetchColumn();

        $pageSize = self::normPageSize($pageSize);
        $totalPages = max(1, (int) ceil($total / $pageSize));
        $page = max(1, min($page, $totalPages));
        $limitSql = '';
        if (!$exportAll) {
            $offset = ($page - 1) * $pageSize;
            $limitSql = sprintf('LIMIT %d OFFSET %d', $pageSize, $offset);
        }

        $sql = "SELECT cb.bundle_id, cb.bundle_reference_number, cb.bundle_registration_date, cb.current_movement_status,
                       c.temporary_case_number, c.permanent_case_number,
                       rc.court_name AS destination_court_name,
                       COALESCE(tbl.table_name, 'Section-Wide') AS current_table_name,
                       (SELECT COUNT(*)::INT FROM documents d WHERE d.bundle_id = cb.bundle_id) AS document_count
                FROM case_bundles cb
                JOIN cases c ON c.case_id = cb.case_id
                JOIN courts rc ON rc.court_id = cb.responsible_court_id
                LEFT JOIN section_tables tbl ON tbl.table_id = cb.current_table_id
                {$whereSql}
                ORDER BY cb.bundle_registration_date DESC, cb.bundle_id DESC
                {$limitSql}";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        $items = [];
        foreach ($stmt->fetchAll() as $r) {
            $items[] = [
                'bundle_id'               => (int) $r['bundle_id'],
                'temporary_case_number'   => (string) $r['temporary_case_number'],
                'permanent_case_number'   => $r['permanent_case_number'] !== null ? (string) $r['permanent_case_number'] : '',
                'bundle_reference_number' => (string) $r['bundle_reference_number'],
                'destination_court_name'  => (string) $r['destination_court_name'],
                'current_table_name'      => (string) $r['current_table_name'],
                'registration_date'       => self::formatDate((string) $r['bundle_registration_date']),
                'document_count'          => (int) $r['document_count'],
                'movement_status'         => (string) $r['current_movement_status'],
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
     * Tab 05: Dispatch History originating from Common Filing.
     * Supports views: all, in_transit, received, external, initial_sealing.
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, page_size: int, total_pages: int}
     */
    public static function listDispatchHistory(
        PDO $pdo,
        int $cfSectionId,
        array $filters = [],
        int $page = 1,
        int $pageSize = 10,
        bool $exportAll = false
    ): array {
        $where = ['m.source_section_id = :sid'];
        $params = [':sid' => $cfSectionId];

        $view = strtolower(trim((string) ($filters['view'] ?? 'all')));
        if ($view === 'in_transit') {
            $where[] = "m.destination_type = 'INTERNAL' AND m.movement_status_code = 'IN_TRANSIT'";
        } elseif ($view === 'received') {
            $where[] = "m.movement_status_code = 'RECEIVED'";
        } elseif ($view === 'external') {
            $where[] = "m.destination_type = 'OTHER'";
        } elseif ($view === 'initial_sealing') {
            $where[] = "mr.receipt_channel = 'INTERNAL_QR_SCAN' AND dst.type_code = 'SEALING'";
        }

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $where[] = "(LOWER(c.temporary_case_number) LIKE LOWER(:q)
                         OR LOWER(COALESCE(c.permanent_case_number, '')) LIKE LOWER(:q)
                         OR LOWER(cb.bundle_reference_number) LIKE LOWER(:q))";
            $params[':q'] = '%' . $search . '%';
        }
        $destCourt = (int) ($filters['dest_court_id'] ?? 0);
        if ($destCourt > 0) {
            $where[] = 'm.destination_court_id = :dcid';
            $params[':dcid'] = $destCourt;
        }
        $dateFrom = trim((string) ($filters['date_from'] ?? ''));
        if ($dateFrom !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
            $where[] = 'm.dispatched_at >= :dfrom::DATE';
            $params[':dfrom'] = $dateFrom;
        }
        $dateTo = trim((string) ($filters['date_to'] ?? ''));
        if ($dateTo !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
            $where[] = "m.dispatched_at < (:dto::DATE + INTERVAL '1 day')";
            $params[':dto'] = $dateTo;
        }

        $whereSql = 'WHERE ' . implode(' AND ', $where);
        $cntStmt = $pdo->prepare(
            "SELECT COUNT(DISTINCT m.movement_id)::INT
             FROM movements m
             JOIN tracked_entities te ON te.tracked_entity_id = m.tracked_entity_id AND te.entity_kind = 'CASE_BUNDLE'
             JOIN case_bundles cb ON cb.tracked_entity_id = te.tracked_entity_id
             JOIN cases c ON c.case_id = cb.case_id
             LEFT JOIN movement_receipts mr ON mr.movement_id = m.movement_id
             LEFT JOIN sections ds ON ds.section_id = COALESCE(mr.receiving_section_id, m.destination_section_id)
             LEFT JOIN section_types dst ON dst.section_type_id = ds.section_type_id
             {$whereSql}"
        );
        $cntStmt->execute($params);
        $total = (int) $cntStmt->fetchColumn();

        $pageSize = self::normPageSize($pageSize);
        $totalPages = max(1, (int) ceil($total / $pageSize));
        $page = max(1, min($page, $totalPages));
        $limitSql = '';
        if (!$exportAll) {
            $offset = ($page - 1) * $pageSize;
            $limitSql = sprintf('LIMIT %d OFFSET %d', $pageSize, $offset);
        }

        $sql = "SELECT m.movement_id, m.movement_status_code, m.destination_type, m.other_destination_text,
                       m.dispatched_at,
                       cb.bundle_id, cb.bundle_reference_number,
                       c.temporary_case_number, c.permanent_case_number,
                       COALESCE(stbl.table_name, 'Section-Wide') AS source_table_name,
                       dc.court_name AS destination_court_name,
                       ds.section_name AS destination_section_name,
                       dsf.full_name AS dispatched_by_name,
                       rsf.full_name AS received_by_name,
                       mr.received_at
                FROM movements m
                JOIN tracked_entities te ON te.tracked_entity_id = m.tracked_entity_id AND te.entity_kind = 'CASE_BUNDLE'
                JOIN case_bundles cb ON cb.tracked_entity_id = te.tracked_entity_id
                JOIN cases c ON c.case_id = cb.case_id
                JOIN staff dsf ON dsf.staff_id = m.dispatching_staff_id
                LEFT JOIN section_tables stbl ON stbl.table_id = m.source_table_id
                LEFT JOIN courts dc ON dc.court_id = m.destination_court_id
                LEFT JOIN movement_receipts mr ON mr.movement_id = m.movement_id
                LEFT JOIN sections ds ON ds.section_id = COALESCE(mr.receiving_section_id, m.destination_section_id)
                LEFT JOIN section_types dst ON dst.section_type_id = ds.section_type_id
                LEFT JOIN staff rsf ON rsf.staff_id = mr.receiving_staff_id
                {$whereSql}
                ORDER BY m.dispatched_at DESC, m.movement_id DESC
                {$limitSql}";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        $items = [];
        foreach ($stmt->fetchAll() as $r) {
            $isOther = ($r['destination_type'] === 'OTHER');
            $destCourtLabel = $isOther
                ? 'External'
                : (string) ($r['destination_court_name'] ?? '—');
            $destSecLabel = $isOther
                ? (trim((string) ($r['other_destination_text'] ?? '')) !== '' ? (string) $r['other_destination_text'] : 'Other')
                : (string) ($r['destination_section_name'] ?? '—');

            $items[] = [
                'movement_id'             => (int) $r['movement_id'],
                'bundle_id'               => (int) $r['bundle_id'],
                'temporary_case_number'   => (string) $r['temporary_case_number'],
                'permanent_case_number'   => $r['permanent_case_number'] !== null ? (string) $r['permanent_case_number'] : '',
                'bundle_reference_number' => (string) $r['bundle_reference_number'],
                'source_table_name'       => (string) $r['source_table_name'],
                'destination_court'       => $destCourtLabel,
                'destination_section'     => $destSecLabel,
                'dispatched_by'           => (string) $r['dispatched_by_name'],
                'dispatched_at_ist'       => self::formatIst((string) $r['dispatched_at']),
                'received_by'             => $r['received_by_name'] !== null ? (string) $r['received_by_name'] : '—',
                'received_at_ist'         => $r['received_at'] !== null ? self::formatIst((string) $r['received_at']) : '—',
                'movement_status'         => (string) $r['movement_status_code'],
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
}

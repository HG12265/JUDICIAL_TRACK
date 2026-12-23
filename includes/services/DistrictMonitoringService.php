<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — District-Wide Super Admin Case Bundle & Document Monitoring Service
 *
 * Authoritative counting invariants:
 * - ONE CASE = ONE PHYSICAL BUNDLE (counted by immutable case_id / bundle_id).
 * - Mutually exclusive bundle physical states:
 *     1. EXTERNAL_DISPATCH: current_movement_status = 'DISPATCHED_EXTERNAL'
 *     2. IN_TRANSIT:        current_movement_status = 'IN_TRANSIT'
 *     3. STORED:            not external/in-transit AND active storage_assignments row ('STORED')
 *     4. IN_SECTION_CUSTODY: all remaining bundles physically held in an internal section/table
 * - Separately held documents:
 *     physical_presence_status IN ('DETACHED_AT_SECTION', 'RETURNED_PENDING_REINSERTION')
 *     AND current_movement_status <> 'IN_TRANSIT'
 * - Never joins user_assignments directly into bundle/document aggregates (prevents multiplication).
 * - All queries use prepared statements and strictly read-only operations.
 */

if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(403);
    exit('Access denied.');
}

final class DistrictMonitoringService
{
    public const ALLOWED_PAGE_SIZES = [10, 25, 50, 100];

    public static function formatIst(?string $ts): string
    {
        if ($ts === null || trim($ts) === '') {
            return '—';
        }
        try {
            $dt = new DateTimeImmutable($ts);
            return $dt->setTimezone(new DateTimeZone('Asia/Kolkata'))->format('d M Y, h:i A') . ' IST';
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
            $dt = new DateTimeImmutable($ts);
            return $dt->setTimezone(new DateTimeZone('Asia/Kolkata'))->format('d M Y');
        } catch (Throwable) {
            return substr($ts, 0, 10);
        }
    }

    public static function nowIstLabel(): string
    {
        $dt = new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata'));
        return $dt->format('d M Y, h:i A') . ' IST';
    }

    private static function normalizePageSize(int $size): int
    {
        return in_array($size, self::ALLOWED_PAGE_SIZES, true) ? $size : 25;
    }

    /**
     * Reusable SQL expression classifying each case_bundles row (`cb`) into one of
     * four mutually exclusive physical states.
     */
    private static function bundleCategorySql(string $alias = 'cb'): string
    {
        return "CASE
            WHEN {$alias}.current_movement_status = 'DISPATCHED_EXTERNAL' THEN 'EXTERNAL_DISPATCH'
            WHEN {$alias}.current_movement_status = 'IN_TRANSIT' THEN 'IN_TRANSIT'
            WHEN EXISTS (
                SELECT 1 FROM storage_assignments sa_act
                WHERE sa_act.bundle_id = {$alias}.bundle_id
                  AND sa_act.assignment_status = 'STORED'
            ) THEN 'STORED'
            ELSE 'IN_SECTION_CUSTODY'
        END";
    }

    /**
     * 1. Administrative Overview Metrics (6 cards) + 2. Physical Bundle Tracking Metrics (4 cards)
     *    + reconciliation check + single Common Filing summary.
     *
     * @return array<string, mixed>
     */
    public static function getDashboardSnapshot(PDO $pdo): array
    {
        $admin = $pdo->query(
            "SELECT
                (SELECT COUNT(*) FROM cases) AS total_cases,
                (SELECT COUNT(*) FROM courts) AS configured_courts,
                (SELECT COUNT(*) FROM courts WHERE is_active = TRUE) AS active_courts,
                (SELECT COUNT(*) FROM sections) AS sections_total,
                (SELECT COUNT(*) FROM sections WHERE is_active = TRUE) AS active_sections,
                (SELECT COUNT(*) FROM section_tables) AS tables_total,
                (SELECT COUNT(*) FROM section_tables WHERE is_active = TRUE) AS active_tables,
                (SELECT COUNT(*) FROM staff) AS staff_total,
                (SELECT COUNT(*) FROM staff WHERE is_active = TRUE) AS active_staff,
                (SELECT COUNT(*) FROM users) AS users_total,
                (SELECT COUNT(*) FROM users WHERE account_status = 'ACTIVE') AS active_users"
        )->fetch() ?: [];

        $adminMetrics = [];
        foreach ($admin as $k => $v) {
            $adminMetrics[$k] = (int) $v;
        }

        $catExpr = self::bundleCategorySql('cb');
        $bundleRow = $pdo->query(
            "SELECT
                COUNT(*) AS total_bundles,
                COUNT(*) FILTER (WHERE cat = 'IN_SECTION_CUSTODY') AS in_section_custody,
                COUNT(*) FILTER (WHERE cat = 'IN_TRANSIT') AS in_transit,
                COUNT(*) FILTER (WHERE cat = 'STORED') AS stored_bundles,
                COUNT(*) FILTER (WHERE cat = 'EXTERNAL_DISPATCH') AS external_dispatches
             FROM (
                SELECT cb.bundle_id, ({$catExpr}) AS cat
                FROM case_bundles cb
             ) classified"
        )->fetch() ?: [];

        $totalBundles = (int) ($bundleRow['total_bundles'] ?? 0);
        $inCustody = (int) ($bundleRow['in_section_custody'] ?? 0);
        $inTransit = (int) ($bundleRow['in_transit'] ?? 0);
        $stored = (int) ($bundleRow['stored_bundles'] ?? 0);
        $external = (int) ($bundleRow['external_dispatches'] ?? 0);
        $sumBuckets = $inCustody + $inTransit + $stored + $external;

        $bundleMetrics = [
            'total_bundles'       => $totalBundles,
            'in_section_custody'  => $inCustody,
            'in_transit'          => $inTransit,
            'stored_bundles'      => $stored,
            'external_dispatches' => $external,
            'reconciled'          => $sumBuckets === $totalBundles,
            'reconciliation_diff' => $totalBundles - $sumBuckets,
        ];

        $commonFiling = self::getCommonFilingSummary($pdo);

        return [
            'admin'         => $adminMetrics,
            'bundles'       => $bundleMetrics,
            'common_filing' => $commonFiling,
            'updated_at'    => self::nowIstLabel(),
        ];
    }

    /**
     * Single district-level Common Filing Section summary.
     *
     * @return array<string, mixed>|null
     */
    public static function getCommonFilingSummary(PDO $pdo): ?array
    {
        $row = $pdo->query(
            "SELECT s.section_id, s.section_code, s.section_name, s.is_active,
                    (SELECT COUNT(*) FROM section_tables t WHERE t.section_id = s.section_id) AS table_count,
                    (SELECT COUNT(DISTINCT cb.bundle_id)
                     FROM case_bundles cb
                     WHERE cb.current_section_id = s.section_id
                       AND cb.current_movement_status NOT IN ('IN_TRANSIT', 'DISPATCHED_EXTERNAL')
                    ) AS bundle_count,
                    (SELECT COUNT(DISTINCT d.document_id)
                     FROM documents d
                     WHERE d.current_section_id = s.section_id
                       AND d.physical_presence_status IN ('DETACHED_AT_SECTION', 'RETURNED_PENDING_REINSERTION')
                       AND d.current_movement_status <> 'IN_TRANSIT'
                    ) AS separate_doc_count
             FROM sections s
             JOIN section_types st ON st.section_type_id = s.section_type_id
             WHERE s.scope_level = 'DISTRICT'
               AND st.type_code = 'COMMON_FILING'
             LIMIT 1"
        )->fetch();

        if ($row === false) {
            return null;
        }
        return [
            'section_id'         => (int) $row['section_id'],
            'section_code'       => (string) $row['section_code'],
            'section_name'       => (string) $row['section_name'],
            'is_active'          => (bool) $row['is_active'],
            'table_count'        => (int) $row['table_count'],
            'bundle_count'       => (int) $row['bundle_count'],
            'separate_doc_count' => (int) $row['separate_doc_count'],
        ];
    }

    /**
     * Court & Section Bundle Tracker — all dynamically configured courts.
     * Uses independent aggregated subqueries to guarantee zero Cartesian count multiplication.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function listCourts(PDO $pdo, string $search = '', string $status = 'all'): array
    {
        $where = [];
        $params = [];

        $search = trim($search);
        if ($search !== '') {
            $where[] = '(c.court_name ILIKE :q OR c.court_code ILIKE :q)';
            $params[':q'] = '%' . $search . '%';
        }
        if ($status === 'active') {
            $where[] = 'c.is_active = TRUE';
        } elseif ($status === 'inactive') {
            $where[] = 'c.is_active = FALSE';
        }

        $whereSql = count($where) > 0 ? 'WHERE ' . implode(' AND ', $where) : '';

        $sql = "SELECT
                    c.court_id, c.court_code, c.court_name, c.court_category, c.is_active,
                    COALESCE(sec.section_count, 0) AS section_count,
                    COALESCE(tbl.table_count, 0) AS table_count,
                    COALESCE(cas.total_cases, 0) AS total_cases,
                    COALESCE(bnd.bundles_in_custody, 0) AS bundles_in_custody,
                    COALESCE(doc.separate_docs, 0) AS separate_documents,
                    COALESCE(usr.assigned_staff, 0) AS assigned_staff
                FROM courts c
                LEFT JOIN (
                    SELECT court_id, COUNT(*) AS section_count
                    FROM sections
                    WHERE court_id IS NOT NULL
                    GROUP BY court_id
                ) sec ON sec.court_id = c.court_id
                LEFT JOIN (
                    SELECT court_id, COUNT(*) AS table_count
                    FROM section_tables
                    WHERE court_id IS NOT NULL
                    GROUP BY court_id
                ) tbl ON tbl.court_id = c.court_id
                LEFT JOIN (
                    SELECT current_court_id AS court_id, COUNT(DISTINCT case_id) AS total_cases
                    FROM cases
                    GROUP BY current_court_id
                ) cas ON cas.court_id = c.court_id
                LEFT JOIN (
                    SELECT s.court_id, COUNT(DISTINCT cb.bundle_id) AS bundles_in_custody
                    FROM case_bundles cb
                    JOIN sections s ON s.section_id = cb.current_section_id
                    WHERE s.court_id IS NOT NULL
                      AND cb.current_movement_status NOT IN ('IN_TRANSIT', 'DISPATCHED_EXTERNAL')
                    GROUP BY s.court_id
                ) bnd ON bnd.court_id = c.court_id
                LEFT JOIN (
                    SELECT s.court_id, COUNT(DISTINCT d.document_id) AS separate_docs
                    FROM documents d
                    JOIN sections s ON s.section_id = d.current_section_id
                    WHERE s.court_id IS NOT NULL
                      AND d.physical_presence_status IN ('DETACHED_AT_SECTION', 'RETURNED_PENDING_REINSERTION')
                      AND d.current_movement_status <> 'IN_TRANSIT'
                    GROUP BY s.court_id
                ) doc ON doc.court_id = c.court_id
                LEFT JOIN (
                    SELECT court_id, COUNT(DISTINCT user_id) AS assigned_staff
                    FROM user_assignments
                    WHERE court_id IS NOT NULL AND is_active = TRUE
                    GROUP BY court_id
                ) usr ON usr.court_id = c.court_id
                {$whereSql}
                ORDER BY c.display_order ASC, c.court_name ASC";

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        $rows = [];
        foreach ($stmt->fetchAll() as $r) {
            $rows[] = [
                'court_id'           => (int) $r['court_id'],
                'court_code'         => (string) $r['court_code'],
                'court_name'         => (string) $r['court_name'],
                'court_category'     => (string) ($r['court_category'] ?? ''),
                'is_active'          => (bool) $r['is_active'],
                'section_count'      => (int) $r['section_count'],
                'table_count'        => (int) $r['table_count'],
                'total_cases'        => (int) $r['total_cases'],
                'bundles_in_custody' => (int) $r['bundles_in_custody'],
                'separate_documents' => (int) $r['separate_documents'],
                'assigned_staff'     => (int) $r['assigned_staff'],
            ];
        }
        return $rows;
    }

    /**
     * Expandable section-wise custody breakdown for a single court.
     * Excludes pending Miscellaneous Section workflows (type_code = 'MISCELLANEOUS').
     *
     * @return array<string, mixed>
     */
    public static function listSectionsForCourt(PDO $pdo, int $courtId): array
    {
        $cStmt = $pdo->prepare('SELECT court_id, court_code, court_name, is_active FROM courts WHERE court_id = :cid LIMIT 1');
        $cStmt->execute([':cid' => $courtId]);
        $court = $cStmt->fetch();
        if ($court === false) {
            throw new InvalidArgumentException('Selected court not found.');
        }

        $sql = "SELECT
                    s.section_id, s.section_code, s.section_name, s.is_active, st.type_code,
                    COALESCE(tbl.table_count, 0) AS table_count,
                    COALESCE(stf.assigned_staff, 0) AS assigned_staff,
                    COALESCE(bnd.current_bundles, 0) AS current_bundles,
                    COALESCE(doc.separate_docs, 0) AS separate_documents
                FROM sections s
                JOIN section_types st ON st.section_type_id = s.section_type_id
                LEFT JOIN (
                    SELECT section_id, COUNT(*) AS table_count
                    FROM section_tables
                    GROUP BY section_id
                ) tbl ON tbl.section_id = s.section_id
                LEFT JOIN (
                    SELECT section_id, COUNT(DISTINCT user_id) AS assigned_staff
                    FROM user_assignments
                    WHERE section_id IS NOT NULL AND is_active = TRUE
                    GROUP BY section_id
                ) stf ON stf.section_id = s.section_id
                LEFT JOIN (
                    SELECT current_section_id AS section_id, COUNT(DISTINCT bundle_id) AS current_bundles
                    FROM case_bundles
                    WHERE current_section_id IS NOT NULL
                      AND current_movement_status NOT IN ('IN_TRANSIT', 'DISPATCHED_EXTERNAL')
                    GROUP BY current_section_id
                ) bnd ON bnd.section_id = s.section_id
                LEFT JOIN (
                    SELECT current_section_id AS section_id, COUNT(DISTINCT document_id) AS separate_docs
                    FROM documents
                    WHERE current_section_id IS NOT NULL
                      AND physical_presence_status IN ('DETACHED_AT_SECTION', 'RETURNED_PENDING_REINSERTION')
                      AND current_movement_status <> 'IN_TRANSIT'
                    GROUP BY current_section_id
                ) doc ON doc.section_id = s.section_id
                WHERE s.court_id = :cid
                  AND st.type_code <> 'MISCELLANEOUS'
                ORDER BY s.section_name ASC";

        $stmt = $pdo->prepare($sql);
        $stmt->execute([':cid' => $courtId]);
        $sections = [];
        $subtotalBundles = 0;
        $subtotalDocs = 0;
        foreach ($stmt->fetchAll() as $r) {
            $b = (int) $r['current_bundles'];
            $d = (int) $r['separate_documents'];
            $subtotalBundles += $b;
            $subtotalDocs += $d;
            $sections[] = [
                'section_id'         => (int) $r['section_id'],
                'section_code'       => (string) $r['section_code'],
                'section_name'       => (string) $r['section_name'],
                'type_code'          => (string) $r['type_code'],
                'is_active'          => (bool) $r['is_active'],
                'table_count'        => (int) $r['table_count'],
                'assigned_staff'     => (int) $r['assigned_staff'],
                'current_bundles'    => $b,
                'separate_documents' => $d,
            ];
        }

        return [
            'court'            => [
                'court_id'   => (int) $court['court_id'],
                'court_code' => (string) $court['court_code'],
                'court_name' => (string) $court['court_name'],
                'is_active'  => (bool) $court['is_active'],
            ],
            'sections'         => $sections,
            'subtotal_bundles' => $subtotalBundles,
            'subtotal_docs'    => $subtotalDocs,
        ];
    }

    /**
     * Physical Work Table custody breakdown for a section.
     * Appends logical row "Section Custody — No Work Table" when direct section custody exists.
     * Never multiplies counts when multiple staff are assigned to the same table.
     *
     * @return array<string, mixed>
     */
    public static function listTablesForSection(PDO $pdo, int $sectionId, ?int $courtId = null): array
    {
        $sStmt = $pdo->prepare(
            "SELECT s.section_id, s.section_code, s.section_name, s.court_id, s.scope_level,
                    c.court_name
             FROM sections s
             LEFT JOIN courts c ON c.court_id = s.court_id
             WHERE s.section_id = :sid
             LIMIT 1"
        );
        $sStmt->execute([':sid' => $sectionId]);
        $sec = $sStmt->fetch();
        if ($sec === false) {
            throw new InvalidArgumentException('Selected section not found.');
        }
        if ($courtId !== null && $courtId > 0 && (int) ($sec['court_id'] ?? 0) !== $courtId) {
            throw new InvalidArgumentException('Section does not belong to the selected court.');
        }

        $sql = "SELECT
                    t.table_id, t.table_code, t.table_name, t.is_active,
                    COALESCE(stf.staff_names, '') AS assigned_staff_names,
                    COALESCE(stf.staff_count, 0) AS assigned_staff_count,
                    COALESCE(bnd.bundle_count, 0) AS bundle_count,
                    COALESCE(doc.separate_docs, 0) AS separate_documents
                FROM section_tables t
                LEFT JOIN (
                    SELECT ua.table_id,
                           COUNT(DISTINCT ua.user_id) AS staff_count,
                           STRING_AGG(DISTINCT s.full_name, ', ' ORDER BY s.full_name) AS staff_names
                    FROM user_assignments ua
                    JOIN users u ON u.user_id = ua.user_id
                    JOIN staff s ON s.staff_id = u.staff_id
                    WHERE ua.table_id IS NOT NULL AND ua.is_active = TRUE
                    GROUP BY ua.table_id
                ) stf ON stf.table_id = t.table_id
                LEFT JOIN (
                    SELECT current_table_id AS table_id, COUNT(DISTINCT bundle_id) AS bundle_count
                    FROM case_bundles
                    WHERE current_section_id = :sid1
                      AND current_table_id IS NOT NULL
                      AND current_movement_status NOT IN ('IN_TRANSIT', 'DISPATCHED_EXTERNAL')
                    GROUP BY current_table_id
                ) bnd ON bnd.table_id = t.table_id
                LEFT JOIN (
                    SELECT current_table_id AS table_id, COUNT(DISTINCT document_id) AS separate_docs
                    FROM documents
                    WHERE current_section_id = :sid2
                      AND current_table_id IS NOT NULL
                      AND physical_presence_status IN ('DETACHED_AT_SECTION', 'RETURNED_PENDING_REINSERTION')
                      AND current_movement_status <> 'IN_TRANSIT'
                    GROUP BY current_table_id
                ) doc ON doc.table_id = t.table_id
                WHERE t.section_id = :sid3
                ORDER BY t.table_name ASC";

        $stmt = $pdo->prepare($sql);
        $stmt->execute([':sid1' => $sectionId, ':sid2' => $sectionId, ':sid3' => $sectionId]);

        $tables = [];
        $totalBundles = 0;
        $totalDocs = 0;
        foreach ($stmt->fetchAll() as $r) {
            $b = (int) $r['bundle_count'];
            $d = (int) $r['separate_documents'];
            $totalBundles += $b;
            $totalDocs += $d;
            $tables[] = [
                'table_id'             => (int) $r['table_id'],
                'table_code'           => (string) $r['table_code'],
                'table_name'           => (string) $r['table_name'],
                'is_active'            => (bool) $r['is_active'],
                'assigned_staff_names' => (string) $r['assigned_staff_names'],
                'assigned_staff_count' => (int) $r['assigned_staff_count'],
                'bundle_count'         => $b,
                'separate_documents'   => $d,
                'is_direct_section'    => false,
            ];
        }

        // Direct section custody without work table (logical group, no fake DB row)
        $dirStmt = $pdo->prepare(
            "SELECT
                (SELECT COUNT(DISTINCT bundle_id)
                 FROM case_bundles
                 WHERE current_section_id = :sid1
                   AND current_table_id IS NULL
                   AND current_movement_status NOT IN ('IN_TRANSIT', 'DISPATCHED_EXTERNAL')) AS direct_bundles,
                (SELECT COUNT(DISTINCT document_id)
                 FROM documents
                 WHERE current_section_id = :sid2
                   AND current_table_id IS NULL
                   AND physical_presence_status IN ('DETACHED_AT_SECTION', 'RETURNED_PENDING_REINSERTION')
                   AND current_movement_status <> 'IN_TRANSIT') AS direct_docs"
        );
        $dirStmt->execute([':sid1' => $sectionId, ':sid2' => $sectionId]);
        $dir = $dirStmt->fetch() ?: ['direct_bundles' => 0, 'direct_docs' => 0];
        $dirBundles = (int) $dir['direct_bundles'];
        $dirDocs = (int) $dir['direct_docs'];

        if ($dirBundles > 0 || $dirDocs > 0) {
            $totalBundles += $dirBundles;
            $totalDocs += $dirDocs;
            $tables[] = [
                'table_id'             => 0,
                'table_code'           => 'DIRECT',
                'table_name'           => 'Section Custody — No Work Table',
                'is_active'            => true,
                'assigned_staff_names' => 'Section-level custody',
                'assigned_staff_count' => 0,
                'bundle_count'         => $dirBundles,
                'separate_documents'   => $dirDocs,
                'is_direct_section'    => true,
            ];
        }

        return [
            'section'       => [
                'section_id'   => (int) $sec['section_id'],
                'section_code' => (string) $sec['section_code'],
                'section_name' => (string) $sec['section_name'],
                'court_id'     => $sec['court_id'] !== null ? (int) $sec['court_id'] : null,
                'court_name'   => (string) ($sec['court_name'] ?? 'District Common Filing'),
                'scope_level'  => (string) $sec['scope_level'],
            ],
            'tables'        => $tables,
            'total_bundles' => $totalBundles,
            'total_docs'    => $totalDocs,
        ];
    }

    /**
     * Global Case Search across all courts (exact match prioritized, partial match supported).
     *
     * @return array<string, mixed>
     */
    public static function searchCases(PDO $pdo, string $query, int $page = 1, int $pageSize = 25): array
    {
        $q = trim($query);
        if ($q === '') {
            return ['items' => [], 'total' => 0, 'page' => 1, 'page_size' => self::normalizePageSize($pageSize), 'total_pages' => 0];
        }
        $pageSize = self::normalizePageSize($pageSize);
        $page = max(1, $page);
        $offset = ($page - 1) * $pageSize;
        $like = '%' . $q . '%';

        $where = "(LOWER(cs.temporary_case_number) LIKE LOWER(:like)
                   OR LOWER(COALESCE(cs.permanent_case_number, '')) LIKE LOWER(:like)
                   OR LOWER(cb.bundle_reference_number) LIKE LOWER(:like))";

        $cntStmt = $pdo->prepare(
            "SELECT COUNT(*) FROM case_bundles cb JOIN cases cs ON cs.case_id = cb.case_id WHERE {$where}"
        );
        $cntStmt->execute([':like' => $like]);
        $total = (int) $cntStmt->fetchColumn();

        $sql = "SELECT
                    cs.case_id, cs.temporary_case_number, cs.permanent_case_number,
                    cb.bundle_id, cb.bundle_reference_number, cb.current_movement_status, cb.storage_status,
                    cb.last_verified_at,
                    oc.court_name AS original_court_name,
                    cc.court_name AS current_court_name,
                    sec.section_name AS current_section_name,
                    tbl.table_name AS current_table_name,
                    lm.source_label, lm.destination_label, lm.dispatched_at, lm.received_at, lm.other_destination_text
                FROM case_bundles cb
                JOIN cases cs ON cs.case_id = cb.case_id
                LEFT JOIN courts oc ON oc.court_id = cs.original_court_id
                LEFT JOIN courts cc ON cc.court_id = cs.current_court_id
                LEFT JOIN sections sec ON sec.section_id = cb.current_section_id
                LEFT JOIN section_tables tbl ON tbl.table_id = cb.current_table_id
                LEFT JOIN LATERAL (
                    SELECT
                        COALESCE(sc.court_name || ' — ', '') || COALESCE(ss.section_name, 'Common Filing') AS source_label,
                        CASE
                            WHEN m.destination_type = 'OTHER' THEN 'Other' || COALESCE(': ' || NULLIF(TRIM(m.other_destination_text), ''), '')
                            ELSE COALESCE(dc.court_name || ' — ', '') || COALESCE(ds.section_name, 'Destination')
                        END AS destination_label,
                        m.dispatched_at,
                        m.other_destination_text,
                        (SELECT MAX(mr.received_at) FROM movement_receipts mr WHERE mr.movement_id = m.movement_id) AS received_at
                    FROM movements m
                    LEFT JOIN courts sc ON sc.court_id = m.source_court_id
                    LEFT JOIN sections ss ON ss.section_id = m.source_section_id
                    LEFT JOIN courts dc ON dc.court_id = m.destination_court_id
                    LEFT JOIN sections ds ON ds.section_id = m.destination_section_id
                    WHERE m.tracked_entity_id = cb.tracked_entity_id
                    ORDER BY m.movement_id DESC
                    LIMIT 1
                ) lm ON TRUE
                WHERE {$where}
                ORDER BY
                    CASE
                        WHEN LOWER(cs.permanent_case_number) = LOWER(:exact) THEN 0
                        WHEN LOWER(cs.temporary_case_number) = LOWER(:exact) THEN 1
                        WHEN LOWER(cb.bundle_reference_number) = LOWER(:exact) THEN 2
                        ELSE 3
                    END,
                    cs.case_id DESC
                LIMIT :lim OFFSET :off";

        $stmt = $pdo->prepare($sql);
        $stmt->bindValue(':like', $like);
        $stmt->bindValue(':exact', $q);
        $stmt->bindValue(':lim', $pageSize, PDO::PARAM_INT);
        $stmt->bindValue(':off', $offset, PDO::PARAM_INT);
        $stmt->execute();

        $items = [];
        foreach ($stmt->fetchAll() as $r) {
            $status = (string) $r['current_movement_status'];
            $lastTime = $status === 'IN_TRANSIT' || $status === 'DISPATCHED_EXTERNAL'
                ? ($r['dispatched_at'] ?? $r['last_verified_at'])
                : ($r['received_at'] ?? $r['last_verified_at']);
            $items[] = [
                'case_id'                 => (int) $r['case_id'],
                'bundle_id'               => (int) $r['bundle_id'],
                'temporary_case_number'   => (string) $r['temporary_case_number'],
                'permanent_case_number'   => $r['permanent_case_number'] !== null ? (string) $r['permanent_case_number'] : null,
                'bundle_reference_number' => (string) $r['bundle_reference_number'],
                'original_court_name'     => (string) ($r['original_court_name'] ?? '—'),
                'current_court_name'      => (string) ($r['current_court_name'] ?? '—'),
                'current_section_name'    => (string) ($r['current_section_name'] ?? '—'),
                'current_table_name'      => (string) ($r['current_table_name'] ?? '—'),
                'movement_status'         => $status,
                'storage_status'          => (string) ($r['storage_status'] ?? 'NOT_STORED'),
                'source_label'            => (string) ($r['source_label'] ?? '—'),
                'destination_label'       => (string) ($r['destination_label'] ?? '—'),
                'last_movement_ist'       => self::formatIst($lastTime !== null ? (string) $lastTime : null),
            ];
        }

        return [
            'items'       => $items,
            'total'       => $total,
            'page'        => $page,
            'page_size'   => $pageSize,
            'total_pages' => (int) ceil($total / $pageSize),
        ];
    }

    /**
     * Filtered Physical Bundle List (drawer & reports).
     * Pass $exportAll = true to fetch all matching rows across pagination for Excel/PDF exports.
     *
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public static function listBundles(PDO $pdo, array $filters = [], int $page = 1, int $pageSize = 25, bool $exportAll = false): array
    {
        $where = [];
        $params = [];
        $catExpr = self::bundleCategorySql('cb');

        $courtId = isset($filters['court_id']) ? (int) $filters['court_id'] : 0;
        $sectionId = isset($filters['section_id']) ? (int) $filters['section_id'] : 0;
        $tableId = isset($filters['table_id']) ? (string) $filters['table_id'] : '';
        $state = strtoupper(trim((string) ($filters['state'] ?? '')));
        $statusFilter = strtoupper(trim((string) ($filters['status'] ?? '')));
        $search = trim((string) ($filters['search'] ?? ''));

        if ($courtId < 0 || $courtId > 32767) {
            throw new InvalidArgumentException('Invalid court identifier.');
        }

        if ($sectionId > 0 && $courtId > 0) {
            // Validate section belongs to court
            $chk = $pdo->prepare('SELECT 1 FROM sections WHERE section_id = :sid AND court_id = :cid');
            $chk->execute([':sid' => $sectionId, ':cid' => $courtId]);
            if ($chk->fetchColumn() === false) {
                throw new InvalidArgumentException('Section does not belong to the selected court.');
            }
        }

        if ($sectionId > 0) {
            $where[] = 'cb.current_section_id = :sid';
            $params[':sid'] = $sectionId;
            if ($state === '') {
                $where[] = "cb.current_movement_status NOT IN ('IN_TRANSIT', 'DISPATCHED_EXTERNAL')";
            }
        } elseif ($courtId > 0) {
            $where[] = 'sec.court_id = :cid';
            $params[':cid'] = $courtId;
            if ($state === '') {
                $where[] = "cb.current_movement_status NOT IN ('IN_TRANSIT', 'DISPATCHED_EXTERNAL')";
            }
        }

        if ($tableId === 'DIRECT') {
            $where[] = 'cb.current_table_id IS NULL';
        } elseif ($tableId !== '' && ctype_digit($tableId) && (int) $tableId > 0) {
            $tidInt = (int) $tableId;
            if ($sectionId > 0) {
                $tChk = $pdo->prepare('SELECT 1 FROM section_tables WHERE table_id = :tid AND section_id = :sid');
                $tChk->execute([':tid' => $tidInt, ':sid' => $sectionId]);
                if ($tChk->fetchColumn() === false) {
                    throw new InvalidArgumentException('Work table does not belong to the selected section.');
                }
            }
            $where[] = 'cb.current_table_id = :tid';
            $params[':tid'] = $tidInt;
        }

        if (in_array($state, ['IN_SECTION_CUSTODY', 'IN_TRANSIT', 'STORED', 'EXTERNAL_DISPATCH'], true)) {
            $where[] = "({$catExpr}) = :bstate";
            $params[':bstate'] = $state;
        }

        if (in_array($statusFilter, ['RECEIVED', 'IN_TRANSIT', 'DISPATCHED_EXTERNAL', 'STORED'], true)) {
            if ($statusFilter === 'STORED') {
                $where[] = "({$catExpr}) = 'STORED'";
            } else {
                $where[] = 'cb.current_movement_status = :mstat';
                $params[':mstat'] = $statusFilter;
            }
        }

        if ($search !== '') {
            $where[] = "(LOWER(cs.temporary_case_number) LIKE LOWER(:q)
                         OR LOWER(COALESCE(cs.permanent_case_number, '')) LIKE LOWER(:q)
                         OR LOWER(cb.bundle_reference_number) LIKE LOWER(:q))";
            $params[':q'] = '%' . $search . '%';
        }

        $whereSql = count($where) > 0 ? 'WHERE ' . implode(' AND ', $where) : '';

        $cntStmt = $pdo->prepare(
            "SELECT COUNT(*)
             FROM case_bundles cb
             JOIN cases cs ON cs.case_id = cb.case_id
             LEFT JOIN sections sec ON sec.section_id = cb.current_section_id
             {$whereSql}"
        );
        $cntStmt->execute($params);
        $total = (int) $cntStmt->fetchColumn();

        $limitSql = '';
        $pageSize = self::normalizePageSize($pageSize);
        $page = max(1, $page);
        if (!$exportAll) {
            $offset = ($page - 1) * $pageSize;
            $limitSql = sprintf('LIMIT %d OFFSET %d', $pageSize, $offset);
        }

        $sql = "SELECT
                    cb.bundle_id, cb.bundle_reference_number, cb.current_movement_status, cb.storage_status,
                    cb.last_verified_at,
                    ({$catExpr}) AS tracking_category,
                    cs.case_id, cs.temporary_case_number, cs.permanent_case_number,
                    oc.court_name AS original_court_name,
                    cc.court_name AS responsible_court_name,
                    sc.court_name AS physical_court_name,
                    sec.section_name AS current_section_name,
                    tbl.table_name AS current_table_name,
                    COALESCE((SELECT COUNT(*) FROM documents d WHERE d.bundle_id = cb.bundle_id), 0) AS doc_count,
                    lm.source_label, lm.destination_label, lm.other_destination_text, lm.destination_type,
                    lm.source_court_name, lm.source_section_name,
                    lm.destination_court_name, lm.destination_section_name,
                    lm.dispatched_by, lm.dispatched_at, lm.received_at,
                    sa.room_name AS storage_room, sa.rack_label AS storage_rack,
                    sa.shelf_label AS storage_shelf, sa.position_label AS storage_position,
                    sa.position_code AS storage_position_code, sa.stored_at
                FROM case_bundles cb
                JOIN cases cs ON cs.case_id = cb.case_id
                LEFT JOIN courts oc ON oc.court_id = cs.original_court_id
                LEFT JOIN courts cc ON cc.court_id = cs.current_court_id
                LEFT JOIN sections sec ON sec.section_id = cb.current_section_id
                LEFT JOIN courts sc ON sc.court_id = sec.court_id
                LEFT JOIN section_tables tbl ON tbl.table_id = cb.current_table_id
                LEFT JOIN LATERAL (
                    SELECT
                        COALESCE(smc.court_name || ' — ', '') || COALESCE(sms.section_name, 'Common Filing') AS source_label,
                        CASE
                            WHEN m.destination_type = 'OTHER' THEN 'Other' || COALESCE(': ' || NULLIF(TRIM(m.other_destination_text), ''), '')
                            ELSE COALESCE(dmc.court_name || ' — ', '') || COALESCE(dms.section_name, 'Destination')
                        END AS destination_label,
                        m.destination_type,
                        m.other_destination_text,
                        COALESCE(smc.court_name, 'District Common Filing') AS source_court_name,
                        COALESCE(sms.section_name, 'Common Filing') AS source_section_name,
                        dmc.court_name AS destination_court_name,
                        dms.section_name AS destination_section_name,
                        COALESCE(dsf.full_name, du.username, '—') AS dispatched_by,
                        m.dispatched_at,
                        (SELECT MAX(mr.received_at) FROM movement_receipts mr WHERE mr.movement_id = m.movement_id) AS received_at
                    FROM movements m
                    LEFT JOIN staff dsf ON dsf.staff_id = m.dispatching_staff_id
                    LEFT JOIN users du ON du.user_id = m.dispatched_by_user_id
                    LEFT JOIN courts smc ON smc.court_id = m.source_court_id
                    LEFT JOIN sections sms ON sms.section_id = m.source_section_id
                    LEFT JOIN courts dmc ON dmc.court_id = m.destination_court_id
                    LEFT JOIN sections dms ON dms.section_id = m.destination_section_id
                    WHERE m.tracked_entity_id = cb.tracked_entity_id
                    ORDER BY m.movement_id DESC
                    LIMIT 1
                ) lm ON TRUE
                LEFT JOIN LATERAL (
                    SELECT rm.room_name, rk.rack_label, sh.shelf_label, loc.position_label, loc.position_code, s.stored_at
                    FROM storage_assignments s
                    JOIN storage_locations loc ON loc.location_id = s.location_id
                    JOIN storage_shelves sh ON sh.shelf_id = loc.shelf_id
                    JOIN storage_racks rk ON rk.rack_id = sh.rack_id
                    JOIN storage_rooms rm ON rm.room_id = rk.room_id
                    WHERE s.bundle_id = cb.bundle_id AND s.assignment_status = 'STORED'
                    ORDER BY s.storage_assignment_id DESC
                    LIMIT 1
                ) sa ON TRUE
                {$whereSql}
                ORDER BY cb.bundle_id DESC
                {$limitSql}";

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        $items = [];
        foreach ($stmt->fetchAll() as $r) {
            $pos = trim((string) ($r['storage_position'] ?? ''));
            if ($pos === '') {
                $pos = trim((string) ($r['storage_position_code'] ?? ''));
            }
            $storageLabel = '—';
            if (!empty($r['storage_room'])) {
                $parts = [
                    (string) $r['storage_room'],
                    (string) ($r['storage_rack'] ?? ''),
                    (string) ($r['storage_shelf'] ?? ''),
                    $pos !== '' ? $pos : 'Shared Shelf',
                ];
                $storageLabel = implode(' / ', array_filter($parts, static fn ($v) => $v !== ''));
            }
            $extText = trim((string) ($r['other_destination_text'] ?? ''));
            $extLabel = ($r['destination_type'] ?? '') === 'OTHER'
                ? ($extText !== '' ? $extText : 'Other')
                : (string) ($r['destination_label'] ?? 'Other');

            $items[] = [
                'bundle_id'                => (int) $r['bundle_id'],
                'case_id'                  => (int) $r['case_id'],
                'temporary_case_number'    => (string) $r['temporary_case_number'],
                'permanent_case_number'    => $r['permanent_case_number'] !== null ? (string) $r['permanent_case_number'] : null,
                'bundle_reference_number'  => (string) $r['bundle_reference_number'],
                'original_court_name'      => (string) ($r['original_court_name'] ?? '—'),
                'responsible_court_name'   => (string) ($r['responsible_court_name'] ?? '—'),
                'physical_court_name'      => (string) ($r['physical_court_name'] ?? 'District Common Filing'),
                'current_section_name'     => (string) ($r['current_section_name'] ?? '—'),
                'current_table_name'       => (string) ($r['current_table_name'] ?? 'Section Custody'),
                'doc_count'                => (int) $r['doc_count'],
                'movement_status'          => (string) $r['current_movement_status'],
                'storage_status'           => (string) ($r['storage_status'] ?? 'NOT_STORED'),
                'tracking_category'        => (string) $r['tracking_category'],
                'source_label'             => (string) ($r['source_label'] ?? '—'),
                'source_court_name'        => (string) ($r['source_court_name'] ?? ($r['physical_court_name'] ?? '—')),
                'source_section_name'      => (string) ($r['source_section_name'] ?? ($r['current_section_name'] ?? '—')),
                'destination_label'        => (string) ($r['destination_label'] ?? '—'),
                'destination_court_name'   => (string) ($r['destination_court_name'] ?? ''),
                'destination_section_name' => (string) ($r['destination_section_name'] ?? ''),
                'external_destination'     => $extLabel,
                'dispatched_by'            => (string) ($r['dispatched_by'] ?? '—'),
                'dispatched_at_ist'        => self::formatIst($r['dispatched_at'] ?? null),
                'received_at_ist'          => self::formatIst($r['received_at'] ?? null),
                'storage_room'             => (string) ($r['storage_room'] ?? '—'),
                'storage_rack'             => (string) ($r['storage_rack'] ?? '—'),
                'storage_shelf'            => (string) ($r['storage_shelf'] ?? '—'),
                'storage_position'         => $pos !== '' ? $pos : 'Shared Shelf',
                'storage_location_label'   => $storageLabel,
                'stored_at_ist'            => self::formatDate($r['stored_at'] ?? null),
                'last_updated_ist'         => self::formatIst($r['received_at'] ?? $r['dispatched_at'] ?? $r['last_verified_at'] ?? null),
            ];
        }

        return [
            'items'       => $items,
            'total'       => $total,
            'page'        => $exportAll ? 1 : $page,
            'page_size'   => $exportAll ? max(1, $total) : $pageSize,
            'total_pages' => $exportAll ? 1 : (int) ceil($total / $pageSize),
        ];
    }

    /**
     * Separately Held Individual Documents List (Copy Section, detached, pending reinsertion).
     *
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public static function listSeparateDocuments(PDO $pdo, array $filters = [], int $page = 1, int $pageSize = 25, bool $exportAll = false): array
    {
        $where = [
            "d.physical_presence_status IN ('DETACHED_AT_SECTION', 'RETURNED_PENDING_REINSERTION')",
            "d.current_movement_status <> 'IN_TRANSIT'",
        ];
        $params = [];

        $courtId = isset($filters['court_id']) ? (int) $filters['court_id'] : 0;
        $sectionId = isset($filters['section_id']) ? (int) $filters['section_id'] : 0;
        $tableId = isset($filters['table_id']) ? (string) $filters['table_id'] : '';
        $search = trim((string) ($filters['search'] ?? ''));

        if ($sectionId > 0) {
            $where[] = 'd.current_section_id = :sid';
            $params[':sid'] = $sectionId;
        } elseif ($courtId > 0) {
            $where[] = 'sec.court_id = :cid';
            $params[':cid'] = $courtId;
        }

        if ($tableId === 'DIRECT') {
            $where[] = 'd.current_table_id IS NULL';
        } elseif ($tableId !== '' && ctype_digit($tableId) && (int) $tableId > 0) {
            $where[] = 'd.current_table_id = :tid';
            $params[':tid'] = (int) $tableId;
        }

        if ($search !== '') {
            $where[] = "(LOWER(cs.temporary_case_number) LIKE LOWER(:q)
                         OR LOWER(COALESCE(cs.permanent_case_number, '')) LIKE LOWER(:q)
                         OR LOWER(cb.bundle_reference_number) LIKE LOWER(:q)
                         OR LOWER(d.document_title) LIKE LOWER(:q))";
            $params[':q'] = '%' . $search . '%';
        }

        $whereSql = 'WHERE ' . implode(' AND ', $where);

        $cntStmt = $pdo->prepare(
            "SELECT COUNT(*)
             FROM documents d
             JOIN case_bundles cb ON cb.bundle_id = d.bundle_id
             JOIN cases cs ON cs.case_id = d.case_id
             LEFT JOIN sections sec ON sec.section_id = d.current_section_id
             {$whereSql}"
        );
        $cntStmt->execute($params);
        $total = (int) $cntStmt->fetchColumn();

        $limitSql = '';
        $pageSize = self::normalizePageSize($pageSize);
        $page = max(1, $page);
        if (!$exportAll) {
            $offset = ($page - 1) * $pageSize;
            $limitSql = sprintf('LIMIT %d OFFSET %d', $pageSize, $offset);
        }

        $sql = "SELECT
                    d.document_id, d.document_title, d.physical_presence_status, d.current_movement_status,
                    dt.type_name AS document_type_name,
                    cs.temporary_case_number, cs.permanent_case_number,
                    cb.bundle_id, cb.bundle_reference_number,
                    COALESCE(sc.court_name, 'District Common Filing') AS current_court_name,
                    COALESCE(sec.section_name, '—') AS current_section_name,
                    COALESCE(tbl.table_name, 'No Work Table') AS current_table_name
                FROM documents d
                JOIN document_types dt ON dt.document_type_id = d.document_type_id
                JOIN case_bundles cb ON cb.bundle_id = d.bundle_id
                JOIN cases cs ON cs.case_id = d.case_id
                LEFT JOIN sections sec ON sec.section_id = d.current_section_id
                LEFT JOIN courts sc ON sc.court_id = sec.court_id
                LEFT JOIN section_tables tbl ON tbl.table_id = d.current_table_id
                {$whereSql}
                ORDER BY d.document_id DESC
                {$limitSql}";

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        $items = [];
        foreach ($stmt->fetchAll() as $r) {
            $items[] = [
                'document_id'              => (int) $r['document_id'],
                'bundle_id'                => (int) $r['bundle_id'],
                'document_title'           => (string) $r['document_title'],
                'document_type_name'       => (string) $r['document_type_name'],
                'temporary_case_number'    => (string) $r['temporary_case_number'],
                'permanent_case_number'    => $r['permanent_case_number'] !== null ? (string) $r['permanent_case_number'] : null,
                'bundle_reference_number'  => (string) $r['bundle_reference_number'],
                'current_court_name'       => (string) $r['current_court_name'],
                'current_section_name'     => (string) $r['current_section_name'],
                'current_table_name'       => (string) $r['current_table_name'],
                'physical_presence_status' => (string) $r['physical_presence_status'],
                'movement_status'          => (string) $r['current_movement_status'],
            ];
        }

        return [
            'items'       => $items,
            'total'       => $total,
            'page'        => $exportAll ? 1 : $page,
            'page_size'   => $exportAll ? max(1, $total) : $pageSize,
            'total_pages' => $exportAll ? 1 : (int) ceil($total / $pageSize),
        ];
    }

    /**
     * Read-only Individual Bundle Details (Case Info, Physical Location, Storage Info,
     * Document Summary, Document List, Movement History in IST).
     *
     * @return array<string, mixed>
     */
    public static function getBundleDetails(PDO $pdo, int $bundleId): array
    {
        $stmt = $pdo->prepare(
            "SELECT
                cb.bundle_id, cb.tracked_entity_id, cb.bundle_reference_number, cb.bundle_registration_date,
                cb.current_movement_status, cb.storage_status, cb.last_verified_at,
                cs.case_id, cs.temporary_case_number, cs.permanent_case_number, cs.case_type, cs.filing_date,
                oc.court_name AS original_court_name,
                cc.court_name AS responsible_court_name,
                COALESCE(pc.court_name, 'District Common Filing') AS physical_court_name,
                COALESCE(sec.section_name, '—') AS current_section_name,
                COALESCE(tbl.table_name, 'No Work Table') AS current_table_name
             FROM case_bundles cb
             JOIN cases cs ON cs.case_id = cb.case_id
             LEFT JOIN courts oc ON oc.court_id = cs.original_court_id
             LEFT JOIN courts cc ON cc.court_id = cs.current_court_id
             LEFT JOIN sections sec ON sec.section_id = cb.current_section_id
             LEFT JOIN courts pc ON pc.court_id = sec.court_id
             LEFT JOIN section_tables tbl ON tbl.table_id = cb.current_table_id
             WHERE cb.bundle_id = :bid
             LIMIT 1"
        );
        $stmt->execute([':bid' => $bundleId]);
        $bundle = $stmt->fetch();
        if ($bundle === false) {
            throw new InvalidArgumentException('Physical case bundle not found.');
        }

        // Latest storage assignment (if actively stored)
        $stStmt = $pdo->prepare(
            "SELECT rm.room_name, rk.rack_label, sh.shelf_label, loc.position_label, loc.position_code, sa.stored_at
             FROM storage_assignments sa
             JOIN storage_locations loc ON loc.location_id = sa.location_id
             JOIN storage_shelves sh ON sh.shelf_id = loc.shelf_id
             JOIN storage_racks rk ON rk.rack_id = sh.rack_id
             JOIN storage_rooms rm ON rm.room_id = rk.room_id
             WHERE sa.bundle_id = :bid AND sa.assignment_status = 'STORED'
             LIMIT 1"
        );
        $stStmt->execute([':bid' => $bundleId]);
        $storage = $stStmt->fetch() ?: null;

        // Individual Documents inside/linked to this bundle
        $dStmt = $pdo->prepare(
            "SELECT d.document_id, d.document_title, d.physical_presence_status, d.current_movement_status,
                    dt.type_name AS document_type_name,
                    COALESCE(sc.court_name, 'District Common Filing') AS doc_court_name,
                    COALESCE(sec.section_name, '—') AS doc_section_name,
                    COALESCE(tbl.table_name, 'No Work Table') AS doc_table_name
             FROM documents d
             JOIN document_types dt ON dt.document_type_id = d.document_type_id
             LEFT JOIN sections sec ON sec.section_id = d.current_section_id
             LEFT JOIN courts sc ON sc.court_id = sec.court_id
             LEFT JOIN section_tables tbl ON tbl.table_id = d.current_table_id
             WHERE d.bundle_id = :bid
             ORDER BY d.bundle_order_index ASC, d.document_id ASC"
        );
        $dStmt->execute([':bid' => $bundleId]);
        $docs = [];
        $summary = [
            'total_registered'    => 0,
            'present_in_bundle'   => 0,
            'separately_issued'   => 0,
            'pending_reinsertion' => 0,
        ];
        foreach ($dStmt->fetchAll() as $d) {
            $summary['total_registered']++;
            $pStatus = (string) $d['physical_presence_status'];
            if (in_array($pStatus, ['IN_BUNDLE', 'RETURNED_TO_BUNDLE'], true)) {
                $summary['present_in_bundle']++;
            } elseif (in_array($pStatus, ['DETACHED_AT_SECTION', 'DETACHED_IN_TRANSIT'], true)) {
                $summary['separately_issued']++;
            } elseif ($pStatus === 'RETURNED_PENDING_REINSERTION') {
                $summary['pending_reinsertion']++;
            }
            $docs[] = [
                'document_id'              => (int) $d['document_id'],
                'document_title'           => (string) $d['document_title'],
                'document_type_name'       => (string) $d['document_type_name'],
                'physical_presence_status' => $pStatus,
                'movement_status'          => (string) $d['current_movement_status'],
                'location_label'           => $d['doc_court_name'] . ' — ' . $d['doc_section_name'] . ($d['doc_table_name'] !== 'No Work Table' ? ' (' . $d['doc_table_name'] . ')' : ''),
            ];
        }

        // Chronological movement history for this bundle
        $mStmt = $pdo->prepare(
            "SELECT
                m.movement_id, m.movement_status_code, m.destination_type, m.other_destination_text,
                m.dispatch_remarks, m.dispatched_at,
                m.source_court_id, m.destination_court_id,
                COALESCE(ds.full_name, du.username, '—') AS dispatched_by,
                COALESCE(sc.court_name, 'District Common Filing') AS source_court_name,
                COALESCE(ss.section_name, 'Common Filing') AS source_section_name,
                COALESCE(stbl.table_name, '') AS source_table_name,
                COALESCE(dc.court_name, '') AS destination_court_name,
                COALESCE(dsec.section_name, '') AS destination_section_name,
                COALESCE(dtbl.table_name, '') AS destination_table_name,
                COALESCE(sc.court_name || ' — ', '') || COALESCE(ss.section_name, 'Common Filing') AS source_label,
                CASE
                    WHEN m.destination_type = 'OTHER' THEN 'Other' || COALESCE(': ' || NULLIF(TRIM(m.other_destination_text), ''), '')
                    ELSE COALESCE(dc.court_name || ' — ', '') || COALESCE(dsec.section_name, 'Destination')
                END AS destination_label,
                mr.received_at,
                COALESCE(rs.full_name, ru.username, '—') AS received_by
             FROM movements m
             LEFT JOIN staff ds ON ds.staff_id = m.dispatching_staff_id
             LEFT JOIN users du ON du.user_id = m.dispatched_by_user_id
             LEFT JOIN courts sc ON sc.court_id = m.source_court_id
             LEFT JOIN sections ss ON ss.section_id = m.source_section_id
             LEFT JOIN section_tables stbl ON stbl.table_id = m.source_table_id
             LEFT JOIN courts dc ON dc.court_id = m.destination_court_id
             LEFT JOIN sections dsec ON dsec.section_id = m.destination_section_id
             LEFT JOIN section_tables dtbl ON dtbl.table_id = m.destination_table_id
             LEFT JOIN movement_receipts mr ON mr.movement_id = m.movement_id
             LEFT JOIN staff rs ON rs.staff_id = mr.receiving_staff_id
             LEFT JOIN users ru ON ru.user_id = mr.acknowledged_by_user_id
             WHERE m.tracked_entity_id = :teid
             ORDER BY m.movement_id DESC"
        );
        $mStmt->execute([':teid' => (int) $bundle['tracked_entity_id']]);
        $movements = [];
        $lastReceipt = null;
        foreach ($mStmt->fetchAll() as $m) {
            if ($lastReceipt === null && !empty($m['received_at'])) {
                $lastReceipt = [
                    'received_at_ist' => self::formatIst((string) $m['received_at']),
                    'received_by'     => (string) $m['received_by'],
                ];
            }
            $isInterCourt = $m['source_court_id'] !== null && $m['destination_court_id'] !== null
                && (int) $m['source_court_id'] !== (int) $m['destination_court_id'];
            $movements[] = [
                'movement_id'              => (int) $m['movement_id'],
                'source_label'             => (string) $m['source_label'],
                'destination_label'        => (string) $m['destination_label'],
                'source_court_name'        => (string) $m['source_court_name'],
                'source_section_name'      => (string) $m['source_section_name'],
                'source_table_name'        => (string) $m['source_table_name'],
                'destination_court_name'   => (string) $m['destination_court_name'],
                'destination_section_name' => (string) $m['destination_section_name'],
                'destination_table_name'   => (string) $m['destination_table_name'],
                'destination_type'         => (string) ($m['destination_type'] ?? ''),
                'is_inter_court_transfer'  => $isInterCourt,
                'remarks'                  => trim((string) ($m['dispatch_remarks'] ?? '')),
                'dispatched_by'            => (string) $m['dispatched_by'],
                'dispatched_at_ist'        => self::formatIst((string) $m['dispatched_at']),
                'received_by'              => !empty($m['received_at']) ? (string) $m['received_by'] : '—',
                'received_at_ist'          => !empty($m['received_at']) ? self::formatIst((string) $m['received_at']) : 'Pending',
                'status'                   => (string) $m['movement_status_code'],
            ];
        }

        return [
            'case' => [
                'case_id'                 => (int) $bundle['case_id'],
                'bundle_id'               => (int) $bundle['bundle_id'],
                'temporary_case_number'   => (string) $bundle['temporary_case_number'],
                'permanent_case_number'   => $bundle['permanent_case_number'] !== null ? (string) $bundle['permanent_case_number'] : null,
                'bundle_reference_number' => (string) $bundle['bundle_reference_number'],
                'case_type'               => (string) ($bundle['case_type'] ?? '—'),
                'registration_date'       => self::formatDate((string) ($bundle['bundle_registration_date'] ?? $bundle['filing_date'] ?? '')),
                'original_court_name'     => (string) ($bundle['original_court_name'] ?? '—'),
                'responsible_court_name'  => (string) ($bundle['responsible_court_name'] ?? '—'),
            ],
            'location' => [
                'physical_court_name'  => (string) $bundle['physical_court_name'],
                'current_section_name' => (string) $bundle['current_section_name'],
                'current_table_name'   => (string) $bundle['current_table_name'],
                'movement_status'      => (string) $bundle['current_movement_status'],
                'storage_status'       => (string) ($bundle['storage_status'] ?? 'NOT_STORED'),
                'last_receipt_ist'     => $lastReceipt['received_at_ist'] ?? self::formatIst($bundle['last_verified_at'] !== null ? (string) $bundle['last_verified_at'] : null),
                'received_by'          => $lastReceipt['received_by'] ?? '—',
                'latest_source'        => $movements[0]['source_label'] ?? '—',
                'latest_destination'   => $movements[0]['destination_label'] ?? '—',
                'latest_dispatched_by' => $movements[0]['dispatched_by'] ?? '—',
                'latest_dispatched_at' => $movements[0]['dispatched_at_ist'] ?? '—',
                'storage'              => $storage ? [
                    'room'          => (string) $storage['room_name'],
                    'rack'          => (string) $storage['rack_label'],
                    'shelf'         => (string) $storage['shelf_label'],
                    'position'      => (string) ($storage['position_label'] ?: $storage['position_code'] ?: 'Shared Shelf'),
                    'stored_at_ist' => self::formatDate(isset($storage['stored_at']) ? (string) $storage['stored_at'] : null),
                ] : null,
            ],
            'document_summary' => $summary,
            'documents'        => $docs,
            'movements'        => $movements,
        ];
    }
}

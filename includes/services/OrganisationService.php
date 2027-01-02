<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Organisation Management Service
 * Manages Courts, Court Sections, Physical Work Tables, and the Single District Common Filing Section.
 */

if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(403);
    exit('Access denied.');
}

final class OrganisationService
{
    public const MAX_COURTS = 33;

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function listCourts(PDO $pdo, string $search = '', string $status = ''): array
    {
        $where = [];
        $params = [];

        if ($search !== '') {
            $where[] = '(c.court_code ILIKE :search OR c.court_name ILIKE :search)';
            $params[':search'] = '%' . $search . '%';
        }
        if ($status === 'active') {
            $where[] = 'c.is_active = TRUE';
        } elseif ($status === 'inactive') {
            $where[] = 'c.is_active = FALSE';
        }

        $whereSql = count($where) > 0 ? 'WHERE ' . implode(' AND ', $where) : '';

        $stmt = $pdo->prepare(
            "SELECT c.court_id, c.court_code, c.court_name, c.display_order,
                    c.is_active, c.created_at, c.updated_at,
                    COUNT(DISTINCT s.section_id) AS section_count,
                    COUNT(DISTINCT st.table_id) AS table_count,
                    COUNT(DISTINCT ua.assignment_id) FILTER (WHERE ua.is_active = TRUE) AS active_assignments
             FROM courts c
             LEFT JOIN sections s ON s.court_id = c.court_id
             LEFT JOIN section_tables st ON st.court_id = c.court_id
             LEFT JOIN user_assignments ua ON ua.court_id = c.court_id
             $whereSql
             GROUP BY c.court_id
             ORDER BY c.display_order ASC, c.court_name ASC"
        );
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    /**
     * District-wide court summary statistics (always unfiltered).
     * Capacity matches the authoritative server-side createCourt()/setCourtActive() rule.
     *
     * @return array<string, int>
     */
    public static function getCourtStats(PDO $pdo): array
    {
        $row = $pdo->query(
            'SELECT
                COUNT(*)::INT AS total_courts,
                COUNT(*) FILTER (WHERE is_active = TRUE)::INT AS active_courts,
                COUNT(*) FILTER (WHERE is_active = FALSE)::INT AS inactive_courts
             FROM courts'
        )->fetch();

        $total = (int) ($row['total_courts'] ?? 0);
        $active = (int) ($row['active_courts'] ?? 0);
        $inactive = (int) ($row['inactive_courts'] ?? 0);

        return [
            'total_courts'       => $total,
            'active_courts'      => $active,
            'inactive_courts'    => $inactive,
            'max_courts'         => self::MAX_COURTS,
            'remaining_capacity' => max(0, self::MAX_COURTS - $active),
        ];
    }

    /**
     * Filtered, allowlisted-sorted, paginated Court Directory with non-multiplying counts.
     * Excludes district-level Common Filing Section (court_id IS NULL) from court section counts.
     *
     * @return array<string, mixed>
     */
    public static function listCourtsDirectory(
        PDO $pdo,
        string $search = '',
        string $status = '',
        string $sort = 'name_asc',
        int $page = 1,
        int $pageSize = 10
    ): array {
        $where = [];
        $params = [];

        $search = trim($search);
        if ($search !== '') {
            $where[] = '(c.court_code ILIKE :search OR c.court_name ILIKE :search)';
            $params[':search'] = '%' . $search . '%';
        }
        if ($status === 'active') {
            $where[] = 'c.is_active = TRUE';
        } elseif ($status === 'inactive') {
            $where[] = 'c.is_active = FALSE';
        }

        $whereSql = count($where) > 0 ? 'WHERE ' . implode(' AND ', $where) : '';

        $sortMap = [
            'name_asc'  => 'LOWER(c.court_name) ASC, c.court_id ASC',
            'name_desc' => 'LOWER(c.court_name) DESC, c.court_id DESC',
            'code_asc'  => 'LOWER(c.court_code) ASC, c.court_id ASC',
            'order_asc' => 'c.display_order ASC, LOWER(c.court_name) ASC',
        ];
        if (!isset($sortMap[$sort])) {
            $sort = 'name_asc';
        }
        $orderSql = $sortMap[$sort];

        $allowedPageSizes = [10, 20, 33];
        if (!in_array($pageSize, $allowedPageSizes, true)) {
            $pageSize = 10;
        }
        $page = max(1, $page);

        $cntStmt = $pdo->prepare("SELECT COUNT(*)::INT FROM courts c $whereSql");
        $cntStmt->execute($params);
        $total = (int) $cntStmt->fetchColumn();

        $totalPages = max(1, (int) ceil($total / $pageSize));
        if ($page > $totalPages) {
            $page = $totalPages;
        }
        $offset = ($page - 1) * $pageSize;

        $sql = "SELECT
                    c.court_id, c.court_code, c.court_name,
                    c.display_order, c.is_active, c.created_at, c.updated_at,
                    COALESCE((SELECT COUNT(*) FROM sections s WHERE s.court_id = c.court_id), 0)::INT AS section_count,
                    COALESCE((SELECT COUNT(*) FROM sections s WHERE s.court_id = c.court_id AND s.is_active = TRUE), 0)::INT AS active_sections,
                    COALESCE((SELECT COUNT(*) FROM section_tables st WHERE st.court_id = c.court_id), 0)::INT AS table_count,
                    COALESCE((SELECT COUNT(DISTINCT ua.user_id) FROM user_assignments ua WHERE ua.court_id = c.court_id AND ua.is_active = TRUE), 0)::INT AS assigned_staff,
                    COALESCE((SELECT COUNT(*) FROM user_assignments ua WHERE ua.court_id = c.court_id AND ua.is_active = TRUE), 0)::INT AS active_assignments,
                    COALESCE((SELECT COUNT(DISTINCT cs.case_id) FROM cases cs WHERE cs.current_court_id = c.court_id), 0)::INT AS total_cases,
                    COALESCE((
                        SELECT COUNT(DISTINCT cb.bundle_id)
                        FROM case_bundles cb
                        JOIN sections sec ON sec.section_id = cb.current_section_id
                        WHERE sec.court_id = c.court_id
                          AND cb.current_movement_status NOT IN ('IN_TRANSIT', 'DISPATCHED_EXTERNAL')
                    ), 0)::INT AS bundles_in_custody,
                    COALESCE((
                        SELECT COUNT(DISTINCT d.document_id)
                        FROM documents d
                        JOIN sections sec ON sec.section_id = d.current_section_id
                        WHERE sec.court_id = c.court_id
                          AND d.physical_presence_status IN ('DETACHED_AT_SECTION', 'RETURNED_PENDING_REINSERTION')
                          AND d.current_movement_status <> 'IN_TRANSIT'
                    ), 0)::INT AS separate_documents
                FROM courts c
                $whereSql
                ORDER BY $orderSql
                LIMIT :lim OFFSET :off";

        $stmt = $pdo->prepare($sql);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        $stmt->bindValue(':lim', $pageSize, PDO::PARAM_INT);
        $stmt->bindValue(':off', $offset, PDO::PARAM_INT);
        $stmt->execute();

        return [
            'items'       => $stmt->fetchAll(),
            'total'       => $total,
            'page'        => $page,
            'page_size'   => $pageSize,
            'total_pages' => $totalPages,
            'sort'        => $sort,
        ];
    }

    /**
     * Read-only Court Details payload including metadata, summary stats, and section-wise custody breakdown.
     *
     * @return array<string, mixed>|null
     */
    public static function getCourtDetailsData(PDO $pdo, int $courtId): ?array
    {
        if ($courtId < 1 || $courtId > 32767) {
            return null;
        }
        $court = self::getCourt($pdo, $courtId);
        if ($court === null) {
            return null;
        }

        $statsStmt = $pdo->prepare(
            "SELECT
                COALESCE((SELECT COUNT(*) FROM sections s WHERE s.court_id = :id), 0)::INT AS section_count,
                COALESCE((SELECT COUNT(*) FROM sections s WHERE s.court_id = :id AND s.is_active = TRUE), 0)::INT AS active_sections,
                COALESCE((SELECT COUNT(*) FROM section_tables st WHERE st.court_id = :id), 0)::INT AS table_count,
                COALESCE((SELECT COUNT(DISTINCT ua.user_id) FROM user_assignments ua WHERE ua.court_id = :id AND ua.is_active = TRUE), 0)::INT AS assigned_staff,
                COALESCE((SELECT COUNT(DISTINCT cs.case_id) FROM cases cs WHERE cs.current_court_id = :id), 0)::INT AS total_cases,
                COALESCE((
                    SELECT COUNT(DISTINCT cb.bundle_id)
                    FROM case_bundles cb
                    JOIN sections sec ON sec.section_id = cb.current_section_id
                    WHERE sec.court_id = :id
                      AND cb.current_movement_status NOT IN ('IN_TRANSIT', 'DISPATCHED_EXTERNAL')
                ), 0)::INT AS bundles_in_custody,
                COALESCE((
                    SELECT COUNT(DISTINCT d.document_id)
                    FROM documents d
                    JOIN sections sec ON sec.section_id = d.current_section_id
                    WHERE sec.court_id = :id
                      AND d.physical_presence_status IN ('DETACHED_AT_SECTION', 'RETURNED_PENDING_REINSERTION')
                      AND d.current_movement_status <> 'IN_TRANSIT'
                ), 0)::INT AS separate_documents"
        );
        $statsStmt->execute([':id' => $courtId]);
        $stats = $statsStmt->fetch() ?: [];

        $secStmt = $pdo->prepare(
            "SELECT
                s.section_id, s.section_code, s.section_name, s.is_active,
                COALESCE((SELECT COUNT(*) FROM section_tables t WHERE t.section_id = s.section_id), 0)::INT AS table_count,
                COALESCE((SELECT COUNT(DISTINCT ua.user_id) FROM user_assignments ua WHERE ua.section_id = s.section_id AND ua.is_active = TRUE), 0)::INT AS assigned_staff,
                COALESCE((
                    SELECT COUNT(DISTINCT cb.bundle_id)
                    FROM case_bundles cb
                    WHERE cb.current_section_id = s.section_id
                      AND cb.current_movement_status NOT IN ('IN_TRANSIT', 'DISPATCHED_EXTERNAL')
                ), 0)::INT AS current_bundles,
                COALESCE((
                    SELECT COUNT(DISTINCT d.document_id)
                    FROM documents d
                    WHERE d.current_section_id = s.section_id
                      AND d.physical_presence_status IN ('DETACHED_AT_SECTION', 'RETURNED_PENDING_REINSERTION')
                      AND d.current_movement_status <> 'IN_TRANSIT'
                ), 0)::INT AS separate_documents
             FROM sections s
             WHERE s.court_id = :id
             ORDER BY s.section_name ASC"
        );
        $secStmt->execute([':id' => $courtId]);

        $fmtDate = static function (?string $ts): string {
            if ($ts === null || trim($ts) === '') {
                return '—';
            }
            try {
                return (new DateTimeImmutable($ts))->setTimezone(new DateTimeZone('Asia/Kolkata'))->format('d M Y, h:i A') . ' IST';
            } catch (Throwable) {
                return substr($ts, 0, 10);
            }
        };

        return [
            'court' => [
                'court_id'       => (int) $court['court_id'],
                'court_code'     => (string) $court['court_code'],
                'court_name'     => (string) $court['court_name'],
                'display_order'  => (int) $court['display_order'],
                'is_active'      => (bool) $court['is_active'],
                'created_at_ist' => $fmtDate(isset($court['created_at']) ? (string) $court['created_at'] : null),
                'updated_at_ist' => $fmtDate(isset($court['updated_at']) ? (string) $court['updated_at'] : null),
            ],
            'stats' => [
                'section_count'      => (int) ($stats['section_count'] ?? 0),
                'active_sections'    => (int) ($stats['active_sections'] ?? 0),
                'table_count'        => (int) ($stats['table_count'] ?? 0),
                'assigned_staff'     => (int) ($stats['assigned_staff'] ?? 0),
                'total_cases'        => (int) ($stats['total_cases'] ?? 0),
                'bundles_in_custody' => (int) ($stats['bundles_in_custody'] ?? 0),
                'separate_documents' => (int) ($stats['separate_documents'] ?? 0),
            ],
            'sections' => $secStmt->fetchAll(),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function getCourt(PDO $pdo, int $courtId): ?array
    {
        $stmt = $pdo->prepare('SELECT * FROM courts WHERE court_id = :id LIMIT 1');
        $stmt->execute([':id' => $courtId]);
        $row = $stmt->fetch();
        return $row !== false ? $row : null;
    }

    /**
     * Suggest a readable, unique court code from the official court name (e.g. SLM-FMY-001).
     * Never depends on legacy court_category and never overwrites existing records.
     */
    public static function suggestCourtCode(PDO $pdo, string $courtName): string
    {
        $clean = strtoupper((string) preg_replace('/[^A-Za-z0-9\s]+/', ' ', trim($courtName)));
        $tokens = array_values(array_filter(preg_split('/\s+/', $clean) ?: [], static fn (string $t): bool => $t !== ''));

        $stopWords = ['SALEM', 'THE', 'OF', 'AND', 'FOR', 'AT', 'IN', 'COURT', 'COURTS', 'NO'];
        $meaningful = array_values(array_filter($tokens, static fn (string $t): bool => !in_array($t, $stopWords, true)));

        $dict = [
            'FAMILY'     => 'FMY',
            'DISTRICT'   => 'DCT',
            'CIVIL'      => 'CVL',
            'CRIMINAL'   => 'CRM',
            'SESSIONS'   => 'SES',
            'MAGISTRATE' => 'MAG',
            'JUDICIAL'   => 'JUD',
            'PRINCIPAL'  => 'PRN',
            'ADDITIONAL' => 'ADD',
            'SUB'        => 'SUB',
            'SUBORDINATE'=> 'SUB',
            'LABOUR'     => 'LAB',
            'COMMERCIAL' => 'COM',
            'SPECIAL'    => 'SPL',
            'FAST'       => 'FST',
            'MAHILA'     => 'MHL',
            'MUNSIF'     => 'MNS',
            'CHIEF'      => 'CHF',
            'MOTOR'      => 'MCT',
            'ACCIDENT'   => 'ACC',
            'CLAIMS'     => 'CLM',
            'CONSUMER'   => 'CNS',
            'METROPOLITAN' => 'MTP',
        ];

        $abbr = '';
        foreach ($meaningful as $word) {
            if (isset($dict[$word])) {
                $abbr = $dict[$word];
                break;
            }
        }
        if ($abbr === '') {
            $basis = $meaningful[0] ?? ($tokens[0] ?? 'CRT');
            $cons = (string) preg_replace('/[AEIOU]/', '', $basis);
            $abbr = substr(strlen($cons) >= 3 ? $cons : $basis, 0, 3);
            $abbr = str_pad(strtoupper($abbr), 3, 'X');
        }

        $prefix = 'SLM-' . $abbr . '-';
        $stmt = $pdo->prepare('SELECT court_code FROM courts WHERE court_code LIKE :pfx');
        $stmt->execute([':pfx' => $prefix . '%']);
        $usedNums = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $existing) {
            if (preg_match('/^' . preg_quote($prefix, '/') . '(\d{3})$/', (string) $existing, $m)) {
                $usedNums[(int) $m[1]] = true;
            }
        }
        $seq = 1;
        while (isset($usedNums[$seq])) {
            $seq++;
        }
        return $prefix . str_pad((string) $seq, 3, '0', STR_PAD_LEFT);
    }

    /**
     * Compute next valid display_order (1..100) safely inside an active transaction.
     */
    private static function nextDisplayOrder(PDO $pdo): int
    {
        $max = (int) $pdo->query('SELECT COALESCE(MAX(display_order), 0) FROM courts')->fetchColumn();
        if ($max < 100) {
            return $max + 1;
        }
        $used = array_flip(array_map('intval', $pdo->query('SELECT display_order FROM courts')->fetchAll(PDO::FETCH_COLUMN)));
        for ($i = 1; $i <= 100; $i++) {
            if (!isset($used[$i])) {
                return $i;
            }
        }
        throw new RuntimeException('No available display order slots remain (1–100).');
    }

    public static function createCourt(PDO $pdo, array $input, int $actorUserId, ?string $ip): int
    {
        $courtName = Validator::requireNonEmpty($input['court_name'] ?? '', 'Court Name', 150);
        $rawCode = trim((string) ($input['court_code'] ?? ''));

        $pdo->beginTransaction();
        try {
            // Serialize concurrent court creation for capacity & automatic display_order integrity
            $pdo->exec('LOCK TABLE courts IN SHARE ROW EXCLUSIVE MODE');

            $totalCourts = (int) $pdo->query('SELECT COUNT(*) FROM courts WHERE is_active = TRUE')->fetchColumn();
            if ($totalCourts >= self::MAX_COURTS) {
                throw new RuntimeException(sprintf('Maximum active court limit (%d) reached.', self::MAX_COURTS));
            }

            $courtCode = $rawCode !== ''
                ? Validator::validateCode($rawCode, 'Court Code', 30)
                : self::suggestCourtCode($pdo, $courtName);

            $dup = $pdo->prepare('SELECT 1 FROM courts WHERE court_code = :code OR LOWER(court_name) = LOWER(:name) LIMIT 1');
            $dup->execute([':code' => $courtCode, ':name' => $courtName]);
            if ($dup->fetchColumn() !== false) {
                throw new RuntimeException('A court with this code or name already exists.');
            }

            $displayOrder = self::nextDisplayOrder($pdo);

            $stmt = $pdo->prepare(
                'INSERT INTO courts (court_code, court_name, display_order, is_active)
                 VALUES (:code, :name, :ord, TRUE)
                 RETURNING court_id'
            );
            $stmt->execute([
                ':code' => $courtCode,
                ':name' => $courtName,
                ':ord'  => $displayOrder,
            ]);
            $courtId = (int) $stmt->fetchColumn();

            AuditService::log(
                $pdo,
                $actorUserId,
                'ORGANISATION',
                'COURT_CREATED',
                'courts',
                (string) $courtId,
                null,
                [
                    'scope'         => 'COURT:' . $courtCode,
                    'court_code'    => $courtCode,
                    'court_name'    => $courtName,
                    'display_order' => $displayOrder,
                    'result'        => 'SUCCESS',
                ],
                $ip
            );

            $pdo->commit();
            return $courtId;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public static function updateCourt(PDO $pdo, int $courtId, array $input, int $actorUserId, ?string $ip): void
    {
        $courtCode = Validator::validateCode($input['court_code'] ?? '', 'Court Code', 30);
        $courtName = Validator::requireNonEmpty($input['court_name'] ?? '', 'Court Name', 150);

        $pdo->beginTransaction();
        try {
            $before = self::getCourt($pdo, $courtId);
            if ($before === null) {
                throw new RuntimeException('Selected court does not exist.');
            }

            $dup = $pdo->prepare(
                'SELECT 1 FROM courts
                 WHERE (court_code = :code OR LOWER(court_name) = LOWER(:name))
                   AND court_id <> :id
                 LIMIT 1'
            );
            $dup->execute([':code' => $courtCode, ':name' => $courtName, ':id' => $courtId]);
            if ($dup->fetchColumn() !== false) {
                throw new RuntimeException('Another court with this code or name already exists.');
            }

            // Preserve existing display_order without reordering
            $pdo->prepare(
                'UPDATE courts
                 SET court_code = :code, court_name = :name
                 WHERE court_id = :id'
            )->execute([
                ':code' => $courtCode,
                ':name' => $courtName,
                ':id'   => $courtId,
            ]);

            AuditService::log(
                $pdo,
                $actorUserId,
                'ORGANISATION',
                'COURT_UPDATED',
                'courts',
                (string) $courtId,
                [
                    'court_code' => $before['court_code'],
                    'court_name' => $before['court_name'],
                ],
                [
                    'scope'      => 'COURT:' . $courtCode,
                    'court_code' => $courtCode,
                    'court_name' => $courtName,
                    'result'     => 'SUCCESS',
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

    public static function setCourtActive(PDO $pdo, int $courtId, bool $active, int $actorUserId, ?string $ip): void
    {
        $pdo->beginTransaction();
        try {
            $before = self::getCourt($pdo, $courtId);
            if ($before === null) {
                throw new RuntimeException('Selected court does not exist.');
            }

            if ($active && !(bool) $before['is_active']) {
                $parentSec = self::getSection($pdo, (int) $before['section_id']);
                if ($parentSec === null || !(bool) $parentSec['is_active']) {
                    throw new RuntimeException('Cannot activate work table while its parent section is inactive.');
                }
                if ($parentSec['scope_level'] === 'COURT' && $parentSec['court_id'] !== null) {
                    $parentCourt = self::getCourt($pdo, (int) $parentSec['court_id']);
                    if ($parentCourt === null || !(bool) $parentCourt['is_active']) {
                        throw new RuntimeException('Cannot activate work table while its parent court is inactive.');
                    }
                }
            }

            if (!$active) {
                $activeSec = $pdo->prepare('SELECT COUNT(*) FROM sections WHERE court_id = :id AND is_active = TRUE');
                $activeSec->execute([':id' => $courtId]);
                $activeAssign = $pdo->prepare('SELECT COUNT(*) FROM user_assignments WHERE court_id = :id AND is_active = TRUE');
                $activeAssign->execute([':id' => $courtId]);

                if ((int) $activeSec->fetchColumn() > 0 || (int) $activeAssign->fetchColumn() > 0) {
                    throw new RuntimeException(
                        'Cannot deactivate court while active sections or active user assignments exist. Deactivate or reassign them first.'
                    );
                }
            }

            $stmt = $pdo->prepare('UPDATE courts SET is_active = :active WHERE court_id = :id');
            $stmt->bindValue(':active', $active, PDO::PARAM_BOOL);
            $stmt->bindValue(':id', $courtId, PDO::PARAM_INT);
            $stmt->execute();

            AuditService::log(
                $pdo,
                $actorUserId,
                'ORGANISATION',
                $active ? 'COURT_ACTIVATED' : 'COURT_DEACTIVATED',
                'courts',
                (string) $courtId,
                ['is_active' => (bool) $before['is_active']],
                ['scope' => 'COURT:' . $before['court_code'], 'is_active' => $active, 'result' => 'SUCCESS'],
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
    public static function listCourtSectionTypes(PDO $pdo): array
    {
        return $pdo->query(
            "SELECT section_type_id, type_code, type_name, is_central_hub, description
             FROM section_types
             WHERE scope_level = 'COURT' AND is_active = TRUE
             ORDER BY type_name ASC"
        )->fetchAll();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function listSections(
        PDO $pdo,
        ?int $courtId = null,
        string $search = '',
        string $status = '',
        bool $courtScopedOnly = true
    ): array {
        $where = [];
        $params = [];

        if ($courtScopedOnly) {
            $where[] = "s.scope_level = 'COURT'";
        }
        if ($courtId !== null) {
            $where[] = 's.court_id = :cid';
            $params[':cid'] = $courtId;
        }
        if ($search !== '') {
            $where[] = '(s.section_code ILIKE :search OR s.section_name ILIKE :search OR st.type_name ILIKE :search OR COALESCE(c.court_name, \'\') ILIKE :search)';
            $params[':search'] = '%' . $search . '%';
        }
        if ($status === 'active') {
            $where[] = 's.is_active = TRUE';
        } elseif ($status === 'inactive') {
            $where[] = 's.is_active = FALSE';
        }

        $whereSql = count($where) > 0 ? 'WHERE ' . implode(' AND ', $where) : '';

        $stmt = $pdo->prepare(
            "SELECT s.section_id, s.section_type_id, s.court_id, s.section_code, s.section_name,
                    s.scope_level, s.is_active, s.created_at, s.updated_at,
                    st.type_code, st.type_name,
                    c.court_code, c.court_name,
                    COUNT(DISTINCT tbl.table_id) AS table_count,
                    COUNT(DISTINCT ua.assignment_id) FILTER (WHERE ua.is_active = TRUE) AS active_assignments
             FROM sections s
             JOIN section_types st ON st.section_type_id = s.section_type_id
             LEFT JOIN courts c ON c.court_id = s.court_id
             LEFT JOIN section_tables tbl ON tbl.section_id = s.section_id
             LEFT JOIN user_assignments ua ON ua.section_id = s.section_id
             $whereSql
             GROUP BY s.section_id, st.type_code, st.type_name, c.court_code, c.court_name, c.display_order
             ORDER BY COALESCE(c.display_order, 0) ASC, s.section_name ASC"
        );
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    /**
     * Court-specific section overview statistics (excludes district-level Common Filing).
     * When $courtId is supplied, scopes all 4 cards to that court.
     *
     * @return array<string, int>
     */
    public static function getSectionStats(PDO $pdo, ?int $courtId = null): array
    {
        $where = ["s.scope_level = 'COURT'"];
        $params = [];
        if ($courtId !== null && $courtId > 0) {
            $where[] = 's.court_id = :cid';
            $params[':cid'] = $courtId;
        }
        $whereSql = 'WHERE ' . implode(' AND ', $where);

        $stmt = $pdo->prepare(
            "SELECT
                COUNT(*)::INT AS total_sections,
                COUNT(*) FILTER (WHERE s.is_active = TRUE)::INT AS active_sections,
                COUNT(*) FILTER (WHERE s.is_active = FALSE)::INT AS inactive_sections,
                COALESCE((
                    SELECT COUNT(*)
                    FROM section_tables t
                    JOIN sections sx ON sx.section_id = t.section_id
                    WHERE sx.scope_level = 'COURT'" . ($courtId !== null && $courtId > 0 ? ' AND sx.court_id = :cid2' : '') . "
                ), 0)::INT AS work_tables
             FROM sections s
             $whereSql"
        );
        if ($courtId !== null && $courtId > 0) {
            $params[':cid2'] = $courtId;
        }
        $stmt->execute($params);
        $row = $stmt->fetch() ?: [];

        return [
            'total_sections'    => (int) ($row['total_sections'] ?? 0),
            'active_sections'   => (int) ($row['active_sections'] ?? 0),
            'inactive_sections' => (int) ($row['inactive_sections'] ?? 0),
            'work_tables'       => (int) ($row['work_tables'] ?? 0),
        ];
    }

    /**
     * Filtered, allowlisted-sorted, paginated Section Directory (excludes Common Filing).
     * Uses identical custody predicates as DistrictMonitoringService with zero row multiplication.
     *
     * @return array<string, mixed>
     */
    public static function listSectionsDirectory(
        PDO $pdo,
        ?int $courtId = null,
        ?int $sectionTypeId = null,
        string $search = '',
        string $status = '',
        string $sort = 'name_asc',
        int $page = 1,
        int $pageSize = 10
    ): array {
        $where = ["s.scope_level = 'COURT'"];
        $params = [];

        if ($courtId !== null && $courtId > 0) {
            $where[] = 's.court_id = :cid';
            $params[':cid'] = $courtId;
        }
        if ($sectionTypeId !== null && $sectionTypeId > 0) {
            $where[] = 's.section_type_id = :tid';
            $params[':tid'] = $sectionTypeId;
        }
        $search = trim($search);
        if ($search !== '') {
            $where[] = '(s.section_code ILIKE :search OR s.section_name ILIKE :search OR st.type_name ILIKE :search OR COALESCE(c.court_name, \'\') ILIKE :search)';
            $params[':search'] = '%' . $search . '%';
        }
        if ($status === 'active') {
            $where[] = 's.is_active = TRUE';
        } elseif ($status === 'inactive') {
            $where[] = 's.is_active = FALSE';
        }

        $whereSql = 'WHERE ' . implode(' AND ', $where);

        $sortMap = [
            'name_asc'  => 'LOWER(s.section_name) ASC, s.section_id ASC',
            'name_desc' => 'LOWER(s.section_name) DESC, s.section_id DESC',
            'court_asc' => 'LOWER(COALESCE(c.court_name, \'\')) ASC, LOWER(s.section_name) ASC',
            'order_asc' => 'COALESCE(c.display_order, 0) ASC, LOWER(s.section_name) ASC',
        ];
        if (!isset($sortMap[$sort])) {
            $sort = 'name_asc';
        }
        $orderSql = $sortMap[$sort];

        $allowedPageSizes = [10, 25, 50, 100];
        if (!in_array($pageSize, $allowedPageSizes, true)) {
            $pageSize = 10;
        }
        $page = max(1, $page);

        $cntStmt = $pdo->prepare(
            "SELECT COUNT(*)::INT
             FROM sections s
             JOIN section_types st ON st.section_type_id = s.section_type_id
             LEFT JOIN courts c ON c.court_id = s.court_id
             $whereSql"
        );
        $cntStmt->execute($params);
        $total = (int) $cntStmt->fetchColumn();

        $totalPages = max(1, (int) ceil($total / $pageSize));
        if ($page > $totalPages) {
            $page = $totalPages;
        }
        $offset = ($page - 1) * $pageSize;

        $sql = "SELECT
                    s.section_id, s.section_type_id, s.court_id, s.section_code, s.section_name,
                    s.scope_level, s.is_active, s.created_at, s.updated_at,
                    st.type_code, st.type_name,
                    c.court_code, c.court_name,
                    COALESCE((SELECT COUNT(*) FROM section_tables t WHERE t.section_id = s.section_id), 0)::INT AS table_count,
                    COALESCE((SELECT COUNT(*) FROM section_tables t WHERE t.section_id = s.section_id AND t.is_active = TRUE), 0)::INT AS active_tables,
                    COALESCE((SELECT COUNT(DISTINCT ua.user_id) FROM user_assignments ua WHERE ua.section_id = s.section_id AND ua.is_active = TRUE), 0)::INT AS assigned_staff,
                    COALESCE((SELECT COUNT(*) FROM user_assignments ua WHERE ua.section_id = s.section_id AND ua.is_active = TRUE), 0)::INT AS active_assignments,
                    COALESCE((
                        SELECT COUNT(DISTINCT cb.bundle_id)
                        FROM case_bundles cb
                        WHERE cb.current_section_id = s.section_id
                          AND cb.current_movement_status NOT IN ('IN_TRANSIT', 'DISPATCHED_EXTERNAL')
                    ), 0)::INT AS bundle_count,
                    COALESCE((
                        SELECT COUNT(DISTINCT d.document_id)
                        FROM documents d
                        WHERE d.current_section_id = s.section_id
                          AND d.physical_presence_status IN ('DETACHED_AT_SECTION', 'RETURNED_PENDING_REINSERTION')
                          AND d.current_movement_status <> 'IN_TRANSIT'
                    ), 0)::INT AS separate_documents
                FROM sections s
                JOIN section_types st ON st.section_type_id = s.section_type_id
                LEFT JOIN courts c ON c.court_id = s.court_id
                $whereSql
                ORDER BY $orderSql
                LIMIT :lim OFFSET :off";

        $stmt = $pdo->prepare($sql);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        $stmt->bindValue(':lim', $pageSize, PDO::PARAM_INT);
        $stmt->bindValue(':off', $offset, PDO::PARAM_INT);
        $stmt->execute();

        return [
            'items'       => $stmt->fetchAll(),
            'total'       => $total,
            'page'        => $page,
            'page_size'   => $pageSize,
            'total_pages' => $totalPages,
            'sort'        => $sort,
        ];
    }

    /**
     * Automatically suggest a standard Section Name and unique Section Code
     * based on the selected Court and Section Type.
     *
     * @return array{section_name: string, section_code: string}
     */
    public static function suggestSectionIdentity(PDO $pdo, int $courtId, int $sectionTypeId): array
    {
        $court = self::getCourt($pdo, $courtId);
        if ($court === null) {
            throw new InvalidArgumentException('Selected court does not exist.');
        }

        $tStmt = $pdo->prepare(
            "SELECT section_type_id, type_code, type_name, scope_level
             FROM section_types
             WHERE section_type_id = :tid AND is_active = TRUE
             LIMIT 1"
        );
        $tStmt->execute([':tid' => $sectionTypeId]);
        $type = $tStmt->fetch();
        if ($type === false || $type['scope_level'] !== 'COURT') {
            throw new InvalidArgumentException('Selected section type is not eligible for court-specific sections.');
        }

        $abbrMap = [
            'SEALING'        => 'SEAL',
            'SCRUTINY'       => 'SCR',
            'BENCH_CLERK'    => 'BC',
            'COURT_HALL'     => 'CH',
            'COPY'           => 'CPY',
            'COPY_SECTION'   => 'CPY',
            'STENO'          => 'STN',
            'MISCELLANEOUS'  => 'MISC',
            'RECORD_SECTION' => 'REC',
            'RECORD'         => 'REC',
            'STORE_ROOM'     => 'STR',
            'STORE'          => 'STR',
        ];
        $typeCode = strtoupper((string) $type['type_code']);
        $abbr = $abbrMap[$typeCode] ?? substr((string) preg_replace('/[^A-Z0-9]/', '', $typeCode), 0, 4);
        if ($abbr === '') {
            $abbr = 'SEC';
        }

        $courtCode = strtoupper((string) preg_replace('/[^A-Z0-9_-]/', '', (string) $court['court_code']));
        // Keep room for "-ABBR-01" within VARCHAR(50)
        $maxBase = 50 - (strlen($abbr) + 5);
        $base = substr($courtCode, 0, max(1, $maxBase));
        $prefix = $base . '-' . $abbr . '-';

        $stmt = $pdo->prepare('SELECT section_code FROM sections WHERE section_code LIKE :pfx');
        $stmt->execute([':pfx' => $prefix . '%']);
        $used = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $existing) {
            if (preg_match('/^' . preg_quote($prefix, '/') . '(\d{2,})$/', (string) $existing, $m)) {
                $used[(int) $m[1]] = true;
            }
        }
        $seq = 1;
        while (isset($used[$seq])) {
            $seq++;
        }
        $code = $prefix . str_pad((string) $seq, 2, '0', STR_PAD_LEFT);

        return [
            'section_name' => (string) $type['type_name'],
            'section_code' => $code,
        ];
    }

    /**
     * Read-only Section Details payload: metadata, 4 counts, Work Tables (incl. direct custody),
     * and safe Assigned Staff summary (no passwords/PINs/QR credentials).
     *
     * @return array<string, mixed>|null
     */
    public static function getSectionDetailsData(PDO $pdo, int $sectionId): ?array
    {
        $sec = self::getSection($pdo, $sectionId);
        if ($sec === null || $sec['scope_level'] !== 'COURT') {
            return null;
        }

        $fmtDate = static function (?string $ts): string {
            if ($ts === null || trim($ts) === '') {
                return '—';
            }
            try {
                return (new DateTimeImmutable($ts))->setTimezone(new DateTimeZone('Asia/Kolkata'))->format('d M Y, h:i A') . ' IST';
            } catch (Throwable) {
                return substr($ts, 0, 10);
            }
        };

        $tablesData = DistrictMonitoringService::listTablesForSection($pdo, $sectionId, (int) $sec['court_id']);

        $staffStmt = $pdo->prepare(
            "SELECT
                s.full_name, s.employee_code, r.role_name, ua.assignment_scope,
                COALESCE(t.table_name, 'Section-Wide') AS table_name,
                ua.is_active
             FROM user_assignments ua
             JOIN users u ON u.user_id = ua.user_id
             JOIN staff s ON s.staff_id = u.staff_id
             JOIN roles r ON r.role_id = ua.role_id
             LEFT JOIN section_tables t ON t.table_id = ua.table_id
             WHERE ua.section_id = :sid AND ua.is_active = TRUE
             ORDER BY s.full_name ASC"
        );
        $staffStmt->execute([':sid' => $sectionId]);
        $staffRows = $staffStmt->fetchAll();

        $realTableCount = 0;
        foreach ($tablesData['tables'] as $tr) {
            if (empty($tr['is_direct_section'])) {
                $realTableCount++;
            }
        }

        return [
            'section' => [
                'section_id'      => (int) $sec['section_id'],
                'section_type_id' => (int) $sec['section_type_id'],
                'section_code'    => (string) $sec['section_code'],
                'section_name'    => (string) $sec['section_name'],
                'type_code'       => (string) $sec['type_code'],
                'type_name'       => (string) $sec['type_name'],
                'court_id'        => (int) $sec['court_id'],
                'court_code'      => (string) ($sec['court_code'] ?? ''),
                'court_name'      => (string) ($sec['court_name'] ?? ''),
                'is_active'       => (bool) $sec['is_active'],
                'created_at_ist'  => $fmtDate(isset($sec['created_at']) ? (string) $sec['created_at'] : null),
                'updated_at_ist'  => $fmtDate(isset($sec['updated_at']) ? (string) $sec['updated_at'] : null),
            ],
            'stats' => [
                'table_count'        => $realTableCount,
                'assigned_staff'     => count($staffRows),
                'bundle_count'       => (int) $tablesData['total_bundles'],
                'separate_documents' => (int) $tablesData['total_docs'],
            ],
            'tables' => $tablesData['tables'],
            'staff'  => $staffRows,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function getSection(PDO $pdo, int $sectionId): ?array
    {
        $stmt = $pdo->prepare(
            'SELECT s.*, st.type_code, st.type_name, c.court_code, c.court_name
             FROM sections s
             JOIN section_types st ON st.section_type_id = s.section_type_id
             LEFT JOIN courts c ON c.court_id = s.court_id
             WHERE s.section_id = :id
             LIMIT 1'
        );
        $stmt->execute([':id' => $sectionId]);
        $row = $stmt->fetch();
        return $row !== false ? $row : null;
    }

    public static function createSection(PDO $pdo, array $input, int $actorUserId, ?string $ip): int
    {
        $courtId = Validator::validatePositiveInt($input['court_id'] ?? null, 'Court');
        $sectionTypeId = Validator::validatePositiveInt($input['section_type_id'] ?? null, 'Section Type');
        $rawCode = trim((string) ($input['section_code'] ?? ''));
        $rawName = trim((string) ($input['section_name'] ?? ''));

        $pdo->beginTransaction();
        try {
            $pdo->exec('LOCK TABLE sections IN SHARE ROW EXCLUSIVE MODE');

            $court = self::getCourt($pdo, $courtId);
            if ($court === null) {
                throw new RuntimeException('Selected court does not exist.');
            }

            $typeStmt = $pdo->prepare(
                "SELECT section_type_id, type_code, type_name, scope_level FROM section_types WHERE section_type_id = :tid AND is_active = TRUE LIMIT 1"
            );
            $typeStmt->execute([':tid' => $sectionTypeId]);
            $typeRow = $typeStmt->fetch();
            if ($typeRow === false || $typeRow['scope_level'] !== 'COURT') {
                throw new RuntimeException('Invalid section type for a court-specific section. Common Filing Section cannot be duplicated under courts.');
            }

            $suggested = ($rawCode === '' || $rawName === '') ? self::suggestSectionIdentity($pdo, $courtId, $sectionTypeId) : null;
            $sectionCode = $rawCode !== ''
                ? Validator::validateCode($rawCode, 'Section Code', 50)
                : (string) $suggested['section_code'];
            $sectionName = $rawName !== ''
                ? Validator::requireNonEmpty($rawName, 'Section Name', 120)
                : (string) $suggested['section_name'];

            $dup = $pdo->prepare(
                'SELECT 1 FROM sections
                 WHERE section_code = :code
                    OR (court_id = :cid AND LOWER(section_name) = LOWER(:name))
                 LIMIT 1'
            );
            $dup->execute([':code' => $sectionCode, ':cid' => $courtId, ':name' => $sectionName]);
            if ($dup->fetchColumn() !== false) {
                throw new RuntimeException('A section with this code or name already exists in the selected court.');
            }

            $stmt = $pdo->prepare(
                "INSERT INTO sections (section_type_id, court_id, section_code, section_name, scope_level, is_active)
                 VALUES (:tid, :cid, :code, :name, 'COURT', TRUE)
                 RETURNING section_id"
            );
            $stmt->execute([
                ':tid'  => $sectionTypeId,
                ':cid'  => $courtId,
                ':code' => $sectionCode,
                ':name' => $sectionName,
            ]);
            $sectionId = (int) $stmt->fetchColumn();

            AuditService::log(
                $pdo,
                $actorUserId,
                'ORGANISATION',
                'SECTION_CREATED',
                'sections',
                (string) $sectionId,
                null,
                [
                    'scope'        => 'COURT:' . $court['court_code'] . '/SECTION:' . $sectionCode,
                    'section_code' => $sectionCode,
                    'section_name' => $sectionName,
                    'type_code'    => $typeRow['type_code'],
                    'result'       => 'SUCCESS',
                ],
                $ip
            );

            $pdo->commit();
            return $sectionId;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public static function updateSection(PDO $pdo, int $sectionId, array $input, int $actorUserId, ?string $ip): void
    {
        $sectionCode = Validator::validateCode($input['section_code'] ?? '', 'Section Code', 50);
        $sectionName = Validator::requireNonEmpty($input['section_name'] ?? '', 'Section Name', 120);

        $pdo->beginTransaction();
        try {
            $before = self::getSection($pdo, $sectionId);
            if ($before === null || $before['scope_level'] !== 'COURT') {
                throw new RuntimeException('Selected court section was not found.');
            }

            // Preserve existing section_type_id when omitted (immutable in UI Phase 05 Edit drawer)
            $sectionTypeId = isset($input['section_type_id']) && $input['section_type_id'] !== ''
                ? Validator::validatePositiveInt($input['section_type_id'], 'Section Type')
                : (int) $before['section_type_id'];

            $typeStmt = $pdo->prepare(
                "SELECT section_type_id, scope_level FROM section_types WHERE section_type_id = :tid AND is_active = TRUE LIMIT 1"
            );
            $typeStmt->execute([':tid' => $sectionTypeId]);
            $typeRow = $typeStmt->fetch();
            if ($typeRow === false || $typeRow['scope_level'] !== 'COURT') {
                throw new RuntimeException('Selected section type is invalid for court sections.');
            }

            $dup = $pdo->prepare(
                'SELECT 1 FROM sections
                 WHERE (section_code = :code OR (court_id = :cid AND LOWER(section_name) = LOWER(:name)))
                   AND section_id <> :sid
                 LIMIT 1'
            );
            $dup->execute([
                ':code' => $sectionCode,
                ':cid'  => (int) $before['court_id'],
                ':name' => $sectionName,
                ':sid'  => $sectionId,
            ]);
            if ($dup->fetchColumn() !== false) {
                throw new RuntimeException('Another section already uses that code or name in this court.');
            }

            $pdo->prepare(
                'UPDATE sections
                 SET section_type_id = :tid, section_code = :code, section_name = :name
                 WHERE section_id = :sid'
            )->execute([
                ':tid'  => $sectionTypeId,
                ':code' => $sectionCode,
                ':name' => $sectionName,
                ':sid'  => $sectionId,
            ]);

            AuditService::log(
                $pdo,
                $actorUserId,
                'ORGANISATION',
                'SECTION_UPDATED',
                'sections',
                (string) $sectionId,
                [
                    'section_code' => $before['section_code'],
                    'section_name' => $before['section_name'],
                ],
                [
                    'scope'        => 'COURT:' . $before['court_code'] . '/SECTION:' . $sectionCode,
                    'section_code' => $sectionCode,
                    'section_name' => $sectionName,
                    'result'       => 'SUCCESS',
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

    public static function setSectionActive(PDO $pdo, int $sectionId, bool $active, int $actorUserId, ?string $ip): void
    {
        $pdo->beginTransaction();
        try {
            $before = self::getSection($pdo, $sectionId);
            if ($before === null || $before['scope_level'] !== 'COURT') {
                throw new RuntimeException('Court section not found.');
            }

            if ($active && !(bool) $before['is_active']) {
                $parentSec = self::getSection($pdo, (int) $before['section_id']);
                if ($parentSec === null || !(bool) $parentSec['is_active']) {
                    throw new RuntimeException('Cannot activate work table while its parent section is inactive.');
                }
                if ($parentSec['scope_level'] === 'COURT' && $parentSec['court_id'] !== null) {
                    $parentCourt = self::getCourt($pdo, (int) $parentSec['court_id']);
                    if ($parentCourt === null || !(bool) $parentCourt['is_active']) {
                        throw new RuntimeException('Cannot activate work table while its parent court is inactive.');
                    }
                }
            }

            if (!$active) {
                $tblStmt = $pdo->prepare('SELECT COUNT(*) FROM section_tables WHERE section_id = :sid AND is_active = TRUE');
                $tblStmt->execute([':sid' => $sectionId]);

                $assignStmt = $pdo->prepare('SELECT COUNT(*) FROM user_assignments WHERE section_id = :sid AND is_active = TRUE');
                $assignStmt->execute([':sid' => $sectionId]);

                if ((int) $tblStmt->fetchColumn() > 0 || (int) $assignStmt->fetchColumn() > 0) {
                    throw new RuntimeException(
                        'Cannot deactivate section while active physical work tables or active user assignments remain.'
                    );
                }
            }

            $stmt = $pdo->prepare('UPDATE sections SET is_active = :active WHERE section_id = :sid');
            $stmt->bindValue(':active', $active, PDO::PARAM_BOOL);
            $stmt->bindValue(':sid', $sectionId, PDO::PARAM_INT);
            $stmt->execute();

            AuditService::log(
                $pdo,
                $actorUserId,
                'ORGANISATION',
                $active ? 'SECTION_ACTIVATED' : 'SECTION_DEACTIVATED',
                'sections',
                (string) $sectionId,
                ['is_active' => (bool) $before['is_active']],
                ['scope' => 'SECTION:' . $before['section_code'], 'is_active' => $active, 'result' => 'SUCCESS'],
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
    public static function listTables(
        PDO $pdo,
        ?int $courtId = null,
        ?int $sectionId = null,
        string $search = '',
        string $status = ''
    ): array {
        $where = [];
        $params = [];

        if ($courtId !== null) {
            $where[] = 'st.court_id = :cid';
            $params[':cid'] = $courtId;
        }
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

        $whereSql = count($where) > 0 ? 'WHERE ' . implode(' AND ', $where) : '';

        $stmt = $pdo->prepare(
            "SELECT st.table_id, st.section_id, st.court_id, st.table_code, st.table_name,
                    st.is_active, st.created_at, st.updated_at,
                    s.section_code, s.section_name, s.scope_level,
                    c.court_code, c.court_name,
                    COUNT(DISTINCT ua.user_id) FILTER (WHERE ua.is_active = TRUE) AS assigned_users
             FROM section_tables st
             JOIN sections s ON s.section_id = st.section_id
             LEFT JOIN courts c ON c.court_id = st.court_id
             LEFT JOIN user_assignments ua ON ua.table_id = st.table_id
             $whereSql
             GROUP BY st.table_id, s.section_code, s.section_name, s.scope_level, c.court_code, c.court_name, c.display_order
             ORDER BY COALESCE(c.display_order, 0) ASC, s.section_name ASC, st.table_code ASC"
        );
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function getTable(PDO $pdo, int $tableId): ?array
    {
        $stmt = $pdo->prepare(
            'SELECT st.*, s.section_code, s.section_name, s.scope_level, c.court_code, c.court_name
             FROM section_tables st
             JOIN sections s ON s.section_id = st.section_id
             LEFT JOIN courts c ON c.court_id = st.court_id
             WHERE st.table_id = :tid
             LIMIT 1'
        );
        $stmt->execute([':tid' => $tableId]);
        $row = $stmt->fetch();
        return $row !== false ? $row : null;
    }

    public static function createTable(PDO $pdo, array $input, int $actorUserId, ?string $ip): int
    {
        $courtId = Validator::validateOptionalPositiveInt($input['court_id'] ?? null, 'Court');
        $sectionId = Validator::validatePositiveInt($input['section_id'] ?? null, 'Section');
        $tableCode = Validator::validateCode($input['table_code'] ?? '', 'Table Code', 50);
        $tableName = Validator::requireNonEmpty($input['table_name'] ?? '', 'Table Name', 120);

        $pdo->beginTransaction();
        try {
            $pdo->exec('LOCK TABLE section_tables IN SHARE ROW EXCLUSIVE MODE');

            $section = self::getSection($pdo, $sectionId);
            if ($section === null) {
                throw new RuntimeException('Selected section does not exist.');
            }

            if ($section['scope_level'] === 'DISTRICT') {
                if ($courtId !== null) {
                    throw new RuntimeException('District Common Filing Section tables must not specify a court.');
                }
            } else {
                if ($courtId === null || (int) $section['court_id'] !== $courtId) {
                    throw new RuntimeException('Selected section does not belong to the selected court.');
                }
                if (!(bool) $section['is_active']) {
                    throw new RuntimeException('Cannot create a work table under an inactive section.');
                }
                $court = self::getCourt($pdo, $courtId);
                if ($court === null || !(bool) $court['is_active']) {
                    throw new RuntimeException('Cannot create a work table under an inactive court.');
                }
            }

            $dup = $pdo->prepare('SELECT 1 FROM section_tables WHERE section_id = :sid AND table_code = :code LIMIT 1');
            $dup->execute([':sid' => $sectionId, ':code' => $tableCode]);
            if ($dup->fetchColumn() !== false) {
                throw new RuntimeException('A physical work table with this code already exists in this section.');
            }

            $stmt = $pdo->prepare(
                'INSERT INTO section_tables (section_id, court_id, table_code, table_name, is_active)
                 VALUES (:sid, :cid, :code, :name, TRUE)
                 RETURNING table_id'
            );
            $stmt->execute([
                ':sid'  => $sectionId,
                ':cid'  => $courtId,
                ':code' => $tableCode,
                ':name' => $tableName,
            ]);
            $tableId = (int) $stmt->fetchColumn();

            AuditService::log(
                $pdo,
                $actorUserId,
                'ORGANISATION',
                'WORK_TABLE_CREATED',
                'section_tables',
                (string) $tableId,
                null,
                [
                    'scope'      => 'SECTION:' . $section['section_code'] . '/TABLE:' . $tableCode,
                    'table_code' => $tableCode,
                    'table_name' => $tableName,
                    'result'     => 'SUCCESS',
                ],
                $ip
            );

            $pdo->commit();
            return $tableId;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public static function updateTable(PDO $pdo, int $tableId, array $input, int $actorUserId, ?string $ip): void
    {
        $tableCode = Validator::validateCode($input['table_code'] ?? '', 'Table Code', 50);
        $tableName = Validator::requireNonEmpty($input['table_name'] ?? '', 'Table Name', 120);

        $pdo->beginTransaction();
        try {
            $before = self::getTable($pdo, $tableId);
            if ($before === null) {
                throw new RuntimeException('Selected physical work table does not exist.');
            }

            $dup = $pdo->prepare(
                'SELECT 1 FROM section_tables
                 WHERE section_id = :sid AND table_code = :code AND table_id <> :tid
                 LIMIT 1'
            );
            $dup->execute([':sid' => (int) $before['section_id'], ':code' => $tableCode, ':tid' => $tableId]);
            if ($dup->fetchColumn() !== false) {
                throw new RuntimeException('Another physical work table in this section already uses this code.');
            }

            $pdo->prepare(
                'UPDATE section_tables SET table_code = :code, table_name = :name WHERE table_id = :tid'
            )->execute([
                ':code' => $tableCode,
                ':name' => $tableName,
                ':tid'  => $tableId,
            ]);

            AuditService::log(
                $pdo,
                $actorUserId,
                'ORGANISATION',
                'WORK_TABLE_UPDATED',
                'section_tables',
                (string) $tableId,
                ['table_code' => $before['table_code'], 'table_name' => $before['table_name']],
                [
                    'scope'      => 'SECTION:' . $before['section_code'] . '/TABLE:' . $tableCode,
                    'table_code' => $tableCode,
                    'table_name' => $tableName,
                    'result'     => 'SUCCESS',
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

    public static function setTableActive(PDO $pdo, int $tableId, bool $active, int $actorUserId, ?string $ip): void
    {
        $pdo->beginTransaction();
        try {
            $before = self::getTable($pdo, $tableId);
            if ($before === null) {
                throw new RuntimeException('Physical work table not found.');
            }

            if ($active && !(bool) $before['is_active']) {
                $parentSec = self::getSection($pdo, (int) $before['section_id']);
                if ($parentSec === null || !(bool) $parentSec['is_active']) {
                    throw new RuntimeException('Cannot activate work table while its parent section is inactive.');
                }
                if ($parentSec['scope_level'] === 'COURT' && $parentSec['court_id'] !== null) {
                    $parentCourt = self::getCourt($pdo, (int) $parentSec['court_id']);
                    if ($parentCourt === null || !(bool) $parentCourt['is_active']) {
                        throw new RuntimeException('Cannot activate work table while its parent court is inactive.');
                    }
                }
            }

            if (!$active) {
                $assignStmt = $pdo->prepare('SELECT COUNT(*) FROM user_assignments WHERE table_id = :tid AND is_active = TRUE');
                $assignStmt->execute([':tid' => $tableId]);
                if ((int) $assignStmt->fetchColumn() > 0) {
                    throw new RuntimeException(
                        'Cannot deactivate physical work table while active user assignments remain.'
                    );
                }
            }

            $stmt = $pdo->prepare('UPDATE section_tables SET is_active = :active WHERE table_id = :tid');
            $stmt->bindValue(':active', $active, PDO::PARAM_BOOL);
            $stmt->bindValue(':tid', $tableId, PDO::PARAM_INT);
            $stmt->execute();

            AuditService::log(
                $pdo,
                $actorUserId,
                'ORGANISATION',
                $active ? 'WORK_TABLE_ACTIVATED' : 'WORK_TABLE_DEACTIVATED',
                'section_tables',
                (string) $tableId,
                ['is_active' => (bool) $before['is_active']],
                ['scope' => 'TABLE:' . $before['table_code'], 'is_active' => $active, 'result' => 'SUCCESS'],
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
    public static function listAssignedEmployeesForSectionOrTable(PDO $pdo, ?int $sectionId = null, ?int $tableId = null): array
    {
        $where = ['ua.is_active = TRUE'];
        $params = [];
        if ($sectionId !== null) {
            $where[] = 'ua.section_id = :sid';
            $params[':sid'] = $sectionId;
        }
        if ($tableId !== null) {
            $where[] = 'ua.table_id = :tid';
            $params[':tid'] = $tableId;
        }
        $whereSql = implode(' AND ', $where);

        $stmt = $pdo->prepare(
            "SELECT ua.assignment_id, ua.assignment_scope, ua.is_primary,
                    r.role_name, r.role_code,
                    u.user_id, u.username, u.account_status,
                    s.staff_id, s.employee_code, s.full_name, s.designation,
                    tbl.table_code, tbl.table_name
             FROM user_assignments ua
             JOIN roles r ON r.role_id = ua.role_id
             JOIN users u ON u.user_id = ua.user_id
             JOIN staff s ON s.staff_id = u.staff_id
             LEFT JOIN section_tables tbl ON tbl.table_id = ua.table_id
             WHERE $whereSql
             ORDER BY s.full_name ASC"
        );
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    /**
     * Authoritative Work Table statistics (UI Phase 06).
     * Excludes direct section custody (logical location) and District Common Filing.
     * Ensures: total_tables = active_tables + inactive_tables; unassigned_tables ⊆ active_tables.
     *
     * @return array{total_tables: int, active_tables: int, inactive_tables: int, unassigned_tables: int}
     */
    public static function getTableStats(PDO $pdo, ?int $courtId = null, ?int $sectionId = null): array
    {
        $where = ["s.scope_level = 'COURT'"];
        $params = [];

        if ($courtId !== null && $courtId > 0) {
            $where[] = 'st.court_id = :cid';
            $params[':cid'] = $courtId;
        }
        if ($sectionId !== null && $sectionId > 0) {
            $where[] = 'st.section_id = :sid';
            $params[':sid'] = $sectionId;
        }

        $whereSql = 'WHERE ' . implode(' AND ', $where);
        $stmt = $pdo->prepare(
            "SELECT
                COUNT(*)::INT AS total_tables,
                COUNT(*) FILTER (WHERE st.is_active = TRUE)::INT AS active_tables,
                COUNT(*) FILTER (WHERE st.is_active = FALSE)::INT AS inactive_tables,
                COUNT(*) FILTER (
                    WHERE st.is_active = TRUE
                      AND NOT EXISTS (
                          SELECT 1
                          FROM user_assignments ua
                          JOIN users u ON u.user_id = ua.user_id
                          JOIN staff sf ON sf.staff_id = u.staff_id
                          WHERE ua.table_id = st.table_id
                            AND ua.is_active = TRUE
                            AND (ua.effective_until IS NULL OR ua.effective_until > NOW())
                            AND u.account_status = 'ACTIVE'
                            AND sf.is_active = TRUE
                      )
                )::INT AS unassigned_tables
             FROM section_tables st
             JOIN sections s ON s.section_id = st.section_id
             {$whereSql}"
        );
        $stmt->execute($params);
        $row = $stmt->fetch() ?: [];

        return [
            'total_tables'      => (int) ($row['total_tables'] ?? 0),
            'active_tables'     => (int) ($row['active_tables'] ?? 0),
            'inactive_tables'   => (int) ($row['inactive_tables'] ?? 0),
            'unassigned_tables' => (int) ($row['unassigned_tables'] ?? 0),
        ];
    }

    /**
     * Paginated, filterable, sortable Physical Work Table Directory (UI Phase 06).
     * Uses independent correlated subqueries to prevent Cartesian count multiplication.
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
    public static function listTablesDirectory(
        PDO $pdo,
        ?int $courtId = null,
        ?int $sectionId = null,
        string $search = '',
        string $status = '',
        string $assignment = '',
        string $sort = 'name_asc',
        int $page = 1,
        int $pageSize = 10
    ): array {
        $allowedSort = [
            'name_asc'    => 'LOWER(st.table_name) ASC, LOWER(st.table_code) ASC',
            'name_desc'   => 'LOWER(st.table_name) DESC, LOWER(st.table_code) DESC',
            'court_asc'   => 'COALESCE(c.display_order, 999) ASC, LOWER(c.court_name) ASC, LOWER(s.section_name) ASC, LOWER(st.table_name) ASC',
            'section_asc' => 'LOWER(s.section_name) ASC, LOWER(st.table_name) ASC',
            'code_asc'    => 'LOWER(st.table_code) ASC',
        ];
        if (!array_key_exists($sort, $allowedSort)) {
            $sort = 'name_asc';
        }
        $orderSql = $allowedSort[$sort];

        $allowedPageSizes = [10, 25, 50, 100];
        if (!in_array($pageSize, $allowedPageSizes, true)) {
            $pageSize = 10;
        }
        $page = max(1, $page);

        $where = ["s.scope_level = 'COURT'"];
        $params = [];

        if ($courtId !== null && $courtId > 0) {
            $where[] = 'st.court_id = :cid';
            $params[':cid'] = $courtId;
        }
        if ($sectionId !== null && $sectionId > 0) {
            $where[] = 'st.section_id = :sid';
            $params[':sid'] = $sectionId;
        }
        $searchTrim = trim($search);
        if ($searchTrim !== '') {
            $where[] = '(LOWER(st.table_name) LIKE LOWER(:q) OR LOWER(st.table_code) LIKE LOWER(:q))';
            $params[':q'] = '%' . $searchTrim . '%';
        }
        if ($status === 'active') {
            $where[] = 'st.is_active = TRUE';
        } elseif ($status === 'inactive') {
            $where[] = 'st.is_active = FALSE';
        }

        $assignedExistsSql = "EXISTS (
            SELECT 1
            FROM user_assignments ua
            JOIN users u ON u.user_id = ua.user_id
            JOIN staff sf ON sf.staff_id = u.staff_id
            WHERE ua.table_id = st.table_id
              AND ua.is_active = TRUE
              AND (ua.effective_until IS NULL OR ua.effective_until > NOW())
              AND u.account_status = 'ACTIVE'
              AND sf.is_active = TRUE
        )";
        if ($assignment === 'assigned') {
            $where[] = $assignedExistsSql;
        } elseif ($assignment === 'unassigned') {
            $where[] = 'NOT ' . $assignedExistsSql;
        }

        $whereSql = 'WHERE ' . implode(' AND ', $where);

        $cntStmt = $pdo->prepare(
            "SELECT COUNT(*)::INT
             FROM section_tables st
             JOIN sections s ON s.section_id = st.section_id
             {$whereSql}"
        );
        $cntStmt->execute($params);
        $total = (int) $cntStmt->fetchColumn();
        $totalPages = max(1, (int) ceil($total / $pageSize));
        if ($page > $totalPages) {
            $page = $totalPages;
        }
        $offset = ($page - 1) * $pageSize;

        $sql = "SELECT
                    st.table_id, st.section_id, st.court_id, st.table_code, st.table_name,
                    st.is_active, st.created_at, st.updated_at,
                    s.section_code, s.section_name, s.scope_level,
                    styp.type_name AS section_type_name,
                    c.court_code, c.court_name,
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
                JOIN sections s ON s.section_id = st.section_id
                JOIN section_types styp ON styp.section_type_id = s.section_type_id
                LEFT JOIN courts c ON c.court_id = st.court_id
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

        return [
            'items'       => $stmt->fetchAll(),
            'total'       => $total,
            'page'        => $page,
            'page_size'   => $pageSize,
            'total_pages' => $totalPages,
            'sort'        => $sort,
        ];
    }

    /**
     * Automatically suggest next available table name and code inside a section.
     * Considers all existing active and inactive records and fills numbering gaps.
     *
     * @return array{table_name: string, table_code: string, sequence: int}
     */
    public static function suggestTableIdentity(PDO $pdo, int $courtId, int $sectionId): array
    {
        $court = self::getCourt($pdo, $courtId);
        if ($court === null) {
            throw new InvalidArgumentException('Selected court does not exist.');
        }
        $section = self::getSection($pdo, $sectionId);
        if ($section === null || $section['scope_level'] !== 'COURT' || (int) $section['court_id'] !== $courtId) {
            throw new InvalidArgumentException('Selected section does not belong to the selected court.');
        }

        $stmt = $pdo->prepare(
            'SELECT table_code, table_name FROM section_tables WHERE section_id = :sid'
        );
        $stmt->execute([':sid' => $sectionId]);
        $existingCodes = [];
        $existingNames = [];
        foreach ($stmt->fetchAll() as $row) {
            $existingCodes[strtoupper((string) $row['table_code'])] = true;
            $existingNames[strtolower(trim((string) $row['table_name']))] = true;
        }

        $prefix = strtoupper(trim((string) $section['section_code']));
        $seq = 1;
        while (true) {
            $padded = str_pad((string) $seq, 2, '0', STR_PAD_LEFT);
            $suffix = '-T' . $padded;
            $maxPrefixLen = max(1, 50 - strlen($suffix));
            $candidateCode = substr($prefix, 0, $maxPrefixLen) . $suffix;
            $candidateName = 'Table ' . $padded;

            if (
                !isset($existingCodes[strtoupper($candidateCode)])
                && !isset($existingNames[strtolower($candidateName)])
            ) {
                return [
                    'table_name' => $candidateName,
                    'table_code' => $candidateCode,
                    'sequence'   => $seq,
                ];
            }
            $seq++;
        }
    }

    /**
     * Authoritative read-only details payload for Work Table Details drawer (UI Phase 06).
     * Never exposes passwords, PINs, QR tokens, or secrets.
     *
     * @return array<string, mixed>|null
     */
    public static function getTableDetailsData(PDO $pdo, int $tableId): ?array
    {
        $stmt = $pdo->prepare(
            "SELECT st.*,
                    s.section_code, s.section_name, s.scope_level, s.is_active AS section_is_active,
                    styp.type_code AS section_type_code, styp.type_name AS section_type_name,
                    c.court_code, c.court_name, c.is_active AS court_is_active
             FROM section_tables st
             JOIN sections s ON s.section_id = st.section_id
             JOIN section_types styp ON styp.section_type_id = s.section_type_id
             LEFT JOIN courts c ON c.court_id = st.court_id
             WHERE st.table_id = :tid AND s.scope_level = 'COURT'
             LIMIT 1"
        );
        $stmt->execute([':tid' => $tableId]);
        $tbl = $stmt->fetch();
        if ($tbl === false) {
            return null;
        }

        $fmtDate = static function (?string $ts): string {
            if ($ts === null || trim($ts) === '') {
                return '—';
            }
            try {
                return (new DateTimeImmutable($ts))->setTimezone(new DateTimeZone('Asia/Kolkata'))->format('d M Y, h:i A') . ' IST';
            } catch (Throwable) {
                return substr($ts, 0, 10);
            }
        };

        $staffStmt = $pdo->prepare(
            "SELECT sf.full_name, sf.employee_code, sf.designation,
                    u.username, r.role_name, ua.is_active, ua.effective_from AS assigned_at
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
        $staffRows = [];
        foreach ($staffStmt->fetchAll() as $sr) {
            $staffRows[] = [
                'full_name'       => (string) $sr['full_name'],
                'employee_code'   => (string) $sr['employee_code'],
                'designation'     => (string) $sr['designation'],
                'username'        => (string) $sr['username'],
                'role_name'       => (string) $sr['role_name'],
                'is_active'       => (bool) $sr['is_active'],
                'assigned_at_ist' => $fmtDate(isset($sr['assigned_at']) ? (string) $sr['assigned_at'] : null),
            ];
        }

        $bStmt = $pdo->prepare(
            "SELECT COUNT(DISTINCT bundle_id)::INT
             FROM case_bundles
             WHERE current_table_id = :tid
               AND current_movement_status NOT IN ('IN_TRANSIT', 'DISPATCHED_EXTERNAL')"
        );
        $bStmt->execute([':tid' => $tableId]);
        $bundleCount = (int) $bStmt->fetchColumn();

        $dStmt = $pdo->prepare(
            "SELECT COUNT(DISTINCT document_id)::INT
             FROM documents
             WHERE current_table_id = :tid
               AND physical_presence_status IN ('DETACHED_AT_SECTION', 'RETURNED_PENDING_REINSERTION')
               AND current_movement_status <> 'IN_TRANSIT'"
        );
        $dStmt->execute([':tid' => $tableId]);
        $docCount = (int) $dStmt->fetchColumn();

        return [
            'table' => [
                'table_id'          => (int) $tbl['table_id'],
                'section_id'        => (int) $tbl['section_id'],
                'court_id'          => (int) $tbl['court_id'],
                'table_code'        => (string) $tbl['table_code'],
                'table_name'        => (string) $tbl['table_name'],
                'is_active'         => (bool) $tbl['is_active'],
                'section_code'      => (string) $tbl['section_code'],
                'section_name'      => (string) $tbl['section_name'],
                'section_type_name' => (string) $tbl['section_type_name'],
                'section_is_active' => (bool) $tbl['section_is_active'],
                'court_code'        => (string) ($tbl['court_code'] ?? ''),
                'court_name'        => (string) ($tbl['court_name'] ?? ''),
                'court_is_active'   => (bool) ($tbl['court_is_active'] ?? true),
                'created_at_ist'    => $fmtDate(isset($tbl['created_at']) ? (string) $tbl['created_at'] : null),
                'updated_at_ist'    => $fmtDate(isset($tbl['updated_at']) ? (string) $tbl['updated_at'] : null),
            ],
            'stats' => [
                'assigned_staff'     => count($staffRows),
                'bundle_count'       => $bundleCount,
                'separate_documents' => $docCount,
            ],
            'staff' => $staffRows,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function getCommonFilingSection(PDO $pdo): ?array
    {
        $stmt = $pdo->query(
            "SELECT s.*, st.type_code, st.type_name, st.description
             FROM sections s
             JOIN section_types st ON st.section_type_id = s.section_type_id
             WHERE s.scope_level = 'DISTRICT' AND st.type_code = 'COMMON_FILING'
             LIMIT 1"
        );
        $row = $stmt->fetch();
        return $row !== false ? $row : null;
    }
}

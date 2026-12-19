<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Physical Custody Scope & Operational Movement Metrics Service
 * Enforces strict single-role/single-assignment physical custody boundaries across
 * Common Filing Staff, Section Staff, and Physical Work Table Staff, plus scoped read-only monitoring.
 */

if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(403);
    exit('Access denied.');
}

final class CustodyService
{
    public const DISPLAY_TIMEZONE = 'Asia/Kolkata';

    /**
     * Assert an authenticated operational custody actor (Common Filing Staff, Section Staff, or Table Staff).
     * Super Admin and Court Admin cannot assume physical section/table custody or bypass receipt acknowledgement.
     *
     * @param array<string, mixed> $authUser
     * @return array{
     *     user_id: int,
     *     staff_id: int,
     *     username: string,
     *     full_name: string,
     *     role_code: string,
     *     assignment_scope: string,
     *     court_id: ?int,
     *     court_name: ?string,
     *     court_code: ?string,
     *     section_id: int,
     *     section_name: string,
     *     section_code: string,
     *     section_type_code: ?string,
     *     table_id: ?int,
     *     table_name: ?string,
     *     table_code: ?string,
     *     scope_label: string
     * }
     */
    public static function assertOperationalActor(PDO $pdo, array $authUser, ?string $requiredPermission = null): array
    {
        $assignments = $authUser['assignments'] ?? [];
        if (!is_array($assignments) || count($assignments) !== 1 || empty($authUser['active_assignment'])) {
            throw new RuntimeException('Access denied: exactly one active organisational assignment is required.');
        }

        $active = $authUser['active_assignment'];
        $roleCode = (string) ($active['role_code'] ?? '');
        $scope = (string) ($active['assignment_scope'] ?? '');

        $isOperational = (
            ($roleCode === 'COMMON_FILING_STAFF' && $scope === 'COMMON_FILING' && empty($active['court_id']) && !empty($active['section_id']))
            || ($roleCode === 'SECTION_STAFF' && $scope === 'SECTION' && !empty($active['court_id']) && !empty($active['section_id']))
            || ($roleCode === 'TABLE_STAFF' && $scope === 'TABLE' && !empty($active['court_id']) && !empty($active['section_id']) && !empty($active['table_id']))
        );

        if (!$isOperational) {
            throw new RuntimeException('Access denied: physical dispatch and receipt are restricted to Common Filing, Section, or Work Table staff.');
        }

        if ($requiredPermission !== null && !in_array($requiredPermission, $authUser['permissions'] ?? [], true)) {
            throw new RuntimeException('Access denied: missing required permission ' . $requiredPermission . '.');
        }

        $sectionId = (int) $active['section_id'];
        $courtId = !empty($active['court_id']) ? (int) $active['court_id'] : null;
        $tableId = !empty($active['table_id']) ? (int) $active['table_id'] : null;

        $secStmt = $pdo->prepare(
            "SELECT s.section_id, s.court_id, s.section_code, s.section_name, s.steno_division, s.is_active,
                    st.type_code AS section_type_code, c.is_active AS court_is_active
             FROM sections s
             JOIN section_types st ON st.section_type_id = s.section_type_id
             LEFT JOIN courts c ON c.court_id = s.court_id
             WHERE s.section_id = :sid
             LIMIT 1"
        );
        $secStmt->execute([':sid' => $sectionId]);
        $secRow = $secStmt->fetch();
        if ($secRow === false || empty($secRow['is_active'])) {
            throw new RuntimeException('Access denied: assigned operational section is inactive.');
        }
        if ($courtId !== null && (empty($secRow['court_is_active']) || (int) $secRow['court_id'] !== $courtId)) {
            throw new RuntimeException('Access denied: assigned court scope is inactive or mismatched.');
        }

        if ($tableId !== null) {
            $tblStmt = $pdo->prepare(
                'SELECT is_active, section_id FROM section_tables WHERE table_id = :tid LIMIT 1'
            );
            $tblStmt->execute([':tid' => $tableId]);
            $tblRow = $tblStmt->fetch();
            if ($tblRow === false || empty($tblRow['is_active']) || (int) $tblRow['section_id'] !== $sectionId) {
                throw new RuntimeException('Access denied: assigned physical work table is inactive or invalid.');
            }
        }

        return [
            'user_id'           => (int) $authUser['user_id'],
            'staff_id'          => (int) $authUser['staff_id'],
            'username'          => (string) $authUser['username'],
            'full_name'         => (string) $authUser['full_name'],
            'role_code'         => $roleCode,
            'assignment_scope'  => $scope,
            'court_id'          => $courtId,
            'court_name'        => $active['court_name'] ?? null,
            'court_code'        => $active['court_code'] ?? null,
            'section_id'        => $sectionId,
            'section_name'      => (string) $secRow['section_name'],
            'section_code'      => (string) $secRow['section_code'],
            'section_type_code' => (string) $secRow['section_type_code'],
            'steno_division'    => $secRow['steno_division'] !== null ? (string) $secRow['steno_division'] : null,
            'table_id'          => $tableId,
            'table_name'        => $active['table_name'] ?? null,
            'table_code'        => $active['table_code'] ?? null,
            'scope_label'       => WorkspaceContext::formatAuditScope($active),
        ];
    }

    /**
     * Assert valid read-only/operational movement monitoring context across all 5 active roles.
     *
     * @param array<string, mixed> $authUser
     * @return array<string, mixed>
     */
    public static function assertMonitoringContext(array $authUser): array
    {
        $assignments = $authUser['assignments'] ?? [];
        if (!is_array($assignments) || count($assignments) !== 1 || empty($authUser['active_assignment'])) {
            throw new RuntimeException('Access denied: exactly one active organisational assignment is required.');
        }

        $active = $authUser['active_assignment'];
        $roleCode = (string) ($active['role_code'] ?? '');
        $scope = (string) ($active['assignment_scope'] ?? '');
        $perms = $authUser['permissions'] ?? [];

        $hasMovementAccess = in_array('AUDIT_VIEW_REPORTS', $perms, true)
            || in_array('MOVEMENT_DISPATCH', $perms, true)
            || in_array('MOVEMENT_RECEIVE', $perms, true);
        if (!$hasMovementAccess) {
            throw new RuntimeException('Access denied: insufficient permissions to view movement queues or history.');
        }

        return [
            'user_id'          => (int) $authUser['user_id'],
            'staff_id'         => (int) $authUser['staff_id'],
            'username'         => (string) $authUser['username'],
            'full_name'        => (string) $authUser['full_name'],
            'role_code'        => $roleCode,
            'assignment_scope' => $scope,
            'court_id'         => !empty($active['court_id']) ? (int) $active['court_id'] : null,
            'section_id'       => !empty($active['section_id']) ? (int) $active['section_id'] : null,
            'table_id'         => !empty($active['table_id']) ? (int) $active['table_id'] : null,
            'is_operational'   => in_array($roleCode, ['COMMON_FILING_STAFF', 'SECTION_STAFF', 'TABLE_STAFF'], true),
            'can_dispatch'     => in_array('MOVEMENT_DISPATCH', $perms, true) && in_array($roleCode, ['COMMON_FILING_STAFF', 'SECTION_STAFF', 'TABLE_STAFF'], true),
            'can_receive'      => in_array('MOVEMENT_RECEIVE', $perms, true) && in_array($roleCode, ['COMMON_FILING_STAFF', 'SECTION_STAFF', 'TABLE_STAFF'], true),
            'scope_label'      => WorkspaceContext::formatAuditScope($active),
        ];
    }

    /**
     * Strictly verify whether a physical entity's current verified custody belongs to $actor.
     *
     * @param array<string, mixed> $actor
     */
    public static function isEntityWithinActorCustody(array $actor, ?int $custodySectionId, ?int $custodyTableId): bool
    {
        if ($custodySectionId === null || $custodySectionId !== (int) $actor['section_id']) {
            return false;
        }
        if ($actor['role_code'] === 'TABLE_STAFF') {
            return $custodyTableId !== null && $custodyTableId === (int) $actor['table_id'];
        }
        return true;
    }

    /**
     * Strictly verify whether an active IN_TRANSIT internal movement is addressed to $actor's receiving scope.
     *
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $movement
     */
    public static function isMovementAddressedToActor(array $actor, array $movement): bool
    {
        if (
            ($movement['destination_type'] ?? '') !== 'INTERNAL'
            || ($movement['movement_status_code'] ?? '') !== 'IN_TRANSIT'
        ) {
            return false;
        }

        $destCourtId = isset($movement['destination_court_id']) && $movement['destination_court_id'] !== null
            ? (int) $movement['destination_court_id']
            : null;
        $destSectionId = isset($movement['destination_section_id']) && $movement['destination_section_id'] !== null
            ? (int) $movement['destination_section_id']
            : null;
        $destTableId = isset($movement['destination_table_id']) && $movement['destination_table_id'] !== null
            ? (int) $movement['destination_table_id']
            : null;

        if ($destSectionId === null || $destSectionId !== (int) $actor['section_id']) {
            return false;
        }

        if ($actor['role_code'] === 'COMMON_FILING_STAFF') {
            if ($destCourtId !== null) {
                return false;
            }
            if ($destTableId !== null && $actor['table_id'] !== null) {
                return $destTableId === (int) $actor['table_id'];
            }
            return true;
        }

        if ($actor['court_id'] === null || $destCourtId !== (int) $actor['court_id']) {
            return false;
        }

        if ($actor['role_code'] === 'TABLE_STAFF') {
            return $destTableId !== null && $destTableId === (int) $actor['table_id'];
        }

        // SECTION_STAFF may acknowledge section-level dispatches and supervise work-table dispatches in their section.
        return true;
    }

    /**
     * Compute real PostgreSQL movement & custody counts scoped cleanly to the authenticated user's assignment.
     *
     * @param array<string, mixed> $authUser
     * @return array{incoming_count: int, dispatched_in_transit: int, received_count: int, bundles_in_custody: int}
     */
    public static function getDashboardMovementStats(PDO $pdo, array $authUser): array
    {
        $ctx = self::assertMonitoringContext($authUser);
        $role = $ctx['role_code'];

        if ($role === 'SUPER_ADMIN') {
            $row = $pdo->query(
                "SELECT
                    (SELECT COUNT(*) FROM movements WHERE destination_type = 'INTERNAL' AND movement_status_code = 'IN_TRANSIT') AS incoming_count,
                    (SELECT COUNT(*) FROM movements WHERE movement_status_code IN ('IN_TRANSIT', 'DISPATCHED_EXTERNAL')) AS dispatched_in_transit,
                    (SELECT COUNT(*) FROM movement_receipts) AS received_count,
                    (SELECT COUNT(*) FROM case_bundles WHERE current_movement_status NOT IN ('IN_TRANSIT', 'DISPATCHED_EXTERNAL')) AS bundles_in_custody"
            )->fetch() ?: [];
            return [
                'incoming_count'        => (int) ($row['incoming_count'] ?? 0),
                'dispatched_in_transit' => (int) ($row['dispatched_in_transit'] ?? 0),
                'received_count'        => (int) ($row['received_count'] ?? 0),
                'bundles_in_custody'    => (int) ($row['bundles_in_custody'] ?? 0),
            ];
        }

        if ($role === 'COURT_ADMIN') {
            $cid = (int) $ctx['court_id'];
            $stmt = $pdo->prepare(
                "SELECT
                    (SELECT COUNT(*) FROM movements WHERE destination_court_id = :c1 AND movement_status_code = 'IN_TRANSIT') AS incoming_count,
                    (SELECT COUNT(*) FROM movements WHERE (source_court_id = :c2 OR destination_court_id = :c3) AND movement_status_code IN ('IN_TRANSIT', 'DISPATCHED_EXTERNAL')) AS dispatched_in_transit,
                    (SELECT COUNT(*) FROM movement_receipts WHERE receiving_court_id = :c4) AS received_count,
                    (SELECT COUNT(*) FROM case_bundles cb
                     JOIN sections s ON s.section_id = cb.current_section_id
                     WHERE s.court_id = :c5 AND cb.current_movement_status NOT IN ('IN_TRANSIT', 'DISPATCHED_EXTERNAL')) AS bundles_in_custody"
            );
            for ($i = 1; $i <= 5; $i++) {
                $stmt->bindValue(':c' . $i, $cid, PDO::PARAM_INT);
            }
            $stmt->execute();
            $row = $stmt->fetch() ?: [];
            return [
                'incoming_count'        => (int) ($row['incoming_count'] ?? 0),
                'dispatched_in_transit' => (int) ($row['dispatched_in_transit'] ?? 0),
                'received_count'        => (int) ($row['received_count'] ?? 0),
                'bundles_in_custody'    => (int) ($row['bundles_in_custody'] ?? 0),
            ];
        }

        $sid = (int) $ctx['section_id'];
        $tid = $ctx['table_id'];

        if ($role === 'TABLE_STAFF' && $tid !== null) {
            $stmt = $pdo->prepare(
                "SELECT
                    (SELECT COUNT(*) FROM movements
                     WHERE destination_type = 'INTERNAL' AND movement_status_code = 'IN_TRANSIT'
                       AND destination_section_id = :s1 AND destination_table_id = :t1) AS incoming_count,
                    (SELECT COUNT(*) FROM movements
                     WHERE source_section_id = :s2 AND source_table_id = :t2
                       AND movement_status_code IN ('IN_TRANSIT', 'DISPATCHED_EXTERNAL')) AS dispatched_in_transit,
                    (SELECT COUNT(*) FROM movement_receipts
                     WHERE receiving_section_id = :s3 AND receiving_table_id = :t3) AS received_count,
                    (SELECT COUNT(*) FROM case_bundles
                     WHERE current_section_id = :s4 AND current_table_id = :t4
                       AND current_movement_status NOT IN ('IN_TRANSIT', 'DISPATCHED_EXTERNAL')) AS bundles_in_custody"
            );
            $stmt->execute([
                ':s1' => $sid, ':t1' => $tid,
                ':s2' => $sid, ':t2' => $tid,
                ':s3' => $sid, ':t3' => $tid,
                ':s4' => $sid, ':t4' => $tid,
            ]);
        } else {
            $stmt = $pdo->prepare(
                "SELECT
                    (SELECT COUNT(*) FROM movements
                     WHERE destination_type = 'INTERNAL' AND movement_status_code = 'IN_TRANSIT'
                       AND destination_section_id = :s1) AS incoming_count,
                    (SELECT COUNT(*) FROM movements
                     WHERE source_section_id = :s2
                       AND movement_status_code IN ('IN_TRANSIT', 'DISPATCHED_EXTERNAL')) AS dispatched_in_transit,
                    (SELECT COUNT(*) FROM movement_receipts
                     WHERE receiving_section_id = :s3) AS received_count,
                    (SELECT COUNT(*) FROM case_bundles
                     WHERE current_section_id = :s4
                       AND current_movement_status NOT IN ('IN_TRANSIT', 'DISPATCHED_EXTERNAL')) AS bundles_in_custody"
            );
            $stmt->execute([':s1' => $sid, ':s2' => $sid, ':s3' => $sid, ':s4' => $sid]);
        }

        $row = $stmt->fetch() ?: [];
        return [
            'incoming_count'        => (int) ($row['incoming_count'] ?? 0),
            'dispatched_in_transit' => (int) ($row['dispatched_in_transit'] ?? 0),
            'received_count'        => (int) ($row['received_count'] ?? 0),
            'bundles_in_custody'    => (int) ($row['bundles_in_custody'] ?? 0),
        ];
    }

    /**
     * Format timestamp cleanly in Asia/Kolkata IST.
     */
    public static function formatKolkata(?string $ts): string
    {
        if ($ts === null || trim($ts) === '') {
            return '—';
        }
        try {
            $dt = new DateTimeImmutable($ts);
            return $dt->setTimezone(new DateTimeZone(self::DISPLAY_TIMEZONE))->format('Y-m-d H:i:s') . ' IST';
        } catch (Throwable $e) {
            return $ts;
        }
    }

    public static function buildLocationLabel(?string $courtName, string $sectionName, ?string $tableName): string
    {
        $parts = [];
        if ($courtName !== null && $courtName !== '') {
            $parts[] = $courtName;
        }
        if ($sectionName !== '') {
            $parts[] = $sectionName;
        }
        if ($tableName !== null && $tableName !== '') {
            $parts[] = $tableName;
        }
        return implode(' — ', $parts);
    }

    /**
     * Retrieve full bundle & independent document movement history for Case Details.
     *
     * @return array{bundle_movements: array<int, array<string, mixed>>, document_movements: array<int, array<string, mixed>>}
     */
    public static function getCaseMovementTimeline(PDO $pdo, int $caseId): array
    {
        $sql = "SELECT m.movement_id, m.tracked_entity_id, te.entity_kind,
                       m.movement_status_code, m.destination_type, m.other_destination_text,
                       m.dispatched_at, m.dispatch_remarks,
                       mp.purpose_code, mp.purpose_name,
                       sc.court_name AS source_court_name, ss.section_name AS source_section_name, st.table_name AS source_table_name,
                       ds.full_name AS dispatching_staff_name, du.username AS dispatched_by_username,
                       dc.court_name AS destination_court_name, dsec.section_name AS destination_section_name, dtbl.table_name AS destination_table_name,
                       mr.receipt_id, mr.received_at, mr.condition_notes,
                       rc.court_name AS receiving_court_name, rsec.section_name AS receiving_section_name, rtbl.table_name AS receiving_table_name,
                       rs.full_name AS receiving_staff_name, ru.username AS received_by_username,
                       cb.bundle_reference_number, d.document_id, d.document_title
                FROM movements m
                JOIN tracked_entities te ON te.tracked_entity_id = m.tracked_entity_id
                JOIN movement_purposes mp ON mp.purpose_id = m.purpose_id
                LEFT JOIN courts sc ON sc.court_id = m.source_court_id
                JOIN sections ss ON ss.section_id = m.source_section_id
                LEFT JOIN section_tables st ON st.table_id = m.source_table_id
                JOIN staff ds ON ds.staff_id = m.dispatching_staff_id
                JOIN users du ON du.user_id = m.dispatched_by_user_id
                LEFT JOIN courts dc ON dc.court_id = m.destination_court_id
                LEFT JOIN sections dsec ON dsec.section_id = m.destination_section_id
                LEFT JOIN section_tables dtbl ON dtbl.table_id = m.destination_table_id
                LEFT JOIN movement_receipts mr ON mr.movement_id = m.movement_id
                LEFT JOIN courts rc ON rc.court_id = mr.receiving_court_id
                LEFT JOIN sections rsec ON rsec.section_id = mr.receiving_section_id
                LEFT JOIN section_tables rtbl ON rtbl.table_id = mr.receiving_table_id
                LEFT JOIN staff rs ON rs.staff_id = mr.receiving_staff_id
                LEFT JOIN users ru ON ru.user_id = mr.acknowledged_by_user_id
                LEFT JOIN case_bundles cb ON cb.tracked_entity_id = m.tracked_entity_id
                LEFT JOIN documents d ON d.tracked_entity_id = m.tracked_entity_id
                WHERE (cb.case_id = :cid1) OR (d.case_id = :cid2)
                ORDER BY m.dispatched_at DESC, m.movement_id DESC";

        $stmt = $pdo->prepare($sql);
        $stmt->execute([':cid1' => $caseId, ':cid2' => $caseId]);
        $all = $stmt->fetchAll();

        $bundleMvs = [];
        $docMvs = [];
        foreach ($all as $row) {
            $row['source_label'] = self::buildLocationLabel(
                $row['source_court_name'] ?? null,
                (string) ($row['source_section_name'] ?? ''),
                $row['source_table_name'] ?? null
            );
            if (($row['destination_type'] ?? '') === 'OTHER') {
                $otherTxt = trim((string) ($row['other_destination_text'] ?? ''));
                $row['destination_label'] = $otherTxt === '' ? 'Other' : ('Other: ' . $otherTxt);
            } else {
                $row['destination_label'] = self::buildLocationLabel(
                    $row['destination_court_name'] ?? null,
                    (string) ($row['destination_section_name'] ?? ''),
                    $row['destination_table_name'] ?? null
                );
            }
            if (($row['entity_kind'] ?? '') === 'DOCUMENT') {
                $row['document_reference'] = QrCodeService::documentReferenceForId((int) $row['document_id']);
                $docMvs[] = $row;
            } else {
                $bundleMvs[] = $row;
            }
        }

        return [
            'bundle_movements'   => $bundleMvs,
            'document_movements' => $docMvs,
        ];
    }

    /**
     * Strictly scoped paginated listing of physical case bundles currently held in the actor's verified custody.
     * Excludes bundles that are IN_TRANSIT or DISPATCHED_EXTERNAL.
     *
     * @param array<string, mixed> $authUser
     * @return array{rows: array<int, array<string, mixed>>, total: int, page: int, per_page: int, total_pages: int}
     */
    public static function listBundlesInCustodyPaginated(
        PDO $pdo,
        array $authUser,
        string $search = '',
        int $page = 1,
        int $perPage = 15
    ): array {
        $ctx = self::assertMonitoringContext($authUser);
        $role = $ctx['role_code'];

        $where = ["cb.current_movement_status NOT IN ('IN_TRANSIT', 'DISPATCHED_EXTERNAL')"];
        $params = [];

        if ($role === 'COURT_ADMIN') {
            $where[] = 'csec.court_id = :cid';
            $params[':cid'] = (int) $ctx['court_id'];
        } elseif ($role === 'TABLE_STAFF' && $ctx['table_id'] !== null) {
            $where[] = 'cb.current_section_id = :sid AND cb.current_table_id = :tid';
            $params[':sid'] = (int) $ctx['section_id'];
            $params[':tid'] = (int) $ctx['table_id'];
        } elseif ($role !== 'SUPER_ADMIN') {
            $where[] = 'cb.current_section_id = :sid';
            $params[':sid'] = (int) $ctx['section_id'];
        }

        $cleanSearch = trim($search);
        if ($cleanSearch !== '') {
            $where[] = '(COALESCE(c.permanent_case_number, \'\') ILIKE :q OR c.temporary_case_number ILIKE :q OR cb.bundle_reference_number ILIKE :q)';
            $params[':q'] = '%' . $cleanSearch . '%';
        }

        $fromSql = "FROM case_bundles cb
                    JOIN cases c ON c.case_id = cb.case_id
                    JOIN sections csec ON csec.section_id = cb.current_section_id
                    LEFT JOIN courts ccrt ON ccrt.court_id = csec.court_id
                    LEFT JOIN section_tables ctbl ON ctbl.table_id = cb.current_table_id
                    LEFT JOIN sections bsec ON bsec.section_id = c.responsible_bench_section_id
                    LEFT JOIN courts bcrt ON bcrt.court_id = bsec.court_id
                    LEFT JOIN section_tables btbl ON btbl.table_id = c.responsible_bench_table_id
                    WHERE " . implode(' AND ', $where);

        $cntStmt = $pdo->prepare('SELECT COUNT(*) ' . $fromSql);
        $cntStmt->execute($params);
        $total = (int) $cntStmt->fetchColumn();

        $perPage = max(5, min(100, $perPage));
        $totalPages = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($totalPages, $page));
        $offset = ($page - 1) * $perPage;

        $dataSql = "SELECT cb.bundle_id, cb.case_id, cb.bundle_reference_number,
                           cb.current_movement_status, cb.last_verified_at,
                           c.permanent_case_number, c.temporary_case_number, c.case_type,
                           ccrt.court_name AS custody_court_name, csec.section_name AS custody_section_name, ctbl.table_name AS custody_table_name,
                           bcrt.court_name AS bench_court_name, bsec.section_name AS bench_section_name, btbl.table_name AS bench_table_name,
                           (SELECT COUNT(*) FROM documents d WHERE d.bundle_id = cb.bundle_id) AS total_docs,
                           (SELECT COUNT(*) FROM documents d WHERE d.bundle_id = cb.bundle_id AND d.physical_presence_status IN ('IN_BUNDLE', 'RETURNED_TO_BUNDLE')) AS in_bundle_docs,
                           (SELECT COUNT(*) FROM documents d WHERE d.bundle_id = cb.bundle_id AND d.physical_presence_status NOT IN ('IN_BUNDLE', 'RETURNED_TO_BUNDLE')) AS detached_docs
                    $fromSql
                    ORDER BY cb.last_verified_at DESC NULLS LAST, cb.bundle_id DESC
                    LIMIT :lim OFFSET :off";

        $stmt = $pdo->prepare($dataSql);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->bindValue(':lim', $perPage, PDO::PARAM_INT);
        $stmt->bindValue(':off', $offset, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll();

        foreach ($rows as &$r) {
            $r['custody_label'] = self::buildLocationLabel(
                $r['custody_court_name'] ?? null,
                (string) ($r['custody_section_name'] ?? 'Unassigned'),
                $r['custody_table_name'] ?? null
            );
            $r['responsible_bench_label'] = !empty($r['bench_section_name'])
                ? self::buildLocationLabel($r['bench_court_name'] ?? null, (string) $r['bench_section_name'], $r['bench_table_name'] ?? null)
                : null;
        }
        unset($r);

        return [
            'rows'        => $rows,
            'total'       => $total,
            'page'        => $page,
            'per_page'    => $perPage,
            'total_pages' => $totalPages,
        ];
    }
}

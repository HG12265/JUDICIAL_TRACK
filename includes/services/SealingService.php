<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Phase 08 Sealing Section Processing & Dispatch Readiness Service
 * Enforces strict single-role/single-assignment Sealing custody, physical receipt prerequisites,
 * atomic immutable bundle_sealing_records creation, duplicate/concurrency protection, and
 * mandatory Sealing -> Scrutiny checkpoint guards.
 */

if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(403);
    exit('Access denied.');
}

require_once __DIR__ . '/CustodyService.php';
require_once __DIR__ . '/CaseRegistrationService.php';
require_once __DIR__ . '/QrCodeService.php';

final class SealingService
{
    /**
     * Assert the authenticated user holds an active operational Sealing Section / Work Table assignment.
     * Rejects Super Admin, Court Admin, Common Filing, Scrutiny, and all non-Sealing sections.
     *
     * @param array<string, mixed> $authUser
     * @return array<string, mixed>
     */
    public static function assertSealingActor(
        PDO $pdo,
        array $authUser,
        ?string $requiredPermission = 'BUNDLE_SEAL',
        ?string $ip = null
    ): array {
        try {
            $actor = CustodyService::assertOperationalActor($pdo, $authUser, $requiredPermission);
        } catch (RuntimeException $e) {
            if (!empty($authUser['user_id'])) {
                $scope = !empty($authUser['active_assignment'])
                    ? WorkspaceContext::formatAuditScope($authUser['active_assignment'])
                    : 'UNASSIGNED';
                AuditService::log(
                    $pdo,
                    (int) $authUser['user_id'],
                    'DISPATCH_RECEIPT',
                    'UNAUTHORISED_SEALING_DENIED',
                    'bundle_sealing_records',
                    'ACCESS',
                    null,
                    ['scope' => $scope, 'reason' => $e->getMessage(), 'result' => 'DENIED'],
                    $ip
                );
            }
            throw $e;
        }

        if (($actor['section_type_code'] ?? '') !== 'SEALING' || $actor['court_id'] === null) {
            AuditService::log(
                $pdo,
                (int) $actor['user_id'],
                'DISPATCH_RECEIPT',
                'UNAUTHORISED_SEALING_DENIED',
                'bundle_sealing_records',
                'ACCESS',
                null,
                [
                    'scope'             => $actor['scope_label'],
                    'section_type_code' => $actor['section_type_code'] ?? '',
                    'reason'            => 'NON_SEALING_SECTION',
                    'result'            => 'DENIED',
                ],
                $ip
            );
            throw new RuntimeException('Access denied: physical sealing processing is restricted strictly to an assigned Court Sealing Section.');
        }

        return $actor;
    }

    /**
     * Dynamically inspect whether a user assignment belongs to a Court Sealing Section.
     *
     * @param array<string, mixed> $authUser
     */
    public static function isSealingAssignment(array $authUser): bool
    {
        $active = $authUser['active_assignment'] ?? null;
        if (!is_array($active)) {
            return false;
        }
        $roleCode = (string) ($active['role_code'] ?? '');
        $secType = (string) ($active['section_type_code'] ?? '');
        return in_array($roleCode, ['SECTION_STAFF', 'TABLE_STAFF'], true)
            && $secType === 'SEALING'
            && !empty($active['court_id'])
            && !empty($active['section_id']);
    }

    /**
     * Retrieve the latest confirmed movement receipt matching the actor's Sealing Section/Table scope.
     * Returns null if the latest movement is not an acknowledged RECEIPT into this scope.
     *
     * @param array<string, mixed> $actor
     * @return array<string, mixed>|null
     */
    public static function findEligibleReceiptForSealing(
        PDO $pdo,
        array $actor,
        int $trackedEntityId,
        bool $forUpdate = false
    ): ?array {
        $lockSql = $forUpdate ? ' FOR UPDATE OF m' : '';
        $stmt = $pdo->prepare(
            "SELECT m.movement_id, m.tracked_entity_id, m.movement_status_code,
                    m.source_court_id, m.source_section_id, m.source_table_id,
                    m.dispatched_at, m.dispatch_remarks,
                    sc.court_name AS source_court_name,
                    ss.section_name AS source_section_name,
                    st.table_name AS source_table_name,
                    mr.receipt_id, mr.receiving_court_id, mr.receiving_section_id,
                    mr.receiving_table_id, mr.receiving_staff_id, mr.received_at,
                    mr.condition_notes, rst.full_name AS receiving_staff_name
             FROM movements m
             LEFT JOIN movement_receipts mr ON mr.movement_id = m.movement_id
             LEFT JOIN courts sc ON sc.court_id = m.source_court_id
             JOIN sections ss ON ss.section_id = m.source_section_id
             LEFT JOIN section_tables st ON st.table_id = m.source_table_id
             LEFT JOIN staff rst ON rst.staff_id = mr.receiving_staff_id
             WHERE m.tracked_entity_id = :teid
             ORDER BY m.dispatched_at DESC, m.movement_id DESC
             LIMIT 1" . $lockSql
        );
        $stmt->execute([':teid' => $trackedEntityId]);
        $row = $stmt->fetch();
        if ($row === false) {
            return null;
        }

        if ($forUpdate && !empty($row['receipt_id'])) {
            $mrLock = $pdo->prepare('SELECT receipt_id FROM movement_receipts WHERE receipt_id = :rid FOR UPDATE');
            $mrLock->execute([':rid' => (int) $row['receipt_id']]);
            $mrLock->fetchColumn();
        }

        if (
            (string) $row['movement_status_code'] !== 'RECEIVED'
            || empty($row['receipt_id'])
            || (int) $row['receiving_section_id'] !== (int) $actor['section_id']
            || (int) ($row['receiving_court_id'] ?? 0) !== (int) $actor['court_id']
        ) {
            return null;
        }

        if ($actor['role_code'] === 'TABLE_STAFF') {
            if ($row['receiving_table_id'] === null || (int) $row['receiving_table_id'] !== (int) $actor['table_id']) {
                return null;
            }
        }

        return $row;
    }

    /**
     * Evaluate whether a CASE_BUNDLE (or parent bundle of a DOCUMENT) holds a verified sealing completion
     * matching the bundle's current Sealing custody stage.
     *
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $bundleRow
     * @return array{sealed: bool, reason: string, latest_sealing_record_id: ?int}
     */
    public static function checkBundleSealedForActor(PDO $pdo, array $actor, array $bundleRow): array
    {
        if (($actor['section_type_code'] ?? '') !== 'SEALING') {
            return ['sealed' => true, 'reason' => '', 'latest_sealing_record_id' => null];
        }

        $sealingStatus = (string) ($bundleRow['sealing_status'] ?? 'NOT_APPLICABLE');
        $latestSealRecId = !empty($bundleRow['latest_sealing_record_id']) ? (int) $bundleRow['latest_sealing_record_id'] : null;
        $bundleId = (int) ($bundleRow['bundle_id'] ?? 0);
        $teId = (int) ($bundleRow['bundle_tracked_entity_id'] ?? ($bundleRow['tracked_entity_id'] ?? 0));

        if ($sealingStatus !== 'SEALED' || $latestSealRecId === null) {
            return [
                'sealed'                   => false,
                'reason'                   => 'Dispatch blocked: this physical case bundle is Pending Sealing. Complete Physical Sealing Confirmation before dispatching.',
                'latest_sealing_record_id' => null,
            ];
        }

        $recStmt = $pdo->prepare(
            'SELECT sealing_record_id, receipt_id, sealing_section_id, court_id
             FROM bundle_sealing_records
             WHERE sealing_record_id = :srid AND bundle_id = :bid
             LIMIT 1'
        );
        $recStmt->execute([':srid' => $latestSealRecId, ':bid' => $bundleId]);
        $sealRec = $recStmt->fetch();
        if (
            $sealRec === false
            || (int) $sealRec['sealing_section_id'] !== (int) $actor['section_id']
            || (int) $sealRec['court_id'] !== (int) $actor['court_id']
        ) {
            return [
                'sealed'                   => false,
                'reason'                   => 'Dispatch blocked: no verified sealing record exists for this bundle inside your Sealing Section.',
                'latest_sealing_record_id' => null,
            ];
        }

        $latestMvRec = $teId > 0 ? self::findEligibleReceiptForSealing($pdo, $actor, $teId, false) : null;
        if ($latestMvRec === null || (int) $latestMvRec['receipt_id'] !== (int) $sealRec['receipt_id']) {
            return [
                'sealed'                   => false,
                'reason'                   => 'Dispatch blocked: bundle sealing confirmation is missing for the current Sealing Section receipt.',
                'latest_sealing_record_id' => null,
            ];
        }

        return [
            'sealed'                   => true,
            'reason'                   => '',
            'latest_sealing_record_id' => (int) $sealRec['sealing_record_id'],
        ];
    }

    /**
     * Scoped dashboard summary metrics strictly backed by PostgreSQL for Sealing Section / Table Staff.
     *
     * @param array<string, mixed> $authUser
     * @return array{
     *     pending_sealing_count: int,
     *     legacy_unsealed_count: int,
     *     sealed_ready_count: int,
     *     sealed_in_transit_count: int,
     *     sealed_received_next_count: int,
     *     sealed_total_count: int
     * }
     */
    public static function getSealingDashboardStats(PDO $pdo, array $authUser): array
    {
        $actor = self::assertSealingActor($pdo, $authUser, null);
        $sid = (int) $actor['section_id'];
        $cid = (int) $actor['court_id'];
        $tid = $actor['role_code'] === 'TABLE_STAFF' ? (int) $actor['table_id'] : null;

        $custodyWhere = 'cb.current_section_id = :sid1' . ($tid !== null ? ' AND cb.current_table_id = :tid1' : '');
        $sealScopeWhere = 'bsr.court_id = :cid2 AND bsr.sealing_section_id = :sid2' . ($tid !== null ? ' AND bsr.sealing_table_id = :tid2' : '');

        $pendingSql = "SELECT
                COUNT(*) AS pending_cnt,
                COUNT(*) FILTER (WHERE cb.sealing_status = 'NOT_APPLICABLE') AS legacy_cnt
             FROM case_bundles cb
             JOIN LATERAL (
                 SELECT m.movement_id, m.movement_status_code, mr.receipt_id,
                        mr.receiving_court_id, mr.receiving_section_id, mr.receiving_table_id
                 FROM movements m
                 LEFT JOIN movement_receipts mr ON mr.movement_id = m.movement_id
                 WHERE m.tracked_entity_id = cb.tracked_entity_id
                 ORDER BY m.dispatched_at DESC, m.movement_id DESC
                 LIMIT 1
             ) lm ON TRUE
             WHERE $custodyWhere
               AND cb.responsible_court_id = :cid1
               AND cb.current_movement_status NOT IN ('IN_TRANSIT', 'DISPATCHED_EXTERNAL')
               AND lm.movement_status_code = 'RECEIVED'
               AND lm.receipt_id IS NOT NULL
               AND lm.receiving_section_id = :sid1_rec"
               . ($tid !== null ? ' AND lm.receiving_table_id = :tid1_rec' : '') . "
               AND NOT EXISTS (
                   SELECT 1 FROM bundle_sealing_records bsr WHERE bsr.receipt_id = lm.receipt_id
               )";

        $pStmt = $pdo->prepare($pendingSql);
        $pStmt->bindValue(':sid1', $sid, PDO::PARAM_INT);
        $pStmt->bindValue(':cid1', $cid, PDO::PARAM_INT);
        $pStmt->bindValue(':sid1_rec', $sid, PDO::PARAM_INT);
        if ($tid !== null) {
            $pStmt->bindValue(':tid1', $tid, PDO::PARAM_INT);
            $pStmt->bindValue(':tid1_rec', $tid, PDO::PARAM_INT);
        }
        $pStmt->execute();
        $pRow = $pStmt->fetch() ?: [];

        $sealedSql = "SELECT
                COUNT(*) FILTER (
                    WHERE cb.latest_sealing_record_id = bsr.sealing_record_id
                      AND cb.current_section_id = bsr.sealing_section_id"
                      . ($tid !== null ? ' AND cb.current_table_id = bsr.sealing_table_id' : '') . "
                      AND cb.current_movement_status NOT IN ('IN_TRANSIT', 'DISPATCHED_EXTERNAL')
                ) AS ready_cnt,
                COUNT(*) FILTER (
                    WHERE cb.latest_sealing_record_id = bsr.sealing_record_id
                      AND cb.current_movement_status IN ('IN_TRANSIT', 'DISPATCHED_EXTERNAL')
                ) AS in_transit_cnt,
                COUNT(*) FILTER (
                    WHERE cb.latest_sealing_record_id <> bsr.sealing_record_id
                       OR (cb.current_section_id <> bsr.sealing_section_id AND cb.current_movement_status = 'RECEIVED')
                ) AS received_next_cnt,
                COUNT(*) AS total_cnt
             FROM bundle_sealing_records bsr
             JOIN case_bundles cb ON cb.bundle_id = bsr.bundle_id
             WHERE $sealScopeWhere";

        $sStmt = $pdo->prepare($sealedSql);
        $sStmt->bindValue(':cid2', $cid, PDO::PARAM_INT);
        $sStmt->bindValue(':sid2', $sid, PDO::PARAM_INT);
        if ($tid !== null) {
            $sStmt->bindValue(':tid2', $tid, PDO::PARAM_INT);
        }
        $sStmt->execute();
        $sRow = $sStmt->fetch() ?: [];

        return [
            'pending_sealing_count'      => (int) ($pRow['pending_cnt'] ?? 0),
            'legacy_unsealed_count'      => (int) ($pRow['legacy_cnt'] ?? 0),
            'sealed_ready_count'         => (int) ($sRow['ready_cnt'] ?? 0),
            'sealed_in_transit_count'    => (int) ($sRow['in_transit_cnt'] ?? 0),
            'sealed_received_next_count' => (int) ($sRow['received_next_cnt'] ?? 0),
            'sealed_total_count'         => (int) ($sRow['total_cnt'] ?? 0),
        ];
    }

    /**
     * Paginated list of physical case bundles in Sealing custody awaiting sealing confirmation.
     * Excludes individual documents, un-received bundles, and IN_TRANSIT bundles.
     *
     * @param array<string, mixed> $authUser
     * @return array{rows: array<int, array<string, mixed>>, total: int, page: int, per_page: int, total_pages: int}
     */
    public static function listPendingSealingPaginated(
        PDO $pdo,
        array $authUser,
        string $search = '',
        int $page = 1,
        int $perPage = 15
    ): array {
        $actor = self::assertSealingActor($pdo, $authUser, null);
        $sid = (int) $actor['section_id'];
        $cid = (int) $actor['court_id'];
        $tid = $actor['role_code'] === 'TABLE_STAFF' ? (int) $actor['table_id'] : null;

        $where = [
            'cb.current_section_id = :sid',
            'cb.responsible_court_id = :cid',
            "cb.current_movement_status NOT IN ('IN_TRANSIT', 'DISPATCHED_EXTERNAL')",
            "lm.movement_status_code = 'RECEIVED'",
            'lm.receipt_id IS NOT NULL',
            'lm.receiving_section_id = :sid_rec',
            'NOT EXISTS (SELECT 1 FROM bundle_sealing_records bsr WHERE bsr.receipt_id = lm.receipt_id)',
        ];
        $params = [
            ':sid'     => $sid,
            ':cid'     => $cid,
            ':sid_rec' => $sid,
        ];

        if ($tid !== null) {
            $where[] = 'cb.current_table_id = :tid';
            $where[] = 'lm.receiving_table_id = :tid_rec';
            $params[':tid'] = $tid;
            $params[':tid_rec'] = $tid;
        }

        $cleanSearch = trim($search);
        if ($cleanSearch !== '') {
            $where[] = '(c.temporary_case_number ILIKE :q OR cb.bundle_reference_number ILIKE :q OR c.case_type ILIKE :q)';
            $params[':q'] = '%' . $cleanSearch . '%';
        }

        $fromSql = "FROM case_bundles cb
                    JOIN cases c ON c.case_id = cb.case_id
                    JOIN LATERAL (
                        SELECT m.movement_id, m.movement_status_code,
                               m.source_court_id, m.source_section_id, m.source_table_id,
                               mr.receipt_id, mr.receiving_section_id, mr.receiving_table_id,
                               mr.received_at, mr.receiving_staff_id
                        FROM movements m
                        LEFT JOIN movement_receipts mr ON mr.movement_id = m.movement_id
                        WHERE m.tracked_entity_id = cb.tracked_entity_id
                        ORDER BY m.dispatched_at DESC, m.movement_id DESC
                        LIMIT 1
                    ) lm ON TRUE
                    LEFT JOIN courts sc ON sc.court_id = lm.source_court_id
                    JOIN sections ss ON ss.section_id = lm.source_section_id
                    LEFT JOIN section_tables st ON st.table_id = lm.source_table_id
                    LEFT JOIN staff rst ON rst.staff_id = lm.receiving_staff_id
                    WHERE " . implode(' AND ', $where);

        $cntStmt = $pdo->prepare('SELECT COUNT(*) ' . $fromSql);
        $cntStmt->execute($params);
        $total = (int) $cntStmt->fetchColumn();

        $perPage = max(5, min(100, $perPage));
        $totalPages = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($totalPages, $page));
        $offset = ($page - 1) * $perPage;

        $dataSql = "SELECT cb.bundle_id, cb.case_id, cb.tracked_entity_id, cb.bundle_reference_number,
                           cb.sealing_status, cb.current_movement_status,
                           c.temporary_case_number, c.permanent_case_number, c.case_type, c.filing_date,
                           lm.movement_id, lm.receipt_id, lm.received_at,
                           sc.court_name AS source_court_name, ss.section_name AS source_section_name, st.table_name AS source_table_name,
                           rst.full_name AS receiving_staff_name,
                           (SELECT COUNT(*) FROM documents d WHERE d.bundle_id = cb.bundle_id) AS document_count
                    $fromSql
                    ORDER BY lm.received_at DESC, cb.bundle_id DESC
                    LIMIT :lim OFFSET :off";

        $dataStmt = $pdo->prepare($dataSql);
        foreach ($params as $k => $v) {
            $dataStmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $dataStmt->bindValue(':lim', $perPage, PDO::PARAM_INT);
        $dataStmt->bindValue(':off', $offset, PDO::PARAM_INT);
        $dataStmt->execute();
        $rows = $dataStmt->fetchAll();

        foreach ($rows as &$r) {
            $r['received_from_label'] = CustodyService::buildLocationLabel(
                $r['source_court_name'] ?? null,
                (string) $r['source_section_name'],
                $r['source_table_name'] ?? null
            );
            $r['case_type_label'] = CaseRegistrationService::SUPPORTED_CASE_TYPES[$r['case_type']] ?? (string) $r['case_type'];
            $r['is_legacy_pre_phase08'] = ($r['sealing_status'] ?? '') === 'NOT_APPLICABLE';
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

    /**
     * Load validated read-only details for Physical Sealing Confirmation page.
     * Enforces court, section, table custody, confirmed receipt, non-transit, and non-duplicate rules.
     *
     * @param array<string, mixed> $authUser
     * @return array<string, mixed>
     */
    public static function getPendingSealingBundleDetails(PDO $pdo, array $authUser, int $bundleId, ?string $ip = null): array
    {
        $actor = self::assertSealingActor($pdo, $authUser, 'BUNDLE_SEAL', $ip);

        $stmt = $pdo->prepare(
            "SELECT cb.bundle_id, cb.case_id, cb.tracked_entity_id, cb.bundle_reference_number,
                    cb.responsible_court_id, cb.current_section_id, cb.current_table_id,
                    cb.current_movement_status, cb.sealing_status, cb.latest_sealing_record_id,
                    c.temporary_case_number, c.permanent_case_number, c.case_type, c.case_title, c.filing_date,
                    cs.court_name AS custody_court_name, sec.section_name AS custody_section_name, tbl.table_name AS custody_table_name,
                    (SELECT COUNT(*) FROM documents d WHERE d.bundle_id = cb.bundle_id) AS document_count
             FROM case_bundles cb
             JOIN cases c ON c.case_id = cb.case_id
             LEFT JOIN sections sec ON sec.section_id = cb.current_section_id
             LEFT JOIN courts cs ON cs.court_id = sec.court_id
             LEFT JOIN section_tables tbl ON tbl.table_id = cb.current_table_id
             WHERE cb.bundle_id = :bid
             LIMIT 1"
        );
        $stmt->execute([':bid' => $bundleId]);
        $row = $stmt->fetch();

        if ($row === false) {
            throw new RuntimeException('Selected case bundle does not exist.');
        }

        if (
            (int) $row['responsible_court_id'] !== (int) $actor['court_id']
            || !CustodyService::isEntityWithinActorCustody(
                $actor,
                $row['current_section_id'] !== null ? (int) $row['current_section_id'] : null,
                $row['current_table_id'] !== null ? (int) $row['current_table_id'] : null
            )
        ) {
            AuditService::log(
                $pdo,
                (int) $actor['user_id'],
                'DISPATCH_RECEIPT',
                'UNAUTHORISED_SEALING_DENIED',
                'case_bundles',
                (string) $bundleId,
                null,
                ['scope' => $actor['scope_label'], 'reason' => 'NOT_IN_CUSTODY', 'result' => 'DENIED'],
                $ip
            );
            throw new RuntimeException('Sealing denied: this case bundle is outside your verified physical Sealing custody.');
        }

        if (in_array((string) $row['current_movement_status'], ['IN_TRANSIT', 'DISPATCHED_EXTERNAL'], true)) {
            throw new RuntimeException('Cannot confirm sealing while this case bundle is IN TRANSIT.');
        }

        $receipt = self::findEligibleReceiptForSealing($pdo, $actor, (int) $row['tracked_entity_id'], false);
        if ($receipt === null) {
            throw new RuntimeException('Cannot confirm sealing before physical receipt acknowledgement into your Sealing Section.');
        }

        $dupStmt = $pdo->prepare('SELECT sealing_record_id FROM bundle_sealing_records WHERE receipt_id = :rid LIMIT 1');
        $dupStmt->execute([':rid' => (int) $receipt['receipt_id']]);
        if ($dupStmt->fetchColumn() !== false || (string) $row['sealing_status'] === 'SEALED') {
            throw new RuntimeException('This case bundle has already been sealed for the current receipt.');
        }

        $row['case_type_label'] = CaseRegistrationService::SUPPORTED_CASE_TYPES[$row['case_type']] ?? (string) $row['case_type'];
        $row['custody_label'] = CustodyService::buildLocationLabel(
            $row['custody_court_name'] ?? null,
            (string) ($row['custody_section_name'] ?? 'Unassigned'),
            $row['custody_table_name'] ?? null
        );
        $row['receipt'] = $receipt;
        $row['received_from_label'] = CustodyService::buildLocationLabel(
            $receipt['source_court_name'] ?? null,
            (string) $receipt['source_section_name'],
            $receipt['source_table_name'] ?? null
        );

        return $row;
    }

    /**
     * Atomically record physical sealing completion for a received case bundle.
     *
     * @param array<string, mixed> $authUser
     * @return array<string, mixed>
     */
    public static function confirmBundleSealing(
        PDO $pdo,
        array $authUser,
        int $bundleId,
        string $remarks = '',
        ?string $ip = null
    ): array {
        $actor = self::assertSealingActor($pdo, $authUser, 'BUNDLE_SEAL', $ip);
        $cleanRemarks = Validator::cleanString($remarks, 1000);

        $auditDenied = null;
        $pdo->beginTransaction();
        try {
            $bStmt = $pdo->prepare(
                "SELECT cb.*, c.temporary_case_number, c.permanent_case_number, c.case_type
                 FROM case_bundles cb
                 JOIN cases c ON c.case_id = cb.case_id
                 WHERE cb.bundle_id = :bid
                 FOR UPDATE OF cb, c"
            );
            $bStmt->execute([':bid' => $bundleId]);
            $bundle = $bStmt->fetch();

            if ($bundle === false) {
                throw new RuntimeException('Case bundle record not found.');
            }

            if (
                (int) $bundle['responsible_court_id'] !== (int) $actor['court_id']
                || !CustodyService::isEntityWithinActorCustody(
                    $actor,
                    $bundle['current_section_id'] !== null ? (int) $bundle['current_section_id'] : null,
                    $bundle['current_table_id'] !== null ? (int) $bundle['current_table_id'] : null
                )
            ) {
                $auditDenied = [
                    'action' => 'UNAUTHORISED_SEALING_DENIED',
                    'table'  => 'case_bundles',
                    'id'     => (string) $bundleId,
                    'after'  => ['scope' => $actor['scope_label'], 'reason' => 'NOT_IN_CUSTODY', 'result' => 'DENIED'],
                ];
                throw new RuntimeException('Sealing denied: this case bundle is outside your verified physical Sealing custody.');
            }

            if (in_array((string) $bundle['current_movement_status'], ['IN_TRANSIT', 'DISPATCHED_EXTERNAL'], true)) {
                throw new RuntimeException('Sealing denied: bundle is currently in transit and cannot be sealed.');
            }

            $receipt = self::findEligibleReceiptForSealing($pdo, $actor, (int) $bundle['tracked_entity_id'], true);
            if ($receipt === null) {
                $auditDenied = [
                    'action' => 'UNAUTHORISED_SEALING_DENIED',
                    'table'  => 'case_bundles',
                    'id'     => (string) $bundleId,
                    'after'  => ['scope' => $actor['scope_label'], 'reason' => 'NO_CONFIRMED_RECEIPT', 'result' => 'DENIED'],
                ];
                throw new RuntimeException('Sealing denied: physical receipt acknowledgement is required before confirming sealing.');
            }

            $receiptId = (int) $receipt['receipt_id'];
            $dupStmt = $pdo->prepare('SELECT sealing_record_id FROM bundle_sealing_records WHERE receipt_id = :rid FOR UPDATE');
            $dupStmt->execute([':rid' => $receiptId]);
            if ($dupStmt->fetchColumn() !== false || (string) $bundle['sealing_status'] === 'SEALED') {
                $auditDenied = [
                    'action' => 'DUPLICATE_SEALING_REJECTED',
                    'table'  => 'bundle_sealing_records',
                    'id'     => (string) $bundleId,
                    'after'  => ['scope' => $actor['scope_label'], 'receipt_id' => $receiptId, 'result' => 'DENIED'],
                ];
                throw new RuntimeException('Duplicate sealing rejected: this bundle has already been sealed for this receipt.');
            }

            $insSeal = $pdo->prepare(
                "INSERT INTO bundle_sealing_records (
                    bundle_id, case_id, receipt_id, sealing_stage, court_id,
                    sealing_section_id, sealing_table_id, sealed_by_staff_id,
                    sealed_by_user_id, sealed_at, sealing_remarks
                 ) VALUES (
                    :bid, :cid, :rid, 'INITIAL_SEALING', :courtid,
                    :secid, :tblid, :staffid,
                    :userid, NOW(), :remarks
                 )
                 RETURNING sealing_record_id, sealed_at"
            );
            $insSeal->bindValue(':bid', (int) $bundle['bundle_id'], PDO::PARAM_INT);
            $insSeal->bindValue(':cid', (int) $bundle['case_id'], PDO::PARAM_INT);
            $insSeal->bindValue(':rid', $receiptId, PDO::PARAM_INT);
            $insSeal->bindValue(':courtid', (int) $actor['court_id'], PDO::PARAM_INT);
            $insSeal->bindValue(':secid', (int) $actor['section_id'], PDO::PARAM_INT);
            $insSeal->bindValue(':tblid', $actor['table_id'], $actor['table_id'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $insSeal->bindValue(':staffid', (int) $actor['staff_id'], PDO::PARAM_INT);
            $insSeal->bindValue(':userid', (int) $actor['user_id'], PDO::PARAM_INT);
            $insSeal->bindValue(':remarks', $cleanRemarks === '' ? null : $cleanRemarks, $cleanRemarks === '' ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $insSeal->execute();
            $sealRow = $insSeal->fetch();
            $sealingRecordId = (int) $sealRow['sealing_record_id'];

            $updB = $pdo->prepare(
                "UPDATE case_bundles
                 SET sealing_status = 'SEALED',
                     latest_sealing_record_id = :srid,
                     updated_by = :uby
                 WHERE bundle_id = :bid"
            );
            $updB->execute([
                ':srid' => $sealingRecordId,
                ':uby'  => (int) $actor['user_id'],
                ':bid'  => (int) $bundle['bundle_id'],
            ]);

            AuditService::log(
                $pdo,
                (int) $actor['user_id'],
                'DISPATCH_RECEIPT',
                'BUNDLE_SEALING_COMPLETED',
                'bundle_sealing_records',
                (string) $sealingRecordId,
                [
                    'bundle_id'      => (int) $bundle['bundle_id'],
                    'sealing_status' => (string) $bundle['sealing_status'],
                ],
                [
                    'scope'                   => $actor['scope_label'],
                    'bundle_id'               => (int) $bundle['bundle_id'],
                    'case_id'                 => (int) $bundle['case_id'],
                    'bundle_ref'              => (string) $bundle['bundle_reference_number'],
                    'receipt_id'              => $receiptId,
                    'sealing_status'          => 'SEALED',
                    'sealing_remarks_present' => $cleanRemarks !== '',
                    'result'                  => 'SUCCESS',
                ],
                $ip
            );

            $pdo->commit();

            return [
                'sealing_record_id'     => $sealingRecordId,
                'bundle_id'             => (int) $bundle['bundle_id'],
                'case_id'               => (int) $bundle['case_id'],
                'bundle_ref'            => (string) $bundle['bundle_reference_number'],
                'temporary_case_number' => (string) $bundle['temporary_case_number'],
                'sealing_status'        => 'SEALED',
                'sealed_by'             => $actor['full_name'] . ' (' . $actor['username'] . ')',
                'sealed_at_ist'         => CustodyService::formatKolkata((string) $sealRow['sealed_at']),
                'scope_label'           => $actor['scope_label'],
            ];
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ((string) $e->getCode() === '23505') {
                AuditService::log(
                    $pdo,
                    (int) $actor['user_id'],
                    'DISPATCH_RECEIPT',
                    'DUPLICATE_SEALING_REJECTED',
                    'bundle_sealing_records',
                    (string) $bundleId,
                    null,
                    ['scope' => $actor['scope_label'], 'sqlstate' => '23505', 'result' => 'DENIED'],
                    $ip
                );
                throw new RuntimeException('Duplicate sealing rejected: this bundle has already been sealed for this receipt.');
            }
            throw $e;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($auditDenied !== null) {
                AuditService::log(
                    $pdo,
                    (int) $actor['user_id'],
                    'DISPATCH_RECEIPT',
                    $auditDenied['action'],
                    $auditDenied['table'],
                    $auditDenied['id'],
                    null,
                    $auditDenied['after'],
                    $ip
                );
            }
            throw $e;
        }
    }

    /**
     * Paginated list of sealed bundles completed inside the actor's Sealing Section/Table scope.
     *
     * @param array<string, mixed> $authUser
     * @return array{rows: array<int, array<string, mixed>>, total: int, page: int, per_page: int, total_pages: int}
     */
    public static function listSealedBundlesPaginated(
        PDO $pdo,
        array $authUser,
        string $search = '',
        string $readinessFilter = '',
        int $page = 1,
        int $perPage = 15
    ): array {
        $actor = self::assertSealingActor($pdo, $authUser, null);
        $sid = (int) $actor['section_id'];
        $cid = (int) $actor['court_id'];
        $tid = $actor['role_code'] === 'TABLE_STAFF' ? (int) $actor['table_id'] : null;

        $where = [
            'bsr.court_id = :cid',
            'bsr.sealing_section_id = :sid',
        ];
        $params = [
            ':cid' => $cid,
            ':sid' => $sid,
        ];

        if ($tid !== null) {
            $where[] = 'bsr.sealing_table_id = :tid';
            $params[':tid'] = $tid;
        }

        $cleanSearch = trim($search);
        if ($cleanSearch !== '') {
            $where[] = '(c.temporary_case_number ILIKE :q OR cb.bundle_reference_number ILIKE :q OR st.full_name ILIKE :q)';
            $params[':q'] = '%' . $cleanSearch . '%';
        }

        $readinessExpr = "CASE
            WHEN cb.latest_sealing_record_id = bsr.sealing_record_id
             AND cb.current_section_id = bsr.sealing_section_id"
             . ($tid !== null ? ' AND cb.current_table_id = bsr.sealing_table_id' : '') . "
             AND cb.current_movement_status NOT IN ('IN_TRANSIT', 'DISPATCHED_EXTERNAL')
            THEN 'READY_FOR_DISPATCH'
            WHEN cb.latest_sealing_record_id = bsr.sealing_record_id
             AND cb.current_movement_status IN ('IN_TRANSIT', 'DISPATCHED_EXTERNAL')
            THEN 'IN_TRANSIT'
            ELSE 'RECEIVED_BY_NEXT_SECTION'
        END";

        $cleanFilter = strtoupper(trim($readinessFilter));
        if (in_array($cleanFilter, ['READY_FOR_DISPATCH', 'IN_TRANSIT', 'RECEIVED_BY_NEXT_SECTION'], true)) {
            $where[] = "($readinessExpr) = :rfilter";
            $params[':rfilter'] = $cleanFilter;
        }

        $fromSql = "FROM bundle_sealing_records bsr
                    JOIN case_bundles cb ON cb.bundle_id = bsr.bundle_id
                    JOIN cases c ON c.case_id = bsr.case_id
                    JOIN staff st ON st.staff_id = bsr.sealed_by_staff_id
                    JOIN users u ON u.user_id = bsr.sealed_by_user_id
                    LEFT JOIN sections csec ON csec.section_id = cb.current_section_id
                    LEFT JOIN courts ccrt ON ccrt.court_id = csec.court_id
                    LEFT JOIN section_tables ctbl ON ctbl.table_id = cb.current_table_id
                    WHERE " . implode(' AND ', $where);

        $cntStmt = $pdo->prepare('SELECT COUNT(*) ' . $fromSql);
        $cntStmt->execute($params);
        $total = (int) $cntStmt->fetchColumn();

        $perPage = max(5, min(100, $perPage));
        $totalPages = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($totalPages, $page));
        $offset = ($page - 1) * $perPage;

        $dataSql = "SELECT bsr.sealing_record_id, bsr.bundle_id, bsr.case_id, bsr.receipt_id,
                           bsr.sealed_at, bsr.sealing_remarks,
                           cb.bundle_reference_number, cb.current_movement_status, cb.sealing_status,
                           c.temporary_case_number, c.permanent_case_number, c.case_type,
                           st.full_name AS sealed_by_name, u.username AS sealed_by_username,
                           ccrt.court_name AS custody_court_name, csec.section_name AS custody_section_name, ctbl.table_name AS custody_table_name,
                           ($readinessExpr) AS readiness_code
                    $fromSql
                    ORDER BY bsr.sealed_at DESC, bsr.sealing_record_id DESC
                    LIMIT :lim OFFSET :off";

        $dataStmt = $pdo->prepare($dataSql);
        foreach ($params as $k => $v) {
            $dataStmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $dataStmt->bindValue(':lim', $perPage, PDO::PARAM_INT);
        $dataStmt->bindValue(':off', $offset, PDO::PARAM_INT);
        $dataStmt->execute();
        $rows = $dataStmt->fetchAll();

        foreach ($rows as &$r) {
            $r['custody_label'] = CustodyService::buildLocationLabel(
                $r['custody_court_name'] ?? null,
                (string) ($r['custody_section_name'] ?? 'Unassigned'),
                $r['custody_table_name'] ?? null
            );
            $r['readiness_label'] = match ($r['readiness_code']) {
                'READY_FOR_DISPATCH'       => 'Sealed — Ready for Dispatch',
                'IN_TRANSIT'               => 'Sealed — In Transit',
                'RECEIVED_BY_NEXT_SECTION' => 'Sealed — Received by Next Section',
                default                    => 'Sealed',
            };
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

    /**
     * Scoped read-only Bundle Details & Chronological Timeline for Sealing Section staff
     * (when bundle is currently in Sealing custody OR has a Sealing record / receipt in that section).
     *
     * @param array<string, mixed> $authUser
     * @return array<string, mixed>|null
     */
    public static function getBundleDetailsForSealingWorkspace(PDO $pdo, array $authUser, int $bundleId): ?array
    {
        $actor = self::assertSealingActor($pdo, $authUser, null);
        $sid = (int) $actor['section_id'];
        $cid = (int) $actor['court_id'];
        $tid = $actor['role_code'] === 'TABLE_STAFF' ? (int) $actor['table_id'] : null;

        $stmt = $pdo->prepare(
            "SELECT cb.*, c.temporary_case_number, c.permanent_case_number, c.case_type, c.case_title,
                    c.filing_date, c.case_status_code, c.original_court_id, c.intended_sealing_section_id,
                    rc.court_name AS responsible_court_name,
                    cs.court_name AS custody_court_name, sec.section_name AS custody_section_name, tbl.table_name AS custody_table_name,
                    st.full_name AS custodian_full_name,
                    seal_sec.section_name AS intended_sealing_name,
                    bsr.sealing_record_id, bsr.sealed_at, bsr.sealing_remarks,
                    seal_staff.full_name AS sealed_by_name, seal_user.username AS sealed_by_username
             FROM case_bundles cb
             JOIN cases c ON c.case_id = cb.case_id
             JOIN courts rc ON rc.court_id = cb.responsible_court_id
             LEFT JOIN sections sec ON sec.section_id = cb.current_section_id
             LEFT JOIN courts cs ON cs.court_id = sec.court_id
             LEFT JOIN section_tables tbl ON tbl.table_id = cb.current_table_id
             LEFT JOIN staff st ON st.staff_id = cb.current_custodian_staff_id
             LEFT JOIN sections seal_sec ON seal_sec.section_id = c.intended_sealing_section_id
             LEFT JOIN bundle_sealing_records bsr ON bsr.sealing_record_id = cb.latest_sealing_record_id
             LEFT JOIN staff seal_staff ON seal_staff.staff_id = bsr.sealed_by_staff_id
             LEFT JOIN users seal_user ON seal_user.user_id = bsr.sealed_by_user_id
             WHERE cb.bundle_id = :bid AND cb.responsible_court_id = :cid
             LIMIT 1"
        );
        $stmt->execute([':bid' => $bundleId, ':cid' => $cid]);
        $bundle = $stmt->fetch();
        if ($bundle === false) {
            return null;
        }

        // Verify actor's section/table has custody, active/completed movement, or sealing record for this bundle
        $inCustody = CustodyService::isEntityWithinActorCustody(
            $actor,
            $bundle['current_section_id'] !== null ? (int) $bundle['current_section_id'] : null,
            $bundle['current_table_id'] !== null ? (int) $bundle['current_table_id'] : null
        );
        $hasRelation = $inCustody;
        if (!$hasRelation) {
            $relSql = "SELECT 1 FROM movements m
                       LEFT JOIN movement_receipts mr ON mr.movement_id = m.movement_id
                       WHERE m.tracked_entity_id = :teid
                         AND (m.source_section_id = :s1 OR m.destination_section_id = :s2 OR mr.receiving_section_id = :s3)";
            $relParams = [':teid' => (int) $bundle['tracked_entity_id'], ':s1' => $sid, ':s2' => $sid, ':s3' => $sid];
            if ($tid !== null) {
                $relSql .= ' AND (m.source_table_id = :t1 OR m.destination_table_id = :t2 OR mr.receiving_table_id = :t3)';
                $relParams[':t1'] = $tid;
                $relParams[':t2'] = $tid;
                $relParams[':t3'] = $tid;
            }
            $relSql .= ' LIMIT 1';
            $relStmt = $pdo->prepare($relSql);
            $relStmt->execute($relParams);
            $hasRelation = $relStmt->fetchColumn() !== false;
        }

        if (!$hasRelation) {
            return null;
        }

        $docStmt = $pdo->prepare(
            "SELECT d.document_id, d.document_title, d.page_count, d.bundle_order_index,
                    d.physical_presence_status, d.current_movement_status,
                    dt.type_name AS document_type_name
             FROM documents d
             JOIN document_types dt ON dt.document_type_id = d.document_type_id
             WHERE d.bundle_id = :bid
             ORDER BY d.bundle_order_index ASC, d.document_id ASC"
        );
        $docStmt->execute([':bid' => $bundleId]);
        $docs = $docStmt->fetchAll();
        foreach ($docs as &$doc) {
            $doc['document_reference'] = QrCodeService::documentReferenceForId((int) $doc['document_id']);
        }
        unset($doc);

        $latestReceipt = $inCustody && !in_array((string) $bundle['current_movement_status'], ['IN_TRANSIT', 'DISPATCHED_EXTERNAL'], true)
            ? self::findEligibleReceiptForSealing($pdo, $actor, (int) $bundle['tracked_entity_id'], false)
            : null;
        $canSealNow = false;
        if ($latestReceipt !== null) {
            $chkSeal = $pdo->prepare('SELECT 1 FROM bundle_sealing_records WHERE receipt_id = :rid LIMIT 1');
            $chkSeal->execute([':rid' => (int) $latestReceipt['receipt_id']]);
            $canSealNow = $chkSeal->fetchColumn() === false && (string) $bundle['sealing_status'] !== 'SEALED';
        }

        $bundle['case_type_label'] = CaseRegistrationService::SUPPORTED_CASE_TYPES[$bundle['case_type']] ?? (string) $bundle['case_type'];
        $bundle['custody_label'] = CustodyService::buildLocationLabel(
            $bundle['custody_court_name'] ?? null,
            (string) ($bundle['custody_section_name'] ?? 'Unassigned'),
            $bundle['custody_table_name'] ?? null
        );
        $bundle['can_seal_now'] = $canSealNow;
        $bundle['can_dispatch_now'] = $inCustody
            && !in_array((string) $bundle['current_movement_status'], ['IN_TRANSIT', 'DISPATCHED_EXTERNAL'], true)
            && self::checkBundleSealedForActor($pdo, $actor, $bundle)['sealed'];
        $bundle['documents'] = $docs;
        $bundle['movement_timeline'] = CustodyService::getCaseMovementTimeline($pdo, (int) $bundle['case_id']);

        return $bundle;
    }
}

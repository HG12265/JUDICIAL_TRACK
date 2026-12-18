<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Phase 09 Scrutiny (Sheristadar) Verification, Discrepancy & Permanent Number Service
 * Enforces strict single-role/single-assignment Scrutiny custody, physical sealing prerequisite,
 * active document index verification, atomic permanent case number assignment, and dispatch checkpoint guards.
 */

if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(403);
    exit('Access denied.');
}

require_once __DIR__ . '/CustodyService.php';
require_once __DIR__ . '/CaseRegistrationService.php';
require_once __DIR__ . '/QrCodeService.php';

final class ScrutinyService
{
    public const DISCREPANCY_CATEGORIES = [
        'MISSING_DOCUMENT'    => 'Missing Document',
        'INCORRECT_DOCUMENT'  => 'Incorrect Document',
        'PAGE_COUNT_MISMATCH' => 'Page Count Mismatch',
        'UNVERIFIED_DOCUMENT' => 'Unverified Document',
        'OTHER_DISCREPANCY'   => 'Other Discrepancy',
    ];

    /**
     * Dynamically inspect whether a user assignment belongs to a Court Scrutiny (Sheristadar) Section.
     *
     * @param array<string, mixed> $authUser
     */
    public static function isScrutinyAssignment(array $authUser): bool
    {
        $active = $authUser['active_assignment'] ?? null;
        if (!is_array($active)) {
            return false;
        }
        $roleCode = (string) ($active['role_code'] ?? '');
        $secType = (string) ($active['section_type_code'] ?? '');
        return in_array($roleCode, ['SECTION_STAFF', 'TABLE_STAFF'], true)
            && $secType === 'SCRUTINY'
            && !empty($active['court_id'])
            && !empty($active['section_id']);
    }

    /**
     * Assert active operational Scrutiny Section / Work Table assignment and required permission.
     * Rejects Super Admin, Court Admin, Common Filing, Sealing, Bench Clerk, and all non-Scrutiny scopes.
     *
     * @param array<string, mixed> $authUser
     * @return array<string, mixed>
     */
    public static function assertScrutinyActor(
        PDO $pdo,
        array $authUser,
        ?string $requiredPermission = 'CASE_VERIFY_PERMANENT',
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
                    'CASE_REGISTRATION',
                    'UNAUTHORISED_SCRUTINY_DENIED',
                    'scrutiny_records',
                    'ACCESS',
                    null,
                    ['scope' => $scope, 'reason' => $e->getMessage(), 'result' => 'DENIED'],
                    $ip
                );
            }
            throw $e;
        }

        if (($actor['section_type_code'] ?? '') !== 'SCRUTINY' || $actor['court_id'] === null) {
            AuditService::log(
                $pdo,
                (int) $actor['user_id'],
                'CASE_REGISTRATION',
                'UNAUTHORISED_SCRUTINY_DENIED',
                'scrutiny_records',
                'ACCESS',
                null,
                [
                    'scope'             => $actor['scope_label'],
                    'section_type_code' => $actor['section_type_code'] ?? '',
                    'reason'            => 'NON_SCRUTINY_SECTION',
                    'result'            => 'DENIED',
                ],
                $ip
            );
            throw new RuntimeException('Access denied: Scrutiny processing is restricted strictly to an assigned Court Scrutiny (Sheristadar) Section.');
        }

        return $actor;
    }

    /**
     * Validate manual Permanent Case Number entry without inventing an official court format.
     *
     * @return array{number: string, year: ?int}
     */
    public static function validatePermanentCaseNumber(string $rawNumber): array
    {
        $clean = preg_replace('/\s+/', ' ', trim($rawNumber));
        $clean = is_string($clean) ? $clean : '';
        if ($clean === '') {
            throw new InvalidArgumentException('Permanent Case Number is required.');
        }
        $len = mb_strlen($clean, 'UTF-8');
        if ($len < 2 || $len > 80) {
            throw new InvalidArgumentException('Permanent Case Number must be between 2 and 80 characters.');
        }
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9\/\-\.\(\)\s]{1,79}$/', $clean) !== 1 || preg_match('/[A-Za-z0-9]/', $clean) !== 1) {
            throw new InvalidArgumentException('Permanent Case Number contains invalid characters. Use letters, digits, spaces, /, -, ., or parentheses.');
        }

        $year = null;
        if (preg_match('/\b((?:19|20)\d{2})\b$/', $clean, $m) === 1) {
            $yearVal = (int) $m[1];
            if ($yearVal >= 1900 && $yearVal <= 2100) {
                $year = $yearVal;
            }
        }

        return ['number' => $clean, 'year' => $year];
    }

    /**
     * Retrieve the latest confirmed movement receipt matching the actor's Scrutiny Section/Table scope.
     *
     * @param array<string, mixed> $actor
     * @return array<string, mixed>|null
     */
    public static function findEligibleReceiptForScrutiny(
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
     * Enforce mandatory Scrutiny completion, permanent number assignment, active index match,
     * and zero open discrepancies before Scrutiny Section/Table can dispatch (Internal or Other).
     *
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $bundleRow
     * @return array{verified: bool, reason: string, latest_scrutiny_record_id: ?int}
     */
    public static function checkBundleVerifiedForScrutinyDispatch(PDO $pdo, array $actor, array $bundleRow): array
    {
        if (($actor['section_type_code'] ?? '') !== 'SCRUTINY') {
            return ['verified' => true, 'reason' => '', 'latest_scrutiny_record_id' => null];
        }

        $caseId = (int) ($bundleRow['case_id'] ?? 0);
        $bundleId = (int) ($bundleRow['bundle_id'] ?? 0);
        $permNo = trim((string) ($bundleRow['permanent_case_number'] ?? ''));
        $scrutStatus = (string) ($bundleRow['scrutiny_status'] ?? 'NOT_APPLICABLE');
        $latestRecId = !empty($bundleRow['latest_scrutiny_record_id']) ? (int) $bundleRow['latest_scrutiny_record_id'] : null;

        if ($permNo === '' || $scrutStatus !== 'VERIFIED' || $latestRecId === null) {
            return [
                'verified'                  => false,
                'reason'                    => 'Dispatch blocked: complete document verification and permanent case number assignment under Pending Scrutiny before dispatching.',
                'latest_scrutiny_record_id' => null,
            ];
        }

        $discStmt = $pdo->prepare(
            "SELECT COUNT(*) FROM scrutiny_discrepancies WHERE case_id = :cid AND resolution_status = 'OPEN'"
        );
        $discStmt->execute([':cid' => $caseId]);
        if ((int) $discStmt->fetchColumn() > 0) {
            return [
                'verified'                  => false,
                'reason'                    => 'Dispatch blocked: an unresolved document discrepancy remains open for this case.',
                'latest_scrutiny_record_id' => null,
            ];
        }

        $srStmt = $pdo->prepare(
            "SELECT sr.scrutiny_record_id, sr.index_version_id, sr.verification_result, sr.assigned_permanent_number,
                    (SELECT div.index_version_id FROM document_index_versions div WHERE div.bundle_id = :bid AND div.is_current = TRUE LIMIT 1) AS active_index_version_id
             FROM scrutiny_records sr
             WHERE sr.scrutiny_record_id = :srid AND sr.case_id = :cid AND sr.bundle_id = :bid2
             LIMIT 1"
        );
        $srStmt->execute([':srid' => $latestRecId, ':cid' => $caseId, ':bid' => $bundleId, ':bid2' => $bundleId]);
        $sr = $srStmt->fetch();

        if ($sr === false || (string) $sr['verification_result'] !== 'VERIFIED' || trim((string) $sr['assigned_permanent_number']) === '') {
            return [
                'verified'                  => false,
                'reason'                    => 'Dispatch blocked: valid Scrutiny verification completion record is missing.',
                'latest_scrutiny_record_id' => null,
            ];
        }

        if ((int) $sr['index_version_id'] !== (int) $sr['active_index_version_id']) {
            return [
                'verified'                  => false,
                'reason'                    => 'Dispatch blocked: the bundle document index changed after Scrutiny verification and must be re-verified.',
                'latest_scrutiny_record_id' => null,
            ];
        }

        return [
            'verified'                  => true,
            'reason'                    => '',
            'latest_scrutiny_record_id' => (int) $sr['scrutiny_record_id'],
        ];
    }

    /**
     * Scoped dashboard summary metrics strictly backed by PostgreSQL for Scrutiny Section / Table Staff.
     *
     * @param array<string, mixed> $authUser
     * @return array{
     *     pending_scrutiny_count: int,
     *     discrepancy_open_count: int,
     *     completed_scrutiny_count: int,
     *     ready_for_dispatch_count: int,
     *     outgoing_in_transit_count: int
     * }
     */
    public static function getScrutinyDashboardStats(PDO $pdo, array $authUser): array
    {
        $actor = self::assertScrutinyActor($pdo, $authUser, null);
        $sid = (int) $actor['section_id'];
        $cid = (int) $actor['court_id'];
        $tid = $actor['role_code'] === 'TABLE_STAFF' ? (int) $actor['table_id'] : null;

        $pendingSql = "SELECT
                COUNT(*) AS pending_cnt,
                COUNT(*) FILTER (
                    WHERE cb.scrutiny_status = 'DISCREPANCY_RECORDED'
                       OR EXISTS (SELECT 1 FROM scrutiny_discrepancies sd WHERE sd.case_id = cb.case_id AND sd.resolution_status = 'OPEN')
                ) AS disc_cnt
             FROM case_bundles cb
             JOIN cases c ON c.case_id = cb.case_id
             JOIN LATERAL (
                 SELECT m.movement_id, m.movement_status_code, mr.receipt_id,
                        mr.receiving_section_id, mr.receiving_table_id
                 FROM movements m
                 LEFT JOIN movement_receipts mr ON mr.movement_id = m.movement_id
                 WHERE m.tracked_entity_id = cb.tracked_entity_id
                 ORDER BY m.dispatched_at DESC, m.movement_id DESC
                 LIMIT 1
             ) lm ON TRUE
             WHERE cb.current_section_id = :sid1
               AND cb.responsible_court_id = :cid1
               AND c.original_court_id = :cid1_orig
               AND c.permanent_case_number IS NULL
               AND cb.sealing_status = 'SEALED'
               AND cb.latest_sealing_record_id IS NOT NULL
               AND cb.current_movement_status NOT IN ('IN_TRANSIT', 'DISPATCHED_EXTERNAL')
               AND lm.movement_status_code = 'RECEIVED'
               AND lm.receipt_id IS NOT NULL
               AND lm.receiving_section_id = :sid1_rec"
               . ($tid !== null ? ' AND cb.current_table_id = :tid1 AND lm.receiving_table_id = :tid1_rec' : '') . "
               AND NOT EXISTS (
                   SELECT 1 FROM scrutiny_records sr
                   WHERE sr.case_id = cb.case_id AND sr.scrutiny_stage = 'INITIAL_SCRUTINY' AND sr.verification_result = 'VERIFIED'
               )";

        $pStmt = $pdo->prepare($pendingSql);
        $pStmt->bindValue(':sid1', $sid, PDO::PARAM_INT);
        $pStmt->bindValue(':cid1', $cid, PDO::PARAM_INT);
        $pStmt->bindValue(':cid1_orig', $cid, PDO::PARAM_INT);
        $pStmt->bindValue(':sid1_rec', $sid, PDO::PARAM_INT);
        if ($tid !== null) {
            $pStmt->bindValue(':tid1', $tid, PDO::PARAM_INT);
            $pStmt->bindValue(':tid1_rec', $tid, PDO::PARAM_INT);
        }
        $pStmt->execute();
        $pRow = $pStmt->fetch() ?: [];

        $compSql = "SELECT
                COUNT(*) AS total_cnt,
                COUNT(*) FILTER (
                    WHERE cb.latest_scrutiny_record_id = sr.scrutiny_record_id
                      AND cb.current_section_id = sr.scrutiny_section_id"
                      . ($tid !== null ? ' AND cb.current_table_id = sr.scrutiny_table_id' : '') . "
                      AND cb.current_movement_status NOT IN ('IN_TRANSIT', 'DISPATCHED_EXTERNAL')
                ) AS ready_cnt,
                COUNT(*) FILTER (
                    WHERE cb.latest_scrutiny_record_id = sr.scrutiny_record_id
                      AND cb.current_movement_status IN ('IN_TRANSIT', 'DISPATCHED_EXTERNAL')
                ) AS in_transit_cnt
             FROM scrutiny_records sr
             JOIN case_bundles cb ON cb.bundle_id = sr.bundle_id
             WHERE sr.court_id = :cid2
               AND sr.scrutiny_section_id = :sid2
               AND sr.verification_result = 'VERIFIED'"
               . ($tid !== null ? ' AND sr.scrutiny_table_id = :tid2' : '');

        $cStmt = $pdo->prepare($compSql);
        $cStmt->bindValue(':cid2', $cid, PDO::PARAM_INT);
        $cStmt->bindValue(':sid2', $sid, PDO::PARAM_INT);
        if ($tid !== null) {
            $cStmt->bindValue(':tid2', $tid, PDO::PARAM_INT);
        }
        $cStmt->execute();
        $cRow = $cStmt->fetch() ?: [];

        return [
            'pending_scrutiny_count'    => (int) ($pRow['pending_cnt'] ?? 0),
            'discrepancy_open_count'    => (int) ($pRow['disc_cnt'] ?? 0),
            'completed_scrutiny_count'  => (int) ($cRow['total_cnt'] ?? 0),
            'ready_for_dispatch_count'  => (int) ($cRow['ready_cnt'] ?? 0),
            'outgoing_in_transit_count' => (int) ($cRow['in_transit_cnt'] ?? 0),
        ];
    }

    /**
     * Paginated list of sealed case bundles in Scrutiny custody awaiting initial verification.
     *
     * @param array<string, mixed> $authUser
     * @return array{rows: array<int, array<string, mixed>>, total: int, page: int, per_page: int, total_pages: int}
     */
    public static function listPendingScrutinyPaginated(
        PDO $pdo,
        array $authUser,
        string $search = '',
        int $page = 1,
        int $perPage = 15
    ): array {
        $actor = self::assertScrutinyActor($pdo, $authUser, null);
        $sid = (int) $actor['section_id'];
        $cid = (int) $actor['court_id'];
        $tid = $actor['role_code'] === 'TABLE_STAFF' ? (int) $actor['table_id'] : null;

        $where = [
            'cb.current_section_id = :sid',
            'cb.responsible_court_id = :cid',
            'c.original_court_id = :cid_orig',
            'c.permanent_case_number IS NULL',
            "cb.sealing_status = 'SEALED'",
            'cb.latest_sealing_record_id IS NOT NULL',
            "cb.current_movement_status NOT IN ('IN_TRANSIT', 'DISPATCHED_EXTERNAL')",
            "lm.movement_status_code = 'RECEIVED'",
            'lm.receipt_id IS NOT NULL',
            'lm.receiving_section_id = :sid_rec',
            "NOT EXISTS (SELECT 1 FROM scrutiny_records sr WHERE sr.case_id = cb.case_id AND sr.scrutiny_stage = 'INITIAL_SCRUTINY' AND sr.verification_result = 'VERIFIED')",
        ];
        $params = [
            ':sid'      => $sid,
            ':cid'      => $cid,
            ':cid_orig' => $cid,
            ':sid_rec'  => $sid,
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
                           cb.sealing_status, cb.scrutiny_status, cb.current_movement_status,
                           c.temporary_case_number, c.case_type, c.filing_date,
                           lm.movement_id, lm.receipt_id, lm.received_at,
                           sc.court_name AS source_court_name, ss.section_name AS source_section_name, st.table_name AS source_table_name,
                           rst.full_name AS receiving_staff_name,
                           (SELECT COUNT(*) FROM documents d WHERE d.bundle_id = cb.bundle_id) AS document_count,
                           (SELECT COUNT(*) FROM scrutiny_discrepancies sd WHERE sd.case_id = cb.case_id AND sd.resolution_status = 'OPEN') AS open_discrepancy_count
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
            $hasDisc = ((int) ($r['open_discrepancy_count'] ?? 0)) > 0 || ($r['scrutiny_status'] ?? '') === 'DISCREPANCY_RECORDED';
            $r['scrutiny_status_label'] = $hasDisc ? 'Discrepancy Recorded' : 'Pending Scrutiny';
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
     * Load read-only & verification-eligible bundle details for Verify Case screen.
     *
     * @param array<string, mixed> $authUser
     * @return array<string, mixed>
     */
    public static function getPendingScrutinyBundleDetails(
        PDO $pdo,
        array $authUser,
        int $bundleId,
        bool $auditStart = false,
        ?string $ip = null
    ): array {
        $actor = self::assertScrutinyActor($pdo, $authUser, 'CASE_VERIFY_PERMANENT', $ip);

        $stmt = $pdo->prepare(
            "SELECT cb.bundle_id, cb.case_id, cb.tracked_entity_id, cb.bundle_reference_number,
                    cb.responsible_court_id, cb.current_section_id, cb.current_table_id,
                    cb.current_movement_status, cb.sealing_status, cb.latest_sealing_record_id,
                    cb.scrutiny_status, cb.latest_scrutiny_record_id,
                    c.temporary_case_number, c.permanent_case_number, c.case_type, c.case_title, c.filing_date,
                    c.original_court_id, c.case_status_code,
                    cs.court_name AS custody_court_name, sec.section_name AS custody_section_name, tbl.table_name AS custody_table_name,
                    bsr.sealed_at, seal_st.full_name AS sealed_by_name
             FROM case_bundles cb
             JOIN cases c ON c.case_id = cb.case_id
             LEFT JOIN sections sec ON sec.section_id = cb.current_section_id
             LEFT JOIN courts cs ON cs.court_id = sec.court_id
             LEFT JOIN section_tables tbl ON tbl.table_id = cb.current_table_id
             LEFT JOIN bundle_sealing_records bsr ON bsr.sealing_record_id = cb.latest_sealing_record_id
             LEFT JOIN staff seal_st ON seal_st.staff_id = bsr.sealed_by_staff_id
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
            || (int) $row['original_court_id'] !== (int) $actor['court_id']
            || !CustodyService::isEntityWithinActorCustody(
                $actor,
                $row['current_section_id'] !== null ? (int) $row['current_section_id'] : null,
                $row['current_table_id'] !== null ? (int) $row['current_table_id'] : null
            )
        ) {
            AuditService::log(
                $pdo,
                (int) $actor['user_id'],
                'CASE_REGISTRATION',
                'UNAUTHORISED_SCRUTINY_DENIED',
                'case_bundles',
                (string) $bundleId,
                null,
                ['scope' => $actor['scope_label'], 'reason' => 'NOT_IN_CUSTODY', 'result' => 'DENIED'],
                $ip
            );
            throw new RuntimeException('Scrutiny access denied: this case bundle is outside your verified Scrutiny custody.');
        }

        if (in_array((string) $row['current_movement_status'], ['IN_TRANSIT', 'DISPATCHED_EXTERNAL'], true)) {
            throw new RuntimeException('Cannot verify documents while this bundle is IN TRANSIT.');
        }

        if ((string) $row['sealing_status'] !== 'SEALED' || empty($row['latest_sealing_record_id'])) {
            throw new RuntimeException('This case bundle has not completed initial physical sealing and cannot enter Scrutiny verification.');
        }

        if (!empty($row['permanent_case_number'])) {
            throw new RuntimeException('A permanent case number is already assigned to this case. Initial Scrutiny cannot reassign permanent case numbers.');
        }

        $dupStmt = $pdo->prepare(
            "SELECT scrutiny_record_id FROM scrutiny_records
             WHERE case_id = :cid AND scrutiny_stage = 'INITIAL_SCRUTINY' AND verification_result = 'VERIFIED'
             LIMIT 1"
        );
        $dupStmt->execute([':cid' => (int) $row['case_id']]);
        if ($dupStmt->fetchColumn() !== false) {
            throw new RuntimeException('Initial Scrutiny verification has already been completed for this case.');
        }

        $receipt = self::findEligibleReceiptForScrutiny($pdo, $actor, (int) $row['tracked_entity_id'], false);
        if ($receipt === null) {
            throw new RuntimeException('Cannot verify documents before physical receipt acknowledgement into your Scrutiny scope.');
        }

        $idxStmt = $pdo->prepare(
            'SELECT index_version_id, version_number, change_reason, created_at
             FROM document_index_versions
             WHERE bundle_id = :bid AND is_current = TRUE
             LIMIT 1'
        );
        $idxStmt->execute([':bid' => $bundleId]);
        $activeIndex = $idxStmt->fetch();
        if ($activeIndex === false) {
            throw new RuntimeException('No active document index version exists for this bundle.');
        }

        $entriesStmt = $pdo->prepare(
            "SELECT die.index_entry_id, die.sequence_no, die.page_range_label, die.entry_notes,
                    d.document_id, d.document_title, d.page_count, d.physical_presence_status, d.current_movement_status,
                    dt.type_name AS document_type_name
             FROM document_index_entries die
             JOIN documents d ON d.document_id = die.document_id
             JOIN document_types dt ON dt.document_type_id = d.document_type_id
             WHERE die.index_version_id = :ivid
             ORDER BY die.sequence_no ASC, d.document_id ASC"
        );
        $entriesStmt->execute([':ivid' => (int) $activeIndex['index_version_id']]);
        $docs = $entriesStmt->fetchAll();
        foreach ($docs as &$doc) {
            $doc['document_reference'] = QrCodeService::documentReferenceForId((int) $doc['document_id']);
            $doc['is_physically_present'] = in_array((string) $doc['physical_presence_status'], ['IN_BUNDLE', 'RETURNED_TO_BUNDLE'], true);
        }
        unset($doc);

        $discStmt = $pdo->prepare(
            "SELECT sd.*, d.document_title, st.full_name AS recorded_by_name, u.username AS recorded_by_username,
                    rst.full_name AS resolved_by_name, ru.username AS resolved_by_username
             FROM scrutiny_discrepancies sd
             LEFT JOIN documents d ON d.document_id = sd.document_id
             JOIN staff st ON st.staff_id = sd.recorded_by_staff_id
             JOIN users u ON u.user_id = sd.recorded_by_user_id
             LEFT JOIN staff rst ON rst.staff_id = sd.resolved_by_staff_id
             LEFT JOIN users ru ON ru.user_id = sd.resolved_by_user_id
             WHERE sd.case_id = :cid
             ORDER BY sd.recorded_at DESC, sd.discrepancy_id DESC"
        );
        $discStmt->execute([':cid' => (int) $row['case_id']]);
        $discrepancies = $discStmt->fetchAll();
        $openCount = 0;
        foreach ($discrepancies as &$dItem) {
            if (!empty($dItem['document_id'])) {
                $dItem['document_reference'] = QrCodeService::documentReferenceForId((int) $dItem['document_id']);
            }
            $dItem['category_label'] = self::DISCREPANCY_CATEGORIES[$dItem['discrepancy_category']] ?? (string) $dItem['discrepancy_category'];
            if (($dItem['resolution_status'] ?? '') === 'OPEN') {
                $openCount++;
            }
        }
        unset($dItem);

        $histStmt = $pdo->prepare(
            "SELECT sr.scrutiny_record_id, sr.verification_result, sr.verified_at, sr.scrutiny_remarks,
                    div.version_number AS index_version_number, st.full_name AS staff_name
             FROM scrutiny_records sr
             JOIN document_index_versions div ON div.index_version_id = sr.index_version_id
             JOIN staff st ON st.staff_id = sr.verified_by_staff_id
             WHERE sr.case_id = :cid
             ORDER BY sr.verified_at DESC, sr.scrutiny_record_id DESC"
        );
        $histStmt->execute([':cid' => (int) $row['case_id']]);

        $row['case_type_label'] = CaseRegistrationService::SUPPORTED_CASE_TYPES[$row['case_type']] ?? (string) $row['case_type'];
        $row['custody_label'] = CustodyService::buildLocationLabel(
            $row['custody_court_name'] ?? null,
            (string) ($row['custody_section_name'] ?? 'Unassigned'),
            $row['custody_table_name'] ?? null
        );
        $row['received_from_label'] = CustodyService::buildLocationLabel(
            $receipt['source_court_name'] ?? null,
            (string) $receipt['source_section_name'],
            $receipt['source_table_name'] ?? null
        );
        $row['receipt'] = $receipt;
        $row['active_index'] = $activeIndex;
        $row['documents'] = $docs;
        $row['discrepancies'] = $discrepancies;
        $row['open_discrepancy_count'] = $openCount;
        $row['verification_attempts'] = $histStmt->fetchAll();

        if ($auditStart) {
            AuditService::log(
                $pdo,
                (int) $actor['user_id'],
                'CASE_REGISTRATION',
                'SCRUTINY_VERIFICATION_STARTED',
                'case_bundles',
                (string) $bundleId,
                null,
                [
                    'scope'            => $actor['scope_label'],
                    'case_id'          => (int) $row['case_id'],
                    'bundle_ref'       => (string) $row['bundle_reference_number'],
                    'index_version_id' => (int) $activeIndex['index_version_id'],
                    'result'           => 'OPENED',
                ],
                $ip
            );
        }

        return $row;
    }

    /**
     * Record a document or bundle verification discrepancy and block completion until resolved.
     *
     * @param array<string, mixed> $authUser
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function recordDiscrepancy(
        PDO $pdo,
        array $authUser,
        int $bundleId,
        array $input,
        ?string $ip = null
    ): array {
        $actor = self::assertScrutinyActor($pdo, $authUser, 'CASE_VERIFY_PERMANENT', $ip);
        $category = strtoupper(Validator::cleanString((string) ($input['discrepancy_category'] ?? ''), 40));
        if (!array_key_exists($category, self::DISCREPANCY_CATEGORIES)) {
            throw new InvalidArgumentException('Select a valid discrepancy category.');
        }
        $remarks = Validator::requireNonEmpty((string) ($input['discrepancy_remarks'] ?? ''), 'Discrepancy Remarks', 1000);
        $docIdRaw = $input['document_id'] ?? null;
        $targetDocId = ($docIdRaw === null || trim((string) $docIdRaw) === '')
            ? null
            : Validator::validatePositiveInt($docIdRaw, 'Affected Document');

        $pdo->beginTransaction();
        try {
            $bStmt = $pdo->prepare(
                "SELECT cb.*, c.temporary_case_number, c.permanent_case_number, c.original_court_id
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
                || (int) $bundle['original_court_id'] !== (int) $actor['court_id']
                || !CustodyService::isEntityWithinActorCustody(
                    $actor,
                    $bundle['current_section_id'] !== null ? (int) $bundle['current_section_id'] : null,
                    $bundle['current_table_id'] !== null ? (int) $bundle['current_table_id'] : null
                )
            ) {
                throw new RuntimeException('Access denied: bundle is outside your verified Scrutiny custody.');
            }
            if (in_array((string) $bundle['current_movement_status'], ['IN_TRANSIT', 'DISPATCHED_EXTERNAL'], true)) {
                throw new RuntimeException('Cannot record a discrepancy while the bundle is in transit.');
            }
            if ((string) $bundle['sealing_status'] !== 'SEALED' || empty($bundle['latest_sealing_record_id'])) {
                throw new RuntimeException('Cannot record Scrutiny discrepancy before initial sealing completion.');
            }
            if (!empty($bundle['permanent_case_number'])) {
                throw new RuntimeException('Cannot record initial Scrutiny discrepancy on a case already assigned a permanent case number.');
            }

            $receipt = self::findEligibleReceiptForScrutiny($pdo, $actor, (int) $bundle['tracked_entity_id'], true);
            if ($receipt === null) {
                throw new RuntimeException('Physical receipt acknowledgement into Scrutiny is required before recording verification results.');
            }

            $idxStmt = $pdo->prepare(
                'SELECT index_version_id FROM document_index_versions WHERE bundle_id = :bid AND is_current = TRUE LIMIT 1 FOR UPDATE'
            );
            $idxStmt->execute([':bid' => $bundleId]);
            $indexVersionId = (int) $idxStmt->fetchColumn();
            if ($indexVersionId <= 0) {
                throw new RuntimeException('Active document index version not found.');
            }

            $entriesStmt = $pdo->prepare(
                'SELECT index_entry_id, document_id FROM document_index_entries WHERE index_version_id = :ivid ORDER BY sequence_no ASC'
            );
            $entriesStmt->execute([':ivid' => $indexVersionId]);
            $entries = $entriesStmt->fetchAll();

            $docExists = false;
            if ($targetDocId === null) {
                $docExists = true;
            } else {
                foreach ($entries as $e) {
                    if ((int) $e['document_id'] === $targetDocId) {
                        $docExists = true;
                        break;
                    }
                }
            }
            if (!$docExists) {
                throw new InvalidArgumentException('Selected affected document does not belong to the active document index of this bundle.');
            }

            $checkedRaw = is_array($input['verified_document_ids'] ?? null) ? $input['verified_document_ids'] : [];
            $checkedSet = [];
            foreach ($checkedRaw as $vId) {
                $parsed = filter_var($vId, FILTER_VALIDATE_INT);
                if ($parsed !== false && (int) $parsed > 0) {
                    $checkedSet[(int) $parsed] = true;
                }
            }

            $insRec = $pdo->prepare(
                "INSERT INTO scrutiny_records (
                    bundle_id, case_id, receipt_id, index_version_id, scrutiny_stage,
                    verification_result, assigned_permanent_number, court_id,
                    scrutiny_section_id, scrutiny_table_id, verified_by_staff_id,
                    verified_by_user_id, verified_at, scrutiny_remarks
                 ) VALUES (
                    :bid, :cid, :rid, :ivid, 'INITIAL_SCRUTINY',
                    'DISCREPANCY_RECORDED', NULL, :courtid,
                    :secid, :tblid, :staffid,
                    :userid, NOW(), :remarks
                 )
                 RETURNING scrutiny_record_id, verified_at"
            );
            $insRec->bindValue(':bid', $bundleId, PDO::PARAM_INT);
            $insRec->bindValue(':cid', (int) $bundle['case_id'], PDO::PARAM_INT);
            $insRec->bindValue(':rid', (int) $receipt['receipt_id'], PDO::PARAM_INT);
            $insRec->bindValue(':ivid', $indexVersionId, PDO::PARAM_INT);
            $insRec->bindValue(':courtid', (int) $actor['court_id'], PDO::PARAM_INT);
            $insRec->bindValue(':secid', (int) $actor['section_id'], PDO::PARAM_INT);
            $insRec->bindValue(':tblid', $actor['table_id'], $actor['table_id'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $insRec->bindValue(':staffid', (int) $actor['staff_id'], PDO::PARAM_INT);
            $insRec->bindValue(':userid', (int) $actor['user_id'], PDO::PARAM_INT);
            $insRec->bindValue(':remarks', $remarks, PDO::PARAM_STR);
            $insRec->execute();
            $recRow = $insRec->fetch();
            $scrutinyRecordId = (int) $recRow['scrutiny_record_id'];

            $insDocVer = $pdo->prepare(
                'INSERT INTO scrutiny_document_verifications (
                    scrutiny_record_id, document_id, bundle_id, case_id,
                    index_entry_id, is_physically_verified, verification_status, remarks
                 ) VALUES (:srid, :did, :bid, :cid, :ieid, :ver, :vst, :rem)'
            );
            foreach ($entries as $ent) {
                $dId = (int) $ent['document_id'];
                if ($targetDocId === $dId) {
                    $isVer = false;
                    $vStat = $category;
                    $dRem = $remarks;
                } elseif (isset($checkedSet[$dId])) {
                    $isVer = true;
                    $vStat = 'VERIFIED_PRESENT';
                    $dRem = null;
                } else {
                    $isVer = false;
                    $vStat = ($targetDocId === null) ? $category : 'UNVERIFIED_DOCUMENT';
                    $dRem = ($targetDocId === null) ? $remarks : null;
                }
                $insDocVer->bindValue(':srid', $scrutinyRecordId, PDO::PARAM_INT);
                $insDocVer->bindValue(':did', $dId, PDO::PARAM_INT);
                $insDocVer->bindValue(':bid', $bundleId, PDO::PARAM_INT);
                $insDocVer->bindValue(':cid', (int) $bundle['case_id'], PDO::PARAM_INT);
                $insDocVer->bindValue(':ieid', (int) $ent['index_entry_id'], PDO::PARAM_INT);
                $insDocVer->bindValue(':ver', $isVer, PDO::PARAM_BOOL);
                $insDocVer->bindValue(':vst', $vStat, PDO::PARAM_STR);
                $insDocVer->bindValue(':rem', $dRem, $dRem === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
                $insDocVer->execute();
            }

            $insDisc = $pdo->prepare(
                "INSERT INTO scrutiny_discrepancies (
                    scrutiny_record_id, case_id, bundle_id, document_id,
                    discrepancy_category, discrepancy_remarks, resolution_status,
                    recorded_by_staff_id, recorded_by_user_id, recorded_at
                 ) VALUES (
                    :srid, :cid, :bid, :did,
                    :cat, :rem, 'OPEN',
                    :staffid, :userid, NOW()
                 )
                 RETURNING discrepancy_id"
            );
            $insDisc->bindValue(':srid', $scrutinyRecordId, PDO::PARAM_INT);
            $insDisc->bindValue(':cid', (int) $bundle['case_id'], PDO::PARAM_INT);
            $insDisc->bindValue(':bid', $bundleId, PDO::PARAM_INT);
            $insDisc->bindValue(':did', $targetDocId, $targetDocId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $insDisc->bindValue(':cat', $category, PDO::PARAM_STR);
            $insDisc->bindValue(':rem', $remarks, PDO::PARAM_STR);
            $insDisc->bindValue(':staffid', (int) $actor['staff_id'], PDO::PARAM_INT);
            $insDisc->bindValue(':userid', (int) $actor['user_id'], PDO::PARAM_INT);
            $insDisc->execute();
            $discrepancyId = (int) $insDisc->fetchColumn();

            $pdo->prepare(
                "UPDATE case_bundles
                 SET scrutiny_status = 'DISCREPANCY_RECORDED',
                     latest_scrutiny_record_id = :srid,
                     updated_by = :uby
                 WHERE bundle_id = :bid"
            )->execute([
                ':srid' => $scrutinyRecordId,
                ':uby'  => (int) $actor['user_id'],
                ':bid'  => $bundleId,
            ]);

            AuditService::log(
                $pdo,
                (int) $actor['user_id'],
                'CASE_REGISTRATION',
                'DOCUMENT_DISCREPANCY_RECORDED',
                'scrutiny_discrepancies',
                (string) $discrepancyId,
                null,
                [
                    'scope'              => $actor['scope_label'],
                    'case_id'            => (int) $bundle['case_id'],
                    'bundle_id'          => $bundleId,
                    'document_id'        => $targetDocId,
                    'category'           => $category,
                    'scrutiny_record_id' => $scrutinyRecordId,
                    'result'             => 'RECORDED',
                ],
                $ip
            );

            $pdo->commit();

            return [
                'discrepancy_id'     => $discrepancyId,
                'scrutiny_record_id' => $scrutinyRecordId,
                'bundle_id'          => $bundleId,
                'category_label'     => self::DISCREPANCY_CATEGORIES[$category],
            ];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Resolve an open discrepancy after authorised administrative/physical resolution.
     *
     * @param array<string, mixed> $authUser
     */
    public static function resolveDiscrepancy(
        PDO $pdo,
        array $authUser,
        int $bundleId,
        int $discrepancyId,
        string $resolutionNotes,
        ?string $ip = null
    ): void {
        $actor = self::assertScrutinyActor($pdo, $authUser, 'CASE_VERIFY_PERMANENT', $ip);
        $cleanNotes = Validator::requireNonEmpty($resolutionNotes, 'Discrepancy Resolution Notes', 1000);

        $pdo->beginTransaction();
        try {
            $bStmt = $pdo->prepare(
                'SELECT cb.*, c.permanent_case_number, c.original_court_id
                 FROM case_bundles cb
                 JOIN cases c ON c.case_id = cb.case_id
                 WHERE cb.bundle_id = :bid
                 FOR UPDATE OF cb, c'
            );
            $bStmt->execute([':bid' => $bundleId]);
            $bundle = $bStmt->fetch();
            if ($bundle === false) {
                throw new RuntimeException('Case bundle not found.');
            }
            if (
                (int) $bundle['responsible_court_id'] !== (int) $actor['court_id']
                || !CustodyService::isEntityWithinActorCustody(
                    $actor,
                    $bundle['current_section_id'] !== null ? (int) $bundle['current_section_id'] : null,
                    $bundle['current_table_id'] !== null ? (int) $bundle['current_table_id'] : null
                )
            ) {
                throw new RuntimeException('Access denied: bundle is outside your verified Scrutiny custody.');
            }

            $dStmt = $pdo->prepare(
                "SELECT * FROM scrutiny_discrepancies
                 WHERE discrepancy_id = :did AND bundle_id = :bid AND resolution_status = 'OPEN'
                 FOR UPDATE"
            );
            $dStmt->execute([':did' => $discrepancyId, ':bid' => $bundleId]);
            $disc = $dStmt->fetch();
            if ($disc === false) {
                throw new RuntimeException('Selected open discrepancy record was not found.');
            }

            $pdo->prepare(
                "UPDATE scrutiny_discrepancies
                 SET resolution_status = 'RESOLVED',
                     resolved_by_staff_id = :staffid,
                     resolved_by_user_id = :userid,
                     resolved_at = NOW(),
                     resolution_notes = :notes
                 WHERE discrepancy_id = :did"
            )->execute([
                ':staffid' => (int) $actor['staff_id'],
                ':userid'  => (int) $actor['user_id'],
                ':notes'   => $cleanNotes,
                ':did'     => $discrepancyId,
            ]);

            $remStmt = $pdo->prepare(
                "SELECT COUNT(*) FROM scrutiny_discrepancies WHERE case_id = :cid AND resolution_status = 'OPEN'"
            );
            $remStmt->execute([':cid' => (int) $bundle['case_id']]);
            if ((int) $remStmt->fetchColumn() === 0 && empty($bundle['permanent_case_number'])) {
                $pdo->prepare(
                    "UPDATE case_bundles SET scrutiny_status = 'PENDING_SCRUTINY', updated_by = :uby WHERE bundle_id = :bid"
                )->execute([':uby' => (int) $actor['user_id'], ':bid' => $bundleId]);
            }

            AuditService::log(
                $pdo,
                (int) $actor['user_id'],
                'CASE_REGISTRATION',
                'SCRUTINY_DISCREPANCY_RESOLVED',
                'scrutiny_discrepancies',
                (string) $discrepancyId,
                ['resolution_status' => 'OPEN'],
                [
                    'scope'             => $actor['scope_label'],
                    'case_id'           => (int) $bundle['case_id'],
                    'bundle_id'         => $bundleId,
                    'resolution_status' => 'RESOLVED',
                    'result'            => 'SUCCESS',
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
     * Atomically verify all index documents and assign the Permanent Case Number (initial Scrutiny completion).
     *
     * @param array<string, mixed> $authUser
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function verifyAndAssignPermanentNumber(
        PDO $pdo,
        array $authUser,
        int $bundleId,
        array $input,
        ?string $ip = null
    ): array {
        $actor = self::assertScrutinyActor($pdo, $authUser, 'CASE_VERIFY_PERMANENT', $ip);
        $permParsed = self::validatePermanentCaseNumber((string) ($input['permanent_case_number'] ?? ''));
        $permNumber = $permParsed['number'];
        $permYear = $permParsed['year'];
        $remarks = Validator::cleanString((string) ($input['scrutiny_remarks'] ?? ''), 1000);
        $postedIndexVersionId = Validator::validatePositiveInt($input['index_version_id'] ?? null, 'Document Index Version');

        $checkedRaw = is_array($input['verified_document_ids'] ?? null) ? $input['verified_document_ids'] : [];
        $checkedSet = [];
        foreach ($checkedRaw as $vId) {
            $parsed = filter_var($vId, FILTER_VALIDATE_INT);
            if ($parsed !== false && (int) $parsed > 0) {
                $checkedSet[(int) $parsed] = true;
            }
        }

        $auditDenied = null;
        $pdo->beginTransaction();
        try {
            $bStmt = $pdo->prepare(
                'SELECT cb.*, c.temporary_case_number, c.permanent_case_number, c.original_court_id, c.case_type, c.case_status_code
                 FROM case_bundles cb
                 JOIN cases c ON c.case_id = cb.case_id
                 WHERE cb.bundle_id = :bid
                 FOR UPDATE OF cb, c'
            );
            $bStmt->execute([':bid' => $bundleId]);
            $bundle = $bStmt->fetch();
            if ($bundle === false) {
                throw new RuntimeException('Case bundle record not found.');
            }

            $caseId = (int) $bundle['case_id'];

            if (
                (int) $bundle['responsible_court_id'] !== (int) $actor['court_id']
                || (int) $bundle['original_court_id'] !== (int) $actor['court_id']
                || !CustodyService::isEntityWithinActorCustody(
                    $actor,
                    $bundle['current_section_id'] !== null ? (int) $bundle['current_section_id'] : null,
                    $bundle['current_table_id'] !== null ? (int) $bundle['current_table_id'] : null
                )
            ) {
                $auditDenied = [
                    'action' => 'UNAUTHORISED_SCRUTINY_DENIED',
                    'table'  => 'case_bundles',
                    'id'     => (string) $bundleId,
                    'after'  => ['scope' => $actor['scope_label'], 'reason' => 'NOT_IN_CUSTODY', 'result' => 'DENIED'],
                ];
                throw new RuntimeException('Scrutiny verification denied: bundle is outside your verified Scrutiny custody.');
            }

            if (in_array((string) $bundle['current_movement_status'], ['IN_TRANSIT', 'DISPATCHED_EXTERNAL'], true)) {
                throw new RuntimeException('Cannot complete Scrutiny verification while the bundle is in transit.');
            }

            if ((string) $bundle['sealing_status'] !== 'SEALED' || empty($bundle['latest_sealing_record_id'])) {
                throw new RuntimeException('Cannot complete Scrutiny before initial physical sealing confirmation.');
            }

            $receipt = self::findEligibleReceiptForScrutiny($pdo, $actor, (int) $bundle['tracked_entity_id'], true);
            if ($receipt === null) {
                throw new RuntimeException('Physical receipt acknowledgement into Scrutiny is required before verification.');
            }

            $existingVerStmt = $pdo->prepare(
                "SELECT scrutiny_record_id FROM scrutiny_records
                 WHERE case_id = :cid AND scrutiny_stage = 'INITIAL_SCRUTINY' AND verification_result = 'VERIFIED'
                 FOR UPDATE"
            );
            $existingVerStmt->execute([':cid' => $caseId]);
            if (!empty($bundle['permanent_case_number']) || $existingVerStmt->fetchColumn() !== false) {
                $auditDenied = [
                    'action' => 'DUPLICATE_NUMBER_ASSIGNMENT_REJECTED',
                    'table'  => 'cases',
                    'id'     => (string) $caseId,
                    'after'  => ['scope' => $actor['scope_label'], 'reason' => 'ALREADY_ASSIGNED', 'result' => 'DENIED'],
                ];
                throw new RuntimeException('A permanent case number is already assigned to this case.');
            }

            $openDiscStmt = $pdo->prepare(
                "SELECT COUNT(*) FROM scrutiny_discrepancies WHERE case_id = :cid AND resolution_status = 'OPEN'"
            );
            $openDiscStmt->execute([':cid' => $caseId]);
            if ((int) $openDiscStmt->fetchColumn() > 0) {
                throw new RuntimeException('Cannot complete Scrutiny while an unresolved discrepancy remains open.');
            }

            $idxStmt = $pdo->prepare(
                'SELECT index_version_id, version_number FROM document_index_versions WHERE bundle_id = :bid AND is_current = TRUE LIMIT 1 FOR UPDATE'
            );
            $idxStmt->execute([':bid' => $bundleId]);
            $activeIndex = $idxStmt->fetch();
            if ($activeIndex === false) {
                throw new RuntimeException('No active document index version exists for this bundle.');
            }
            $activeIndexId = (int) $activeIndex['index_version_id'];
            if ($postedIndexVersionId !== $activeIndexId) {
                throw new RuntimeException('Document index changed since verification page loaded. Reload Verify Case to verify the latest active index.');
            }

            $entriesStmt = $pdo->prepare(
                'SELECT die.index_entry_id, die.document_id, d.physical_presence_status, d.document_title
                 FROM document_index_entries die
                 JOIN documents d ON d.document_id = die.document_id
                 WHERE die.index_version_id = :ivid
                 ORDER BY die.sequence_no ASC
                 FOR UPDATE OF d'
            );
            $entriesStmt->execute([':ivid' => $activeIndexId]);
            $entries = $entriesStmt->fetchAll();
            if (count($entries) === 0) {
                throw new RuntimeException('Cannot complete Scrutiny verification on a bundle with zero indexed documents.');
            }

            $expectedDocIds = [];
            foreach ($entries as $ent) {
                $docId = (int) $ent['document_id'];
                $expectedDocIds[] = $docId;
                if (!in_array((string) $ent['physical_presence_status'], ['IN_BUNDLE', 'RETURNED_TO_BUNDLE'], true)) {
                    throw new RuntimeException(
                        'Document "' . $ent['document_title'] . '" is not physically inside the bundle (' . $ent['physical_presence_status'] . ') and cannot be verified as present.'
                    );
                }
                if (!isset($checkedSet[$docId])) {
                    throw new InvalidArgumentException('All registered documents in the active index must be physically checked before completing Scrutiny.');
                }
            }
            if (count(array_diff(array_keys($checkedSet), $expectedDocIds)) > 0) {
                throw new InvalidArgumentException('Submitted verification checklist contains invalid or unrelated document identifiers.');
            }

            // Enforce court-scoped permanent number uniqueness (case-insensitive within originating court)
            $dupNumStmt = $pdo->prepare(
                'SELECT case_id FROM cases
                 WHERE original_court_id = :ocid
                   AND permanent_case_number IS NOT NULL
                   AND LOWER(btrim(permanent_case_number)) = LOWER(btrim(:pnum))
                   AND case_id <> :cid
                 LIMIT 1'
            );
            $dupNumStmt->execute([
                ':ocid' => (int) $bundle['original_court_id'],
                ':pnum' => $permNumber,
                ':cid'  => $caseId,
            ]);
            if ($dupNumStmt->fetchColumn() !== false) {
                $auditDenied = [
                    'action' => 'DUPLICATE_NUMBER_ASSIGNMENT_REJECTED',
                    'table'  => 'cases',
                    'id'     => (string) $caseId,
                    'after'  => [
                        'scope'       => $actor['scope_label'],
                        'attempted'   => $permNumber,
                        'reason'      => 'DUPLICATE_IN_ORIGINATING_COURT',
                        'result'      => 'DENIED',
                    ],
                ];
                throw new RuntimeException('Duplicate permanent case number: another case in this originating court already holds "' . $permNumber . '".');
            }

            $insRec = $pdo->prepare(
                "INSERT INTO scrutiny_records (
                    bundle_id, case_id, receipt_id, index_version_id, scrutiny_stage,
                    verification_result, assigned_permanent_number, court_id,
                    scrutiny_section_id, scrutiny_table_id, verified_by_staff_id,
                    verified_by_user_id, verified_at, scrutiny_remarks
                 ) VALUES (
                    :bid, :cid, :rid, :ivid, 'INITIAL_SCRUTINY',
                    'VERIFIED', :pnum, :courtid,
                    :secid, :tblid, :staffid,
                    :userid, NOW(), :remarks
                 )
                 RETURNING scrutiny_record_id, verified_at"
            );
            $insRec->bindValue(':bid', $bundleId, PDO::PARAM_INT);
            $insRec->bindValue(':cid', $caseId, PDO::PARAM_INT);
            $insRec->bindValue(':rid', (int) $receipt['receipt_id'], PDO::PARAM_INT);
            $insRec->bindValue(':ivid', $activeIndexId, PDO::PARAM_INT);
            $insRec->bindValue(':pnum', $permNumber, PDO::PARAM_STR);
            $insRec->bindValue(':courtid', (int) $actor['court_id'], PDO::PARAM_INT);
            $insRec->bindValue(':secid', (int) $actor['section_id'], PDO::PARAM_INT);
            $insRec->bindValue(':tblid', $actor['table_id'], $actor['table_id'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $insRec->bindValue(':staffid', (int) $actor['staff_id'], PDO::PARAM_INT);
            $insRec->bindValue(':userid', (int) $actor['user_id'], PDO::PARAM_INT);
            $insRec->bindValue(':remarks', $remarks === '' ? null : $remarks, $remarks === '' ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $insRec->execute();
            $recRow = $insRec->fetch();
            $scrutinyRecordId = (int) $recRow['scrutiny_record_id'];

            $insDocVer = $pdo->prepare(
                "INSERT INTO scrutiny_document_verifications (
                    scrutiny_record_id, document_id, bundle_id, case_id,
                    index_entry_id, is_physically_verified, verification_status, remarks
                 ) VALUES (:srid, :did, :bid, :cid, :ieid, TRUE, 'VERIFIED_PRESENT', NULL)"
            );
            foreach ($entries as $ent) {
                $insDocVer->execute([
                    ':srid' => $scrutinyRecordId,
                    ':did'  => (int) $ent['document_id'],
                    ':bid'  => $bundleId,
                    ':cid'  => $caseId,
                    ':ieid' => (int) $ent['index_entry_id'],
                ]);
            }

            $updCase = $pdo->prepare(
                "UPDATE cases
                 SET permanent_case_number = :pnum,
                     permanent_number_year = :pyear,
                     case_status_code = 'ACTIVE_PENDING',
                     verified_by_staff_id = :vstaff,
                     verified_at = NOW(),
                     updated_by = :uby
                 WHERE case_id = :cid"
            );
            $updCase->bindValue(':pnum', $permNumber, PDO::PARAM_STR);
            $updCase->bindValue(':pyear', $permYear, $permYear === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $updCase->bindValue(':vstaff', (int) $actor['staff_id'], PDO::PARAM_INT);
            $updCase->bindValue(':uby', (int) $actor['user_id'], PDO::PARAM_INT);
            $updCase->bindValue(':cid', $caseId, PDO::PARAM_INT);
            $updCase->execute();

            $pdo->prepare(
                "UPDATE case_bundles
                 SET scrutiny_status = 'VERIFIED',
                     latest_scrutiny_record_id = :srid,
                     updated_by = :uby
                 WHERE bundle_id = :bid"
            )->execute([
                ':srid' => $scrutinyRecordId,
                ':uby'  => (int) $actor['user_id'],
                ':bid'  => $bundleId,
            ]);

            AuditService::log(
                $pdo,
                (int) $actor['user_id'],
                'CASE_REGISTRATION',
                'SCRUTINY_VERIFICATION_COMPLETED',
                'scrutiny_records',
                (string) $scrutinyRecordId,
                ['scrutiny_status' => (string) $bundle['scrutiny_status']],
                [
                    'scope'            => $actor['scope_label'],
                    'case_id'          => $caseId,
                    'bundle_id'        => $bundleId,
                    'bundle_ref'       => (string) $bundle['bundle_reference_number'],
                    'index_version_id' => $activeIndexId,
                    'verified_docs'    => count($entries),
                    'scrutiny_status'  => 'VERIFIED',
                    'result'           => 'SUCCESS',
                ],
                $ip
            );

            AuditService::log(
                $pdo,
                (int) $actor['user_id'],
                'CASE_REGISTRATION',
                'PERMANENT_CASE_NUMBER_ASSIGNED',
                'cases',
                (string) $caseId,
                ['permanent_case_number' => null, 'temporary_case_number' => (string) $bundle['temporary_case_number']],
                [
                    'scope'                 => $actor['scope_label'],
                    'case_id'               => $caseId,
                    'temporary_case_number' => (string) $bundle['temporary_case_number'],
                    'permanent_case_number' => $permNumber,
                    'scrutiny_record_id'    => $scrutinyRecordId,
                    'result'                => 'SUCCESS',
                ],
                $ip
            );

            $pdo->commit();

            return [
                'scrutiny_record_id'    => $scrutinyRecordId,
                'case_id'               => $caseId,
                'bundle_id'             => $bundleId,
                'bundle_ref'            => (string) $bundle['bundle_reference_number'],
                'temporary_case_number' => (string) $bundle['temporary_case_number'],
                'permanent_case_number' => $permNumber,
                'verified_docs_count'   => count($entries),
                'verified_by'           => $actor['full_name'] . ' (' . $actor['username'] . ')',
                'verified_at_ist'       => CustodyService::formatKolkata((string) $recRow['verified_at']),
            ];
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ((string) $e->getCode() === '23505') {
                AuditService::log(
                    $pdo,
                    (int) $actor['user_id'],
                    'CASE_REGISTRATION',
                    'DUPLICATE_NUMBER_ASSIGNMENT_REJECTED',
                    'cases',
                    (string) $bundleId,
                    null,
                    ['scope' => $actor['scope_label'], 'sqlstate' => '23505', 'attempted' => $permNumber, 'result' => 'DENIED'],
                    $ip
                );
                throw new RuntimeException('Duplicate assignment prevented: this permanent case number or initial verification is already recorded.');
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
                    'CASE_REGISTRATION',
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
     * Paginated list of Completed Scrutiny records within the actor's Scrutiny Section/Table scope.
     *
     * @param array<string, mixed> $authUser
     * @return array{rows: array<int, array<string, mixed>>, total: int, page: int, per_page: int, total_pages: int}
     */
    public static function listCompletedScrutinyPaginated(
        PDO $pdo,
        array $authUser,
        string $search = '',
        string $readinessFilter = '',
        int $page = 1,
        int $perPage = 15
    ): array {
        $actor = self::assertScrutinyActor($pdo, $authUser, null);
        $sid = (int) $actor['section_id'];
        $cid = (int) $actor['court_id'];
        $tid = $actor['role_code'] === 'TABLE_STAFF' ? (int) $actor['table_id'] : null;

        $where = [
            'sr.court_id = :cid',
            'sr.scrutiny_section_id = :sid',
            "sr.verification_result = 'VERIFIED'",
        ];
        $params = [
            ':cid' => $cid,
            ':sid' => $sid,
        ];

        if ($tid !== null) {
            $where[] = 'sr.scrutiny_table_id = :tid';
            $params[':tid'] = $tid;
        }

        $cleanSearch = trim($search);
        if ($cleanSearch !== '') {
            $where[] = '(c.permanent_case_number ILIKE :q OR c.temporary_case_number ILIKE :q OR cb.bundle_reference_number ILIKE :q OR st.full_name ILIKE :q)';
            $params[':q'] = '%' . $cleanSearch . '%';
        }

        $readinessExpr = "CASE
            WHEN cb.latest_scrutiny_record_id = sr.scrutiny_record_id
             AND cb.current_section_id = sr.scrutiny_section_id"
             . ($tid !== null ? ' AND cb.current_table_id = sr.scrutiny_table_id' : '') . "
             AND cb.current_movement_status NOT IN ('IN_TRANSIT', 'DISPATCHED_EXTERNAL')
            THEN 'READY_FOR_DISPATCH'
            WHEN cb.latest_scrutiny_record_id = sr.scrutiny_record_id
             AND cb.current_movement_status IN ('IN_TRANSIT', 'DISPATCHED_EXTERNAL')
            THEN 'IN_TRANSIT'
            ELSE 'RECEIVED_BY_NEXT_SECTION'
        END";

        $cleanFilter = strtoupper(trim($readinessFilter));
        if (in_array($cleanFilter, ['READY_FOR_DISPATCH', 'IN_TRANSIT', 'RECEIVED_BY_NEXT_SECTION'], true)) {
            $where[] = "($readinessExpr) = :rfilter";
            $params[':rfilter'] = $cleanFilter;
        }

        $fromSql = "FROM scrutiny_records sr
                    JOIN case_bundles cb ON cb.bundle_id = sr.bundle_id
                    JOIN cases c ON c.case_id = sr.case_id
                    JOIN staff st ON st.staff_id = sr.verified_by_staff_id
                    JOIN users u ON u.user_id = sr.verified_by_user_id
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

        $dataSql = "SELECT sr.scrutiny_record_id, sr.bundle_id, sr.case_id, sr.assigned_permanent_number,
                           sr.verified_at, sr.scrutiny_remarks,
                           cb.bundle_reference_number, cb.current_movement_status, cb.scrutiny_status,
                           c.temporary_case_number, c.permanent_case_number, c.case_type,
                           st.full_name AS verified_by_name, u.username AS verified_by_username,
                           ccrt.court_name AS custody_court_name, csec.section_name AS custody_section_name, ctbl.table_name AS custody_table_name,
                           (SELECT COUNT(*) FROM scrutiny_document_verifications sdv WHERE sdv.scrutiny_record_id = sr.scrutiny_record_id AND sdv.is_physically_verified = TRUE) AS verified_doc_count,
                           ($readinessExpr) AS readiness_code
                    $fromSql
                    ORDER BY sr.verified_at DESC, sr.scrutiny_record_id DESC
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
                'READY_FOR_DISPATCH'       => 'Verified — Ready for Dispatch',
                'IN_TRANSIT'               => 'Verified — In Transit',
                'RECEIVED_BY_NEXT_SECTION' => 'Verified — Received by Next Section',
                default                    => 'Verified',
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
     * Scoped read-only Bundle Details & Chronological Timeline for Scrutiny workspace.
     *
     * @param array<string, mixed> $authUser
     * @return array<string, mixed>|null
     */
    public static function getBundleDetailsForScrutinyWorkspace(PDO $pdo, array $authUser, int $bundleId): ?array
    {
        $actor = self::assertScrutinyActor($pdo, $authUser, null);
        $sid = (int) $actor['section_id'];
        $cid = (int) $actor['court_id'];
        $tid = $actor['role_code'] === 'TABLE_STAFF' ? (int) $actor['table_id'] : null;

        $stmt = $pdo->prepare(
            "SELECT cb.*, c.temporary_case_number, c.permanent_case_number, c.case_type, c.case_title,
                    c.filing_date, c.case_status_code, c.original_court_id,
                    rc.court_name AS responsible_court_name,
                    cs.court_name AS custody_court_name, sec.section_name AS custody_section_name, tbl.table_name AS custody_table_name,
                    st.full_name AS custodian_full_name,
                    bsr.sealed_at, seal_st.full_name AS sealed_by_name,
                    sr.scrutiny_record_id, sr.verification_result, sr.verified_at AS scrutiny_verified_at,
                    sr.assigned_permanent_number, sr.scrutiny_remarks,
                    scr_st.full_name AS scrutiny_verified_by_name, scr_u.username AS scrutiny_verified_by_username
             FROM case_bundles cb
             JOIN cases c ON c.case_id = cb.case_id
             JOIN courts rc ON rc.court_id = cb.responsible_court_id
             LEFT JOIN sections sec ON sec.section_id = cb.current_section_id
             LEFT JOIN courts cs ON cs.court_id = sec.court_id
             LEFT JOIN section_tables tbl ON tbl.table_id = cb.current_table_id
             LEFT JOIN staff st ON st.staff_id = cb.current_custodian_staff_id
             LEFT JOIN bundle_sealing_records bsr ON bsr.sealing_record_id = cb.latest_sealing_record_id
             LEFT JOIN staff seal_st ON seal_st.staff_id = bsr.sealed_by_staff_id
             LEFT JOIN scrutiny_records sr ON sr.scrutiny_record_id = cb.latest_scrutiny_record_id
             LEFT JOIN staff scr_st ON scr_st.staff_id = sr.verified_by_staff_id
             LEFT JOIN users scr_u ON scr_u.user_id = sr.verified_by_user_id
             WHERE cb.bundle_id = :bid AND cb.responsible_court_id = :cid
             LIMIT 1"
        );
        $stmt->execute([':bid' => $bundleId, ':cid' => $cid]);
        $bundle = $stmt->fetch();
        if ($bundle === false) {
            return null;
        }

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

        $discStmt = $pdo->prepare(
            "SELECT sd.*, d.document_title, st.full_name AS recorded_by_name
             FROM scrutiny_discrepancies sd
             LEFT JOIN documents d ON d.document_id = sd.document_id
             JOIN staff st ON st.staff_id = sd.recorded_by_staff_id
             WHERE sd.case_id = :cid
             ORDER BY sd.recorded_at DESC, sd.discrepancy_id DESC"
        );
        $discStmt->execute([':cid' => (int) $bundle['case_id']]);

        $bundle['case_type_label'] = CaseRegistrationService::SUPPORTED_CASE_TYPES[$bundle['case_type']] ?? (string) $bundle['case_type'];
        $bundle['custody_label'] = CustodyService::buildLocationLabel(
            $bundle['custody_court_name'] ?? null,
            (string) ($bundle['custody_section_name'] ?? 'Unassigned'),
            $bundle['custody_table_name'] ?? null
        );
        $bundle['can_verify_now'] = $inCustody
            && !in_array((string) $bundle['current_movement_status'], ['IN_TRANSIT', 'DISPATCHED_EXTERNAL'], true)
            && empty($bundle['permanent_case_number'])
            && (string) ($bundle['sealing_status'] ?? '') === 'SEALED'
            && self::findEligibleReceiptForScrutiny($pdo, $actor, (int) $bundle['tracked_entity_id'], false) !== null;
        $bundle['can_dispatch_now'] = $inCustody
            && !in_array((string) $bundle['current_movement_status'], ['IN_TRANSIT', 'DISPATCHED_EXTERNAL'], true)
            && self::checkBundleVerifiedForScrutinyDispatch($pdo, $actor, $bundle)['verified'];
        $bundle['documents'] = $docs;
        $bundle['discrepancies'] = $discStmt->fetchAll();
        $bundle['movement_timeline'] = CustodyService::getCaseMovementTimeline($pdo, (int) $bundle['case_id']);

        return $bundle;
    }
}

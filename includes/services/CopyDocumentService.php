<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Phase 12 Copy Section & Independent Physical Document Movement Service
 * Manages individual physical document QR temporary issue lifecycle (BENCH_TO_COPY_DOCUMENT /
 * COPY_DOCUMENT_TO_BENCH), Copy Section stats & custody listing, Bench Clerk return receipt,
 * and explicit physical reinsertion confirmation into the original case bundle.
 */

if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(403);
    exit('Access denied.');
}

final class CopyDocumentService
{
    public const ISSUE_STATUS_LABELS = [
        'OUTBOUND_IN_TRANSIT'     => 'Outbound — In Transit to Copy',
        'RECEIVED_AT_DESTINATION' => 'Received at Copy Section',
        'RETURN_IN_TRANSIT'       => 'Return — In Transit to Bench Clerk',
        'RETURNED_TO_BENCH_CLERK' => 'Returned to Bench Clerk',
    ];

    public const REINSERTION_STATUS_LABELS = [
        'NOT_APPLICABLE'         => 'Out with Copy Section',
        'PENDING_REINSERTION'    => 'Returned — Pending Reinsertion',
        'REINSERTED_INTO_BUNDLE' => 'Reinserted into Bundle',
    ];

    public static function isCopyAssignment(array $authUser): bool
    {
        return (string) ($authUser['active_assignment']['section_type_code'] ?? '') === 'COPY';
    }

    /**
     * Scoped dashboard summary metrics for COPY Section or COPY Physical Work Table.
     *
     * @param array<string, mixed> $authUser
     * @return array{incoming_docs_count: int, custody_docs_count: int, dispatched_docs_count: int}
     */
    public static function getCopyDashboardStats(PDO $pdo, array $authUser): array
    {
        $actor = CustodyService::assertOperationalActor($pdo, $authUser, null);
        if ((string) ($actor['section_type_code'] ?? '') !== 'COPY') {
            throw new RuntimeException('Access denied: Copy Section assignment required.');
        }

        $sid = (int) $actor['section_id'];
        $tid = $actor['role_code'] === 'TABLE_STAFF' ? (int) $actor['table_id'] : null;

        if ($tid !== null) {
            $stmt = $pdo->prepare(
                "SELECT
                    (SELECT COUNT(*)
                     FROM movements m
                     JOIN tracked_entities te ON te.tracked_entity_id = m.tracked_entity_id
                     WHERE te.entity_kind = 'DOCUMENT'
                       AND m.destination_type = 'INTERNAL'
                       AND m.movement_status_code = 'IN_TRANSIT'
                       AND m.destination_section_id = :s1
                       AND m.destination_table_id = :t1) AS inc_cnt,
                    (SELECT COUNT(*)
                     FROM documents d
                     WHERE d.current_section_id = :s2
                       AND d.current_table_id = :t2
                       AND d.current_movement_status NOT IN ('IN_TRANSIT', 'DISPATCHED_EXTERNAL')) AS cust_cnt,
                    (SELECT COUNT(*)
                     FROM movements m
                     JOIN tracked_entities te ON te.tracked_entity_id = m.tracked_entity_id
                     WHERE te.entity_kind = 'DOCUMENT'
                       AND m.source_section_id = :s3
                       AND m.source_table_id = :t3
                       AND m.movement_status_code IN ('IN_TRANSIT', 'DISPATCHED_EXTERNAL')) AS disp_cnt"
            );
            $stmt->execute([
                ':s1' => $sid, ':t1' => $tid,
                ':s2' => $sid, ':t2' => $tid,
                ':s3' => $sid, ':t3' => $tid,
            ]);
        } else {
            $stmt = $pdo->prepare(
                "SELECT
                    (SELECT COUNT(*)
                     FROM movements m
                     JOIN tracked_entities te ON te.tracked_entity_id = m.tracked_entity_id
                     WHERE te.entity_kind = 'DOCUMENT'
                       AND m.destination_type = 'INTERNAL'
                       AND m.movement_status_code = 'IN_TRANSIT'
                       AND m.destination_section_id = :s1) AS inc_cnt,
                    (SELECT COUNT(*)
                     FROM documents d
                     WHERE d.current_section_id = :s2
                       AND d.current_movement_status NOT IN ('IN_TRANSIT', 'DISPATCHED_EXTERNAL')) AS cust_cnt,
                    (SELECT COUNT(*)
                     FROM movements m
                     JOIN tracked_entities te ON te.tracked_entity_id = m.tracked_entity_id
                     WHERE te.entity_kind = 'DOCUMENT'
                       AND m.source_section_id = :s3
                       AND m.movement_status_code IN ('IN_TRANSIT', 'DISPATCHED_EXTERNAL')) AS disp_cnt"
            );
            $stmt->execute([':s1' => $sid, ':s2' => $sid, ':s3' => $sid]);
        }

        $row = $stmt->fetch() ?: [];
        return [
            'incoming_docs_count'   => (int) ($row['inc_cnt'] ?? 0),
            'custody_docs_count'    => (int) ($row['cust_cnt'] ?? 0),
            'dispatched_docs_count' => (int) ($row['disp_cnt'] ?? 0),
        ];
    }

    /**
     * Validate whether an individual document is eligible for Bench Clerk temporary dispatch to Copy Section.
     *
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $item
     * @return array{eligible: bool, reason: string, bench_assignment_id: ?int}
     */
    public static function checkDocumentEligibleForBenchDispatch(PDO $pdo, array $actor, array $item): array
    {
        $docId = (int) ($item['document_id'] ?? 0);
        $caseId = (int) ($item['case_id'] ?? 0);
        $bundleId = (int) ($item['bundle_id'] ?? 0);
        if ($docId <= 0 || $caseId <= 0 || $bundleId <= 0) {
            return ['eligible' => false, 'reason' => 'Invalid document, bundle, or case relationship.', 'bench_assignment_id' => null];
        }

        $stmt = $pdo->prepare(
            "SELECT d.document_id, d.physical_presence_status, d.current_section_id, d.current_table_id,
                    d.current_movement_status,
                    cb.scrutiny_status, cb.latest_scrutiny_record_id, cb.current_movement_status AS bundle_movement_status,
                    c.permanent_case_number, c.responsible_bench_section_id, c.responsible_bench_table_id,
                    cba.bench_assignment_id
             FROM documents d
             JOIN case_bundles cb ON cb.bundle_id = d.bundle_id
             JOIN cases c ON c.case_id = d.case_id
             LEFT JOIN case_bench_assignments cba ON cba.case_id = c.case_id AND cba.is_active = TRUE
             WHERE d.document_id = :did AND d.bundle_id = :bid AND d.case_id = :cid
             LIMIT 1"
        );
        $stmt->execute([':did' => $docId, ':bid' => $bundleId, ':cid' => $caseId]);
        $row = $stmt->fetch();

        if ($row === false) {
            return ['eligible' => false, 'reason' => 'Document record does not match the specified case and bundle.', 'bench_assignment_id' => null];
        }

        if ((string) ($row['scrutiny_status'] ?? '') !== 'VERIFIED' || empty($row['latest_scrutiny_record_id']) || empty($row['permanent_case_number'])) {
            return [
                'eligible'            => false,
                'reason'              => 'Individual document dispatch to Copy Section requires completed Scrutiny verification and a Permanent Case Number.',
                'bench_assignment_id' => null,
            ];
        }

        if (empty($row['bench_assignment_id']) || empty($row['responsible_bench_section_id'])) {
            return [
                'eligible'            => false,
                'reason'              => 'No active responsible Bench Clerk assignment is recorded for this case.',
                'bench_assignment_id' => null,
            ];
        }

        if ((int) $row['responsible_bench_section_id'] !== (int) $actor['section_id']) {
            return [
                'eligible'            => false,
                'reason'              => 'Access denied: another Bench Clerk Section holds active responsibility for this case.',
                'bench_assignment_id' => null,
            ];
        }

        if ($actor['role_code'] === 'TABLE_STAFF' && (int) ($row['responsible_bench_table_id'] ?? 0) !== (int) $actor['table_id']) {
            return [
                'eligible'            => false,
                'reason'              => 'Access denied: this case is assigned to a different Bench Clerk physical work table.',
                'bench_assignment_id' => null,
            ];
        }

        if (in_array((string) $row['current_movement_status'], ['IN_TRANSIT', 'DISPATCHED_EXTERNAL'], true)) {
            return [
                'eligible'            => false,
                'reason'              => 'This document already has an active movement in transit.',
                'bench_assignment_id' => null,
            ];
        }

        if (in_array((string) $row['bundle_movement_status'], ['IN_TRANSIT', 'DISPATCHED_EXTERNAL'], true)) {
            return [
                'eligible'            => false,
                'reason'              => 'Cannot dispatch this document while its parent case bundle is in transit.',
                'bench_assignment_id' => null,
            ];
        }

        $openStmt = $pdo->prepare(
            "SELECT doc_issue_id FROM document_temporary_issues
             WHERE document_id = :did AND issue_status <> 'RETURNED_TO_BENCH_CLERK'
             LIMIT 1"
        );
        $openStmt->execute([':did' => $docId]);
        if ($openStmt->fetchColumn() !== false) {
            return [
                'eligible'            => false,
                'reason'              => 'An open temporary issue already exists for this document. Acknowledge its return first.',
                'bench_assignment_id' => null,
            ];
        }

        return [
            'eligible'            => true,
            'reason'              => '',
            'bench_assignment_id' => (int) $row['bench_assignment_id'],
        ];
    }

    /**
     * Transactional hook executed when Bench Clerk dispatches an individual DOCUMENT to Copy Section.
     *
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $item
     * @param array<string, mixed> $dest
     */
    public static function handleDocumentIssueOnDispatchInTx(
        PDO $pdo,
        array $actor,
        array $item,
        array $dest,
        int $outboundMovementId,
        string $remarks,
        ?string $ip = null
    ): int {
        $chk = self::checkDocumentEligibleForBenchDispatch($pdo, $actor, $item);
        if (!$chk['eligible'] || $chk['bench_assignment_id'] === null) {
            throw new RuntimeException($chk['reason']);
        }

        $ins = $pdo->prepare(
            "INSERT INTO document_temporary_issues (
                case_id, bundle_id, document_id, bench_assignment_id,
                responsible_court_id, responsible_bench_section_id, responsible_bench_table_id,
                outbound_movement_id, destination_section_type_code,
                destination_court_id, destination_section_id, destination_table_id,
                purpose_id, issue_status, reinsertion_status,
                issued_by_staff_id, issued_by_user_id, issued_at, remarks
             ) VALUES (
                :cid, :bid, :did, :baid,
                :rcid, :rsid, :rtid,
                :omid, :dtype,
                :dcid, :dsid, :dtid,
                :pid, 'OUTBOUND_IN_TRANSIT', 'NOT_APPLICABLE',
                :istaff, :iuser, NOW(), :rem
             )
             RETURNING doc_issue_id"
        );
        $ins->bindValue(':cid', (int) $item['case_id'], PDO::PARAM_INT);
        $ins->bindValue(':bid', (int) $item['bundle_id'], PDO::PARAM_INT);
        $ins->bindValue(':did', (int) $item['document_id'], PDO::PARAM_INT);
        $ins->bindValue(':baid', (int) $chk['bench_assignment_id'], PDO::PARAM_INT);
        $ins->bindValue(':rcid', (int) $actor['court_id'], PDO::PARAM_INT);
        $ins->bindValue(':rsid', (int) $actor['section_id'], PDO::PARAM_INT);
        $ins->bindValue(':rtid', $actor['table_id'], $actor['table_id'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $ins->bindValue(':omid', $outboundMovementId, PDO::PARAM_INT);
        $ins->bindValue(':dtype', (string) ($dest['destination_type_code'] ?? 'COPY'), PDO::PARAM_STR);
        $ins->bindValue(':dcid', $dest['destination_court_id'], $dest['destination_court_id'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $ins->bindValue(':dsid', $dest['destination_section_id'], $dest['destination_section_id'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $ins->bindValue(':dtid', $dest['destination_table_id'], $dest['destination_table_id'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $ins->bindValue(':pid', (int) $dest['purpose_id'], PDO::PARAM_INT);
        $ins->bindValue(':istaff', (int) $actor['staff_id'], PDO::PARAM_INT);
        $ins->bindValue(':iuser', (int) $actor['user_id'], PDO::PARAM_INT);
        $ins->bindValue(':rem', $remarks === '' ? null : $remarks, $remarks === '' ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $ins->execute();
        $docIssueId = (int) $ins->fetchColumn();

        AuditService::log(
            $pdo,
            (int) $actor['user_id'],
            'DISPATCH_RECEIPT',
            'DOCUMENT_DISPATCHED_TO_COPY',
            'document_temporary_issues',
            (string) $docIssueId,
            null,
            [
                'scope'                 => $actor['scope_label'],
                'case_id'               => (int) $item['case_id'],
                'bundle_id'             => (int) $item['bundle_id'],
                'document_id'           => (int) $item['document_id'],
                'permanent_case_number' => $item['permanent_case_number'] ?? null,
                'outbound_movement_id'  => $outboundMovementId,
                'destination_label'     => (string) $dest['destination_label'],
                'issue_status'          => 'OUTBOUND_IN_TRANSIT',
                'result'                => 'SUCCESS',
            ],
            $ip
        );

        return $docIssueId;
    }

    /**
     * Transactional hook executed when Copy Section acknowledges receipt of an individual DOCUMENT.
     *
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $dRow
     */
    public static function handleCopyDestinationReceiptInTx(
        PDO $pdo,
        array $actor,
        array $dRow,
        int $outboundMovementId,
        int $receiptId,
        ?string $ip = null
    ): void {
        $stmt = $pdo->prepare(
            "SELECT * FROM document_temporary_issues
             WHERE outbound_movement_id = :mid AND issue_status = 'OUTBOUND_IN_TRANSIT'
             FOR UPDATE"
        );
        $stmt->execute([':mid' => $outboundMovementId]);
        $dti = $stmt->fetch();
        if ($dti === false) {
            return;
        }

        $pdo->prepare(
            "UPDATE document_temporary_issues
             SET issue_status = 'RECEIVED_AT_DESTINATION',
                 outbound_receipt_id = :rid,
                 destination_received_at = NOW()
             WHERE doc_issue_id = :id"
        )->execute([
            ':rid' => $receiptId,
            ':id'  => (int) $dti['doc_issue_id'],
        ]);

        AuditService::log(
            $pdo,
            (int) $actor['user_id'],
            'DISPATCH_RECEIPT',
            'COPY_DOCUMENT_RECEIVED',
            'document_temporary_issues',
            (string) $dti['doc_issue_id'],
            ['issue_status' => 'OUTBOUND_IN_TRANSIT'],
            [
                'scope'                 => $actor['scope_label'],
                'case_id'               => (int) $dRow['case_id'],
                'bundle_id'             => (int) $dRow['bundle_id'],
                'document_id'           => (int) $dRow['document_id'],
                'permanent_case_number' => $dRow['permanent_case_number'] ?? null,
                'outbound_receipt_id'   => $receiptId,
                'issue_status'          => 'RECEIVED_AT_DESTINATION',
                'result'                => 'SUCCESS',
            ],
            $ip
        );
    }

    /**
     * Transactional hook executed when Copy Section dispatches an individual DOCUMENT back to its concerned Bench Clerk.
     *
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $item
     * @param array<string, mixed> $dest
     */
    public static function handleDocumentReturnDispatchInTx(
        PDO $pdo,
        array $actor,
        array $item,
        array $dest,
        int $returnMovementId,
        ?string $ip = null
    ): void {
        $stmt = $pdo->prepare(
            "SELECT * FROM document_temporary_issues
             WHERE document_id = :did AND issue_status <> 'RETURNED_TO_BENCH_CLERK'
             FOR UPDATE"
        );
        $stmt->execute([':did' => (int) $item['document_id']]);
        $dti = $stmt->fetch();
        if ($dti === false) {
            throw new RuntimeException('Cannot return document: no open document issue record exists.');
        }
        if ((string) $dti['issue_status'] !== 'RECEIVED_AT_DESTINATION') {
            throw new RuntimeException('Cannot dispatch return until Copy Section receipt has been acknowledged.');
        }
        if ((int) $dti['responsible_bench_section_id'] !== (int) $dest['destination_section_id']) {
            throw new RuntimeException('Return destination must be the concerned responsible Bench Clerk section.');
        }
        if (
            $dti['responsible_bench_table_id'] !== null
            && (int) ($dest['destination_table_id'] ?? 0) !== (int) $dti['responsible_bench_table_id']
        ) {
            throw new RuntimeException('Return destination must match the concerned responsible Bench Clerk physical work table.');
        }

        $pdo->prepare(
            "UPDATE document_temporary_issues
             SET issue_status = 'RETURN_IN_TRANSIT',
                 return_movement_id = :rmid,
                 return_dispatched_at = NOW()
             WHERE doc_issue_id = :id"
        )->execute([
            ':rmid' => $returnMovementId,
            ':id'   => (int) $dti['doc_issue_id'],
        ]);

        AuditService::log(
            $pdo,
            (int) $actor['user_id'],
            'DISPATCH_RECEIPT',
            'COPY_DOCUMENT_RETURN_DISPATCHED',
            'document_temporary_issues',
            (string) $dti['doc_issue_id'],
            ['issue_status' => 'RECEIVED_AT_DESTINATION'],
            [
                'scope'                 => $actor['scope_label'],
                'case_id'               => (int) $item['case_id'],
                'bundle_id'             => (int) $item['bundle_id'],
                'document_id'           => (int) $item['document_id'],
                'permanent_case_number' => $item['permanent_case_number'] ?? null,
                'return_movement_id'    => $returnMovementId,
                'destination_label'     => (string) $dest['destination_label'],
                'issue_status'          => 'RETURN_IN_TRANSIT',
                'result'                => 'SUCCESS',
            ],
            $ip
        );
    }

    /**
     * Build parent bundle availability context for Bench Clerk returning document receipt screen.
     *
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $item
     * @return array{is_bench_document_return: bool, parent_bundle_available: bool, parent_bundle_location_label: string}
     */
    public static function getReinsertionContextForReceive(PDO $pdo, array $actor, array $item, array $activeMv): array
    {
        if (
            ($actor['section_type_code'] ?? '') !== 'BENCH_CLERK'
            || ($item['entity_kind'] ?? '') !== 'DOCUMENT'
        ) {
            return [
                'is_bench_document_return'     => false,
                'parent_bundle_available'      => false,
                'parent_bundle_location_label' => '',
            ];
        }

        $dtiStmt = $pdo->prepare(
            "SELECT doc_issue_id FROM document_temporary_issues
             WHERE return_movement_id = :mid AND issue_status = 'RETURN_IN_TRANSIT'
             LIMIT 1"
        );
        $dtiStmt->execute([':mid' => (int) ($activeMv['movement_id'] ?? 0)]);
        if ($dtiStmt->fetchColumn() === false) {
            return [
                'is_bench_document_return'     => false,
                'parent_bundle_available'      => false,
                'parent_bundle_location_label' => '',
            ];
        }

        $bStmt = $pdo->prepare(
            "SELECT cb.current_section_id, cb.current_table_id, cb.current_movement_status,
                    c.court_name, s.section_name, t.table_name
             FROM case_bundles cb
             LEFT JOIN sections s ON s.section_id = cb.current_section_id
             LEFT JOIN courts c ON c.court_id = s.court_id
             LEFT JOIN section_tables t ON t.table_id = cb.current_table_id
             WHERE cb.bundle_id = :bid
             LIMIT 1"
        );
        $bStmt->execute([':bid' => (int) $item['bundle_id']]);
        $bRow = $bStmt->fetch();
        if ($bRow === false) {
            return [
                'is_bench_document_return'     => true,
                'parent_bundle_available'      => false,
                'parent_bundle_location_label' => 'Unknown',
            ];
        }

        $inCustody = CustodyService::isEntityWithinActorCustody(
            $actor,
            $bRow['current_section_id'] !== null ? (int) $bRow['current_section_id'] : null,
            $bRow['current_table_id'] !== null ? (int) $bRow['current_table_id'] : null
        ) && !in_array((string) $bRow['current_movement_status'], ['IN_TRANSIT', 'DISPATCHED_EXTERNAL'], true);

        $loc = CustodyService::buildLocationLabel(
            $bRow['court_name'] ?? null,
            (string) ($bRow['section_name'] ?? 'Unassigned'),
            $bRow['table_name'] ?? null
        );
        if (in_array((string) $bRow['current_movement_status'], ['IN_TRANSIT', 'DISPATCHED_EXTERNAL'], true)) {
            $loc .= ' (' . $bRow['current_movement_status'] . ')';
        }

        return [
            'is_bench_document_return'     => true,
            'parent_bundle_available'      => $inCustody,
            'parent_bundle_location_label' => $loc,
        ];
    }

    /**
     * Transactional hook executed when concerned Bench Clerk receives a returning DOCUMENT.
     *
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $dRow  Includes bundle_current_section_id, bundle_current_table_id, bundle_movement_status
     * @param array<string, mixed> $mv
     * @return array{is_return: bool, physical_presence_status: string, reinsertion_status: string, doc_issue_id: ?int}
     */
    public static function handleBenchDocumentReturnReceiptInTx(
        PDO $pdo,
        array $actor,
        array $dRow,
        array $mv,
        int $receiptId,
        bool $confirmReinsertion,
        string $notes,
        ?string $ip = null
    ): array {
        $stmt = $pdo->prepare(
            "SELECT * FROM document_temporary_issues
             WHERE return_movement_id = :mid AND issue_status = 'RETURN_IN_TRANSIT'
             FOR UPDATE"
        );
        $stmt->execute([':mid' => (int) $mv['movement_id']]);
        $dti = $stmt->fetch();
        if ($dti === false) {
            return [
                'is_return'                => false,
                'physical_presence_status' => 'DETACHED_AT_SECTION',
                'reinsertion_status'       => 'NOT_APPLICABLE',
                'doc_issue_id'             => null,
            ];
        }

        if ((int) $dti['responsible_bench_section_id'] !== (int) $actor['section_id']) {
            throw new RuntimeException('Return receipt denied: this document belongs to a different responsible Bench Clerk Section.');
        }
        if (
            $dti['responsible_bench_table_id'] !== null
            && ($actor['role_code'] !== 'TABLE_STAFF' || (int) $actor['table_id'] !== (int) $dti['responsible_bench_table_id'])
        ) {
            throw new RuntimeException('Return receipt denied: this document must be acknowledged at its responsible Bench Clerk work table.');
        }

        $bundleAvailable = CustodyService::isEntityWithinActorCustody(
            $actor,
            $dRow['bundle_current_section_id'] !== null ? (int) $dRow['bundle_current_section_id'] : null,
            $dRow['bundle_current_table_id'] !== null ? (int) $dRow['bundle_current_table_id'] : null
        ) && !in_array((string) $dRow['bundle_movement_status'], ['IN_TRANSIT', 'DISPATCHED_EXTERNAL'], true);

        if ($confirmReinsertion && !$bundleAvailable) {
            throw new RuntimeException('Cannot confirm physical reinsertion: the original case bundle is not currently present in your verified custody.');
        }

        $docIssueId = (int) $dti['doc_issue_id'];
        if ($confirmReinsertion) {
            $reinsertionStatus = 'REINSERTED_INTO_BUNDLE';
            $presenceStatus = 'RETURNED_TO_BUNDLE';
            $pdo->prepare(
                "UPDATE document_temporary_issues
                 SET issue_status = 'RETURNED_TO_BENCH_CLERK',
                     return_receipt_id = :rid,
                     returned_at = NOW(),
                     reinsertion_status = 'REINSERTED_INTO_BUNDLE',
                     reinserted_at = NOW(),
                     reinserted_by_staff_id = :rstaff,
                     reinserted_by_user_id = :ruser,
                     reinsertion_bundle_section_id = :bsid,
                     reinsertion_bundle_table_id = :btid,
                     reinsertion_notes = :rnotes
                 WHERE doc_issue_id = :id"
            )->execute([
                ':rid'    => $receiptId,
                ':rstaff' => (int) $actor['staff_id'],
                ':ruser'  => (int) $actor['user_id'],
                ':bsid'   => (int) $dRow['bundle_current_section_id'],
                ':btid'   => $dRow['bundle_current_table_id'] !== null ? (int) $dRow['bundle_current_table_id'] : null,
                ':rnotes' => $notes === '' ? 'Confirmed reinserted during return receipt.' : $notes,
                ':id'     => $docIssueId,
            ]);
        } else {
            $reinsertionStatus = 'PENDING_REINSERTION';
            $presenceStatus = 'RETURNED_PENDING_REINSERTION';
            $pdo->prepare(
                "UPDATE document_temporary_issues
                 SET issue_status = 'RETURNED_TO_BENCH_CLERK',
                     return_receipt_id = :rid,
                     returned_at = NOW(),
                     reinsertion_status = 'PENDING_REINSERTION'
                 WHERE doc_issue_id = :id"
            )->execute([
                ':rid' => $receiptId,
                ':id'  => $docIssueId,
            ]);
        }

        $pdo->prepare(
            'UPDATE movements SET actual_return_at = NOW() WHERE movement_id = :omid'
        )->execute([
            ':omid' => (int) $dti['outbound_movement_id'],
        ]);

        AuditService::log(
            $pdo,
            (int) $actor['user_id'],
            'DISPATCH_RECEIPT',
            'DOCUMENT_RETURN_RECEIVED',
            'document_temporary_issues',
            (string) $docIssueId,
            ['issue_status' => 'RETURN_IN_TRANSIT'],
            [
                'scope'                 => $actor['scope_label'],
                'case_id'               => (int) $dRow['case_id'],
                'bundle_id'             => (int) $dRow['bundle_id'],
                'document_id'           => (int) $dRow['document_id'],
                'permanent_case_number' => $dRow['permanent_case_number'] ?? null,
                'return_receipt_id'     => $receiptId,
                'issue_status'          => 'RETURNED_TO_BENCH_CLERK',
                'reinsertion_status'    => $reinsertionStatus,
                'result'                => 'SUCCESS',
            ],
            $ip
        );

        AuditService::log(
            $pdo,
            (int) $actor['user_id'],
            'DISPATCH_RECEIPT',
            $confirmReinsertion ? 'DOCUMENT_REINSERTION_CONFIRMED' : 'DOCUMENT_REINSERTION_PENDING',
            'documents',
            (string) $dRow['document_id'],
            ['physical_presence_status' => 'DETACHED_IN_TRANSIT'],
            [
                'scope'                    => $actor['scope_label'],
                'bundle_id'                => (int) $dRow['bundle_id'],
                'doc_issue_id'             => $docIssueId,
                'parent_bundle_available'  => $bundleAvailable,
                'physical_presence_status' => $presenceStatus,
                'result'                   => 'SUCCESS',
            ],
            $ip
        );

        return [
            'is_return'                => true,
            'physical_presence_status' => $presenceStatus,
            'reinsertion_status'       => $reinsertionStatus,
            'doc_issue_id'             => $docIssueId,
        ];
    }

    /**
     * Explicit subsequent confirmation that a returned pending document has been physically placed back into the original bundle.
     *
     * @param array<string, mixed> $authUser
     * @return array<string, mixed>
     */
    public static function confirmPendingReinsertion(
        PDO $pdo,
        array $authUser,
        int $documentId,
        string $notes = '',
        ?string $ip = null
    ): array {
        $actor = CustodyService::assertOperationalActor($pdo, $authUser, 'MOVEMENT_RECEIVE');
        if ((string) ($actor['section_type_code'] ?? '') !== 'BENCH_CLERK') {
            throw new RuntimeException('Only authorised Bench Clerk staff can confirm bundle reinsertion.');
        }
        $cleanNotes = Validator::cleanString($notes, 500);

        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare(
                "SELECT d.document_id, d.tracked_entity_id, d.case_id, d.bundle_id,
                        d.physical_presence_status, d.current_section_id, d.current_table_id, d.current_movement_status,
                        cb.bundle_reference_number, cb.current_section_id AS bundle_section_id,
                        cb.current_table_id AS bundle_table_id, cb.current_movement_status AS bundle_movement_status,
                        c.permanent_case_number, c.responsible_bench_section_id, c.responsible_bench_table_id
                 FROM documents d
                 JOIN case_bundles cb ON cb.bundle_id = d.bundle_id
                 JOIN cases c ON c.case_id = d.case_id
                 WHERE d.document_id = :did
                 FOR UPDATE OF c, cb, d"
            );
            $stmt->execute([':did' => $documentId]);
            $row = $stmt->fetch();
            if ($row === false) {
                throw new RuntimeException('Document record not found.');
            }

            if ((string) $row['physical_presence_status'] !== 'RETURNED_PENDING_REINSERTION') {
                throw new RuntimeException('This document is not awaiting physical bundle reinsertion.');
            }
            if (
                !CustodyService::isEntityWithinActorCustody(
                    $actor,
                    $row['current_section_id'] !== null ? (int) $row['current_section_id'] : null,
                    $row['current_table_id'] !== null ? (int) $row['current_table_id'] : null
                )
                || in_array((string) $row['current_movement_status'], ['IN_TRANSIT', 'DISPATCHED_EXTERNAL'], true)
            ) {
                throw new RuntimeException('Reinsertion denied: document is not physically within your verified custody.');
            }
            if (
                !CustodyService::isEntityWithinActorCustody(
                    $actor,
                    $row['bundle_section_id'] !== null ? (int) $row['bundle_section_id'] : null,
                    $row['bundle_table_id'] !== null ? (int) $row['bundle_table_id'] : null
                )
                || in_array((string) $row['bundle_movement_status'], ['IN_TRANSIT', 'DISPATCHED_EXTERNAL'], true)
            ) {
                throw new RuntimeException('Cannot confirm reinsertion: the original case bundle is not physically available in your verified custody.');
            }

            $pdo->prepare(
                "UPDATE documents
                 SET physical_presence_status = 'RETURNED_TO_BUNDLE',
                     last_verified_at = NOW(),
                     updated_by = :uby
                 WHERE document_id = :did"
            )->execute([
                ':uby' => (int) $actor['user_id'],
                ':did' => $documentId,
            ]);

            $dtiStmt = $pdo->prepare(
                "SELECT doc_issue_id, return_movement_id, return_receipt_id
                 FROM document_temporary_issues
                 WHERE document_id = :did
                   AND issue_status = 'RETURNED_TO_BENCH_CLERK'
                   AND reinsertion_status = 'PENDING_REINSERTION'
                 ORDER BY returned_at DESC, doc_issue_id DESC
                 LIMIT 1
                 FOR UPDATE"
            );
            $dtiStmt->execute([':did' => $documentId]);
            $dti = $dtiStmt->fetch();
            $docIssueId = null;
            if ($dti !== false) {
                $docIssueId = (int) $dti['doc_issue_id'];
                $pdo->prepare(
                    "UPDATE document_temporary_issues
                     SET reinsertion_status = 'REINSERTED_INTO_BUNDLE',
                         reinserted_at = NOW(),
                         reinserted_by_staff_id = :rstaff,
                         reinserted_by_user_id = :ruser,
                         reinsertion_bundle_section_id = :bsid,
                         reinsertion_bundle_table_id = :btid,
                         reinsertion_notes = :rnotes
                     WHERE doc_issue_id = :id"
                )->execute([
                    ':rstaff' => (int) $actor['staff_id'],
                    ':ruser'  => (int) $actor['user_id'],
                    ':bsid'   => (int) $row['bundle_section_id'],
                    ':btid'   => $row['bundle_table_id'] !== null ? (int) $row['bundle_table_id'] : null,
                    ':rnotes' => $cleanNotes === '' ? 'Physical reinsertion into original bundle confirmed.' : $cleanNotes,
                    ':id'     => $docIssueId,
                ]);
            }

            $pdo->prepare(
                "INSERT INTO custody_history (
                    tracked_entity_id, movement_id, receipt_id, event_type,
                    custody_court_id, custody_section_id, custody_table_id,
                    custodian_staff_id, verified_by_user_id, verified_at, notes
                 ) VALUES (
                    :teid, :mid, :rid, 'RETURN_VERIFIED',
                    :ccid, :csid, :ctid,
                    :cstaff, :vby, NOW(), :notes
                 )"
            )->execute([
                ':teid'   => (int) $row['tracked_entity_id'],
                ':mid'    => $dti !== false ? $dti['return_movement_id'] : null,
                ':rid'    => $dti !== false ? $dti['return_receipt_id'] : null,
                ':ccid'   => $actor['court_id'],
                ':csid'   => (int) $actor['section_id'],
                ':ctid'   => $actor['table_id'],
                ':cstaff' => (int) $actor['staff_id'],
                ':vby'    => (int) $actor['user_id'],
                ':notes'  => 'Physically reinserted into original bundle ' . $row['bundle_reference_number'] . ($cleanNotes !== '' ? ' (' . $cleanNotes . ')' : ''),
            ]);

            AuditService::log(
                $pdo,
                (int) $actor['user_id'],
                'DISPATCH_RECEIPT',
                'DOCUMENT_REINSERTION_CONFIRMED',
                'documents',
                (string) $documentId,
                ['physical_presence_status' => 'RETURNED_PENDING_REINSERTION'],
                [
                    'scope'                    => $actor['scope_label'],
                    'case_id'                  => (int) $row['case_id'],
                    'bundle_id'                => (int) $row['bundle_id'],
                    'doc_issue_id'             => $docIssueId,
                    'physical_presence_status' => 'RETURNED_TO_BUNDLE',
                    'result'                   => 'SUCCESS',
                ],
                $ip
            );

            $pdo->commit();

            return [
                'document_id'              => $documentId,
                'case_id'                  => (int) $row['case_id'],
                'bundle_id'                => (int) $row['bundle_id'],
                'physical_presence_status' => 'RETURNED_TO_BUNDLE',
                'reinsertion_status'       => 'REINSERTED_INTO_BUNDLE',
            ];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Scoped paginated list of individual documents currently physically in Copy Section / Table custody.
     *
     * @param array<string, mixed> $authUser
     * @return array{rows: array<int, array<string, mixed>>, total: int, page: int, per_page: int, total_pages: int}
     */
    public static function listDocumentsInCustodyPaginated(
        PDO $pdo,
        array $authUser,
        string $search = '',
        int $page = 1,
        int $perPage = 15
    ): array {
        $actor = CustodyService::assertOperationalActor($pdo, $authUser, null);
        $sid = (int) $actor['section_id'];
        $tid = $actor['role_code'] === 'TABLE_STAFF' ? (int) $actor['table_id'] : null;

        $where = [
            'd.current_section_id = :sid',
            "d.current_movement_status NOT IN ('IN_TRANSIT', 'DISPATCHED_EXTERNAL')",
        ];
        $params = [':sid' => $sid];
        if ($tid !== null) {
            $where[] = 'd.current_table_id = :tid';
            $params[':tid'] = $tid;
        }

        $cleanSearch = trim($search);
        if ($cleanSearch !== '') {
            $where[] = "(COALESCE(c.permanent_case_number, '') ILIKE :q OR c.temporary_case_number ILIKE :q OR cb.bundle_reference_number ILIKE :q OR d.document_title ILIKE :q OR dt.type_name ILIKE :q)";
            $params[':q'] = '%' . $cleanSearch . '%';
        }

        $fromSql = "FROM documents d
                    JOIN cases c ON c.case_id = d.case_id
                    JOIN case_bundles cb ON cb.bundle_id = d.bundle_id
                    JOIN document_types dt ON dt.document_type_id = d.document_type_id
                    LEFT JOIN document_temporary_issues dti ON dti.document_id = d.document_id AND dti.issue_status <> 'RETURNED_TO_BENCH_CLERK'
                    LEFT JOIN movements omv ON omv.movement_id = dti.outbound_movement_id
                    LEFT JOIN sections ssec ON ssec.section_id = omv.source_section_id
                    LEFT JOIN courts scrt ON scrt.court_id = omv.source_court_id
                    LEFT JOIN section_tables stbl ON stbl.table_id = omv.source_table_id
                    WHERE " . implode(' AND ', $where);

        $cntStmt = $pdo->prepare('SELECT COUNT(*) ' . $fromSql);
        $cntStmt->execute($params);
        $total = (int) $cntStmt->fetchColumn();

        $perPage = max(5, min(100, $perPage));
        $totalPages = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($totalPages, $page));
        $offset = ($page - 1) * $perPage;

        $dataSql = "SELECT d.document_id, d.tracked_entity_id, d.document_title, d.page_count,
                           d.physical_presence_status, d.current_movement_status, d.last_verified_at,
                           dt.type_name AS document_type_name,
                           c.case_id, c.permanent_case_number, c.temporary_case_number,
                           cb.bundle_id, cb.bundle_reference_number,
                           dti.doc_issue_id, dti.issue_status, dti.outbound_movement_id,
                           scrt.court_name AS src_court_name, ssec.section_name AS src_section_name, stbl.table_name AS src_table_name
                    $fromSql
                    ORDER BY d.last_verified_at DESC NULLS LAST, d.document_id DESC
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
            $r['document_reference'] = QrCodeService::documentReferenceForId((int) $r['document_id']);
            $r['received_from_label'] = !empty($r['src_section_name'])
                ? CustodyService::buildLocationLabel($r['src_court_name'] ?? null, (string) $r['src_section_name'], $r['src_table_name'] ?? null)
                : '—';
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

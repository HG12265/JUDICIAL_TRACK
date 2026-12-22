<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Phase 14: Unified Court-to-Court Physical Case Bundle Transfer Service
 * Manages the 7-step bidirectional inter-court transfer workflow exclusively through
 * sending and receiving Scrutiny (Sheristadar) Sections:
 *   1. Source Bench Clerk -> Source Scrutiny (INITIATED / IN_TRANSIT_TO_SOURCE_SCRUTINY)
 *   2. Source Scrutiny Receipt (READY_FOR_COURT_TRANSFER)
 *   3. Source Scrutiny -> Destination Scrutiny with mandatory Transfer Reason (IN_TRANSIT_TO_DESTINATION_COURT)
 *   4. Destination Scrutiny Receipt (PENDING_TRANSFER_VERIFICATION; ownership updates, old Bench closed)
 *   5. Destination Scrutiny Physical Document Verification (TRANSFER_VERIFIED or DISCREPANCY_RECORDED)
 *   6. Destination Scrutiny -> Destination Bench Clerk (IN_TRANSIT_TO_BENCH_CLERK)
 *   7. Destination Bench Clerk Receipt (COMPLETED; new Bench assignment created)
 *
 * Preserves permanent_case_number, temporary_case_number, original_court_id, bundle_id,
 * original QR identities, initial Scrutiny records, and sealing records.
 */

if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(403);
    exit('Access denied.');
}

final class CourtTransferService
{
    public const MAX_TRANSFER_REASON_LEN = 1000;

    public const ACTIVE_STATUSES = [
        'INITIATED',
        'IN_TRANSIT_TO_SOURCE_SCRUTINY',
        'READY_FOR_COURT_TRANSFER',
        'IN_TRANSIT_TO_DESTINATION_COURT',
        'PENDING_TRANSFER_VERIFICATION',
        'DISCREPANCY_RECORDED',
        'TRANSFER_VERIFIED',
        'IN_TRANSIT_TO_BENCH_CLERK',
    ];

    public const STATUS_LABELS = [
        'INITIATED'                       => 'Transfer Initiated',
        'IN_TRANSIT_TO_SOURCE_SCRUTINY'   => 'In Transit to Sending Scrutiny',
        'READY_FOR_COURT_TRANSFER'        => 'Ready for Court Transfer',
        'IN_TRANSIT_TO_DESTINATION_COURT' => 'In Transit to Destination Court',
        'PENDING_TRANSFER_VERIFICATION'   => 'Pending Transfer Verification',
        'DISCREPANCY_RECORDED'            => 'Discrepancy Recorded',
        'TRANSFER_VERIFIED'               => 'Ready for Bench Clerk Dispatch',
        'IN_TRANSIT_TO_BENCH_CLERK'       => 'In Transit to Destination Bench Clerk',
        'COMPLETED'                       => 'Transfer Completed',
        'IN_TRANSIT'                      => 'In Transit',
        'ACKNOWLEDGED'                    => 'Acknowledged',
        'REJECTED'                        => 'Rejected',
        'CANCELLED'                       => 'Cancelled',
    ];

    public const DISCREPANCY_CATEGORIES = [
        'MISSING_DOCUMENT'    => 'Missing Document',
        'INCORRECT_DOCUMENT'  => 'Incorrect Document',
        'PAGE_COUNT_MISMATCH' => 'Page Count Mismatch',
        'UNVERIFIED_DOCUMENT' => 'Unverified Document',
        'OTHER_DISCREPANCY'   => 'Other Discrepancy',
    ];

    public static function statusLabel(string $status): string
    {
        return self::STATUS_LABELS[$status] ?? ucwords(strtolower(str_replace('_', ' ', $status)));
    }

    public static function validateTransferReason(mixed $raw): string
    {
        if (!is_string($raw)) {
            throw new InvalidArgumentException('Transfer Reason is required for inter-court dispatch.');
        }
        $trimmed = trim($raw);
        if ($trimmed === '') {
            throw new InvalidArgumentException('Transfer Reason cannot be empty or whitespace only.');
        }
        if (mb_strlen($trimmed, 'UTF-8') > self::MAX_TRANSFER_REASON_LEN) {
            throw new InvalidArgumentException(
                sprintf('Transfer Reason must not exceed %d characters.', self::MAX_TRANSFER_REASON_LEN)
            );
        }
        return $trimmed;
    }

    public static function generateTransferReference(PDO $pdo): string
    {
        $seq = (int) $pdo->query("SELECT nextval('seq_court_transfer_ref')")->fetchColumn();
        $year = (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y');
        return sprintf('TR-%s-%06d', $year, $seq);
    }

    /**
     * Fetch the single active Phase 14 court transfer record for a bundle, if any.
     *
     * @return array<string, mixed>|null
     */
    public static function getActiveTransferForBundle(PDO $pdo, int $bundleId, bool $forUpdate = false): ?array
    {
        $lock = $forUpdate ? ' FOR UPDATE' : '';
        $inSql = "'" . implode("','", self::ACTIVE_STATUSES) . "'";
        $stmt = $pdo->prepare(
            "SELECT * FROM court_transfers
             WHERE bundle_id = :bid AND transfer_status IN ($inSql)
             ORDER BY transfer_id DESC
             LIMIT 1$lock"
        );
        $stmt->execute([':bid' => $bundleId]);
        $row = $stmt->fetch();
        return $row !== false ? $row : null;
    }

    /**
     * Strictly validate that ALL registered active documents in the current document index
     * are physically present inside the original case bundle with zero detached, in-transit,
     * pending-reinsertion, or open-issue documents.
     *
     * @return array{
     *     complete: bool,
     *     reason: string,
     *     index_version_id: ?int,
     *     total_registered: int,
     *     present_count: int,
     *     separately_issued_count: int,
     *     pending_reinsertion_count: int,
     *     outstanding_docs: array<int, array<string, mixed>>
     * }
     */
    public static function checkCompleteBundleForCourtTransfer(PDO $pdo, int $caseId, int $bundleId, bool $lockRows = false): array
    {
        $emptyFail = static function (string $reason): array {
            return [
                'complete'                  => false,
                'reason'                    => $reason,
                'index_version_id'          => null,
                'total_registered'          => 0,
                'present_count'             => 0,
                'separately_issued_count' => 0,
                'pending_reinsertion_count' => 0,
                'outstanding_docs'          => [],
            ];
        };

        $idxStmt = $pdo->prepare(
            'SELECT index_version_id, version_number
             FROM document_index_versions
             WHERE bundle_id = :bid AND is_current = TRUE
             LIMIT 1' . ($lockRows ? ' FOR SHARE' : '')
        );
        $idxStmt->execute([':bid' => $bundleId]);
        $idx = $idxStmt->fetch();
        if ($idx === false) {
            return $emptyFail('Transfer Cannot Be Completed: No current document index exists for this case bundle.');
        }
        $idxVerId = (int) $idx['index_version_id'];

        $lockSql = $lockRows ? ' FOR UPDATE OF d' : '';
        $docStmt = $pdo->prepare(
            "SELECT d.document_id, d.case_id, d.bundle_id, d.tracked_entity_id,
                    d.document_title, d.page_count, d.bundle_order_index,
                    d.physical_presence_status, d.current_movement_status,
                    d.current_section_id, d.current_table_id,
                    dt.type_name AS document_type_name,
                    c.court_name AS custody_court_name,
                    s.section_name AS custody_section_name,
                    t.table_name AS custody_table_name,
                    (SELECT COUNT(*) FROM movements m
                     WHERE m.tracked_entity_id = d.tracked_entity_id
                       AND m.movement_status_code IN ('IN_TRANSIT', 'DISPATCHED_EXTERNAL')) AS active_mv_cnt,
                    (SELECT COUNT(*) FROM document_temporary_issues dti
                     WHERE dti.document_id = d.document_id
                       AND (dti.issue_status <> 'RETURNED_TO_BENCH_CLERK' OR dti.reinsertion_status = 'PENDING_REINSERTION')) AS open_dti_cnt
             FROM documents d
             JOIN document_types dt ON dt.document_type_id = d.document_type_id
             LEFT JOIN sections s ON s.section_id = d.current_section_id
             LEFT JOIN courts c ON c.court_id = s.court_id
             LEFT JOIN section_tables t ON t.table_id = d.current_table_id
             WHERE d.bundle_id = :bid AND d.case_id = :cid
             ORDER BY d.bundle_order_index ASC$lockSql"
        );
        $docStmt->execute([':bid' => $bundleId, ':cid' => $caseId]);
        $docs = $docStmt->fetchAll();

        $entryStmt = $pdo->prepare(
            'SELECT document_id, index_entry_id FROM document_index_entries WHERE index_version_id = :vid ORDER BY sequence_no ASC'
        );
        $entryStmt->execute([':vid' => $idxVerId]);
        $entryMap = [];
        foreach ($entryStmt->fetchAll() as $er) {
            $entryMap[(int) $er['document_id']] = (int) $er['index_entry_id'];
        }

        if (count($docs) === 0 || count($entryMap) === 0) {
            return $emptyFail('Transfer Cannot Be Completed: Case bundle has no registered active documents in the current index.');
        }

        $docIdSet = [];
        $present = 0;
        $separatelyIssued = 0;
        $pendingReins = 0;
        $outstanding = [];

        foreach ($docs as $d) {
            $did = (int) $d['document_id'];
            $docIdSet[$did] = true;
            $pres = (string) $d['physical_presence_status'];
            $activeMv = (int) ($d['active_mv_cnt'] ?? 0) > 0 || in_array((string) $d['current_movement_status'], ['IN_TRANSIT', 'DISPATCHED_EXTERNAL'], true);
            $openDti = (int) ($d['open_dti_cnt'] ?? 0) > 0;
            $inIndex = array_key_exists($did, $entryMap);

            $isPresent = in_array($pres, ['IN_BUNDLE', 'RETURNED_TO_BUNDLE'], true) && !$activeMv && !$openDti && $inIndex;
            if ($isPresent) {
                $present++;
            } else {
                if ($pres === 'RETURNED_PENDING_REINSERTION') {
                    $pendingReins++;
                } elseif (in_array($pres, ['DETACHED_IN_TRANSIT', 'DETACHED_AT_SECTION'], true) || $activeMv || $openDti) {
                    $separatelyIssued++;
                }
                $loc = CustodyService::buildLocationLabel(
                    $d['custody_court_name'] ?? null,
                    (string) ($d['custody_section_name'] ?? 'Unknown'),
                    $d['custody_table_name'] ?? null
                );
                $outstanding[] = [
                    'document_id'              => $did,
                    'document_reference'       => QrCodeService::documentReferenceForId($did),
                    'document_type_name'       => (string) $d['document_type_name'],
                    'document_title'           => (string) $d['document_title'],
                    'physical_presence_status' => $pres,
                    'current_movement_status'  => (string) $d['current_movement_status'],
                    'last_verified_location'   => $loc,
                    'in_active_index'          => $inIndex,
                ];
            }
        }

        // Check for index entries pointing to missing/mismatched documents
        $indexMismatch = false;
        foreach ($entryMap as $eidDocId => $entryId) {
            if (!isset($docIdSet[$eidDocId])) {
                $indexMismatch = true;
                break;
            }
        }

        $total = count($docs);
        if ($indexMismatch) {
            return [
                'complete'                  => false,
                'reason'                    => 'Transfer Cannot Be Completed: Document index membership is inconsistent with registered bundle documents.',
                'index_version_id'          => $idxVerId,
                'total_registered'          => $total,
                'present_count'             => $present,
                'separately_issued_count' => $separatelyIssued,
                'pending_reinsertion_count' => $pendingReins,
                'outstanding_docs'          => $outstanding,
            ];
        }

        if ($present !== $total || count($outstanding) > 0) {
            $reason = sprintf(
                'Transfer Cannot Be Completed: All registered documents must be physically present in the original case bundle before initiating a court-to-court transfer. (%d total, %d present, %d separately issued, %d pending reinsertion)',
                $total,
                $present,
                $separatelyIssued,
                $pendingReins
            );
            return [
                'complete'                  => false,
                'reason'                    => $reason,
                'index_version_id'          => $idxVerId,
                'total_registered'          => $total,
                'present_count'             => $present,
                'separately_issued_count' => $separatelyIssued,
                'pending_reinsertion_count' => $pendingReins,
                'outstanding_docs'          => $outstanding,
            ];
        }

        return [
            'complete'                  => true,
            'reason'                    => '',
            'index_version_id'          => $idxVerId,
            'total_registered'          => $total,
            'present_count'             => $present,
            'separately_issued_count' => 0,
            'pending_reinsertion_count' => 0,
            'outstanding_docs'          => [],
        ];
    }

    /**
     * Assert complete bundle integrity or throw RuntimeException.
     *
     * @return array<string, mixed>
     */
    public static function assertCompleteBundleForCourtTransfer(PDO $pdo, int $caseId, int $bundleId, bool $lockRows = false): array
    {
        $res = self::checkCompleteBundleForCourtTransfer($pdo, $caseId, $bundleId, $lockRows);
        if (!$res['complete']) {
            throw new RuntimeException($res['reason']);
        }
        return $res;
    }

    /**
     * Check if a bundle is blocked by any open temporary issue (Court Hall / Steno).
     */
    public static function hasOpenTemporaryIssue(PDO $pdo, int $bundleId): bool
    {
        $stmt = $pdo->prepare(
            "SELECT 1 FROM temporary_issues WHERE bundle_id = :bid AND issue_status <> 'RETURNED_TO_BENCH_CLERK' LIMIT 1"
        );
        $stmt->execute([':bid' => $bundleId]);
        return $stmt->fetchColumn() !== false;
    }

    /**
     * Check whether a Scrutiny section/table actor is allowed to view/act on a court transfer record.
     *
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $transfer
     */
    public static function isTransferVisibleToUser(array $authUser, array $transfer): bool
    {
        if (!empty($authUser['is_super_admin'])) {
            return true;
        }
        $active = $authUser['active_assignment'] ?? null;
        if (!is_array($active)) {
            return false;
        }
        $role = (string) ($active['role_code'] ?? '');
        $cid = isset($active['court_id']) ? (int) $active['court_id'] : 0;
        $sid = isset($active['section_id']) ? (int) $active['section_id'] : 0;

        if ($role === 'COURT_ADMIN') {
            return $cid > 0 && ((int) $transfer['from_court_id'] === $cid || (int) ($transfer['to_court_id'] ?? 0) === $cid);
        }
        if ($role === 'SECTION_STAFF' || $role === 'TABLE_STAFF') {
            if ($sid > 0 && (
                (int) ($transfer['source_bench_section_id'] ?? 0) === $sid
                || (int) ($transfer['sending_scrutiny_section_id'] ?? 0) === $sid
                || (int) ($transfer['receiving_scrutiny_section_id'] ?? 0) === $sid
                || (int) ($transfer['destination_bench_section_id'] ?? 0) === $sid
            )) {
                return true;
            }
        }
        return false;
    }

    /**
     * Step 1 Hook: Called inside MovementService::dispatchByQrToken() transaction when
     * Bench Clerk dispatches a bundle to same-court Scrutiny with rule BENCH_TO_SCRUTINY_TRANSFER.
     *
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $item
     * @param array<string, mixed> $dest
     */
    public static function initiateFromBenchDispatchInTx(
        PDO $pdo,
        array $actor,
        array $item,
        array $dest,
        int $movementId,
        string $remarks,
        ?string $ip = null
    ): int {
        $caseId = (int) $item['case_id'];
        $bundleId = (int) $item['bundle_id'];

        $elig = BenchClerkService::checkBundleEligibleForBenchDispatch($pdo, $actor, $item);
        if (!$elig['eligible'] || $elig['bench_assignment_id'] === null) {
            throw new RuntimeException($elig['reason']);
        }
        if (self::getActiveTransferForBundle($pdo, $bundleId, true) !== null) {
            throw new RuntimeException('An active court transfer already exists for this physical bundle.');
        }

        $comp = self::assertCompleteBundleForCourtTransfer($pdo, $caseId, $bundleId, true);
        $ref = self::generateTransferReference($pdo);

        $ins = $pdo->prepare(
            "INSERT INTO court_transfers (
                transfer_reference, case_id, bundle_id, from_court_id,
                source_bench_section_id, source_bench_table_id, source_bench_assignment_id,
                sending_scrutiny_section_id, sending_scrutiny_table_id,
                source_dispatch_movement_id, expected_index_version_id, expected_document_count,
                transfer_status, initiated_by_staff_id, initiated_by_user_id, initiated_at, remarks
             ) VALUES (
                :tref, :cid, :bid, :fcid,
                :sbsid, :sbtid, :sbaid,
                :sssid, :sstid,
                :sdmid, :ivid, :dcnt,
                'IN_TRANSIT_TO_SOURCE_SCRUTINY', :istaff, :iuser, NOW(), :rem
             )
             RETURNING transfer_id"
        );
        $ins->execute([
            ':tref'   => $ref,
            ':cid'    => $caseId,
            ':bid'    => $bundleId,
            ':fcid'   => (int) $actor['court_id'],
            ':sbsid'  => (int) $actor['section_id'],
            ':sbtid'  => $actor['table_id'],
            ':sbaid'  => $elig['bench_assignment_id'],
            ':sssid'  => (int) $dest['destination_section_id'],
            ':sstid'  => $dest['destination_table_id'],
            ':sdmid'  => $movementId,
            ':ivid'   => $comp['index_version_id'],
            ':dcnt'   => $comp['total_registered'],
            ':istaff' => (int) $actor['staff_id'],
            ':iuser'  => (int) $actor['user_id'],
            ':rem'    => $remarks === '' ? null : $remarks,
        ]);
        $transferId = (int) $ins->fetchColumn();

        AuditService::log(
            $pdo,
            (int) $actor['user_id'],
            'DISPATCH_RECEIPT',
            'COURT_TRANSFER_INITIATED',
            'court_transfers',
            (string) $transferId,
            null,
            [
                'scope'                 => $actor['scope_label'],
                'transfer_reference'    => $ref,
                'case_id'               => $caseId,
                'bundle_id'             => $bundleId,
                'permanent_case_number' => $item['permanent_case_number'] ?? null,
                'from_court_id'         => (int) $actor['court_id'],
                'sending_scrutiny_id'   => (int) $dest['destination_section_id'],
                'document_count'        => $comp['total_registered'],
                'transfer_status'       => 'IN_TRANSIT_TO_SOURCE_SCRUTINY',
                'result'                => 'SUCCESS',
            ],
            $ip
        );

        return $transferId;
    }

    /**
     * Step 2 & Step 4 Hook: Called inside MovementService::acknowledgeReceiptByQrToken()
     * when a Scrutiny actor receives a bundle that belongs to an active court transfer.
     *
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $bRow
     * @param array<string, mixed> $mv
     * @return array{handled: bool, is_destination_receipt: bool, transfer_id: ?int}
     */
    public static function handleScrutinyReceiptInTx(
        PDO $pdo,
        array $actor,
        array $bRow,
        array $mv,
        int $receiptId,
        ?string $ip = null
    ): array {
        $bundleId = (int) $bRow['bundle_id'];
        $caseId = (int) $bRow['case_id'];
        $mvId = (int) $mv['movement_id'];

        $tr = self::getActiveTransferForBundle($pdo, $bundleId, true);
        if ($tr === null) {
            return ['handled' => false, 'is_destination_receipt' => false, 'transfer_id' => null];
        }

        $transferId = (int) $tr['transfer_id'];
        $status = (string) $tr['transfer_status'];

        // Step 2: Source Scrutiny receipt
        if ($status === 'IN_TRANSIT_TO_SOURCE_SCRUTINY' && (int) ($tr['source_dispatch_movement_id'] ?? 0) === $mvId) {
            $pdo->prepare(
                "UPDATE court_transfers
                 SET transfer_status = 'READY_FOR_COURT_TRANSFER',
                     source_receipt_id = :rid,
                     sending_scrutiny_table_id = :tid,
                     source_received_at = NOW(),
                     source_received_by_staff_id = :staff
                 WHERE transfer_id = :trid"
            )->execute([
                ':rid'   => $receiptId,
                ':tid'   => $actor['table_id'],
                ':staff' => (int) $actor['staff_id'],
                ':trid'  => $transferId,
            ]);

            AuditService::log(
                $pdo,
                (int) $actor['user_id'],
                'DISPATCH_RECEIPT',
                'SOURCE_SCRUTINY_RECEIVED',
                'court_transfers',
                (string) $transferId,
                ['transfer_status' => 'IN_TRANSIT_TO_SOURCE_SCRUTINY'],
                [
                    'scope'              => $actor['scope_label'],
                    'transfer_reference' => $tr['transfer_reference'],
                    'case_id'            => $caseId,
                    'bundle_id'          => $bundleId,
                    'receipt_id'         => $receiptId,
                    'transfer_status'    => 'READY_FOR_COURT_TRANSFER',
                    'result'             => 'SUCCESS',
                ],
                $ip
            );

            return ['handled' => true, 'is_destination_receipt' => false, 'transfer_id' => $transferId];
        }

        // Step 4: Destination Scrutiny receipt — update current responsibility to receiving court
        // and supersede previous active Bench Clerk assignment while preserving full history.
        if ($status === 'IN_TRANSIT_TO_DESTINATION_COURT' && (int) ($tr['movement_id'] ?? 0) === $mvId) {
            $destCourtId = (int) $actor['court_id'];
            if ((int) ($tr['to_court_id'] ?? 0) !== $destCourtId) {
                throw new RuntimeException('Receipt denied: this inter-court transfer is addressed to a different destination court.');
            }

            // Supersede previous active Bench Clerk assignment cleanly (preserve history)
            $pdo->prepare(
                "UPDATE case_bench_assignments
                 SET is_active = FALSE,
                     superseded_at = NOW(),
                     superseded_by_user_id = :uby
                 WHERE case_id = :cid AND is_active = TRUE"
            )->execute([
                ':uby' => (int) $actor['user_id'],
                ':cid' => $caseId,
            ]);

            // Update current responsible court (preserve original_court_id and permanent_case_number permanently!)
            $pdo->prepare(
                "UPDATE cases
                 SET current_court_id = :dcid,
                     responsible_bench_section_id = NULL,
                     responsible_bench_table_id = NULL,
                     latest_bench_assignment_id = NULL,
                     updated_by = :uby
                 WHERE case_id = :cid"
            )->execute([
                ':dcid' => $destCourtId,
                ':uby'  => (int) $actor['user_id'],
                ':cid'  => $caseId,
            ]);

            $pdo->prepare(
                "UPDATE case_bundles
                 SET responsible_court_id = :dcid,
                     updated_by = :uby
                 WHERE bundle_id = :bid"
            )->execute([
                ':dcid' => $destCourtId,
                ':uby'  => (int) $actor['user_id'],
                ':bid'  => $bundleId,
            ]);

            $pdo->prepare(
                "UPDATE court_transfers
                 SET transfer_status = 'PENDING_TRANSFER_VERIFICATION',
                     intercourt_receipt_id = :rid,
                     receiving_scrutiny_table_id = :tid,
                     destination_received_at = NOW(),
                     destination_received_by_staff_id = :staff,
                     destination_received_by_user_id = :uid,
                     acknowledged_by_staff_id = :staff2,
                     acknowledged_at = NOW()
                 WHERE transfer_id = :trid"
            )->execute([
                ':rid'    => $receiptId,
                ':tid'    => $actor['table_id'],
                ':staff'  => (int) $actor['staff_id'],
                ':uid'    => (int) $actor['user_id'],
                ':staff2' => (int) $actor['staff_id'],
                ':trid'   => $transferId,
            ]);

            AuditService::log(
                $pdo,
                (int) $actor['user_id'],
                'DISPATCH_RECEIPT',
                'INTERCOURT_BUNDLE_RECEIVED',
                'court_transfers',
                (string) $transferId,
                ['transfer_status' => 'IN_TRANSIT_TO_DESTINATION_COURT', 'from_court_id' => (int) $tr['from_court_id']],
                [
                    'scope'              => $actor['scope_label'],
                    'transfer_reference' => $tr['transfer_reference'],
                    'case_id'            => $caseId,
                    'bundle_id'          => $bundleId,
                    'from_court_id'      => (int) $tr['from_court_id'],
                    'to_court_id'        => $destCourtId,
                    'receipt_id'         => $receiptId,
                    'transfer_status'    => 'PENDING_TRANSFER_VERIFICATION',
                    'result'             => 'SUCCESS',
                ],
                $ip
            );

            return ['handled' => true, 'is_destination_receipt' => true, 'transfer_id' => $transferId];
        }

        throw new RuntimeException('Invalid court transfer state for Scrutiny receipt: ' . self::statusLabel($status));
    }

    /**
     * Step 3 Hook: Called inside MovementService::dispatchByQrToken() when sending Scrutiny
     * dispatches an active transfer bundle to the destination court's Scrutiny section.
     *
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $item
     * @param array<string, mixed> $dest
     */
    public static function handleIntercourtDispatchInTx(
        PDO $pdo,
        array $actor,
        array $item,
        array $dest,
        int $movementId,
        string $transferReason,
        ?string $ip = null
    ): void {
        $caseId = (int) $item['case_id'];
        $bundleId = (int) $item['bundle_id'];

        $tr = self::getActiveTransferForBundle($pdo, $bundleId, true);
        if ($tr === null || (string) $tr['transfer_status'] !== 'READY_FOR_COURT_TRANSFER') {
            throw new RuntimeException('This bundle is not in Ready for Court Transfer state.');
        }
        if ((int) $tr['from_court_id'] !== (int) $actor['court_id']) {
            throw new RuntimeException('Access denied: only the sending court Scrutiny section can dispatch this transfer.');
        }
        $destCourtId = (int) $dest['destination_court_id'];
        if ($destCourtId === (int) $tr['from_court_id']) {
            throw new InvalidArgumentException('Destination court must be different from the current sending court.');
        }

        $reason = self::validateTransferReason($transferReason);
        $comp = self::assertCompleteBundleForCourtTransfer($pdo, $caseId, $bundleId, true);

        $pdo->prepare(
            "UPDATE court_transfers
             SET to_court_id = :dcid,
                 receiving_scrutiny_section_id = :dsid,
                 receiving_scrutiny_table_id = :dtid,
                 movement_id = :mid,
                 transfer_reason = :reason,
                 expected_index_version_id = :ivid,
                 expected_document_count = :dcnt,
                 transfer_status = 'IN_TRANSIT_TO_DESTINATION_COURT',
                 intercourt_dispatched_at = NOW(),
                 intercourt_dispatched_by_staff_id = :staff,
                 intercourt_dispatched_by_user_id = :uid
             WHERE transfer_id = :trid"
        )->execute([
            ':dcid'   => $destCourtId,
            ':dsid'   => (int) $dest['destination_section_id'],
            ':dtid'   => $dest['destination_table_id'],
            ':mid'    => $movementId,
            ':reason' => $reason,
            ':ivid'   => $comp['index_version_id'],
            ':dcnt'   => $comp['total_registered'],
            ':staff'  => (int) $actor['staff_id'],
            ':uid'    => (int) $actor['user_id'],
            ':trid'   => (int) $tr['transfer_id'],
        ]);

        AuditService::log(
            $pdo,
            (int) $actor['user_id'],
            'DISPATCH_RECEIPT',
            'INTERCOURT_BUNDLE_DISPATCHED',
            'court_transfers',
            (string) $tr['transfer_id'],
            ['transfer_status' => 'READY_FOR_COURT_TRANSFER'],
            [
                'scope'              => $actor['scope_label'],
                'transfer_reference' => $tr['transfer_reference'],
                'case_id'            => $caseId,
                'bundle_id'          => $bundleId,
                'from_court_id'      => (int) $tr['from_court_id'],
                'to_court_id'        => $destCourtId,
                'movement_id'        => $movementId,
                'document_count'     => $comp['total_registered'],
                'transfer_status'    => 'IN_TRANSIT_TO_DESTINATION_COURT',
                'result'             => 'SUCCESS',
            ],
            $ip
        );
    }

    /**
     * Step 6 Hook: Called inside MovementService::dispatchByQrToken() when receiving Scrutiny
     * dispatches a verified transfer bundle to a same-court Bench Clerk.
     *
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $item
     * @param array<string, mixed> $dest
     */
    public static function handleTransferBenchDispatchInTx(
        PDO $pdo,
        array $actor,
        array $item,
        array $dest,
        int $movementId,
        ?string $ip = null
    ): void {
        $caseId = (int) $item['case_id'];
        $bundleId = (int) $item['bundle_id'];

        $tr = self::getActiveTransferForBundle($pdo, $bundleId, true);
        if ($tr === null) {
            return;
        }
        if ((string) $tr['transfer_status'] !== 'TRANSFER_VERIFIED') {
            throw new RuntimeException('Cannot dispatch to Bench Clerk until receiving court document verification is completed.');
        }
        if ((int) ($tr['to_court_id'] ?? 0) !== (int) $actor['court_id']) {
            throw new RuntimeException('Access denied: only the receiving court Scrutiny section can forward this transferred bundle.');
        }

        $openDisc = (int) $pdo->query(
            "SELECT COUNT(*) FROM court_transfer_discrepancies WHERE transfer_id = " . (int) $tr['transfer_id'] . " AND resolution_status = 'OPEN'"
        )->fetchColumn();
        if ($openDisc > 0) {
            throw new RuntimeException('Cannot dispatch to Bench Clerk while open transfer discrepancies remain unresolved.');
        }

        self::assertCompleteBundleForCourtTransfer($pdo, $caseId, $bundleId, true);

        $pdo->prepare(
            "UPDATE court_transfers
             SET destination_bench_section_id = :bsid,
                 destination_bench_table_id = :btid,
                 bench_dispatch_movement_id = :mid,
                 transfer_status = 'IN_TRANSIT_TO_BENCH_CLERK',
                 bench_dispatched_at = NOW(),
                 bench_dispatched_by_staff_id = :staff
             WHERE transfer_id = :trid"
        )->execute([
            ':bsid'  => (int) $dest['destination_section_id'],
            ':btid'  => $dest['destination_table_id'],
            ':mid'   => $movementId,
            ':staff' => (int) $actor['staff_id'],
            ':trid'  => (int) $tr['transfer_id'],
        ]);

        AuditService::log(
            $pdo,
            (int) $actor['user_id'],
            'DISPATCH_RECEIPT',
            'TRANSFER_BENCH_DISPATCHED',
            'court_transfers',
            (string) $tr['transfer_id'],
            ['transfer_status' => 'TRANSFER_VERIFIED'],
            [
                'scope'              => $actor['scope_label'],
                'transfer_reference' => $tr['transfer_reference'],
                'case_id'            => $caseId,
                'bundle_id'          => $bundleId,
                'to_court_id'        => (int) $tr['to_court_id'],
                'dest_bench_id'      => (int) $dest['destination_section_id'],
                'movement_id'        => $movementId,
                'transfer_status'    => 'IN_TRANSIT_TO_BENCH_CLERK',
                'result'             => 'SUCCESS',
            ],
            $ip
        );
    }

    /**
     * Step 7 Hook: Called inside BenchClerkService::handleBenchClerkBundleReceiptInTx()
     * when the destination court Bench Clerk acknowledges receipt of a transferred bundle.
     *
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $bRow
     * @param array<string, mixed> $mvRow
     * @return array{completed: bool, transfer_id: ?int}
     */
    public static function completeOnBenchReceiptInTx(
        PDO $pdo,
        array $actor,
        array $bRow,
        array $mvRow,
        int $receiptId,
        int $newBenchAssignmentId,
        ?string $ip = null
    ): array {
        $bundleId = (int) $bRow['bundle_id'];
        $tr = self::getActiveTransferForBundle($pdo, $bundleId, true);
        if ($tr === null) {
            return ['completed' => false, 'transfer_id' => null];
        }
        if (
            (string) $tr['transfer_status'] !== 'IN_TRANSIT_TO_BENCH_CLERK'
            || (int) ($tr['bench_dispatch_movement_id'] ?? 0) !== (int) $mvRow['movement_id']
        ) {
            throw new RuntimeException('Bench Clerk receipt denied: bundle has an active court transfer not yet dispatched to this Bench Clerk.');
        }

        $pdo->prepare(
            "UPDATE court_transfers
             SET destination_bench_assignment_id = :baid,
                 bench_receipt_id = :rid,
                 transfer_status = 'COMPLETED',
                 completed_at = NOW(),
                 completed_by_staff_id = :staff
             WHERE transfer_id = :trid"
        )->execute([
            ':baid'  => $newBenchAssignmentId,
            ':rid'   => $receiptId,
            ':staff' => (int) $actor['staff_id'],
            ':trid'  => (int) $tr['transfer_id'],
        ]);

        AuditService::log(
            $pdo,
            (int) $actor['user_id'],
            'DISPATCH_RECEIPT',
            'COURT_TRANSFER_COMPLETED',
            'court_transfers',
            (string) $tr['transfer_id'],
            ['transfer_status' => 'IN_TRANSIT_TO_BENCH_CLERK'],
            [
                'scope'                 => $actor['scope_label'],
                'transfer_reference'    => $tr['transfer_reference'],
                'case_id'               => (int) $bRow['case_id'],
                'bundle_id'             => $bundleId,
                'from_court_id'         => (int) $tr['from_court_id'],
                'to_court_id'           => (int) $tr['to_court_id'],
                'bench_assignment_id'   => $newBenchAssignmentId,
                'bench_receipt_id'      => $receiptId,
                'transfer_status'       => 'COMPLETED',
                'result'                => 'SUCCESS',
            ],
            $ip
        );

        return ['completed' => true, 'transfer_id' => (int) $tr['transfer_id']];
    }

    /**
     * Step 5: Record physical document verification for a received court transfer bundle.
     * Supports recording discrepancies cleanly (blocks onward dispatch) OR completing full
     * verification (sets status TRANSFER_VERIFIED). Never modifies Phase 09 scrutiny_records.
     *
     * @param array<string, mixed> $authUser
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function recordTransferVerification(PDO $pdo, array $authUser, int $transferId, array $input, ?string $ip = null): array
    {
        $actor = ScrutinyService::assertScrutinyActor($pdo, $authUser, 'CASE_VERIFY_PERMANENT', $ip);
        $verifiedIdsRaw = $input['verified_document_ids'] ?? [];
        $verifiedIds = is_array($verifiedIdsRaw) ? array_values(array_unique(array_map('intval', $verifiedIdsRaw))) : [];
        $remarks = Validator::cleanString((string) ($input['verification_remarks'] ?? ''), 1000);
        $mode = strtoupper(Validator::cleanString((string) ($input['submit_mode'] ?? 'VERIFY'), 30));
        $discCategory = strtoupper(Validator::cleanString((string) ($input['discrepancy_category'] ?? ''), 40));
        $discDocId = Validator::validateOptionalPositiveInt($input['discrepancy_document_id'] ?? null, 'Discrepancy Document');
        $discRemarks = Validator::cleanString((string) ($input['discrepancy_remarks'] ?? ''), 1000);
        $submittedIndexVerId = Validator::validateOptionalPositiveInt($input['index_version_id'] ?? null, 'Document Index Version');

        $pdo->beginTransaction();
        try {
            $trStmt = $pdo->prepare(
                'SELECT * FROM court_transfers WHERE transfer_id = :id FOR UPDATE'
            );
            $trStmt->execute([':id' => $transferId]);
            $tr = $trStmt->fetch();
            if ($tr === false) {
                throw new RuntimeException('Court transfer record not found.');
            }
            if ((int) ($tr['to_court_id'] ?? 0) !== (int) $actor['court_id'] || (int) ($tr['receiving_scrutiny_section_id'] ?? 0) !== (int) $actor['section_id']) {
                AuditService::log(
                    $pdo,
                    (int) $actor['user_id'],
                    'DISPATCH_RECEIPT',
                    'UNAUTHORISED_COURT_TRANSFER_DENIED',
                    'court_transfers',
                    (string) $transferId,
                    null,
                    ['scope' => $actor['scope_label'], 'reason' => 'WRONG_RECEIVING_SCRUTINY', 'result' => 'DENIED'],
                    $ip
                );
                throw new RuntimeException('Access denied: only the receiving court Scrutiny section can verify this transfer.');
            }
            if (!in_array((string) $tr['transfer_status'], ['PENDING_TRANSFER_VERIFICATION', 'DISCREPANCY_RECORDED'], true)) {
                throw new RuntimeException('This transfer is not awaiting physical document verification.');
            }
            if (empty($tr['intercourt_receipt_id'])) {
                throw new RuntimeException('Physical receipt at destination Scrutiny must be confirmed before document verification.');
            }

            $caseId = (int) $tr['case_id'];
            $bundleId = (int) $tr['bundle_id'];

            $bStmt = $pdo->prepare('SELECT * FROM case_bundles WHERE bundle_id = :bid FOR UPDATE');
            $bStmt->execute([':bid' => $bundleId]);
            $bundle = $bStmt->fetch();
            if ($bundle === false || !CustodyService::isEntityWithinActorCustody(
                $actor,
                $bundle['current_section_id'] !== null ? (int) $bundle['current_section_id'] : null,
                $bundle['current_table_id'] !== null ? (int) $bundle['current_table_id'] : null
            )) {
                throw new RuntimeException('Bundle is not currently in your verified physical custody.');
            }

            $idxStmt = $pdo->prepare(
                'SELECT index_version_id FROM document_index_versions WHERE bundle_id = :bid AND is_current = TRUE LIMIT 1 FOR SHARE'
            );
            $idxStmt->execute([':bid' => $bundleId]);
            $curIdxVerId = (int) $idxStmt->fetchColumn();
            if ($curIdxVerId <= 0) {
                throw new RuntimeException('No active document index exists for this bundle.');
            }
            if ($submittedIndexVerId !== null && $submittedIndexVerId !== $curIdxVerId) {
                throw new RuntimeException('Document index version is stale. Please reload the page and re-verify every document.');
            }

            $docsStmt = $pdo->prepare(
                'SELECT d.document_id, e.index_entry_id
                 FROM documents d
                 JOIN document_index_entries e ON e.document_id = d.document_id AND e.index_version_id = :vid
                 WHERE d.bundle_id = :bid AND d.case_id = :cid
                 ORDER BY d.bundle_order_index ASC
                 FOR UPDATE OF d'
            );
            $docsStmt->execute([':vid' => $curIdxVerId, ':bid' => $bundleId, ':cid' => $caseId]);
            $expectedDocs = $docsStmt->fetchAll();
            $expectedMap = [];
            foreach ($expectedDocs as $ed) {
                $expectedMap[(int) $ed['document_id']] = (int) $ed['index_entry_id'];
            }
            if (count($expectedMap) === 0) {
                throw new RuntimeException('No indexed documents found for verification.');
            }

            // Reject forged / cross-case document IDs
            foreach ($verifiedIds as $vid) {
                if (!isset($expectedMap[$vid])) {
                    throw new InvalidArgumentException('Invalid or cross-case document ID supplied for verification.');
                }
            }

            $alreadyVerified = (int) $pdo->query(
                "SELECT COUNT(*) FROM court_transfer_verifications WHERE transfer_id = $transferId AND verification_result = 'VERIFIED'"
            )->fetchColumn();
            if ($alreadyVerified > 0) {
                throw new RuntimeException('Verification has already been completed for this court transfer.');
            }

            if ($mode === 'DISCREPANCY') {
                if (!isset(self::DISCREPANCY_CATEGORIES[$discCategory])) {
                    throw new InvalidArgumentException('Select a valid discrepancy category.');
                }
                if ($discRemarks === '') {
                    throw new InvalidArgumentException('Discrepancy remarks are required.');
                }
                if ($discDocId !== null && !isset($expectedMap[$discDocId])) {
                    throw new InvalidArgumentException('Selected discrepancy document does not belong to this transferred bundle.');
                }

                $insV = $pdo->prepare(
                    "INSERT INTO court_transfer_verifications (
                        transfer_id, case_id, bundle_id, receipt_id, index_version_id,
                        court_id, scrutiny_section_id, scrutiny_table_id,
                        verification_result, verified_by_staff_id, verified_by_user_id, verification_remarks
                     ) VALUES (
                        :trid, :cid, :bid, :rid, :ivid,
                        :courtid, :secid, :tblid,
                        'DISCREPANCY_RECORDED', :staff, :uid, :rem
                     ) RETURNING transfer_verification_id"
                );
                $insV->execute([
                    ':trid'    => $transferId,
                    ':cid'     => $caseId,
                    ':bid'     => $bundleId,
                    ':rid'     => (int) $tr['intercourt_receipt_id'],
                    ':ivid'    => $curIdxVerId,
                    ':courtid' => (int) $actor['court_id'],
                    ':secid'   => (int) $actor['section_id'],
                    ':tblid'   => $actor['table_id'],
                    ':staff'   => (int) $actor['staff_id'],
                    ':uid'     => (int) $actor['user_id'],
                    ':rem'     => $remarks === '' ? $discRemarks : $remarks,
                ]);
                $verId = (int) $insV->fetchColumn();

                $insCheck = $pdo->prepare(
                    'INSERT INTO court_transfer_document_checks (
                        transfer_verification_id, document_id, bundle_id, case_id,
                        index_entry_id, is_physically_verified, verification_status, remarks
                     ) VALUES (:vid, :did, :bid, :cid, :eid, :pv, :vs, :rem)'
                );
                foreach ($expectedMap as $docId => $entryId) {
                    $isChecked = in_array($docId, $verifiedIds, true);
                    $status = ($discDocId !== null && $docId === $discDocId)
                        ? $discCategory
                        : ($isChecked ? 'VERIFIED_PRESENT' : 'UNVERIFIED_DOCUMENT');
                    $insCheck->execute([
                        ':vid' => $verId,
                        ':did' => $docId,
                        ':bid' => $bundleId,
                        ':cid' => $caseId,
                        ':eid' => $entryId,
                        ':pv'  => $isChecked ? 'true' : 'false',
                        ':vs'  => $status,
                        ':rem' => ($discDocId !== null && $docId === $discDocId) ? $discRemarks : null,
                    ]);
                }

                $insDisc = $pdo->prepare(
                    "INSERT INTO court_transfer_discrepancies (
                        transfer_id, transfer_verification_id, case_id, bundle_id, document_id,
                        discrepancy_category, discrepancy_remarks, resolution_status,
                        recorded_by_staff_id, recorded_by_user_id
                     ) VALUES (:trid, :vid, :cid, :bid, :did, :cat, :rem, 'OPEN', :staff, :uid)
                     RETURNING transfer_discrepancy_id"
                );
                $insDisc->execute([
                    ':trid'  => $transferId,
                    ':vid'   => $verId,
                    ':cid'   => $caseId,
                    ':bid'   => $bundleId,
                    ':did'   => $discDocId,
                    ':cat'   => $discCategory,
                    ':rem'   => $discRemarks,
                    ':staff' => (int) $actor['staff_id'],
                    ':uid'   => (int) $actor['user_id'],
                ]);
                $discId = (int) $insDisc->fetchColumn();

                if ($discCategory === 'MISSING_DOCUMENT' && $discDocId !== null) {
                    $pdo->prepare(
                        "UPDATE documents SET physical_presence_status = 'MISSING_REPORTED', updated_by = :uby WHERE document_id = :did"
                    )->execute([':uby' => (int) $actor['user_id'], ':did' => $discDocId]);
                }

                $pdo->prepare(
                    "UPDATE court_transfers SET transfer_status = 'DISCREPANCY_RECORDED' WHERE transfer_id = :trid"
                )->execute([':trid' => $transferId]);

                AuditService::log(
                    $pdo,
                    (int) $actor['user_id'],
                    'DISPATCH_RECEIPT',
                    'TRANSFER_DISCREPANCY_RECORDED',
                    'court_transfer_discrepancies',
                    (string) $discId,
                    ['transfer_status' => $tr['transfer_status']],
                    [
                        'scope'              => $actor['scope_label'],
                        'transfer_reference' => $tr['transfer_reference'],
                        'category'           => $discCategory,
                        'document_id'        => $discDocId,
                        'transfer_status'    => 'DISCREPANCY_RECORDED',
                        'result'             => 'SUCCESS',
                    ],
                    $ip
                );

                $pdo->commit();
                return ['result' => 'DISCREPANCY_RECORDED', 'transfer_id' => $transferId, 'discrepancy_id' => $discId];
            }

            // Full verification mode
            $openDisc = (int) $pdo->query(
                "SELECT COUNT(*) FROM court_transfer_discrepancies WHERE transfer_id = $transferId AND resolution_status = 'OPEN'"
            )->fetchColumn();
            if ($openDisc > 0) {
                throw new RuntimeException('Resolve all open transfer discrepancies before completing document verification.');
            }

            self::assertCompleteBundleForCourtTransfer($pdo, $caseId, $bundleId, true);

            if (count($verifiedIds) !== count($expectedMap)) {
                throw new RuntimeException('Every registered document must be physically checked before confirming verification.');
            }

            $insV = $pdo->prepare(
                "INSERT INTO court_transfer_verifications (
                    transfer_id, case_id, bundle_id, receipt_id, index_version_id,
                    court_id, scrutiny_section_id, scrutiny_table_id,
                    verification_result, verified_by_staff_id, verified_by_user_id, verification_remarks
                 ) VALUES (
                    :trid, :cid, :bid, :rid, :ivid,
                    :courtid, :secid, :tblid,
                    'VERIFIED', :staff, :uid, :rem
                 ) RETURNING transfer_verification_id"
            );
            $insV->execute([
                ':trid'    => $transferId,
                ':cid'     => $caseId,
                ':bid'     => $bundleId,
                ':rid'     => (int) $tr['intercourt_receipt_id'],
                ':ivid'    => $curIdxVerId,
                ':courtid' => (int) $actor['court_id'],
                ':secid'   => (int) $actor['section_id'],
                ':tblid'   => $actor['table_id'],
                ':staff'   => (int) $actor['staff_id'],
                ':uid'     => (int) $actor['user_id'],
                ':rem'     => $remarks === '' ? null : $remarks,
            ]);
            $verId = (int) $insV->fetchColumn();

            $insCheck = $pdo->prepare(
                "INSERT INTO court_transfer_document_checks (
                    transfer_verification_id, document_id, bundle_id, case_id,
                    index_entry_id, is_physically_verified, verification_status, remarks
                 ) VALUES (:vid, :did, :bid, :cid, :eid, TRUE, 'VERIFIED_PRESENT', NULL)"
            );
            foreach ($expectedMap as $docId => $entryId) {
                $insCheck->execute([
                    ':vid' => $verId,
                    ':did' => $docId,
                    ':bid' => $bundleId,
                    ':cid' => $caseId,
                    ':eid' => $entryId,
                ]);
                AuditService::log(
                    $pdo,
                    (int) $actor['user_id'],
                    'DISPATCH_RECEIPT',
                    'TRANSFER_DOCUMENT_VERIFIED',
                    'documents',
                    (string) $docId,
                    null,
                    [
                        'scope'              => $actor['scope_label'],
                        'transfer_reference' => $tr['transfer_reference'],
                        'verification_id'    => $verId,
                        'result'             => 'VERIFIED_PRESENT',
                    ],
                    $ip
                );
            }

            $pdo->prepare(
                "UPDATE court_transfers
                 SET transfer_status = 'TRANSFER_VERIFIED',
                     verified_at = NOW(),
                     verified_by_staff_id = :staff,
                     verified_by_user_id = :uid
                 WHERE transfer_id = :trid"
            )->execute([
                ':staff' => (int) $actor['staff_id'],
                ':uid'   => (int) $actor['user_id'],
                ':trid'  => $transferId,
            ]);

            AuditService::log(
                $pdo,
                (int) $actor['user_id'],
                'DISPATCH_RECEIPT',
                'TRANSFER_VERIFICATION_COMPLETED',
                'court_transfers',
                (string) $transferId,
                ['transfer_status' => $tr['transfer_status']],
                [
                    'scope'              => $actor['scope_label'],
                    'transfer_reference' => $tr['transfer_reference'],
                    'verification_id'    => $verId,
                    'verified_doc_count' => count($expectedMap),
                    'transfer_status'    => 'TRANSFER_VERIFIED',
                    'result'             => 'SUCCESS',
                ],
                $ip
            );

            $pdo->commit();
            return ['result' => 'TRANSFER_VERIFIED', 'transfer_id' => $transferId, 'verification_id' => $verId];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Resolve an open transfer discrepancy while preserving complete history.
     *
     * @param array<string, mixed> $authUser
     */
    public static function resolveDiscrepancy(PDO $pdo, array $authUser, int $discrepancyId, string $resolutionNotes, ?string $ip = null): void
    {
        $actor = ScrutinyService::assertScrutinyActor($pdo, $authUser, 'CASE_VERIFY_PERMANENT', $ip);
        $notes = trim($resolutionNotes);
        if ($notes === '') {
            throw new InvalidArgumentException('Resolution remarks are required.');
        }

        $pdo->beginTransaction();
        try {
            $dStmt = $pdo->prepare(
                'SELECT d.*, t.to_court_id, t.receiving_scrutiny_section_id, t.transfer_reference
                 FROM court_transfer_discrepancies d
                 JOIN court_transfers t ON t.transfer_id = d.transfer_id
                 WHERE d.transfer_discrepancy_id = :id
                 FOR UPDATE OF d, t'
            );
            $dStmt->execute([':id' => $discrepancyId]);
            $disc = $dStmt->fetch();
            if ($disc === false) {
                throw new RuntimeException('Discrepancy record not found.');
            }
            if ((int) ($disc['to_court_id'] ?? 0) !== (int) $actor['court_id'] || (int) ($disc['receiving_scrutiny_section_id'] ?? 0) !== (int) $actor['section_id']) {
                throw new RuntimeException('Access denied: only the receiving court Scrutiny section can resolve this discrepancy.');
            }
            if ((string) $disc['resolution_status'] !== 'OPEN') {
                throw new RuntimeException('This discrepancy has already been resolved.');
            }

            $pdo->prepare(
                "UPDATE court_transfer_discrepancies
                 SET resolution_status = 'RESOLVED',
                     resolved_by_staff_id = :staff,
                     resolved_by_user_id = :uid,
                     resolved_at = NOW(),
                     resolution_notes = :notes
                 WHERE transfer_discrepancy_id = :id"
            )->execute([
                ':staff' => (int) $actor['staff_id'],
                ':uid'   => (int) $actor['user_id'],
                ':notes' => $notes,
                ':id'    => $discrepancyId,
            ]);

            if ((string) $disc['discrepancy_category'] === 'MISSING_DOCUMENT' && !empty($disc['document_id'])) {
                $pdo->prepare(
                    "UPDATE documents
                     SET physical_presence_status = 'IN_BUNDLE', updated_by = :uby
                     WHERE document_id = :did AND physical_presence_status = 'MISSING_REPORTED'"
                )->execute([
                    ':uby' => (int) $actor['user_id'],
                    ':did' => (int) $disc['document_id'],
                ]);
            }

            $openLeft = (int) $pdo->query(
                "SELECT COUNT(*) FROM court_transfer_discrepancies WHERE transfer_id = " . (int) $disc['transfer_id'] . " AND resolution_status = 'OPEN'"
            )->fetchColumn();
            if ($openLeft === 0) {
                $pdo->prepare(
                    "UPDATE court_transfers SET transfer_status = 'PENDING_TRANSFER_VERIFICATION' WHERE transfer_id = :trid AND transfer_status = 'DISCREPANCY_RECORDED'"
                )->execute([':trid' => (int) $disc['transfer_id']]);
            }

            AuditService::log(
                $pdo,
                (int) $actor['user_id'],
                'DISPATCH_RECEIPT',
                'TRANSFER_DISCREPANCY_RESOLVED',
                'court_transfer_discrepancies',
                (string) $discrepancyId,
                ['resolution_status' => 'OPEN'],
                [
                    'scope'              => $actor['scope_label'],
                    'transfer_reference' => $disc['transfer_reference'],
                    'resolution_status'  => 'RESOLVED',
                    'open_remaining'     => $openLeft,
                    'result'             => 'SUCCESS',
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
     * Scoped Scrutiny dashboard counts for Court Transfers.
     *
     * @param array<string, mixed> $authUser
     * @return array{ready_for_transfer: int, incoming_transfers: int, pending_verification: int, verified_ready: int}
     */
    public static function getScrutinyTransferStats(PDO $pdo, array $authUser): array
    {
        $active = $authUser['active_assignment'] ?? null;
        if (!is_array($active)) {
            return ['ready_for_transfer' => 0, 'incoming_transfers' => 0, 'pending_verification' => 0, 'verified_ready' => 0];
        }
        $sid = (int) ($active['section_id'] ?? 0);
        $tid = (($active['role_code'] ?? '') === 'TABLE_STAFF' && !empty($active['table_id'])) ? (int) $active['table_id'] : null;

        $tblSend = $tid !== null ? ' AND sending_scrutiny_table_id = :t1' : '';
        $tblRecvIn = $tid !== null ? ' AND receiving_scrutiny_table_id = :t2' : '';
        $tblRecvP = $tid !== null ? ' AND receiving_scrutiny_table_id = :t3' : '';
        $tblRecvV = $tid !== null ? ' AND receiving_scrutiny_table_id = :t4' : '';

        $stmt = $pdo->prepare(
            "SELECT
                (SELECT COUNT(*) FROM court_transfers
                 WHERE sending_scrutiny_section_id = :s1 $tblSend
                   AND transfer_status = 'READY_FOR_COURT_TRANSFER') AS ready_cnt,
                (SELECT COUNT(*) FROM court_transfers
                 WHERE receiving_scrutiny_section_id = :s2 $tblRecvIn
                   AND transfer_status = 'IN_TRANSIT_TO_DESTINATION_COURT') AS incoming_cnt,
                (SELECT COUNT(*) FROM court_transfers
                 WHERE receiving_scrutiny_section_id = :s3 $tblRecvP
                   AND transfer_status IN ('PENDING_TRANSFER_VERIFICATION', 'DISCREPANCY_RECORDED')) AS pending_ver_cnt,
                (SELECT COUNT(*) FROM court_transfers
                 WHERE receiving_scrutiny_section_id = :s4 $tblRecvV
                   AND transfer_status = 'TRANSFER_VERIFIED') AS verified_cnt"
        );
        $params = [':s1' => $sid, ':s2' => $sid, ':s3' => $sid, ':s4' => $sid];
        if ($tid !== null) {
            $params[':t1'] = $tid;
            $params[':t2'] = $tid;
            $params[':t3'] = $tid;
            $params[':t4'] = $tid;
        }
        $stmt->execute($params);
        $row = $stmt->fetch() ?: [];

        return [
            'ready_for_transfer'   => (int) ($row['ready_cnt'] ?? 0),
            'incoming_transfers'   => (int) ($row['incoming_cnt'] ?? 0),
            'pending_verification' => (int) ($row['pending_ver_cnt'] ?? 0),
            'verified_ready'       => (int) ($row['verified_cnt'] ?? 0),
        ];
    }

    /**
     * Scoped paginated listing of court transfers for Scrutiny queues, History, Court Admin, and Super Admin.
     *
     * @param array<string, mixed> $authUser
     * @param array<string, mixed> $filters
     * @return array{rows: array<int, array<string, mixed>>, total: int, page: int, per_page: int, total_pages: int}
     */
    public static function listTransfersPaginated(PDO $pdo, array $authUser, array $filters = [], int $page = 1, int $perPage = 15): array
    {
        $where = ['t.bundle_id IS NOT NULL'];
        $params = [];

        $isSuperAdmin = !empty($authUser['is_super_admin']);
        $active = $authUser['active_assignment'] ?? null;
        $role = is_array($active) ? (string) ($active['role_code'] ?? '') : '';
        $cid = is_array($active) && !empty($active['court_id']) ? (int) $active['court_id'] : 0;
        $sid = is_array($active) && !empty($active['section_id']) ? (int) $active['section_id'] : 0;
        $tid = (is_array($active) && $role === 'TABLE_STAFF' && !empty($active['table_id'])) ? (int) $active['table_id'] : null;

        if (!$isSuperAdmin) {
            if ($role === 'COURT_ADMIN') {
                $where[] = '(t.from_court_id = :acid OR t.to_court_id = :acid2)';
                $params[':acid'] = $cid;
                $params[':acid2'] = $cid;
            } elseif ($sid > 0) {
                if ($tid !== null) {
                    $where[] = '(t.source_bench_section_id = :as1 OR t.sending_scrutiny_section_id = :as2 OR t.receiving_scrutiny_section_id = :as3 OR t.destination_bench_section_id = :as4)';
                    $params[':as1'] = $sid;
                    $params[':as2'] = $sid;
                    $params[':as3'] = $sid;
                    $params[':as4'] = $sid;
                } else {
                    $where[] = '(t.source_bench_section_id = :as1 OR t.sending_scrutiny_section_id = :as2 OR t.receiving_scrutiny_section_id = :as3 OR t.destination_bench_section_id = :as4)';
                    $params[':as1'] = $sid;
                    $params[':as2'] = $sid;
                    $params[':as3'] = $sid;
                    $params[':as4'] = $sid;
                }
            } else {
                $where[] = '1 = 0';
            }
        }

        $queue = strtoupper(Validator::cleanString((string) ($filters['queue'] ?? ''), 40));
        if ($queue === 'READY') {
            $where[] = "t.transfer_status = 'READY_FOR_COURT_TRANSFER'";
            if (!$isSuperAdmin && $sid > 0) {
                $where[] = 't.sending_scrutiny_section_id = :qsid';
                $params[':qsid'] = $sid;
                if ($tid !== null) {
                    $where[] = 't.sending_scrutiny_table_id = :qtid';
                    $params[':qtid'] = $tid;
                }
            }
        } elseif ($queue === 'PENDING_VERIFICATION') {
            $where[] = "t.transfer_status IN ('PENDING_TRANSFER_VERIFICATION', 'DISCREPANCY_RECORDED')";
            if (!$isSuperAdmin && $sid > 0) {
                $where[] = 't.receiving_scrutiny_section_id = :qsid';
                $params[':qsid'] = $sid;
                if ($tid !== null) {
                    $where[] = 't.receiving_scrutiny_table_id = :qtid';
                    $params[':qtid'] = $tid;
                }
            }
        } elseif ($queue === 'VERIFIED') {
            $where[] = "t.transfer_status = 'TRANSFER_VERIFIED'";
            if (!$isSuperAdmin && $sid > 0) {
                $where[] = 't.receiving_scrutiny_section_id = :qsid';
                $params[':qsid'] = $sid;
                if ($tid !== null) {
                    $where[] = 't.receiving_scrutiny_table_id = :qtid';
                    $params[':qtid'] = $tid;
                }
            }
        }

        $search = Validator::cleanString((string) ($filters['q'] ?? ''), 120);
        if ($search !== '') {
            $where[] = "(COALESCE(t.transfer_reference, '') ILIKE :q OR COALESCE(c.permanent_case_number, '') ILIKE :q OR c.temporary_case_number ILIKE :q OR COALESCE(cb.bundle_reference_number, '') ILIKE :q OR COALESCE(t.transfer_reason, '') ILIKE :q)";
            $params[':q'] = '%' . $search . '%';
        }

        $fromSql = "FROM court_transfers t
                    JOIN cases c ON c.case_id = t.case_id
                    LEFT JOIN case_bundles cb ON cb.bundle_id = t.bundle_id
                    JOIN courts oc ON oc.court_id = c.original_court_id
                    JOIN courts fc ON fc.court_id = t.from_court_id
                    LEFT JOIN courts tc ON tc.court_id = t.to_court_id
                    LEFT JOIN sections ssec ON ssec.section_id = t.sending_scrutiny_section_id
                    LEFT JOIN sections rsec ON rsec.section_id = t.receiving_scrutiny_section_id
                    WHERE " . implode(' AND ', $where);

        $cntStmt = $pdo->prepare('SELECT COUNT(*) ' . $fromSql);
        $cntStmt->execute($params);
        $total = (int) $cntStmt->fetchColumn();

        $perPage = max(5, min(100, $perPage));
        $totalPages = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($totalPages, $page));
        $offset = ($page - 1) * $perPage;

        $dataSql = "SELECT t.*, c.permanent_case_number, c.temporary_case_number, c.original_court_id,
                           cb.bundle_reference_number,
                           oc.court_name AS original_court_name,
                           fc.court_name AS from_court_name,
                           tc.court_name AS to_court_name,
                           ssec.section_name AS sending_scrutiny_name,
                           rsec.section_name AS receiving_scrutiny_name,
                           (SELECT COUNT(*) FROM court_transfer_discrepancies d WHERE d.transfer_id = t.transfer_id AND d.resolution_status = 'OPEN') AS open_discrepancy_count
                    $fromSql
                    ORDER BY t.initiated_at DESC, t.transfer_id DESC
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
            $r['transfer_status_label'] = self::statusLabel((string) $r['transfer_status']);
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
     * Load complete transfer details including document snapshot, verifications, and discrepancies.
     *
     * @return array<string, mixed>|null
     */
    public static function getTransferDetails(PDO $pdo, array $authUser, int $transferId): ?array
    {
        $stmt = $pdo->prepare(
            "SELECT t.*, c.permanent_case_number, c.temporary_case_number, c.case_type, c.case_title, c.original_court_id, c.current_court_id,
                    cb.bundle_reference_number, cb.current_section_id, cb.current_table_id, cb.current_movement_status,
                    oc.court_name AS original_court_name,
                    cc.court_name AS current_court_name,
                    fc.court_name AS from_court_name,
                    tc.court_name AS to_court_name,
                    sbs.section_name AS source_bench_name,
                    sss.section_name AS sending_scrutiny_name,
                    rss.section_name AS receiving_scrutiny_name,
                    dbs.section_name AS dest_bench_name,
                    ist.full_name AS initiated_by_name,
                    srst.full_name AS source_received_by_name,
                    idst.full_name AS intercourt_dispatched_by_name,
                    drst.full_name AS dest_received_by_name,
                    vst.full_name AS verified_by_name,
                    bdst.full_name AS bench_dispatched_by_name,
                    cst.full_name AS completed_by_name
             FROM court_transfers t
             JOIN cases c ON c.case_id = t.case_id
             LEFT JOIN case_bundles cb ON cb.bundle_id = t.bundle_id
             JOIN courts oc ON oc.court_id = c.original_court_id
             JOIN courts cc ON cc.court_id = c.current_court_id
             JOIN courts fc ON fc.court_id = t.from_court_id
             LEFT JOIN courts tc ON tc.court_id = t.to_court_id
             LEFT JOIN sections sbs ON sbs.section_id = t.source_bench_section_id
             LEFT JOIN sections sss ON sss.section_id = t.sending_scrutiny_section_id
             LEFT JOIN sections rss ON rss.section_id = t.receiving_scrutiny_section_id
             LEFT JOIN sections dbs ON dbs.section_id = t.destination_bench_section_id
             LEFT JOIN staff ist ON ist.staff_id = t.initiated_by_staff_id
             LEFT JOIN staff srst ON srst.staff_id = t.source_received_by_staff_id
             LEFT JOIN staff idst ON idst.staff_id = t.intercourt_dispatched_by_staff_id
             LEFT JOIN staff drst ON drst.staff_id = t.destination_received_by_staff_id
             LEFT JOIN staff vst ON vst.staff_id = t.verified_by_staff_id
             LEFT JOIN staff bdst ON bdst.staff_id = t.bench_dispatched_by_staff_id
             LEFT JOIN staff cst ON cst.staff_id = t.completed_by_staff_id
             WHERE t.transfer_id = :id
             LIMIT 1"
        );
        $stmt->execute([':id' => $transferId]);
        $tr = $stmt->fetch();
        if ($tr === false || !self::isTransferVisibleToUser($authUser, $tr)) {
            return null;
        }
        $tr['transfer_status_label'] = self::statusLabel((string) $tr['transfer_status']);

        $bundleId = (int) ($tr['bundle_id'] ?? 0);
        $caseId = (int) $tr['case_id'];
        $docs = [];
        $activeIdxVerId = null;
        if ($bundleId > 0) {
            $idxStmt = $pdo->prepare('SELECT index_version_id, version_number FROM document_index_versions WHERE bundle_id = :bid AND is_current = TRUE LIMIT 1');
            $idxStmt->execute([':bid' => $bundleId]);
            $idxRow = $idxStmt->fetch();
            $activeIdxVerId = $idxRow ? (int) $idxRow['index_version_id'] : null;

            $dStmt = $pdo->prepare(
                'SELECT d.document_id, d.document_title, d.page_count, d.bundle_order_index,
                        d.physical_presence_status, d.current_movement_status,
                        dt.type_name AS document_type_name
                 FROM documents d
                 JOIN document_types dt ON dt.document_type_id = d.document_type_id
                 WHERE d.bundle_id = :bid AND d.case_id = :cid
                 ORDER BY d.bundle_order_index ASC'
            );
            $dStmt->execute([':bid' => $bundleId, ':cid' => $caseId]);
            $docs = $dStmt->fetchAll();
            foreach ($docs as &$d) {
                $d['document_reference'] = QrCodeService::documentReferenceForId((int) $d['document_id']);
            }
            unset($d);
        }

        $discStmt = $pdo->prepare(
            'SELECT d.*, st.full_name AS recorded_by_name, rst.full_name AS resolved_by_name, doc.document_title
             FROM court_transfer_discrepancies d
             JOIN staff st ON st.staff_id = d.recorded_by_staff_id
             LEFT JOIN staff rst ON rst.staff_id = d.resolved_by_staff_id
             LEFT JOIN documents doc ON doc.document_id = d.document_id
             WHERE d.transfer_id = :trid
             ORDER BY d.recorded_at DESC'
        );
        $discStmt->execute([':trid' => $transferId]);
        $discrepancies = $discStmt->fetchAll();

        $verStmt = $pdo->prepare(
            'SELECT v.*, st.full_name AS verified_by_name
             FROM court_transfer_verifications v
             JOIN staff st ON st.staff_id = v.verified_by_staff_id
             WHERE v.transfer_id = :trid
             ORDER BY v.verified_at DESC'
        );
        $verStmt->execute([':trid' => $transferId]);
        $verifications = $verStmt->fetchAll();

        return [
            'transfer'              => $tr,
            'documents'             => $docs,
            'active_index_version'  => $activeIdxVerId,
            'discrepancies'         => $discrepancies,
            'verifications'         => $verifications,
        ];
    }
}

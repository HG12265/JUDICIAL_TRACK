<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Phase 16: Record Section & Store Room Physical Bundle Storage Service
 * Manages storage dispatch validation, QR receipt integration, shelf placement, internal
 * relocation, physical retrieval (pending dispatch or immediate dispatch), return, and search.
 * Keeps physical storage status completely separate from judicial case disposal status.
 */

if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(403);
    exit('Access denied.');
}

require_once __DIR__ . '/StorageLocationService.php';
require_once __DIR__ . '/CourtTransferService.php';

final class StorageService
{
    public const STATUS_LABELS = [
        'NOT_STORED'                 => 'Not Stored',
        'PENDING_STORAGE_LOCATION'   => 'Received — Pending Storage Location',
        'STORED'                     => 'Stored',
        'RETRIEVED_PENDING_DISPATCH' => 'Retrieved — Awaiting Dispatch',
        'RETRIEVAL_IN_TRANSIT'       => 'Retrieval In Transit',
        'RETURN_IN_TRANSIT'          => 'Return In Transit to Storage',
        'RETURNED_PENDING_STORAGE'   => 'Returned — Pending Storage Location',
    ];

    public static function statusLabel(string $status): string
    {
        return self::STATUS_LABELS[$status] ?? ucwords(strtolower(str_replace('_', ' ', $status)));
    }

    /**
     * Assert that $authUser is an active RECORD_SECTION or STORE_ROOM operational actor.
     *
     * @return array<string, mixed>
     */
    public static function assertStorageActor(PDO $pdo, array $authUser, ?string $requiredPermission = null, ?string $ip = null): array
    {
        $actor = CustodyService::assertOperationalActor($pdo, $authUser, $requiredPermission);
        if (!StorageLocationService::isStorageSectionType((string) ($actor['section_type_code'] ?? ''))) {
            AuditService::log($pdo, (int) $actor['user_id'], 'DISPATCH_RECEIPT', 'UNAUTHORISED_STORAGE_ACCESS_DENIED', 'storage_assignments', 'ACCESS', null, [
                'scope' => $actor['scope_label'], 'reason' => 'NON_STORAGE_SECTION', 'result' => 'DENIED',
            ], $ip);
            throw new RuntimeException('Access denied: storage operations are restricted to assigned Record Section or Store Room staff.');
        }
        return $actor;
    }

    /**
     * Strictly validate that a bundle is eligible for initial archival storage dispatch from Bench Clerk.
     * Reuses Phase 14 complete bundle validation.
     *
     * @return array{eligible: bool, reason: string, completeness: array<string, mixed>}
     */
    public static function checkBundleEligibleForStorageDispatch(PDO $pdo, int $caseId, int $bundleId, bool $lockRows = false): array
    {
        $stmt = $pdo->prepare(
            "SELECT c.permanent_case_number, cb.scrutiny_status, cb.current_movement_status, cb.storage_status
             FROM cases c JOIN case_bundles cb ON cb.case_id = c.case_id
             WHERE c.case_id = :cid AND cb.bundle_id = :bid LIMIT 1"
        );
        $stmt->execute([':cid' => $caseId, ':bid' => $bundleId]);
        $row = $stmt->fetch();
        if ($row === false) {
            return ['eligible' => false, 'reason' => 'Case bundle not found.', 'completeness' => []];
        }
        if (empty($row['permanent_case_number']) || (string) $row['scrutiny_status'] !== 'VERIFIED') {
            return ['eligible' => false, 'reason' => 'Storage Dispatch Cannot Be Completed: Permanent case number and completed initial Scrutiny are required.', 'completeness' => []];
        }
        if (CourtTransferService::getActiveTransferForBundle($pdo, $bundleId) !== null) {
            return ['eligible' => false, 'reason' => 'Storage Dispatch Cannot Be Completed: An active court transfer exists for this bundle.', 'completeness' => []];
        }
        if (CourtTransferService::hasOpenTemporaryIssue($pdo, $bundleId)) {
            return ['eligible' => false, 'reason' => 'Storage Dispatch Cannot Be Completed: An open Court Hall or Steno temporary issue exists for this bundle.', 'completeness' => []];
        }
        $comp = CourtTransferService::checkCompleteBundleForCourtTransfer($pdo, $caseId, $bundleId, $lockRows);
        if (!$comp['complete']) {
            $reason = str_replace(
                'Transfer Cannot Be Completed:',
                'Storage Dispatch Cannot Be Completed:',
                $comp['reason']
            );
            $reason = str_replace('before initiating a court-to-court transfer.', 'before archival storage.', $reason);
            return ['eligible' => false, 'reason' => $reason, 'completeness' => $comp];
        }
        return ['eligible' => true, 'reason' => '', 'completeness' => $comp];
    }

    /**
     * Scoped 4-card dashboard statistics for Record Section / Store Room.
     *
     * @return array{incoming_count: int, pending_storage_count: int, stored_bundles_count: int, dispatched_in_transit: int}
     */
    public static function getStorageDashboardStats(PDO $pdo, array $authUser): array
    {
        $mvStats = CustodyService::getDashboardMovementStats($pdo, $authUser);
        $active = $authUser['active_assignment'];
        $sid = (int) $active['section_id'];
        $tid = (($active['role_code'] ?? '') === 'TABLE_STAFF' && !empty($active['table_id'])) ? (int) $active['table_id'] : null;

        $tblFilter = $tid !== null ? ' AND cb.current_table_id = :tid' : '';
        $st = $pdo->prepare(
            "SELECT
                COUNT(*) FILTER (WHERE cb.storage_status IN ('PENDING_STORAGE_LOCATION','RETURNED_PENDING_STORAGE') AND cb.current_movement_status NOT IN ('IN_TRANSIT','DISPATCHED_EXTERNAL')) AS pending_cnt,
                COUNT(*) FILTER (WHERE cb.storage_status = 'STORED' AND cb.current_movement_status NOT IN ('IN_TRANSIT','DISPATCHED_EXTERNAL')) AS stored_cnt
             FROM case_bundles cb
             WHERE cb.current_section_id = :sid$tblFilter"
        );
        $params = [':sid' => $sid];
        if ($tid !== null) {
            $params[':tid'] = $tid;
        }
        $st->execute($params);
        $row = $st->fetch() ?: [];

        return [
            'incoming_count'        => $mvStats['incoming_count'],
            'pending_storage_count' => (int) ($row['pending_cnt'] ?? 0),
            'stored_bundles_count'  => (int) ($row['stored_cnt'] ?? 0),
            'dispatched_in_transit' => $mvStats['dispatched_in_transit'],
        ];
    }

    /**
     * Hook called inside MovementService::acknowledgeReceiptByQrToken() when storage staff receives a bundle.
     * Sets PENDING_STORAGE_LOCATION (or RETURNED_PENDING_STORAGE if previously stored).
     *
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $bRow
     */
    public static function handleStorageReceiptInTx(PDO $pdo, array $actor, array $bRow, int $movementId, int $receiptId, ?string $ip = null): void
    {
        $bundleId = (int) $bRow['bundle_id'];
        $prevStatus = (string) ($bRow['storage_status'] ?? 'NOT_STORED');
        $isReturn = in_array($prevStatus, ['RETURN_IN_TRANSIT', 'RETRIEVAL_IN_TRANSIT'], true);
        $newStatus = $isReturn ? 'RETURNED_PENDING_STORAGE' : 'PENDING_STORAGE_LOCATION';

        $pdo->prepare('UPDATE case_bundles SET storage_status = :st WHERE bundle_id = :bid')
            ->execute([':st' => $newStatus, ':bid' => $bundleId]);

        AuditService::log($pdo, (int) $actor['user_id'], 'DISPATCH_RECEIPT', $isReturn ? 'STORED_BUNDLE_RETURN_RECEIVED' : 'STORAGE_BUNDLE_RECEIVED', 'case_bundles', (string) $bundleId, ['storage_status' => $prevStatus], [
            'scope' => $actor['scope_label'], 'case_id' => (int) $bRow['case_id'], 'movement_id' => $movementId, 'receipt_id' => $receiptId, 'storage_status' => $newStatus, 'result' => 'SUCCESS',
        ], $ip);
    }

    /**
     * Hook called inside MovementService::dispatchByQrToken() when storage staff dispatches a bundle to Bench Clerk.
     * Closes active STORED / RETRIEVED_PENDING_DISPATCH placement as RETRIEVED and preserves history.
     *
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $item
     */
    public static function handleStorageRetrievalDispatchInTx(PDO $pdo, array $actor, array $item, int $movementId, ?string $ip = null): void
    {
        $bundleId = (int) $item['bundle_id'];
        $prevStatus = (string) ($item['storage_status'] ?? 'NOT_STORED');

        $sa = $pdo->prepare(
            "SELECT * FROM storage_assignments WHERE bundle_id = :bid AND assignment_status IN ('STORED', 'RETRIEVED_PENDING_DISPATCH') LIMIT 1 FOR UPDATE"
        );
        $sa->execute([':bid' => $bundleId]);
        $saRow = $sa->fetch();
        if ($saRow !== false) {
            $pdo->prepare(
                "UPDATE storage_assignments
                 SET assignment_status = 'RETRIEVED',
                     movement_id = :mid,
                     retrieved_by_staff_id = :staff,
                     retrieved_by_user_id = :uid,
                     retrieved_at = COALESCE(retrieved_at, NOW())
                 WHERE storage_assignment_id = :said"
            )->execute([
                ':mid'   => $movementId,
                ':staff' => (int) $actor['staff_id'],
                ':uid'   => (int) $actor['user_id'],
                ':said'  => (int) $saRow['storage_assignment_id'],
            ]);
        }

        $pdo->prepare("UPDATE case_bundles SET storage_status = 'RETRIEVAL_IN_TRANSIT' WHERE bundle_id = :bid")
            ->execute([':bid' => $bundleId]);

        AuditService::log($pdo, (int) $actor['user_id'], 'DISPATCH_RECEIPT', 'RETRIEVED_BUNDLE_DISPATCHED', 'case_bundles', (string) $bundleId, ['storage_status' => $prevStatus], [
            'scope' => $actor['scope_label'], 'case_id' => (int) $item['case_id'], 'movement_id' => $movementId, 'storage_status' => 'RETRIEVAL_IN_TRANSIT', 'result' => 'SUCCESS',
        ], $ip);
    }

    /**
     * Hook called inside MovementService::dispatchByQrToken() when Bench Clerk dispatches a bundle to storage.
     *
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $item
     */
    public static function handleBenchStorageDispatchInTx(PDO $pdo, array $actor, array $item, int $movementId, ?string $ip = null): void
    {
        $bundleId = (int) $item['bundle_id'];
        $caseId = (int) $item['case_id'];
        $elig = self::checkBundleEligibleForStorageDispatch($pdo, $caseId, $bundleId, true);
        if (!$elig['eligible']) {
            AuditService::log($pdo, (int) $actor['user_id'], 'DISPATCH_RECEIPT', 'INCOMPLETE_STORAGE_DISPATCH_REJECTED', 'case_bundles', (string) $bundleId, null, [
                'scope' => $actor['scope_label'], 'case_id' => $caseId, 'reason' => $elig['reason'], 'result' => 'DENIED',
            ], $ip);
            throw new RuntimeException($elig['reason']);
        }
        $prevStatus = (string) ($item['storage_status'] ?? 'NOT_STORED');
        $newStatus = $prevStatus === 'RETRIEVAL_IN_TRANSIT' || !empty($item['latest_storage_assignment_id']) ? 'RETURN_IN_TRANSIT' : 'NOT_STORED';
        if ($newStatus === 'RETURN_IN_TRANSIT') {
            $pdo->prepare("UPDATE case_bundles SET storage_status = 'RETURN_IN_TRANSIT' WHERE bundle_id = :bid")
                ->execute([':bid' => $bundleId]);
        }

        AuditService::log($pdo, (int) $actor['user_id'], 'DISPATCH_RECEIPT', 'BUNDLE_DISPATCHED_TO_STORAGE', 'case_bundles', (string) $bundleId, ['storage_status' => $prevStatus], [
            'scope' => $actor['scope_label'], 'case_id' => $caseId, 'movement_id' => $movementId, 'storage_status' => $newStatus, 'result' => 'SUCCESS',
        ], $ip);
    }

    /**
     * Assign physical storage location (Room -> Rack -> Shelf -> optional Position) for a received bundle.
     * Supports both initial storage and post-return restoration.
     *
     * @param array<string, mixed> $authUser
     * @return array{storage_assignment_id: int, location_label: string}
     */
    public static function assignStorageLocation(
        PDO $pdo,
        array $authUser,
        int $bundleId,
        int $roomId,
        int $rackId,
        int $shelfId,
        ?int $positionId,
        string $notes = '',
        ?string $ip = null
    ): array {
        $actor = self::assertStorageActor($pdo, $authUser, 'MOVEMENT_RECEIVE', $ip);
        $cleanNotes = Validator::cleanString($notes, 500);

        $pdo->beginTransaction();
        try {
            $bStmt = $pdo->prepare('SELECT * FROM case_bundles WHERE bundle_id = :bid FOR UPDATE');
            $bStmt->execute([':bid' => $bundleId]);
            $bundle = $bStmt->fetch();
            if ($bundle === false) {
                throw new RuntimeException('Case bundle not found.');
            }
            if (!CustodyService::isEntityWithinActorCustody($actor, $bundle['current_section_id'] !== null ? (int) $bundle['current_section_id'] : null, $bundle['current_table_id'] !== null ? (int) $bundle['current_table_id'] : null)) {
                throw new RuntimeException('Access denied: this bundle is outside your verified storage custody.');
            }
            if (in_array((string) $bundle['current_movement_status'], ['IN_TRANSIT', 'DISPATCHED_EXTERNAL'], true)) {
                throw new RuntimeException('Cannot assign storage location while bundle is in transit.');
            }
            $st = (string) ($bundle['storage_status'] ?? 'NOT_STORED');
            if (!in_array($st, ['PENDING_STORAGE_LOCATION', 'RETURNED_PENDING_STORAGE', 'NOT_STORED'], true)) {
                throw new RuntimeException('Bundle is already stored or awaiting retrieval dispatch. Use Relocate to change shelf.');
            }

            $loc = StorageLocationService::validateAndResolveLocation($pdo, (int) $actor['section_id'], $roomId, $rackId, $shelfId, $positionId);
            if ($loc['is_exclusive']) {
                $occ = (int) $pdo->query("SELECT COUNT(*) FROM storage_assignments WHERE location_id = {$loc['location_id']} AND assignment_status IN ('STORED','RETRIEVED_PENDING_DISPATCH') AND is_exclusive_slot = TRUE")->fetchColumn();
                if ($occ > 0) {
                    throw new RuntimeException('Selected exclusive storage position is already occupied by another bundle.');
                }
            }

            $prevLocId = null;
            if (!empty($bundle['latest_storage_assignment_id'])) {
                $pStmt = $pdo->prepare('SELECT location_id FROM storage_assignments WHERE storage_assignment_id = :id LIMIT 1');
                $pStmt->execute([':id' => (int) $bundle['latest_storage_assignment_id']]);
                $prevLocId = $pStmt->fetchColumn() ?: null;
            }

            $ins = $pdo->prepare(
                "INSERT INTO storage_assignments (
                    bundle_id, location_id, is_exclusive_slot, assignment_status,
                    previous_location_id, stored_by_staff_id, stored_by_user_id, stored_at, notes
                 ) VALUES (
                    :bid, :lid, :excl, 'STORED',
                    :plid, :staff, :uid, NOW(), :notes
                 ) RETURNING storage_assignment_id"
            );
            $ins->bindValue(':bid', $bundleId, PDO::PARAM_INT);
            $ins->bindValue(':lid', $loc['location_id'], PDO::PARAM_INT);
            $ins->bindValue(':excl', $loc['is_exclusive'], PDO::PARAM_BOOL);
            $ins->bindValue(':plid', $prevLocId !== null ? (int) $prevLocId : null, $prevLocId !== null ? PDO::PARAM_INT : PDO::PARAM_NULL);
            $ins->bindValue(':staff', (int) $actor['staff_id'], PDO::PARAM_INT);
            $ins->bindValue(':uid', (int) $actor['user_id'], PDO::PARAM_INT);
            $ins->bindValue(':notes', $cleanNotes === '' ? null : $cleanNotes, $cleanNotes === '' ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $ins->execute();
            $said = (int) $ins->fetchColumn();

            $pdo->prepare("UPDATE case_bundles SET storage_status = 'STORED', latest_storage_assignment_id = :said, updated_by = :uby WHERE bundle_id = :bid")
                ->execute([':said' => $said, ':uby' => (int) $actor['user_id'], ':bid' => $bundleId]);

            $isRestore = $st === 'RETURNED_PENDING_STORAGE';
            AuditService::log($pdo, (int) $actor['user_id'], 'DISPATCH_RECEIPT', $isRestore ? 'BUNDLE_RETURNED_TO_STORAGE' : 'STORAGE_LOCATION_ASSIGNED', 'storage_assignments', (string) $said, ['storage_status' => $st], [
                'scope' => $actor['scope_label'], 'bundle_id' => $bundleId, 'location_label' => $loc['label'], 'storage_status' => 'STORED', 'result' => 'SUCCESS',
            ], $ip);

            $pdo->commit();
            return ['storage_assignment_id' => $said, 'location_label' => $loc['label']];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Relocate a currently stored bundle to another active location within the same storage section.
     * Does NOT create artificial section-to-section movement records.
     *
     * @param array<string, mixed> $authUser
     * @return array{storage_assignment_id: int, location_label: string}
     */
    public static function relocateBundle(
        PDO $pdo,
        array $authUser,
        int $bundleId,
        int $roomId,
        int $rackId,
        int $shelfId,
        ?int $positionId,
        string $notes = '',
        ?string $ip = null
    ): array {
        $actor = self::assertStorageActor($pdo, $authUser, 'MOVEMENT_RECEIVE', $ip);
        $cleanNotes = Validator::cleanString($notes, 500);

        $pdo->beginTransaction();
        try {
            $bStmt = $pdo->prepare('SELECT * FROM case_bundles WHERE bundle_id = :bid FOR UPDATE');
            $bStmt->execute([':bid' => $bundleId]);
            $bundle = $bStmt->fetch();
            if ($bundle === false || !CustodyService::isEntityWithinActorCustody($actor, $bundle['current_section_id'] !== null ? (int) $bundle['current_section_id'] : null, $bundle['current_table_id'] !== null ? (int) $bundle['current_table_id'] : null)) {
                throw new RuntimeException('Access denied: bundle is outside your verified storage custody.');
            }
            if (in_array((string) $bundle['current_movement_status'], ['IN_TRANSIT', 'DISPATCHED_EXTERNAL'], true)) {
                throw new RuntimeException('Cannot relocate bundle while it is in transit.');
            }
            $curStmt = $pdo->prepare("SELECT * FROM storage_assignments WHERE bundle_id = :bid AND assignment_status = 'STORED' LIMIT 1 FOR UPDATE");
            $curStmt->execute([':bid' => $bundleId]);
            $cur = $curStmt->fetch();
            if ($cur === false) {
                throw new RuntimeException('Bundle does not currently have an active STORED location to relocate from.');
            }

            $loc = StorageLocationService::validateAndResolveLocation($pdo, (int) $actor['section_id'], $roomId, $rackId, $shelfId, $positionId);
            if ((int) $cur['location_id'] === $loc['location_id']) {
                throw new InvalidArgumentException('New storage location must be different from the current storage location.');
            }
            if ($loc['is_exclusive']) {
                $occ = (int) $pdo->query("SELECT COUNT(*) FROM storage_assignments WHERE location_id = {$loc['location_id']} AND assignment_status IN ('STORED','RETRIEVED_PENDING_DISPATCH') AND is_exclusive_slot = TRUE")->fetchColumn();
                if ($occ > 0) {
                    throw new RuntimeException('Selected exclusive storage position is already occupied by another bundle.');
                }
            }

            $pdo->prepare("UPDATE storage_assignments SET assignment_status = 'RELOCATED', retrieved_by_staff_id = :staff, retrieved_by_user_id = :uid, retrieved_at = NOW() WHERE storage_assignment_id = :id")
                ->execute([':staff' => (int) $actor['staff_id'], ':uid' => (int) $actor['user_id'], ':id' => (int) $cur['storage_assignment_id']]);

            $ins = $pdo->prepare(
                "INSERT INTO storage_assignments (
                    bundle_id, location_id, is_exclusive_slot, assignment_status,
                    previous_location_id, stored_by_staff_id, stored_by_user_id, stored_at, notes
                 ) VALUES (
                    :bid, :lid, :excl, 'STORED',
                    :plid, :staff, :uid, NOW(), :notes
                 ) RETURNING storage_assignment_id"
            );
            $ins->bindValue(':bid', $bundleId, PDO::PARAM_INT);
            $ins->bindValue(':lid', $loc['location_id'], PDO::PARAM_INT);
            $ins->bindValue(':excl', $loc['is_exclusive'], PDO::PARAM_BOOL);
            $ins->bindValue(':plid', (int) $cur['location_id'], PDO::PARAM_INT);
            $ins->bindValue(':staff', (int) $actor['staff_id'], PDO::PARAM_INT);
            $ins->bindValue(':uid', (int) $actor['user_id'], PDO::PARAM_INT);
            $ins->bindValue(':notes', $cleanNotes === '' ? null : $cleanNotes, $cleanNotes === '' ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $ins->execute();
            $newSaid = (int) $ins->fetchColumn();

            $pdo->prepare('UPDATE case_bundles SET latest_storage_assignment_id = :said, updated_by = :uby WHERE bundle_id = :bid')
                ->execute([':said' => $newSaid, ':uby' => (int) $actor['user_id'], ':bid' => $bundleId]);

            AuditService::log($pdo, (int) $actor['user_id'], 'DISPATCH_RECEIPT', 'BUNDLE_RELOCATED', 'storage_assignments', (string) $newSaid, ['previous_location_id' => (int) $cur['location_id']], [
                'scope' => $actor['scope_label'], 'bundle_id' => $bundleId, 'new_location_label' => $loc['label'], 'result' => 'SUCCESS',
            ], $ip);

            $pdo->commit();
            return ['storage_assignment_id' => $newSaid, 'location_label' => $loc['label']];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Mark a stored bundle as physically retrieved from shelf and awaiting dispatch (RETRIEVED_PENDING_DISPATCH).
     *
     * @param array<string, mixed> $authUser
     */
    public static function markRetrievedPendingDispatch(PDO $pdo, array $authUser, int $bundleId, string $notes = '', ?string $ip = null): void
    {
        $actor = self::assertStorageActor($pdo, $authUser, 'MOVEMENT_DISPATCH', $ip);
        $pdo->beginTransaction();
        try {
            $bStmt = $pdo->prepare('SELECT * FROM case_bundles WHERE bundle_id = :bid FOR UPDATE');
            $bStmt->execute([':bid' => $bundleId]);
            $bundle = $bStmt->fetch();
            if ($bundle === false || !CustodyService::isEntityWithinActorCustody($actor, $bundle['current_section_id'] !== null ? (int) $bundle['current_section_id'] : null, $bundle['current_table_id'] !== null ? (int) $bundle['current_table_id'] : null)) {
                throw new RuntimeException('Access denied: bundle is outside your verified storage custody.');
            }
            $curStmt = $pdo->prepare("SELECT * FROM storage_assignments WHERE bundle_id = :bid AND assignment_status = 'STORED' LIMIT 1 FOR UPDATE");
            $curStmt->execute([':bid' => $bundleId]);
            $cur = $curStmt->fetch();
            if ($cur === false) {
                throw new RuntimeException('Bundle is not currently stored or has already been retrieved.');
            }

            $pdo->prepare("UPDATE storage_assignments SET assignment_status = 'RETRIEVED_PENDING_DISPATCH', retrieved_by_staff_id = :staff, retrieved_by_user_id = :uid, retrieved_at = NOW(), notes = COALESCE(:notes, notes) WHERE storage_assignment_id = :id")
                ->execute([':staff' => (int) $actor['staff_id'], ':uid' => (int) $actor['user_id'], ':notes' => trim($notes) === '' ? null : trim($notes), ':id' => (int) $cur['storage_assignment_id']]);

            $pdo->prepare("UPDATE case_bundles SET storage_status = 'RETRIEVED_PENDING_DISPATCH', updated_by = :uby WHERE bundle_id = :bid")
                ->execute([':uby' => (int) $actor['user_id'], ':bid' => $bundleId]);

            AuditService::log($pdo, (int) $actor['user_id'], 'DISPATCH_RECEIPT', 'BUNDLE_RETRIEVED', 'storage_assignments', (string) $cur['storage_assignment_id'], ['storage_status' => 'STORED'], [
                'scope' => $actor['scope_label'], 'bundle_id' => $bundleId, 'storage_status' => 'RETRIEVED_PENDING_DISPATCH', 'result' => 'SUCCESS',
            ], $ip);

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Scoped paginated list of bundles in Pending Storage, Stored, or Retrieved queues.
     *
     * @param array<string, mixed> $authUser
     * @param array<string, mixed> $filters
     * @return array{rows: array<int, array<string, mixed>>, total: int, page: int, per_page: int, total_pages: int}
     */
    public static function listBundlesPaginated(PDO $pdo, array $authUser, string $queue, array $filters = [], int $page = 1, int $perPage = 15): array
    {
        $isSuperAdmin = !empty($authUser['is_super_admin']);
        $active = $authUser['active_assignment'] ?? null;
        $role = is_array($active) ? (string) ($active['role_code'] ?? '') : '';
        $cid = is_array($active) && !empty($active['court_id']) ? (int) $active['court_id'] : 0;
        $sid = is_array($active) && !empty($active['section_id']) ? (int) $active['section_id'] : 0;
        $tid = (is_array($active) && $role === 'TABLE_STAFF' && !empty($active['table_id'])) ? (int) $active['table_id'] : null;

        $where = ['1=1'];
        $params = [];

        if ($queue === 'PENDING') {
            $where[] = "cb.storage_status IN ('PENDING_STORAGE_LOCATION','RETURNED_PENDING_STORAGE') AND cb.current_movement_status NOT IN ('IN_TRANSIT','DISPATCHED_EXTERNAL')";
        } elseif ($queue === 'STORED') {
            $where[] = "cb.storage_status = 'STORED' AND sa.assignment_status = 'STORED'";
        } elseif ($queue === 'RETRIEVED') {
            $where[] = "cb.storage_status IN ('RETRIEVED_PENDING_DISPATCH','RETRIEVAL_IN_TRANSIT','RETURN_IN_TRANSIT')";
        }

        if (!$isSuperAdmin) {
            if ($role === 'COURT_ADMIN') {
                $where[] = 'cb.responsible_court_id = :acid';
                $params[':acid'] = $cid;
            } elseif ($sid > 0 && $queue !== 'RETRIEVED') {
                $where[] = 'cb.current_section_id = :asid';
                $params[':asid'] = $sid;
                if ($tid !== null) {
                    $where[] = 'cb.current_table_id = :atid';
                    $params[':atid'] = $tid;
                }
            } elseif ($sid > 0 && $queue === 'RETRIEVED') {
                $where[] = '(cb.current_section_id = :asid OR rm.section_id = :asid2)';
                $params[':asid'] = $sid;
                $params[':asid2'] = $sid;
            }
        }

        $q = Validator::cleanString((string) ($filters['q'] ?? ''), 120);
        if ($q !== '') {
            $where[] = "(COALESCE(c.permanent_case_number,'') ILIKE :q OR c.temporary_case_number ILIKE :q OR cb.bundle_reference_number ILIKE :q OR COALESCE(rm.room_name,'') ILIKE :q OR COALESCE(rk.rack_label,'') ILIKE :q OR COALESCE(sh.shelf_label,'') ILIKE :q OR COALESCE(sl.position_code,'') ILIKE :q)";
            $params[':q'] = '%' . $q . '%';
        }
        $roomId = Validator::validateOptionalPositiveInt($filters['room_id'] ?? null, 'Room');
        if ($roomId !== null) {
            $where[] = 'rm.room_id = :rmid';
            $params[':rmid'] = $roomId;
        }
        $rackId = Validator::validateOptionalPositiveInt($filters['rack_id'] ?? null, 'Rack');
        if ($rackId !== null) {
            $where[] = 'rk.rack_id = :rkid';
            $params[':rkid'] = $rackId;
        }
        $shelfId = Validator::validateOptionalPositiveInt($filters['shelf_id'] ?? null, 'Shelf');
        if ($shelfId !== null) {
            $where[] = 'sh.shelf_id = :shid';
            $params[':shid'] = $shelfId;
        }

        $fromSql = "FROM case_bundles cb
                    JOIN cases c ON c.case_id = cb.case_id
                    JOIN courts oc ON oc.court_id = c.original_court_id
                    JOIN courts rc ON rc.court_id = cb.responsible_court_id
                    LEFT JOIN sections csec ON csec.section_id = cb.current_section_id
                    LEFT JOIN storage_assignments sa ON sa.storage_assignment_id = cb.latest_storage_assignment_id
                    LEFT JOIN storage_locations sl ON sl.location_id = sa.location_id
                    LEFT JOIN storage_shelves sh ON sh.shelf_id = sl.shelf_id
                    LEFT JOIN storage_racks rk ON rk.rack_id = sh.rack_id
                    LEFT JOIN storage_rooms rm ON rm.room_id = rk.room_id
                    LEFT JOIN staff sst ON sst.staff_id = sa.stored_by_staff_id
                    LEFT JOIN staff rst ON rst.staff_id = cb.current_custodian_staff_id
                    WHERE " . implode(' AND ', $where);

        $cntStmt = $pdo->prepare('SELECT COUNT(*) ' . $fromSql);
        $cntStmt->execute($params);
        $total = (int) $cntStmt->fetchColumn();

        $perPage = max(5, min(100, $perPage));
        $totalPages = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($totalPages, $page));
        $offset = ($page - 1) * $perPage;

        $dataSql = "SELECT cb.bundle_id, cb.case_id, cb.bundle_reference_number, cb.storage_status,
                           cb.current_movement_status, cb.last_verified_at,
                           c.permanent_case_number, c.temporary_case_number,
                           oc.court_name AS original_court_name, rc.court_name AS current_court_name,
                           csec.section_name AS current_section_name,
                           sa.storage_assignment_id, sa.stored_at, sa.retrieved_at,
                           rm.room_name, rk.rack_label, sh.shelf_label, sl.position_code, sl.position_label,
                           sst.full_name AS stored_by_name, rst.full_name AS custodian_name,
                           (SELECT COUNT(*) FROM documents d WHERE d.bundle_id = cb.bundle_id) AS document_count
                    $fromSql
                    ORDER BY COALESCE(sa.stored_at, cb.last_verified_at, cb.updated_at) DESC, cb.bundle_id DESC
                    LIMIT :lim OFFSET :off";
        $st = $pdo->prepare($dataSql);
        foreach ($params as $k => $v) {
            $st->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $st->bindValue(':lim', $perPage, PDO::PARAM_INT);
        $st->bindValue(':off', $offset, PDO::PARAM_INT);
        $st->execute();
        $rows = $st->fetchAll();

        foreach ($rows as &$r) {
            $r['storage_status_label'] = self::statusLabel((string) $r['storage_status']);
            $r['position_display'] = ($r['position_code'] ?? '') === StorageLocationService::SHARED_SHELF_POSITION_CODE
                ? 'Shelf (Shared)'
                : (string) ($r['position_label'] ?: ($r['position_code'] ?: '—'));
        }
        unset($r);

        return ['rows' => $rows, 'total' => $total, 'page' => $page, 'per_page' => $perPage, 'total_pages' => $totalPages];
    }

    /**
     * Load storage details and full historical storage assignments for a bundle.
     *
     * @return array<string, mixed>|null
     */
    public static function getBundleStorageDetails(PDO $pdo, array $authUser, int $bundleId): ?array
    {
        $st = $pdo->prepare(
            "SELECT cb.*, c.permanent_case_number, c.temporary_case_number, c.case_type, c.case_title,
                    c.original_court_id, c.current_court_id,
                    oc.court_name AS original_court_name, rc.court_name AS current_court_name,
                    csec.section_name AS current_section_name, ctbl.table_name AS current_table_name,
                    rst.full_name AS custodian_name,
                    (SELECT COUNT(*) FROM documents d WHERE d.bundle_id = cb.bundle_id) AS document_count
             FROM case_bundles cb
             JOIN cases c ON c.case_id = cb.case_id
             JOIN courts oc ON oc.court_id = c.original_court_id
             JOIN courts rc ON rc.court_id = cb.responsible_court_id
             LEFT JOIN sections csec ON csec.section_id = cb.current_section_id
             LEFT JOIN section_tables ctbl ON ctbl.table_id = cb.current_table_id
             LEFT JOIN staff rst ON rst.staff_id = cb.current_custodian_staff_id
             WHERE cb.bundle_id = :bid LIMIT 1"
        );
        $st->execute([':bid' => $bundleId]);
        $bundle = $st->fetch();
        if ($bundle === false) {
            return null;
        }
        $isSuperAdmin = !empty($authUser['is_super_admin']);
        $active = $authUser['active_assignment'] ?? null;
        if (!$isSuperAdmin) {
            $role = is_array($active) ? (string) ($active['role_code'] ?? '') : '';
            $cid = is_array($active) ? (int) ($active['court_id'] ?? 0) : 0;
            $sid = is_array($active) ? (int) ($active['section_id'] ?? 0) : 0;
            if ($role === 'COURT_ADMIN' && (int) $bundle['responsible_court_id'] !== $cid) {
                return null;
            }
            if (in_array($role, ['SECTION_STAFF', 'TABLE_STAFF'], true) && (int) ($bundle['current_section_id'] ?? 0) !== $sid) {
                return null;
            }
        }
        $bundle['storage_status_label'] = self::statusLabel((string) $bundle['storage_status']);

        $hStmt = $pdo->prepare(
            "SELECT sa.*, rm.room_id, rm.room_name, rk.rack_id, rk.rack_label, sh.shelf_id, sh.shelf_label,
                    sl.position_code, sl.position_label, sl.is_active AS loc_active,
                    sst.full_name AS stored_by_name, rst.full_name AS retrieved_by_name
             FROM storage_assignments sa
             JOIN storage_locations sl ON sl.location_id = sa.location_id
             JOIN storage_shelves sh ON sh.shelf_id = sl.shelf_id
             JOIN storage_racks rk ON rk.rack_id = sh.rack_id
             JOIN storage_rooms rm ON rm.room_id = rk.room_id
             JOIN staff sst ON sst.staff_id = sa.stored_by_staff_id
             LEFT JOIN staff rst ON rst.staff_id = sa.retrieved_by_staff_id
             WHERE sa.bundle_id = :bid
             ORDER BY sa.stored_at DESC, sa.storage_assignment_id DESC"
        );
        $hStmt->execute([':bid' => $bundleId]);
        $history = $hStmt->fetchAll();

        $activeAssignment = null;
        $previousAssignment = null;
        foreach ($history as $h) {
            if ($activeAssignment === null && in_array((string) $h['assignment_status'], ['STORED', 'RETRIEVED_PENDING_DISPATCH'], true)) {
                $activeAssignment = $h;
            } elseif ($previousAssignment === null && in_array((string) $h['assignment_status'], ['RETRIEVED', 'RELOCATED'], true)) {
                $previousAssignment = $h;
            }
        }

        return [
            'bundle'              => $bundle,
            'active_assignment'   => $activeAssignment,
            'previous_assignment' => $previousAssignment,
            'history'             => $history,
        ];
    }
}

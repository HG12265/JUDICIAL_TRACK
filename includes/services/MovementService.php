<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Transactional Dispatch, Receipt Acknowledgement & Scoped Movement Queues
 * Enforces separated Dispatch (IN_TRANSIT) and Receipt (RECEIVED + custody update),
 * bundle document snapshots, independent document detachment, Other destination safety,
 * and concurrency protections.
 */

if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(403);
    exit('Access denied.');
}

require_once __DIR__ . '/QrScannerService.php';
require_once __DIR__ . '/CopyDocumentService.php';
require_once __DIR__ . '/CourtTransferService.php';
require_once __DIR__ . '/StorageService.php';

final class MovementService
{
    /**
     * Atomically dispatch a physical bundle or individual document using its scanned opaque QR token.
     *
     * @param array<string, mixed> $authUser
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function dispatchByQrToken(PDO $pdo, array $authUser, array $input, ?string $ip = null): array
    {
        $actor = CustodyService::assertOperationalActor($pdo, $authUser, 'MOVEMENT_DISPATCH');
        $token = QrScannerService::normalizeAndValidateToken((string) ($input['qr_token'] ?? ''));
        $remarks = Validator::cleanString((string) ($input['dispatch_remarks'] ?? ''), 1000);
        $unsealedAudit = null;
        $incompleteScrutinyAudit = null;
        $stenoDeniedAudit = null;

        $pdo->beginTransaction();
        try {
            $qrStmt = $pdo->prepare(
                "SELECT q.qr_id, q.tracked_entity_id, q.qr_status, te.entity_kind
                 FROM qr_codes q
                 JOIN tracked_entities te ON te.tracked_entity_id = q.tracked_entity_id
                 WHERE q.qr_token = :tok
                 FOR UPDATE OF q"
            );
            $qrStmt->execute([':tok' => $token]);
            $qr = $qrStmt->fetch();

            if (
                $qr === false
                || (string) $qr['qr_status'] !== 'ACTIVE'
                || !in_array((string) $qr['entity_kind'], ['CASE_BUNDLE', 'DOCUMENT'], true)
            ) {
                throw new RuntimeException('Unrecognised, inactive, or unsupported QR identity.');
            }

            $teId = (int) $qr['tracked_entity_id'];
            $kind = (string) $qr['entity_kind'];

            // Prevent concurrent active dispatch for same tracked entity
            $activeCheck = $pdo->prepare(
                "SELECT movement_id FROM movements
                 WHERE tracked_entity_id = :teid AND movement_status_code IN ('IN_TRANSIT', 'DISPATCHED_EXTERNAL')
                 FOR UPDATE"
            );
            $activeCheck->execute([':teid' => $teId]);
            if ($activeCheck->fetchColumn() !== false) {
                throw new RuntimeException('This item is already IN TRANSIT and cannot be dispatched simultaneously.');
            }

            $snapshotDocs = [];
            if ($kind === 'CASE_BUNDLE') {
                $bStmt = $pdo->prepare(
                    "SELECT cb.*, c.original_court_id, c.current_court_id, c.intended_sealing_section_id,
                            c.temporary_case_number, c.permanent_case_number,
                            c.responsible_bench_section_id, c.responsible_bench_table_id
                     FROM case_bundles cb
                     JOIN cases c ON c.case_id = cb.case_id
                     WHERE cb.tracked_entity_id = :teid
                     FOR UPDATE OF cb, c"
                );
                $bStmt->execute([':teid' => $teId]);
                $item = $bStmt->fetch();
                if ($item === false) {
                    throw new RuntimeException('Case bundle record not found.');
                }

                if (!CustodyService::isEntityWithinActorCustody(
                    $actor,
                    $item['current_section_id'] !== null ? (int) $item['current_section_id'] : null,
                    $item['current_table_id'] !== null ? (int) $item['current_table_id'] : null
                )) {
                    throw new RuntimeException('Dispatch denied: this case bundle is outside your verified physical custody.');
                }

                if (in_array((string) $item['current_movement_status'], ['IN_TRANSIT', 'DISPATCHED_EXTERNAL'], true)) {
                    throw new RuntimeException('Case bundle is already in transit.');
                }

                // Lock all documents in this bundle and snapshot physically present ones (IN_BUNDLE or RETURNED_TO_BUNDLE)
                $docsStmt = $pdo->prepare(
                    "SELECT d.document_id, d.tracked_entity_id, d.physical_presence_status, d.current_movement_status
                     FROM documents d
                     WHERE d.bundle_id = :bid
                     ORDER BY d.bundle_order_index ASC
                     FOR UPDATE OF d"
                );
                $docsStmt->execute([':bid' => (int) $item['bundle_id']]);
                foreach ($docsStmt->fetchAll() as $dRow) {
                    if (in_array((string) $dRow['physical_presence_status'], ['IN_BUNDLE', 'RETURNED_TO_BUNDLE'], true)) {
                        $docActiveMv = $pdo->prepare(
                            "SELECT 1 FROM movements WHERE tracked_entity_id = :teid AND movement_status_code IN ('IN_TRANSIT', 'DISPATCHED_EXTERNAL') LIMIT 1"
                        );
                        $docActiveMv->execute([':teid' => (int) $dRow['tracked_entity_id']]);
                        if ($docActiveMv->fetchColumn() !== false) {
                            throw new RuntimeException('A document marked inside this bundle currently has a conflicting active movement.');
                        }
                        $snapshotDocs[] = $dRow;
                    }
                }
                $itemRef = (string) $item['bundle_reference_number'];
            } else {
                $dStmt = $pdo->prepare(
                    "SELECT d.*, c.original_court_id, c.current_court_id, c.intended_sealing_section_id,
                            c.temporary_case_number, c.permanent_case_number,
                            c.responsible_bench_section_id, c.responsible_bench_table_id,
                            cb.current_movement_status AS bundle_movement_status,
                            cb.current_section_id AS bundle_current_section_id,
                            cb.current_table_id AS bundle_current_table_id,
                            cb.tracked_entity_id AS bundle_tracked_entity_id,
                            cb.sealing_status, cb.latest_sealing_record_id,
                            cb.scrutiny_status, cb.latest_scrutiny_record_id
                     FROM documents d
                     JOIN case_bundles cb ON cb.bundle_id = d.bundle_id
                     JOIN cases c ON c.case_id = d.case_id
                     WHERE d.tracked_entity_id = :teid
                     FOR UPDATE OF c, cb, d"
                );
                $dStmt->execute([':teid' => $teId]);
                $item = $dStmt->fetch();
                if ($item === false) {
                    throw new RuntimeException('Individual document record not found.');
                }

                if (!CustodyService::isEntityWithinActorCustody(
                    $actor,
                    $item['current_section_id'] !== null ? (int) $item['current_section_id'] : null,
                    $item['current_table_id'] !== null ? (int) $item['current_table_id'] : null
                )) {
                    throw new RuntimeException('Dispatch denied: this document is outside your verified physical custody.');
                }

                if (in_array((string) $item['current_movement_status'], ['IN_TRANSIT', 'DISPATCHED_EXTERNAL'], true)) {
                    throw new RuntimeException('Document is already in transit.');
                }

                if (in_array((string) $item['bundle_movement_status'], ['IN_TRANSIT', 'DISPATCHED_EXTERNAL'], true)) {
                    throw new RuntimeException('Cannot dispatch an individual document while its parent case bundle is in transit.');
                }
                $itemRef = QrCodeService::documentReferenceForId((int) $item['document_id']);
            }

            if (($actor['section_type_code'] ?? '') === 'SEALING') {
                $sealChk = SealingService::checkBundleSealedForActor($pdo, $actor, $item);
                if (!$sealChk['sealed']) {
                    $unsealedAudit = [
                        'teid'      => $teId,
                        'kind'      => $kind,
                        'item_ref'  => $itemRef,
                    ];
                    throw new RuntimeException($sealChk['reason']);
                }
            } elseif (($actor['section_type_code'] ?? '') === 'SCRUTINY') {
                $activeTrForScrut = ($kind === 'CASE_BUNDLE' && !empty($item['bundle_id']))
                    ? CourtTransferService::getActiveTransferForBundle($pdo, (int) $item['bundle_id'], true)
                    : null;
                if ($activeTrForScrut === null) {
                    $scrutChk = ScrutinyService::checkBundleVerifiedForScrutinyDispatch($pdo, $actor, $item);
                    if (!$scrutChk['verified']) {
                        $incompleteScrutinyAudit = [
                            'teid'      => $teId,
                            'kind'      => $kind,
                            'item_ref'  => $itemRef,
                        ];
                        throw new RuntimeException($scrutChk['reason']);
                    }
                }
            }

            // Prevent independent document dispatch while its parent bundle is in an active court transfer
            if ($kind === 'DOCUMENT' && !empty($item['bundle_id'])) {
                $parentActiveTr = CourtTransferService::getActiveTransferForBundle($pdo, (int) $item['bundle_id'], true);
                if ($parentActiveTr !== null) {
                    throw new RuntimeException('Cannot dispatch an individual document while its parent bundle is in an active court transfer (' . ($parentActiveTr['transfer_reference'] ?? '') . ').');
                }
            }

            $dest = WorkflowValidationService::validateDispatchDestination($pdo, $actor, $item, $input);
            $newMvStatus = $dest['destination_type'] === 'OTHER' ? 'DISPATCHED_EXTERNAL' : 'IN_TRANSIT';

            $insMv = $pdo->prepare(
                "INSERT INTO movements (
                    tracked_entity_id, purpose_id, movement_status_code,
                    source_court_id, source_section_id, source_table_id,
                    dispatching_staff_id, dispatched_by_user_id, dispatched_at,
                    destination_type, destination_court_id, destination_section_id, destination_table_id,
                    other_destination_text, expected_return_section_id, expected_return_table_id, dispatch_remarks
                 ) VALUES (
                    :teid, :pid, :mstatus,
                    :scid, :ssid, :stid,
                    :dstaff, :duser, NOW(),
                    :dtype, :dcid, :dsid, :dtid,
                    :otext, :retsec, :rettbl, :rem
                 )
                 RETURNING movement_id, dispatched_at"
            );
            $insMv->bindValue(':teid', $teId, PDO::PARAM_INT);
            $insMv->bindValue(':pid', $dest['purpose_id'], PDO::PARAM_INT);
            $insMv->bindValue(':mstatus', $newMvStatus, PDO::PARAM_STR);
            $insMv->bindValue(':scid', $actor['court_id'], $actor['court_id'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $insMv->bindValue(':ssid', $actor['section_id'], PDO::PARAM_INT);
            $insMv->bindValue(':stid', $actor['table_id'], $actor['table_id'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $insMv->bindValue(':dstaff', $actor['staff_id'], PDO::PARAM_INT);
            $insMv->bindValue(':duser', $actor['user_id'], PDO::PARAM_INT);
            $insMv->bindValue(':dtype', $dest['destination_type'], PDO::PARAM_STR);
            $insMv->bindValue(':dcid', $dest['destination_court_id'], $dest['destination_court_id'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $insMv->bindValue(':dsid', $dest['destination_section_id'], $dest['destination_section_id'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $insMv->bindValue(':dtid', $dest['destination_table_id'], $dest['destination_table_id'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $insMv->bindValue(':otext', $dest['other_destination_text'], $dest['other_destination_text'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $insMv->bindValue(':retsec', $dest['expected_return_section_id'] ?? null, empty($dest['expected_return_section_id']) ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $insMv->bindValue(':rettbl', $dest['expected_return_table_id'] ?? null, empty($dest['expected_return_table_id']) ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $insMv->bindValue(':rem', $remarks === '' ? null : $remarks, $remarks === '' ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $insMv->execute();
            $mvRow = $insMv->fetch();
            $movementId = (int) $mvRow['movement_id'];

            if ($kind === 'DOCUMENT' && in_array((string) ($actor['section_type_code'] ?? ''), ['STENO', 'RECORD_SECTION', 'STORE_ROOM'], true)) {
                $stenoDeniedAudit = ['teid' => $teId, 'kind' => $kind, 'item_ref' => $itemRef, 'reason' => 'BUNDLE_ONLY_SECTION'];
                throw new RuntimeException('This section tracks full physical case bundles only. Individual document QR movement is not authorised.');
            }

            if ($kind === 'CASE_BUNDLE' && $dest['destination_type'] === 'INTERNAL') {
                $srcType = (string) ($actor['section_type_code'] ?? '');
                $ruleCode = (string) ($dest['rule_code'] ?? '');
                if ($srcType === 'BENCH_CLERK') {
                    if ($ruleCode === 'BENCH_TO_SCRUTINY_TRANSFER') {
                        CourtTransferService::initiateFromBenchDispatchInTx($pdo, $actor, $item, $dest, $movementId, $remarks, $ip);
                    } elseif (in_array($ruleCode, ['BENCH_TO_RECORD', 'BENCH_TO_STORE'], true)) {
                        StorageService::handleBenchStorageDispatchInTx($pdo, $actor, $item, $movementId, $ip);
                    } else {
                        BenchClerkService::recordTemporaryIssueOnDispatchInTx($pdo, $actor, $item, $dest, $movementId, $remarks, $ip);
                    }
                } elseif (in_array($srcType, ['COURT_HALL', 'STENO'], true)) {
                    BenchClerkService::handleTemporaryReturnDispatchInTx($pdo, $actor, $item, $dest, $movementId, $ip);
                } elseif (in_array($srcType, ['RECORD_SECTION', 'STORE_ROOM'], true)) {
                    StorageService::handleStorageRetrievalDispatchInTx($pdo, $actor, $item, $movementId, $ip);
                } elseif ($srcType === 'SCRUTINY') {
                    if ($ruleCode === 'SCRUTINY_TO_SCRUTINY_TRANSFER') {
                        $tReason = (string) ($input['transfer_reason'] ?? '');
                        CourtTransferService::handleIntercourtDispatchInTx($pdo, $actor, $item, $dest, $movementId, $tReason, $ip);
                    } elseif ($ruleCode === 'SCRUTINY_TO_BENCH') {
                        CourtTransferService::handleTransferBenchDispatchInTx($pdo, $actor, $item, $dest, $movementId, $ip);
                    }
                }
            } elseif ($kind === 'DOCUMENT' && $dest['destination_type'] === 'INTERNAL') {
                if (($actor['section_type_code'] ?? '') === 'BENCH_CLERK') {
                    CopyDocumentService::handleDocumentIssueOnDispatchInTx($pdo, $actor, $item, $dest, $movementId, $remarks, $ip);
                } elseif (($actor['section_type_code'] ?? '') === 'COPY') {
                    CopyDocumentService::handleDocumentReturnDispatchInTx($pdo, $actor, $item, $dest, $movementId, $ip);
                }
            }

            // Update ONLY current_movement_status (preserve verified custody location & last_verified_at!)
            if ($kind === 'CASE_BUNDLE') {
                $updB = $pdo->prepare(
                    'UPDATE case_bundles SET current_movement_status = :ms, updated_by = :uby WHERE bundle_id = :bid'
                );
                $updB->execute([':ms' => $newMvStatus, ':uby' => $actor['user_id'], ':bid' => (int) $item['bundle_id']]);

                if (count($snapshotDocs) > 0) {
                    $snapIns = $pdo->prepare(
                        'INSERT INTO movement_bundle_documents (movement_id, document_id, tracked_entity_id, presence_at_dispatch)
                         VALUES (:mid, :did, :dteid, :pres)'
                    );
                    $docStatusUpd = $pdo->prepare(
                        'UPDATE documents SET current_movement_status = :ms, updated_by = :uby WHERE document_id = :did'
                    );
                    foreach ($snapshotDocs as $sd) {
                        $snapIns->execute([
                            ':mid'   => $movementId,
                            ':did'   => (int) $sd['document_id'],
                            ':dteid' => (int) $sd['tracked_entity_id'],
                            ':pres'  => (string) $sd['physical_presence_status'],
                        ]);
                        $docStatusUpd->execute([
                            ':ms'  => $newMvStatus,
                            ':uby' => $actor['user_id'],
                            ':did' => (int) $sd['document_id'],
                        ]);
                    }
                }
            } else {
                // Individual document leaves the bundle without altering bundle custody
                $updD = $pdo->prepare(
                    "UPDATE documents
                     SET physical_presence_status = 'DETACHED_IN_TRANSIT',
                         current_movement_status = :ms,
                         updated_by = :uby
                     WHERE document_id = :did"
                );
                $updD->execute([':ms' => $newMvStatus, ':uby' => $actor['user_id'], ':did' => (int) $item['document_id']]);
            }

            $auditAction = $dest['destination_type'] === 'OTHER'
                ? 'OTHER_DESTINATION_DISPATCHED'
                : ($kind === 'CASE_BUNDLE' ? 'FILE_DISPATCHED' : 'DOCUMENT_DISPATCHED');

            AuditService::log(
                $pdo,
                $actor['user_id'],
                'DISPATCH_RECEIPT',
                $auditAction,
                'movements',
                (string) $movementId,
                null,
                [
                    'scope'                => $actor['scope_label'],
                    'entity_kind'          => $kind,
                    'tracked_entity_id'    => $teId,
                    'item_reference'       => $itemRef,
                    'destination_type'     => $dest['destination_type'],
                    'destination_label'    => $dest['destination_label'],
                    'movement_status'      => $newMvStatus,
                    'snapshot_doc_count'   => $kind === 'CASE_BUNDLE' ? count($snapshotDocs) : null,
                    'token_suffix'         => QrCodeService::maskTokenForAudit($token),
                    'result'               => 'SUCCESS',
                ],
                $ip
            );

            $pdo->commit();

            $caseLabel = !empty($item['permanent_case_number'])
                ? (string) $item['permanent_case_number']
                : (string) $item['temporary_case_number'];

            return [
                'movement_id'       => $movementId,
                'entity_kind'       => $kind,
                'case_number'       => $caseLabel,
                'item_reference'    => $itemRef,
                'sent_from'         => $actor['scope_label'],
                'sent_to'           => $dest['destination_label'],
                'dispatched_by'     => $actor['full_name'] . ' (' . $actor['username'] . ')',
                'dispatched_at_ist' => CustodyService::formatKolkata((string) $mvRow['dispatched_at']),
                'movement_status'   => $newMvStatus,
                'destination_type'  => $dest['destination_type'],
            ];
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ((string) $e->getCode() === '23505') {
                AuditService::log(
                    $pdo,
                    $actor['user_id'],
                    'DISPATCH_RECEIPT',
                    'DUPLICATE_DISPATCH_REJECTED',
                    'qr_codes',
                    QrCodeService::maskTokenForAudit($token),
                    null,
                    ['scope' => $actor['scope_label'], 'sqlstate' => '23505', 'result' => 'DENIED'],
                    $ip
                );
                throw new RuntimeException('Duplicate dispatch prevented: this item already has an active movement in progress.');
            }
            throw $e;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($unsealedAudit !== null) {
                AuditService::log(
                    $pdo,
                    $actor['user_id'],
                    'DISPATCH_RECEIPT',
                    'UNSEALED_BUNDLE_DISPATCH_REJECTED',
                    'tracked_entities',
                    (string) $unsealedAudit['teid'],
                    null,
                    [
                        'scope'          => $actor['scope_label'],
                        'entity_kind'    => $unsealedAudit['kind'],
                        'item_reference' => $unsealedAudit['item_ref'],
                        'token_suffix'   => QrCodeService::maskTokenForAudit($token),
                        'reason'         => 'UNSEALED_BUNDLE',
                        'result'         => 'DENIED',
                    ],
                    $ip
                );
            }
            if ($incompleteScrutinyAudit !== null) {
                AuditService::log(
                    $pdo,
                    $actor['user_id'],
                    'DISPATCH_RECEIPT',
                    'INCOMPLETE_SCRUTINY_DISPATCH_REJECTED',
                    'tracked_entities',
                    (string) $incompleteScrutinyAudit['teid'],
                    null,
                    [
                        'scope'          => $actor['scope_label'],
                        'entity_kind'    => $incompleteScrutinyAudit['kind'],
                        'item_reference' => $incompleteScrutinyAudit['item_ref'],
                        'token_suffix'   => QrCodeService::maskTokenForAudit($token),
                        'reason'         => 'INCOMPLETE_SCRUTINY',
                        'result'         => 'DENIED',
                    ],
                    $ip
                );
            }
            if ($stenoDeniedAudit !== null) {
                AuditService::log(
                    $pdo,
                    $actor['user_id'],
                    'DISPATCH_RECEIPT',
                    'UNAUTHORISED_STENO_MOVEMENT_DENIED',
                    'tracked_entities',
                    (string) $stenoDeniedAudit['teid'],
                    null,
                    [
                        'scope'          => $actor['scope_label'],
                        'entity_kind'    => $stenoDeniedAudit['kind'],
                        'item_reference' => $stenoDeniedAudit['item_ref'],
                        'token_suffix'   => QrCodeService::maskTokenForAudit($token),
                        'reason'         => $stenoDeniedAudit['reason'],
                        'result'         => 'DENIED',
                    ],
                    $ip
                );
            }
            throw $e;
        }
    }

    /**
     * Atomically acknowledge physical receipt of an IN_TRANSIT internal movement using its scanned QR token.
     * Updates verified custody location only after receipt acknowledgement succeeds.
     *
     * @param array<string, mixed> $authUser
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function acknowledgeReceiptByQrToken(PDO $pdo, array $authUser, array $input, ?string $ip = null): array
    {
        $actor = CustodyService::assertOperationalActor($pdo, $authUser, 'MOVEMENT_RECEIVE');
        $token = QrScannerService::normalizeAndValidateToken((string) ($input['qr_token'] ?? ''));
        $notes = Validator::cleanString((string) ($input['condition_notes'] ?? ''), 1000);
        $denialAudit = null;

        $pdo->beginTransaction();
        try {
            $qrStmt = $pdo->prepare(
                "SELECT q.qr_id, q.tracked_entity_id, q.qr_status, te.entity_kind
                 FROM qr_codes q
                 JOIN tracked_entities te ON te.tracked_entity_id = q.tracked_entity_id
                 WHERE q.qr_token = :tok
                 FOR UPDATE OF q"
            );
            $qrStmt->execute([':tok' => $token]);
            $qr = $qrStmt->fetch();
            if ($qr === false || (string) $qr['qr_status'] !== 'ACTIVE') {
                throw new RuntimeException('Unrecognised or inactive QR code.');
            }

            $teId = (int) $qr['tracked_entity_id'];
            $kind = (string) $qr['entity_kind'];

            $mvStmt = $pdo->prepare(
                "SELECT * FROM movements
                 WHERE tracked_entity_id = :teid
                 ORDER BY dispatched_at DESC, movement_id DESC
                 LIMIT 1
                 FOR UPDATE"
            );
            $mvStmt->execute([':teid' => $teId]);
            $mv = $mvStmt->fetch();

            if ($mv === false) {
                throw new RuntimeException('No dispatch movement exists for this scanned QR item.');
            }
            if ((string) $mv['movement_status_code'] === 'RECEIVED' || (string) $mv['movement_status_code'] === 'RETURNED') {
                $denialAudit = [
                    'action' => 'DUPLICATE_RECEIPT_REJECTED',
                    'table'  => 'movements',
                    'id'     => (string) $mv['movement_id'],
                    'after'  => ['scope' => $actor['scope_label'], 'reason' => 'ALREADY_RECEIVED', 'result' => 'DENIED'],
                ];
                throw new RuntimeException('This movement has already been acknowledged as received.');
            }
            if ((string) $mv['movement_status_code'] === 'CANCELLED') {
                throw new RuntimeException('This movement was cancelled and cannot be acknowledged.');
            }
            if ((string) $mv['destination_type'] === 'OTHER' || (string) $mv['movement_status_code'] !== 'IN_TRANSIT') {
                throw new RuntimeException('External Other destination dispatches cannot be acknowledged through internal QR receipt.');
            }

            if (!CustodyService::isMovementAddressedToActor($actor, $mv)) {
                $isBenchReturnDenial = false;
                if (($actor['section_type_code'] ?? '') === 'BENCH_CLERK' && $kind === 'CASE_BUNDLE') {
                    $tiChk = $pdo->prepare(
                        "SELECT 1 FROM temporary_issues WHERE return_movement_id = :mid AND issue_status = 'RETURN_IN_TRANSIT' LIMIT 1"
                    );
                    $tiChk->execute([':mid' => (int) $mv['movement_id']]);
                    $isBenchReturnDenial = $tiChk->fetchColumn() !== false;
                }
                $denialAudit = [
                    'action' => $isBenchReturnDenial
                        ? 'UNAUTHORISED_RETURN_REJECTED'
                        : (($actor['section_type_code'] ?? '') === 'STENO'
                            ? 'UNAUTHORISED_STENO_MOVEMENT_DENIED'
                            : ($kind === 'DOCUMENT' ? 'UNAUTHORISED_DOCUMENT_MOVEMENT_DENIED' : 'UNAUTHORISED_MOVEMENT_DENIED')),
                    'table'  => 'movements',
                    'id'     => (string) $mv['movement_id'],
                    'after'  => [
                        'scope'          => $actor['scope_label'],
                        'dest_court_id'  => $mv['destination_court_id'],
                        'dest_section_id'=> $mv['destination_section_id'],
                        'dest_table_id'  => $mv['destination_table_id'],
                        'result'         => 'DENIED',
                    ],
                ];
                throw new RuntimeException(
                    $isBenchReturnDenial
                        ? 'Return receipt denied: this temporary return is addressed to a different Bench Clerk Section or physical work table.'
                        : 'Receipt denied: this movement is addressed to a different court, section, or work table.'
                );
            }

            $movementId = (int) $mv['movement_id'];

            // Guard against concurrent duplicate receipt via unique(movement_id)
            $insRec = $pdo->prepare(
                "INSERT INTO movement_receipts (
                    movement_id, receipt_channel, receiving_court_id, receiving_section_id,
                    receiving_table_id, receiving_staff_id, acknowledged_by_user_id, received_at, condition_notes
                 ) VALUES (
                    :mid, 'INTERNAL_QR_SCAN', :rcid, :rsid,
                    :rtid, :rstaff, :ack_uid, NOW(), :notes
                 )
                 RETURNING receipt_id, received_at"
            );
            $insRec->bindValue(':mid', $movementId, PDO::PARAM_INT);
            $insRec->bindValue(':rcid', $actor['court_id'], $actor['court_id'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $insRec->bindValue(':rsid', $actor['section_id'], PDO::PARAM_INT);
            $insRec->bindValue(':rtid', $actor['table_id'], $actor['table_id'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $insRec->bindValue(':rstaff', $actor['staff_id'], PDO::PARAM_INT);
            $insRec->bindValue(':ack_uid', $actor['user_id'], PDO::PARAM_INT);
            $insRec->bindValue(':notes', $notes === '' ? null : $notes, $notes === '' ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $insRec->execute();
            $recRow = $insRec->fetch();
            $receiptId = (int) $recRow['receipt_id'];

            $pdo->prepare("UPDATE movements SET movement_status_code = 'RECEIVED' WHERE movement_id = :mid")
                ->execute([':mid' => $movementId]);

            $custIns = $pdo->prepare(
                "INSERT INTO custody_history (
                    tracked_entity_id, movement_id, receipt_id, event_type,
                    custody_court_id, custody_section_id, custody_table_id,
                    custodian_staff_id, verified_by_user_id, verified_at, notes
                 ) VALUES (
                    :teid, :mid, :rid, :evtype,
                    :ccid, :csid, :ctid,
                    :cstaff, :vby, NOW(), :notes
                 )"
            );
            $insertCustody = function (int $targetTeId, string $note, string $eventType = 'RECEIPT_ACKNOWLEDGED') use ($custIns, $movementId, $receiptId, $actor): void {
                $custIns->bindValue(':teid', $targetTeId, PDO::PARAM_INT);
                $custIns->bindValue(':mid', $movementId, PDO::PARAM_INT);
                $custIns->bindValue(':rid', $receiptId, PDO::PARAM_INT);
                $custIns->bindValue(':evtype', $eventType, PDO::PARAM_STR);
                $custIns->bindValue(':ccid', $actor['court_id'], $actor['court_id'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
                $custIns->bindValue(':csid', $actor['section_id'], PDO::PARAM_INT);
                $custIns->bindValue(':ctid', $actor['table_id'], $actor['table_id'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
                $custIns->bindValue(':cstaff', $actor['staff_id'], PDO::PARAM_INT);
                $custIns->bindValue(':vby', $actor['user_id'], PDO::PARAM_INT);
                $custIns->bindValue(':notes', $note, PDO::PARAM_STR);
                $custIns->execute();
            };

            if ($kind === 'CASE_BUNDLE') {
                $bStmt = $pdo->prepare(
                    'SELECT cb.bundle_id, cb.case_id, cb.bundle_reference_number, cb.scrutiny_status,
                            cb.storage_status, cb.latest_storage_assignment_id,
                            c.temporary_case_number, c.permanent_case_number, c.case_status_code,
                            c.responsible_bench_section_id, c.responsible_bench_table_id
                     FROM case_bundles cb
                     JOIN cases c ON c.case_id = cb.case_id
                     WHERE cb.tracked_entity_id = :teid
                     FOR UPDATE OF cb, c'
                );
                $bStmt->execute([':teid' => $teId]);
                $bRow = $bStmt->fetch();
                if ($bRow === false) {
                    throw new RuntimeException('Case bundle not found.');
                }

                $isSealingReceiver = ($actor['section_type_code'] ?? '') === 'SEALING';
                $isScrutinyReceiver = ($actor['section_type_code'] ?? '') === 'SCRUTINY';
                $isBenchReceiver = ($actor['section_type_code'] ?? '') === 'BENCH_CLERK';
                $isTempDestReceiver = in_array((string) ($actor['section_type_code'] ?? ''), ['COURT_HALL', 'STENO'], true);
                $isStorageReceiver = in_array((string) ($actor['section_type_code'] ?? ''), ['RECORD_SECTION', 'STORE_ROOM'], true);
                $benchReceiptInfo = ['is_return' => false];

                $scrutinyTransferHandled = false;
                if ($isBenchReceiver) {
                    $benchReceiptInfo = BenchClerkService::handleBenchClerkBundleReceiptInTx($pdo, $actor, $bRow, $mv, $receiptId, $ip);
                } elseif ($isTempDestReceiver) {
                    BenchClerkService::handleTemporaryDestinationReceiptInTx($pdo, $actor, $bRow, $movementId, $receiptId, $ip);
                } elseif ($isStorageReceiver) {
                    StorageService::handleStorageReceiptInTx($pdo, $actor, $bRow, $movementId, $receiptId, $ip);
                } elseif ($isScrutinyReceiver) {
                    $trRes = CourtTransferService::handleScrutinyReceiptInTx($pdo, $actor, $bRow, $mv, $receiptId, $ip);
                    $scrutinyTransferHandled = $trRes['handled'];
                }
                if ($isSealingReceiver) {
                    $updB = $pdo->prepare(
                        "UPDATE case_bundles
                         SET current_section_id = :csid,
                             current_table_id = :ctid,
                             current_custodian_staff_id = :cstaff,
                             current_movement_status = 'RECEIVED',
                             sealing_status = 'PENDING_SEALING',
                             latest_sealing_record_id = NULL,
                             last_verified_at = NOW(),
                             updated_by = :uby
                         WHERE bundle_id = :bid"
                    );
                } elseif ($isScrutinyReceiver && !$scrutinyTransferHandled && empty($bRow['permanent_case_number'])) {
                    $updB = $pdo->prepare(
                        "UPDATE case_bundles
                         SET current_section_id = :csid,
                             current_table_id = :ctid,
                             current_custodian_staff_id = :cstaff,
                             current_movement_status = 'RECEIVED',
                             scrutiny_status = CASE WHEN scrutiny_status = 'DISCREPANCY_RECORDED' THEN 'DISCREPANCY_RECORDED' ELSE 'PENDING_SCRUTINY' END,
                             last_verified_at = NOW(),
                             updated_by = :uby
                         WHERE bundle_id = :bid"
                    );
                } else {
                    $updB = $pdo->prepare(
                        "UPDATE case_bundles
                         SET current_section_id = :csid,
                             current_table_id = :ctid,
                             current_custodian_staff_id = :cstaff,
                             current_movement_status = 'RECEIVED',
                             last_verified_at = NOW(),
                             updated_by = :uby
                         WHERE bundle_id = :bid"
                    );
                }
                $updB->bindValue(':csid', $actor['section_id'], PDO::PARAM_INT);
                $updB->bindValue(':ctid', $actor['table_id'], $actor['table_id'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
                $updB->bindValue(':cstaff', $actor['staff_id'], PDO::PARAM_INT);
                $updB->bindValue(':uby', $actor['user_id'], PDO::PARAM_INT);
                $updB->bindValue(':bid', (int) $bRow['bundle_id'], PDO::PARAM_INT);
                $updB->execute();

                if ($isScrutinyReceiver && empty($bRow['permanent_case_number']) && (string) $bRow['case_status_code'] === 'TEMP_REGISTERED') {
                    $pdo->prepare(
                        "UPDATE cases SET case_status_code = 'PENDING_SCRUTINY', updated_by = :uby WHERE case_id = :cid"
                    )->execute([
                        ':uby' => $actor['user_id'],
                        ':cid' => (int) $bRow['case_id'],
                    ]);
                }

                $custodyEventType = !empty($benchReceiptInfo['is_return']) ? 'RETURN_VERIFIED' : 'RECEIPT_ACKNOWLEDGED';
                $insertCustody($teId, 'Bundle receipt acknowledged via QR scan at ' . $actor['scope_label'] . ($notes !== '' ? ' (' . $notes . ')' : ''), $custodyEventType);

                // Update ONLY physically present documents captured in movement_bundle_documents snapshot
                $snapStmt = $pdo->prepare(
                    'SELECT document_id, tracked_entity_id FROM movement_bundle_documents WHERE movement_id = :mid FOR UPDATE'
                );
                $snapStmt->execute([':mid' => $movementId]);
                $updDoc = $pdo->prepare(
                    "UPDATE documents
                     SET current_section_id = :csid,
                         current_table_id = :ctid,
                         current_custodian_staff_id = :cstaff,
                         current_movement_status = 'RECEIVED',
                         last_verified_at = NOW(),
                         updated_by = :uby
                     WHERE document_id = :did"
                );
                $syncedDocs = 0;
                foreach ($snapStmt->fetchAll() as $sd) {
                    $updDoc->bindValue(':csid', $actor['section_id'], PDO::PARAM_INT);
                    $updDoc->bindValue(':ctid', $actor['table_id'], $actor['table_id'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
                    $updDoc->bindValue(':cstaff', $actor['staff_id'], PDO::PARAM_INT);
                    $updDoc->bindValue(':uby', $actor['user_id'], PDO::PARAM_INT);
                    $updDoc->bindValue(':did', (int) $sd['document_id'], PDO::PARAM_INT);
                    $updDoc->execute();

                    $insertCustody((int) $sd['tracked_entity_id'], 'Received inside bundle ' . $bRow['bundle_reference_number'] . ' at ' . $actor['scope_label']);
                    $syncedDocs++;
                }

                $itemRef = (string) $bRow['bundle_reference_number'];
                $caseLabel = !empty($bRow['permanent_case_number'])
                    ? (string) $bRow['permanent_case_number']
                    : (string) $bRow['temporary_case_number'];
                $permNo = !empty($bRow['permanent_case_number']) ? (string) $bRow['permanent_case_number'] : null;
                $tempNo = (string) $bRow['temporary_case_number'];
            } else {
                $dStmt = $pdo->prepare(
                    'SELECT d.document_id, d.case_id, d.bundle_id, c.temporary_case_number, c.permanent_case_number,
                            cb.current_section_id AS bundle_current_section_id,
                            cb.current_table_id AS bundle_current_table_id,
                            cb.current_movement_status AS bundle_movement_status
                     FROM documents d
                     JOIN case_bundles cb ON cb.bundle_id = d.bundle_id
                     JOIN cases c ON c.case_id = d.case_id
                     WHERE d.tracked_entity_id = :teid
                     FOR UPDATE OF c, cb, d'
                );
                $dStmt->execute([':teid' => $teId]);
                $dRow = $dStmt->fetch();
                if ($dRow === false) {
                    throw new RuntimeException('Document not found.');
                }

                $presenceStatus = 'DETACHED_AT_SECTION';
                $reinsertionStatus = 'NOT_APPLICABLE';
                $docEventType = 'RECEIPT_ACKNOWLEDGED';
                $confirmReinsertion = !empty($input['confirm_bundle_reinsertion']) && $input['confirm_bundle_reinsertion'] !== '0';

                if (($actor['section_type_code'] ?? '') === 'STENO') {
                    $denialAudit = [
                        'action' => 'UNAUTHORISED_STENO_MOVEMENT_DENIED',
                        'table'  => 'movements',
                        'id'     => (string) $movementId,
                        'after'  => [
                            'scope'       => $actor['scope_label'],
                            'entity_kind' => $kind,
                            'reason'      => 'STENO_BUNDLE_ONLY',
                            'result'      => 'DENIED',
                        ],
                    ];
                    throw new RuntimeException('Steno Section tracks physical case bundles only. Individual document QR receipt is not authorised for Steno Section.');
                }

                if (($actor['section_type_code'] ?? '') === 'COPY') {
                    CopyDocumentService::handleCopyDestinationReceiptInTx($pdo, $actor, $dRow, $movementId, $receiptId, $ip);
                } elseif (($actor['section_type_code'] ?? '') === 'BENCH_CLERK') {
                    $retInfo = CopyDocumentService::handleBenchDocumentReturnReceiptInTx(
                        $pdo,
                        $actor,
                        $dRow,
                        $mv,
                        $receiptId,
                        $confirmReinsertion,
                        $notes,
                        $ip
                    );
                    if (!empty($retInfo['is_return'])) {
                        $presenceStatus = (string) $retInfo['physical_presence_status'];
                        $reinsertionStatus = (string) $retInfo['reinsertion_status'];
                        $docEventType = 'RETURN_VERIFIED';
                    }
                }

                $updD = $pdo->prepare(
                    "UPDATE documents
                     SET physical_presence_status = :pres,
                         current_section_id = :csid,
                         current_table_id = :ctid,
                         current_custodian_staff_id = :cstaff,
                         current_movement_status = 'RECEIVED',
                         last_verified_at = NOW(),
                         updated_by = :uby
                     WHERE document_id = :did"
                );
                $updD->bindValue(':pres', $presenceStatus, PDO::PARAM_STR);
                $updD->bindValue(':csid', $actor['section_id'], PDO::PARAM_INT);
                $updD->bindValue(':ctid', $actor['table_id'], $actor['table_id'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
                $updD->bindValue(':cstaff', $actor['staff_id'], PDO::PARAM_INT);
                $updD->bindValue(':uby', $actor['user_id'], PDO::PARAM_INT);
                $updD->bindValue(':did', (int) $dRow['document_id'], PDO::PARAM_INT);
                $updD->execute();

                $insertCustody(
                    $teId,
                    'Independent document receipt acknowledged via QR scan at ' . $actor['scope_label']
                        . ($reinsertionStatus === 'REINSERTED_INTO_BUNDLE' ? ' (Reinserted into original bundle)' : ($reinsertionStatus === 'PENDING_REINSERTION' ? ' (Pending bundle reinsertion)' : ''))
                        . ($notes !== '' ? ' (' . $notes . ')' : ''),
                    $docEventType
                );

                $syncedDocs = 0;
                $itemRef = QrCodeService::documentReferenceForId((int) $dRow['document_id']);
                $caseLabel = !empty($dRow['permanent_case_number'])
                    ? (string) $dRow['permanent_case_number']
                    : (string) $dRow['temporary_case_number'];
                $permNo = !empty($dRow['permanent_case_number']) ? (string) $dRow['permanent_case_number'] : null;
                $tempNo = (string) $dRow['temporary_case_number'];
            }

            AuditService::log(
                $pdo,
                $actor['user_id'],
                'DISPATCH_RECEIPT',
                $kind === 'CASE_BUNDLE' ? 'FILE_RECEIVED' : 'DOCUMENT_RECEIVED',
                'movement_receipts',
                (string) $receiptId,
                null,
                [
                    'scope'             => $actor['scope_label'],
                    'movement_id'       => $movementId,
                    'entity_kind'       => $kind,
                    'tracked_entity_id' => $teId,
                    'item_reference'    => $itemRef,
                    'synced_docs'       => $syncedDocs,
                    'token_suffix'      => QrCodeService::maskTokenForAudit($token),
                    'result'            => 'SUCCESS',
                ],
                $ip
            );

            $pdo->commit();

            return [
                'movement_id'              => $movementId,
                'receipt_id'               => $receiptId,
                'entity_kind'              => $kind,
                'case_number'              => $caseLabel,
                'temporary_case_number'    => $tempNo,
                'permanent_case_number'    => $permNo,
                'item_reference'           => $itemRef,
                'received_by'              => $actor['full_name'] . ' (' . $actor['username'] . ')',
                'received_scope'           => $actor['scope_label'],
                'received_at_ist'          => CustodyService::formatKolkata((string) $recRow['received_at']),
                'movement_status'          => 'RECEIVED',
                'physical_presence_status' => $presenceStatus ?? null,
                'reinsertion_status'       => $reinsertionStatus ?? null,
            ];
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ((string) $e->getCode() === '23505') {
                AuditService::log(
                    $pdo,
                    $actor['user_id'],
                    'DISPATCH_RECEIPT',
                    'DUPLICATE_RECEIPT_REJECTED',
                    'movement_receipts',
                    QrCodeService::maskTokenForAudit($token),
                    null,
                    ['scope' => $actor['scope_label'], 'sqlstate' => '23505', 'result' => 'DENIED'],
                    $ip
                );
                throw new RuntimeException('Duplicate receipt prevented: this movement has already been acknowledged.');
            }
            throw $e;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($denialAudit !== null) {
                AuditService::log(
                    $pdo,
                    $actor['user_id'],
                    'DISPATCH_RECEIPT',
                    $denialAudit['action'],
                    $denialAudit['table'],
                    $denialAudit['id'],
                    null,
                    $denialAudit['after'],
                    $ip
                );
            }
            throw $e;
        }
    }

    /**
     * Scoped paginated movement queue / ledger list.
     * $listType: 'incoming' | 'dispatched' | 'history'
     *
     * @param array<string, mixed> $authUser
     * @param array<string, mixed> $filters
     * @return array{rows: array<int, array<string, mixed>>, total: int, page: int, per_page: int, total_pages: int}
     */
    public static function listMovementsForUser(
        PDO $pdo,
        array $authUser,
        string $listType,
        array $filters = [],
        int $page = 1,
        int $perPage = 15
    ): array {
        $ctx = CustodyService::assertMonitoringContext($authUser);
        $role = (string) $ctx['role_code'];

        $where = [];
        $params = [];

        // Queue type constraint
        if ($listType === 'incoming') {
            $where[] = "m.destination_type = 'INTERNAL'";
            $where[] = "m.movement_status_code = 'IN_TRANSIT'";
        }

        // Strict organisational isolation
        if ($role === 'COURT_ADMIN') {
            $cid = (int) $ctx['court_id'];
            if ($listType === 'incoming') {
                $where[] = 'm.destination_court_id = :scope_cid';
                $params[':scope_cid'] = $cid;
            } elseif ($listType === 'dispatched') {
                $where[] = 'm.source_court_id = :scope_cid';
                $params[':scope_cid'] = $cid;
            } else {
                $where[] = '(m.source_court_id = :scope_cid1 OR m.destination_court_id = :scope_cid2)';
                $params[':scope_cid1'] = $cid;
                $params[':scope_cid2'] = $cid;
            }
        } elseif ($role === 'COMMON_FILING_STAFF' || $role === 'SECTION_STAFF') {
            $sid = (int) $ctx['section_id'];
            if ($listType === 'incoming') {
                $where[] = 'm.destination_section_id = :scope_sid';
                $params[':scope_sid'] = $sid;
            } elseif ($listType === 'dispatched') {
                $where[] = 'm.source_section_id = :scope_sid';
                $params[':scope_sid'] = $sid;
            } else {
                $where[] = '(m.source_section_id = :scope_sid1 OR m.destination_section_id = :scope_sid2)';
                $params[':scope_sid1'] = $sid;
                $params[':scope_sid2'] = $sid;
            }
        } elseif ($role === 'TABLE_STAFF') {
            $sid = (int) $ctx['section_id'];
            $tid = (int) $ctx['table_id'];
            if ($listType === 'incoming') {
                $where[] = 'm.destination_section_id = :scope_sid AND m.destination_table_id = :scope_tid';
                $params[':scope_sid'] = $sid;
                $params[':scope_tid'] = $tid;
            } elseif ($listType === 'dispatched') {
                $where[] = 'm.source_section_id = :scope_sid AND m.source_table_id = :scope_tid';
                $params[':scope_sid'] = $sid;
                $params[':scope_tid'] = $tid;
            } else {
                $where[] = '((m.source_section_id = :scope_sid1 AND m.source_table_id = :scope_tid1) OR (m.destination_section_id = :scope_sid2 AND m.destination_table_id = :scope_tid2))';
                $params[':scope_sid1'] = $sid;
                $params[':scope_tid1'] = $tid;
                $params[':scope_sid2'] = $sid;
                $params[':scope_tid2'] = $tid;
            }
        }

        // Optional filters (search, item_type, status)
        $search = Validator::cleanString((string) ($filters['search'] ?? ''), 100);
        if ($search !== '') {
            $where[] = "(
                COALESCE(c_b.temporary_case_number, c_d.temporary_case_number, '') ILIKE :search
                OR COALESCE(c_b.permanent_case_number, c_d.permanent_case_number, '') ILIKE :search
                OR COALESCE(cb.bundle_reference_number, '') ILIKE :search
                OR COALESCE(d.document_title, '') ILIKE :search
                OR COALESCE(m.other_destination_text, '') ILIKE :search
            )";
            $params[':search'] = '%' . $search . '%';
        }

        $itemType = strtoupper(Validator::cleanString((string) ($filters['item_type'] ?? ''), 20));
        if (in_array($itemType, ['CASE_BUNDLE', 'DOCUMENT'], true)) {
            $where[] = 'te.entity_kind = :ekind';
            $params[':ekind'] = $itemType;
        }

        $status = strtoupper(Validator::cleanString((string) ($filters['status'] ?? ''), 30));
        if ($status !== '' && $listType !== 'incoming') {
            $where[] = 'm.movement_status_code = :mstatus';
            $params[':mstatus'] = $status;
        }

        $whereSql = count($where) > 0 ? ('WHERE ' . implode(' AND ', $where)) : '';

        $fromJoins = "FROM movements m
                      JOIN tracked_entities te ON te.tracked_entity_id = m.tracked_entity_id
                      JOIN movement_purposes mp ON mp.purpose_id = m.purpose_id
                      LEFT JOIN case_bundles cb ON cb.tracked_entity_id = m.tracked_entity_id
                      LEFT JOIN cases c_b ON c_b.case_id = cb.case_id
                      LEFT JOIN documents d ON d.tracked_entity_id = m.tracked_entity_id
                      LEFT JOIN case_bundles cb_d ON cb_d.bundle_id = d.bundle_id
                      LEFT JOIN cases c_d ON c_d.case_id = d.case_id";

        $countStmt = $pdo->prepare("SELECT COUNT(*) $fromJoins $whereSql");
        foreach ($params as $k => $v) {
            $countStmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $countStmt->execute();
        $total = (int) $countStmt->fetchColumn();

        $perPage = max(5, min(100, $perPage));
        $totalPages = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($page, $totalPages));
        $offset = ($page - 1) * $perPage;

        $stmt = $pdo->prepare(
            "SELECT m.movement_id, m.tracked_entity_id, te.entity_kind, m.movement_status_code,
                    m.destination_type, m.other_destination_text, m.dispatched_at, m.dispatch_remarks,
                    mp.purpose_name,
                    COALESCE(c_b.temporary_case_number, c_d.temporary_case_number) AS temporary_case_number,
                    COALESCE(c_b.permanent_case_number, c_d.permanent_case_number) AS permanent_case_number,
                    COALESCE(cb.bundle_reference_number, cb_d.bundle_reference_number) AS bundle_reference_number,
                    d.document_id, d.document_title,
                    sc.court_name AS source_court_name, ss.section_name AS source_section_name, stbl.table_name AS source_table_name,
                    ds.full_name AS dispatching_staff_name, du.username AS dispatched_by_username,
                    dc.court_name AS destination_court_name, dsec.section_name AS destination_section_name, dtbl.table_name AS destination_table_name,
                    mr.receipt_id, mr.received_at,
                    rc.court_name AS receiving_court_name, rsec.section_name AS receiving_section_name, rtbl.table_name AS receiving_table_name,
                    rs.full_name AS receiving_staff_name, ru.username AS received_by_username
             $fromJoins
             LEFT JOIN courts sc ON sc.court_id = m.source_court_id
             JOIN sections ss ON ss.section_id = m.source_section_id
             LEFT JOIN section_tables stbl ON stbl.table_id = m.source_table_id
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
             $whereSql
             ORDER BY m.dispatched_at DESC, m.movement_id DESC
             LIMIT :lim OFFSET :off"
        );
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->bindValue(':lim', $perPage, PDO::PARAM_INT);
        $stmt->bindValue(':off', $offset, PDO::PARAM_INT);
        $stmt->execute();

        $rows = $stmt->fetchAll();
        foreach ($rows as &$r) {
            $r['item_reference'] = ($r['entity_kind'] === 'DOCUMENT')
                ? QrCodeService::documentReferenceForId((int) $r['document_id'])
                : (string) $r['bundle_reference_number'];
            $r['display_case_number'] = !empty($r['permanent_case_number'])
                ? (string) $r['permanent_case_number']
                : (string) $r['temporary_case_number'];
            $r['source_label'] = QrScannerService::buildLocationLabel($r['source_court_name'] ?? null, (string) $r['source_section_name'], $r['source_table_name'] ?? null);
            $r['destination_label'] = ($r['destination_type'] === 'OTHER')
                ? WorkflowValidationService::formatOtherDestinationLabel($r['other_destination_text'] ?? null)
                : QrScannerService::buildLocationLabel($r['destination_court_name'] ?? null, (string) ($r['destination_section_name'] ?? ''), $r['destination_table_name'] ?? null);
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
     * Scoped single movement detail view.
     *
     * @param array<string, mixed> $authUser
     * @return array<string, mixed>|null
     */
    public static function getAuthorizedMovementDetails(PDO $pdo, array $authUser, int $movementId): ?array
    {
        $ctx = CustodyService::assertMonitoringContext($authUser);

        $stmt = $pdo->prepare(
            "SELECT m.*, te.entity_kind, mp.purpose_code, mp.purpose_name,
                    ms.status_name AS movement_status_name,
                    COALESCE(c_b.case_id, c_d.case_id) AS case_id,
                    COALESCE(c_b.temporary_case_number, c_d.temporary_case_number) AS temporary_case_number,
                    COALESCE(c_b.permanent_case_number, c_d.permanent_case_number) AS permanent_case_number,
                    COALESCE(c_b.case_type, c_d.case_type) AS case_type,
                    COALESCE(c_b.case_title, c_d.case_title) AS case_title,
                    COALESCE(cb.bundle_id, cb_d.bundle_id) AS bundle_id,
                    COALESCE(cb.bundle_reference_number, cb_d.bundle_reference_number) AS bundle_reference_number,
                    COALESCE(cb.scrutiny_status, cb_d.scrutiny_status, 'NOT_APPLICABLE') AS scrutiny_status,
                    COALESCE(c_b.verified_at, c_d.verified_at) AS scrutiny_verified_at,
                    COALESCE(cb.current_section_id, d.current_section_id) AS item_custody_section_id,
                    COALESCE(cb.current_table_id, d.current_table_id) AS item_custody_table_id,
                    COALESCE(cb.current_movement_status, d.current_movement_status) AS item_current_status,
                    COALESCE(cb.last_verified_at, d.last_verified_at) AS item_last_verified_at,
                    d.document_id, d.document_title, d.page_count, d.physical_presence_status,
                    dt.type_name AS document_type_name,
                    sc.court_name AS source_court_name, ss.section_name AS source_section_name, stbl.table_name AS source_table_name,
                    ds.full_name AS dispatching_staff_name, du.username AS dispatched_by_username,
                    dc.court_name AS destination_court_name, dsec.section_name AS destination_section_name, dtbl.table_name AS destination_table_name,
                    mr.receipt_id, mr.received_at, mr.condition_notes,
                    rc.court_name AS receiving_court_name, rsec.section_name AS receiving_section_name, rtbl.table_name AS receiving_table_name,
                    rs.full_name AS receiving_staff_name, ru.username AS received_by_username,
                    cust_c.court_name AS custody_court_name, cust_s.section_name AS custody_section_name, cust_t.table_name AS custody_table_name
             FROM movements m
             JOIN tracked_entities te ON te.tracked_entity_id = m.tracked_entity_id
             JOIN movement_purposes mp ON mp.purpose_id = m.purpose_id
             JOIN movement_statuses ms ON ms.status_code = m.movement_status_code
             LEFT JOIN case_bundles cb ON cb.tracked_entity_id = m.tracked_entity_id
             LEFT JOIN cases c_b ON c_b.case_id = cb.case_id
             LEFT JOIN documents d ON d.tracked_entity_id = m.tracked_entity_id
             LEFT JOIN document_types dt ON dt.document_type_id = d.document_type_id
             LEFT JOIN case_bundles cb_d ON cb_d.bundle_id = d.bundle_id
             LEFT JOIN cases c_d ON c_d.case_id = d.case_id
             LEFT JOIN courts sc ON sc.court_id = m.source_court_id
             JOIN sections ss ON ss.section_id = m.source_section_id
             LEFT JOIN section_tables stbl ON stbl.table_id = m.source_table_id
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
             LEFT JOIN sections cust_s ON cust_s.section_id = COALESCE(cb.current_section_id, d.current_section_id)
             LEFT JOIN courts cust_c ON cust_c.court_id = cust_s.court_id
             LEFT JOIN section_tables cust_t ON cust_t.table_id = COALESCE(cb.current_table_id, d.current_table_id)
             WHERE m.movement_id = :mid
             LIMIT 1"
        );
        $stmt->execute([':mid' => $movementId]);
        $row = $stmt->fetch();
        if ($row === false) {
            return null;
        }

        $role = (string) $ctx['role_code'];
        if ($role === 'COURT_ADMIN') {
            $cid = (int) $ctx['court_id'];
            if ((int) ($row['source_court_id'] ?? 0) !== $cid && (int) ($row['destination_court_id'] ?? 0) !== $cid) {
                return null;
            }
        } elseif ($role === 'COMMON_FILING_STAFF' || $role === 'SECTION_STAFF') {
            $sid = (int) $ctx['section_id'];
            if ((int) $row['source_section_id'] !== $sid && (int) ($row['destination_section_id'] ?? 0) !== $sid) {
                return null;
            }
        } elseif ($role === 'TABLE_STAFF') {
            $sid = (int) $ctx['section_id'];
            $tid = (int) $ctx['table_id'];
            $isSrc = ((int) $row['source_section_id'] === $sid && (int) ($row['source_table_id'] ?? 0) === $tid);
            $isDst = ((int) ($row['destination_section_id'] ?? 0) === $sid && (int) ($row['destination_table_id'] ?? 0) === $tid);
            if (!$isSrc && !$isDst) {
                return null;
            }
        }

        $snapshotDocs = [];
        if ((string) $row['entity_kind'] === 'CASE_BUNDLE') {
            $sStmt = $pdo->prepare(
                "SELECT mbd.document_id, mbd.presence_at_dispatch, d.document_title, dt.type_name
                 FROM movement_bundle_documents mbd
                 JOIN documents d ON d.document_id = mbd.document_id
                 JOIN document_types dt ON dt.document_type_id = d.document_type_id
                 WHERE mbd.movement_id = :mid
                 ORDER BY d.bundle_order_index ASC"
            );
            $sStmt->execute([':mid' => $movementId]);
            $snapshotDocs = $sStmt->fetchAll();
            foreach ($snapshotDocs as &$sd) {
                $sd['document_reference'] = QrCodeService::documentReferenceForId((int) $sd['document_id']);
            }
            unset($sd);
        }

        $row['snapshot_documents'] = $snapshotDocs;
        $row['item_reference'] = ($row['entity_kind'] === 'DOCUMENT')
            ? QrCodeService::documentReferenceForId((int) $row['document_id'])
            : (string) $row['bundle_reference_number'];
        $row['display_case_number'] = !empty($row['permanent_case_number'])
            ? (string) $row['permanent_case_number']
            : (string) $row['temporary_case_number'];
        $row['source_label'] = QrScannerService::buildLocationLabel($row['source_court_name'] ?? null, (string) $row['source_section_name'], $row['source_table_name'] ?? null);
        $row['destination_label'] = ($row['destination_type'] === 'OTHER')
            ? WorkflowValidationService::formatOtherDestinationLabel($row['other_destination_text'] ?? null)
            : QrScannerService::buildLocationLabel($row['destination_court_name'] ?? null, (string) ($row['destination_section_name'] ?? ''), $row['destination_table_name'] ?? null);
        $row['custody_label'] = QrScannerService::buildLocationLabel($row['custody_court_name'] ?? null, (string) ($row['custody_section_name'] ?? 'Unassigned'), $row['custody_table_name'] ?? null);

        return $row;
    }
}

<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Authenticated QR Resolution & Scoped Payload Service
 * Resolves opaque JT1-<40 hex> QR identities cleanly without public exposure,
 * client-trust bypasses, or confidential party leaks.
 */

if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(403);
    exit('Access denied.');
}

require_once __DIR__ . '/QrCodeService.php';
require_once __DIR__ . '/CaseRegistrationService.php';
require_once __DIR__ . '/CustodyService.php';
require_once __DIR__ . '/WorkflowValidationService.php';
require_once __DIR__ . '/SealingService.php';
require_once __DIR__ . '/ScrutinyService.php';
require_once __DIR__ . '/BenchClerkService.php';

final class QrScannerService
{
    public const TOKEN_REGEX = '/^JT1-[0-9A-F]{40}$/';

    public static function normalizeAndValidateToken(string $rawToken): string
    {
        $token = strtoupper(trim($rawToken));
        if (preg_match(self::TOKEN_REGEX, $token) !== 1) {
            throw new InvalidArgumentException('Invalid QR code format. Scan an official JUDICIAL TRACK QR label.');
        }
        return $token;
    }

    /**
     * Resolve an opaque QR token strictly on behalf of an authenticated staff member.
     *
     * @param array<string, mixed> $authUser
     * @return array<string, mixed>
     */
    public static function resolveScannedQr(
        PDO $pdo,
        array $authUser,
        string $rawToken,
        string $mode = 'lookup',
        ?string $ip = null
    ): array {
        $mode = strtolower(trim($mode));
        if (!in_array($mode, ['dispatch', 'receive', 'lookup'], true)) {
            throw new InvalidArgumentException('Unsupported QR lookup mode.');
        }

        if ($mode === 'dispatch') {
            $actor = CustodyService::assertOperationalActor($pdo, $authUser, 'MOVEMENT_DISPATCH');
        } elseif ($mode === 'receive') {
            $actor = CustodyService::assertOperationalActor($pdo, $authUser, 'MOVEMENT_RECEIVE');
        } else {
            $actor = CustodyService::assertMonitoringContext($authUser);
        }

        try {
            $token = self::normalizeAndValidateToken($rawToken);
        } catch (InvalidArgumentException $e) {
            AuditService::log(
                $pdo,
                (int) $authUser['user_id'],
                'QR_IDENTITY',
                'QR_LOOKUP_DENIED',
                'qr_codes',
                'INVALID_FORMAT',
                null,
                ['scope' => $actor['scope_label'], 'mode' => $mode, 'result' => 'DENIED'],
                $ip
            );
            throw $e;
        }

        $qrStmt = $pdo->prepare(
            "SELECT q.qr_id, q.tracked_entity_id, q.qr_status, q.label_affixed, q.issued_at,
                    te.entity_kind
             FROM qr_codes q
             JOIN tracked_entities te ON te.tracked_entity_id = q.tracked_entity_id
             WHERE q.qr_token = :tok
             LIMIT 1"
        );
        $qrStmt->execute([':tok' => $token]);
        $qr = $qrStmt->fetch();

        if (
            $qr === false
            || (string) $qr['qr_status'] !== 'ACTIVE'
            || !in_array((string) $qr['entity_kind'], ['CASE_BUNDLE', 'DOCUMENT'], true)
        ) {
            AuditService::log(
                $pdo,
                (int) $authUser['user_id'],
                'QR_IDENTITY',
                'QR_LOOKUP_DENIED',
                'qr_codes',
                $qr !== false ? (string) $qr['qr_id'] : 'UNKNOWN',
                null,
                [
                    'scope'        => $actor['scope_label'],
                    'mode'         => $mode,
                    'token_suffix' => QrCodeService::maskTokenForAudit($token),
                    'reason'       => $qr === false ? 'NOT_FOUND' : 'INACTIVE_OR_UNSUPPORTED',
                    'result'       => 'DENIED',
                ],
                $ip
            );
            throw new RuntimeException('Unrecognised, inactive, or unsupported QR identity.');
        }

        $teId = (int) $qr['tracked_entity_id'];
        $kind = (string) $qr['entity_kind'];

        $item = self::loadEntityDetails($pdo, $teId, $kind);
        if ($item === null) {
            throw new RuntimeException('Tracked judicial item could not be resolved.');
        }

        // Load current active transit movement if one exists
        $activeMv = self::loadActiveMovementForEntity($pdo, $teId);

        // Enforce strict organisational visibility & operational mode eligibility
        if ($mode === 'dispatch') {
            $inCustody = CustodyService::isEntityWithinActorCustody(
                $actor,
                $item['current_section_id'] !== null ? (int) $item['current_section_id'] : null,
                $item['current_table_id'] !== null ? (int) $item['current_table_id'] : null
            );

            if (!$inCustody) {
                AuditService::log(
                    $pdo,
                    (int) $authUser['user_id'],
                    'DISPATCH_RECEIPT',
                    'UNAUTHORISED_MOVEMENT_DENIED',
                    'tracked_entities',
                    (string) $teId,
                    null,
                    ['scope' => $actor['scope_label'], 'mode' => 'dispatch', 'reason' => 'NOT_IN_CUSTODY', 'result' => 'DENIED'],
                    $ip
                );
                throw new RuntimeException('This item is not within your verified physical custody scope for dispatch.');
            }

            if ($activeMv !== null || in_array((string) $item['current_movement_status'], ['IN_TRANSIT', 'DISPATCHED_EXTERNAL'], true)) {
                AuditService::log(
                    $pdo,
                    (int) $authUser['user_id'],
                    'DISPATCH_RECEIPT',
                    'DUPLICATE_DISPATCH_REJECTED',
                    'tracked_entities',
                    (string) $teId,
                    null,
                    ['scope' => $actor['scope_label'], 'mode' => 'dispatch', 'reason' => 'ALREADY_IN_TRANSIT', 'result' => 'DENIED'],
                    $ip
                );
                throw new RuntimeException('This item is currently IN TRANSIT and cannot be dispatched again until receipt is acknowledged.');
            }

            if ($kind === 'DOCUMENT' && !empty($item['bundle_in_transit'])) {
                AuditService::log(
                    $pdo,
                    (int) $authUser['user_id'],
                    'DISPATCH_RECEIPT',
                    'DUPLICATE_DISPATCH_REJECTED',
                    'tracked_entities',
                    (string) $teId,
                    null,
                    ['scope' => $actor['scope_label'], 'mode' => 'dispatch', 'reason' => 'PARENT_BUNDLE_IN_TRANSIT', 'result' => 'DENIED'],
                    $ip
                );
                throw new RuntimeException('Cannot dispatch this document individually while its physical case bundle is in transit.');
            }

            if (($actor['section_type_code'] ?? '') === 'SEALING') {
                $sealChk = SealingService::checkBundleSealedForActor($pdo, $actor, $item);
                if (!$sealChk['sealed']) {
                    AuditService::log(
                        $pdo,
                        (int) $authUser['user_id'],
                        'DISPATCH_RECEIPT',
                        'UNSEALED_BUNDLE_DISPATCH_REJECTED',
                        'tracked_entities',
                        (string) $teId,
                        null,
                        [
                            'scope'       => $actor['scope_label'],
                            'mode'        => 'dispatch',
                            'entity_kind' => $kind,
                            'reason'      => 'UNSEALED_BUNDLE',
                            'result'      => 'DENIED',
                        ],
                        $ip
                    );
                    throw new RuntimeException($sealChk['reason']);
                }
            } elseif (($actor['section_type_code'] ?? '') === 'SCRUTINY') {
                if (!class_exists('CourtTransferService', false)) {
                    require_once __DIR__ . '/CourtTransferService.php';
                }
                $activeTrForScrut = ($kind === 'CASE_BUNDLE' && !empty($item['bundle_id']))
                    ? CourtTransferService::getActiveTransferForBundle($pdo, (int) $item['bundle_id'])
                    : null;
                if ($activeTrForScrut === null) {
                    $scrutChk = ScrutinyService::checkBundleVerifiedForScrutinyDispatch($pdo, $actor, $item);
                    if (!$scrutChk['verified']) {
                        AuditService::log(
                            $pdo,
                            (int) $authUser['user_id'],
                            'DISPATCH_RECEIPT',
                            'INCOMPLETE_SCRUTINY_DISPATCH_REJECTED',
                            'tracked_entities',
                            (string) $teId,
                            null,
                            [
                                'scope'       => $actor['scope_label'],
                                'mode'        => 'dispatch',
                                'entity_kind' => $kind,
                                'reason'      => 'INCOMPLETE_SCRUTINY',
                                'result'      => 'DENIED',
                            ],
                            $ip
                        );
                        throw new RuntimeException($scrutChk['reason']);
                    }
                }
            } elseif (($actor['section_type_code'] ?? '') === 'BENCH_CLERK' && $kind === 'CASE_BUNDLE') {
                $benchChk = BenchClerkService::checkBundleEligibleForBenchDispatch($pdo, $actor, $item);
                if (!$benchChk['eligible']) {
                    AuditService::log(
                        $pdo,
                        (int) $authUser['user_id'],
                        'DISPATCH_RECEIPT',
                        'BENCH_CLERK_ACCESS_DENIED',
                        'tracked_entities',
                        (string) $teId,
                        null,
                        [
                            'scope'       => $actor['scope_label'],
                            'mode'        => 'dispatch',
                            'entity_kind' => $kind,
                            'reason'      => $benchChk['reason'],
                            'result'      => 'DENIED',
                        ],
                        $ip
                    );
                    throw new RuntimeException($benchChk['reason']);
                }
            } elseif (($actor['section_type_code'] ?? '') === 'BENCH_CLERK' && $kind === 'DOCUMENT') {
                if (!class_exists('CopyDocumentService', false)) {
                    require_once __DIR__ . '/CopyDocumentService.php';
                }
                $docChk = CopyDocumentService::checkDocumentEligibleForBenchDispatch($pdo, $actor, $item);
                if (!$docChk['eligible']) {
                    AuditService::log(
                        $pdo,
                        (int) $authUser['user_id'],
                        'DISPATCH_RECEIPT',
                        'UNAUTHORISED_DOCUMENT_MOVEMENT_DENIED',
                        'tracked_entities',
                        (string) $teId,
                        null,
                        [
                            'scope'       => $actor['scope_label'],
                            'mode'        => 'dispatch',
                            'entity_kind' => $kind,
                            'reason'      => $docChk['reason'],
                            'result'      => 'DENIED',
                        ],
                        $ip
                    );
                    throw new RuntimeException($docChk['reason']);
                }
            } elseif (in_array((string) ($actor['section_type_code'] ?? ''), ['STENO', 'RECORD_SECTION', 'STORE_ROOM'], true) && $kind === 'DOCUMENT') {
                $actType = ($actor['section_type_code'] ?? '') === 'STENO' ? 'UNAUTHORISED_STENO_MOVEMENT_DENIED' : 'UNAUTHORISED_STORAGE_ACCESS_DENIED';
                AuditService::log(
                    $pdo,
                    (int) $authUser['user_id'],
                    'DISPATCH_RECEIPT',
                    $actType,
                    'tracked_entities',
                    (string) $teId,
                    null,
                    [
                        'scope'       => $actor['scope_label'],
                        'mode'        => 'dispatch',
                        'entity_kind' => $kind,
                        'reason'      => 'BUNDLE_ONLY_SECTION',
                        'result'      => 'DENIED',
                    ],
                    $ip
                );
                throw new RuntimeException('This section tracks full physical case bundles only. Individual document QR movement is not authorised.');
            }

            $destOptions = WorkflowValidationService::getDispatchDestinationOptions($pdo, $actor, $item);
        } elseif ($mode === 'receive') {
            if ($activeMv === null || !CustodyService::isMovementAddressedToActor($actor, $activeMv)) {
                AuditService::log(
                    $pdo,
                    (int) $authUser['user_id'],
                    'DISPATCH_RECEIPT',
                    'UNAUTHORISED_MOVEMENT_DENIED',
                    'tracked_entities',
                    (string) $teId,
                    null,
                    [
                        'scope'             => $actor['scope_label'],
                        'mode'              => 'receive',
                        'active_mv_present' => $activeMv !== null,
                        'result'            => 'DENIED',
                    ],
                    $ip
                );
                throw new RuntimeException(
                    $activeMv === null
                        ? 'No active IN TRANSIT dispatch exists to acknowledge for this QR code.'
                        : 'This incoming dispatch is not addressed to your authorised court, section, or physical work table.'
                );
            }
            if (($actor['section_type_code'] ?? '') === 'STENO' && $kind === 'DOCUMENT') {
                AuditService::log(
                    $pdo,
                    (int) $authUser['user_id'],
                    'DISPATCH_RECEIPT',
                    'UNAUTHORISED_STENO_MOVEMENT_DENIED',
                    'tracked_entities',
                    (string) $teId,
                    null,
                    [
                        'scope'       => $actor['scope_label'],
                        'mode'        => 'receive',
                        'entity_kind' => $kind,
                        'reason'      => 'STENO_BUNDLE_ONLY',
                        'result'      => 'DENIED',
                    ],
                    $ip
                );
                throw new RuntimeException('Steno Section tracks physical case bundles only. Individual document QR receipt is not authorised for Steno Section.');
            }
            if (($actor['section_type_code'] ?? '') === 'BENCH_CLERK' && $kind === 'CASE_BUNDLE') {
                $bRecChk = BenchClerkService::validateBenchClerkReceiptEligibility($pdo, $actor, $item, $activeMv);
                if (!$bRecChk['ok']) {
                    AuditService::log(
                        $pdo,
                        (int) $authUser['user_id'],
                        'DISPATCH_RECEIPT',
                        $bRecChk['is_return'] ? 'UNAUTHORISED_RETURN_REJECTED' : 'BENCH_CLERK_ACCESS_DENIED',
                        'tracked_entities',
                        (string) $teId,
                        null,
                        [
                            'scope'  => $actor['scope_label'],
                            'mode'   => 'receive',
                            'reason' => $bRecChk['reason'],
                            'result' => 'DENIED',
                        ],
                        $ip
                    );
                    throw new RuntimeException($bRecChk['reason']);
                }
            }
            $destOptions = null;
        } else {
            // 'lookup' scope validation (never reveal unrelated judicial records across courts/sections)
            $canSee = self::isEntityVisibleToMonitoringUser($actor, $item, $activeMv);
            if (!$canSee) {
                AuditService::log(
                    $pdo,
                    (int) $authUser['user_id'],
                    'QR_IDENTITY',
                    'QR_LOOKUP_DENIED',
                    'tracked_entities',
                    (string) $teId,
                    null,
                    ['scope' => $actor['scope_label'], 'mode' => 'lookup', 'result' => 'DENIED'],
                    $ip
                );
                throw new RuntimeException('Access denied: this QR identity belongs outside your authorised judicial scope.');
            }
            $destOptions = null;
        }

        // Physical document snapshot count if CASE_BUNDLE; reinsertion context if BENCH_CLERK receiving returning DOCUMENT
        $presentDocsCount = null;
        $detachedDocsCount = null;
        $pendingReinsertionDocsCount = null;
        $reinsertionContext = null;
        if ($kind === 'CASE_BUNDLE') {
            $cntStmt = $pdo->prepare(
                "SELECT
                    COUNT(*) FILTER (WHERE physical_presence_status IN ('IN_BUNDLE', 'RETURNED_TO_BUNDLE')) AS present_cnt,
                    COUNT(*) FILTER (WHERE physical_presence_status IN ('DETACHED_IN_TRANSIT', 'DETACHED_AT_SECTION')) AS detached_cnt,
                    COUNT(*) FILTER (WHERE physical_presence_status = 'RETURNED_PENDING_REINSERTION') AS pending_reins_cnt
                 FROM documents
                 WHERE bundle_id = :bid"
            );
            $cntStmt->execute([':bid' => (int) $item['bundle_id']]);
            $cntRow = $cntStmt->fetch() ?: [];
            $presentDocsCount = (int) ($cntRow['present_cnt'] ?? 0);
            $detachedDocsCount = (int) ($cntRow['detached_cnt'] ?? 0);
            $pendingReinsertionDocsCount = (int) ($cntRow['pending_reins_cnt'] ?? 0);
        } elseif ($mode === 'receive' && $kind === 'DOCUMENT' && $activeMv !== null) {
            if (!class_exists('CopyDocumentService', false)) {
                require_once __DIR__ . '/CopyDocumentService.php';
            }
            $reinsertionContext = CopyDocumentService::getReinsertionContextForReceive($pdo, $actor, $item, $activeMv);
        }

        $activeTransferSummary = null;
        if ($kind === 'CASE_BUNDLE' && !empty($item['bundle_id'])) {
            if (!class_exists('CourtTransferService', false)) {
                require_once __DIR__ . '/CourtTransferService.php';
            }
            $trRow = CourtTransferService::getActiveTransferForBundle($pdo, (int) $item['bundle_id']);
            if ($trRow !== null) {
                $activeTransferSummary = [
                    'transfer_id'           => (int) $trRow['transfer_id'],
                    'transfer_reference'    => $trRow['transfer_reference'],
                    'transfer_status'       => (string) $trRow['transfer_status'],
                    'transfer_status_label' => CourtTransferService::statusLabel((string) $trRow['transfer_status']),
                    'from_court_id'         => (int) $trRow['from_court_id'],
                    'to_court_id'           => $trRow['to_court_id'] !== null ? (int) $trRow['to_court_id'] : null,
                    'transfer_reason'       => $trRow['transfer_reason'],
                ];
            }
        }

        return [
            'qr_id'                          => (int) $qr['qr_id'],
            'qr_token'                       => $token,
            'entity_kind'                    => $kind,
            'tracked_entity_id'              => $teId,
            'label_affixed'                  => !empty($qr['label_affixed']) && $qr['label_affixed'] !== 'f',
            'item'                           => $item,
            'present_docs_count'             => $presentDocsCount,
            'detached_docs_count'            => $detachedDocsCount,
            'pending_reinsertion_docs_count' => $pendingReinsertionDocsCount,
            'reinsertion_context'            => $reinsertionContext,
            'active_transfer'                => $activeTransferSummary,
            'active_movement'                => $activeMv,
            'destination_options'            => $destOptions,
            'actor'                          => $actor,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function loadEntityDetails(PDO $pdo, int $teId, string $kind): ?array
    {
        if ($kind === 'CASE_BUNDLE') {
            $stmt = $pdo->prepare(
                "SELECT c.case_id, c.temporary_case_number, c.permanent_case_number, c.case_type, c.case_title,
                        c.original_court_id, c.current_court_id, c.intended_sealing_section_id, c.registered_section_id,
                        c.responsible_bench_section_id, c.responsible_bench_table_id,
                        bsec.section_name AS responsible_bench_section_name, btbl.table_name AS responsible_bench_table_name,
                        rc.court_name AS responsible_court_name, rc.court_code AS responsible_court_code,
                        seal.section_name AS intended_sealing_name,
                        cb.bundle_id, cb.tracked_entity_id, cb.tracked_entity_id AS bundle_tracked_entity_id,
                        cb.bundle_reference_number, cb.current_section_id, cb.current_table_id,
                        cb.current_custodian_staff_id, cb.current_movement_status, cb.last_verified_at,
                        cb.sealing_status, cb.latest_sealing_record_id,
                        cb.scrutiny_status, cb.latest_scrutiny_record_id,
                        bsr.sealed_at, seal_st.full_name AS sealed_by_name,
                        sr.verified_at AS scrutiny_verified_at, scr_st.full_name AS scrutiny_verified_by_name,
                        cs.court_id AS custody_court_id, cs.court_name AS custody_court_name,
                        sec.section_name AS custody_section_name, tbl.table_name AS custody_table_name,
                        st.full_name AS custodian_full_name,
                        (SELECT COUNT(*) FROM documents d WHERE d.bundle_id = cb.bundle_id) AS document_count
                 FROM case_bundles cb
                 JOIN cases c ON c.case_id = cb.case_id
                 JOIN courts rc ON rc.court_id = cb.responsible_court_id
                 LEFT JOIN sections bsec ON bsec.section_id = c.responsible_bench_section_id
                 LEFT JOIN section_tables btbl ON btbl.table_id = c.responsible_bench_table_id
                 LEFT JOIN sections seal ON seal.section_id = c.intended_sealing_section_id
                 LEFT JOIN bundle_sealing_records bsr ON bsr.sealing_record_id = cb.latest_sealing_record_id
                 LEFT JOIN staff seal_st ON seal_st.staff_id = bsr.sealed_by_staff_id
                 LEFT JOIN scrutiny_records sr ON sr.scrutiny_record_id = cb.latest_scrutiny_record_id
                 LEFT JOIN staff scr_st ON scr_st.staff_id = sr.verified_by_staff_id
                 LEFT JOIN sections sec ON sec.section_id = cb.current_section_id
                 LEFT JOIN courts cs ON cs.court_id = sec.court_id
                 LEFT JOIN section_tables tbl ON tbl.table_id = cb.current_table_id
                 LEFT JOIN staff st ON st.staff_id = cb.current_custodian_staff_id
                 WHERE cb.tracked_entity_id = :teid
                 LIMIT 1"
            );
            $stmt->execute([':teid' => $teId]);
            $row = $stmt->fetch();
            if ($row === false) {
                return null;
            }
            $row['entity_kind'] = 'CASE_BUNDLE';
            $row['display_case_number'] = !empty($row['permanent_case_number'])
                ? (string) $row['permanent_case_number']
                : (string) $row['temporary_case_number'];
            $row['case_type_label'] = CaseRegistrationService::SUPPORTED_CASE_TYPES[$row['case_type']] ?? (string) $row['case_type'];
            $row['custody_label'] = self::buildCustodyLabel($row);
            $row['last_verified_at_ist'] = CustodyService::formatKolkata($row['last_verified_at'] ?? null);
            $row['sealed_at_ist'] = !empty($row['sealed_at']) ? CustodyService::formatKolkata((string) $row['sealed_at']) : null;
            $row['sealing_status_label'] = match ((string) ($row['sealing_status'] ?? 'NOT_APPLICABLE')) {
                'SEALED'          => 'Sealed' . (!empty($row['sealed_at_ist']) ? ' (' . $row['sealed_at_ist'] . ')' : ''),
                'PENDING_SEALING' => 'Pending Sealing',
                default           => 'Not Applicable',
            };
            $row['scrutiny_verified_at_ist'] = !empty($row['scrutiny_verified_at']) ? CustodyService::formatKolkata((string) $row['scrutiny_verified_at']) : null;
            $row['scrutiny_status_label'] = match ((string) ($row['scrutiny_status'] ?? 'NOT_APPLICABLE')) {
                'VERIFIED'             => 'Verified' . (!empty($row['scrutiny_verified_at_ist']) ? ' (' . $row['scrutiny_verified_at_ist'] . ')' : ''),
                'DISCREPANCY_RECORDED' => 'Discrepancy Recorded',
                'PENDING_SCRUTINY'     => 'Pending Scrutiny',
                default                => 'Not Applicable',
            };
            $row['responsible_bench_label'] = !empty($row['responsible_bench_section_name'])
                ? self::buildLocationLabel((string) $row['responsible_court_name'], (string) $row['responsible_bench_section_name'], $row['responsible_bench_table_name'] ?? null)
                : null;
            return $row;
        }

        $stmt = $pdo->prepare(
            "SELECT d.document_id, d.case_id, d.bundle_id, d.document_title, d.page_count, d.bundle_order_index,
                    d.physical_presence_status, d.current_section_id, d.current_table_id, d.current_custodian_staff_id,
                    d.current_movement_status, d.last_verified_at,
                    dt.type_code, dt.type_name AS document_type_name,
                    c.temporary_case_number, c.permanent_case_number, c.case_type, c.case_title,
                    c.original_court_id, c.current_court_id, c.intended_sealing_section_id, c.registered_section_id,
                    c.responsible_bench_section_id, c.responsible_bench_table_id,
                    rc.court_name AS responsible_court_name, rc.court_code AS responsible_court_code,
                    seal.section_name AS intended_sealing_name,
                    cb.bundle_reference_number,
                    cb.tracked_entity_id AS bundle_tracked_entity_id,
                    cb.sealing_status, cb.latest_sealing_record_id,
                    cb.scrutiny_status, cb.latest_scrutiny_record_id,
                    (cb.current_movement_status IN ('IN_TRANSIT', 'DISPATCHED_EXTERNAL')) AS bundle_in_transit,
                    cs.court_id AS custody_court_id, cs.court_name AS custody_court_name,
                    sec.section_name AS custody_section_name, tbl.table_name AS custody_table_name,
                    st.full_name AS custodian_full_name
             FROM documents d
             JOIN document_types dt ON dt.document_type_id = d.document_type_id
             JOIN case_bundles cb ON cb.bundle_id = d.bundle_id
             JOIN cases c ON c.case_id = d.case_id
             JOIN courts rc ON rc.court_id = cb.responsible_court_id
             LEFT JOIN sections seal ON seal.section_id = c.intended_sealing_section_id
             LEFT JOIN sections sec ON sec.section_id = d.current_section_id
             LEFT JOIN courts cs ON cs.court_id = sec.court_id
             LEFT JOIN section_tables tbl ON tbl.table_id = d.current_table_id
             LEFT JOIN staff st ON st.staff_id = d.current_custodian_staff_id
             WHERE d.tracked_entity_id = :teid
             LIMIT 1"
        );
        $stmt->execute([':teid' => $teId]);
        $row = $stmt->fetch();
        if ($row === false) {
            return null;
        }
        $row['entity_kind'] = 'DOCUMENT';
        $row['document_reference'] = QrCodeService::documentReferenceForId((int) $row['document_id']);
        $row['display_case_number'] = !empty($row['permanent_case_number'])
            ? (string) $row['permanent_case_number']
            : (string) $row['temporary_case_number'];
        $row['case_type_label'] = CaseRegistrationService::SUPPORTED_CASE_TYPES[$row['case_type']] ?? (string) $row['case_type'];
        $row['bundle_in_transit'] = !empty($row['bundle_in_transit']) && $row['bundle_in_transit'] !== 'f';
        $row['custody_label'] = self::buildCustodyLabel($row);
        $row['last_verified_at_ist'] = CustodyService::formatKolkata($row['last_verified_at'] ?? null);
        return $row;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function loadActiveMovementForEntity(PDO $pdo, int $teId): ?array
    {
        $stmt = $pdo->prepare(
            "SELECT m.*, mp.purpose_code, mp.purpose_name,
                    sc.court_name AS source_court_name, ss.section_name AS source_section_name, st.table_name AS source_table_name,
                    ds.full_name AS dispatching_staff_name, du.username AS dispatched_by_username,
                    dc.court_name AS destination_court_name, dsec.section_name AS destination_section_name, dtbl.table_name AS destination_table_name
             FROM movements m
             JOIN movement_purposes mp ON mp.purpose_id = m.purpose_id
             LEFT JOIN courts sc ON sc.court_id = m.source_court_id
             JOIN sections ss ON ss.section_id = m.source_section_id
             LEFT JOIN section_tables st ON st.table_id = m.source_table_id
             JOIN staff ds ON ds.staff_id = m.dispatching_staff_id
             JOIN users du ON du.user_id = m.dispatched_by_user_id
             LEFT JOIN courts dc ON dc.court_id = m.destination_court_id
             LEFT JOIN sections dsec ON dsec.section_id = m.destination_section_id
             LEFT JOIN section_tables dtbl ON dtbl.table_id = m.destination_table_id
             WHERE m.tracked_entity_id = :teid
               AND m.movement_status_code IN ('IN_TRANSIT', 'DISPATCHED_EXTERNAL')
             LIMIT 1"
        );
        $stmt->execute([':teid' => $teId]);
        $row = $stmt->fetch();
        if ($row === false) {
            return null;
        }
        $row['dispatched_at_ist'] = CustodyService::formatKolkata((string) $row['dispatched_at']);
        $row['source_label'] = self::buildLocationLabel($row['source_court_name'] ?? null, (string) $row['source_section_name'], $row['source_table_name'] ?? null);
        $row['destination_label'] = ($row['destination_type'] === 'OTHER')
            ? WorkflowValidationService::formatOtherDestinationLabel($row['other_destination_text'] ?? null)
            : self::buildLocationLabel($row['destination_court_name'] ?? null, (string) ($row['destination_section_name'] ?? ''), $row['destination_table_name'] ?? null);
        return $row;
    }

    /**
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $item
     * @param array<string, mixed>|null $activeMv
     */
    private static function isEntityVisibleToMonitoringUser(array $actor, array $item, ?array $activeMv): bool
    {
        $role = (string) $actor['role_code'];
        if ($role === 'SUPER_ADMIN') {
            return true;
        }
        if ($role === 'COURT_ADMIN') {
            $cid = (int) $actor['court_id'];
            return (int) $item['current_court_id'] === $cid
                || (int) $item['original_court_id'] === $cid
                || ((int) ($item['custody_court_id'] ?? 0) === $cid);
        }
        if (CustodyService::isEntityWithinActorCustody(
            $actor,
            $item['current_section_id'] !== null ? (int) $item['current_section_id'] : null,
            $item['current_table_id'] !== null ? (int) $item['current_table_id'] : null
        )) {
            return true;
        }
        if ($activeMv !== null) {
            if (CustodyService::isMovementAddressedToActor($actor, $activeMv)) {
                return true;
            }
            if ((int) $activeMv['source_section_id'] === (int) $actor['section_id']) {
                return $role !== 'TABLE_STAFF' || (int) ($activeMv['source_table_id'] ?? 0) === (int) $actor['table_id'];
            }
        }
        if ($role === 'COMMON_FILING_STAFF' && (int) ($item['registered_section_id'] ?? 0) === (int) $actor['section_id']) {
            return true;
        }
        return false;
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function buildCustodyLabel(array $row): string
    {
        return self::buildLocationLabel(
            $row['custody_court_name'] ?? null,
            (string) ($row['custody_section_name'] ?? 'Unassigned'),
            $row['custody_table_name'] ?? null
        );
    }

    public static function buildLocationLabel(?string $courtName, string $sectionName, ?string $tableName): string
    {
        return CustodyService::buildLocationLabel($courtName, $sectionName, $tableName);
    }
}

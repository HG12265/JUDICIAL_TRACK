<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Workflow Rules, Dependent Destination Options & Route Validation Service
 * Enforces workflow_rules, court-section-table hierarchy, mandatory checkpoint guards,
 * Common Filing -> Sealing prefill/lock, and mandatory Other destination option.
 */

if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(403);
    exit('Access denied.');
}

final class WorkflowValidationService
{
    /**
     * Strictly enabled workflow routes up through Phase 16.
     * Phase 15 (Miscellaneous) remains ON HOLD and gated.
     *
     * @var array<int, string>
     */
    public const IMPLEMENTED_RULE_CODES = [
        'CF_TO_SEALING',
        'SEALING_TO_SCRUTINY',
        'SCRUTINY_TO_BENCH',
        'BENCH_TO_COURTHALL',
        'COURTHALL_TO_BENCH',
        'BENCH_TO_COPY_DOCUMENT',
        'COPY_DOCUMENT_TO_BENCH',
        'BENCH_TO_STENO',
        'STENO_TO_BENCH',
        'BENCH_TO_SCRUTINY_TRANSFER',
        'SCRUTINY_TO_SCRUTINY_TRANSFER',
        'BENCH_TO_RECORD',
        'BENCH_TO_STORE',
        'RECORD_TO_BENCH',
        'STORE_TO_BENCH',
    ];

    /**
     * Build permitted internal destination options (courts, sections, work tables) and prefill
     * defaults for an operational actor dispatching a scanned CASE_BUNDLE or DOCUMENT.
     *
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $item
     * @return array{
     *     internal_allowed: bool,
     *     internal_blocked_reason: ?string,
     *     prefill_court_id: ?int,
     *     prefill_section_id: ?int,
     *     prefill_table_id: ?int,
     *     courts: array<int, array<string, mixed>>,
     *     sections: array<int, array<string, mixed>>,
     *     tables: array<int, array<string, mixed>>
     * }
     */
    public static function getDispatchDestinationOptions(PDO $pdo, array $actor, array $item): array
    {
        $srcTypeCode = (string) ($actor['section_type_code'] ?? '');
        $entityKind = (string) ($item['entity_kind'] ?? 'CASE_BUNDLE');
        $caseCourtId = (int) $item['original_court_id'];
        $intendedSealingId = !empty($item['intended_sealing_section_id']) ? (int) $item['intended_sealing_section_id'] : null;

        $blocked = static function (string $reason): array {
            return [
                'internal_allowed'        => false,
                'internal_blocked_reason' => $reason,
                'prefill_court_id'        => null,
                'prefill_section_id'      => null,
                'prefill_table_id'        => null,
                'courts'                  => [],
                'sections'                => [],
                'tables'                  => [],
            ];
        };

        // Enforce Phase 08 Sealing, Phase 09 Scrutiny, and Phase 10 Bench Clerk / Court Hall checkpoints
        if ($srcTypeCode === 'SEALING') {
            if (!class_exists('SealingService', false)) {
                require_once __DIR__ . '/SealingService.php';
            }
            $sealChk = SealingService::checkBundleSealedForActor($pdo, $actor, $item);
            if (!$sealChk['sealed']) {
                return $blocked($sealChk['reason']);
            }
        }

        $activeTransfer = null;
        $transferMode = 'NONE';
        if ($entityKind === 'CASE_BUNDLE' && !empty($item['bundle_id'])) {
            if (!class_exists('CourtTransferService', false)) {
                require_once __DIR__ . '/CourtTransferService.php';
            }
            $activeTransfer = CourtTransferService::getActiveTransferForBundle($pdo, (int) $item['bundle_id']);
        }

        if ($srcTypeCode === 'SCRUTINY') {
            if ($entityKind === 'DOCUMENT' && $activeTransfer !== null) {
                return $blocked('Individual document QR movement is not allowed during an active court transfer.');
            }
            if ($activeTransfer !== null) {
                $tStatus = (string) $activeTransfer['transfer_status'];
                if ($tStatus === 'READY_FOR_COURT_TRANSFER') {
                    if ((int) $activeTransfer['from_court_id'] !== (int) $actor['court_id']) {
                        return $blocked('Only the sending court Scrutiny section can dispatch this court transfer.');
                    }
                    $comp = CourtTransferService::checkCompleteBundleForCourtTransfer($pdo, (int) $item['case_id'], (int) $item['bundle_id'], false);
                    if (!$comp['complete']) {
                        return $blocked($comp['reason']);
                    }
                    $transferMode = 'INTERCOURT_DISPATCH';
                } elseif (in_array($tStatus, ['PENDING_TRANSFER_VERIFICATION', 'DISCREPANCY_RECORDED'], true)) {
                    return $blocked('Complete physical document verification and resolve any discrepancies before forwarding this transferred bundle.');
                } elseif ($tStatus === 'TRANSFER_VERIFIED') {
                    if ((int) ($activeTransfer['to_court_id'] ?? 0) !== (int) $actor['court_id']) {
                        return $blocked('Only the receiving court Scrutiny section can forward this verified transfer.');
                    }
                    $comp = CourtTransferService::checkCompleteBundleForCourtTransfer($pdo, (int) $item['case_id'], (int) $item['bundle_id'], false);
                    if (!$comp['complete']) {
                        return $blocked($comp['reason']);
                    }
                    $transferMode = 'TRANSFER_BENCH_DISPATCH';
                } else {
                    return $blocked('This bundle has an active court transfer in stage: ' . CourtTransferService::statusLabel($tStatus) . '.');
                }
            } else {
                if (!class_exists('ScrutinyService', false)) {
                    require_once __DIR__ . '/ScrutinyService.php';
                }
                $scrutChk = ScrutinyService::checkBundleVerifiedForScrutinyDispatch($pdo, $actor, $item);
                if (!$scrutChk['verified']) {
                    return $blocked($scrutChk['reason']);
                }
            }
        }

        if ($srcTypeCode === 'BENCH_CLERK') {
            if ($entityKind === 'CASE_BUNDLE') {
                if ($activeTransfer !== null) {
                    return $blocked('This bundle is currently part of an active court transfer (' . ($activeTransfer['transfer_reference'] ?? '') . ').');
                }
                if (!class_exists('BenchClerkService', false)) {
                    require_once __DIR__ . '/BenchClerkService.php';
                }
                $benchChk = BenchClerkService::checkBundleEligibleForBenchDispatch($pdo, $actor, $item);
                if (!$benchChk['eligible']) {
                    return $blocked($benchChk['reason']);
                }
            } elseif ($entityKind === 'DOCUMENT') {
                if (!class_exists('CopyDocumentService', false)) {
                    require_once __DIR__ . '/CopyDocumentService.php';
                }
                $docChk = CopyDocumentService::checkDocumentEligibleForBenchDispatch($pdo, $actor, $item);
                if (!$docChk['eligible']) {
                    return $blocked($docChk['reason']);
                }
            } else {
                return $blocked('Unsupported tracked item type for Bench Clerk dispatch.');
            }
        }

        if (in_array($srcTypeCode, ['RECORD_SECTION', 'STORE_ROOM'], true) && $entityKind !== 'CASE_BUNDLE') {
            return $blocked('Record Section and Store Room track full physical case bundles only. Individual document QR movement is not authorised.');
        }

        $targetBenchSectionId = null;
        $targetBenchTableId = null;
        if (in_array($srcTypeCode, ['COURT_HALL', 'STENO', 'RECORD_SECTION', 'STORE_ROOM'], true)) {
            if ($entityKind !== 'CASE_BUNDLE') {
                return $blocked(
                    $srcTypeCode === 'STENO'
                        ? 'Steno Section tracks physical case bundles only. Individual document QR movement is not authorised for Steno Section.'
                        : 'Only physical case bundles can be returned to the concerned Bench Clerk.'
                );
            }
            $respSecId = !empty($item['responsible_bench_section_id']) ? (int) $item['responsible_bench_section_id'] : 0;
            $respTblId = !empty($item['responsible_bench_table_id']) ? (int) $item['responsible_bench_table_id'] : null;
            $tiStmt = $pdo->prepare(
                "SELECT ti.responsible_bench_section_id, ti.responsible_bench_table_id, ti.issue_status
                 FROM temporary_issues ti
                 WHERE ti.bundle_id = :bid AND ti.issue_status <> 'RETURNED_TO_BENCH_CLERK'
                 LIMIT 1"
            );
            $tiStmt->execute([':bid' => (int) ($item['bundle_id'] ?? 0)]);
            $openTi = $tiStmt->fetch();
            if ($openTi !== false) {
                if ($srcTypeCode === 'STENO' && (string) $openTi['issue_status'] !== 'RECEIVED_AT_DESTINATION') {
                    return $blocked('Bundle receipt at Steno Section must be acknowledged before dispatching return.');
                }
                $targetBenchSectionId = (int) $openTi['responsible_bench_section_id'];
                $targetBenchTableId = $openTi['responsible_bench_table_id'] !== null ? (int) $openTi['responsible_bench_table_id'] : null;
            } elseif ($respSecId > 0) {
                $targetBenchSectionId = $respSecId;
                $targetBenchTableId = $respTblId;
            } else {
                return $blocked('Cannot determine the concerned Bench Clerk return destination: no active Bench Clerk responsibility is assigned to this case.');
            }
        } elseif ($srcTypeCode === 'COPY') {
            if ($entityKind !== 'DOCUMENT') {
                return $blocked('Only individual physical documents can be returned from Copy Section to the concerned Bench Clerk.');
            }
            $dtiStmt = $pdo->prepare(
                "SELECT dti.responsible_bench_section_id, dti.responsible_bench_table_id, dti.issue_status
                 FROM document_temporary_issues dti
                 WHERE dti.document_id = :did AND dti.issue_status <> 'RETURNED_TO_BENCH_CLERK'
                 LIMIT 1"
            );
            $dtiStmt->execute([':did' => (int) ($item['document_id'] ?? 0)]);
            $openDti = $dtiStmt->fetch();
            if ($openDti !== false) {
                if ((string) $openDti['issue_status'] !== 'RECEIVED_AT_DESTINATION') {
                    return $blocked('Document receipt at Copy Section must be acknowledged before dispatching return.');
                }
                $targetBenchSectionId = (int) $openDti['responsible_bench_section_id'];
                $targetBenchTableId = $openDti['responsible_bench_table_id'] !== null ? (int) $openDti['responsible_bench_table_id'] : null;
            } elseif (!empty($item['responsible_bench_section_id'])) {
                $targetBenchSectionId = (int) $item['responsible_bench_section_id'];
                $targetBenchTableId = !empty($item['responsible_bench_table_id']) ? (int) $item['responsible_bench_table_id'] : null;
            } else {
                return $blocked('Cannot determine the concerned Bench Clerk return destination for this document.');
            }
        }

        $ruleCodes = self::IMPLEMENTED_RULE_CODES;
        if ($srcTypeCode === 'BENCH_CLERK') {
            $ruleCodes = $entityKind === 'DOCUMENT'
                ? ['BENCH_TO_COPY_DOCUMENT']
                : ['BENCH_TO_COURTHALL', 'BENCH_TO_STENO', 'BENCH_TO_SCRUTINY_TRANSFER', 'BENCH_TO_RECORD', 'BENCH_TO_STORE'];
        } elseif ($srcTypeCode === 'SCRUTINY') {
            $ruleCodes = $transferMode === 'INTERCOURT_DISPATCH'
                ? ['SCRUTINY_TO_SCRUTINY_TRANSFER']
                : ['SCRUTINY_TO_BENCH'];
        } elseif ($srcTypeCode === 'COPY') {
            $ruleCodes = ['COPY_DOCUMENT_TO_BENCH'];
        } elseif ($srcTypeCode === 'STENO') {
            $ruleCodes = ['STENO_TO_BENCH'];
        } elseif ($srcTypeCode === 'COURT_HALL') {
            $ruleCodes = ['COURTHALL_TO_BENCH'];
        } elseif ($srcTypeCode === 'RECORD_SECTION') {
            $ruleCodes = ['RECORD_TO_BENCH'];
        } elseif ($srcTypeCode === 'STORE_ROOM') {
            $ruleCodes = ['STORE_TO_BENCH'];
        }
        $ruleListSql = "'" . implode("','", $ruleCodes) . "'";

        // Load active implemented workflow rules originating from the actor's section type
        $ruleStmt = $pdo->prepare(
            "SELECT wr.rule_code, wr.destination_section_type_id, wr.purpose_id,
                    wr.requires_same_court, wr.requires_authorisation_ref,
                    dst.type_code AS dest_type_code, dst.type_name AS dest_type_name
             FROM workflow_rules wr
             JOIN section_types src ON src.section_type_id = wr.source_section_type_id
             JOIN section_types dst ON dst.section_type_id = wr.destination_section_type_id
             WHERE src.type_code = :src_code
               AND wr.is_active = TRUE
               AND wr.rule_code IN ($ruleListSql)"
        );
        $ruleStmt->execute([':src_code' => $srcTypeCode]);
        $rules = $ruleStmt->fetchAll();

        if (count($rules) === 0) {
            return $blocked('No active internal workflow dispatch route is currently enabled from ' . $actor['section_name'] . '. Use Other only when an exceptional destination is authorised.');
        }

        $allowedDestTypeIds = array_values(array_unique(array_map(
            static fn (array $r): int => (int) $r['destination_section_type_id'],
            $rules
        )));
        $typeIdPlaceholders = implode(',', $allowedDestTypeIds);

        // Determine permitted target court(s)
        $targetCourtIds = [];
        $excludeSelfCourt = false;
        if ($srcTypeCode === 'COMMON_FILING') {
            $targetCourtIds = [$caseCourtId];
        } elseif ($srcTypeCode === 'SCRUTINY' && $transferMode === 'INTERCOURT_DISPATCH') {
            $excludeSelfCourt = true;
            $cRows = $pdo->query('SELECT court_id FROM courts WHERE is_active = TRUE AND court_id <> ' . (int) $actor['court_id'])->fetchAll(PDO::FETCH_COLUMN);
            $targetCourtIds = array_map('intval', $cRows);
        } else {
            $targetCourtIds = [$actor['court_id'] !== null ? (int) $actor['court_id'] : $caseCourtId];
        }
        if (count($targetCourtIds) === 0) {
            return $blocked($excludeSelfCourt
                ? 'No other active destination courts are configured for inter-court transfer.'
                : 'No active authorised destination court is available.');
        }
        $courtPlaceholders = implode(',', array_map('intval', $targetCourtIds));

        $courts = $pdo->query(
            "SELECT court_id, court_code, court_name
             FROM courts
             WHERE is_active = TRUE AND court_id IN ($courtPlaceholders)
             ORDER BY display_order ASC, court_name ASC"
        )->fetchAll();

        $secSql = "SELECT s.section_id, s.court_id, s.section_code, s.section_name, st.type_code, st.type_name
                   FROM sections s
                   JOIN section_types st ON st.section_type_id = s.section_type_id
                   WHERE s.is_active = TRUE
                     AND s.scope_level = 'COURT'
                     AND s.court_id IN ($courtPlaceholders)
                     AND s.section_type_id IN ($typeIdPlaceholders)
                     AND s.section_id <> :self_sid";
        $secParams = [':self_sid' => (int) $actor['section_id']];
        if ($srcTypeCode === 'COMMON_FILING' && $intendedSealingId !== null) {
            $secSql .= ' AND s.section_id = :seal_id';
            $secParams[':seal_id'] = $intendedSealingId;
        } elseif (in_array($srcTypeCode, ['COURT_HALL', 'STENO', 'COPY'], true) && $targetBenchSectionId !== null) {
            $secSql .= ' AND s.section_id = :bench_ret_id';
            $secParams[':bench_ret_id'] = $targetBenchSectionId;
        }
        $secSql .= ' ORDER BY s.section_name ASC';
        $secStmt = $pdo->prepare($secSql);
        $secStmt->execute($secParams);
        $sections = $secStmt->fetchAll();

        $tables = [];
        if (count($sections) > 0) {
            $secIds = implode(',', array_map(static fn (array $s): int => (int) $s['section_id'], $sections));
            $tblSql = "SELECT table_id, section_id, court_id, table_code, table_name
                       FROM section_tables
                       WHERE is_active = TRUE AND section_id IN ($secIds)";
            $tblParams = [];
            if (in_array($srcTypeCode, ['COURT_HALL', 'STENO', 'COPY'], true) && $targetBenchTableId !== null) {
                $tblSql .= ' AND table_id = :bench_ret_tid';
                $tblParams[':bench_ret_tid'] = $targetBenchTableId;
            }
            $tblSql .= ' ORDER BY table_name ASC';
            $tblStmt = $pdo->prepare($tblSql);
            $tblStmt->execute($tblParams);
            $tables = $tblStmt->fetchAll();
        }

        $prefillCourtId = count($courts) === 1 ? (int) $courts[0]['court_id'] : null;
        $prefillSectionId = null;
        $prefillTableId = null;
        if ($srcTypeCode === 'COMMON_FILING' && $intendedSealingId !== null) {
            foreach ($sections as $s) {
                if ((int) $s['section_id'] === $intendedSealingId) {
                    $prefillSectionId = $intendedSealingId;
                    break;
                }
            }
        } elseif (in_array($srcTypeCode, ['COURT_HALL', 'STENO', 'COPY'], true) && $targetBenchSectionId !== null) {
            foreach ($sections as $s) {
                if ((int) $s['section_id'] === $targetBenchSectionId) {
                    $prefillSectionId = $targetBenchSectionId;
                    $prefillTableId = $targetBenchTableId;
                    break;
                }
            }
        } elseif (count($sections) === 1) {
            $prefillSectionId = (int) $sections[0]['section_id'];
        }

        return [
            'internal_allowed'        => count($courts) > 0 && count($sections) > 0,
            'transfer_mode'           => $transferMode,
            'internal_blocked_reason' => count($sections) === 0
                ? match ($srcTypeCode) {
                    'SEALING'     => 'No active Scrutiny (Sheristadar) Section is configured for this court. Configure an active Scrutiny Section before dispatching sealed bundles.',
                    'SCRUTINY'    => $transferMode === 'INTERCOURT_DISPATCH'
                        ? 'No active Scrutiny (Sheristadar) Section is configured in any other active court.'
                        : 'No active Bench Clerk Section is configured for this court. Configure an active Bench Clerk Section before dispatching verified bundles.',
                    'BENCH_CLERK' => $entityKind === 'DOCUMENT'
                        ? 'No active Copy Section is configured for this court. Configure an active Copy Section before dispatching individual documents.'
                        : 'No active Court Hall, Steno, or Scrutiny Section is configured for this court.',
                    'COURT_HALL'  => 'The concerned Bench Clerk Section for this case is inactive or missing.',
                    'STENO'       => 'The concerned Bench Clerk Section for this case is inactive or missing.',
                    'COPY'        => 'The concerned Bench Clerk Section for this document is inactive or missing.',
                    default       => 'No active authorised destination section is configured for this court route.',
                }
                : null,
            'prefill_court_id'        => $prefillCourtId,
            'prefill_section_id'      => $prefillSectionId,
            'prefill_table_id'        => $prefillTableId,
            'courts'                  => $courts,
            'sections'                => $sections,
            'tables'                  => $tables,
        ];
    }

    /**
     * Strictly validate server-side dispatch destination (INTERNAL or OTHER) and return exact DB targets & purpose_id.
     *
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $item
     * @param array<string, mixed> $input
     * @return array{
     *     destination_type: string,
     *     purpose_id: int,
     *     destination_court_id: ?int,
     *     destination_section_id: ?int,
     *     destination_table_id: ?int,
     *     other_destination_text: ?string,
     *     destination_label: string
     * }
     */
    public static function formatOtherDestinationLabel(?string $otherText): string
    {
        $clean = trim((string) ($otherText ?? ''));
        return $clean === '' ? 'Other' : ('Other: ' . $clean);
    }

    public static function validateDispatchDestination(PDO $pdo, array $actor, array $item, array $input): array
    {
        $srcTypeCode = (string) ($actor['section_type_code'] ?? '');
        $entityKind = (string) ($item['entity_kind'] ?? 'CASE_BUNDLE');
        if ($srcTypeCode === 'SEALING') {
            if (!class_exists('SealingService', false)) {
                require_once __DIR__ . '/SealingService.php';
            }
            $sealChk = SealingService::checkBundleSealedForActor($pdo, $actor, $item);
            if (!$sealChk['sealed']) {
                throw new RuntimeException($sealChk['reason']);
            }
        }
        $activeTransfer = null;
        if ($entityKind === 'CASE_BUNDLE' && !empty($item['bundle_id'])) {
            if (!class_exists('CourtTransferService', false)) {
                require_once __DIR__ . '/CourtTransferService.php';
            }
            $activeTransfer = CourtTransferService::getActiveTransferForBundle($pdo, (int) $item['bundle_id']);
        }

        if ($srcTypeCode === 'SCRUTINY') {
            if ($entityKind === 'DOCUMENT' && $activeTransfer !== null) {
                throw new RuntimeException('Individual document QR movement is not allowed during an active court transfer.');
            }
            if ($activeTransfer === null) {
                if (!class_exists('ScrutinyService', false)) {
                    require_once __DIR__ . '/ScrutinyService.php';
                }
                $scrutChk = ScrutinyService::checkBundleVerifiedForScrutinyDispatch($pdo, $actor, $item);
                if (!$scrutChk['verified']) {
                    throw new RuntimeException($scrutChk['reason']);
                }
            } else {
                $tStatus = (string) $activeTransfer['transfer_status'];
                if (!in_array($tStatus, ['READY_FOR_COURT_TRANSFER', 'TRANSFER_VERIFIED'], true)) {
                    throw new RuntimeException('Complete the current transfer step before dispatching (' . CourtTransferService::statusLabel($tStatus) . ').');
                }
            }
        }
        if ($srcTypeCode === 'BENCH_CLERK') {
            if ($entityKind === 'CASE_BUNDLE') {
                if ($activeTransfer !== null) {
                    throw new RuntimeException('An active court transfer already exists for this physical bundle.');
                }
                if (!class_exists('BenchClerkService', false)) {
                    require_once __DIR__ . '/BenchClerkService.php';
                }
                $benchChk = BenchClerkService::checkBundleEligibleForBenchDispatch($pdo, $actor, $item);
                if (!$benchChk['eligible']) {
                    throw new RuntimeException($benchChk['reason']);
                }
            } elseif ($entityKind === 'DOCUMENT') {
                if (!class_exists('CopyDocumentService', false)) {
                    require_once __DIR__ . '/CopyDocumentService.php';
                }
                $docChk = CopyDocumentService::checkDocumentEligibleForBenchDispatch($pdo, $actor, $item);
                if (!$docChk['eligible']) {
                    throw new RuntimeException($docChk['reason']);
                }
            }
        }

        $destMode = strtoupper(Validator::cleanString((string) ($input['destination_type'] ?? ''), 20));
        if (!in_array($destMode, ['INTERNAL', 'OTHER'], true)) {
            throw new InvalidArgumentException('Select a valid Sent To destination or choose Other.');
        }

        if ($destMode === 'OTHER') {
            if ($activeTransfer !== null) {
                throw new RuntimeException('External Other destination cannot be used to bypass an active court transfer workflow.');
            }
            $otherClean = Validator::cleanString((string) ($input['other_destination_text'] ?? ''), 255);
            $otherText = $otherClean === '' ? null : $otherClean;
            $purposeStmt = $pdo->prepare("SELECT purpose_id FROM movement_purposes WHERE purpose_code = 'OTHER_EXTERNAL_DISPATCH' AND is_active = TRUE LIMIT 1");
            $purposeStmt->execute();
            $purposeId = (int) $purposeStmt->fetchColumn();
            if ($purposeId <= 0) {
                throw new RuntimeException('Reference movement purpose OTHER_EXTERNAL_DISPATCH is not active.');
            }

            return [
                'destination_type'       => 'OTHER',
                'purpose_id'             => $purposeId,
                'destination_court_id'   => null,
                'destination_section_id' => null,
                'destination_table_id'   => null,
                'other_destination_text' => $otherText,
                'destination_label'      => self::formatOtherDestinationLabel($otherText),
            ];
        }

        // INTERNAL destination validation
        if ($srcTypeCode === 'SCRUTINY' && empty($item['permanent_case_number'])) {
            throw new RuntimeException('Scrutiny Section cannot forward internally until permanent case number verification is completed.');
        }
        if ($srcTypeCode === 'COURT_HALL' && $entityKind !== 'CASE_BUNDLE') {
            throw new RuntimeException('Only physical case bundles can be returned from Court Hall.');
        }
        if ($srcTypeCode === 'STENO' && $entityKind !== 'CASE_BUNDLE') {
            throw new RuntimeException('Steno Section tracks physical case bundles only. Individual document QR movement is not authorised for Steno Section.');
        }
        if ($srcTypeCode === 'COPY' && $entityKind !== 'DOCUMENT') {
            throw new RuntimeException('Only individual physical documents can be returned from Copy Section.');
        }

        $courtId = Validator::validatePositiveInt($input['destination_court_id'] ?? null, 'Destination Court');
        $sectionId = Validator::validatePositiveInt($input['destination_section_id'] ?? null, 'Destination Section');
        $tableId = Validator::validateOptionalPositiveInt($input['destination_table_id'] ?? null, 'Destination Work Table');

        if ($sectionId === (int) $actor['section_id'] && $tableId === $actor['table_id']) {
            throw new InvalidArgumentException('Destination cannot be the same physical location currently holding custody.');
        }

        $courtStmt = $pdo->prepare('SELECT court_id, court_code, court_name, is_active FROM courts WHERE court_id = :cid LIMIT 1');
        $courtStmt->execute([':cid' => $courtId]);
        $courtRow = $courtStmt->fetch();
        if ($courtRow === false || empty($courtRow['is_active'])) {
            throw new InvalidArgumentException('Selected destination court is invalid or inactive.');
        }

        $secStmt = $pdo->prepare(
            "SELECT s.section_id, s.court_id, s.section_code, s.section_name, s.scope_level, s.is_active,
                    st.section_type_id, st.type_code, st.type_name
             FROM sections s
             JOIN section_types st ON st.section_type_id = s.section_type_id
             WHERE s.section_id = :sid
             LIMIT 1"
        );
        $secStmt->execute([':sid' => $sectionId]);
        $secRow = $secStmt->fetch();
        if (
            $secRow === false
            || empty($secRow['is_active'])
            || ($secRow['scope_level'] ?? '') !== 'COURT'
            || (int) $secRow['court_id'] !== $courtId
        ) {
            throw new InvalidArgumentException('Selected destination section does not belong to the chosen active court.');
        }

        $tableLabel = '';
        if ($tableId !== null) {
            $tblStmt = $pdo->prepare(
                'SELECT table_id, section_id, court_id, table_code, table_name, is_active
                 FROM section_tables
                 WHERE table_id = :tid
                 LIMIT 1'
            );
            $tblStmt->execute([':tid' => $tableId]);
            $tblRow = $tblStmt->fetch();
            if (
                $tblRow === false
                || empty($tblRow['is_active'])
                || (int) $tblRow['section_id'] !== $sectionId
                || (int) $tblRow['court_id'] !== $courtId
            ) {
                throw new InvalidArgumentException('Selected destination work table does not belong to the chosen section and court.');
            }
            $tableLabel = ' / ' . (string) $tblRow['table_name'];
        }

        // Enforce workflow_rules strictly on active implemented routes only
        $allowedRuleCodes = self::IMPLEMENTED_RULE_CODES;
        if ($srcTypeCode === 'BENCH_CLERK') {
            if ($entityKind === 'DOCUMENT') {
                $allowedRuleCodes = ['BENCH_TO_COPY_DOCUMENT'];
            } elseif (($secRow['type_code'] ?? '') === 'STENO') {
                $allowedRuleCodes = ['BENCH_TO_STENO'];
            } elseif (($secRow['type_code'] ?? '') === 'SCRUTINY') {
                if ($courtId !== (int) $actor['court_id']) {
                    throw new RuntimeException('Direct cross-court Bench Clerk transfer is prohibited. Route through your court Scrutiny (Sheristadar) Section.');
                }
                CourtTransferService::assertCompleteBundleForCourtTransfer($pdo, (int) $item['case_id'], (int) $item['bundle_id'], false);
                $allowedRuleCodes = ['BENCH_TO_SCRUTINY_TRANSFER'];
            } elseif (in_array((string) ($secRow['type_code'] ?? ''), ['RECORD_SECTION', 'STORE_ROOM'], true)) {
                if (!class_exists('StorageService', false)) {
                    require_once __DIR__ . '/StorageService.php';
                }
                $elig = StorageService::checkBundleEligibleForStorageDispatch($pdo, (int) $item['case_id'], (int) $item['bundle_id'], false);
                if (!$elig['eligible']) {
                    throw new RuntimeException($elig['reason']);
                }
                $allowedRuleCodes = [($secRow['type_code'] ?? '') === 'RECORD_SECTION' ? 'BENCH_TO_RECORD' : 'BENCH_TO_STORE'];
            } else {
                $allowedRuleCodes = ['BENCH_TO_COURTHALL'];
            }
        } elseif ($srcTypeCode === 'RECORD_SECTION') {
            $allowedRuleCodes = ['RECORD_TO_BENCH'];
        } elseif ($srcTypeCode === 'STORE_ROOM') {
            $allowedRuleCodes = ['STORE_TO_BENCH'];
        } elseif ($srcTypeCode === 'SCRUTINY') {
            if ($activeTransfer !== null && (string) $activeTransfer['transfer_status'] === 'READY_FOR_COURT_TRANSFER') {
                if ($courtId === (int) $actor['court_id']) {
                    throw new InvalidArgumentException('Destination court must be different from the current sending court for inter-court transfer.');
                }
                CourtTransferService::validateTransferReason($input['transfer_reason'] ?? '');
                CourtTransferService::assertCompleteBundleForCourtTransfer($pdo, (int) $item['case_id'], (int) $item['bundle_id'], false);
                $allowedRuleCodes = ['SCRUTINY_TO_SCRUTINY_TRANSFER'];
            } else {
                $allowedRuleCodes = ['SCRUTINY_TO_BENCH'];
            }
        } elseif ($srcTypeCode === 'STENO') {
            $allowedRuleCodes = ['STENO_TO_BENCH'];
        } elseif ($srcTypeCode === 'COURT_HALL') {
            $allowedRuleCodes = ['COURTHALL_TO_BENCH'];
        } elseif ($srcTypeCode === 'COPY') {
            $allowedRuleCodes = ['COPY_DOCUMENT_TO_BENCH'];
        }
        $ruleListSql = "'" . implode("','", $allowedRuleCodes) . "'";
        $ruleStmt = $pdo->prepare(
            "SELECT wr.rule_code, wr.purpose_id, wr.requires_same_court
             FROM workflow_rules wr
             JOIN section_types src ON src.section_type_id = wr.source_section_type_id
             WHERE src.type_code = :src_code
               AND wr.destination_section_type_id = :dst_tid
               AND wr.is_active = TRUE
               AND wr.rule_code IN ($ruleListSql)
             LIMIT 1"
        );
        $ruleStmt->execute([
            ':src_code' => $srcTypeCode,
            ':dst_tid'  => (int) $secRow['section_type_id'],
        ]);
        $rule = $ruleStmt->fetch();
        if ($rule === false) {
            throw new RuntimeException('Selected destination section is not an authorised workflow route from ' . $actor['section_name'] . '.');
        }

        if ($srcTypeCode === 'COMMON_FILING') {
            if ($courtId !== (int) $item['original_court_id']) {
                throw new RuntimeException('Common Filing can dispatch this case only to its registered destination court.');
            }
            if (!empty($item['intended_sealing_section_id']) && $sectionId !== (int) $item['intended_sealing_section_id']) {
                throw new RuntimeException('Common Filing can dispatch this case only to its allocated Sealing Section.');
            }
        } elseif (!empty($rule['requires_same_court']) && $actor['court_id'] !== null && $courtId !== (int) $actor['court_id']) {
            throw new RuntimeException('Cross-court dispatch is prohibited for this workflow route.');
        }

        $expectedReturnSectionId = null;
        $expectedReturnTableId = null;
        if ($srcTypeCode === 'BENCH_CLERK') {
            $expectedReturnSectionId = (int) $actor['section_id'];
            $expectedReturnTableId = $actor['role_code'] === 'TABLE_STAFF' ? (int) $actor['table_id'] : null;
        } elseif (in_array($srcTypeCode, ['COURT_HALL', 'STENO'], true)) {
            $tiStmt = $pdo->prepare(
                "SELECT responsible_bench_section_id, responsible_bench_table_id, issue_status
                 FROM temporary_issues
                 WHERE bundle_id = :bid AND issue_status <> 'RETURNED_TO_BENCH_CLERK'
                 LIMIT 1"
            );
            $tiStmt->execute([':bid' => (int) ($item['bundle_id'] ?? 0)]);
            $openTi = $tiStmt->fetch();
            if ($srcTypeCode === 'STENO' && $openTi !== false && (string) $openTi['issue_status'] !== 'RECEIVED_AT_DESTINATION') {
                throw new RuntimeException('Cannot dispatch return until Steno Section receipt is acknowledged.');
            }
            $reqSecId = $openTi !== false
                ? (int) $openTi['responsible_bench_section_id']
                : (!empty($item['responsible_bench_section_id']) ? (int) $item['responsible_bench_section_id'] : 0);
            $reqTblId = $openTi !== false
                ? ($openTi['responsible_bench_table_id'] !== null ? (int) $openTi['responsible_bench_table_id'] : null)
                : (!empty($item['responsible_bench_table_id']) ? (int) $item['responsible_bench_table_id'] : null);

            if ($reqSecId <= 0) {
                throw new RuntimeException('Return denied: concerned responsible Bench Clerk section could not be determined.');
            }
            if ($sectionId !== $reqSecId) {
                throw new RuntimeException('Return denied: bundle can only be returned to the concerned responsible Bench Clerk section.');
            }
            if ($reqTblId !== null && $tableId !== $reqTblId) {
                throw new RuntimeException('Return denied: bundle must be addressed back to the concerned responsible Bench Clerk physical work table.');
            }
        } elseif ($srcTypeCode === 'COPY') {
            $dtiStmt = $pdo->prepare(
                "SELECT responsible_bench_section_id, responsible_bench_table_id, issue_status
                 FROM document_temporary_issues
                 WHERE document_id = :did AND issue_status <> 'RETURNED_TO_BENCH_CLERK'
                 LIMIT 1"
            );
            $dtiStmt->execute([':did' => (int) ($item['document_id'] ?? 0)]);
            $openDti = $dtiStmt->fetch();
            $reqSecId = $openDti !== false
                ? (int) $openDti['responsible_bench_section_id']
                : (!empty($item['responsible_bench_section_id']) ? (int) $item['responsible_bench_section_id'] : 0);
            $reqTblId = $openDti !== false
                ? ($openDti['responsible_bench_table_id'] !== null ? (int) $openDti['responsible_bench_table_id'] : null)
                : (!empty($item['responsible_bench_table_id']) ? (int) $item['responsible_bench_table_id'] : null);

            if ($openDti !== false && (string) $openDti['issue_status'] !== 'RECEIVED_AT_DESTINATION') {
                throw new RuntimeException('Cannot dispatch return until Copy Section receipt is acknowledged.');
            }
            if ($reqSecId <= 0) {
                throw new RuntimeException('Return denied: concerned responsible Bench Clerk section could not be determined for this document.');
            }
            if ($sectionId !== $reqSecId) {
                throw new RuntimeException('Return denied: document can only be returned to the concerned responsible Bench Clerk section.');
            }
            if ($reqTblId !== null && $tableId !== $reqTblId) {
                throw new RuntimeException('Return denied: document must be addressed back to the concerned responsible Bench Clerk physical work table.');
            }
        }

        return [
            'destination_type'           => 'INTERNAL',
            'destination_type_code'      => (string) $secRow['type_code'],
            'rule_code'                  => (string) $rule['rule_code'],
            'purpose_id'                 => (int) $rule['purpose_id'],
            'destination_court_id'       => $courtId,
            'destination_section_id'     => $sectionId,
            'destination_table_id'       => $tableId,
            'other_destination_text'     => null,
            'expected_return_section_id' => $expectedReturnSectionId,
            'expected_return_table_id'   => $expectedReturnTableId,
            'destination_label'          => (string) $courtRow['court_name'] . ' — ' . (string) $secRow['section_name'] . $tableLabel,
        ];
    }
}

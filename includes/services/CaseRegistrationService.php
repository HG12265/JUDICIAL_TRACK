<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Common Filing Case Registration, Bundle, Document & Pre-Dispatch Correction Service
 * Enforces server-side RBAC, destination Sealing Section validation, atomic transactions,
 * Common Filing physical custody retention, pending QR state, and immutable audit trails.
 */

if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(403);
    exit('Access denied.');
}

require_once __DIR__ . '/QrCodeService.php';

final class CaseRegistrationService
{
    public const DISPLAY_TIMEZONE = 'Asia/Kolkata';

    /**
     * Baseline judicial filing classifications pending official court-specific classification table.
     *
     * @var array<string, string>
     */
    public const SUPPORTED_CASE_TYPES = [
        'CIVIL'                  => 'Civil Suit / Original Petition',
        'CRIMINAL'               => 'Criminal Case / Complaint',
        'MOTOR_ACCIDENT'         => 'Motor Accident Claims Petition',
        'FAMILY'                 => 'Family / Matrimonial Matter',
        'SUCCESSION'             => 'Succession / Probate Matter',
        'INSOLVENCY'             => 'Insolvency Petition',
        'EXECUTION'              => 'Execution Petition',
        'MISCELLANEOUS_PETITION' => 'Miscellaneous Judicial Petition',
    ];

    public static function todayKolkata(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone(self::DISPLAY_TIMEZONE)))->format('Y-m-d');
    }

    public static function formatKolkata(?string $timestamp): string
    {
        if ($timestamp === null || trim($timestamp) === '') {
            return '—';
        }
        try {
            $dt = new DateTimeImmutable($timestamp);
            return $dt->setTimezone(new DateTimeZone(self::DISPLAY_TIMEZONE))->format('Y-m-d H:i:s') . ' IST';
        } catch (Throwable $e) {
            return substr($timestamp, 0, 19);
        }
    }

    /**
     * Assert that $authUser holds an active Common Filing Staff assignment and required permissions.
     *
     * @return array{user_id: int, staff_id: int, username: string, full_name: string, section_id: int, table_id: ?int, table_name: ?string, table_code: ?string, scope_label: string}
     */
    public static function assertCommonFilingContext(array $authUser, bool $requireWritePermissions = false): array
    {
        $active = $authUser['active_assignment'] ?? null;
        if (
            !is_array($active)
            || ($active['role_code'] ?? '') !== 'COMMON_FILING_STAFF'
            || ($active['assignment_scope'] ?? '') !== 'COMMON_FILING'
            || !empty($active['court_id'])
            || empty($active['section_id'])
        ) {
            throw new RuntimeException('Access denied: an active Common Filing Section assignment is required.');
        }

        if ($requireWritePermissions) {
            $required = ['CASE_REGISTER_TEMPORARY', 'BUNDLE_MANAGE', 'DOCUMENT_MANAGE', 'QR_ISSUE_AND_PRINT'];
            $granted = $authUser['permissions'] ?? [];
            foreach ($required as $perm) {
                if (!in_array($perm, $granted, true)) {
                    throw new RuntimeException('Access denied: missing required permission ' . $perm . '.');
                }
            }
        }

        $sectionId = (int) $active['section_id'];
        $tableId = !empty($active['table_id']) ? (int) $active['table_id'] : null;

        return [
            'user_id'     => (int) $authUser['user_id'],
            'staff_id'    => (int) $authUser['staff_id'],
            'username'    => (string) $authUser['username'],
            'full_name'   => (string) $authUser['full_name'],
            'section_id'  => $sectionId,
            'table_id'    => $tableId,
            'table_name'  => $active['table_name'] ?? null,
            'table_code'  => $active['table_code'] ?? null,
            'scope_label' => WorkspaceContext::formatAuditScope($active),
        ];
    }

    /**
     * Real PostgreSQL dashboard metrics strictly scoped to Common Filing registration records.
     *
     * @return array{total_cases: int, registered_today: int, registered_bundles: int, registered_documents: int, awaiting_qr_entities: int}
     */
    public static function getDashboardMetrics(PDO $pdo, int $cfSectionId): array
    {
        $stmt = $pdo->prepare(
            "SELECT
                (SELECT COUNT(*) FROM cases WHERE registered_section_id = :sid1) AS total_cases,
                (SELECT COUNT(*) FROM cases
                 WHERE registered_section_id = :sid2
                   AND (created_at AT TIME ZONE 'Asia/Kolkata')::DATE = (NOW() AT TIME ZONE 'Asia/Kolkata')::DATE) AS registered_today,
                (SELECT COUNT(*) FROM case_bundles cb
                 JOIN cases c ON c.case_id = cb.case_id
                 WHERE c.registered_section_id = :sid3) AS registered_bundles,
                (SELECT COUNT(*) FROM documents d
                 JOIN cases c ON c.case_id = d.case_id
                 WHERE c.registered_section_id = :sid4) AS registered_documents,
                (
                    (SELECT COUNT(*) FROM case_bundles cb
                     JOIN cases c ON c.case_id = cb.case_id
                     WHERE c.registered_section_id = :sid5
                       AND NOT EXISTS (
                           SELECT 1 FROM qr_codes q WHERE q.tracked_entity_id = cb.tracked_entity_id AND q.qr_status = 'ACTIVE'
                       ))
                    +
                    (SELECT COUNT(*) FROM documents d
                     JOIN cases c ON c.case_id = d.case_id
                     WHERE c.registered_section_id = :sid6
                       AND NOT EXISTS (
                           SELECT 1 FROM qr_codes q WHERE q.tracked_entity_id = d.tracked_entity_id AND q.qr_status = 'ACTIVE'
                       ))
                ) AS awaiting_qr_entities"
        );
        $stmt->execute([
            ':sid1' => $cfSectionId,
            ':sid2' => $cfSectionId,
            ':sid3' => $cfSectionId,
            ':sid4' => $cfSectionId,
            ':sid5' => $cfSectionId,
            ':sid6' => $cfSectionId,
        ]);
        $row = $stmt->fetch() ?: [];
        $out = [];
        foreach (['total_cases', 'registered_today', 'registered_bundles', 'registered_documents', 'awaiting_qr_entities'] as $k) {
            $out[$k] = (int) ($row[$k] ?? 0);
        }
        return $out;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function listActiveDocumentTypes(PDO $pdo): array
    {
        return $pdo->query(
            'SELECT document_type_id, type_code, type_name, description
             FROM document_types
             WHERE is_active = TRUE
             ORDER BY document_type_id ASC'
        )->fetchAll();
    }

    /**
     * List all active courts along with their active court-level Sealing Sections.
     * Inactive courts are strictly excluded.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function listActiveCourtsWithSealing(PDO $pdo): array
    {
        $courts = $pdo->query(
            'SELECT court_id, court_code, court_name, court_category, display_order
             FROM courts
             WHERE is_active = TRUE
             ORDER BY display_order ASC, court_name ASC'
        )->fetchAll();

        $sealingStmt = $pdo->query(
            "SELECT s.section_id, s.court_id, s.section_code, s.section_name
             FROM sections s
             JOIN section_types st ON st.section_type_id = s.section_type_id
             WHERE s.scope_level = 'COURT'
               AND s.is_active = TRUE
               AND st.type_code = 'SEALING'
             ORDER BY s.section_name ASC, s.section_id ASC"
        );
        $byCourt = [];
        foreach ($sealingStmt->fetchAll() as $sec) {
            $cid = (int) $sec['court_id'];
            $byCourt[$cid][] = $sec;
        }

        foreach ($courts as &$c) {
            $cid = (int) $c['court_id'];
            $c['sealing_sections'] = $byCourt[$cid] ?? [];
        }
        unset($c);

        return $courts;
    }

    /**
     * Register a new case, its initial physical case bundle, individual documents, version 1 document index,
     * Common Filing initial physical custody, and immutable audit logs inside a single transaction.
     *
     * @param array<string, mixed> $input
     * @param array<int, array<string, mixed>> $rawDocuments
     * @return array{case_id: int, bundle_id: int, temporary_case_number: string, bundle_reference_number: string, document_ids: array<int, int>}
     */
    public static function registerCase(
        PDO $pdo,
        array $authUser,
        array $input,
        array $rawDocuments,
        ?string $ip
    ): array {
        $ctx = self::assertCommonFilingContext($authUser, true);
        self::assertCommonFilingUnitActive($pdo, $ctx['section_id'], $ctx['table_id']);
        self::rejectObsoleteVolumeInputs($input);

        $tempCaseNo = self::validateTemporaryCaseNumber($input['temporary_case_number'] ?? '');
        $caseType = self::validateCaseType($input['case_type'] ?? '');
        $caseTitle = Validator::requireNonEmpty((string) ($input['case_title'] ?? ''), 'Case Subject / Title', 255);
        $filingDate = self::validateFilingDate($input['filing_date'] ?? '');
        $partySummary = self::optionalCleanText($input['party_summary'] ?? null, 255);
        $regRemarks = self::optionalCleanText($input['registration_remarks'] ?? null, 2000);

        $dest = self::validateDestinationCourtAndSealing(
            $pdo,
            $input['court_id'] ?? null,
            $input['intended_sealing_section_id'] ?? null
        );

        $subToken = self::validateSubmissionToken($input['submission_token'] ?? null);
        $validatedDocs = self::validateDocumentsList($pdo, $rawDocuments, false);

        $bundleRef = '';

        $pdo->beginTransaction();
        try {
            if ($subToken !== null) {
                $tokStmt = $pdo->prepare('SELECT case_id FROM cases WHERE submission_token = :tok LIMIT 1');
                $tokStmt->execute([':tok' => $subToken]);
                if ($tokStmt->fetchColumn() !== false) {
                    throw new RuntimeException('Duplicate form submission detected. This case registration was already processed.', 409);
                }
            }

            $dupCaseStmt = $pdo->prepare('SELECT case_id FROM cases WHERE temporary_case_number = :tnum LIMIT 1');
            $dupCaseStmt->execute([':tnum' => $tempCaseNo]);
            if ($dupCaseStmt->fetchColumn() !== false) {
                throw new RuntimeException('Temporary Case Number "' . $tempCaseNo . '" is already registered.', 409);
            }

            $caseStmt = $pdo->prepare(
                "INSERT INTO cases (
                    temporary_case_number, permanent_case_number, permanent_number_year,
                    case_type, case_title, filing_date,
                    original_court_id, current_court_id, case_status_code,
                    filing_staff_id, intended_sealing_section_id, registered_section_id,
                    registered_table_id, party_summary, registration_remarks, submission_token,
                    created_by
                 ) VALUES (
                    :temp_num, NULL, NULL,
                    :ctype, :ctitle, :fdate,
                    :orig_cid, :curr_cid, 'TEMP_REGISTERED',
                    :fstaff, :seal_sid, :reg_sid,
                    :reg_tid, :party, :remarks, :sub_tok,
                    :cby
                 )
                 RETURNING case_id"
            );
            $caseStmt->bindValue(':temp_num', $tempCaseNo, PDO::PARAM_STR);
            $caseStmt->bindValue(':ctype', $caseType, PDO::PARAM_STR);
            $caseStmt->bindValue(':ctitle', $caseTitle, PDO::PARAM_STR);
            $caseStmt->bindValue(':fdate', $filingDate, PDO::PARAM_STR);
            $caseStmt->bindValue(':orig_cid', $dest['court_id'], PDO::PARAM_INT);
            $caseStmt->bindValue(':curr_cid', $dest['court_id'], PDO::PARAM_INT);
            $caseStmt->bindValue(':fstaff', $ctx['staff_id'], PDO::PARAM_INT);
            $caseStmt->bindValue(':seal_sid', $dest['sealing_section_id'], PDO::PARAM_INT);
            $caseStmt->bindValue(':reg_sid', $ctx['section_id'], PDO::PARAM_INT);
            $caseStmt->bindValue(':reg_tid', $ctx['table_id'], $ctx['table_id'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $caseStmt->bindValue(':party', $partySummary, $partySummary === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $caseStmt->bindValue(':remarks', $regRemarks, $regRemarks === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $caseStmt->bindValue(':sub_tok', $subToken, $subToken === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $caseStmt->bindValue(':cby', $ctx['user_id'], PDO::PARAM_INT);
            $caseStmt->execute();
            $caseId = (int) $caseStmt->fetchColumn();

            $bundleRef = self::generateBundleReferenceForCase($caseId);

            $bundleTrackedId = (int) $pdo->query(
                "INSERT INTO tracked_entities (entity_kind) VALUES ('CASE_BUNDLE') RETURNING tracked_entity_id"
            )->fetchColumn();

            $bundleStmt = $pdo->prepare(
                "INSERT INTO case_bundles (
                    tracked_entity_id, case_id, bundle_reference_number,
                    bundle_registration_date, responsible_court_id,
                    current_section_id, current_table_id, current_custodian_staff_id,
                    current_movement_status, last_verified_at, created_by
                 ) VALUES (
                    :teid, :cid, :bref,
                    :rdate, :resp_cid,
                    :curr_sid, :curr_tid, :cust_staff,
                    'REGISTERED', NOW(), :cby
                 )
                 RETURNING bundle_id"
            );
            $bundleStmt->bindValue(':teid', $bundleTrackedId, PDO::PARAM_INT);
            $bundleStmt->bindValue(':cid', $caseId, PDO::PARAM_INT);
            $bundleStmt->bindValue(':bref', $bundleRef, PDO::PARAM_STR);
            $bundleStmt->bindValue(':rdate', $filingDate, PDO::PARAM_STR);
            $bundleStmt->bindValue(':resp_cid', $dest['court_id'], PDO::PARAM_INT);
            $bundleStmt->bindValue(':curr_sid', $ctx['section_id'], PDO::PARAM_INT);
            $bundleStmt->bindValue(':curr_tid', $ctx['table_id'], $ctx['table_id'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $bundleStmt->bindValue(':cust_staff', $ctx['staff_id'], PDO::PARAM_INT);
            $bundleStmt->bindValue(':cby', $ctx['user_id'], PDO::PARAM_INT);
            $bundleStmt->execute();
            $bundleId = (int) $bundleStmt->fetchColumn();

            self::insertInitialCustodyEvent(
                $pdo,
                $bundleTrackedId,
                $ctx['section_id'],
                $ctx['table_id'],
                $ctx['staff_id'],
                $ctx['user_id'],
                'Initial physical bundle custody recorded at Common Filing registration.'
            );

            $bundleQrRes = QrCodeService::ensureActiveQrInTransaction(
                $pdo,
                $bundleTrackedId,
                'CASE_BUNDLE',
                $ctx,
                [
                    'case_id'                 => $caseId,
                    'bundle_id'               => $bundleId,
                    'bundle_reference_number' => $bundleRef,
                    'source'                  => 'CASE_REGISTRATION',
                ],
                $ip
            );

            $docIds = [];
            $docQrIds = [];
            $indexEntries = [];
            $seq = 1;
            $docTeInsert = $pdo->prepare("INSERT INTO tracked_entities (entity_kind) VALUES ('DOCUMENT') RETURNING tracked_entity_id");
            $docInsert = $pdo->prepare(
                "INSERT INTO documents (
                    tracked_entity_id, case_id, bundle_id, document_type_id,
                    document_title, document_description, page_count, bundle_order_index,
                    registration_date, physical_presence_status,
                    current_section_id, current_table_id, current_custodian_staff_id,
                    current_movement_status, last_verified_at, created_by
                 ) VALUES (
                    :teid, :cid, :bid, :dtid,
                    :dtitle, :ddesc, :pcount, :order_idx,
                    :rdate, 'IN_BUNDLE',
                    :curr_sid, :curr_tid, :cust_staff,
                    'REGISTERED', NOW(), :cby
                 )
                 RETURNING document_id"
            );

            foreach ($validatedDocs as $doc) {
                $docTeInsert->execute();
                $docTrackedId = (int) $docTeInsert->fetchColumn();

                $docInsert->bindValue(':teid', $docTrackedId, PDO::PARAM_INT);
                $docInsert->bindValue(':cid', $caseId, PDO::PARAM_INT);
                $docInsert->bindValue(':bid', $bundleId, PDO::PARAM_INT);
                $docInsert->bindValue(':dtid', $doc['document_type_id'], PDO::PARAM_INT);
                $docInsert->bindValue(':dtitle', $doc['document_title'], PDO::PARAM_STR);
                $docInsert->bindValue(':ddesc', $doc['document_description'], $doc['document_description'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
                $docInsert->bindValue(':pcount', $doc['page_count'], $doc['page_count'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
                $docInsert->bindValue(':order_idx', $doc['bundle_order_index'], PDO::PARAM_INT);
                $docInsert->bindValue(':rdate', $filingDate, PDO::PARAM_STR);
                $docInsert->bindValue(':curr_sid', $ctx['section_id'], PDO::PARAM_INT);
                $docInsert->bindValue(':curr_tid', $ctx['table_id'], $ctx['table_id'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
                $docInsert->bindValue(':cust_staff', $ctx['staff_id'], PDO::PARAM_INT);
                $docInsert->bindValue(':cby', $ctx['user_id'], PDO::PARAM_INT);
                $docInsert->execute();

                $docId = (int) $docInsert->fetchColumn();
                $docIds[] = $docId;

                self::insertInitialCustodyEvent(
                    $pdo,
                    $docTrackedId,
                    $ctx['section_id'],
                    $ctx['table_id'],
                    $ctx['staff_id'],
                    $ctx['user_id'],
                    'Initial individual physical document registered inside bundle ' . $bundleRef . '.'
                );

                $docQrRes = QrCodeService::ensureActiveQrInTransaction(
                    $pdo,
                    $docTrackedId,
                    'DOCUMENT',
                    $ctx,
                    [
                        'case_id'            => $caseId,
                        'bundle_id'          => $bundleId,
                        'document_id'        => $docId,
                        'document_reference' => QrCodeService::documentReferenceForId($docId),
                        'order_index'        => $doc['bundle_order_index'],
                        'source'             => 'CASE_REGISTRATION',
                    ],
                    $ip
                );
                $docQrIds[] = (int) $docQrRes['qr']['qr_id'];

                $indexEntries[] = [
                    'document_id'      => $docId,
                    'sequence_no'      => $seq++,
                    'page_range_label' => $doc['page_count'] !== null ? ($doc['page_count'] . ' pp.') : null,
                    'entry_notes'      => $doc['document_description'],
                ];

                AuditService::log(
                    $pdo,
                    $ctx['user_id'],
                    'BUNDLE_DOCUMENT',
                    'DOCUMENT_REGISTERED',
                    'documents',
                    (string) $docId,
                    null,
                    [
                        'scope'         => $ctx['scope_label'],
                        'case_id'       => $caseId,
                        'bundle_id'     => $bundleId,
                        'order_index'   => $doc['bundle_order_index'],
                        'document_type' => $doc['type_code'],
                        'result'        => 'SUCCESS',
                    ],
                    $ip
                );
            }

            $indexInfo = DocumentIndexService::createIndexVersionInTransaction(
                $pdo,
                $bundleId,
                $indexEntries,
                'Initial Common Filing registration index',
                $ctx['user_id']
            );

            AuditService::log(
                $pdo,
                $ctx['user_id'],
                'BUNDLE_DOCUMENT',
                'BUNDLE_REGISTERED',
                'case_bundles',
                (string) $bundleId,
                null,
                [
                    'scope'                   => $ctx['scope_label'],
                    'case_id'                 => $caseId,
                    'bundle_reference_number' => $bundleRef,
                    'custody_section'         => 'DIST-COMMON-FILING',
                    'movement_status'         => 'REGISTERED',
                    'result'                  => 'SUCCESS',
                ],
                $ip
            );

            AuditService::log(
                $pdo,
                $ctx['user_id'],
                'BUNDLE_DOCUMENT',
                'DOCUMENT_INDEX_CREATED',
                'document_index_versions',
                (string) $indexInfo['index_version_id'],
                null,
                [
                    'scope'          => $ctx['scope_label'],
                    'bundle_id'      => $bundleId,
                    'version_number' => $indexInfo['version_number'],
                    'document_count' => count($docIds),
                    'result'         => 'SUCCESS',
                ],
                $ip
            );

            AuditService::log(
                $pdo,
                $ctx['user_id'],
                'CASE_REGISTRATION',
                'CASE_REGISTERED',
                'cases',
                (string) $caseId,
                null,
                [
                    'scope'                       => $ctx['scope_label'],
                    'temporary_case_number'       => $tempCaseNo,
                    'intended_court_code'         => $dest['court_code'],
                    'intended_sealing_section_id' => $dest['sealing_section_id'],
                    'bundle_id'                   => $bundleId,
                    'bundle_qr_id'                => (int) $bundleQrRes['qr']['qr_id'],
                    'document_count'              => count($docIds),
                    'document_qr_count'           => count($docQrIds),
                    'result'                      => 'SUCCESS',
                ],
                $ip
            );

            $pdo->commit();

            return [
                'case_id'                 => $caseId,
                'bundle_id'               => $bundleId,
                'bundle_qr_id'            => (int) $bundleQrRes['qr']['qr_id'],
                'temporary_case_number'   => $tempCaseNo,
                'bundle_reference_number' => $bundleRef,
                'document_ids'            => $docIds,
                'document_qr_ids'         => $docQrIds,
            ];
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ((string) $e->getCode() === '23505') {
                AuditService::log(
                    $pdo,
                    $ctx['user_id'],
                    'CASE_REGISTRATION',
                    'DUPLICATE_REGISTRATION_REJECTED',
                    'cases',
                    $tempCaseNo,
                    null,
                    [
                        'scope'                   => $ctx['scope_label'],
                        'temporary_case_number'   => $tempCaseNo,
                        'bundle_reference_number' => $bundleRef,
                        'sqlstate'                => '23505',
                        'result'                  => 'DENIED',
                    ],
                    $ip
                );
                throw new RuntimeException('Duplicate registration rejected: Temporary Case Number, Bundle Reference, or Submission Token is already recorded.');
            }
            throw $e;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ((int) $e->getCode() === 409) {
                AuditService::log(
                    $pdo,
                    $ctx['user_id'],
                    'CASE_REGISTRATION',
                    'DUPLICATE_REGISTRATION_REJECTED',
                    'cases',
                    $tempCaseNo,
                    null,
                    [
                        'scope'                   => $ctx['scope_label'],
                        'temporary_case_number'   => $tempCaseNo,
                        'bundle_reference_number' => $bundleRef,
                        'reason'                  => $e->getMessage(),
                        'result'                  => 'DENIED',
                    ],
                    $ip
                );
            }
            throw $e;
        }
    }

    /**
     * Perform an authorised pre-dispatch correction preserving immutable IDs, historical index versions, and audit history.
     *
     * @param array<string, mixed> $input
     * @param array<int, array<string, mixed>> $rawDocuments
     */
    public static function correctRegistration(
        PDO $pdo,
        array $authUser,
        int $caseId,
        array $input,
        array $rawDocuments,
        ?string $ip
    ): int {
        $ctx = self::assertCommonFilingContext($authUser, true);
        self::assertCommonFilingUnitActive($pdo, $ctx['section_id'], $ctx['table_id']);
        self::rejectObsoleteVolumeInputs($input);

        $correctionReason = Validator::requireNonEmpty((string) ($input['correction_reason'] ?? ''), 'Correction Reason', 255);
        if (mb_strlen($correctionReason, 'UTF-8') < 3) {
            throw new InvalidArgumentException('Correction Reason must be at least 3 characters.');
        }

        $caseType = self::validateCaseType($input['case_type'] ?? '');
        $caseTitle = Validator::requireNonEmpty((string) ($input['case_title'] ?? ''), 'Case Subject / Title', 255);
        $filingDate = self::validateFilingDate($input['filing_date'] ?? '');
        $partySummary = self::optionalCleanText($input['party_summary'] ?? null, 255);
        $regRemarks = self::optionalCleanText($input['registration_remarks'] ?? null, 2000);

        $dest = self::validateDestinationCourtAndSealing(
            $pdo,
            $input['court_id'] ?? null,
            $input['intended_sealing_section_id'] ?? null
        );
        $validatedDocs = self::validateDocumentsList($pdo, $rawDocuments, true);

        $pdo->beginTransaction();
        try {
            $lockStmt = $pdo->prepare(
                'SELECT c.*, cb.bundle_id, cb.tracked_entity_id AS bundle_tracked_entity_id,
                        cb.bundle_reference_number, cb.current_section_id AS bundle_section_id,
                        cb.current_movement_status
                 FROM cases c
                 JOIN case_bundles cb ON cb.case_id = c.case_id
                 WHERE c.case_id = :cid
                   AND c.registered_section_id = :cf_sid
                 FOR UPDATE OF c, cb'
            );
            $lockStmt->execute([':cid' => $caseId, ':cf_sid' => $ctx['section_id']]);
            $current = $lockStmt->fetch();

            if ($current === false) {
                throw new RuntimeException('Case record not found within Common Filing registration scope.');
            }

            if (
                isset($input['temporary_case_number'])
                && trim((string) $input['temporary_case_number']) !== ''
                && strtoupper(trim((string) $input['temporary_case_number'])) !== (string) $current['temporary_case_number']
            ) {
                throw new RuntimeException('Temporary Case Number cannot be overwritten during standard registration correction.');
            }

            if ($current['permanent_case_number'] !== null) {
                throw new RuntimeException('Case already has an assigned permanent number and cannot be modified in Common Filing.');
            }

            if (
                (int) $current['bundle_section_id'] !== $ctx['section_id']
                || (string) $current['current_movement_status'] !== 'REGISTERED'
            ) {
                throw new RuntimeException('Correction blocked: case bundle is no longer in pre-dispatch Common Filing custody.');
            }

            $bundleId = (int) $current['bundle_id'];
            $mvCheck = $pdo->prepare(
                'SELECT 1
                 FROM movements
                 WHERE tracked_entity_id = :bteid
                    OR tracked_entity_id IN (SELECT tracked_entity_id FROM documents WHERE bundle_id = :bid)
                 LIMIT 1'
            );
            $mvCheck->execute([':bteid' => (int) $current['bundle_tracked_entity_id'], ':bid' => $bundleId]);
            if ($mvCheck->fetchColumn() !== false) {
                throw new RuntimeException('Correction blocked: operational dispatch movements already exist for this bundle or its documents.');
            }

            // Lock existing registered documents in this bundle and verify none are removed
            $existingDocsStmt = $pdo->prepare(
                'SELECT document_id, document_type_id, document_title, document_description, page_count, bundle_order_index
                 FROM documents
                 WHERE bundle_id = :bid
                 ORDER BY bundle_order_index ASC
                 FOR UPDATE'
            );
            $existingDocsStmt->execute([':bid' => $bundleId]);
            $existingDocs = [];
            foreach ($existingDocsStmt->fetchAll() as $ed) {
                $existingDocs[(int) $ed['document_id']] = $ed;
            }

            $submittedExistingIds = [];
            foreach ($validatedDocs as $vd) {
                if ($vd['document_id'] !== null) {
                    if (!isset($existingDocs[$vd['document_id']])) {
                        throw new RuntimeException('Submitted document ID #' . $vd['document_id'] . ' does not belong to this case bundle.');
                    }
                    if (isset($submittedExistingIds[$vd['document_id']])) {
                        throw new RuntimeException('Duplicate existing document entry submitted.');
                    }
                    $submittedExistingIds[$vd['document_id']] = true;
                }
            }

            if (count($submittedExistingIds) !== count($existingDocs)) {
                throw new RuntimeException(
                    'Registered documents cannot be deleted under judicial retention rules. Update existing entries or add new documents.'
                );
            }

            $beforeState = [
                'case_type'                   => $current['case_type'],
                'case_title'                  => $current['case_title'],
                'filing_date'                 => $current['filing_date'],
                'original_court_id'           => (int) $current['original_court_id'],
                'intended_sealing_section_id' => $current['intended_sealing_section_id'] !== null ? (int) $current['intended_sealing_section_id'] : null,
                'party_summary'               => $current['party_summary'],
                'registration_remarks'        => $current['registration_remarks'],
                'document_count'              => count($existingDocs),
            ];

            $updCase = $pdo->prepare(
                'UPDATE cases
                 SET case_type = :ctype,
                     case_title = :ctitle,
                     filing_date = :fdate,
                     original_court_id = :orig_cid,
                     current_court_id = :curr_cid,
                     intended_sealing_section_id = :seal_sid,
                     party_summary = :party,
                     registration_remarks = :remarks,
                     updated_by = :uby
                 WHERE case_id = :cid'
            );
            $updCase->bindValue(':ctype', $caseType, PDO::PARAM_STR);
            $updCase->bindValue(':ctitle', $caseTitle, PDO::PARAM_STR);
            $updCase->bindValue(':fdate', $filingDate, PDO::PARAM_STR);
            $updCase->bindValue(':orig_cid', $dest['court_id'], PDO::PARAM_INT);
            $updCase->bindValue(':curr_cid', $dest['court_id'], PDO::PARAM_INT);
            $updCase->bindValue(':seal_sid', $dest['sealing_section_id'], PDO::PARAM_INT);
            $updCase->bindValue(':party', $partySummary, $partySummary === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $updCase->bindValue(':remarks', $regRemarks, $regRemarks === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $updCase->bindValue(':uby', $ctx['user_id'], PDO::PARAM_INT);
            $updCase->bindValue(':cid', $caseId, PDO::PARAM_INT);
            $updCase->execute();

            $updBundle = $pdo->prepare(
                'UPDATE case_bundles
                 SET responsible_court_id = :resp_cid,
                     bundle_registration_date = :rdate,
                     updated_by = :uby
                 WHERE bundle_id = :bid'
            );
            $updBundle->bindValue(':resp_cid', $dest['court_id'], PDO::PARAM_INT);
            $updBundle->bindValue(':rdate', $filingDate, PDO::PARAM_STR);
            $updBundle->bindValue(':uby', $ctx['user_id'], PDO::PARAM_INT);
            $updBundle->bindValue(':bid', $bundleId, PDO::PARAM_INT);
            $updBundle->execute();

            // Temporarily shift bundle_order_index on existing docs to allow safe reordering without uq_documents_bundle_order collisions
            if (count($existingDocs) > 0) {
                $pdo->prepare('UPDATE documents SET bundle_order_index = bundle_order_index + 100000 WHERE bundle_id = :bid')
                    ->execute([':bid' => $bundleId]);
            }

            $updDocStmt = $pdo->prepare(
                'UPDATE documents
                 SET document_type_id = :dtid,
                     document_title = :dtitle,
                     document_description = :ddesc,
                     page_count = :pcount,
                     bundle_order_index = :order_idx,
                     registration_date = :rdate,
                     updated_by = :uby
                 WHERE document_id = :did AND bundle_id = :bid'
            );
            $newTeInsert = $pdo->prepare("INSERT INTO tracked_entities (entity_kind) VALUES ('DOCUMENT') RETURNING tracked_entity_id");
            $newDocInsert = $pdo->prepare(
                "INSERT INTO documents (
                    tracked_entity_id, case_id, bundle_id, document_type_id,
                    document_title, document_description, page_count, bundle_order_index,
                    registration_date, physical_presence_status,
                    current_section_id, current_table_id, current_custodian_staff_id,
                    current_movement_status, last_verified_at, created_by
                 ) VALUES (
                    :teid, :cid, :bid, :dtid,
                    :dtitle, :ddesc, :pcount, :order_idx,
                    :rdate, 'IN_BUNDLE',
                    :curr_sid, :curr_tid, :cust_staff,
                    'REGISTERED', NOW(), :cby
                 )
                 RETURNING document_id"
            );

            $indexEntries = [];
            $seq = 1;
            $addedDocCount = 0;

            foreach ($validatedDocs as $doc) {
                if ($doc['document_id'] !== null) {
                    $did = $doc['document_id'];
                    $updDocStmt->bindValue(':dtid', $doc['document_type_id'], PDO::PARAM_INT);
                    $updDocStmt->bindValue(':dtitle', $doc['document_title'], PDO::PARAM_STR);
                    $updDocStmt->bindValue(':ddesc', $doc['document_description'], $doc['document_description'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
                    $updDocStmt->bindValue(':pcount', $doc['page_count'], $doc['page_count'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
                    $updDocStmt->bindValue(':order_idx', $doc['bundle_order_index'], PDO::PARAM_INT);
                    $updDocStmt->bindValue(':rdate', $filingDate, PDO::PARAM_STR);
                    $updDocStmt->bindValue(':uby', $ctx['user_id'], PDO::PARAM_INT);
                    $updDocStmt->bindValue(':did', $did, PDO::PARAM_INT);
                    $updDocStmt->bindValue(':bid', $bundleId, PDO::PARAM_INT);
                    $updDocStmt->execute();
                } else {
                    $newTeInsert->execute();
                    $newTeId = (int) $newTeInsert->fetchColumn();

                    $newDocInsert->bindValue(':teid', $newTeId, PDO::PARAM_INT);
                    $newDocInsert->bindValue(':cid', $caseId, PDO::PARAM_INT);
                    $newDocInsert->bindValue(':bid', $bundleId, PDO::PARAM_INT);
                    $newDocInsert->bindValue(':dtid', $doc['document_type_id'], PDO::PARAM_INT);
                    $newDocInsert->bindValue(':dtitle', $doc['document_title'], PDO::PARAM_STR);
                    $newDocInsert->bindValue(':ddesc', $doc['document_description'], $doc['document_description'] === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
                    $newDocInsert->bindValue(':pcount', $doc['page_count'], $doc['page_count'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
                    $newDocInsert->bindValue(':order_idx', $doc['bundle_order_index'], PDO::PARAM_INT);
                    $newDocInsert->bindValue(':rdate', $filingDate, PDO::PARAM_STR);
                    $newDocInsert->bindValue(':curr_sid', $ctx['section_id'], PDO::PARAM_INT);
                    $newDocInsert->bindValue(':curr_tid', $ctx['table_id'], $ctx['table_id'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
                    $newDocInsert->bindValue(':cust_staff', $ctx['staff_id'], PDO::PARAM_INT);
                    $newDocInsert->bindValue(':cby', $ctx['user_id'], PDO::PARAM_INT);
                    $newDocInsert->execute();
                    $did = (int) $newDocInsert->fetchColumn();
                    $addedDocCount++;

                    self::insertInitialCustodyEvent(
                        $pdo,
                        $newTeId,
                        $ctx['section_id'],
                        $ctx['table_id'],
                        $ctx['staff_id'],
                        $ctx['user_id'],
                        'Additional document added during pre-dispatch Common Filing correction: ' . $correctionReason
                    );

                    QrCodeService::ensureActiveQrInTransaction(
                        $pdo,
                        $newTeId,
                        'DOCUMENT',
                        $ctx,
                        [
                            'case_id'            => $caseId,
                            'bundle_id'          => $bundleId,
                            'document_id'        => $did,
                            'document_reference' => QrCodeService::documentReferenceForId($did),
                            'order_index'        => $doc['bundle_order_index'],
                            'source'             => 'PRE_DISPATCH_CORRECTION',
                        ],
                        $ip
                    );

                    AuditService::log(
                        $pdo,
                        $ctx['user_id'],
                        'BUNDLE_DOCUMENT',
                        'DOCUMENT_REGISTERED',
                        'documents',
                        (string) $did,
                        null,
                        [
                            'scope'       => $ctx['scope_label'],
                            'case_id'     => $caseId,
                            'bundle_id'   => $bundleId,
                            'order_index' => $doc['bundle_order_index'],
                            'result'      => 'SUCCESS',
                        ],
                        $ip
                    );
                }

                $indexEntries[] = [
                    'document_id'      => $did,
                    'sequence_no'      => $seq++,
                    'page_range_label' => $doc['page_count'] !== null ? ($doc['page_count'] . ' pp.') : null,
                    'entry_notes'      => $doc['document_description'],
                ];
            }

            $newIndex = DocumentIndexService::createIndexVersionInTransaction(
                $pdo,
                $bundleId,
                $indexEntries,
                $correctionReason,
                $ctx['user_id']
            );

            AuditService::log(
                $pdo,
                $ctx['user_id'],
                'BUNDLE_DOCUMENT',
                'DOCUMENT_INDEX_REVISED',
                'document_index_versions',
                (string) $newIndex['index_version_id'],
                null,
                [
                    'scope'          => $ctx['scope_label'],
                    'bundle_id'               => $bundleId,
                    'version_number'          => $newIndex['version_number'],
                    'change_reason'           => $correctionReason,
                    'document_count'          => count($indexEntries),
                    'added_docs'              => $addedDocCount,
                    'added_docs_qr_generated' => $addedDocCount,
                    'result'                  => 'SUCCESS',
                ],
                $ip
            );

            AuditService::log(
                $pdo,
                $ctx['user_id'],
                'CASE_REGISTRATION',
                'CASE_REGISTRATION_CORRECTED',
                'cases',
                (string) $caseId,
                $beforeState,
                [
                    'scope'                       => $ctx['scope_label'],
                    'temporary_case_number'       => $current['temporary_case_number'],
                    'case_type'                   => $caseType,
                    'case_title'                  => $caseTitle,
                    'filing_date'                 => $filingDate,
                    'intended_court_code'         => $dest['court_code'],
                    'intended_sealing_section_id' => $dest['sealing_section_id'],
                    'party_summary'               => $partySummary,
                    'registration_remarks'        => $regRemarks,
                    'document_count'              => count($indexEntries),
                    'index_version'               => $newIndex['version_number'],
                    'correction_reason'           => $correctionReason,
                    'result'                      => 'SUCCESS',
                ],
                $ip
            );

            $pdo->commit();
            return (int) $newIndex['version_number'];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Search & filter registered cases within Common Filing registration scope.
     *
     * @param array{search?: string, court_id?: ?int, status?: string, date_from?: string, date_to?: string} $filters
     * @return array{rows: array<int, array<string, mixed>>, total: int, page: int, per_page: int, total_pages: int}
     */
    public static function listRegisteredCases(
        PDO $pdo,
        int $cfSectionId,
        array $filters = [],
        int $page = 1,
        int $perPage = 15
    ): array {
        $where = ['c.registered_section_id = :cf_sid'];
        $params = [':cf_sid' => $cfSectionId];

        $search = Validator::cleanString((string) ($filters['search'] ?? ''), 100);
        if ($search !== '') {
            $where[] = '(c.temporary_case_number ILIKE :search OR c.case_title ILIKE :search OR COALESCE(c.party_summary, \'\') ILIKE :search OR cb.bundle_reference_number ILIKE :search)';
            $params[':search'] = '%' . $search . '%';
        }

        if (!empty($filters['court_id'])) {
            $where[] = 'c.original_court_id = :cid';
            $params[':cid'] = (int) $filters['court_id'];
        }

        $status = Validator::cleanString((string) ($filters['status'] ?? ''), 40);
        if ($status !== '') {
            $where[] = 'c.case_status_code = :status';
            $params[':status'] = $status;
        }

        $dateFrom = Validator::cleanString((string) ($filters['date_from'] ?? ''), 10);
        if ($dateFrom !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
            $where[] = 'c.filing_date >= :dfrom';
            $params[':dfrom'] = $dateFrom;
        }

        $dateTo = Validator::cleanString((string) ($filters['date_to'] ?? ''), 10);
        if ($dateTo !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
            $where[] = 'c.filing_date <= :dto';
            $params[':dto'] = $dateTo;
        }

        $whereSql = 'WHERE ' . implode(' AND ', $where);

        $countStmt = $pdo->prepare(
            "SELECT COUNT(*)
             FROM cases c
             JOIN case_bundles cb ON cb.case_id = c.case_id
             $whereSql"
        );
        foreach ($params as $k => $v) {
            $countStmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $countStmt->execute();
        $total = (int) $countStmt->fetchColumn();

        $perPage = max(1, min(100, $perPage));
        $totalPages = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($page, $totalPages));
        $offset = ($page - 1) * $perPage;

        $stmt = $pdo->prepare(
            "SELECT c.case_id, c.temporary_case_number, c.permanent_case_number,
                    c.case_type, c.case_title, c.filing_date, c.case_status_code, c.created_at,
                    cs.status_name,
                    dc.court_id AS destination_court_id, dc.court_code AS destination_court_code, dc.court_name AS destination_court_name,
                    seal.section_name AS destination_sealing_name,
                    cb.bundle_id, cb.bundle_reference_number, cb.current_movement_status,
                    (SELECT COUNT(*) FROM documents d WHERE d.bundle_id = cb.bundle_id) AS document_count,
                    EXISTS (SELECT 1 FROM qr_codes qb WHERE qb.tracked_entity_id = cb.tracked_entity_id AND qb.qr_status = 'ACTIVE') AS bundle_has_qr,
                    (SELECT COUNT(*) FROM documents d
                     WHERE d.bundle_id = cb.bundle_id
                       AND NOT EXISTS (SELECT 1 FROM qr_codes qd WHERE qd.tracked_entity_id = d.tracked_entity_id AND qd.qr_status = 'ACTIVE')) AS missing_doc_qr_count,
                    s.full_name AS registered_by_name, u.username AS registered_by_username
             FROM cases c
             JOIN case_statuses cs ON cs.status_code = c.case_status_code
             JOIN courts dc ON dc.court_id = c.original_court_id
             LEFT JOIN sections seal ON seal.section_id = c.intended_sealing_section_id
             JOIN case_bundles cb ON cb.case_id = c.case_id
             JOIN staff s ON s.staff_id = c.filing_staff_id
             JOIN users u ON u.user_id = c.created_by
             $whereSql
             ORDER BY c.created_at DESC, c.case_id DESC
             LIMIT :lim OFFSET :off"
        );
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->bindValue(':lim', $perPage, PDO::PARAM_INT);
        $stmt->bindValue(':off', $offset, PDO::PARAM_INT);
        $stmt->execute();

        return [
            'rows'        => $stmt->fetchAll(),
            'total'       => $total,
            'page'        => $page,
            'per_page'    => $perPage,
            'total_pages' => $totalPages,
        ];
    }

    /**
     * Retrieve full case details strictly within Common Filing registration scope.
     *
     * @return array<string, mixed>|null
     */
    public static function getRegisteredCaseDetails(PDO $pdo, int $cfSectionId, int $caseId): ?array
    {
        $stmt = $pdo->prepare(
            "SELECT c.*, cs.status_name,
                    dc.court_code AS destination_court_code, dc.court_name AS destination_court_name,
                    seal.section_code AS destination_sealing_code, seal.section_name AS destination_sealing_name,
                    regsec.section_code AS registered_section_code, regsec.section_name AS registered_section_name,
                    regtbl.table_code AS registered_table_code, regtbl.table_name AS registered_table_name,
                    fst.employee_code AS filing_staff_code, fst.full_name AS filing_staff_name,
                    cu.username AS created_by_username, uu.username AS updated_by_username
             FROM cases c
             JOIN case_statuses cs ON cs.status_code = c.case_status_code
             JOIN courts dc ON dc.court_id = c.original_court_id
             LEFT JOIN sections seal ON seal.section_id = c.intended_sealing_section_id
             LEFT JOIN sections regsec ON regsec.section_id = c.registered_section_id
             LEFT JOIN section_tables regtbl ON regtbl.table_id = c.registered_table_id
             JOIN staff fst ON fst.staff_id = c.filing_staff_id
             JOIN users cu ON cu.user_id = c.created_by
             LEFT JOIN users uu ON uu.user_id = c.updated_by
             WHERE c.case_id = :cid
               AND c.registered_section_id = :cf_sid
             LIMIT 1"
        );
        $stmt->execute([':cid' => $caseId, ':cf_sid' => $cfSectionId]);
        $case = $stmt->fetch();
        if ($case === false) {
            return null;
        }

        $bundleStmt = $pdo->prepare(
            "SELECT cb.*,
                    csec.section_code AS custody_section_code, csec.section_name AS custody_section_name,
                    ctbl.table_code AS custody_table_code, ctbl.table_name AS custody_table_name,
                    cst.employee_code AS custodian_employee_code, cst.full_name AS custodian_full_name,
                    CASE WHEN EXISTS (
                        SELECT 1 FROM qr_codes qr WHERE qr.tracked_entity_id = cb.tracked_entity_id AND qr.qr_status = 'ACTIVE'
                    ) THEN 'ISSUED' ELSE 'PENDING' END AS qr_status
             FROM case_bundles cb
             LEFT JOIN sections csec ON csec.section_id = cb.current_section_id
             LEFT JOIN section_tables ctbl ON ctbl.table_id = cb.current_table_id
             LEFT JOIN staff cst ON cst.staff_id = cb.current_custodian_staff_id
             WHERE cb.case_id = :cid
             LIMIT 1"
        );
        $bundleStmt->execute([':cid' => $caseId]);
        $bundle = $bundleStmt->fetch();
        if ($bundle === false) {
            return null;
        }

        $bundleId = (int) $bundle['bundle_id'];

        $docStmt = $pdo->prepare(
            "SELECT d.*, dt.type_code, dt.type_name,
                    CASE WHEN EXISTS (
                        SELECT 1 FROM qr_codes qr WHERE qr.tracked_entity_id = d.tracked_entity_id AND qr.qr_status = 'ACTIVE'
                    ) THEN 'ISSUED' ELSE 'PENDING' END AS qr_status
             FROM documents d
             JOIN document_types dt ON dt.document_type_id = d.document_type_id
             WHERE d.bundle_id = :bid
             ORDER BY d.bundle_order_index ASC"
        );
        $docStmt->execute([':bid' => $bundleId]);
        $documents = $docStmt->fetchAll();

        $indexVersions = DocumentIndexService::listIndexVersionsForBundle($pdo, $bundleId);

        $custodyStmt = $pdo->prepare(
            "SELECT ch.*, s.section_name AS custody_section_name, tbl.table_name AS custody_table_name,
                    st.full_name AS custodian_name, u.username AS verified_by_username
             FROM custody_history ch
             LEFT JOIN sections s ON s.section_id = ch.custody_section_id
             LEFT JOIN section_tables tbl ON tbl.table_id = ch.custody_table_id
             LEFT JOIN staff st ON st.staff_id = ch.custodian_staff_id
             JOIN users u ON u.user_id = ch.verified_by_user_id
             WHERE ch.tracked_entity_id = :bteid
             ORDER BY ch.verified_at DESC, ch.custody_event_id DESC"
        );
        $custodyStmt->execute([':bteid' => (int) $bundle['tracked_entity_id']]);
        $custodyHistory = $custodyStmt->fetchAll();

        $mvStmt = $pdo->prepare(
            'SELECT COUNT(*)
             FROM movements
             WHERE tracked_entity_id = :bteid
                OR tracked_entity_id IN (SELECT tracked_entity_id FROM documents WHERE bundle_id = :bid)'
        );
        $mvStmt->execute([':bteid' => (int) $bundle['tracked_entity_id'], ':bid' => $bundleId]);
        $movementCount = (int) $mvStmt->fetchColumn();

        $auditStmt = $pdo->prepare(
            "SELECT al.audit_log_id, al.module_code, al.action_type, al.target_table,
                    al.target_record_id, al.before_state, al.after_state, al.occurred_at,
                    u.username AS actor_username, st.full_name AS actor_name
             FROM audit_logs al
             LEFT JOIN users u ON u.user_id = al.actor_user_id
             LEFT JOIN staff st ON st.staff_id = u.staff_id
             WHERE (al.target_table = 'cases' AND al.target_record_id = :cid_str)
                OR (al.target_table = 'case_bundles' AND al.target_record_id = :bid_str)
                OR (al.target_table = 'document_index_versions' AND al.target_record_id IN (
                    SELECT index_version_id::TEXT FROM document_index_versions WHERE bundle_id = :bid_iv
                ))
             ORDER BY al.occurred_at DESC, al.audit_log_id DESC"
        );
        $auditStmt->execute([
            ':cid_str' => (string) $caseId,
            ':bid_str' => (string) $bundleId,
            ':bid_iv'  => $bundleId,
        ]);
        $auditTrail = $auditStmt->fetchAll();

        $canCorrect = $case['permanent_case_number'] === null
            && (int) $bundle['current_section_id'] === $cfSectionId
            && (string) $bundle['current_movement_status'] === 'REGISTERED'
            && $movementCount === 0;

        return [
            'case'            => $case,
            'bundle'          => $bundle,
            'documents'       => $documents,
            'index_versions'  => $indexVersions,
            'custody_history' => $custodyHistory,
            'movement_count'  => $movementCount,
            'audit_trail'     => $auditTrail,
            'can_correct'     => $canCorrect,
        ];
    }

    private static function assertCommonFilingUnitActive(PDO $pdo, int $sectionId, ?int $tableId): void
    {
        $secStmt = $pdo->prepare(
            "SELECT s.is_active
             FROM sections s
             JOIN section_types st ON st.section_type_id = s.section_type_id
             WHERE s.section_id = :sid
               AND s.scope_level = 'DISTRICT'
               AND st.type_code = 'COMMON_FILING'
             LIMIT 1"
        );
        $secStmt->execute([':sid' => $sectionId]);
        if ($secStmt->fetchColumn() !== true) {
            throw new RuntimeException('Common Filing Section is inactive or invalid.');
        }

        if ($tableId !== null) {
            $tblStmt = $pdo->prepare(
                'SELECT is_active FROM section_tables WHERE table_id = :tid AND section_id = :sid AND court_id IS NULL LIMIT 1'
            );
            $tblStmt->execute([':tid' => $tableId, ':sid' => $sectionId]);
            if ($tblStmt->fetchColumn() !== true) {
                throw new RuntimeException('Assigned Common Filing work table is inactive or invalid.');
            }
        }
    }

    /**
     * Reject any manual bundle or obsolete volume-related inputs.
     *
     * @param array<string, mixed> $input
     */
    private static function rejectObsoleteVolumeInputs(array $input): void
    {
        foreach (['volume_number', 'additional_volume', 'bundle_reference_number', 'bundle_description'] as $disallowed) {
            if (array_key_exists($disallowed, $input) && trim((string) $input[$disallowed]) !== '') {
                throw new InvalidArgumentException(
                    'Manual physical bundle or multiple-volume fields (' . $disallowed . ') are not accepted. Exactly one physical bundle is automatically generated per registered case.'
                );
            }
        }
    }

    /**
     * Generate an internal immutable bundle reference strictly derived from internal case_id.
     */
    private static function generateBundleReferenceForCase(int $caseId): string
    {
        return 'JT-BND-' . str_pad((string) $caseId, 8, '0', STR_PAD_LEFT);
    }

    private static function validateTemporaryCaseNumber(mixed $value): string
    {
        $cleaned = strtoupper(Validator::requireNonEmpty(is_string($value) ? $value : '', 'Temporary Case Number', 80));
        if (!preg_match('/^[A-Z0-9][A-Z0-9\/_-]{2,79}$/', $cleaned)) {
            throw new InvalidArgumentException(
                'Temporary Case Number must be 3-80 characters and start with a letter or digit using only uppercase letters, digits, hyphens, underscores, or forward slashes.'
            );
        }
        return $cleaned;
    }

    private static function validateCaseType(mixed $value): string
    {
        $cleaned = strtoupper(Validator::requireNonEmpty(is_string($value) ? $value : '', 'Case Type', 60));
        if (!array_key_exists($cleaned, self::SUPPORTED_CASE_TYPES)) {
            throw new InvalidArgumentException('Selected Case Type is not recognised.');
        }
        return $cleaned;
    }

    private static function validateFilingDate(mixed $value): string
    {
        $cleaned = Validator::requireNonEmpty(is_string($value) ? $value : '', 'Filing Date', 10);
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $cleaned, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw new InvalidArgumentException('Filing Date must be a valid calendar date (YYYY-MM-DD).');
        }
        $todayIst = self::todayKolkata();
        if ($cleaned > $todayIst) {
            throw new InvalidArgumentException('Filing Date cannot be in the future (' . $todayIst . ' IST).');
        }
        return $cleaned;
    }

    private static function optionalCleanText(mixed $value, int $maxLength): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $trimmed = trim($value);
        if ($trimmed === '') {
            return null;
        }
        if (mb_strlen($trimmed, 'UTF-8') > $maxLength) {
            throw new InvalidArgumentException(sprintf('Field text must not exceed %d characters.', $maxLength));
        }
        return $trimmed;
    }

    private static function validateSubmissionToken(mixed $value): ?string
    {
        if ($value === null || !is_string($value) || trim($value) === '') {
            return null;
        }
        $cleaned = trim($value);
        if (!preg_match('/^[A-Za-z0-9_-]{16,64}$/', $cleaned)) {
            throw new InvalidArgumentException('Invalid registration submission token.');
        }
        return $cleaned;
    }

    /**
     * @return array{court_id: int, court_code: string, court_name: string, sealing_section_id: int, sealing_section_code: string, sealing_section_name: string}
     */
    private static function validateDestinationCourtAndSealing(PDO $pdo, mixed $courtIdRaw, mixed $sealingIdRaw): array
    {
        $courtId = Validator::validatePositiveInt($courtIdRaw, 'Destination Court');

        $courtStmt = $pdo->prepare(
            'SELECT court_id, court_code, court_name, is_active FROM courts WHERE court_id = :cid LIMIT 1'
        );
        $courtStmt->execute([':cid' => $courtId]);
        $court = $courtStmt->fetch();

        if ($court === false || !(bool) $court['is_active']) {
            throw new RuntimeException('Selected destination court does not exist or is inactive.');
        }

        $sealListStmt = $pdo->prepare(
            "SELECT s.section_id, s.section_code, s.section_name
             FROM sections s
             JOIN section_types st ON st.section_type_id = s.section_type_id
             WHERE s.court_id = :cid
               AND s.scope_level = 'COURT'
               AND s.is_active = TRUE
               AND st.type_code = 'SEALING'"
        );
        $sealListStmt->execute([':cid' => $courtId]);
        $eligibleSealing = $sealListStmt->fetchAll();

        if (count($eligibleSealing) === 0) {
            throw new RuntimeException(
                'Selected destination court "' . $court['court_name'] . '" does not have an active Sealing Section configured.'
            );
        }

        $sealingId = Validator::validatePositiveInt($sealingIdRaw, 'Destination Sealing Section');
        $matched = null;
        foreach ($eligibleSealing as $s) {
            if ((int) $s['section_id'] === $sealingId) {
                $matched = $s;
                break;
            }
        }

        if ($matched === null) {
            throw new RuntimeException('Selected Sealing Section does not belong to the selected destination court or is inactive.');
        }

        return [
            'court_id'             => $courtId,
            'court_code'           => (string) $court['court_code'],
            'court_name'           => (string) $court['court_name'],
            'sealing_section_id'   => $sealingId,
            'sealing_section_code' => (string) $matched['section_code'],
            'sealing_section_name' => (string) $matched['section_name'],
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $rawDocuments
     * @return array<int, array{document_id: ?int, document_type_id: int, type_code: string, document_title: string, page_count: ?int, bundle_order_index: int, document_description: ?string}>
     */
    private static function validateDocumentsList(PDO $pdo, array $rawDocuments, bool $allowExistingIds): array
    {
        if (count($rawDocuments) === 0) {
            throw new InvalidArgumentException('At least one individual physical document must be added to the case bundle.');
        }

        $typeRows = self::listActiveDocumentTypes($pdo);
        $typeMap = [];
        foreach ($typeRows as $tr) {
            $typeMap[(int) $tr['document_type_id']] = (string) $tr['type_code'];
        }

        $validated = [];
        $usedOrders = [];

        foreach ($rawDocuments as $idx => $raw) {
            if (!is_array($raw)) {
                throw new InvalidArgumentException('Invalid document entry structure.');
            }
            $rowNum = $idx + 1;

            $docId = null;
            if ($allowExistingIds && isset($raw['document_id']) && trim((string) $raw['document_id']) !== '') {
                $docId = Validator::validatePositiveInt($raw['document_id'], "Document #$rowNum ID");
            }

            $docTypeId = Validator::validatePositiveInt($raw['document_type_id'] ?? null, "Document #$rowNum Type");
            if (!isset($typeMap[$docTypeId])) {
                throw new InvalidArgumentException("Document #$rowNum references an invalid or inactive document type.");
            }

            $title = Validator::requireNonEmpty((string) ($raw['document_title'] ?? ''), "Document #$rowNum Name / Title", 255);

            $pageCountRaw = $raw['page_count'] ?? null;
            $pageCount = null;
            if ($pageCountRaw !== null && trim((string) $pageCountRaw) !== '') {
                $pageCount = Validator::validatePositiveInt($pageCountRaw, "Document #$rowNum Page Count", 1, 100000);
            }

            $orderRaw = $raw['bundle_order_index'] ?? $rowNum;
            $orderIdx = Validator::validatePositiveInt($orderRaw, "Document #$rowNum Bundle Order", 1, 10000);
            if (isset($usedOrders[$orderIdx])) {
                throw new InvalidArgumentException("Duplicate document bundle order #$orderIdx detected.");
            }
            $usedOrders[$orderIdx] = true;

            $desc = self::optionalCleanText($raw['document_description'] ?? null, 1000);

            $validated[] = [
                'document_id'          => $docId,
                'document_type_id'     => $docTypeId,
                'type_code'            => $typeMap[$docTypeId],
                'document_title'       => $title,
                'page_count'           => $pageCount,
                'bundle_order_index'   => $orderIdx,
                'document_description' => $desc,
            ];
        }

        usort($validated, static fn (array $a, array $b): int => $a['bundle_order_index'] <=> $b['bundle_order_index']);
        return $validated;
    }

    private static function insertInitialCustodyEvent(
        PDO $pdo,
        int $trackedEntityId,
        int $sectionId,
        ?int $tableId,
        int $staffId,
        int $userId,
        string $notes
    ): void {
        $stmt = $pdo->prepare(
            "INSERT INTO custody_history (
                tracked_entity_id, movement_id, receipt_id, event_type,
                custody_court_id, custody_section_id, custody_table_id,
                custodian_staff_id, verified_by_user_id, notes
             ) VALUES (
                :teid, NULL, NULL, 'INITIAL_REGISTRATION',
                NULL, :sid, :tid,
                :cust_staff, :ver_uid, :notes
             )"
        );
        $stmt->bindValue(':teid', $trackedEntityId, PDO::PARAM_INT);
        $stmt->bindValue(':sid', $sectionId, PDO::PARAM_INT);
        $stmt->bindValue(':tid', $tableId, $tableId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':cust_staff', $staffId, PDO::PARAM_INT);
        $stmt->bindValue(':ver_uid', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':notes', $notes, PDO::PARAM_STR);
        $stmt->execute();
    }
}

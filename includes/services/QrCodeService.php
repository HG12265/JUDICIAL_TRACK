<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Phase 06 QR Identity Generation, Image Rendering & Print Lifecycle Service
 * Enforces opaque cryptographic tokens (JT1-<40 hex>), single active QR per tracked entity,
 * immutable print/reprint history, explicit physical label placement confirmation, and strict RBAC.
 */

if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(403);
    exit('Access denied.');
}

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Output\QROutputInterface;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;

final class QrCodeService
{
    public const TOKEN_PREFIX = 'JT1-';

    /**
     * Assert active Common Filing assignment and QR_ISSUE_AND_PRINT permission.
     *
     * @return array{user_id: int, staff_id: int, username: string, full_name: string, section_id: int, table_id: ?int, table_name: ?string, table_code: ?string, scope_label: string}
     */
    public static function assertQrContext(array $authUser): array
    {
        $ctx = CaseRegistrationService::assertCommonFilingContext($authUser, false);
        $perms = $authUser['permissions'] ?? [];
        if (!in_array('QR_ISSUE_AND_PRINT', $perms, true)) {
            throw new RuntimeException('Access denied: missing required permission QR_ISSUE_AND_PRINT.');
        }
        return $ctx;
    }

    public static function documentReferenceForId(int $documentId): string
    {
        return 'JT-DOC-' . str_pad((string) $documentId, 8, '0', STR_PAD_LEFT);
    }

    public static function generateOpaqueToken(): string
    {
        return self::TOKEN_PREFIX . strtoupper(bin2hex(random_bytes(20)));
    }

    public static function maskTokenForAudit(string $token): string
    {
        return '****' . substr($token, -6);
    }

    /**
     * Render a crisp black-on-white SVG QR code locally without external requests.
     */
    public static function renderQrSvg(string $qrToken, bool $stripXmlHeader = true): string
    {
        $token = trim($qrToken);
        if (strlen($token) < 16) {
            throw new InvalidArgumentException('QR token is invalid or too short.');
        }

        $options = new QROptions([
            'outputType'          => QROutputInterface::MARKUP_SVG,
            'outputBase64'        => false,
            'eccLevel'            => EccLevel::M,
            'addQuietzone'        => true,
            'quietzoneSize'       => 4,
            'svgUseCssProperties' => false,
            'drawLightModules'    => true,
            'markupDark'          => '#000000',
            'markupLight'         => '#FFFFFF',
        ]);

        $svg = (string) (new QRCode($options))->render($token);
        if ($stripXmlHeader) {
            $svg = (string) preg_replace('/^\s*<\?xml[^>]+\?>\s*/', '', $svg);
        }
        return $svg;
    }

    /**
     * Render a sharp black-on-white PNG QR image locally via GD without external requests.
     */
    public static function renderQrPng(string $qrToken, int $scale = 8): string
    {
        $token = trim($qrToken);
        if (strlen($token) < 16) {
            throw new InvalidArgumentException('QR token is invalid or too short.');
        }

        $options = new QROptions([
            'outputType'       => QROutputInterface::GDIMAGE_PNG,
            'outputBase64'     => false,
            'eccLevel'         => EccLevel::M,
            'scale'            => max(4, min(14, $scale)),
            'addQuietzone'     => true,
            'quietzoneSize'    => 4,
            'imageTransparent' => false,
            'bgColor'          => [255, 255, 255],
        ]);

        return (string) (new QRCode($options))->render($token);
    }

    /**
     * Generate (or return existing active) QR identity for the case's single physical bundle.
     *
     * @return array{qr: array<string, mixed>, already_existed: bool, bundle_id: int, bundle_reference_number: string}
     */
    public static function generateBundleQr(PDO $pdo, array $authUser, int $caseId, ?string $ip): array
    {
        $ctx = self::assertQrContext($authUser);

        $pdo->beginTransaction();
        try {
            $bundleStmt = $pdo->prepare(
                "SELECT c.case_id, c.temporary_case_number, c.registered_section_id,
                        cb.bundle_id, cb.tracked_entity_id, cb.bundle_reference_number,
                        cb.current_section_id, cb.current_movement_status
                 FROM cases c
                 JOIN case_bundles cb ON cb.case_id = c.case_id
                 WHERE c.case_id = :cid
                   AND c.registered_section_id = :cf_sid
                 FOR UPDATE OF c, cb"
            );
            $bundleStmt->execute([':cid' => $caseId, ':cf_sid' => $ctx['section_id']]);
            $row = $bundleStmt->fetch();

            if ($row === false) {
                throw new RuntimeException('Case bundle not found within Common Filing Section scope.');
            }
            if ((int) $row['current_section_id'] !== $ctx['section_id'] || (string) $row['current_movement_status'] !== 'REGISTERED') {
                throw new RuntimeException('Bundle is no longer in Common Filing REGISTERED custody for initial QR generation.');
            }

            $res = self::ensureActiveQrInTransaction(
                $pdo,
                (int) $row['tracked_entity_id'],
                'CASE_BUNDLE',
                $ctx,
                [
                    'case_id'                 => $caseId,
                    'bundle_id'               => (int) $row['bundle_id'],
                    'bundle_reference_number' => $row['bundle_reference_number'],
                ],
                $ip
            );

            $pdo->commit();
            return [
                'qr'                      => $res['qr'],
                'already_existed'         => $res['already_existed'],
                'bundle_id'               => (int) $row['bundle_id'],
                'bundle_reference_number' => (string) $row['bundle_reference_number'],
            ];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Generate (or return existing active) independent QR identity for a registered physical document.
     *
     * @return array{qr: array<string, mixed>, already_existed: bool, document_id: int, document_reference: string}
     */
    public static function generateDocumentQr(PDO $pdo, array $authUser, int $caseId, int $documentId, ?string $ip): array
    {
        $ctx = self::assertQrContext($authUser);

        $pdo->beginTransaction();
        try {
            $docStmt = $pdo->prepare(
                "SELECT c.case_id, c.registered_section_id,
                        cb.bundle_id, cb.current_section_id AS bundle_section_id, cb.current_movement_status AS bundle_status,
                        d.document_id, d.tracked_entity_id, d.bundle_order_index, d.current_section_id AS doc_section_id,
                        d.current_movement_status AS doc_status, dt.type_code
                 FROM documents d
                 JOIN case_bundles cb ON cb.bundle_id = d.bundle_id AND cb.case_id = d.case_id
                 JOIN cases c ON c.case_id = d.case_id
                 JOIN document_types dt ON dt.document_type_id = d.document_type_id
                 WHERE d.document_id = :did
                   AND d.case_id = :cid
                   AND c.registered_section_id = :cf_sid
                 FOR UPDATE OF c, cb, d"
            );
            $docStmt->execute([':did' => $documentId, ':cid' => $caseId, ':cf_sid' => $ctx['section_id']]);
            $row = $docStmt->fetch();

            if ($row === false) {
                throw new RuntimeException('Document not found for this case within Common Filing Section scope.');
            }
            if ((int) $row['doc_section_id'] !== $ctx['section_id'] || (string) $row['doc_status'] !== 'REGISTERED') {
                throw new RuntimeException('Document is no longer in Common Filing REGISTERED custody for initial QR generation.');
            }

            $res = self::ensureActiveQrInTransaction(
                $pdo,
                (int) $row['tracked_entity_id'],
                'DOCUMENT',
                $ctx,
                [
                    'case_id'            => $caseId,
                    'bundle_id'          => (int) $row['bundle_id'],
                    'document_id'        => $documentId,
                    'document_reference' => self::documentReferenceForId($documentId),
                    'document_type'      => $row['type_code'],
                ],
                $ip
            );

            $pdo->commit();
            return [
                'qr'                 => $res['qr'],
                'already_existed'    => $res['already_existed'],
                'document_id'        => $documentId,
                'document_reference' => self::documentReferenceForId($documentId),
            ];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Atomically generate the bundle QR and all pending individual document QRs for a registered case.
     *
     * @return array{bundle_status: string, total_documents: int, newly_generated_docs: int, existing_docs: int, pending_docs: int}
     */
    public static function generateAllPendingForCase(PDO $pdo, array $authUser, int $caseId, ?string $ip): array
    {
        $ctx = self::assertQrContext($authUser);

        $pdo->beginTransaction();
        try {
            $bundleStmt = $pdo->prepare(
                "SELECT c.case_id, c.temporary_case_number, c.registered_section_id,
                        cb.bundle_id, cb.tracked_entity_id, cb.bundle_reference_number,
                        cb.current_section_id, cb.current_movement_status
                 FROM cases c
                 JOIN case_bundles cb ON cb.case_id = c.case_id
                 WHERE c.case_id = :cid
                   AND c.registered_section_id = :cf_sid
                 FOR UPDATE OF c, cb"
            );
            $bundleStmt->execute([':cid' => $caseId, ':cf_sid' => $ctx['section_id']]);
            $bundle = $bundleStmt->fetch();

            if ($bundle === false) {
                throw new RuntimeException('Case not found within Common Filing Section scope.');
            }
            if ((int) $bundle['current_section_id'] !== $ctx['section_id'] || (string) $bundle['current_movement_status'] !== 'REGISTERED') {
                throw new RuntimeException('Case bundle is no longer in Common Filing REGISTERED custody.');
            }

            $docsStmt = $pdo->prepare(
                "SELECT d.document_id, d.tracked_entity_id, d.bundle_order_index, d.current_section_id,
                        d.current_movement_status, dt.type_code
                 FROM documents d
                 JOIN document_types dt ON dt.document_type_id = d.document_type_id
                 WHERE d.case_id = :cid AND d.bundle_id = :bid
                 ORDER BY d.document_id ASC
                 FOR UPDATE OF d"
            );
            $docsStmt->execute([':cid' => $caseId, ':bid' => (int) $bundle['bundle_id']]);
            $docs = $docsStmt->fetchAll();

            $bundleRes = self::ensureActiveQrInTransaction(
                $pdo,
                (int) $bundle['tracked_entity_id'],
                'CASE_BUNDLE',
                $ctx,
                [
                    'case_id'                 => $caseId,
                    'bundle_id'               => (int) $bundle['bundle_id'],
                    'bundle_reference_number' => $bundle['bundle_reference_number'],
                ],
                $ip
            );

            $newlyGeneratedDocs = 0;
            $existingDocs = 0;

            foreach ($docs as $doc) {
                $docRes = self::ensureActiveQrInTransaction(
                    $pdo,
                    (int) $doc['tracked_entity_id'],
                    'DOCUMENT',
                    $ctx,
                    [
                        'case_id'            => $caseId,
                        'bundle_id'          => (int) $bundle['bundle_id'],
                        'document_id'        => (int) $doc['document_id'],
                        'document_reference' => self::documentReferenceForId((int) $doc['document_id']),
                        'document_type'      => $doc['type_code'],
                    ],
                    $ip
                );
                if ($docRes['already_existed']) {
                    $existingDocs++;
                } else {
                    $newlyGeneratedDocs++;
                }
            }

            $summary = [
                'bundle_status'        => $bundleRes['already_existed'] ? 'EXISTING' : 'GENERATED',
                'total_documents'      => count($docs),
                'newly_generated_docs' => $newlyGeneratedDocs,
                'existing_docs'        => $existingDocs,
                'pending_docs'         => 0,
            ];

            AuditService::log(
                $pdo,
                $ctx['user_id'],
                'QR_IDENTITY',
                'QR_BATCH_GENERATED',
                'cases',
                (string) $caseId,
                null,
                [
                    'scope'                => $ctx['scope_label'],
                    'bundle_status'        => $summary['bundle_status'],
                    'total_documents'      => $summary['total_documents'],
                    'newly_generated_docs' => $summary['newly_generated_docs'],
                    'existing_docs'        => $summary['existing_docs'],
                    'result'               => 'SUCCESS',
                ],
                $ip
            );

            $pdo->commit();
            return $summary;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Load authorised entity + active QR record for image rendering or preview (rejects out-of-scope or missing QR).
     *
     * @return array<string, mixed>|null
     */
    public static function getAuthorizedEntityQr(PDO $pdo, int $cfSectionId, string $entityKind, int $entityId): ?array
    {
        if ($entityKind === 'CASE_BUNDLE') {
            $stmt = $pdo->prepare(
                "SELECT 'CASE_BUNDLE' AS entity_kind, cb.bundle_id AS entity_id, cb.case_id,
                        cb.bundle_reference_number, c.temporary_case_number, c.filing_date,
                        c.registered_section_id, q.qr_id, q.qr_token, q.qr_status, q.issued_at,
                        q.label_affixed, q.label_affixed_at, q.label_affix_notes,
                        iu.username AS issued_by_username, ist.full_name AS issued_by_name,
                        au.username AS affixed_by_username, ast.full_name AS affixed_by_name,
                        (SELECT COUNT(*) FROM documents d WHERE d.bundle_id = cb.bundle_id) AS document_count,
                        (SELECT COUNT(*) FROM qr_print_history qph WHERE qph.qr_id = q.qr_id AND qph.event_kind IN ('PRINT_REQUESTED', 'REPRINT_REQUESTED')) AS print_count
                 FROM case_bundles cb
                 JOIN cases c ON c.case_id = cb.case_id
                 LEFT JOIN qr_codes q ON q.tracked_entity_id = cb.tracked_entity_id AND q.qr_status = 'ACTIVE'
                 LEFT JOIN users iu ON iu.user_id = q.issued_by
                 LEFT JOIN staff ist ON ist.staff_id = iu.staff_id
                 LEFT JOIN users au ON au.user_id = q.label_affixed_by
                 LEFT JOIN staff ast ON ast.staff_id = au.staff_id
                 WHERE cb.bundle_id = :eid AND c.registered_section_id = :cf_sid
                 LIMIT 1"
            );
            $stmt->execute([':eid' => $entityId, ':cf_sid' => $cfSectionId]);
            $row = $stmt->fetch();
            return $row !== false ? $row : null;
        }

        if ($entityKind === 'DOCUMENT') {
            $stmt = $pdo->prepare(
                "SELECT 'DOCUMENT' AS entity_kind, d.document_id AS entity_id, d.case_id,
                        d.bundle_id, d.document_title, d.page_count, d.bundle_order_index,
                        dt.type_code, dt.type_name, cb.bundle_reference_number,
                        c.temporary_case_number, c.filing_date, c.registered_section_id,
                        q.qr_id, q.qr_token, q.qr_status, q.issued_at,
                        q.label_affixed, q.label_affixed_at, q.label_affix_notes,
                        iu.username AS issued_by_username, ist.full_name AS issued_by_name,
                        au.username AS affixed_by_username, ast.full_name AS affixed_by_name,
                        (SELECT COUNT(*) FROM qr_print_history qph WHERE qph.qr_id = q.qr_id AND qph.event_kind IN ('PRINT_REQUESTED', 'REPRINT_REQUESTED')) AS print_count
                 FROM documents d
                 JOIN document_types dt ON dt.document_type_id = d.document_type_id
                 JOIN case_bundles cb ON cb.bundle_id = d.bundle_id AND cb.case_id = d.case_id
                 JOIN cases c ON c.case_id = d.case_id
                 LEFT JOIN qr_codes q ON q.tracked_entity_id = d.tracked_entity_id AND q.qr_status = 'ACTIVE'
                 LEFT JOIN users iu ON iu.user_id = q.issued_by
                 LEFT JOIN staff ist ON ist.staff_id = iu.staff_id
                 LEFT JOIN users au ON au.user_id = q.label_affixed_by
                 LEFT JOIN staff ast ON ast.staff_id = au.staff_id
                 WHERE d.document_id = :eid AND c.registered_section_id = :cf_sid
                 LIMIT 1"
            );
            $stmt->execute([':eid' => $entityId, ':cf_sid' => $cfSectionId]);
            $row = $stmt->fetch();
            if ($row === false) {
                return null;
            }
            $row['document_reference'] = self::documentReferenceForId((int) $row['entity_id']);
            return $row;
        }

        return null;
    }

    /**
     * Retrieve complete QR preparation summary (bundle + individual documents + print/affix counts) for a case.
     *
     * @return array<string, mixed>|null
     */
    public static function getCaseQrSummary(PDO $pdo, int $cfSectionId, int $caseId): ?array
    {
        $bStmt = $pdo->prepare(
            "SELECT cb.bundle_id, cb.tracked_entity_id, cb.bundle_reference_number,
                    cb.current_section_id, cb.current_movement_status,
                    q.qr_id, q.qr_token, q.qr_status, q.issued_at,
                    q.label_affixed, q.label_affixed_at, q.label_affix_notes,
                    iu.username AS issued_by_username, ist.full_name AS issued_by_name,
                    (SELECT COUNT(*) FROM qr_print_history qph WHERE qph.qr_id = q.qr_id AND qph.event_kind IN ('PRINT_REQUESTED', 'REPRINT_REQUESTED')) AS print_count
             FROM cases c
             JOIN case_bundles cb ON cb.case_id = c.case_id
             LEFT JOIN qr_codes q ON q.tracked_entity_id = cb.tracked_entity_id AND q.qr_status = 'ACTIVE'
             LEFT JOIN users iu ON iu.user_id = q.issued_by
             LEFT JOIN staff ist ON ist.staff_id = iu.staff_id
             WHERE c.case_id = :cid AND c.registered_section_id = :cf_sid
             LIMIT 1"
        );
        $bStmt->execute([':cid' => $caseId, ':cf_sid' => $cfSectionId]);
        $bundleQr = $bStmt->fetch();
        if ($bundleQr === false) {
            return null;
        }

        $dStmt = $pdo->prepare(
            "SELECT d.document_id, d.tracked_entity_id, d.document_title, d.page_count,
                    d.bundle_order_index, dt.type_code, dt.type_name,
                    q.qr_id, q.qr_token, q.qr_status, q.issued_at,
                    q.label_affixed, q.label_affixed_at,
                    (SELECT COUNT(*) FROM qr_print_history qph WHERE qph.qr_id = q.qr_id AND qph.event_kind IN ('PRINT_REQUESTED', 'REPRINT_REQUESTED')) AS print_count
             FROM documents d
             JOIN document_types dt ON dt.document_type_id = d.document_type_id
             LEFT JOIN qr_codes q ON q.tracked_entity_id = d.tracked_entity_id AND q.qr_status = 'ACTIVE'
             WHERE d.case_id = :cid AND d.bundle_id = :bid
             ORDER BY d.bundle_order_index ASC"
        );
        $dStmt->execute([':cid' => $caseId, ':bid' => (int) $bundleQr['bundle_id']]);
        $docQrs = $dStmt->fetchAll();

        $generatedDocs = 0;
        $affixedDocs = 0;
        foreach ($docQrs as &$dq) {
            $dq['document_reference'] = self::documentReferenceForId((int) $dq['document_id']);
            if (!empty($dq['qr_id'])) {
                $generatedDocs++;
            }
            if ((bool) ($dq['label_affixed'] ?? false)) {
                $affixedDocs++;
            }
        }
        unset($dq);

        $totalDocs = count($docQrs);
        $bundleHasQr = !empty($bundleQr['qr_id']);
        $bundleAffixed = (bool) ($bundleQr['label_affixed'] ?? false);

        return [
            'bundle_qr'            => $bundleQr,
            'document_qrs'         => $docQrs,
            'bundle_has_qr'        => $bundleHasQr,
            'bundle_affixed'       => $bundleAffixed,
            'total_documents'      => $totalDocs,
            'generated_doc_count'  => $generatedDocs,
            'pending_doc_count'    => $totalDocs - $generatedDocs,
            'affixed_doc_count'    => $affixedDocs,
            'is_qr_complete'       => $bundleHasQr && $totalDocs > 0 && $generatedDocs === $totalDocs,
            'is_fully_affixed'     => $bundleHasQr && $bundleAffixed && $totalDocs > 0 && $affixedDocs === $totalDocs,
        ];
    }

    /**
     * Genuine PostgreSQL QR metrics for Common Filing Dashboard & QR Management.
     *
     * @return array{cases_awaiting_qr: int, bundles_with_qr: int, docs_with_qr: int, docs_awaiting_qr: int, cases_incomplete_qr: int}
     */
    public static function getDashboardQrMetrics(PDO $pdo, int $cfSectionId): array
    {
        $stmt = $pdo->prepare(
            "SELECT
                (SELECT COUNT(*) FROM cases c
                 JOIN case_bundles cb ON cb.case_id = c.case_id
                 WHERE c.registered_section_id = :sid1
                   AND NOT EXISTS (SELECT 1 FROM qr_codes q WHERE q.tracked_entity_id = cb.tracked_entity_id AND q.qr_status = 'ACTIVE')
                   AND NOT EXISTS (
                       SELECT 1 FROM documents d
                       JOIN qr_codes qd ON qd.tracked_entity_id = d.tracked_entity_id AND qd.qr_status = 'ACTIVE'
                       WHERE d.bundle_id = cb.bundle_id
                   )
                ) AS cases_awaiting_qr,
                (SELECT COUNT(*) FROM case_bundles cb
                 JOIN cases c ON c.case_id = cb.case_id
                 WHERE c.registered_section_id = :sid2
                   AND EXISTS (SELECT 1 FROM qr_codes q WHERE q.tracked_entity_id = cb.tracked_entity_id AND q.qr_status = 'ACTIVE')
                ) AS bundles_with_qr,
                (SELECT COUNT(*) FROM documents d
                 JOIN cases c ON c.case_id = d.case_id
                 WHERE c.registered_section_id = :sid3
                   AND EXISTS (SELECT 1 FROM qr_codes q WHERE q.tracked_entity_id = d.tracked_entity_id AND q.qr_status = 'ACTIVE')
                ) AS docs_with_qr,
                (SELECT COUNT(*) FROM documents d
                 JOIN cases c ON c.case_id = d.case_id
                 WHERE c.registered_section_id = :sid4
                   AND NOT EXISTS (SELECT 1 FROM qr_codes q WHERE q.tracked_entity_id = d.tracked_entity_id AND q.qr_status = 'ACTIVE')
                ) AS docs_awaiting_qr,
                (SELECT COUNT(*) FROM cases c
                 JOIN case_bundles cb ON cb.case_id = c.case_id
                 WHERE c.registered_section_id = :sid5
                   AND (
                       NOT EXISTS (SELECT 1 FROM qr_codes q WHERE q.tracked_entity_id = cb.tracked_entity_id AND q.qr_status = 'ACTIVE')
                       OR EXISTS (
                           SELECT 1 FROM documents d
                           WHERE d.bundle_id = cb.bundle_id
                             AND NOT EXISTS (SELECT 1 FROM qr_codes qd WHERE qd.tracked_entity_id = d.tracked_entity_id AND qd.qr_status = 'ACTIVE')
                       )
                   )
                ) AS cases_incomplete_qr"
        );
        $stmt->execute([
            ':sid1' => $cfSectionId,
            ':sid2' => $cfSectionId,
            ':sid3' => $cfSectionId,
            ':sid4' => $cfSectionId,
            ':sid5' => $cfSectionId,
        ]);
        $row = $stmt->fetch() ?: [];
        $out = [];
        foreach (['cases_awaiting_qr', 'bundles_with_qr', 'docs_with_qr', 'docs_awaiting_qr', 'cases_incomplete_qr'] as $k) {
            $out[$k] = (int) ($row[$k] ?? 0);
        }
        return $out;
    }

    /**
     * Paginated list of Common Filing cases with QR preparation & affixation summary for /filing/qr/index.php.
     *
     * @return array{rows: array<int, array<string, mixed>>, total: int, page: int, per_page: int, total_pages: int}
     */
    public static function listCasesQrStatus(
        PDO $pdo,
        int $cfSectionId,
        string $search = '',
        string $qrFilter = '',
        int $page = 1,
        int $perPage = 15
    ): array {
        $where = ['c.registered_section_id = :cf_sid'];
        $params = [':cf_sid' => $cfSectionId];

        $searchClean = Validator::cleanString($search, 100);
        if ($searchClean !== '') {
            $where[] = '(c.temporary_case_number ILIKE :search OR c.case_title ILIKE :search OR cb.bundle_reference_number ILIKE :search)';
            $params[':search'] = '%' . $searchClean . '%';
        }

        if ($qrFilter === 'pending') {
            $where[] = "(
                NOT EXISTS (SELECT 1 FROM qr_codes q WHERE q.tracked_entity_id = cb.tracked_entity_id AND q.qr_status = 'ACTIVE')
                OR EXISTS (
                    SELECT 1 FROM documents d
                    WHERE d.bundle_id = cb.bundle_id
                      AND NOT EXISTS (SELECT 1 FROM qr_codes qd WHERE qd.tracked_entity_id = d.tracked_entity_id AND qd.qr_status = 'ACTIVE')
                )
            )";
        } elseif ($qrFilter === 'generated') {
            $where[] = "(
                EXISTS (SELECT 1 FROM qr_codes q WHERE q.tracked_entity_id = cb.tracked_entity_id AND q.qr_status = 'ACTIVE')
                AND NOT EXISTS (
                    SELECT 1 FROM documents d
                    WHERE d.bundle_id = cb.bundle_id
                      AND NOT EXISTS (SELECT 1 FROM qr_codes qd WHERE qd.tracked_entity_id = d.tracked_entity_id AND qd.qr_status = 'ACTIVE')
                )
            )";
        } elseif ($qrFilter === 'affixed') {
            $where[] = "(
                EXISTS (SELECT 1 FROM qr_codes q WHERE q.tracked_entity_id = cb.tracked_entity_id AND q.qr_status = 'ACTIVE' AND q.label_affixed = TRUE)
                AND NOT EXISTS (
                    SELECT 1 FROM documents d
                    WHERE d.bundle_id = cb.bundle_id
                      AND NOT EXISTS (SELECT 1 FROM qr_codes qd WHERE qd.tracked_entity_id = d.tracked_entity_id AND qd.qr_status = 'ACTIVE' AND qd.label_affixed = TRUE)
                )
            )";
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
            "SELECT c.case_id, c.temporary_case_number, c.case_title, c.filing_date, c.case_status_code,
                    dc.court_name AS destination_court_name,
                    cb.bundle_id, cb.bundle_reference_number, cb.current_movement_status,
                    qb.qr_id AS bundle_qr_id, qb.label_affixed AS bundle_label_affixed,
                    (SELECT COUNT(*) FROM documents d WHERE d.bundle_id = cb.bundle_id) AS total_documents,
                    (SELECT COUNT(*) FROM documents d
                     JOIN qr_codes qd ON qd.tracked_entity_id = d.tracked_entity_id AND qd.qr_status = 'ACTIVE'
                     WHERE d.bundle_id = cb.bundle_id) AS docs_with_qr,
                    (SELECT COUNT(*) FROM documents d
                     JOIN qr_codes qd ON qd.tracked_entity_id = d.tracked_entity_id AND qd.qr_status = 'ACTIVE' AND qd.label_affixed = TRUE
                     WHERE d.bundle_id = cb.bundle_id) AS docs_affixed
             FROM cases c
             JOIN courts dc ON dc.court_id = c.original_court_id
             JOIN case_bundles cb ON cb.case_id = c.case_id
             LEFT JOIN qr_codes qb ON qb.tracked_entity_id = cb.tracked_entity_id AND qb.qr_status = 'ACTIVE'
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
     * Record PRINT_REQUESTED or REPRINT_REQUESTED in qr_print_history & audit_logs, and return labels to print.
     * Never generates new QR tokens, never marks physical label affixation, and never alters custody.
     *
     * @param array{include_bundle?: bool, document_ids?: array<int, int>} $targets
     * @return array<int, array<string, mixed>>
     */
    public static function recordPrintAndBuildLabels(
        PDO $pdo,
        array $authUser,
        int $caseId,
        array $targets,
        bool $isReprint,
        string $reprintReason,
        ?string $ip
    ): array {
        $ctx = self::assertQrContext($authUser);

        $includeBundle = !empty($targets['include_bundle']);
        $docIds = array_values(array_unique(array_filter(
            array_map('intval', $targets['document_ids'] ?? []),
            static fn (int $id): bool => $id > 0
        )));

        if (!$includeBundle && count($docIds) === 0) {
            throw new InvalidArgumentException('Select at least one generated bundle or document QR label to print.');
        }

        $reason = self::normalizePrintReason($isReprint, $reprintReason);

        $pdo->beginTransaction();
        try {
            $caseCheck = $pdo->prepare(
                'SELECT c.case_id, c.temporary_case_number, cb.bundle_id, cb.tracked_entity_id, cb.bundle_reference_number
                 FROM cases c
                 JOIN case_bundles cb ON cb.case_id = c.case_id
                 WHERE c.case_id = :cid AND c.registered_section_id = :cf_sid
                 LIMIT 1'
            );
            $caseCheck->execute([':cid' => $caseId, ':cf_sid' => $ctx['section_id']]);
            $caseRow = $caseCheck->fetch();
            if ($caseRow === false) {
                throw new RuntimeException('Case not found within Common Filing Section scope.');
            }

            $labels = [];
            $qrIdsToLog = [];

            if ($includeBundle) {
                $bq = $pdo->prepare(
                    "SELECT qr_id, tracked_entity_id, qr_token, issued_at
                     FROM qr_codes
                     WHERE tracked_entity_id = :teid AND qr_status = 'ACTIVE'
                     FOR UPDATE"
                );
                $bq->execute([':teid' => (int) $caseRow['tracked_entity_id']]);
                $qrRow = $bq->fetch();
                if ($qrRow === false) {
                    throw new RuntimeException('Bundle QR has not been generated yet. Generate the Bundle QR before printing.');
                }
                $qrIdsToLog[] = ['qr_id' => (int) $qrRow['qr_id'], 'kind' => 'CASE_BUNDLE', 'token' => (string) $qrRow['qr_token']];
                $labels[] = [
                    'entity_kind'             => 'CASE_BUNDLE',
                    'qr_id'                   => (int) $qrRow['qr_id'],
                    'qr_token'                => (string) $qrRow['qr_token'],
                    'bundle_reference_number' => (string) $caseRow['bundle_reference_number'],
                    'document_reference'      => null,
                    'document_type_name'      => null,
                    'document_title'          => null,
                    'bundle_order_index'      => null,
                ];
            }

            if (count($docIds) > 0) {
                $docLookup = $pdo->prepare(
                    "SELECT d.document_id, d.tracked_entity_id, d.document_title, d.bundle_order_index,
                            dt.type_name, q.qr_id, q.qr_token
                     FROM documents d
                     JOIN document_types dt ON dt.document_type_id = d.document_type_id
                     LEFT JOIN qr_codes q ON q.tracked_entity_id = d.tracked_entity_id AND q.qr_status = 'ACTIVE'
                     WHERE d.case_id = :cid AND d.bundle_id = :bid AND d.document_id = :did
                     FOR UPDATE OF d"
                );

                foreach ($docIds as $did) {
                    $docLookup->execute([
                        ':cid' => $caseId,
                        ':bid' => (int) $caseRow['bundle_id'],
                        ':did' => $did,
                    ]);
                    $dRow = $docLookup->fetch();
                    if ($dRow === false) {
                        throw new RuntimeException('Selected document does not belong to this case.');
                    }
                    if (empty($dRow['qr_id'])) {
                        throw new RuntimeException(
                            'Document "' . $dRow['document_title'] . '" does not have an active QR identity yet. Generate its QR code first.'
                        );
                    }
                    $qrIdsToLog[] = ['qr_id' => (int) $dRow['qr_id'], 'kind' => 'DOCUMENT', 'token' => (string) $dRow['qr_token']];
                    $labels[] = [
                        'entity_kind'             => 'DOCUMENT',
                        'qr_id'                   => (int) $dRow['qr_id'],
                        'qr_token'                => (string) $dRow['qr_token'],
                        'bundle_reference_number' => (string) $caseRow['bundle_reference_number'],
                        'document_reference'      => self::documentReferenceForId((int) $dRow['document_id']),
                        'document_type_name'      => (string) $dRow['type_name'],
                        'document_title'          => (string) $dRow['document_title'],
                        'bundle_order_index'      => (int) $dRow['bundle_order_index'],
                    ];
                }
            }

            self::appendPrintHistoryAndAuditInTransaction($pdo, $ctx, $caseId, $qrIdsToLog, $isReprint, $reason, $ip);

            $pdo->commit();
            return $labels;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Prepare any missing QR identities (for pre-existing legacy Common Filing cases) and print
     * the complete bundle + all registered document labels in one atomic transaction.
     * Existing bundle and document QR tokens are always preserved untouched.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function prepareMissingAndPrintAllForCase(
        PDO $pdo,
        array $authUser,
        int $caseId,
        bool $isReprint = false,
        string $reprintReason = '',
        ?string $ip = null
    ): array {
        $ctx = self::assertQrContext($authUser);
        $reason = self::normalizePrintReason($isReprint, $reprintReason);

        $pdo->beginTransaction();
        try {
            $caseStmt = $pdo->prepare(
                "SELECT c.case_id, c.temporary_case_number,
                        cb.bundle_id, cb.tracked_entity_id, cb.bundle_reference_number,
                        cb.current_section_id, cb.current_movement_status
                 FROM cases c
                 JOIN case_bundles cb ON cb.case_id = c.case_id
                 WHERE c.case_id = :cid AND c.registered_section_id = :cf_sid
                 FOR UPDATE OF c, cb"
            );
            $caseStmt->execute([':cid' => $caseId, ':cf_sid' => $ctx['section_id']]);
            $caseRow = $caseStmt->fetch();
            if ($caseRow === false) {
                throw new RuntimeException('Case not found within Common Filing Section scope.');
            }

            $bundleId = (int) $caseRow['bundle_id'];
            $bundleTeId = (int) $caseRow['tracked_entity_id'];

            $bqStmt = $pdo->prepare("SELECT qr_id, qr_token FROM qr_codes WHERE tracked_entity_id = :teid AND qr_status = 'ACTIVE' FOR UPDATE");
            $bqStmt->execute([':teid' => $bundleTeId]);
            $existingBundleQr = $bqStmt->fetch();
            if ($existingBundleQr === false) {
                if ((int) $caseRow['current_section_id'] !== $ctx['section_id'] || (string) $caseRow['current_movement_status'] !== 'REGISTERED') {
                    throw new RuntimeException('Case bundle is no longer in Common Filing REGISTERED custody for missing QR preparation.');
                }
                $bundleQrRes = self::ensureActiveQrInTransaction($pdo, $bundleTeId, 'CASE_BUNDLE', $ctx, [
                    'case_id'                 => $caseId,
                    'bundle_id'               => $bundleId,
                    'bundle_reference_number' => $caseRow['bundle_reference_number'],
                    'source'                  => 'LEGACY_PRINT_PREPARATION',
                ], $ip);
                $bundleQr = $bundleQrRes['qr'];
            } else {
                $bundleQr = $existingBundleQr;
            }

            $labels = [[
                'entity_kind'             => 'CASE_BUNDLE',
                'qr_id'                   => (int) $bundleQr['qr_id'],
                'qr_token'                => (string) $bundleQr['qr_token'],
                'bundle_reference_number' => (string) $caseRow['bundle_reference_number'],
                'document_reference'      => null,
                'document_type_name'      => null,
                'document_title'          => null,
                'bundle_order_index'      => null,
            ]];
            $qrIdsToLog = [[
                'qr_id' => (int) $bundleQr['qr_id'],
                'kind'  => 'CASE_BUNDLE',
                'token' => (string) $bundleQr['qr_token'],
            ]];

            $docsStmt = $pdo->prepare(
                "SELECT d.document_id, d.tracked_entity_id, d.document_title, d.bundle_order_index,
                        d.current_section_id, d.current_movement_status, dt.type_name,
                        q.qr_id, q.qr_token
                 FROM documents d
                 JOIN document_types dt ON dt.document_type_id = d.document_type_id
                 LEFT JOIN qr_codes q ON q.tracked_entity_id = d.tracked_entity_id AND q.qr_status = 'ACTIVE'
                 WHERE d.case_id = :cid AND d.bundle_id = :bid
                 ORDER BY d.bundle_order_index ASC
                 FOR UPDATE OF d"
            );
            $docsStmt->execute([':cid' => $caseId, ':bid' => $bundleId]);
            foreach ($docsStmt->fetchAll() as $dRow) {
                $docId = (int) $dRow['document_id'];
                if (empty($dRow['qr_id'])) {
                    if ((int) $dRow['current_section_id'] !== $ctx['section_id'] || (string) $dRow['current_movement_status'] !== 'REGISTERED') {
                        throw new RuntimeException('Document "' . $dRow['document_title'] . '" is no longer in Common Filing REGISTERED custody for QR preparation.');
                    }
                    $docQrRes = self::ensureActiveQrInTransaction($pdo, (int) $dRow['tracked_entity_id'], 'DOCUMENT', $ctx, [
                        'case_id'            => $caseId,
                        'bundle_id'          => $bundleId,
                        'document_id'        => $docId,
                        'document_reference' => self::documentReferenceForId($docId),
                        'order_index'        => (int) $dRow['bundle_order_index'],
                        'source'             => 'LEGACY_PRINT_PREPARATION',
                    ], $ip);
                    $docQrId = (int) $docQrRes['qr']['qr_id'];
                    $docQrToken = (string) $docQrRes['qr']['qr_token'];
                } else {
                    $docQrId = (int) $dRow['qr_id'];
                    $docQrToken = (string) $dRow['qr_token'];
                }

                $qrIdsToLog[] = ['qr_id' => $docQrId, 'kind' => 'DOCUMENT', 'token' => $docQrToken];
                $labels[] = [
                    'entity_kind'             => 'DOCUMENT',
                    'qr_id'                   => $docQrId,
                    'qr_token'                => $docQrToken,
                    'bundle_reference_number' => (string) $caseRow['bundle_reference_number'],
                    'document_reference'      => self::documentReferenceForId($docId),
                    'document_type_name'      => (string) $dRow['type_name'],
                    'document_title'          => (string) $dRow['document_title'],
                    'bundle_order_index'      => (int) $dRow['bundle_order_index'],
                ];
            }

            self::appendPrintHistoryAndAuditInTransaction($pdo, $ctx, $caseId, $qrIdsToLog, $isReprint, $reason, $ip);

            $pdo->commit();
            return $labels;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    private static function normalizePrintReason(bool $isReprint, string $reprintReason): string
    {
        $reason = trim($reprintReason);
        if ($isReprint) {
            $reason = Validator::requireNonEmpty($reason, 'Reprint Reason', 150);
            if (mb_strlen($reason, 'UTF-8') < 3) {
                throw new InvalidArgumentException('Reprint Reason must be at least 3 characters.');
            }
            return $reason;
        }
        if ($reason === '') {
            return 'Standard label print request';
        }
        return mb_strlen($reason, 'UTF-8') > 150 ? mb_substr($reason, 0, 150, 'UTF-8') : $reason;
    }

    /**
     * @param array<string, mixed> $ctx
     * @param array<int, array{qr_id: int, kind: string, token: string}> $qrIdsToLog
     */
    private static function appendPrintHistoryAndAuditInTransaction(
        PDO $pdo,
        array $ctx,
        int $caseId,
        array $qrIdsToLog,
        bool $isReprint,
        string $reason,
        ?string $ip
    ): void {
        $eventKind = $isReprint ? 'REPRINT_REQUESTED' : 'PRINT_REQUESTED';
        $auditAction = $isReprint ? 'QR_REPRINT_REQUESTED' : 'QR_PRINT_REQUESTED';

        foreach ($qrIdsToLog as $qItem) {
            $seqStmt = $pdo->prepare('SELECT COALESCE(MAX(print_sequence), 0) + 1 FROM qr_print_history WHERE qr_id = :qid');
            $seqStmt->execute([':qid' => $qItem['qr_id']]);
            $nextSeq = (int) $seqStmt->fetchColumn();

            $insHist = $pdo->prepare(
                'INSERT INTO qr_print_history (qr_id, print_sequence, print_reason, printed_by, event_kind, scope_label)
                 VALUES (:qid, :seq, :reason, :pby, :ekind, :scope)'
            );
            $insHist->execute([
                ':qid'    => $qItem['qr_id'],
                ':seq'    => $nextSeq,
                ':reason' => $reason,
                ':pby'    => $ctx['user_id'],
                ':ekind'  => $eventKind,
                ':scope'  => $ctx['scope_label'],
            ]);

            AuditService::log(
                $pdo,
                $ctx['user_id'],
                'QR_IDENTITY',
                $auditAction,
                'qr_codes',
                (string) $qItem['qr_id'],
                null,
                [
                    'scope'          => $ctx['scope_label'],
                    'case_id'        => $caseId,
                    'entity_kind'    => $qItem['kind'],
                    'print_sequence' => $nextSeq,
                    'reason'         => $reason,
                    'token_suffix'   => self::maskTokenForAudit($qItem['token']),
                    'result'         => 'SUCCESS',
                ],
                $ip
            );
        }
    }

    /**
     * Explicit authorised staff confirmation that a printed QR label was physically affixed.
     */
    public static function confirmLabelAffixed(
        PDO $pdo,
        array $authUser,
        int $caseId,
        string $entityKind,
        int $entityId,
        string $notes = '',
        ?string $ip = null
    ): void {
        $ctx = self::assertQrContext($authUser);
        $cleanNotes = trim($notes) === '' ? 'Physical label placement confirmed by staff' : mb_substr(trim($notes), 0, 255, 'UTF-8');

        $pdo->beginTransaction();
        try {
            $row = self::getAuthorizedEntityQr($pdo, $ctx['section_id'], $entityKind, $entityId);
            if ($row === null || (int) $row['case_id'] !== $caseId) {
                throw new RuntimeException('Tracked item not found for this case within Common Filing scope.');
            }
            if (empty($row['qr_id'])) {
                throw new RuntimeException('Cannot confirm label affixation before generating the QR identity.');
            }

            $qrId = (int) $row['qr_id'];
            $lock = $pdo->prepare('SELECT qr_id, label_affixed, qr_token FROM qr_codes WHERE qr_id = :qid FOR UPDATE');
            $lock->execute([':qid' => $qrId]);
            $lockedQr = $lock->fetch();
            if ($lockedQr === false) {
                throw new RuntimeException('QR record not found.');
            }

            self::markQrAffixedInTransaction($pdo, $qrId, (string) $lockedQr['qr_token'], $entityKind, $caseId, $ctx, $cleanNotes, $ip);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Explicit staff action confirming all generated QR labels on a case have been physically affixed.
     */
    public static function confirmAllLabelsAffixedForCase(
        PDO $pdo,
        array $authUser,
        int $caseId,
        string $notes = '',
        ?string $ip = null
    ): int {
        $ctx = self::assertQrContext($authUser);
        $cleanNotes = trim($notes) === '' ? 'Batch physical label placement confirmed by staff' : mb_substr(trim($notes), 0, 255, 'UTF-8');

        $pdo->beginTransaction();
        try {
            $summary = self::getCaseQrSummary($pdo, $ctx['section_id'], $caseId);
            if ($summary === null) {
                throw new RuntimeException('Case not found within Common Filing scope.');
            }
            if (!$summary['is_qr_complete']) {
                throw new RuntimeException('All bundle and document QR codes must be generated before confirming complete case labelling.');
            }

            $countConfirmed = 0;
            $bQr = $summary['bundle_qr'];
            if (!empty($bQr['qr_id']) && !(bool) $bQr['label_affixed']) {
                self::markQrAffixedInTransaction($pdo, (int) $bQr['qr_id'], (string) $bQr['qr_token'], 'CASE_BUNDLE', $caseId, $ctx, $cleanNotes, $ip);
                $countConfirmed++;
            }
            foreach ($summary['document_qrs'] as $dq) {
                if (!empty($dq['qr_id']) && !(bool) $dq['label_affixed']) {
                    self::markQrAffixedInTransaction($pdo, (int) $dq['qr_id'], (string) $dq['qr_token'], 'DOCUMENT', $caseId, $ctx, $cleanNotes, $ip);
                    $countConfirmed++;
                }
            }

            $pdo->commit();
            return $countConfirmed;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Paginated QR generation & print/affixation history strictly within Common Filing scope.
     *
     * @return array{rows: array<int, array<string, mixed>>, total: int, page: int, per_page: int, total_pages: int}
     */
    public static function listPrintHistory(
        PDO $pdo,
        int $cfSectionId,
        ?int $caseId = null,
        string $search = '',
        int $page = 1,
        int $perPage = 25
    ): array {
        $where = ['c.registered_section_id = :cf_sid'];
        $params = [':cf_sid' => $cfSectionId];

        if ($caseId !== null && $caseId > 0) {
            $where[] = 'c.case_id = :cid';
            $params[':cid'] = $caseId;
        }

        $searchClean = Validator::cleanString($search, 100);
        if ($searchClean !== '') {
            $where[] = '(c.temporary_case_number ILIKE :search OR cb.bundle_reference_number ILIKE :search OR COALESCE(d.document_title, \'\') ILIKE :search OR u.username ILIKE :search)';
            $params[':search'] = '%' . $searchClean . '%';
        }

        $whereSql = 'WHERE ' . implode(' AND ', $where);

        $baseFrom = "FROM qr_print_history qph
                     JOIN qr_codes q ON q.qr_id = qph.qr_id
                     JOIN tracked_entities te ON te.tracked_entity_id = q.tracked_entity_id
                     LEFT JOIN case_bundles cb_direct ON cb_direct.tracked_entity_id = te.tracked_entity_id
                     LEFT JOIN documents d ON d.tracked_entity_id = te.tracked_entity_id
                     LEFT JOIN case_bundles cb ON cb.bundle_id = COALESCE(cb_direct.bundle_id, d.bundle_id)
                     JOIN cases c ON c.case_id = cb.case_id
                     JOIN users u ON u.user_id = qph.printed_by
                     JOIN staff s ON s.staff_id = u.staff_id";

        $countStmt = $pdo->prepare("SELECT COUNT(*) $baseFrom $whereSql");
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
            "SELECT qph.print_id, qph.qr_id, qph.print_sequence, qph.event_kind, qph.print_reason,
                    qph.printed_at, qph.scope_label,
                    te.entity_kind, q.qr_status, q.label_affixed,
                    c.case_id, c.temporary_case_number, cb.bundle_reference_number,
                    d.document_id, d.document_title,
                    u.username AS actor_username, s.full_name AS actor_name
             $baseFrom
             $whereSql
             ORDER BY qph.printed_at DESC, qph.print_id DESC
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
            $r['item_reference'] = $r['entity_kind'] === 'DOCUMENT' && !empty($r['document_id'])
                ? self::documentReferenceForId((int) $r['document_id'])
                : (string) $r['bundle_reference_number'];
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
     * @param array<string, mixed> $ctx
     * @param array<string, mixed> $auditMeta
     * @return array{qr: array<string, mixed>, already_existed: bool}
     */
    public static function ensureActiveQrInTransaction(
        PDO $pdo,
        int $trackedEntityId,
        string $entityKind,
        array $ctx,
        array $auditMeta,
        ?string $ip
    ): array {
        $existingStmt = $pdo->prepare(
            "SELECT * FROM qr_codes WHERE tracked_entity_id = :teid AND qr_status = 'ACTIVE' FOR UPDATE"
        );
        $existingStmt->execute([':teid' => $trackedEntityId]);
        $existing = $existingStmt->fetch();
        if ($existing !== false) {
            return ['qr' => $existing, 'already_existed' => true];
        }

        $token = self::generateOpaqueToken();
        $ins = $pdo->prepare(
            "INSERT INTO qr_codes (
                tracked_entity_id, qr_token, qr_status, issued_by, issued_section_id, issued_table_id, label_affixed
             ) VALUES (
                :teid, :token, 'ACTIVE', :iby, :isec, :itbl, FALSE
             )
             RETURNING *"
        );
        $ins->bindValue(':teid', $trackedEntityId, PDO::PARAM_INT);
        $ins->bindValue(':token', $token, PDO::PARAM_STR);
        $ins->bindValue(':iby', $ctx['user_id'], PDO::PARAM_INT);
        $ins->bindValue(':isec', $ctx['section_id'], PDO::PARAM_INT);
        $ins->bindValue(':itbl', $ctx['table_id'], $ctx['table_id'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $ins->execute();
        $created = $ins->fetch();

        $actionType = $entityKind === 'CASE_BUNDLE' ? 'BUNDLE_QR_GENERATED' : 'DOCUMENT_QR_GENERATED';
        AuditService::log(
            $pdo,
            $ctx['user_id'],
            'QR_IDENTITY',
            $actionType,
            'qr_codes',
            (string) $created['qr_id'],
            null,
            array_merge($auditMeta, [
                'scope'             => $ctx['scope_label'],
                'tracked_entity_id' => $trackedEntityId,
                'token_suffix'      => self::maskTokenForAudit($token),
                'result'            => 'SUCCESS',
            ]),
            $ip
        );

        return ['qr' => $created, 'already_existed' => false];
    }

    /**
     * @param array<string, mixed> $ctx
     */
    private static function markQrAffixedInTransaction(
        PDO $pdo,
        int $qrId,
        string $qrToken,
        string $entityKind,
        int $caseId,
        array $ctx,
        string $notes,
        ?string $ip
    ): void {
        $upd = $pdo->prepare(
            'UPDATE qr_codes
             SET label_affixed = TRUE,
                 label_affixed_by = :uby,
                 label_affixed_at = NOW(),
                 label_affix_notes = :notes
             WHERE qr_id = :qid AND label_affixed = FALSE'
        );
        $upd->execute([
            ':uby'   => $ctx['user_id'],
            ':notes' => $notes,
            ':qid'   => $qrId,
        ]);

        if ($upd->rowCount() > 0) {
            $seqStmt = $pdo->prepare('SELECT COALESCE(MAX(print_sequence), 0) + 1 FROM qr_print_history WHERE qr_id = :qid');
            $seqStmt->execute([':qid' => $qrId]);
            $nextSeq = (int) $seqStmt->fetchColumn();

            $hist = $pdo->prepare(
                "INSERT INTO qr_print_history (qr_id, print_sequence, print_reason, printed_by, event_kind, scope_label)
                 VALUES (:qid, :seq, :reason, :uby, 'LABEL_AFFIXED_CONFIRMED', :scope)"
            );
            $hist->execute([
                ':qid'    => $qrId,
                ':seq'    => $nextSeq,
                ':reason' => mb_substr($notes, 0, 150, 'UTF-8'),
                ':uby'    => $ctx['user_id'],
                ':scope'  => $ctx['scope_label'],
            ]);

            AuditService::log(
                $pdo,
                $ctx['user_id'],
                'QR_IDENTITY',
                'QR_LABEL_AFFIXED_CONFIRMED',
                'qr_codes',
                (string) $qrId,
                ['label_affixed' => false],
                [
                    'scope'         => $ctx['scope_label'],
                    'case_id'       => $caseId,
                    'entity_kind'   => $entityKind,
                    'label_affixed' => true,
                    'token_suffix'  => self::maskTokenForAudit($qrToken),
                    'result'        => 'SUCCESS',
                ],
                $ip
            );
        }
    }
}

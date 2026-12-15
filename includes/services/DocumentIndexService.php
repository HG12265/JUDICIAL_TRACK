<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Versioned Document Index Service
 * Manages initial and corrected bundle document index snapshots while preserving complete version history.
 */

if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(403);
    exit('Access denied.');
}

require_once __DIR__ . '/QrCodeService.php';

final class DocumentIndexService
{
    /**
     * Create a new active document index version inside an existing DB transaction.
     * Any previous current version is preserved historically with is_current = FALSE.
     *
     * @param array<int, array{document_id: int, sequence_no: int, page_range_label: ?string, entry_notes: ?string}> $entries
     * @return array{index_version_id: int, version_number: int}
     */
    public static function createIndexVersionInTransaction(
        PDO $pdo,
        int $bundleId,
        array $entries,
        string $changeReason,
        int $actorUserId
    ): array {
        if (!$pdo->inTransaction()) {
            throw new RuntimeException('Document index version creation requires an active database transaction.');
        }
        if (count($entries) === 0) {
            throw new InvalidArgumentException('Document index version requires at least one document entry.');
        }

        $reasonClean = Validator::requireNonEmpty($changeReason, 'Index version reason', 255);

        $verStmt = $pdo->prepare(
            'SELECT index_version_id, version_number
             FROM document_index_versions
             WHERE bundle_id = :bid
             ORDER BY version_number DESC
             FOR UPDATE'
        );
        $verStmt->execute([':bid' => $bundleId]);
        $existingVersions = $verStmt->fetchAll();

        $nextVersion = 1;
        if (count($existingVersions) > 0) {
            $nextVersion = ((int) $existingVersions[0]['version_number']) + 1;
            $pdo->prepare(
                'UPDATE document_index_versions
                 SET is_current = FALSE
                 WHERE bundle_id = :bid AND is_current = TRUE'
            )->execute([':bid' => $bundleId]);
        }

        $insertVer = $pdo->prepare(
            'INSERT INTO document_index_versions (bundle_id, version_number, change_reason, is_current, created_by)
             VALUES (:bid, :ver, :reason, TRUE, :uid)
             RETURNING index_version_id'
        );
        $insertVer->bindValue(':bid', $bundleId, PDO::PARAM_INT);
        $insertVer->bindValue(':ver', $nextVersion, PDO::PARAM_INT);
        $insertVer->bindValue(':reason', $reasonClean, PDO::PARAM_STR);
        $insertVer->bindValue(':uid', $actorUserId, PDO::PARAM_INT);
        $insertVer->execute();
        $indexVersionId = (int) $insertVer->fetchColumn();

        $insertEntry = $pdo->prepare(
            'INSERT INTO document_index_entries (index_version_id, document_id, sequence_no, page_range_label, entry_notes)
             VALUES (:ivid, :did, :seq, :prange, :notes)'
        );

        foreach ($entries as $entry) {
            $insertEntry->bindValue(':ivid', $indexVersionId, PDO::PARAM_INT);
            $insertEntry->bindValue(':did', (int) $entry['document_id'], PDO::PARAM_INT);
            $insertEntry->bindValue(':seq', (int) $entry['sequence_no'], PDO::PARAM_INT);
            $insertEntry->bindValue(
                ':prange',
                $entry['page_range_label'] ?? null,
                empty($entry['page_range_label']) ? PDO::PARAM_NULL : PDO::PARAM_STR
            );
            $insertEntry->bindValue(
                ':notes',
                $entry['entry_notes'] ?? null,
                empty($entry['entry_notes']) ? PDO::PARAM_NULL : PDO::PARAM_STR
            );
            $insertEntry->execute();
        }

        return [
            'index_version_id' => $indexVersionId,
            'version_number'   => $nextVersion,
        ];
    }

    /**
     * Retrieve all index versions (newest first) with their document entries for a bundle.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function listIndexVersionsForBundle(PDO $pdo, int $bundleId): array
    {
        $verStmt = $pdo->prepare(
            'SELECT div.index_version_id, div.bundle_id, div.version_number, div.change_reason,
                    div.is_current, div.created_at, u.username AS created_by_username, s.full_name AS created_by_name
             FROM document_index_versions div
             JOIN users u ON u.user_id = div.created_by
             JOIN staff s ON s.staff_id = u.staff_id
             WHERE div.bundle_id = :bid
             ORDER BY div.version_number DESC'
        );
        $verStmt->execute([':bid' => $bundleId]);
        $versions = $verStmt->fetchAll();

        if (count($versions) === 0) {
            return [];
        }

        $entryStmt = $pdo->prepare(
            "SELECT die.index_entry_id, die.index_version_id, die.document_id, die.sequence_no,
                    die.page_range_label, die.entry_notes,
                    d.tracked_entity_id, d.document_type_id, d.document_title, d.document_description,
                    d.page_count, d.bundle_order_index, d.registration_date, d.physical_presence_status,
                    d.current_movement_status, d.created_at AS document_created_at,
                    dt.type_code, dt.type_name,
                    CASE WHEN EXISTS (
                        SELECT 1 FROM qr_codes qr WHERE qr.tracked_entity_id = d.tracked_entity_id AND qr.qr_status = 'ACTIVE'
                    ) THEN 'ISSUED' ELSE 'PENDING' END AS qr_status
             FROM document_index_entries die
             JOIN documents d ON d.document_id = die.document_id
             JOIN document_types dt ON dt.document_type_id = d.document_type_id
             WHERE die.index_version_id = :ivid
             ORDER BY die.sequence_no ASC"
        );

        foreach ($versions as &$v) {
            $entryStmt->execute([':ivid' => (int) $v['index_version_id']]);
            $v['entries'] = $entryStmt->fetchAll();
        }
        unset($v);

        return $versions;
    }

    /**
     * Search & filter paginated current document index entries within Common Filing registration scope.
     *
     * @param array{search?: string, document_type_id?: ?int, court_id?: ?int, date_from?: string, date_to?: string} $filters
     * @return array{rows: array<int, array<string, mixed>>, total: int, page: int, per_page: int, total_pages: int}
     */
    public static function listPaginatedDocumentIndexEntries(
        PDO $pdo,
        int $cfSectionId,
        array $filters = [],
        int $page = 1,
        int $perPage = 20
    ): array {
        $where = ['c.registered_section_id = :cf_sid', 'div.is_current = TRUE'];
        $params = [':cf_sid' => $cfSectionId];

        $search = Validator::cleanString((string) ($filters['search'] ?? ''), 100);
        if ($search !== '') {
            $where[] = '(c.temporary_case_number ILIKE :search OR cb.bundle_reference_number ILIKE :search OR d.document_title ILIKE :search)';
            $params[':search'] = '%' . $search . '%';
        }

        if (!empty($filters['document_type_id'])) {
            $where[] = 'd.document_type_id = :dtid';
            $params[':dtid'] = (int) $filters['document_type_id'];
        }

        if (!empty($filters['court_id'])) {
            $where[] = 'c.original_court_id = :cid';
            $params[':cid'] = (int) $filters['court_id'];
        }

        $dateFrom = Validator::cleanString((string) ($filters['date_from'] ?? ''), 10);
        if ($dateFrom !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
            $where[] = 'd.registration_date >= :dfrom';
            $params[':dfrom'] = $dateFrom;
        }

        $dateTo = Validator::cleanString((string) ($filters['date_to'] ?? ''), 10);
        if ($dateTo !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
            $where[] = 'd.registration_date <= :dto';
            $params[':dto'] = $dateTo;
        }

        $whereSql = 'WHERE ' . implode(' AND ', $where);

        $countStmt = $pdo->prepare(
            "SELECT COUNT(*)
             FROM document_index_entries die
             JOIN document_index_versions div ON div.index_version_id = die.index_version_id
             JOIN case_bundles cb ON cb.bundle_id = div.bundle_id
             JOIN cases c ON c.case_id = cb.case_id
             JOIN documents d ON d.document_id = die.document_id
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
            "SELECT c.case_id, c.temporary_case_number, c.filing_date,
                    cb.bundle_id, cb.bundle_reference_number,
                    dc.court_code, dc.court_name,
                    div.version_number AS index_version_number,
                    die.sequence_no, die.page_range_label, die.entry_notes,
                    d.document_id, d.bundle_id AS doc_bundle_id, d.document_title, d.document_description, d.page_count,
                    d.bundle_order_index, d.registration_date, d.created_at,
                    dt.type_code, dt.type_name,
                    u.username AS registered_by_username, s.full_name AS registered_by_name,
                    qr.qr_id,
                    COALESCE(qr.label_affixed, FALSE) AS label_affixed,
                    CASE WHEN qr.qr_id IS NOT NULL THEN 'GENERATED' ELSE 'PENDING' END AS qr_status
             FROM document_index_entries die
             JOIN document_index_versions div ON div.index_version_id = die.index_version_id
             JOIN case_bundles cb ON cb.bundle_id = div.bundle_id
             JOIN cases c ON c.case_id = cb.case_id
             JOIN courts dc ON dc.court_id = c.original_court_id
             JOIN documents d ON d.document_id = die.document_id
             JOIN document_types dt ON dt.document_type_id = d.document_type_id
             JOIN users u ON u.user_id = d.created_by
             JOIN staff s ON s.staff_id = u.staff_id
             LEFT JOIN qr_codes qr ON qr.tracked_entity_id = d.tracked_entity_id AND qr.qr_status = 'ACTIVE'
             $whereSql
             ORDER BY c.created_at DESC, die.sequence_no ASC
             LIMIT :lim OFFSET :off"
        );
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->bindValue(':lim', $perPage, PDO::PARAM_INT);
        $stmt->bindValue(':off', $offset, PDO::PARAM_INT);
        $stmt->execute();

        $rows = $stmt->fetchAll();
        foreach ($rows as &$row) {
            $row['document_reference'] = QrCodeService::documentReferenceForId((int) $row['document_id']);
            $row['label_affixed'] = !empty($row['label_affixed']) && $row['label_affixed'] !== 'f';
        }
        unset($row);

        return [
            'rows'        => $rows,
            'total'       => $total,
            'page'        => $page,
            'per_page'    => $perPage,
            'total_pages' => $totalPages,
        ];
    }
}

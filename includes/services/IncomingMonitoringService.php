<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Super Admin Incoming Files & Pending Receipt Monitoring Service (UI Phase 12)
 * Strictly read-only district-wide monitoring of genuine pending internal IN_TRANSIT movements.
 * Never mutates movements, receipts, custody, or operational queues.
 */

if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(403);
    exit('Access denied.');
}

final class IncomingMonitoringService
{
    public const ALLOWED_PAGE_SIZES = [10, 25, 50];

    public static function formatIst(?string $ts): string
    {
        if ($ts === null || trim($ts) === '') {
            return '—';
        }
        try {
            return (new DateTimeImmutable($ts))->setTimezone(new DateTimeZone('Asia/Kolkata'))->format('d M Y, h:i A') . ' IST';
        } catch (Throwable) {
            return substr($ts, 0, 19);
        }
    }

    public static function nowIstLabel(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('d M Y, h:i A') . ' IST';
    }

    /**
     * Format elapsed pending seconds into readable text + severity bucket.
     *
     * @return array{label: string, level: string}
     */
    public static function formatDuration(int $seconds): array
    {
        $sec = max(0, $seconds);
        $days = intdiv($sec, 86400);
        $hrs = intdiv($sec % 86400, 3600);
        $mins = intdiv($sec % 3600, 60);

        if ($days > 0) {
            $label = $days . ($days === 1 ? ' day' : ' days') . ($hrs > 0 ? ' ' . $hrs . ($hrs === 1 ? ' hr' : ' hrs') : '');
        } elseif ($hrs > 0) {
            $label = $hrs . ($hrs === 1 ? ' hr' : ' hrs') . ($mins > 0 ? ' ' . $mins . ($mins === 1 ? ' min' : ' mins') : '');
        } else {
            $m = max(1, $mins);
            $label = $m . ($m === 1 ? ' minute' : ' minutes');
        }

        $level = $sec > 172800 ? 'danger' : ($sec >= 86400 ? 'warn' : 'ok');
        return ['label' => $label, 'level' => $level];
    }

    /**
     * Shared WHERE fragment for genuine pending internal receipts.
     */
    private static function basePendingWhere(): string
    {
        return "m.destination_type = 'INTERNAL'
                AND m.movement_status_code = 'IN_TRANSIT'
                AND te.entity_kind IN ('CASE_BUNDLE', 'DOCUMENT')
                AND NOT EXISTS (SELECT 1 FROM movement_receipts mr WHERE mr.movement_id = m.movement_id)";
    }

    /**
     * 5 summary cards backed by PostgreSQL server timestamps.
     *
     * @return array{total_pending: int, case_bundles: int, individual_documents: int, over_24h: int, over_48h: int}
     */
    public static function getStats(PDO $pdo): array
    {
        $base = self::basePendingWhere();
        $row = $pdo->query(
            "SELECT
                COUNT(DISTINCT m.movement_id)::INT AS total_pending,
                COUNT(DISTINCT m.movement_id) FILTER (WHERE te.entity_kind = 'CASE_BUNDLE')::INT AS case_bundles,
                COUNT(DISTINCT m.movement_id) FILTER (WHERE te.entity_kind = 'DOCUMENT')::INT AS individual_documents,
                COUNT(DISTINCT m.movement_id) FILTER (WHERE EXTRACT(EPOCH FROM (NOW() - m.dispatched_at)) >= 86400)::INT AS over_24h,
                COUNT(DISTINCT m.movement_id) FILTER (WHERE EXTRACT(EPOCH FROM (NOW() - m.dispatched_at)) > 172800)::INT AS over_48h
             FROM movements m
             JOIN tracked_entities te ON te.tracked_entity_id = m.tracked_entity_id
             WHERE {$base}"
        )->fetch() ?: [];

        return [
            'total_pending'        => (int) ($row['total_pending'] ?? 0),
            'case_bundles'         => (int) ($row['case_bundles'] ?? 0),
            'individual_documents' => (int) ($row['individual_documents'] ?? 0),
            'over_24h'             => (int) ($row['over_24h'] ?? 0),
            'over_48h'             => (int) ($row['over_48h'] ?? 0),
        ];
    }

    /**
     * Single grouped query for Court-wise & Section-wise pending breakdown (zero N+1).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function getCourtSectionBreakdown(PDO $pdo): array
    {
        $base = self::basePendingWhere();
        $rows = $pdo->query(
            "SELECT
                COALESCE(dc.court_id, 0) AS court_key,
                CASE WHEN ds.scope_level = 'DISTRICT' THEN 'District Common Filing' ELSE COALESCE(dc.court_name, 'Unassigned Court') END AS court_name,
                CASE WHEN ds.scope_level = 'DISTRICT' THEN 'COMMON_FILING' ELSE COALESCE(dc.court_id::TEXT, '') END AS court_filter_val,
                ds.section_id,
                ds.section_name,
                COUNT(DISTINCT m.movement_id) FILTER (WHERE te.entity_kind = 'CASE_BUNDLE')::INT AS bundles,
                COUNT(DISTINCT m.movement_id) FILTER (WHERE te.entity_kind = 'DOCUMENT')::INT AS docs,
                COUNT(DISTINCT m.movement_id)::INT AS total_pending,
                COUNT(DISTINCT m.movement_id) FILTER (WHERE EXTRACT(EPOCH FROM (NOW() - m.dispatched_at)) >= 86400)::INT AS over_24h,
                COUNT(DISTINCT m.movement_id) FILTER (WHERE EXTRACT(EPOCH FROM (NOW() - m.dispatched_at)) > 172800)::INT AS over_48h
             FROM movements m
             JOIN tracked_entities te ON te.tracked_entity_id = m.tracked_entity_id
             JOIN sections ds ON ds.section_id = m.destination_section_id
             LEFT JOIN courts dc ON dc.court_id = m.destination_court_id
             WHERE {$base}
             GROUP BY court_key, court_name, court_filter_val, ds.section_id, ds.section_name
             ORDER BY total_pending DESC, court_name ASC, ds.section_name ASC"
        )->fetchAll();

        $grouped = [];
        foreach ($rows as $r) {
            $ck = (string) $r['court_filter_val'];
            if (!isset($grouped[$ck])) {
                $grouped[$ck] = [
                    'court_filter'  => $ck,
                    'court_name'    => (string) $r['court_name'],
                    'bundles'       => 0,
                    'docs'          => 0,
                    'total_pending' => 0,
                    'over_24h'      => 0,
                    'over_48h'      => 0,
                    'sections'      => [],
                ];
            }
            $b = (int) $r['bundles'];
            $d = (int) $r['docs'];
            $t = (int) $r['total_pending'];
            $o24 = (int) $r['over_24h'];
            $o48 = (int) $r['over_48h'];
            $grouped[$ck]['bundles'] += $b;
            $grouped[$ck]['docs'] += $d;
            $grouped[$ck]['total_pending'] += $t;
            $grouped[$ck]['over_24h'] += $o24;
            $grouped[$ck]['over_48h'] += $o48;
            $grouped[$ck]['sections'][] = [
                'section_id'    => (int) $r['section_id'],
                'section_name'  => (string) $r['section_name'],
                'bundles'       => $b,
                'docs'          => $d,
                'total_pending' => $t,
                'over_24h'      => $o24,
                'over_48h'      => $o48,
            ];
        }
        return array_values($grouped);
    }

    /**
     * Paginated, filterable Pending Incoming Directory.
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, page_size: int, total_pages: int}
     */
    public static function listIncoming(PDO $pdo, array $filters = [], int $page = 1, int $pageSize = 10, bool $exportAll = false): array
    {
        $where = [self::basePendingWhere()];
        $params = [];

        $itemType = strtoupper(trim((string) ($filters['item_type'] ?? '')));
        if (in_array($itemType, ['CASE_BUNDLE', 'DOCUMENT'], true)) {
            $where[] = 'te.entity_kind = :itype';
            $params[':itype'] = $itemType;
        }

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $where[] = "(LOWER(COALESCE(c_b.temporary_case_number, c_d.temporary_case_number, '')) LIKE LOWER(:q)
                         OR LOWER(COALESCE(c_b.permanent_case_number, c_d.permanent_case_number, '')) LIKE LOWER(:q)
                         OR LOWER(COALESCE(cb_b.bundle_reference_number, cb_d.bundle_reference_number, '')) LIKE LOWER(:q)
                         OR LOWER(COALESCE(d.document_title, '')) LIKE LOWER(:q))";
            $params[':q'] = '%' . $search . '%';
        }

        $srcCourt = (int) ($filters['src_court_id'] ?? 0);
        if ($srcCourt > 0) {
            $where[] = 'm.source_court_id = :scid';
            $params[':scid'] = $srcCourt;
        }
        $srcSec = (int) ($filters['src_section_id'] ?? 0);
        if ($srcSec > 0) {
            $where[] = 'm.source_section_id = :ssid';
            $params[':ssid'] = $srcSec;
        }

        $destCourt = trim((string) ($filters['dest_court_id'] ?? ''));
        if ($destCourt === 'COMMON_FILING') {
            $where[] = "ds.scope_level = 'DISTRICT'";
        } elseif ($destCourt !== '' && ctype_digit($destCourt) && (int) $destCourt > 0) {
            $where[] = 'm.destination_court_id = :dcid';
            $params[':dcid'] = (int) $destCourt;
        }
        $destSec = (int) ($filters['dest_section_id'] ?? 0);
        if ($destSec > 0) {
            $where[] = 'm.destination_section_id = :dsid';
            $params[':dsid'] = $destSec;
        }
        $destTbl = (int) ($filters['dest_table_id'] ?? 0);
        if ($destTbl > 0) {
            $where[] = 'm.destination_table_id = :dtid';
            $params[':dtid'] = $destTbl;
        }

        $dFrom = trim((string) ($filters['date_from'] ?? ''));
        if ($dFrom !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dFrom)) {
            $where[] = 'm.dispatched_at >= :df::DATE';
            $params[':df'] = $dFrom;
        }
        $dTo = trim((string) ($filters['date_to'] ?? ''));
        if ($dTo !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dTo)) {
            $where[] = "m.dispatched_at < (:dt::DATE + INTERVAL '1 day')";
            $params[':dt'] = $dTo;
        }

        $duration = strtolower(trim((string) ($filters['duration'] ?? '')));
        if ($duration === 'under_24') {
            $where[] = 'EXTRACT(EPOCH FROM (NOW() - m.dispatched_at)) < 86400';
        } elseif ($duration === '24_48') {
            $where[] = 'EXTRACT(EPOCH FROM (NOW() - m.dispatched_at)) >= 86400 AND EXTRACT(EPOCH FROM (NOW() - m.dispatched_at)) <= 172800';
        } elseif ($duration === 'over_24') {
            $where[] = 'EXTRACT(EPOCH FROM (NOW() - m.dispatched_at)) >= 86400';
        } elseif ($duration === 'over_48') {
            $where[] = 'EXTRACT(EPOCH FROM (NOW() - m.dispatched_at)) > 172800';
        }

        $sort = strtolower(trim((string) ($filters['sort'] ?? 'oldest')));
        $orderSql = $sort === 'newest'
            ? 'm.dispatched_at DESC, m.movement_id DESC'
            : 'm.dispatched_at ASC, m.movement_id ASC';

        $joins = "JOIN tracked_entities te ON te.tracked_entity_id = m.tracked_entity_id
                  JOIN sections ss ON ss.section_id = m.source_section_id
                  LEFT JOIN courts sc ON sc.court_id = m.source_court_id
                  LEFT JOIN section_tables st ON st.table_id = m.source_table_id
                  JOIN sections ds ON ds.section_id = m.destination_section_id
                  LEFT JOIN courts dc ON dc.court_id = m.destination_court_id
                  LEFT JOIN section_tables dtbl ON dtbl.table_id = m.destination_table_id
                  JOIN staff dsf ON dsf.staff_id = m.dispatching_staff_id
                  LEFT JOIN case_bundles cb_b ON cb_b.tracked_entity_id = te.tracked_entity_id AND te.entity_kind = 'CASE_BUNDLE'
                  LEFT JOIN cases c_b ON c_b.case_id = cb_b.case_id
                  LEFT JOIN documents d ON d.tracked_entity_id = te.tracked_entity_id AND te.entity_kind = 'DOCUMENT'
                  LEFT JOIN case_bundles cb_d ON cb_d.bundle_id = d.bundle_id
                  LEFT JOIN cases c_d ON c_d.case_id = d.case_id";

        $whereSql = 'WHERE ' . implode(' AND ', $where);
        $cntStmt = $pdo->prepare("SELECT COUNT(DISTINCT m.movement_id)::INT FROM movements m {$joins} {$whereSql}");
        $cntStmt->execute($params);
        $total = (int) $cntStmt->fetchColumn();

        if (!in_array($pageSize, self::ALLOWED_PAGE_SIZES, true)) { $pageSize = 10; }
        $totalPages = max(1, (int) ceil($total / $pageSize));
        $page = max(1, min($page, $totalPages));
        $limitSql = '';
        if (!$exportAll) {
            $offset = ($page - 1) * $pageSize;
            $limitSql = sprintf('LIMIT %d OFFSET %d', $pageSize, $offset);
        }

        $sql = "SELECT
                    m.movement_id, m.dispatched_at, m.dispatch_remarks,
                    EXTRACT(EPOCH FROM (NOW() - m.dispatched_at))::INT AS elapsed_seconds,
                    te.entity_kind,
                    COALESCE(c_b.temporary_case_number, c_d.temporary_case_number, '—') AS temporary_case_number,
                    COALESCE(c_b.permanent_case_number, c_d.permanent_case_number, '') AS permanent_case_number,
                    COALESCE(cb_b.bundle_reference_number, cb_d.bundle_reference_number, '—') AS bundle_reference_number,
                    COALESCE(cb_b.bundle_id, cb_d.bundle_id, 0) AS bundle_id,
                    COALESCE(d.document_title, '') AS document_title,
                    CASE WHEN ss.scope_level = 'DISTRICT' THEN 'Common Filing' ELSE COALESCE(sc.court_name, '—') END AS source_court,
                    ss.section_name AS source_section,
                    COALESCE(st.table_name, '') AS source_table,
                    CASE WHEN ds.scope_level = 'DISTRICT' THEN 'Common Filing' ELSE COALESCE(dc.court_name, '—') END AS dest_court,
                    ds.section_name AS dest_section,
                    COALESCE(dtbl.table_name, '') AS dest_table,
                    dsf.full_name AS dispatched_by
                FROM movements m
                {$joins}
                {$whereSql}
                ORDER BY {$orderSql}
                {$limitSql}";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        $items = [];
        foreach ($stmt->fetchAll() as $r) {
            $dur = self::formatDuration((int) $r['elapsed_seconds']);
            $srcParts = array_filter([(string) $r['source_court'], (string) $r['source_section'], (string) $r['source_table']]);
            $dstParts = array_filter([(string) $r['dest_court'], (string) $r['dest_section'], (string) $r['dest_table']]);
            $items[] = [
                'movement_id'             => (int) $r['movement_id'],
                'bundle_id'               => (int) $r['bundle_id'],
                'entity_kind'             => (string) $r['entity_kind'],
                'item_type_label'         => $r['entity_kind'] === 'CASE_BUNDLE' ? 'Case Bundle' : 'Individual Document',
                'temporary_case_number'   => (string) $r['temporary_case_number'],
                'permanent_case_number'   => (string) $r['permanent_case_number'],
                'bundle_reference_number' => (string) $r['bundle_reference_number'],
                'document_title'          => (string) $r['document_title'],
                'source_label'            => implode(' → ', $srcParts),
                'dest_label'              => implode(' → ', $dstParts),
                'dispatched_by'           => (string) $r['dispatched_by'],
                'dispatched_at_ist'       => self::formatIst((string) $r['dispatched_at']),
                'duration_label'          => $dur['label'],
                'duration_level'          => $dur['level'],
                'status_label'            => 'In Transit',
            ];
        }

        return [
            'items'       => $items,
            'total'       => $total,
            'page'        => $page,
            'page_size'   => $pageSize,
            'total_pages' => $totalPages,
        ];
    }

    /**
     * On-demand 4-tab Incoming File Details Drawer payload (read-only).
     *
     * @return array<string, mixed>|null
     */
    public static function getMovementDetails(PDO $pdo, int $movementId): ?array
    {
        $stmt = $pdo->prepare(
            "SELECT m.movement_id, m.tracked_entity_id, m.movement_status_code, m.dispatched_at, m.dispatch_remarks,
                    EXTRACT(EPOCH FROM (NOW() - m.dispatched_at))::INT AS elapsed_seconds,
                    te.entity_kind,
                    CASE WHEN ss.scope_level = 'DISTRICT' THEN 'Common Filing' ELSE COALESCE(sc.court_name, '—') END AS source_court,
                    ss.section_name AS source_section,
                    COALESCE(st.table_name, 'Direct Section') AS source_table,
                    CASE WHEN ds.scope_level = 'DISTRICT' THEN 'Common Filing' ELSE COALESCE(dc.court_name, '—') END AS dest_court,
                    ds.section_name AS dest_section,
                    COALESCE(dtbl.table_name, 'Direct Section') AS dest_table,
                    dsf.full_name AS dispatched_by,
                    COALESCE(cb_b.bundle_id, cb_d.bundle_id) AS bundle_id,
                    COALESCE(cb_b.bundle_reference_number, cb_d.bundle_reference_number) AS bundle_ref,
                    COALESCE(c_b.temporary_case_number, c_d.temporary_case_number) AS temp_case_no,
                    COALESCE(c_b.permanent_case_number, c_d.permanent_case_number, '') AS perm_case_no,
                    COALESCE(c_b.case_type, c_d.case_type) AS case_type,
                    COALESCE(oc_b.court_name, oc_d.court_name, '—') AS original_court,
                    COALESCE(cc_b.court_name, cc_d.court_name, '—') AS current_court,
                    COALESCE(d.document_title, '') AS document_title
             FROM movements m
             JOIN tracked_entities te ON te.tracked_entity_id = m.tracked_entity_id
             JOIN sections ss ON ss.section_id = m.source_section_id
             LEFT JOIN courts sc ON sc.court_id = m.source_court_id
             LEFT JOIN section_tables st ON st.table_id = m.source_table_id
             LEFT JOIN sections ds ON ds.section_id = m.destination_section_id
             LEFT JOIN courts dc ON dc.court_id = m.destination_court_id
             LEFT JOIN section_tables dtbl ON dtbl.table_id = m.destination_table_id
             JOIN staff dsf ON dsf.staff_id = m.dispatching_staff_id
             LEFT JOIN case_bundles cb_b ON cb_b.tracked_entity_id = te.tracked_entity_id AND te.entity_kind = 'CASE_BUNDLE'
             LEFT JOIN cases c_b ON c_b.case_id = cb_b.case_id
             LEFT JOIN courts oc_b ON oc_b.court_id = c_b.original_court_id
             LEFT JOIN courts cc_b ON cc_b.court_id = c_b.current_court_id
             LEFT JOIN documents d ON d.tracked_entity_id = te.tracked_entity_id AND te.entity_kind = 'DOCUMENT'
             LEFT JOIN case_bundles cb_d ON cb_d.bundle_id = d.bundle_id
             LEFT JOIN cases c_d ON c_d.case_id = d.case_id
             LEFT JOIN courts oc_d ON oc_d.court_id = c_d.original_court_id
             LEFT JOIN courts cc_d ON cc_d.court_id = c_d.current_court_id
             WHERE m.movement_id = :mid
             LIMIT 1"
        );
        $stmt->execute([':mid' => $movementId]);
        $m = $stmt->fetch();
        if ($m === false) {
            return null;
        }

        $dur = self::formatDuration((int) $m['elapsed_seconds']);

        // Movement history timeline for the same tracked entity
        $hStmt = $pdo->prepare(
            "SELECT m.movement_id, m.movement_status_code, m.dispatched_at,
                    CASE WHEN ss.scope_level = 'DISTRICT' THEN 'Common Filing' ELSE COALESCE(sc.court_name, '—') END || ' → ' || ss.section_name AS src_lbl,
                    CASE WHEN m.destination_type = 'OTHER' THEN COALESCE(m.other_destination_text, 'Other')
                         ELSE (CASE WHEN ds.scope_level = 'DISTRICT' THEN 'Common Filing' ELSE COALESCE(dc.court_name, '—') END || ' → ' || COALESCE(ds.section_name, '—'))
                    END AS dst_lbl,
                    dsf.full_name AS sent_by,
                    rsf.full_name AS recv_by,
                    mr.received_at
             FROM movements m
             JOIN sections ss ON ss.section_id = m.source_section_id
             LEFT JOIN courts sc ON sc.court_id = m.source_court_id
             LEFT JOIN sections ds ON ds.section_id = m.destination_section_id
             LEFT JOIN courts dc ON dc.court_id = m.destination_court_id
             JOIN staff dsf ON dsf.staff_id = m.dispatching_staff_id
             LEFT JOIN movement_receipts mr ON mr.movement_id = m.movement_id
             LEFT JOIN staff rsf ON rsf.staff_id = mr.receiving_staff_id
             WHERE m.tracked_entity_id = :teid
             ORDER BY m.dispatched_at DESC, m.movement_id DESC"
        );
        $hStmt->execute([':teid' => (int) $m['tracked_entity_id']]);
        $timeline = [];
        foreach ($hStmt->fetchAll() as $hr) {
            $timeline[] = [
                'movement_id' => (int) $hr['movement_id'],
                'is_current'  => ((int) $hr['movement_id'] === $movementId),
                'src_lbl'     => (string) $hr['src_lbl'],
                'dst_lbl'     => (string) $hr['dst_lbl'],
                'sent_by'     => (string) $hr['sent_by'],
                'sent_at'     => self::formatIst((string) $hr['dispatched_at']),
                'recv_by'     => $hr['recv_by'] !== null ? (string) $hr['recv_by'] : 'Pending',
                'recv_at'     => $hr['received_at'] !== null ? self::formatIst((string) $hr['received_at']) : 'Pending',
                'status'      => $hr['movement_status_code'] === 'IN_TRANSIT' ? 'In Transit' : ucwords(strtolower(str_replace('_', ' ', (string) $hr['movement_status_code']))),
            ];
        }

        // Documents in parent bundle
        $docs = [];
        if ($m['bundle_id'] !== null) {
            $dStmt = $pdo->prepare(
                "SELECT d.document_title, dt.type_name, d.physical_presence_status,
                        COALESCE(sec.section_name, 'Inside Bundle') AS loc_name
                 FROM documents d
                 JOIN document_types dt ON dt.document_type_id = d.document_type_id
                 LEFT JOIN sections sec ON sec.section_id = d.current_section_id
                 WHERE d.bundle_id = :bid
                 ORDER BY d.bundle_order_index ASC"
            );
            $dStmt->execute([':bid' => (int) $m['bundle_id']]);
            foreach ($dStmt->fetchAll() as $dr) {
                $docs[] = [
                    'title'    => (string) $dr['document_title'],
                    'type'     => (string) $dr['type_name'],
                    'status'   => ucwords(strtolower(str_replace('_', ' ', (string) $dr['physical_presence_status']))),
                    'location' => (string) $dr['loc_name'],
                ];
            }
        }

        return [
            'overview' => [
                'movement_id'     => $movementId,
                'item_type'       => $m['entity_kind'] === 'CASE_BUNDLE' ? 'Case Bundle' : 'Individual Document',
                'temp_case_no'    => (string) $m['temp_case_no'],
                'perm_case_no'    => (string) $m['perm_case_no'],
                'case_type'       => (string) $m['case_type'],
                'original_court'  => (string) $m['original_court'],
                'current_court'   => (string) $m['current_court'],
                'bundle_ref'      => (string) $m['bundle_ref'],
                'document_title'  => (string) $m['document_title'],
                'status_label'    => $m['movement_status_code'] === 'IN_TRANSIT' ? 'In Transit' : ucwords(strtolower(str_replace('_', ' ', (string) $m['movement_status_code']))),
            ],
            'dispatch' => [
                'source_court'   => (string) $m['source_court'],
                'source_section' => (string) $m['source_section'],
                'source_table'   => (string) $m['source_table'],
                'dispatched_by'  => (string) $m['dispatched_by'],
                'dispatched_at'  => self::formatIst((string) $m['dispatched_at']),
                'dest_court'     => (string) $m['dest_court'],
                'dest_section'   => (string) $m['dest_section'],
                'dest_table'     => (string) $m['dest_table'],
                'duration_label' => $dur['label'],
                'duration_level' => $dur['level'],
                'remarks'        => $m['dispatch_remarks'] !== null && trim((string) $m['dispatch_remarks']) !== '' ? (string) $m['dispatch_remarks'] : '—',
            ],
            'timeline'  => $timeline,
            'documents' => $docs,
        ];
    }
}

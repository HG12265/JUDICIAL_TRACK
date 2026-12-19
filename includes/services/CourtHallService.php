<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Phase 11 Court Hall Hearing, Adjournment & Authorised Outcome Service
 * Keeps judicial hearing proceedings strictly separated from physical custody/movement events,
 * enforces Court Hall physical custody & table isolation, preserves immutable hearing history,
 * and requires explicit authorisation for Final Disposal confirmation.
 */

if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(403);
    exit('Access denied.');
}

require_once __DIR__ . '/CustodyService.php';
require_once __DIR__ . '/CaseRegistrationService.php';
require_once __DIR__ . '/QrCodeService.php';
require_once __DIR__ . '/BenchClerkService.php';

final class CourtHallService
{
    public const DISPOSAL_PENDING_NOTE = 'Pending Store Room / Record Section placement (Phase 16)';

    /**
     * Dynamically detect whether the authenticated user's single active assignment
     * belongs to a Court Hall Section or Court Hall Work Table.
     *
     * @param array<string, mixed> $authUser
     */
    public static function isCourtHallAssignment(array $authUser): bool
    {
        $active = $authUser['active_assignment'] ?? null;
        if (!is_array($active)) {
            return false;
        }
        $roleCode = (string) ($active['role_code'] ?? '');
        $secType = (string) ($active['section_type_code'] ?? '');
        return in_array($roleCode, ['SECTION_STAFF', 'TABLE_STAFF'], true)
            && $secType === 'COURT_HALL'
            && !empty($active['court_id'])
            && !empty($active['section_id']);
    }

    /**
     * Assert active operational Court Hall actor and optional permission.
     *
     * @param array<string, mixed> $authUser
     * @return array<string, mixed>
     */
    public static function assertCourtHallActor(
        PDO $pdo,
        array $authUser,
        ?string $requiredPermission = null,
        ?string $ip = null
    ): array {
        try {
            $actor = CustodyService::assertOperationalActor($pdo, $authUser, $requiredPermission);
        } catch (RuntimeException $e) {
            if (!empty($authUser['user_id'])) {
                $scope = !empty($authUser['active_assignment'])
                    ? WorkspaceContext::formatAuditScope($authUser['active_assignment'])
                    : 'UNASSIGNED';
                AuditService::log(
                    $pdo,
                    (int) $authUser['user_id'],
                    'SPECIAL_WORKFLOWS',
                    'UNAUTHORISED_HEARING_ACTION_DENIED',
                    'case_hearings',
                    'ACCESS',
                    null,
                    ['scope' => $scope, 'reason' => $e->getMessage(), 'result' => 'DENIED'],
                    $ip
                );
            }
            throw $e;
        }

        if (($actor['section_type_code'] ?? '') !== 'COURT_HALL' || $actor['court_id'] === null) {
            AuditService::log(
                $pdo,
                (int) $actor['user_id'],
                'SPECIAL_WORKFLOWS',
                'UNAUTHORISED_HEARING_ACTION_DENIED',
                'case_hearings',
                'ACCESS',
                null,
                [
                    'scope'             => $actor['scope_label'],
                    'section_type_code' => $actor['section_type_code'] ?? '',
                    'reason'            => 'NON_COURT_HALL_SECTION',
                    'result'            => 'DENIED',
                ],
                $ip
            );
            throw new RuntimeException('Access denied: hearing proceedings are restricted strictly to an assigned Court Hall Section or Work Table.');
        }

        return $actor;
    }

    /**
     * Assert valid scoped viewer across Court Hall, Bench Clerk, Court Admin, and Super Admin.
     *
     * @param array<string, mixed> $authUser
     * @return array<string, mixed>
     */
    public static function assertHearingViewer(PDO $pdo, array $authUser, ?string $ip = null): array
    {
        $ctx = CustodyService::assertMonitoringContext($authUser);
        $role = (string) $ctx['role_code'];

        if (in_array($role, ['SUPER_ADMIN', 'COURT_ADMIN'], true)) {
            return [
                'mode'       => $role,
                'user_id'    => (int) $ctx['user_id'],
                'court_id'   => $ctx['court_id'],
                'section_id' => null,
                'table_id'   => null,
                'scope_label'=> (string) $ctx['scope_label'],
            ];
        }

        if (self::isCourtHallAssignment($authUser)) {
            $actor = self::assertCourtHallActor($pdo, $authUser, null, $ip);
            return [
                'mode'       => 'COURT_HALL_' . $actor['role_code'],
                'role_code'  => $actor['role_code'],
                'user_id'    => (int) $actor['user_id'],
                'court_id'   => (int) $actor['court_id'],
                'section_id' => (int) $actor['section_id'],
                'table_id'   => $actor['role_code'] === 'TABLE_STAFF' ? (int) $actor['table_id'] : null,
                'scope_label'=> (string) $actor['scope_label'],
            ];
        }

        if (BenchClerkService::isBenchClerkAssignment($authUser)) {
            $actor = BenchClerkService::assertBenchClerkActor($pdo, $authUser, null, $ip);
            return [
                'mode'       => 'BENCH_' . $actor['role_code'],
                'role_code'  => $actor['role_code'],
                'user_id'    => (int) $actor['user_id'],
                'court_id'   => (int) $actor['court_id'],
                'section_id' => (int) $actor['section_id'],
                'table_id'   => $actor['role_code'] === 'TABLE_STAFF' ? (int) $actor['table_id'] : null,
                'scope_label'=> (string) $actor['scope_label'],
            ];
        }

        AuditService::log(
            $pdo,
            (int) $ctx['user_id'],
            'SPECIAL_WORKFLOWS',
            'UNAUTHORISED_HEARING_ACTION_DENIED',
            'case_hearings',
            'VIEW',
            null,
            ['scope' => $ctx['scope_label'], 'reason' => 'SECTION_NOT_PERMITTED', 'result' => 'DENIED'],
            $ip
        );
        throw new RuntimeException('Access denied: hearing history and schedules are limited to Court Hall, Bench Clerk, Court Admin, or Super Admin.');
    }

    /**
     * Load configured active hearing outcome classifications.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function listHearingOutcomes(PDO $pdo): array
    {
        return $pdo->query(
            'SELECT outcome_code, outcome_name, requires_next_hearing_date, allows_next_hearing_date,
                    is_administrative_only, triggers_disposal_confirmation
             FROM hearing_outcomes
             WHERE is_active = TRUE
             ORDER BY display_order ASC, outcome_code ASC'
        )->fetchAll();
    }

    /**
     * Scoped dashboard metrics for Court Hall Section Staff and Table Staff.
     * Clearly separates today's recorded hearings from scheduled next hearing dates.
     *
     * @param array<string, mixed> $authUser
     * @return array{
     *     custody_count: int,
     *     today_recorded_count: int,
     *     today_scheduled_count: int,
     *     ready_for_return_count: int,
     *     today_ist: string
     * }
     */
    public static function getCourtHallDashboardStats(PDO $pdo, array $authUser): array
    {
        $actor = self::assertCourtHallActor($pdo, $authUser, null);
        $cid = (int) $actor['court_id'];
        $sid = (int) $actor['section_id'];
        $tid = $actor['role_code'] === 'TABLE_STAFF' ? (int) $actor['table_id'] : null;
        $todayIst = CaseRegistrationService::todayKolkata();

        $tblCust = $tid !== null ? ' AND cb.current_table_id = :tid1' : '';
        $tblRec = $tid !== null ? ' AND ch.court_hall_table_id = :tid2' : '';
        $tblReady = $tid !== null ? ' AND cb.current_table_id = :tid3' : '';

        $sql = "SELECT
                    (SELECT COUNT(*)
                     FROM case_bundles cb
                     JOIN cases c ON c.case_id = cb.case_id
                     WHERE cb.responsible_court_id = :cid1
                       AND cb.current_section_id = :sid1
                       $tblCust
                       AND cb.current_movement_status NOT IN ('IN_TRANSIT', 'DISPATCHED_EXTERNAL')
                       AND c.permanent_case_number IS NOT NULL) AS custody_cnt,
                    (SELECT COUNT(*)
                     FROM case_hearings ch
                     WHERE ch.court_id = :cid2
                       AND ch.court_hall_section_id = :sid2
                       $tblRec
                       AND ch.actual_hearing_date = :today_rec) AS today_rec_cnt,
                    (SELECT COUNT(*)
                     FROM cases c
                     WHERE c.current_court_id = :cid3
                       AND c.next_hearing_date = :today_sched
                       AND c.case_status_code = 'ACTIVE_PENDING') AS today_sched_cnt,
                    (SELECT COUNT(*)
                     FROM case_bundles cb
                     JOIN temporary_issues ti ON ti.bundle_id = cb.bundle_id
                     WHERE cb.responsible_court_id = :cid4
                       AND cb.current_section_id = :sid3
                       $tblReady
                       AND cb.current_movement_status NOT IN ('IN_TRANSIT', 'DISPATCHED_EXTERNAL')
                       AND ti.issue_status = 'RECEIVED_AT_DESTINATION') AS ready_ret_cnt";

        $stmt = $pdo->prepare($sql);
        $stmt->bindValue(':cid1', $cid, PDO::PARAM_INT);
        $stmt->bindValue(':sid1', $sid, PDO::PARAM_INT);
        $stmt->bindValue(':cid2', $cid, PDO::PARAM_INT);
        $stmt->bindValue(':sid2', $sid, PDO::PARAM_INT);
        $stmt->bindValue(':today_rec', $todayIst, PDO::PARAM_STR);
        $stmt->bindValue(':cid3', $cid, PDO::PARAM_INT);
        $stmt->bindValue(':today_sched', $todayIst, PDO::PARAM_STR);
        $stmt->bindValue(':cid4', $cid, PDO::PARAM_INT);
        $stmt->bindValue(':sid3', $sid, PDO::PARAM_INT);
        if ($tid !== null) {
            $stmt->bindValue(':tid1', $tid, PDO::PARAM_INT);
            $stmt->bindValue(':tid2', $tid, PDO::PARAM_INT);
            $stmt->bindValue(':tid3', $tid, PDO::PARAM_INT);
        }
        $stmt->execute();
        $row = $stmt->fetch() ?: [];

        return [
            'custody_count'          => (int) ($row['custody_cnt'] ?? 0),
            'today_recorded_count'   => (int) ($row['today_rec_cnt'] ?? 0),
            'today_scheduled_count'  => (int) ($row['today_sched_cnt'] ?? 0),
            'ready_for_return_count' => (int) ($row['ready_ret_cnt'] ?? 0),
            'today_ist'              => $todayIst,
        ];
    }

    /**
     * Scoped paginated list of physical bundles currently in authorised Court Hall custody.
     *
     * @param array<string, mixed> $authUser
     * @return array{rows: array<int, array<string, mixed>>, total: int, page: int, per_page: int, total_pages: int}
     */
    public static function listCasesInCustodyPaginated(
        PDO $pdo,
        array $authUser,
        string $search = '',
        int $page = 1,
        int $perPage = 15
    ): array {
        $actor = self::assertCourtHallActor($pdo, $authUser, null);
        $cid = (int) $actor['court_id'];
        $sid = (int) $actor['section_id'];
        $tid = $actor['role_code'] === 'TABLE_STAFF' ? (int) $actor['table_id'] : null;

        $where = [
            'cb.responsible_court_id = :cid',
            'cb.current_section_id = :sid',
            'c.permanent_case_number IS NOT NULL',
            "cb.scrutiny_status = 'VERIFIED'",
            "cb.current_movement_status NOT IN ('IN_TRANSIT', 'DISPATCHED_EXTERNAL')",
        ];
        $params = [
            ':cid' => $cid,
            ':sid' => $sid,
        ];
        if ($tid !== null) {
            $where[] = 'cb.current_table_id = :tid';
            $params[':tid'] = $tid;
        }

        $cleanSearch = trim($search);
        if ($cleanSearch !== '') {
            $where[] = '(c.permanent_case_number ILIKE :q OR c.temporary_case_number ILIKE :q OR cb.bundle_reference_number ILIKE :q)';
            $params[':q'] = '%' . $cleanSearch . '%';
        }

        $fromSql = "FROM case_bundles cb
                    JOIN cases c ON c.case_id = cb.case_id
                    JOIN case_statuses cs ON cs.status_code = c.case_status_code
                    LEFT JOIN sections bsec ON bsec.section_id = c.responsible_bench_section_id
                    LEFT JOIN courts bcrt ON bcrt.court_id = bsec.court_id
                    LEFT JOIN section_tables btbl ON btbl.table_id = c.responsible_bench_table_id
                    LEFT JOIN temporary_issues ti ON ti.bundle_id = cb.bundle_id AND ti.issue_status = 'RECEIVED_AT_DESTINATION'
                    LEFT JOIN hearing_outcomes ho_cur ON ho_cur.outcome_code = (
                        SELECT ch.outcome_code
                        FROM case_hearings ch
                        WHERE ch.temporary_issue_id = ti.temporary_issue_id
                        ORDER BY ch.hearing_sequence DESC
                        LIMIT 1
                    )
                    LEFT JOIN hearing_outcomes ho_lat ON ho_lat.outcome_code = c.latest_hearing_outcome_code
                    WHERE " . implode(' AND ', $where);

        $cntStmt = $pdo->prepare('SELECT COUNT(*) ' . $fromSql);
        $cntStmt->execute($params);
        $total = (int) $cntStmt->fetchColumn();

        $perPage = max(5, min(100, $perPage));
        $totalPages = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($totalPages, $page));
        $offset = ($page - 1) * $perPage;

        $dataSql = "SELECT cb.bundle_id, cb.case_id, cb.bundle_reference_number, cb.current_movement_status, cb.last_verified_at,
                           c.permanent_case_number, c.temporary_case_number, c.case_type, c.case_status_code,
                           cs.status_name AS case_status_name, c.next_hearing_date, c.next_hearing_date_pending,
                           bcrt.court_name AS bench_court_name, bsec.section_name AS bench_section_name, btbl.table_name AS bench_table_name,
                           ti.temporary_issue_id, ti.destination_received_at,
                           ho_cur.outcome_code AS visit_outcome_code, ho_cur.outcome_name AS visit_outcome_name,
                           ho_lat.outcome_name AS latest_outcome_name
                    $fromSql
                    ORDER BY COALESCE(ti.destination_received_at, cb.last_verified_at) DESC, cb.bundle_id DESC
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
            $r['case_type_label'] = CaseRegistrationService::SUPPORTED_CASE_TYPES[$r['case_type']] ?? (string) $r['case_type'];
            $r['bench_label'] = !empty($r['bench_section_name'])
                ? CustodyService::buildLocationLabel($r['bench_court_name'] ?? null, (string) $r['bench_section_name'], $r['bench_table_name'] ?? null)
                : 'Unassigned';
            $r['can_record_hearing'] = !empty($r['temporary_issue_id']);
            $r['hearing_or_return_label'] = !empty($r['visit_outcome_name'])
                ? ('Recorded: ' . $r['visit_outcome_name'] . ' — Ready for Return')
                : (!empty($r['temporary_issue_id']) ? 'Awaiting Proceeding / Ready for Return' : 'Received in Custody');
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
     * Load strictly verified read-only bundle & proceeding context for Record Hearing Outcome page.
     *
     * @param array<string, mixed> $authUser
     * @return array<string, mixed>
     */
    public static function getHearingFormContext(PDO $pdo, array $authUser, int $bundleId): array
    {
        $actor = self::assertCourtHallActor($pdo, $authUser, 'HEARING_RECORD');

        $stmt = $pdo->prepare(
            "SELECT cb.*, c.case_id, c.temporary_case_number, c.permanent_case_number, c.case_type,
                    c.filing_date, c.case_status_code, cs.status_name AS case_status_name,
                    c.original_court_id, c.current_court_id,
                    c.responsible_bench_section_id, c.responsible_bench_table_id,
                    c.latest_hearing_date, c.next_hearing_date, c.next_hearing_date_pending,
                    c.disposal_date, c.is_pending_storage,
                    rc.court_name AS responsible_court_name,
                    bsec.section_name AS bench_section_name, btbl.table_name AS bench_table_name,
                    csec.court_id AS custody_court_id, ccrt.court_name AS custody_court_name,
                    csec.section_name AS custody_section_name, ctbl.table_name AS custody_table_name,
                    ho_lat.outcome_name AS latest_hearing_outcome_name
             FROM case_bundles cb
             JOIN cases c ON c.case_id = cb.case_id
             JOIN case_statuses cs ON cs.status_code = c.case_status_code
             JOIN courts rc ON rc.court_id = cb.responsible_court_id
             LEFT JOIN sections bsec ON bsec.section_id = c.responsible_bench_section_id
             LEFT JOIN section_tables btbl ON btbl.table_id = c.responsible_bench_table_id
             LEFT JOIN sections csec ON csec.section_id = cb.current_section_id
             LEFT JOIN courts ccrt ON ccrt.court_id = csec.court_id
             LEFT JOIN section_tables ctbl ON ctbl.table_id = cb.current_table_id
             LEFT JOIN hearing_outcomes ho_lat ON ho_lat.outcome_code = c.latest_hearing_outcome_code
             WHERE cb.bundle_id = :bid
             LIMIT 1"
        );
        $stmt->execute([':bid' => $bundleId]);
        $bundle = $stmt->fetch();

        if ($bundle === false) {
            throw new RuntimeException('Case bundle not found.');
        }

        if (
            (int) $bundle['responsible_court_id'] !== (int) $actor['court_id']
            || !CustodyService::isEntityWithinActorCustody(
                $actor,
                $bundle['current_section_id'] !== null ? (int) $bundle['current_section_id'] : null,
                $bundle['current_table_id'] !== null ? (int) $bundle['current_table_id'] : null
            )
        ) {
            throw new RuntimeException('Access denied: this bundle is outside your verified Court Hall physical custody.');
        }

        if (in_array((string) $bundle['current_movement_status'], ['IN_TRANSIT', 'DISPATCHED_EXTERNAL'], true)) {
            throw new RuntimeException('Cannot record a hearing outcome while the bundle is in transit.');
        }

        if ((string) $bundle['scrutiny_status'] !== 'VERIFIED' || empty($bundle['permanent_case_number'])) {
            throw new RuntimeException('Hearing outcome recording requires a permanently numbered bundle verified by Scrutiny.');
        }

        if (empty($bundle['responsible_bench_section_id'])) {
            throw new RuntimeException('No responsible Bench Clerk is assigned to this case.');
        }

        $tiStmt = $pdo->prepare(
            "SELECT ti.*, mp.purpose_name
             FROM temporary_issues ti
             JOIN movement_purposes mp ON mp.purpose_id = ti.purpose_id
             WHERE ti.bundle_id = :bid AND ti.issue_status = 'RECEIVED_AT_DESTINATION'
             LIMIT 1"
        );
        $tiStmt->execute([':bid' => $bundleId]);
        $ti = $tiStmt->fetch();
        if ($ti === false || (int) ($ti['destination_section_id'] ?? 0) !== (int) $actor['section_id']) {
            throw new RuntimeException('No acknowledged Court Hall temporary custody receipt exists for this bundle.');
        }
        if ($actor['role_code'] === 'TABLE_STAFF' && (int) ($ti['destination_table_id'] ?? 0) !== (int) $actor['table_id']) {
            throw new RuntimeException('This temporary issue is assigned to a different Court Hall physical work table.');
        }

        $histStmt = $pdo->prepare(
            "SELECT ch.*, ho.outcome_name, ho.is_administrative_only,
                    s.section_name AS court_hall_name, t.table_name AS court_hall_table_name,
                    st.full_name AS recorded_by_name, u.username AS recorded_by_username
             FROM case_hearings ch
             JOIN hearing_outcomes ho ON ho.outcome_code = ch.outcome_code
             JOIN sections s ON s.section_id = ch.court_hall_section_id
             LEFT JOIN section_tables t ON t.table_id = ch.court_hall_table_id
             JOIN staff st ON st.staff_id = ch.recorded_by_staff_id
             JOIN users u ON u.user_id = ch.recorded_by_user_id
             WHERE ch.case_id = :cid
             ORDER BY ch.hearing_sequence DESC"
        );
        $histStmt->execute([':cid' => (int) $bundle['case_id']]);
        $hearings = $histStmt->fetchAll();

        $bundle['case_type_label'] = CaseRegistrationService::SUPPORTED_CASE_TYPES[$bundle['case_type']] ?? (string) $bundle['case_type'];
        $bundle['bench_label'] = CustodyService::buildLocationLabel(
            $bundle['responsible_court_name'],
            (string) $bundle['bench_section_name'],
            $bundle['bench_table_name'] ?? null
        );
        $bundle['custody_label'] = CustodyService::buildLocationLabel(
            $bundle['custody_court_name'] ?? null,
            (string) ($bundle['custody_section_name'] ?? 'Unassigned'),
            $bundle['custody_table_name'] ?? null
        );
        $bundle['temporary_issue'] = $ti;
        $bundle['hearings'] = $hearings;
        $bundle['outcomes'] = self::listHearingOutcomes($pdo);
        $bundle['can_confirm_disposal'] = in_array('CASE_FINAL_DISPOSAL_CONFIRM', $authUser['permissions'] ?? [], true);

        return $bundle;
    }

    /**
     * Atomically record a Court Hall hearing outcome, adjournment, administrative return marker,
     * or authorised Final Disposal confirmation.
     *
     * @param array<string, mixed> $authUser
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function recordHearingOutcome(
        PDO $pdo,
        array $authUser,
        int $bundleId,
        array $input,
        ?string $ip = null
    ): array {
        $actor = self::assertCourtHallActor($pdo, $authUser, 'HEARING_RECORD', $ip);

        $subToken = Validator::cleanString((string) ($input['submission_token'] ?? ''), 64);
        if ($subToken === '') {
            $subToken = bin2hex(random_bytes(16));
        }
        $actualDate = self::validateIsoDate((string) ($input['actual_hearing_date'] ?? ''), 'Actual Hearing Date');
        $todayIst = CaseRegistrationService::todayKolkata();
        if ($actualDate > $todayIst) {
            throw new InvalidArgumentException('Actual Hearing Date cannot be in the future (' . $todayIst . ').');
        }

        $outcomeCode = strtoupper(Validator::cleanString((string) ($input['outcome_code'] ?? ''), 40));
        $nextDateRaw = trim((string) ($input['next_hearing_date'] ?? ''));
        $nextDatePending = !empty($input['next_date_pending']) && $input['next_date_pending'] !== '0';
        $orderRef = Validator::cleanString((string) ($input['order_reference'] ?? ''), 150);
        $remarks = Validator::cleanString((string) ($input['remarks'] ?? ''), 2000);
        $confirmDisposalFlag = !empty($input['confirm_final_disposal']) && $input['confirm_final_disposal'] !== '0';
        $disposalDateRaw = trim((string) ($input['confirmed_disposal_date'] ?? ''));
        $supersedesRaw = $input['supersedes_hearing_id'] ?? null;
        $supersedesId = ($supersedesRaw !== null && trim((string) $supersedesRaw) !== '')
            ? Validator::validatePositiveInt($supersedesRaw, 'Superseded Hearing ID')
            : null;

        $denyAudit = null;
        $pdo->beginTransaction();
        try {
            $dupStmt = $pdo->prepare(
                "SELECT ch.*, ho.outcome_name, c.permanent_case_number,
                        st.full_name AS recorded_by_name, u.username AS recorded_by_username
                 FROM case_hearings ch
                 JOIN hearing_outcomes ho ON ho.outcome_code = ch.outcome_code
                 JOIN cases c ON c.case_id = ch.case_id
                 JOIN staff st ON st.staff_id = ch.recorded_by_staff_id
                 JOIN users u ON u.user_id = ch.recorded_by_user_id
                 WHERE ch.submission_token = :stok AND ch.bundle_id = :bid
                 LIMIT 1"
            );
            $dupStmt->execute([':stok' => $subToken, ':bid' => $bundleId]);
            $dupRow = $dupStmt->fetch();
            if ($dupRow !== false) {
                $pdo->commit();
                return [
                    'idempotent_replay'     => true,
                    'hearing_id'            => (int) $dupRow['hearing_id'],
                    'case_id'               => (int) $dupRow['case_id'],
                    'bundle_id'             => (int) $dupRow['bundle_id'],
                    'hearing_sequence'      => (int) $dupRow['hearing_sequence'],
                    'permanent_case_number' => (string) $dupRow['permanent_case_number'],
                    'outcome_code'          => (string) $dupRow['outcome_code'],
                    'outcome_name'          => (string) $dupRow['outcome_name'],
                    'actual_hearing_date'   => (string) $dupRow['actual_hearing_date'],
                    'next_hearing_date'     => $dupRow['next_hearing_date'],
                    'next_date_pending'     => !empty($dupRow['next_date_pending']) && $dupRow['next_date_pending'] !== 'f',
                    'is_disposal_confirmed' => !empty($dupRow['is_disposal_confirmed']) && $dupRow['is_disposal_confirmed'] !== 'f',
                    'recorded_by'           => $dupRow['recorded_by_name'] . ' (' . $dupRow['recorded_by_username'] . ')',
                    'recorded_at_ist'       => CustodyService::formatKolkata((string) $dupRow['recorded_at']),
                ];
            }

            $outStmt = $pdo->prepare('SELECT * FROM hearing_outcomes WHERE outcome_code = :oc AND is_active = TRUE LIMIT 1');
            $outStmt->execute([':oc' => $outcomeCode]);
            $outcomeRow = $outStmt->fetch();
            if ($outcomeRow === false) {
                throw new InvalidArgumentException('Select a valid configured hearing outcome.');
            }

            $bStmt = $pdo->prepare(
                'SELECT cb.*, c.temporary_case_number, c.permanent_case_number, c.filing_date,
                        c.case_status_code, c.responsible_bench_section_id, c.responsible_bench_table_id
                 FROM case_bundles cb
                 JOIN cases c ON c.case_id = cb.case_id
                 WHERE cb.bundle_id = :bid
                 FOR UPDATE OF cb, c'
            );
            $bStmt->execute([':bid' => $bundleId]);
            $bundle = $bStmt->fetch();
            if ($bundle === false) {
                throw new RuntimeException('Case bundle record not found.');
            }

            $caseId = (int) $bundle['case_id'];

            if (
                (int) $bundle['responsible_court_id'] !== (int) $actor['court_id']
                || !CustodyService::isEntityWithinActorCustody(
                    $actor,
                    $bundle['current_section_id'] !== null ? (int) $bundle['current_section_id'] : null,
                    $bundle['current_table_id'] !== null ? (int) $bundle['current_table_id'] : null
                )
            ) {
                $denyAudit = [
                    'action' => 'UNAUTHORISED_HEARING_ACTION_DENIED',
                    'target' => 'case_bundles',
                    'id'     => (string) $bundleId,
                    'after'  => ['scope' => $actor['scope_label'], 'case_id' => $caseId, 'reason' => 'NOT_IN_COURT_HALL_CUSTODY', 'result' => 'DENIED'],
                ];
                throw new RuntimeException('Hearing rejected: physical bundle is outside your verified Court Hall custody.');
            }

            if (in_array((string) $bundle['current_movement_status'], ['IN_TRANSIT', 'DISPATCHED_EXTERNAL'], true)) {
                throw new RuntimeException('Cannot record a hearing outcome while the bundle is in transit.');
            }

            if ((string) $bundle['scrutiny_status'] !== 'VERIFIED' || empty($bundle['permanent_case_number'])) {
                throw new RuntimeException('Hearing recording requires a verified permanently numbered case.');
            }

            if (empty($bundle['responsible_bench_section_id'])) {
                throw new RuntimeException('No active responsible Bench Clerk assignment exists for this case.');
            }

            $tiStmt = $pdo->prepare(
                "SELECT * FROM temporary_issues
                 WHERE bundle_id = :bid AND issue_status = 'RECEIVED_AT_DESTINATION'
                 FOR UPDATE"
            );
            $tiStmt->execute([':bid' => $bundleId]);
            $ti = $tiStmt->fetch();
            if (
                $ti === false
                || (int) ($ti['destination_section_id'] ?? 0) !== (int) $actor['section_id']
                || ($actor['role_code'] === 'TABLE_STAFF' && (int) ($ti['destination_table_id'] ?? 0) !== (int) $actor['table_id'])
            ) {
                $denyAudit = [
                    'action' => 'UNAUTHORISED_HEARING_ACTION_DENIED',
                    'target' => 'case_bundles',
                    'id'     => (string) $bundleId,
                    'after'  => ['scope' => $actor['scope_label'], 'case_id' => $caseId, 'reason' => 'NO_COURT_HALL_RECEIPT', 'result' => 'DENIED'],
                ];
                throw new RuntimeException('Hearing rejected: no valid Court Hall temporary receipt context exists for your workspace.');
            }

            if ($actualDate < (string) $bundle['filing_date']) {
                throw new InvalidArgumentException('Actual Hearing Date cannot precede the case filing date (' . $bundle['filing_date'] . ').');
            }

            if ($supersedesId !== null) {
                $supStmt = $pdo->prepare('SELECT 1 FROM case_hearings WHERE hearing_id = :hid AND case_id = :cid LIMIT 1');
                $supStmt->execute([':hid' => $supersedesId, ':cid' => $caseId]);
                if ($supStmt->fetchColumn() === false) {
                    throw new InvalidArgumentException('Referenced superseded hearing record does not belong to this case.');
                }
            }

            // Outcome-specific date & disposal rules
            $nextHearingDate = null;
            if ($nextDateRaw !== '') {
                if (empty($outcomeRow['allows_next_hearing_date'])) {
                    throw new InvalidArgumentException('Next Hearing Date cannot be entered for Final Disposal.');
                }
                $nextHearingDate = self::validateIsoDate($nextDateRaw, 'Next Hearing Date');
                if ($nextHearingDate < $actualDate) {
                    throw new InvalidArgumentException('Next Hearing Date cannot be earlier than Actual Hearing Date.');
                }
            }

            if ($outcomeCode === 'ADJOURNED') {
                if ($nextHearingDate === null && !$nextDatePending) {
                    throw new InvalidArgumentException('Adjournment requires either a Next Hearing Date or selecting "Date Pending / To Be Fixed".');
                }
                if ($nextHearingDate !== null) {
                    $nextDatePending = false;
                }
            }

            $isDisposalConfirmed = false;
            $confirmedDisposalDate = null;
            $disposalByStaffId = null;
            $disposalByUserId = null;

            if ($outcomeCode === 'FINAL_DISPOSAL') {
                $hasDisposalPerm = in_array('CASE_FINAL_DISPOSAL_CONFIRM', $authUser['permissions'] ?? [], true);
                if (!$hasDisposalPerm || !$confirmDisposalFlag) {
                    $denyAudit = [
                        'action' => 'UNAUTHORISED_HEARING_ACTION_DENIED',
                        'target' => 'cases',
                        'id'     => (string) $caseId,
                        'after'  => [
                            'scope'  => $actor['scope_label'],
                            'reason' => !$hasDisposalPerm ? 'MISSING_DISPOSAL_PERMISSION' : 'DISPOSAL_CONFIRMATION_UNCHECKED',
                            'result' => 'DENIED',
                        ],
                    ];
                    throw new RuntimeException('Final Disposal rejected: explicit authorised disposal confirmation privilege and confirmation check are mandatory.');
                }
                if ($orderRef === '') {
                    throw new InvalidArgumentException('Official Order / Judgment Reference is required to confirm Final Disposal.');
                }
                $confirmedDisposalDate = $disposalDateRaw !== ''
                    ? self::validateIsoDate($disposalDateRaw, 'Confirmed Disposal Date')
                    : $actualDate;
                if ($confirmedDisposalDate < (string) $bundle['filing_date'] || $confirmedDisposalDate > $todayIst) {
                    throw new InvalidArgumentException('Confirmed Disposal Date must be between filing date and today.');
                }
                $existingDispStmt = $pdo->prepare('SELECT 1 FROM case_hearings WHERE case_id = :cid AND is_disposal_confirmed = TRUE LIMIT 1');
                $existingDispStmt->execute([':cid' => $caseId]);
                if ($existingDispStmt->fetchColumn() !== false || (string) $bundle['case_status_code'] === 'DISPOSED') {
                    throw new RuntimeException('Final Disposal has already been confirmed for this case.');
                }

                $isDisposalConfirmed = true;
                $disposalByStaffId = (int) $actor['staff_id'];
                $disposalByUserId = (int) $actor['user_id'];
            } else {
                // Only reject new hearings on already DISPOSED cases unless explicitly correcting a record via amendment
                if ((string) $bundle['case_status_code'] === 'DISPOSED' && $supersedesId === null) {
                    throw new RuntimeException('Case is already marked DISPOSED. New hearings are blocked.');
                }
            }

            $seqStmt = $pdo->prepare('SELECT COALESCE(MAX(hearing_sequence), 0) + 1 FROM case_hearings WHERE case_id = :cid');
            $seqStmt->execute([':cid' => $caseId]);
            $nextSeq = (int) $seqStmt->fetchColumn();

            $insH = $pdo->prepare(
                "INSERT INTO case_hearings (
                    case_id, bundle_id, temporary_issue_id, movement_receipt_id, hearing_sequence,
                    court_id, court_hall_section_id, court_hall_table_id,
                    responsible_bench_section_id, responsible_bench_table_id,
                    actual_hearing_date, outcome_code, next_hearing_date, next_date_pending,
                    order_reference, is_disposal_confirmed, confirmed_disposal_date,
                    disposal_confirmed_by_staff_id, disposal_confirmed_by_user_id, disposal_confirmed_at,
                    remarks, submission_token, supersedes_hearing_id, recorded_by_staff_id, recorded_by_user_id, recorded_at
                 ) VALUES (
                    :cid, :bid, :tiid, :rid, :seq,
                    :courtid, :hsec, :htbl,
                    :bsec, :btbl,
                    :hdate, :ocode, :ndate, :npend,
                    :oref, :isdisp, :ddate,
                    :dstaff, :duser, " . ($isDisposalConfirmed ? 'NOW()' : 'NULL') . ",
                    :rem, :stok, :supid, :rstaff, :ruser, NOW()
                 )
                 RETURNING hearing_id, recorded_at"
            );
            $insH->bindValue(':cid', $caseId, PDO::PARAM_INT);
            $insH->bindValue(':bid', $bundleId, PDO::PARAM_INT);
            $insH->bindValue(':tiid', (int) $ti['temporary_issue_id'], PDO::PARAM_INT);
            $insH->bindValue(':rid', !empty($ti['outbound_receipt_id']) ? (int) $ti['outbound_receipt_id'] : null, !empty($ti['outbound_receipt_id']) ? PDO::PARAM_INT : PDO::PARAM_NULL);
            $insH->bindValue(':seq', $nextSeq, PDO::PARAM_INT);
            $insH->bindValue(':courtid', (int) $actor['court_id'], PDO::PARAM_INT);
            $insH->bindValue(':hsec', (int) $actor['section_id'], PDO::PARAM_INT);
            $insH->bindValue(':htbl', $actor['table_id'], $actor['table_id'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $insH->bindValue(':bsec', (int) $bundle['responsible_bench_section_id'], PDO::PARAM_INT);
            $insH->bindValue(':btbl', $bundle['responsible_bench_table_id'] !== null ? (int) $bundle['responsible_bench_table_id'] : null, $bundle['responsible_bench_table_id'] !== null ? PDO::PARAM_INT : PDO::PARAM_NULL);
            $insH->bindValue(':hdate', $actualDate, PDO::PARAM_STR);
            $insH->bindValue(':ocode', $outcomeCode, PDO::PARAM_STR);
            $insH->bindValue(':ndate', $nextHearingDate, $nextHearingDate === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $insH->bindValue(':npend', $nextDatePending, PDO::PARAM_BOOL);
            $insH->bindValue(':oref', $orderRef === '' ? null : $orderRef, $orderRef === '' ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $insH->bindValue(':isdisp', $isDisposalConfirmed, PDO::PARAM_BOOL);
            $insH->bindValue(':ddate', $confirmedDisposalDate, $confirmedDisposalDate === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $insH->bindValue(':dstaff', $disposalByStaffId, $disposalByStaffId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $insH->bindValue(':duser', $disposalByUserId, $disposalByUserId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $insH->bindValue(':rem', $remarks === '' ? null : $remarks, $remarks === '' ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $insH->bindValue(':stok', $subToken, PDO::PARAM_STR);
            $insH->bindValue(':supid', $supersedesId, $supersedesId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $insH->bindValue(':rstaff', (int) $actor['staff_id'], PDO::PARAM_INT);
            $insH->bindValue(':ruser', (int) $actor['user_id'], PDO::PARAM_INT);
            $insH->execute();
            $hRow = $insH->fetch();
            $hearingId = (int) $hRow['hearing_id'];

            // Update cases hearing summary (never auto-disposes on JUDGMENT_RESERVED or RETURNED_WITHOUT_HEARING!)
            if ($isDisposalConfirmed) {
                $updC = $pdo->prepare(
                    "UPDATE cases
                     SET latest_hearing_id = :hid,
                         latest_hearing_date = :hdate,
                         latest_hearing_outcome_code = :ocode,
                         next_hearing_date = NULL,
                         next_hearing_date_pending = FALSE,
                         case_status_code = 'DISPOSED',
                         disposal_date = :ddate,
                         disposal_summary = :dsum,
                         is_pending_storage = TRUE,
                         updated_by = :uby
                     WHERE case_id = :cid"
                );
                $updC->execute([
                    ':hid'   => $hearingId,
                    ':hdate' => $actualDate,
                    ':ocode' => $outcomeCode,
                    ':ddate' => $confirmedDisposalDate,
                    ':dsum'  => 'Order Ref: ' . $orderRef . ($remarks !== '' ? ' | ' . $remarks : ''),
                    ':uby'   => (int) $actor['user_id'],
                    ':cid'   => $caseId,
                ]);
            } else {
                $updC = $pdo->prepare(
                    "UPDATE cases
                     SET latest_hearing_id = :hid,
                         latest_hearing_date = :hdate,
                         latest_hearing_outcome_code = :ocode,
                         next_hearing_date = :ndate,
                         next_hearing_date_pending = :npend,
                         updated_by = :uby
                     WHERE case_id = :cid"
                );
                $updC->bindValue(':hid', $hearingId, PDO::PARAM_INT);
                $updC->bindValue(':hdate', $actualDate, PDO::PARAM_STR);
                $updC->bindValue(':ocode', $outcomeCode, PDO::PARAM_STR);
                $updC->bindValue(':ndate', $nextHearingDate, $nextHearingDate === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
                $updC->bindValue(':npend', $nextDatePending, PDO::PARAM_BOOL);
                $updC->bindValue(':uby', (int) $actor['user_id'], PDO::PARAM_INT);
                $updC->bindValue(':cid', $caseId, PDO::PARAM_INT);
                $updC->execute();
            }

            AuditService::log(
                $pdo,
                (int) $actor['user_id'],
                'SPECIAL_WORKFLOWS',
                $supersedesId !== null ? 'HEARING_OUTCOME_CORRECTED' : 'HEARING_RECORDED',
                'case_hearings',
                (string) $hearingId,
                null,
                [
                    'scope'                 => $actor['scope_label'],
                    'case_id'               => $caseId,
                    'permanent_case_number' => (string) $bundle['permanent_case_number'],
                    'hearing_sequence'      => $nextSeq,
                    'actual_hearing_date'   => $actualDate,
                    'outcome_code'          => $outcomeCode,
                    'next_hearing_date'     => $nextHearingDate,
                    'next_date_pending'     => $nextDatePending,
                    'temporary_issue_id'    => (int) $ti['temporary_issue_id'],
                    'result'                => 'SUCCESS',
                ],
                $ip
            );

            if ($outcomeCode === 'ADJOURNED') {
                AuditService::log(
                    $pdo,
                    (int) $actor['user_id'],
                    'SPECIAL_WORKFLOWS',
                    'HEARING_ADJOURNED',
                    'case_hearings',
                    (string) $hearingId,
                    null,
                    ['scope' => $actor['scope_label'], 'case_id' => $caseId, 'next_hearing_date' => $nextHearingDate, 'pending' => $nextDatePending, 'result' => 'SUCCESS'],
                    $ip
                );
            }
            if ($nextHearingDate !== null) {
                AuditService::log(
                    $pdo,
                    (int) $actor['user_id'],
                    'SPECIAL_WORKFLOWS',
                    'NEXT_HEARING_DATE_RECORDED',
                    'cases',
                    (string) $caseId,
                    null,
                    ['scope' => $actor['scope_label'], 'next_hearing_date' => $nextHearingDate, 'hearing_id' => $hearingId, 'result' => 'SUCCESS'],
                    $ip
                );
            }
            if ($isDisposalConfirmed) {
                AuditService::log(
                    $pdo,
                    (int) $actor['user_id'],
                    'SPECIAL_WORKFLOWS',
                    'FINAL_DISPOSAL_CONFIRMED',
                    'cases',
                    (string) $caseId,
                    ['case_status_code' => (string) $bundle['case_status_code']],
                    [
                        'scope'                 => $actor['scope_label'],
                        'case_status_code'      => 'DISPOSED',
                        'confirmed_disposal_date' => $confirmedDisposalDate,
                        'order_reference'       => $orderRef,
                        'hearing_id'            => $hearingId,
                        'result'                => 'SUCCESS',
                    ],
                    $ip
                );
            }

            $pdo->commit();

            return [
                'hearing_id'            => $hearingId,
                'case_id'               => $caseId,
                'bundle_id'             => $bundleId,
                'hearing_sequence'      => $nextSeq,
                'permanent_case_number' => (string) $bundle['permanent_case_number'],
                'outcome_code'          => $outcomeCode,
                'outcome_name'          => (string) $outcomeRow['outcome_name'],
                'actual_hearing_date'   => $actualDate,
                'next_hearing_date'     => $nextHearingDate,
                'next_date_pending'     => $nextDatePending,
                'is_disposal_confirmed' => $isDisposalConfirmed,
                'recorded_by'           => $actor['full_name'] . ' (' . $actor['username'] . ')',
                'recorded_at_ist'       => CustodyService::formatKolkata((string) $hRow['recorded_at']),
            ];
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ((string) $e->getCode() === '23505') {
                throw new RuntimeException('Duplicate hearing submission detected or final disposal already confirmed.');
            }
            throw $e;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($denyAudit !== null) {
                AuditService::log(
                    $pdo,
                    (int) $actor['user_id'],
                    'SPECIAL_WORKFLOWS',
                    $denyAudit['action'],
                    $denyAudit['target'],
                    $denyAudit['id'],
                    null,
                    $denyAudit['after'],
                    $ip
                );
            }
            throw $e;
        }
    }

    /**
     * Scoped Today's & Upcoming Hearings query for Court Hall and Bench Clerk.
     * Clearly distinguishes scheduled Next Hearing Dates from recorded proceedings.
     *
     * @param array<string, mixed> $authUser
     * @param array<string, mixed> $filters
     * @return array{rows: array<int, array<string, mixed>>, total: int, page: int, per_page: int, total_pages: int, target_date: string}
     */
    public static function listScheduledAndTodayHearingsPaginated(
        PDO $pdo,
        array $authUser,
        array $filters = [],
        int $page = 1,
        int $perPage = 15
    ): array {
        $viewer = self::assertHearingViewer($pdo, $authUser);
        $todayIst = CaseRegistrationService::todayKolkata();
        $targetDateRaw = trim((string) ($filters['target_date'] ?? ''));
        $targetDate = $targetDateRaw !== '' ? self::validateIsoDate($targetDateRaw, 'Hearing Date') : $todayIst;
        $dateMode = strtoupper(Validator::cleanString((string) ($filters['date_mode'] ?? 'SELECTED_DATE'), 30));
        $custodyFilter = strtoupper(Validator::cleanString((string) ($filters['custody_filter'] ?? ''), 30));
        $search = Validator::cleanString((string) ($filters['search'] ?? ''), 100);

        $where = ['c.permanent_case_number IS NOT NULL'];
        $params = [':tdate_sched' => $targetDate, ':tdate_rec' => $targetDate];

        if ($viewer['mode'] === 'COURT_ADMIN') {
            $where[] = 'c.current_court_id = :vcid';
            $params[':vcid'] = (int) $viewer['court_id'];
        } elseif (str_starts_with($viewer['mode'], 'COURT_HALL_')) {
            $where[] = 'c.current_court_id = :vcid';
            $params[':vcid'] = (int) $viewer['court_id'];
            if ($viewer['table_id'] !== null) {
                $where[] = "(
                    cb.current_table_id = :vtid_cb
                    OR EXISTS (SELECT 1 FROM case_hearings chx WHERE chx.case_id = c.case_id AND chx.court_hall_table_id = :vtid_ch)
                    OR (c.next_hearing_date IS NOT NULL AND cb.current_section_id = :vsid_any)
                )";
                $params[':vtid_cb'] = (int) $viewer['table_id'];
                $params[':vtid_ch'] = (int) $viewer['table_id'];
                $params[':vsid_any'] = (int) $viewer['section_id'];
            } else {
                $where[] = "(
                    cb.current_section_id = :vsid_cb
                    OR EXISTS (SELECT 1 FROM case_hearings chx WHERE chx.case_id = c.case_id AND chx.court_hall_section_id = :vsid_ch)
                    OR c.next_hearing_date IS NOT NULL
                )";
                $params[':vsid_cb'] = (int) $viewer['section_id'];
                $params[':vsid_ch'] = (int) $viewer['section_id'];
            }
        } elseif (str_starts_with($viewer['mode'], 'BENCH_')) {
            $where[] = 'c.responsible_bench_section_id = :vbsid';
            $params[':vbsid'] = (int) $viewer['section_id'];
            if ($viewer['table_id'] !== null) {
                $where[] = 'c.responsible_bench_table_id = :vbtid';
                $params[':vbtid'] = (int) $viewer['table_id'];
            }
        }

        if ($dateMode === 'UPCOMING') {
            $where[] = '(c.next_hearing_date >= :tdate_sched OR c.next_hearing_date_pending = TRUE)';
        } else {
            // Selected date: either scheduled for that date OR actually recorded on that date
            $where[] = '(c.next_hearing_date = :tdate_sched OR EXISTS (SELECT 1 FROM case_hearings chd WHERE chd.case_id = c.case_id AND chd.actual_hearing_date = :tdate_rec))';
        }

        if ($custodyFilter === 'IN_BENCH') {
            $where[] = "cb.current_section_id = c.responsible_bench_section_id AND cb.current_movement_status NOT IN ('IN_TRANSIT', 'DISPATCHED_EXTERNAL')";
        } elseif ($custodyFilter === 'IN_HALL') {
            $where[] = "csec_type.type_code = 'COURT_HALL' AND cb.current_movement_status NOT IN ('IN_TRANSIT', 'DISPATCHED_EXTERNAL')";
        } elseif ($custodyFilter === 'RETURNED') {
            $where[] = "EXISTS (SELECT 1 FROM temporary_issues tir WHERE tir.case_id = c.case_id AND tir.issue_status = 'RETURNED_TO_BENCH_CLERK')";
        }

        if ($search !== '') {
            $where[] = '(c.permanent_case_number ILIKE :q OR c.temporary_case_number ILIKE :q OR cb.bundle_reference_number ILIKE :q)';
            $params[':q'] = '%' . $search . '%';
        }

        $fromSql = "FROM cases c
                    JOIN case_statuses cs ON cs.status_code = c.case_status_code
                    JOIN case_bundles cb ON cb.case_id = c.case_id
                    LEFT JOIN sections csec ON csec.section_id = cb.current_section_id
                    LEFT JOIN courts ccrt ON ccrt.court_id = csec.court_id
                    LEFT JOIN section_types csec_type ON csec_type.section_type_id = csec.section_type_id
                    LEFT JOIN section_tables ctbl ON ctbl.table_id = cb.current_table_id
                    LEFT JOIN sections bsec ON bsec.section_id = c.responsible_bench_section_id
                    LEFT JOIN section_tables btbl ON btbl.table_id = c.responsible_bench_table_id
                    LEFT JOIN hearing_outcomes ho_lat ON ho_lat.outcome_code = c.latest_hearing_outcome_code
                    LEFT JOIN temporary_issues ti_open ON ti_open.bundle_id = cb.bundle_id AND ti_open.issue_status <> 'RETURNED_TO_BENCH_CLERK'
                    WHERE " . implode(' AND ', $where);

        $cntStmt = $pdo->prepare('SELECT COUNT(*) ' . $fromSql);
        $cntStmt->execute($params);
        $total = (int) $cntStmt->fetchColumn();

        $perPage = max(5, min(100, $perPage));
        $totalPages = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($totalPages, $page));
        $offset = ($page - 1) * $perPage;

        $dataSql = "SELECT c.case_id, c.permanent_case_number, c.temporary_case_number, c.case_type,
                           c.case_status_code, cs.status_name AS case_status_name,
                           c.latest_hearing_date, c.next_hearing_date, c.next_hearing_date_pending,
                           ho_lat.outcome_name AS latest_outcome_name,
                           cb.bundle_id, cb.bundle_reference_number, cb.current_movement_status,
                           ccrt.court_name AS cust_court_name, csec.section_name AS cust_section_name, ctbl.table_name AS cust_table_name,
                           csec_type.type_code AS cust_section_type_code,
                           bsec.section_name AS bench_section_name, btbl.table_name AS bench_table_name,
                           ti_open.issue_status AS open_temp_status,
                           (SELECT COUNT(*) FROM case_hearings chs WHERE chs.case_id = c.case_id AND chs.actual_hearing_date = :tdate_rec) AS recorded_on_date_cnt
                    $fromSql
                    ORDER BY COALESCE(c.next_hearing_date, c.latest_hearing_date) ASC NULLS LAST, c.case_id DESC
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
            $r['current_location_label'] = CustodyService::buildLocationLabel($r['cust_court_name'] ?? null, (string) ($r['cust_section_name'] ?? 'Unassigned'), $r['cust_table_name'] ?? null);
            $r['bench_label'] = !empty($r['bench_section_name'])
                ? CustodyService::buildLocationLabel(null, (string) $r['bench_section_name'], $r['bench_table_name'] ?? null)
                : 'Unassigned';
        }
        unset($r);

        return [
            'rows'        => $rows,
            'total'       => $total,
            'page'        => $page,
            'per_page'    => $perPage,
            'total_pages' => $totalPages,
            'target_date' => $targetDate,
        ];
    }

    /**
     * Scoped paginated historical Case Hearing ledger with search & filters.
     *
     * @param array<string, mixed> $authUser
     * @param array<string, mixed> $filters
     * @return array{rows: array<int, array<string, mixed>>, total: int, page: int, per_page: int, total_pages: int}
     */
    public static function listHearingHistoryPaginated(
        PDO $pdo,
        array $authUser,
        array $filters = [],
        int $page = 1,
        int $perPage = 15
    ): array {
        $viewer = self::assertHearingViewer($pdo, $authUser);

        $where = [];
        $params = [];

        if ($viewer['mode'] === 'COURT_ADMIN') {
            $where[] = 'ch.court_id = :vcid';
            $params[':vcid'] = (int) $viewer['court_id'];
        } elseif (str_starts_with($viewer['mode'], 'COURT_HALL_')) {
            $where[] = 'ch.court_hall_section_id = :vhsid';
            $params[':vhsid'] = (int) $viewer['section_id'];
            if ($viewer['table_id'] !== null) {
                $where[] = 'ch.court_hall_table_id = :vhtid';
                $params[':vhtid'] = (int) $viewer['table_id'];
            }
        } elseif (str_starts_with($viewer['mode'], 'BENCH_')) {
            $where[] = 'ch.responsible_bench_section_id = :vbsid';
            $params[':vbsid'] = (int) $viewer['section_id'];
            if ($viewer['table_id'] !== null) {
                $where[] = 'ch.responsible_bench_table_id = :vbtid';
                $params[':vbtid'] = (int) $viewer['table_id'];
            }
        }

        $search = Validator::cleanString((string) ($filters['search'] ?? ''), 100);
        if ($search !== '') {
            $where[] = "(c.permanent_case_number ILIKE :q OR c.temporary_case_number ILIKE :q OR cb.bundle_reference_number ILIKE :q OR COALESCE(ch.order_reference, '') ILIKE :q)";
            $params[':q'] = '%' . $search . '%';
        }

        $outcome = strtoupper(Validator::cleanString((string) ($filters['outcome_code'] ?? ''), 40));
        if ($outcome !== '') {
            $where[] = 'ch.outcome_code = :ocode';
            $params[':ocode'] = $outcome;
        }

        $fromDate = trim((string) ($filters['from_date'] ?? ''));
        if ($fromDate !== '') {
            $where[] = 'ch.actual_hearing_date >= :fdate';
            $params[':fdate'] = self::validateIsoDate($fromDate, 'From Date');
        }
        $toDate = trim((string) ($filters['to_date'] ?? ''));
        if ($toDate !== '') {
            $where[] = 'ch.actual_hearing_date <= :tdate';
            $params[':tdate'] = self::validateIsoDate($toDate, 'To Date');
        }

        $whereSql = count($where) > 0 ? ('WHERE ' . implode(' AND ', $where)) : '';

        $fromSql = "FROM case_hearings ch
                    JOIN cases c ON c.case_id = ch.case_id
                    JOIN case_bundles cb ON cb.bundle_id = ch.bundle_id
                    JOIN hearing_outcomes ho ON ho.outcome_code = ch.outcome_code
                    JOIN sections hs ON hs.section_id = ch.court_hall_section_id
                    LEFT JOIN section_tables ht ON ht.table_id = ch.court_hall_table_id
                    JOIN staff st ON st.staff_id = ch.recorded_by_staff_id
                    JOIN users u ON u.user_id = ch.recorded_by_user_id
                    LEFT JOIN temporary_issues ti ON ti.temporary_issue_id = ch.temporary_issue_id
                    $whereSql";

        $cntStmt = $pdo->prepare('SELECT COUNT(*) ' . $fromSql);
        $cntStmt->execute($params);
        $total = (int) $cntStmt->fetchColumn();

        $perPage = max(5, min(100, $perPage));
        $totalPages = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($totalPages, $page));
        $offset = ($page - 1) * $perPage;

        $dataSql = "SELECT ch.*, c.permanent_case_number, c.temporary_case_number,
                           cb.bundle_reference_number,
                           ho.outcome_name, ho.is_administrative_only,
                           hs.section_name AS court_hall_name, ht.table_name AS court_hall_table_name,
                           st.full_name AS recorded_by_name, u.username AS recorded_by_username,
                           ti.outbound_movement_id, ti.return_movement_id
                    $fromSql
                    ORDER BY ch.actual_hearing_date DESC, ch.hearing_id DESC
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
            $r['court_hall_label'] = CustodyService::buildLocationLabel(null, (string) $r['court_hall_name'], $r['court_hall_table_name'] ?? null);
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

    private static function validateIsoDate(string $raw, string $label): string
    {
        $clean = trim($raw);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $clean) !== 1) {
            throw new InvalidArgumentException($label . ' must be a valid YYYY-MM-DD date.');
        }
        [$y, $m, $d] = array_map('intval', explode('-', $clean));
        if (!checkdate($m, $d, $y)) {
            throw new InvalidArgumentException($label . ' is not a valid calendar date.');
        }
        return $clean;
    }
}

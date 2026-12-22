<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Phase 10 Bench Clerk Working Custody, Responsibility & Temporary Issue Service
 * Establishes Bench Clerk Section / Physical Work Table as the central working custody hub
 * for permanently numbered active cases and enforces temporary bundle issue & return tracking.
 */

if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(403);
    exit('Access denied.');
}

require_once __DIR__ . '/CustodyService.php';
require_once __DIR__ . '/CaseRegistrationService.php';
require_once __DIR__ . '/QrCodeService.php';

final class BenchClerkService
{
    public const ISSUE_STATUS_LABELS = [
        'OUTBOUND_IN_TRANSIT'     => 'Outbound In Transit',
        'RECEIVED_AT_DESTINATION' => 'Received at Destination',
        'RETURN_IN_TRANSIT'       => 'Return In Transit',
        'RETURNED_TO_BENCH_CLERK' => 'Returned to Bench Clerk',
    ];

    /**
     * Dynamically detect whether the authenticated user's single active assignment
     * is a Court Bench Clerk Section or Physical Work Table.
     *
     * @param array<string, mixed> $authUser
     */
    public static function isBenchClerkAssignment(array $authUser): bool
    {
        $active = $authUser['active_assignment'] ?? null;
        if (!is_array($active)) {
            return false;
        }
        $roleCode = (string) ($active['role_code'] ?? '');
        $secType = (string) ($active['section_type_code'] ?? '');
        return in_array($roleCode, ['SECTION_STAFF', 'TABLE_STAFF'], true)
            && $secType === 'BENCH_CLERK'
            && !empty($active['court_id'])
            && !empty($active['section_id']);
    }

    /**
     * Assert active operational Bench Clerk Section / Work Table assignment.
     *
     * @param array<string, mixed> $authUser
     * @return array<string, mixed>
     */
    public static function assertBenchClerkActor(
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
                    'CASE_REGISTRATION',
                    'BENCH_CLERK_ACCESS_DENIED',
                    'case_bench_assignments',
                    'ACCESS',
                    null,
                    ['scope' => $scope, 'reason' => $e->getMessage(), 'result' => 'DENIED'],
                    $ip
                );
            }
            throw $e;
        }

        if (($actor['section_type_code'] ?? '') !== 'BENCH_CLERK' || $actor['court_id'] === null) {
            AuditService::log(
                $pdo,
                (int) $actor['user_id'],
                'CASE_REGISTRATION',
                'BENCH_CLERK_ACCESS_DENIED',
                'case_bench_assignments',
                'ACCESS',
                null,
                [
                    'scope'             => $actor['scope_label'],
                    'section_type_code' => $actor['section_type_code'] ?? '',
                    'reason'            => 'NON_BENCH_CLERK_SECTION',
                    'result'            => 'DENIED',
                ],
                $ip
            );
            throw new RuntimeException('Access denied: this operation is restricted strictly to an assigned Court Bench Clerk Section or Work Table.');
        }

        return $actor;
    }

    /**
     * Assert read-only or operational case viewing authorisation across Bench Clerk, Court Admin, and Super Admin.
     *
     * @param array<string, mixed> $authUser
     * @return array<string, mixed>
     */
    public static function assertAuthorizedCaseViewer(PDO $pdo, array $authUser, ?string $ip = null): array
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

        $actor = self::assertBenchClerkActor($pdo, $authUser, null, $ip);
        return [
            'mode'       => $actor['role_code'],
            'user_id'    => (int) $actor['user_id'],
            'court_id'   => (int) $actor['court_id'],
            'section_id' => (int) $actor['section_id'],
            'table_id'   => $actor['role_code'] === 'TABLE_STAFF' ? (int) $actor['table_id'] : null,
            'scope_label'=> (string) $actor['scope_label'],
        ];
    }

    /**
     * Validate that a Bench Clerk bundle is eligible for temporary issue dispatch (BENCH_TO_COURTHALL or OTHER).
     *
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $item
     * @return array{eligible: bool, reason: string, bench_assignment_id: ?int}
     */
    public static function checkBundleEligibleForBenchDispatch(PDO $pdo, array $actor, array $item): array
    {
        if (empty($item['case_id']) || empty($item['bundle_id'])) {
            return ['eligible' => false, 'reason' => 'Case bundle identity is missing.', 'bench_assignment_id' => null];
        }

        $caseId = (int) $item['case_id'];
        $bundleId = (int) $item['bundle_id'];

        $stmt = $pdo->prepare(
            "SELECT c.permanent_case_number, c.case_status_code, c.current_court_id,
                    c.responsible_bench_section_id, c.responsible_bench_table_id,
                    cb.scrutiny_status, cb.latest_scrutiny_record_id,
                    cba.bench_assignment_id
             FROM cases c
             JOIN case_bundles cb ON cb.case_id = c.case_id
             LEFT JOIN case_bench_assignments cba ON cba.case_id = c.case_id AND cba.is_active = TRUE
             WHERE c.case_id = :cid AND cb.bundle_id = :bid
             LIMIT 1"
        );
        $stmt->execute([':cid' => $caseId, ':bid' => $bundleId]);
        $row = $stmt->fetch();

        if ($row === false) {
            return ['eligible' => false, 'reason' => 'Case record not found.', 'bench_assignment_id' => null];
        }

        if ((string) ($row['scrutiny_status'] ?? '') !== 'VERIFIED' || empty($row['latest_scrutiny_record_id']) || empty($row['permanent_case_number'])) {
            return [
                'eligible'            => false,
                'reason'              => 'Bench Clerk temporary issue requires completed Scrutiny verification and an assigned Permanent Case Number.',
                'bench_assignment_id' => null,
            ];
        }

        if (empty($row['bench_assignment_id']) || empty($row['responsible_bench_section_id'])) {
            return [
                'eligible'            => false,
                'reason'              => 'No active responsible Bench Clerk assignment is recorded for this case. Acknowledge Scrutiny receipt or reconcile historical assignment first.',
                'bench_assignment_id' => null,
            ];
        }

        if ((int) $row['responsible_bench_section_id'] !== (int) $actor['section_id']) {
            return [
                'eligible'            => false,
                'reason'              => 'Access denied: another Bench Clerk Section holds active responsibility for this case.',
                'bench_assignment_id' => null,
            ];
        }

        if (
            $actor['role_code'] === 'TABLE_STAFF'
            && ((int) ($row['responsible_bench_table_id'] ?? 0) !== (int) $actor['table_id'])
        ) {
            return [
                'eligible'            => false,
                'reason'              => 'Access denied: this case is assigned to a different Bench Clerk physical work table.',
                'bench_assignment_id' => null,
            ];
        }

        $openStmt = $pdo->prepare(
            "SELECT temporary_issue_id, issue_status
             FROM temporary_issues
             WHERE bundle_id = :bid AND issue_status <> 'RETURNED_TO_BENCH_CLERK'
             LIMIT 1"
        );
        $openStmt->execute([':bid' => $bundleId]);
        if ($openStmt->fetch() !== false) {
            return [
                'eligible'            => false,
                'reason'              => 'An open temporary issue already exists for this bundle and must be acknowledged returned first.',
                'bench_assignment_id' => null,
            ];
        }

        return [
            'eligible'            => true,
            'reason'              => '',
            'bench_assignment_id' => (int) $row['bench_assignment_id'],
        ];
    }

    /**
     * Validate before QR receipt scan or receipt transaction when Bench Clerk receives a bundle.
     * Enforces Scrutiny verification, Permanent Case Number, and concerned-Bench matching on returns.
     *
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $bundle
     * @param array<string, mixed> $movement
     * @return array{ok: bool, reason: string, is_return: bool, open_issue_id: ?int}
     */
    public static function validateBenchClerkReceiptEligibility(
        PDO $pdo,
        array $actor,
        array $bundle,
        array $movement
    ): array {
        if ((string) ($bundle['scrutiny_status'] ?? '') !== 'VERIFIED' || empty($bundle['permanent_case_number'])) {
            return [
                'ok'            => false,
                'reason'        => 'Bench Clerk cannot acknowledge receipt of a bundle without completed Scrutiny verification and a Permanent Case Number.',
                'is_return'     => false,
                'open_issue_id' => null,
            ];
        }

        $caseId = (int) $bundle['case_id'];
        $bundleId = (int) $bundle['bundle_id'];

        $tiStmt = $pdo->prepare(
            "SELECT * FROM temporary_issues
             WHERE bundle_id = :bid AND issue_status <> 'RETURNED_TO_BENCH_CLERK'
             LIMIT 1"
        );
        $tiStmt->execute([':bid' => $bundleId]);
        $openIssue = $tiStmt->fetch();

        if ($openIssue !== false) {
            $matchesSection = (int) $openIssue['responsible_bench_section_id'] === (int) $actor['section_id'];
            $matchesTable = true;
            if ($openIssue['responsible_bench_table_id'] !== null && $actor['role_code'] === 'TABLE_STAFF') {
                $matchesTable = (int) $openIssue['responsible_bench_table_id'] === (int) $actor['table_id'];
            }
            if (!$matchesSection || !$matchesTable) {
                return [
                    'ok'            => false,
                    'reason'        => 'Return receipt denied: this temporary issue can be acknowledged only by the concerned responsible Bench Clerk scope.',
                    'is_return'     => true,
                    'open_issue_id' => (int) $openIssue['temporary_issue_id'],
                ];
            }
            if ((string) $openIssue['issue_status'] !== 'RETURN_IN_TRANSIT' || (int) ($openIssue['return_movement_id'] ?? 0) !== (int) $movement['movement_id']) {
                return [
                    'ok'            => false,
                    'reason'        => 'Return receipt denied: active movement does not match the recorded temporary return dispatch.',
                    'is_return'     => true,
                    'open_issue_id' => (int) $openIssue['temporary_issue_id'],
                ];
            }

            return [
                'ok'            => true,
                'reason'        => '',
                'is_return'     => true,
                'open_issue_id' => (int) $openIssue['temporary_issue_id'],
            ];
        }

        // No open temporary issue: verify whether an active Bench Clerk responsibility already exists
        if (!class_exists('CourtTransferService', false)) {
            require_once __DIR__ . '/CourtTransferService.php';
        }
        $activeTr = CourtTransferService::getActiveTransferForBundle($pdo, $bundleId);
        if ($activeTr !== null) {
            if (
                (string) $activeTr['transfer_status'] !== 'IN_TRANSIT_TO_BENCH_CLERK'
                || (int) ($activeTr['bench_dispatch_movement_id'] ?? 0) !== (int) $movement['movement_id']
                || (int) ($activeTr['to_court_id'] ?? 0) !== (int) $actor['court_id']
            ) {
                return [
                    'ok'            => false,
                    'reason'        => 'Receipt denied: active court transfer is not yet dispatched to this Bench Clerk.',
                    'is_return'     => false,
                    'open_issue_id' => null,
                ];
            }
        }

        $cbaStmt = $pdo->prepare(
            'SELECT bench_assignment_id, bench_section_id, bench_table_id
             FROM case_bench_assignments
             WHERE case_id = :cid AND is_active = TRUE
             LIMIT 1'
        );
        $cbaStmt->execute([':cid' => $caseId]);
        $existingCba = $cbaStmt->fetch();
        if ($existingCba !== false) {
            $sameSec = (int) $existingCba['bench_section_id'] === (int) $actor['section_id'];
            $sameTbl = true;
            if ($existingCba['bench_table_id'] !== null && $actor['role_code'] === 'TABLE_STAFF') {
                $sameTbl = (int) $existingCba['bench_table_id'] === (int) $actor['table_id'];
            }
            if (!$sameSec || !$sameTbl) {
                return [
                    'ok'            => false,
                    'reason'        => 'Receipt denied: this case already belongs to a different Bench Clerk Section / Work Table.',
                    'is_return'     => false,
                    'open_issue_id' => null,
                ];
            }
        }

        return [
            'ok'            => true,
            'reason'        => '',
            'is_return'     => false,
            'open_issue_id' => null,
        ];
    }

    /**
     * Transactional hook executed when Bench Clerk acknowledges a bundle QR receipt.
     * Records initial responsibility OR completes an open temporary issue return.
     *
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $bRow Locked case_bundles + cases row
     * @param array<string, mixed> $mvRow Locked movements row
     * @return array{is_return: bool, bench_assignment_id: int, temporary_issue_id: ?int}
     */
    public static function handleBenchClerkBundleReceiptInTx(
        PDO $pdo,
        array $actor,
        array $bRow,
        array $mvRow,
        int $receiptId,
        ?string $ip = null
    ): array {
        $chk = self::validateBenchClerkReceiptEligibility($pdo, $actor, $bRow, $mvRow);
        if (!$chk['ok']) {
            AuditService::log(
                $pdo,
                (int) $actor['user_id'],
                'DISPATCH_RECEIPT',
                $chk['is_return'] ? 'UNAUTHORISED_RETURN_REJECTED' : 'BENCH_CLERK_ACCESS_DENIED',
                'movements',
                (string) $mvRow['movement_id'],
                null,
                ['scope' => $actor['scope_label'], 'case_id' => (int) $bRow['case_id'], 'reason' => $chk['reason'], 'result' => 'DENIED'],
                $ip
            );
            throw new RuntimeException($chk['reason']);
        }

        $caseId = (int) $bRow['case_id'];
        $bundleId = (int) $bRow['bundle_id'];

        $cbaStmt = $pdo->prepare(
            'SELECT bench_assignment_id, bench_section_id, bench_table_id
             FROM case_bench_assignments
             WHERE case_id = :cid AND is_active = TRUE
             FOR UPDATE'
        );
        $cbaStmt->execute([':cid' => $caseId]);
        $activeCba = $cbaStmt->fetch();

        if ($activeCba === false) {
            if (!class_exists('CourtTransferService', false)) {
                require_once __DIR__ . '/CourtTransferService.php';
            }
            $activeTr = CourtTransferService::getActiveTransferForBundle($pdo, $bundleId, true);
            $isTransferAssignment = $activeTr !== null;
            $assignmentReason = $isTransferAssignment ? 'INTER_COURT_TRANSFER' : 'INITIAL_BENCH_RECEIPT';
            $assignmentNotes = $isTransferAssignment
                ? ('Inter-court transfer Bench Clerk working custody assignment (' . ($activeTr['transfer_reference'] ?? '') . ') at ' . $actor['scope_label'])
                : ('Initial Bench Clerk working custody assignment on Scrutiny receipt at ' . $actor['scope_label']);

            $insCba = $pdo->prepare(
                "INSERT INTO case_bench_assignments (
                    case_id, bundle_id, court_id, bench_section_id, bench_table_id,
                    assignment_reason, source_receipt_id, assigned_by_staff_id, assigned_by_user_id,
                    is_active, notes
                 ) VALUES (
                    :cid, :bid, :courtid, :secid, :tblid,
                    :reason, :rid, :staffid, :userid,
                    TRUE, :notes
                 )
                 RETURNING bench_assignment_id"
            );
            $insCba->bindValue(':cid', $caseId, PDO::PARAM_INT);
            $insCba->bindValue(':bid', $bundleId, PDO::PARAM_INT);
            $insCba->bindValue(':courtid', (int) $actor['court_id'], PDO::PARAM_INT);
            $insCba->bindValue(':secid', (int) $actor['section_id'], PDO::PARAM_INT);
            $insCba->bindValue(':tblid', $actor['table_id'], $actor['table_id'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $insCba->bindValue(':reason', $assignmentReason, PDO::PARAM_STR);
            $insCba->bindValue(':rid', $receiptId, PDO::PARAM_INT);
            $insCba->bindValue(':staffid', (int) $actor['staff_id'], PDO::PARAM_INT);
            $insCba->bindValue(':userid', (int) $actor['user_id'], PDO::PARAM_INT);
            $insCba->bindValue(':notes', $assignmentNotes, PDO::PARAM_STR);
            $insCba->execute();
            $baId = (int) $insCba->fetchColumn();

            $updCase = $pdo->prepare(
                'UPDATE cases
                 SET responsible_bench_section_id = :secid,
                     responsible_bench_table_id = :tblid,
                     latest_bench_assignment_id = :baid,
                     updated_by = :uby
                 WHERE case_id = :cid'
            );
            $updCase->bindValue(':secid', (int) $actor['section_id'], PDO::PARAM_INT);
            $updCase->bindValue(':tblid', $actor['table_id'], $actor['table_id'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $updCase->bindValue(':baid', $baId, PDO::PARAM_INT);
            $updCase->bindValue(':uby', (int) $actor['user_id'], PDO::PARAM_INT);
            $updCase->bindValue(':cid', $caseId, PDO::PARAM_INT);
            $updCase->execute();

            AuditService::log(
                $pdo,
                (int) $actor['user_id'],
                'CASE_REGISTRATION',
                'BENCH_CLERK_RESPONSIBILITY_ASSIGNED',
                'case_bench_assignments',
                (string) $baId,
                null,
                [
                    'scope'                 => $actor['scope_label'],
                    'case_id'               => $caseId,
                    'permanent_case_number' => (string) $bRow['permanent_case_number'],
                    'assignment_reason'     => $assignmentReason,
                    'bench_section_id'      => (int) $actor['section_id'],
                    'bench_table_id'        => $actor['table_id'],
                    'receipt_id'            => $receiptId,
                    'result'                => 'SUCCESS',
                ],
                $ip
            );

            if ($isTransferAssignment) {
                CourtTransferService::completeOnBenchReceiptInTx($pdo, $actor, $bRow, $mvRow, $receiptId, $baId, $ip);
            }

            return [
                'is_return'           => false,
                'bench_assignment_id' => $baId,
                'temporary_issue_id'  => null,
            ];
        }

        $baId = (int) $activeCba['bench_assignment_id'];
        if ($chk['is_return'] && $chk['open_issue_id'] !== null) {
            $tiId = (int) $chk['open_issue_id'];
            $tiMetaStmt = $pdo->prepare(
                "SELECT ti.outbound_movement_id, st.type_code AS destination_section_type_code
                 FROM temporary_issues ti
                 LEFT JOIN sections ds ON ds.section_id = ti.destination_section_id
                 LEFT JOIN section_types st ON st.section_type_id = ds.section_type_id
                 WHERE ti.temporary_issue_id = :tiid
                 LIMIT 1"
            );
            $tiMetaStmt->execute([':tiid' => $tiId]);
            $tiMeta = $tiMetaStmt->fetch();

            $pdo->prepare(
                "UPDATE temporary_issues
                 SET issue_status = 'RETURNED_TO_BENCH_CLERK',
                     return_receipt_id = :rid,
                     returned_at = NOW()
                 WHERE temporary_issue_id = :tiid"
            )->execute([
                ':rid'  => $receiptId,
                ':tiid' => $tiId,
            ]);

            $pdo->prepare(
                'UPDATE movements SET actual_return_at = NOW() WHERE movement_id = :out_mid'
            )->execute([
                ':out_mid' => (int) ($tiMeta['outbound_movement_id'] ?? 0),
            ]);

            $auditData = [
                'scope'                 => $actor['scope_label'],
                'case_id'               => $caseId,
                'permanent_case_number' => (string) $bRow['permanent_case_number'],
                'return_receipt_id'     => $receiptId,
                'issue_status'          => 'RETURNED_TO_BENCH_CLERK',
                'result'                => 'SUCCESS',
            ];
            AuditService::log(
                $pdo,
                (int) $actor['user_id'],
                'DISPATCH_RECEIPT',
                'TEMPORARY_RETURN_RECEIVED',
                'temporary_issues',
                (string) $tiId,
                ['issue_status' => 'RETURN_IN_TRANSIT'],
                $auditData,
                $ip
            );
            if (($tiMeta['destination_section_type_code'] ?? '') === 'COURT_HALL') {
                AuditService::log(
                    $pdo,
                    (int) $actor['user_id'],
                    'DISPATCH_RECEIPT',
                    'COURT_HALL_RETURN_RECEIVED',
                    'temporary_issues',
                    (string) $tiId,
                    ['issue_status' => 'RETURN_IN_TRANSIT'],
                    $auditData,
                    $ip
                );
            } elseif (($tiMeta['destination_section_type_code'] ?? '') === 'STENO') {
                AuditService::log(
                    $pdo,
                    (int) $actor['user_id'],
                    'DISPATCH_RECEIPT',
                    'STENO_RETURN_RECEIVED',
                    'temporary_issues',
                    (string) $tiId,
                    ['issue_status' => 'RETURN_IN_TRANSIT'],
                    $auditData,
                    $ip
                );
            }

            return [
                'is_return'           => true,
                'bench_assignment_id' => $baId,
                'temporary_issue_id'  => $tiId,
            ];
        }

        return [
            'is_return'           => false,
            'bench_assignment_id' => $baId,
            'temporary_issue_id'  => null,
        ];
    }

    /**
     * Transactional hook executed when Bench Clerk dispatches a verified bundle to Court Hall (or internal temp route).
     *
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $item
     * @param array<string, mixed> $dest
     */
    public static function recordTemporaryIssueOnDispatchInTx(
        PDO $pdo,
        array $actor,
        array $item,
        array $dest,
        int $movementId,
        string $remarks,
        ?string $ip = null
    ): int {
        $elig = self::checkBundleEligibleForBenchDispatch($pdo, $actor, $item);
        if (!$elig['eligible'] || $elig['bench_assignment_id'] === null) {
            throw new RuntimeException($elig['reason']);
        }

        $ins = $pdo->prepare(
            "INSERT INTO temporary_issues (
                case_id, bundle_id, bench_assignment_id,
                responsible_court_id, responsible_bench_section_id, responsible_bench_table_id,
                outbound_movement_id, destination_section_type_code,
                destination_court_id, destination_section_id, destination_table_id,
                purpose_id, issue_status, issued_by_staff_id, issued_by_user_id, issued_at, remarks
             ) VALUES (
                :cid, :bid, :baid,
                :rcid, :rsid, :rtid,
                :omid, :dst_type,
                :dcid, :dsid, :dtid,
                :pid, 'OUTBOUND_IN_TRANSIT', :istaff, :iuser, NOW(), :rem
             )
             RETURNING temporary_issue_id"
        );
        $ins->bindValue(':cid', (int) $item['case_id'], PDO::PARAM_INT);
        $ins->bindValue(':bid', (int) $item['bundle_id'], PDO::PARAM_INT);
        $ins->bindValue(':baid', $elig['bench_assignment_id'], PDO::PARAM_INT);
        $ins->bindValue(':rcid', (int) $actor['court_id'], PDO::PARAM_INT);
        $ins->bindValue(':rsid', (int) $actor['section_id'], PDO::PARAM_INT);
        $ins->bindValue(':rtid', $actor['table_id'], $actor['table_id'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $ins->bindValue(':omid', $movementId, PDO::PARAM_INT);
        $ins->bindValue(':dst_type', (string) ($dest['destination_type_code'] ?? 'COURT_HALL'), PDO::PARAM_STR);
        $ins->bindValue(':dcid', $dest['destination_court_id'], PDO::PARAM_INT);
        $ins->bindValue(':dsid', $dest['destination_section_id'], PDO::PARAM_INT);
        $ins->bindValue(':dtid', $dest['destination_table_id'], $dest['destination_table_id'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $ins->bindValue(':pid', (int) $dest['purpose_id'], PDO::PARAM_INT);
        $ins->bindValue(':istaff', (int) $actor['staff_id'], PDO::PARAM_INT);
        $ins->bindValue(':iuser', (int) $actor['user_id'], PDO::PARAM_INT);
        $ins->bindValue(':rem', $remarks === '' ? null : $remarks, $remarks === '' ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $ins->execute();
        $tiId = (int) $ins->fetchColumn();

        $issueAuditData = [
            'scope'                 => $actor['scope_label'],
            'case_id'               => (int) $item['case_id'],
            'permanent_case_number' => (string) $item['permanent_case_number'],
            'outbound_movement_id'  => $movementId,
            'destination_label'     => (string) $dest['destination_label'],
            'issue_status'          => 'OUTBOUND_IN_TRANSIT',
            'result'                => 'SUCCESS',
        ];
        AuditService::log(
            $pdo,
            (int) $actor['user_id'],
            'DISPATCH_RECEIPT',
            'TEMPORARY_BUNDLE_ISSUED',
            'temporary_issues',
            (string) $tiId,
            null,
            $issueAuditData,
            $ip
        );
        if (($dest['destination_type_code'] ?? '') === 'STENO') {
            AuditService::log(
                $pdo,
                (int) $actor['user_id'],
                'DISPATCH_RECEIPT',
                'BUNDLE_DISPATCHED_TO_STENO',
                'temporary_issues',
                (string) $tiId,
                null,
                $issueAuditData + ['rule_code' => (string) ($dest['rule_code'] ?? '')],
                $ip
            );
        }

        return $tiId;
    }

    /**
     * Transactional hook executed when Court Hall acknowledges receipt of an outbound temporary issue.
     *
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $bRow
     */
    public static function handleTemporaryDestinationReceiptInTx(
        PDO $pdo,
        array $actor,
        array $bRow,
        int $outboundMovementId,
        int $receiptId,
        ?string $ip = null
    ): void {
        $stmt = $pdo->prepare(
            "SELECT * FROM temporary_issues
             WHERE outbound_movement_id = :mid AND issue_status = 'OUTBOUND_IN_TRANSIT'
             FOR UPDATE"
        );
        $stmt->execute([':mid' => $outboundMovementId]);
        $ti = $stmt->fetch();
        if ($ti === false) {
            return;
        }

        $pdo->prepare(
            "UPDATE temporary_issues
             SET issue_status = 'RECEIVED_AT_DESTINATION',
                 outbound_receipt_id = :rid,
                 destination_received_at = NOW()
             WHERE temporary_issue_id = :tiid"
        )->execute([
            ':rid'  => $receiptId,
            ':tiid' => (int) $ti['temporary_issue_id'],
        ]);

        $destRecAuditData = [
            'scope'                 => $actor['scope_label'],
            'case_id'               => (int) $bRow['case_id'],
            'permanent_case_number' => $bRow['permanent_case_number'] ?? null,
            'outbound_receipt_id'   => $receiptId,
            'issue_status'          => 'RECEIVED_AT_DESTINATION',
            'result'                => 'SUCCESS',
        ];
        AuditService::log(
            $pdo,
            (int) $actor['user_id'],
            'DISPATCH_RECEIPT',
            'TEMPORARY_DESTINATION_RECEIPT',
            'temporary_issues',
            (string) $ti['temporary_issue_id'],
            ['issue_status' => 'OUTBOUND_IN_TRANSIT'],
            $destRecAuditData,
            $ip
        );
        if (($actor['section_type_code'] ?? '') === 'STENO') {
            AuditService::log(
                $pdo,
                (int) $actor['user_id'],
                'DISPATCH_RECEIPT',
                'STENO_BUNDLE_RECEIVED',
                'temporary_issues',
                (string) $ti['temporary_issue_id'],
                ['issue_status' => 'OUTBOUND_IN_TRANSIT'],
                $destRecAuditData,
                $ip
            );
        }
    }

    /**
     * Transactional hook executed when Court Hall dispatches a bundle back to the concerned Bench Clerk.
     *
     * @param array<string, mixed> $actor
     * @param array<string, mixed> $item
     * @param array<string, mixed> $dest
     */
    public static function handleTemporaryReturnDispatchInTx(
        PDO $pdo,
        array $actor,
        array $item,
        array $dest,
        int $returnMovementId,
        ?string $ip = null
    ): void {
        $stmt = $pdo->prepare(
            "SELECT ti.*, st.type_code AS destination_section_type_code
             FROM temporary_issues ti
             LEFT JOIN sections ds ON ds.section_id = ti.destination_section_id
             LEFT JOIN section_types st ON st.section_type_id = ds.section_type_id
             WHERE ti.bundle_id = :bid AND ti.issue_status <> 'RETURNED_TO_BENCH_CLERK'
             FOR UPDATE OF ti"
        );
        $stmt->execute([':bid' => (int) $item['bundle_id']]);
        $ti = $stmt->fetch();
        if ($ti === false) {
            throw new RuntimeException('Cannot return bundle: no open temporary issue record exists for this physical bundle.');
        }
        if ((string) $ti['issue_status'] !== 'RECEIVED_AT_DESTINATION') {
            throw new RuntimeException('Cannot dispatch return until destination receipt has been acknowledged.');
        }

        if ((int) $ti['responsible_bench_section_id'] !== (int) $dest['destination_section_id']) {
            throw new RuntimeException('Return destination must be the concerned responsible Bench Clerk section.');
        }
        if (
            $ti['responsible_bench_table_id'] !== null
            && (int) ($dest['destination_table_id'] ?? 0) !== (int) $ti['responsible_bench_table_id']
        ) {
            throw new RuntimeException('Return destination must match the concerned responsible Bench Clerk work table.');
        }

        $pdo->prepare(
            "UPDATE temporary_issues
             SET issue_status = 'RETURN_IN_TRANSIT',
                 return_movement_id = :rmid,
                 return_dispatched_at = NOW()
             WHERE temporary_issue_id = :tiid"
        )->execute([
            ':rmid' => $returnMovementId,
            ':tiid' => (int) $ti['temporary_issue_id'],
        ]);

        $retAuditData = [
            'scope'                 => $actor['scope_label'],
            'case_id'               => (int) $item['case_id'],
            'permanent_case_number' => $item['permanent_case_number'] ?? null,
            'return_movement_id'    => $returnMovementId,
            'destination_label'     => (string) $dest['destination_label'],
            'issue_status'          => 'RETURN_IN_TRANSIT',
            'result'                => 'SUCCESS',
        ];
        AuditService::log(
            $pdo,
            (int) $actor['user_id'],
            'DISPATCH_RECEIPT',
            'TEMPORARY_RETURN_DISPATCHED',
            'temporary_issues',
            (string) $ti['temporary_issue_id'],
            ['issue_status' => 'RECEIVED_AT_DESTINATION'],
            $retAuditData,
            $ip
        );
        if (($ti['destination_section_type_code'] ?? '') === 'COURT_HALL') {
            AuditService::log(
                $pdo,
                (int) $actor['user_id'],
                'DISPATCH_RECEIPT',
                'COURT_HALL_RETURN_DISPATCHED',
                'temporary_issues',
                (string) $ti['temporary_issue_id'],
                ['issue_status' => 'RECEIVED_AT_DESTINATION'],
                $retAuditData,
                $ip
            );
        } elseif (($ti['destination_section_type_code'] ?? '') === 'STENO') {
            AuditService::log(
                $pdo,
                (int) $actor['user_id'],
                'DISPATCH_RECEIPT',
                'STENO_RETURN_DISPATCHED',
                'temporary_issues',
                (string) $ti['temporary_issue_id'],
                ['issue_status' => 'RECEIVED_AT_DESTINATION'],
                $retAuditData,
                $ip
            );
        }
    }

    /**
     * Scoped dashboard summary metrics for Bench Clerk Section or Physical Work Table.
     *
     * @param array<string, mixed> $authUser
     * @return array{active_cases_count: int, in_my_custody_count: int, temporarily_issued_count: int}
     */
    public static function getBenchClerkDashboardStats(PDO $pdo, array $authUser): array
    {
        $actor = self::assertBenchClerkActor($pdo, $authUser, null);
        $sid = (int) $actor['section_id'];
        $tid = $actor['role_code'] === 'TABLE_STAFF' ? (int) $actor['table_id'] : null;

        $tableFilterCases = $tid !== null ? ' AND c.responsible_bench_table_id = :tid1' : '';
        $tableFilterCust = $tid !== null ? ' AND cb.current_table_id = :tid2 AND c.responsible_bench_table_id = :tid3' : '';
        $tableFilterTemp = $tid !== null ? ' AND ti.responsible_bench_table_id = :tid4' : '';

        $sql = "SELECT
                    (SELECT COUNT(*)
                     FROM cases c
                     WHERE c.responsible_bench_section_id = :sid1
                       $tableFilterCases
                       AND c.case_status_code = 'ACTIVE_PENDING') AS active_cnt,
                    (SELECT COUNT(*)
                     FROM cases c
                     JOIN case_bundles cb ON cb.case_id = c.case_id
                     WHERE c.responsible_bench_section_id = :sid2
                       AND cb.current_section_id = :sid3
                       $tableFilterCust
                       AND cb.current_movement_status NOT IN ('IN_TRANSIT', 'DISPATCHED_EXTERNAL')) AS cust_cnt,
                    (SELECT COUNT(*)
                     FROM temporary_issues ti
                     WHERE ti.responsible_bench_section_id = :sid4
                       $tableFilterTemp
                       AND ti.issue_status <> 'RETURNED_TO_BENCH_CLERK') AS temp_cnt";

        $stmt = $pdo->prepare($sql);
        $stmt->bindValue(':sid1', $sid, PDO::PARAM_INT);
        $stmt->bindValue(':sid2', $sid, PDO::PARAM_INT);
        $stmt->bindValue(':sid3', $sid, PDO::PARAM_INT);
        $stmt->bindValue(':sid4', $sid, PDO::PARAM_INT);
        if ($tid !== null) {
            $stmt->bindValue(':tid1', $tid, PDO::PARAM_INT);
            $stmt->bindValue(':tid2', $tid, PDO::PARAM_INT);
            $stmt->bindValue(':tid3', $tid, PDO::PARAM_INT);
            $stmt->bindValue(':tid4', $tid, PDO::PARAM_INT);
        }
        $stmt->execute();
        $row = $stmt->fetch() ?: [];

        return [
            'active_cases_count'       => (int) ($row['active_cnt'] ?? 0),
            'in_my_custody_count'      => (int) ($row['cust_cnt'] ?? 0),
            'temporarily_issued_count' => (int) ($row['temp_cnt'] ?? 0),
        ];
    }

    /**
     * Scoped paginated My Cases listing for assigned responsible Bench Clerk scope.
     *
     * @param array<string, mixed> $authUser
     * @param array<string, mixed> $filters
     * @return array{rows: array<int, array<string, mixed>>, total: int, page: int, per_page: int, total_pages: int}
     */
    public static function listMyCasesPaginated(
        PDO $pdo,
        array $authUser,
        array $filters = [],
        int $page = 1,
        int $perPage = 15
    ): array {
        $actor = self::assertBenchClerkActor($pdo, $authUser, null);
        $sid = (int) $actor['section_id'];
        $tid = $actor['role_code'] === 'TABLE_STAFF' ? (int) $actor['table_id'] : null;

        $where = [
            'c.responsible_bench_section_id = :sid',
            'c.permanent_case_number IS NOT NULL',
        ];
        $params = [':sid' => $sid];
        if ($tid !== null) {
            $where[] = 'c.responsible_bench_table_id = :tid';
            $params[':tid'] = $tid;
        }

        $search = Validator::cleanString((string) ($filters['search'] ?? ''), 100);
        if ($search !== '') {
            $where[] = '(c.permanent_case_number ILIKE :q OR c.temporary_case_number ILIKE :q OR cb.bundle_reference_number ILIKE :q)';
            $params[':q'] = '%' . $search . '%';
        }

        $caseStatus = strtoupper(Validator::cleanString((string) ($filters['case_status'] ?? ''), 40));
        if ($caseStatus !== '') {
            $where[] = 'c.case_status_code = :cstatus';
            $params[':cstatus'] = $caseStatus;
        }

        $mvFilter = strtoupper(Validator::cleanString((string) ($filters['movement_filter'] ?? ''), 40));
        if ($mvFilter === 'IN_MY_CUSTODY') {
            $where[] = "cb.current_section_id = :cust_sid AND cb.current_movement_status NOT IN ('IN_TRANSIT', 'DISPATCHED_EXTERNAL')";
            $params[':cust_sid'] = $sid;
            if ($tid !== null) {
                $where[] = 'cb.current_table_id = :cust_tid';
                $params[':cust_tid'] = $tid;
            }
        } elseif ($mvFilter === 'TEMPORARILY_ISSUED') {
            $where[] = 'ti_open.temporary_issue_id IS NOT NULL';
        } elseif (in_array($mvFilter, ['IN_TRANSIT', 'RECEIVED', 'DISPATCHED_EXTERNAL'], true)) {
            $where[] = 'cb.current_movement_status = :mstatus';
            $params[':mstatus'] = $mvFilter;
        }

        $fromSql = "FROM cases c
                    JOIN case_statuses cs ON cs.status_code = c.case_status_code
                    JOIN case_bundles cb ON cb.case_id = c.case_id
                    LEFT JOIN sections csec ON csec.section_id = cb.current_section_id
                    LEFT JOIN courts ccrt ON ccrt.court_id = csec.court_id
                    LEFT JOIN section_tables ctbl ON ctbl.table_id = cb.current_table_id
                    LEFT JOIN temporary_issues ti_open ON ti_open.bundle_id = cb.bundle_id AND ti_open.issue_status <> 'RETURNED_TO_BENCH_CLERK'
                    LEFT JOIN sections dsec ON dsec.section_id = ti_open.destination_section_id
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
                           cb.bundle_id, cb.bundle_reference_number, cb.current_section_id, cb.current_table_id,
                           cb.current_movement_status, cb.last_verified_at,
                           ccrt.court_name AS custody_court_name, csec.section_name AS custody_section_name, ctbl.table_name AS custody_table_name,
                           ti_open.temporary_issue_id AS open_temp_issue_id, ti_open.issue_status AS open_temp_issue_status,
                           dsec.section_name AS open_temp_dest_name,
                           (SELECT COUNT(*) FROM documents d WHERE d.bundle_id = cb.bundle_id) AS document_count
                    $fromSql
                    ORDER BY c.verified_at DESC NULLS LAST, c.case_id DESC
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
            $r['current_location_label'] = CustodyService::buildLocationLabel(
                $r['custody_court_name'] ?? null,
                (string) ($r['custody_section_name'] ?? 'Unassigned'),
                $r['custody_table_name'] ?? null
            );
            $r['in_my_custody'] = CustodyService::isEntityWithinActorCustody(
                $actor,
                $r['current_section_id'] !== null ? (int) $r['current_section_id'] : null,
                $r['current_table_id'] !== null ? (int) $r['current_table_id'] : null
            ) && !in_array((string) $r['current_movement_status'], ['IN_TRANSIT', 'DISPATCHED_EXTERNAL'], true);
            $r['open_temp_status_label'] = !empty($r['open_temp_issue_status'])
                ? (self::ISSUE_STATUS_LABELS[$r['open_temp_issue_status']] ?? (string) $r['open_temp_issue_status'])
                : null;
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
     * Scoped paginated list of bundles currently physically inside Bench Clerk custody.
     * Excludes bundles in transit or currently held elsewhere.
     *
     * @param array<string, mixed> $authUser
     * @return array{rows: array<int, array<string, mixed>>, total: int, page: int, per_page: int, total_pages: int}
     */
    public static function listInMyCustodyPaginated(
        PDO $pdo,
        array $authUser,
        string $search = '',
        int $page = 1,
        int $perPage = 15
    ): array {
        $actor = self::assertBenchClerkActor($pdo, $authUser, null);
        $sid = (int) $actor['section_id'];
        $tid = $actor['role_code'] === 'TABLE_STAFF' ? (int) $actor['table_id'] : null;

        $where = [
            'c.responsible_bench_section_id = :sid_resp',
            'cb.current_section_id = :sid_cur',
            'c.permanent_case_number IS NOT NULL',
            "cb.scrutiny_status = 'VERIFIED'",
            "cb.current_movement_status NOT IN ('IN_TRANSIT', 'DISPATCHED_EXTERNAL')",
        ];
        $params = [
            ':sid_resp' => $sid,
            ':sid_cur'  => $sid,
        ];

        if ($tid !== null) {
            $where[] = 'c.responsible_bench_table_id = :tid_resp';
            $where[] = 'cb.current_table_id = :tid_cur';
            $params[':tid_resp'] = $tid;
            $params[':tid_cur'] = $tid;
        }

        $cleanSearch = trim($search);
        if ($cleanSearch !== '') {
            $where[] = '(c.permanent_case_number ILIKE :q OR c.temporary_case_number ILIKE :q OR cb.bundle_reference_number ILIKE :q)';
            $params[':q'] = '%' . $cleanSearch . '%';
        }

        $fromSql = "FROM case_bundles cb
                    JOIN cases c ON c.case_id = cb.case_id
                    LEFT JOIN sections csec ON csec.section_id = cb.current_section_id
                    LEFT JOIN courts ccrt ON ccrt.court_id = csec.court_id
                    LEFT JOIN section_tables ctbl ON ctbl.table_id = cb.current_table_id
                    WHERE " . implode(' AND ', $where);

        $cntStmt = $pdo->prepare('SELECT COUNT(*) ' . $fromSql);
        $cntStmt->execute($params);
        $total = (int) $cntStmt->fetchColumn();

        $perPage = max(5, min(100, $perPage));
        $totalPages = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($totalPages, $page));
        $offset = ($page - 1) * $perPage;

        $dataSql = "SELECT cb.bundle_id, cb.case_id, cb.bundle_reference_number, cb.current_movement_status, cb.last_verified_at,
                           c.permanent_case_number, c.temporary_case_number, c.case_type,
                           ccrt.court_name AS custody_court_name, csec.section_name AS custody_section_name, ctbl.table_name AS custody_table_name,
                           (SELECT COUNT(*) FROM documents d WHERE d.bundle_id = cb.bundle_id) AS total_docs,
                           (SELECT COUNT(*) FROM documents d WHERE d.bundle_id = cb.bundle_id AND d.physical_presence_status IN ('IN_BUNDLE', 'RETURNED_TO_BUNDLE')) AS in_bundle_docs,
                           (SELECT COUNT(*) FROM documents d WHERE d.bundle_id = cb.bundle_id AND d.physical_presence_status NOT IN ('IN_BUNDLE', 'RETURNED_TO_BUNDLE')) AS detached_docs
                    $fromSql
                    ORDER BY cb.last_verified_at DESC NULLS LAST, cb.bundle_id DESC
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
            $r['custody_label'] = CustodyService::buildLocationLabel(
                $r['custody_court_name'] ?? null,
                (string) ($r['custody_section_name'] ?? 'Unassigned'),
                $r['custody_table_name'] ?? null
            );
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
     * Scoped paginated list of temporary issues (open & returned) for the Bench Clerk scope.
     *
     * @param array<string, mixed> $authUser
     * @param array<string, mixed> $filters
     * @return array{rows: array<int, array<string, mixed>>, total: int, page: int, per_page: int, total_pages: int}
     */
    public static function listTemporaryIssuesPaginated(
        PDO $pdo,
        array $authUser,
        array $filters = [],
        int $page = 1,
        int $perPage = 15
    ): array {
        $actor = self::assertBenchClerkActor($pdo, $authUser, null);
        $sid = (int) $actor['section_id'];
        $tid = $actor['role_code'] === 'TABLE_STAFF' ? (int) $actor['table_id'] : null;

        $where = ['ti.responsible_bench_section_id = :sid'];
        $params = [':sid' => $sid];
        if ($tid !== null) {
            $where[] = 'ti.responsible_bench_table_id = :tid';
            $params[':tid'] = $tid;
        }

        $search = Validator::cleanString((string) ($filters['search'] ?? ''), 100);
        if ($search !== '') {
            $where[] = "(c.permanent_case_number ILIKE :q OR c.temporary_case_number ILIKE :q OR cb.bundle_reference_number ILIKE :q OR COALESCE(dsec.section_name, '') ILIKE :q)";
            $params[':q'] = '%' . $search . '%';
        }

        $statusFilter = strtoupper(Validator::cleanString((string) ($filters['issue_status'] ?? ''), 40));
        if ($statusFilter === 'OPEN') {
            $where[] = "ti.issue_status <> 'RETURNED_TO_BENCH_CLERK'";
        } elseif (array_key_exists($statusFilter, self::ISSUE_STATUS_LABELS)) {
            $where[] = 'ti.issue_status = :istatus';
            $params[':istatus'] = $statusFilter;
        }

        $fromSql = "FROM temporary_issues ti
                    JOIN cases c ON c.case_id = ti.case_id
                    JOIN case_bundles cb ON cb.bundle_id = ti.bundle_id
                    JOIN movement_purposes mp ON mp.purpose_id = ti.purpose_id
                    LEFT JOIN courts dcrt ON dcrt.court_id = ti.destination_court_id
                    LEFT JOIN sections dsec ON dsec.section_id = ti.destination_section_id
                    LEFT JOIN section_tables dtbl ON dtbl.table_id = ti.destination_table_id
                    LEFT JOIN sections csec ON csec.section_id = cb.current_section_id
                    LEFT JOIN courts ccrt ON ccrt.court_id = csec.court_id
                    LEFT JOIN section_tables ctbl ON ctbl.table_id = cb.current_table_id
                    LEFT JOIN staff ist ON ist.staff_id = ti.issued_by_staff_id
                    WHERE " . implode(' AND ', $where);

        $cntStmt = $pdo->prepare('SELECT COUNT(*) ' . $fromSql);
        $cntStmt->execute($params);
        $total = (int) $cntStmt->fetchColumn();

        $perPage = max(5, min(100, $perPage));
        $totalPages = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($totalPages, $page));
        $offset = ($page - 1) * $perPage;

        $dataSql = "SELECT ti.*, c.permanent_case_number, c.temporary_case_number,
                           cb.bundle_reference_number, cb.current_movement_status,
                           mp.purpose_name,
                           dcrt.court_name AS dest_court_name, dsec.section_name AS dest_section_name, dtbl.table_name AS dest_table_name,
                           ccrt.court_name AS cur_court_name, csec.section_name AS cur_section_name, ctbl.table_name AS cur_table_name,
                           ist.full_name AS issued_by_name
                    $fromSql
                    ORDER BY ti.issued_at DESC, ti.temporary_issue_id DESC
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
            $r['destination_label'] = CustodyService::buildLocationLabel(
                $r['dest_court_name'] ?? null,
                (string) ($r['dest_section_name'] ?? 'External / Other'),
                $r['dest_table_name'] ?? null
            );
            $r['current_location_label'] = CustodyService::buildLocationLabel(
                $r['cur_court_name'] ?? null,
                (string) ($r['cur_section_name'] ?? 'Unassigned'),
                $r['cur_table_name'] ?? null
            );
            $r['issue_status_label'] = self::ISSUE_STATUS_LABELS[$r['issue_status']] ?? (string) $r['issue_status'];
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
     * Scoped complete Bench Clerk Case Details (A..F) without exposing raw internal DB identifiers unnecessarily.
     *
     * @param array<string, mixed> $authUser
     * @return array<string, mixed>|null
     */
    public static function getCaseDetailsForWorkspace(PDO $pdo, array $authUser, int $caseId): ?array
    {
        $viewer = self::assertAuthorizedCaseViewer($pdo, $authUser);

        $stmt = $pdo->prepare(
            "SELECT c.*, cs.status_name AS case_status_name,
                    oc.court_name AS original_court_name, cc.court_name AS responsible_court_name,
                    bsec.section_name AS responsible_bench_section_name, bsec.section_code AS responsible_bench_section_code,
                    btbl.table_name AS responsible_bench_table_name, btbl.table_code AS responsible_bench_table_code,
                    cb.bundle_id, cb.tracked_entity_id, cb.bundle_reference_number, cb.current_section_id, cb.current_table_id,
                    cb.current_movement_status, cb.last_verified_at, cb.sealing_status, cb.scrutiny_status,
                    bsr.sealed_at, seal_st.full_name AS sealed_by_name,
                    sr.verified_at AS scrutiny_verified_at, scr_st.full_name AS scrutiny_verified_by_name,
                    scr_u.username AS scrutiny_verified_by_username, sr.scrutiny_remarks,
                    cust_c.court_name AS custody_court_name, cust_s.section_name AS custody_section_name, cust_t.table_name AS custody_table_name,
                    q.qr_status AS bundle_qr_status, q.label_affixed AS bundle_label_affixed
             FROM cases c
             JOIN case_statuses cs ON cs.status_code = c.case_status_code
             JOIN courts oc ON oc.court_id = c.original_court_id
             JOIN courts cc ON cc.court_id = c.current_court_id
             JOIN case_bundles cb ON cb.case_id = c.case_id
             LEFT JOIN sections bsec ON bsec.section_id = c.responsible_bench_section_id
             LEFT JOIN section_tables btbl ON btbl.table_id = c.responsible_bench_table_id
             LEFT JOIN bundle_sealing_records bsr ON bsr.sealing_record_id = cb.latest_sealing_record_id
             LEFT JOIN staff seal_st ON seal_st.staff_id = bsr.sealed_by_staff_id
             LEFT JOIN scrutiny_records sr ON sr.scrutiny_record_id = cb.latest_scrutiny_record_id
             LEFT JOIN staff scr_st ON scr_st.staff_id = sr.verified_by_staff_id
             LEFT JOIN users scr_u ON scr_u.user_id = sr.verified_by_user_id
             LEFT JOIN sections cust_s ON cust_s.section_id = cb.current_section_id
             LEFT JOIN courts cust_c ON cust_c.court_id = cust_s.court_id
             LEFT JOIN section_tables cust_t ON cust_t.table_id = cb.current_table_id
             LEFT JOIN qr_codes q ON q.tracked_entity_id = cb.tracked_entity_id AND q.qr_status = 'ACTIVE'
             WHERE c.case_id = :cid
             LIMIT 1"
        );
        $stmt->execute([':cid' => $caseId]);
        $row = $stmt->fetch();
        if ($row === false) {
            return null;
        }

        if ($viewer['mode'] === 'COURT_ADMIN') {
            if ((int) $row['current_court_id'] !== (int) $viewer['court_id'] && (int) $row['original_court_id'] !== (int) $viewer['court_id']) {
                return null;
            }
        } elseif ($viewer['mode'] !== 'SUPER_ADMIN') {
            if ((int) ($row['responsible_bench_section_id'] ?? 0) !== (int) $viewer['section_id']) {
                return null;
            }
            if ($viewer['mode'] === 'TABLE_STAFF' && (int) ($row['responsible_bench_table_id'] ?? 0) !== (int) $viewer['table_id']) {
                return null;
            }
        }

        $bundleId = (int) $row['bundle_id'];

        $docsStmt = $pdo->prepare(
            "SELECT d.document_id, d.bundle_order_index, d.document_title, d.page_count,
                    d.physical_presence_status, d.current_movement_status, d.last_verified_at,
                    dt.type_name AS document_type_name,
                    dc.court_name AS custody_court_name, ds.section_name AS custody_section_name, dtbl.table_name AS custody_table_name,
                    dq.qr_status AS doc_qr_status
             FROM documents d
             JOIN document_types dt ON dt.document_type_id = d.document_type_id
             LEFT JOIN sections ds ON ds.section_id = d.current_section_id
             LEFT JOIN courts dc ON dc.court_id = ds.court_id
             LEFT JOIN section_tables dtbl ON dtbl.table_id = d.current_table_id
             LEFT JOIN qr_codes dq ON dq.tracked_entity_id = d.tracked_entity_id AND dq.qr_status = 'ACTIVE'
             WHERE d.bundle_id = :bid
             ORDER BY d.bundle_order_index ASC, d.document_id ASC"
        );
        $docsStmt->execute([':bid' => $bundleId]);
        $docs = $docsStmt->fetchAll();
        foreach ($docs as &$d) {
            $d['document_reference'] = QrCodeService::documentReferenceForId((int) $d['document_id']);
            $d['custody_label'] = CustodyService::buildLocationLabel(
                $d['custody_court_name'] ?? null,
                (string) ($d['custody_section_name'] ?? 'Unassigned'),
                $d['custody_table_name'] ?? null
            );
        }
        unset($d);

        $tiStmt = $pdo->prepare(
            "SELECT ti.*, mp.purpose_name,
                    dcrt.court_name AS dest_court_name, dsec.section_name AS dest_section_name, dtbl.table_name AS dest_table_name,
                    ist.full_name AS issued_by_name,
                    rsec.section_name AS resp_section_name, rtbl.table_name AS resp_table_name
             FROM temporary_issues ti
             JOIN movement_purposes mp ON mp.purpose_id = ti.purpose_id
             LEFT JOIN courts dcrt ON dcrt.court_id = ti.destination_court_id
             LEFT JOIN sections dsec ON dsec.section_id = ti.destination_section_id
             LEFT JOIN section_tables dtbl ON dtbl.table_id = ti.destination_table_id
             LEFT JOIN sections rsec ON rsec.section_id = ti.responsible_bench_section_id
             LEFT JOIN section_tables rtbl ON rtbl.table_id = ti.responsible_bench_table_id
             LEFT JOIN staff ist ON ist.staff_id = ti.issued_by_staff_id
             WHERE ti.case_id = :cid
             ORDER BY ti.issued_at DESC, ti.temporary_issue_id DESC"
        );
        $tiStmt->execute([':cid' => $caseId]);
        $tempIssues = $tiStmt->fetchAll();
        foreach ($tempIssues as &$ti) {
            $ti['destination_label'] = CustodyService::buildLocationLabel(
                $ti['dest_court_name'] ?? null,
                (string) ($ti['dest_section_name'] ?? 'External'),
                $ti['dest_table_name'] ?? null
            );
            $ti['expected_return_label'] = CustodyService::buildLocationLabel(
                (string) $row['responsible_court_name'],
                (string) ($ti['resp_section_name'] ?? ''),
                $ti['resp_table_name'] ?? null
            );
            $ti['issue_status_label'] = self::ISSUE_STATUS_LABELS[$ti['issue_status']] ?? (string) $ti['issue_status'];
        }
        unset($ti);

        $cbaStmt = $pdo->prepare(
            "SELECT cba.*, c.court_name, s.section_name, t.table_name, st.full_name AS assigned_by_name
             FROM case_bench_assignments cba
             JOIN courts c ON c.court_id = cba.court_id
             JOIN sections s ON s.section_id = cba.bench_section_id
             LEFT JOIN section_tables t ON t.table_id = cba.bench_table_id
             JOIN staff st ON st.staff_id = cba.assigned_by_staff_id
             WHERE cba.case_id = :cid
             ORDER BY cba.assigned_at DESC, cba.bench_assignment_id DESC"
        );
        $cbaStmt->execute([':cid' => $caseId]);
        $respHistory = $cbaStmt->fetchAll();

        $activeMvStmt = $pdo->prepare(
            "SELECT m.movement_status_code, m.destination_type, m.other_destination_text, m.dispatched_at,
                    dc.court_name AS dest_court_name, ds.section_name AS dest_section_name, dt.table_name AS dest_table_name
             FROM movements m
             LEFT JOIN courts dc ON dc.court_id = m.destination_court_id
             LEFT JOIN sections ds ON ds.section_id = m.destination_section_id
             LEFT JOIN section_tables dt ON dt.table_id = m.destination_table_id
             WHERE m.tracked_entity_id = :teid AND m.movement_status_code IN ('IN_TRANSIT', 'DISPATCHED_EXTERNAL')
             ORDER BY m.dispatched_at DESC
             LIMIT 1"
        );
        $activeMvStmt->execute([':teid' => (int) $row['tracked_entity_id']]);
        $activeMv = $activeMvStmt->fetch() ?: null;
        if ($activeMv !== null) {
            $activeMv['destination_label'] = $activeMv['destination_type'] === 'OTHER'
                ? WorkflowValidationService::formatOtherDestinationLabel($activeMv['other_destination_text'] ?? null)
                : CustodyService::buildLocationLabel($activeMv['dest_court_name'] ?? null, (string) ($activeMv['dest_section_name'] ?? ''), $activeMv['dest_table_name'] ?? null);
        }

        $timeline = CustodyService::getCaseMovementTimeline($pdo, $caseId);

        $row['case_type_label'] = CaseRegistrationService::SUPPORTED_CASE_TYPES[$row['case_type']] ?? (string) $row['case_type'];
        $row['custody_label'] = CustodyService::buildLocationLabel(
            $row['custody_court_name'] ?? null,
            (string) ($row['custody_section_name'] ?? 'Unassigned'),
            $row['custody_table_name'] ?? null
        );
        $row['responsible_bench_label'] = CustodyService::buildLocationLabel(
            $row['responsible_court_name'] ?? null,
            (string) ($row['responsible_bench_section_name'] ?? 'Unassigned'),
            $row['responsible_bench_table_name'] ?? null
        );
        $row['documents'] = $docs;
        $row['temporary_issues'] = $tempIssues;
        $row['responsibility_history'] = $respHistory;
        $row['active_movement'] = $activeMv;
        $row['movement_timeline'] = $timeline;
        $row['viewer_mode'] = $viewer['mode'];
        $row['can_dispatch_now'] = in_array($viewer['mode'], ['SECTION_STAFF', 'TABLE_STAFF'], true)
            && !in_array((string) $row['current_movement_status'], ['IN_TRANSIT', 'DISPATCHED_EXTERNAL'], true)
            && (int) ($row['current_section_id'] ?? 0) === (int) $viewer['section_id']
            && ($viewer['mode'] !== 'TABLE_STAFF' || (int) ($row['current_table_id'] ?? 0) === (int) $viewer['table_id']);

        return $row;
    }
}

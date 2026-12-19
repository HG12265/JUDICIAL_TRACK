<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Phase 11 Automated Verification Suite
 * Covers Court Hall Custody, Hearing Outcomes, Adjournments, Same-Day & Repeated Hearings,
 * Administrative Return vs Proceeding Separation, Authorised Final Disposal Confirmation Guards,
 * Table Staff Disposal Restriction, Post-Disposal Bench Return & Re-issue Prevention,
 * Detached Document Custody Preservation, Immutability Triggers, Idempotency, Concurrency,
 * Audit Trail, and Live HTTP RBAC / CSRF / PRG / XSS Verification.
 *
 * Usage:
 *   php tests/phase11/Phase11CourtHallTest.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden: CLI execution only.');
}

$root = dirname(__DIR__, 2);
require_once $root . '/vendor/autoload.php';
require_once $root . '/includes/bootstrap.php';
require_once $root . '/includes/auth/SessionManager.php';
require_once $root . '/includes/validation/Validator.php';
require_once $root . '/includes/services/AuditService.php';
require_once $root . '/includes/auth/AuthService.php';
require_once $root . '/includes/middleware/AccessControl.php';
require_once $root . '/includes/services/UserAdminService.php';
require_once $root . '/includes/services/DocumentIndexService.php';
require_once $root . '/includes/services/CaseRegistrationService.php';
require_once $root . '/includes/services/QrCodeService.php';
require_once $root . '/includes/services/MovementService.php';
require_once $root . '/includes/services/SealingService.php';
require_once $root . '/includes/services/ScrutinyService.php';
require_once $root . '/includes/services/BenchClerkService.php';
require_once $root . '/includes/services/CourtHallService.php';
require_once $root . '/includes/services/QrScannerService.php';
require_once $root . '/includes/workspace/WorkspaceNav.php';

final class Phase11CourtHallTestRunner
{
    private string $root;
    private int $passed = 0;
    private int $failed = 0;

    public function __construct(string $root)
    {
        $this->root = $root;
    }

    private function pass(string $label): void
    {
        echo '[PASS] ' . $label . PHP_EOL;
        $this->passed++;
    }

    private function fail(string $label, string $detail = ''): void
    {
        echo '[FAIL] ' . $label . ($detail !== '' ? ' — ' . $detail : '') . PHP_EOL;
        $this->failed++;
    }

    private function assertTrue(bool $cond, string $label, string $detail = ''): void
    {
        if ($cond) {
            $this->pass($label);
        } else {
            $this->fail($label, $detail);
        }
    }

    public function run(): int
    {
        echo '=== Phase 11 Court Hall, Hearing, Adjournment & Disposal Tests (Profile: test) ===' . PHP_EOL;

        try {
            $pdo = JudicialTrackDatabase::connect('test', $this->root);
        } catch (Throwable $e) {
            $this->fail('Phase 11 Test DB Connection', $e->getMessage());
            echo sprintf('Summary: %d passed, %d failed', $this->passed, $this->failed) . PHP_EOL;
            return 1;
        }

        $suffix = bin2hex(random_bytes(3));
        $pwd = 'Phase11Test#2026!';
        $hash = password_hash($pwd, PASSWORD_DEFAULT);
        $todayIst = CaseRegistrationService::todayKolkata();
        $nextWeekIst = (new DateTimeImmutable($todayIst, new DateTimeZone('Asia/Kolkata')))->modify('+7 days')->format('Y-m-d');
        $twoWeeksIst = (new DateTimeImmutable($todayIst, new DateTimeZone('Asia/Kolkata')))->modify('+14 days')->format('Y-m-d');
        $yesterdayIst = (new DateTimeImmutable($todayIst, new DateTimeZone('Asia/Kolkata')))->modify('-1 day')->format('Y-m-d');
        $tomorrowIst = (new DateTimeImmutable($todayIst, new DateTimeZone('Asia/Kolkata')))->modify('+1 day')->format('Y-m-d');

        $created = [
            'court_ids'   => [],
            'section_ids' => [],
            'table_ids'   => [],
            'user_ids'    => [],
        ];

        $proc = null;
        $pipes = [];

        try {
            // 1. Schema, permissions, outcomes & immutability check
            $mig20 = (int) $pdo->query("SELECT COUNT(*) FROM schema_migrations WHERE version = '020_phase11_court_hall_hearings.sql'")->fetchColumn();
            $outcomesCnt = (int) $pdo->query("SELECT COUNT(*) FROM hearing_outcomes WHERE is_active = TRUE")->fetchColumn();
            $colCnt = (int) $pdo->query(
                "SELECT COUNT(*) FROM information_schema.columns
                 WHERE table_schema = 'public' AND table_name = 'cases'
                   AND column_name IN ('latest_hearing_id', 'latest_hearing_date', 'latest_hearing_outcome_code', 'next_hearing_date', 'next_hearing_date_pending', 'is_pending_storage')"
            )->fetchColumn();
            $secHasDisp = (int) $pdo->query(
                "SELECT COUNT(*) FROM role_permissions rp
                 JOIN roles r ON r.role_id = rp.role_id
                 JOIN permissions p ON p.permission_id = rp.permission_id
                 WHERE r.role_code = 'SECTION_STAFF' AND p.permission_code = 'CASE_FINAL_DISPOSAL_CONFIRM'"
            )->fetchColumn();
            $tblHasDisp = (int) $pdo->query(
                "SELECT COUNT(*) FROM role_permissions rp
                 JOIN roles r ON r.role_id = rp.role_id
                 JOIN permissions p ON p.permission_id = rp.permission_id
                 WHERE r.role_code = 'TABLE_STAFF' AND p.permission_code = 'CASE_FINAL_DISPOSAL_CONFIRM'"
            )->fetchColumn();
            $tblHasRec = (int) $pdo->query(
                "SELECT COUNT(*) FROM role_permissions rp
                 JOIN roles r ON r.role_id = rp.role_id
                 JOIN permissions p ON p.permission_id = rp.permission_id
                 WHERE r.role_code = 'TABLE_STAFF' AND p.permission_code = 'HEARING_RECORD'"
            )->fetchColumn();

            $this->assertTrue(
                $mig20 === 1 && $outcomesCnt === 5 && $colCnt === 6 && $secHasDisp === 1 && $tblHasDisp === 0 && $tblHasRec === 1,
                'P11-Schema-01: Migration 020, 5 hearing outcomes, cases summary columns, and Section vs Table disposal permissions verified',
                "mig=$mig20 outcomes=$outcomesCnt cols=$colCnt secDisp=$secHasDisp tblDisp=$tblHasDisp tblRec=$tblHasRec"
            );

            // Create/reuse 2 isolated fixture courts (safe under MAX_COURTS=33)
            $upsertCourt = function (string $code, string $name, int $order) use ($pdo, &$created): int {
                $stmt = $pdo->prepare(
                    "INSERT INTO courts (court_code, court_name, court_category, display_order, is_active)
                     VALUES (:cc, :cn, 'CIVIL', :ord, TRUE)
                     ON CONFLICT (court_code) DO UPDATE SET court_name = EXCLUDED.court_name, is_active = TRUE
                     RETURNING court_id"
                );
                $stmt->execute([':cc' => $code, ':cn' => $name, ':ord' => $order]);
                $cid = (int) $stmt->fetchColumn();
                $created['court_ids'][] = $cid;
                $pdo->prepare('UPDATE section_tables SET is_active = FALSE WHERE court_id = :cid')->execute([':cid' => $cid]);
                $pdo->prepare('UPDATE sections SET is_active = FALSE WHERE court_id = :cid')->execute([':cid' => $cid]);
                return $cid;
            };

            $courtAId = $upsertCourt('P11-CRT-FIX-A', "P11 Test Court A $suffix", 28);
            $courtBId = $upsertCourt('P11-CRT-FIX-B', "P11 Test Court B $suffix", 29);

            $mkSection = function (?int $courtId, string $typeCode, string $code, string $name) use ($pdo, &$created): int {
                $scope = $courtId === null ? 'DISTRICT' : 'COURT';
                $stId = (int) $pdo->query("SELECT section_type_id FROM section_types WHERE type_code = " . $pdo->quote($typeCode))->fetchColumn();
                $stmt = $pdo->prepare(
                    'INSERT INTO sections (court_id, section_type_id, scope_level, section_code, section_name, is_active)
                     VALUES (:cid, :stid, :sc, :code, :name, TRUE)
                     RETURNING section_id'
                );
                $stmt->execute([':cid' => $courtId, ':stid' => $stId, ':sc' => $scope, ':code' => $code, ':name' => $name]);
                $sid = (int) $stmt->fetchColumn();
                $created['section_ids'][] = $sid;
                return $sid;
            };

            $mkTable = function (int $courtId, int $sectionId, string $code, string $name) use ($pdo, &$created): int {
                $stmt = $pdo->prepare(
                    'INSERT INTO section_tables (court_id, section_id, table_code, table_name, is_active)
                     VALUES (:cid, :sid, :code, :name, TRUE)
                     RETURNING table_id'
                );
                $stmt->execute([':cid' => $courtId, ':sid' => $sectionId, ':code' => $code, ':name' => $name]);
                $tid = (int) $stmt->fetchColumn();
                $created['table_ids'][] = $tid;
                return $tid;
            };

            $cfSecId = (int) $pdo->query("SELECT section_id FROM sections WHERE scope_level = 'DISTRICT' AND is_active = TRUE LIMIT 1")->fetchColumn();
            if ($cfSecId <= 0) {
                $cfSecId = $mkSection(null, 'COMMON_FILING', 'P11-CF-' . $suffix, 'Common Filing Section');
            }

            $sealAId = $mkSection($courtAId, 'SEALING', 'P11-SEAL-A-' . $suffix, "Sealing Section $suffix");
            $scrutAId = $mkSection($courtAId, 'SCRUTINY', 'P11-SCRUT-A-' . $suffix, "Scrutiny (Sheristadar) Section $suffix");
            $benchA1Id = $mkSection($courtAId, 'BENCH_CLERK', 'P11-BENCH-A1-' . $suffix, "Bench Clerk Section A $suffix");
            $benchT1Id = $mkTable($courtAId, $benchA1Id, 'P11-BTBL-1-' . $suffix, "Bench Desk 1 $suffix");
            $benchT2Id = $mkTable($courtAId, $benchA1Id, 'P11-BTBL-2-' . $suffix, "Bench Desk 2 $suffix");
            $hallA1Id = $mkSection($courtAId, 'COURT_HALL', 'P11-HALL-A1-' . $suffix, "Court Hall A1 $suffix");
            $hallT1Id = $mkTable($courtAId, $hallA1Id, 'P11-HTBL-1-' . $suffix, "Court Hall Desk 1 $suffix");

            $benchB1Id = $mkSection($courtBId, 'BENCH_CLERK', 'P11-BENCH-B1-' . $suffix, "Bench Clerk Section B $suffix");
            $hallB1Id = $mkSection($courtBId, 'COURT_HALL', 'P11-HALL-B1-' . $suffix, "Court Hall B1 $suffix");

            $mkUser = function (string $roleCode, ?int $cid, ?int $sid, ?int $tid, string $tag) use ($pdo, $hash, &$created): array {
                $emp = 'P11-' . strtoupper($tag) . '-' . bin2hex(random_bytes(2));
                $sStmt = $pdo->prepare(
                    'INSERT INTO staff (employee_code, full_name, designation, is_active) VALUES (:ec, :fn, :des, TRUE) RETURNING staff_id'
                );
                $sStmt->execute([':ec' => $emp, ':fn' => "P11 Staff $tag", ':des' => 'Judicial Staff']);
                $staffId = (int) $sStmt->fetchColumn();

                $uname = strtolower('p11_' . $tag . '_' . bin2hex(random_bytes(2)));
                $uStmt = $pdo->prepare(
                    "INSERT INTO users (staff_id, username, password_hash, account_status, must_change_password)
                     VALUES (:sid, :un, :ph, 'ACTIVE', FALSE) RETURNING user_id"
                );
                $uStmt->execute([':sid' => $staffId, ':un' => $uname, ':ph' => $hash]);
                $uid = (int) $uStmt->fetchColumn();
                $created['user_ids'][] = $uid;

                $roleId = (int) $pdo->query("SELECT role_id FROM roles WHERE role_code = " . $pdo->quote($roleCode))->fetchColumn();
                $scope = match ($roleCode) {
                    'COMMON_FILING_STAFF' => 'COMMON_FILING',
                    'COURT_ADMIN'         => 'COURT',
                    'SECTION_STAFF'       => 'SECTION',
                    'TABLE_STAFF'         => 'TABLE',
                    default               => 'DISTRICT',
                };
                $pdo->prepare(
                    'INSERT INTO user_assignments (user_id, role_id, assignment_scope, court_id, section_id, table_id, is_active, is_primary, assigned_by)
                     VALUES (:uid, :rid, :sc, :cid, :sid, :tid, TRUE, TRUE, :ab)'
                )->execute([':uid' => $uid, ':rid' => $roleId, ':sc' => $scope, ':cid' => $cid, ':sid' => $sid, ':tid' => $tid, ':ab' => $uid]);

                $_SESSION = [];
                AuthService::authenticate($pdo, $uname, 'Phase11Test#2026!', '127.0.0.1', 'PHP-Test');
                $resolved = AuthService::resolveAuthenticatedUser($pdo);
                return $resolved;
            };

            $cfUser = $mkUser('COMMON_FILING_STAFF', null, $cfSecId, null, 'cf');
            $sealAUser = $mkUser('SECTION_STAFF', $courtAId, $sealAId, null, 'seala');
            $scrutAUser = $mkUser('SECTION_STAFF', $courtAId, $scrutAId, null, 'scruta');
            $benchA1User = $mkUser('SECTION_STAFF', $courtAId, $benchA1Id, null, 'bencha1');
            $benchT1User = $mkUser('TABLE_STAFF', $courtAId, $benchA1Id, $benchT1Id, 'bencht1');
            $benchT2User = $mkUser('TABLE_STAFF', $courtAId, $benchA1Id, $benchT2Id, 'bencht2');
            $hallA1User = $mkUser('SECTION_STAFF', $courtAId, $hallA1Id, null, 'halla1');
            $hallT1User = $mkUser('TABLE_STAFF', $courtAId, $hallA1Id, $hallT1Id, 'hallt1');
            $benchB1User = $mkUser('SECTION_STAFF', $courtBId, $benchB1Id, null, 'benchb1');
            $hallB1User = $mkUser('SECTION_STAFF', $courtBId, $hallB1Id, null, 'hallb1');

            $docTypeId = (int) $pdo->query("SELECT document_type_id FROM document_types WHERE is_active = TRUE ORDER BY document_type_id ASC LIMIT 1")->fetchColumn();

            $prepareBenchCase = function (string $permNo, array $benchActor, ?int $targetTableId = null) use (
                $pdo, $cfUser, $cfSecId, $sealAUser, $scrutAUser, $courtAId, $sealAId, $scrutAId, $benchA1Id, $docTypeId, $todayIst, $suffix
            ): array {
                $tempNo = 'P11-TMP-' . $suffix . '-' . bin2hex(random_bytes(2));
                $reg = CaseRegistrationService::registerCase($pdo, $cfUser, [
                    'temporary_case_number'       => $tempNo,
                    'case_type'                   => 'CIVIL',
                    'case_title'                  => 'P11 Case ' . $permNo,
                    'filing_date'                 => $todayIst,
                    'court_id'                    => $courtAId,
                    'intended_sealing_section_id' => $sealAId,
                    'submission_token'            => bin2hex(random_bytes(16)),
                ], [
                    ['document_type_id' => $docTypeId, 'document_title' => 'Plaint Petition', 'page_count' => 8, 'bundle_order_index' => 1],
                    ['document_type_id' => $docTypeId, 'document_title' => 'Vakalatnama', 'page_count' => 2, 'bundle_order_index' => 2],
                ], '127.0.0.1');

                $caseId = (int) $reg['case_id'];
                $bundleId = (int) $reg['bundle_id'];
                $qr = QrCodeService::getCaseQrSummary($pdo, $cfSecId, $caseId);
                $bTok = (string) $qr['bundle_qr']['qr_token'];
                $dTok1 = (string) $qr['document_qrs'][0]['qr_token'];
                $dTok2 = (string) $qr['document_qrs'][1]['qr_token'];

                MovementService::dispatchByQrToken($pdo, $cfUser, [
                    'qr_token' => $bTok, 'destination_type' => 'INTERNAL',
                    'destination_court_id' => $courtAId, 'destination_section_id' => $sealAId,
                ], '127.0.0.1');
                MovementService::acknowledgeReceiptByQrToken($pdo, $sealAUser, ['qr_token' => $bTok], '127.0.0.1');
                SealingService::confirmBundleSealing($pdo, $sealAUser, $bundleId, 'Sealed', '127.0.0.1');

                MovementService::dispatchByQrToken($pdo, $sealAUser, [
                    'qr_token' => $bTok, 'destination_type' => 'INTERNAL',
                    'destination_court_id' => $courtAId, 'destination_section_id' => $scrutAId,
                ], '127.0.0.1');
                MovementService::acknowledgeReceiptByQrToken($pdo, $scrutAUser, ['qr_token' => $bTok], '127.0.0.1');
                $det = ScrutinyService::getPendingScrutinyBundleDetails($pdo, $scrutAUser, $bundleId, false);
                ScrutinyService::verifyAndAssignPermanentNumber($pdo, $scrutAUser, $bundleId, [
                    'permanent_case_number' => $permNo,
                    'scrutiny_remarks'      => 'All 2 docs verified.',
                    'verified_document_ids' => array_map(static fn (array $d): int => (int) $d['document_id'], $det['documents']),
                    'index_version_id'      => (int) $det['active_index']['index_version_id'],
                ], '127.0.0.1');

                MovementService::dispatchByQrToken($pdo, $scrutAUser, [
                    'qr_token' => $bTok, 'destination_type' => 'INTERNAL',
                    'destination_court_id' => $courtAId, 'destination_section_id' => $benchA1Id,
                    'destination_table_id' => $targetTableId,
                ], '127.0.0.1');
                MovementService::acknowledgeReceiptByQrToken($pdo, $benchActor, ['qr_token' => $bTok], '127.0.0.1');

                return [
                    'case_id'    => $caseId,
                    'bundle_id'  => $bundleId,
                    'bundle_tok' => $bTok,
                    'doc_tok_1'  => $dTok1,
                    'doc_tok_2'  => $dTok2,
                    'perm_no'    => $permNo,
                    'temp_no'    => $tempNo,
                ];
            };

            $c1 = $prepareBenchCase("P11-OS-101/$suffix", $benchA1User);
            $c2 = $prepareBenchCase("P11-OS-102/$suffix", $benchT1User, $benchT1Id);
            $c3 = $prepareBenchCase("P11-OS-103/$suffix", $benchA1User);
            $cConc = $prepareBenchCase("P11-OS-104/$suffix", $benchA1User);

            // 2. Non-Court-Hall & wrong scope denied
            $deniedNonHall = false;
            try {
                CourtHallService::assertCourtHallActor($pdo, $benchA1User, 'HEARING_RECORD', '127.0.0.1');
            } catch (RuntimeException $e) {
                $deniedNonHall = true;
            }
            $deniedBeforeRecv = false;
            try {
                CourtHallService::recordHearingOutcome($pdo, $hallA1User, $c1['bundle_id'], [
                    'actual_hearing_date' => $todayIst,
                    'outcome_code'        => 'ADJOURNED',
                    'next_date_pending'   => '1',
                ], '127.0.0.1');
            } catch (RuntimeException $e) {
                $deniedBeforeRecv = true;
            }
            $this->assertTrue(
                $deniedNonHall && $deniedBeforeRecv,
                'P11-Auth-01: Non-Court-Hall user & unreceived bundle rejected before hearing recording'
            );

            // 3. Bench Clerk dispatches c1 to Court Hall -> Court Hall receives
            MovementService::dispatchByQrToken($pdo, $benchA1User, [
                'qr_token' => $c1['bundle_tok'], 'destination_type' => 'INTERNAL',
                'destination_court_id' => $courtAId, 'destination_section_id' => $hallA1Id,
                'remarks' => 'For first hearing sitting',
            ], '127.0.0.1');

            // Cross-court hall receipt rejected
            $crossCourtDenied = false;
            try {
                MovementService::acknowledgeReceiptByQrToken($pdo, $hallB1User, ['qr_token' => $c1['bundle_tok']], '127.0.0.1');
            } catch (RuntimeException $e) {
                $crossCourtDenied = true;
            }
            $recHall1 = MovementService::acknowledgeReceiptByQrToken($pdo, $hallA1User, ['qr_token' => $c1['bundle_tok']], '127.0.0.1');
            $hCntAfterRecv = (int) $pdo->query("SELECT COUNT(*) FROM case_hearings WHERE case_id = {$c1['case_id']}")->fetchColumn();
            $hallStats0 = CourtHallService::getCourtHallDashboardStats($pdo, $hallA1User);

            $this->assertTrue(
                $crossCourtDenied && $recHall1['receipt_id'] > 0 && $hCntAfterRecv === 0 && $hallStats0['custody_count'] >= 1,
                'P11-Workflow-01: Court Hall receipt updates physical custody without creating a synthetic hearing record',
                "cross=$crossCourtDenied hCnt=$hCntAfterRecv"
            );

            // 4. Hearing validation checks
            $errFuture = false;
            $errPreFiling = false;
            $errAdjNoNext = false;
            $errNextBeforeAct = false;
            try {
                CourtHallService::recordHearingOutcome($pdo, $hallA1User, $c1['bundle_id'], [
                    'actual_hearing_date' => $tomorrowIst, 'outcome_code' => 'ADJOURNED', 'next_date_pending' => '1',
                ]);
            } catch (InvalidArgumentException $e) {
                $errFuture = true;
            }
            try {
                CourtHallService::recordHearingOutcome($pdo, $hallA1User, $c1['bundle_id'], [
                    'actual_hearing_date' => $yesterdayIst, 'outcome_code' => 'ADJOURNED', 'next_date_pending' => '1',
                ]);
            } catch (InvalidArgumentException $e) {
                $errPreFiling = true;
            }
            try {
                CourtHallService::recordHearingOutcome($pdo, $hallA1User, $c1['bundle_id'], [
                    'actual_hearing_date' => $todayIst, 'outcome_code' => 'ADJOURNED',
                ]);
            } catch (InvalidArgumentException $e) {
                $errAdjNoNext = true;
            }
            try {
                CourtHallService::recordHearingOutcome($pdo, $hallA1User, $c1['bundle_id'], [
                    'actual_hearing_date' => $todayIst, 'outcome_code' => 'ADJOURNED', 'next_hearing_date' => $yesterdayIst,
                ]);
            } catch (InvalidArgumentException $e) {
                $errNextBeforeAct = true;
            }
            $this->assertTrue(
                $errFuture && $errPreFiling && $errAdjNoNext && $errNextBeforeAct,
                'P11-Hear-01: Future date, pre-filing date, adjournment without next/pending, and next < actual date rejected'
            );

            // 5. Record Adjournment #1 + Idempotency replay check + Immutability trigger check
            $subTok1 = bin2hex(random_bytes(16));
            $h1 = CourtHallService::recordHearingOutcome($pdo, $hallA1User, $c1['bundle_id'], [
                'submission_token'    => $subTok1,
                'actual_hearing_date' => $todayIst,
                'outcome_code'        => 'ADJOURNED',
                'next_hearing_date'   => $nextWeekIst,
                'order_reference'     => 'ORD-11/2026',
                'remarks'             => 'Posted for counter & framing issues',
            ], '127.0.0.1');

            $h1Replay = CourtHallService::recordHearingOutcome($pdo, $hallA1User, $c1['bundle_id'], [
                'submission_token'    => $subTok1,
                'actual_hearing_date' => $todayIst,
                'outcome_code'        => 'ADJOURNED',
                'next_hearing_date'   => $nextWeekIst,
            ], '127.0.0.1');

            $c1Row = $pdo->query("SELECT case_status_code, latest_hearing_outcome_code, next_hearing_date, is_pending_storage, permanent_case_number, responsible_bench_section_id FROM cases WHERE case_id = {$c1['case_id']}")->fetch();
            $cb1Row = $pdo->query("SELECT current_section_id FROM case_bundles WHERE bundle_id = {$c1['bundle_id']}")->fetch();

            $updBlocked = false;
            $delBlocked = false;
            try {
                $pdo->exec("UPDATE case_hearings SET proceeding_remarks = 'Tampered' WHERE hearing_id = {$h1['hearing_id']}");
            } catch (PDOException $e) {
                $updBlocked = true;
            }
            try {
                $pdo->exec("DELETE FROM case_hearings WHERE hearing_id = {$h1['hearing_id']}");
            } catch (PDOException $e) {
                $delBlocked = true;
            }

            $this->assertTrue(
                $h1['hearing_sequence'] === 1
                && !empty($h1Replay['idempotent_replay'])
                && $h1Replay['hearing_id'] === $h1['hearing_id']
                && $c1Row['latest_hearing_outcome_code'] === 'ADJOURNED'
                && $c1Row['next_hearing_date'] === $nextWeekIst
                && $c1Row['case_status_code'] === 'ACTIVE_PENDING'
                && (int) $cb1Row['current_section_id'] === $hallA1Id
                && $updBlocked && $delBlocked,
                'P11-Hear-02: Adjournment recorded, idempotent replay safe, custody preserved in Court Hall, and PostgreSQL immutability trigger enforces append-only'
            );

            // 6. Court Hall returns c1 -> wrong Bench Clerk rejected -> concerned Bench Clerk receives
            $scanPreRet = QrScannerService::resolveScannedQr($pdo, $hallA1User, $c1['bundle_tok'], 'dispatch', '127.0.0.1');
            $wrongBenchRetDenied = false;
            try {
                MovementService::dispatchByQrToken($pdo, $hallA1User, [
                    'qr_token' => $c1['bundle_tok'], 'destination_type' => 'INTERNAL',
                    'destination_court_id' => $courtBId, 'destination_section_id' => $benchB1Id,
                ], '127.0.0.1');
            } catch (RuntimeException $e) {
                $wrongBenchRetDenied = true;
            }

            MovementService::dispatchByQrToken($pdo, $hallA1User, [
                'qr_token' => $c1['bundle_tok'], 'destination_type' => 'INTERNAL',
                'destination_court_id' => $courtAId, 'destination_section_id' => $benchA1Id,
            ], '127.0.0.1');
            MovementService::acknowledgeReceiptByQrToken($pdo, $benchA1User, ['qr_token' => $c1['bundle_tok']], '127.0.0.1');
            $c1Cust = (int) $pdo->query("SELECT current_section_id FROM case_bundles WHERE bundle_id = {$c1['bundle_id']}")->fetchColumn();

            $this->assertTrue(
                ($scanPreRet['item']['current_visit_hearing_outcome_name'] ?? '') === 'Adjourned'
                && $wrongBenchRetDenied
                && $c1Cust === $benchA1Id,
                'P11-Hear-03: QR return surfaces visit hearing outcome, blocks wrong Bench Clerk, and restores concerned Bench Clerk custody'
            );

            // 7. Cycle #2 (same-day second hearing FURTHER_PROCEEDINGS_PENDING) + Cycle #3 (JUDGMENT_RESERVED non-disposal)
            MovementService::dispatchByQrToken($pdo, $benchA1User, [
                'qr_token' => $c1['bundle_tok'], 'destination_type' => 'INTERNAL',
                'destination_court_id' => $courtAId, 'destination_section_id' => $hallA1Id,
            ], '127.0.0.1');
            MovementService::acknowledgeReceiptByQrToken($pdo, $hallA1User, ['qr_token' => $c1['bundle_tok']], '127.0.0.1');
            $h2 = CourtHallService::recordHearingOutcome($pdo, $hallA1User, $c1['bundle_id'], [
                'actual_hearing_date' => $todayIst,
                'outcome_code'        => 'FURTHER_PROCEEDINGS_PENDING',
                'next_hearing_date'   => $twoWeeksIst,
                'remarks'             => 'Same-day recall arguments heard',
            ], '127.0.0.1');
            MovementService::dispatchByQrToken($pdo, $hallA1User, [
                'qr_token' => $c1['bundle_tok'], 'destination_type' => 'INTERNAL',
                'destination_court_id' => $courtAId, 'destination_section_id' => $benchA1Id,
            ], '127.0.0.1');
            MovementService::acknowledgeReceiptByQrToken($pdo, $benchA1User, ['qr_token' => $c1['bundle_tok']], '127.0.0.1');

            MovementService::dispatchByQrToken($pdo, $benchA1User, [
                'qr_token' => $c1['bundle_tok'], 'destination_type' => 'INTERNAL',
                'destination_court_id' => $courtAId, 'destination_section_id' => $hallA1Id,
            ], '127.0.0.1');
            MovementService::acknowledgeReceiptByQrToken($pdo, $hallA1User, ['qr_token' => $c1['bundle_tok']], '127.0.0.1');
            $h3 = CourtHallService::recordHearingOutcome($pdo, $hallA1User, $c1['bundle_id'], [
                'actual_hearing_date' => $todayIst,
                'outcome_code'        => 'JUDGMENT_RESERVED',
                'next_date_pending'   => '1',
                'order_reference'     => 'ARG-CLOSED-2026',
                'remarks'             => 'Arguments closed; judgment reserved',
            ], '127.0.0.1');

            $c1AfterRes = $pdo->query("SELECT case_status_code, is_pending_storage FROM cases WHERE case_id = {$c1['case_id']}")->fetch();
            $this->assertTrue(
                $h2['hearing_sequence'] === 2
                && $h3['hearing_sequence'] === 3
                && $c1AfterRes['case_status_code'] === 'ACTIVE_PENDING'
                && empty($c1AfterRes['is_pending_storage']),
                'P11-Repeat-01: Same-day multiple hearings increment sequence safely and JUDGMENT_RESERVED never auto-disposes'
            );

            // 8. Administrative return without hearing AND detached doc preservation on c2 (Desk 1 + Court Hall Table 1)
            MovementService::dispatchByQrToken($pdo, $benchT1User, [
                'qr_token' => $c2['doc_tok_2'], 'destination_type' => 'OTHER',
                'other_destination_text' => 'External Photocopy Verification',
            ], '127.0.0.1');

            MovementService::dispatchByQrToken($pdo, $benchT1User, [
                'qr_token' => $c2['bundle_tok'], 'destination_type' => 'INTERNAL',
                'destination_court_id' => $courtAId, 'destination_section_id' => $hallA1Id,
                'destination_table_id' => $hallT1Id,
            ], '127.0.0.1');
            MovementService::acknowledgeReceiptByQrToken($pdo, $hallT1User, ['qr_token' => $c2['bundle_tok']], '127.0.0.1');

            $scanNoHearing = QrScannerService::resolveScannedQr($pdo, $hallT1User, $c2['bundle_tok'], 'dispatch', '127.0.0.1');
            // Administrative return WITHOUT recording a hearing
            MovementService::dispatchByQrToken($pdo, $hallT1User, [
                'qr_token' => $c2['bundle_tok'], 'destination_type' => 'INTERNAL',
                'destination_court_id' => $courtAId, 'destination_section_id' => $benchA1Id,
                'destination_table_id' => $benchT1Id,
            ], '127.0.0.1');
            // Wrong Bench table receipt denied, correct Bench table receipt succeeds
            $wrongBenchTblDenied = false;
            try {
                MovementService::acknowledgeReceiptByQrToken($pdo, $benchT2User, ['qr_token' => $c2['bundle_tok']], '127.0.0.1');
            } catch (RuntimeException $e) {
                $wrongBenchTblDenied = true;
            }
            MovementService::acknowledgeReceiptByQrToken($pdo, $benchT1User, ['qr_token' => $c2['bundle_tok']], '127.0.0.1');
            $c2HearCnt = (int) $pdo->query("SELECT COUNT(*) FROM case_hearings WHERE case_id = {$c2['case_id']}")->fetchColumn();
            $doc2Row = $pdo->query("SELECT current_movement_status, physical_presence_status FROM documents WHERE case_id = {$c2['case_id']} ORDER BY bundle_order_index ASC LIMIT 1 OFFSET 1")->fetch();

            $this->assertTrue(
                empty($scanNoHearing['item']['current_visit_hearing_outcome_name'])
                && $wrongBenchTblDenied
                && $c2HearCnt === 0
                && $doc2Row['current_movement_status'] === 'DISPATCHED_EXTERNAL',
                'P11-AdminRet-01: Administrative return succeeds without synthetic hearing; wrong Bench desk blocked; detached doc status preserved'
            );

            // 9. Table Staff & unconfirmed FINAL_DISPOSAL guards + Authorised FINAL_DISPOSAL confirmation
            MovementService::dispatchByQrToken($pdo, $benchT1User, [
                'qr_token' => $c2['bundle_tok'], 'destination_type' => 'INTERNAL',
                'destination_court_id' => $courtAId, 'destination_section_id' => $hallA1Id,
                'destination_table_id' => $hallT1Id,
            ], '127.0.0.1');
            MovementService::acknowledgeReceiptByQrToken($pdo, $hallT1User, ['qr_token' => $c2['bundle_tok']], '127.0.0.1');

            $tblDispDenied = false;
            try {
                CourtHallService::recordHearingOutcome($pdo, $hallT1User, $c2['bundle_id'], [
                    'actual_hearing_date'     => $todayIst,
                    'outcome_code'            => 'FINAL_DISPOSAL',
                    'order_reference'         => 'DECREE-01',
                    'confirm_final_disposal'  => '1',
                    'confirmed_disposal_date' => $todayIst,
                ], '127.0.0.1');
            } catch (RuntimeException $e) {
                $tblDispDenied = true;
            }
            // Table staff records RETURNED_WITHOUT_HEARING validly
            CourtHallService::recordHearingOutcome($pdo, $hallT1User, $c2['bundle_id'], [
                'actual_hearing_date' => $todayIst,
                'outcome_code'        => 'RETURNED_WITHOUT_HEARING',
                'remarks'             => 'Judicial officer on leave',
            ], '127.0.0.1');
            $c2AfterRetWo = $pdo->query("SELECT case_status_code, latest_hearing_outcome_code FROM cases WHERE case_id = {$c2['case_id']}")->fetch();

            // Section Staff on c1 tries unconfirmed FINAL_DISPOSAL and missing order_reference
            $unconfDenied = false;
            try {
                CourtHallService::recordHearingOutcome($pdo, $hallA1User, $c1['bundle_id'], [
                    'actual_hearing_date' => $todayIst,
                    'outcome_code'        => 'FINAL_DISPOSAL',
                    'order_reference'     => 'DECREE-101',
                ], '127.0.0.1');
            } catch (RuntimeException $e) {
                $unconfDenied = true;
            }
            $noRefDenied = false;
            try {
                CourtHallService::recordHearingOutcome($pdo, $hallA1User, $c1['bundle_id'], [
                    'actual_hearing_date'    => $todayIst,
                    'outcome_code'           => 'FINAL_DISPOSAL',
                    'confirm_final_disposal' => '1',
                ], '127.0.0.1');
            } catch (InvalidArgumentException $e) {
                $noRefDenied = true;
            }

            // Valid authorised FINAL_DISPOSAL by Section Staff on c1
            $h4Disp = CourtHallService::recordHearingOutcome($pdo, $hallA1User, $c1['bundle_id'], [
                'actual_hearing_date'     => $todayIst,
                'outcome_code'            => 'FINAL_DISPOSAL',
                'order_reference'         => 'JUDG-OS101-2026',
                'remarks'                 => 'Suit decreed with costs',
                'confirm_final_disposal'  => '1',
                'confirmed_disposal_date' => $todayIst,
            ], '127.0.0.1');

            $dupDispDenied = false;
            try {
                CourtHallService::recordHearingOutcome($pdo, $hallA1User, $c1['bundle_id'], [
                    'actual_hearing_date'     => $todayIst,
                    'outcome_code'            => 'FINAL_DISPOSAL',
                    'order_reference'         => 'JUDG-DUP',
                    'confirm_final_disposal'  => '1',
                    'confirmed_disposal_date' => $todayIst,
                ], '127.0.0.1');
            } catch (RuntimeException $e) {
                $dupDispDenied = true;
            }

            $c1Disposed = $pdo->query("SELECT case_status_code, disposal_date, is_pending_storage, next_hearing_date FROM cases WHERE case_id = {$c1['case_id']}")->fetch();
            // Return disposed c1 back to Bench Clerk -> Bench Clerk receives -> cannot re-issue to Court Hall
            MovementService::dispatchByQrToken($pdo, $hallA1User, [
                'qr_token' => $c1['bundle_tok'], 'destination_type' => 'INTERNAL',
                'destination_court_id' => $courtAId, 'destination_section_id' => $benchA1Id,
            ], '127.0.0.1');
            MovementService::acknowledgeReceiptByQrToken($pdo, $benchA1User, ['qr_token' => $c1['bundle_tok']], '127.0.0.1');

            $reissueDispBlocked = false;
            try {
                MovementService::dispatchByQrToken($pdo, $benchA1User, [
                    'qr_token' => $c1['bundle_tok'], 'destination_type' => 'INTERNAL',
                    'destination_court_id' => $courtAId, 'destination_section_id' => $hallA1Id,
                ], '127.0.0.1');
            } catch (RuntimeException $e) {
                $reissueDispBlocked = true;
            }

            $this->assertTrue(
                $tblDispDenied
                && $c2AfterRetWo['case_status_code'] === 'ACTIVE_PENDING'
                && $c2AfterRetWo['latest_hearing_outcome_code'] === 'RETURNED_WITHOUT_HEARING'
                && $unconfDenied && $noRefDenied
                && !empty($h4Disp['is_disposal_confirmed'])
                && $dupDispDenied
                && $c1Disposed['case_status_code'] === 'DISPOSED'
                && !empty($c1Disposed['is_pending_storage'])
                && $c1Disposed['next_hearing_date'] === null
                && $reissueDispBlocked,
                'P11-Disp-01: Table staff disposal blocked, unconfirmed/missing-ref/duplicate disposals blocked, authorised disposal marks Pending Storage, and post-disposal Court Hall re-issue blocked'
            );

            // 10. Concurrent hearing recording race via proc_open on cConc
            MovementService::dispatchByQrToken($pdo, $benchA1User, [
                'qr_token' => $cConc['bundle_tok'], 'destination_type' => 'INTERNAL',
                'destination_court_id' => $courtAId, 'destination_section_id' => $hallA1Id,
            ], '127.0.0.1');
            MovementService::acknowledgeReceiptByQrToken($pdo, $hallA1User, ['qr_token' => $cConc['bundle_tok']], '127.0.0.1');

            $saf = tempnam(sys_get_temp_dir(), 'p11a_');
            $r1 = tempnam(sys_get_temp_dir(), 'p11r1_');
            $r2 = tempnam(sys_get_temp_dir(), 'p11r2_');
            @unlink($r1); @unlink($r2);
            $goFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'p11_go_' . $suffix;
            @unlink($goFile);
            file_put_contents($saf, json_encode($hallA1User));
            $worker = tempnam(sys_get_temp_dir(), 'p11w_');
            file_put_contents($worker, <<<'PHP'
<?php
$root = $argv[1]; $bid = (int) $argv[2]; $today = $argv[3]; $next = $argv[4];
$af = $argv[5]; $rf = $argv[6]; $gf = $argv[7]; $tok = $argv[8];
require_once $root . '/includes/bootstrap.php';
require_once $root . '/includes/auth/SessionManager.php';
require_once $root . '/includes/validation/Validator.php';
require_once $root . '/includes/services/AuditService.php';
require_once $root . '/includes/auth/AuthService.php';
require_once $root . '/includes/services/CourtHallService.php';
$pdo = JudicialTrackDatabase::connect('test', $root);
$auth = json_decode((string) file_get_contents($af), true);
file_put_contents($rf, '1');
$dl = microtime(true) + 5.0;
while (!file_exists($gf) && microtime(true) < $dl) { usleep(5000); }
try {
    $res = CourtHallService::recordHearingOutcome($pdo, $auth, $bid, [
        'submission_token' => $tok, 'actual_hearing_date' => $today,
        'outcome_code' => 'ADJOURNED', 'next_hearing_date' => $next, 'remarks' => 'Concurrent test',
    ], '127.0.0.1');
    echo 'OK:' . $res['hearing_sequence'];
} catch (Throwable $e) {
    echo 'ERR:' . $e->getMessage();
}
PHP);
            $p1 = $p2 = [];
            $w1 = proc_open([PHP_BINARY, $worker, $this->root, (string) $cConc['bundle_id'], $todayIst, $nextWeekIst, $saf, $r1, $goFile, bin2hex(random_bytes(16))], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $p1);
            $w2 = proc_open([PHP_BINARY, $worker, $this->root, (string) $cConc['bundle_id'], $todayIst, $twoWeeksIst, $saf, $r2, $goFile, bin2hex(random_bytes(16))], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $p2);
            $dl = microtime(true) + 5.0;
            while ((!file_exists($r1) || !file_exists($r2)) && microtime(true) < $dl) { usleep(10000); }
            file_put_contents($goFile, 'go');
            $o1 = stream_get_contents($p1[1]);
            $o2 = stream_get_contents($p2[1]);
            foreach ([$p1, $p2] as $ps) {
                foreach ($ps as $pp) {
                    if (is_resource($pp)) {
                        fclose($pp);
                    }
                }
            }
            proc_close($w1);
            proc_close($w2);
            @unlink($goFile); @unlink($r1); @unlink($r2); @unlink($saf); @unlink($worker);

            $concSeqs = $pdo->query("SELECT hearing_sequence FROM case_hearings WHERE case_id = {$cConc['case_id']} ORDER BY hearing_sequence ASC")->fetchAll(PDO::FETCH_COLUMN);
            $this->assertTrue(
                str_starts_with($o1, 'OK:') && str_starts_with($o2, 'OK:') && count($concSeqs) === 2 && (int) $concSeqs[0] === 1 && (int) $concSeqs[1] === 2,
                'P11-Conc-01: Concurrent Court Hall hearing submissions serialize safely into unique sequential entries #1 and #2',
                "o1=$o1 o2=$o2 seqs=" . implode(',', $concSeqs)
            );

            // 11. Audit trail & permanent invariants
            $auditActions = array_unique($pdo->query(
                "SELECT action_type FROM audit_logs
                 WHERE action_type IN (
                    'HEARING_RECORDED',
                    'HEARING_ADJOURNED',
                    'NEXT_HEARING_DATE_RECORDED',
                    'FINAL_DISPOSAL_CONFIRMED',
                    'UNAUTHORISED_HEARING_ACTION_DENIED',
                    'COURT_HALL_RETURN_DISPATCHED',
                    'COURT_HALL_RETURN_RECEIVED'
                 ) AND occurred_at >= NOW() - INTERVAL '5 minutes'"
            )->fetchAll(PDO::FETCH_COLUMN));
            $uqAssign = (int) $pdo->query("SELECT COUNT(*) FROM pg_indexes WHERE indexname = 'uq_user_assignments_one_active_per_user'")->fetchColumn();
            $uqBundle = (int) $pdo->query("SELECT COUNT(*) FROM pg_constraint WHERE conname = 'uq_case_bundles_one_bundle_per_case'")->fetchColumn();
            $this->assertTrue(
                count($auditActions) === 7 && $uqAssign === 1 && $uqBundle === 1,
                'P11-AuditInv-01: All 7 Phase 11 audit event types logged and single-role/single-bundle invariants intact',
                'audits=' . implode(',', $auditActions)
            );

            // 12. Live HTTP Server Tests (Port 8028, Profile: test)
            MovementService::dispatchByQrToken($pdo, $benchA1User, [
                'qr_token' => $c3['bundle_tok'], 'destination_type' => 'INTERNAL',
                'destination_court_id' => $courtAId, 'destination_section_id' => $hallA1Id,
            ], '127.0.0.1');
            MovementService::acknowledgeReceiptByQrToken($pdo, $hallA1User, ['qr_token' => $c3['bundle_tok']], '127.0.0.1');

            $port = 8028;
            $base = 'http://127.0.0.1:' . $port;
            $env = getenv();
            $env['JUDICIAL_TRACK_DB_PROFILE'] = 'test';
            $proc = proc_open(sprintf('php -S 127.0.0.1:%d router.php', $port), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->root, $env);
            usleep(600000);

            $login = function (string $uname) use ($base, $pwd): array {
                $g = $this->httpRequest('GET', $base . '/login.php');
                $csrf = $this->extractCsrf($g['body']);
                $p = $this->httpRequest('POST', $base . '/login.php', [
                    'csrf_token' => $csrf, 'username' => $uname, 'password' => $pwd,
                ], $g['cookie']);
                return ['cookie' => $p['cookie'] !== '' ? $p['cookie'] : $g['cookie'], 'resp' => $p];
            };

            $unauth = $this->httpRequest('GET', $base . '/hall/custody.php');
            $this->assertTrue(
                $unauth['status'] === 302 && str_contains($unauth['location'], '/login.php'),
                'P11-HTTP-01: Unauthenticated /hall/custody.php redirects to /login.php'
            );

            $benchSess = $login($benchA1User['username']);
            $scrutSess = $login($scrutAUser['username']);
            $hallB1Sess = $login($hallB1User['username']);
            $rScrutCust = $this->httpRequest('GET', $base . '/hall/custody.php', null, $scrutSess['cookie']);
            $rBenchRec = $this->httpRequest('GET', $base . '/hall/record.php?bundle_id=' . $c3['bundle_id'], null, $benchSess['cookie']);
            $rScrutHear = $this->httpRequest('GET', $base . '/hall/hearings.php', null, $scrutSess['cookie']);
            $rHallBRec = $this->httpRequest('GET', $base . '/hall/record.php?bundle_id=' . $c3['bundle_id'], null, $hallB1Sess['cookie']);
            $this->assertTrue(
                $rScrutCust['status'] === 403
                && $rBenchRec['status'] === 403
                && $rScrutHear['status'] === 403
                && $rHallBRec['status'] === 302,
                'P11-HTTP-02: Non-Court-Hall roles receive HTTP 403 and wrong-court Hall redirects safely without exposing bundle',
                sprintf('sCust=%d bRec=%d sHear=%d hallB=%d/%s', $rScrutCust['status'], $rBenchRec['status'], $rScrutHear['status'], $rHallBRec['status'], $rHallBRec['location'])
            );

            $hallSess = $login($hallA1User['username']);
            $hallTSess = $login($hallT1User['username']);
            $hallDash = $this->httpRequest('GET', $base . '/section/dashboard.php', null, $hallSess['cookie']);
            $hallTDash = $this->httpRequest('GET', $base . '/table/dashboard.php', null, $hallTSess['cookie']);
            $hallCust = $this->httpRequest('GET', $base . '/hall/custody.php', null, $hallSess['cookie']);
            $recGet = $this->httpRequest('GET', $base . '/hall/record.php?bundle_id=' . $c3['bundle_id'], null, $hallSess['cookie']);

            $recCsrf = $this->extractCsrf($recGet['body']);
            $recSubTok = $this->extractHiddenInput($recGet['body'], 'submission_token');
            $xssOrd = '<script>alert(1)</script>';
            $recPost = $this->httpRequest('POST', $base . '/hall/record.php?bundle_id=' . $c3['bundle_id'], [
                'csrf_token'          => $recCsrf,
                'bundle_id'           => $c3['bundle_id'],
                'submission_token'    => $recSubTok,
                'actual_hearing_date' => $todayIst,
                'outcome_code'        => 'ADJOURNED',
                'next_hearing_date'   => $nextWeekIst,
                'order_reference'     => $xssOrd,
                'remarks'             => 'Posted cleanly <b>notice</b>',
            ], $hallSess['cookie']);

            $hearHttp = $this->httpRequest('GET', $base . '/hall/hearings.php', null, $hallSess['cookie']);
            $histHttp = $this->httpRequest('GET', $base . '/hall/history.php', null, $hallSess['cookie']);
            $benchCasesDisp = $this->httpRequest('GET', $base . '/bench/cases.php?case_status=DISPOSED', null, $benchSess['cookie']);
            $benchViewDisp = $this->httpRequest('GET', $base . '/bench/view.php?id=' . $c1['case_id'], null, $benchSess['cookie']);

            $this->assertTrue(
                $hallDash['status'] === 200 && str_contains($hallDash['body'], 'Cases in Court Hall Custody') && str_contains($hallDash['body'], 'Bundles Ready for Return')
                && $hallTDash['status'] === 200 && str_contains($hallTDash['body'], 'Cases in Court Hall Custody')
                && $hallCust['status'] === 200 && str_contains($hallCust['body'], $c3['perm_no'])
                && $recGet['status'] === 200 && str_contains($recGet['body'], 'Record Court Hall Hearing Outcome')
                && $recPost['status'] === 302 && str_contains($recPost['location'], '/hall/record.php?bundle_id=' . $c3['bundle_id'])
                && $hearHttp['status'] === 200 && str_contains($hearHttp['body'], $c3['perm_no'])
                && $histHttp['status'] === 200 && !str_contains($histHttp['body'], $xssOrd) && str_contains($histHttp['body'], '&lt;script&gt;alert(1)&lt;/script&gt;')
                && $benchCasesDisp['status'] === 200 && str_contains($benchCasesDisp['body'], $c1['perm_no']) && str_contains($benchCasesDisp['body'], 'Pending Storage')
                && $benchViewDisp['status'] === 200 && str_contains($benchViewDisp['body'], 'DISPOSED') && str_contains($benchViewDisp['body'], 'JUDG-OS101-2026')
                && !str_contains($benchViewDisp['body'], 'Warning:'),
                'P11-HTTP-03: Dashboards, Custody, Record PRG + XSS escaping, Today Hearings, History, and Bench Case Details/Disposed listing render cleanly',
                sprintf('dash=%d td=%d cust=%d recG=%d recP=%d/%s hear=%d hist=%d bc=%d bv=%d',
                    $hallDash['status'], $hallTDash['status'], $hallCust['status'],
                    $recGet['status'], $recPost['status'], $recPost['location'],
                    $hearHttp['status'], $histHttp['status'], $benchCasesDisp['status'], $benchViewDisp['status']
                )
            );
        } catch (Throwable $e) {
            $this->fail('Phase 11 Unexpected Exception', $e->getMessage());
        } finally {
            if (is_resource($proc)) {
                foreach ($pipes as $p) {
                    if (is_resource($p)) {
                        fclose($p);
                    }
                }
                proc_terminate($proc);
                proc_close($proc);
            }
            if (isset($pdo) && $pdo instanceof PDO) {
                if (count($created['user_ids']) > 0) {
                    $uidList = implode(',', array_map('intval', $created['user_ids']));
                    $pdo->exec("UPDATE user_assignments SET is_active = FALSE, is_primary = FALSE, effective_until = NOW() WHERE user_id IN ($uidList) AND is_active = TRUE");
                    $pdo->exec("UPDATE users SET account_status = 'DEACTIVATED' WHERE user_id IN ($uidList)");
                }
                if (count($created['table_ids']) > 0) {
                    $tidList = implode(',', array_map('intval', $created['table_ids']));
                    $pdo->exec("UPDATE section_tables SET is_active = FALSE WHERE table_id IN ($tidList)");
                }
                if (count($created['section_ids']) > 0) {
                    $sidList = implode(',', array_map('intval', $created['section_ids']));
                    $pdo->exec("UPDATE sections SET is_active = FALSE WHERE section_id IN ($sidList)");
                }
                if (count($created['court_ids']) > 0) {
                    $cidList = implode(',', array_map('intval', $created['court_ids']));
                    $pdo->exec("UPDATE courts SET is_active = FALSE WHERE court_id IN ($cidList)");
                }
            }
        }

        echo sprintf('Summary: %d passed, %d failed', $this->passed, $this->failed) . PHP_EOL;
        return $this->failed === 0 ? 0 : 1;
    }

    /**
     * @param array<string, string|int>|null $postData
     * @return array{status: int, location: string, cookie: string, body: string}
     */
    private function httpRequest(string $method, string $url, ?array $postData = null, string $cookie = ''): array
    {
        $headers = [];
        if ($cookie !== '') {
            $headers[] = 'Cookie: ' . $cookie;
        }
        $content = '';
        if ($method === 'POST' && $postData !== null) {
            $content = http_build_query($postData);
            $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        }

        $ctx = stream_context_create([
            'http' => [
                'method'          => $method,
                'header'          => implode("\r\n", $headers),
                'content'         => $content,
                'follow_location' => 0,
                'ignore_errors'   => true,
                'timeout'         => 10,
            ],
        ]);

        $body = (string) @file_get_contents($url, false, $ctx);
        $hdrs = $http_response_header ?? [];
        $status = 0;
        $location = '';
        $newCookie = '';
        foreach ($hdrs as $h) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) {
                $status = (int) $m[1];
            } elseif (stripos($h, 'Location:') === 0) {
                $location = trim(substr($h, 9));
            } elseif (stripos($h, 'Set-Cookie:') === 0) {
                $part = trim(substr($h, 11));
                $semi = strpos($part, ';');
                $kv = $semi !== false ? substr($part, 0, $semi) : $part;
                if (str_starts_with($kv, 'JT_SESSION=')) {
                    $newCookie = $kv;
                }
            }
        }

        return [
            'status'   => $status,
            'location' => $location,
            'cookie'   => $newCookie !== '' ? $newCookie : $cookie,
            'body'     => $body,
        ];
    }

    private function extractCsrf(string $html): string
    {
        if (preg_match('/name="csrf_token"\s+value="([^"]+)"/', $html, $m)) {
            return html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        return '';
    }

    private function extractHiddenInput(string $html, string $name): string
    {
        if (preg_match('/name="' . preg_quote($name, '/') . '"\s+value="([^"]*)"/', $html, $m)) {
            return html_entity_decode($m[1], ENT_QUOTES, 'UTF-8');
        }
        return '';
    }
}

if (PHP_SAPI === 'cli' && realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    $runner = new Phase11CourtHallTestRunner(dirname(__DIR__, 2));
    exit($runner->run());
}

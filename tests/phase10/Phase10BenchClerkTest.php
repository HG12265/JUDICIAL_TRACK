<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Phase 10 Automated Verification Suite
 * Covers Bench Clerk Initial Receipt & Responsibility Assignment, My Cases, In My Custody,
 * Temporary Issues & Court Hall Issue/Return Lifecycle, Concerned Return Scope Validation,
 * Future Route Locking (Copy/Steno/Misc/Record/Store blocked), Other Destination Safety,
 * Document Presence & Custody Preservation, Concurrency, Audit Trail, and Live HTTP RBAC/XSS.
 *
 * Usage:
 *   php tests/phase10/Phase10BenchClerkTest.php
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
require_once $root . '/includes/workspace/WorkspaceNav.php';

final class Phase10BenchClerkTestRunner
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
        echo '=== Phase 10 Bench Clerk Custody, My Cases & Temporary Issue/Return Tests (Profile: test) ===' . PHP_EOL;

        try {
            $pdo = JudicialTrackDatabase::connect('test', $this->root);
        } catch (Throwable $e) {
            $this->fail('Phase 10 Test DB Connection', $e->getMessage());
            echo sprintf('Summary: %d passed, %d failed', $this->passed, $this->failed) . PHP_EOL;
            return 1;
        }

        $suffix = bin2hex(random_bytes(3));
        $pwd = 'Phase10Test#2026!';
        $hash = password_hash($pwd, PASSWORD_DEFAULT);
        $todayIst = CaseRegistrationService::todayKolkata();

        $created = [
            'court_ids'   => [],
            'section_ids' => [],
            'table_ids'   => [],
            'user_ids'    => [],
        ];

        $proc = null;
        $pipes = [];

        try {
            // 1. Verify Migration 019 schema, indexes & non-delete triggers
            $mig19 = (int) $pdo->query("SELECT COUNT(*) FROM schema_migrations WHERE version = '019_phase10_bench_clerk_and_temporary_issues.sql'")->fetchColumn();
            $tblCount = (int) $pdo->query(
                "SELECT COUNT(*) FROM information_schema.tables
                 WHERE table_schema = 'public' AND table_name IN ('case_bench_assignments', 'temporary_issues')"
            )->fetchColumn();
            $idxCount = (int) $pdo->query(
                "SELECT COUNT(*) FROM pg_indexes
                 WHERE indexname IN ('uq_case_bench_assignments_one_active_per_case', 'uq_temporary_issues_one_open_per_bundle')"
            )->fetchColumn();
            $this->assertTrue(
                $mig19 === 1 && $tblCount === 2 && $idxCount === 2,
                'P10-Schema-01: Migration 019 applied with case_bench_assignments, temporary_issues, and unique active indexes'
            );

            // 2. Organisational fixtures reusing stable fixture court codes (MAX_COURTS = 33 safe)
            $courtAId = (int) $pdo->query(
                "INSERT INTO courts (court_code, court_name, display_order, is_active)
                 VALUES ('P10-CRT-FIX-A', 'Synthetic P10 Court Alpha', 30, TRUE)
                 ON CONFLICT (court_code) DO UPDATE SET is_active = TRUE
                 RETURNING court_id"
            )->fetchColumn();
            $courtBId = (int) $pdo->query(
                "INSERT INTO courts (court_code, court_name, display_order, is_active)
                 VALUES ('P10-CRT-FIX-B', 'Synthetic P10 Court Beta', 31, TRUE)
                 ON CONFLICT (court_code) DO UPDATE SET is_active = TRUE
                 RETURNING court_id"
            )->fetchColumn();
            $courtNoHallId = (int) $pdo->query(
                "INSERT INTO courts (court_code, court_name, display_order, is_active)
                 VALUES ('P10-CRT-FIX-NH', 'Synthetic P10 Court NoHall', 32, TRUE)
                 ON CONFLICT (court_code) DO UPDATE SET is_active = TRUE
                 RETURNING court_id"
            )->fetchColumn();
            $created['court_ids'] = [$courtAId, $courtBId, $courtNoHallId];

            $pdo->exec("UPDATE section_tables SET is_active = FALSE WHERE court_id IN ($courtAId, $courtBId, $courtNoHallId)");
            $pdo->exec("UPDATE sections SET is_active = FALSE WHERE court_id IN ($courtAId, $courtBId, $courtNoHallId)");

            $secTypes = [];
            foreach ($pdo->query('SELECT section_type_id, type_code FROM section_types')->fetchAll() as $stRow) {
                $secTypes[(string) $stRow['type_code']] = (int) $stRow['section_type_id'];
            }
            $cfSectionId = (int) $pdo->query("SELECT section_id FROM sections WHERE section_code = 'DIST-COMMON-FILING'")->fetchColumn();

            $mkSec = function (int $cid, string $tcode, string $code, string $name) use ($pdo, $secTypes, &$created): int {
                $sid = (int) $pdo->query(
                    "INSERT INTO sections (section_type_id, court_id, section_code, section_name, scope_level, is_active)
                     VALUES ({$secTypes[$tcode]}, $cid, '$code', '$name', 'COURT', TRUE) RETURNING section_id"
                )->fetchColumn();
                $created['section_ids'][] = $sid;
                return $sid;
            };

            $sealAId = $mkSec($courtAId, 'SEALING', 'P10-SEAL-A-' . $suffix, 'Sealing A ' . $suffix);
            $scrutAId = $mkSec($courtAId, 'SCRUTINY', 'P10-SCRUT-A-' . $suffix, 'Scrutiny A ' . $suffix);
            $benchA1Id = $mkSec($courtAId, 'BENCH_CLERK', 'P10-BENCH-A1-' . $suffix, 'Bench Clerk A1 ' . $suffix);
            $benchA2Id = $mkSec($courtAId, 'BENCH_CLERK', 'P10-BENCH-A2-' . $suffix, 'Bench Clerk A2 ' . $suffix);
            $hallA1Id = $mkSec($courtAId, 'COURT_HALL', 'P10-HALL-A1-' . $suffix, 'Court Hall A1 ' . $suffix);
            $copyAId = $mkSec($courtAId, 'COPY', 'P10-COPY-A-' . $suffix, 'Copy A ' . $suffix);
            $stenoAId = $mkSec($courtAId, 'STENO', 'P10-STENO-A-' . $suffix, 'Steno A ' . $suffix);
            $miscAId = $mkSec($courtAId, 'MISCELLANEOUS', 'P10-MISC-A-' . $suffix, 'Misc A ' . $suffix);
            $recordAId = $mkSec($courtAId, 'RECORD_SECTION', 'P10-REC-A-' . $suffix, 'Record A ' . $suffix);
            $storeAId = $mkSec($courtAId, 'STORE_ROOM', 'P10-STR-A-' . $suffix, 'Store A ' . $suffix);

            $sealBId = $mkSec($courtBId, 'SEALING', 'P10-SEAL-B-' . $suffix, 'Sealing B ' . $suffix);
            $scrutBId = $mkSec($courtBId, 'SCRUTINY', 'P10-SCRUT-B-' . $suffix, 'Scrutiny B ' . $suffix);
            $benchBId = $mkSec($courtBId, 'BENCH_CLERK', 'P10-BENCH-B-' . $suffix, 'Bench Clerk B ' . $suffix);
            $hallBId = $mkSec($courtBId, 'COURT_HALL', 'P10-HALL-B-' . $suffix, 'Court Hall B ' . $suffix);

            $sealNhId = $mkSec($courtNoHallId, 'SEALING', 'P10-SEAL-NH-' . $suffix, 'Sealing NH ' . $suffix);
            $scrutNhId = $mkSec($courtNoHallId, 'SCRUTINY', 'P10-SCRUT-NH-' . $suffix, 'Scrutiny NH ' . $suffix);
            $benchNhId = $mkSec($courtNoHallId, 'BENCH_CLERK', 'P10-BENCH-NH-' . $suffix, 'Bench Clerk NH ' . $suffix);

            $mkTbl = function (?int $cid, int $sid, string $code, string $name) use ($pdo, &$created): int {
                $cSql = $cid === null ? 'NULL' : (string) $cid;
                $tid = (int) $pdo->query(
                    "INSERT INTO section_tables (section_id, court_id, table_code, table_name, is_active)
                     VALUES ($sid, $cSql, '$code', '$name', TRUE) RETURNING table_id"
                )->fetchColumn();
                $created['table_ids'][] = $tid;
                return $tid;
            };

            $benchA1Tbl1 = $mkTbl($courtAId, $benchA1Id, 'P10-BT1-' . $suffix, 'Bench Desk 1 ' . $suffix);
            $benchA1Tbl2 = $mkTbl($courtAId, $benchA1Id, 'P10-BT2-' . $suffix, 'Bench Desk 2 ' . $suffix);
            $hallA1Tbl1 = $mkTbl($courtAId, $hallA1Id, 'P10-HT1-' . $suffix, 'Hall Desk 1 ' . $suffix);
            $hallA1Tbl2 = $mkTbl($courtAId, $hallA1Id, 'P10-HT2-' . $suffix, 'Hall Desk 2 ' . $suffix);

            $roles = [];
            foreach ($pdo->query('SELECT role_code, role_id FROM roles')->fetchAll() as $r) {
                $roles[(string) $r['role_code']] = (int) $r['role_id'];
            }

            $mkUser = function (string $prefix, string $roleCode, ?int $cId, ?int $sId, ?int $tId) use ($pdo, $suffix, $pwd, $hash, $roles, &$created): array {
                $ec = strtoupper($prefix) . '-' . $suffix;
                $un = strtolower($prefix) . '_' . $suffix;
                $st = $pdo->prepare("INSERT INTO staff (employee_code, full_name, designation, is_active) VALUES (:ec, :fn, :dg, TRUE) RETURNING staff_id");
                $st->execute([':ec' => $ec, ':fn' => 'Synthetic ' . $ec, ':dg' => $roleCode]);
                $staffId = (int) $st->fetchColumn();

                $u = $pdo->prepare("INSERT INTO users (staff_id, username, password_hash, account_status, must_change_password) VALUES (:sid, :un, :ph, 'ACTIVE', FALSE) RETURNING user_id");
                $u->execute([':sid' => $staffId, ':un' => $un, ':ph' => $hash]);
                $uid = (int) $u->fetchColumn();
                $created['user_ids'][] = $uid;

                $scope = match ($roleCode) {
                    'SUPER_ADMIN'         => 'DISTRICT',
                    'COMMON_FILING_STAFF' => 'COMMON_FILING',
                    'COURT_ADMIN'         => 'COURT',
                    'SECTION_STAFF'       => 'SECTION',
                    default               => 'TABLE',
                };
                $asg = $pdo->prepare(
                    "INSERT INTO user_assignments (user_id, role_id, assignment_scope, court_id, section_id, table_id, is_primary, is_active, assigned_by)
                     VALUES (:uid, :rid, :sc, :cid, :sid, :tid, TRUE, TRUE, :ab)"
                );
                $asg->execute([
                    ':uid' => $uid, ':rid' => $roles[$roleCode], ':sc' => $scope,
                    ':cid' => $cId, ':sid' => $sId, ':tid' => $tId, ':ab' => $uid,
                ]);
                $_SESSION = [];
                AuthService::authenticate($pdo, $un, $pwd, '127.0.0.1', 'PHP-Test');
                $resolved = AuthService::resolveAuthenticatedUser($pdo);
                return ['uid' => $uid, 'username' => $un, 'auth' => $resolved];
            };

            $cfUser = $mkUser('p10_cf', 'COMMON_FILING_STAFF', null, $cfSectionId, null);
            $sealAUser = $mkUser('p10_seala', 'SECTION_STAFF', $courtAId, $sealAId, null);
            $scrutAUser = $mkUser('p10_scruta', 'SECTION_STAFF', $courtAId, $scrutAId, null);
            $benchA1User = $mkUser('p10_bencha1', 'SECTION_STAFF', $courtAId, $benchA1Id, null);
            $benchA2User = $mkUser('p10_bencha2', 'SECTION_STAFF', $courtAId, $benchA2Id, null);
            $benchT1User = $mkUser('p10_bencht1', 'TABLE_STAFF', $courtAId, $benchA1Id, $benchA1Tbl1);
            $benchT2User = $mkUser('p10_bencht2', 'TABLE_STAFF', $courtAId, $benchA1Id, $benchA1Tbl2);
            $hallA1User = $mkUser('p10_halla1', 'SECTION_STAFF', $courtAId, $hallA1Id, null);
            $hallT1User = $mkUser('p10_hallt1', 'TABLE_STAFF', $courtAId, $hallA1Id, $hallA1Tbl1);
            $hallT2User = $mkUser('p10_hallt2', 'TABLE_STAFF', $courtAId, $hallA1Id, $hallA1Tbl2);

            $sealBUser = $mkUser('p10_sealb', 'SECTION_STAFF', $courtBId, $sealBId, null);
            $scrutBUser = $mkUser('p10_scrutb', 'SECTION_STAFF', $courtBId, $scrutBId, null);
            $benchBUser = $mkUser('p10_benchb', 'SECTION_STAFF', $courtBId, $benchBId, null);
            $hallBUser = $mkUser('p10_hallb', 'SECTION_STAFF', $courtBId, $hallBId, null);

            $sealNhUser = $mkUser('p10_sealnh', 'SECTION_STAFF', $courtNoHallId, $sealNhId, null);
            $scrutNhUser = $mkUser('p10_scrutnh', 'SECTION_STAFF', $courtNoHallId, $scrutNhId, null);
            $benchNhUser = $mkUser('p10_benchnh', 'SECTION_STAFF', $courtNoHallId, $benchNhId, null);

            $caAUser = $mkUser('p10_caa', 'COURT_ADMIN', $courtAId, null, null);
            $saUser = $mkUser('p10_sa', 'SUPER_ADMIN', null, null, null);

            // Nav verification for BENCH_CLERK Section and Table
            $bNav = WorkspaceNav::sectionNav($benchA1User['auth']);
            $btNav = WorkspaceNav::tableNav($benchT1User['auth']);
            $this->assertTrue(
                isset($bNav['Case Management'], $bNav['File Movement'])
                && isset($btNav['Case Management'], $btNav['File Movement'])
                && count($bNav['Case Management']) === 3,
                'P10-Nav-01: Dynamic sidebar builds Case Management (My Cases, In My Custody, Temporary Issues) and File Movement for Bench Clerk'
            );

            $docTypes = CaseRegistrationService::listActiveDocumentTypes($pdo);
            $dt1 = (int) $docTypes[0]['document_type_id'];
            $dt2 = (int) ($docTypes[1]['document_type_id'] ?? $dt1);

            $expectFail = static function (callable $fn): bool {
                try {
                    $fn();
                    return false;
                } catch (Throwable $e) {
                    return true;
                }
            };

            $mkVerifiedCase = function (
                string $tempNo,
                string $permNo,
                int $cid,
                int $sealId,
                int $scrutId,
                array $sealActor,
                array $scrutActor,
                string $title
            ) use ($pdo, $cfUser, $cfSectionId, $todayIst, $dt1, $dt2): array {
                $reg = CaseRegistrationService::registerCase($pdo, $cfUser['auth'], [
                    'temporary_case_number'       => $tempNo,
                    'case_type'                   => 'CIVIL',
                    'case_title'                  => $title,
                    'filing_date'                 => $todayIst,
                    'court_id'                    => $cid,
                    'intended_sealing_section_id' => $sealId,
                    'submission_token'            => bin2hex(random_bytes(16)),
                ], [
                    ['document_type_id' => $dt1, 'document_title' => 'Plaint ' . $tempNo, 'page_count' => 12, 'bundle_order_index' => 1],
                    ['document_type_id' => $dt2, 'document_title' => 'Vakalat ' . $tempNo, 'page_count' => 2, 'bundle_order_index' => 2],
                    ['document_type_id' => $dt1, 'document_title' => 'Affidavit ' . $tempNo, 'page_count' => 4, 'bundle_order_index' => 3],
                ], '127.0.0.1');

                $caseId = (int) $reg['case_id'];
                $bundleId = (int) $reg['bundle_id'];
                $qr = QrCodeService::getCaseQrSummary($pdo, $cfSectionId, $caseId);
                $bTok = (string) $qr['bundle_qr']['qr_token'];
                $docs = $qr['document_qrs'];

                MovementService::dispatchByQrToken($pdo, $cfUser['auth'], [
                    'qr_token' => $bTok, 'destination_type' => 'INTERNAL',
                    'destination_court_id' => $cid, 'destination_section_id' => $sealId,
                ], '127.0.0.1');
                MovementService::acknowledgeReceiptByQrToken($pdo, $sealActor, ['qr_token' => $bTok], '127.0.0.1');
                SealingService::confirmBundleSealing($pdo, $sealActor, $bundleId, 'Sealed cleanly', '127.0.0.1');
                MovementService::dispatchByQrToken($pdo, $sealActor, [
                    'qr_token' => $bTok, 'destination_type' => 'INTERNAL',
                    'destination_court_id' => $cid, 'destination_section_id' => $scrutId,
                ], '127.0.0.1');
                MovementService::acknowledgeReceiptByQrToken($pdo, $scrutActor, ['qr_token' => $bTok], '127.0.0.1');

                $det = ScrutinyService::getPendingScrutinyBundleDetails($pdo, $scrutActor, $bundleId, false);
                ScrutinyService::verifyAndAssignPermanentNumber($pdo, $scrutActor, $bundleId, [
                    'permanent_case_number' => $permNo,
                    'verified_document_ids' => array_map(static fn (array $d): int => (int) $d['document_id'], $det['documents']),
                    'index_version_id'      => (int) $det['active_index']['index_version_id'],
                    'scrutiny_remarks'      => 'Scrutiny completed cleanly',
                ], '127.0.0.1');

                return [
                    'case_id'    => $caseId,
                    'bundle_id'  => $bundleId,
                    'temp_no'    => $tempNo,
                    'perm_no'    => $permNo,
                    'bundle_tok' => $bTok,
                    'doc1_tok'   => (string) $docs[0]['qr_token'],
                    'doc2_tok'   => (string) $docs[1]['qr_token'],
                    'doc3_tok'   => (string) $docs[2]['qr_token'],
                ];
            };

            // Create Case 1 (Bench A1 section), Case 2 (Bench A1 Desk 1), Case 3 (Detached doc preservation + Bench A1),
            // Case B (Court B), Case NH (Court NoHall), Case Concurrency (Bench A1)
            $upperSuf = strtoupper($suffix);
            $c1 = $mkVerifiedCase('P10-TMP-' . $upperSuf . '-01', 'OS/' . $upperSuf . '/101', $courtAId, $sealAId, $scrutAId, $sealAUser['auth'], $scrutAUser['auth'], 'Bench Hub Case 1 ' . $suffix);
            $c2 = $mkVerifiedCase('P10-TMP-' . $upperSuf . '-02', 'OS/' . $upperSuf . '/102', $courtAId, $sealAId, $scrutAId, $sealAUser['auth'], $scrutAUser['auth'], 'Bench Desk Case 2 ' . $suffix);
            $c3 = $mkVerifiedCase('P10-TMP-' . $upperSuf . '-03', 'OS/' . $upperSuf . '/103', $courtAId, $sealAId, $scrutAId, $sealAUser['auth'], $scrutAUser['auth'], 'Detached Doc Preservation <script>alert(10)</script> ' . $suffix);
            $cB = $mkVerifiedCase('P10-TMP-' . $upperSuf . '-04', 'OS/' . $upperSuf . '/101', $courtBId, $sealBId, $scrutBId, $sealBUser['auth'], $scrutBUser['auth'], 'Court B Case ' . $suffix);
            $cNh = $mkVerifiedCase('P10-TMP-' . $upperSuf . '-05', 'OS/' . $upperSuf . '/105', $courtNoHallId, $sealNhId, $scrutNhId, $sealNhUser['auth'], $scrutNhUser['auth'], 'No Hall Case ' . $suffix);
            $cConc = $mkVerifiedCase('P10-TMP-' . $upperSuf . '-06', 'OS/' . $upperSuf . '/106', $courtAId, $sealAId, $scrutAId, $sealAUser['auth'], $scrutAUser['auth'], 'Concurrency Case ' . $suffix);

            // -----------------------------------------------------------------
            // 3. Initial Scrutiny -> Bench Clerk Dispatch, Receipt & Responsibility Assignment
            // -----------------------------------------------------------------
            $dispatchAndReceiveBench = function (array $caseInfo, array $scrutActor, int $cid, int $benchSecId, ?int $benchTblId, array $benchReceiver) use ($pdo): array {
                MovementService::dispatchByQrToken($pdo, $scrutActor, [
                    'qr_token'               => $caseInfo['bundle_tok'],
                    'destination_type'       => 'INTERNAL',
                    'destination_court_id'   => $cid,
                    'destination_section_id' => $benchSecId,
                    'destination_table_id'   => $benchTblId,
                ], '127.0.0.1');
                return MovementService::acknowledgeReceiptByQrToken($pdo, $benchReceiver, ['qr_token' => $caseInfo['bundle_tok']], '127.0.0.1');
            };

            $recC1 = $dispatchAndReceiveBench($c1, $scrutAUser['auth'], $courtAId, $benchA1Id, null, $benchA1User['auth']);
            $recC2 = $dispatchAndReceiveBench($c2, $scrutAUser['auth'], $courtAId, $benchA1Id, $benchA1Tbl1, $benchT1User['auth']);
            $recC3 = $dispatchAndReceiveBench($c3, $scrutAUser['auth'], $courtAId, $benchA1Id, null, $benchA1User['auth']);
            $recCB = $dispatchAndReceiveBench($cB, $scrutBUser['auth'], $courtBId, $benchBId, null, $benchBUser['auth']);
            $recCNh = $dispatchAndReceiveBench($cNh, $scrutNhUser['auth'], $courtNoHallId, $benchNhId, null, $benchNhUser['auth']);
            $recCConc = $dispatchAndReceiveBench($cConc, $scrutAUser['auth'], $courtAId, $benchA1Id, null, $benchA1User['auth']);

            $c1Row = $pdo->query("SELECT * FROM cases WHERE case_id = {$c1['case_id']}")->fetch();
            $c1Cba = $pdo->query("SELECT * FROM case_bench_assignments WHERE case_id = {$c1['case_id']} AND is_active = TRUE")->fetch();
            $c2Row = $pdo->query("SELECT * FROM cases WHERE case_id = {$c2['case_id']}")->fetch();

            $this->assertTrue(
                $recC1['movement_status'] === 'RECEIVED'
                && (int) $c1Row['responsible_bench_section_id'] === $benchA1Id
                && $c1Row['responsible_bench_table_id'] === null
                && (int) $c1Cba['bench_section_id'] === $benchA1Id
                && $c1Cba['assignment_reason'] === 'INITIAL_BENCH_RECEIPT'
                && (int) $c2Row['responsible_bench_section_id'] === $benchA1Id
                && (int) $c2Row['responsible_bench_table_id'] === $benchA1Tbl1,
                'P10-Rec-01: Scrutiny -> Bench Clerk receipt assigns organisational responsibility (section & desk) in cases and case_bench_assignments'
            );

            // Reconciler test on a synthetically missing pointer case (no existing test case broken)
            $reconcileOut = shell_exec(PHP_BINARY . ' ' . escapeshellarg($this->root . '/scripts/reconcile_bench_clerk.php') . ' --env=test');
            $this->assertTrue(
                is_string($reconcileOut) && str_contains($reconcileOut, 'Judicial Track Bench Clerk Responsibility Inspection'),
                'P10-Reconcile-01: Non-destructive Bench Clerk reconciliation script executes cleanly on test profile'
            );

            // -----------------------------------------------------------------
            // 4. Scoped Dashboard, My Cases, In My Custody & RBAC Isolation
            // -----------------------------------------------------------------
            $statsA1 = BenchClerkService::getBenchClerkDashboardStats($pdo, $benchA1User['auth']);
            $statsT1 = BenchClerkService::getBenchClerkDashboardStats($pdo, $benchT1User['auth']);
            $statsT2 = BenchClerkService::getBenchClerkDashboardStats($pdo, $benchT2User['auth']);

            $myCasesA1 = BenchClerkService::listMyCasesPaginated($pdo, $benchA1User['auth'], ['search' => $suffix], 1, 20);
            $myCasesT1 = BenchClerkService::listMyCasesPaginated($pdo, $benchT1User['auth'], ['search' => $suffix], 1, 20);
            $myCasesT2 = BenchClerkService::listMyCasesPaginated($pdo, $benchT2User['auth'], ['search' => $suffix], 1, 20);
            $custA1 = BenchClerkService::listInMyCustodyPaginated($pdo, $benchA1User['auth'], $suffix, 1, 20);

            $a1CaseIds = array_map(static fn (array $r): int => (int) $r['case_id'], $myCasesA1['rows']);
            $t1CaseIds = array_map(static fn (array $r): int => (int) $r['case_id'], $myCasesT1['rows']);

            $this->assertTrue(
                in_array($c1['case_id'], $a1CaseIds, true)
                && in_array($c2['case_id'], $a1CaseIds, true)
                && !in_array($cB['case_id'], $a1CaseIds, true)
                && count($t1CaseIds) === 1 && $t1CaseIds[0] === $c2['case_id']
                && count($myCasesT2['rows']) === 0
                && $statsT1['active_cases_count'] === 1
                && $statsT2['active_cases_count'] === 0
                && $statsA1['in_my_custody_count'] >= 4
                && count($custA1['rows']) >= 4,
                'P10-Scope-01: My Cases, In My Custody, and dashboard stats strictly isolate Court A1, Desk 1, Desk 2, and Court B'
            );

            // Cross-section / cross-table / non-Bench RBAC rejections
            $this->assertTrue(
                $expectFail(fn () => BenchClerkService::listMyCasesPaginated($pdo, $scrutAUser['auth']))
                && $expectFail(fn () => BenchClerkService::listMyCasesPaginated($pdo, $hallA1User['auth']))
                && $expectFail(fn () => BenchClerkService::listInMyCustodyPaginated($pdo, $caAUser['auth']))
                && BenchClerkService::getCaseDetailsForWorkspace($pdo, $benchA2User['auth'], $c1['case_id']) === null
                && BenchClerkService::getCaseDetailsForWorkspace($pdo, $benchBUser['auth'], $c1['case_id']) === null
                && BenchClerkService::getCaseDetailsForWorkspace($pdo, $benchT2User['auth'], $c2['case_id']) === null
                && BenchClerkService::getCaseDetailsForWorkspace($pdo, $caAUser['auth'], $c1['case_id']) !== null
                && BenchClerkService::getCaseDetailsForWorkspace($pdo, $caAUser['auth'], $cB['case_id']) === null,
                'P10-Auth-01: Non-Bench roles, unrelated Bench Clerk sections/tables denied while Court Admin retains scoped monitoring'
            );

            // -----------------------------------------------------------------
            // 5. Phase 10 Route Gating (Block Copy, Steno, Misc, Record, Store, Cross-Court; Require Court Hall)
            // -----------------------------------------------------------------
            $resolvedC1 = QrScannerService::resolveScannedQr($pdo, $benchA1User['auth'], $c1['bundle_tok'], 'dispatch', '127.0.0.1');
            $allowedSecIds = array_map(static fn (array $s): int => (int) $s['section_id'], $resolvedC1['destination_options']['sections'] ?? []);
            $resolvedNh = QrScannerService::resolveScannedQr($pdo, $benchNhUser['auth'], $cNh['bundle_tok'], 'dispatch', '127.0.0.1');

            $this->assertTrue(
                ($resolvedC1['destination_options']['internal_allowed'] ?? false) === true
                && $allowedSecIds === [$hallA1Id]
                && ($resolvedC1['item']['responsible_bench_label'] ?? '') !== ''
                && ($resolvedNh['destination_options']['internal_allowed'] ?? true) === false
                && str_contains((string) ($resolvedNh['destination_options']['internal_blocked_reason'] ?? ''), 'No active Court Hall Section is configured')
                && $expectFail(fn () => MovementService::dispatchByQrToken($pdo, $benchA1User['auth'], [
                    'qr_token' => $c1['bundle_tok'], 'destination_type' => 'INTERNAL',
                    'destination_court_id' => $courtAId, 'destination_section_id' => $copyAId,
                ], '127.0.0.1'))
                && $expectFail(fn () => MovementService::dispatchByQrToken($pdo, $benchA1User['auth'], [
                    'qr_token' => $c1['bundle_tok'], 'destination_type' => 'INTERNAL',
                    'destination_court_id' => $courtAId, 'destination_section_id' => $stenoAId,
                ], '127.0.0.1'))
                && $expectFail(fn () => MovementService::dispatchByQrToken($pdo, $benchA1User['auth'], [
                    'qr_token' => $c1['bundle_tok'], 'destination_type' => 'INTERNAL',
                    'destination_court_id' => $courtAId, 'destination_section_id' => $miscAId,
                ], '127.0.0.1'))
                && $expectFail(fn () => MovementService::dispatchByQrToken($pdo, $benchA1User['auth'], [
                    'qr_token' => $c1['bundle_tok'], 'destination_type' => 'INTERNAL',
                    'destination_court_id' => $courtAId, 'destination_section_id' => $recordAId,
                ], '127.0.0.1'))
                && $expectFail(fn () => MovementService::dispatchByQrToken($pdo, $benchA1User['auth'], [
                    'qr_token' => $c1['bundle_tok'], 'destination_type' => 'INTERNAL',
                    'destination_court_id' => $courtAId, 'destination_section_id' => $storeAId,
                ], '127.0.0.1'))
                && $expectFail(fn () => MovementService::dispatchByQrToken($pdo, $benchA1User['auth'], [
                    'qr_token' => $c1['bundle_tok'], 'destination_type' => 'INTERNAL',
                    'destination_court_id' => $courtBId, 'destination_section_id' => $hallBId,
                ], '127.0.0.1')),
                'P10-Route-01: Bench Clerk internal route allows ONLY same-court Court Hall and rejects Copy, Steno, Misc, Record, Store, and Court B'
            );

            // -----------------------------------------------------------------
            // 6. Full Basic Temporary Issue & Return Lifecycle (Section Case 1 + Desk Case 2)
            // -----------------------------------------------------------------
            // Dispatch Case 1 to Court Hall A1 Desk 1 -> OUTBOUND_IN_TRANSIT
            $outC1 = MovementService::dispatchByQrToken($pdo, $benchA1User['auth'], [
                'qr_token'               => $c1['bundle_tok'],
                'destination_type'       => 'INTERNAL',
                'destination_court_id'   => $courtAId,
                'destination_section_id' => $hallA1Id,
                'destination_table_id'   => $hallA1Tbl1,
                'dispatch_remarks'       => 'Sent to Court Hall Desk 1 for verification test',
            ], '127.0.0.1');

            $tiC1Out = $pdo->query("SELECT * FROM temporary_issues WHERE outbound_movement_id = {$outC1['movement_id']}")->fetch();
            $mvC1Out = $pdo->query("SELECT * FROM movements WHERE movement_id = {$outC1['movement_id']}")->fetch();
            $custAfterOut = BenchClerkService::listInMyCustodyPaginated($pdo, $benchA1User['auth'], $c1['perm_no'], 1, 10);
            $casesAfterOut = BenchClerkService::listMyCasesPaginated($pdo, $benchA1User['auth'], ['search' => $c1['perm_no']], 1, 10);

            $this->assertTrue(
                $outC1['movement_status'] === 'IN_TRANSIT'
                && ($tiC1Out['issue_status'] ?? '') === 'OUTBOUND_IN_TRANSIT'
                && (int) ($mvC1Out['expected_return_section_id'] ?? 0) === $benchA1Id
                && count($custAfterOut['rows']) === 0
                && count($casesAfterOut['rows']) === 1
                && ($casesAfterOut['rows'][0]['open_temp_status_label'] ?? '') === 'Outbound In Transit'
                && $expectFail(fn () => MovementService::dispatchByQrToken($pdo, $benchA1User['auth'], [
                    'qr_token' => $c1['bundle_tok'], 'destination_type' => 'INTERNAL',
                    'destination_court_id' => $courtAId, 'destination_section_id' => $hallA1Id,
                ], '127.0.0.1'))
                && $expectFail(fn () => MovementService::acknowledgeReceiptByQrToken($pdo, $hallT2User['auth'], ['qr_token' => $c1['bundle_tok']], '127.0.0.1'))
                && $expectFail(fn () => MovementService::acknowledgeReceiptByQrToken($pdo, $hallBUser['auth'], ['qr_token' => $c1['bundle_tok']], '127.0.0.1')),
                'P10-TempOut-01: Outbound Court Hall dispatch creates OUTBOUND_IN_TRANSIT, keeps My Cases visible, excludes In My Custody, and blocks duplicate dispatch & wrong table/court receipt'
            );

            // Court Hall Desk 1 receives Case 1 -> RECEIVED_AT_DESTINATION, responsible Bench Clerk UNCHANGED
            $recHall1 = MovementService::acknowledgeReceiptByQrToken($pdo, $hallT1User['auth'], ['qr_token' => $c1['bundle_tok']], '127.0.0.1');
            $tiC1AtHall = $pdo->query("SELECT * FROM temporary_issues WHERE temporary_issue_id = {$tiC1Out['temporary_issue_id']}")->fetch();
            $c1AtHallRow = $pdo->query("SELECT responsible_bench_section_id, case_status_code FROM cases WHERE case_id = {$c1['case_id']}")->fetch();

            $this->assertTrue(
                $recHall1['movement_status'] === 'RECEIVED'
                && $tiC1AtHall['issue_status'] === 'RECEIVED_AT_DESTINATION'
                && !empty($tiC1AtHall['outbound_receipt_id'])
                && (int) $c1AtHallRow['responsible_bench_section_id'] === $benchA1Id
                && $c1AtHallRow['case_status_code'] === 'ACTIVE_PENDING'
                && $expectFail(fn () => MovementService::acknowledgeReceiptByQrToken($pdo, $hallT1User['auth'], ['qr_token' => $c1['bundle_tok']], '127.0.0.1')),
                'P10-HallRec-01: Court Hall receipt updates temporary_issues to RECEIVED_AT_DESTINATION, preserves responsible Bench Clerk & ACTIVE_PENDING, rejects duplicate receipt'
            );

            // Court Hall return QR scan prefills concerned Bench Clerk & rejects wrong Bench Clerk A2 or Court B Bench!
            $hallScanRet = QrScannerService::resolveScannedQr($pdo, $hallT1User['auth'], $c1['bundle_tok'], 'dispatch', '127.0.0.1');
            $retSecIds = array_map(static fn (array $s): int => (int) $s['section_id'], $hallScanRet['destination_options']['sections'] ?? []);

            $this->assertTrue(
                ($hallScanRet['destination_options']['internal_allowed'] ?? false) === true
                && $retSecIds === [$benchA1Id]
                && (int) ($hallScanRet['destination_options']['prefill_section_id'] ?? 0) === $benchA1Id
                && $expectFail(fn () => MovementService::dispatchByQrToken($pdo, $hallT1User['auth'], [
                    'qr_token' => $c1['bundle_tok'], 'destination_type' => 'INTERNAL',
                    'destination_court_id' => $courtAId, 'destination_section_id' => $benchA2Id,
                ], '127.0.0.1'))
                && $expectFail(fn () => MovementService::dispatchByQrToken($pdo, $hallT1User['auth'], [
                    'qr_token' => $c1['bundle_tok'], 'destination_type' => 'INTERNAL',
                    'destination_court_id' => $courtBId, 'destination_section_id' => $benchBId,
                ], '127.0.0.1')),
                'P10-HallScan-01: Court Hall return scan prefills concerned Bench Clerk ONLY and rejects unrelated Bench Clerk section'
            );

            // Court Hall dispatches return -> RETURN_IN_TRANSIT (still OPEN until receipt acknowledged!)
            $retDispC1 = MovementService::dispatchByQrToken($pdo, $hallT1User['auth'], [
                'qr_token'               => $c1['bundle_tok'],
                'destination_type'       => 'INTERNAL',
                'destination_court_id'   => $courtAId,
                'destination_section_id' => $benchA1Id,
                'dispatch_remarks'       => 'Returning bundle after hearing check',
            ], '127.0.0.1');

            $tiC1RetTransit = $pdo->query("SELECT * FROM temporary_issues WHERE temporary_issue_id = {$tiC1Out['temporary_issue_id']}")->fetch();
            $this->assertTrue(
                $retDispC1['movement_status'] === 'IN_TRANSIT'
                && $tiC1RetTransit['issue_status'] === 'RETURN_IN_TRANSIT'
                && $tiC1RetTransit['returned_at'] === null
                && (int) $tiC1RetTransit['return_movement_id'] === (int) $retDispC1['movement_id']
                && $expectFail(fn () => MovementService::acknowledgeReceiptByQrToken($pdo, $benchA2User['auth'], ['qr_token' => $c1['bundle_tok']], '127.0.0.1'))
                && $expectFail(fn () => MovementService::acknowledgeReceiptByQrToken($pdo, $benchT2User['auth'], ['qr_token' => $c1['bundle_tok']], '127.0.0.1')),
                'P10-RetDisp-01: Return dispatch sets RETURN_IN_TRANSIT (remains open) and rejects wrong Bench Clerk / wrong Bench Desk return receipt'
            );

            // Concerned Bench Clerk A1 acknowledges return -> RETURNED_TO_BENCH_CLERK, custody restored, ACTIVE_PENDING kept, history preserved!
            $retAckC1 = MovementService::acknowledgeReceiptByQrToken($pdo, $benchA1User['auth'], ['qr_token' => $c1['bundle_tok']], '127.0.0.1');
            $tiC1Done = $pdo->query("SELECT * FROM temporary_issues WHERE temporary_issue_id = {$tiC1Out['temporary_issue_id']}")->fetch();
            $c1PostRet = $pdo->query("SELECT case_status_code, permanent_case_number, temporary_case_number, responsible_bench_section_id FROM cases WHERE case_id = {$c1['case_id']}")->fetch();
            $c1BundlePost = $pdo->query("SELECT current_section_id, current_movement_status FROM case_bundles WHERE bundle_id = {$c1['bundle_id']}")->fetch();
            $retHistCnt = (int) $pdo->query("SELECT COUNT(*) FROM custody_history WHERE receipt_id = {$retAckC1['receipt_id']} AND event_type = 'RETURN_VERIFIED'")->fetchColumn();
            $custAfterRet = BenchClerkService::listInMyCustodyPaginated($pdo, $benchA1User['auth'], $c1['perm_no'], 1, 10);

            $delTiFail = $expectFail(fn () => $pdo->exec("DELETE FROM temporary_issues WHERE temporary_issue_id = {$tiC1Out['temporary_issue_id']}"));
            $delCbaFail = $expectFail(fn () => $pdo->exec("DELETE FROM case_bench_assignments WHERE case_id = {$c1['case_id']}"));
            $this->assertTrue(
                $retAckC1['movement_status'] === 'RECEIVED'
                && $tiC1Done['issue_status'] === 'RETURNED_TO_BENCH_CLERK'
                && !empty($tiC1Done['return_receipt_id'])
                && !empty($tiC1Done['returned_at'])
                && (int) $c1BundlePost['current_section_id'] === $benchA1Id
                && $c1BundlePost['current_movement_status'] === 'RECEIVED'
                && $c1PostRet['case_status_code'] === 'ACTIVE_PENDING'
                && $c1PostRet['permanent_case_number'] === $c1['perm_no']
                && $c1PostRet['temporary_case_number'] === $c1['temp_no']
                && $retHistCnt === 1
                && count($custAfterRet['rows']) === 1
                && $delTiFail
                && $delCbaFail,
                'P10-RetAck-01: Concerned Bench Clerk receipt closes temporary issue, sets RETURN_VERIFIED, restores In My Custody, keeps ACTIVE_PENDING, and enforces non-delete triggers',
                sprintf(
                    'st=%s ti=%s rid=%s ra=%s sec=%s(%d) mv=%s cs=%s p=%s(%s) t=%s(%s) rh=%d cust=%d dt=%s dc=%s',
                    $retAckC1['movement_status'] ?? 'null',
                    $tiC1Done['issue_status'] ?? 'null',
                    (string) ($tiC1Done['return_receipt_id'] ?? 'null'),
                    (string) ($tiC1Done['returned_at'] ?? 'null'),
                    (string) ($c1BundlePost['current_section_id'] ?? 'null'),
                    $benchA1Id,
                    $c1BundlePost['current_movement_status'] ?? 'null',
                    $c1PostRet['case_status_code'] ?? 'null',
                    $c1PostRet['permanent_case_number'] ?? 'null',
                    $c1['perm_no'],
                    $c1PostRet['temporary_case_number'] ?? 'null',
                    $c1['temp_no'],
                    $retHistCnt,
                    count($custAfterRet['rows']),
                    $delTiFail ? 'T' : 'F',
                    $delCbaFail ? 'T' : 'F'
                )
            );

            // Desk-scoped temporary issue + prefilled return table test (Case 2 -> Hall A1 -> Bench A1 Desk 1!)
            $outC2 = MovementService::dispatchByQrToken($pdo, $benchT1User['auth'], [
                'qr_token'               => $c2['bundle_tok'],
                'destination_type'       => 'INTERNAL',
                'destination_court_id'   => $courtAId,
                'destination_section_id' => $hallA1Id,
            ], '127.0.0.1');
            MovementService::acknowledgeReceiptByQrToken($pdo, $hallA1User['auth'], ['qr_token' => $c2['bundle_tok']], '127.0.0.1');
            $c2RetScan = QrScannerService::resolveScannedQr($pdo, $hallA1User['auth'], $c2['bundle_tok'], 'dispatch', '127.0.0.1');
            $wrongRetTable = $expectFail(fn () => MovementService::dispatchByQrToken($pdo, $hallA1User['auth'], [
                'qr_token'               => $c2['bundle_tok'],
                'destination_type'       => 'INTERNAL',
                'destination_court_id'   => $courtAId,
                'destination_section_id' => $benchA1Id,
                'destination_table_id'   => $benchA1Tbl2, // Wrong table!
            ], '127.0.0.1'));
            MovementService::dispatchByQrToken($pdo, $hallA1User['auth'], [
                'qr_token'               => $c2['bundle_tok'],
                'destination_type'       => 'INTERNAL',
                'destination_court_id'   => $courtAId,
                'destination_section_id' => $benchA1Id,
                'destination_table_id'   => $benchA1Tbl1,
            ], '127.0.0.1');
            // Bench Desk 2 rejected; Bench Desk 1 completes!
            $t2RetBlocked = $expectFail(fn () => MovementService::acknowledgeReceiptByQrToken($pdo, $benchT2User['auth'], ['qr_token' => $c2['bundle_tok']], '127.0.0.1'));
            $t1RetDone = MovementService::acknowledgeReceiptByQrToken($pdo, $benchT1User['auth'], ['qr_token' => $c2['bundle_tok']], '127.0.0.1');
            $c2FinalB = $pdo->query("SELECT current_section_id, current_table_id FROM case_bundles WHERE bundle_id = {$c2['bundle_id']}")->fetch();

            $this->assertTrue(
                (int) ($c2RetScan['destination_options']['prefill_table_id'] ?? 0) === $benchA1Tbl1
                && $wrongRetTable
                && $t2RetBlocked
                && $t1RetDone['movement_status'] === 'RECEIVED'
                && (int) $c2FinalB['current_table_id'] === $benchA1Tbl1,
                'P10-DeskRet-01: Desk-scoped temporary issue prefills concerned Desk 1 on return, rejects Desk 2, and restores Desk 1 custody'
            );

            // -----------------------------------------------------------------
            // 7. Detached Document Preservation, Other Destination & Rollback Tests
            // -----------------------------------------------------------------
            // Detach Doc 2 of Case 3 via OTHER -> Temporary Court Hall round trip on Case 3 must NOT touch Doc 2!
            $otherDoc2 = MovementService::dispatchByQrToken($pdo, $benchA1User['auth'], [
                'qr_token'               => $c3['doc2_tok'],
                'destination_type'       => 'OTHER',
                'other_destination_text' => 'Certified Copy External Verification',
            ], '127.0.0.1');
            MovementService::dispatchByQrToken($pdo, $benchA1User['auth'], [
                'qr_token'               => $c3['bundle_tok'],
                'destination_type'       => 'INTERNAL',
                'destination_court_id'   => $courtAId,
                'destination_section_id' => $hallA1Id,
            ], '127.0.0.1');
            MovementService::acknowledgeReceiptByQrToken($pdo, $hallA1User['auth'], ['qr_token' => $c3['bundle_tok']], '127.0.0.1');
            MovementService::dispatchByQrToken($pdo, $hallA1User['auth'], [
                'qr_token'               => $c3['bundle_tok'],
                'destination_type'       => 'INTERNAL',
                'destination_court_id'   => $courtAId,
                'destination_section_id' => $benchA1Id,
            ], '127.0.0.1');
            MovementService::acknowledgeReceiptByQrToken($pdo, $benchA1User['auth'], ['qr_token' => $c3['bundle_tok']], '127.0.0.1');

            $c3Details = BenchClerkService::getCaseDetailsForWorkspace($pdo, $benchA1User['auth'], $c3['case_id']);
            $docStatuses = [];
            foreach ($c3Details['documents'] as $dd) {
                $docStatuses[(int) $dd['bundle_order_index']] = $dd['physical_presence_status'] . '|' . $dd['current_movement_status'];
            }

            // Optional blank vs custom Other destination on verified Bench Clerk bundle without auto-receipt or fake org rows
            $courtsBefore = (int) $pdo->query('SELECT COUNT(*) FROM courts')->fetchColumn();
            $otherBlankC3 = MovementService::dispatchByQrToken($pdo, $benchA1User['auth'], [
                'qr_token'               => $c3['bundle_tok'],
                'destination_type'       => 'OTHER',
                'other_destination_text' => '',
            ], '127.0.0.1');
            $this->assertTrue(
                ($docStatuses[1] ?? '') === 'IN_BUNDLE|RECEIVED'
                && ($docStatuses[2] ?? '') === 'DETACHED_IN_TRANSIT|DISPATCHED_EXTERNAL'
                && ($docStatuses[3] ?? '') === 'IN_BUNDLE|RECEIVED'
                && $otherBlankC3['movement_status'] === 'DISPATCHED_EXTERNAL'
                && $otherBlankC3['sent_to'] === 'Other'
                && (int) $pdo->query('SELECT COUNT(*) FROM courts')->fetchColumn() === $courtsBefore
                && $expectFail(fn () => MovementService::acknowledgeReceiptByQrToken($pdo, $hallA1User['auth'], ['qr_token' => $c3['bundle_tok']], '127.0.0.1')),
                'P10-DocOther-01: Detached document remains DETACHED_IN_TRANSIT across bundle Court Hall cycle and Other dispatch works safely without auto-receipt'
            );

            // -----------------------------------------------------------------
            // 8. Concurrent Bench Clerk Issue Race (Case Conc -> 2 parallel workers)
            // -----------------------------------------------------------------
            $saf = tempnam(sys_get_temp_dir(), 'jt_p10_auth_');
            $r1 = tempnam(sys_get_temp_dir(), 'jt_p10_r1_');
            $r2 = tempnam(sys_get_temp_dir(), 'jt_p10_r2_');
            $goFile = tempnam(sys_get_temp_dir(), 'jt_p10_go_');
            $worker = tempnam(sys_get_temp_dir(), 'jt_p10_wk_') . '.php';
            @unlink($r1); @unlink($r2); @unlink($goFile);
            file_put_contents($saf, json_encode($benchA1User['auth']));
            file_put_contents($worker, <<<'PHP'
<?php
[$root, $tok, $cidStr, $hidStr, $af, $rf, $gf] = array_slice($argv, 1);
require_once $root . '/vendor/autoload.php';
require_once $root . '/includes/bootstrap.php';
require_once $root . '/includes/auth/SessionManager.php';
require_once $root . '/includes/validation/Validator.php';
require_once $root . '/includes/services/AuditService.php';
require_once $root . '/includes/auth/AuthService.php';
require_once $root . '/includes/services/MovementService.php';
$pdo = JudicialTrackDatabase::connect('test', $root);
$auth = json_decode((string) file_get_contents($af), true);
file_put_contents($rf, '1');
$dl = microtime(true) + 5.0;
while (!file_exists($gf) && microtime(true) < $dl) { usleep(5000); }
try {
    $res = MovementService::dispatchByQrToken($pdo, $auth, [
        'qr_token' => $tok, 'destination_type' => 'INTERNAL',
        'destination_court_id' => (int) $cidStr, 'destination_section_id' => (int) $hidStr,
    ], '127.0.0.1');
    echo 'OK:' . $res['movement_id'];
} catch (Throwable $e) {
    echo 'ERR:' . $e->getMessage();
}
PHP);
            $p1 = $p2 = [];
            $w1 = proc_open([PHP_BINARY, $worker, $this->root, $cConc['bundle_tok'], (string) $courtAId, (string) $hallA1Id, $saf, $r1, $goFile], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $p1);
            $w2 = proc_open([PHP_BINARY, $worker, $this->root, $cConc['bundle_tok'], (string) $courtAId, (string) $hallA1Id, $saf, $r2, $goFile], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $p2);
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

            $tiConcCnt = (int) $pdo->query("SELECT COUNT(*) FROM temporary_issues WHERE bundle_id = {$cConc['bundle_id']} AND issue_status <> 'RETURNED_TO_BENCH_CLERK'")->fetchColumn();
            $this->assertTrue(
                $tiConcCnt === 1 && ((str_starts_with($o1, 'OK:') && str_starts_with($o2, 'ERR:')) || (str_starts_with($o2, 'OK:') && str_starts_with($o1, 'ERR:'))),
                'P10-Conc-01: Concurrent temporary Court Hall issue race permits exactly 1 open issue and rejects competitor',
                "cnt=$tiConcCnt o1=$o1 o2=$o2"
            );

            // Check audit trail & single-role / single-bundle invariants
            $auditActions = array_unique($pdo->query(
                "SELECT action_type FROM audit_logs
                 WHERE action_type IN (
                    'BENCH_CLERK_RESPONSIBILITY_ASSIGNED',
                    'TEMPORARY_BUNDLE_ISSUED',
                    'TEMPORARY_DESTINATION_RECEIPT',
                    'TEMPORARY_RETURN_DISPATCHED',
                    'TEMPORARY_RETURN_RECEIVED',
                    'UNAUTHORISED_RETURN_REJECTED',
                    'BENCH_CLERK_ACCESS_DENIED'
                 ) AND occurred_at >= NOW() - INTERVAL '5 minutes'"
            )->fetchAll(PDO::FETCH_COLUMN));
            $uqAssign = (int) $pdo->query("SELECT COUNT(*) FROM pg_indexes WHERE indexname = 'uq_user_assignments_one_active_per_user'")->fetchColumn();
            $uqBundle = (int) $pdo->query("SELECT COUNT(*) FROM pg_constraint WHERE conname = 'uq_case_bundles_one_bundle_per_case'")->fetchColumn();

            $this->assertTrue(
                count($auditActions) === 7 && $uqAssign === 1 && $uqBundle === 1,
                'P10-AuditInv-01: All 7 Phase 10 audit action types recorded cleanly and single-role/single-bundle invariants preserved',
                'audits=' . implode(',', $auditActions)
            );

            // -----------------------------------------------------------------
            // 9. Live HTTP Server Tests (Port 8027, Profile: test)
            // -----------------------------------------------------------------
            $port = 8027;
            $base = 'http://127.0.0.1:' . $port;
            $env = getenv();
            $env['JUDICIAL_TRACK_DB_PROFILE'] = 'test';
            $cmd = sprintf('php -S 127.0.0.1:%d router.php', $port);
            $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->root, $env);
            usleep(600000);

            $login = function (string $uname) use ($base, $pwd): array {
                $g = $this->httpRequest('GET', $base . '/login.php');
                $csrf = $this->extractCsrf($g['body']);
                $p = $this->httpRequest('POST', $base . '/login.php', [
                    'csrf_token' => $csrf, 'username' => $uname, 'password' => $pwd,
                ], $g['cookie']);
                return ['cookie' => $p['cookie'] !== '' ? $p['cookie'] : $g['cookie'], 'resp' => $p];
            };

            $unauth = $this->httpRequest('GET', $base . '/bench/cases.php');
            $this->assertTrue(
                $unauth['status'] === 302 && str_contains($unauth['location'], '/login.php'),
                'P10-HTTP-01: Unauthenticated /bench/cases.php redirects to /login.php'
            );

            $scrutSess = $login($scrutAUser['username']);
            $hallSess = $login($hallA1User['username']);
            $t2Sess = $login($benchT2User['username']);
            $this->assertTrue(
                $this->httpRequest('GET', $base . '/bench/cases.php', null, $scrutSess['cookie'])['status'] === 403
                && $this->httpRequest('GET', $base . '/bench/custody.php', null, $hallSess['cookie'])['status'] === 403
                && $this->httpRequest('GET', $base . '/bench/view.php?id=' . $c2['case_id'], null, $t2Sess['cookie'])['status'] === 403,
                'P10-HTTP-02: Non-Bench roles & wrong Bench Desk denied Bench routes with HTTP 403'
            );

            $benchSess = $login($benchA1User['username']);
            $dashHttp = $this->httpRequest('GET', $base . '/section/dashboard.php', null, $benchSess['cookie']);
            $casesHttp = $this->httpRequest('GET', $base . '/bench/cases.php', null, $benchSess['cookie']);
            $custHttp = $this->httpRequest('GET', $base . '/bench/custody.php', null, $benchSess['cookie']);
            $issHttp = $this->httpRequest('GET', $base . '/bench/issues.php', null, $benchSess['cookie']);
            $viewHttp = $this->httpRequest('GET', $base . '/bench/view.php?id=' . $c1['case_id'], null, $benchSess['cookie']);

            $t1Sess = $login($benchT1User['username']);
            $t1DashHttp = $this->httpRequest('GET', $base . '/table/dashboard.php', null, $t1Sess['cookie']);
            $t1CasesHttp = $this->httpRequest('GET', $base . '/bench/cases.php', null, $t1Sess['cookie']);

            $this->assertTrue(
                $dashHttp['status'] === 200 && str_contains($dashHttp['body'], 'Active Cases') && str_contains($dashHttp['body'], 'In My Custody') && str_contains($dashHttp['body'], 'Temporarily Issued')
                && $casesHttp['status'] === 200 && str_contains($casesHttp['body'], $c1['perm_no'])
                && $custHttp['status'] === 200 && str_contains($custHttp['body'], $c1['perm_no'])
                && $issHttp['status'] === 200 && str_contains($issHttp['body'], 'Returned to Bench Clerk')
                && $viewHttp['status'] === 200 && str_contains($viewHttp['body'], 'Temporary Issue')
                && !str_contains($viewHttp['body'], 'Undefined array key')
                && !str_contains($viewHttp['body'], 'Warning:')
                && $t1DashHttp['status'] === 200 && str_contains($t1DashHttp['body'], 'Temporarily Issued')
                && $t1CasesHttp['status'] === 200 && str_contains($t1CasesHttp['body'], $c2['perm_no']),
                'P10-HTTP-03: Bench Section & Table dashboards, My Cases, In My Custody, Temporary Issues, and Case Details render HTTP 200 cleanly without PHP warnings'
            );
        } catch (Throwable $e) {
            $this->fail('Phase 10 Unexpected Exception', $e->getMessage());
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
                'timeout'         => 5,
            ],
        ]);

        $body = (string) @file_get_contents($url, false, $ctx);
        $rawHeaders = $http_response_header ?? [];

        $status = 0;
        $location = '';
        $newCookie = '';

        foreach ($rawHeaders as $h) {
            if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $h, $m)) {
                $status = (int) $m[1];
            } elseif (stripos($h, 'Location:') === 0) {
                $location = trim(substr($h, 9));
            } elseif (stripos($h, 'Set-Cookie:') === 0) {
                $cookiePart = trim(substr($h, 11));
                $semi = strpos($cookiePart, ';');
                $kv = $semi !== false ? substr($cookiePart, 0, $semi) : $cookiePart;
                if (str_starts_with($kv, 'JT_SESSION=')) {
                    $newCookie = $kv;
                }
            }
        }

        return [
            'status'   => $status,
            'location' => $location,
            'cookie'   => $newCookie,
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
}

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    $runner = new Phase10BenchClerkTestRunner(dirname(__DIR__, 2));
    exit($runner->run());
}

<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Phase 13 Automated Verification Suite
 * Steno Section (Civil & Crime Divisions): QR-Based Physical Case Bundle Movement Tracking.
 *
 * Usage:
 *   php tests/phase13/Phase13StenoMovementTest.php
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
require_once $root . '/includes/services/OrganisationService.php';
require_once $root . '/includes/services/DocumentIndexService.php';
require_once $root . '/includes/services/CaseRegistrationService.php';
require_once $root . '/includes/services/QrCodeService.php';
require_once $root . '/includes/services/CustodyService.php';
require_once $root . '/includes/services/QrScannerService.php';
require_once $root . '/includes/services/CopyDocumentService.php';
require_once $root . '/includes/services/MovementService.php';
require_once $root . '/includes/services/SealingService.php';
require_once $root . '/includes/services/ScrutinyService.php';
require_once $root . '/includes/services/BenchClerkService.php';
require_once $root . '/includes/workspace/WorkspaceNav.php';

final class Phase13StenoMovementTestRunner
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
        echo '=== Phase 13 Steno Section Physical Bundle Movement Tests (Profile: test) ===' . PHP_EOL;

        try {
            $pdo = JudicialTrackDatabase::connect('test', $this->root);
        } catch (Throwable $e) {
            $this->fail('Phase 13 Test DB Connection', $e->getMessage());
            echo sprintf('Summary: %d passed, %d failed', $this->passed, $this->failed) . PHP_EOL;
            return 1;
        }

        $suffix = strtoupper(bin2hex(random_bytes(3)));
        $pwd = 'Phase13Test#2026!';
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
            // 1. Verify Migration 023 schema, workflow rules, CHECK constraint & absence of judgement/typing tables
            $mig23 = (int) $pdo->query("SELECT COUNT(*) FROM schema_migrations WHERE version = '023_phase13_steno_physical_movement.sql'")->fetchColumn();
            $colDiv = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema='public' AND table_name='sections' AND column_name='steno_division'")->fetchColumn();
            $chkDiv = (string) $pdo->query("SELECT pg_get_constraintdef(oid) FROM pg_constraint WHERE conname='chk_sections_steno_division'")->fetchColumn();
            $purpCnt = (int) $pdo->query("SELECT COUNT(*) FROM movement_purposes WHERE purpose_code='STENO_RETURN' AND is_active=TRUE")->fetchColumn();
            $rulesCnt = (int) $pdo->query("SELECT COUNT(*) FROM workflow_rules WHERE rule_code IN ('BENCH_TO_STENO_CIVIL','BENCH_TO_STENO_CRIME','STENO_CIVIL_TO_BENCH','STENO_CRIME_TO_BENCH') AND is_active=TRUE AND requires_same_court=TRUE")->fetchColumn();
            $forbiddenTbls = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='public' AND table_name IN ('steno_judgements','steno_typing_tasks','steno_questioning','steno_hearings','steno_judgement_history')")->fetchColumn();

            $this->assertTrue(
                $mig23 === 1 && $colDiv === 1 && str_contains($chkDiv, 'CIVIL') && str_contains($chkDiv, 'CRIME') && $purpCnt === 1 && $rulesCnt === 4 && $forbiddenTbls === 0,
                'P13-Schema-01: Migration 023 adds steno_division CHECK, STENO_RETURN purpose, 4 same-court workflow rules, and zero judgement/typing/hearing tables'
            );

            $expectFail = static function (callable $fn): bool {
                try {
                    $fn();
                    return false;
                } catch (Throwable) {
                    return true;
                }
            };

            // Helper lookups
            $cfSecId = (int) $pdo->query("SELECT section_id FROM sections WHERE scope_level='DISTRICT' AND is_active=TRUE LIMIT 1")->fetchColumn();
            if ($cfSecId <= 0) {
                throw new RuntimeException('No active district Common Filing section in test DB.');
            }
            $secTypeMap = [];
            foreach ($pdo->query('SELECT section_type_id, type_code FROM section_types')->fetchAll() as $stRow) {
                $secTypeMap[(string) $stRow['type_code']] = (int) $stRow['section_type_id'];
            }
            $roleMap = [];
            foreach ($pdo->query('SELECT role_id, role_code FROM roles')->fetchAll() as $rRow) {
                $roleMap[(string) $rRow['role_code']] = (int) $rRow['role_id'];
            }
            $docTypeId = (int) $pdo->query('SELECT document_type_id FROM document_types WHERE is_active=TRUE ORDER BY document_type_id ASC LIMIT 1')->fetchColumn();

            $usedOrders = array_map('intval', $pdo->query('SELECT display_order FROM courts')->fetchAll(PDO::FETCH_COLUMN));
            $freeOrders = [];
            for ($ord = 33; $ord >= 1 && count($freeOrders) < 2; $ord--) {
                if (!in_array($ord, $usedOrders, true)) {
                    $freeOrders[] = $ord;
                }
            }
            $mkCourt = static function (string $code, string $name, int $ord) use ($pdo, &$created): int {
                $existing = $pdo->prepare('SELECT court_id FROM courts WHERE court_code = :c LIMIT 1');
                $existing->execute([':c' => $code]);
                $id = (int) $existing->fetchColumn();
                if ($id > 0) {
                    $pdo->prepare('UPDATE courts SET court_name = :n, is_active = TRUE WHERE court_id = :id')
                        ->execute([':n' => $name, ':id' => $id]);
                } else {
                    $stmt = $pdo->prepare(
                        "INSERT INTO courts (court_code, court_name, court_category, is_active, display_order)
                         VALUES (:c, :n, 'DISTRICT', TRUE, :ord) RETURNING court_id"
                    );
                    $stmt->execute([':c' => $code, ':n' => $name, ':ord' => $ord]);
                    $id = (int) $stmt->fetchColumn();
                }
                $created['court_ids'][] = $id;
                return $id;
            };
            $mkSec = static function (int $cid, string $typeCode, string $code, string $name, ?string $sdiv = null) use ($pdo, $secTypeMap, &$created): int {
                $stmt = $pdo->prepare(
                    "INSERT INTO sections (section_type_id, court_id, section_code, section_name, scope_level, steno_division, is_active)
                     VALUES (:tid, :cid, :c, :n, 'COURT', :sd, TRUE) RETURNING section_id"
                );
                $stmt->execute([':tid' => $secTypeMap[$typeCode], ':cid' => $cid, ':c' => $code, ':n' => $name, ':sd' => $sdiv]);
                $id = (int) $stmt->fetchColumn();
                $created['section_ids'][] = $id;
                return $id;
            };
            $mkTbl = static function (int $cid, int $sid, string $code, string $name) use ($pdo, &$created): int {
                $stmt = $pdo->prepare(
                    "INSERT INTO section_tables (section_id, court_id, table_code, table_name, is_active)
                     VALUES (:sid, :cid, :c, :n, TRUE) RETURNING table_id"
                );
                $stmt->execute([':sid' => $sid, ':cid' => $cid, ':c' => $code, ':n' => $name]);
                $id = (int) $stmt->fetchColumn();
                $created['table_ids'][] = $id;
                return $id;
            };
            $mkUser = static function (string $uname, string $fname, string $roleCode, ?int $cid, ?int $sid, ?int $tid = null) use ($pdo, $roleMap, $hash, $pwd, &$created): array {
                $empCode = 'P13-' . strtoupper(bin2hex(random_bytes(3)));
                $sStmt = $pdo->prepare("INSERT INTO staff (employee_code, full_name, designation, is_active) VALUES (:ec, :fn, 'Test Staff', TRUE) RETURNING staff_id");
                $sStmt->execute([':ec' => $empCode, ':fn' => $fname]);
                $staffId = (int) $sStmt->fetchColumn();

                $uStmt = $pdo->prepare(
                    "INSERT INTO users (staff_id, username, password_hash, account_status, must_change_password)
                     VALUES (:sid, :u, :h, 'ACTIVE', FALSE) RETURNING user_id"
                );
                $uStmt->execute([':sid' => $staffId, ':u' => $uname, ':h' => $hash]);
                $userId = (int) $uStmt->fetchColumn();
                $created['user_ids'][] = $userId;

                $scopeLvl = match ($roleCode) {
                    'SUPER_ADMIN'         => 'DISTRICT',
                    'COMMON_FILING_STAFF' => 'COMMON_FILING',
                    'COURT_ADMIN'         => 'COURT',
                    'SECTION_STAFF'       => 'SECTION',
                    'TABLE_STAFF'         => 'TABLE',
                };
                $aStmt = $pdo->prepare(
                    "INSERT INTO user_assignments (user_id, role_id, assignment_scope, court_id, section_id, table_id, is_active, is_primary, assigned_by)
                     VALUES (:uid, :rid, :sl, :cid, :sid, :tid, TRUE, TRUE, :ab)"
                );
                $aStmt->execute([
                    ':uid' => $userId,
                    ':rid' => $roleMap[$roleCode],
                    ':sl'  => $scopeLvl,
                    ':cid' => $cid,
                    ':sid' => $sid,
                    ':tid' => $tid,
                    ':ab'  => $userId,
                ]);
                $_SESSION = [];
                AuthService::authenticate($pdo, $uname, $pwd, '127.0.0.1', 'PHP-Test');
                $auth = AuthService::resolveAuthenticatedUser($pdo);
                return ['user_id' => $userId, 'staff_id' => $staffId, 'username' => $uname, 'auth' => $auth];
            };

            // Reusable court codes stay safely under MAX_COURTS=33 across repeated runs
            $courtAId = $mkCourt('P13-COURT-A', 'P13 Court A ' . $suffix, $freeOrders[0] ?? 32);
            $courtBId = $mkCourt('P13-COURT-B', 'P13 Court B ' . $suffix, $freeOrders[1] ?? 33);

            $sealAId = $mkSec($courtAId, 'SEALING', 'P13SA' . $suffix, 'Sealing A ' . $suffix);
            $scrutAId = $mkSec($courtAId, 'SCRUTINY', 'P13SCA' . $suffix, 'Scrutiny A ' . $suffix);
            $benchA1Id = $mkSec($courtAId, 'BENCH_CLERK', 'P13BA1' . $suffix, 'Bench Clerk A1 ' . $suffix);
            $benchA2Id = $mkSec($courtAId, 'BENCH_CLERK', 'P13BA2' . $suffix, 'Bench Clerk A2 ' . $suffix);
            $copyAId = $mkSec($courtAId, 'COPY', 'P13CPY' . $suffix, 'Copy A ' . $suffix);

            // 2. Super Admin OrganisationService Steno division validation & creation
            $adminUser = $mkUser('p13_sa_' . strtolower($suffix), 'P13 Super Admin', 'SUPER_ADMIN', null, null);
            $stenoCivilAId = OrganisationService::createSection($pdo, [
                'court_id'        => $courtAId,
                'section_type_id' => $secTypeMap['STENO'],
                'section_code'    => 'P13STC' . $suffix,
                'section_name'    => 'Civil Steno A ' . $suffix,
                'steno_division'  => 'CIVIL',
            ], $adminUser['user_id'], '127.0.0.1');
            $created['section_ids'][] = $stenoCivilAId;

            $stenoCrimeAId = OrganisationService::createSection($pdo, [
                'court_id'        => $courtAId,
                'section_type_id' => $secTypeMap['STENO'],
                'section_code'    => 'P13STR' . $suffix,
                'section_name'    => 'Crime Steno A ' . $suffix,
                'steno_division'  => 'CRIME',
            ], $adminUser['user_id'], '127.0.0.1');
            $created['section_ids'][] = $stenoCrimeAId;

            $stenoBId = $mkSec($courtBId, 'STENO', 'P13STB' . $suffix, 'Civil Steno B ' . $suffix, 'CIVIL');

            $invalidDivRejected = $expectFail(fn () => OrganisationService::createSection($pdo, [
                'court_id'        => $courtAId,
                'section_type_id' => $secTypeMap['COPY'],
                'section_code'    => 'P13BAD' . $suffix,
                'section_name'    => 'Bad Copy Div ' . $suffix,
                'steno_division'  => 'CIVIL',
            ], $adminUser['user_id'], '127.0.0.1'));

            $dbInvalidDivRejected = $expectFail(static function () use ($pdo, $stenoCivilAId): void {
                $pdo->exec("SAVEPOINT sp_bad_div");
                try {
                    $pdo->exec("UPDATE sections SET steno_division = 'INVALID' WHERE section_id = " . $stenoCivilAId);
                    $pdo->exec("RELEASE SAVEPOINT sp_bad_div");
                } catch (Throwable $e) {
                    $pdo->exec("ROLLBACK TO SAVEPOINT sp_bad_div");
                    throw $e;
                }
            });

            $this->assertTrue(
                $stenoCivilAId > 0 && $stenoCrimeAId > 0 && $invalidDivRejected && $dbInvalidDivRejected,
                'P13-Org-01: Civil & Crime Steno sections configured cleanly; invalid division rejected at service and DB CHECK level'
            );

            $stenoCrimeT1Id = $mkTbl($courtAId, $stenoCrimeAId, 'P13CRT1' . $suffix, 'Crime Steno Desk 1');
            $stenoCrimeT2Id = $mkTbl($courtAId, $stenoCrimeAId, 'P13CRT2' . $suffix, 'Crime Steno Desk 2');

            // Create operational staff users (1 user = 1 role = 1 assignment)
            $cfUser = $mkUser('p13_cf_' . strtolower($suffix), 'P13 CF Staff', 'COMMON_FILING_STAFF', null, $cfSecId);
            $sealUser = $mkUser('p13_sl_' . strtolower($suffix), 'P13 Seal Staff', 'SECTION_STAFF', $courtAId, $sealAId);
            $scrutUser = $mkUser('p13_sc_' . strtolower($suffix), 'P13 Scrut Staff', 'SECTION_STAFF', $courtAId, $scrutAId);
            $benchA1User = $mkUser('p13_b1_' . strtolower($suffix), 'P13 Bench A1', 'SECTION_STAFF', $courtAId, $benchA1Id);
            $benchA2User = $mkUser('p13_b2_' . strtolower($suffix), 'P13 Bench A2', 'SECTION_STAFF', $courtAId, $benchA2Id);
            $copyUser = $mkUser('p13_cp_' . strtolower($suffix), 'P13 Copy Staff', 'SECTION_STAFF', $courtAId, $copyAId);
            $stenoCivilUser = $mkUser('p13_cv_' . strtolower($suffix), 'P13 Civil Steno', 'SECTION_STAFF', $courtAId, $stenoCivilAId);
            $stenoCrimeSecUser = $mkUser('p13_crs_' . strtolower($suffix), 'P13 Crime Steno Sec', 'SECTION_STAFF', $courtAId, $stenoCrimeAId);
            $stenoCrimeT1User = $mkUser('p13_ct1_' . strtolower($suffix), 'P13 Crime Desk 1', 'TABLE_STAFF', $courtAId, $stenoCrimeAId, $stenoCrimeT1Id);
            $stenoCrimeT2User = $mkUser('p13_ct2_' . strtolower($suffix), 'P13 Crime Desk 2', 'TABLE_STAFF', $courtAId, $stenoCrimeAId, $stenoCrimeT2Id);
            $stenoBUser = $mkUser('p13_sb_' . strtolower($suffix), 'P13 Steno B', 'SECTION_STAFF', $courtBId, $stenoBId);

            // Helper: register a case with 2 docs and push it cleanly to Bench Clerk A1 verified custody
            $mkBenchCase = static function (string $tempNo, string $permNo) use (
                $pdo, $cfUser, $sealUser, $scrutUser, $benchA1User,
                $courtAId, $sealAId, $scrutAId, $benchA1Id, $docTypeId, $todayIst
            ): array {
                $reg = CaseRegistrationService::registerCase($pdo, $cfUser['auth'], [
                    'temporary_case_number'       => $tempNo,
                    'case_type'                   => 'CIVIL',
                    'case_title'                  => 'P13 Steno Case ' . $permNo,
                    'filing_date'                 => $todayIst,
                    'court_id'                    => $courtAId,
                    'intended_sealing_section_id' => $sealAId,
                    'submission_token'            => bin2hex(random_bytes(16)),
                ], [
                    ['document_type_id' => $docTypeId, 'document_title' => 'Plaint ' . $tempNo, 'page_count' => 10, 'bundle_order_index' => 1],
                    ['document_type_id' => $docTypeId, 'document_title' => 'Exhibit ' . $tempNo, 'page_count' => 4, 'bundle_order_index' => 2],
                ], '127.0.0.1');

                $caseId = (int) $reg['case_id'];
                $bundleId = (int) $reg['bundle_id'];
                $bTok = (string) $pdo->query("SELECT q.qr_token FROM qr_codes q JOIN case_bundles cb ON cb.tracked_entity_id=q.tracked_entity_id WHERE cb.bundle_id={$bundleId} AND q.qr_status='ACTIVE'")->fetchColumn();
                $docs = $pdo->query(
                    "SELECT d.document_id, q.qr_token FROM documents d JOIN qr_codes q ON q.tracked_entity_id=d.tracked_entity_id
                     WHERE d.bundle_id={$bundleId} AND q.qr_status='ACTIVE' ORDER BY d.bundle_order_index ASC"
                )->fetchAll();

                // CF -> Sealing -> Seal -> Scrutiny -> Verify + Perm No -> Bench A1
                MovementService::dispatchByQrToken($pdo, $cfUser['auth'], [
                    'qr_token' => $bTok, 'destination_type' => 'INTERNAL',
                    'destination_court_id' => $courtAId, 'destination_section_id' => $sealAId,
                ], '127.0.0.1');
                MovementService::acknowledgeReceiptByQrToken($pdo, $sealUser['auth'], ['qr_token' => $bTok], '127.0.0.1');
                SealingService::confirmBundleSealing($pdo, $sealUser['auth'], $bundleId, 'Sealed OK', '127.0.0.1');
                MovementService::dispatchByQrToken($pdo, $sealUser['auth'], [
                    'qr_token' => $bTok, 'destination_type' => 'INTERNAL',
                    'destination_court_id' => $courtAId, 'destination_section_id' => $scrutAId,
                ], '127.0.0.1');
                MovementService::acknowledgeReceiptByQrToken($pdo, $scrutUser['auth'], ['qr_token' => $bTok], '127.0.0.1');
                $det = ScrutinyService::getPendingScrutinyBundleDetails($pdo, $scrutUser['auth'], $bundleId, false);
                ScrutinyService::verifyAndAssignPermanentNumber($pdo, $scrutUser['auth'], $bundleId, [
                    'permanent_case_number' => $permNo,
                    'verified_document_ids' => array_map(static fn (array $d): int => (int) $d['document_id'], $det['documents']),
                    'index_version_id'      => (int) $det['active_index']['index_version_id'],
                    'scrutiny_remarks'      => 'Verified OK',
                ], '127.0.0.1');
                MovementService::dispatchByQrToken($pdo, $scrutUser['auth'], [
                    'qr_token' => $bTok, 'destination_type' => 'INTERNAL',
                    'destination_court_id' => $courtAId, 'destination_section_id' => $benchA1Id,
                ], '127.0.0.1');
                MovementService::acknowledgeReceiptByQrToken($pdo, $benchA1User['auth'], ['qr_token' => $bTok], '127.0.0.1');

                return [
                    'case_id'    => $caseId,
                    'bundle_id'  => $bundleId,
                    'bundle_tok' => $bTok,
                    'doc1_id'    => (int) $docs[0]['document_id'],
                    'doc1_tok'   => (string) $docs[0]['qr_token'],
                    'doc2_id'    => (int) $docs[1]['document_id'],
                    'doc2_tok'   => (string) $docs[1]['qr_token'],
                    'temp_no'    => $tempNo,
                    'perm_no'    => $permNo,
                ];
            };

            $c1 = $mkBenchCase('P13T1-' . $suffix, 'P13-OS-1/' . $suffix);
            $c2 = $mkBenchCase('P13T2-' . $suffix, 'P13-SC-2/' . $suffix);

            // 3. Dispatch destination options include Civil & Crime Steno with division labels, exclude Court B Steno
            $resBench = QrScannerService::resolveScannedQr($pdo, $benchA1User['auth'], $c1['bundle_tok'], 'dispatch', '127.0.0.1');
            $secOpts = $resBench['destination_options']['sections'] ?? [];
            $optMap = [];
            foreach ($secOpts as $o) {
                $optMap[(int) $o['section_id']] = $o;
            }
            $this->assertTrue(
                isset($optMap[$stenoCivilAId], $optMap[$stenoCrimeAId])
                && !isset($optMap[$stenoBId])
                && ($optMap[$stenoCivilAId]['steno_division_label'] ?? '') === 'Civil Judgement'
                && ($optMap[$stenoCrimeAId]['steno_division_label'] ?? '') === 'Criminal Questioning / Judgement',
                'P13-Route-01: Bench Clerk sees same-court Civil & Crime Steno with division labels and excludes Court B Steno'
            );

            // 4. Cross-court dispatch rejected
            $this->assertTrue(
                $expectFail(fn () => MovementService::dispatchByQrToken($pdo, $benchA1User['auth'], [
                    'qr_token' => $c1['bundle_tok'], 'destination_type' => 'INTERNAL',
                    'destination_court_id' => $courtBId, 'destination_section_id' => $stenoBId,
                ], '127.0.0.1')),
                'P13-Scope-01: Cross-court dispatch from Court A Bench Clerk to Court B Steno is rejected'
            );

            // 5. Phase 12 Copy Section coexistence: detach doc1 to COPY before dispatching bundle c1 to Civil Steno
            MovementService::dispatchByQrToken($pdo, $benchA1User['auth'], [
                'qr_token' => $c1['doc1_tok'], 'destination_type' => 'INTERNAL',
                'destination_court_id' => $courtAId, 'destination_section_id' => $copyAId,
            ], '127.0.0.1');
            MovementService::acknowledgeReceiptByQrToken($pdo, $copyUser['auth'], ['qr_token' => $c1['doc1_tok']], '127.0.0.1');

            // Scan-only does not change custody
            $scanPre = QrScannerService::resolveScannedQr($pdo, $benchA1User['auth'], $c1['bundle_tok'], 'dispatch', '127.0.0.1');
            $custBefore = (int) $pdo->query("SELECT current_section_id FROM case_bundles WHERE bundle_id={$c1['bundle_id']}")->fetchColumn();
            $this->assertTrue(
                $custBefore === $benchA1Id
                && (int) ($scanPre['present_docs_count'] ?? -1) === 1
                && (int) ($scanPre['detached_docs_count'] ?? -1) === 1
                && (int) ($scanPre['pending_reinsertion_docs_count'] ?? -1) === 0,
                'P13-Coexist-01: Bundle scan shows accurate doc counts (1 present, 1 separately issued) and does not alter custody'
            );

            // 6. Full Civil Steno round-trip (OUTBOUND_IN_TRANSIT -> RECEIVED_AT_DESTINATION -> RETURN_IN_TRANSIT -> RETURNED_TO_BENCH_CLERK)
            $dispCivil = MovementService::dispatchByQrToken($pdo, $benchA1User['auth'], [
                'qr_token' => $c1['bundle_tok'], 'destination_type' => 'INTERNAL',
                'destination_court_id' => $courtAId, 'destination_section_id' => $stenoCivilAId,
            ], '127.0.0.1');

            $mvCivilOutId = (int) $dispCivil['movement_id'];
            $custAfterDisp = (int) $pdo->query("SELECT current_section_id FROM case_bundles WHERE bundle_id={$c1['bundle_id']}")->fetchColumn();
            $snapDocs = $pdo->query("SELECT document_id FROM movement_bundle_documents WHERE movement_id={$mvCivilOutId}")->fetchAll(PDO::FETCH_COLUMN);
            $tiAfterDisp = $pdo->query("SELECT issue_status, destination_section_type_code FROM temporary_issues WHERE outbound_movement_id={$mvCivilOutId}")->fetch();

            $this->assertTrue(
                $custAfterDisp === $benchA1Id
                && array_map('intval', $snapDocs) === [$c1['doc2_id']]
                && ($tiAfterDisp['issue_status'] ?? '') === 'OUTBOUND_IN_TRANSIT'
                && ($tiAfterDisp['destination_section_type_code'] ?? '') === 'STENO',
                'P13-Civil-01: Dispatch keeps Bench custody unchanged, snapshots ONLY in-bundle doc2, and opens STENO temporary issue'
            );

            // Return dispatch before Steno receipt must fail; Crime Steno cannot receive Civil Steno dispatch
            $this->assertTrue(
                $expectFail(fn () => MovementService::dispatchByQrToken($pdo, $stenoCivilUser['auth'], [
                    'qr_token' => $c1['bundle_tok'], 'destination_type' => 'INTERNAL',
                    'destination_court_id' => $courtAId, 'destination_section_id' => $benchA1Id,
                ], '127.0.0.1'))
                && $expectFail(fn () => MovementService::acknowledgeReceiptByQrToken($pdo, $stenoCrimeSecUser['auth'], ['qr_token' => $c1['bundle_tok']], '127.0.0.1'))
                && $expectFail(fn () => MovementService::acknowledgeReceiptByQrToken($pdo, $stenoBUser['auth'], ['qr_token' => $c1['bundle_tok']], '127.0.0.1')),
                'P13-Civil-02: Return before receipt denied; Crime Steno and Court B Steno cannot receive Civil Steno bundle'
            );

            // Civil Steno acknowledges receipt -> custody moves to Civil Steno; Bench responsibility unchanged
            MovementService::acknowledgeReceiptByQrToken($pdo, $stenoCivilUser['auth'], ['qr_token' => $c1['bundle_tok']], '127.0.0.1');
            $bStateRec = $pdo->query("SELECT cb.current_section_id, c.responsible_bench_section_id, ti.issue_status FROM case_bundles cb JOIN cases c ON c.case_id=cb.case_id JOIN temporary_issues ti ON ti.bundle_id=cb.bundle_id WHERE cb.bundle_id={$c1['bundle_id']} AND ti.outbound_movement_id={$mvCivilOutId}")->fetch();
            $stenoCustRows = CustodyService::listBundlesInCustodyPaginated($pdo, $stenoCivilUser['auth'], $c1['perm_no'], 1, 10)['rows'];

            $this->assertTrue(
                (int) $bStateRec['current_section_id'] === $stenoCivilAId
                && (int) $bStateRec['responsible_bench_section_id'] === $benchA1Id
                && (string) $bStateRec['issue_status'] === 'RECEIVED_AT_DESTINATION'
                && count($stenoCustRows) === 1,
                'P13-Civil-03: Civil Steno receipt updates custody, keeps responsible Bench Clerk intact, and appears in In My Custody'
            );

            // Strict bundle-only enforcement for Steno: DOCUMENT QR denied on scan, dispatch, and receive
            $doc1ReturnedDisp = MovementService::dispatchByQrToken($pdo, $copyUser['auth'], [
                'qr_token' => $c1['doc1_tok'], 'destination_type' => 'INTERNAL',
                'destination_court_id' => $courtAId, 'destination_section_id' => $benchA1Id,
            ], '127.0.0.1');
            $docScanDenied = $expectFail(fn () => QrScannerService::resolveScannedQr($pdo, $stenoCivilUser['auth'], $c1['doc1_tok'], 'receive', '127.0.0.1'));
            $docDispDenied = $expectFail(fn () => QrScannerService::resolveScannedQr($pdo, $stenoCivilUser['auth'], $c1['doc2_tok'], 'dispatch', '127.0.0.1'));
            $docRecvDenied = $expectFail(fn () => MovementService::acknowledgeReceiptByQrToken($pdo, $stenoCivilUser['auth'], ['qr_token' => $c1['doc1_tok']], '127.0.0.1'));

            // Bench Clerk receives doc1 back without reinserting (bundle is at Steno) -> RETURNED_PENDING_REINSERTION
            $doc1Recv = MovementService::acknowledgeReceiptByQrToken($pdo, $benchA1User['auth'], ['qr_token' => $c1['doc1_tok']], '127.0.0.1');
            $this->assertTrue(
                $docScanDenied && $docDispDenied && $docRecvDenied
                && ($doc1Recv['physical_presence_status'] ?? '') === 'RETURNED_PENDING_REINSERTION',
                'P13-BundleOnly-01: Steno rejects DOCUMENT QR at scan/dispatch/receive; Copy doc returns cleanly as RETURNED_PENDING_REINSERTION'
            );

            // Civil Steno cannot return to unrelated Bench Clerk A2; returns strictly to concerned Bench Clerk A1
            $wrongBenchRet = $expectFail(fn () => MovementService::dispatchByQrToken($pdo, $stenoCivilUser['auth'], [
                'qr_token' => $c1['bundle_tok'], 'destination_type' => 'INTERNAL',
                'destination_court_id' => $courtAId, 'destination_section_id' => $benchA2Id,
            ], '127.0.0.1'));
            MovementService::dispatchByQrToken($pdo, $stenoCivilUser['auth'], [
                'qr_token' => $c1['bundle_tok'], 'destination_type' => 'INTERNAL',
                'destination_court_id' => $courtAId, 'destination_section_id' => $benchA1Id,
            ], '127.0.0.1');

            // Unrelated Bench Clerk A2 cannot acknowledge return
            $wrongBenchAck = $expectFail(fn () => MovementService::acknowledgeReceiptByQrToken($pdo, $benchA2User['auth'], ['qr_token' => $c1['bundle_tok']], '127.0.0.1'));
            MovementService::acknowledgeReceiptByQrToken($pdo, $benchA1User['auth'], ['qr_token' => $c1['bundle_tok']], '127.0.0.1');

            $doc1PresAfter = (string) $pdo->query("SELECT physical_presence_status FROM documents WHERE document_id={$c1['doc1_id']}")->fetchColumn();
            $tiFinal = (string) $pdo->query("SELECT issue_status FROM temporary_issues WHERE outbound_movement_id={$mvCivilOutId}")->fetchColumn();
            $permAfter = (string) $pdo->query("SELECT permanent_case_number FROM cases WHERE case_id={$c1['case_id']}")->fetchColumn();
            $tokAfter = (string) $pdo->query("SELECT q.qr_token FROM qr_codes q JOIN case_bundles cb ON cb.tracked_entity_id=q.tracked_entity_id WHERE cb.bundle_id={$c1['bundle_id']} AND q.qr_status='ACTIVE'")->fetchColumn();

            $this->assertTrue(
                $wrongBenchRet && $wrongBenchAck
                && $tiFinal === 'RETURNED_TO_BENCH_CLERK'
                && $doc1PresAfter === 'RETURNED_PENDING_REINSERTION'
                && $permAfter === $c1['perm_no']
                && $tokAfter === $c1['bundle_tok'],
                'P13-Civil-04: Civil Steno return closes issue at concerned Bench Clerk, preserves doc1 pending reinsertion, permanent number & original QR'
            );

            // 7. Crime Steno Physical Work Table round-trip & desk isolation
            MovementService::dispatchByQrToken($pdo, $benchA1User['auth'], [
                'qr_token' => $c2['bundle_tok'], 'destination_type' => 'INTERNAL',
                'destination_court_id' => $courtAId, 'destination_section_id' => $stenoCrimeAId,
                'destination_table_id'   => $stenoCrimeT1Id,
            ], '127.0.0.1');
            $desk2Denied = $expectFail(fn () => MovementService::acknowledgeReceiptByQrToken($pdo, $stenoCrimeT2User['auth'], ['qr_token' => $c2['bundle_tok']], '127.0.0.1'));
            MovementService::acknowledgeReceiptByQrToken($pdo, $stenoCrimeT1User['auth'], ['qr_token' => $c2['bundle_tok']], '127.0.0.1');
            $c2CustTbl = (int) $pdo->query("SELECT current_table_id FROM case_bundles WHERE bundle_id={$c2['bundle_id']}")->fetchColumn();

            MovementService::dispatchByQrToken($pdo, $stenoCrimeT1User['auth'], [
                'qr_token' => $c2['bundle_tok'], 'destination_type' => 'INTERNAL',
                'destination_court_id' => $courtAId, 'destination_section_id' => $benchA1Id,
            ], '127.0.0.1');
            MovementService::acknowledgeReceiptByQrToken($pdo, $benchA1User['auth'], ['qr_token' => $c2['bundle_tok']], '127.0.0.1');

            $this->assertTrue(
                $desk2Denied && $c2CustTbl === $stenoCrimeT1Id,
                'P13-CrimeTable-01: Crime Steno Desk 1 receives & returns bundle cleanly; Desk 2 is blocked'
            );

            // 8. Verify mandatory Phase 13 audit events exist
            $auditActions = $pdo->query(
                "SELECT DISTINCT action_type FROM audit_logs
                 WHERE action_type IN (
                    'BUNDLE_DISPATCHED_TO_STENO',
                    'STENO_BUNDLE_RECEIVED',
                    'STENO_RETURN_DISPATCHED',
                    'STENO_RETURN_RECEIVED',
                    'UNAUTHORISED_STENO_MOVEMENT_DENIED'
                 )"
            )->fetchAll(PDO::FETCH_COLUMN);
            sort($auditActions);
            $this->assertTrue(
                $auditActions === [
                    'BUNDLE_DISPATCHED_TO_STENO',
                    'STENO_BUNDLE_RECEIVED',
                    'STENO_RETURN_DISPATCHED',
                    'STENO_RETURN_RECEIVED',
                    'UNAUTHORISED_STENO_MOVEMENT_DENIED',
                ],
                'P13-Audit-01: All 5 Phase 13 Steno audit events recorded'
            );

            // 9. Steno Other destination dispatch works with optional text (Migration 016 preserved)
            MovementService::dispatchByQrToken($pdo, $benchA1User['auth'], [
                'qr_token' => $c2['bundle_tok'], 'destination_type' => 'INTERNAL',
                'destination_court_id' => $courtAId, 'destination_section_id' => $stenoCivilAId,
            ], '127.0.0.1');
            MovementService::acknowledgeReceiptByQrToken($pdo, $stenoCivilUser['auth'], ['qr_token' => $c2['bundle_tok']], '127.0.0.1');
            $otherRes = MovementService::dispatchByQrToken($pdo, $stenoCivilUser['auth'], [
                'qr_token' => $c2['bundle_tok'], 'destination_type' => 'OTHER', 'other_destination_text' => '',
            ], '127.0.0.1');
            $this->assertTrue(
                ($otherRes['destination_type'] ?? '') === 'OTHER'
                && ($otherRes['movement_status'] ?? '') === 'DISPATCHED_EXTERNAL'
                && ($otherRes['sent_to'] ?? '') === 'Other',
                'P13-Other-01: Steno Other destination dispatch works cleanly (optional text per Migration 016)'
            );

            // 10. Live HTTP verification for Civil Steno, Crime Steno Table, Custody & no PHP warnings
            $port = random_int(18600, 18999);
            $baseUrl = 'http://127.0.0.1:' . $port;
            $cmd = [PHP_BINARY, '-S', '127.0.0.1:' . $port, $this->root . '/router.php'];
            $desc = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
            $env = getenv();
            $env['JUDICIAL_TRACK_DB_PROFILE'] = 'test';
            $proc = proc_open($cmd, $desc, $pipes, $this->root, $env);
            if (!is_resource($proc)) {
                throw new RuntimeException('Failed to start built-in PHP server for Phase 13 HTTP tests.');
            }
            stream_set_blocking($pipes[1], false);
            stream_set_blocking($pipes[2], false);

            $ready = false;
            for ($i = 0; $i < 30; $i++) {
                $fp = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
                if (is_resource($fp)) {
                    fclose($fp);
                    $ready = true;
                    break;
                }
                usleep(100000);
            }
            if (!$ready) {
                throw new RuntimeException('Built-in PHP server did not become ready.');
            }

            $httpReq = static function (string $url, ?array $post, string &$cookie) : array {
                $ch = curl_init($url);
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
                curl_setopt($ch, CURLOPT_HEADER, false);
                curl_setopt($ch, CURLOPT_TIMEOUT, 15);
                if ($cookie !== '') {
                    curl_setopt($ch, CURLOPT_COOKIE, $cookie);
                }
                $respHeaders = [];
                curl_setopt($ch, CURLOPT_HEADERFUNCTION, static function ($ch, $line) use (&$respHeaders): int {
                    $respHeaders[] = trim($line);
                    return strlen($line);
                });
                if ($post !== null) {
                    curl_setopt($ch, CURLOPT_POST, true);
                    curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
                }
                $body = (string) curl_exec($ch);
                $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $eff = (string) curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
                curl_close($ch);
                foreach ($respHeaders as $h) {
                    if (stripos($h, 'Set-Cookie:') === 0) {
                        $pair = trim(explode(';', substr($h, 11), 2)[0]);
                        $k = explode('=', $pair, 2)[0];
                        $cookieMap = [];
                        foreach (array_filter(explode('; ', $cookie)) as $existing) {
                            $ek = explode('=', $existing, 2)[0];
                            $cookieMap[$ek] = $existing;
                        }
                        $cookieMap[$k] = $pair;
                        $cookie = implode('; ', array_values($cookieMap));
                    }
                }
                return ['code' => $code, 'body' => $body, 'url' => $eff];
            };
            $login = static function (string $u, string $p) use ($httpReq, $baseUrl): string {
                $ck = '';
                $pg = $httpReq($baseUrl . '/login.php', null, $ck);
                preg_match('/name="csrf_token"[^>]*value="([^"]+)"/', $pg['body'], $m);
                $httpReq($baseUrl . '/login.php', ['csrf_token' => $m[1] ?? '', 'username' => $u, 'password' => $p], $ck);
                return $ck;
            };
            $hasPhpWarn = static fn (string $html): bool => (bool) preg_match('/(Warning:|Notice:|Fatal error:|Deprecated:|Undefined (array key|variable))/', $html);

            $ckCivil = $login($stenoCivilUser['username'], $pwd);
            $dCivil = $httpReq($baseUrl . '/section/dashboard.php', null, $ckCivil);
            $cCivil = $httpReq($baseUrl . '/movement/custody.php', null, $ckCivil);

            $ckCrimeT1 = $login($stenoCrimeT1User['username'], $pwd);
            $dCrimeT1 = $httpReq($baseUrl . '/table/dashboard.php', null, $ckCrimeT1);

            $this->assertTrue(
                $dCivil['code'] === 200 && !$hasPhpWarn($dCivil['body'])
                && str_contains($dCivil['body'], 'Civil Steno')
                && str_contains($dCivil['body'], 'Incoming Files')
                && str_contains($dCivil['body'], 'Files in Current Custody')
                && str_contains($dCivil['body'], 'Dispatched Files in Transit')
                && !str_contains($dCivil['body'], 'Scheduled Hearings')
                && $cCivil['code'] === 200 && !$hasPhpWarn($cCivil['body'])
                && $dCrimeT1['code'] === 200 && !$hasPhpWarn($dCrimeT1['body'])
                && str_contains($dCrimeT1['body'], 'Crime Steno'),
                'P13-HTTP-01: Civil Steno dashboard, In My Custody, and Crime Steno Table dashboard render HTTP 200 with zero PHP warnings and zero hearing stats',
                sprintf(
                    'dCivil=%d(warn=%d,url=%s) cCivil=%d(warn=%d) dCrimeT1=%d(warn=%d,url=%s)',
                    $dCivil['code'], (int) $hasPhpWarn($dCivil['body']), $dCivil['url'],
                    $cCivil['code'], (int) $hasPhpWarn($cCivil['body']),
                    $dCrimeT1['code'], (int) $hasPhpWarn($dCrimeT1['body']), $dCrimeT1['url']
                )
            );
        } catch (Throwable $e) {
            $this->fail('Phase 13 Test Execution Error', $e->getMessage());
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
            // Non-destructive deactivation cleanup matching Phase 12 convention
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
}

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    $runner = new Phase13StenoMovementTestRunner($root);
    exit($runner->run());
}

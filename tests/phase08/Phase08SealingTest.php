<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Phase 08 Automated Verification Suite
 * Covers Sealing Section Dashboard, Pending Sealing, Physical Sealing Confirmation,
 * Duplicate & Concurrency Protection, Unauthorised Court/Section/Table/Document Rejections,
 * Unsealed Dispatch Blocking (Internal & Other), Sealed Dispatch -> Same-Court Scrutiny,
 * Scrutiny Receipt Integration, Bundle/Document/QR/Index Invariants, and Live HTTP Security.
 *
 * Usage:
 *   php tests/phase08/Phase08SealingTest.php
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
require_once $root . '/includes/services/UserAdminService.php';
require_once $root . '/includes/services/DocumentIndexService.php';
require_once $root . '/includes/services/CaseRegistrationService.php';
require_once $root . '/includes/services/QrCodeService.php';
require_once $root . '/includes/services/MovementService.php';
require_once $root . '/includes/services/SealingService.php';

final class Phase08SealingTestRunner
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
        echo '=== Phase 08 Sealing Section & Dispatch-to-Scrutiny Tests (Profile: test) ===' . PHP_EOL;

        try {
            $pdo = JudicialTrackDatabase::connect('test', $this->root);
        } catch (Throwable $e) {
            $this->fail('Phase 08 Test DB Connection', $e->getMessage());
            echo sprintf('Summary: %d passed, %d failed', $this->passed, $this->failed) . PHP_EOL;
            return 1;
        }

        $suffix = bin2hex(random_bytes(3));
        $pwd = 'Phase08Test#2026!';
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
            // 1. Verify Migration 017 schema, permission & immutability triggers
            $mig17 = (int) $pdo->query("SELECT COUNT(*) FROM schema_migrations WHERE version = '017_phase08_sealing_records.sql'")->fetchColumn();
            $permSeal = (int) $pdo->query("SELECT COUNT(*) FROM permissions WHERE permission_code = 'BUNDLE_SEAL'")->fetchColumn();
            $this->assertTrue(
                $mig17 === 1 && $permSeal === 1,
                'P8-Schema-01: Migration 017 applied with BUNDLE_SEAL permission and bundle_sealing_records table'
            );

            // 2. Organisational fixtures reusing stable fixture court codes
            $courtAId = (int) $pdo->query(
                "INSERT INTO courts (court_code, court_name, display_order, is_active)
                 VALUES ('P8-CRT-FIX-A', 'Synthetic P8 Court Alpha', 30, TRUE)
                 ON CONFLICT (court_code) DO UPDATE SET is_active = TRUE
                 RETURNING court_id"
            )->fetchColumn();
            $courtBId = (int) $pdo->query(
                "INSERT INTO courts (court_code, court_name, display_order, is_active)
                 VALUES ('P8-CRT-FIX-B', 'Synthetic P8 Court Beta', 31, TRUE)
                 ON CONFLICT (court_code) DO UPDATE SET is_active = TRUE
                 RETURNING court_id"
            )->fetchColumn();
            $courtNoScrutId = (int) $pdo->query(
                "INSERT INTO courts (court_code, court_name, display_order, is_active)
                 VALUES ('P8-CRT-FIX-NS', 'Synthetic P8 Court NoScrutiny', 32, TRUE)
                 ON CONFLICT (court_code) DO UPDATE SET is_active = TRUE
                 RETURNING court_id"
            )->fetchColumn();
            $created['court_ids'] = [$courtAId, $courtBId, $courtNoScrutId];

            $secTypes = [];
            foreach ($pdo->query('SELECT section_type_id, type_code FROM section_types')->fetchAll() as $stRow) {
                $secTypes[(string) $stRow['type_code']] = (int) $stRow['section_type_id'];
            }
            $cfSectionId = (int) $pdo->query("SELECT section_id FROM sections WHERE section_code = 'DIST-COMMON-FILING'")->fetchColumn();

            $mkSec = function (int $cid, string $tcode, string $code, string $name, bool $active = true) use ($pdo, $secTypes, &$created): int {
                $actSql = $active ? 'TRUE' : 'FALSE';
                $sid = (int) $pdo->query(
                    "INSERT INTO sections (section_type_id, court_id, section_code, section_name, scope_level, is_active)
                     VALUES ({$secTypes[$tcode]}, $cid, '$code', '$name', 'COURT', $actSql) RETURNING section_id"
                )->fetchColumn();
                $created['section_ids'][] = $sid;
                return $sid;
            };

            $sealAId = $mkSec($courtAId, 'SEALING', 'P8-SEAL-A-' . $suffix, 'Sealing A ' . $suffix);
            $scrutAId = $mkSec($courtAId, 'SCRUTINY', 'P8-SCRUT-A-' . $suffix, 'Scrutiny A ' . $suffix);
            $benchAId = $mkSec($courtAId, 'BENCH_CLERK', 'P8-BENCH-A-' . $suffix, 'Bench Clerk A ' . $suffix);
            $copyAId = $mkSec($courtAId, 'COPY', 'P8-COPY-A-' . $suffix, 'Copy A ' . $suffix);
            $stenoAId = $mkSec($courtAId, 'STENO', 'P8-STENO-A-' . $suffix, 'Steno A ' . $suffix);
            $storeAId = $mkSec($courtAId, 'STORE_ROOM', 'P8-STORE-A-' . $suffix, 'Store Room A ' . $suffix);
            $sealBId = $mkSec($courtBId, 'SEALING', 'P8-SEAL-B-' . $suffix, 'Sealing B ' . $suffix);
            $scrutBId = $mkSec($courtBId, 'SCRUTINY', 'P8-SCRUT-B-' . $suffix, 'Scrutiny B ' . $suffix);
            $sealNsId = $mkSec($courtNoScrutId, 'SEALING', 'P8-SEAL-NS-' . $suffix, 'Sealing NoScrut ' . $suffix);

            $mkTbl = function (?int $cid, int $sid, string $code, string $name) use ($pdo, &$created): int {
                $cSql = $cid === null ? 'NULL' : (string) $cid;
                $tid = (int) $pdo->query(
                    "INSERT INTO section_tables (section_id, court_id, table_code, table_name, is_active)
                     VALUES ($sid, $cSql, '$code', '$name', TRUE) RETURNING table_id"
                )->fetchColumn();
                $created['table_ids'][] = $tid;
                return $tid;
            };

            $sealTbl1Id = $mkTbl($courtAId, $sealAId, 'P8-ST1-' . $suffix, 'Sealing Desk 1 ' . $suffix);
            $sealTbl2Id = $mkTbl($courtAId, $sealAId, 'P8-ST2-' . $suffix, 'Sealing Desk 2 ' . $suffix);
            $scrutTbl1Id = $mkTbl($courtAId, $scrutAId, 'P8-SCT1-' . $suffix, 'Scrutiny Desk 1 ' . $suffix);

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

            $cfUser = $mkUser('p8_cf', 'COMMON_FILING_STAFF', null, $cfSectionId, null);
            $sealAUser = $mkUser('p8_seala', 'SECTION_STAFF', $courtAId, $sealAId, null);
            $sealT1User = $mkUser('p8_sealt1', 'TABLE_STAFF', $courtAId, $sealAId, $sealTbl1Id);
            $sealT2User = $mkUser('p8_sealt2', 'TABLE_STAFF', $courtAId, $sealAId, $sealTbl2Id);
            $sealBUser = $mkUser('p8_sealb', 'SECTION_STAFF', $courtBId, $sealBId, null);
            $sealNsUser = $mkUser('p8_sealns', 'SECTION_STAFF', $courtNoScrutId, $sealNsId, null);
            $scrutAUser = $mkUser('p8_scruta', 'SECTION_STAFF', $courtAId, $scrutAId, null);
            $benchAUser = $mkUser('p8_bencha', 'SECTION_STAFF', $courtAId, $benchAId, null);
            $caAUser = $mkUser('p8_caa', 'COURT_ADMIN', $courtAId, null, null);
            $saUser = $mkUser('p8_sa', 'SUPER_ADMIN', null, null, null);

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

            // Register Case 1 (Court A Sealing Section), Case 2 (Court A Sealing Table 1), Case 3 (Court A Sealing Section concurrency + XSS), Case 4 (Court No-Scrutiny)
            $mkCase = function (string $num, int $cid, int $sealId, string $title) use ($pdo, $cfUser, $cfSectionId, $todayIst, $dt1, $dt2, $suffix): array {
                $reg = CaseRegistrationService::registerCase($pdo, $cfUser['auth'], [
                    'temporary_case_number'       => $num,
                    'case_type'                   => 'CIVIL',
                    'case_title'                  => $title,
                    'filing_date'                 => $todayIst,
                    'court_id'                    => $cid,
                    'intended_sealing_section_id' => $sealId,
                    'submission_token'            => bin2hex(random_bytes(16)),
                ], [
                    ['document_type_id' => $dt1, 'document_title' => 'Petition ' . $num, 'page_count' => 8, 'bundle_order_index' => 1],
                    ['document_type_id' => $dt2, 'document_title' => 'Vakalat ' . $num, 'page_count' => 2, 'bundle_order_index' => 2],
                ], '127.0.0.1');
                $caseId = (int) $reg['case_id'];
                $qr = QrCodeService::getCaseQrSummary($pdo, $cfSectionId, $caseId);
                return [
                    'case_id'    => $caseId,
                    'bundle_id'  => (int) $reg['bundle_id'],
                    'bundle_tok' => (string) $qr['bundle_qr']['qr_token'],
                    'doc1_tok'   => (string) $qr['document_qrs'][0]['qr_token'],
                    'doc1_id'    => (int) $qr['document_qrs'][0]['document_id'],
                    'qr'         => $qr,
                ];
            };

            $c1 = $mkCase('P8-TMP-' . strtoupper($suffix) . '-01', $courtAId, $sealAId, 'Sealing Main Matter ' . $suffix);
            $c2 = $mkCase('P8-TMP-' . strtoupper($suffix) . '-02', $courtAId, $sealAId, 'Sealing Table Scope ' . $suffix);
            $c3 = $mkCase('P8-TMP-' . strtoupper($suffix) . '-03', $courtAId, $sealAId, 'Sealing Concurrent <script>alert(8)</script> ' . $suffix);
            $c4 = $mkCase('P8-TMP-' . strtoupper($suffix) . '-04', $courtNoScrutId, $sealNsId, 'No Scrutiny Matter ' . $suffix);

            // -----------------------------------------------------------------
            // 3. Pre-Receipt Sealing Rejections & In-Transit Rejection
            // -----------------------------------------------------------------
            // Before dispatch (still at Common Filing), Sealing Staff cannot seal Case 1
            $this->assertTrue(
                $expectFail(fn () => SealingService::confirmBundleSealing($pdo, $sealAUser['auth'], $c1['bundle_id'])),
                'P8-Elig-01: Sealing before Common Filing dispatch/receipt rejected'
            );

            // Common Filing dispatches Case 1 to Court A Sealing Section
            MovementService::dispatchByQrToken($pdo, $cfUser['auth'], [
                'qr_token'               => $c1['bundle_tok'],
                'destination_type'       => 'INTERNAL',
                'destination_court_id'   => $courtAId,
                'destination_section_id' => $sealAId,
            ], '127.0.0.1');

            // While IN_TRANSIT, Sealing Staff cannot seal Case 1
            $this->assertTrue(
                $expectFail(fn () => SealingService::confirmBundleSealing($pdo, $sealAUser['auth'], $c1['bundle_id'])),
                'P8-Elig-02: Sealing while bundle is IN_TRANSIT rejected'
            );

            // -----------------------------------------------------------------
            // 4. Valid CF -> Sealing Receipt & Pending Sealing State
            // -----------------------------------------------------------------
            $sealRec1 = MovementService::acknowledgeReceiptByQrToken($pdo, $sealAUser['auth'], ['qr_token' => $c1['bundle_tok']], '127.0.0.1');
            $c1RowAfterRec = $pdo->query("SELECT sealing_status, current_section_id, current_movement_status FROM case_bundles WHERE bundle_id = {$c1['bundle_id']}")->fetch();
            $pendingPage = SealingService::listPendingSealingPaginated($pdo, $sealAUser['auth'], $suffix, 1, 20);
            $pendingBundleIds = array_map(static fn (array $r): int => (int) $r['bundle_id'], $pendingPage['rows']);

            $this->assertTrue(
                $sealRec1['movement_status'] === 'RECEIVED'
                && $c1RowAfterRec['sealing_status'] === 'PENDING_SEALING'
                && (int) $c1RowAfterRec['current_section_id'] === $sealAId
                && in_array($c1['bundle_id'], $pendingBundleIds, true)
                && !in_array($c1['doc1_id'], $pendingBundleIds, true),
                'P8-Rec-01: CF -> Sealing receipt sets sealing_status = PENDING_SEALING and lists bundle in Pending Sealing without docs'
            );

            // Unsealed bundle dispatch rejections (scanner + dispatch service INTERNAL + dispatch service OTHER)
            $this->assertTrue(
                $expectFail(fn () => QrScannerService::resolveScannedQr($pdo, $sealAUser['auth'], $c1['bundle_tok'], 'dispatch', '127.0.0.1'))
                && $expectFail(fn () => MovementService::dispatchByQrToken($pdo, $sealAUser['auth'], [
                    'qr_token'               => $c1['bundle_tok'],
                    'destination_type'       => 'INTERNAL',
                    'destination_court_id'   => $courtAId,
                    'destination_section_id' => $scrutAId,
                ], '127.0.0.1'))
                && $expectFail(fn () => MovementService::dispatchByQrToken($pdo, $sealAUser['auth'], [
                    'qr_token'               => $c1['bundle_tok'],
                    'destination_type'       => 'OTHER',
                    'other_destination_text' => 'Attempted External Bypass',
                ], '127.0.0.1')),
                'P8-Guard-01: Unsealed bundle blocked from QR dispatch scan, internal dispatch, and Other destination bypass'
            );

            // Unauthorised court, section, role, and individual-document sealing rejections
            $this->assertTrue(
                $expectFail(fn () => SealingService::confirmBundleSealing($pdo, $sealBUser['auth'], $c1['bundle_id'], '', '127.0.0.1'))
                && $expectFail(fn () => SealingService::confirmBundleSealing($pdo, $cfUser['auth'], $c1['bundle_id'], '', '127.0.0.1'))
                && $expectFail(fn () => SealingService::confirmBundleSealing($pdo, $scrutAUser['auth'], $c1['bundle_id'], '', '127.0.0.1'))
                && $expectFail(fn () => SealingService::confirmBundleSealing($pdo, $benchAUser['auth'], $c1['bundle_id'], '', '127.0.0.1'))
                && $expectFail(fn () => SealingService::confirmBundleSealing($pdo, $caAUser['auth'], $c1['bundle_id'], '', '127.0.0.1'))
                && $expectFail(fn () => SealingService::confirmBundleSealing($pdo, $saUser['auth'], $c1['bundle_id'], '', '127.0.0.1'))
                && $expectFail(fn () => SealingService::confirmBundleSealing($pdo, $sealAUser['auth'], 999999999, '', '127.0.0.1')),
                'P8-Auth-01: Unauthorised court, non-Sealing sections, admins, and nonexistent bundle ID rejected'
            );

            // Table Staff scoping test: Case 2 dispatched to Sealing Desk 1 -> Desk 2 rejected -> Desk 1 seals cleanly
            MovementService::dispatchByQrToken($pdo, $cfUser['auth'], [
                'qr_token'               => $c2['bundle_tok'],
                'destination_type'       => 'INTERNAL',
                'destination_court_id'   => $courtAId,
                'destination_section_id' => $sealAId,
                'destination_table_id'   => $sealTbl1Id,
            ], '127.0.0.1');
            MovementService::acknowledgeReceiptByQrToken($pdo, $sealT1User['auth'], ['qr_token' => $c2['bundle_tok']], '127.0.0.1');

            $t2Rejected = $expectFail(fn () => SealingService::confirmBundleSealing($pdo, $sealT2User['auth'], $c2['bundle_id'], '', '127.0.0.1'));
            $t1Sealed = SealingService::confirmBundleSealing($pdo, $sealT1User['auth'], $c2['bundle_id'], 'Sealed at Desk 1', '127.0.0.1');
            $this->assertTrue(
                $t2Rejected && $t1Sealed['sealing_status'] === 'SEALED',
                'P8-Table-01: Unauthorised Sealing Table 2 rejected while authorised Table 1 seals cleanly'
            );

            // -----------------------------------------------------------------
            // 5. Physical Sealing Confirmation, Immutability, Duplicate & Concurrency Protection
            // -----------------------------------------------------------------
            $sealed1 = SealingService::confirmBundleSealing($pdo, $sealAUser['auth'], $c1['bundle_id'], 'Wax & cloth seal verified <script>xss</script>', '127.0.0.1');
            $c1RowAfterSeal = $pdo->query("SELECT sealing_status, latest_sealing_record_id, current_movement_status, current_section_id FROM case_bundles WHERE bundle_id = {$c1['bundle_id']}")->fetch();
            $bsrRow1 = $pdo->query("SELECT * FROM bundle_sealing_records WHERE sealing_record_id = {$sealed1['sealing_record_id']}")->fetch();
            $c1CaseAfterSeal = $pdo->query("SELECT permanent_case_number, case_status_code FROM cases WHERE case_id = {$c1['case_id']}")->fetch();

            $this->assertTrue(
                $sealed1['sealing_status'] === 'SEALED'
                && (int) $c1RowAfterSeal['latest_sealing_record_id'] === (int) $sealed1['sealing_record_id']
                && (int) $bsrRow1['sealed_by_staff_id'] === (int) $sealAUser['auth']['staff_id']
                && !empty($bsrRow1['sealed_at'])
                && $c1RowAfterSeal['current_movement_status'] === 'RECEIVED'
                && (int) $c1RowAfterSeal['current_section_id'] === $sealAId
                && $c1CaseAfterSeal['permanent_case_number'] === null,
                'P8-Seal-01: Sealing confirmation records staff/timestamp/remarks, leaves custody & movement unchanged, and keeps permanent number NULL'
            );

            // Duplicate sealing rejection
            $this->assertTrue(
                $expectFail(fn () => SealingService::confirmBundleSealing($pdo, $sealAUser['auth'], $c1['bundle_id'], 'Duplicate attempt', '127.0.0.1')),
                'P8-Dup-01: Duplicate sealing attempt for same bundle/receipt rejected'
            );

            // Immutability triggers block UPDATE / DELETE on bundle_sealing_records
            $this->assertTrue(
                $expectFail(fn () => $pdo->exec("UPDATE bundle_sealing_records SET sealing_remarks = 'Tamper' WHERE sealing_record_id = {$sealed1['sealing_record_id']}"))
                && $expectFail(fn () => $pdo->exec("DELETE FROM bundle_sealing_records WHERE sealing_record_id = {$sealed1['sealing_record_id']}")),
                'P8-DB-01: Immutable trigger blocks UPDATE and DELETE on bundle_sealing_records'
            );

            // Concurrent sealing race simulation on Case 3
            MovementService::dispatchByQrToken($pdo, $cfUser['auth'], [
                'qr_token'               => $c3['bundle_tok'],
                'destination_type'       => 'INTERNAL',
                'destination_court_id'   => $courtAId,
                'destination_section_id' => $sealAId,
            ], '127.0.0.1');
            MovementService::acknowledgeReceiptByQrToken($pdo, $sealAUser['auth'], ['qr_token' => $c3['bundle_tok']], '127.0.0.1');

            $saf = tempnam(sys_get_temp_dir(), 'jt_p8_auth_');
            $sr1 = tempnam(sys_get_temp_dir(), 'jt_p8_r1_');
            $sr2 = tempnam(sys_get_temp_dir(), 'jt_p8_r2_');
            $sGo = tempnam(sys_get_temp_dir(), 'jt_p8_go_');
            $wSeal = tempnam(sys_get_temp_dir(), 'jt_p8_ws_') . '.php';
            @unlink($sr1); @unlink($sr2); @unlink($sGo);
            file_put_contents($saf, json_encode($sealAUser['auth']));
            file_put_contents($wSeal, <<<'PHP'
<?php
[$root, $bidStr, $af, $rf, $gf] = array_slice($argv, 1);
require_once $root . '/vendor/autoload.php';
require_once $root . '/includes/bootstrap.php';
require_once $root . '/includes/auth/SessionManager.php';
require_once $root . '/includes/validation/Validator.php';
require_once $root . '/includes/services/AuditService.php';
require_once $root . '/includes/auth/AuthService.php';
require_once $root . '/includes/services/SealingService.php';
$pdo = JudicialTrackDatabase::connect('test', $root);
$auth = json_decode((string) file_get_contents($af), true);
file_put_contents($rf, '1');
$dl = microtime(true) + 5.0;
while (!file_exists($gf) && microtime(true) < $dl) { usleep(5000); }
try {
    $res = SealingService::confirmBundleSealing($pdo, $auth, (int) $bidStr, 'Concurrent Seal', '127.0.0.1');
    echo 'OK:' . $res['sealing_record_id'];
} catch (Throwable $e) {
    echo 'ERR:' . $e->getMessage();
}
PHP);
            $sp1 = $sp2 = [];
            $sw1 = proc_open([PHP_BINARY, $wSeal, $this->root, (string) $c3['bundle_id'], $saf, $sr1, $sGo], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $sp1);
            $sw2 = proc_open([PHP_BINARY, $wSeal, $this->root, (string) $c3['bundle_id'], $saf, $sr2, $sGo], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $sp2);
            $dl = microtime(true) + 5.0;
            while ((!file_exists($sr1) || !file_exists($sr2)) && microtime(true) < $dl) { usleep(10000); }
            file_put_contents($sGo, 'go');
            $so1 = stream_get_contents($sp1[1]);
            $so2 = stream_get_contents($sp2[1]);
            foreach ([$sp1, $sp2] as $ps) {
                foreach ($ps as $pp) {
                    if (is_resource($pp)) {
                        fclose($pp);
                    }
                }
            }
            proc_close($sw1);
            proc_close($sw2);
            @unlink($sGo); @unlink($sr1); @unlink($sr2); @unlink($saf); @unlink($wSeal);

            $c3SealCnt = (int) $pdo->query("SELECT COUNT(*) FROM bundle_sealing_records WHERE bundle_id = {$c3['bundle_id']}")->fetchColumn();
            $this->assertTrue(
                $c3SealCnt === 1
                && ((str_starts_with($so1, 'OK:') && str_starts_with($so2, 'ERR:')) || (str_starts_with($so2, 'OK:') && str_starts_with($so1, 'ERR:'))),
                'P8-Conc-01: Concurrent sealing requests produce exactly 1 sealing record and reject competitor',
                "cnt=$c3SealCnt o1=$so1 o2=$so2"
            );

            // Sealed Bundles listing reflects Sealed - Ready for Dispatch
            $sealedList = SealingService::listSealedBundlesPaginated($pdo, $sealAUser['auth'], $suffix, 'READY_FOR_DISPATCH', 1, 20);
            $readyMap = [];
            foreach ($sealedList['rows'] as $sr) {
                $readyMap[(int) $sr['bundle_id']] = (string) $sr['readiness_code'];
            }
            $this->assertTrue(
                ($readyMap[$c1['bundle_id']] ?? '') === 'READY_FOR_DISPATCH'
                && ($readyMap[$c3['bundle_id']] ?? '') === 'READY_FOR_DISPATCH',
                'P8-List-01: Sealed Bundles lists sealed items with READY_FOR_DISPATCH status'
            );

            // -----------------------------------------------------------------
            // 6. Dispatch-to-Scrutiny, Destination Rules, Other Behaviour & Missing Scrutiny
            // -----------------------------------------------------------------
            $resolvedSealed = QrScannerService::resolveScannedQr($pdo, $sealAUser['auth'], $c1['bundle_tok'], 'dispatch', '127.0.0.1');
            $this->assertTrue(
                ($resolvedSealed['destination_options']['internal_allowed'] ?? false) === true
                && (int) ($resolvedSealed['destination_options']['prefill_court_id'] ?? 0) === $courtAId
                && (int) ($resolvedSealed['destination_options']['prefill_section_id'] ?? 0) === $scrutAId
                && ($resolvedSealed['item']['sealing_status'] ?? '') === 'SEALED',
                'P8-Disp-01: Dispatch QR scan on sealed bundle prefills same-court Scrutiny Section'
            );

            // Invalid normal destinations from Sealing: Bench Clerk, Copy, Steno, Store Room, Unrelated Court Scrutiny
            $this->assertTrue(
                $expectFail(fn () => MovementService::dispatchByQrToken($pdo, $sealAUser['auth'], [
                    'qr_token' => $c1['bundle_tok'], 'destination_type' => 'INTERNAL',
                    'destination_court_id' => $courtAId, 'destination_section_id' => $benchAId,
                ]))
                && $expectFail(fn () => MovementService::dispatchByQrToken($pdo, $sealAUser['auth'], [
                    'qr_token' => $c1['bundle_tok'], 'destination_type' => 'INTERNAL',
                    'destination_court_id' => $courtAId, 'destination_section_id' => $copyAId,
                ]))
                && $expectFail(fn () => MovementService::dispatchByQrToken($pdo, $sealAUser['auth'], [
                    'qr_token' => $c1['bundle_tok'], 'destination_type' => 'INTERNAL',
                    'destination_court_id' => $courtAId, 'destination_section_id' => $stenoAId,
                ]))
                && $expectFail(fn () => MovementService::dispatchByQrToken($pdo, $sealAUser['auth'], [
                    'qr_token' => $c1['bundle_tok'], 'destination_type' => 'INTERNAL',
                    'destination_court_id' => $courtAId, 'destination_section_id' => $storeAId,
                ]))
                && $expectFail(fn () => MovementService::dispatchByQrToken($pdo, $sealAUser['auth'], [
                    'qr_token' => $c1['bundle_tok'], 'destination_type' => 'INTERNAL',
                    'destination_court_id' => $courtBId, 'destination_section_id' => $scrutBId,
                ])),
                'P8-Disp-02: Bench Clerk, Copy, Steno, Store Room, and Court B Scrutiny rejected from Court A Sealing'
            );

            // Missing Scrutiny Section configuration error check (Case 4 sealed at Court No-Scrutiny)
            MovementService::dispatchByQrToken($pdo, $cfUser['auth'], [
                'qr_token' => $c4['bundle_tok'], 'destination_type' => 'INTERNAL',
                'destination_court_id' => $courtNoScrutId, 'destination_section_id' => $sealNsId,
            ], '127.0.0.1');
            MovementService::acknowledgeReceiptByQrToken($pdo, $sealNsUser['auth'], ['qr_token' => $c4['bundle_tok']], '127.0.0.1');
            SealingService::confirmBundleSealing($pdo, $sealNsUser['auth'], $c4['bundle_id'], '', '127.0.0.1');
            $resNs = QrScannerService::resolveScannedQr($pdo, $sealNsUser['auth'], $c4['bundle_tok'], 'dispatch', '127.0.0.1');
            $this->assertTrue(
                ($resNs['destination_options']['internal_allowed'] ?? true) === false
                && str_contains((string) ($resNs['destination_options']['internal_blocked_reason'] ?? ''), 'No active Scrutiny'),
                'P8-Disp-03: Missing active Scrutiny Section surfaces explicit configuration error without inventing destination'
            );

            // Multiple Scrutiny Sections -> must NOT silently prefill
            $scrutA2Id = $mkSec($courtAId, 'SCRUTINY', 'P8-SCRUT-A2-' . $suffix, 'Scrutiny A2 ' . $suffix);
            $resMulti = QrScannerService::resolveScannedQr($pdo, $sealAUser['auth'], $c1['bundle_tok'], 'dispatch', '127.0.0.1');
            $this->assertTrue(
                ($resMulti['destination_options']['internal_allowed'] ?? false) === true
                && count($resMulti['destination_options']['sections']) >= 2
                && array_key_exists('prefill_section_id', $resMulti['destination_options'])
                && $resMulti['destination_options']['prefill_section_id'] === null,
                'P8-Disp-04: Multiple active Scrutiny Sections require explicit selection without silent default'
            );

            // Valid Other destination dispatch on Sealed Case 2 Desk 1 (custom text) and Sealed Case 4 (optional blank)
            $courtsBefore = (int) $pdo->query('SELECT COUNT(*) FROM courts')->fetchColumn();
            $otherSealedC2 = MovementService::dispatchByQrToken($pdo, $sealT1User['auth'], [
                'qr_token'               => $c2['bundle_tok'],
                'destination_type'       => 'OTHER',
                'other_destination_text' => 'Special Forensic Wing',
            ], '127.0.0.1');
            $otherSealedC4 = MovementService::dispatchByQrToken($pdo, $sealNsUser['auth'], [
                'qr_token'               => $c4['bundle_tok'],
                'destination_type'       => 'OTHER',
                'other_destination_text' => '',
            ], '127.0.0.1');
            $this->assertTrue(
                $otherSealedC2['movement_status'] === 'DISPATCHED_EXTERNAL'
                && $otherSealedC2['sent_to'] === 'Other: Special Forensic Wing'
                && $otherSealedC4['movement_status'] === 'DISPATCHED_EXTERNAL'
                && $otherSealedC4['sent_to'] === 'Other'
                && (int) $pdo->query('SELECT COUNT(*) FROM courts')->fetchColumn() === $courtsBefore
                && $expectFail(fn () => MovementService::acknowledgeReceiptByQrToken($pdo, $scrutAUser['auth'], ['qr_token' => $c2['bundle_tok']])),
                'P8-Other-01: Sealed bundle Other dispatch supports optional blank or custom text without fake org rows or auto-receipt'
            );

            // Dispatch Sealed Case 1 to Court A Scrutiny Desk 1 -> Sealed Bundles shows IN_TRANSIT -> Scrutiny QR Receive -> RECEIVED_BY_NEXT_SECTION
            $dispScrut1 = MovementService::dispatchByQrToken($pdo, $sealAUser['auth'], [
                'qr_token'               => $c1['bundle_tok'],
                'destination_type'       => 'INTERNAL',
                'destination_court_id'   => $courtAId,
                'destination_section_id' => $scrutAId,
                'destination_table_id'   => $scrutTbl1Id,
                'dispatch_remarks'       => 'Sealed bundle forwarded to Scrutiny',
            ], '127.0.0.1');

            $sealedInTransit = SealingService::listSealedBundlesPaginated($pdo, $sealAUser['auth'], 'P8-TMP-' . strtoupper($suffix) . '-01', '', 1, 5);
            $this->assertTrue(
                $dispScrut1['movement_status'] === 'IN_TRANSIT'
                && ($sealedInTransit['rows'][0]['readiness_code'] ?? '') === 'IN_TRANSIT',
                'P8-Disp-05: Sealed -> Scrutiny dispatch creates IN_TRANSIT and updates Sealed Bundles readiness'
            );

            // Scrutiny Section Staff acknowledges receipt via Phase 07 Receive engine
            $recScrut1 = MovementService::acknowledgeReceiptByQrToken($pdo, $scrutAUser['auth'], ['qr_token' => $c1['bundle_tok']], '127.0.0.1');
            $c1FinalBundle = $pdo->query("SELECT * FROM case_bundles WHERE bundle_id = {$c1['bundle_id']}")->fetch();
            $c1FinalCase = $pdo->query("SELECT * FROM cases WHERE case_id = {$c1['case_id']}")->fetch();
            $c1FinalDocs = $pdo->query("SELECT * FROM documents WHERE bundle_id = {$c1['bundle_id']} ORDER BY bundle_order_index ASC")->fetchAll();
            $sealedNextList = SealingService::listSealedBundlesPaginated($pdo, $sealAUser['auth'], 'P8-TMP-' . strtoupper($suffix) . '-01', '', 1, 5);

            // Verify QRs, index versions, permanent case number, custody history, and audits preserved
            $qrPost = QrCodeService::getCaseQrSummary($pdo, $cfSectionId, $c1['case_id']);
            $idxCount = (int) $pdo->query("SELECT COUNT(*) FROM document_index_versions WHERE bundle_id = {$c1['bundle_id']}")->fetchColumn();
            $custCount = (int) $pdo->query("SELECT COUNT(*) FROM custody_history WHERE tracked_entity_id = (SELECT tracked_entity_id FROM case_bundles WHERE bundle_id = {$c1['bundle_id']})")->fetchColumn();

            $auditStmt = $pdo->prepare(
                "SELECT action_type FROM audit_logs
                 WHERE action_type IN ('BUNDLE_SEALING_COMPLETED', 'DUPLICATE_SEALING_REJECTED', 'UNAUTHORISED_SEALING_DENIED', 'UNSEALED_BUNDLE_DISPATCH_REJECTED')
                   AND occurred_at >= NOW() - INTERVAL '5 minutes'"
            );
            $auditStmt->execute();
            $auditActions = array_unique($auditStmt->fetchAll(PDO::FETCH_COLUMN));

            $this->assertTrue(
                $recScrut1['movement_status'] === 'RECEIVED'
                && (int) $c1FinalBundle['current_section_id'] === $scrutAId
                && $c1FinalBundle['current_table_id'] === null
                && $c1FinalBundle['sealing_status'] === 'SEALED'
                && (int) $c1FinalDocs[0]['current_section_id'] === $scrutAId
                && $c1FinalCase['permanent_case_number'] === null
                && ($sealedNextList['rows'][0]['readiness_code'] ?? '') === 'RECEIVED_BY_NEXT_SECTION'
                && (string) $qrPost['bundle_qr']['qr_token'] === $c1['bundle_tok']
                && (string) $qrPost['document_qrs'][0]['qr_token'] === $c1['doc1_tok']
                && $idxCount === 1
                && $custCount >= 3
                && count($auditActions) === 4,
                'P8-Scrut-01: Scrutiny receipt updates custody & doc custody, preserves QRs/index/NULL perm no., and audits all Phase 08 events',
                'audits=' . implode(',', $auditActions) . ' cust=' . $custCount
            );

            // Single active role + single bundle per case invariants intact
            $uqAssign = (int) $pdo->query("SELECT COUNT(*) FROM pg_indexes WHERE indexname = 'uq_user_assignments_one_active_per_user'")->fetchColumn();
            $uqBundle = (int) $pdo->query("SELECT COUNT(*) FROM pg_constraint WHERE conname = 'uq_case_bundles_one_bundle_per_case'")->fetchColumn();
            $this->assertTrue($uqAssign === 1 && $uqBundle === 1, 'P8-Inv-01: Single-role and single-bundle constraints remain enforced');

            // -----------------------------------------------------------------
            // 7. Live HTTP Server Tests (Port 8025, Profile: test)
            // -----------------------------------------------------------------
            $port = 8025;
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

            // Unauthenticated checks
            $unauthPending = $this->httpRequest('GET', $base . '/sealing/pending.php');
            $this->assertTrue(
                $unauthPending['status'] === 302 && str_contains($unauthPending['location'], '/login.php'),
                'P8-HTTP-01: Unauthenticated /sealing/pending.php redirects to /login.php'
            );

            $cfHttp = $login($cfUser['username']);
            $sealHttp = $login($sealAUser['username']);
            $sealBHttp = $login($sealBUser['username']);
            $caHttp = $login($caAUser['username']);
            $scrutHttp = $login($scrutAUser['username']);

            // RBAC denials (403)
            $cfDenied = $this->httpRequest('GET', $base . '/sealing/pending.php', null, $cfHttp['cookie']);
            $caDenied = $this->httpRequest('GET', $base . '/sealing/confirm.php?id=' . $c3['bundle_id'], null, $caHttp['cookie']);
            $scrutDenied = $this->httpRequest('GET', $base . '/sealing/sealed.php', null, $scrutHttp['cookie']);
            $crossViewDenied = $this->httpRequest('GET', $base . '/sealing/view.php?id=' . $c1['bundle_id'], null, $sealBHttp['cookie']);
            $this->assertTrue(
                $cfDenied['status'] === 403 && $caDenied['status'] === 403 && $scrutDenied['status'] === 403 && $crossViewDenied['status'] === 403,
                'P8-HTTP-02: Common Filing, Court Admin, Scrutiny, and Court B Sealing denied Sealing routes (HTTP 403)'
            );

            // Sealing Dashboard, Pending, Sealed, View HTTP 200 + XSS escaping check on C3 title
            $dashSeal = $this->httpRequest('GET', $base . '/section/dashboard.php', null, $sealHttp['cookie']);
            $pendingGet = $this->httpRequest('GET', $base . '/sealing/pending.php', null, $sealHttp['cookie']);
            $sealedGet = $this->httpRequest('GET', $base . '/sealing/sealed.php', null, $sealHttp['cookie']);
            $viewGet = $this->httpRequest('GET', $base . '/sealing/view.php?id=' . $c3['bundle_id'], null, $sealHttp['cookie']);
            $this->assertTrue(
                $dashSeal['status'] === 200
                && str_contains($dashSeal['body'], 'Pending Sealing')
                && $pendingGet['status'] === 200
                && $sealedGet['status'] === 200
                && $viewGet['status'] === 200
                && !str_contains($viewGet['body'], '<script>alert(8)</script>')
                && !str_contains($sealedGet['body'], '<script>xss</script>'),
                'P8-HTTP-03: Sealing Dashboard, Pending, Sealed, and Details render HTTP 200 with XSS escaped cleanly'
            );

            // Register Case 5, dispatch CF -> Sealing, receive via HTTP, confirm sealing via HTTP POST + PRG, and reject tampered CSRF
            $c5 = $mkCase('P8-TMP-' . strtoupper($suffix) . '-05', $courtAId, $sealAId, 'HTTP Sealing PRG Matter');
            MovementService::dispatchByQrToken($pdo, $cfUser['auth'], [
                'qr_token' => $c5['bundle_tok'], 'destination_type' => 'INTERNAL',
                'destination_court_id' => $courtAId, 'destination_section_id' => $sealAId,
            ], '127.0.0.1');
            MovementService::acknowledgeReceiptByQrToken($pdo, $sealAUser['auth'], ['qr_token' => $c5['bundle_tok']], '127.0.0.1');

            $confGet = $this->httpRequest('GET', $base . '/sealing/confirm.php?id=' . $c5['bundle_id'], null, $sealHttp['cookie']);
            $confCsrf = $this->extractCsrf($confGet['body']);
            $subTok = preg_match('/name="submission_token"\s+value="([^"]+)"/', $confGet['body'], $sm) ? $sm[1] : '';

            $badCsrfPost = $this->httpRequest('POST', $base . '/sealing/confirm.php', [
                'csrf_token' => 'bad_csrf', 'submission_token' => $subTok, 'bundle_id' => $c5['bundle_id'],
            ], $sealHttp['cookie']);
            $goodPost = $this->httpRequest('POST', $base . '/sealing/confirm.php', [
                'csrf_token' => $confCsrf, 'submission_token' => $subTok, 'bundle_id' => $c5['bundle_id'], 'sealing_remarks' => 'HTTP E2E Seal',
            ], $sealHttp['cookie']);
            $redirectSealed = $this->httpRequest('GET', $base . $goodPost['location'], null, $sealHttp['cookie']);

            $this->assertTrue(
                $badCsrfPost['status'] === 403
                && $goodPost['status'] === 302
                && str_starts_with($goodPost['location'], '/sealing/sealed.php?sealed=')
                && $redirectSealed['status'] === 200
                && str_contains($redirectSealed['body'], 'Sealing Confirmed'),
                'P8-HTTP-04: HTTP Confirm Sealing enforces CSRF, uses PRG redirect, and renders confirmation card'
            );
        } finally {
            if (is_resource($proc)) {
                foreach ($pipes as $pipe) {
                    if (is_resource($pipe)) {
                        fclose($pipe);
                    }
                }
                proc_terminate($proc);
                proc_close($proc);
            }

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
    $runner = new Phase08SealingTestRunner(dirname(__DIR__, 2));
    exit($runner->run());
}

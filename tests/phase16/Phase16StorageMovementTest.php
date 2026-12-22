<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Phase 16 Automated Verification Suite
 * Record Section & Store Room: QR-Based Physical Case Bundle Storage,
 * Location Tracking, Relocation, Retrieval & Return.
 *
 * Usage:
 *   php tests/phase16/Phase16StorageMovementTest.php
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
require_once $root . '/includes/services/DocumentIndexService.php';
require_once $root . '/includes/services/CaseRegistrationService.php';
require_once $root . '/includes/services/QrCodeService.php';
require_once $root . '/includes/services/CustodyService.php';
require_once $root . '/includes/services/QrScannerService.php';
require_once $root . '/includes/services/CopyDocumentService.php';
require_once $root . '/includes/services/SealingService.php';
require_once $root . '/includes/services/ScrutinyService.php';
require_once $root . '/includes/services/BenchClerkService.php';
require_once $root . '/includes/services/CourtTransferService.php';
require_once $root . '/includes/services/StorageLocationService.php';
require_once $root . '/includes/services/StorageService.php';
require_once $root . '/includes/services/MovementService.php';
require_once $root . '/includes/workspace/WorkspaceNav.php';

final class Phase16StorageMovementTestRunner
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
        echo '=== Phase 16 Record Section & Store Room Storage Tests (Profile: test) ===' . PHP_EOL;

        try {
            $pdo = JudicialTrackDatabase::connect('test', $this->root);
        } catch (Throwable $e) {
            $this->fail('Phase 16 Test DB Connection', $e->getMessage());
            echo sprintf('Summary: %d passed, %d failed', $this->passed, $this->failed) . PHP_EOL;
            return 1;
        }

        $suffix = strtoupper(bin2hex(random_bytes(3)));
        $pwd = 'Phase16Test#2026!';
        $hash = password_hash($pwd, PASSWORD_DEFAULT);
        $todayIst = CaseRegistrationService::todayKolkata();

        $created = ['court_ids' => [], 'section_ids' => [], 'table_ids' => [], 'user_ids' => []];
        $proc = null;
        $pipes = [];

        try {
            $expectFail = static function (callable $fn): bool {
                try {
                    $fn();
                    return false;
                } catch (Throwable) {
                    return true;
                }
            };

            // 1. Verify Migration 027 schema, rules, exclusive position index
            $mig27 = (int) $pdo->query("SELECT COUNT(*) FROM schema_migrations WHERE version = '027_phase16_record_section_storage_tracking.sql'")->fetchColumn();
            $uqExcl = (int) $pdo->query("SELECT COUNT(*) FROM pg_indexes WHERE indexname='uq_storage_assignments_exclusive_pos'")->fetchColumn();
            $rulesCnt = (int) $pdo->query("SELECT COUNT(*) FROM workflow_rules WHERE rule_code IN ('BENCH_TO_RECORD','BENCH_TO_STORE','RECORD_TO_BENCH','STORE_TO_BENCH') AND is_active=TRUE")->fetchColumn();
            $colStatus = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema='public' AND table_name='case_bundles' AND column_name='storage_status'")->fetchColumn();
            $this->assertTrue(
                $mig27 === 1 && $uqExcl === 1 && $rulesCnt === 4 && $colStatus === 1,
                'P16-Schema-01: Migration 027 extends storage tables, adds exclusive position index, storage_status, and 4 storage workflow rules'
            );

            // Fixtures
            $cfSecId = (int) $pdo->query("SELECT section_id FROM sections WHERE scope_level='DISTRICT' AND is_active=TRUE LIMIT 1")->fetchColumn();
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
                $ex = $pdo->prepare('SELECT court_id FROM courts WHERE court_code = :c LIMIT 1');
                $ex->execute([':c' => $code]);
                $id = (int) $ex->fetchColumn();
                if ($id > 0) {
                    $pdo->prepare('UPDATE courts SET court_name = :n, is_active = TRUE WHERE court_id = :id')->execute([':n' => $name, ':id' => $id]);
                } else {
                    $st = $pdo->prepare("INSERT INTO courts (court_code, court_name, court_category, is_active, display_order) VALUES (:c, :n, 'DISTRICT', TRUE, :ord) RETURNING court_id");
                    $st->execute([':c' => $code, ':n' => $name, ':ord' => $ord]);
                    $id = (int) $st->fetchColumn();
                }
                $created['court_ids'][] = $id;
                return $id;
            };
            $mkSec = static function (int $cid, string $typeCode, string $code, string $name) use ($pdo, $secTypeMap, &$created): int {
                $st = $pdo->prepare("INSERT INTO sections (section_type_id, court_id, section_code, section_name, scope_level, is_active) VALUES (:tid, :cid, :c, :n, 'COURT', TRUE) RETURNING section_id");
                $st->execute([':tid' => $secTypeMap[$typeCode], ':cid' => $cid, ':c' => $code, ':n' => $name]);
                $id = (int) $st->fetchColumn();
                $created['section_ids'][] = $id;
                return $id;
            };
            $mkTbl = static function (int $cid, int $sid, string $code, string $name) use ($pdo, &$created): int {
                $st = $pdo->prepare("INSERT INTO section_tables (section_id, court_id, table_code, table_name, is_active) VALUES (:sid, :cid, :c, :n, TRUE) RETURNING table_id");
                $st->execute([':sid' => $sid, ':cid' => $cid, ':c' => $code, ':n' => $name]);
                $id = (int) $st->fetchColumn();
                $created['table_ids'][] = $id;
                return $id;
            };
            $mkUser = static function (string $uname, string $fname, string $roleCode, ?int $cid, ?int $sid, ?int $tid = null) use ($pdo, $roleMap, $hash, $pwd, &$created): array {
                $empCode = 'P16-' . strtoupper(bin2hex(random_bytes(3)));
                $sStmt = $pdo->prepare("INSERT INTO staff (employee_code, full_name, designation, is_active) VALUES (:ec, :fn, 'Test Staff', TRUE) RETURNING staff_id");
                $sStmt->execute([':ec' => $empCode, ':fn' => $fname]);
                $staffId = (int) $sStmt->fetchColumn();
                $uStmt = $pdo->prepare("INSERT INTO users (staff_id, username, password_hash, account_status, must_change_password) VALUES (:sid, :u, :h, 'ACTIVE', FALSE) RETURNING user_id");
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
                $pdo->prepare(
                    "INSERT INTO user_assignments (user_id, role_id, assignment_scope, court_id, section_id, table_id, is_active, is_primary, assigned_by)
                     VALUES (:uid, :rid, :sl, :cid, :sid, :tid, TRUE, TRUE, :ab)"
                )->execute([':uid' => $userId, ':rid' => $roleMap[$roleCode], ':sl' => $scopeLvl, ':cid' => $cid, ':sid' => $sid, ':tid' => $tid, ':ab' => $userId]);
                $_SESSION = [];
                AuthService::authenticate($pdo, $uname, $pwd, '127.0.0.1', 'PHP-Test');
                $auth = AuthService::resolveAuthenticatedUser($pdo);
                return ['user_id' => $userId, 'staff_id' => $staffId, 'username' => $uname, 'auth' => $auth];
            };

            $courtA = $mkCourt('P16-COURT-A', 'P16 Court A ' . $suffix, $freeOrders[0] ?? 28);
            $courtB = $mkCourt('P16-COURT-B', 'P16 Court B ' . $suffix, $freeOrders[1] ?? 29);

            $sealA = $mkSec($courtA, 'SEALING', 'P16SA' . $suffix, 'Sealing A ' . $suffix);
            $scrutA = $mkSec($courtA, 'SCRUTINY', 'P16SCA' . $suffix, 'Scrutiny A ' . $suffix);
            $benchA = $mkSec($courtA, 'BENCH_CLERK', 'P16BA' . $suffix, 'Bench A ' . $suffix);
            $copyA = $mkSec($courtA, 'COPY', 'P16CPA' . $suffix, 'Copy A ' . $suffix);
            $storeA = $mkSec($courtA, 'STORE_ROOM', 'P16STA' . $suffix, 'Store Room A ' . $suffix);
            $recA = $mkSec($courtA, 'RECORD_SECTION', 'P16RCA' . $suffix, 'Record Section A ' . $suffix);
            $storeB = $mkSec($courtB, 'STORE_ROOM', 'P16STB' . $suffix, 'Store Room B ' . $suffix);
            $storeAT1 = $mkTbl($courtA, $storeA, 'P16STT1' . $suffix, 'Store Desk 1');

            $cfU = $mkUser('p16_cf_' . strtolower($suffix), 'P16 CF', 'COMMON_FILING_STAFF', null, $cfSecId);
            $saU = $mkUser('p16_sa_' . strtolower($suffix), 'P16 SA', 'SUPER_ADMIN', null, null);
            $sealAU = $mkUser('p16_sl_' . strtolower($suffix), 'P16 Seal', 'SECTION_STAFF', $courtA, $sealA);
            $scrutAU = $mkUser('p16_sc_' . strtolower($suffix), 'P16 Scrut', 'SECTION_STAFF', $courtA, $scrutA);
            $benchAU = $mkUser('p16_ba_' . strtolower($suffix), 'P16 Bench', 'SECTION_STAFF', $courtA, $benchA);
            $copyAU = $mkUser('p16_cp_' . strtolower($suffix), 'P16 Copy', 'SECTION_STAFF', $courtA, $copyA);
            $storeAU = $mkUser('p16_sta_' . strtolower($suffix), 'P16 Store A', 'SECTION_STAFF', $courtA, $storeA);
            $storeAT1U = $mkUser('p16_stt1_' . strtolower($suffix), 'P16 Store Desk 1', 'TABLE_STAFF', $courtA, $storeA, $storeAT1);
            $recAU = $mkUser('p16_rca_' . strtolower($suffix), 'P16 Record A', 'SECTION_STAFF', $courtA, $recA);
            $storeBU = $mkUser('p16_stb_' . strtolower($suffix), 'P16 Store B', 'SECTION_STAFF', $courtB, $storeB);

            // 2. Storage location hierarchy configuration & validation
            $room1 = StorageLocationService::createRoom($pdo, $courtA, $storeA, 'P16RM1' . $suffix, 'Room 01', $saU['user_id'], '127.0.0.1');
            $rack1 = StorageLocationService::createRack($pdo, $room1, 'RK1', 'Rack 01', $saU['user_id'], '127.0.0.1');
            $shelf1 = StorageLocationService::createShelf($pdo, $rack1, 'SH1', 'Shelf 01', $saU['user_id'], '127.0.0.1');
            $shelf2 = StorageLocationService::createShelf($pdo, $rack1, 'SH2', 'Shelf 02', $saU['user_id'], '127.0.0.1');
            $pos1 = StorageLocationService::createPosition($pdo, $shelf1, 'POS1', 'Position 01', true, $saU['user_id'], '127.0.0.1');
            $pos2 = StorageLocationService::createPosition($pdo, $shelf1, 'POS2', 'Position 02', true, $saU['user_id'], '127.0.0.1');
            $dupRoomFail = $expectFail(fn () => StorageLocationService::createRoom($pdo, $courtA, $storeA, 'P16RM1' . $suffix, 'Dup Room', $saU['user_id'], '127.0.0.1'));
            $badCourtRoomFail = $expectFail(fn () => StorageLocationService::createRoom($pdo, $courtB, $storeA, 'P16BAD' . $suffix, 'Bad', $saU['user_id'], '127.0.0.1'));

            $this->assertTrue(
                $room1 > 0 && $rack1 > 0 && $shelf1 > 0 && $pos1 > 0 && $dupRoomFail && $badCourtRoomFail,
                'P16-Loc-01: Room -> Rack -> Shelf -> Exclusive Position created; duplicates and cross-court room rejected'
            );

            // Helper: prepare verified Bench Clerk bundle with 2 docs
            $mkBenchCase = function (string $tNo, string $pNo) use ($pdo, $cfU, $sealAU, $scrutAU, $benchAU, $courtA, $sealA, $scrutA, $benchA, $docTypeId, $todayIst): array {
                $reg = CaseRegistrationService::registerCase($pdo, $cfU['auth'], [
                    'temporary_case_number'       => $tNo,
                    'case_type'                   => 'CIVIL',
                    'case_title'                  => 'P16 Case ' . $pNo,
                    'filing_date'                 => $todayIst,
                    'court_id'                    => $courtA,
                    'intended_sealing_section_id' => $sealA,
                    'submission_token'            => bin2hex(random_bytes(16)),
                ], [
                    ['document_type_id' => $docTypeId, 'document_title' => 'Plaint ' . $tNo, 'page_count' => 10, 'bundle_order_index' => 1],
                    ['document_type_id' => $docTypeId, 'document_title' => 'Exhibit ' . $tNo, 'page_count' => 5, 'bundle_order_index' => 2],
                ], '127.0.0.1');
                $bid = (int) $reg['bundle_id'];
                $cid = (int) $reg['case_id'];
                $bTok = (string) $pdo->query("SELECT q.qr_token FROM qr_codes q JOIN case_bundles cb ON cb.tracked_entity_id=q.tracked_entity_id WHERE cb.bundle_id=$bid AND q.qr_status='ACTIVE'")->fetchColumn();
                $docs = $pdo->query("SELECT d.document_id, q.qr_token FROM documents d JOIN qr_codes q ON q.tracked_entity_id=d.tracked_entity_id WHERE d.bundle_id=$bid AND q.qr_status='ACTIVE' ORDER BY d.bundle_order_index ASC")->fetchAll();
                MovementService::dispatchByQrToken($pdo, $cfU['auth'], ['qr_token' => $bTok, 'destination_type' => 'INTERNAL', 'destination_court_id' => $courtA, 'destination_section_id' => $sealA], '127.0.0.1');
                MovementService::acknowledgeReceiptByQrToken($pdo, $sealAU['auth'], ['qr_token' => $bTok], '127.0.0.1');
                SealingService::confirmBundleSealing($pdo, $sealAU['auth'], $bid, 'Sealed', '127.0.0.1');
                MovementService::dispatchByQrToken($pdo, $sealAU['auth'], ['qr_token' => $bTok, 'destination_type' => 'INTERNAL', 'destination_court_id' => $courtA, 'destination_section_id' => $scrutA], '127.0.0.1');
                MovementService::acknowledgeReceiptByQrToken($pdo, $scrutAU['auth'], ['qr_token' => $bTok], '127.0.0.1');
                $det = ScrutinyService::getPendingScrutinyBundleDetails($pdo, $scrutAU['auth'], $bid, false);
                ScrutinyService::verifyAndAssignPermanentNumber($pdo, $scrutAU['auth'], $bid, [
                    'permanent_case_number' => $pNo,
                    'verified_document_ids' => array_map(static fn (array $d): int => (int) $d['document_id'], $docs),
                    'index_version_id'      => (int) $det['active_index']['index_version_id'],
                    'scrutiny_remarks'      => 'OK',
                ], '127.0.0.1');
                MovementService::dispatchByQrToken($pdo, $scrutAU['auth'], ['qr_token' => $bTok, 'destination_type' => 'INTERNAL', 'destination_court_id' => $courtA, 'destination_section_id' => $benchA], '127.0.0.1');
                MovementService::acknowledgeReceiptByQrToken($pdo, $benchAU['auth'], ['qr_token' => $bTok], '127.0.0.1');
                return ['case_id' => $cid, 'bundle_id' => $bid, 'bTok' => $bTok, 'd1Id' => (int) $docs[0]['document_id'], 'd1Tok' => (string) $docs[0]['qr_token'], 'tempNo' => $tNo, 'permNo' => $pNo];
            };

            $c1 = $mkBenchCase('P16T1-' . $suffix, 'P16-OS-1/' . $suffix);
            $c2 = $mkBenchCase('P16T2-' . $suffix, 'P16-OS-2/' . $suffix);

            // 3. Incomplete bundle validation blocks storage dispatch until Copy doc reinserted
            MovementService::dispatchByQrToken($pdo, $benchAU['auth'], ['qr_token' => $c1['d1Tok'], 'destination_type' => 'INTERNAL', 'destination_court_id' => $courtA, 'destination_section_id' => $copyA], '127.0.0.1');
            $incBlocked = $expectFail(fn () => MovementService::dispatchByQrToken($pdo, $benchAU['auth'], ['qr_token' => $c1['bTok'], 'destination_type' => 'INTERNAL', 'destination_court_id' => $courtA, 'destination_section_id' => $storeA], '127.0.0.1'));
            MovementService::acknowledgeReceiptByQrToken($pdo, $copyAU['auth'], ['qr_token' => $c1['d1Tok']], '127.0.0.1');
            MovementService::dispatchByQrToken($pdo, $copyAU['auth'], ['qr_token' => $c1['d1Tok'], 'destination_type' => 'INTERNAL', 'destination_court_id' => $courtA, 'destination_section_id' => $benchA], '127.0.0.1');
            MovementService::acknowledgeReceiptByQrToken($pdo, $benchAU['auth'], ['qr_token' => $c1['d1Tok'], 'confirm_bundle_reinsertion' => '1'], '127.0.0.1');
            $crossStoreFail = $expectFail(fn () => MovementService::dispatchByQrToken($pdo, $benchAU['auth'], ['qr_token' => $c1['bTok'], 'destination_type' => 'INTERNAL', 'destination_court_id' => $courtB, 'destination_section_id' => $storeB], '127.0.0.1'));

            $this->assertTrue($incBlocked && $crossStoreFail, 'P16-Guard-01: Blocks storage dispatch when document is detached and rejects cross-court storage');

            // 4. Full Storage Dispatch -> QR Receipt (PENDING_STORAGE_LOCATION) -> Assign Exclusive Position
            MovementService::dispatchByQrToken($pdo, $benchAU['auth'], ['qr_token' => $c1['bTok'], 'destination_type' => 'INTERNAL', 'destination_court_id' => $courtA, 'destination_section_id' => $storeA], '127.0.0.1');
            $wrongRecv = $expectFail(fn () => MovementService::acknowledgeReceiptByQrToken($pdo, $storeBU['auth'], ['qr_token' => $c1['bTok']], '127.0.0.1'));
            $docQRDenied = $expectFail(fn () => QrScannerService::resolveScannedQr($pdo, $storeAU['auth'], $c1['d1Tok'], 'dispatch', '127.0.0.1'));
            MovementService::acknowledgeReceiptByQrToken($pdo, $storeAU['auth'], ['qr_token' => $c1['bTok']], '127.0.0.1');
            $stAfterRecv = (string) $pdo->query("SELECT storage_status FROM case_bundles WHERE bundle_id={$c1['bundle_id']}")->fetchColumn();

            StorageService::assignStorageLocation($pdo, $storeAU['auth'], $c1['bundle_id'], $room1, $rack1, $shelf1, $pos1, 'Stored initial', '127.0.0.1');
            $stAfterAssign = (string) $pdo->query("SELECT storage_status FROM case_bundles WHERE bundle_id={$c1['bundle_id']}")->fetchColumn();
            $occDeactFail = $expectFail(fn () => StorageLocationService::setLocationActive($pdo, 'POSITION', $pos1, false, $saU['user_id'], '127.0.0.1'));

            $this->assertTrue(
                $wrongRecv && $docQRDenied && $stAfterRecv === 'PENDING_STORAGE_LOCATION' && $stAfterAssign === 'STORED' && $occDeactFail,
                'P16-Store-01: Receipt sets PENDING_STORAGE_LOCATION, assignment sets STORED, wrong court/docQR/occupied deactivation blocked'
            );

            // 5. Exclusive position conflict & shared shelf multi-bundle support + Relocation
            MovementService::dispatchByQrToken($pdo, $benchAU['auth'], ['qr_token' => $c2['bTok'], 'destination_type' => 'INTERNAL', 'destination_court_id' => $courtA, 'destination_section_id' => $storeA], '127.0.0.1');
            MovementService::acknowledgeReceiptByQrToken($pdo, $storeAU['auth'], ['qr_token' => $c2['bTok']], '127.0.0.1');
            $exclConflict = $expectFail(fn () => StorageService::assignStorageLocation($pdo, $storeAU['auth'], $c2['bundle_id'], $room1, $rack1, $shelf1, $pos1, 'Conflict', '127.0.0.1'));
            StorageService::assignStorageLocation($pdo, $storeAU['auth'], $c2['bundle_id'], $room1, $rack1, $shelf2, null, 'Shared shelf', '127.0.0.1');
            $sameLocRelocFail = $expectFail(fn () => StorageService::relocateBundle($pdo, $storeAU['auth'], $c1['bundle_id'], $room1, $rack1, $shelf1, $pos1, 'Same', '127.0.0.1'));
            StorageService::relocateBundle($pdo, $storeAU['auth'], $c1['bundle_id'], $room1, $rack1, $shelf2, null, 'Moved to shared shelf 2', '127.0.0.1');
            $storedList = StorageService::listBundlesPaginated($pdo, $storeAU['auth'], 'STORED', ['shelf_id' => $shelf2], 1, 10);

            $this->assertTrue(
                $exclConflict && $sameLocRelocFail && $storedList['total'] === 2,
                'P16-Reloc-01: Exclusive position conflict & same-location relocate rejected; shared shelf holds 2 bundles'
            );

            // 6. Retrieval (pending dispatch -> dispatch -> Bench receipt) & Return -> Restore
            StorageService::markRetrievedPendingDispatch($pdo, $storeAU['auth'], $c1['bundle_id'], 'Collected from shelf', '127.0.0.1');
            $stRetPend = (string) $pdo->query("SELECT storage_status FROM case_bundles WHERE bundle_id={$c1['bundle_id']}")->fetchColumn();
            MovementService::dispatchByQrToken($pdo, $storeAU['auth'], ['qr_token' => $c1['bTok'], 'destination_type' => 'INTERNAL', 'destination_court_id' => $courtA, 'destination_section_id' => $benchA], '127.0.0.1');
            MovementService::acknowledgeReceiptByQrToken($pdo, $benchAU['auth'], ['qr_token' => $c1['bTok']], '127.0.0.1');
            MovementService::dispatchByQrToken($pdo, $benchAU['auth'], ['qr_token' => $c1['bTok'], 'destination_type' => 'INTERNAL', 'destination_court_id' => $courtA, 'destination_section_id' => $storeA], '127.0.0.1');
            MovementService::acknowledgeReceiptByQrToken($pdo, $storeAU['auth'], ['qr_token' => $c1['bTok']], '127.0.0.1');
            $stReturned = (string) $pdo->query("SELECT storage_status FROM case_bundles WHERE bundle_id={$c1['bundle_id']}")->fetchColumn();
            StorageService::assignStorageLocation($pdo, $storeAU['auth'], $c1['bundle_id'], $room1, $rack1, $shelf1, $pos2, 'Restored', '127.0.0.1');
            $histCnt = (int) $pdo->query("SELECT COUNT(*) FROM storage_assignments WHERE bundle_id={$c1['bundle_id']}")->fetchColumn();

            $this->assertTrue(
                $stRetPend === 'RETRIEVED_PENDING_DISPATCH' && $stReturned === 'RETURNED_PENDING_STORAGE' && $histCnt === 3,
                'P16-RetrieveReturn-01: Retrieval pending dispatch, Bench return, RETURNED_PENDING_STORAGE, and re-storage preserve 3 history rows'
            );

            // 7. Live HTTP verification for Store Room dashboard & pages
            $port = random_int(18600, 18999);
            $baseUrl = 'http://127.0.0.1:' . $port;
            $env = getenv();
            $env['JUDICIAL_TRACK_DB_PROFILE'] = 'test';
            $proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $this->root . '/router.php'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->root, $env);
            $ready = false;
            for ($i = 0; $i < 30; $i++) {
                $fp = @fsockopen('127.0.0.1', $port, $en, $es, 0.2);
                if (is_resource($fp)) { fclose($fp); $ready = true; break; }
                usleep(100000);
            }
            if (!$ready) { throw new RuntimeException('Built-in server failed to start.'); }
            $http = static function (string $url, ?array $post, string &$ck): array {
                $ch = curl_init($url);
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
                curl_setopt($ch, CURLOPT_TIMEOUT, 15);
                if ($ck !== '') { curl_setopt($ch, CURLOPT_COOKIE, $ck); }
                $hdrs = [];
                curl_setopt($ch, CURLOPT_HEADERFUNCTION, static function ($c, $l) use (&$hdrs): int { $hdrs[] = trim($l); return strlen($l); });
                if ($post !== null) { curl_setopt($ch, CURLOPT_POST, true); curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post)); }
                $body = (string) curl_exec($ch);
                $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                curl_close($ch);
                foreach ($hdrs as $h) {
                    if (stripos($h, 'Set-Cookie:') === 0) { $ck = trim(explode(';', substr($h, 11), 2)[0]); }
                }
                return ['code' => $code, 'body' => $body];
            };
            $ck = '';
            $pg = $http($baseUrl . '/login.php', null, $ck);
            preg_match('/name="csrf_token"[^>]*value="([^"]+)"/', $pg['body'], $m);
            $http($baseUrl . '/login.php', ['csrf_token' => $m[1] ?? '', 'username' => $storeAU['username'], 'password' => $pwd], $ck);
            $rDash = $http($baseUrl . '/section/dashboard.php', null, $ck);
            $rPend = $http($baseUrl . '/storage/pending.php', null, $ck);
            $rStor = $http($baseUrl . '/storage/stored.php', null, $ck);
            $rLoc = $http($baseUrl . '/storage/locations.php', null, $ck);
            $rRet = $http($baseUrl . '/storage/retrieved.php', null, $ck);
            $hasWarn = static fn (string $s): bool => (bool) preg_match('/(Warning:|Notice:|Fatal error:|Deprecated:|Undefined (array key|variable))/', $s);

            $this->assertTrue(
                $rDash['code'] === 200 && !$hasWarn($rDash['body']) && str_contains($rDash['body'], 'Stored Bundles')
                && $rPend['code'] === 200 && !$hasWarn($rPend['body'])
                && $rStor['code'] === 200 && !$hasWarn($rStor['body'])
                && $rLoc['code'] === 200 && !$hasWarn($rLoc['body'])
                && $rRet['code'] === 200 && !$hasWarn($rRet['body']),
                'P16-HTTP-01: Store Room dashboard and all 4 storage pages render HTTP 200 with zero PHP warnings'
            );
        } catch (Throwable $e) {
            $this->fail('Phase 16 Test Execution Error', $e->getMessage());
        } finally {
            if (is_resource($proc)) {
                foreach ($pipes as $p) { if (is_resource($p)) { fclose($p); } }
                proc_terminate($proc);
                proc_close($proc);
            }
            if (isset($pdo) && $pdo instanceof PDO) {
                if (count($created['user_ids']) > 0) {
                    $u = implode(',', array_map('intval', $created['user_ids']));
                    $pdo->exec("UPDATE user_assignments SET is_active = FALSE, is_primary = FALSE, effective_until = NOW() WHERE user_id IN ($u) AND is_active = TRUE");
                    $pdo->exec("UPDATE users SET account_status = 'DEACTIVATED' WHERE user_id IN ($u)");
                }
                if (count($created['table_ids']) > 0) {
                    $pdo->exec('UPDATE section_tables SET is_active = FALSE WHERE table_id IN (' . implode(',', array_map('intval', $created['table_ids'])) . ')');
                }
                if (count($created['section_ids']) > 0) {
                    $pdo->exec('UPDATE sections SET is_active = FALSE WHERE section_id IN (' . implode(',', array_map('intval', $created['section_ids'])) . ')');
                }
                if (count($created['court_ids']) > 0) {
                    $pdo->exec('UPDATE courts SET is_active = FALSE WHERE court_id IN (' . implode(',', array_map('intval', $created['court_ids'])) . ')');
                }
            }
        }

        echo sprintf('Summary: %d passed, %d failed', $this->passed, $this->failed) . PHP_EOL;
        return $this->failed === 0 ? 0 : 1;
    }
}

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    $runner = new Phase16StorageMovementTestRunner($root);
    exit($runner->run());
}

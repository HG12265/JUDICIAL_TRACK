<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Phase 14 Automated Verification Suite
 * Court-to-Court Physical Case Bundle Transfer Through Scrutiny (Sheristadar).
 *
 * Usage:
 *   php tests/phase14/Phase14CourtTransferTest.php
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
require_once $root . '/includes/services/MovementService.php';
require_once $root . '/includes/workspace/WorkspaceNav.php';

final class Phase14CourtTransferTestRunner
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
        echo '=== Phase 14 Court-to-Court Physical Case Bundle Transfer Tests (Profile: test) ===' . PHP_EOL;

        try {
            $pdo = JudicialTrackDatabase::connect('test', $this->root);
        } catch (Throwable $e) {
            $this->fail('Phase 14 Test DB Connection', $e->getMessage());
            echo sprintf('Summary: %d passed, %d failed', $this->passed, $this->failed) . PHP_EOL;
            return 1;
        }

        $suffix = strtoupper(bin2hex(random_bytes(3)));
        $pwd = 'Phase14Test#2026!';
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

            // 1. Schema, migration, indexes, rules, immutability
            $mig25 = (int) $pdo->query("SELECT COUNT(*) FROM schema_migrations WHERE version = '025_phase14_intercourt_bundle_transfer.sql'")->fetchColumn();
            $uqActive = (int) $pdo->query("SELECT COUNT(*) FROM pg_indexes WHERE indexname='uq_court_transfers_one_active_per_bundle'")->fetchColumn();
            $uqVer = (int) $pdo->query("SELECT COUNT(*) FROM pg_indexes WHERE indexname='uq_ctv_one_verified_per_transfer'")->fetchColumn();
            $rulesCnt = (int) $pdo->query("SELECT COUNT(*) FROM workflow_rules WHERE rule_code IN ('BENCH_TO_SCRUTINY_TRANSFER','SCRUTINY_TO_SCRUTINY_TRANSFER') AND is_active=TRUE")->fetchColumn();
            $newTbls = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='public' AND table_name IN ('court_transfer_verifications','court_transfer_document_checks','court_transfer_discrepancies')")->fetchColumn();

            $this->assertTrue(
                $mig25 === 1 && $uqActive === 1 && $uqVer === 1 && $rulesCnt === 2 && $newTbls === 3,
                'P14-Schema-01: Migration 025 extends court_transfers, adds 3 verification/discrepancy tables, unique active/verified indexes, and 2 rules'
            );

            // Helper fixtures (reusable 3 courts under MAX_COURTS=33)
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
            for ($ord = 33; $ord >= 1 && count($freeOrders) < 3; $ord--) {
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
            $mkUser = static function (string $uname, string $fname, string $roleCode, ?int $cid, ?int $sid, ?int $tid = null) use ($pdo, $roleMap, $hash, $pwd, &$created): array {
                $empCode = 'P14-' . strtoupper(bin2hex(random_bytes(3)));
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

            $courtA = $mkCourt('P14-COURT-A', 'P14 Court A ' . $suffix, $freeOrders[0] ?? 30);
            $courtB = $mkCourt('P14-COURT-B', 'P14 Court B ' . $suffix, $freeOrders[1] ?? 31);
            $courtC = $mkCourt('P14-COURT-C', 'P14 Court C ' . $suffix, $freeOrders[2] ?? 32);

            $sealA = $mkSec($courtA, 'SEALING', 'P14SA' . $suffix, 'Sealing A ' . $suffix);
            $scrutA = $mkSec($courtA, 'SCRUTINY', 'P14SCA' . $suffix, 'Scrutiny A ' . $suffix);
            $benchA = $mkSec($courtA, 'BENCH_CLERK', 'P14BA' . $suffix, 'Bench A ' . $suffix);
            $copyA = $mkSec($courtA, 'COPY', 'P14CPA' . $suffix, 'Copy A ' . $suffix);
            $hallA = $mkSec($courtA, 'COURT_HALL', 'P14HA' . $suffix, 'Hall A ' . $suffix);
            $stenoA = $mkSec($courtA, 'STENO', 'P14STA' . $suffix, 'Steno A ' . $suffix);

            $scrutB = $mkSec($courtB, 'SCRUTINY', 'P14SCB' . $suffix, 'Scrutiny B ' . $suffix);
            $benchB = $mkSec($courtB, 'BENCH_CLERK', 'P14BB' . $suffix, 'Bench B ' . $suffix);
            $hallB = $mkSec($courtB, 'COURT_HALL', 'P14HB' . $suffix, 'Hall B ' . $suffix);
            $copyB = $mkSec($courtB, 'COPY', 'P14CPB' . $suffix, 'Copy B ' . $suffix);
            $stenoB = $mkSec($courtB, 'STENO', 'P14STB' . $suffix, 'Steno B ' . $suffix);

            $scrutC = $mkSec($courtC, 'SCRUTINY', 'P14SCC' . $suffix, 'Scrutiny C ' . $suffix);
            $benchC = $mkSec($courtC, 'BENCH_CLERK', 'P14BC' . $suffix, 'Bench C ' . $suffix);

            $cfU = $mkUser('p14_cf_' . strtolower($suffix), 'P14 CF', 'COMMON_FILING_STAFF', null, $cfSecId);
            $saU = $mkUser('p14_sa_' . strtolower($suffix), 'P14 Super Admin', 'SUPER_ADMIN', null, null);
            $caAU = $mkUser('p14_ca_a_' . strtolower($suffix), 'P14 Court Admin A', 'COURT_ADMIN', $courtA, null);
            $caCU = $mkUser('p14_ca_c_' . strtolower($suffix), 'P14 Court Admin C', 'COURT_ADMIN', $courtC, null);
            $sealAU = $mkUser('p14_sl_' . strtolower($suffix), 'P14 Seal A', 'SECTION_STAFF', $courtA, $sealA);
            $scrutAU = $mkUser('p14_sca_' . strtolower($suffix), 'P14 Scrut A', 'SECTION_STAFF', $courtA, $scrutA);
            $benchAU = $mkUser('p14_ba_' . strtolower($suffix), 'P14 Bench A', 'SECTION_STAFF', $courtA, $benchA);
            $copyAU = $mkUser('p14_cpa_' . strtolower($suffix), 'P14 Copy A', 'SECTION_STAFF', $courtA, $copyA);
            $scrutBU = $mkUser('p14_scb_' . strtolower($suffix), 'P14 Scrut B', 'SECTION_STAFF', $courtB, $scrutB);
            $benchBU = $mkUser('p14_bb_' . strtolower($suffix), 'P14 Bench B', 'SECTION_STAFF', $courtB, $benchB);
            $hallBU = $mkUser('p14_hb_' . strtolower($suffix), 'P14 Hall B', 'SECTION_STAFF', $courtB, $hallB);
            $copyBU = $mkUser('p14_cpb_' . strtolower($suffix), 'P14 Copy B', 'SECTION_STAFF', $courtB, $copyB);
            $stenoBU = $mkUser('p14_stb_' . strtolower($suffix), 'P14 Steno B', 'SECTION_STAFF', $courtB, $stenoB);
            $scrutCU = $mkUser('p14_scc_' . strtolower($suffix), 'P14 Scrut C', 'SECTION_STAFF', $courtC, $scrutC);
            $benchCU = $mkUser('p14_bc_' . strtolower($suffix), 'P14 Bench C', 'SECTION_STAFF', $courtC, $benchC);

            // Register case with 2 docs -> Sealing -> Scrutiny -> Perm No -> Bench A
            $tempNo = 'P14-TMP-' . $suffix;
            $permNo = 'P14-OS-100/' . $suffix;
            $reg = CaseRegistrationService::registerCase($pdo, $cfU['auth'], [
                'temporary_case_number'       => $tempNo,
                'case_type'                   => 'CIVIL',
                'case_title'                  => 'P14 Transfer Case ' . $suffix,
                'filing_date'                 => $todayIst,
                'court_id'                    => $courtA,
                'intended_sealing_section_id' => $sealA,
                'submission_token'            => bin2hex(random_bytes(16)),
            ], [
                ['document_type_id' => $docTypeId, 'document_title' => 'Plaint ' . $suffix, 'page_count' => 12, 'bundle_order_index' => 1],
                ['document_type_id' => $docTypeId, 'document_title' => 'Exhibit ' . $suffix, 'page_count' => 6, 'bundle_order_index' => 2],
            ], '127.0.0.1');
            $caseId = (int) $reg['case_id'];
            $bundleId = (int) $reg['bundle_id'];
            $bTok = (string) $pdo->query("SELECT q.qr_token FROM qr_codes q JOIN case_bundles cb ON cb.tracked_entity_id=q.tracked_entity_id WHERE cb.bundle_id=$bundleId AND q.qr_status='ACTIVE'")->fetchColumn();
            $docs = $pdo->query("SELECT d.document_id, q.qr_token FROM documents d JOIN qr_codes q ON q.tracked_entity_id=d.tracked_entity_id WHERE d.bundle_id=$bundleId AND q.qr_status='ACTIVE' ORDER BY d.bundle_order_index ASC")->fetchAll();
            $d1Id = (int) $docs[0]['document_id'];
            $d1Tok = (string) $docs[0]['qr_token'];
            $d2Id = (int) $docs[1]['document_id'];
            $d2Tok = (string) $docs[1]['qr_token'];

            MovementService::dispatchByQrToken($pdo, $cfU['auth'], ['qr_token' => $bTok, 'destination_type' => 'INTERNAL', 'destination_court_id' => $courtA, 'destination_section_id' => $sealA], '127.0.0.1');
            MovementService::acknowledgeReceiptByQrToken($pdo, $sealAU['auth'], ['qr_token' => $bTok], '127.0.0.1');
            SealingService::confirmBundleSealing($pdo, $sealAU['auth'], $bundleId, 'Sealed', '127.0.0.1');
            MovementService::dispatchByQrToken($pdo, $sealAU['auth'], ['qr_token' => $bTok, 'destination_type' => 'INTERNAL', 'destination_court_id' => $courtA, 'destination_section_id' => $scrutA], '127.0.0.1');
            MovementService::acknowledgeReceiptByQrToken($pdo, $scrutAU['auth'], ['qr_token' => $bTok], '127.0.0.1');
            $det = ScrutinyService::getPendingScrutinyBundleDetails($pdo, $scrutAU['auth'], $bundleId, false);
            ScrutinyService::verifyAndAssignPermanentNumber($pdo, $scrutAU['auth'], $bundleId, [
                'permanent_case_number' => $permNo,
                'verified_document_ids' => [$d1Id, $d2Id],
                'index_version_id'      => (int) $det['active_index']['index_version_id'],
                'scrutiny_remarks'      => 'Initial verification OK',
            ], '127.0.0.1');
            MovementService::dispatchByQrToken($pdo, $scrutAU['auth'], ['qr_token' => $bTok, 'destination_type' => 'INTERNAL', 'destination_court_id' => $courtA, 'destination_section_id' => $benchA], '127.0.0.1');
            MovementService::acknowledgeReceiptByQrToken($pdo, $benchAU['auth'], ['qr_token' => $bTok], '127.0.0.1');

            // 2. Incomplete bundle validation: detach doc1 to Copy A -> transfer initiation blocked!
            MovementService::dispatchByQrToken($pdo, $benchAU['auth'], ['qr_token' => $d1Tok, 'destination_type' => 'INTERNAL', 'destination_court_id' => $courtA, 'destination_section_id' => $copyA], '127.0.0.1');
            $blockedInTransit = $expectFail(fn () => MovementService::dispatchByQrToken($pdo, $benchAU['auth'], ['qr_token' => $bTok, 'destination_type' => 'INTERNAL', 'destination_court_id' => $courtA, 'destination_section_id' => $scrutA], '127.0.0.1'));
            MovementService::acknowledgeReceiptByQrToken($pdo, $copyAU['auth'], ['qr_token' => $d1Tok], '127.0.0.1');
            $blockedAtCopy = $expectFail(fn () => MovementService::dispatchByQrToken($pdo, $benchAU['auth'], ['qr_token' => $bTok, 'destination_type' => 'INTERNAL', 'destination_court_id' => $courtA, 'destination_section_id' => $scrutA], '127.0.0.1'));
            MovementService::dispatchByQrToken($pdo, $copyAU['auth'], ['qr_token' => $d1Tok, 'destination_type' => 'INTERNAL', 'destination_court_id' => $courtA, 'destination_section_id' => $benchA], '127.0.0.1');
            MovementService::acknowledgeReceiptByQrToken($pdo, $benchAU['auth'], ['qr_token' => $d1Tok], '127.0.0.1'); // RETURNED_PENDING_REINSERTION
            $blockedPendingReins = $expectFail(fn () => MovementService::dispatchByQrToken($pdo, $benchAU['auth'], ['qr_token' => $bTok, 'destination_type' => 'INTERNAL', 'destination_court_id' => $courtA, 'destination_section_id' => $scrutA], '127.0.0.1'));

            // Reinsert doc1 explicitly -> complete bundle!
            CopyDocumentService::confirmPendingReinsertion($pdo, $benchAU['auth'], $d1Id, 'Reinserted before transfer', '127.0.0.1');
            $directCrossDenied = $expectFail(fn () => MovementService::dispatchByQrToken($pdo, $benchAU['auth'], ['qr_token' => $bTok, 'destination_type' => 'INTERNAL', 'destination_court_id' => $courtB, 'destination_section_id' => $benchB], '127.0.0.1'));

            $this->assertTrue(
                $blockedInTransit && $blockedAtCopy && $blockedPendingReins && $directCrossDenied,
                'P14-Incomplete-01: Blocks transfer when doc is in transit, at Copy, or pending reinsertion; blocks direct cross-court Bench transfer'
            );

            // 3. Full 7-step transfer helper for Court A -> B, B -> C, C -> A, A -> B again
            $runTransfer = function (array $fromBench, int $fromCourt, int $fromScrut, array $fromScrutU, int $toCourt, int $toScrut, array $toScrutU, int $toBench, array $toBenchU, string $reason, bool $testNegatives = false) use ($pdo, $bTok, $d1Id, $d2Id, $d1Tok, $bundleId, $expectFail): int {
                // Step 1: Source Bench -> Source Scrutiny
                MovementService::dispatchByQrToken($pdo, $fromBench['auth'], ['qr_token' => $bTok, 'destination_type' => 'INTERNAL', 'destination_court_id' => $fromCourt, 'destination_section_id' => $fromScrut], '127.0.0.1');
                $tr = CourtTransferService::getActiveTransferForBundle($pdo, $bundleId);
                $trId = (int) $tr['transfer_id'];

                if ($testNegatives) {
                    // Reject duplicate initiation, Other bypass, doc QR during transfer
                    if (!$expectFail(fn () => MovementService::dispatchByQrToken($pdo, $fromBench['auth'], ['qr_token' => $bTok, 'destination_type' => 'INTERNAL', 'destination_court_id' => $fromCourt, 'destination_section_id' => $fromScrut], '127.0.0.1'))) {
                        throw new RuntimeException('Duplicate transfer dispatch was not blocked.');
                    }
                    if (!$expectFail(fn () => MovementService::dispatchByQrToken($pdo, $fromBench['auth'], ['qr_token' => $d1Tok, 'destination_type' => 'INTERNAL', 'destination_court_id' => $fromCourt, 'destination_section_id' => $fromScrut], '127.0.0.1'))) {
                        throw new RuntimeException('Individual doc dispatch during active transfer was not blocked.');
                    }
                }

                // Step 2: Source Scrutiny Receipt
                MovementService::acknowledgeReceiptByQrToken($pdo, $fromScrutU['auth'], ['qr_token' => $bTok], '127.0.0.1');

                if ($testNegatives) {
                    // Empty reason, whitespace reason, same-court intercourt dispatch, Other bypass must fail
                    if (!$expectFail(fn () => MovementService::dispatchByQrToken($pdo, $fromScrutU['auth'], ['qr_token' => $bTok, 'destination_type' => 'INTERNAL', 'destination_court_id' => $toCourt, 'destination_section_id' => $toScrut, 'transfer_reason' => '   '], '127.0.0.1'))) {
                        throw new RuntimeException('Whitespace transfer reason was not blocked.');
                    }
                    if (!$expectFail(fn () => MovementService::dispatchByQrToken($pdo, $fromScrutU['auth'], ['qr_token' => $bTok, 'destination_type' => 'INTERNAL', 'destination_court_id' => $fromCourt, 'destination_section_id' => $fromScrut, 'transfer_reason' => $reason], '127.0.0.1'))) {
                        throw new RuntimeException('Same-court inter-court dispatch was not blocked.');
                    }
                    if (!$expectFail(fn () => MovementService::dispatchByQrToken($pdo, $fromScrutU['auth'], ['qr_token' => $bTok, 'destination_type' => 'OTHER', 'other_destination_text' => 'Bypass'], '127.0.0.1'))) {
                        throw new RuntimeException('Other bypass during transfer was not blocked.');
                    }
                }

                // Step 3: Inter-court dispatch
                MovementService::dispatchByQrToken($pdo, $fromScrutU['auth'], ['qr_token' => $bTok, 'destination_type' => 'INTERNAL', 'destination_court_id' => $toCourt, 'destination_section_id' => $toScrut, 'transfer_reason' => $reason], '127.0.0.1');

                // Step 4: Destination Scrutiny Receipt
                MovementService::acknowledgeReceiptByQrToken($pdo, $toScrutU['auth'], ['qr_token' => $bTok], '127.0.0.1');

                if ($testNegatives) {
                    // Onward dispatch before verification must fail!
                    if (!$expectFail(fn () => MovementService::dispatchByQrToken($pdo, $toScrutU['auth'], ['qr_token' => $bTok, 'destination_type' => 'INTERNAL', 'destination_court_id' => $toCourt, 'destination_section_id' => $toBench], '127.0.0.1'))) {
                        throw new RuntimeException('Unverified onward dispatch was not blocked.');
                    }
                    // Forged doc ID must fail
                    if (!$expectFail(fn () => CourtTransferService::recordTransferVerification($pdo, $toScrutU['auth'], $trId, ['verified_document_ids' => [999999999], 'submit_mode' => 'VERIFY'], '127.0.0.1'))) {
                        throw new RuntimeException('Forged doc ID was not blocked.');
                    }
                }

                // Step 5: Physical document verification
                CourtTransferService::recordTransferVerification($pdo, $toScrutU['auth'], $trId, ['verified_document_ids' => [$d1Id, $d2Id], 'submit_mode' => 'VERIFY', 'verification_remarks' => 'Verified all docs'], '127.0.0.1');

                // Step 6: Destination Scrutiny -> Destination Bench Clerk
                MovementService::dispatchByQrToken($pdo, $toScrutU['auth'], ['qr_token' => $bTok, 'destination_type' => 'INTERNAL', 'destination_court_id' => $toCourt, 'destination_section_id' => $toBench], '127.0.0.1');

                // Step 7: Destination Bench Clerk Receipt
                MovementService::acknowledgeReceiptByQrToken($pdo, $toBenchU['auth'], ['qr_token' => $bTok], '127.0.0.1');

                return $trId;
            };

            $trAB1 = $runTransfer($benchAU, $courtA, $scrutA, $scrutAU, $courtB, $scrutB, $scrutBU, $benchB, $benchBU, 'Jurisdiction transfer A to B', true);
            $cAfterAB = $pdo->query("SELECT original_court_id, current_court_id, permanent_case_number, temporary_case_number, responsible_bench_section_id FROM cases WHERE case_id=$caseId")->fetch();
            $tokAfterAB = (string) $pdo->query("SELECT q.qr_token FROM qr_codes q JOIN case_bundles cb ON cb.tracked_entity_id=q.tracked_entity_id WHERE cb.bundle_id=$bundleId AND q.qr_status='ACTIVE'")->fetchColumn();

            $this->assertTrue(
                (int) $cAfterAB['original_court_id'] === $courtA
                && (int) $cAfterAB['current_court_id'] === $courtB
                && (int) $cAfterAB['responsible_bench_section_id'] === $benchB
                && (string) $cAfterAB['permanent_case_number'] === $permNo
                && (string) $cAfterAB['temporary_case_number'] === $tempNo
                && $tokAfterAB === $bTok,
                'P14-Transfer-01: Full 7-step A->B transfer passes all negative checks, preserves original court/case no/QR, updates responsibility to Court B Bench'
            );

            // 4. Verify Court Hall, Copy Section, and Steno work seamlessly after transfer in Court B
            MovementService::dispatchByQrToken($pdo, $benchBU['auth'], ['qr_token' => $bTok, 'destination_type' => 'INTERNAL', 'destination_court_id' => $courtB, 'destination_section_id' => $hallB], '127.0.0.1');
            MovementService::acknowledgeReceiptByQrToken($pdo, $hallBU['auth'], ['qr_token' => $bTok], '127.0.0.1');
            MovementService::dispatchByQrToken($pdo, $hallBU['auth'], ['qr_token' => $bTok, 'destination_type' => 'INTERNAL', 'destination_court_id' => $courtB, 'destination_section_id' => $benchB], '127.0.0.1');
            MovementService::acknowledgeReceiptByQrToken($pdo, $benchBU['auth'], ['qr_token' => $bTok], '127.0.0.1');

            MovementService::dispatchByQrToken($pdo, $benchBU['auth'], ['qr_token' => $bTok, 'destination_type' => 'INTERNAL', 'destination_court_id' => $courtB, 'destination_section_id' => $stenoB], '127.0.0.1');
            MovementService::acknowledgeReceiptByQrToken($pdo, $stenoBU['auth'], ['qr_token' => $bTok], '127.0.0.1');
            MovementService::dispatchByQrToken($pdo, $stenoBU['auth'], ['qr_token' => $bTok, 'destination_type' => 'INTERNAL', 'destination_court_id' => $courtB, 'destination_section_id' => $benchB], '127.0.0.1');
            MovementService::acknowledgeReceiptByQrToken($pdo, $benchBU['auth'], ['qr_token' => $bTok], '127.0.0.1');

            MovementService::dispatchByQrToken($pdo, $benchBU['auth'], ['qr_token' => $d2Tok, 'destination_type' => 'INTERNAL', 'destination_court_id' => $courtB, 'destination_section_id' => $copyB], '127.0.0.1');
            MovementService::acknowledgeReceiptByQrToken($pdo, $copyBU['auth'], ['qr_token' => $d2Tok], '127.0.0.1');
            MovementService::dispatchByQrToken($pdo, $copyBU['auth'], ['qr_token' => $d2Tok, 'destination_type' => 'INTERNAL', 'destination_court_id' => $courtB, 'destination_section_id' => $benchB], '127.0.0.1');
            MovementService::acknowledgeReceiptByQrToken($pdo, $benchBU['auth'], ['qr_token' => $d2Tok, 'confirm_bundle_reinsertion' => '1'], '127.0.0.1');
            $this->pass('P14-PostTransfer-01: Court Hall, Steno, and Copy Section workflows all succeed in receiving Court B');

            // 5. Repeated transfers: B -> C -> A -> B again
            $trBC = $runTransfer($benchBU, $courtB, $scrutB, $scrutBU, $courtC, $scrutC, $scrutCU, $benchC, $benchCU, 'Repeated transfer B to C');
            $trCA = $runTransfer($benchCU, $courtC, $scrutC, $scrutCU, $courtA, $scrutA, $scrutAU, $benchA, $benchAU, 'Return transfer C to A');
            $trAB2 = $runTransfer($benchAU, $courtA, $scrutA, $scrutAU, $courtB, $scrutB, $scrutBU, $benchB, $benchBU, 'Second transfer A to B');

            $totalTr = (int) $pdo->query("SELECT COUNT(*) FROM court_transfers WHERE case_id=$caseId AND transfer_status='COMPLETED'")->fetchColumn();
            $totalVer = (int) $pdo->query("SELECT COUNT(*) FROM court_transfer_verifications WHERE case_id=$caseId AND verification_result='VERIFIED'")->fetchColumn();
            $this->assertTrue(
                $totalTr === 4 && $totalVer === 4 && count(array_unique([$trAB1, $trBC, $trCA, $trAB2])) === 4,
                'P14-Repeat-01: Repeated A->B->C->A->B transfers each preserve separate records and fresh verifications'
            );

            // 6. Discrepancy recording & resolution flow
            MovementService::dispatchByQrToken($pdo, $benchBU['auth'], ['qr_token' => $bTok, 'destination_type' => 'INTERNAL', 'destination_court_id' => $courtB, 'destination_section_id' => $scrutB], '127.0.0.1');
            $trDiscId = (int) CourtTransferService::getActiveTransferForBundle($pdo, $bundleId)['transfer_id'];
            MovementService::acknowledgeReceiptByQrToken($pdo, $scrutBU['auth'], ['qr_token' => $bTok], '127.0.0.1');
            MovementService::dispatchByQrToken($pdo, $scrutBU['auth'], ['qr_token' => $bTok, 'destination_type' => 'INTERNAL', 'destination_court_id' => $courtC, 'destination_section_id' => $scrutC, 'transfer_reason' => 'Discrepancy test'], '127.0.0.1');
            MovementService::acknowledgeReceiptByQrToken($pdo, $scrutCU['auth'], ['qr_token' => $bTok], '127.0.0.1');
            $discRes = CourtTransferService::recordTransferVerification($pdo, $scrutCU['auth'], $trDiscId, [
                'verified_document_ids'   => [$d1Id],
                'submit_mode'             => 'DISCREPANCY',
                'discrepancy_category'    => 'MISSING_DOCUMENT',
                'discrepancy_document_id' => $d2Id,
                'discrepancy_remarks'     => 'Exhibit missing on arrival',
            ], '127.0.0.1');
            $blockedOnDisc = $expectFail(fn () => CourtTransferService::recordTransferVerification($pdo, $scrutCU['auth'], $trDiscId, ['verified_document_ids' => [$d1Id, $d2Id], 'submit_mode' => 'VERIFY'], '127.0.0.1'));
            CourtTransferService::resolveDiscrepancy($pdo, $scrutCU['auth'], (int) $discRes['discrepancy_id'], 'Located and attached', '127.0.0.1');
            CourtTransferService::recordTransferVerification($pdo, $scrutCU['auth'], $trDiscId, ['verified_document_ids' => [$d1Id, $d2Id], 'submit_mode' => 'VERIFY'], '127.0.0.1');
            MovementService::dispatchByQrToken($pdo, $scrutCU['auth'], ['qr_token' => $bTok, 'destination_type' => 'INTERNAL', 'destination_court_id' => $courtC, 'destination_section_id' => $benchC], '127.0.0.1');
            MovementService::acknowledgeReceiptByQrToken($pdo, $benchCU['auth'], ['qr_token' => $bTok], '127.0.0.1');
            $this->assertTrue($blockedOnDisc, 'P14-Discrepancy-01: Missing doc discrepancy holds onward verification/dispatch until resolved');

            // 7. Visibility isolation (Court Admin A vs C vs Super Admin) & Audit events
            $adminList = CourtTransferService::listTransfersPaginated($pdo, $saU['auth'], ['q' => $permNo], 1, 10)['total'];
            $caAList = CourtTransferService::listTransfersPaginated($pdo, $caAU['auth'], ['q' => $permNo], 1, 10)['total'];
            $caCOnly = CourtTransferService::listTransfersPaginated($pdo, $caCU['auth'], ['q' => 'Jurisdiction transfer A to B'], 1, 10)['total'];
            $audits = $pdo->query(
                "SELECT DISTINCT action_type FROM audit_logs WHERE action_type IN (
                    'COURT_TRANSFER_INITIATED','SOURCE_SCRUTINY_RECEIVED','INTERCOURT_BUNDLE_DISPATCHED',
                    'INTERCOURT_BUNDLE_RECEIVED','TRANSFER_DOCUMENT_VERIFIED','TRANSFER_DISCREPANCY_RECORDED',
                    'TRANSFER_DISCREPANCY_RESOLVED','TRANSFER_VERIFICATION_COMPLETED','TRANSFER_BENCH_DISPATCHED',
                    'COURT_TRANSFER_COMPLETED'
                )"
            )->fetchAll(PDO::FETCH_COLUMN);
            $this->assertTrue(
                $adminList === 5 && $caAList === 3 && $caCOnly === 0 && count($audits) === 10,
                'P14-ScopeAudit-01: Court Admin isolation (A sees 3, C sees 0 of A->B, SA sees 5) and all 10 lifecycle audits recorded',
                sprintf('sa=%d caA=%d caC=%d audits=%d', $adminList, $caAList, $caCOnly, count($audits))
            );

            // 8. Live HTTP check for Scrutiny Transfers, Transfer History & View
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
            if (!$ready) {
                throw new RuntimeException('Built-in server failed to start.');
            }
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
                    if (stripos($h, 'Set-Cookie:') === 0) {
                        $pair = trim(explode(';', substr($h, 11), 2)[0]);
                        $ck = $pair;
                    }
                }
                return ['code' => $code, 'body' => $body];
            };
            $ck = '';
            $pg = $http($baseUrl . '/login.php', null, $ck);
            preg_match('/name="csrf_token"[^>]*value="([^"]+)"/', $pg['body'], $m);
            $http($baseUrl . '/login.php', ['csrf_token' => $m[1] ?? '', 'username' => $scrutCU['username'], 'password' => $pwd], $ck);
            $rDash = $http($baseUrl . '/section/dashboard.php', null, $ck);
            $rList = $http($baseUrl . '/scrutiny/transfers.php?queue=READY', null, $ck);
            $rHist = $http($baseUrl . '/transfers/index.php', null, $ck);
            $rView = $http($baseUrl . '/transfers/view.php?id=' . $trDiscId, null, $ck);
            $hasWarn = static fn (string $s): bool => (bool) preg_match('/(Warning:|Notice:|Fatal error:|Deprecated:|Undefined (array key|variable))/', $s);

            $this->assertTrue(
                $rDash['code'] === 200 && !$hasWarn($rDash['body']) && str_contains($rDash['body'], 'Court Transfers')
                && $rList['code'] === 200 && !$hasWarn($rList['body'])
                && $rHist['code'] === 200 && !$hasWarn($rHist['body'])
                && $rView['code'] === 200 && !$hasWarn($rView['body']) && str_contains($rView['body'], 'Chronological Transfer Timeline'),
                'P14-HTTP-01: Scrutiny dashboard, transfer queue, history, and details render HTTP 200 with zero PHP warnings'
            );
        } catch (Throwable $e) {
            $this->fail('Phase 14 Test Execution Error', $e->getMessage());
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
    $runner = new Phase14CourtTransferTestRunner($root);
    exit($runner->run());
}

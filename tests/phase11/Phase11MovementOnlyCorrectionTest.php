<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Phase 11 Correction Automated Verification Suite
 * Verifies complete removal of Court Hearing Management and preservation of
 * QR-based physical file movement tracking (Bench Clerk <-> Court Hall round-trip).
 *
 * Usage:
 *   php tests/phase11/Phase11MovementOnlyCorrectionTest.php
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
require_once $root . '/includes/services/MovementService.php';
require_once $root . '/includes/services/SealingService.php';
require_once $root . '/includes/services/ScrutinyService.php';
require_once $root . '/includes/services/BenchClerkService.php';
require_once $root . '/includes/workspace/WorkspaceNav.php';

final class Phase11MovementOnlyCorrectionTestRunner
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
        echo '=== Phase 11 Correction: Hearing Removal & Physical Movement Tracking Tests (Profile: test) ===' . PHP_EOL;

        try {
            $pdo = JudicialTrackDatabase::connect('test', $this->root);
        } catch (Throwable $e) {
            $this->fail('Phase 11 Correction Test DB Connection', $e->getMessage());
            echo sprintf('Summary: %d passed, %d failed', $this->passed, $this->failed) . PHP_EOL;
            return 1;
        }

        $suffix = bin2hex(random_bytes(3));
        $pwd = 'Phase11Corr#2026!';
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
            // 1. Verify Migration 021 deactivated hearing permissions & outcomes without destroying legacy records
            $mig21 = (int) $pdo->query("SELECT COUNT(*) FROM schema_migrations WHERE version = '021_phase11_corr_deactivate_hearing_features.sql'")->fetchColumn();
            $activeOutcomes = (int) $pdo->query('SELECT COUNT(*) FROM hearing_outcomes WHERE is_active = TRUE')->fetchColumn();
            $grantedHearingPerms = (int) $pdo->query(
                "SELECT COUNT(*) FROM role_permissions rp
                 JOIN permissions p ON p.permission_id = rp.permission_id
                 WHERE p.permission_code IN ('HEARING_RECORD', 'CASE_FINAL_DISPOSAL_CONFIRM')"
            )->fetchColumn();
            $filesRemoved = !file_exists($this->root . '/hall/hearings.php')
                && !file_exists($this->root . '/hall/history.php')
                && !file_exists($this->root . '/hall/record.php')
                && !file_exists($this->root . '/hall/custody.php')
                && !file_exists($this->root . '/includes/services/CourtHallService.php')
                && !file_exists($this->root . '/assets/js/court-hall.js');

            $this->assertTrue(
                $mig21 === 1 && $activeOutcomes === 0 && $grantedHearingPerms === 0 && $filesRemoved,
                'P11C-Cleanup-01: Migration 021 deactivates hearing permissions/outcomes and removes hearing files cleanly',
                "mig21=$mig21 activeOut=$activeOutcomes perms=$grantedHearingPerms files=$filesRemoved"
            );

            // 2. Fixture setup reusing stable court codes (MAX_COURTS=33 safe)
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

            $courtAId = $upsertCourt('P11-CRT-FIX-A', "P11C Test Court A $suffix", 28);
            $courtBId = $upsertCourt('P11-CRT-FIX-B', "P11C Test Court B $suffix", 29);

            $mkSection = function (int $courtId, string $typeCode, string $code, string $name) use ($pdo, &$created): int {
                $stId = (int) $pdo->query("SELECT section_type_id FROM section_types WHERE type_code = " . $pdo->quote($typeCode))->fetchColumn();
                $stmt = $pdo->prepare(
                    "INSERT INTO sections (court_id, section_type_id, scope_level, section_code, section_name, is_active)
                     VALUES (:cid, :stid, 'COURT', :code, :name, TRUE)
                     RETURNING section_id"
                );
                $stmt->execute([':cid' => $courtId, ':stid' => $stId, ':code' => $code, ':name' => $name]);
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
            $sealAId = $mkSection($courtAId, 'SEALING', 'P11C-SEAL-A-' . $suffix, "Sealing A $suffix");
            $scrutAId = $mkSection($courtAId, 'SCRUTINY', 'P11C-SCRUT-A-' . $suffix, "Scrutiny A $suffix");
            $benchAId = $mkSection($courtAId, 'BENCH_CLERK', 'P11C-BENCH-A-' . $suffix, "Bench A $suffix");
            $benchT1Id = $mkTable($courtAId, $benchAId, 'P11C-BTBL-1-' . $suffix, "Bench Desk 1 $suffix");
            $hallAId = $mkSection($courtAId, 'COURT_HALL', 'P11C-HALL-A-' . $suffix, "Court Hall A $suffix");
            $hallT1Id = $mkTable($courtAId, $hallAId, 'P11C-HTBL-1-' . $suffix, "Hall Desk 1 $suffix");
            $benchBId = $mkSection($courtBId, 'BENCH_CLERK', 'P11C-BENCH-B-' . $suffix, "Bench B $suffix");
            $hallBId = $mkSection($courtBId, 'COURT_HALL', 'P11C-HALL-B-' . $suffix, "Court Hall B $suffix");

            $mkUser = function (string $roleCode, ?int $cid, ?int $sid, ?int $tid, string $tag) use ($pdo, $hash, $pwd, &$created): array {
                $emp = 'P11C-' . strtoupper($tag) . '-' . bin2hex(random_bytes(2));
                $sStmt = $pdo->prepare(
                    'INSERT INTO staff (employee_code, full_name, designation, is_active) VALUES (:ec, :fn, :des, TRUE) RETURNING staff_id'
                );
                $sStmt->execute([':ec' => $emp, ':fn' => "P11C Staff $tag", ':des' => 'Judicial Staff']);
                $staffId = (int) $sStmt->fetchColumn();

                $uname = strtolower('p11c_' . $tag . '_' . bin2hex(random_bytes(2)));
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
                AuthService::authenticate($pdo, $uname, $pwd, '127.0.0.1', 'PHP-Test');
                return AuthService::resolveAuthenticatedUser($pdo);
            };

            $cfUser = $mkUser('COMMON_FILING_STAFF', null, $cfSecId, null, 'cf');
            $sealAUser = $mkUser('SECTION_STAFF', $courtAId, $sealAId, null, 'seala');
            $scrutAUser = $mkUser('SECTION_STAFF', $courtAId, $scrutAId, null, 'scruta');
            $benchAUser = $mkUser('SECTION_STAFF', $courtAId, $benchAId, null, 'bencha');
            $benchT1User = $mkUser('TABLE_STAFF', $courtAId, $benchAId, $benchT1Id, 'bencht1');
            $hallAUser = $mkUser('SECTION_STAFF', $courtAId, $hallAId, null, 'halla');
            $hallT1User = $mkUser('TABLE_STAFF', $courtAId, $hallAId, $hallT1Id, 'hallt1');
            $benchBUser = $mkUser('SECTION_STAFF', $courtBId, $benchBId, null, 'benchb');
            $hallBUser = $mkUser('SECTION_STAFF', $courtBId, $hallBId, null, 'hallb');
            $courtAdminA = $mkUser('COURT_ADMIN', $courtAId, null, null, 'caa');

            // 3. Verify sidebar navigation structure cleanly removes Court Hearings and simplifies Court Hall
            $benchNav = WorkspaceNav::sectionNav($benchAUser);
            $benchTblNav = WorkspaceNav::tableNav($benchT1User);
            $hallNav = WorkspaceNav::sectionNav($hallAUser);
            $hallTblNav = WorkspaceNav::tableNav($hallT1User);
            $caNav = WorkspaceNav::courtNav($courtAdminA);

            $flattenLabels = static function (array $groups): array {
                $labels = [];
                foreach ($groups as $items) {
                    foreach ($items as $it) {
                        $labels[] = $it['label'];
                    }
                }
                return $labels;
            };

            $bLabels = $flattenLabels($benchNav);
            $btLabels = $flattenLabels($benchTblNav);
            $hLabels = $flattenLabels($hallNav);
            $htLabels = $flattenLabels($hallTblNav);
            $caLabels = $flattenLabels($caNav);

            $this->assertTrue(
                !isset($benchNav['Court Hearings']) && !isset($benchTblNav['Court Hearings'])
                && !in_array('Scheduled Hearings', $bLabels, true) && !in_array('Hearing History', $bLabels, true)
                && !in_array('Scheduled Hearings', $btLabels, true) && !in_array('Hearing History', $btLabels, true)
                && !in_array('Court Hearings', $caLabels, true) && !in_array('Hearing History', $caLabels, true)
                && isset($hallNav['Overview'], $hallNav['File Movement'])
                && in_array('In My Custody', $hLabels, true) && in_array('In My Custody', $htLabels, true)
                && !in_array("Today's Hearings", $hLabels, true) && !in_array('Hearing History', $hLabels, true),
                'P11C-Nav-01: COURT HEARINGS group, Scheduled Hearings & Hearing History removed; simplified Court Hall nav verified'
            );

            // 4. Register case -> Sealing -> Scrutiny -> Bench Clerk -> Court Hall -> Return to Bench Clerk (ZERO hearings)
            $docTypeId = (int) $pdo->query('SELECT document_type_id FROM document_types WHERE is_active = TRUE ORDER BY document_type_id ASC LIMIT 1')->fetchColumn();
            $tempNo = 'P11C-TMP-' . $suffix;
            $permNo = "P11C-OS-201/$suffix";

            $reg = CaseRegistrationService::registerCase($pdo, $cfUser, [
                'temporary_case_number'       => $tempNo,
                'case_type'                   => 'CIVIL',
                'case_title'                  => 'P11C Physical Movement Case',
                'filing_date'                 => $todayIst,
                'court_id'                    => $courtAId,
                'intended_sealing_section_id' => $sealAId,
                'submission_token'            => bin2hex(random_bytes(16)),
            ], [
                ['document_type_id' => $docTypeId, 'document_title' => 'Plaint', 'page_count' => 6, 'bundle_order_index' => 1],
                ['document_type_id' => $docTypeId, 'document_title' => 'Vakalat', 'page_count' => 2, 'bundle_order_index' => 2],
            ], '127.0.0.1');

            $caseId = (int) $reg['case_id'];
            $bundleId = (int) $reg['bundle_id'];
            $qrSummary = QrCodeService::getCaseQrSummary($pdo, $cfSecId, $caseId);
            $bTok = (string) $qrSummary['bundle_qr']['qr_token'];
            $dTok1 = (string) $qrSummary['document_qrs'][0]['qr_token'];
            $dTok2 = (string) $qrSummary['document_qrs'][1]['qr_token'];

            // CF -> Sealing -> Scrutiny -> Bench Clerk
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
                'verified_document_ids' => array_map(static fn (array $d): int => (int) $d['document_id'], $det['documents']),
                'index_version_id'      => (int) $det['active_index']['index_version_id'],
                'scrutiny_remarks'      => 'Verified cleanly',
            ], '127.0.0.1');
            MovementService::dispatchByQrToken($pdo, $scrutAUser, [
                'qr_token' => $bTok, 'destination_type' => 'INTERNAL',
                'destination_court_id' => $courtAId, 'destination_section_id' => $benchAId,
            ], '127.0.0.1');
            MovementService::acknowledgeReceiptByQrToken($pdo, $benchAUser, ['qr_token' => $bTok], '127.0.0.1');

            // Bench Clerk -> Court Hall (BENCH_TO_COURTHALL)
            $outMv = MovementService::dispatchByQrToken($pdo, $benchAUser, [
                'qr_token' => $bTok, 'destination_type' => 'INTERNAL',
                'destination_court_id' => $courtAId, 'destination_section_id' => $hallAId,
                'remarks' => 'Physical sitting transfer',
            ], '127.0.0.1');
            $tiStatus1 = (string) $pdo->query("SELECT issue_status FROM temporary_issues WHERE bundle_id = $bundleId ORDER BY temporary_issue_id DESC LIMIT 1")->fetchColumn();

            // Cross-court receipt denied
            $crossDenied = false;
            try {
                MovementService::acknowledgeReceiptByQrToken($pdo, $hallBUser, ['qr_token' => $bTok], '127.0.0.1');
            } catch (RuntimeException $e) {
                $crossDenied = true;
            }

            // Court Hall scans and receives
            MovementService::acknowledgeReceiptByQrToken($pdo, $hallAUser, ['qr_token' => $bTok], '127.0.0.1');
            $tiStatus2 = (string) $pdo->query("SELECT issue_status FROM temporary_issues WHERE bundle_id = $bundleId ORDER BY temporary_issue_id DESC LIMIT 1")->fetchColumn();
            $hallCustList = CustodyService::listBundlesInCustodyPaginated($pdo, $hallAUser, $permNo, 1, 10);

            // Wrong Bench return rejected
            $wrongBenchDenied = false;
            try {
                MovementService::dispatchByQrToken($pdo, $hallAUser, [
                    'qr_token' => $bTok, 'destination_type' => 'INTERNAL',
                    'destination_court_id' => $courtBId, 'destination_section_id' => $benchBId,
                ], '127.0.0.1');
            } catch (RuntimeException $e) {
                $wrongBenchDenied = true;
            }

            // Court Hall returns immediately WITHOUT recording any hearing outcome
            $scanRet = QrScannerService::resolveScannedQr($pdo, $hallAUser, $bTok, 'dispatch', '127.0.0.1');
            MovementService::dispatchByQrToken($pdo, $hallAUser, [
                'qr_token' => $bTok, 'destination_type' => 'INTERNAL',
                'destination_court_id' => $courtAId, 'destination_section_id' => $benchAId,
            ], '127.0.0.1');
            $tiStatus3 = (string) $pdo->query("SELECT issue_status FROM temporary_issues WHERE bundle_id = $bundleId ORDER BY temporary_issue_id DESC LIMIT 1")->fetchColumn();

            // Concerned Bench Clerk receives return
            MovementService::acknowledgeReceiptByQrToken($pdo, $benchAUser, ['qr_token' => $bTok], '127.0.0.1');
            $tiStatus4 = (string) $pdo->query("SELECT issue_status FROM temporary_issues WHERE bundle_id = $bundleId ORDER BY temporary_issue_id DESC LIMIT 1")->fetchColumn();

            $qrAfter = QrCodeService::getCaseQrSummary($pdo, $cfSecId, $caseId);
            $caseAfter = $pdo->query("SELECT permanent_case_number, temporary_case_number, case_status_code, responsible_bench_section_id FROM cases WHERE case_id = $caseId")->fetch();
            $hearingRowsForCase = (int) $pdo->query("SELECT COUNT(*) FROM case_hearings WHERE case_id = $caseId")->fetchColumn();
            $mvCount = (int) $pdo->query(
                "SELECT COUNT(*) FROM movements m
                 JOIN case_bundles cb ON cb.tracked_entity_id = m.tracked_entity_id
                 WHERE cb.bundle_id = $bundleId"
            )->fetchColumn();

            $this->assertTrue(
                $outMv['movement_id'] > 0
                && $crossDenied && $wrongBenchDenied
                && $tiStatus1 === 'OUTBOUND_IN_TRANSIT'
                && $tiStatus2 === 'RECEIVED_AT_DESTINATION'
                && $tiStatus3 === 'RETURN_IN_TRANSIT'
                && $tiStatus4 === 'RETURNED_TO_BENCH_CLERK'
                && $hallCustList['total'] === 1
                && !array_key_exists('latest_hearing_label', $scanRet['item'])
                && !array_key_exists('current_visit_hearing_outcome_name', $scanRet['item'])
                && (string) $qrAfter['bundle_qr']['qr_token'] === $bTok
                && (string) $qrAfter['document_qrs'][0]['qr_token'] === $dTok1
                && (string) $qrAfter['document_qrs'][1]['qr_token'] === $dTok2
                && strtoupper((string) $caseAfter['permanent_case_number']) === strtoupper($permNo)
                && strtoupper((string) $caseAfter['temporary_case_number']) === strtoupper($tempNo)
                && $caseAfter['case_status_code'] === 'ACTIVE_PENDING'
                && (int) $caseAfter['responsible_bench_section_id'] === $benchAId
                && $hearingRowsForCase === 0
                && $mvCount === 5,
                'P11C-Flow-01: Full Bench <-> Court Hall round-trip succeeds without hearings, closes temporary issue, preserves QR/case identity & movement history',
                sprintf(
                    'out=%d cross=%d wrongB=%d ti=%s/%s/%s/%s hallCust=%d mvCnt=%d hear=%d status=%s',
                    $outMv['movement_id'], (int) $crossDenied, (int) $wrongBenchDenied,
                    $tiStatus1, $tiStatus2, $tiStatus3, $tiStatus4,
                    $hallCustList['total'], $mvCount, $hearingRowsForCase, $caseAfter['case_status_code']
                )
            );

            // 5. Verify Other destination still works safely
            $otherMv = MovementService::dispatchByQrToken($pdo, $benchAUser, [
                'qr_token' => $dTok2, 'destination_type' => 'OTHER',
                'other_destination_text' => 'External Photocopy',
            ], '127.0.0.1');
            $this->assertTrue(
                $otherMv['movement_id'] > 0 && $otherMv['movement_status'] === 'DISPATCHED_EXTERNAL',
                'P11C-Other-01: Other external destination dispatch continues working properly'
            );

            // 6. Live HTTP Verification (Port 8029, test profile)
            $port = 8029;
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

            $benchSess = $login($benchAUser['username']);
            $hallSess = $login($hallAUser['username']);
            $hallTSess = $login($hallT1User['username']);

            // Obsolete hearing URLs return 404
            $this->assertTrue(
                $this->httpRequest('GET', $base . '/hall/hearings.php', null, $benchSess['cookie'])['status'] === 404
                && $this->httpRequest('GET', $base . '/hall/history.php', null, $hallSess['cookie'])['status'] === 404
                && $this->httpRequest('GET', $base . '/hall/record.php', null, $hallSess['cookie'])['status'] === 404
                && $this->httpRequest('GET', $base . '/hall/custody.php', null, $hallSess['cookie'])['status'] === 404,
                'P11C-HTTP-01: Obsolete /hall/* hearing routes return HTTP 404 Not Found'
            );

            $benchDash = $this->httpRequest('GET', $base . '/section/dashboard.php', null, $benchSess['cookie']);
            $benchCases = $this->httpRequest('GET', $base . '/bench/cases.php', null, $benchSess['cookie']);
            $benchView = $this->httpRequest('GET', $base . '/bench/view.php?id=' . $caseId, null, $benchSess['cookie']);
            $hallDash = $this->httpRequest('GET', $base . '/section/dashboard.php', null, $hallSess['cookie']);
            $hallTDash = $this->httpRequest('GET', $base . '/table/dashboard.php', null, $hallTSess['cookie']);
            $mvCust = $this->httpRequest('GET', $base . '/movement/custody.php', null, $hallSess['cookie']);

            $this->assertTrue(
                $benchDash['status'] === 200 && !str_contains($benchDash['body'], 'COURT HEARINGS') && !str_contains($benchDash['body'], 'Scheduled Hearings')
                && $benchCases['status'] === 200 && !str_contains($benchCases['body'], 'Hearing / Next Date') && !str_contains($benchCases['body'], 'Pending Storage')
                && $benchView['status'] === 200 && !str_contains($benchView['body'], 'Court Hall Hearing Proceedings') && !str_contains($benchView['body'], 'Warning:')
                && $hallDash['status'] === 200
                && str_contains($hallDash['body'], 'Incoming Files')
                && str_contains($hallDash['body'], 'Files in Current Custody')
                && str_contains($hallDash['body'], 'Dispatched Files in Transit')
                && !str_contains($hallDash['body'], "Today's Hearings")
                && !str_contains($hallDash['body'], 'Bundles Ready for Return')
                && $hallTDash['status'] === 200 && str_contains($hallTDash['body'], 'Files in Current Custody') && !str_contains($hallTDash['body'], "Today's Hearings")
                && $mvCust['status'] === 200 && str_contains($mvCust['body'], 'Verified Physical Bundles in Custody'),
                'P11C-HTTP-02: Dashboards, Bench views, and /movement/custody.php render cleanly with zero hearing UI or PHP warnings'
            );

            $uqAssign = (int) $pdo->query("SELECT COUNT(*) FROM pg_indexes WHERE indexname = 'uq_user_assignments_one_active_per_user'")->fetchColumn();
            $uqBundle = (int) $pdo->query("SELECT COUNT(*) FROM pg_constraint WHERE conname = 'uq_case_bundles_one_bundle_per_case'")->fetchColumn();
            $this->assertTrue(
                $uqAssign === 1 && $uqBundle === 1,
                'P11C-Inv-01: Single active role/assignment and single bundle per case invariants remain enforced'
            );
        } catch (Throwable $e) {
            $this->fail('Phase 11 Correction Unexpected Exception', $e->getMessage());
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
}

if (PHP_SAPI === 'cli' && realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    $runner = new Phase11MovementOnlyCorrectionTestRunner(dirname(__DIR__, 2));
    exit($runner->run());
}

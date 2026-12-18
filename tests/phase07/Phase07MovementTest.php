<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Phase 07 Automated Verification Suite
 * Covers Local QR Resolution, Dispatch & Workflow Rules, Mandatory Other Destination,
 * Separated Receipt Acknowledgement, Bundle Snapshot & Detached Document Integrity,
 * Concurrency, Rollback, Scoped Queues, Movement History, Single-Role/Single-Bundle Invariants,
 * and Live HTTP RBAC/CSRF/IDOR/XSS Security.
 *
 * Usage:
 *   php tests/phase07/Phase07MovementTest.php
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
require_once $root . '/includes/services/ScrutinyService.php';

final class Phase07MovementTestRunner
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

    private function decodePngWithZxing(string $pngBytes): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'jt_p7_qr_');
        if ($tmp === false) {
            throw new RuntimeException('Unable to create temporary PNG file.');
        }
        $pngPath = $tmp . '.png';
        @unlink($tmp);
        file_put_contents($pngPath, $pngBytes);

        $prev = error_reporting(E_ALL & ~E_DEPRECATED);
        try {
            $text = trim((string) (new \Zxing\QrReader($pngPath))->text());
            if ($text === '' && function_exists('imagecreatefromstring')) {
                $im = @imagecreatefromstring($pngBytes);
                if ($im !== false) {
                    $w = imagesx($im);
                    if ($w >= 160) {
                        $scaled = imagescale($im, intdiv($w, 2), -1, IMG_NEAREST_NEIGHBOUR);
                        if ($scaled !== false) {
                            imagepng($scaled, $pngPath);
                            imagedestroy($scaled);
                            $text = trim((string) (new \Zxing\QrReader($pngPath))->text());
                        }
                    }
                    imagedestroy($im);
                }
            }
            return $text;
        } finally {
            error_reporting($prev);
            @unlink($pngPath);
        }
    }

    public function run(): int
    {
        echo '=== Phase 07 QR Scanner, Dispatch, Receive & Custody Tests (Profile: test) ===' . PHP_EOL;

        try {
            $pdo = JudicialTrackDatabase::connect('test', $this->root);
        } catch (Throwable $e) {
            $this->fail('Phase 07 Test DB Connection', $e->getMessage());
            echo sprintf('Summary: %d passed, %d failed', $this->passed, $this->failed) . PHP_EOL;
            return 1;
        }

        $suffix = bin2hex(random_bytes(3));
        $pwd = 'Phase07Test#2026!';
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
            // 1. Verify Migration 015 & local jsQR asset exist
            $mig15 = (int) $pdo->query("SELECT COUNT(*) FROM schema_migrations WHERE version = '015_phase07_movement_bundle_documents.sql'")->fetchColumn();
            $jsQrPath = $this->root . '/assets/vendor/qr-decoder/jsQR.js';
            $this->assertTrue(
                $mig15 === 1 && is_file($jsQrPath) && filesize($jsQrPath) > 50000,
                'P7-Env-01: Migration 015 applied and local jsQR library hosted under assets/vendor/qr-decoder/'
            );

            // 2. Organisational fixtures reusing stable court codes to stay within 33-court cap
            $courtAId = (int) $pdo->query(
                "INSERT INTO courts (court_code, court_name, display_order, is_active)
                 VALUES ('P7-CRT-FIX-A', 'Synthetic P7 Court Alpha', 31, TRUE)
                 ON CONFLICT (court_code) DO UPDATE SET is_active = TRUE
                 RETURNING court_id"
            )->fetchColumn();
            $courtBId = (int) $pdo->query(
                "INSERT INTO courts (court_code, court_name, display_order, is_active)
                 VALUES ('P7-CRT-FIX-B', 'Synthetic P7 Court Beta', 32, TRUE)
                 ON CONFLICT (court_code) DO UPDATE SET is_active = TRUE
                 RETURNING court_id"
            )->fetchColumn();
            $created['court_ids'] = [$courtAId, $courtBId];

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

            $sealAId = $mkSec($courtAId, 'SEALING', 'P7-SEAL-A-' . $suffix, 'Sealing A ' . $suffix);
            $scrutAId = $mkSec($courtAId, 'SCRUTINY', 'P7-SCRUT-A-' . $suffix, 'Scrutiny A ' . $suffix);
            $benchAId = $mkSec($courtAId, 'BENCH_CLERK', 'P7-BENCH-A-' . $suffix, 'Bench Clerk A ' . $suffix);
            $copyAId = $mkSec($courtAId, 'COPY', 'P7-COPY-A-' . $suffix, 'Copy A ' . $suffix);
            $hallAId = $mkSec($courtAId, 'COURT_HALL', 'P7-HALL-A-' . $suffix, 'Court Hall A ' . $suffix);
            $sealInactiveAId = $mkSec($courtAId, 'SEALING', 'P7-SEAL-IN-' . $suffix, 'Inactive Sealing ' . $suffix, false);
            $sealBId = $mkSec($courtBId, 'SEALING', 'P7-SEAL-B-' . $suffix, 'Sealing B ' . $suffix);

            $mkTbl = function (?int $cid, int $sid, string $code, string $name) use ($pdo, &$created): int {
                $cSql = $cid === null ? 'NULL' : (string) $cid;
                $tid = (int) $pdo->query(
                    "INSERT INTO section_tables (section_id, court_id, table_code, table_name, is_active)
                     VALUES ($sid, $cSql, '$code', '$name', TRUE) RETURNING table_id"
                )->fetchColumn();
                $created['table_ids'][] = $tid;
                return $tid;
            };

            $cfTableId = $mkTbl(null, $cfSectionId, 'P7-CF-TBL-' . $suffix, 'Common Filing Desk ' . $suffix);
            $copyTbl1Id = $mkTbl($courtAId, $copyAId, 'P7-CPY-T1-' . $suffix, 'Copy Desk 1 ' . $suffix);
            $copyTbl2Id = $mkTbl($courtAId, $copyAId, 'P7-CPY-T2-' . $suffix, 'Copy Desk 2 ' . $suffix);
            $hallTbl1Id = $mkTbl($courtAId, $hallAId, 'P7-HL-T1-' . $suffix, 'Hall Desk 1 ' . $suffix);
            $hallTbl2Id = $mkTbl($courtAId, $hallAId, 'P7-HL-T2-' . $suffix, 'Hall Desk 2 ' . $suffix);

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

            $cfUser = $mkUser('p7_cf', 'COMMON_FILING_STAFF', null, $cfSectionId, $cfTableId);
            $sealAUser = $mkUser('p7_seala', 'SECTION_STAFF', $courtAId, $sealAId, null);
            $sealBUser = $mkUser('p7_sealb', 'SECTION_STAFF', $courtBId, $sealBId, null);
            $scrutAUser = $mkUser('p7_scruta', 'SECTION_STAFF', $courtAId, $scrutAId, null);
            $benchAUser = $mkUser('p7_bencha', 'SECTION_STAFF', $courtAId, $benchAId, null);
            $hallAUser = $mkUser('p7_halla', 'SECTION_STAFF', $courtAId, $hallAId, null);
            $hallT1User = $mkUser('p7_hallt1', 'TABLE_STAFF', $courtAId, $hallAId, $hallTbl1Id);
            $hallT2User = $mkUser('p7_hallt2', 'TABLE_STAFF', $courtAId, $hallAId, $hallTbl2Id);
            $copyT1User = $mkUser('p7_copyt1', 'TABLE_STAFF', $courtAId, $copyAId, $copyTbl1Id);
            $copyT2User = $mkUser('p7_copyt2', 'TABLE_STAFF', $courtAId, $copyAId, $copyTbl2Id);
            $caAUser = $mkUser('p7_caa', 'COURT_ADMIN', $courtAId, null, null);
            $saUser = $mkUser('p7_sa', 'SUPER_ADMIN', null, null, null);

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

            // Register Case 1 (3 docs -> Court A Sealing), Case 2 (2 docs -> Court A Sealing), Case 3 (3 docs -> Bench Clerk testing)
            $secretParty = 'P7_SECRET_PARTY_' . $suffix;
            $reg1 = CaseRegistrationService::registerCase($pdo, $cfUser['auth'], [
                'temporary_case_number'       => 'P7-TMP-' . strtoupper($suffix) . '-01',
                'case_type'                   => 'CIVIL',
                'case_title'                  => 'Phase 07 Matter Alpha <script>alert(1)</script> ' . $suffix,
                'filing_date'                 => $todayIst,
                'party_summary'               => $secretParty . ' vs Other',
                'court_id'                    => $courtAId,
                'intended_sealing_section_id' => $sealAId,
                'submission_token'            => 'p7sub_' . $suffix . '_case01',
            ], [
                ['document_type_id' => $dt1, 'document_title' => 'Plaint Alpha', 'page_count' => 10, 'bundle_order_index' => 1],
                ['document_type_id' => $dt2, 'document_title' => 'Vakalat Alpha', 'page_count' => 2, 'bundle_order_index' => 2],
                ['document_type_id' => $dt1, 'document_title' => 'Schedule Alpha', 'page_count' => 4, 'bundle_order_index' => 3],
            ], '127.0.0.1');
            $case1Id = (int) $reg1['case_id'];
            $case1Qr = QrCodeService::getCaseQrSummary($pdo, $cfSectionId, $case1Id);
            $c1BundleTok = (string) $case1Qr['bundle_qr']['qr_token'];
            $c1Doc1Tok = (string) $case1Qr['document_qrs'][0]['qr_token'];
            $c1Doc2Tok = (string) $case1Qr['document_qrs'][1]['qr_token'];

            $reg2 = CaseRegistrationService::registerCase($pdo, $cfUser['auth'], [
                'temporary_case_number'       => 'P7-TMP-' . strtoupper($suffix) . '-02',
                'case_type'                   => 'CRIMINAL',
                'case_title'                  => 'Phase 07 Concurrency Matter ' . $suffix,
                'filing_date'                 => $todayIst,
                'court_id'                    => $courtAId,
                'intended_sealing_section_id' => $sealAId,
                'submission_token'            => 'p7sub_' . $suffix . '_case02',
            ], [
                ['document_type_id' => $dt1, 'document_title' => 'Complaint Copy', 'page_count' => 5, 'bundle_order_index' => 1],
                ['document_type_id' => $dt2, 'document_title' => 'Memo', 'page_count' => 1, 'bundle_order_index' => 2],
            ], '127.0.0.1');
            $case2Id = (int) $reg2['case_id'];
            $case2Qr = QrCodeService::getCaseQrSummary($pdo, $cfSectionId, $case2Id);
            $c2BundleTok = (string) $case2Qr['bundle_qr']['qr_token'];

            $reg3 = CaseRegistrationService::registerCase($pdo, $cfUser['auth'], [
                'temporary_case_number'       => 'P7-TMP-' . strtoupper($suffix) . '-03',
                'case_type'                   => 'FAMILY',
                'case_title'                  => 'Phase 07 Detached Doc Matter ' . $suffix,
                'filing_date'                 => $todayIst,
                'court_id'                    => $courtAId,
                'intended_sealing_section_id' => $sealAId,
                'submission_token'            => 'p7sub_' . $suffix . '_case03',
            ], [
                ['document_type_id' => $dt1, 'document_title' => 'Detached Doc A', 'page_count' => 8, 'bundle_order_index' => 1],
                ['document_type_id' => $dt2, 'document_title' => 'Detached Doc B', 'page_count' => 3, 'bundle_order_index' => 2],
                ['document_type_id' => $dt1, 'document_title' => 'Attached Doc C', 'page_count' => 6, 'bundle_order_index' => 3],
                ['document_type_id' => $dt2, 'document_title' => 'Blank Other Doc D', 'page_count' => 2, 'bundle_order_index' => 4],
            ], '127.0.0.1');
            $case3Id = (int) $reg3['case_id'];
            $case3Qr = QrCodeService::getCaseQrSummary($pdo, $cfSectionId, $case3Id);
            $c3BundleTok = (string) $case3Qr['bundle_qr']['qr_token'];
            $c3DocATok = (string) $case3Qr['document_qrs'][0]['qr_token'];
            $c3DocBTok = (string) $case3Qr['document_qrs'][1]['qr_token'];
            $c3DocCTok = (string) $case3Qr['document_qrs'][2]['qr_token'];
            $c3DocDTok = (string) $case3Qr['document_qrs'][3]['qr_token'];

            // -----------------------------------------------------------------
            // 3. QR Resolution & Decoding Compatibility Tests
            // -----------------------------------------------------------------
            $decodedFromPng = $this->decodePngWithZxing(QrCodeService::renderQrPng($c1BundleTok));
            $resBundle = QrScannerService::resolveScannedQr($pdo, $cfUser['auth'], $decodedFromPng, 'dispatch', '127.0.0.1');
            $resDoc = QrScannerService::resolveScannedQr($pdo, $cfUser['auth'], $c1Doc1Tok, 'dispatch', '127.0.0.1');

            $this->assertTrue(
                $decodedFromPng === $c1BundleTok
                && $resBundle['entity_kind'] === 'CASE_BUNDLE'
                && (int) $resBundle['present_docs_count'] === 3
                && !array_key_exists('party_summary', $resBundle['item'])
                && ($resBundle['destination_options']['prefill_court_id'] ?? 0) === $courtAId
                && ($resBundle['destination_options']['prefill_section_id'] ?? 0) === $sealAId
                && $resDoc['entity_kind'] === 'DOCUMENT'
                && $resDoc['item']['document_title'] === 'Plaint Alpha',
                'P7-Res-01/02: Zxing-decoded Bundle QR & Document QR resolve cleanly with Sealing prefill and zero party leaks'
            );

            // Invalid token, numeric ID bypass, inactive QR, cross-scope lookup rejections
            $inactiveTeId = (int) $pdo->query("INSERT INTO tracked_entities (entity_kind) VALUES ('CASE_BUNDLE') RETURNING tracked_entity_id")->fetchColumn();
            $inactiveTok = 'JT1-' . strtoupper(bin2hex(random_bytes(20)));
            $pdo->prepare("INSERT INTO qr_codes (tracked_entity_id, qr_token, qr_status, issued_by) VALUES (:teid, :tok, 'INACTIVE', :uid)")
                ->execute([':teid' => $inactiveTeId, ':tok' => $inactiveTok, ':uid' => $cfUser['uid']]);

            $this->assertTrue(
                $expectFail(fn () => QrScannerService::resolveScannedQr($pdo, $cfUser['auth'], (string) $case1Id, 'dispatch'))
                && $expectFail(fn () => QrScannerService::resolveScannedQr($pdo, $cfUser['auth'], 'JT1-INVALID', 'dispatch'))
                && $expectFail(fn () => QrScannerService::resolveScannedQr($pdo, $cfUser['auth'], $inactiveTok, 'lookup'))
                && $expectFail(fn () => QrScannerService::resolveScannedQr($pdo, $sealBUser['auth'], $c1BundleTok, 'lookup'))
                && $expectFail(fn () => QrScannerService::resolveScannedQr($pdo, $caAUser['auth'], $c1BundleTok, 'dispatch')),
                'P7-Res-03/04: Rejects raw IDs, malformed/inactive QR tokens, unrelated court lookups, and Court Admin dispatch bypass'
            );

            // -----------------------------------------------------------------
            // 4. Dispatch Validation, Custody Separation & Concurrency Tests
            // -----------------------------------------------------------------
            // Invalid destination checks: wrong court Sealing B, inactive Sealing, wrong table hierarchy, non-CF actor
            $this->assertTrue(
                $expectFail(fn () => MovementService::dispatchByQrToken($pdo, $cfUser['auth'], [
                    'qr_token' => $c1BundleTok, 'destination_type' => 'INTERNAL',
                    'destination_court_id' => $courtBId, 'destination_section_id' => $sealBId,
                ]))
                && $expectFail(fn () => MovementService::dispatchByQrToken($pdo, $cfUser['auth'], [
                    'qr_token' => $c1BundleTok, 'destination_type' => 'INTERNAL',
                    'destination_court_id' => $courtAId, 'destination_section_id' => $sealInactiveAId,
                ]))
                && $expectFail(fn () => MovementService::dispatchByQrToken($pdo, $cfUser['auth'], [
                    'qr_token' => $c1BundleTok, 'destination_type' => 'INTERNAL',
                    'destination_court_id' => $courtAId, 'destination_section_id' => $sealAId, 'destination_table_id' => $copyTbl1Id,
                ]))
                && $expectFail(fn () => MovementService::dispatchByQrToken($pdo, $sealAUser['auth'], [
                    'qr_token' => $c1BundleTok, 'destination_type' => 'INTERNAL',
                    'destination_court_id' => $courtAId, 'destination_section_id' => $scrutAId,
                ])),
                'P7-Disp-01: Rejects wrong court, inactive section, invalid table-section link, and dispatch outside custody'
            );

            // Rollback on failure during dispatch (temporary BEFORE INSERT ON movements trigger)
            $mvBeforeRb = (int) $pdo->query('SELECT COUNT(*) FROM movements')->fetchColumn();
            $dispRbOk = false;
            try {
                $pdo->exec(
                    "CREATE OR REPLACE FUNCTION jt_p7_fail_mv() RETURNS trigger AS \$\$
                     BEGIN
                         RAISE EXCEPTION 'Simulated movement write failure';
                     END;
                     \$\$ LANGUAGE plpgsql;
                     CREATE TRIGGER trg_jt_p7_fail_mv BEFORE INSERT ON movements FOR EACH ROW EXECUTE FUNCTION jt_p7_fail_mv();"
                );
                MovementService::dispatchByQrToken($pdo, $cfUser['auth'], [
                    'qr_token' => $c1BundleTok, 'destination_type' => 'INTERNAL',
                    'destination_court_id' => $courtAId, 'destination_section_id' => $sealAId,
                ]);
            } catch (Throwable $e) {
                $dispRbOk = str_contains($e->getMessage(), 'Simulated movement write failure');
            } finally {
                $pdo->exec('DROP TRIGGER IF EXISTS trg_jt_p7_fail_mv ON movements; DROP FUNCTION IF EXISTS jt_p7_fail_mv();');
            }
            $c1PreAfterRb = CaseRegistrationService::getRegisteredCaseDetails($pdo, $cfSectionId, $case1Id);
            $this->assertTrue(
                $dispRbOk
                && (int) $pdo->query('SELECT COUNT(*) FROM movements')->fetchColumn() === $mvBeforeRb
                && $c1PreAfterRb['bundle']['current_movement_status'] === 'REGISTERED',
                'P7-Disp-Rb: Failed dispatch rolls back cleanly with zero partial movement or status updates'
            );

            // Valid Common Filing -> Court A Sealing dispatch
            $disp1 = MovementService::dispatchByQrToken($pdo, $cfUser['auth'], [
                'qr_token'               => $c1BundleTok,
                'destination_type'       => 'INTERNAL',
                'destination_court_id'   => $courtAId,
                'destination_section_id' => $sealAId,
                'dispatch_remarks'       => 'Initial intake forward <script>alert(1)</script>',
            ], '127.0.0.1');

            $c1AfterDisp = CaseRegistrationService::getRegisteredCaseDetails($pdo, $cfSectionId, $case1Id);
            $this->assertTrue(
                $disp1['movement_status'] === 'IN_TRANSIT'
                && $c1AfterDisp['bundle']['current_movement_status'] === 'IN_TRANSIT'
                && (int) $c1AfterDisp['bundle']['current_section_id'] === $cfSectionId // Custody NOT updated before receipt!
                && $c1AfterDisp['documents'][0]['current_movement_status'] === 'IN_TRANSIT',
                'P7-Disp-02: Valid Common Filing -> Sealing dispatch creates IN_TRANSIT without changing verified Common Filing custody'
            );

            // Duplicate dispatch & conflicting individual document dispatch while bundle IN_TRANSIT rejected
            $this->assertTrue(
                $expectFail(fn () => MovementService::dispatchByQrToken($pdo, $cfUser['auth'], [
                    'qr_token' => $c1BundleTok, 'destination_type' => 'INTERNAL',
                    'destination_court_id' => $courtAId, 'destination_section_id' => $sealAId,
                ]))
                && $expectFail(fn () => MovementService::dispatchByQrToken($pdo, $cfUser['auth'], [
                    'qr_token' => $c1Doc1Tok, 'destination_type' => 'OTHER',
                    'other_destination_text' => 'Outside Counsel',
                ])),
                'P7-Disp-03: Prevents duplicate bundle dispatch and conflicting individual doc dispatch while bundle is in transit'
            );

            // Concurrent dispatch race on Case 2 Bundle (2 OS workers)
            $wDisp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'jt_p7_disp_race_' . $suffix . '.php';
            $goFlag = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'jt_p7_dgo_' . $suffix . '.flag';
            $r1 = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'jt_p7_dr1_' . $suffix . '.rdy';
            $r2 = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'jt_p7_dr2_' . $suffix . '.rdy';
            $af = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'jt_p7_dauth_' . $suffix . '.json';
            @unlink($goFlag); @unlink($r1); @unlink($r2);
            file_put_contents($af, json_encode($cfUser['auth']));
            file_put_contents($wDisp, <<<'PHP'
<?php
declare(strict_types=1);
$root = $argv[1]; $tok = $argv[2]; $cid = (int) $argv[3]; $sid = (int) $argv[4];
$af = $argv[5]; $rf = $argv[6]; $gf = $argv[7];
require_once $root . '/vendor/autoload.php';
require_once $root . '/includes/bootstrap.php';
require_once $root . '/includes/auth/SessionManager.php';
require_once $root . '/includes/validation/Validator.php';
require_once $root . '/includes/services/AuditService.php';
require_once $root . '/includes/services/MovementService.php';
$pdo = JudicialTrackDatabase::connect('test', $root);
$auth = json_decode((string) file_get_contents($af), true);
file_put_contents($rf, '1');
$dl = microtime(true) + 5.0;
while (!file_exists($gf) && microtime(true) < $dl) { usleep(5000); }
try {
    $res = MovementService::dispatchByQrToken($pdo, $auth, [
        'qr_token' => $tok, 'destination_type' => 'INTERNAL',
        'destination_court_id' => $cid, 'destination_section_id' => $sid,
    ], '127.0.0.1');
    echo 'OK:' . $res['movement_id'];
} catch (Throwable $e) {
    echo 'ERR:' . $e->getMessage();
}
PHP);
            $dp1 = $dp2 = [];
            $dw1 = proc_open([PHP_BINARY, $wDisp, $this->root, $c2BundleTok, (string) $courtAId, (string) $sealAId, $af, $r1, $goFlag], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $dp1);
            $dw2 = proc_open([PHP_BINARY, $wDisp, $this->root, $c2BundleTok, (string) $courtAId, (string) $sealAId, $af, $r2, $goFlag], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $dp2);
            $dl = microtime(true) + 5.0;
            while ((!file_exists($r1) || !file_exists($r2)) && microtime(true) < $dl) { usleep(10000); }
            file_put_contents($goFlag, 'go');
            $do1 = stream_get_contents($dp1[1]); $do2 = stream_get_contents($dp2[1]);
            foreach ([$dp1, $dp2] as $ps) { foreach ($ps as $pp) { if (is_resource($pp)) fclose($pp); } }
            proc_close($dw1); proc_close($dw2);
            @unlink($goFlag); @unlink($r1); @unlink($r2); @unlink($af); @unlink($wDisp);

            $c2TeId = (int) $case2Qr['bundle_qr']['tracked_entity_id'];
            $c2MvCnt = (int) $pdo->query("SELECT COUNT(*) FROM movements WHERE tracked_entity_id = $c2TeId")->fetchColumn();
            $this->assertTrue(
                $c2MvCnt === 1 && ((str_starts_with($do1, 'OK:') && str_starts_with($do2, 'ERR:')) || (str_starts_with($do2, 'OK:') && str_starts_with($do1, 'ERR:'))),
                'P7-Disp-Conc: Concurrent duplicate dispatch creates exactly 1 IN_TRANSIT row and blocks competitor',
                "cnt=$c2MvCnt o1=$do1 o2=$do2"
            );

            // -----------------------------------------------------------------
            // 5. Receipt Acknowledgement, Scope Validation & Rollback Tests
            // -----------------------------------------------------------------
            $this->assertTrue(
                $expectFail(fn () => MovementService::acknowledgeReceiptByQrToken($pdo, $sealBUser['auth'], ['qr_token' => $c1BundleTok])) // Wrong court
                && $expectFail(fn () => MovementService::acknowledgeReceiptByQrToken($pdo, $scrutAUser['auth'], ['qr_token' => $c1BundleTok])) // Wrong section
                && $expectFail(fn () => MovementService::acknowledgeReceiptByQrToken($pdo, $cfUser['auth'], ['qr_token' => $c1BundleTok])) // Outbound self-receive blocked
                && $expectFail(fn () => MovementService::acknowledgeReceiptByQrToken($pdo, $caAUser['auth'], ['qr_token' => $c1BundleTok])) // Court Admin blocked
                && $expectFail(fn () => MovementService::acknowledgeReceiptByQrToken($pdo, $saUser['auth'], ['qr_token' => $c1BundleTok])) // Super Admin blocked
                && $expectFail(fn () => MovementService::acknowledgeReceiptByQrToken($pdo, $sealAUser['auth'], ['qr_token' => $c3BundleTok])), // No dispatch yet
                'P7-Rec-01: Rejects wrong court, wrong section, outbound self-receipt, Court/Super Admin bypass, and un-dispatched items'
            );

            // Receipt failure rollback check
            $recBeforeRb = (int) $pdo->query('SELECT COUNT(*) FROM movement_receipts')->fetchColumn();
            $recRbOk = false;
            try {
                $pdo->exec(
                    "CREATE OR REPLACE FUNCTION jt_p7_fail_rec() RETURNS trigger AS \$\$
                     BEGIN
                         RAISE EXCEPTION 'Simulated receipt failure';
                     END;
                     \$\$ LANGUAGE plpgsql;
                     CREATE TRIGGER trg_jt_p7_fail_rec BEFORE INSERT ON movement_receipts FOR EACH ROW EXECUTE FUNCTION jt_p7_fail_rec();"
                );
                MovementService::acknowledgeReceiptByQrToken($pdo, $sealAUser['auth'], ['qr_token' => $c1BundleTok]);
            } catch (Throwable $e) {
                $recRbOk = str_contains($e->getMessage(), 'Simulated receipt failure');
            } finally {
                $pdo->exec('DROP TRIGGER IF EXISTS trg_jt_p7_fail_rec ON movement_receipts; DROP FUNCTION IF EXISTS jt_p7_fail_rec();');
            }
            $this->assertTrue(
                $recRbOk && (int) $pdo->query('SELECT COUNT(*) FROM movement_receipts')->fetchColumn() === $recBeforeRb,
                'P7-Rec-Rb: Failed receipt rolls back atomically with zero receipt records'
            );

            // Concurrent receipt race on Case 1 Bundle (2 workers of Court A Sealing)
            $wRec = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'jt_p7_rec_race_' . $suffix . '.php';
            $rGo = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'jt_p7_rgo_' . $suffix . '.flag';
            $rr1 = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'jt_p7_rr1_' . $suffix . '.rdy';
            $rr2 = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'jt_p7_rr2_' . $suffix . '.rdy';
            $raf = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'jt_p7_rauth_' . $suffix . '.json';
            @unlink($rGo); @unlink($rr1); @unlink($rr2);
            file_put_contents($raf, json_encode($sealAUser['auth']));
            file_put_contents($wRec, <<<'PHP'
<?php
declare(strict_types=1);
$root = $argv[1]; $tok = $argv[2]; $af = $argv[3]; $rf = $argv[4]; $gf = $argv[5];
require_once $root . '/vendor/autoload.php';
require_once $root . '/includes/bootstrap.php';
require_once $root . '/includes/auth/SessionManager.php';
require_once $root . '/includes/validation/Validator.php';
require_once $root . '/includes/services/AuditService.php';
require_once $root . '/includes/services/MovementService.php';
$pdo = JudicialTrackDatabase::connect('test', $root);
$auth = json_decode((string) file_get_contents($af), true);
file_put_contents($rf, '1');
$dl = microtime(true) + 5.0;
while (!file_exists($gf) && microtime(true) < $dl) { usleep(5000); }
try {
    $res = MovementService::acknowledgeReceiptByQrToken($pdo, $auth, ['qr_token' => $tok], '127.0.0.1');
    echo 'OK:' . $res['receipt_id'];
} catch (Throwable $e) {
    echo 'ERR:' . $e->getMessage();
}
PHP);
            $rp1 = $rp2 = [];
            $rw1 = proc_open([PHP_BINARY, $wRec, $this->root, $c1BundleTok, $raf, $rr1, $rGo], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $rp1);
            $rw2 = proc_open([PHP_BINARY, $wRec, $this->root, $c1BundleTok, $raf, $rr2, $rGo], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $rp2);
            $dl = microtime(true) + 5.0;
            while ((!file_exists($rr1) || !file_exists($rr2)) && microtime(true) < $dl) { usleep(10000); }
            file_put_contents($rGo, 'go');
            $ro1 = stream_get_contents($rp1[1]); $ro2 = stream_get_contents($rp2[1]);
            foreach ([$rp1, $rp2] as $ps) { foreach ($ps as $pp) { if (is_resource($pp)) fclose($pp); } }
            proc_close($rw1); proc_close($rw2);
            @unlink($rGo); @unlink($rr1); @unlink($rr2); @unlink($raf); @unlink($wRec);

            $recCnt1 = (int) $pdo->query("SELECT COUNT(*) FROM movement_receipts WHERE movement_id = {$disp1['movement_id']}")->fetchColumn();
            $c1AfterRec = CaseRegistrationService::getRegisteredCaseDetails($pdo, $cfSectionId, $case1Id);
            $this->assertTrue(
                $recCnt1 === 1
                && ((str_starts_with($ro1, 'OK:') && str_starts_with($ro2, 'ERR:')) || (str_starts_with($ro2, 'OK:') && str_starts_with($ro1, 'ERR:')))
                && (int) $c1AfterRec['bundle']['current_section_id'] === $sealAId
                && $c1AfterRec['bundle']['current_movement_status'] === 'RECEIVED'
                && (int) $c1AfterRec['documents'][0]['current_section_id'] === $sealAId
                && $c1AfterRec['documents'][0]['current_movement_status'] === 'RECEIVED',
                'P7-Rec-02/Conc: Valid receipt updates bundle & snapshot documents to Court A Sealing custody and blocks duplicate race',
                "cnt=$recCnt1 o1=$ro1 o2=$ro2"
            );

            // Duplicate receipt on already-RECEIVED Case 1 + Phase 08 Sealing->Scrutiny checkpoint block
            $this->assertTrue(
                $expectFail(fn () => MovementService::acknowledgeReceiptByQrToken($pdo, $sealAUser['auth'], ['qr_token' => $c1BundleTok]))
                && $expectFail(fn () => MovementService::dispatchByQrToken($pdo, $sealAUser['auth'], [
                    'qr_token' => $c1BundleTok, 'destination_type' => 'INTERNAL',
                    'destination_court_id' => $courtAId, 'destination_section_id' => $scrutAId,
                ])),
                'P7-Rec-03: Duplicate receipt rejected and Sealing -> Scrutiny gated pending Phase 08 checkpoint'
            );

            // -----------------------------------------------------------------
            // 6. Mandatory Other Destination & Independent Document Movement Integrity
            // -----------------------------------------------------------------
            // Route Case 3 legitimately through Sealing -> Scrutiny -> Bench Clerk A
            $c3BId = (int) $case3Qr['bundle_qr']['bundle_id'];
            MovementService::dispatchByQrToken($pdo, $cfUser['auth'], [
                'qr_token' => $c3BundleTok, 'destination_type' => 'INTERNAL',
                'destination_court_id' => $courtAId, 'destination_section_id' => $sealAId,
            ], '127.0.0.1');
            MovementService::acknowledgeReceiptByQrToken($pdo, $sealAUser['auth'], ['qr_token' => $c3BundleTok], '127.0.0.1');
            SealingService::confirmBundleSealing($pdo, $sealAUser['auth'], $c3BId, 'Sealed for Scrutiny', '127.0.0.1');
            MovementService::dispatchByQrToken($pdo, $sealAUser['auth'], [
                'qr_token' => $c3BundleTok, 'destination_type' => 'INTERNAL',
                'destination_court_id' => $courtAId, 'destination_section_id' => $scrutAId,
            ], '127.0.0.1');
            MovementService::acknowledgeReceiptByQrToken($pdo, $scrutAUser['auth'], ['qr_token' => $c3BundleTok], '127.0.0.1');
            $c3Det = ScrutinyService::getPendingScrutinyBundleDetails($pdo, $scrutAUser['auth'], $c3BId, false);
            ScrutinyService::verifyAndAssignPermanentNumber($pdo, $scrutAUser['auth'], $c3BId, [
                'permanent_case_number' => 'P7-PERM-' . strtoupper($suffix),
                'verified_document_ids' => array_map(static fn (array $d): int => (int) $d['document_id'], $c3Det['documents']),
                'index_version_id'      => (int) $c3Det['active_index']['index_version_id'],
            ], '127.0.0.1');
            MovementService::dispatchByQrToken($pdo, $scrutAUser['auth'], [
                'qr_token' => $c3BundleTok, 'destination_type' => 'INTERNAL',
                'destination_court_id' => $courtAId, 'destination_section_id' => $benchAId,
            ], '127.0.0.1');
            MovementService::acknowledgeReceiptByQrToken($pdo, $benchAUser['auth'], ['qr_token' => $c3BundleTok], '127.0.0.1');

            // Optional Other destination (blank -> stored as NULL and labelled 'Other') + custom Other destination on Case 3 Doc B
            $courtsBeforeOther = (int) $pdo->query('SELECT COUNT(*) FROM courts')->fetchColumn();
            $secsBeforeOther = (int) $pdo->query('SELECT COUNT(*) FROM sections')->fetchColumn();
            $otherBlankDisp = MovementService::dispatchByQrToken($pdo, $benchAUser['auth'], [
                'qr_token'               => $c3DocDTok,
                'destination_type'       => 'OTHER',
                'other_destination_text' => '   ',
            ], '127.0.0.1');
            $otherBlankMvRow = $pdo->query("SELECT * FROM movements WHERE movement_id = {$otherBlankDisp['movement_id']}")->fetch();
            $this->assertTrue(
                $otherBlankDisp['movement_status'] === 'DISPATCHED_EXTERNAL'
                && $otherBlankDisp['sent_to'] === 'Other'
                && $otherBlankMvRow['destination_type'] === 'OTHER'
                && $otherBlankMvRow['other_destination_text'] === null,
                'P7-Other-01: Optional Specify Destination allows blank textbox and records NULL with Other label'
            );

            $otherDisp = MovementService::dispatchByQrToken($pdo, $benchAUser['auth'], [
                'qr_token'               => $c3DocBTok,
                'destination_type'       => 'OTHER',
                'other_destination_text' => 'Forensic Document Division <script>xss</script>',
                'dispatch_remarks'       => 'Sent for ink analysis',
            ], '127.0.0.1');

            $otherMvRow = $pdo->query("SELECT * FROM movements WHERE movement_id = {$otherDisp['movement_id']}")->fetch();
            $this->assertTrue(
                $otherDisp['movement_status'] === 'DISPATCHED_EXTERNAL'
                && $otherMvRow['destination_type'] === 'OTHER'
                && $otherMvRow['destination_court_id'] === null
                && $otherMvRow['destination_section_id'] === null
                && (int) $pdo->query('SELECT COUNT(*) FROM courts')->fetchColumn() === $courtsBeforeOther
                && (int) $pdo->query('SELECT COUNT(*) FROM sections')->fetchColumn() === $secsBeforeOther
                && $expectFail(fn () => MovementService::acknowledgeReceiptByQrToken($pdo, $copyT1User['auth'], ['qr_token' => $c3DocBTok])),
                'P7-Other-02: Other destination stores custom text without creating org rows or auto-acknowledging receipt'
            );

            // Detached Doc B & D left parent bundle custody untouched at Bench Clerk A, and wrong physical work table (Hall Desk 2) cannot receive Desk 1 dispatch
            $c3AfterDocDisp = CaseRegistrationService::getRegisteredCaseDetails($pdo, $cfSectionId, $case3Id);
            $c3BDisp = MovementService::dispatchByQrToken($pdo, $benchAUser['auth'], [
                'qr_token' => $c3BundleTok, 'destination_type' => 'INTERNAL',
                'destination_court_id' => $courtAId, 'destination_section_id' => $hallAId,
                'destination_table_id' => $hallTbl1Id,
            ], '127.0.0.1');
            $this->assertTrue(
                (int) $c3AfterDocDisp['bundle']['current_section_id'] === $benchAId
                && $c3AfterDocDisp['bundle']['current_movement_status'] === 'RECEIVED'
                && $c3AfterDocDisp['documents'][1]['physical_presence_status'] === 'DETACHED_IN_TRANSIT'
                && $expectFail(fn () => MovementService::acknowledgeReceiptByQrToken($pdo, $hallT2User['auth'], ['qr_token' => $c3BundleTok])),
                'P7-Doc-01: Independent doc detachment leaves parent bundle custody unchanged and rejects wrong work table receipt'
            );

            $hallRec = MovementService::acknowledgeReceiptByQrToken($pdo, $hallT1User['auth'], ['qr_token' => $c3BundleTok], '127.0.0.1');

            $snapCnt = (int) $pdo->query("SELECT COUNT(*) FROM movement_bundle_documents WHERE movement_id = {$c3BDisp['movement_id']}")->fetchColumn();
            $snapDocIds = array_map('intval', $pdo->query("SELECT document_id FROM movement_bundle_documents WHERE movement_id = {$c3BDisp['movement_id']}")->fetchAll(PDO::FETCH_COLUMN));
            $c3Final = CaseRegistrationService::getRegisteredCaseDetails($pdo, $cfSectionId, $case3Id);
            $this->assertTrue(
                $hallRec['movement_status'] === 'RECEIVED'
                && $snapCnt === 2
                && in_array((int) $c3Final['documents'][0]['document_id'], $snapDocIds, true)
                && in_array((int) $c3Final['documents'][2]['document_id'], $snapDocIds, true)
                && !in_array((int) $c3Final['documents'][1]['document_id'], $snapDocIds, true)
                && (int) $c3Final['documents'][2]['current_section_id'] === $hallAId // IN_BUNDLE Doc C moved with bundle!
                && $c3Final['documents'][1]['current_movement_status'] === 'DISPATCHED_EXTERNAL', // Detached Doc B stayed external!
                'P7-Bundle-Doc-01: Bundle moves ONLY physically IN_BUNDLE docs (Doc A & Doc C) while preserving external detached Doc B'
            );

            // QR tokens and document index versions untouched
            $this->assertTrue(
                count($c3Final['index_versions']) === 1
                && (string) $pdo->query("SELECT qr_token FROM qr_codes WHERE qr_id = {$case3Qr['bundle_qr']['qr_id']}")->fetchColumn() === $c3BundleTok,
                'P7-Inv-01: Document index history and QR tokens remain preserved across movements'
            );

            // -----------------------------------------------------------------
            // 7. Live HTTP Server Tests (Port 8023, Profile: test)
            // -----------------------------------------------------------------
            $port = 8023;
            $routerPath = $this->root . DIRECTORY_SEPARATOR . 'router.php';
            $env = array_merge(getenv(), ['JUDICIAL_TRACK_DB_PROFILE' => 'test']);
            $nullSink = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
            $proc = proc_open(
                [PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $this->root, $routerPath],
                [0 => ['pipe', 'r'], 1 => ['file', $nullSink, 'w'], 2 => ['file', $nullSink, 'w']],
                $pipes,
                $this->root,
                $env
            );
            if (!is_resource($proc)) {
                $this->fail('P7-HTTP-00: Start PHP test router', 'proc_open failed');
                return 1;
            }
            usleep(600000);
            $base = 'http://127.0.0.1:' . $port;

            $login = function (string $username) use ($base, $pwd): string {
                $lp = $this->httpRequest('GET', $base . '/login.php');
                $csrf = $this->extractCsrf($lp['body']);
                $post = $this->httpRequest('POST', $base . '/login.php', [
                    'csrf_token' => $csrf, 'username' => $username, 'password' => $pwd,
                ], $lp['cookie']);
                return $post['cookie'] !== '' ? $post['cookie'] : $lp['cookie'];
            };

            // Unauthenticated checks
            $this->assertTrue(
                $this->httpRequest('GET', $base . '/movement/dispatch.php')['status'] === 302
                && $this->httpRequest('GET', $base . '/movement/receive.php')['status'] === 302
                && $this->httpRequest('GET', $base . '/movement/incoming.php')['status'] === 302
                && $this->httpRequest('POST', $base . '/movement/scan_resolve.php', ['qr_token' => $c1BundleTok])['status'] === 401
                && $this->httpRequest('GET', $base . '/assets/vendor/qr-decoder/jsQR.js')['status'] === 200,
                'P7-HTTP-Sec-01: Unauthenticated movement routes reject/redirect cleanly while local jsQR asset serves HTTP 200'
            );

            $cfCookie = $login($cfUser['username']);
            $sealACookie = $login($sealAUser['username']);
            $sealBCookie = $login($sealBUser['username']);
            $caCookie = $login($caAUser['username']);
            $saCookie = $login($saUser['username']);

            // Court Admin & Super Admin denied Dispatch/Receive endpoints (403)
            $this->assertTrue(
                $this->httpRequest('GET', $base . '/movement/dispatch.php', null, $caCookie)['status'] === 403
                && $this->httpRequest('GET', $base . '/movement/receive.php', null, $caCookie)['status'] === 403
                && $this->httpRequest('GET', $base . '/movement/dispatch.php', null, $saCookie)['status'] === 403
                && $this->httpRequest('GET', $base . '/movement/receive.php', null, $saCookie)['status'] === 403,
                'P7-HTTP-Sec-02: Court Admin and Super Admin denied Dispatch/Receive routes (HTTP 403)'
            );

            // Dashboards, shared movement screens, and Case Details movement timeline render HTTP 200
            $dispPage = $this->httpRequest('GET', $base . '/movement/dispatch.php', null, $cfCookie);
            $recPage = $this->httpRequest('GET', $base . '/movement/receive.php', null, $sealACookie);
            $incPage = $this->httpRequest('GET', $base . '/movement/incoming.php', null, $sealACookie);
            $outPage = $this->httpRequest('GET', $base . '/movement/dispatched.php', null, $cfCookie);
            $histPage = $this->httpRequest('GET', $base . '/movement/history.php', null, $cfCookie);
            $caseViewPage = $this->httpRequest('GET', $base . '/filing/cases/view.php?id=' . $case1Id, null, $cfCookie);
            $this->assertTrue(
                $dispPage['status'] === 200
                && str_contains($dispPage['body'], 'id="jt-qr-scanner"')
                && str_contains($dispPage['body'], '/assets/vendor/qr-decoder/jsQR.js')
                && $recPage['status'] === 200
                && $incPage['status'] === 200
                && $outPage['status'] === 200
                && $histPage['status'] === 200
                && $caseViewPage['status'] === 200
                && str_contains($caseViewPage['body'], 'Bundle &amp; Individual Document Movement History'),
                'P7-HTTP-UI-01: Dispatch, Receive, Incoming, Dispatched, History, and Case Details movement timeline render HTTP 200'
            );

            // Cross-court IDOR + XSS escaping + SQLi search safety checks
            $idorMv = $this->httpRequest('GET', $base . '/movement/view.php?id=' . $disp1['movement_id'], null, $sealBCookie);
            $sqliInc = $this->httpRequest('GET', $base . '/movement/incoming.php?search=' . urlencode("' OR '1'='1"), null, $sealACookie);
            $benchACookie = $login($benchAUser['username']);
            $otherViewHttp = $this->httpRequest('GET', $base . '/movement/view.php?id=' . $otherDisp['movement_id'], null, $benchACookie);
            $this->assertTrue(
                $idorMv['status'] === 403
                && $sqliInc['status'] === 200
                && str_contains($sqliInc['body'], 'Pending Incoming Queue (0)')
                && $otherViewHttp['status'] === 200
                && !str_contains($otherViewHttp['body'], '<script>xss</script>')
                && !str_contains($histPage['body'], '<script>alert(1)</script>'),
                'P7-HTTP-Sec-03: Cross-court movement view denied (403), SQLi search yields 0 rows, and XSS payloads escaped cleanly',
                sprintf('idor=%d sqli=%d other=%d', $idorMv['status'], $sqliInc['status'], $otherViewHttp['status'])
            );

            // Authenticated JSON QR scan_resolve + HTTP Dispatch + HTTP Receive on fresh Case 4
            $reg4 = CaseRegistrationService::registerCase($pdo, $cfUser['auth'], [
                'temporary_case_number'       => 'P7-HTTP-' . strtoupper($suffix),
                'case_type'                   => 'CIVIL',
                'case_title'                  => 'HTTP E2E Scanner Case ' . $suffix,
                'filing_date'                 => $todayIst,
                'court_id'                    => $courtAId,
                'intended_sealing_section_id' => $sealAId,
                'submission_token'            => 'p7sub_' . $suffix . '_case04',
            ], [
                ['document_type_id' => $dt1, 'document_title' => 'HTTP E2E Plaint', 'page_count' => 4, 'bundle_order_index' => 1],
            ], '127.0.0.1');
            $c4Qr = QrCodeService::getCaseQrSummary($pdo, $cfSectionId, (int) $reg4['case_id']);
            $c4Tok = (string) $c4Qr['bundle_qr']['qr_token'];

            $cfCsrf = $this->extractCsrf($dispPage['body']);
            preg_match('/name="submission_token"\s+value="([^"]+)"/', $dispPage['body'], $dSubM);
            $dSubTok = html_entity_decode((string) ($dSubM[1] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');

            $badScan = $this->httpRequest('POST', $base . '/movement/scan_resolve.php', ['csrf_token' => 'bad', 'qr_token' => $c4Tok, 'mode' => 'dispatch'], $cfCookie);
            $goodScan = $this->httpRequest('POST', $base . '/movement/scan_resolve.php', ['csrf_token' => $cfCsrf, 'qr_token' => $c4Tok, 'mode' => 'dispatch'], $cfCookie);
            $scanJson = json_decode($goodScan['body'], true);

            $httpDispResp = $this->httpRequest('POST', $base . '/movement/dispatch.php', [
                'csrf_token'             => $cfCsrf,
                'submission_token'       => $dSubTok,
                'qr_token'               => $c4Tok,
                'destination_type'       => 'INTERNAL',
                'destination_court_id'   => $courtAId,
                'destination_section_id' => $sealAId,
                'dispatch_remarks'       => 'HTTP scanner flow',
            ], $cfCookie);
            $dupRefreshDisp = $this->httpRequest('POST', $base . '/movement/dispatch.php', [
                'csrf_token'             => $cfCsrf,
                'submission_token'       => $dSubTok,
                'qr_token'               => $c4Tok,
                'destination_type'       => 'INTERNAL',
                'destination_court_id'   => $courtAId,
                'destination_section_id' => $sealAId,
            ], $cfCookie);

            $sealACsrf = $this->extractCsrf($recPage['body']);
            preg_match('/name="submission_token"\s+value="([^"]+)"/', $recPage['body'], $rSubM);
            $rSubTok = html_entity_decode((string) ($rSubM[1] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $httpRecResp = $this->httpRequest('POST', $base . '/movement/receive.php', [
                'csrf_token'       => $sealACsrf,
                'submission_token' => $rSubTok,
                'qr_token'         => $c4Tok,
                'condition_notes'  => 'Arrived intact',
            ], $sealACookie);
            $c4Final = CaseRegistrationService::getRegisteredCaseDetails($pdo, $cfSectionId, (int) $reg4['case_id']);

            $this->assertTrue(
                $badScan['status'] === 403
                && $goodScan['status'] === 200
                && !empty($scanJson['ok'])
                && $httpDispResp['status'] === 302
                && str_contains($httpDispResp['location'], '/movement/dispatch.php?dispatched=')
                && $dupRefreshDisp['status'] === 200
                && str_contains($dupRefreshDisp['body'], 'Duplicate or stale dispatch')
                && $httpRecResp['status'] === 302
                && str_contains($httpRecResp['location'], '/movement/receive.php?received=')
                && (int) $c4Final['bundle']['current_section_id'] === $sealAId
                && $c4Final['bundle']['current_movement_status'] === 'RECEIVED',
                'P7-HTTP-E2E-01: Live CSRF-protected scan resolution, dispatch PRG, refresh guard, and receipt acknowledgement update verified custody'
            );

            // Final invariants check (single role, single bundle, audit logs)
            $multiRoleCnt = (int) $pdo->query('SELECT COUNT(*) FROM (SELECT user_id FROM user_assignments WHERE is_active = TRUE GROUP BY user_id HAVING COUNT(*) > 1) t')->fetchColumn();
            $multiBundleCnt = (int) $pdo->query('SELECT COUNT(*) FROM (SELECT case_id FROM case_bundles GROUP BY case_id HAVING COUNT(*) > 1) t')->fetchColumn();
            $this->assertTrue(
                $multiRoleCnt === 0 && $multiBundleCnt === 0,
                'P7-Inv-02: Single active role per user and single physical bundle per case enforced globally'
            );
        } catch (Throwable $e) {
            $this->fail('Phase 07 Unexpected Exception', $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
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
     * @param array<string, mixed>|null $postData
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
                'timeout'         => 8,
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
    $runner = new Phase07MovementTestRunner(dirname(__DIR__, 2));
    exit($runner->run());
}

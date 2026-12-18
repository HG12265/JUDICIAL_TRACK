<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Phase 09 Automated Verification Suite
 * Covers Scrutiny Dashboard (Section & Work Table), Sealed Arrival & Custody Validation,
 * Pending Scrutiny Queue, Document Verification Checklists, Discrepancy Recording & Resolution,
 * Scoped Permanent Case Number Uniqueness, Concurrent Numbering Race Protection,
 * Incomplete-Scrutiny Dispatch Blocking (Internal & Other), Same-Court Bench Clerk Routing,
 * Bench Clerk QR Receipt Integration, Immutability Triggers, and Live HTTP RBAC/CSRF/PRG/XSS.
 *
 * Usage:
 *   php tests/phase09/Phase09ScrutinyTest.php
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
require_once $root . '/includes/workspace/WorkspaceNav.php';

final class Phase09ScrutinyTestRunner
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
        echo '=== Phase 09 Scrutiny Verification, Permanent Numbering & Bench Clerk Dispatch Tests (Profile: test) ===' . PHP_EOL;

        try {
            $pdo = JudicialTrackDatabase::connect('test', $this->root);
        } catch (Throwable $e) {
            $this->fail('Phase 09 Test DB Connection', $e->getMessage());
            echo sprintf('Summary: %d passed, %d failed', $this->passed, $this->failed) . PHP_EOL;
            return 1;
        }

        $suffix = bin2hex(random_bytes(3));
        $pwd = 'Phase09Test#2026!';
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
            // 1. Verify Migration 018 schema, permission, indexes & triggers
            $mig18 = (int) $pdo->query("SELECT COUNT(*) FROM schema_migrations WHERE version = '018_phase09_scrutiny_records.sql'")->fetchColumn();
            $permVerify = (int) $pdo->query("SELECT COUNT(*) FROM permissions WHERE permission_code = 'CASE_VERIFY_PERMANENT'")->fetchColumn();
            $tblCount = (int) $pdo->query(
                "SELECT COUNT(*) FROM information_schema.tables
                 WHERE table_schema = 'public'
                   AND table_name IN ('scrutiny_records', 'scrutiny_document_verifications', 'scrutiny_discrepancies')"
            )->fetchColumn();
            $idxCount = (int) $pdo->query(
                "SELECT COUNT(*) FROM pg_indexes
                 WHERE indexname IN ('uq_cases_original_court_perm_number_ci', 'uq_scrutiny_one_verified_initial_per_case')"
            )->fetchColumn();
            $this->assertTrue(
                $mig18 === 1 && $permVerify === 1 && $tblCount === 3 && $idxCount === 2,
                'P9-Schema-01: Migration 018 applied with CASE_VERIFY_PERMANENT, 3 scrutiny tables, and uniqueness indexes'
            );

            // 2. Organisational fixtures reusing stable fixture court codes (MAX_COURTS = 33 safe)
            $courtAId = (int) $pdo->query(
                "INSERT INTO courts (court_code, court_name, display_order, is_active)
                 VALUES ('P9-CRT-FIX-A', 'Synthetic P9 Court Alpha', 30, TRUE)
                 ON CONFLICT (court_code) DO UPDATE SET is_active = TRUE
                 RETURNING court_id"
            )->fetchColumn();
            $courtBId = (int) $pdo->query(
                "INSERT INTO courts (court_code, court_name, display_order, is_active)
                 VALUES ('P9-CRT-FIX-B', 'Synthetic P9 Court Beta', 31, TRUE)
                 ON CONFLICT (court_code) DO UPDATE SET is_active = TRUE
                 RETURNING court_id"
            )->fetchColumn();
            $courtNoBenchId = (int) $pdo->query(
                "INSERT INTO courts (court_code, court_name, display_order, is_active)
                 VALUES ('P9-CRT-FIX-NB', 'Synthetic P9 Court NoBench', 32, TRUE)
                 ON CONFLICT (court_code) DO UPDATE SET is_active = TRUE
                 RETURNING court_id"
            )->fetchColumn();
            $created['court_ids'] = [$courtAId, $courtBId, $courtNoBenchId];

            // Ensure fixture courts start clean even if an earlier interrupted test run left prior sections active
            $pdo->exec("UPDATE section_tables SET is_active = FALSE WHERE court_id IN ($courtAId, $courtBId, $courtNoBenchId)");
            $pdo->exec("UPDATE sections SET is_active = FALSE WHERE court_id IN ($courtAId, $courtBId, $courtNoBenchId)");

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

            $sealAId = $mkSec($courtAId, 'SEALING', 'P9-SEAL-A-' . $suffix, 'Sealing A ' . $suffix);
            $scrutAId = $mkSec($courtAId, 'SCRUTINY', 'P9-SCRUT-A-' . $suffix, 'Scrutiny A ' . $suffix);
            $benchAId = $mkSec($courtAId, 'BENCH_CLERK', 'P9-BENCH-A-' . $suffix, 'Bench Clerk A ' . $suffix);
            $copyAId = $mkSec($courtAId, 'COPY', 'P9-COPY-A-' . $suffix, 'Copy A ' . $suffix);
            $stenoAId = $mkSec($courtAId, 'STENO', 'P9-STENO-A-' . $suffix, 'Steno A ' . $suffix);
            $sealBId = $mkSec($courtBId, 'SEALING', 'P9-SEAL-B-' . $suffix, 'Sealing B ' . $suffix);
            $scrutBId = $mkSec($courtBId, 'SCRUTINY', 'P9-SCRUT-B-' . $suffix, 'Scrutiny B ' . $suffix);
            $benchBId = $mkSec($courtBId, 'BENCH_CLERK', 'P9-BENCH-B-' . $suffix, 'Bench Clerk B ' . $suffix);
            $sealNbId = $mkSec($courtNoBenchId, 'SEALING', 'P9-SEAL-NB-' . $suffix, 'Sealing NB ' . $suffix);
            $scrutNbId = $mkSec($courtNoBenchId, 'SCRUTINY', 'P9-SCRUT-NB-' . $suffix, 'Scrutiny NB ' . $suffix);

            $mkTbl = function (?int $cid, int $sid, string $code, string $name) use ($pdo, &$created): int {
                $cSql = $cid === null ? 'NULL' : (string) $cid;
                $tid = (int) $pdo->query(
                    "INSERT INTO section_tables (section_id, court_id, table_code, table_name, is_active)
                     VALUES ($sid, $cSql, '$code', '$name', TRUE) RETURNING table_id"
                )->fetchColumn();
                $created['table_ids'][] = $tid;
                return $tid;
            };

            $scrutTbl1Id = $mkTbl($courtAId, $scrutAId, 'P9-SCT1-' . $suffix, 'Scrutiny Desk 1 ' . $suffix);
            $scrutTbl2Id = $mkTbl($courtAId, $scrutAId, 'P9-SCT2-' . $suffix, 'Scrutiny Desk 2 ' . $suffix);
            $benchTbl1Id = $mkTbl($courtAId, $benchAId, 'P9-BNT1-' . $suffix, 'Bench Desk 1 ' . $suffix);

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

            $cfUser = $mkUser('p9_cf', 'COMMON_FILING_STAFF', null, $cfSectionId, null);
            $sealAUser = $mkUser('p9_seala', 'SECTION_STAFF', $courtAId, $sealAId, null);
            $scrutAUser = $mkUser('p9_scruta', 'SECTION_STAFF', $courtAId, $scrutAId, null);
            $scrutT1User = $mkUser('p9_scrutt1', 'TABLE_STAFF', $courtAId, $scrutAId, $scrutTbl1Id);
            $scrutT2User = $mkUser('p9_scrutt2', 'TABLE_STAFF', $courtAId, $scrutAId, $scrutTbl2Id);
            $benchAUser = $mkUser('p9_bencha', 'SECTION_STAFF', $courtAId, $benchAId, null);
            $benchT1User = $mkUser('p9_bencht1', 'TABLE_STAFF', $courtAId, $benchAId, $benchTbl1Id);
            $sealBUser = $mkUser('p9_sealb', 'SECTION_STAFF', $courtBId, $sealBId, null);
            $scrutBUser = $mkUser('p9_scrutb', 'SECTION_STAFF', $courtBId, $scrutBId, null);
            $sealNbUser = $mkUser('p9_sealnb', 'SECTION_STAFF', $courtNoBenchId, $sealNbId, null);
            $scrutNbUser = $mkUser('p9_scrutnb', 'SECTION_STAFF', $courtNoBenchId, $scrutNbId, null);
            $caAUser = $mkUser('p9_caa', 'COURT_ADMIN', $courtAId, null, null);
            $saUser = $mkUser('p9_sa', 'SUPER_ADMIN', null, null, null);

            // Check dynamic workspace navigation for Scrutiny vs Sealing vs Bench Clerk
            $scrutNav = WorkspaceNav::sectionNav($scrutAUser['auth']);
            $scrutTblNav = WorkspaceNav::tableNav($scrutT1User['auth']);
            $benchNav = WorkspaceNav::sectionNav($benchAUser['auth']);
            $this->assertTrue(
                isset($scrutNav['Scrutiny & File Movement'])
                && isset($scrutTblNav['Scrutiny & File Movement'])
                && isset($benchNav['File Movement']),
                'P9-Nav-01: Dynamic section/table navigation detects SCRUTINY cleanly without leaking into other sections'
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

            $mkCaseAndBringToScrutiny = function (
                string $tempNo,
                int $cid,
                int $sealId,
                int $scrutId,
                ?int $scrutTblId,
                array $sealActor,
                array $scrutReceiver,
                string $title,
                bool $receiveAtScrutiny = true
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
                    ['document_type_id' => $dt1, 'document_title' => 'Plaint ' . $tempNo, 'page_count' => 10, 'bundle_order_index' => 1],
                    ['document_type_id' => $dt2, 'document_title' => 'Vakalat ' . $tempNo, 'page_count' => 2, 'bundle_order_index' => 2],
                ], '127.0.0.1');

                $caseId = (int) $reg['case_id'];
                $bundleId = (int) $reg['bundle_id'];
                $qr = QrCodeService::getCaseQrSummary($pdo, $cfSectionId, $caseId);
                $bundleTok = (string) $qr['bundle_qr']['qr_token'];
                $doc1Tok = (string) $qr['document_qrs'][0]['qr_token'];
                $doc1Id = (int) $qr['document_qrs'][0]['document_id'];
                $doc2Id = (int) $qr['document_qrs'][1]['document_id'];

                // CF -> Sealing -> Confirm Sealed -> Scrutiny
                MovementService::dispatchByQrToken($pdo, $cfUser['auth'], [
                    'qr_token'               => $bundleTok,
                    'destination_type'       => 'INTERNAL',
                    'destination_court_id'   => $cid,
                    'destination_section_id' => $sealId,
                ], '127.0.0.1');
                MovementService::acknowledgeReceiptByQrToken($pdo, $sealActor, ['qr_token' => $bundleTok], '127.0.0.1');
                SealingService::confirmBundleSealing($pdo, $sealActor, $bundleId, 'Sealed for Scrutiny', '127.0.0.1');
                MovementService::dispatchByQrToken($pdo, $sealActor, [
                    'qr_token'               => $bundleTok,
                    'destination_type'       => 'INTERNAL',
                    'destination_court_id'   => $cid,
                    'destination_section_id' => $scrutId,
                    'destination_table_id'   => $scrutTblId,
                ], '127.0.0.1');

                if ($receiveAtScrutiny) {
                    MovementService::acknowledgeReceiptByQrToken($pdo, $scrutReceiver, ['qr_token' => $bundleTok], '127.0.0.1');
                }

                return [
                    'case_id'    => $caseId,
                    'bundle_id'  => $bundleId,
                    'temp_no'    => $tempNo,
                    'bundle_tok' => $bundleTok,
                    'doc1_tok'   => $doc1Tok,
                    'doc1_id'    => $doc1Id,
                    'doc2_id'    => $doc2Id,
                ];
            };

            // Create core test cases
            $cInTransit = $mkCaseAndBringToScrutiny('P9-TMP-' . strtoupper($suffix) . '-00', $courtAId, $sealAId, $scrutAId, null, $sealAUser['auth'], $scrutAUser['auth'], 'In Transit Before Receipt ' . $suffix, false);
            $c1 = $mkCaseAndBringToScrutiny('P9-TMP-' . strtoupper($suffix) . '-01', $courtAId, $sealAId, $scrutAId, null, $sealAUser['auth'], $scrutAUser['auth'], 'Main Scrutiny Case ' . $suffix);
            $c2 = $mkCaseAndBringToScrutiny('P9-TMP-' . strtoupper($suffix) . '-02', $courtAId, $sealAId, $scrutAId, $scrutTbl1Id, $sealAUser['auth'], $scrutT1User['auth'], 'Table Scope Scrutiny Case ' . $suffix);
            $c3 = $mkCaseAndBringToScrutiny('P9-TMP-' . strtoupper($suffix) . '-03', $courtAId, $sealAId, $scrutAId, null, $sealAUser['auth'], $scrutAUser['auth'], 'Concurrent & XSS <script>alert(9)</script> ' . $suffix);
            $c4 = $mkCaseAndBringToScrutiny('P9-TMP-' . strtoupper($suffix) . '-04', $courtBId, $sealBId, $scrutBId, null, $sealBUser['auth'], $scrutBUser['auth'], 'Court B Scrutiny Case ' . $suffix);
            $c5 = $mkCaseAndBringToScrutiny('P9-TMP-' . strtoupper($suffix) . '-05', $courtAId, $sealAId, $scrutAId, null, $sealAUser['auth'], $scrutAUser['auth'], 'Race Perm No A ' . $suffix);
            $c6 = $mkCaseAndBringToScrutiny('P9-TMP-' . strtoupper($suffix) . '-06', $courtAId, $sealAId, $scrutAId, null, $sealAUser['auth'], $scrutAUser['auth'], 'Race Perm No B ' . $suffix);
            $cNb = $mkCaseAndBringToScrutiny('P9-TMP-' . strtoupper($suffix) . '-07', $courtNoBenchId, $sealNbId, $scrutNbId, null, $sealNbUser['auth'], $scrutNbUser['auth'], 'No Bench Section Case ' . $suffix);
            $cOther = $mkCaseAndBringToScrutiny('P9-TMP-' . strtoupper($suffix) . '-08', $courtAId, $sealAId, $scrutAId, null, $sealAUser['auth'], $scrutAUser['auth'], 'Other Destination Case ' . $suffix);

            // -----------------------------------------------------------------
            // 3. Pre-Receipt Rejections & Valid Receipt State
            // -----------------------------------------------------------------
            $this->assertTrue(
                $expectFail(fn () => ScrutinyService::getPendingScrutinyBundleDetails($pdo, $scrutAUser['auth'], $cInTransit['bundle_id']))
                && $expectFail(fn () => ScrutinyService::recordDiscrepancy($pdo, $scrutAUser['auth'], $cInTransit['bundle_id'], [
                    'discrepancy_category' => 'MISSING_DOCUMENT',
                    'discrepancy_remarks'  => 'Pre-receipt discrepancy attempt',
                ]))
                && $expectFail(fn () => ScrutinyService::verifyAndAssignPermanentNumber($pdo, $scrutAUser['auth'], $cInTransit['bundle_id'], [
                    'permanent_case_number' => 'OS/PREREC/' . $suffix,
                    'verified_document_ids' => [$cInTransit['doc1_id'], $cInTransit['doc2_id']],
                    'index_version_id'      => 1,
                ])),
                'P9-PreRec-01: Pre-receipt (IN_TRANSIT) bundle blocked from Pending Scrutiny, Discrepancy, and Verification'
            );

            $c1BundleRow = $pdo->query("SELECT * FROM case_bundles WHERE bundle_id = {$c1['bundle_id']}")->fetch();
            $c1CaseRow = $pdo->query("SELECT * FROM cases WHERE case_id = {$c1['case_id']}")->fetch();
            $pendingListA = ScrutinyService::listPendingScrutinyPaginated($pdo, $scrutAUser['auth'], $suffix, 1, 25);
            $pendingIdsA = array_map(static fn (array $r): int => (int) $r['bundle_id'], $pendingListA['rows']);
            $scrutStatsA = ScrutinyService::getScrutinyDashboardStats($pdo, $scrutAUser['auth']);

            $this->assertTrue(
                $c1BundleRow['scrutiny_status'] === 'PENDING_SCRUTINY'
                && (int) $c1BundleRow['current_section_id'] === $scrutAId
                && $c1CaseRow['case_status_code'] === 'PENDING_SCRUTINY'
                && $c1CaseRow['permanent_case_number'] === null
                && in_array($c1['bundle_id'], $pendingIdsA, true)
                && !in_array($cInTransit['bundle_id'], $pendingIdsA, true)
                && $scrutStatsA['pending_scrutiny_count'] >= 5,
                'P9-Rec-01: Scrutiny receipt sets PENDING_SCRUTINY, keeps permanent_case_number NULL, and populates scoped Pending Scrutiny & dashboard counts'
            );

            // -----------------------------------------------------------------
            // 4. Verify Detail Defaults (No Pre-Checked Documents) & RBAC Rejections
            // -----------------------------------------------------------------
            $detail1 = ScrutinyService::getPendingScrutinyBundleDetails($pdo, $scrutAUser['auth'], $c1['bundle_id'], false);
            $this->assertTrue(
                count($detail1['documents']) === 2
                && (int) ($detail1['active_index']['index_version_id'] ?? 0) > 0
                && ($detail1['scrutiny_status'] ?? '') === 'PENDING_SCRUTINY'
                && count($detail1['verification_attempts'] ?? []) === 0,
                'P9-Default-01: Verify Case loads registered documents cleanly without prior verification attempts'
            );

            $idxVer1 = (int) $detail1['active_index']['index_version_id'];
            $this->assertTrue(
                $expectFail(fn () => ScrutinyService::getPendingScrutinyBundleDetails($pdo, $scrutBUser['auth'], $c1['bundle_id']))
                && $expectFail(fn () => ScrutinyService::getPendingScrutinyBundleDetails($pdo, $sealAUser['auth'], $c1['bundle_id']))
                && $expectFail(fn () => ScrutinyService::getPendingScrutinyBundleDetails($pdo, $benchAUser['auth'], $c1['bundle_id']))
                && $expectFail(fn () => ScrutinyService::getPendingScrutinyBundleDetails($pdo, $cfUser['auth'], $c1['bundle_id']))
                && $expectFail(fn () => ScrutinyService::getPendingScrutinyBundleDetails($pdo, $caAUser['auth'], $c1['bundle_id']))
                && $expectFail(fn () => ScrutinyService::getPendingScrutinyBundleDetails($pdo, $saUser['auth'], $c1['bundle_id']))
                && $expectFail(fn () => ScrutinyService::getPendingScrutinyBundleDetails($pdo, $scrutAUser['auth'], 999999999))
                && $expectFail(fn () => ScrutinyService::verifyAndAssignPermanentNumber($pdo, $scrutBUser['auth'], $c1['bundle_id'], [
                    'permanent_case_number' => 'OS/BAD/' . $suffix,
                    'verified_document_ids' => [$c1['doc1_id'], $c1['doc2_id']],
                    'index_version_id'      => $idxVer1,
                ])),
                'P9-Auth-01: Wrong court, non-Scrutiny sections, Admins, and nonexistent bundle ID rejected'
            );

            // Table isolation on Case 2 (received at Desk 1)
            $detail2 = ScrutinyService::getPendingScrutinyBundleDetails($pdo, $scrutT1User['auth'], $c2['bundle_id'], false);
            $idxVer2 = (int) $detail2['active_index']['index_version_id'];
            $t2Rejected = $expectFail(fn () => ScrutinyService::getPendingScrutinyBundleDetails($pdo, $scrutT2User['auth'], $c2['bundle_id']))
                && $expectFail(fn () => ScrutinyService::verifyAndAssignPermanentNumber($pdo, $scrutT2User['auth'], $c2['bundle_id'], [
                    'permanent_case_number' => 'OS/T2BAD/' . $suffix,
                    'verified_document_ids' => [$c2['doc1_id'], $c2['doc2_id']],
                    'index_version_id'      => $idxVer2,
                ]));
            $t1Pending = ScrutinyService::listPendingScrutinyPaginated($pdo, $scrutT1User['auth'], $suffix, 1, 20);
            $t1Ids = array_map(static fn (array $r): int => (int) $r['bundle_id'], $t1Pending['rows']);
            $this->assertTrue(
                $t2Rejected && in_array($c2['bundle_id'], $t1Ids, true),
                'P9-Table-01: Desk 2 rejected from Desk 1 Case 2 while Desk 1 sees Case 2 in its table-scoped Pending Scrutiny'
            );

            // -----------------------------------------------------------------
            // 5. Validation Failures (Empty Number, Incomplete Check, Stale Index, Tampered Doc ID)
            // -----------------------------------------------------------------
            $emptyNoRejected = $expectFail(fn () => ScrutinyService::verifyAndAssignPermanentNumber($pdo, $scrutAUser['auth'], $c1['bundle_id'], [
                'permanent_case_number' => '   ',
                'verified_document_ids' => [$c1['doc1_id'], $c1['doc2_id']],
                'index_version_id'      => $idxVer1,
            ], '127.0.0.1'));
            $incompleteDocsRejected = $expectFail(fn () => ScrutinyService::verifyAndAssignPermanentNumber($pdo, $scrutAUser['auth'], $c1['bundle_id'], [
                'permanent_case_number' => 'OS/PART/' . $suffix,
                'verified_document_ids' => [$c1['doc1_id']], // Missing doc2_id!
                'index_version_id'      => $idxVer1,
            ], '127.0.0.1'));
            $staleIndexRejected = $expectFail(fn () => ScrutinyService::verifyAndAssignPermanentNumber($pdo, $scrutAUser['auth'], $c1['bundle_id'], [
                'permanent_case_number' => 'OS/STALE/' . $suffix,
                'verified_document_ids' => [$c1['doc1_id'], $c1['doc2_id']],
                'index_version_id'      => $idxVer1 + 999,
            ], '127.0.0.1'));
            $tamperedDocRejected = $expectFail(fn () => ScrutinyService::verifyAndAssignPermanentNumber($pdo, $scrutAUser['auth'], $c1['bundle_id'], [
                'permanent_case_number' => 'OS/TAMP/' . $suffix,
                'verified_document_ids' => [$c1['doc1_id'], $c1['doc2_id'], $c3['doc1_id']],
                'index_version_id'      => $idxVer1,
            ], '127.0.0.1'));

            $this->assertTrue(
                $emptyNoRejected && $incompleteDocsRejected && $staleIndexRejected && $tamperedDocRejected,
                'P9-Valid-01: Empty number, unchecked documents, stale index version, and cross-case document tampering rejected'
            );

            // -----------------------------------------------------------------
            // 6. Unverified Dispatch Blocking (QR Scan, Internal Dispatch, Other Destination)
            // -----------------------------------------------------------------
            $this->assertTrue(
                $expectFail(fn () => QrScannerService::resolveScannedQr($pdo, $scrutAUser['auth'], $c1['bundle_tok'], 'dispatch', '127.0.0.1'))
                && $expectFail(fn () => MovementService::dispatchByQrToken($pdo, $scrutAUser['auth'], [
                    'qr_token'               => $c1['bundle_tok'],
                    'destination_type'       => 'INTERNAL',
                    'destination_court_id'   => $courtAId,
                    'destination_section_id' => $benchAId,
                ], '127.0.0.1'))
                && $expectFail(fn () => MovementService::dispatchByQrToken($pdo, $scrutAUser['auth'], [
                    'qr_token'               => $c1['bundle_tok'],
                    'destination_type'       => 'OTHER',
                    'other_destination_text' => 'External Bypass Attempt',
                ], '127.0.0.1')),
                'P9-Guard-01: Unverified bundle blocked from QR dispatch scan, Bench Clerk dispatch, and Other destination dispatch'
            );

            // -----------------------------------------------------------------
            // 7. Discrepancy Recording, Open-Discrepancy Blocking, & Resolution
            // -----------------------------------------------------------------
            $discRes = ScrutinyService::recordDiscrepancy($pdo, $scrutAUser['auth'], $c1['bundle_id'], [
                'discrepancy_category' => 'MISSING_DOCUMENT',
                'document_id'          => $c1['doc2_id'],
                'discrepancy_remarks'  => 'Original Vakalat page 2 missing on physical inspection',
            ], '127.0.0.1');
            $c1AfterDisc = $pdo->query("SELECT scrutiny_status FROM case_bundles WHERE bundle_id = {$c1['bundle_id']}")->fetch();
            $blockedWhileOpen = $expectFail(fn () => ScrutinyService::verifyAndAssignPermanentNumber($pdo, $scrutAUser['auth'], $c1['bundle_id'], [
                'permanent_case_number' => 'OS/DISC/' . $suffix,
                'verified_document_ids' => [$c1['doc1_id'], $c1['doc2_id']],
                'index_version_id'      => $idxVer1,
            ], '127.0.0.1'));
            $blockedDispOpen = $expectFail(fn () => MovementService::dispatchByQrToken($pdo, $scrutAUser['auth'], [
                'qr_token'               => $c1['bundle_tok'],
                'destination_type'       => 'INTERNAL',
                'destination_court_id'   => $courtAId,
                'destination_section_id' => $benchAId,
            ], '127.0.0.1'));

            $this->assertTrue(
                !empty($discRes['discrepancy_id'])
                && $c1AfterDisc['scrutiny_status'] === 'DISCREPANCY_RECORDED'
                && $blockedWhileOpen
                && $blockedDispOpen,
                'P9-Disc-01: Open discrepancy sets DISCREPANCY_RECORDED and blocks permanent numbering & dispatch'
            );

            ScrutinyService::resolveDiscrepancy($pdo, $scrutAUser['auth'], $c1['bundle_id'], (int) $discRes['discrepancy_id'], 'Missing page recovered and physically matched', '127.0.0.1');
            $c1AfterResolve = $pdo->query("SELECT scrutiny_status FROM case_bundles WHERE bundle_id = {$c1['bundle_id']}")->fetch();
            $discRow = $pdo->query("SELECT resolution_status, resolution_notes FROM scrutiny_discrepancies WHERE discrepancy_id = {$discRes['discrepancy_id']}")->fetch();
            $this->assertTrue(
                $c1AfterResolve['scrutiny_status'] === 'PENDING_SCRUTINY'
                && $discRow['resolution_status'] === 'RESOLVED'
                && !empty($discRow['resolution_notes']),
                'P9-Disc-02: Discrepancy resolution restores PENDING_SCRUTINY and unlocks verification'
            );

            // -----------------------------------------------------------------
            // 8. Atomic Verification, Permanent Numbering & Immutable Scrutiny Records
            // -----------------------------------------------------------------
            $permNo1 = 'OS/' . strtoupper($suffix) . '/001';
            $verified1 = ScrutinyService::verifyAndAssignPermanentNumber($pdo, $scrutAUser['auth'], $c1['bundle_id'], [
                'permanent_case_number' => $permNo1,
                'verified_document_ids' => [$c1['doc1_id'], $c1['doc2_id']],
                'scrutiny_remarks'      => 'All documents physically checked <script>alert(9)</script>',
                'index_version_id'      => $idxVer1,
            ], '127.0.0.1');

            $c1CasePost = $pdo->query("SELECT permanent_case_number, temporary_case_number, permanent_number_year, case_status_code, verified_by_staff_id, verified_at FROM cases WHERE case_id = {$c1['case_id']}")->fetch();
            $c1BundlePost = $pdo->query("SELECT scrutiny_status, latest_scrutiny_record_id, current_movement_status, current_section_id FROM case_bundles WHERE bundle_id = {$c1['bundle_id']}")->fetch();
            $docVerCnt = (int) $pdo->query("SELECT COUNT(*) FROM scrutiny_document_verifications WHERE scrutiny_record_id = {$verified1['scrutiny_record_id']} AND is_physically_verified = TRUE")->fetchColumn();

            $this->assertTrue(
                $c1CasePost['permanent_case_number'] === $permNo1
                && $c1CasePost['temporary_case_number'] === $c1['temp_no']
                && $c1CasePost['case_status_code'] === 'ACTIVE_PENDING'
                && (int) $c1CasePost['verified_by_staff_id'] === (int) $scrutAUser['auth']['staff_id']
                && !empty($c1CasePost['verified_at'])
                && $c1BundlePost['scrutiny_status'] === 'VERIFIED'
                && (int) $c1BundlePost['latest_scrutiny_record_id'] === (int) $verified1['scrutiny_record_id']
                && $c1BundlePost['current_movement_status'] === 'RECEIVED'
                && (int) $c1BundlePost['current_section_id'] === $scrutAId
                && $docVerCnt === 2,
                'P9-Verify-01: Atomic verification creates scrutiny record, 2 doc verification rows, updates permanent number, preserves temp number & custody'
            );

            // Immutability triggers on scrutiny_records, scrutiny_document_verifications, scrutiny_discrepancies
            $this->assertTrue(
                $expectFail(fn () => $pdo->exec("UPDATE scrutiny_records SET scrutiny_remarks = 'Tamper' WHERE scrutiny_record_id = {$verified1['scrutiny_record_id']}"))
                && $expectFail(fn () => $pdo->exec("DELETE FROM scrutiny_records WHERE scrutiny_record_id = {$verified1['scrutiny_record_id']}"))
                && $expectFail(fn () => $pdo->exec("DELETE FROM scrutiny_document_verifications WHERE scrutiny_record_id = {$verified1['scrutiny_record_id']}"))
                && $expectFail(fn () => $pdo->exec("DELETE FROM scrutiny_discrepancies WHERE discrepancy_id = {$discRes['discrepancy_id']}")),
                'P9-DB-01: Immutable DB triggers prevent UPDATE/DELETE on scrutiny history & DELETE on discrepancies'
            );

            // Duplicate permanent case number in same court rejected (exact + case-insensitive), allowed in Court B!
            $iv4 = (int) $pdo->query("SELECT index_version_id FROM document_index_versions WHERE bundle_id = {$c4['bundle_id']} AND is_current = TRUE LIMIT 1")->fetchColumn();
            $iv5 = (int) $pdo->query("SELECT index_version_id FROM document_index_versions WHERE bundle_id = {$c5['bundle_id']} AND is_current = TRUE LIMIT 1")->fetchColumn();
            $dupSameCourtExact = $expectFail(fn () => ScrutinyService::verifyAndAssignPermanentNumber($pdo, $scrutAUser['auth'], $c5['bundle_id'], [
                'permanent_case_number' => $permNo1,
                'verified_document_ids' => [$c5['doc1_id'], $c5['doc2_id']],
                'index_version_id'      => $iv5,
            ], '127.0.0.1'));
            $dupSameCourtCi = $expectFail(fn () => ScrutinyService::verifyAndAssignPermanentNumber($pdo, $scrutAUser['auth'], $c5['bundle_id'], [
                'permanent_case_number' => strtolower($permNo1),
                'verified_document_ids' => [$c5['doc1_id'], $c5['doc2_id']],
                'index_version_id'      => $iv5,
            ], '127.0.0.1'));
            $verifiedCourtB = ScrutinyService::verifyAndAssignPermanentNumber($pdo, $scrutBUser['auth'], $c4['bundle_id'], [
                'permanent_case_number' => $permNo1,
                'verified_document_ids' => [$c4['doc1_id'], $c4['doc2_id']],
                'index_version_id'      => $iv4,
            ], '127.0.0.1');
            $this->assertTrue(
                $dupSameCourtExact && $dupSameCourtCi && $verifiedCourtB['permanent_case_number'] === $permNo1,
                'P9-PermUnique-01: Duplicate permanent case number rejected case-insensitively in Court A, allowed in Court B'
            );

            // Already-numbered case rejected cleanly (re-verification / renumbering blocked)
            $this->assertTrue(
                $expectFail(fn () => ScrutinyService::verifyAndAssignPermanentNumber($pdo, $scrutAUser['auth'], $c1['bundle_id'], [
                    'permanent_case_number' => 'OS/' . strtoupper($suffix) . '/NEW1',
                    'verified_document_ids' => [$c1['doc1_id'], $c1['doc2_id']],
                    'index_version_id'      => $idxVer1,
                ], '127.0.0.1')),
                'P9-Dup-01: Re-numbering / duplicate verification on already-numbered Case 1 rejected'
            );

            // -----------------------------------------------------------------
            // 9. Concurrent Verification & Concurrent Permanent Number Collision Races
            // -----------------------------------------------------------------
            $iv3 = (int) $pdo->query("SELECT index_version_id FROM document_index_versions WHERE bundle_id = {$c3['bundle_id']} AND is_current = TRUE LIMIT 1")->fetchColumn();
            $iv6 = (int) $pdo->query("SELECT index_version_id FROM document_index_versions WHERE bundle_id = {$c6['bundle_id']} AND is_current = TRUE LIMIT 1")->fetchColumn();
            $saf = tempnam(sys_get_temp_dir(), 'jt_p9_auth_');
            $r1 = tempnam(sys_get_temp_dir(), 'jt_p9_r1_');
            $r2 = tempnam(sys_get_temp_dir(), 'jt_p9_r2_');
            $goFile = tempnam(sys_get_temp_dir(), 'jt_p9_go_');
            $worker = tempnam(sys_get_temp_dir(), 'jt_p9_wk_') . '.php';
            @unlink($r1); @unlink($r2); @unlink($goFile);
            file_put_contents($saf, json_encode($scrutAUser['auth']));
            file_put_contents($worker, <<<'PHP'
<?php
[$root, $bidStr, $permNo, $docIdsCsv, $ivStr, $af, $rf, $gf] = array_slice($argv, 1);
require_once $root . '/vendor/autoload.php';
require_once $root . '/includes/bootstrap.php';
require_once $root . '/includes/auth/SessionManager.php';
require_once $root . '/includes/validation/Validator.php';
require_once $root . '/includes/services/AuditService.php';
require_once $root . '/includes/auth/AuthService.php';
require_once $root . '/includes/services/DocumentIndexService.php';
require_once $root . '/includes/services/ScrutinyService.php';
$pdo = JudicialTrackDatabase::connect('test', $root);
$auth = json_decode((string) file_get_contents($af), true);
$docIds = array_map('intval', explode(',', $docIdsCsv));
file_put_contents($rf, '1');
$dl = microtime(true) + 5.0;
while (!file_exists($gf) && microtime(true) < $dl) { usleep(5000); }
try {
    $res = ScrutinyService::verifyAndAssignPermanentNumber($pdo, $auth, (int) $bidStr, [
        'permanent_case_number' => $permNo,
        'verified_document_ids' => $docIds,
        'index_version_id'      => (int) $ivStr,
        'scrutiny_remarks'      => 'Concurrent verification worker',
    ], '127.0.0.1');
    echo 'OK:' . $res['scrutiny_record_id'];
} catch (Throwable $e) {
    echo 'ERR:' . $e->getMessage();
}
PHP);

            // Scenario A: Same bundle Case 3 raced concurrently
            $p1 = $p2 = [];
            $w1 = proc_open([PHP_BINARY, $worker, $this->root, (string) $c3['bundle_id'], 'OS/' . strtoupper($suffix) . '/C3A', $c3['doc1_id'] . ',' . $c3['doc2_id'], (string) $iv3, $saf, $r1, $goFile], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $p1);
            $w2 = proc_open([PHP_BINARY, $worker, $this->root, (string) $c3['bundle_id'], 'OS/' . strtoupper($suffix) . '/C3B', $c3['doc1_id'] . ',' . $c3['doc2_id'], (string) $iv3, $saf, $r2, $goFile], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $p2);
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

            $c3ScrutCnt = (int) $pdo->query("SELECT COUNT(*) FROM scrutiny_records WHERE bundle_id = {$c3['bundle_id']} AND verification_result = 'VERIFIED'")->fetchColumn();
            $this->assertTrue(
                $c3ScrutCnt === 1 && ((str_starts_with($o1, 'OK:') && str_starts_with($o2, 'ERR:')) || (str_starts_with($o2, 'OK:') && str_starts_with($o1, 'ERR:'))),
                'P9-Conc-01: Concurrent verification race on Case 3 allows exactly 1 winner and rejects competitor',
                "cnt=$c3ScrutCnt o1=$o1 o2=$o2"
            );

            // Scenario B: Two different Court A cases (C5 & C6) racing concurrently for the SAME permanent case number
            @unlink($r1); @unlink($r2); @unlink($goFile);
            $racePermNo = 'OS/' . strtoupper($suffix) . '/RACE99';
            $q1 = $q2 = [];
            $wq1 = proc_open([PHP_BINARY, $worker, $this->root, (string) $c5['bundle_id'], $racePermNo, $c5['doc1_id'] . ',' . $c5['doc2_id'], (string) $iv5, $saf, $r1, $goFile], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $q1);
            $wq2 = proc_open([PHP_BINARY, $worker, $this->root, (string) $c6['bundle_id'], $racePermNo, $c6['doc1_id'] . ',' . $c6['doc2_id'], (string) $iv6, $saf, $r2, $goFile], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $q2);
            $dl = microtime(true) + 5.0;
            while ((!file_exists($r1) || !file_exists($r2)) && microtime(true) < $dl) { usleep(10000); }
            file_put_contents($goFile, 'go');
            $qo1 = stream_get_contents($q1[1]);
            $qo2 = stream_get_contents($q2[1]);
            foreach ([$q1, $q2] as $ps) {
                foreach ($ps as $pp) {
                    if (is_resource($pp)) {
                        fclose($pp);
                    }
                }
            }
            proc_close($wq1);
            proc_close($wq2);
            @unlink($goFile); @unlink($r1); @unlink($r2); @unlink($saf); @unlink($worker);

            $raceWinnerCnt = (int) $pdo->query("SELECT COUNT(*) FROM cases WHERE original_court_id = $courtAId AND LOWER(permanent_case_number) = LOWER('$racePermNo')")->fetchColumn();
            $this->assertTrue(
                $raceWinnerCnt === 1 && ((str_starts_with($qo1, 'OK:') && str_starts_with($qo2, 'ERR:')) || (str_starts_with($qo2, 'OK:') && str_starts_with($qo1, 'ERR:'))),
                'P9-Conc-02: Concurrent duplicate permanent number assignment across Case 5 & Case 6 grants number to exactly 1 case',
                "cnt=$raceWinnerCnt o1=$qo1 o2=$qo2"
            );

            // -----------------------------------------------------------------
            // 10. Verified Bundle Dispatch Rules, Missing Bench Clerk, Other & Bench Clerk Receipt
            // -----------------------------------------------------------------
            // Verify Desk 1 Case 2 and No-Bench Case Nb and Other Case
            $ivNb = (int) $pdo->query("SELECT index_version_id FROM document_index_versions WHERE bundle_id = {$cNb['bundle_id']} AND is_current = TRUE LIMIT 1")->fetchColumn();
            $ivOther = (int) $pdo->query("SELECT index_version_id FROM document_index_versions WHERE bundle_id = {$cOther['bundle_id']} AND is_current = TRUE LIMIT 1")->fetchColumn();
            ScrutinyService::verifyAndAssignPermanentNumber($pdo, $scrutT1User['auth'], $c2['bundle_id'], [
                'permanent_case_number' => 'OS/' . strtoupper($suffix) . '/002',
                'verified_document_ids' => [$c2['doc1_id'], $c2['doc2_id']],
                'index_version_id'      => $idxVer2,
            ], '127.0.0.1');
            ScrutinyService::verifyAndAssignPermanentNumber($pdo, $scrutNbUser['auth'], $cNb['bundle_id'], [
                'permanent_case_number' => 'OS/' . strtoupper($suffix) . '/007',
                'verified_document_ids' => [$cNb['doc1_id'], $cNb['doc2_id']],
                'index_version_id'      => $ivNb,
            ], '127.0.0.1');
            ScrutinyService::verifyAndAssignPermanentNumber($pdo, $scrutAUser['auth'], $cOther['bundle_id'], [
                'permanent_case_number' => 'OS/' . strtoupper($suffix) . '/008',
                'verified_document_ids' => [$cOther['doc1_id'], $cOther['doc2_id']],
                'index_version_id'      => $ivOther,
            ], '127.0.0.1');

            $resolvedVerified = QrScannerService::resolveScannedQr($pdo, $scrutAUser['auth'], $c1['bundle_tok'], 'dispatch', '127.0.0.1');
            $destOpts1 = $resolvedVerified['destination_options'] ?? [];
            $resolvedNb = QrScannerService::resolveScannedQr($pdo, $scrutNbUser['auth'], $cNb['bundle_tok'], 'dispatch', '127.0.0.1');

            $this->assertTrue(
                ($destOpts1['internal_allowed'] ?? false) === true
                && (int) ($destOpts1['prefill_court_id'] ?? 0) === $courtAId
                && (int) ($destOpts1['prefill_section_id'] ?? 0) === $benchAId
                && ($resolvedVerified['item']['scrutiny_status'] ?? '') === 'VERIFIED'
                && ($resolvedNb['destination_options']['internal_allowed'] ?? true) === false
                && str_contains((string) ($resolvedNb['destination_options']['internal_blocked_reason'] ?? ''), 'No active Bench Clerk Section is configured'),
                'P9-Disp-01: Verified scan prefills same-court Bench Clerk and blocks missing Bench Clerk court with clear notice',
                'ia1=' . var_export($destOpts1['internal_allowed'] ?? null, true)
                . ' pc=' . ($destOpts1['prefill_court_id'] ?? 'null')
                . ' ps=' . ($destOpts1['prefill_section_id'] ?? 'null')
                . ' expB=' . $benchAId
                . ' ss=' . ($resolvedVerified['item']['scrutiny_status'] ?? 'null')
                . ' ianb=' . var_export($resolvedNb['destination_options']['internal_allowed'] ?? null, true)
                . ' msg=' . ($resolvedNb['destination_options']['internal_blocked_reason'] ?? 'null')
            );

            // Reject invalid normal dispatch targets (Copy, Steno, Sealing, Court B Scrutiny, Court B Bench)
            $this->assertTrue(
                $expectFail(fn () => MovementService::dispatchByQrToken($pdo, $scrutAUser['auth'], [
                    'qr_token'               => $c1['bundle_tok'],
                    'destination_type'       => 'INTERNAL',
                    'destination_court_id'   => $courtAId,
                    'destination_section_id' => $copyAId,
                ], '127.0.0.1'))
                && $expectFail(fn () => MovementService::dispatchByQrToken($pdo, $scrutAUser['auth'], [
                    'qr_token'               => $c1['bundle_tok'],
                    'destination_type'       => 'INTERNAL',
                    'destination_court_id'   => $courtAId,
                    'destination_section_id' => $stenoAId,
                ], '127.0.0.1'))
                && $expectFail(fn () => MovementService::dispatchByQrToken($pdo, $scrutAUser['auth'], [
                    'qr_token'               => $c1['bundle_tok'],
                    'destination_type'       => 'INTERNAL',
                    'destination_court_id'   => $courtBId,
                    'destination_section_id' => $benchBId,
                ], '127.0.0.1')),
                'P9-Disp-02: Scrutiny cannot dispatch normal route to Copy, Steno, or different-court Bench Clerk'
            );

            // Verified Other dispatch supports custom text and optional blank without touching org tables
            $courtsBefore = (int) $pdo->query('SELECT COUNT(*) FROM courts')->fetchColumn();
            $otherBlank = MovementService::dispatchByQrToken($pdo, $scrutNbUser['auth'], [
                'qr_token'               => $cNb['bundle_tok'],
                'destination_type'       => 'OTHER',
                'other_destination_text' => '',
            ], '127.0.0.1');
            $otherCustom = MovementService::dispatchByQrToken($pdo, $scrutAUser['auth'], [
                'qr_token'               => $cOther['bundle_tok'],
                'destination_type'       => 'OTHER',
                'other_destination_text' => 'Principal District Judge Perusal',
            ], '127.0.0.1');
            $this->assertTrue(
                $otherBlank['movement_status'] === 'DISPATCHED_EXTERNAL'
                && $otherBlank['sent_to'] === 'Other'
                && $otherCustom['sent_to'] === 'Other: Principal District Judge Perusal'
                && (int) $pdo->query('SELECT COUNT(*) FROM courts')->fetchColumn() === $courtsBefore,
                'P9-Other-01: Verified Other dispatch supports custom text or optional blank without mutating org units'
            );

            // Completed Scrutiny shows READY_FOR_DISPATCH -> dispatch Case 1 to Bench Clerk -> IN_TRANSIT -> Bench Clerk receives -> RECEIVED_BY_NEXT_SECTION
            $compReady = ScrutinyService::listCompletedScrutinyPaginated($pdo, $scrutAUser['auth'], $permNo1, 'READY_FOR_DISPATCH', 1, 5);
            $dispBench1 = MovementService::dispatchByQrToken($pdo, $scrutAUser['auth'], [
                'qr_token'               => $c1['bundle_tok'],
                'destination_type'       => 'INTERNAL',
                'destination_court_id'   => $courtAId,
                'destination_section_id' => $benchAId,
                'destination_table_id'   => $benchTbl1Id,
                'dispatch_remarks'       => 'Verified bundle dispatched to Bench Clerk',
            ], '127.0.0.1');
            $compTransit = ScrutinyService::listCompletedScrutinyPaginated($pdo, $scrutAUser['auth'], $permNo1, 'IN_TRANSIT', 1, 5);

            $recBench1 = MovementService::acknowledgeReceiptByQrToken($pdo, $benchT1User['auth'], ['qr_token' => $c1['bundle_tok']], '127.0.0.1');
            $compAfterRec = ScrutinyService::listCompletedScrutinyPaginated($pdo, $scrutAUser['auth'], $permNo1, 'RECEIVED_BY_NEXT_SECTION', 1, 5);

            $c1FinalBundle = $pdo->query("SELECT * FROM case_bundles WHERE bundle_id = {$c1['bundle_id']}")->fetch();
            $c1FinalCase = $pdo->query("SELECT * FROM cases WHERE case_id = {$c1['case_id']}")->fetch();
            $c1FinalDocs = $pdo->query("SELECT * FROM documents WHERE bundle_id = {$c1['bundle_id']}")->fetchAll();
            $qrPost = QrCodeService::getCaseQrSummary($pdo, $cfSectionId, $c1['case_id']);

            $auditStmt = $pdo->query(
                "SELECT action_type FROM audit_logs
                 WHERE action_type IN (
                    'DOCUMENT_DISCREPANCY_RECORDED',
                    'SCRUTINY_DISCREPANCY_RESOLVED',
                    'SCRUTINY_VERIFICATION_COMPLETED',
                    'PERMANENT_CASE_NUMBER_ASSIGNED',
                    'INCOMPLETE_SCRUTINY_DISPATCH_REJECTED',
                    'UNAUTHORISED_SCRUTINY_DENIED',
                    'DUPLICATE_NUMBER_ASSIGNMENT_REJECTED'
                 ) AND occurred_at >= NOW() - INTERVAL '5 minutes'"
            );
            $auditActions = array_unique($auditStmt->fetchAll(PDO::FETCH_COLUMN));

            $this->assertTrue(
                ($compReady['rows'][0]['readiness_code'] ?? '') === 'READY_FOR_DISPATCH'
                && $dispBench1['movement_status'] === 'IN_TRANSIT'
                && ($compTransit['rows'][0]['readiness_code'] ?? '') === 'IN_TRANSIT'
                && $recBench1['movement_status'] === 'RECEIVED'
                && $recBench1['permanent_case_number'] === $permNo1
                && $recBench1['temporary_case_number'] === $c1['temp_no']
                && ($compAfterRec['rows'][0]['readiness_code'] ?? '') === 'RECEIVED_BY_NEXT_SECTION'
                && (int) $c1FinalBundle['current_section_id'] === $benchAId
                && (int) $c1FinalBundle['current_table_id'] === $benchTbl1Id
                && $c1FinalBundle['scrutiny_status'] === 'VERIFIED'
                && $c1FinalCase['permanent_case_number'] === $permNo1
                && $c1FinalCase['temporary_case_number'] === $c1['temp_no']
                && (int) $c1FinalDocs[0]['current_section_id'] === $benchAId
                && (string) $qrPost['bundle_qr']['qr_token'] === $c1['bundle_tok']
                && count($auditActions) === 7,
                'P9-Bench-01: Verified dispatch & Bench Clerk QR receipt update custody/docs, preserve perm/temp numbers & QRs, and log all 7 audit actions',
                'audits=' . implode(',', $auditActions)
            );

            // Simulate subsequent custody movement (e.g. Bench Clerk -> Copy -> Return, or transfer check):
            // permanent_case_number & VERIFIED scrutiny_status stay immutable and never re-enter Pending Scrutiny!
            MovementService::dispatchByQrToken($pdo, $benchT1User['auth'], [
                'qr_token'               => $c1['bundle_tok'],
                'destination_type'       => 'OTHER',
                'other_destination_text' => 'Future Inter-Court / Bench Forward Check',
            ], '127.0.0.1');
            $c1AfterReturnBundle = $pdo->query("SELECT scrutiny_status, latest_scrutiny_record_id FROM case_bundles WHERE bundle_id = {$c1['bundle_id']}")->fetch();
            $c1AfterReturnCase = $pdo->query("SELECT permanent_case_number, temporary_case_number FROM cases WHERE case_id = {$c1['case_id']}")->fetch();
            $pendingScrutA = ScrutinyService::listPendingScrutinyPaginated($pdo, $scrutAUser['auth'], $permNo1, 1, 10);
            $pendingScrutB = ScrutinyService::listPendingScrutinyPaginated($pdo, $scrutBUser['auth'], $permNo1, 1, 10);

            $this->assertTrue(
                $c1AfterReturnBundle['scrutiny_status'] === 'VERIFIED'
                && !empty($c1AfterReturnBundle['latest_scrutiny_record_id'])
                && $c1AfterReturnCase['permanent_case_number'] === $permNo1
                && $c1AfterReturnCase['temporary_case_number'] === $c1['temp_no']
                && count($pendingScrutA['rows']) === 0
                && count($pendingScrutB['rows']) === 0
                && $expectFail(fn () => ScrutinyService::verifyAndAssignPermanentNumber($pdo, $scrutAUser['auth'], $c1['bundle_id'], [
                    'permanent_case_number' => 'OS/TRANSFER/NEW',
                    'verified_document_ids' => [$c1['doc1_id'], $c1['doc2_id']],
                    'index_version_id'      => $idxVer1,
                ], '127.0.0.1')),
                'P9-Transfer-01: Verified/numbered case retains permanent & temporary numbers and VERIFIED status on downstream dispatch and cannot be renumbered'
            );

            // Single-role + single-bundle constraints check
            $uqAssign = (int) $pdo->query("SELECT COUNT(*) FROM pg_indexes WHERE indexname = 'uq_user_assignments_one_active_per_user'")->fetchColumn();
            $uqBundle = (int) $pdo->query("SELECT COUNT(*) FROM pg_constraint WHERE conname = 'uq_case_bundles_one_bundle_per_case'")->fetchColumn();
            $this->assertTrue($uqAssign === 1 && $uqBundle === 1, 'P9-Inv-01: Single-role and single-bundle constraints remain enforced');

            // -----------------------------------------------------------------
            // 11. Live HTTP Server Tests (Port 8026, Profile: test)
            // -----------------------------------------------------------------
            $port = 8026;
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

            $unauthPending = $this->httpRequest('GET', $base . '/scrutiny/pending.php');
            $this->assertTrue(
                $unauthPending['status'] === 302 && str_contains($unauthPending['location'], '/login.php'),
                'P9-HTTP-01: Unauthenticated /scrutiny/pending.php redirects to /login.php'
            );

            $benchSess = $login($benchAUser['username']);
            $sealSess = $login($sealAUser['username']);
            $cfSess = $login($cfUser['username']);
            $this->assertTrue(
                $this->httpRequest('GET', $base . '/scrutiny/pending.php', null, $benchSess['cookie'])['status'] === 403
                && $this->httpRequest('GET', $base . '/scrutiny/pending.php', null, $sealSess['cookie'])['status'] === 403
                && $this->httpRequest('GET', $base . '/scrutiny/pending.php', null, $cfSess['cookie'])['status'] === 403,
                'P9-HTTP-02: Non-Scrutiny roles receive HTTP 403 on /scrutiny/pending.php'
            );

            $pendingRem = $pdo->query(
                "SELECT bundle_id FROM case_bundles WHERE bundle_id IN ({$c5['bundle_id']}, {$c6['bundle_id']}) AND scrutiny_status = 'PENDING_SCRUTINY' LIMIT 1"
            )->fetchColumn();
            $verTargetId = $pendingRem !== false ? (int) $pendingRem : (int) $c6['bundle_id'];

            $scrutSess = $login($scrutAUser['username']);
            $dashPage = $this->httpRequest('GET', $base . '/section/dashboard.php', null, $scrutSess['cookie']);
            $pendPage = $this->httpRequest('GET', $base . '/scrutiny/pending.php', null, $scrutSess['cookie']);
            $verPage = $this->httpRequest('GET', $base . '/scrutiny/verify.php?id=' . $verTargetId, null, $scrutSess['cookie']);
            $compPage = $this->httpRequest('GET', $base . '/scrutiny/completed.php', null, $scrutSess['cookie']);
            $viewPage = $this->httpRequest('GET', $base . '/scrutiny/view.php?id=' . $c1['bundle_id'], null, $scrutSess['cookie']);

            $this->assertTrue(
                $dashPage['status'] === 200 && str_contains($dashPage['body'], 'Pending Scrutiny') && str_contains($dashPage['body'], 'Completed Scrutiny')
                && $pendPage['status'] === 200 && str_contains($pendPage['body'], 'Verify Case')
                && $verPage['status'] === 200
                && !preg_match('/type="checkbox"[^>]*checked/i', $verPage['body'])
                && $compPage['status'] === 200 && str_contains($compPage['body'], $permNo1)
                && $viewPage['status'] === 200
                && str_contains($viewPage['body'], '&lt;script&gt;alert(9)&lt;/script&gt;')
                && !str_contains($viewPage['body'], '<script>alert(9)</script>'),
                'P9-HTTP-03: Scrutiny pages return 200, render unchecked document checkboxes, and escape XSS cleanly',
                'ds=' . $dashPage['status'] . ' ps=' . $pendPage['status'] . ' vs=' . $verPage['status']
                . ' cs=' . $compPage['status'] . ' vws=' . $viewPage['status']
                . ' xss=' . (str_contains($viewPage['body'], '&lt;script&gt;alert(9)&lt;/script&gt;') ? 'Y' : 'N')
            );

            $scrutT1Sess = $login($scrutT1User['username']);
            $tblDash = $this->httpRequest('GET', $base . '/table/dashboard.php', null, $scrutT1Sess['cookie']);
            $tblComp = $this->httpRequest('GET', $base . '/scrutiny/completed.php', null, $scrutT1Sess['cookie']);
            $this->assertTrue(
                $tblDash['status'] === 200 && str_contains($tblDash['body'], 'Pending Scrutiny')
                && $tblComp['status'] === 200 && str_contains($tblComp['body'], 'OS/' . strtoupper($suffix) . '/002'),
                'P9-HTTP-04: Table-scoped Scrutiny Staff sees Scrutiny work table dashboard and verified items'
            );

            $badCsrf = $this->httpRequest('POST', $base . '/scrutiny/verify.php', [
                'csrf_token'            => 'invalid-csrf-token',
                'bundle_id'             => $c6['bundle_id'],
                'action'                => 'verify_and_assign',
                'permanent_case_number' => 'OS/CSRF/' . $suffix,
            ], $scrutSess['cookie']);
            $this->assertTrue($badCsrf['status'] === 403, 'P9-HTTP-05: Invalid CSRF token rejected with HTTP 403 on /scrutiny/verify.php');

            // Live HTTP verification & PRG flow using whichever of c5 or c6 lost the concurrent permanent number race
            $pendingRem = $pdo->query(
                "SELECT bundle_id FROM case_bundles WHERE bundle_id IN ({$c5['bundle_id']}, {$c6['bundle_id']}) AND scrutiny_status = 'PENDING_SCRUTINY' LIMIT 1"
            )->fetchColumn();
            if ($pendingRem !== false) {
                $remBid = (int) $pendingRem;
                $remGet = $this->httpRequest('GET', $base . '/scrutiny/verify.php?id=' . $remBid, null, $scrutSess['cookie']);
                $csrf = $this->extractCsrf($remGet['body']);
                preg_match('/name="submission_token"\s+value="([^"]+)"/', $remGet['body'], $stm);
                preg_match('/name="index_version_id"\s+value="([^"]+)"/', $remGet['body'], $ivm);
                preg_match_all('/name="verified_document_ids\[\]"\s+value="(\d+)"/', $remGet['body'], $dids);
                $postPerm = 'OS/' . strtoupper($suffix) . '/HTTP99';
                $remPost = $this->httpRequest('POST', $base . '/scrutiny/verify.php', [
                    'csrf_token'               => $csrf,
                    'bundle_id'                => $remBid,
                    'submission_token'         => $stm[1] ?? '',
                    'index_version_id'         => $ivm[1] ?? '',
                    'action'                   => 'verify_and_assign',
                    'permanent_case_number'    => $postPerm,
                    'scrutiny_remarks'         => 'Verified live over HTTP',
                    'verified_document_ids[0]' => $dids[1][0] ?? '',
                    'verified_document_ids[1]' => $dids[1][1] ?? '',
                ], $scrutSess['cookie']);
                $afterComp = $this->httpRequest('GET', $base . $remPost['location'], null, $scrutSess['cookie']);
                $this->assertTrue(
                    $remPost['status'] === 302
                    && str_starts_with($remPost['location'], '/scrutiny/completed.php?verified=')
                    && $afterComp['status'] === 200
                    && str_contains($afterComp['body'], $postPerm),
                    'P9-HTTP-06: Live HTTP verification executes PRG redirect and displays newly assigned permanent number cleanly',
                    'status=' . $remPost['status'] . ' loc=' . $remPost['location']
                );
            } else {
                $this->fail('P9-HTTP-06: Live HTTP verification executes PRG redirect', 'No remaining pending bundle found');
            }
        } catch (Throwable $e) {
            $this->fail('Phase 09 Unexpected Exception', $e->getMessage());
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
            $parts = [];
            foreach ($postData as $k => $v) {
                if (str_contains((string) $k, '[')) {
                    $baseKey = preg_replace('/\[\d+\]$/', '[]', (string) $k);
                    $parts[] = rawurlencode((string) $baseKey) . '=' . rawurlencode((string) $v);
                } else {
                    $parts[] = rawurlencode((string) $k) . '=' . rawurlencode((string) $v);
                }
            }
            $content = implode('&', $parts);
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
    $runner = new Phase09ScrutinyTestRunner(dirname(__DIR__, 2));
    exit($runner->run());
}

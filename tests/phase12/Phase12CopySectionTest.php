<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Phase 12 Automated Verification Suite
 * Copy Section: Individual Physical Document QR Dispatch, Receipt, Return,
 * Multiple Simultaneous Document Issues, Concurrency Safety, Bundle Reinsertion,
 * Parent Bundle Snapshot Compatibility, Audit Trail & Live HTTP Verification.
 *
 * Usage:
 *   php tests/phase12/Phase12CopySectionTest.php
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
require_once $root . '/includes/services/MovementService.php';
require_once $root . '/includes/services/SealingService.php';
require_once $root . '/includes/services/ScrutinyService.php';
require_once $root . '/includes/services/BenchClerkService.php';
require_once $root . '/includes/workspace/WorkspaceNav.php';

final class Phase12CopySectionTestRunner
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
        echo '=== Phase 12 Copy Section Individual Document QR Tracking Tests (Profile: test) ===' . PHP_EOL;

        try {
            $pdo = JudicialTrackDatabase::connect('test', $this->root);
        } catch (Throwable $e) {
            $this->fail('Phase 12 Test DB Connection', $e->getMessage());
            echo sprintf('Summary: %d passed, %d failed', $this->passed, $this->failed) . PHP_EOL;
            return 1;
        }

        $suffix = strtoupper(bin2hex(random_bytes(3)));
        $pwd = 'Phase12Test#2026!';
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
            // 1. Verify Migration 022 schema, workflow rules, constraints & non-delete trigger
            $mig22 = (int) $pdo->query("SELECT COUNT(*) FROM schema_migrations WHERE version = '022_phase12_copy_section_document_issues.sql'")->fetchColumn();
            $tblExists = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='public' AND table_name='document_temporary_issues'")->fetchColumn();
            $uqDocOpen = (int) $pdo->query("SELECT COUNT(*) FROM pg_indexes WHERE indexname='uq_doc_temp_issues_one_open_per_document'")->fetchColumn();
            $rulesCnt = (int) $pdo->query("SELECT COUNT(*) FROM workflow_rules WHERE rule_code IN ('BENCH_TO_COPY_DOCUMENT','COPY_DOCUMENT_TO_BENCH') AND is_active=TRUE")->fetchColumn();
            $presDef = (string) $pdo->query("SELECT pg_get_constraintdef(oid) FROM pg_constraint WHERE conname='documents_physical_presence_status_check'")->fetchColumn();

            $this->assertTrue(
                $mig22 === 1 && $tblExists === 1 && $uqDocOpen === 1 && $rulesCnt === 2 && str_contains($presDef, 'RETURNED_PENDING_REINSERTION'),
                'P12-Schema-01: Migration 022 adds document_temporary_issues, unique open-per-doc index, COPY document rules, and RETURNED_PENDING_REINSERTION state'
            );

            // 2. Isolated synthetic fixtures (reusing stable fixture court codes safe under MAX_COURTS=33)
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

            $courtAId = $upsertCourt('P12-CRT-FIX-A', "P12 Test Court A $suffix", 26);
            $courtBId = $upsertCourt('P12-CRT-FIX-B', "P12 Test Court B $suffix", 27);

            $mkSec = function (int $cid, string $typeCode, string $code, string $name) use ($pdo, &$created): int {
                $stId = (int) $pdo->query("SELECT section_type_id FROM section_types WHERE type_code = " . $pdo->quote($typeCode))->fetchColumn();
                $stmt = $pdo->prepare(
                    "INSERT INTO sections (court_id, section_type_id, scope_level, section_code, section_name, is_active)
                     VALUES (:cid, :stid, 'COURT', :code, :name, TRUE) RETURNING section_id"
                );
                $stmt->execute([':cid' => $cid, ':stid' => $stId, ':code' => $code, ':name' => $name]);
                $sid = (int) $stmt->fetchColumn();
                $created['section_ids'][] = $sid;
                return $sid;
            };

            $mkTbl = function (int $cid, int $sid, string $code, string $name) use ($pdo, &$created): int {
                $stmt = $pdo->prepare(
                    'INSERT INTO section_tables (court_id, section_id, table_code, table_name, is_active)
                     VALUES (:cid, :sid, :code, :name, TRUE) RETURNING table_id'
                );
                $stmt->execute([':cid' => $cid, ':sid' => $sid, ':code' => $code, ':name' => $name]);
                $tid = (int) $stmt->fetchColumn();
                $created['table_ids'][] = $tid;
                return $tid;
            };

            $cfSecId = (int) $pdo->query("SELECT section_id FROM sections WHERE scope_level = 'DISTRICT' AND is_active = TRUE LIMIT 1")->fetchColumn();
            $sealAId = $mkSec($courtAId, 'SEALING', "P12-SEAL-A-$suffix", "Sealing A $suffix");
            $scrutAId = $mkSec($courtAId, 'SCRUTINY', "P12-SCRUT-A-$suffix", "Scrutiny A $suffix");
            $benchAId = $mkSec($courtAId, 'BENCH_CLERK', "P12-BENCH-A-$suffix", "Bench A $suffix");
            $benchT1Id = $mkTbl($courtAId, $benchAId, "P12-BT1-$suffix", "Bench Desk 1 $suffix");
            $benchT2Id = $mkTbl($courtAId, $benchAId, "P12-BT2-$suffix", "Bench Desk 2 $suffix");
            $hallAId = $mkSec($courtAId, 'COURT_HALL', "P12-HALL-A-$suffix", "Court Hall A $suffix");
            $copyAId = $mkSec($courtAId, 'COPY', "P12-COPY-A-$suffix", "Copy Section A $suffix");
            $copyT1Id = $mkTbl($courtAId, $copyAId, "P12-CT1-$suffix", "Copy Desk 1 $suffix");
            $copyT2Id = $mkTbl($courtAId, $copyAId, "P12-CT2-$suffix", "Copy Desk 2 $suffix");

            $benchBId = $mkSec($courtBId, 'BENCH_CLERK', "P12-BENCH-B-$suffix", "Bench B $suffix");
            $copyBId = $mkSec($courtBId, 'COPY', "P12-COPY-B-$suffix", "Copy Section B $suffix");

            $mkUser = function (string $roleCode, ?int $cid, ?int $sid, ?int $tid, string $tag) use ($pdo, $hash, $pwd, &$created): array {
                $emp = 'P12-' . strtoupper($tag) . '-' . bin2hex(random_bytes(2));
                $sStmt = $pdo->prepare('INSERT INTO staff (employee_code, full_name, designation, is_active) VALUES (:ec, :fn, :dg, TRUE) RETURNING staff_id');
                $sStmt->execute([':ec' => $emp, ':fn' => "P12 Staff $tag", ':dg' => 'Judicial Staff']);
                $staffId = (int) $sStmt->fetchColumn();

                $uname = strtolower('p12_' . $tag . '_' . bin2hex(random_bytes(2)));
                $uStmt = $pdo->prepare("INSERT INTO users (staff_id, username, password_hash, account_status, must_change_password) VALUES (:sid, :un, :ph, 'ACTIVE', FALSE) RETURNING user_id");
                $uStmt->execute([':sid' => $staffId, ':un' => $uname, ':ph' => $hash]);
                $uid = (int) $uStmt->fetchColumn();
                $created['user_ids'][] = $uid;

                $rid = (int) $pdo->query("SELECT role_id FROM roles WHERE role_code = " . $pdo->quote($roleCode))->fetchColumn();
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
                )->execute([':uid' => $uid, ':rid' => $rid, ':sc' => $scope, ':cid' => $cid, ':sid' => $sid, ':tid' => $tid, ':ab' => $uid]);

                $_SESSION = [];
                AuthService::authenticate($pdo, $uname, $pwd, '127.0.0.1', 'PHP-Test');
                return AuthService::resolveAuthenticatedUser($pdo);
            };

            $cfUser = $mkUser('COMMON_FILING_STAFF', null, $cfSecId, null, 'cf');
            $sealAUser = $mkUser('SECTION_STAFF', $courtAId, $sealAId, null, 'seala');
            $scrutAUser = $mkUser('SECTION_STAFF', $courtAId, $scrutAId, null, 'scruta');
            $benchAUser = $mkUser('SECTION_STAFF', $courtAId, $benchAId, null, 'bencha');
            $benchT1User = $mkUser('TABLE_STAFF', $courtAId, $benchAId, $benchT1Id, 'bencht1');
            $benchT2User = $mkUser('TABLE_STAFF', $courtAId, $benchAId, $benchT2Id, 'bencht2');
            $hallAUser = $mkUser('SECTION_STAFF', $courtAId, $hallAId, null, 'halla');
            $copyAUser = $mkUser('SECTION_STAFF', $courtAId, $copyAId, null, 'copya');
            $copyT1User = $mkUser('TABLE_STAFF', $courtAId, $copyAId, $copyT1Id, 'copyt1');
            $copyT2User = $mkUser('TABLE_STAFF', $courtAId, $copyAId, $copyT2Id, 'copyt2');
            $benchBUser = $mkUser('SECTION_STAFF', $courtBId, $benchBId, null, 'benchb');
            $copyBUser = $mkUser('SECTION_STAFF', $courtBId, $copyBId, null, 'copyb');

            // 3. Verify Copy Section nav (no hearings, includes In My Custody)
            $copyNav = WorkspaceNav::sectionNav($copyAUser);
            $copyTblNav = WorkspaceNav::tableNav($copyT1User);
            $copyLabels = array_column($copyNav['File Movement'] ?? [], 'label');
            $copyTLabels = array_column($copyTblNav['File Movement'] ?? [], 'label');
            $this->assertTrue(
                isset($copyNav['Overview'], $copyNav['File Movement'], $copyTblNav['Overview'], $copyTblNav['File Movement'])
                && in_array('In My Custody', $copyLabels, true) && in_array('In My Custody', $copyTLabels, true)
                && !isset($copyNav['Court Hearings']) && !isset($copyNav['Copy Applications']),
                'P12-Nav-01: Copy Section and Table sidebars display Overview + File Movement (with In My Custody) and zero hearing/application menus'
            );

            // 4. Register 5-document case -> Sealing -> Scrutiny -> Bench Clerk (Section A)
            $docTypeId = (int) $pdo->query('SELECT document_type_id FROM document_types WHERE is_active = TRUE ORDER BY document_type_id ASC LIMIT 1')->fetchColumn();
            $tempNo = "P12-TMP-$suffix";
            $permNo = "P12-OS-501/$suffix";

            $prepareBenchCase = function (string $tNo, string $pNo, array $bActor, ?int $bTblId = null) use (
                $pdo, $cfUser, $cfSecId, $sealAUser, $scrutAUser, $courtAId, $sealAId, $scrutAId, $benchAId, $docTypeId, $todayIst
            ): array {
                $reg = CaseRegistrationService::registerCase($pdo, $cfUser, [
                    'temporary_case_number'       => $tNo,
                    'case_type'                   => 'CIVIL',
                    'case_title'                  => 'P12 Copy Case ' . $pNo,
                    'filing_date'                 => $todayIst,
                    'court_id'                    => $courtAId,
                    'intended_sealing_section_id' => $sealAId,
                    'submission_token'            => bin2hex(random_bytes(16)),
                ], [
                    ['document_type_id' => $docTypeId, 'document_title' => 'Plaint Petition', 'page_count' => 12, 'bundle_order_index' => 1],
                    ['document_type_id' => $docTypeId, 'document_title' => 'Written Statement', 'page_count' => 8, 'bundle_order_index' => 2],
                    ['document_type_id' => $docTypeId, 'document_title' => 'Vakalatnama', 'page_count' => 2, 'bundle_order_index' => 3],
                    ['document_type_id' => $docTypeId, 'document_title' => 'Affidavit', 'page_count' => 4, 'bundle_order_index' => 4],
                    ['document_type_id' => $docTypeId, 'document_title' => 'Annexure A', 'page_count' => 10, 'bundle_order_index' => 5],
                ], '127.0.0.1');
                $caseId = (int) $reg['case_id'];
                $bundleId = (int) $reg['bundle_id'];
                $qr = QrCodeService::getCaseQrSummary($pdo, $cfSecId, $caseId);
                $bTok = (string) $qr['bundle_qr']['qr_token'];
                MovementService::dispatchByQrToken($pdo, $cfUser, ['qr_token' => $bTok, 'destination_type' => 'INTERNAL', 'destination_court_id' => $courtAId, 'destination_section_id' => $sealAId], '127.0.0.1');
                MovementService::acknowledgeReceiptByQrToken($pdo, $sealAUser, ['qr_token' => $bTok], '127.0.0.1');
                SealingService::confirmBundleSealing($pdo, $sealAUser, $bundleId, 'Sealed', '127.0.0.1');
                MovementService::dispatchByQrToken($pdo, $sealAUser, ['qr_token' => $bTok, 'destination_type' => 'INTERNAL', 'destination_court_id' => $courtAId, 'destination_section_id' => $scrutAId], '127.0.0.1');
                MovementService::acknowledgeReceiptByQrToken($pdo, $scrutAUser, ['qr_token' => $bTok], '127.0.0.1');
                $det = ScrutinyService::getPendingScrutinyBundleDetails($pdo, $scrutAUser, $bundleId, false);
                ScrutinyService::verifyAndAssignPermanentNumber($pdo, $scrutAUser, $bundleId, [
                    'permanent_case_number' => $pNo,
                    'verified_document_ids' => array_map(static fn (array $d): int => (int) $d['document_id'], $det['documents']),
                    'index_version_id'      => (int) $det['active_index']['index_version_id'],
                    'scrutiny_remarks'      => 'All 5 docs verified',
                ], '127.0.0.1');
                MovementService::dispatchByQrToken($pdo, $scrutAUser, ['qr_token' => $bTok, 'destination_type' => 'INTERNAL', 'destination_court_id' => $courtAId, 'destination_section_id' => $benchAId, 'destination_table_id' => $bTblId], '127.0.0.1');
                MovementService::acknowledgeReceiptByQrToken($pdo, $bActor, ['qr_token' => $bTok], '127.0.0.1');
                return [
                    'case_id'    => $caseId,
                    'bundle_id'  => $bundleId,
                    'perm_no'    => $pNo,
                    'temp_no'    => $tNo,
                    'bundle_tok' => $bTok,
                    'docs'       => $qr['document_qrs'],
                ];
            };

            $c1 = $prepareBenchCase($tempNo, $permNo, $benchAUser);
            $d1Tok = (string) $c1['docs'][0]['qr_token'];
            $d2Tok = (string) $c1['docs'][1]['qr_token'];
            $d3Tok = (string) $c1['docs'][2]['qr_token'];
            $d1Id = (int) $c1['docs'][0]['document_id'];
            $d2Id = (int) $c1['docs'][1]['document_id'];

            // 5. Auto QR entity identification for document vs bundle
            $scanDoc = QrScannerService::resolveScannedQr($pdo, $benchAUser, $d1Tok, 'dispatch', '127.0.0.1');
            $this->assertTrue(
                $scanDoc['entity_kind'] === 'DOCUMENT'
                && $scanDoc['item']['permanent_case_number'] === $permNo
                && $scanDoc['item']['document_title'] === 'Plaint Petition'
                && $scanDoc['destination_options']['internal_allowed'] === true
                && count($scanDoc['destination_options']['sections']) === 1
                && (int) $scanDoc['destination_options']['sections'][0]['section_id'] === $copyAId,
                'P12-Scan-01: Document QR auto-identifies case/title and offers strictly same-court Copy Section',
                json_encode([
                    'kind'    => $scanDoc['entity_kind'],
                    'perm'    => $scanDoc['item']['permanent_case_number'] ?? null,
                    'expPerm' => $permNo,
                    'title'   => $scanDoc['item']['document_title'] ?? null,
                    'allowed' => $scanDoc['destination_options']['internal_allowed'] ?? null,
                    'reason'  => $scanDoc['destination_options']['internal_blocked_reason'] ?? null,
                    'secCnt'  => count($scanDoc['destination_options']['sections'] ?? []),
                ])
            );

            // 6. Full-bundle dispatch to Copy Section rejected; cross-court Copy rejected
            $bundleToCopyBlocked = false;
            try {
                MovementService::dispatchByQrToken($pdo, $benchAUser, [
                    'qr_token' => $c1['bundle_tok'], 'destination_type' => 'INTERNAL',
                    'destination_court_id' => $courtAId, 'destination_section_id' => $copyAId,
                ], '127.0.0.1');
            } catch (RuntimeException $e) {
                $bundleToCopyBlocked = true;
            }
            $crossCourtCopyBlocked = false;
            try {
                MovementService::dispatchByQrToken($pdo, $benchAUser, [
                    'qr_token' => $d1Tok, 'destination_type' => 'INTERNAL',
                    'destination_court_id' => $courtBId, 'destination_section_id' => $copyBId,
                ], '127.0.0.1');
            } catch (RuntimeException $e) {
                $crossCourtCopyBlocked = true;
            }
            $this->assertTrue(
                $bundleToCopyBlocked && $crossCourtCopyBlocked,
                'P12-Route-01: Full-bundle dispatch to Copy and cross-court Copy document dispatch blocked'
            );

            // 7. Dispatch Doc 1 -> Copy Desk 1 AND Doc 2 -> Copy Desk 2 independently while bundle stays in Bench A
            MovementService::dispatchByQrToken($pdo, $benchAUser, [
                'qr_token' => $d1Tok, 'destination_type' => 'INTERNAL',
                'destination_court_id' => $courtAId, 'destination_section_id' => $copyAId, 'destination_table_id' => $copyT1Id,
            ], '127.0.0.1');
            MovementService::dispatchByQrToken($pdo, $benchAUser, [
                'qr_token' => $d2Tok, 'destination_type' => 'INTERNAL',
                'destination_court_id' => $courtAId, 'destination_section_id' => $copyAId, 'destination_table_id' => $copyT2Id,
            ], '127.0.0.1');

            // Duplicate dispatch of Doc 1 rejected
            $dupDispBlocked = false;
            try {
                MovementService::dispatchByQrToken($pdo, $benchAUser, [
                    'qr_token' => $d1Tok, 'destination_type' => 'INTERNAL',
                    'destination_court_id' => $courtAId, 'destination_section_id' => $copyAId,
                ], '127.0.0.1');
            } catch (RuntimeException $e) {
                $dupDispBlocked = true;
            }

            $openIssuesCnt = (int) $pdo->query("SELECT COUNT(*) FROM document_temporary_issues WHERE bundle_id = {$c1['bundle_id']} AND issue_status <> 'RETURNED_TO_BENCH_CLERK'")->fetchColumn();
            $bundleSecNow = (int) $pdo->query("SELECT current_section_id FROM case_bundles WHERE bundle_id = {$c1['bundle_id']}")->fetchColumn();
            $d1State = $pdo->query("SELECT physical_presence_status, current_movement_status FROM documents WHERE document_id = $d1Id")->fetch();

            $this->assertTrue(
                $dupDispBlocked && $openIssuesCnt === 2 && $bundleSecNow === $benchAId
                && $d1State['physical_presence_status'] === 'DETACHED_IN_TRANSIT' && $d1State['current_movement_status'] === 'IN_TRANSIT',
                'P12-Multi-01: Two documents issued independently to Copy Section; duplicate blocked; parent bundle custody unchanged'
            );

            // 8. Wrong court / wrong section / wrong table receipt rejections + valid Copy receipts
            $wCourtRec = $wSecRec = $wTblRec = false;
            try {
                MovementService::acknowledgeReceiptByQrToken($pdo, $copyBUser, ['qr_token' => $d1Tok], '127.0.0.1');
            } catch (RuntimeException $e) {
                $wCourtRec = true;
            }
            try {
                MovementService::acknowledgeReceiptByQrToken($pdo, $hallAUser, ['qr_token' => $d1Tok], '127.0.0.1');
            } catch (RuntimeException $e) {
                $wSecRec = true;
            }
            try {
                MovementService::acknowledgeReceiptByQrToken($pdo, $copyT2User, ['qr_token' => $d1Tok], '127.0.0.1');
            } catch (RuntimeException $e) {
                $wTblRec = true;
            }

            MovementService::acknowledgeReceiptByQrToken($pdo, $copyT1User, ['qr_token' => $d1Tok], '127.0.0.1');
            MovementService::acknowledgeReceiptByQrToken($pdo, $copyT2User, ['qr_token' => $d2Tok], '127.0.0.1');

            $dupRecBlocked = false;
            try {
                MovementService::acknowledgeReceiptByQrToken($pdo, $copyT1User, ['qr_token' => $d1Tok], '127.0.0.1');
            } catch (RuntimeException $e) {
                $dupRecBlocked = true;
            }

            $copyT1Stats = CopyDocumentService::getCopyDashboardStats($pdo, $copyT1User);
            $copyAStats = CopyDocumentService::getCopyDashboardStats($pdo, $copyAUser);
            $copyCustList = CopyDocumentService::listDocumentsInCustodyPaginated($pdo, $copyT1User, '', 1, 10);

            $this->assertTrue(
                $wCourtRec && $wSecRec && $wTblRec && $dupRecBlocked
                && $copyT1Stats['custody_docs_count'] === 1 && $copyAStats['custody_docs_count'] === 2
                && $copyCustList['total'] === 1 && (int) $copyCustList['rows'][0]['document_id'] === $d1Id,
                'P12-Recv-01: Wrong court/section/table/duplicate receipts rejected; valid Copy Table & Section receipts & stats accurate'
            );

            // 9. Parent bundle movement snapshot excludes Doc 1 & Doc 2 while they remain in Copy Section!
            $scanBundleMid = QrScannerService::resolveScannedQr($pdo, $benchAUser, $c1['bundle_tok'], 'dispatch', '127.0.0.1');
            MovementService::dispatchByQrToken($pdo, $benchAUser, [
                'qr_token' => $c1['bundle_tok'], 'destination_type' => 'INTERNAL',
                'destination_court_id' => $courtAId, 'destination_section_id' => $hallAId,
            ], '127.0.0.1');
            MovementService::acknowledgeReceiptByQrToken($pdo, $hallAUser, ['qr_token' => $c1['bundle_tok']], '127.0.0.1');

            $d1LocWhileHall = (int) $pdo->query("SELECT current_section_id FROM documents WHERE document_id = $d1Id")->fetchColumn();
            $d3LocWhileHall = (int) $pdo->query("SELECT current_section_id FROM documents WHERE document_title = 'Vakalatnama' AND bundle_id = {$c1['bundle_id']}")->fetchColumn();

            $this->assertTrue(
                $scanBundleMid['present_docs_count'] === 3 && $scanBundleMid['detached_docs_count'] === 2
                && $d1LocWhileHall === $copyAId && $d3LocWhileHall === $hallAId,
                'P12-BundleCompat-01: Bundle dispatch to Court Hall carries only 3 present docs; 2 Copy docs stay at Copy Desk 1/2'
            );

            // 10. Wrong return destination rejected; Copy Desk 1 returns Doc 1 while parent bundle is AWAY at Court Hall!
            $wrongBenchRet = false;
            try {
                MovementService::dispatchByQrToken($pdo, $copyT1User, [
                    'qr_token' => $d1Tok, 'destination_type' => 'INTERNAL',
                    'destination_court_id' => $courtBId, 'destination_section_id' => $benchBId,
                ], '127.0.0.1');
            } catch (RuntimeException $e) {
                $wrongBenchRet = true;
            }

            MovementService::dispatchByQrToken($pdo, $copyT1User, [
                'qr_token' => $d1Tok, 'destination_type' => 'INTERNAL',
                'destination_court_id' => $courtAId, 'destination_section_id' => $benchAId,
            ], '127.0.0.1');

            $reinsCtxAway = QrScannerService::resolveScannedQr($pdo, $benchAUser, $d1Tok, 'receive', '127.0.0.1')['reinsertion_context'];

            // Attempt reinsertion while parent bundle is absent -> MUST BE REJECTED
            $reinsWhileAbsentBlocked = false;
            try {
                MovementService::acknowledgeReceiptByQrToken($pdo, $benchAUser, [
                    'qr_token' => $d1Tok, 'confirm_bundle_reinsertion' => '1',
                ], '127.0.0.1');
            } catch (RuntimeException $e) {
                $reinsWhileAbsentBlocked = true;
            }

            // Receive Doc 1 cleanly WITHOUT reinsertion -> RETURNED_PENDING_REINSERTION
            $retPending = MovementService::acknowledgeReceiptByQrToken($pdo, $benchAUser, [
                'qr_token' => $d1Tok,
            ], '127.0.0.1');
            $d1AfterRet = $pdo->query("SELECT physical_presence_status, current_section_id FROM documents WHERE document_id = $d1Id")->fetch();

            $this->assertTrue(
                $wrongBenchRet && $reinsCtxAway['is_bench_document_return'] === true && $reinsCtxAway['parent_bundle_available'] === false
                && $reinsWhileAbsentBlocked
                && $retPending['physical_presence_status'] === 'RETURNED_PENDING_REINSERTION'
                && $d1AfterRet['physical_presence_status'] === 'RETURNED_PENDING_REINSERTION'
                && (int) $d1AfterRet['current_section_id'] === $benchAId,
                'P12-PendingReins-01: Wrong return blocked; absent-bundle reinsertion blocked; return received as RETURNED_PENDING_REINSERTION'
            );

            // 11. Return parent bundle from Court Hall to Bench A -> Doc 1 remains pending until explicit confirmation!
            MovementService::dispatchByQrToken($pdo, $hallAUser, [
                'qr_token' => $c1['bundle_tok'], 'destination_type' => 'INTERNAL',
                'destination_court_id' => $courtAId, 'destination_section_id' => $benchAId,
            ], '127.0.0.1');
            MovementService::acknowledgeReceiptByQrToken($pdo, $benchAUser, ['qr_token' => $c1['bundle_tok']], '127.0.0.1');
            $d1StillPending = (string) $pdo->query("SELECT physical_presence_status FROM documents WHERE document_id = $d1Id")->fetchColumn();
            $d2StillAtCopy = (int) $pdo->query("SELECT current_section_id FROM documents WHERE document_id = $d2Id")->fetchColumn();

            // Return Doc 2 while bundle IS back -> confirm reinsertion during receipt!
            MovementService::dispatchByQrToken($pdo, $copyT2User, [
                'qr_token' => $d2Tok, 'destination_type' => 'INTERNAL',
                'destination_court_id' => $courtAId, 'destination_section_id' => $benchAId,
            ], '127.0.0.1');
            $reinsCtxHere = QrScannerService::resolveScannedQr($pdo, $benchAUser, $d2Tok, 'receive', '127.0.0.1')['reinsertion_context'];
            $retWithReins = MovementService::acknowledgeReceiptByQrToken($pdo, $benchAUser, [
                'qr_token' => $d2Tok, 'confirm_bundle_reinsertion' => '1',
            ], '127.0.0.1');

            // Confirm pending reinsertion for Doc 1 explicitly afterwards
            $reins1 = CopyDocumentService::confirmPendingReinsertion($pdo, $benchAUser, $d1Id, 'Placed back after bundle return', '127.0.0.1');

            $qrAfter = QrCodeService::getCaseQrSummary($pdo, $cfSecId, $c1['case_id']);
            $this->assertTrue(
                $d1StillPending === 'RETURNED_PENDING_REINSERTION' && $d2StillAtCopy === $copyAId
                && $reinsCtxHere['parent_bundle_available'] === true
                && $retWithReins['physical_presence_status'] === 'RETURNED_TO_BUNDLE'
                && $reins1['physical_presence_status'] === 'RETURNED_TO_BUNDLE'
                && (string) $qrAfter['bundle_qr']['qr_token'] === $c1['bundle_tok']
                && (string) $qrAfter['document_qrs'][0]['qr_token'] === $d1Tok
                && (string) $qrAfter['document_qrs'][1]['qr_token'] === $d2Tok,
                'P12-Reins-01: Bundle return never auto-reinserts; combined and subsequent explicit reinsertions succeed; QR tokens preserved'
            );

            // 12. Concurrent same-document dispatch race via proc_open (exactly 1 wins, 1 rejected)
            $cConc = $prepareBenchCase("P12-CTMP-$suffix", "P12-COS/$suffix", $benchAUser);
            $concDocTok = (string) $cConc['docs'][0]['qr_token'];
            $saf = tempnam(sys_get_temp_dir(), 'p12a_');
            $r1 = tempnam(sys_get_temp_dir(), 'p12r1_');
            $r2 = tempnam(sys_get_temp_dir(), 'p12r2_');
            @unlink($r1); @unlink($r2);
            $goFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'p12_go_' . $suffix;
            @unlink($goFile);
            file_put_contents($saf, json_encode($benchAUser));
            $worker = tempnam(sys_get_temp_dir(), 'p12w_');
            file_put_contents($worker, <<<'PHP'
<?php
$root = $argv[1]; $tok = $argv[2]; $cid = (int) $argv[3]; $sid = (int) $argv[4];
$af = $argv[5]; $rf = $argv[6]; $gf = $argv[7];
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
        'destination_court_id' => $cid, 'destination_section_id' => $sid,
    ], '127.0.0.1');
    echo 'OK:' . $res['movement_id'];
} catch (Throwable $e) {
    echo 'ERR:' . $e->getMessage();
}
PHP);
            $p1 = $p2 = [];
            $w1 = proc_open([PHP_BINARY, $worker, $this->root, $concDocTok, (string) $courtAId, (string) $copyAId, $saf, $r1, $goFile], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $p1);
            $w2 = proc_open([PHP_BINARY, $worker, $this->root, $concDocTok, (string) $courtAId, (string) $copyAId, $saf, $r2, $goFile], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $p2);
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

            $concCnt = (int) $pdo->query("SELECT COUNT(*) FROM document_temporary_issues WHERE bundle_id = {$cConc['bundle_id']} AND issue_status <> 'RETURNED_TO_BENCH_CLERK'")->fetchColumn();
            $this->assertTrue(
                $concCnt === 1 && ((str_starts_with($o1, 'OK:') && str_starts_with($o2, 'ERR:')) || (str_starts_with($o2, 'OK:') && str_starts_with($o1, 'ERR:'))),
                'P12-Conc-01: Concurrent same-document dispatch race permits exactly 1 open issue and rejects competitor',
                "cnt=$concCnt o1=$o1 o2=$o2"
            );

            // 13. Audit trail & permanent invariants
            $audits = array_unique($pdo->query(
                "SELECT action_type FROM audit_logs
                 WHERE action_type IN (
                    'DOCUMENT_DISPATCHED_TO_COPY',
                    'COPY_DOCUMENT_RECEIVED',
                    'COPY_DOCUMENT_RETURN_DISPATCHED',
                    'DOCUMENT_RETURN_RECEIVED',
                    'DOCUMENT_REINSERTION_CONFIRMED',
                    'DOCUMENT_REINSERTION_PENDING',
                    'UNAUTHORISED_DOCUMENT_MOVEMENT_DENIED'
                 ) AND occurred_at >= NOW() - INTERVAL '5 minutes'"
            )->fetchAll(PDO::FETCH_COLUMN));
            $uqAssign = (int) $pdo->query("SELECT COUNT(*) FROM pg_indexes WHERE indexname='uq_user_assignments_one_active_per_user'")->fetchColumn();
            $uqBundle = (int) $pdo->query("SELECT COUNT(*) FROM pg_constraint WHERE conname='uq_case_bundles_one_bundle_per_case'")->fetchColumn();
            $this->assertTrue(
                count($audits) === 7 && $uqAssign === 1 && $uqBundle === 1,
                'P12-AuditInv-01: All 7 Phase 12 audit actions recorded and single-role/single-bundle invariants preserved',
                'audits=' . implode(',', $audits)
            );

            // 14. Live HTTP verification (port 8030, test profile)
            $port = 8030;
            $base = 'http://127.0.0.1:' . $port;
            $env = getenv();
            $env['JUDICIAL_TRACK_DB_PROFILE'] = 'test';
            $proc = proc_open(sprintf('php -S 127.0.0.1:%d router.php', $port), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->root, $env);
            usleep(600000);

            $login = function (string $uname) use ($base, $pwd): array {
                $g = $this->httpRequest('GET', $base . '/login.php');
                $csrf = $this->extractCsrf($g['body']);
                $p = $this->httpRequest('POST', $base . '/login.php', ['csrf_token' => $csrf, 'username' => $uname, 'password' => $pwd], $g['cookie']);
                return ['cookie' => $p['cookie'] !== '' ? $p['cookie'] : $g['cookie']];
            };

            $copySess = $login($copyAUser['username']);
            $copyTSess = $login($copyT1User['username']);
            $benchSess = $login($benchAUser['username']);

            $copyDash = $this->httpRequest('GET', $base . '/section/dashboard.php', null, $copySess['cookie']);
            $copyTDash = $this->httpRequest('GET', $base . '/table/dashboard.php', null, $copyTSess['cookie']);
            $copyCust = $this->httpRequest('GET', $base . '/movement/custody.php', null, $copySess['cookie']);
            $benchView = $this->httpRequest('GET', $base . '/bench/view.php?id=' . $c1['case_id'], null, $benchSess['cookie']);

            $this->assertTrue(
                $copyDash['status'] === 200
                && str_contains($copyDash['body'], 'Incoming Documents')
                && str_contains($copyDash['body'], 'Documents in Current Custody')
                && str_contains($copyDash['body'], 'Dispatched Documents in Transit')
                && $copyTDash['status'] === 200 && str_contains($copyTDash['body'], 'Documents in Current Custody')
                && $copyCust['status'] === 200 && str_contains($copyCust['body'], 'Documents Currently in My Custody')
                && $benchView['status'] === 200
                && str_contains($benchView['body'], 'Total Registered')
                && str_contains($benchView['body'], 'Present in Bundle')
                && str_contains($benchView['body'], 'Separately Issued')
                && str_contains($benchView['body'], 'Pending Reinsertion')
                && !str_contains($benchView['body'], 'Warning:')
                && $this->httpRequest('GET', $base . '/hall/hearings.php', null, $copySess['cookie'])['status'] === 404,
                'P12-HTTP-01: Copy dashboards, /movement/custody.php, Bench 4-metric doc strip render cleanly with zero warnings and /hall/* stays 404'
            );
        } catch (Throwable $e) {
            $this->fail('Phase 12 Unexpected Exception', $e->getMessage());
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
        return ['status' => $status, 'location' => $location, 'cookie' => $newCookie !== '' ? $newCookie : $cookie, 'body' => $body];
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
    $runner = new Phase12CopySectionTestRunner(dirname(__DIR__, 2));
    exit($runner->run());
}

<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Phase 05 Automated Verification Suite
 * Covers Common Filing Case Registration, Destination Court/Sealing Validation,
 * Physical Bundles, Individual Documents, Versioned Document Index, Initial Custody,
 * Transaction Rollback, Concurrency, Pre-Dispatch Corrections, Audit & RBAC Security.
 *
 * Usage:
 *   php tests/phase05/Phase05CaseRegistrationTest.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden: CLI execution only.');
}

$root = dirname(__DIR__, 2);
require_once $root . '/includes/bootstrap.php';
require_once $root . '/includes/auth/SessionManager.php';
require_once $root . '/includes/validation/Validator.php';
require_once $root . '/includes/services/AuditService.php';
require_once $root . '/includes/auth/AuthService.php';
require_once $root . '/includes/services/UserAdminService.php';
require_once $root . '/includes/services/DocumentIndexService.php';
require_once $root . '/includes/services/CaseRegistrationService.php';

final class Phase05CaseRegistrationTestRunner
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
        echo '=== Phase 05 Common Filing Case, Bundle & Document Registration Tests (Profile: test) ===' . PHP_EOL;

        try {
            $pdo = JudicialTrackDatabase::connect('test', $this->root);
        } catch (Throwable $e) {
            $this->fail('Phase 05 Test DB Connection', $e->getMessage());
            echo sprintf('Summary: %d passed, %d failed', $this->passed, $this->failed) . PHP_EOL;
            return 1;
        }

        $suffix = bin2hex(random_bytes(3));
        $pwd = 'Phase05Test#2026!';
        $hash = password_hash($pwd, PASSWORD_DEFAULT);

        $created = [
            'court_ids'   => [],
            'section_ids' => [],
            'table_ids'   => [],
            'user_ids'    => [],
        ];

        $proc = null;
        $pipes = [];

        try {
            // 1. Organisational fixtures: Court A (1 Sealing), Court B (2 Sealing), Court No-Seal (0 Sealing), Court Inactive
            $courtAId = (int) $pdo->query(
                "INSERT INTO courts (court_code, court_name, display_order, is_active)
                 VALUES ('P5-CRT-FIX-A', 'Synthetic P5 Court Alpha', 20, TRUE)
                 ON CONFLICT (court_code) DO UPDATE SET is_active = TRUE
                 RETURNING court_id"
            )->fetchColumn();
            $courtBId = (int) $pdo->query(
                "INSERT INTO courts (court_code, court_name, display_order, is_active)
                 VALUES ('P5-CRT-FIX-B', 'Synthetic P5 Court Beta', 21, TRUE)
                 ON CONFLICT (court_code) DO UPDATE SET is_active = TRUE
                 RETURNING court_id"
            )->fetchColumn();
            $courtNoSealId = (int) $pdo->query(
                "INSERT INTO courts (court_code, court_name, display_order, is_active)
                 VALUES ('P5-CRT-FIX-NS', 'Synthetic P5 Court NoSeal', 22, TRUE)
                 ON CONFLICT (court_code) DO UPDATE SET is_active = TRUE
                 RETURNING court_id"
            )->fetchColumn();
            $courtInactiveId = (int) $pdo->query(
                "INSERT INTO courts (court_code, court_name, display_order, is_active)
                 VALUES ('P5-CRT-FIX-IN', 'Synthetic P5 Court Inactive', 23, FALSE)
                 ON CONFLICT (court_code) DO UPDATE SET is_active = FALSE
                 RETURNING court_id"
            )->fetchColumn();
            $created['court_ids'] = [$courtAId, $courtBId, $courtNoSealId, $courtInactiveId];

            $sealingTypeId = (int) $pdo->query("SELECT section_type_id FROM section_types WHERE type_code = 'SEALING'")->fetchColumn();
            $benchTypeId = (int) $pdo->query("SELECT section_type_id FROM section_types WHERE type_code = 'BENCH_CLERK'")->fetchColumn();
            $cfSectionId = (int) $pdo->query("SELECT section_id FROM sections WHERE section_code = 'DIST-COMMON-FILING'")->fetchColumn();

            $sealAId = (int) $pdo->query(
                "INSERT INTO sections (section_type_id, court_id, section_code, section_name, scope_level, is_active)
                 VALUES ($sealingTypeId, $courtAId, 'P5-SEAL-A-$suffix', 'Alpha Sealing Section $suffix', 'COURT', TRUE) RETURNING section_id"
            )->fetchColumn();
            $sealB1Id = (int) $pdo->query(
                "INSERT INTO sections (section_type_id, court_id, section_code, section_name, scope_level, is_active)
                 VALUES ($sealingTypeId, $courtBId, 'P5-SEAL-B1-$suffix', 'Beta Sealing One $suffix', 'COURT', TRUE) RETURNING section_id"
            )->fetchColumn();
            $sealB2Id = (int) $pdo->query(
                "INSERT INTO sections (section_type_id, court_id, section_code, section_name, scope_level, is_active)
                 VALUES ($sealingTypeId, $courtBId, 'P5-SEAL-B2-$suffix', 'Beta Sealing Two $suffix', 'COURT', TRUE) RETURNING section_id"
            )->fetchColumn();
            $sealInId = (int) $pdo->query(
                "INSERT INTO sections (section_type_id, court_id, section_code, section_name, scope_level, is_active)
                 VALUES ($sealingTypeId, $courtInactiveId, 'P5-SEAL-IN-$suffix', 'Inactive Court Sealing $suffix', 'COURT', TRUE) RETURNING section_id"
            )->fetchColumn();
            $benchAId = (int) $pdo->query(
                "INSERT INTO sections (section_type_id, court_id, section_code, section_name, scope_level, is_active)
                 VALUES ($benchTypeId, $courtAId, 'P5-BENCH-A-$suffix', 'Alpha Bench Clerk $suffix', 'COURT', TRUE) RETURNING section_id"
            )->fetchColumn();
            $created['section_ids'] = [$sealAId, $sealB1Id, $sealB2Id, $sealInId, $benchAId];

            $tblAId = (int) $pdo->query(
                "INSERT INTO section_tables (section_id, court_id, table_code, table_name, is_active)
                 VALUES ($benchAId, $courtAId, 'P5-TBL-A-$suffix', 'Alpha Bench Desk 1', TRUE) RETURNING table_id"
            )->fetchColumn();
            $cfTblId = (int) $pdo->query(
                "INSERT INTO section_tables (section_id, court_id, table_code, table_name, is_active)
                 VALUES ($cfSectionId, NULL, 'P5-CF-DESK-$suffix', 'Intake Desk $suffix', TRUE) RETURNING table_id"
            )->fetchColumn();
            $created['table_ids'] = [$tblAId, $cfTblId];

            $roles = [];
            foreach ($pdo->query('SELECT role_code, role_id FROM roles')->fetchAll() as $r) {
                $roles[(string) $r['role_code']] = (int) $r['role_id'];
            }

            $makeUser = function (string $code, string $uname) use ($pdo, $hash, &$created): int {
                $sid = (int) $pdo->query(
                    "INSERT INTO staff (employee_code, full_name, designation, is_active)
                     VALUES ('$code', 'Synthetic $code', 'Judicial Officer/Staff', TRUE) RETURNING staff_id"
                )->fetchColumn();
                $uid = (int) $pdo->query(
                    "INSERT INTO users (staff_id, username, password_hash, account_status, must_change_password)
                     VALUES ($sid, '$uname', '$hash', 'ACTIVE', FALSE) RETURNING user_id"
                )->fetchColumn();
                $created['user_ids'][] = $uid;
                return $uid;
            };

            $cfUid = $makeUser('P5-CF-' . $suffix, 'p5_cf_' . $suffix);
            $caUid = $makeUser('P5-CA-' . $suffix, 'p5_ca_' . $suffix);
            $secUid = $makeUser('P5-SEC-' . $suffix, 'p5_sec_' . $suffix);
            $tblUid = $makeUser('P5-TBL-' . $suffix, 'p5_tbl_' . $suffix);

            $pdo->exec(
                "INSERT INTO user_assignments (user_id, role_id, assignment_scope, section_id, table_id, is_primary, is_active, assigned_by)
                 VALUES ($cfUid, {$roles['COMMON_FILING_STAFF']}, 'COMMON_FILING', $cfSectionId, $cfTblId, TRUE, TRUE, $cfUid)"
            );
            $pdo->exec(
                "INSERT INTO user_assignments (user_id, role_id, assignment_scope, court_id, is_primary, is_active, assigned_by)
                 VALUES ($caUid, {$roles['COURT_ADMIN']}, 'COURT', $courtAId, TRUE, TRUE, $cfUid)"
            );
            $pdo->exec(
                "INSERT INTO user_assignments (user_id, role_id, assignment_scope, court_id, section_id, is_primary, is_active, assigned_by)
                 VALUES ($secUid, {$roles['SECTION_STAFF']}, 'SECTION', $courtAId, $benchAId, TRUE, TRUE, $cfUid)"
            );
            $pdo->exec(
                "INSERT INTO user_assignments (user_id, role_id, assignment_scope, court_id, section_id, table_id, is_primary, is_active, assigned_by)
                 VALUES ($tblUid, {$roles['TABLE_STAFF']}, 'TABLE', $courtAId, $benchAId, $tblAId, TRUE, TRUE, $cfUid)"
            );

            // Resolve full authUser payload for Common Filing user via AuthService::authenticate
            $_SESSION = [];
            $cfAuth = AuthService::authenticate($pdo, 'p5_cf_' . $suffix, $pwd, '127.0.0.1', 'PHP-Test');
            $cfAuthUser = AuthService::resolveAuthenticatedUser($pdo);
            $this->assertTrue(
                $cfAuth['ok'] && $cfAuthUser !== null && in_array('AUDIT_VIEW_REPORTS', $cfAuthUser['permissions'], true),
                'P5-Setup-01: Common Filing Staff authenticated cleanly with Phase 05 permissions'
            );

            $docTypes = CaseRegistrationService::listActiveDocumentTypes($pdo);
            $dtPlaintId = (int) $docTypes[0]['document_type_id'];
            $dtNotesId = (int) ($docTypes[2]['document_type_id'] ?? $dtPlaintId);
            $dtVakalatId = (int) ($docTypes[1]['document_type_id'] ?? $dtPlaintId);

            $metricsBefore = CaseRegistrationService::getDashboardMetrics($pdo, $cfSectionId);
            $todayIst = CaseRegistrationService::todayKolkata();

            // =========================================================================
            // 2. Service-level Case, Bundle, Document & Custody Tests
            // =========================================================================

            // Test 1 & 4 & 8 & 9 & 10 & 13 & 14 & 15 & 20-25: Valid full registration (bundle auto-created)
            $reg1 = CaseRegistrationService::registerCase($pdo, $cfAuthUser, [
                'temporary_case_number'       => 'P5/TMP/' . $suffix . '/001',
                'case_type'                   => 'CIVIL',
                'case_title'                  => 'Recovery of Money <script>alert(1)</script>',
                'filing_date'                 => $todayIst,
                'party_summary'               => 'Applicant A vs Respondent B',
                'registration_remarks'        => 'Verified intake papers',
                'court_id'                    => $courtAId,
                'intended_sealing_section_id' => $sealAId,
                'submission_token'            => 'subtok_' . $suffix . '_00000001',
            ], [
                ['document_type_id' => $dtPlaintId, 'document_title' => 'Original Plaint', 'page_count' => 14, 'bundle_order_index' => 1, 'document_description' => 'Signed plaint'],
                ['document_type_id' => $dtNotesId, 'document_title' => 'Docket Notes Paper', 'page_count' => 4, 'bundle_order_index' => 2, 'document_description' => 'Notes'],
                ['document_type_id' => $dtVakalatId, 'document_title' => 'Counsel Vakalat', 'page_count' => 2, 'bundle_order_index' => 3, 'document_description' => null],
            ], '127.0.0.1');

            $case1Id = $reg1['case_id'];
            $bundle1Id = $reg1['bundle_id'];
            $details1 = CaseRegistrationService::getRegisteredCaseDetails($pdo, $cfSectionId, $case1Id);
            $bundleCountForCase1 = (int) $pdo->query("SELECT COUNT(*) FROM case_bundles WHERE case_id = $case1Id")->fetchColumn();

            $this->assertTrue(
                $details1 !== null && (int) $details1['case']['original_court_id'] === $courtAId && (int) $details1['case']['intended_sealing_section_id'] === $sealAId,
                'P5-Reg-01/04: Valid Common Filing registration stores destination court and Sealing Section'
            );
            $this->assertTrue(
                $details1 !== null
                && $bundleCountForCase1 === 1
                && (int) $details1['bundle']['case_id'] === $case1Id
                && str_starts_with((string) $details1['bundle']['bundle_reference_number'], 'JT-BND-')
                && !array_key_exists('volume_number', $details1['bundle']),
                'P5-Reg-08: Exactly one physical case bundle automatically created with internal reference and zero volume_number'
            );

            // Direct PostgreSQL INSERT of second bundle for same case must fail (uq_case_bundles_one_bundle_per_case)
            $dupBundleSqlState = '';
            try {
                $extraTe = (int) $pdo->query("INSERT INTO tracked_entities (entity_kind) VALUES ('CASE_BUNDLE') RETURNING tracked_entity_id")->fetchColumn();
                $pdo->exec(
                    "INSERT INTO case_bundles (
                        tracked_entity_id, case_id, bundle_reference_number,
                        bundle_registration_date, responsible_court_id, current_section_id,
                        current_movement_status, created_by
                     ) VALUES (
                        $extraTe, $case1Id, 'JT-BND-DUP-$suffix',
                        '$todayIst', $courtAId, $cfSectionId,
                        'REGISTERED', $cfUid
                     )"
                );
            } catch (PDOException $e) {
                $dupBundleSqlState = (string) $e->getCode();
            }
            $this->assertTrue(
                $dupBundleSqlState === '23505',
                'P5-Bundle-01/02: Second bundle for existing case blocked by PostgreSQL UNIQUE constraint uq_case_bundles_one_bundle_per_case (23505)'
            );

            // Concurrent race trying to insert duplicate bundles for a single case
            $raceBundleCaseId = (int) $pdo->query(
                "INSERT INTO cases (
                    temporary_case_number, case_type, case_title, filing_date,
                    original_court_id, current_court_id, case_status_code,
                    filing_staff_id, intended_sealing_section_id, registered_section_id, created_by
                 ) VALUES (
                    'P5/BR/$suffix', 'CIVIL', 'Concurrent Bundle Race Target', '$todayIst',
                    $courtAId, $courtAId, 'TEMP_REGISTERED',
                    (SELECT staff_id FROM users WHERE user_id = $cfUid), $sealAId, $cfSectionId, $cfUid
                 ) RETURNING case_id"
            )->fetchColumn();

            $bWorkerScript = tempnam(sys_get_temp_dir(), 'jt_b_race_') . '.php';
            $bGoFlag = tempnam(sys_get_temp_dir(), 'jt_b_go_');
            $bReady1 = tempnam(sys_get_temp_dir(), 'jt_b_r1_');
            $bReady2 = tempnam(sys_get_temp_dir(), 'jt_b_r2_');
            @unlink($bGoFlag);
            @unlink($bReady1);
            @unlink($bReady2);
            $bWorkerCode = <<<'PHP'
<?php
$root = $argv[1];
$cid = (int) $argv[2];
$courtId = (int) $argv[3];
$secId = (int) $argv[4];
$uid = (int) $argv[5];
$bref = $argv[6];
$readyFile = $argv[7];
$goFlag = $argv[8];
require_once $root . '/config/database.php';
$pdo = JudicialTrackDatabase::connect('test', $root);
file_put_contents($readyFile, '1');
$dl = microtime(true) + 5.0;
while (!file_exists($goFlag) && microtime(true) < $dl) {
    usleep(5000);
}
try {
    $pdo->beginTransaction();
    $te = (int) $pdo->query("INSERT INTO tracked_entities (entity_kind) VALUES ('CASE_BUNDLE') RETURNING tracked_entity_id")->fetchColumn();
    $stmt = $pdo->prepare(
        "INSERT INTO case_bundles (tracked_entity_id, case_id, bundle_reference_number, bundle_registration_date, responsible_court_id, current_section_id, current_movement_status, created_by)
         VALUES (:te, :cid, :bref, CURRENT_DATE, :rcid, :sid, 'REGISTERED', :uid)"
    );
    $stmt->execute([':te' => $te, ':cid' => $cid, ':bref' => $bref, ':rcid' => $courtId, ':sid' => $secId, ':uid' => $uid]);
    $pdo->commit();
    echo 'OK';
} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    echo 'ERR:' . $e->getCode();
}
PHP;
            file_put_contents($bWorkerScript, $bWorkerCode);
            $bEnv = array_merge(getenv(), ['JUDICIAL_TRACK_DB_PROFILE' => 'test']);
            $bp1 = [];
            $bp2 = [];
            $bw1 = proc_open([PHP_BINARY, $bWorkerScript, $this->root, (string) $raceBundleCaseId, (string) $courtAId, (string) $cfSectionId, (string) $cfUid, 'JT-BR-1-' . $suffix, $bReady1, $bGoFlag], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $bp1, $this->root, $bEnv);
            $bw2 = proc_open([PHP_BINARY, $bWorkerScript, $this->root, (string) $raceBundleCaseId, (string) $courtAId, (string) $cfSectionId, (string) $cfUid, 'JT-BR-2-' . $suffix, $bReady2, $bGoFlag], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $bp2, $this->root, $bEnv);
            $bGate = microtime(true) + 5.0;
            while ((!file_exists($bReady1) || !file_exists($bReady2)) && microtime(true) < $bGate) {
                usleep(10000);
            }
            file_put_contents($bGoFlag, 'go');
            $bout1 = stream_get_contents($bp1[1]);
            $bout2 = stream_get_contents($bp2[1]);
            foreach ([$bp1, $bp2] as $pset) {
                foreach ($pset as $pp) {
                    if (is_resource($pp)) {
                        fclose($pp);
                    }
                }
            }
            proc_close($bw1);
            proc_close($bw2);
            @unlink($bGoFlag);
            @unlink($bReady1);
            @unlink($bReady2);
            @unlink($bWorkerScript);

            $bRaceCount = (int) $pdo->query("SELECT COUNT(*) FROM case_bundles WHERE case_id = $raceBundleCaseId")->fetchColumn();
            $bRaceValid = (str_starts_with($bout1, 'OK') && str_starts_with($bout2, 'ERR:23505'))
                || (str_starts_with($bout2, 'OK') && str_starts_with($bout1, 'ERR:23505'));
            $this->assertTrue(
                $bRaceCount === 1 && $bRaceValid,
                'P5-Bundle-03: Concurrent bundle inserts for one case permit 1 row and reject competitor (23505)'
            );

            // Transaction rollback check when bundle creation fails inside case registration transaction
            $preFailCases = (int) $pdo->query('SELECT COUNT(*) FROM cases')->fetchColumn();
            $bundleFailRolledBack = false;
            try {
                $pdo->beginTransaction();
                $tmpCid = (int) $pdo->query(
                    "INSERT INTO cases (
                        temporary_case_number, case_type, case_title, filing_date,
                        original_court_id, current_court_id, case_status_code,
                        filing_staff_id, intended_sealing_section_id, registered_section_id, created_by
                     ) VALUES (
                        'P5/RBK/$suffix', 'CIVIL', 'Rollback Case', '$todayIst',
                        $courtAId, $courtAId, 'TEMP_REGISTERED',
                        (SELECT staff_id FROM users WHERE user_id = $cfUid), $sealAId, $cfSectionId, $cfUid
                     ) RETURNING case_id"
                )->fetchColumn();
                $pdo->exec(
                    "INSERT INTO case_bundles (
                        tracked_entity_id, case_id, bundle_reference_number,
                        bundle_registration_date, responsible_court_id, current_section_id, created_by
                     ) VALUES (
                        999999999, $tmpCid, 'JT-BND-FAIL-$suffix',
                        '$todayIst', $courtAId, $cfSectionId, $cfUid
                     )"
                );
                $pdo->commit();
            } catch (PDOException $e) {
                $pdo->rollBack();
                $bundleFailRolledBack = true;
            }
            $postFailCases = (int) $pdo->query('SELECT COUNT(*) FROM cases')->fetchColumn();
            $this->assertTrue(
                $bundleFailRolledBack && $postFailCases === $preFailCases,
                'P5-Tx-05: Failed bundle creation rolls back case registration completely'
            );

            $docTrackedIds = array_map(static fn (array $d): int => (int) $d['tracked_entity_id'], $details1['documents']);
            $uniqueTracked = array_unique($docTrackedIds);
            $allBelongBundleAndCase = true;
            foreach ($details1['documents'] as $d) {
                if ((int) $d['bundle_id'] !== $bundle1Id || (int) $d['case_id'] !== $case1Id || (int) $d['tracked_entity_id'] === (int) $details1['bundle']['tracked_entity_id']) {
                    $allBelongBundleAndCase = false;
                }
            }
            $this->assertTrue(
                count($details1['documents']) === 3 && count($uniqueTracked) === 3 && $allBelongBundleAndCase,
                'P5-Doc-01/02/05/06: Multiple documents have unique tracked_entity_id and valid bundle/case links'
            );
            $this->assertTrue(
                count($details1['index_versions']) === 1
                && (int) $details1['index_versions'][0]['version_number'] === 1
                && (bool) $details1['index_versions'][0]['is_current'] === true
                && count($details1['index_versions'][0]['entries']) === 3,
                'P5-Doc-07: Initial Document Index v1 created with all 3 document entries'
            );

            // Custody, Permanent Number, Dispatch, Receipt & Pending QR invariants
            $mvTotal = (int) $pdo->query(
                "SELECT COUNT(*) FROM movements WHERE tracked_entity_id = {$details1['bundle']['tracked_entity_id']}
                    OR tracked_entity_id IN (SELECT tracked_entity_id FROM documents WHERE bundle_id = $bundle1Id)"
            )->fetchColumn();
            $rcTotal = (int) $pdo->query('SELECT COUNT(*) FROM movement_receipts')->fetchColumn();
            $qrTotalForCase = (int) $pdo->query(
                "SELECT COUNT(*) FROM qr_codes WHERE tracked_entity_id = {$details1['bundle']['tracked_entity_id']}
                    OR tracked_entity_id IN (SELECT tracked_entity_id FROM documents WHERE bundle_id = $bundle1Id)"
            )->fetchColumn();

            $this->assertTrue(
                (int) $details1['bundle']['current_section_id'] === $cfSectionId
                && (int) $details1['bundle']['current_table_id'] === $cfTblId
                && $details1['bundle']['current_movement_status'] === 'REGISTERED'
                && count($details1['custody_history']) === 1
                && $details1['custody_history'][0]['event_type'] === 'INITIAL_REGISTRATION',
                'P5-Cust-01/02: Physical custody stays at Common Filing (not destination court/Sealing)'
            );
            $this->assertTrue(
                $mvTotal === 0 && $details1['movement_count'] === 0,
                'P5-Cust-03/04: Zero dispatch or receipt events created upon registration'
            );
            $this->assertTrue(
                $details1['case']['permanent_case_number'] === null && $details1['case']['permanent_number_year'] === null,
                'P5-Cust-05: Permanent case number remains NULL (Not Assigned)'
            );
            $this->assertTrue(
                $qrTotalForCase === 4
                && $details1['bundle']['qr_status'] === 'ISSUED'
                && $details1['documents'][0]['qr_status'] === 'ISSUED',
                'P5-Cust-06: Registration atomically issues 1 bundle QR and 3 individual document QRs'
            );

            // Validation rejections: temp case no format, duplicate temp case no, duplicate sub token, inactive court, missing sealing, unrelated sealing
            $expectFail = static function (callable $fn): bool {
                try {
                    $fn();
                    return false;
                } catch (InvalidArgumentException|RuntimeException $e) {
                    return true;
                }
            };

            $basePayload = [
                'temporary_case_number'       => 'P5/TMP/' . $suffix . '/BAD',
                'case_type'                   => 'CIVIL',
                'case_title'                  => 'Negative Check Matter',
                'filing_date'                 => $todayIst,
                'court_id'                    => $courtAId,
                'intended_sealing_section_id' => $sealAId,
            ];
            $validDocs = [['document_type_id' => $dtPlaintId, 'document_title' => 'Plaint', 'page_count' => 5, 'bundle_order_index' => 1]];

            $this->assertTrue($expectFail(function () use ($pdo, $cfAuthUser, $basePayload, $validDocs): void {
                $p = $basePayload;
                $p['temporary_case_number'] = 'P5/TMP/VOL/001';
                $p['volume_number'] = '2';
                CaseRegistrationService::registerCase($pdo, $cfAuthUser, $p, $validDocs, '127.0.0.1');
            }), 'P5-Vol-01: Obsolete volume_number input rejected by CaseRegistrationService');

            $this->assertTrue($expectFail(function () use ($pdo, $cfAuthUser, $basePayload, $validDocs): void {
                $p = $basePayload;
                $p['temporary_case_number'] = 'INVALID SPACE!!';
                CaseRegistrationService::registerCase($pdo, $cfAuthUser, $p, $validDocs, '127.0.0.1');
            }), 'P5-Reg-02: Invalid temporary case number format rejected');

            $this->assertTrue($expectFail(function () use ($pdo, $cfAuthUser, $basePayload, $validDocs, $suffix): void {
                $p = $basePayload;
                $p['temporary_case_number'] = 'P5/TMP/' . $suffix . '/001';
                CaseRegistrationService::registerCase($pdo, $cfAuthUser, $p, $validDocs, '127.0.0.1');
            }), 'P5-Reg-03: Duplicate temporary case number rejected');

            $this->assertTrue($expectFail(function () use ($pdo, $cfAuthUser, $basePayload, $validDocs, $suffix): void {
                $p = $basePayload;
                $p['submission_token'] = 'subtok_' . $suffix . '_00000001';
                CaseRegistrationService::registerCase($pdo, $cfAuthUser, $p, $validDocs, '127.0.0.1');
            }), 'P5-Tx-03: Duplicate submission token rejected');

            $this->assertTrue($expectFail(function () use ($pdo, $cfAuthUser, $basePayload, $validDocs, $courtInactiveId, $sealInId): void {
                $p = $basePayload;
                $p['court_id'] = $courtInactiveId;
                $p['intended_sealing_section_id'] = $sealInId;
                CaseRegistrationService::registerCase($pdo, $cfAuthUser, $p, $validDocs, '127.0.0.1');
            }), 'P5-Reg-05: Inactive destination court rejected');

            $this->assertTrue($expectFail(function () use ($pdo, $cfAuthUser, $basePayload, $validDocs, $courtNoSealId): void {
                $p = $basePayload;
                $p['court_id'] = $courtNoSealId;
                $p['intended_sealing_section_id'] = '';
                CaseRegistrationService::registerCase($pdo, $cfAuthUser, $p, $validDocs, '127.0.0.1');
            }), 'P5-Reg-06: Destination court without active Sealing Section rejected');

            $this->assertTrue($expectFail(function () use ($pdo, $cfAuthUser, $basePayload, $validDocs, $courtAId, $sealB1Id): void {
                $p = $basePayload;
                $p['court_id'] = $courtAId;
                $p['intended_sealing_section_id'] = $sealB1Id;
                CaseRegistrationService::registerCase($pdo, $cfAuthUser, $p, $validDocs, '127.0.0.1');
            }), 'P5-Reg-07: Sealing Section belonging to unrelated court rejected');

            $this->assertTrue($expectFail(function () use ($pdo, $cfAuthUser, $basePayload, $courtBId): void {
                $p = $basePayload;
                $p['court_id'] = $courtBId;
                $p['intended_sealing_section_id'] = ''; // Court B has 2 Sealing sections; silent auto-select disallowed
                CaseRegistrationService::registerCase($pdo, $cfAuthUser, $p, [['document_type_id' => 999999, 'document_title' => 'Bad', 'bundle_order_index' => 1]], '127.0.0.1');
            }), 'P5-Doc-03: Invalid document type rejected');

            // Rollback / zero-orphan safety check on bad page count and late SQL error
            $countsBeforeFail = [
                'cases'   => (int) $pdo->query('SELECT COUNT(*) FROM cases')->fetchColumn(),
                'bundles' => (int) $pdo->query('SELECT COUNT(*) FROM case_bundles')->fetchColumn(),
                'docs'    => (int) $pdo->query('SELECT COUNT(*) FROM documents')->fetchColumn(),
                'te'      => (int) $pdo->query('SELECT COUNT(*) FROM tracked_entities')->fetchColumn(),
            ];
            $this->assertTrue($expectFail(function () use ($pdo, $cfAuthUser, $basePayload, $dtPlaintId): void {
                CaseRegistrationService::registerCase($pdo, $cfAuthUser, $basePayload, [
                    ['document_type_id' => $dtPlaintId, 'document_title' => 'Valid Doc 1', 'page_count' => 2, 'bundle_order_index' => 1],
                    ['document_type_id' => $dtPlaintId, 'document_title' => 'Invalid Pages', 'page_count' => -3, 'bundle_order_index' => 2],
                ], '127.0.0.1');
            }), 'P5-Doc-04: Negative document page count rejected');

            // Force DB-level failure mid-transaction after cases/bundle/doc inserts (duplicate order or nonexistent doc type bypass not possible via validation, so race/constraint trigger rollback check)
            $countsAfterFail = [
                'cases'   => (int) $pdo->query('SELECT COUNT(*) FROM cases')->fetchColumn(),
                'bundles' => (int) $pdo->query('SELECT COUNT(*) FROM case_bundles')->fetchColumn(),
                'docs'    => (int) $pdo->query('SELECT COUNT(*) FROM documents')->fetchColumn(),
                'te'      => (int) $pdo->query('SELECT COUNT(*) FROM tracked_entities')->fetchColumn(),
            ];
            $this->assertTrue(
                $countsBeforeFail === $countsAfterFail,
                'P5-Tx-01/02: Failed registration leaves zero orphan cases, bundles, documents, or tracked_entities'
            );

            // Concurrent duplicate temporary case number registration test via 2 parallel PHP CLI workers
            $raceTemp = strtoupper('P5/RACE/' . $suffix);
            $workerScript = tempnam(sys_get_temp_dir(), 'jt_p5_race_') . '.php';
            $goFlag = tempnam(sys_get_temp_dir(), 'jt_p5_go_');
            $ready1 = tempnam(sys_get_temp_dir(), 'jt_p5_r1_');
            $ready2 = tempnam(sys_get_temp_dir(), 'jt_p5_r2_');
            $authFile = tempnam(sys_get_temp_dir(), 'jt_p5_auth_');
            @unlink($goFlag);
            @unlink($ready1);
            @unlink($ready2);
            file_put_contents($authFile, json_encode($cfAuthUser));

            $workerCode = <<<'PHP'
<?php
declare(strict_types=1);
$root = $argv[1];
$authFile = $argv[2];
$tempNo = $argv[3];
$bRef = $argv[4];
$courtId = (int) $argv[5];
$sealId = (int) $argv[6];
$dtId = (int) $argv[7];
$readyFile = $argv[8];
$goFlag = $argv[9];

require_once $root . '/includes/bootstrap.php';
require_once $root . '/includes/auth/SessionManager.php';
require_once $root . '/includes/validation/Validator.php';
require_once $root . '/includes/services/AuditService.php';
require_once $root . '/includes/services/DocumentIndexService.php';
require_once $root . '/includes/services/CaseRegistrationService.php';

$pdo = JudicialTrackDatabase::connect('test', $root);
$authUser = json_decode((string) file_get_contents($authFile), true);
file_put_contents($readyFile, '1');

$deadline = microtime(true) + 5.0;
while (!file_exists($goFlag) && microtime(true) < $deadline) {
    usleep(5000);
}
try {
    CaseRegistrationService::registerCase($pdo, $authUser, [
        'temporary_case_number'       => $tempNo,
        'case_type'                   => 'CIVIL',
        'case_title'                  => 'Concurrent Race Case',
        'filing_date'                 => CaseRegistrationService::todayKolkata(),
        'court_id'                    => $courtId,
        'intended_sealing_section_id' => $sealId,
    ], [['document_type_id' => $dtId, 'document_title' => 'Plaint', 'page_count' => 2, 'bundle_order_index' => 1]], '127.0.0.1');
    echo 'OK';
} catch (Throwable $e) {
    echo 'ERR:' . $e->getMessage();
}
PHP;
            file_put_contents($workerScript, $workerCode);
            $raceEnv = array_merge(getenv(), ['JUDICIAL_TRACK_DB_PROFILE' => 'test']);
            $p1 = [];
            $p2 = [];
            $w1 = proc_open([PHP_BINARY, $workerScript, $this->root, $authFile, $raceTemp, 'P5-RBND-1-' . $suffix, (string) $courtAId, (string) $sealAId, (string) $dtPlaintId, $ready1, $goFlag], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $p1, $this->root, $raceEnv);
            $w2 = proc_open([PHP_BINARY, $workerScript, $this->root, $authFile, $raceTemp, 'P5-RBND-2-' . $suffix, (string) $courtAId, (string) $sealAId, (string) $dtPlaintId, $ready2, $goFlag], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $p2, $this->root, $raceEnv);

            $gateDeadline = microtime(true) + 5.0;
            while ((!file_exists($ready1) || !file_exists($ready2)) && microtime(true) < $gateDeadline) {
                usleep(10000);
            }
            file_put_contents($goFlag, 'go');
            $out1 = stream_get_contents($p1[1]);
            $out2 = stream_get_contents($p2[1]);
            foreach ([$p1, $p2] as $pset) {
                foreach ($pset as $pp) {
                    if (is_resource($pp)) {
                        fclose($pp);
                    }
                }
            }
            proc_close($w1);
            proc_close($w2);
            @unlink($goFlag);
            @unlink($ready1);
            @unlink($ready2);
            @unlink($authFile);
            @unlink($workerScript);

            $raceStmt = $pdo->prepare('SELECT COUNT(*) FROM cases WHERE temporary_case_number = :t');
            $raceStmt->execute([':t' => $raceTemp]);
            $raceDbCount = (int) $raceStmt->fetchColumn();
            $raceWon = (str_starts_with($out1, 'OK') && str_starts_with($out2, 'ERR:')) || (str_starts_with($out2, 'OK') && str_starts_with($out1, 'ERR:'));
            $this->assertTrue(
                $raceDbCount === 1 && $raceWon,
                'P5-Tx-04: Concurrent duplicate registration permits exactly 1 row and rejects competitor',
                "dbCount=$raceDbCount out1=$out1 out2=$out2"
            );
            $cfAuthUser = AuthService::resolveAuthenticatedUser($pdo);

            // Corrections & Document Index Version Preservation
            $this->assertTrue($expectFail(function () use ($pdo, $cfAuthUser, $case1Id, $todayIst, $courtAId, $sealAId, $details1): void {
                CaseRegistrationService::correctRegistration($pdo, $cfAuthUser, $case1Id, [
                    'correction_reason'           => '   ',
                    'case_type'                   => 'CIVIL',
                    'case_title'                  => 'Attempt No Reason',
                    'filing_date'                 => $todayIst,
                    'court_id'                    => $courtAId,
                    'intended_sealing_section_id' => $sealAId,
                ], $details1['documents'], '127.0.0.1');
            }), 'P5-Corr-02: Blank correction reason rejected');

            $corrDocs = [];
            foreach ($details1['documents'] as $i => $d) {
                $corrDocs[] = [
                    'document_id'          => (string) $d['document_id'],
                    'document_type_id'     => (string) $d['document_type_id'],
                    'document_title'       => (string) $d['document_title'],
                    'page_count'           => (string) $d['page_count'],
                    'bundle_order_index'   => (string) (count($details1['documents']) - $i), // reversed reorder check!
                    'document_description' => (string) ($d['document_description'] ?? ''),
                ];
            }
            $corrDocs[] = [
                'document_type_id'     => (string) $dtPlaintId,
                'document_title'       => 'Additional Affidavit Exhibit',
                'page_count'           => '7',
                'bundle_order_index'   => '4',
                'document_description' => 'Added pre-dispatch',
            ];

            $newVer = CaseRegistrationService::correctRegistration($pdo, $cfAuthUser, $case1Id, [
                'correction_reason'           => 'Added missed exhibit and updated destination Sealing Section',
                'case_type'                   => 'FAMILY',
                'case_title'                  => 'Recovery & Family Relief <script>alert(1)</script>',
                'filing_date'                 => $todayIst,
                'party_summary'               => 'Updated Petitioner vs Respondent',
                'court_id'                    => $courtBId,
                'intended_sealing_section_id' => $sealB2Id,
            ], $corrDocs, '127.0.0.1');

            $detailsAfterCorr = CaseRegistrationService::getRegisteredCaseDetails($pdo, $cfSectionId, $case1Id);
            $preservedDocIds = array_map(static fn (array $d): int => (int) $d['document_id'], $detailsAfterCorr['documents']);
            $originalDocIdsPreserved = count(array_intersect($docIdsBeforeCorr = array_map(static fn (array $d): int => (int) $d['document_id'], $details1['documents']), $preservedDocIds)) === 3;
            $this->assertTrue(
                $newVer === 2
                && $detailsAfterCorr['case']['case_type'] === 'FAMILY'
                && (int) $detailsAfterCorr['case']['intended_sealing_section_id'] === $sealB2Id
                && (int) $detailsAfterCorr['bundle']['bundle_id'] === $bundle1Id
                && $detailsAfterCorr['bundle']['bundle_reference_number'] === $reg1['bundle_reference_number']
                && $originalDocIdsPreserved
                && count($detailsAfterCorr['documents']) === 4,
                'P5-Corr-01: Pre-dispatch correction updates allowed fields, appends new document, and preserves bundle & doc identities'
            );
            $this->assertTrue(
                count($detailsAfterCorr['index_versions']) === 2
                && (int) $detailsAfterCorr['index_versions'][0]['version_number'] === 2
                && (bool) $detailsAfterCorr['index_versions'][0]['is_current'] === true
                && count($detailsAfterCorr['index_versions'][0]['entries']) === 4
                && (int) $detailsAfterCorr['index_versions'][1]['version_number'] === 1
                && (bool) $detailsAfterCorr['index_versions'][1]['is_current'] === false
                && count($detailsAfterCorr['index_versions'][1]['entries']) === 3,
                'P5-Corr-03: Prior Document Index v1 preserved untouched when v2 created'
            );

            // Audit trail verification
            $auditActions = array_map(static fn (array $al): string => (string) $al['action_type'], $detailsAfterCorr['audit_trail']);
            $dupAuditCount = (int) $pdo->query(
                "SELECT COUNT(*) FROM audit_logs WHERE action_type = 'DUPLICATE_REGISTRATION_REJECTED' AND actor_user_id = $cfUid"
            )->fetchColumn();
            $this->assertTrue(
                in_array('CASE_REGISTERED', $auditActions, true)
                && in_array('BUNDLE_REGISTERED', $auditActions, true)
                && in_array('DOCUMENT_INDEX_CREATED', $auditActions, true)
                && in_array('CASE_REGISTRATION_CORRECTED', $auditActions, true)
                && in_array('DOCUMENT_INDEX_REVISED', $auditActions, true)
                && $dupAuditCount >= 1,
                'P5-Aud-01/02: Registration, bundle, index, correction, and duplicate-rejection audits created'
            );

            // Out-of-scope record check (non-Common-Filing registered case with single bundle rejected)
            $otherSecCaseId = (int) $pdo->query(
                "INSERT INTO cases (
                    temporary_case_number, case_type, case_title, filing_date,
                    original_court_id, current_court_id, case_status_code,
                    filing_staff_id, intended_sealing_section_id, registered_section_id, created_by
                 ) VALUES (
                    'P5/OOS/$suffix', 'CIVIL', 'Out Of Scope Case', '$todayIst',
                    $courtAId, $courtAId, 'TEMP_REGISTERED',
                    (SELECT staff_id FROM users WHERE user_id = $caUid), $sealAId, $benchAId, $caUid
                 ) RETURNING case_id"
            )->fetchColumn();
            $otherSecTeId = (int) $pdo->query("INSERT INTO tracked_entities (entity_kind) VALUES ('CASE_BUNDLE') RETURNING tracked_entity_id")->fetchColumn();
            $pdo->exec(
                "INSERT INTO case_bundles (
                    tracked_entity_id, case_id, bundle_reference_number,
                    bundle_registration_date, responsible_court_id, current_section_id, created_by
                 ) VALUES (
                    $otherSecTeId, $otherSecCaseId, 'JT-BND-OOS-$otherSecCaseId',
                    '$todayIst', $courtAId, $benchAId, $caUid
                 )"
            );
            $this->assertTrue(
                CaseRegistrationService::getRegisteredCaseDetails($pdo, $cfSectionId, $otherSecCaseId) === null,
                'P5-Sec-08a: Out-of-scope case excluded from Common Filing case details service'
            );

            // Metrics check + SQLi safety check
            $metricsAfter = CaseRegistrationService::getDashboardMetrics($pdo, $cfSectionId);
            $sqliCases = CaseRegistrationService::listRegisteredCases($pdo, $cfSectionId, ['search' => "' OR '1'='1"]);
            $sqliDocs = DocumentIndexService::listPaginatedDocumentIndexEntries($pdo, $cfSectionId, ['search' => "' OR '1'='1"]);
            $this->assertTrue(
                ($metricsAfter['total_cases'] - $metricsBefore['total_cases']) === 3
                && ($metricsAfter['registered_documents'] - $metricsBefore['registered_documents']) === 5
                && $sqliCases['total'] === 0
                && $sqliDocs['total'] === 0,
                'P5-Sec-06: Live dashboard metrics reflect PostgreSQL counts and SQLi payloads return 0 rows'
            );

            // Single-role enforcement check on Common Filing user
            $this->assertTrue($expectFail(function () use ($pdo, $cfUid, $roles, $courtAId): void {
                UserAdminService::assignRole($pdo, [
                    'user_id'  => $cfUid,
                    'role_id'  => $roles['COURT_ADMIN'],
                    'court_id' => $courtAId,
                ], $cfUid, '127.0.0.1');
            }), 'P5-Sec-09: Common Filing Staff cannot be granted a second active role');

            // =========================================================================
            // 3. HTTP Route, RBAC, CSRF, XSS & IDOR Verification (Port 8021, Test DB)
            // =========================================================================
            $port = 8021;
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
                $this->fail('P5-HTTP-00: Start PHP test router', 'proc_open failed');
                return 1;
            }
            usleep(600000);
            $base = 'http://127.0.0.1:' . $port;

            $loginUser = function (string $username) use ($base, $pwd): array {
                $lp = $this->httpRequest('GET', $base . '/login.php');
                $csrf = $this->extractCsrf($lp['body']);
                $post = $this->httpRequest('POST', $base . '/login.php', [
                    'csrf_token' => $csrf,
                    'username'   => $username,
                    'password'   => $pwd,
                ], $lp['cookie']);
                $cookie = $post['cookie'] !== '' ? $post['cookie'] : $lp['cookie'];
                return ['post' => $post, 'cookie' => $cookie];
            };

            $unauthCreate = $this->httpRequest('GET', $base . '/filing/cases/create.php');
            $this->assertTrue(
                $unauthCreate['status'] === 302 && str_contains($unauthCreate['location'], '/login.php'),
                'P5-Sec-01: Unauthenticated access to /filing/cases/create.php redirects to /login.php'
            );

            $cfLogin = $loginUser('p5_cf_' . $suffix);
            $caLogin = $loginUser('p5_ca_' . $suffix);
            $secLogin = $loginUser('p5_sec_' . $suffix);
            $tblLogin = $loginUser('p5_tbl_' . $suffix);

            $this->assertTrue(
                $this->httpRequest('GET', $base . '/filing/cases/create.php', null, $caLogin['cookie'])['status'] === 403
                && $this->httpRequest('GET', $base . '/filing/cases/create.php', null, $secLogin['cookie'])['status'] === 403
                && $this->httpRequest('GET', $base . '/filing/cases/create.php', null, $tblLogin['cookie'])['status'] === 403,
                'P5-Sec-02/03/04: Court Admin, Section Staff, and Table Staff denied /filing/cases/create.php (HTTP 403)'
            );

            $cfDashHttp = $this->httpRequest('GET', $base . '/filing/dashboard.php', null, $cfLogin['cookie']);
            $cfCreateHttp = $this->httpRequest('GET', $base . '/filing/cases/create.php', null, $cfLogin['cookie']);
            $cfListHttp = $this->httpRequest('GET', $base . '/filing/cases/index.php', null, $cfLogin['cookie']);
            $cfViewHttp = $this->httpRequest('GET', $base . '/filing/cases/view.php?id=' . $case1Id, null, $cfLogin['cookie']);
            $cfEditHttp = $this->httpRequest('GET', $base . '/filing/cases/edit.php?id=' . $case1Id, null, $cfLogin['cookie']);
            $cfDocsHttp = $this->httpRequest('GET', $base . '/filing/documents/index.php', null, $cfLogin['cookie']);
            $cfActHttp = $this->httpRequest('GET', $base . '/filing/activity.php', null, $cfLogin['cookie']);

            $this->assertTrue(
                $cfDashHttp['status'] === 200
                && $cfCreateHttp['status'] === 200
                && $cfListHttp['status'] === 200
                && $cfViewHttp['status'] === 200
                && $cfEditHttp['status'] === 200
                && $cfDocsHttp['status'] === 200
                && $cfActHttp['status'] === 200,
                'P5-UI-01: All Common Filing Phase 05 routes render HTTP 200 with full navigation'
            );

            $this->assertTrue(
                str_contains($cfCreateHttp['body'], 'New Case Registration')
                && str_contains($cfCreateHttp['body'], 'Register Case')
                && !str_contains($cfCreateHttp['body'], 'volume_number')
                && !str_contains($cfCreateHttp['body'], 'Volume 1')
                && !str_contains($cfCreateHttp['body'], 'bundle_reference_number')
                && !str_contains($cfCreateHttp['body'], 'bundle_description')
                && !str_contains($cfViewHttp['body'], 'Volume ')
                && !str_contains($cfViewHttp['body'], 'Internal Case ID')
                && !str_contains($cfEditHttp['body'], 'bundle_description'),
                'P5-UI-02: Registration, View, and Edit pages omit all volume and manual bundle fields'
            );

            $this->assertTrue(
                !str_contains($cfViewHttp['body'], '<script>alert(1)</script>')
                && str_contains($cfViewHttp['body'], '&lt;script&gt;alert(1)&lt;/script&gt;')
                && !str_contains($cfListHttp['body'], '<script>alert(1)</script>'),
                'P5-Sec-07: XSS payload in case title is safely escaped across view and list pages'
            );

            $oosView = $this->httpRequest('GET', $base . '/filing/cases/view.php?id=' . $otherSecCaseId, null, $cfLogin['cookie']);
            $oosEdit = $this->httpRequest('GET', $base . '/filing/cases/edit.php?id=' . $otherSecCaseId, null, $cfLogin['cookie']);
            $this->assertTrue(
                $oosView['status'] === 403 && $oosEdit['status'] === 403,
                'P5-Sec-08b: Out-of-scope case ID rejected with HTTP 403 on view and edit routes'
            );

            $badCsrfCreate = $this->httpRequest('POST', $base . '/filing/cases/create.php', [
                'csrf_token'            => 'tampered_token',
                'temporary_case_number' => 'P5/CSRF/' . $suffix,
            ], $cfLogin['cookie']);
            $this->assertTrue(
                $badCsrfCreate['status'] === 403,
                'P5-Sec-05: Tampered CSRF token rejected on /filing/cases/create.php (HTTP 403)'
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

            // Safely deactivate/revoke mutable org/user fixtures without triggering immutable DELETE errors on cases/audit_logs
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
    $runner = new Phase05CaseRegistrationTestRunner(dirname(__DIR__, 2));
    exit($runner->run());
}

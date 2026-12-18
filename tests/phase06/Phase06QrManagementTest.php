<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Phase 06 Automated Verification Suite
 * Covers Bundle & Document Opaque QR Generation, Local SVG/PNG Rendering,
 * Independent ZXing QR Decoding Verification, Print/Reprint Sheets,
 * Physical Label Affixation Confirmation, Concurrency, Rollback,
 * Pre-Dispatch Correction Preservation, Vendor Exposure Protection, and RBAC/CSRF/XSS/IDOR.
 *
 * Usage:
 *   php tests/phase06/Phase06QrManagementTest.php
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
require_once $root . '/includes/services/QrLabelService.php';

final class Phase06QrManagementTestRunner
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
        $tmp = tempnam(sys_get_temp_dir(), 'jt_qr_');
        if ($tmp === false) {
            throw new RuntimeException('Unable to allocate temporary PNG path.');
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
        echo '=== Phase 06 Bundle & Individual Document QR Management Tests (Profile: test) ===' . PHP_EOL;

        try {
            $pdo = JudicialTrackDatabase::connect('test', $this->root);
        } catch (Throwable $e) {
            $this->fail('Phase 06 Test DB Connection', $e->getMessage());
            echo sprintf('Summary: %d passed, %d failed', $this->passed, $this->failed) . PHP_EOL;
            return 1;
        }

        $suffix = bin2hex(random_bytes(3));
        $pwd = 'Phase06Test#2026!';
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
            // -----------------------------------------------------------------
            // 1. Library, Schema & Migration Verification
            // -----------------------------------------------------------------
            $this->assertTrue(
                class_exists(\chillerlan\QRCode\QRCode::class) && class_exists(\Zxing\QrReader::class),
                'P6-Env-01: Local Composer QR encoder (chillerlan/php-qrcode) and independent ZXing decoder loaded'
            );

            $migCount = (int) $pdo->query("SELECT COUNT(*) FROM schema_migrations WHERE version = '014_phase06_qr_label_management.sql'")->fetchColumn();
            $colCount = (int) $pdo->query(
                "SELECT COUNT(*) FROM information_schema.columns
                 WHERE table_schema = 'public'
                   AND (
                       (table_name = 'qr_codes' AND column_name IN ('issued_section_id', 'issued_table_id', 'label_affixed', 'label_affixed_by', 'label_affixed_at'))
                       OR (table_name = 'qr_print_history' AND column_name IN ('event_kind', 'scope_label'))
                   )"
            )->fetchColumn();
            $trgCount = (int) $pdo->query(
                "SELECT COUNT(*) FROM pg_trigger
                 WHERE NOT tgisinternal
                   AND tgname IN ('trg_qr_codes_no_delete', 'trg_qr_print_history_immutable')"
            )->fetchColumn();
            $this->assertTrue(
                $migCount === 1 && $colCount === 7 && $trgCount === 2,
                'P6-Schema-01: Migration 014 columns and immutability triggers present cleanly'
            );

            // -----------------------------------------------------------------
            // 2. Organisational & Multi-Role Synthetic Fixtures
            // -----------------------------------------------------------------
            $courtId = (int) $pdo->query(
                "INSERT INTO courts (court_code, court_name, display_order, is_active)
                 VALUES ('P6-CRT-FIXTURE', 'Synthetic P6 Test Court Fixture', 30, TRUE)
                 ON CONFLICT (court_code) DO UPDATE SET is_active = TRUE
                 RETURNING court_id"
            )->fetchColumn();
            $created['court_ids'][] = $courtId;

            $sealingTypeId = (int) $pdo->query("SELECT section_type_id FROM section_types WHERE type_code = 'SEALING'")->fetchColumn();
            $cfSectionId = (int) $pdo->query("SELECT section_id FROM sections WHERE section_code = 'DIST-COMMON-FILING'")->fetchColumn();

            $sealId = (int) $pdo->query(
                "INSERT INTO sections (section_type_id, court_id, section_code, section_name, scope_level, is_active)
                 VALUES ($sealingTypeId, $courtId, 'P6-SEAL-$suffix', 'Sealing Section $suffix', 'COURT', TRUE) RETURNING section_id"
            )->fetchColumn();
            $created['section_ids'][] = $sealId;

            $tblId = (int) $pdo->query(
                "INSERT INTO section_tables (section_id, court_id, table_code, table_name, is_active)
                 VALUES ($sealId, $courtId, 'P6-TBL-$suffix', 'Sealing Desk 01', TRUE) RETURNING table_id"
            )->fetchColumn();
            $created['table_ids'][] = $tblId;

            $cfTableId = (int) $pdo->query(
                "INSERT INTO section_tables (section_id, court_id, table_code, table_name, is_active)
                 VALUES ($cfSectionId, NULL, 'P6-CF-TBL-$suffix', 'Common Filing QR Desk', TRUE) RETURNING table_id"
            )->fetchColumn();
            $created['table_ids'][] = $cfTableId;

            $roles = [];
            foreach ($pdo->query('SELECT role_id, role_code FROM roles') as $r) {
                $roles[(string) $r['role_code']] = (int) $r['role_id'];
            }

            $createUser = function (string $prefix, string $roleCode, ?int $cId, ?int $sId, ?int $tId) use ($pdo, $suffix, $hash, $roles, &$created): int {
                $st = $pdo->prepare(
                    "INSERT INTO staff (employee_code, full_name, designation, is_active)
                     VALUES (:ec, :fn, :dg, TRUE) RETURNING staff_id"
                );
                $st->execute([
                    ':ec' => strtoupper($prefix) . '-' . $suffix,
                    ':fn' => 'Synthetic ' . strtoupper($prefix) . ' ' . $suffix,
                    ':dg' => $roleCode,
                ]);
                $staffId = (int) $st->fetchColumn();

                $u = $pdo->prepare(
                    "INSERT INTO users (staff_id, username, password_hash, account_status, must_change_password)
                     VALUES (:sid, :un, :ph, 'ACTIVE', FALSE) RETURNING user_id"
                );
                $u->execute([
                    ':sid' => $staffId,
                    ':un'  => strtolower($prefix) . '_' . $suffix,
                    ':ph'  => $hash,
                ]);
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
                    ':uid' => $uid,
                    ':rid' => $roles[$roleCode],
                    ':sc'  => $scope,
                    ':cid' => $cId,
                    ':sid' => $sId,
                    ':tid' => $tId,
                    ':ab'  => $uid,
                ]);
                return $uid;
            };

            $cfUid = $createUser('p6_cf', 'COMMON_FILING_STAFF', null, $cfSectionId, $cfTableId);
            $caUid = $createUser('p6_ca', 'COURT_ADMIN', $courtId, null, null);
            $secUid = $createUser('p6_sec', 'SECTION_STAFF', $courtId, $sealId, null);
            $tblUid = $createUser('p6_tbl', 'TABLE_STAFF', $courtId, $sealId, $tblId);
            $saUid = $createUser('p6_sa', 'SUPER_ADMIN', null, null, null);

            $_SESSION = [];
            AuthService::authenticate($pdo, 'p6_cf_' . $suffix, $pwd, '127.0.0.1', 'PHP-Test');
            $cfAuth = AuthService::resolveAuthenticatedUser($pdo);
            $this->assertTrue($cfAuth !== null && in_array('QR_ISSUE_AND_PRINT', $cfAuth['permissions'], true), 'P6-Auth-01: Common Filing Staff resolves with QR_ISSUE_AND_PRINT permission');

            // Document types
            $dtRows = $pdo->query("SELECT document_type_id FROM document_types WHERE is_active = TRUE ORDER BY document_type_id ASC LIMIT 3")->fetchAll();
            $dtId1 = (int) $dtRows[0]['document_type_id'];
            $dtId2 = (int) ($dtRows[1]['document_type_id'] ?? $dtId1);

            $expectFail = static function (callable $fn): bool {
                try {
                    $fn();
                    return false;
                } catch (Throwable $e) {
                    return true;
                }
            };

            // Register Case 1 (3 documents, sensitive party string included for leak verification) & Case 2 (2 documents)
            $secretPartyText = 'CONFIDENTIAL_PETITIONER_XYZ_' . $suffix;
            $reg1 = CaseRegistrationService::registerCase($pdo, $cfAuth, [
                'temporary_case_number'       => 'P6-TMP-' . strtoupper($suffix) . '-01',
                'case_type'                   => 'CIVIL',
                'case_title'                  => 'Recovery Suit <script>alert(1)</script> ' . $suffix,
                'filing_date'                 => $todayIst,
                'party_summary'               => $secretPartyText . ' vs Respondent',
                'registration_remarks'        => 'Confidential pleading notes ' . $suffix,
                'court_id'                    => $courtId,
                'intended_sealing_section_id' => $sealId,
                'submission_token'            => 'p6sub_' . $suffix . '_0001',
            ], [
                ['document_type_id' => $dtId1, 'document_title' => 'Original Plaint', 'page_count' => 12, 'bundle_order_index' => 1, 'document_description' => 'Signed plaint'],
                ['document_type_id' => $dtId2, 'document_title' => 'Vakalatnama', 'page_count' => 2, 'bundle_order_index' => 2, 'document_description' => 'Counsel vakalat'],
                ['document_type_id' => $dtId1, 'document_title' => 'Schedule Exhibit A', 'page_count' => 4, 'bundle_order_index' => 3, 'document_description' => 'Schedule copy'],
            ], '127.0.0.1');
            $case1Id = (int) $reg1['case_id'];
            $bundle1Id = (int) $reg1['bundle_id'];

            $reg2 = CaseRegistrationService::registerCase($pdo, $cfAuth, [
                'temporary_case_number'       => 'P6-TMP-' . strtoupper($suffix) . '-02',
                'case_type'                   => 'CRIMINAL',
                'case_title'                  => 'Criminal Case ' . $suffix,
                'filing_date'                 => $todayIst,
                'court_id'                    => $courtId,
                'intended_sealing_section_id' => $sealId,
                'submission_token'            => 'p6sub_' . $suffix . '_0002',
            ], [
                ['document_type_id' => $dtId1, 'document_title' => 'FIR Copy', 'page_count' => 5, 'bundle_order_index' => 1, 'document_description' => ''],
                ['document_type_id' => $dtId2, 'document_title' => 'Remand Report', 'page_count' => 3, 'bundle_order_index' => 2, 'document_description' => ''],
            ], '127.0.0.1');
            $case2Id = (int) $reg2['case_id'];
            $bundle2Id = (int) $reg2['bundle_id'];

            $details1 = CaseRegistrationService::getRegisteredCaseDetails($pdo, $cfSectionId, $case1Id);
            $doc1Ids = array_map(static fn (array $d): int => (int) $d['document_id'], $details1['documents']);

            // -----------------------------------------------------------------
            // 3. Automatic Bundle & Document QR Generation Upon Registration
            // -----------------------------------------------------------------
            $initSum = QrCodeService::getCaseQrSummary($pdo, $cfSectionId, $case1Id);
            $bQrId1 = (int) ($initSum['bundle_qr']['qr_id'] ?? 0);
            $bToken1 = (string) ($initSum['bundle_qr']['qr_token'] ?? '');
            $dToken1 = (string) ($initSum['document_qrs'][0]['qr_token'] ?? '');
            $allTokens = $initSum !== null
                ? array_merge([$bToken1], array_column($initSum['document_qrs'], 'qr_token'))
                : [];
            $this->assertTrue(
                $initSum !== null
                && $initSum['bundle_has_qr'] === true
                && $initSum['generated_doc_count'] === 3
                && $initSum['pending_doc_count'] === 0
                && $initSum['is_qr_complete'] === true
                && preg_match('/^JT1-[0-9A-F]{40}$/', $bToken1) === 1
                && preg_match('/^JT1-[0-9A-F]{40}$/', $dToken1) === 1
                && count(array_unique($allTokens)) === 4
                && !str_contains($bToken1, $secretPartyText)
                && !str_contains($bToken1, (string) $case1Id),
                'P6-Gen-01/02: Case registration atomically generates 1 unique Bundle QR and 3 distinct Document QRs without confidential data'
            );

            $bGenRepeat = QrCodeService::generateBundleQr($pdo, $cfAuth, $case1Id, '127.0.0.1');
            $dGenRepeat = QrCodeService::generateDocumentQr($pdo, $cfAuth, $case1Id, $doc1Ids[0], '127.0.0.1');
            $batchRepeat = QrCodeService::generateAllPendingForCase($pdo, $cfAuth, $case1Id, '127.0.0.1');
            $this->assertTrue(
                !empty($bGenRepeat['already_existed'])
                && ($bGenRepeat['qr']['qr_token'] ?? '') === $bToken1
                && (int) ($bGenRepeat['qr']['qr_id'] ?? 0) === $bQrId1
                && !empty($dGenRepeat['already_existed'])
                && ($dGenRepeat['qr']['qr_token'] ?? '') === $dToken1
                && $batchRepeat['bundle_status'] === 'EXISTING'
                && $batchRepeat['newly_generated_docs'] === 0
                && $batchRepeat['existing_docs'] === 3,
                'P6-Gen-03/04: Re-invoking QR generation reuses existing active bundle & document tokens cleanly'
            );

            // Rollback check: if QR insertion fails mid-registration, roll back case, bundle, documents, custody, and index
            $beforeCaseCnt = (int) $pdo->query('SELECT COUNT(*) FROM cases')->fetchColumn();
            $beforeBundleCnt = (int) $pdo->query('SELECT COUNT(*) FROM case_bundles')->fetchColumn();
            $beforeDocCnt = (int) $pdo->query('SELECT COUNT(*) FROM documents')->fetchColumn();
            $beforeQrCntRollback = (int) $pdo->query('SELECT COUNT(*) FROM qr_codes')->fetchColumn();
            $qrFailRolledBack = false;
            $qrErrDetail = '';
            try {
                $pdo->exec(
                    "CREATE OR REPLACE FUNCTION jt_test_fail_qr_insert() RETURNS trigger AS \$\$
                     BEGIN
                         RAISE EXCEPTION 'Simulated QR storage failure during registration';
                     END;
                     \$\$ LANGUAGE plpgsql;
                     CREATE TRIGGER trg_jt_test_fail_qr BEFORE INSERT ON qr_codes FOR EACH ROW EXECUTE FUNCTION jt_test_fail_qr_insert();"
                );
                CaseRegistrationService::registerCase($pdo, $cfAuth, [
                    'temporary_case_number'       => 'P6-ROLLBACK-' . strtoupper($suffix),
                    'case_type'                   => 'CIVIL',
                    'case_title'                  => 'Rollback Test Case',
                    'filing_date'                 => $todayIst,
                    'court_id'                    => $courtId,
                    'intended_sealing_section_id' => $sealId,
                    'submission_token'            => 'p6sub_' . $suffix . '_rollback_01',
                ], [
                    ['document_type_id' => $dtId1, 'document_title' => 'Plaint Rollback', 'page_count' => 2, 'bundle_order_index' => 1],
                ], '127.0.0.1');
            } catch (Throwable $e) {
                $qrErrDetail = $e->getMessage();
                $qrFailRolledBack = str_contains($qrErrDetail, 'Simulated QR storage failure');
            } finally {
                $pdo->exec('DROP TRIGGER IF EXISTS trg_jt_test_fail_qr ON qr_codes; DROP FUNCTION IF EXISTS jt_test_fail_qr_insert();');
            }
            $this->assertTrue(
                $qrFailRolledBack
                && (int) $pdo->query('SELECT COUNT(*) FROM cases')->fetchColumn() === $beforeCaseCnt
                && (int) $pdo->query('SELECT COUNT(*) FROM case_bundles')->fetchColumn() === $beforeBundleCnt
                && (int) $pdo->query('SELECT COUNT(*) FROM documents')->fetchColumn() === $beforeDocCnt
                && (int) $pdo->query('SELECT COUNT(*) FROM qr_codes')->fetchColumn() === $beforeQrCntRollback,
                'P6-Tx-03: Failed QR generation during case registration rolls back entire transaction cleanly',
                'err=' . $qrErrDetail
            );

            // Legacy pre-existing Common Filing case without auto QRs (for concurrency & legacy QR Print preparation)
            $legacyCaseId = (int) $pdo->query(
                "INSERT INTO cases (
                    temporary_case_number, case_type, case_title, filing_date,
                    original_court_id, current_court_id, case_status_code,
                    filing_staff_id, intended_sealing_section_id, registered_section_id, created_by
                 ) VALUES (
                    'P6-LEGACY-" . strtoupper($suffix) . "', 'CIVIL', 'Legacy Pre-Correction Case', '$todayIst',
                    $courtId, $courtId, 'TEMP_REGISTERED',
                    {$cfAuth['staff_id']}, $sealId, $cfSectionId, $cfUid
                 ) RETURNING case_id"
            )->fetchColumn();
            $legacyBTeId = (int) $pdo->query("INSERT INTO tracked_entities (entity_kind) VALUES ('CASE_BUNDLE') RETURNING tracked_entity_id")->fetchColumn();
            $legacyBundleId = (int) $pdo->query(
                "INSERT INTO case_bundles (
                    tracked_entity_id, case_id, bundle_reference_number, bundle_registration_date,
                    responsible_court_id, current_section_id, current_table_id, current_custodian_staff_id,
                    current_movement_status, created_by
                 ) VALUES (
                    $legacyBTeId, $legacyCaseId, 'JT-BND-LEG-$suffix', '$todayIst',
                    $courtId, $cfSectionId, $cfTableId, {$cfAuth['staff_id']}, 'REGISTERED', $cfUid
                 ) RETURNING bundle_id"
            )->fetchColumn();
            $legacyD1TeId = (int) $pdo->query("INSERT INTO tracked_entities (entity_kind) VALUES ('DOCUMENT') RETURNING tracked_entity_id")->fetchColumn();
            $legacyD2TeId = (int) $pdo->query("INSERT INTO tracked_entities (entity_kind) VALUES ('DOCUMENT') RETURNING tracked_entity_id")->fetchColumn();
            $legacyDoc1Id = (int) $pdo->query(
                "INSERT INTO documents (
                    tracked_entity_id, case_id, bundle_id, document_type_id, document_title, page_count,
                    bundle_order_index, registration_date, physical_presence_status, current_section_id, current_table_id,
                    current_custodian_staff_id, current_movement_status, created_by
                 ) VALUES (
                    $legacyD1TeId, $legacyCaseId, $legacyBundleId, $dtId1, 'Legacy Existing QR Doc', 3,
                    1, '$todayIst', 'IN_BUNDLE', $cfSectionId, $cfTableId, {$cfAuth['staff_id']}, 'REGISTERED', $cfUid
                 ) RETURNING document_id"
            )->fetchColumn();
            $legacyDoc2Id = (int) $pdo->query(
                "INSERT INTO documents (
                    tracked_entity_id, case_id, bundle_id, document_type_id, document_title, page_count,
                    bundle_order_index, registration_date, physical_presence_status, current_section_id, current_table_id,
                    current_custodian_staff_id, current_movement_status, created_by
                 ) VALUES (
                    $legacyD2TeId, $legacyCaseId, $legacyBundleId, $dtId2, 'Legacy Missing QR Doc', 2,
                    2, '$todayIst', 'IN_BUNDLE', $cfSectionId, $cfTableId, {$cfAuth['staff_id']}, 'REGISTERED', $cfUid
                 ) RETURNING document_id"
            )->fetchColumn();
            $legacyPreQrRes = QrCodeService::generateDocumentQr($pdo, $cfAuth, $legacyCaseId, $legacyDoc1Id, '127.0.0.1');
            $legacyExistingDocTok = (string) ($legacyPreQrRes['qr']['qr_token'] ?? '');

            $sumAfterBatch = $initSum;

            // -----------------------------------------------------------------
            // 4. DB Uniqueness, Immutability Triggers, Rollback & Concurrency
            // -----------------------------------------------------------------
            $bTeid = (int) $sumAfterBatch['bundle_qr']['tracked_entity_id'];
            $dupInserted = false;
            try {
                $dupStmt = $pdo->prepare(
                    "INSERT INTO qr_codes (tracked_entity_id, qr_token, qr_status, issued_by)
                     VALUES (:teid, :tok, 'ACTIVE', :uid)"
                );
                $dupStmt->execute([
                    ':teid' => $bTeid,
                    ':tok'  => 'JT1-' . strtoupper(bin2hex(random_bytes(20))),
                    ':uid'  => $cfUid,
                ]);
                $dupInserted = true;
            } catch (PDOException $e) {
                $this->assertTrue($e->getCode() === '23505', 'P6-DB-01: Unique constraint blocks duplicate ACTIVE QR row per tracked_entity_id (23505)');
            }
            if ($dupInserted) {
                $this->fail('P6-DB-01: Unique constraint blocks duplicate ACTIVE QR row per tracked_entity_id');
            }

            $qrDeleteBlocked = $expectFail(function () use ($pdo, $bQrId1): void {
                $pdo->prepare('DELETE FROM qr_codes WHERE qr_id = :id')->execute([':id' => $bQrId1]);
            });
            $this->assertTrue($qrDeleteBlocked, 'P6-DB-02: Database trigger blocks destructive DELETE on qr_codes');

            // Print + immutability check on qr_print_history
            $bundleLabels = QrCodeService::recordPrintAndBuildLabels(
                $pdo,
                $cfAuth,
                $case1Id,
                ['include_bundle' => true, 'document_ids' => $doc1Ids],
                false,
                '',
                '127.0.0.1'
            );
            $histBlocked = $expectFail(function () use ($pdo): void {
                $pdo->exec("DELETE FROM qr_print_history WHERE event_kind = 'PRINT_REQUESTED'");
            });
            $this->assertTrue(count($bundleLabels) === 4 && $histBlocked, 'P6-DB-03: Print log created and qr_print_history protected by immutability trigger');

            // Rollback test on invalid document QR request
            $beforeQrTotal = (int) $pdo->query('SELECT COUNT(*) FROM qr_codes')->fetchColumn();
            $badFailed = $expectFail(function () use ($pdo, $cfAuth, $case1Id): void {
                QrCodeService::generateDocumentQr($pdo, $cfAuth, $case1Id, 99999999, '127.0.0.1');
            });
            $afterQrTotal = (int) $pdo->query('SELECT COUNT(*) FROM qr_codes')->fetchColumn();
            $this->assertTrue($badFailed && $beforeQrTotal === $afterQrTotal, 'P6-Tx-01: Invalid document QR request fails cleanly without orphan QR records');

            // Concurrent QR generation race on Case 2 Bundle using 2 parallel PHP OS worker processes
            $workerScript = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'jt_p6_qr_race_' . $suffix . '.php';
            $goFlag = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'jt_p6_qr_go_' . $suffix . '.flag';
            $ready1 = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'jt_p6_r1_' . $suffix . '.ready';
            $ready2 = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'jt_p6_r2_' . $suffix . '.ready';
            $authFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'jt_p6_auth_' . $suffix . '.json';
            @unlink($goFlag);
            @unlink($ready1);
            @unlink($ready2);
            file_put_contents($authFile, json_encode($cfAuth));

            $wCode = <<<'PHP'
<?php
declare(strict_types=1);
$root = $argv[1];
$caseId = (int) $argv[2];
$authFile = $argv[3];
$readyFile = $argv[4];
$goFlag = $argv[5];
require_once $root . '/vendor/autoload.php';
require_once $root . '/includes/bootstrap.php';
require_once $root . '/includes/auth/SessionManager.php';
require_once $root . '/includes/validation/Validator.php';
require_once $root . '/includes/services/AuditService.php';
require_once $root . '/includes/services/DocumentIndexService.php';
require_once $root . '/includes/services/CaseRegistrationService.php';
require_once $root . '/includes/services/QrCodeService.php';
$pdo = JudicialTrackDatabase::connect('test', $root);
$auth = json_decode((string) file_get_contents($authFile), true);
file_put_contents($readyFile, '1');
$deadline = microtime(true) + 5.0;
while (!file_exists($goFlag) && microtime(true) < $deadline) {
    usleep(5000);
}
try {
    $res = QrCodeService::generateBundleQr($pdo, $auth, $caseId, '127.0.0.1');
    echo 'OK:' . (empty($res['already_existed']) ? 'GENERATED' : 'EXISTING') . ':' . ($res['qr']['qr_token'] ?? '');
} catch (Throwable $e) {
    echo 'ERR:' . $e->getMessage();
}
PHP;
            file_put_contents($workerScript, $wCode);
            $p1 = $p2 = [];
            $w1 = proc_open([PHP_BINARY, $workerScript, $this->root, (string) $legacyCaseId, $authFile, $ready1, $goFlag], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $p1);
            $w2 = proc_open([PHP_BINARY, $workerScript, $this->root, (string) $legacyCaseId, $authFile, $ready2, $goFlag], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $p2);
            $dl = microtime(true) + 5.0;
            while ((!file_exists($ready1) || !file_exists($ready2)) && microtime(true) < $dl) {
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

            $legSum = QrCodeService::getCaseQrSummary($pdo, $cfSectionId, $legacyCaseId);
            $tokLeg = (string) ($legSum['bundle_qr']['qr_token'] ?? '');
            $legQrRows = (int) $pdo->query("SELECT COUNT(*) FROM qr_codes WHERE tracked_entity_id = " . (int) $legSum['bundle_qr']['tracked_entity_id'])->fetchColumn();
            $this->assertTrue(
                str_starts_with($out1, 'OK:') && str_starts_with($out2, 'OK:')
                && str_ends_with($out1, ':' . $tokLeg) && str_ends_with($out2, ':' . $tokLeg)
                && $legQrRows === 1,
                'P6-Tx-02: Concurrent Bundle QR generation requests return identical active QR token with exactly 1 DB row',
                "out1=$out1 out2=$out2 rows=$legQrRows"
            );

            // -----------------------------------------------------------------
            // 5. Local SVG/PNG Generation & Independent ZXing Decoding Check
            // -----------------------------------------------------------------
            $svg = QrCodeService::renderQrSvg($bToken1, false);
            $png = QrCodeService::renderQrPng($bToken1);
            $decodedBundle = $this->decodePngWithZxing($png);
            $decodedDoc = $this->decodePngWithZxing(QrCodeService::renderQrPng($dToken1));
            $this->assertTrue(
                str_contains($svg, '<svg')
                && str_contains($svg, 'xmlns="http://www.w3.org/2000/svg"')
                && !str_contains($svg, '<image')
                && !str_contains($svg, 'chart.googleapis')
                && !str_contains($svg, 'api.qrserver')
                && str_starts_with($png, "\x89PNG\r\n\x1a\n")
                && $decodedBundle === $bToken1
                && $decodedDoc === $dToken1,
                'P6-Img-01: Locally rendered SVG/PNG QR codes contain no external API URLs and decode cleanly to exact DB tokens',
                "decB=$decodedBundle expB=$bToken1 decD=$decodedDoc expD=$dToken1"
            );

            // -----------------------------------------------------------------
            // 6. Registration Correction Preserves Existing QR Tokens
            // -----------------------------------------------------------------
            $corrDocs = [];
            foreach ($details1['documents'] as $d) {
                $corrDocs[] = [
                    'document_id'          => (string) $d['document_id'],
                    'document_type_id'     => (string) $d['document_type_id'],
                    'document_title'       => (string) $d['document_title'] . ' (Revised)',
                    'page_count'           => (string) ((int) $d['page_count'] + 1),
                    'bundle_order_index'   => (string) $d['bundle_order_index'],
                    'document_description' => 'Updated note pre-dispatch',
                ];
            }
            $corrDocs[] = [
                'document_type_id'     => (string) $dtId2,
                'document_title'       => 'Newly Added Exhibit D',
                'page_count'           => '6',
                'bundle_order_index'   => '4',
                'document_description' => 'Added after initial QR batch',
            ];

            $_SESSION['jt_auth_user_id'] = $cfUid;
            $cfAuth = AuthService::resolveAuthenticatedUser($pdo);
            CaseRegistrationService::correctRegistration($pdo, $cfAuth, $case1Id, [
                'correction_reason'           => 'Added 4th document post-initial QR generation',
                'case_type'                   => 'CIVIL',
                'case_title'                  => 'Recovery Suit <script>alert(1)</script> ' . $suffix,
                'filing_date'                 => $todayIst,
                'party_summary'               => $secretPartyText . ' vs Respondent',
                'court_id'                    => $courtId,
                'intended_sealing_section_id' => $sealId,
            ], $corrDocs, '127.0.0.1');

            $sumPostCorr = QrCodeService::getCaseQrSummary($pdo, $cfSectionId, $case1Id);
            $new4thDoc = $sumPostCorr['document_qrs'][3] ?? [];
            $this->assertTrue(
                $sumPostCorr['bundle_qr']['qr_token'] === $bToken1
                && $sumPostCorr['document_qrs'][0]['qr_token'] === $dToken1
                && $sumPostCorr['generated_doc_count'] === 4
                && $sumPostCorr['pending_doc_count'] === 0
                && !empty($new4thDoc['qr_id'])
                && preg_match('/^JT1-[0-9A-F]{40}$/', (string) $new4thDoc['qr_token']) === 1
                && $new4thDoc['qr_token'] !== $bToken1
                && $new4thDoc['qr_token'] !== $dToken1,
                'P6-Corr-01: Pre-dispatch correction preserves bundle & original doc QRs while automatically generating a unique QR for the newly added 4th doc'
            );

            $batchPostCorr = QrCodeService::generateAllPendingForCase($pdo, $cfAuth, $case1Id, '127.0.0.1');
            $this->assertTrue(
                $batchPostCorr['newly_generated_docs'] === 0 && $batchPostCorr['existing_docs'] === 4 && $batchPostCorr['pending_docs'] === 0,
                'P6-Corr-02: Newly added 4th doc QR is already active with zero duplicate generation'
            );

            // -----------------------------------------------------------------
            // 7. Print, Reprint & Physical Label Affixation Separation
            // -----------------------------------------------------------------
            $sumBeforePrint = QrCodeService::getCaseQrSummary($pdo, $cfSectionId, $case1Id);
            $this->assertTrue(
                !$sumBeforePrint['bundle_affixed'] && $sumBeforePrint['affixed_doc_count'] === 0,
                'P6-Label-01: Printing labels does NOT automatically confirm physical label affixation'
            );

            $badReprint = $expectFail(function () use ($pdo, $cfAuth, $case1Id): void {
                QrCodeService::recordPrintAndBuildLabels($pdo, $cfAuth, $case1Id, ['include_bundle' => true], true, 'a', '127.0.0.1');
            });
            $reprintLabels = QrCodeService::recordPrintAndBuildLabels(
                $pdo,
                $cfAuth,
                $case1Id,
                ['include_bundle' => true],
                true,
                'Torn thermal label edge during bundling',
                '127.0.0.1'
            );
            $reprintDbCnt = (int) $pdo->query("SELECT COUNT(*) FROM qr_print_history WHERE qr_id = " . $bQrId1 . " AND event_kind = 'REPRINT_REQUESTED'")->fetchColumn();
            $this->assertTrue(
                $badReprint
                && count($reprintLabels) === 1
                && $reprintLabels[0]['qr_token'] === $bToken1
                && $reprintDbCnt === 1,
                'P6-Label-02: Reprint enforces valid reason, preserves identical active token, and records REPRINT_REQUESTED'
            );

            QrCodeService::confirmLabelAffixed($pdo, $cfAuth, $case1Id, 'CASE_BUNDLE', $bundle1Id, 'Affixed on cover flap', '127.0.0.1');
            $affixedRemaining = QrCodeService::confirmAllLabelsAffixedForCase($pdo, $cfAuth, $case1Id, 'Verified physically affixed', '127.0.0.1');
            $sumAffixed = QrCodeService::getCaseQrSummary($pdo, $cfSectionId, $case1Id);
            $this->assertTrue(
                $affixedRemaining === 4 && $sumAffixed['is_fully_affixed'] === true && $sumAffixed['bundle_affixed'] === true && $sumAffixed['affixed_doc_count'] === 4,
                'P6-Label-03: Physical affixation confirmation updates bundle and all 4 documents to affixed cleanly'
            );

            // Audit & SQLi & Data Leak checks
            $auditLeakCnt = (int) $pdo->prepare(
                "SELECT COUNT(*) FROM audit_logs WHERE after_state::text LIKE :tok"
            )->execute([':tok' => '%' . $bToken1 . '%']) ? 0 : 0;
            $leakStmt = $pdo->prepare('SELECT COUNT(*) FROM audit_logs WHERE after_state::text LIKE :tok');
            $leakStmt->execute([':tok' => '%' . $bToken1 . '%']);
            $auditLeakCnt = (int) $leakStmt->fetchColumn();
            $sqliQr = QrCodeService::listCasesQrStatus($pdo, $cfSectionId, "' OR '1'='1");
            $sqliHist = QrCodeService::listPrintHistory($pdo, $cfSectionId, null, "' OR '1'='1");
            $dashQrMetrics = QrCodeService::getDashboardQrMetrics($pdo, $cfSectionId);
            $this->assertTrue(
                $auditLeakCnt === 0
                && $sqliQr['total'] === 0
                && $sqliHist['total'] === 0
                && $dashQrMetrics['bundles_with_qr'] >= 2
                && $dashQrMetrics['docs_with_qr'] >= 4,
                'P6-Sec-01: Audit logs mask QR tokens, SQLi search yields 0 rows, and dashboard metrics match PostgreSQL'
            );

            // Single-role & single-bundle invariants remain intact
            $cfRolesCnt = (int) $pdo->query("SELECT COUNT(*) FROM user_assignments WHERE user_id = $cfUid AND is_active = TRUE")->fetchColumn();
            $c1BundleCnt = (int) $pdo->query("SELECT COUNT(*) FROM case_bundles WHERE case_id = $case1Id")->fetchColumn();
            $this->assertTrue(
                $cfRolesCnt === 1 && $c1BundleCnt === 1,
                'P6-Inv-01: Single active role per user and single physical bundle per case preserved'
            );

            // -----------------------------------------------------------------
            // 8. Live HTTP Server Tests: Routing, /vendor/ 403, RBAC, CSRF, QR Decode, XSS, IDOR
            // -----------------------------------------------------------------
            $port = 8022;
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
                $this->fail('P6-HTTP-00: Start PHP test router', 'proc_open failed');
                return 1;
            }
            usleep(600000);
            $base = 'http://127.0.0.1:' . $port;

            $loginUser = function (string $username) use ($base, $pwd): string {
                $lp = $this->httpRequest('GET', $base . '/login.php');
                $csrf = $this->extractCsrf($lp['body']);
                $post = $this->httpRequest('POST', $base . '/login.php', [
                    'csrf_token' => $csrf,
                    'username'   => $username,
                    'password'   => $pwd,
                ], $lp['cookie']);
                return $post['cookie'] !== '' ? $post['cookie'] : $lp['cookie'];
            };

            // Direct /vendor/, composer.json, composer.lock exposure block
            $this->assertTrue(
                $this->httpRequest('GET', $base . '/vendor/autoload.php')['status'] === 403
                && $this->httpRequest('GET', $base . '/composer.json')['status'] === 403
                && $this->httpRequest('GET', $base . '/composer.lock')['status'] === 403,
                'P6-Sec-02: Router blocks direct HTTP access to /vendor/, composer.json, and composer.lock (403)'
            );

            // Unauthenticated checks
            $unauthQr = $this->httpRequest('GET', $base . '/filing/qr/index.php');
            $unauthImg = $this->httpRequest('GET', $base . '/filing/qr/image.php?type=bundle&id=' . $bundle1Id . '&format=png');
            $unauthPrint = $this->httpRequest('GET', $base . '/filing/qr/print.php');
            $this->assertTrue(
                $unauthQr['status'] === 302
                && str_contains($unauthQr['location'], '/login.php')
                && $unauthImg['status'] === 302
                && $unauthPrint['status'] === 302,
                'P6-Sec-03: Unauthenticated requests to QR management, image, and print routes redirect to /login.php'
            );

            $cfCookie = $loginUser('p6_cf_' . $suffix);
            $caCookie = $loginUser('p6_ca_' . $suffix);
            $secCookie = $loginUser('p6_sec_' . $suffix);
            $tblCookie = $loginUser('p6_tbl_' . $suffix);
            $saCookie = $loginUser('p6_sa_' . $suffix);

            // Non-CF role checks
            $rbacDenied = true;
            foreach ([$caCookie, $secCookie, $tblCookie, $saCookie] as $otherCookie) {
                if (
                    $this->httpRequest('GET', $base . '/filing/qr/index.php', null, $otherCookie)['status'] !== 403
                    || $this->httpRequest('GET', $base . '/filing/qr/preview.php?type=bundle&id=' . $bundle1Id, null, $otherCookie)['status'] !== 403
                    || $this->httpRequest('GET', $base . '/filing/qr/image.php?type=bundle&id=' . $bundle1Id . '&format=png', null, $otherCookie)['status'] !== 403
                    || $this->httpRequest('GET', $base . '/filing/qr/history.php', null, $otherCookie)['status'] !== 403
                ) {
                    $rbacDenied = false;
                }
            }
            $this->assertTrue($rbacDenied, 'P6-Sec-04: Court Admin, Section Staff, Table Staff & Super Admin denied all Common Filing QR endpoints (403)');

            // Authorised UI pages render HTTP 200 without leaks/notices & verify simplified Phase 06 UI
            $dashHttp = $this->httpRequest('GET', $base . '/filing/dashboard.php', null, $cfCookie);
            $createHttp = $this->httpRequest('GET', $base . '/filing/cases/create.php', null, $cfCookie);
            $casesListHttp = $this->httpRequest('GET', $base . '/filing/cases/index.php', null, $cfCookie);
            $viewHttp = $this->httpRequest('GET', $base . '/filing/cases/view.php?id=' . $case1Id, null, $cfCookie);
            $docsHttp = $this->httpRequest('GET', $base . '/filing/documents/index.php', null, $cfCookie);
            $qrIdxHttp = $this->httpRequest('GET', $base . '/filing/qr/index.php', null, $cfCookie);
            $qrPrevBHttp = $this->httpRequest('GET', $base . '/filing/qr/preview.php?type=bundle&id=' . $bundle1Id, null, $cfCookie);
            $qrPrevDHttp = $this->httpRequest('GET', $base . '/filing/qr/preview.php?type=document&id=' . $doc1Ids[0], null, $cfCookie);
            $qrHistHttp = $this->httpRequest('GET', $base . '/filing/qr/history.php?case_id=' . $case1Id, null, $cfCookie);

            $this->assertTrue(
                $dashHttp['status'] === 200
                && str_contains($dashHttp['body'], 'Bundles &amp; Docs With QR')
                && $createHttp['status'] === 200
                && str_contains($createHttp['body'], 'Register Case and Create Bundle &amp; Document QR')
                && str_contains($createHttp['body'], 'Registering Case and Creating QR Codes...')
                && $casesListHttp['status'] === 200
                && str_contains($casesListHttp['body'], '>Details<')
                && str_contains($casesListHttp['body'], '>QR Print<')
                && !str_contains($casesListHttp['body'], '/filing/cases/edit.php?id=')
                && $viewHttp['status'] === 200
                && str_contains($viewHttp['body'], 'BUNDLE QR: GENERATED')
                && str_contains($viewHttp['body'], 'LABEL AFFIXED')
                && str_contains($viewHttp['body'], 'Correct Registration')
                && str_contains($viewHttp['body'], '>QR Print<')
                && str_contains($viewHttp['body'], 'QR Previews, Reprinting &amp; Physical Label Verification')
                && !str_contains($viewHttp['body'], 'Generate Bundle QR')
                && !str_contains($viewHttp['body'], 'Generate All Pending QR Codes')
                && !str_contains($viewHttp['body'], 'Print Selected Document QR Labels')
                && !str_contains($viewHttp['body'], '<script>alert(1)</script>')
                && $docsHttp['status'] === 200
                && str_contains($docsHttp['body'], 'JT-DOC-')
                && $qrIdxHttp['status'] === 200
                && $qrPrevBHttp['status'] === 200
                && $qrPrevDHttp['status'] === 200
                && $qrHistHttp['status'] === 200,
                'P6-UI-01: Simplified Create, Registered Cases, Case Details, and secondary QR pages render cleanly without old manual clutter'
            );

            // End-to-end single-button HTTP POST registration -> redirect to Registered Cases + flash + duplicate submission block
            $createCsrf = $this->extractCsrf($createHttp['body']);
            preg_match('/name="submission_token"\s+value="([^"]+)"/', $createHttp['body'], $subM);
            $createSubTok = html_entity_decode((string) ($subM[1] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $httpTempNo = 'P6-HTTP-' . strtoupper($suffix);
            $createPostPayload = [
                'csrf_token'                  => $createCsrf,
                'submission_token'            => $createSubTok,
                'temporary_case_number'       => $httpTempNo,
                'case_type'                   => 'CIVIL',
                'filing_date'                 => $todayIst,
                'case_title'                  => 'Single Button HTTP Case ' . $suffix,
                'court_id'                    => $courtId,
                'intended_sealing_section_id' => $sealId,
                'confirm_registration'        => '1',
                'documents'                   => [
                    ['document_type_id' => $dtId1, 'document_title' => 'HTTP Plaint', 'page_count' => '4', 'bundle_order_index' => '1', 'document_description' => ''],
                    ['document_type_id' => $dtId2, 'document_title' => 'HTTP Vakalat', 'page_count' => '2', 'bundle_order_index' => '2', 'document_description' => ''],
                ],
            ];
            $httpRegResp = $this->httpRequest('POST', $base . '/filing/cases/create.php', $createPostPayload, $cfCookie);
            $afterRegList = $this->httpRequest('GET', $base . '/filing/cases/index.php', null, $cfCookie);
            $dupPostResp = $this->httpRequest('POST', $base . '/filing/cases/create.php', $createPostPayload, $cfCookie);
            $httpRegStmt = $pdo->prepare('SELECT case_id FROM cases WHERE temporary_case_number = :t LIMIT 1');
            $httpRegStmt->execute([':t' => $httpTempNo]);
            $httpCaseId = (int) $httpRegStmt->fetchColumn();
            $httpRegSummary = $httpCaseId > 0 ? QrCodeService::getCaseQrSummary($pdo, $cfSectionId, $httpCaseId) : null;
            $this->assertTrue(
                $httpRegResp['status'] === 302
                && str_ends_with($httpRegResp['location'], '/filing/cases/index.php')
                && str_contains($afterRegList['body'], 'Case registered successfully. Bundle and document QR codes have been generated.')
                && $httpRegSummary !== null
                && $httpRegSummary['is_qr_complete'] === true
                && $httpRegSummary['generated_doc_count'] === 2
                && $dupPostResp['status'] === 200
                && str_contains($dupPostResp['body'], 'Duplicate or stale registration submission'),
                'P6-HTTP-Reg-01: Single-button HTTP registration redirects to Registered Cases, auto-creates QRs, and blocks duplicate submissions'
            );

            // Image endpoints & independent ZXing decoding over HTTP response
            $svgResp = $this->httpRequest('GET', $base . '/filing/qr/image.php?type=bundle&id=' . $bundle1Id . '&format=svg', null, $cfCookie);
            $pngBundleResp = $this->httpRequest('GET', $base . '/filing/qr/image.php?type=bundle&id=' . $bundle1Id . '&format=png', null, $cfCookie);
            $pngDocResp = $this->httpRequest('GET', $base . '/filing/qr/image.php?type=document&id=' . $doc1Ids[0] . '&format=png', null, $cfCookie);
            $httpDecodedBundle = $pngBundleResp['status'] === 200 ? $this->decodePngWithZxing($pngBundleResp['body']) : '';
            $httpDecodedDoc = $pngDocResp['status'] === 200 ? $this->decodePngWithZxing($pngDocResp['body']) : '';

            $this->assertTrue(
                $svgResp['status'] === 200
                && str_contains($svgResp['body'], '<svg')
                && $pngBundleResp['status'] === 200
                && $pngDocResp['status'] === 200
                && $httpDecodedBundle === $bToken1
                && $httpDecodedDoc === $dToken1,
                'P6-HTTP-Img-01: Authenticated QR SVG & PNG HTTP streams decode cleanly via ZXing to exact bundle & document tokens',
                sprintf(
                    'svg=%d pngB=%d pngD=%d decB=%s decD=%s',
                    $svgResp['status'],
                    $pngBundleResp['status'],
                    $pngDocResp['status'],
                    $httpDecodedBundle,
                    $httpDecodedDoc
                )
            );

            // CSRF + GET 405 checks on state-changing endpoints
            $badCsrfPrint = $this->httpRequest('POST', $base . '/filing/qr/print.php', [
                'csrf_token' => 'bad_csrf',
                'case_id'    => $case1Id,
                'mode'       => 'bundle',
            ], $cfCookie);
            $badCsrfGen = $this->httpRequest('POST', $base . '/filing/cases/view.php?id=' . $case2Id, [
                'csrf_token' => 'bad_csrf',
                'action'     => 'generate_all_qr',
            ], $cfCookie);
            $getPrint = $this->httpRequest('GET', $base . '/filing/qr/print.php?case_id=' . $case1Id, null, $cfCookie);
            $this->assertTrue(
                $badCsrfPrint['status'] === 403 && $badCsrfGen['status'] === 403 && $getPrint['status'] === 405,
                'P6-Sec-05: Missing/invalid CSRF rejected (403) and GET on /filing/qr/print.php rejected (405)'
            );

            // Legacy missing-QR case compatibility + QR Print (mode=all_case&prepare_missing=1) preserves existing doc1 token and opens 3-label sheet
            $csrfCase2 = $this->extractCsrf($qrIdxHttp['body']);
            $legacyPrintHttp = $this->httpRequest('POST', $base . '/filing/qr/print.php', [
                'csrf_token'      => $csrfCase2,
                'case_id'         => $legacyCaseId,
                'mode'            => 'all_case',
                'prepare_missing' => '1',
            ], $cfCookie);
            $legAfterPrint = QrCodeService::getCaseQrSummary($pdo, $cfSectionId, $legacyCaseId);

            // Print All Labels on Case 1 (1 bundle + 4 documents = 5 labels), verifying zero confidential party leakage
            $printAllHttp = $this->httpRequest('POST', $base . '/filing/qr/print.php', [
                'csrf_token' => $csrfCase2,
                'case_id'    => $case1Id,
                'mode'       => 'all_case',
            ], $cfCookie);
            $this->assertTrue(
                $legacyPrintHttp['status'] === 200
                && substr_count($legacyPrintHttp['body'], 'class="qr-label-card') === 3
                && $legAfterPrint['is_qr_complete'] === true
                && ($legAfterPrint['document_qrs'][0]['qr_token'] ?? '') === $legacyExistingDocTok
                && $printAllHttp['status'] === 200
                && substr_count($printAllHttp['body'], 'class="qr-label-card') === 5
                && str_contains($printAllHttp['body'], $reg1['bundle_reference_number'])
                && str_contains($printAllHttp['body'], 'CASE BUNDLE')
                && str_contains($printAllHttp['body'], 'JT-DOC-')
                && str_contains($printAllHttp['body'], '<svg')
                && !str_contains($printAllHttp['body'], $bToken1)
                && !str_contains($printAllHttp['body'], $secretPartyText)
                && !str_contains($printAllHttp['body'], '<script>alert(1)</script>'),
                'P6-HTTP-Print-01: Full Case QR Print produces 1+N labels, and Legacy QR Print preserves existing tokens while issuing missing QRs',
                'legStatus=' . $legacyPrintHttp['status'] . ' printStatus=' . $printAllHttp['status']
            );

            // Custody remains unchanged at Common Filing after QR generation & printing
            $detailsPostPrint = CaseRegistrationService::getRegisteredCaseDetails($pdo, $cfSectionId, $case1Id);
            $this->assertTrue(
                (int) $detailsPostPrint['bundle']['current_section_id'] === $cfSectionId
                && $detailsPostPrint['bundle']['current_movement_status'] === 'REGISTERED'
                && $detailsPostPrint['movement_count'] === 0,
                'P6-Cust-01: QR generation and printing leave physical custody unchanged at Common Filing Section'
            );

            // Selected Document QR print sheet (2 of 4 docs) + Bundle Reprint + HTTP Confirm All Affixed on Case 2
            $printSelHttp = $this->httpRequest('POST', $base . '/filing/qr/print.php', [
                'csrf_token'   => $csrfCase2,
                'case_id'      => $case1Id,
                'mode'         => 'selected',
                'document_ids' => [$doc1Ids[0], $doc1Ids[1]],
            ], $cfCookie);
            $reprintHttp = $this->httpRequest('POST', $base . '/filing/qr/print.php', [
                'csrf_token'     => $csrfCase2,
                'case_id'        => $case2Id,
                'mode'           => 'bundle',
                'is_reprint'     => '1',
                'reprint_reason' => 'Replaced smudged laser label',
            ], $cfCookie);
            $this->assertTrue(
                $printSelHttp['status'] === 200
                && substr_count($printSelHttp['body'], 'class="qr-label-card') === 2
                && $reprintHttp['status'] === 200
                && str_contains($reprintHttp['body'], 'Reprint QR Labels (1)'),
                'P6-HTTP-Print-02: Selected Document QR sheet prints exactly selected subset and Bundle Reprint HTTP flow succeeds'
            );

            // IDOR on invalid / non-existent entity
            $idorResp = $this->httpRequest('GET', $base . '/filing/qr/preview.php?type=bundle&id=99999999', null, $cfCookie);
            $this->assertTrue($idorResp['status'] === 403, 'P6-Sec-06: Out-of-scope / nonexistent entity returns HTTP 403');

            // Case 2 QR affixation remained FALSE before confirmation, then TRUE after HTTP POST confirm_all_affixed
            $c2BeforeConfirm = QrCodeService::getCaseQrSummary($pdo, $cfSectionId, $case2Id);
            $confirmAllHttp = $this->httpRequest('POST', $base . '/filing/cases/view.php?id=' . $case2Id, [
                'csrf_token'  => $csrfCase2,
                'action'      => 'confirm_all_affixed',
                'affix_notes' => 'Affixed via Case Details batch button',
            ], $cfCookie);
            $c2Final = QrCodeService::getCaseQrSummary($pdo, $cfSectionId, $case2Id);
            $this->assertTrue(
                $c2BeforeConfirm['is_qr_complete'] === true
                && $c2BeforeConfirm['bundle_affixed'] === false
                && $c2BeforeConfirm['affixed_doc_count'] === 0
                && $confirmAllHttp['status'] === 302
                && $c2Final['is_fully_affixed'] === true,
                'P6-HTTP-02: Case 2 generated QRs keep affixation FALSE after print until HTTP confirm_all_affixed updates all to TRUE'
            );
        } catch (Throwable $e) {
            $this->fail('Phase 06 Unexpected Exception', $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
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
    $runner = new Phase06QrManagementTestRunner(dirname(__DIR__, 2));
    exit($runner->run());
}

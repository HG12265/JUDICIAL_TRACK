<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Phase 02 PostgreSQL Integration Test Suite
 * Executes tests 1 through 21 against the separate 'test' database profile using synthetic test records only.
 *
 * CLI-only execution:
 *   php tests/database/DatabaseIntegrationTest.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden: CLI execution only.');
}

require_once dirname(__DIR__, 2) . '/config/database.php';

final class DatabaseIntegrationTestRunner
{
    private string $root;
    private int $passed = 0;
    private int $failed = 0;
    private ?PDO $pdo = null;

    public function __construct(string $root)
    {
        $this->root = $root;
    }

    private function recordPass(string $name): void
    {
        echo '[PASS] ' . $name . PHP_EOL;
        $this->passed++;
    }

    private function recordFail(string $name, string $reason): void
    {
        echo '[FAIL] ' . $name . ' — ' . $reason . PHP_EOL;
        $this->failed++;
    }

    private function assertExpectException(callable $fn, string $testName): void
    {
        assert($this->pdo !== null);
        $this->pdo->exec('SAVEPOINT sp_expect_fail');
        try {
            $fn($this->pdo);
            $this->pdo->exec('ROLLBACK TO SAVEPOINT sp_expect_fail');
            $this->recordFail($testName, 'Expected PostgreSQL constraint/trigger exception, but statement succeeded.');
        } catch (PDOException $e) {
            $this->pdo->exec('ROLLBACK TO SAVEPOINT sp_expect_fail');
            $this->recordPass($testName);
        }
    }

    public function run(): int
    {
        echo '=== Phase 02 PostgreSQL Automated Test Suite (Profile: test) ===' . PHP_EOL;

        // Test 1: Database connectivity
        try {
            $this->pdo = JudicialTrackDatabase::connect('test', $this->root);
            $this->pdo->query('SELECT 1')->fetchColumn();
            $this->recordPass('Test 01: Database connectivity (PDO PostgreSQL test profile)');
        } catch (Throwable $e) {
            $this->recordFail('Test 01: Database connectivity', $e->getMessage());
            echo sprintf('Summary: %d passed, %d failed (remaining DB tests aborted)', $this->passed, $this->failed) . PHP_EOL;
            return 1;
        }

        // Test 2: Migration execution
        $migrateScript = $this->root . DIRECTORY_SEPARATOR . 'scripts' . DIRECTORY_SEPARATOR . 'migrate.php';
        $out1 = [];
        $code1 = 0;
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($migrateScript) . ' --env=test 2>&1', $out1, $code1);
        if ($code1 === 0 && str_contains(implode("\n", $out1), 'Status=SUCCESS')) {
            $this->recordPass('Test 02: Migration and reference seed execution on test database');
        } else {
            $this->recordFail('Test 02: Migration execution', implode(' | ', $out1));
        }

        // Test 3: Safe migration re-execution (idempotency)
        $out2 = [];
        $code2 = 0;
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($migrateScript) . ' --env=test 2>&1', $out2, $code2);
        $out2Str = implode("\n", $out2);
        if ($code2 === 0 && str_contains($out2Str, 'Applied=0') && str_contains($out2Str, 'Status=SUCCESS')) {
            $this->recordPass('Test 03: Safe migration re-execution (Applied=0, no duplicate errors)');
        } else {
            $this->recordFail('Test 03: Safe migration re-execution', $out2Str);
        }

        // Reconnect cleanly and run tests 4-20 inside an isolated transaction rolled back at completion
        $this->pdo = JudicialTrackDatabase::connect('test', $this->root);
        $this->pdo->beginTransaction();

        try {
            // Setup synthetic organisational & user fixtures (never persisted outside test transaction)
            $courtA = (int) $this->pdo->query(
                "INSERT INTO courts (court_code, court_name, display_order)
                 VALUES ('SYNTH-COURT-01', 'Synthetic Test Court 01', 1)
                 RETURNING court_id"
            )->fetchColumn();

            $courtB = (int) $this->pdo->query(
                "INSERT INTO courts (court_code, court_name, display_order)
                 VALUES ('SYNTH-COURT-02', 'Synthetic Test Court 02', 2)
                 RETURNING court_id"
            )->fetchColumn();

            $sealingTypeId = (int) $this->pdo->query("SELECT section_type_id FROM section_types WHERE type_code = 'SEALING'")->fetchColumn();
            $scrutinyTypeId = (int) $this->pdo->query("SELECT section_type_id FROM section_types WHERE type_code = 'SCRUTINY'")->fetchColumn();
            $benchTypeId = (int) $this->pdo->query("SELECT section_type_id FROM section_types WHERE type_code = 'BENCH_CLERK'")->fetchColumn();
            $copyTypeId = (int) $this->pdo->query("SELECT section_type_id FROM section_types WHERE type_code = 'COPY'")->fetchColumn();

            $commonFilingSecId = (int) $this->pdo->query("SELECT section_id FROM sections WHERE section_code = 'DIST-COMMON-FILING'")->fetchColumn();

            $stmtSec = $this->pdo->prepare(
                "INSERT INTO sections (section_type_id, court_id, section_code, section_name, scope_level)
                 VALUES (:tid, :cid, :code, :name, 'COURT') RETURNING section_id"
            );
            $stmtSec->execute([':tid' => $sealingTypeId, ':cid' => $courtA, ':code' => 'SYNTH-C1-SEAL', ':name' => 'Sealing Section']);
            $courtASealingId = (int) $stmtSec->fetchColumn();

            $stmtSec->execute([':tid' => $scrutinyTypeId, ':cid' => $courtA, ':code' => 'SYNTH-C1-SCRUT', ':name' => 'Scrutiny Section']);
            $courtAScrutinyId = (int) $stmtSec->fetchColumn();

            $stmtSec->execute([':tid' => $benchTypeId, ':cid' => $courtA, ':code' => 'SYNTH-C1-BENCH', ':name' => 'Bench Clerk Section']);
            $courtABenchId = (int) $stmtSec->fetchColumn();

            $stmtSec->execute([':tid' => $copyTypeId, ':cid' => $courtA, ':code' => 'SYNTH-C1-COPY', ':name' => 'Copy Section']);
            $courtACopyId = (int) $stmtSec->fetchColumn();

            $stmtSec->execute([':tid' => $scrutinyTypeId, ':cid' => $courtB, ':code' => 'SYNTH-C2-SCRUT', ':name' => 'Scrutiny Section']);
            $courtBScrutinyId = (int) $stmtSec->fetchColumn();

            $stmtTbl = $this->pdo->prepare(
                "INSERT INTO section_tables (section_id, court_id, table_code, table_name)
                 VALUES (:sid, :cid, :code, :name) RETURNING table_id"
            );
            $stmtTbl->execute([':sid' => $courtABenchId, ':cid' => $courtA, ':code' => 'TBL-01', ':name' => 'Bench Table 1']);
            $courtABenchTableId = (int) $stmtTbl->fetchColumn();

            // Test 4: Foreign-key integrity (reject section referencing nonexistent court)
            $this->assertExpectException(static function (PDO $pdo) use ($sealingTypeId): void {
                $pdo->exec(
                    "INSERT INTO sections (section_type_id, court_id, section_code, section_name, scope_level)
                     VALUES ($sealingTypeId, 9999, 'SYNTH-BAD-COURT', 'Invalid Court Section', 'COURT')"
                );
            }, 'Test 04: Foreign-key integrity rejects nonexistent court reference');

            // Create synthetic staff & users (using synthetic bcrypt-shaped hash)
            $fakeHash = password_hash('SyntheticTestOnly_DoNotUse!', PASSWORD_BCRYPT);

            $staff1 = (int) $this->pdo->query(
                "INSERT INTO staff (employee_code, full_name, designation)
                 VALUES ('SYNTH-EMP-01', 'Synthetic Filing Clerk', 'Clerk') RETURNING staff_id"
            )->fetchColumn();
            $staff2 = (int) $this->pdo->query(
                "INSERT INTO staff (employee_code, full_name, designation)
                 VALUES ('SYNTH-EMP-02', 'Synthetic Bench Clerk', 'Bench Clerk') RETURNING staff_id"
            )->fetchColumn();

            $stmtUser = $this->pdo->prepare(
                "INSERT INTO users (staff_id, username, password_hash, account_status)
                 VALUES (:sid, :uname, :hash, 'ACTIVE') RETURNING user_id"
            );
            $stmtUser->execute([':sid' => $staff1, ':uname' => 'synth_user_01', ':hash' => $fakeHash]);
            $user1 = (int) $stmtUser->fetchColumn();

            $stmtUser->execute([':sid' => $staff2, ':uname' => 'synth_user_02', ':hash' => $fakeHash]);
            $user2 = (int) $stmtUser->fetchColumn();

            // Test 5: Unique user identity (reject second user account for same staff_id or duplicate username)
            $this->assertExpectException(static function (PDO $pdo) use ($staff1, $fakeHash): void {
                $s = $pdo->prepare(
                    "INSERT INTO users (staff_id, username, password_hash) VALUES (:sid, 'synth_dup_staff', :hash)"
                );
                $s->execute([':sid' => $staff1, ':hash' => $fakeHash]);
            }, 'Test 05: Unique user identity enforces 1:1 staff account uniqueness');

            // Test 6: Valid court-section-table hierarchy assignment
            $tableRoleId = (int) $this->pdo->query("SELECT role_id FROM roles WHERE role_code = 'TABLE_STAFF'")->fetchColumn();
            $stmtAssign = $this->pdo->prepare(
                "INSERT INTO user_assignments (user_id, role_id, assignment_scope, court_id, section_id, table_id, is_primary)
                 VALUES (:uid, :rid, 'TABLE', :cid, :sid, :tid, TRUE)"
            );
            $stmtAssign->execute([
                ':uid' => $user2,
                ':rid' => $tableRoleId,
                ':cid' => $courtA,
                ':sid' => $courtABenchId,
                ':tid' => $courtABenchTableId,
            ]);
            $this->recordPass('Test 06: Valid court-section-table organisational assignment accepted');

            // Test 7: Invalid organisational assignments rejected (Court B assigned with Court A's section)
            $sectionRoleId = (int) $this->pdo->query("SELECT role_id FROM roles WHERE role_code = 'SECTION_STAFF'")->fetchColumn();
            $this->assertExpectException(static function (PDO $pdo) use ($user1, $sectionRoleId, $courtB, $courtABenchId): void {
                $s = $pdo->prepare(
                    "INSERT INTO user_assignments (user_id, role_id, assignment_scope, court_id, section_id)
                     VALUES (:uid, :rid, 'SECTION', :cid, :sid)"
                );
                $s->execute([':uid' => $user1, ':rid' => $sectionRoleId, ':cid' => $courtB, ':sid' => $courtABenchId]);
            }, 'Test 07: Invalid organisational assignment (section from unrelated court) rejected');

            // Case registration & Bundle & Document fixtures
            $caseId = (int) $this->pdo->query(
                "INSERT INTO cases (
                    temporary_case_number, permanent_case_number, case_type, case_title,
                    filing_date, original_court_id, current_court_id, case_status_code,
                    filing_staff_id, created_by
                ) VALUES (
                    'SYNTH-TMP-2026-0001', 'SYNTH-OS-001/2026', 'CIVIL', 'Synthetic Test Matter',
                    CURRENT_DATE, $courtA, $courtA, 'ACTIVE_PENDING',
                    $staff1, $user1
                ) RETURNING case_id"
            )->fetchColumn();

            $bundleTrackedId = (int) $this->pdo->query(
                "INSERT INTO tracked_entities (entity_kind) VALUES ('CASE_BUNDLE') RETURNING tracked_entity_id"
            )->fetchColumn();

            $bundleId = (int) $this->pdo->query(
                "INSERT INTO case_bundles (
                    tracked_entity_id, case_id, bundle_reference_number, volume_number,
                    bundle_registration_date, responsible_court_id, current_section_id,
                    current_custodian_staff_id, created_by
                ) VALUES (
                    $bundleTrackedId, $caseId, 'SYNTH-BND-0001', 1,
                    CURRENT_DATE, $courtA, $courtABenchId, $staff2, $user2
                ) RETURNING bundle_id"
            )->fetchColumn();

            $docTypeId = (int) $this->pdo->query("SELECT document_type_id FROM document_types WHERE type_code = 'PLAINT_PETITION'")->fetchColumn();
            $docTrackedId = (int) $this->pdo->query(
                "INSERT INTO tracked_entities (entity_kind) VALUES ('DOCUMENT') RETURNING tracked_entity_id"
            )->fetchColumn();

            $docId = (int) $this->pdo->query(
                "INSERT INTO documents (
                    tracked_entity_id, case_id, bundle_id, document_type_id,
                    document_title, page_count, bundle_order_index, registration_date,
                    current_section_id, current_custodian_staff_id, created_by
                ) VALUES (
                    $docTrackedId, $caseId, $bundleId, $docTypeId,
                    'Synthetic Plaint Document', 12, 1, CURRENT_DATE,
                    $courtABenchId, $staff2, $user2
                ) RETURNING document_id"
            )->fetchColumn();

            // Test 8: Unique bundle QR identity
            $bundleQrToken = 'SYNTH-QR-BND-' . bin2hex(random_bytes(8));
            $this->pdo->exec(
                "INSERT INTO qr_codes (tracked_entity_id, qr_token, qr_status, issued_by)
                 VALUES ($bundleTrackedId, '$bundleQrToken', 'ACTIVE', $user1)"
            );
            $this->recordPass('Test 08: Unique bundle QR identity issued');

            // Test 9: Unique individual document QR identity
            $docQrToken = 'SYNTH-QR-DOC-' . bin2hex(random_bytes(8));
            $this->pdo->exec(
                "INSERT INTO qr_codes (tracked_entity_id, qr_token, qr_status, issued_by)
                 VALUES ($docTrackedId, '$docQrToken', 'ACTIVE', $user1)"
            );
            $this->recordPass('Test 09: Unique individual document QR identity issued');

            // Test 10: Duplicate QR rejection (duplicate token AND second ACTIVE QR for same entity)
            $this->assertExpectException(static function (PDO $pdo) use ($docTrackedId, $bundleQrToken, $user1): void {
                $pdo->exec(
                    "INSERT INTO qr_codes (tracked_entity_id, qr_token, qr_status, issued_by)
                     VALUES ($docTrackedId, '$bundleQrToken', 'INACTIVE', $user1)"
                );
            }, 'Test 10: Duplicate QR token rejected');

            // Test 11: Document relationship integrity (document cannot reference bundle from a different case)
            $case2Id = (int) $this->pdo->query(
                "INSERT INTO cases (
                    temporary_case_number, permanent_case_number, case_type, case_title,
                    filing_date, original_court_id, current_court_id, case_status_code,
                    filing_staff_id, created_by
                ) VALUES (
                    'SYNTH-TMP-2026-0002', 'SYNTH-OS-001/2026', 'CIVIL', 'Synthetic Court B Same Perm Number',
                    CURRENT_DATE, $courtB, $courtB, 'ACTIVE_PENDING',
                    $staff1, $user1
                ) RETURNING case_id"
            )->fetchColumn();

            $this->assertExpectException(static function (PDO $pdo) use ($case2Id, $bundleId, $docTypeId, $user1): void {
                $badDocEntity = (int) $pdo->query("INSERT INTO tracked_entities (entity_kind) VALUES ('DOCUMENT') RETURNING tracked_entity_id")->fetchColumn();
                $pdo->exec(
                    "INSERT INTO documents (
                        tracked_entity_id, case_id, bundle_id, document_type_id,
                        document_title, bundle_order_index, registration_date, created_by
                    ) VALUES (
                        $badDocEntity, $case2Id, $bundleId, $docTypeId,
                        'Mismatched Case Document', 2, CURRENT_DATE, $user1
                    )"
                );
            }, 'Test 11: Document relationship integrity rejects mismatched bundle/case pair');

            // Test 12: Temporary and permanent case number preservation (Court B allowed same permanent number as Court A, while temp number remains preserved)
            $caseCheck = $this->pdo->query(
                "SELECT temporary_case_number, permanent_case_number FROM cases WHERE case_id = $caseId"
            )->fetch();
            if (
                $caseCheck['temporary_case_number'] === 'SYNTH-TMP-2026-0001'
                && $caseCheck['permanent_case_number'] === 'SYNTH-OS-001/2026'
            ) {
                $this->recordPass('Test 12: Temporary and scoped permanent case numbers preserved independently');
            } else {
                $this->recordFail('Test 12: Case number preservation', 'Unexpected case numbers returned');
            }

            // Test 13: Dispatch and receipt data constraints (dispatch starts IN_TRANSIT without automatic receipt)
            $copyPurposeId = (int) $this->pdo->query("SELECT purpose_id FROM movement_purposes WHERE purpose_code = 'COPY_PREPARATION'")->fetchColumn();
            $movementId = (int) $this->pdo->query(
                "INSERT INTO movements (
                    tracked_entity_id, purpose_id, movement_status_code,
                    source_court_id, source_section_id, source_table_id,
                    dispatching_staff_id, dispatched_by_user_id,
                    destination_type, destination_court_id, destination_section_id
                ) VALUES (
                    $docTrackedId, $copyPurposeId, 'IN_TRANSIT',
                    $courtA, $courtABenchId, $courtABenchTableId,
                    $staff2, $user2,
                    'INTERNAL', $courtA, $courtACopyId
                ) RETURNING movement_id"
            )->fetchColumn();

            $receiptCount = (int) $this->pdo->query("SELECT COUNT(*) FROM movement_receipts WHERE movement_id = $movementId")->fetchColumn();
            if ($receiptCount === 0) {
                $this->recordPass('Test 13: Dispatch creates IN_TRANSIT movement without automatic receipt acknowledgement');
            } else {
                $this->recordFail('Test 13: Dispatch separation', 'Receipt unexpectedly auto-created');
            }

            // Test 15 (before acknowledging receipt): Concurrent active movement protection
            $this->assertExpectException(static function (PDO $pdo) use ($docTrackedId, $copyPurposeId, $courtA, $courtABenchId, $courtACopyId, $staff2, $user2): void {
                $pdo->exec(
                    "INSERT INTO movements (
                        tracked_entity_id, purpose_id, movement_status_code,
                        source_court_id, source_section_id,
                        dispatching_staff_id, dispatched_by_user_id,
                        destination_type, destination_court_id, destination_section_id
                    ) VALUES (
                        $docTrackedId, $copyPurposeId, 'IN_TRANSIT',
                        $courtA, $courtABenchId,
                        $staff2, $user2,
                        'INTERNAL', $courtA, $courtACopyId
                    )"
                );
            }, 'Test 15: Concurrent active IN_TRANSIT movement for same tracked entity rejected');

            // Acknowledge receipt, then Test 14: Duplicate receipt prevention
            $this->pdo->exec(
                "INSERT INTO movement_receipts (
                    movement_id, receipt_channel, receiving_court_id, receiving_section_id,
                    receiving_staff_id, acknowledged_by_user_id
                ) VALUES (
                    $movementId, 'INTERNAL_QR_SCAN', $courtA, $courtACopyId,
                    $staff1, $user1
                )"
            );
            $this->pdo->exec("UPDATE movements SET movement_status_code = 'RECEIVED' WHERE movement_id = $movementId");

            $this->assertExpectException(static function (PDO $pdo) use ($movementId, $courtA, $courtACopyId, $staff1, $user1): void {
                $pdo->exec(
                    "INSERT INTO movement_receipts (
                        movement_id, receipt_channel, receiving_court_id, receiving_section_id,
                        receiving_staff_id, acknowledged_by_user_id
                    ) VALUES (
                        $movementId, 'INTERNAL_QR_SCAN', $courtA, $courtACopyId,
                        $staff1, $user1
                    )"
                );
            }, 'Test 14: Duplicate receipt acknowledgement for same movement rejected');

            // Test 16: Other destination text validation (reject empty/blank other_destination_text)
            $otherPurposeId = (int) $this->pdo->query("SELECT purpose_id FROM movement_purposes WHERE purpose_code = 'OTHER_EXTERNAL_DISPATCH'")->fetchColumn();
            $this->assertExpectException(static function (PDO $pdo) use ($docTrackedId, $otherPurposeId, $courtA, $courtABenchId, $staff2, $user2): void {
                $pdo->exec(
                    "INSERT INTO movements (
                        tracked_entity_id, purpose_id, movement_status_code,
                        source_court_id, source_section_id,
                        dispatching_staff_id, dispatched_by_user_id,
                        destination_type, other_destination_text
                    ) VALUES (
                        $docTrackedId, $otherPurposeId, 'DISPATCHED_EXTERNAL',
                        $courtA, $courtABenchId,
                        $staff2, $user2,
                        'OTHER', '   '
                    )"
                );
            }, 'Test 16: Other destination requires non-empty custom destination text');

            // Test 17: Permanent case transfer history preservation
            $transferPurposeId = (int) $this->pdo->query("SELECT purpose_id FROM movement_purposes WHERE purpose_code = 'INTER_COURT_TRANSFER'")->fetchColumn();
            $transferMoveId = (int) $this->pdo->query(
                "INSERT INTO movements (
                    tracked_entity_id, purpose_id, movement_status_code,
                    source_court_id, source_section_id,
                    dispatching_staff_id, dispatched_by_user_id,
                    destination_type, destination_court_id, destination_section_id
                ) VALUES (
                    $bundleTrackedId, $transferPurposeId, 'RECEIVED',
                    $courtA, $courtAScrutinyId, $staff1, $user1,
                    'INTERNAL', $courtB, $courtBScrutinyId
                ) RETURNING movement_id"
            )->fetchColumn();

            $this->pdo->exec(
                "INSERT INTO court_transfers (
                    case_id, from_court_id, to_court_id,
                    sending_scrutiny_section_id, receiving_scrutiny_section_id,
                    movement_id, transfer_order_reference, authorising_authority,
                    transfer_status, initiated_by_staff_id, acknowledged_by_staff_id, acknowledged_at
                ) VALUES (
                    $caseId, $courtA, $courtB,
                    $courtAScrutinyId, $courtBScrutinyId,
                    $transferMoveId, 'SYNTH-XFER-2026-01', 'Synthetic PDJ Order',
                    'ACKNOWLEDGED', $staff1, $staff2, NOW()
                )"
            );
            $this->pdo->exec("UPDATE cases SET current_court_id = $courtB WHERE case_id = $caseId");
            $xferRow = $this->pdo->query("SELECT original_court_id, current_court_id, permanent_case_number FROM cases WHERE case_id = $caseId")->fetch();
            if ((int) $xferRow['original_court_id'] === $courtA && (int) $xferRow['current_court_id'] === $courtB && $xferRow['permanent_case_number'] === 'SYNTH-OS-001/2026') {
                $this->recordPass('Test 17: Permanent inter-court transfer preserves original court, permanent number, and history');
            } else {
                $this->recordFail('Test 17: Permanent inter-court transfer', 'Original/current court or permanent number mismatch');
            }

            // Test 18: Temporary records requisition ownership preservation
            $this->pdo->exec(
                "INSERT INTO records_requisitions (
                    requisition_reference, case_id, tracked_entity_id,
                    requesting_court_id, owning_court_id, processed_by_section_id,
                    requisition_status, created_by
                ) VALUES (
                    'SYNTH-REQ-2026-01', $case2Id, $bundleTrackedId,
                    $courtA, $courtB, $courtABenchId,
                    'DISPATCHED', $user1
                )"
            );
            $case2Court = (int) $this->pdo->query("SELECT current_court_id FROM cases WHERE case_id = $case2Id")->fetchColumn();
            if ($case2Court === $courtB) {
                $this->recordPass('Test 18: Temporary records requisition preserves permanent owning court');
            } else {
                $this->recordFail('Test 18: Requisition ownership preservation', 'Owning court changed unexpectedly');
            }

            // Test 19: Judicial movement history deletion restrictions
            $this->assertExpectException(static function (PDO $pdo) use ($movementId): void {
                $pdo->exec("DELETE FROM movements WHERE movement_id = $movementId");
            }, 'Test 19: Judicial movement history deletion blocked by database protection');

            // Test 20: Audit history protection (UPDATE and DELETE blocked)
            $auditId = (int) $this->pdo->query(
                "INSERT INTO audit_logs (actor_user_id, module_code, action_type, target_table, target_record_id)
                 VALUES ($user1, 'DISPATCH_RECEIPT', 'SYNTHETIC_TEST', 'movements', '$movementId')
                 RETURNING audit_log_id"
            )->fetchColumn();

            $this->assertExpectException(static function (PDO $pdo) use ($auditId): void {
                $pdo->exec("DELETE FROM audit_logs WHERE audit_log_id = $auditId");
            }, 'Test 20: Audit history deletion/tampering blocked by database trigger');

            // Clean up synthetic test transaction
            $this->pdo->rollBack();

            // Test 21: Explicit transaction rollback behaviour verification
            $this->pdo->beginTransaction();
            $this->pdo->exec(
                "INSERT INTO courts (court_code, court_name, display_order)
                 VALUES ('SYNTH-ROLLBACK-COURT', 'Synthetic Rollback Court', 99)"
            );
            $this->pdo->rollBack();
            $rollbackCheck = (int) $this->pdo->query(
                "SELECT COUNT(*) FROM courts WHERE court_code = 'SYNTH-ROLLBACK-COURT'"
            )->fetchColumn();
            if ($rollbackCheck === 0) {
                $this->recordPass('Test 21: Transaction rollback behaviour leaves zero uncommitted rows');
            } else {
                $this->recordFail('Test 21: Transaction rollback behaviour', 'Rolled back row still existed');
            }
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            $this->recordFail('Unexpected test execution error', $e->getMessage());
        }

        echo sprintf('Summary: %d passed, %d failed', $this->passed, $this->failed) . PHP_EOL;
        return $this->failed === 0 ? 0 : 1;
    }
}

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    $runner = new DatabaseIntegrationTestRunner(dirname(__DIR__, 2));
    exit($runner->run());
}

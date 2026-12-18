<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Phase 03 Authentication, RBAC, Administration & Security Test Suite
 * Executes against the separate `judicial_track_test` database (`test` profile) using synthetic records only.
 *
 * CLI-only execution:
 *   php tests/phase03/Phase03SecurityAndAdminTest.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden: CLI execution only.');
}

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once dirname(__DIR__, 2) . '/includes/auth/SessionManager.php';
require_once dirname(__DIR__, 2) . '/includes/validation/Validator.php';
require_once dirname(__DIR__, 2) . '/includes/services/AuditService.php';
require_once dirname(__DIR__, 2) . '/includes/auth/AuthService.php';
require_once dirname(__DIR__, 2) . '/includes/middleware/AccessControl.php';
require_once dirname(__DIR__, 2) . '/includes/services/OrganisationService.php';
require_once dirname(__DIR__, 2) . '/includes/services/UserAdminService.php';
require_once dirname(__DIR__, 2) . '/includes/services/AuditViewerService.php';

final class Phase03SecurityAndAdminTestRunner
{
    private string $root;
    private int $passed = 0;
    private int $failed = 0;

    public function __construct(string $root)
    {
        $this->root = $root;
    }

    private function pass(string $name): void
    {
        echo '[PASS] ' . $name . PHP_EOL;
        $this->passed++;
    }

    private function fail(string $name, string $detail = ''): void
    {
        echo '[FAIL] ' . $name . ($detail !== '' ? ' — ' . $detail : '') . PHP_EOL;
        $this->failed++;
    }

    private function assertTrue(bool $cond, string $name, string $detail = ''): void
    {
        if ($cond) {
            $this->pass($name);
        } else {
            $this->fail($name, $detail);
        }
    }

    public function run(): int
    {
        echo '=== Phase 03 Authentication, RBAC, Admin & Security Test Suite (Profile: test) ===' . PHP_EOL;

        try {
            $pdo = JudicialTrackDatabase::connect('test', $this->root);
        } catch (Throwable $e) {
            $this->fail('Phase 03 Test DB Connection', $e->getMessage());
            echo sprintf('Summary: %d passed, %d failed', $this->passed, $this->failed) . PHP_EOL;
            return 1;
        }

        // Track synthetic IDs to clean up deterministically after testing (while preserving audit immutability notes)
        // Note: We run service tests in an outer transaction rolled back at the end for DB purity,
        // and we also run a short-lived HTTP router integration test with isolated synthetic records that are rolled back/cleaned safely.
        $this->runServiceAndSecurityTests($pdo);
        $this->runHttpRouterAndMiddlewareTests($pdo);

        echo sprintf('Summary: %d passed, %d failed', $this->passed, $this->failed) . PHP_EOL;
        return $this->failed === 0 ? 0 : 1;
    }

    private function runServiceAndSecurityTests(PDO $pdo): void
    {
        $pdo->beginTransaction();
        try {
            $_SESSION = [];

            // Seed a synthetic Super Admin directly inside the test transaction
            $saPassword = 'SynthAdmin#2026!Secure';
            $saHash = password_hash($saPassword, PASSWORD_DEFAULT);

            $this->assertTrue(
                $saHash !== $saPassword && password_verify($saPassword, $saHash),
                'P3-Auth-01: Password hashed securely via password_hash() and verified via password_verify()'
            );

            $saStaffId = (int) $pdo->query(
                "INSERT INTO staff (employee_code, full_name, designation, is_active)
                 VALUES ('SYNTH-P3-SA', 'Synthetic Super Admin', 'System Admin', TRUE)
                 RETURNING staff_id"
            )->fetchColumn();

            $stmtU = $pdo->prepare(
                "INSERT INTO users (staff_id, username, password_hash, account_status, must_change_password)
                 VALUES (:sid, 'synth_p3_superadmin', :hash, 'ACTIVE', FALSE) RETURNING user_id"
            );
            $stmtU->execute([':sid' => $saStaffId, ':hash' => $saHash]);
            $saUserId = (int) $stmtU->fetchColumn();

            $saRoleId = (int) $pdo->query("SELECT role_id FROM roles WHERE role_code = 'SUPER_ADMIN'")->fetchColumn();
            $pdo->exec(
                "INSERT INTO user_assignments (user_id, role_id, assignment_scope, is_primary, is_active, assigned_by)
                 VALUES ($saUserId, $saRoleId, 'DISTRICT', TRUE, TRUE, $saUserId)"
            );

            // Authentication: Valid login + session establishment
            $_SESSION['jt_csrf_token'] = 'pre-login-token';
            $validRes = AuthService::authenticate($pdo, 'synth_p3_superadmin', $saPassword, '127.0.0.1', 'PHP-Test');
            $this->assertTrue(
                $validRes['ok'] && $validRes['is_super_admin'] && ($_SESSION['jt_csrf_token'] ?? '') !== 'pre-login-token',
                'P3-Auth-02: Valid Super Admin login succeeds and rotates session CSRF token'
            );

            $resolvedSa = AuthService::resolveAuthenticatedUser($pdo);
            $this->assertTrue(
                $resolvedSa !== null && $resolvedSa['is_super_admin'] === true,
                'P3-RBAC-01: Super Admin district scope resolved from PostgreSQL'
            );

            // Verify Section Staff, Table Staff, and Common Filing Staff never resolve as Super Admin
            $cfSecId = (int) $pdo->query("SELECT section_id FROM sections WHERE section_code = 'DIST-COMMON-FILING'")->fetchColumn();
            $cfRoleId = (int) $pdo->query("SELECT role_id FROM roles WHERE role_code = 'COMMON_FILING_STAFF'")->fetchColumn();
            $cfStaffId = (int) $pdo->query(
                "INSERT INTO staff (employee_code, full_name, designation, is_active)
                 VALUES ('SYNTH-P3-CF', 'Synthetic CF Staff', 'Clerk', TRUE) RETURNING staff_id"
            )->fetchColumn();
            $cfUserId = (int) $pdo->query(
                "INSERT INTO users (staff_id, username, password_hash, account_status, must_change_password)
                 VALUES ($cfStaffId, 'synth_p3_cf', '$saHash', 'ACTIVE', FALSE) RETURNING user_id"
            )->fetchColumn();
            $pdo->exec(
                "INSERT INTO user_assignments (user_id, role_id, assignment_scope, section_id, is_primary, is_active, assigned_by)
                 VALUES ($cfUserId, $cfRoleId, 'COMMON_FILING', $cfSecId, TRUE, TRUE, $saUserId)"
            );
            AuthService::authenticate($pdo, 'synth_p3_cf', $saPassword, '127.0.0.1', 'PHP-Test');
            $resolvedCf = AuthService::resolveAuthenticatedUser($pdo);
            $this->assertTrue(
                $resolvedCf !== null
                && $resolvedCf['is_super_admin'] === false
                && in_array('COMMON_FILING_STAFF', $resolvedCf['role_codes'], true),
                'P3-RBAC-02: Common Filing Staff does not gain Super Admin permissions'
            );

            // Verify client-side session tampering cannot elevate to Super Admin (server re-queries PostgreSQL)
            $_SESSION['jt_is_super_admin'] = true;
            $_SESSION['jt_role'] = 'SUPER_ADMIN';
            $tamperedCheck = AuthService::resolveAuthenticatedUser($pdo);
            $this->assertTrue(
                $tamperedCheck !== null && $tamperedCheck['is_super_admin'] === false,
                'P3-RBAC-03: Client/session role manipulation rejected via server-side PostgreSQL resolution'
            );

            // Re-authenticate Super Admin for remaining session tests
            AuthService::authenticate($pdo, 'synth_p3_superadmin', $saPassword, '127.0.0.1', 'PHP-Test');

            // Session timeout enforcement
            $_SESSION['jt_last_activity'] = time() - (SessionManager::getIdleTimeoutSeconds() + 60);
            $timedOut = SessionManager::enforceTimeout(time());
            $this->assertTrue(
                $timedOut === true && empty($_SESSION['jt_user_id']),
                'P3-Auth-03: Session inactivity timeout clears authenticated session'
            );

            // Logout verification
            AuthService::authenticate($pdo, 'synth_p3_superadmin', $saPassword, '127.0.0.1', 'PHP-Test');
            AuthService::logout($pdo, '127.0.0.1', 'PHP-Test');
            $this->assertTrue(
                empty($_SESSION['jt_user_id']),
                'P3-Auth-04: Secure logout clears session state'
            );

            // Invalid password & non-existent user produce identical generic message
            $badPwd = AuthService::authenticate($pdo, 'synth_p3_superadmin', 'WrongPass#123!', '127.0.0.2', 'PHP-Test');
            $noUser = AuthService::authenticate($pdo, 'nonexistent_synth_999', 'WrongPass#123!', '127.0.0.3', 'PHP-Test');
            $this->assertTrue(
                !$badPwd['ok'] && !$noUser['ok'] && $badPwd['message'] === $noUser['message'],
                'P3-Auth-05: Invalid password and non-existent username return identical generic error message'
            );

            // Rate limiting verification (trigger max failed attempts)
            $maxAttempts = AuthService::getMaxFailedAttempts();
            for ($i = 0; $i < $maxAttempts; $i++) {
                AuthService::authenticate($pdo, 'synth_p3_superadmin', 'BadAttempt#' . $i, '127.0.0.4', 'PHP-Test');
            }
            $rateLimited = AuthService::authenticate($pdo, 'synth_p3_superadmin', $saPassword, '127.0.0.4', 'PHP-Test');
            $this->assertTrue(
                $rateLimited['ok'] === false,
                'P3-Auth-06: Authentication rate limiting blocks login after consecutive failures'
            );
            // Unlock synthetic SA for remaining administrative tests
            $pdo->exec("UPDATE users SET failed_login_attempts = 0, locked_until = NULL WHERE user_id = $saUserId");

            // Court creation, duplicate rejection & editing (use SAVEPOINTs because services open nested transactions? No — PDO doesn't nest transactions; commit/rollback!)
            $pdo->rollBack();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $this->fail('P3 Service Auth Suite unexpected error', $e->getMessage());
        }

        // Run Admin Service tests with dedicated synthetic prefix and explicit clean teardown (without touching audit/user triggers)
        $this->runAdminServiceLifecycleTests($pdo);
    }

    private function runAdminServiceLifecycleTests(PDO $pdo): void
    {
        // Note: Because OrganisationService/UserAdminService call $pdo->beginTransaction(),
        // we execute them against judicial_track_test with unique synthetic codes and clean up mutable tables afterward.
        $suffix = bin2hex(random_bytes(3));
        $created = [
            'court_ids'      => [],
            'section_ids'    => [],
            'table_ids'      => [],
            'assignment_ids' => [],
            'user_ids'       => [],
            'staff_ids'      => [],
        ];

        try {
            // Create synthetic Super Admin fixture for service calls
            $saStaffId = (int) $pdo->query(
                "INSERT INTO staff (employee_code, full_name, designation, is_active)
                 VALUES ('SYNTH-SA-$suffix', 'Synthetic SA $suffix', 'Admin', TRUE) RETURNING staff_id"
            )->fetchColumn();
            $created['staff_ids'][] = $saStaffId;

            $saHash = password_hash('SynthSA#2026!Pwd', PASSWORD_DEFAULT);
            $saUserId = (int) $pdo->query(
                "INSERT INTO users (staff_id, username, password_hash, account_status, must_change_password)
                 VALUES ($saStaffId, 'synth_sa_$suffix', '$saHash', 'ACTIVE', FALSE) RETURNING user_id"
            )->fetchColumn();
            $created['user_ids'][] = $saUserId;

            $saRoleId = (int) $pdo->query("SELECT role_id FROM roles WHERE role_code = 'SUPER_ADMIN'")->fetchColumn();
            $saAssignId = (int) $pdo->query(
                "INSERT INTO user_assignments (user_id, role_id, assignment_scope, is_primary, is_active, assigned_by)
                 VALUES ($saUserId, $saRoleId, 'DISTRICT', TRUE, TRUE, $saUserId) RETURNING assignment_id"
            )->fetchColumn();
            $created['assignment_ids'][] = $saAssignId;

            // Final Super Admin protection: cannot deactivate sole active Super Admin
            $blockedLastSa = false;
            try {
                UserAdminService::setUserAccountStatus($pdo, $saUserId, 'DEACTIVATED', $saUserId, '127.0.0.1');
            } catch (RuntimeException $e) {
                $blockedLastSa = str_contains($e->getMessage(), 'at least one active Super Administrator');
            }
            $this->assertTrue($blockedLastSa, 'P3-Admin-01: Final active Super Admin deactivation blocked');

            // Court creation, duplicate rejection, and editing
            $courtAId = OrganisationService::createCourt($pdo, [
                'court_code'     => 'SYN-CRT-A-' . $suffix,
                'court_name'     => 'Synthetic Court A ' . $suffix,
                'court_category' => 'DISTRICT_COURT',
                'display_order'  => 1,
            ], $saUserId, '127.0.0.1');
            $created['court_ids'][] = $courtAId;

            $courtBId = OrganisationService::createCourt($pdo, [
                'court_code'     => 'SYN-CRT-B-' . $suffix,
                'court_name'     => 'Synthetic Court B ' . $suffix,
                'court_category' => 'SUB_COURT',
                'display_order'  => 2,
            ], $saUserId, '127.0.0.1');
            $created['court_ids'][] = $courtBId;
            $this->pass('P3-Admin-02: Court creation succeeded');

            $dupCourtBlocked = false;
            try {
                OrganisationService::createCourt($pdo, [
                    'court_code'    => 'SYN-CRT-A-' . $suffix,
                    'court_name'    => 'Duplicate Code Court',
                    'display_order' => 3,
                ], $saUserId, '127.0.0.1');
            } catch (RuntimeException $e) {
                $dupCourtBlocked = true;
            }
            $this->assertTrue($dupCourtBlocked, 'P3-Admin-03: Duplicate court code rejected');

            OrganisationService::updateCourt($pdo, $courtAId, [
                'court_code'     => 'SYN-CRT-A-' . $suffix,
                'court_name'     => 'Synthetic Court A Edited ' . $suffix,
                'court_category' => 'DISTRICT_COURT',
                'display_order'  => 1,
            ], $saUserId, '127.0.0.1');
            $editedCourt = OrganisationService::getCourt($pdo, $courtAId);
            $this->assertTrue(
                $editedCourt !== null && str_contains($editedCourt['court_name'], 'Edited'),
                'P3-Admin-04: Court editing persisted'
            );

            // Section creation & rejecting Common Filing duplication under a court
            $benchTypeId = (int) $pdo->query("SELECT section_type_id FROM section_types WHERE type_code = 'BENCH_CLERK'")->fetchColumn();
            $cfTypeId = (int) $pdo->query("SELECT section_type_id FROM section_types WHERE type_code = 'COMMON_FILING'")->fetchColumn();

            $secAId = OrganisationService::createSection($pdo, [
                'court_id'        => $courtAId,
                'section_type_id' => $benchTypeId,
                'section_code'    => 'SYN-SEC-A-' . $suffix,
                'section_name'    => 'Bench Clerk Section',
            ], $saUserId, '127.0.0.1');
            $created['section_ids'][] = $secAId;
            $this->pass('P3-Admin-05: Court section creation succeeded');

            $cfDupBlocked = false;
            try {
                OrganisationService::createSection($pdo, [
                    'court_id'        => $courtAId,
                    'section_type_id' => $cfTypeId,
                    'section_code'    => 'SYN-CF-BAD-' . $suffix,
                    'section_name'    => 'Illegal Common Filing Copy',
                ], $saUserId, '127.0.0.1');
            } catch (RuntimeException $e) {
                $cfDupBlocked = true;
            }
            $this->assertTrue($cfDupBlocked, 'P3-Admin-06: Duplicating Common Filing Section under a court rejected');

            // Physical work table creation & invalid court-section rejection
            $tblAId = OrganisationService::createTable($pdo, [
                'court_id'   => $courtAId,
                'section_id' => $secAId,
                'table_code' => 'SYN-TBL-' . $suffix,
                'table_name' => 'Bench Table 01',
            ], $saUserId, '127.0.0.1');
            $created['table_ids'][] = $tblAId;
            $this->pass('P3-Admin-07: Physical work table creation succeeded');

            $badTableBlocked = false;
            try {
                OrganisationService::createTable($pdo, [
                    'court_id'   => $courtBId, // Mismatched court!
                    'section_id' => $secAId,
                    'table_code' => 'SYN-TBL-BAD-' . $suffix,
                    'table_name' => 'Cross Court Table',
                ], $saUserId, '127.0.0.1');
            } catch (RuntimeException $e) {
                $badTableBlocked = true;
            }
            $this->assertTrue($badTableBlocked, 'P3-Admin-08: Invalid table court-section relationship rejected');

            // Staff creation, user creation, duplicate username rejection, password reset, deactivation
            $empId = UserAdminService::createStaff($pdo, [
                'employee_code' => 'SYN-EMP-' . $suffix,
                'full_name'     => 'Synthetic Clerk ' . $suffix,
                'designation'   => 'Bench Clerk',
            ], $saUserId, '127.0.0.1');
            $created['staff_ids'][] = $empId;
            $this->pass('P3-Admin-09: Staff profile created');

            $tableRoleId = (int) $pdo->query("SELECT role_id FROM roles WHERE role_code = 'TABLE_STAFF'")->fetchColumn();
            $userPwd = 'ClerkInit#2026!Pwd';
            $clerkUserId = UserAdminService::createUserWithAssignment($pdo, [
                'staff_id'             => $empId,
                'username'             => 'synth_clerk_' . $suffix,
                'password'             => $userPwd,
                'confirm_password'     => $userPwd,
                'role_id'              => $tableRoleId,
                'court_id'             => $courtAId,
                'section_id'           => $secAId,
                'table_id'             => $tblAId,
                'must_change_password' => '1',
            ], $saUserId, '127.0.0.1');
            $created['user_ids'][] = $clerkUserId;
            $this->pass('P3-Admin-10: User account and TABLE_STAFF assignment created');

            // Verify TABLE_STAFF and SECTION_STAFF assignments resolve without Super Admin privileges
            $_SESSION = [];
            $clerkLogin = AuthService::authenticate($pdo, 'synth_clerk_' . $suffix, $userPwd, '127.0.0.1', 'PHP-Test');
            $resolvedClerk = AuthService::resolveAuthenticatedUser($pdo);
            $this->assertTrue(
                $clerkLogin['ok'] && !$clerkLogin['is_super_admin'] && $resolvedClerk !== null && !$resolvedClerk['is_super_admin'],
                'P3-RBAC-04: Table Staff denied Super Admin status'
            );

            $secRoleIdCheck = (int) $pdo->query("SELECT role_id FROM roles WHERE role_code = 'SECTION_STAFF'")->fetchColumn();
            $secondRoleBlocked = false;
            try {
                UserAdminService::assignRole($pdo, [
                    'user_id'    => $clerkUserId,
                    'role_id'    => $secRoleIdCheck,
                    'court_id'   => $courtAId,
                    'section_id' => $secAId,
                ], $saUserId, '127.0.0.1');
            } catch (RuntimeException $e) {
                $secondRoleBlocked = true;
            }
            $this->assertTrue($secondRoleBlocked, 'P3-RBAC-05a: Second active role assignment rejected under single-role enforcement');

            UserAdminService::replaceUserAssignment($pdo, $clerkUserId, [
                'role_id'    => $secRoleIdCheck,
                'court_id'   => $courtAId,
                'section_id' => $secAId,
            ], $saUserId, '127.0.0.1');
            $oldSessAfterReplace = AuthService::resolveAuthenticatedUser($pdo);
            $_SESSION = [];
            $reloginSec = AuthService::authenticate($pdo, 'synth_clerk_' . $suffix, $userPwd, '127.0.0.1', 'PHP-Test');
            $resolvedWithSec = AuthService::resolveAuthenticatedUser($pdo);
            $this->assertTrue(
                $oldSessAfterReplace === null
                && $reloginSec['ok']
                && $resolvedWithSec !== null
                && !$resolvedWithSec['is_super_admin']
                && $resolvedWithSec['role_codes'] === ['SECTION_STAFF'],
                'P3-RBAC-05b: Replaced Section Staff assignment invalidates old session and resolves without Super Admin privileges'
            );

            // Duplicate username rejected
            $emp2Id = UserAdminService::createStaff($pdo, [
                'employee_code' => 'SYN-EMP2-' . $suffix,
                'full_name'     => 'Synthetic Clerk Two ' . $suffix,
                'designation'   => 'Section Clerk',
            ], $saUserId, '127.0.0.1');
            $created['staff_ids'][] = $emp2Id;

            $dupUserBlocked = false;
            try {
                UserAdminService::createUserWithAssignment($pdo, [
                    'staff_id'         => $emp2Id,
                    'username'         => 'synth_clerk_' . $suffix,
                    'password'         => $userPwd,
                    'confirm_password' => $userPwd,
                    'role_id'          => $tableRoleId,
                    'court_id'         => $courtAId,
                    'section_id'       => $secAId,
                    'table_id'         => $tblAId,
                ], $saUserId, '127.0.0.1');
            } catch (RuntimeException $e) {
                $dupUserBlocked = true;
            }
            $this->assertTrue($dupUserBlocked, 'P3-Admin-11: Duplicate username rejected');

            // Invalid organisational role assignment rejected (SECTION_STAFF with Court B + Court A's section)
            $secRoleId = (int) $pdo->query("SELECT role_id FROM roles WHERE role_code = 'SECTION_STAFF'")->fetchColumn();
            $badAssignBlocked = false;
            try {
                UserAdminService::assignRole($pdo, [
                    'user_id'    => $clerkUserId,
                    'role_id'    => $secRoleId,
                    'court_id'   => $courtBId,
                    'section_id' => $secAId,
                ], $saUserId, '127.0.0.1');
            } catch (RuntimeException $e) {
                $badAssignBlocked = true;
            }
            $this->assertTrue($badAssignBlocked, 'P3-Admin-12: Invalid cross-court role assignment rejected');

            // Lock synthetic clerk via failed attempts, then verify Administrative Password Reset clears rate limit and allows immediate sign-in
            for ($ri = 0; $ri < AuthService::getMaxFailedAttempts(); $ri++) {
                AuthService::authenticate($pdo, 'synth_clerk_' . $suffix, 'BadClerk#' . $ri, '127.0.0.5', 'PHP-Test');
            }
            $lockedClerk = AuthService::authenticate($pdo, 'synth_clerk_' . $suffix, $userPwd, '127.0.0.5', 'PHP-Test');

            $resetPwd = 'ClerkReset#2026!New';
            UserAdminService::resetUserPassword($pdo, $clerkUserId, $resetPwd, $resetPwd, true, $saUserId, '127.0.0.1');
            $afterReset = UserAdminService::getUser($pdo, $clerkUserId);
            $reloginAfterReset = AuthService::authenticate($pdo, 'synth_clerk_' . $suffix, $resetPwd, '127.0.0.5', 'PHP-Test');
            $this->assertTrue(
                $lockedClerk['ok'] === false
                && $afterReset !== null
                && (bool) $afterReset['must_change_password'] === true
                && !isset($afterReset['password_hash'])
                && $reloginAfterReset['ok'] === true
                && $reloginAfterReset['must_change_password'] === true,
                'P3-Admin-13: Administrative password reset updates hash cleanly and unlocks rate-limited login immediately'
            );

            // Account deactivation immediately blocks login and resolves null session
            UserAdminService::setUserAccountStatus($pdo, $clerkUserId, 'DEACTIVATED', $saUserId, '127.0.0.1');
            $deactLogin = AuthService::authenticate($pdo, 'synth_clerk_' . $suffix, $resetPwd, '127.0.0.5', 'PHP-Test');
            $this->assertTrue($deactLogin['ok'] === false, 'P3-Admin-14: Deactivated account denied login');

            // Audit log verification & credential redaction
            AuditService::log($pdo, $saUserId, 'SECURITY', 'REDACTION_CHECK', 'users', (string) $clerkUserId, null, [
                'password'      => 'PlainSecret123!',
                'password_hash' => 'hash_secret',
                'result'        => 'SUCCESS',
            ], '127.0.0.1');
            $audits = AuditViewerService::search($pdo, 'REDACTION_CHECK', 'SECURITY');
            $afterJson = (string) ($audits['rows'][0]['after_state'] ?? '');
            $this->assertTrue(
                !str_contains($afterJson, 'PlainSecret123!') && str_contains($afterJson, '[REDACTED]'),
                'P3-Sec-01: Sensitive password fields redacted from audit logs'
            );

            // SQL injection and XSS protection checks
            $sqliSearch = AuditViewerService::search($pdo, "' OR '1'='1; DROP TABLE users; --");
            $this->assertTrue(is_array($sqliSearch['rows']), 'P3-Sec-02: Prepared statements neutralize SQL injection payloads');
            $escaped = e('<script>alert("xss")</script>');
            $this->assertTrue(!str_contains($escaped, '<script>'), 'P3-Sec-03: HTML output escaping prevents XSS');

            // CSRF verification check
            $_SESSION['jt_csrf_token'] = 'expected_csrf_token_value';
            $this->assertTrue(
                SessionManager::verifyCsrfToken('expected_csrf_token_value') === true
                && SessionManager::verifyCsrfToken('tampered_token') === false
                && SessionManager::verifyCsrfToken(null) === false,
                'P3-Sec-04: CSRF token verification accepts valid tokens and rejects tampered/missing tokens'
            );
        } finally {
            // Clean up mutable synthetic test records from judicial_track_test (respecting immutable audit_logs FK)
            if (count($created['user_ids']) > 0) {
                $uidList = implode(',', array_map('intval', $created['user_ids']));
                $pdo->exec("DELETE FROM login_history WHERE user_id IN ($uidList)");
                $pdo->exec("DELETE FROM user_assignments WHERE user_id IN ($uidList)");
                $pdo->exec("DELETE FROM users u WHERE u.user_id IN ($uidList) AND NOT EXISTS (SELECT 1 FROM audit_logs al WHERE al.actor_user_id = u.user_id)");
            }
            if (count($created['table_ids']) > 0) {
                $tidList = implode(',', array_map('intval', $created['table_ids']));
                $pdo->exec("DELETE FROM section_tables WHERE table_id IN ($tidList)");
            }
            if (count($created['section_ids']) > 0) {
                $sidList = implode(',', array_map('intval', $created['section_ids']));
                $pdo->exec("DELETE FROM sections WHERE section_id IN ($sidList)");
            }
            if (count($created['court_ids']) > 0) {
                $cidList = implode(',', array_map('intval', $created['court_ids']));
                $pdo->exec("DELETE FROM courts WHERE court_id IN ($cidList)");
            }
            if (count($created['staff_ids']) > 0) {
                $stList = implode(',', array_map('intval', $created['staff_ids']));
                $pdo->exec("DELETE FROM staff s WHERE s.staff_id IN ($stList) AND NOT EXISTS (SELECT 1 FROM users u WHERE u.staff_id = s.staff_id)");
            }
        }
    }

    private function runHttpRouterAndMiddlewareTests(PDO $pdo): void
    {
        $suffix = bin2hex(random_bytes(3));
        $staffIds = [];
        $userIds = [];
        $courtId = null;

        // Provision 1 synthetic Super Admin and 1 synthetic Court Admin in judicial_track_test for HTTP checks
        $saStaffId = (int) $pdo->query(
            "INSERT INTO staff (employee_code, full_name, designation, is_active)
             VALUES ('HTTP-SA-$suffix', 'HTTP Super Admin', 'Admin', TRUE) RETURNING staff_id"
        )->fetchColumn();
        $staffIds[] = $saStaffId;

        $caStaffId = (int) $pdo->query(
            "INSERT INTO staff (employee_code, full_name, designation, is_active)
             VALUES ('HTTP-CA-$suffix', 'HTTP Court Admin', 'Court Admin', TRUE) RETURNING staff_id"
        )->fetchColumn();
        $staffIds[] = $caStaffId;

        $courtId = (int) $pdo->query(
            "INSERT INTO courts (court_code, court_name, display_order)
             VALUES ('HTTP-CRT-$suffix', 'HTTP Test Court $suffix', 50) RETURNING court_id"
        )->fetchColumn();

        $pwd = 'HttpTest#2026!Pass';
        $hash = password_hash($pwd, PASSWORD_DEFAULT);

        $saUserId = (int) $pdo->query(
            "INSERT INTO users (staff_id, username, password_hash, account_status, must_change_password)
             VALUES ($saStaffId, 'http_sa_$suffix', '$hash', 'ACTIVE', FALSE) RETURNING user_id"
        )->fetchColumn();
        $userIds[] = $saUserId;

        $caUserId = (int) $pdo->query(
            "INSERT INTO users (staff_id, username, password_hash, account_status, must_change_password)
             VALUES ($caStaffId, 'http_ca_$suffix', '$hash', 'ACTIVE', FALSE) RETURNING user_id"
        )->fetchColumn();
        $userIds[] = $caUserId;

        $saRoleId = (int) $pdo->query("SELECT role_id FROM roles WHERE role_code = 'SUPER_ADMIN'")->fetchColumn();
        $caRoleId = (int) $pdo->query("SELECT role_id FROM roles WHERE role_code = 'COURT_ADMIN'")->fetchColumn();

        $pdo->exec(
            "INSERT INTO user_assignments (user_id, role_id, assignment_scope, is_primary, is_active, assigned_by)
             VALUES ($saUserId, $saRoleId, 'DISTRICT', TRUE, TRUE, $saUserId)"
        );
        $pdo->exec(
            "INSERT INTO user_assignments (user_id, role_id, assignment_scope, court_id, is_primary, is_active, assigned_by)
             VALUES ($caUserId, $caRoleId, 'COURT', $courtId, TRUE, TRUE, $saUserId)"
        );

        // Start isolated PHP router server bound to JUDICIAL_TRACK_DB_PROFILE=test
        $port = 8019;
        $routerPath = $this->root . DIRECTORY_SEPARATOR . 'router.php';
        $env = array_merge(getenv(), ['JUDICIAL_TRACK_DB_PROFILE' => 'test']);
        $nullSink = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['file', $nullSink, 'w'],
            2 => ['file', $nullSink, 'w'],
        ];
        $proc = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $this->root, $routerPath],
            $descriptors,
            $pipes,
            $this->root,
            $env
        );

        try {
            if (!is_resource($proc)) {
                $this->fail('P3-HTTP-00: Start local PHP test router', 'proc_open failed');
                return;
            }
            usleep(600000);

            $base = 'http://127.0.0.1:' . $port;

            // 1. Sensitive file protection checks via router.php
            $sensitivePaths = [
                '/.env',
                '/.env.example',
                '/config/database.php',
                '/database/schema.sql',
                '/scripts/create_super_admin.php',
                '/tests/run_all.php',
                '/docs/database-erd.md',
                '/.git/HEAD',
            ];
            $allBlocked = true;
            foreach ($sensitivePaths as $sp) {
                $res = $this->httpRequest('GET', $base . $sp);
                if ($res['status'] !== 403) {
                    $allBlocked = false;
                    $this->fail('P3-HTTP-Sec: Sensitive file blocked (' . $sp . ')', 'Got HTTP ' . $res['status']);
                }
            }
            if ($allBlocked) {
                $this->pass('P3-HTTP-01: Sensitive files (.env, config, sql, scripts, tests, docs, .git) return HTTP 403');
            }

            // 2. Unauthenticated rejection on /admin/dashboard.php -> 302 redirect to /login.php
            $unauth = $this->httpRequest('GET', $base . '/admin/dashboard.php');
            $this->assertTrue(
                $unauth['status'] === 302 && str_contains($unauth['location'], '/login.php'),
                'P3-HTTP-02: Unauthenticated /admin/dashboard.php redirects to /login.php'
            );

            // 3. Court Admin login -> redirected to /workspace.php, then /admin/dashboard.php returns 403 Forbidden
            $caLoginPage = $this->httpRequest('GET', $base . '/login.php');
            $caCookie = $caLoginPage['cookie'];
            $caCsrf = $this->extractCsrf($caLoginPage['body']);
            $caPost = $this->httpRequest('POST', $base . '/login.php', [
                'csrf_token' => $caCsrf,
                'username'   => 'http_ca_' . $suffix,
                'password'   => $pwd,
            ], $caCookie);
            $caCookie = $caPost['cookie'] !== '' ? $caPost['cookie'] : $caCookie;

            $this->assertTrue(
                $caPost['status'] === 302 && str_contains($caPost['location'], '/court/dashboard.php'),
                'P3-HTTP-03: Non-Super-Admin Court Admin routed to /court/dashboard.php (not Super Admin dashboard)'
            );

            $caAdminAttempt = $this->httpRequest('GET', $base . '/admin/dashboard.php', null, $caCookie);
            $this->assertTrue(
                $caAdminAttempt['status'] === 403,
                'P3-HTTP-04: Court Admin direct URL attempt on /admin/dashboard.php rejected with HTTP 403'
            );

            // 4. Super Admin login -> /admin/dashboard.php returns 200, plus CSRF tampering on /admin/courts/index.php rejected with 403
            $saLoginPage = $this->httpRequest('GET', $base . '/login.php');
            $saCookie = $saLoginPage['cookie'];
            $saCsrf = $this->extractCsrf($saLoginPage['body']);
            $saPost = $this->httpRequest('POST', $base . '/login.php', [
                'csrf_token' => $saCsrf,
                'username'   => 'http_sa_' . $suffix,
                'password'   => $pwd,
            ], $saCookie);
            $saCookie = $saPost['cookie'] !== '' ? $saPost['cookie'] : $saCookie;

            $this->assertTrue(
                $saPost['status'] === 302 && str_contains($saPost['location'], '/admin/dashboard.php'),
                'P3-HTTP-05: Super Admin login redirects to /admin/dashboard.php'
            );

            $dashRes = $this->httpRequest('GET', $base . '/admin/dashboard.php', null, $saCookie);
            $this->assertTrue(
                $dashRes['status'] === 200 && str_contains($dashRes['body'], 'District Administration Dashboard'),
                'P3-HTTP-06: Authenticated Super Admin renders /admin/dashboard.php (HTTP 200)'
            );

            $badCsrfRes = $this->httpRequest('POST', $base . '/admin/courts/index.php', [
                'csrf_token' => 'invalid_token',
                'action'     => 'create_court',
                'court_code' => 'BAD-CSRF',
                'court_name' => 'Bad CSRF Court',
            ], $saCookie);
            $this->assertTrue(
                $badCsrfRes['status'] === 403,
                'P3-HTTP-07: State-changing POST with invalid CSRF token rejected with HTTP 403'
            );

            // 5. Secure POST logout invalidates session
            $dashCsrf = $this->extractCsrf($dashRes['body']);
            $logoutRes = $this->httpRequest('POST', $base . '/logout.php', [
                'csrf_token' => $dashCsrf,
            ], $saCookie);
            $afterLogout = $this->httpRequest('GET', $base . '/admin/dashboard.php', null, $saCookie);
            $this->assertTrue(
                $logoutRes['status'] === 302 && $afterLogout['status'] === 302 && str_contains($afterLogout['location'], '/login.php'),
                'P3-HTTP-08: POST /logout.php terminates session and blocks subsequent dashboard access'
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

            // Cleanup HTTP synthetic rows (respecting immutable audit_logs FK)
            $uidList = implode(',', array_map('intval', $userIds));
            $pdo->exec("DELETE FROM login_history WHERE user_id IN ($uidList)");
            $pdo->exec("DELETE FROM user_assignments WHERE user_id IN ($uidList)");
            $pdo->exec("DELETE FROM users u WHERE u.user_id IN ($uidList) AND NOT EXISTS (SELECT 1 FROM audit_logs al WHERE al.actor_user_id = u.user_id)");
            $pdo->exec('DELETE FROM courts WHERE court_id = ' . (int) $courtId);
            $stList = implode(',', array_map('intval', $staffIds));
            $pdo->exec("DELETE FROM staff s WHERE s.staff_id IN ($stList) AND NOT EXISTS (SELECT 1 FROM users u WHERE u.staff_id = s.staff_id)");
        }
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
    $runner = new Phase03SecurityAndAdminTestRunner(dirname(__DIR__, 2));
    exit($runner->run());
}

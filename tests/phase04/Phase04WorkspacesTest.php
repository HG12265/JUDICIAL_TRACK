<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Phase 04 Role-Based Dashboards, Workspace Switching & Data Isolation Tests
 * Executes against `judicial_track_test` using synthetic test records and a live test HTTP router.
 *
 * CLI-only execution:
 *   php tests/phase04/Phase04WorkspacesTest.php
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
require_once dirname(__DIR__, 2) . '/includes/services/WorkspaceScopeService.php';

final class Phase04WorkspacesTestRunner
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
        echo '=== Phase 04 Role-Based Workspaces, Switching & Data Isolation Tests (Profile: test) ===' . PHP_EOL;

        try {
            $pdo = JudicialTrackDatabase::connect('test', $this->root);
        } catch (Throwable $e) {
            $this->fail('Phase 04 Test DB Connection', $e->getMessage());
            echo sprintf('Summary: %d passed, %d failed', $this->passed, $this->failed) . PHP_EOL;
            return 1;
        }

        $suffix = bin2hex(random_bytes(3));
        $pwd = 'Phase04Test#2026!';
        $hash = password_hash($pwd, PASSWORD_DEFAULT);

        $created = [
            'court_ids'      => [],
            'section_ids'    => [],
            'table_ids'      => [],
            'user_ids'       => [],
            'staff_ids'      => [],
            'assignment_ids' => [],
        ];

        $proc = null;
        $pipes = [];

        try {
            // 1. Create two isolated synthetic courts, sections, and work tables
            $courtAId = (int) $pdo->query(
                "INSERT INTO courts (court_code, court_name, display_order)
                 VALUES ('P4-CRT-A-$suffix', 'Synthetic P4 Court Alpha $suffix', 10) RETURNING court_id"
            )->fetchColumn();
            $created['court_ids'][] = $courtAId;

            $courtBId = (int) $pdo->query(
                "INSERT INTO courts (court_code, court_name, display_order)
                 VALUES ('P4-CRT-B-$suffix', 'Synthetic P4 Court Beta $suffix', 11) RETURNING court_id"
            )->fetchColumn();
            $created['court_ids'][] = $courtBId;

            $benchTypeId = (int) $pdo->query("SELECT section_type_id FROM section_types WHERE type_code = 'BENCH_CLERK'")->fetchColumn();
            $copyTypeId = (int) $pdo->query("SELECT section_type_id FROM section_types WHERE type_code = 'COPY'")->fetchColumn();
            $cfSectionId = (int) $pdo->query("SELECT section_id FROM sections WHERE section_code = 'DIST-COMMON-FILING'")->fetchColumn();

            $secA1Id = (int) $pdo->query(
                "INSERT INTO sections (section_type_id, court_id, section_code, section_name, scope_level)
                 VALUES ($benchTypeId, $courtAId, 'P4-SEC-A1-$suffix', 'Alpha Bench Section', 'COURT') RETURNING section_id"
            )->fetchColumn();
            $created['section_ids'][] = $secA1Id;

            $secA2Id = (int) $pdo->query(
                "INSERT INTO sections (section_type_id, court_id, section_code, section_name, scope_level)
                 VALUES ($copyTypeId, $courtAId, 'P4-SEC-A2-$suffix', 'Alpha Copy Section', 'COURT') RETURNING section_id"
            )->fetchColumn();
            $created['section_ids'][] = $secA2Id;

            $secB1Id = (int) $pdo->query(
                "INSERT INTO sections (section_type_id, court_id, section_code, section_name, scope_level)
                 VALUES ($benchTypeId, $courtBId, 'P4-SEC-B1-$suffix', 'Beta Bench Section', 'COURT') RETURNING section_id"
            )->fetchColumn();
            $created['section_ids'][] = $secB1Id;

            $tblA1Id = (int) $pdo->query(
                "INSERT INTO section_tables (section_id, court_id, table_code, table_name)
                 VALUES ($secA1Id, $courtAId, 'P4-TBL-A1-$suffix', 'Alpha Bench Table 01') RETURNING table_id"
            )->fetchColumn();
            $created['table_ids'][] = $tblA1Id;

            $tblA2Id = (int) $pdo->query(
                "INSERT INTO section_tables (section_id, court_id, table_code, table_name)
                 VALUES ($secA2Id, $courtAId, 'P4-TBL-A2-$suffix', 'Alpha Copy Table 01') RETURNING table_id"
            )->fetchColumn();
            $created['table_ids'][] = $tblA2Id;

            $tblB1Id = (int) $pdo->query(
                "INSERT INTO section_tables (section_id, court_id, table_code, table_name)
                 VALUES ($secB1Id, $courtBId, 'P4-TBL-B1-$suffix', 'Beta Bench Table 01') RETURNING table_id"
            )->fetchColumn();
            $created['table_ids'][] = $tblB1Id;

            $cfTblId = (int) $pdo->query(
                "INSERT INTO section_tables (section_id, court_id, table_code, table_name)
                 VALUES ($cfSectionId, NULL, 'P4-CF-TBL-$suffix', 'Common Filing Desk $suffix') RETURNING table_id"
            )->fetchColumn();
            $created['table_ids'][] = $cfTblId;

            // Role IDs
            $roles = [];
            foreach ($pdo->query('SELECT role_code, role_id FROM roles')->fetchAll() as $r) {
                $roles[(string) $r['role_code']] = (int) $r['role_id'];
            }

            // Helper to create synthetic user
            $makeUser = function (string $code, string $uname, bool $mustChange = false) use ($pdo, $hash, &$created): int {
                $sid = (int) $pdo->query(
                    "INSERT INTO staff (employee_code, full_name, designation, is_active)
                     VALUES ('$code', 'Synthetic $code', 'Judicial Staff', TRUE) RETURNING staff_id"
                )->fetchColumn();
                $created['staff_ids'][] = $sid;

                $mc = $mustChange ? 'TRUE' : 'FALSE';
                $uid = (int) $pdo->query(
                    "INSERT INTO users (staff_id, username, password_hash, account_status, must_change_password)
                     VALUES ($sid, '$uname', '$hash', 'ACTIVE', $mc) RETURNING user_id"
                )->fetchColumn();
                $created['user_ids'][] = $uid;
                return $uid;
            };

            $saUid = $makeUser('P4-SA-' . $suffix, 'p4_sa_' . $suffix);
            $caUid = $makeUser('P4-CA-' . $suffix, 'p4_ca_' . $suffix);
            $secUid = $makeUser('P4-SEC-' . $suffix, 'p4_sec_' . $suffix);
            $tblUid = $makeUser('P4-TBL-' . $suffix, 'p4_tbl_' . $suffix);
            $cfUid = $makeUser('P4-CF-' . $suffix, 'p4_cf_' . $suffix);
            $multiUid = $makeUser('P4-MULTI-' . $suffix, 'p4_multi_' . $suffix);
            $mustChangeUid = $makeUser('P4-MC-' . $suffix, 'p4_mc_' . $suffix, true);

            $saAid = (int) $pdo->query(
                "INSERT INTO user_assignments (user_id, role_id, assignment_scope, is_primary, is_active, assigned_by)
                 VALUES ($saUid, {$roles['SUPER_ADMIN']}, 'DISTRICT', TRUE, TRUE, $saUid) RETURNING assignment_id"
            )->fetchColumn();
            $caAid = (int) $pdo->query(
                "INSERT INTO user_assignments (user_id, role_id, assignment_scope, court_id, is_primary, is_active, assigned_by)
                 VALUES ($caUid, {$roles['COURT_ADMIN']}, 'COURT', $courtAId, TRUE, TRUE, $saUid) RETURNING assignment_id"
            )->fetchColumn();
            $secAid = (int) $pdo->query(
                "INSERT INTO user_assignments (user_id, role_id, assignment_scope, court_id, section_id, is_primary, is_active, assigned_by)
                 VALUES ($secUid, {$roles['SECTION_STAFF']}, 'SECTION', $courtAId, $secA1Id, TRUE, TRUE, $saUid) RETURNING assignment_id"
            )->fetchColumn();
            $tblAid = (int) $pdo->query(
                "INSERT INTO user_assignments (user_id, role_id, assignment_scope, court_id, section_id, table_id, is_primary, is_active, assigned_by)
                 VALUES ($tblUid, {$roles['TABLE_STAFF']}, 'TABLE', $courtAId, $secA1Id, $tblA1Id, TRUE, TRUE, $saUid) RETURNING assignment_id"
            )->fetchColumn();
            $cfAid = (int) $pdo->query(
                "INSERT INTO user_assignments (user_id, role_id, assignment_scope, section_id, table_id, is_primary, is_active, assigned_by)
                 VALUES ($cfUid, {$roles['COMMON_FILING_STAFF']}, 'COMMON_FILING', $cfSectionId, $cfTblId, TRUE, TRUE, $saUid) RETURNING assignment_id"
            )->fetchColumn();

            // Multi-assignment user: primary = COURT_ADMIN on Court A, secondary = TABLE_STAFF on Court B Table B1
            $multiPrimaryAid = (int) $pdo->query(
                "INSERT INTO user_assignments (user_id, role_id, assignment_scope, court_id, is_primary, is_active, assigned_by)
                 VALUES ($multiUid, {$roles['COURT_ADMIN']}, 'COURT', $courtAId, TRUE, TRUE, $saUid) RETURNING assignment_id"
            )->fetchColumn();
            $multiSecAid = (int) $pdo->query(
                "INSERT INTO user_assignments (user_id, role_id, assignment_scope, court_id, section_id, table_id, is_primary, is_active, assigned_by)
                 VALUES ($multiUid, {$roles['TABLE_STAFF']}, 'TABLE', $courtBId, $secB1Id, $tblB1Id, FALSE, TRUE, $saUid) RETURNING assignment_id"
            )->fetchColumn();
            $mcAid = (int) $pdo->query(
                "INSERT INTO user_assignments (user_id, role_id, assignment_scope, court_id, is_primary, is_active, assigned_by)
                 VALUES ($mustChangeUid, {$roles['COURT_ADMIN']}, 'COURT', $courtAId, TRUE, TRUE, $saUid) RETURNING assignment_id"
            )->fetchColumn();

            $created['assignment_ids'] = [$saAid, $caAid, $secAid, $tblAid, $cfAid, $multiPrimaryAid, $multiSecAid, $mcAid];

            // 2. Service-level data isolation checks
            $courtAMetrics = WorkspaceScopeService::getCourtMetrics($pdo, $courtAId);
            $this->assertTrue(
                $courtAMetrics['configured_sections'] === 2 && $courtAMetrics['tables_total'] === 2,
                'P4-Iso-01: Court Admin metrics strictly count only assigned court sections (2) and tables (2)'
            );

            $courtASearchBeta = WorkspaceScopeService::listCourtSectionsPaginated($pdo, $courtAId, 'Beta', '', 1, 10);
            $this->assertTrue(
                $courtASearchBeta['total'] === 0,
                'P4-Iso-02: Scoped court search excludes unrelated court sections'
            );

            $this->assertTrue(
                WorkspaceScopeService::getScopedCourtSection($pdo, $courtAId, $secB1Id) === null
                && WorkspaceScopeService::getScopedCourtTable($pdo, $courtAId, $tblB1Id) === null,
                'P4-Iso-03: Direct court record lookup rejects section/table IDs from another court'
            );

            $this->assertTrue(
                WorkspaceScopeService::getScopedSectionTable($pdo, $courtAId, $secA1Id, $tblA2Id) === null,
                'P4-Iso-04: Direct section lookup rejects work table belonging to another section in same court'
            );

            // Reject Court Admin assigning SUPER_ADMIN or cross-court section
            $escBlocked = false;
            try {
                WorkspaceScopeService::courtAdminAssignRole($pdo, $courtAId, [
                    'user_id' => $tblUid,
                    'role_id' => $roles['SUPER_ADMIN'],
                ], $caUid, '127.0.0.1');
            } catch (RuntimeException $e) {
                $escBlocked = true;
            }
            $this->assertTrue($escBlocked, 'P4-Iso-05: Court Admin blocked from assigning SUPER_ADMIN role');

            $crossCourtAssignBlocked = false;
            try {
                WorkspaceScopeService::courtAdminAssignRole($pdo, $courtAId, [
                    'user_id'    => $tblUid,
                    'role_id'    => $roles['SECTION_STAFF'],
                    'section_id' => $secB1Id,
                ], $caUid, '127.0.0.1');
            } catch (RuntimeException $e) {
                $crossCourtAssignBlocked = true;
            }
            $this->assertTrue($crossCourtAssignBlocked, 'P4-Iso-06: Court Admin blocked from assigning section from unrelated court');

            // SQL injection resilience in scoped search
            $sqliCourt = WorkspaceScopeService::listCourtSectionsPaginated($pdo, $courtAId, "' OR '1'='1", '', 1, 10);
            $this->assertTrue(
                $sqliCourt['total'] === 0,
                'P4-Sec-01: Scoped search prepared statement neutralizes SQL injection payload'
            );

            // 3. Start isolated HTTP server on port 8020 bound to test DB
            $port = 8020;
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
                $this->fail('P4-HTTP-00: Start PHP test router', 'proc_open failed');
                return 1;
            }
            usleep(600000);
            $base = 'http://127.0.0.1:' . $port;

            // Helper to perform login over HTTP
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

            // Unauthenticated rejection on all new workspace routes
            $unauthRoutes = ['/court/dashboard.php', '/section/dashboard.php', '/table/dashboard.php', '/filing/dashboard.php', '/workspace.php'];
            $allUnauthBlocked = true;
            foreach ($unauthRoutes as $r) {
                $res = $this->httpRequest('GET', $base . $r);
                if ($res['status'] !== 302 || !str_contains($res['location'], '/login.php')) {
                    $allUnauthBlocked = false;
                    $this->fail('P4-HTTP-Unauth (' . $r . ')', 'Expected 302 -> /login.php, got ' . $res['status']);
                }
            }
            if ($allUnauthBlocked) {
                $this->pass('P4-HTTP-01: All Phase 04 workspace routes redirect unauthenticated requests to /login.php');
            }

            // Role-based automatic redirection for all 5 roles
            $saLogin = $loginUser('p4_sa_' . $suffix);
            $this->assertTrue(
                $saLogin['post']['status'] === 302 && str_contains($saLogin['post']['location'], '/admin/dashboard.php'),
                'P4-Route-01: Super Admin redirects to /admin/dashboard.php'
            );

            $caLogin = $loginUser('p4_ca_' . $suffix);
            $this->assertTrue(
                $caLogin['post']['status'] === 302 && str_contains($caLogin['post']['location'], '/court/dashboard.php'),
                'P4-Route-02: Court Admin redirects to /court/dashboard.php'
            );

            $secLogin = $loginUser('p4_sec_' . $suffix);
            $this->assertTrue(
                $secLogin['post']['status'] === 302 && str_contains($secLogin['post']['location'], '/section/dashboard.php'),
                'P4-Route-03: Section Staff redirects to /section/dashboard.php'
            );

            $tblLogin = $loginUser('p4_tbl_' . $suffix);
            $this->assertTrue(
                $tblLogin['post']['status'] === 302 && str_contains($tblLogin['post']['location'], '/table/dashboard.php'),
                'P4-Route-04: Table Staff redirects to /table/dashboard.php'
            );

            $cfLogin = $loginUser('p4_cf_' . $suffix);
            $this->assertTrue(
                $cfLogin['post']['status'] === 302 && str_contains($cfLogin['post']['location'], '/filing/dashboard.php'),
                'P4-Route-05: Common Filing Staff redirects to /filing/dashboard.php'
            );

            // Mandatory password change enforcement
            $mcLogin = $loginUser('p4_mc_' . $suffix);
            $mcCourtAttempt = $this->httpRequest('GET', $base . '/court/dashboard.php', null, $mcLogin['cookie']);
            $this->assertTrue(
                $mcLogin['post']['status'] === 302
                && str_contains($mcLogin['post']['location'], '/change-password.php')
                && $mcCourtAttempt['status'] === 302
                && str_contains($mcCourtAttempt['location'], '/change-password.php'),
                'P4-Route-06: Mandatory password change enforced prior to workspace access'
            );

            // Dashboard HTTP 200 & real content checks + XSS check
            $caDash = $this->httpRequest('GET', $base . '/court/dashboard.php', null, $caLogin['cookie']);
            $secDash = $this->httpRequest('GET', $base . '/section/dashboard.php', null, $secLogin['cookie']);
            $tblDash = $this->httpRequest('GET', $base . '/table/dashboard.php', null, $tblLogin['cookie']);
            $cfDash = $this->httpRequest('GET', $base . '/filing/dashboard.php', null, $cfLogin['cookie']);
            $cfCourts = $this->httpRequest('GET', $base . '/filing/courts.php', null, $cfLogin['cookie']);

            $this->assertTrue(
                $caDash['status'] === 200 && str_contains($caDash['body'], 'Synthetic P4 Court Alpha')
                && $secDash['status'] === 200 && str_contains($secDash['body'], 'Alpha Bench Section')
                && $tblDash['status'] === 200 && str_contains($tblDash['body'], 'Alpha Bench Table 01')
                && $cfDash['status'] === 200 && str_contains($cfDash['body'], 'Common Filing Section')
                && $cfCourts['status'] === 200 && str_contains($cfCourts['body'], 'Synthetic P4 Court Alpha'),
                'P4-UI-01: All four role dashboards and Common Filing court directory render HTTP 200 with PostgreSQL data'
            );

            // Cross-role route isolation (403 checks)
            $this->assertTrue(
                $this->httpRequest('GET', $base . '/admin/dashboard.php', null, $caLogin['cookie'])['status'] === 403
                && $this->httpRequest('GET', $base . '/section/dashboard.php', null, $caLogin['cookie'])['status'] === 403
                && $this->httpRequest('GET', $base . '/court/dashboard.php', null, $secLogin['cookie'])['status'] === 403
                && $this->httpRequest('GET', $base . '/section/dashboard.php', null, $tblLogin['cookie'])['status'] === 403
                && $this->httpRequest('GET', $base . '/table/activity.php', null, $tblLogin['cookie'])['status'] === 403
                && $this->httpRequest('GET', $base . '/court/dashboard.php', null, $cfLogin['cookie'])['status'] === 403,
                'P4-RBAC-01: Cross-role route access and unpermitted activity routes rejected with HTTP 403'
            );

            // Direct record ID manipulation over HTTP (Court Admin A requesting Court B section/table -> 403)
            $idorSec = $this->httpRequest('GET', $base . '/court/sections/index.php?view=' . $secB1Id, null, $caLogin['cookie']);
            $idorTbl = $this->httpRequest('GET', $base . '/section/tables.php?view=' . $tblA2Id, null, $secLogin['cookie']);
            $this->assertTrue(
                $idorSec['status'] === 403 && $idorTbl['status'] === 403,
                'P4-IDOR-01: Direct URL record ID manipulation across courts/sections rejected with HTTP 403'
            );

            // Workspace switching tests (Multi-assignment user)
            $multiLogin = $loginUser('p4_multi_' . $suffix);
            $multiDash1 = $this->httpRequest('GET', $base . '/court/dashboard.php', null, $multiLogin['cookie']);
            $multiCsrf = $this->extractCsrf($multiDash1['body']);

            $this->assertTrue(
                $multiLogin['post']['status'] === 302 && str_contains($multiLogin['post']['location'], '/court/dashboard.php')
                && $multiDash1['status'] === 200,
                'P4-Switch-01: Multi-assignment user starts on primary assignment (/court/dashboard.php)'
            );

            // Valid switch to secondary TABLE_STAFF assignment on Court B
            $switchOk = $this->httpRequest('POST', $base . '/switch-workspace.php', [
                'csrf_token'    => $multiCsrf,
                'assignment_id' => $multiSecAid,
            ], $multiLogin['cookie']);
            $multiCookieAfterSwitch = $switchOk['cookie'] !== '' ? $switchOk['cookie'] : $multiLogin['cookie'];

            $this->assertTrue(
                $switchOk['status'] === 302 && str_contains($switchOk['location'], '/table/dashboard.php'),
                'P4-Switch-02: Valid workspace switch redirects to /table/dashboard.php'
            );

            // After switching to TABLE_STAFF, /court/dashboard.php must return 403 and /table/dashboard.php must return 200
            $afterSwitchTable = $this->httpRequest('GET', $base . '/table/dashboard.php', null, $multiCookieAfterSwitch);
            $afterSwitchOldCourt = $this->httpRequest('GET', $base . '/court/dashboard.php', null, $multiCookieAfterSwitch);
            $this->assertTrue(
                $afterSwitchTable['status'] === 200
                && str_contains($afterSwitchTable['body'], 'Beta Bench Table 01')
                && $afterSwitchOldCourt['status'] === 403,
                'P4-Switch-03: Switched session updates active table scope and revokes previous court access'
            );

            // Verify WORKSPACE_SWITCHED was recorded in audit_logs
            $switchAuditCount = (int) $pdo->query(
                "SELECT COUNT(*) FROM audit_logs WHERE actor_user_id = $multiUid AND action_type = 'WORKSPACE_SWITCHED'"
            )->fetchColumn();
            $this->assertTrue($switchAuditCount >= 1, 'P4-Switch-04: Workspace switch recorded in audit_logs');

            // Invalid CSRF on switch rejected
            $switchBadCsrf = $this->httpRequest('POST', $base . '/switch-workspace.php', [
                'csrf_token'    => 'bad_csrf',
                'assignment_id' => $multiPrimaryAid,
            ], $multiCookieAfterSwitch);
            $this->assertTrue($switchBadCsrf['status'] === 403, 'P4-Switch-05: CSRF tampering on workspace switch rejected (403)');

            // Switching to another user's assignment rejected (403)
            $multiCsrf2 = $this->extractCsrf($afterSwitchTable['body']);
            $switchOtherUser = $this->httpRequest('POST', $base . '/switch-workspace.php', [
                'csrf_token'    => $multiCsrf2,
                'assignment_id' => $saAid,
            ], $multiCookieAfterSwitch);
            $this->assertTrue($switchOtherUser['status'] === 403, 'P4-Switch-06: Switching to another user assignment rejected (403)');

            // Revoking active assignment invalidates access on next request
            $pdo->exec("UPDATE user_assignments SET is_active = FALSE, effective_until = NOW() WHERE assignment_id = $tblAid");
            $revokedCheck = $this->httpRequest('GET', $base . '/table/dashboard.php', null, $tblLogin['cookie']);
            $this->assertTrue(
                $revokedCheck['status'] === 302 && str_contains($revokedCheck['location'], '/login.php'),
                'P4-Revoke-01: Revoking active assignment immediately terminates access on next request'
            );

            // Deactivating user account immediately invalidates active session
            $pdo->exec("UPDATE users SET account_status = 'DEACTIVATED' WHERE user_id = $secUid");
            $deactCheck = $this->httpRequest('GET', $base . '/section/dashboard.php', null, $secLogin['cookie']);
            $this->assertTrue(
                $deactCheck['status'] === 302 && str_contains($deactCheck['location'], '/login.php'),
                'P4-Deact-01: Account deactivation immediately invalidates active session'
            );

            // Inactive organisational scope (deactivating table) rejects access
            $pdo->exec("UPDATE section_tables SET is_active = FALSE WHERE table_id = $tblB1Id");
            $switchInactiveScope = $this->httpRequest('POST', $base . '/switch-workspace.php', [
                'csrf_token'    => $multiCsrf2,
                'assignment_id' => $multiSecAid,
            ], $multiCookieAfterSwitch);
            $this->assertTrue(
                $switchInactiveScope['status'] === 403,
                'P4-Scope-01: Switching to assignment with inactive physical work table rejected (403)'
            );

            // Re-verify sensitive file protection including new Phase 04 includes
            $privFile1 = $this->httpRequest('GET', $base . '/includes/layout/WorkspaceLayout.php');
            $privFile2 = $this->httpRequest('GET', $base . '/includes/services/WorkspaceScopeService.php');
            $this->assertTrue(
                $privFile1['status'] === 403 && $privFile2['status'] === 403,
                'P4-Sec-02: Protected Phase 04 include files return HTTP 403'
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

            // Cleanup synthetic test records safely (preserving immutable audit_logs constraints)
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
    $runner = new Phase04WorkspacesTestRunner(dirname(__DIR__, 2));
    exit($runner->run());
}

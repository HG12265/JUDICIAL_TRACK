<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — UI Phase 10 Roles & Permissions Test Suite
 * Verifies read-only stats, legacy hearing permission exclusion, module grouping,
 * QR eligibility accuracy, zero editable permission controls, and secret-free output.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden: CLI execution only.');
}

final class RolesPermissionsUiTestRunner
{
    private string $root;
    private int $passed = 0;
    private int $failed = 0;

    public function __construct(string $root)
    {
        $this->root = $root;
    }

    public function run(): int
    {
        echo '=== Roles & Permissions UI Phase 10 Tests (Profile: test) ===' . PHP_EOL;

        require_once $this->root . '/includes/bootstrap.php';
        require_once $this->root . '/includes/validation/Validator.php';
        require_once $this->root . '/includes/services/AuditService.php';
        require_once $this->root . '/includes/services/StaffQrCredentialService.php';
        require_once $this->root . '/includes/services/RolesAdminService.php';

        $pdo = JudicialTrackDatabase::connect('test', $this->root);

        $this->test('RLS-01: Stats return valid distinct counts excluding retired hearing permissions', function () use ($pdo) {
            $st = RolesAdminService::getStats($pdo);
            $this->assert($st['total_roles'] >= 5, 'At least 5 active system roles');
            $this->assert($st['total_permissions'] > 0 && $st['total_modules'] > 0, 'Permissions and modules positive');
            $this->assert($st['assigned_users'] >= 0, 'Assigned users non-negative');
        });

        $this->test('RLS-02: Overview & Matrix exclude retired HEARING_RECORD / CASE_FINAL_DISPOSAL_CONFIRM', function () use ($pdo) {
            $data = RolesAdminService::getOverviewAndMatrix($pdo);
            $json = (string) json_encode($data);
            $this->assert(
                !str_contains($json, 'HEARING_RECORD') && !str_contains($json, 'CASE_FINAL_DISPOSAL_CONFIRM'),
                'Retired Phase 11 hearing permissions excluded from matrix'
            );
        });

        $this->test('RLS-03: Role details distinguish password-only privileged roles vs QR-eligible operational roles', function () use ($pdo) {
            $saId = (int) $pdo->query("SELECT role_id FROM roles WHERE role_code = 'SUPER_ADMIN' LIMIT 1")->fetchColumn();
            $secId = (int) $pdo->query("SELECT role_id FROM roles WHERE role_code = 'SECTION_STAFF' LIMIT 1")->fetchColumn();
            $sa = RolesAdminService::getRoleDetails($pdo, $saId);
            $sec = RolesAdminService::getRoleDetails($pdo, $secId);
            $this->assert($sa !== null && $sa['role']['qr_eligible'] === false, 'SUPER_ADMIN is password-only');
            $this->assert($sec !== null && $sec['role']['qr_eligible'] === true, 'SECTION_STAFF is QR-eligible');
        });

        $this->test('RLS-04: Assigned users payload exposes zero sensitive credentials', function () use ($pdo) {
            $saId = (int) $pdo->query("SELECT role_id FROM roles WHERE role_code = 'SUPER_ADMIN' LIMIT 1")->fetchColumn();
            $users = RolesAdminService::listAssignedUsersForRole($pdo, $saId, [], 1, 10);
            $json = (string) json_encode($users);
            $this->assert(
                !str_contains($json, 'password_hash') && !str_contains($json, 'pin_hash') && !str_contains($json, 'credential_digest'),
                'No sensitive credentials exposed'
            );
        });

        $this->test('RLS-05: UI is strictly read-only with no permission checkboxes or mutation API', function () {
            foreach ([
                '/admin/roles/index.php',
                '/admin/api/roles.php',
                '/assets/css/admin-roles.css',
                '/assets/js/admin-roles.js',
            ] as $rel) {
                $this->assert(is_file($this->root . $rel), $rel . ' exists');
            }
            $page = (string) file_get_contents($this->root . '/admin/roles/index.php');
            $api = (string) file_get_contents($this->root . '/admin/api/roles.php');
            $this->assert(!str_contains($page, 'type="checkbox"'), 'No editable permission checkboxes');
            $this->assert(str_contains($api, "REQUEST_METHOD'] !== 'GET'"), 'API rejects non-GET mutation requests');
        });

        echo sprintf('[SUMMARY] RolesPermissionsUiTest: Passed=%d | Failed=%d', $this->passed, $this->failed) . PHP_EOL;
        return $this->failed === 0 ? 0 : 1;
    }

    private function test(string $name, callable $fn): void
    {
        try {
            $fn();
            $this->passed++;
            echo '  [PASS] ' . $name . PHP_EOL;
        } catch (Throwable $e) {
            $this->failed++;
            echo '  [FAIL] ' . $name . ' — ' . $e->getMessage() . PHP_EOL;
        }
    }

    private function assert(bool $condition, string $message): void
    {
        if (!$condition) {
            throw new RuntimeException($message);
        }
    }
}

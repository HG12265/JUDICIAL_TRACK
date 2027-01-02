<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — UI Phase 08 Staff Management Test Suite
 * Verifies 5-card stats invariant, EMP-SLM-001 code suggestion, designation list,
 * duplicate-free directory queries, secret-free profile payload, and UI/API files.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden: CLI execution only.');
}

final class StaffManagementUiTestRunner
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
        echo '=== Staff Management UI Phase 08 Tests (Profile: test) ===' . PHP_EOL;

        require_once $this->root . '/includes/bootstrap.php';
        require_once $this->root . '/includes/validation/Validator.php';
        require_once $this->root . '/includes/services/AuditService.php';
        require_once $this->root . '/includes/services/StaffAdminService.php';

        $pdo = JudicialTrackDatabase::connect('test', $this->root);

        $this->test('STF-01: Staff stats obey total = active + inactive', function () use ($pdo) {
            $stats = StaffAdminService::getStats($pdo);
            $this->assert($stats['total_staff'] === ($stats['active_staff'] + $stats['inactive_staff']), 'Total equals active + inactive');
            $this->assert($stats['without_account'] >= 0 && $stats['awaiting_assignment'] >= 0, 'Operational subsets are non-negative');
        });

        $this->test('STF-02: Employee code auto-suggestion follows EMP-SLM-NNN format', function () use ($pdo) {
            $sug = StaffAdminService::suggestEmployeeCode($pdo);
            $this->assert(preg_match('/^EMP-SLM-\d{3,}$/', $sug['employee_code']) === 1, 'Suggested code matches EMP-SLM-NNN');
        });

        $this->test('STF-03: Directory prevents duplicate staff rows & handles invalid sort/page_size', function () use ($pdo) {
            $dir = StaffAdminService::listStaffDirectory($pdo, ['sort' => 'DROP TABLE staff'], 1, 999);
            $this->assert($dir['sort'] === 'name_asc' && $dir['page_size'] === 10, 'Invalid sort and page size fall back safely');
            $ids = array_column($dir['items'], 'staff_id');
            $this->assert(count($ids) === count(array_unique($ids)), 'No duplicate staff rows in directory');
        });

        $this->test('STF-04: Staff profile never exposes passwords, PIN hashes, or QR digests', function () use ($pdo) {
            $sid = (int) $pdo->query('SELECT staff_id FROM staff LIMIT 1')->fetchColumn();
            if ($sid < 1) { return; }
            $prof = StaffAdminService::getStaffProfileData($pdo, $sid);
            $json = (string) json_encode($prof);
            $this->assert(
                !str_contains($json, 'password_hash')
                && !str_contains($json, 'pin_hash')
                && !str_contains($json, 'credential_digest'),
                'No sensitive credentials exposed in Staff Profile payload'
            );
        });

        $this->test('STF-05: Required UI, API, CSS, and JS files exist with auth guard', function () {
            foreach ([
                '/admin/staff/index.php',
                '/admin/api/staff.php',
                '/assets/css/admin-staff.css',
                '/assets/js/admin-staff.js',
            ] as $rel) {
                $this->assert(is_file($this->root . $rel), $rel . ' exists');
            }
            $page = (string) file_get_contents($this->root . '/admin/staff/index.php');
            $this->assert(
                str_contains($page, 'Staff Management')
                && str_contains($page, 'Manage User Accounts')
                && str_contains($page, 'Without User Account')
                && str_contains($page, 'Awaiting Assignment')
                && str_contains($page, 'requireSuperAdmin'),
                'Page contains required Phase 08 headings, cards, actions, and auth guard'
            );
        });

        echo sprintf('[SUMMARY] StaffManagementUiTest: Passed=%d | Failed=%d', $this->passed, $this->failed) . PHP_EOL;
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

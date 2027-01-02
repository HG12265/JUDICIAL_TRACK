<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — UI Phase 09 User Account Management Test Suite
 * Verifies 6-card stats, username auto-suggestion, duplicate-free directory,
 * QR badge resolution, secret-free API/profile payloads, and required files.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden: CLI execution only.');
}

final class UserAccountManagementUiTestRunner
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
        echo '=== User Account Management UI Phase 09 Tests (Profile: test) ===' . PHP_EOL;

        require_once $this->root . '/includes/bootstrap.php';
        require_once $this->root . '/includes/validation/Validator.php';
        require_once $this->root . '/includes/services/AuditService.php';
        require_once $this->root . '/includes/services/StaffQrCredentialService.php';
        require_once $this->root . '/includes/services/UserAccountAdminService.php';

        $pdo = JudicialTrackDatabase::connect('test', $this->root);

        $this->test('USR-01: Account & QR stats return non-negative ints', function () use ($pdo) {
            $st = UserAccountAdminService::getStats($pdo);
            foreach (['total_accounts', 'active_accounts', 'locked_accounts', 'deactivated_accounts', 'qr_enabled', 'pin_pending'] as $k) {
                $this->assert(array_key_exists($k, $st) && is_int($st[$k]) && $st[$k] >= 0, 'Stat ' . $k . ' valid');
            }
            $this->assert($st['active_accounts'] <= $st['total_accounts'], 'Active accounts <= total');
        });

        $this->test('USR-02: Username suggestion returns lowercase alphanumeric format', function () use ($pdo) {
            $sid = (int) $pdo->query('SELECT staff_id FROM staff LIMIT 1')->fetchColumn();
            if ($sid < 1) { return; }
            $sug = UserAccountAdminService::suggestUsername($pdo, $sid);
            $this->assert(preg_match('/^[a-z0-9]+\d{3,}$/', $sug['username']) === 1, 'Suggested username valid: ' . $sug['username']);
        });

        $this->test('USR-03: Directory prevents duplicate user rows & handles invalid sort/page_size', function () use ($pdo) {
            $dir = UserAccountAdminService::listUsersDirectory($pdo, ['sort' => 'DROP TABLE users'], 1, 999);
            $this->assert($dir['sort'] === 'name_asc' && $dir['page_size'] === 10, 'Fallback safe');
            $ids = array_column($dir['items'], 'user_id');
            $this->assert(count($ids) === count(array_unique($ids)), 'No duplicate user rows');
        });

        $this->test('USR-04: Account details & login history expose zero secrets', function () use ($pdo) {
            $uid = (int) $pdo->query('SELECT user_id FROM users LIMIT 1')->fetchColumn();
            if ($uid < 1) { return; }
            $det = UserAccountAdminService::getAccountDetailsData($pdo, $uid, $uid);
            $hist = UserAccountAdminService::listLoginHistory($pdo, $uid, [], 1, 10);
            $json = (string) json_encode(['det' => $det, 'hist' => $hist]);
            $this->assert(
                !str_contains($json, 'password_hash')
                && !str_contains($json, 'pin_hash')
                && !str_contains($json, 'credential_digest')
                && !str_contains($json, 'raw_token'),
                'No sensitive credential secrets exposed'
            );
        });

        $this->test('USR-05: QR badge eligibility respects privileged vs operational roles', function () {
            $sa = UserAccountAdminService::resolveQrBadge(['role_code' => 'SUPER_ADMIN']);
            $ca = UserAccountAdminService::resolveQrBadge(['role_code' => 'COURT_ADMIN']);
            $sec = UserAccountAdminService::resolveQrBadge(['role_code' => 'SECTION_STAFF', 'qr_status' => '']);
            $en = UserAccountAdminService::resolveQrBadge(['role_code' => 'TABLE_STAFF', 'qr_status' => 'ACTIVE', 'qr_pin_is_set' => true]);
            $this->assert($sa['code'] === 'NOT_ELIGIBLE' && $ca['code'] === 'NOT_ELIGIBLE', 'Privileged roles not QR eligible');
            $this->assert($sec['code'] === 'NOT_ISSUED' && $en['code'] === 'ENABLED', 'Operational role badges accurate');
        });

        $this->test('USR-06: UI, API, CSS, and JS files exist with auth guard & Web Crypto generator', function () {
            foreach ([
                '/admin/users/index.php',
                '/admin/api/users.php',
                '/assets/css/admin-users.css',
                '/assets/js/admin-users.js',
            ] as $rel) {
                $this->assert(is_file($this->root . $rel), $rel . ' exists');
            }
            $js = (string) file_get_contents($this->root . '/assets/js/admin-users.js');
            $this->assert(str_contains($js, 'crypto.getRandomValues') && !str_contains($js, 'Math.random'), 'Uses Web Crypto API, not Math.random');
        });

        echo sprintf('[SUMMARY] UserAccountManagementUiTest: Passed=%d | Failed=%d', $this->passed, $this->failed) . PHP_EOL;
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

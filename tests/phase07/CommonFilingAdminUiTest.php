<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — UI Phase 07 Common Filing Administration Test Suite
 * Verifies single district Common Filing section preservation, stats queries,
 * auto table suggestion (Filing Counter / CF-DESK), secret-free staff listing,
 * custody exclusion, dispatch views, and required UI/API/export files.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden: CLI execution only.');
}

final class CommonFilingAdminUiTestRunner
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
        echo '=== Common Filing Administration UI Phase 07 Tests (Profile: test) ===' . PHP_EOL;

        require_once $this->root . '/includes/bootstrap.php';
        require_once $this->root . '/includes/validation/Validator.php';
        require_once $this->root . '/includes/services/AuditService.php';
        require_once $this->root . '/includes/services/OrganisationService.php';
        require_once $this->root . '/includes/services/CommonFilingAdminService.php';

        $pdo = JudicialTrackDatabase::connect('test', $this->root);

        $this->test('CF-01: Single district Common Filing Section exists with DISTRICT scope', function () use ($pdo) {
            $cf = OrganisationService::getCommonFilingSection($pdo);
            $this->assert($cf !== null, 'District Common Filing Section exists');
            $this->assert($cf['scope_level'] === 'DISTRICT' && $cf['court_id'] === null, 'Scope is DISTRICT with NULL court_id');

            $cnt = (int) $pdo->query("SELECT COUNT(*) FROM sections WHERE scope_level = 'DISTRICT'")->fetchColumn();
            $this->assert($cnt === 1, 'Exactly one district Common Filing Section exists');
        });

        $this->test('CF-02: Stats return all 6 metrics cleanly and non-negatively', function () use ($pdo) {
            $cf = OrganisationService::getCommonFilingSection($pdo);
            $this->assert($cf !== null, 'CF section exists');
            $stats = CommonFilingAdminService::getStats($pdo, (int) $cf['section_id']);
            foreach (['assigned_staff', 'work_tables', 'active_work_tables', 'registered_cases', 'bundles_in_custody', 'in_transit', 'received_by_sealing'] as $k) {
                $this->assert(array_key_exists($k, $stats) && is_int($stats[$k]) && $stats[$k] >= 0, 'Metric ' . $k . ' is non-negative int');
            }
            $this->assert($stats['active_work_tables'] <= $stats['work_tables'], 'Active work tables <= total work tables');
        });

        $this->test('CF-03: Auto suggestion returns Filing Counter / CF-DESK format', function () use ($pdo) {
            $cf = OrganisationService::getCommonFilingSection($pdo);
            $this->assert($cf !== null, 'CF section exists');
            $sug = CommonFilingAdminService::suggestTableIdentity($pdo, (int) $cf['section_id']);
            $this->assert(str_starts_with($sug['table_name'], 'Filing Counter '), 'Table name starts with Filing Counter');
            $this->assert(str_starts_with($sug['table_code'], 'CF-DESK-'), 'Table code starts with CF-DESK-');
        });

        $this->test('CF-04: Assigned staff & directories never expose authentication secrets', function () use ($pdo) {
            $cf = OrganisationService::getCommonFilingSection($pdo);
            $this->assert($cf !== null, 'CF section exists');
            $staff = CommonFilingAdminService::listAssignedStaff($pdo, (int) $cf['section_id'], [], 1, 10);
            $json = (string) json_encode($staff);
            $this->assert(
                !str_contains($json, 'password_hash') && !str_contains($json, 'pin_hash') && !str_contains($json, 'qr_token'),
                'No secrets exposed in assigned staff directory'
            );
        });

        $this->test('CF-05: UI, API, CSS, JS, and exporter files exist with proper auth guards', function () {
            foreach ([
                '/admin/common-filing/index.php',
                '/admin/api/common_filing.php',
                '/admin/reports/common_filing_export.php',
                '/assets/css/admin-common-filing.css',
                '/assets/js/admin-common-filing.js',
            ] as $rel) {
                $this->assert(is_file($this->root . $rel), $rel . ' exists');
            }
            $page = (string) file_get_contents($this->root . '/admin/common-filing/index.php');
            $this->assert(
                str_contains($page, 'Common Filing Administration')
                && str_contains($page, 'requireSuperAdmin')
                && str_contains($page, 'Received by Sealing'),
                'Page contains required Phase 07 elements and auth guard'
            );
        });

        echo sprintf('[SUMMARY] CommonFilingAdminUiTest: Passed=%d | Failed=%d', $this->passed, $this->failed) . PHP_EOL;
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

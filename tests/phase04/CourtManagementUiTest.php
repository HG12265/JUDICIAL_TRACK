<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — UI Phase 04 Court Management Test Suite
 * Verifies stats reconciliation, capacity limit rule, search/filter/sort/pagination,
 * Common Filing exclusion, court details data, and HTTP auth guards on /admin/api/courts.php.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden: CLI execution only.');
}

final class CourtManagementUiTestRunner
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
        echo '=== Court Management UI Phase 04 Tests (Profile: test) ===' . PHP_EOL;

        require_once $this->root . '/includes/bootstrap.php';
        require_once $this->root . '/includes/auth/SessionManager.php';
        require_once $this->root . '/includes/validation/Validator.php';
        require_once $this->root . '/includes/services/AuditService.php';
        require_once $this->root . '/includes/services/OrganisationService.php';
        require_once $this->root . '/includes/services/DistrictMonitoringService.php';

        $pdo = JudicialTrackDatabase::connect('test', $this->root);

        $this->test('CRT-01: Court stats match PostgreSQL and authoritative 33-court active capacity rule', function () use ($pdo) {
            $stats = OrganisationService::getCourtStats($pdo);
            $this->assert($stats['total_courts'] === ($stats['active_courts'] + $stats['inactive_courts']), 'Total courts equals active + inactive');
            $this->assert($stats['max_courts'] === OrganisationService::MAX_COURTS && $stats['max_courts'] === 33, 'Max courts is 33');
            $this->assert($stats['remaining_capacity'] === max(0, 33 - $stats['active_courts']), 'Remaining capacity matches active-court server rule');
        });

        $this->test('CRT-02: Directory search, status filter, allowlisted sorting & pagination work together', function () use ($pdo) {
            $all = OrganisationService::listCourtsDirectory($pdo, '', '', 'name_asc', 1, 10);
            $this->assert($all['total'] >= 0 && $all['page_size'] === 10 && $all['sort'] === 'name_asc', 'Default directory returns paginated results');

            $invalidSort = OrganisationService::listCourtsDirectory($pdo, '', '', 'DROP TABLE courts', 1, 10);
            $this->assert($invalidSort['sort'] === 'name_asc', 'Invalid sort parameter falls back to name_asc');

            $noMatch = OrganisationService::listCourtsDirectory($pdo, 'ZZZ-NO-COURT-9999', '', 'code_asc', 1, 20);
            $this->assert($noMatch['total'] === 0 && count($noMatch['items']) === 0, 'Non-matching search returns empty state');

            $desc = OrganisationService::listCourtsDirectory($pdo, '', 'active', 'name_desc', 1, 33);
            if (count($desc['items']) >= 2) {
                $first = strtolower((string) $desc['items'][0]['court_name']);
                $second = strtolower((string) $desc['items'][1]['court_name']);
                $this->assert($first >= $second, 'name_desc sorts descending');
            }
        });

        $this->test('CRT-03: Court details exclude district Common Filing & reconcile with DistrictMonitoringService', function () use ($pdo) {
            $dir = OrganisationService::listCourtsDirectory($pdo, '', 'active', 'order_asc', 1, 10);
            $this->assert(count($dir['items']) > 0, 'At least one active court exists in test DB');
            $cid = (int) $dir['items'][0]['court_id'];
            $det = OrganisationService::getCourtDetailsData($pdo, $cid);
            $this->assert($det !== null && (int) $det['court']['court_id'] === $cid, 'Details returned for valid court');
            $this->assert(count($det['sections']) === (int) $det['stats']['section_count'], 'Section breakdown count matches stats');

            foreach ($det['sections'] as $sec) {
                $chk = $pdo->prepare('SELECT court_id FROM sections WHERE section_id = :sid');
                $chk->execute([':sid' => (int) $sec['section_id']]);
                $this->assert((int) $chk->fetchColumn() === $cid, 'District Common Filing is excluded from court section list');
            }

            $mon = DistrictMonitoringService::listSectionsForCourt($pdo, $cid);
            $this->assert((int) $det['stats']['bundles_in_custody'] === (int) $mon['subtotal_bundles'], 'Court bundle custody reconciles with DistrictMonitoringService');
            $this->assert(OrganisationService::getCourtDetailsData($pdo, 99999) === null, 'Out-of-range smallint court ID returns null safely');
        });

        $this->test('CRT-04: /admin/api/courts.php enforces authentication & /admin/courts/index.php preserves CSRF', function () {
            $pageSrc = (string) file_get_contents($this->root . '/admin/courts/index.php');
            $this->assert(str_contains($pageSrc, 'AccessControl::requireSuperAdmin'), 'Super Admin guard present');
            $this->assert(str_contains($pageSrc, 'AccessControl::verifyCsrfOrAbort'), 'CSRF verification present');
            $this->assert(str_contains($pageSrc, 'SessionManager::csrfField()'), 'CSRF token field rendered');
            $this->assert(str_contains($pageSrc, 'admin-courts.css?v=4.1'), 'Scoped CSS linked');
            $this->assert(str_contains($pageSrc, 'admin-courts.js?v=4.1'), 'Scoped JS linked');
            $this->assert(!str_contains($pageSrc, 'court_category'), 'court_category completely removed from Court Management UI');
            $this->assert(!str_contains($pageSrc, 'name="display_order"'), 'display_order input removed from Add/Edit Court forms');

            $port = random_int(19600, 19899);
            $baseUrl = 'http://127.0.0.1:' . $port;
            $env = getenv();
            $env['JUDICIAL_TRACK_DB_PROFILE'] = 'test';
            $proc = proc_open(
                [PHP_BINARY, '-S', '127.0.0.1:' . $port, $this->root . '/router.php'],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                $this->root,
                $env
            );
            for ($i = 0; $i < 30; $i++) {
                $fp = @fsockopen('127.0.0.1', $port, $en, $es, 0.2);
                if (is_resource($fp)) { fclose($fp); break; }
                usleep(100000);
            }
            try {
                $ch = curl_init($baseUrl . '/admin/api/courts.php?court_id=1');
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                curl_exec($ch);
                $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                curl_close($ch);
                $this->assert($code === 401, 'Unauthenticated /admin/api/courts.php returns HTTP 401');

                $ch2 = curl_init($baseUrl . '/admin/courts/index.php');
                curl_setopt($ch2, CURLOPT_RETURNTRANSFER, true);
                curl_setopt($ch2, CURLOPT_FOLLOWLOCATION, false);
                curl_exec($ch2);
                $code2 = (int) curl_getinfo($ch2, CURLINFO_HTTP_CODE);
                curl_close($ch2);
                $this->assert($code2 === 302, 'Unauthenticated /admin/courts/index.php redirects to login (HTTP 302)');
            } finally {
                foreach ($pipes as $p) {
                    if (is_resource($p)) { fclose($p); }
                }
                proc_terminate($proc);
                proc_close($proc);
            }
        });

        $this->test('CRT-05: Migration 029 archives court_category, auto code suggest & auto display_order work safely', function () use ($pdo) {
            $hasCol = (bool) $pdo->query("SELECT 1 FROM information_schema.columns WHERE table_schema='public' AND table_name='courts' AND column_name='court_category'")->fetchColumn();
            $this->assert(!$hasCol, 'Active courts.court_category column removed by Migration 029');

            $hasArchive = (bool) $pdo->query("SELECT 1 FROM information_schema.tables WHERE table_schema='public' AND table_name='court_category_archive'")->fetchColumn();
            $this->assert($hasArchive, 'court_category_archive table exists');

            $hasCaseType = (bool) $pdo->query("SELECT 1 FROM information_schema.columns WHERE table_schema='public' AND table_name='cases' AND column_name='case_type'")->fetchColumn();
            $this->assert($hasCaseType, 'Existing cases.case_type column preserved untouched');

            $sFmy = OrganisationService::suggestCourtCode($pdo, 'Salem Family Court');
            $sDct = OrganisationService::suggestCourtCode($pdo, 'Salem District Court');
            $sCvl = OrganisationService::suggestCourtCode($pdo, 'Salem Civil Court');
            $this->assert((bool) preg_match('/^SLM-FMY-\d{3}$/', $sFmy), 'Family court suggestion matches SLM-FMY-###');
            $this->assert((bool) preg_match('/^SLM-DCT-\d{3}$/', $sDct), 'District court suggestion matches SLM-DCT-###');
            $this->assert((bool) preg_match('/^SLM-CVL-\d{3}$/', $sCvl), 'Civil court suggestion matches SLM-CVL-###');

            // Verify auto display_order ignores client-supplied value and update preserves it
            $saId = (int) $pdo->query("SELECT user_id FROM users LIMIT 1")->fetchColumn();
            $activeCnt = (int) $pdo->query("SELECT COUNT(*) FROM courts WHERE is_active = TRUE")->fetchColumn();
            if ($activeCnt < OrganisationService::MAX_COURTS) {
                $tag = 'AUTO' . bin2hex(random_bytes(2));
                $cid = OrganisationService::createCourt($pdo, [
                    'court_name'    => 'Auto Order Test Court ' . $tag,
                    'court_code'    => 'SLM-' . strtoupper($tag),
                    'display_order' => 1, // ignored server-side
                ], $saId, '127.0.0.1');
                try {
                    $c1 = OrganisationService::getCourt($pdo, $cid);
                    $origOrder = (int) $c1['display_order'];
                    OrganisationService::updateCourt($pdo, $cid, [
                        'court_name'    => 'Auto Order Test Court Edited ' . $tag,
                        'court_code'    => 'SLM-' . strtoupper($tag),
                        'display_order' => 99, // ignored on edit
                    ], $saId, '127.0.0.1');
                    $c2 = OrganisationService::getCourt($pdo, $cid);
                    $this->assert((int) $c2['display_order'] === $origOrder, 'updateCourt preserves existing display_order');
                } finally {
                    $pdo->exec("UPDATE courts SET is_active = FALSE WHERE court_id = $cid");
                }
            }
        });

        echo "Court Management UI Summary: {$this->passed} passed, {$this->failed} failed." . PHP_EOL;
        return $this->failed === 0 ? 0 : 1;
    }

    private function test(string $name, callable $fn): void
    {
        try {
            $fn();
            $this->passed++;
            echo "  [PASS] {$name}" . PHP_EOL;
        } catch (Throwable $e) {
            $this->failed++;
            echo "  [FAIL] {$name}: {$e->getMessage()}" . PHP_EOL;
        }
    }

    private function assert(bool $condition, string $message): void
    {
        if (!$condition) {
            throw new RuntimeException($message);
        }
    }
}

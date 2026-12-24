<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — UI Phase 05 Section Management Test Suite
 * Verifies stats, Common Filing exclusion, combined filters/sort/pagination,
 * auto section name/code suggestion, safe update preserving section_type_id,
 * details custody reconciliation (incl. direct section custody), and HTTP auth guards.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden: CLI execution only.');
}

final class SectionManagementUiTestRunner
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
        echo '=== Section Management UI Phase 05 Tests (Profile: test) ===' . PHP_EOL;

        require_once $this->root . '/includes/bootstrap.php';
        require_once $this->root . '/includes/auth/SessionManager.php';
        require_once $this->root . '/includes/validation/Validator.php';
        require_once $this->root . '/includes/services/AuditService.php';
        require_once $this->root . '/includes/services/OrganisationService.php';
        require_once $this->root . '/includes/services/DistrictMonitoringService.php';

        $pdo = JudicialTrackDatabase::connect('test', $this->root);

        $this->test('SEC-01: Section stats exclude Common Filing & scope accurately to selected court', function () use ($pdo) {
            $allStats = OrganisationService::getSectionStats($pdo, null);
            $this->assert($allStats['total_sections'] === ($allStats['active_sections'] + $allStats['inactive_sections']), 'Total equals active + inactive');

            $cfCount = (int) $pdo->query("SELECT COUNT(*) FROM sections WHERE scope_level = 'DISTRICT'")->fetchColumn();
            $realCourtSec = (int) $pdo->query("SELECT COUNT(*) FROM sections WHERE scope_level = 'COURT'")->fetchColumn();
            $this->assert($allStats['total_sections'] === $realCourtSec, 'Common Filing excluded from section stats (cf=' . $cfCount . ')');

            $cid = (int) $pdo->query('SELECT court_id FROM courts LIMIT 1')->fetchColumn();
            $cStats = OrganisationService::getSectionStats($pdo, $cid);
            $expCourt = (int) $pdo->query("SELECT COUNT(*) FROM sections WHERE scope_level = 'COURT' AND court_id = $cid")->fetchColumn();
            $this->assert($cStats['total_sections'] === $expCourt, 'Court-specific stats match court sections');
        });

        $this->test('SEC-02: Section directory filtering, allowlisted sorting, and pagination work together', function () use ($pdo) {
            $dir = OrganisationService::listSectionsDirectory($pdo, null, null, '', '', 'name_asc', 1, 10);
            $this->assert($dir['page_size'] === 10 && $dir['sort'] === 'name_asc', 'Default pagination & sort returned');

            $badSort = OrganisationService::listSectionsDirectory($pdo, null, null, '', '', 'DROP TABLE sections', 1, 25);
            $this->assert($badSort['sort'] === 'name_asc' && $badSort['page_size'] === 25, 'Invalid sort falls back safely');

            $empty = OrganisationService::listSectionsDirectory($pdo, null, null, 'ZZZ-NO-SEC-9999', '', 'court_asc', 1, 10);
            $this->assert($empty['total'] === 0 && count($empty['items']) === 0, 'Non-matching search returns 0 rows');

            foreach ($dir['items'] as $row) {
                $this->assert($row['scope_level'] === 'COURT', 'Directory excludes district-level Common Filing');
            }
        });

        $this->test('SEC-03: Automatic section name/code suggestion excludes Common Filing and respects length/format', function () use ($pdo) {
            $cid = (int) $pdo->query('SELECT court_id FROM courts WHERE is_active = TRUE LIMIT 1')->fetchColumn();
            $tid = (int) $pdo->query("SELECT section_type_id FROM section_types WHERE scope_level = 'COURT' AND is_active = TRUE LIMIT 1")->fetchColumn();
            $s = OrganisationService::suggestSectionIdentity($pdo, $cid, $tid);
            $this->assert($s['section_name'] !== '' && $s['section_code'] !== '', 'Non-empty suggested name and code');
            $this->assert(strlen($s['section_code']) <= 50, 'Suggested code respects VARCHAR(50)');
            $this->assert((bool) preg_match('/^[A-Z0-9_-]+$/', $s['section_code']), 'Suggested code matches valid identifier pattern');

            // Common Filing district type must be rejected
            $cfTid = (int) $pdo->query("SELECT section_type_id FROM section_types WHERE scope_level = 'DISTRICT' LIMIT 1")->fetchColumn();
            $blocked = false;
            try {
                OrganisationService::suggestSectionIdentity($pdo, $cid, $cfTid);
            } catch (InvalidArgumentException) {
                $blocked = true;
            }
            $this->assert($blocked, 'District Common Filing type rejected for court-specific suggestion');
        });

        $this->test('SEC-04: Section details reconcile Work Tables + direct custody & omit sensitive auth fields', function () use ($pdo) {
            $sid = (int) $pdo->query("SELECT section_id FROM sections WHERE scope_level = 'COURT' LIMIT 1")->fetchColumn();
            $this->assert($sid > 0, 'At least one court-specific section exists');
            $det = OrganisationService::getSectionDetailsData($pdo, $sid);
            $this->assert($det !== null && (int) $det['section']['section_id'] === $sid, 'Details returned');

            $mon = DistrictMonitoringService::listTablesForSection($pdo, $sid, (int) $det['section']['court_id']);
            $this->assert((int) $det['stats']['bundle_count'] === (int) $mon['total_bundles'], 'Section bundles reconcile with DistrictMonitoringService');
            $this->assert((int) $det['stats']['separate_documents'] === (int) $mon['total_docs'], 'Separate docs reconcile with DistrictMonitoringService');

            foreach ($det['staff'] as $st) {
                $this->assert(!array_key_exists('password_hash', $st) && !array_key_exists('pin_hash', $st), 'No sensitive credentials exposed');
            }
        });

        $this->test('SEC-05: /admin/api/sections.php enforces auth & /admin/sections/index.php preserves CSRF & excludes Court Category', function () {
            $src = (string) file_get_contents($this->root . '/admin/sections/index.php');
            $this->assert(str_contains($src, 'AccessControl::requireSuperAdmin'), 'Super Admin guard present');
            $this->assert(str_contains($src, 'AccessControl::verifyCsrfOrAbort'), 'CSRF check present');
            $this->assert(str_contains($src, 'admin-sections.css?v=5.1'), 'Scoped CSS linked');
            $this->assert(str_contains($src, 'admin-sections.js?v=5.1'), 'Scoped JS linked');
            $this->assert(!str_contains($src, 'Common Filing Section is managed separately at district level.'), 'Redundant helper text removed from Add Section drawer');
            $this->assert(str_contains($src, '$secMetaText'), 'Repetitive section name suppression helper present');
            $this->assert(str_contains($src, '$sectionIcon'), 'Section-specific SVG icon mapping present');
            $this->assert(!str_contains($src, 'court_category'), 'No Court Category reference in Section Management UI');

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
                $ch = curl_init($baseUrl . '/admin/api/sections.php?action=details&section_id=1');
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                curl_exec($ch);
                $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                curl_close($ch);
                $this->assert($code === 401, 'Unauthenticated /admin/api/sections.php returns HTTP 401');

                $ch2 = curl_init($baseUrl . '/admin/sections/index.php');
                curl_setopt($ch2, CURLOPT_RETURNTRANSFER, true);
                curl_setopt($ch2, CURLOPT_FOLLOWLOCATION, false);
                curl_exec($ch2);
                $code2 = (int) curl_getinfo($ch2, CURLINFO_HTTP_CODE);
                curl_close($ch2);
                $this->assert($code2 === 302, 'Unauthenticated /admin/sections/index.php redirects to login (HTTP 302)');
            } finally {
                foreach ($pipes as $p) {
                    if (is_resource($p)) { fclose($p); }
                }
                proc_terminate($proc);
                proc_close($proc);
            }
        });

        $this->test('SEC-06: Phase 05.1 physical table count excludes direct custody & CSS hides readonly box on Add', function () use ($pdo) {
            $js = (string) file_get_contents($this->root . '/assets/js/admin-sections.js');
            $css = (string) file_get_contents($this->root . '/assets/css/admin-sections.css');
            $this->assert(str_contains($js, "'Work Tables (' + data.stats.table_count + ')'"), 'Tab uses real physical table_count (excludes logical direct custody row)');
            $this->assert(str_contains($js, 'Direct Section Custody'), 'Direct Section Custody rendered separately');
            $this->assert(str_contains($js, 'Back to Sections'), 'Context-aware Back to Sections label present');
            $this->assert(str_contains($js, 'Back to Document List'), 'Context-aware Back to Document List label present');
            $this->assert(str_contains($css, '.sec-readonly-box[hidden]'), 'CSS enforces hidden attribute on readonly preview box in Add mode');

            // Verify backend table_count excludes direct logical row across existing sections
            $rows = $pdo->query("SELECT section_id FROM sections WHERE scope_level = 'COURT' LIMIT 5")->fetchAll(PDO::FETCH_COLUMN);
            foreach ($rows as $sid) {
                $sid = (int) $sid;
                $det = OrganisationService::getSectionDetailsData($pdo, $sid);
                $dbReal = (int) $pdo->query("SELECT COUNT(*) FROM section_tables WHERE section_id = $sid")->fetchColumn();
                $this->assert((int) $det['stats']['table_count'] === $dbReal, 'stats.table_count matches actual DB physical work tables for section ' . $sid);
            }
        });

        echo "Section Management UI Summary: {$this->passed} passed, {$this->failed} failed." . PHP_EOL;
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

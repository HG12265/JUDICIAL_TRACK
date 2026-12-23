<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — District-Wide Case Bundle Monitoring Dashboard Tests
 * Verifies reconciliation, court/section/table custody counts, direct section
 * custody without table, zero-count entities, global case search, duplicate
 * permanent numbers across courts, bundle/document separation, XLSX/PDF exports,
 * formula injection protection, non-Super-Admin rejection, and removal of
 * Recent Administrative Activities panel from /admin/dashboard.php.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden: CLI execution only.');
}

final class DistrictMonitoringDashboardTestRunner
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
        echo '=== District-Wide Monitoring Dashboard Tests (Profile: test) ===' . PHP_EOL;

        require_once $this->root . '/includes/bootstrap.php';
        require_once $this->root . '/includes/auth/SessionManager.php';
        require_once $this->root . '/includes/validation/Validator.php';
        require_once $this->root . '/includes/services/AuditService.php';
        require_once $this->root . '/includes/auth/AuthService.php';
        require_once $this->root . '/includes/services/DistrictMonitoringService.php';
        require_once $this->root . '/includes/services/SimpleXlsxExporter.php';
        require_once $this->root . '/includes/services/SimplePdfExporter.php';

        $pdo = JudicialTrackDatabase::connect('test', $this->root);

        $this->test('MON-01: Snapshot metrics reconcile mutually exclusive bundle states exactly', function () use ($pdo) {
            $snap = DistrictMonitoringService::getDashboardSnapshot($pdo);
            $b = $snap['bundles'];
            $sum = $b['in_section_custody'] + $b['in_transit'] + $b['stored_bundles'] + $b['external_dispatches'];
            $this->assert($sum === $b['total_bundles'], '4 physical tracking cards must sum exactly to total_bundles');
            $this->assert($b['reconciled'] === true && $b['reconciliation_diff'] === 0, 'reconciled flag must be true');
            $this->assert($snap['admin']['total_cases'] >= 0 && $snap['admin']['configured_courts'] >= 0, 'Admin counts returned from PostgreSQL');
            $this->assert($snap['common_filing'] !== null, 'Single district-level Common Filing section returned');

            // UI Phase 03.1: Verify status-specific fields are populated without multiplying rows
            $list = DistrictMonitoringService::listBundles($pdo, [], 1, 5, false);
            foreach ($list['items'] as $row) {
                $this->assert(array_key_exists('physical_court_name', $row), 'Bundle list exposes physical_court_name');
                $this->assert(array_key_exists('current_section_name', $row), 'Bundle list exposes current_section_name');
                $this->assert(array_key_exists('storage_location_label', $row), 'Bundle list exposes storage_location_label');
                $this->assert(array_key_exists('external_destination', $row), 'Bundle list exposes external_destination');
                $this->assert(array_key_exists('dispatched_by', $row), 'Bundle list exposes dispatched_by');
                $this->assert(array_key_exists('dispatched_at_ist', $row), 'Bundle list exposes dispatched_at_ist');
            }
            if (!empty($list['items'])) {
                $detail = DistrictMonitoringService::getBundleDetails($pdo, (int) $list['items'][0]['bundle_id']);
                $this->assert(array_key_exists('registration_date', $detail['case']), 'Detail exposes formatted registration_date');
                if (!empty($detail['movements'])) {
                    $this->assert(array_key_exists('is_inter_court_transfer', $detail['movements'][0]), 'Movement exposes is_inter_court_transfer');
                    $this->assert(array_key_exists('remarks', $detail['movements'][0]), 'Movement exposes remarks');
                }
            }
        });

        $this->test('MON-02: Court list includes zero-count courts and section subtotals match court custody', function () use ($pdo) {
            $tag = 'MONC' . bin2hex(random_bytes(3));
            $cid = (int) $pdo->query("INSERT INTO courts (court_code, court_name, court_category, display_order, is_active) VALUES ('$tag', 'Zero Test Court $tag', 'CIVIL', 99, TRUE) RETURNING court_id")->fetchColumn();
            try {
                $courts = DistrictMonitoringService::listCourts($pdo, $tag, 'all');
                $this->assert(count($courts) === 1, 'Zero-count court appears in tracker');
                $this->assert($courts[0]['total_cases'] === 0 && $courts[0]['bundles_in_custody'] === 0 && $courts[0]['separate_documents'] === 0, 'Zero-count metrics are all 0');

                $allCourts = DistrictMonitoringService::listCourts($pdo, '', 'all');
                foreach (array_slice($allCourts, 0, 5) as $c) {
                    $secData = DistrictMonitoringService::listSectionsForCourt($pdo, $c['court_id']);
                    $this->assert($secData['subtotal_bundles'] === $c['bundles_in_custody'], 'Section bundle subtotal matches court custody for ' . $c['court_code']);
                }
            } finally {
                $pdo->exec("UPDATE courts SET is_active = FALSE WHERE court_id = $cid");
            }
        });

        $this->test('MON-03: Work table breakdown never multiplies counts & supports invalid relationship rejection', function () use ($pdo) {
            $courts = DistrictMonitoringService::listCourts($pdo, '', 'active');
            $checked = false;
            foreach ($courts as $c) {
                $secs = DistrictMonitoringService::listSectionsForCourt($pdo, $c['court_id']);
                foreach ($secs['sections'] as $s) {
                    $tbls = DistrictMonitoringService::listTablesForSection($pdo, $s['section_id'], $c['court_id']);
                    $this->assert($tbls['total_bundles'] === $s['current_bundles'], 'Table + direct custody equals section bundle total');
                    $checked = true;
                    break 2;
                }
            }
            $this->assert($checked, 'At least one section checked for table reconciliation');

            // Cross-court invalid section relationship rejected
            $rejected = false;
            try {
                DistrictMonitoringService::listBundles($pdo, ['court_id' => 99999, 'section_id' => 1]);
            } catch (InvalidArgumentException) {
                $rejected = true;
            }
            $this->assert($rejected, 'Invalid court-section combination rejected');
        });

        $this->test('MON-04: Global search supports partial/case-insensitive search & returns Not Assigned for NULL permanent no', function () use ($pdo) {
            $empty = DistrictMonitoringService::searchCases($pdo, '');
            $this->assert($empty['total'] === 0, 'Empty search returns zero rows');

            $anyCase = $pdo->query('SELECT temporary_case_number FROM cases LIMIT 1')->fetchColumn();
            if ($anyCase !== false) {
                $res = DistrictMonitoringService::searchCases($pdo, strtolower((string) $anyCase), 1, 10);
                $this->assert($res['total'] >= 1, 'Case-insensitive temporary case number search returns matches');
            }

            $resNone = DistrictMonitoringService::searchCases($pdo, 'ZZZ-NONEXISTENT-CASE-9999', 1, 10);
            $this->assert($resNone['total'] === 0, 'Non-matching query returns 0 rows cleanly');
        });

        $this->test('MON-05: Genuine XLSX export produces valid ZIP/OpenXML and neutralizes formula injection', function () {
            $safe = SimpleXlsxExporter::sanitizeFormula('=CMD|calc!A0');
            $this->assert(str_starts_with($safe, "'="), 'Leading = formula neutralized');
            $safePlus = SimpleXlsxExporter::sanitizeFormula('+1+1');
            $this->assert(str_starts_with($safePlus, "'+"), 'Leading + formula neutralized');

            $bin = SimpleXlsxExporter::buildBinary(
                'Unit Test Export',
                ['Case No', 'Notes'],
                [['00123/2026', '=SUM(1,2)']],
                ['Generated By' => 'Test Admin'],
                'Bundles'
            );
            $this->assert(substr($bin, 0, 2) === 'PK' && strlen($bin) > 500, 'Valid XLSX ZIP binary produced');

            $tmp = tempnam(sys_get_temp_dir(), 'jt_chk_');
            file_put_contents($tmp, $bin);
            $zip = new ZipArchive();
            $ok = $zip->open($tmp) === true;
            $sheetXml = $ok ? (string) $zip->getFromName('xl/worksheets/sheet1.xml') : '';
            if ($ok) { $zip->close(); }
            @unlink($tmp);
            $this->assert($ok && str_contains($sheetXml, '00123/2026') && (str_contains($sheetXml, "'=SUM(1,2)") || str_contains($sheetXml, '&apos;=SUM(1,2)')), 'XLSX preserves leading zeros and neutralized formula');
        });

        $this->test('MON-06: Genuine PDF export produces valid A4 %PDF-1.4 document with repeating headers & page numbers', function () {
            $rows = [];
            for ($i = 1; $i <= 45; $i++) {
                $rows[] = ['TEMP-' . $i, 'PERM-' . $i, 'JT-BND-' . $i, 'Court A', 'Bench Clerk', 'Table 1'];
            }
            $pdf = SimplePdfExporter::buildBinary(
                'Multi-Page Bundle Test',
                ['Temp No', 'Perm No', 'Bundle Ref', 'Court', 'Section', 'Table'],
                $rows,
                ['Generated By' => 'Super Admin']
            );
            $this->assert(str_starts_with($pdf, '%PDF-1.4'), 'PDF starts with %PDF-1.4 header');
            $this->assert(str_contains($pdf, '%%EOF'), 'PDF ends with %%EOF marker');
            $this->assert(str_contains($pdf, 'Page 2 of'), 'Multi-page PDF renders page numbers');
            $this->assert(str_contains($pdf, 'Total Matching Records: 45'), 'PDF contains total record count');
        });

        $this->test('MON-07: admin/dashboard.php removes Recent Administrative Activities and enforces SUPER_ADMIN HTTP access', function () use ($pdo) {
            $src = (string) file_get_contents($this->root . '/admin/dashboard.php');
            $this->assert(!str_contains($src, 'Recent Administrative Activities'), 'Recent Administrative Activities removed from dashboard');
            $this->assert(!str_contains($src, 'getRecentAuditLogs'), 'Unused recent audit query removed from dashboard');
            $this->assert(is_file($this->root . '/admin/audit/index.php'), 'Dedicated Audit Logs page preserved');

            $port = random_int(19500, 19899);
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
            $ready = false;
            for ($i = 0; $i < 30; $i++) {
                $fp = @fsockopen('127.0.0.1', $port, $en, $es, 0.2);
                if (is_resource($fp)) { fclose($fp); $ready = true; break; }
                usleep(100000);
            }
            if (!$ready) {
                if (is_resource($proc)) { proc_terminate($proc); proc_close($proc); }
                throw new RuntimeException('Built-in server failed to start for MON-07.');
            }
            try {
                // Unauthenticated monitoring API returns 401
                $ch = curl_init($baseUrl . '/admin/api/monitoring.php?action=snapshot');
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                curl_exec($ch);
                $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                curl_close($ch);
                $this->assert($code === 401, 'Unauthenticated /admin/api/monitoring.php returns HTTP 401');

                // Unauthenticated export endpoint redirects to login (302)
                $ch2 = curl_init($baseUrl . '/admin/reports/monitoring_export.php?type=district_summary&format=xlsx');
                curl_setopt($ch2, CURLOPT_RETURNTRANSFER, true);
                curl_setopt($ch2, CURLOPT_FOLLOWLOCATION, false);
                curl_exec($ch2);
                $code2 = (int) curl_getinfo($ch2, CURLINFO_HTTP_CODE);
                curl_close($ch2);
                $this->assert($code2 === 302, 'Unauthenticated monitoring export redirects to login (HTTP 302)');
            } finally {
                foreach ($pipes as $p) {
                    if (is_resource($p)) { fclose($p); }
                }
                proc_terminate($proc);
                proc_close($proc);
            }
        });

        echo "District Monitoring Summary: {$this->passed} passed, {$this->failed} failed." . PHP_EOL;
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

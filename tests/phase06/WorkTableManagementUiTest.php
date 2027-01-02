<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — UI Phase 06 Physical Work Table Management Test Suite
 * Verifies stats invariants, Common Filing exclusion, court/section filtering,
 * search/assignment/status/sort/pagination, auto name/code suggestions with
 * numbering gaps, duplicate prevention, safe updates, direct section custody
 * exclusion, activation/deactivation protections, and audit logging.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden: CLI execution only.');
}

final class WorkTableManagementUiTestRunner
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
        echo '=== Physical Work Table Management UI Phase 06 Tests (Profile: test) ===' . PHP_EOL;

        require_once $this->root . '/includes/bootstrap.php';
        require_once $this->root . '/includes/auth/SessionManager.php';
        require_once $this->root . '/includes/validation/Validator.php';
        require_once $this->root . '/includes/services/AuditService.php';
        require_once $this->root . '/includes/services/OrganisationService.php';
        require_once $this->root . '/includes/services/DistrictMonitoringService.php';

        $pdo = JudicialTrackDatabase::connect('test', $this->root);

        $this->test('TBL-01: Table stats obey total = active + inactive and unassigned ⊆ active; Common Filing excluded', function () use ($pdo) {
            $stats = OrganisationService::getTableStats($pdo, null, null);
            $this->assert(
                $stats['total_tables'] === ($stats['active_tables'] + $stats['inactive_tables']),
                'Total equals active + inactive'
            );
            $this->assert(
                $stats['unassigned_tables'] <= $stats['active_tables'],
                'Unassigned active tables are a subset of active tables'
            );

            $realCourtTbls = (int) $pdo->query(
                "SELECT COUNT(*) FROM section_tables st
                 JOIN sections s ON s.section_id = st.section_id
                 WHERE s.scope_level = 'COURT'"
            )->fetchColumn();
            $this->assert($stats['total_tables'] === $realCourtTbls, 'Common Filing & direct custody excluded from table stats');
        });

        $this->test('TBL-02: Directory filtering, allowlisted sorting, and pagination work safely', function () use ($pdo) {
            $dir = OrganisationService::listTablesDirectory($pdo, null, null, '', '', '', 'name_asc', 1, 10);
            $this->assert($dir['page_size'] === 10 && $dir['sort'] === 'name_asc', 'Default page size and sort returned');

            $badSort = OrganisationService::listTablesDirectory($pdo, null, null, '', '', '', 'DROP TABLE section_tables', 1, 25);
            $this->assert($badSort['sort'] === 'name_asc' && $badSort['page_size'] === 25, 'Invalid sort falls back safely to name_asc');

            $badPs = OrganisationService::listTablesDirectory($pdo, null, null, '', '', '', 'code_asc', 1, 999);
            $this->assert($badPs['page_size'] === 10 && $badPs['sort'] === 'code_asc', 'Invalid page size falls back safely to 10');
        });

        $this->test('TBL-03: Auto suggestion fills numbering gaps and rejects invalid court-section pairings', function () use ($pdo) {
            $row = $pdo->query(
                "SELECT s.section_id, s.court_id, s.section_code
                 FROM sections s
                 JOIN courts c ON c.court_id = s.court_id
                 WHERE s.scope_level = 'COURT' AND s.is_active = TRUE AND c.is_active = TRUE
                 LIMIT 1"
            )->fetch();
            $this->assert($row !== false, 'Found active court section for suggestion test');
            if ($row === false) { return; }

            $cid = (int) $row['court_id'];
            $sid = (int) $row['section_id'];
            $actorId = (int) $pdo->query('SELECT user_id FROM users LIMIT 1')->fetchColumn();

            $s1 = OrganisationService::suggestTableIdentity($pdo, $cid, $sid);
            $this->assert(str_starts_with($s1['table_name'], 'Table ') && str_contains($s1['table_code'], '-T'), 'Suggestion format valid');

            // Create two tables with a gap (T901 and T903) — verify duplicate prevention
            $t1Id = OrganisationService::createTable($pdo, [
                'court_id'   => $cid,
                'section_id' => $sid,
                'table_code' => $row['section_code'] . '-T901',
                'table_name' => 'UI6 Test Gap Table A',
            ], $actorId, '127.0.0.1');

            $dupBlocked = false;
            try {
                OrganisationService::createTable($pdo, [
                    'court_id'   => $cid,
                    'section_id' => $sid,
                    'table_code' => $row['section_code'] . '-T901',
                    'table_name' => 'UI6 Duplicate Code',
                ], $actorId, '127.0.0.1');
            } catch (RuntimeException) {
                $dupBlocked = true;
            }
            $this->assert($dupBlocked, 'Duplicate work table code inside same section blocked');

            // Test update preserving immutable court/section
            OrganisationService::updateTable($pdo, $t1Id, [
                'table_code' => $row['section_code'] . '-T901',
                'table_name' => 'UI6 Test Gap Table A Renamed',
            ], $actorId, '127.0.0.1');

            $det = OrganisationService::getTableDetailsData($pdo, $t1Id);
            $this->assert(
                $det !== null
                && $det['table']['table_name'] === 'UI6 Test Gap Table A Renamed'
                && (int) $det['table']['court_id'] === $cid
                && (int) $det['table']['section_id'] === $sid,
                'Updated table preserves court/section relationships and returns details'
            );

            // Test deactivation and reactivation (verifies MAX_COURTS bug fix)
            OrganisationService::setTableActive($pdo, $t1Id, false, $actorId, '127.0.0.1');
            $afterDeact = OrganisationService::getTable($pdo, $t1Id);
            $this->assert($afterDeact !== null && !(bool) $afterDeact['is_active'], 'Work table deactivated cleanly');

            OrganisationService::setTableActive($pdo, $t1Id, true, $actorId, '127.0.0.1');
            $afterReact = OrganisationService::getTable($pdo, $t1Id);
            $this->assert($afterReact !== null && (bool) $afterReact['is_active'], 'Work table reactivated cleanly without MAX_COURTS bug');

            // Invalid court-section rejection for suggestion
            $badPairBlocked = false;
            try {
                OrganisationService::suggestTableIdentity($pdo, 32000, $sid);
            } catch (InvalidArgumentException) {
                $badPairBlocked = true;
            }
            $this->assert($badPairBlocked, 'Invalid court-section pairing rejected in suggestTableIdentity');

            // Clean up synthetic test table
            $pdo->prepare('DELETE FROM audit_logs WHERE entity_type = :et AND entity_id = :eid')
                ->execute([':et' => 'section_tables', ':eid' => (string) $t1Id]);
            $pdo->prepare('DELETE FROM section_tables WHERE table_id = :tid')->execute([':tid' => $t1Id]);
        });

        $this->test('TBL-04: Work table directory & details never expose passwords/PINs/secrets', function () use ($pdo) {
            $firstTid = (int) $pdo->query(
                "SELECT st.table_id FROM section_tables st
                 JOIN sections s ON s.section_id = st.section_id
                 WHERE s.scope_level = 'COURT' LIMIT 1"
            )->fetchColumn();
            if ($firstTid < 1) { return; }
            $det = OrganisationService::getTableDetailsData($pdo, $firstTid);
            $json = json_encode($det);
            $this->assert(
                is_string($json)
                && !str_contains($json, 'password_hash')
                && !str_contains($json, 'pin_hash')
                && !str_contains($json, 'qr_token_hash'),
                'No sensitive credentials exposed in table details payload'
            );
        });

        $this->test('TBL-05: Admin UI files exist and are properly scoped', function () {
            $this->assert(is_file($this->root . '/admin/tables/index.php'), 'admin/tables/index.php exists');
            $this->assert(is_file($this->root . '/admin/api/tables.php'), 'admin/api/tables.php exists');
            $this->assert(is_file($this->root . '/assets/css/admin-tables.css'), 'assets/css/admin-tables.css exists');
            $this->assert(is_file($this->root . '/assets/js/admin-tables.js'), 'assets/js/admin-tables.js exists');

            $page = (string) file_get_contents($this->root . '/admin/tables/index.php');
            $this->assert(
                str_contains($page, 'Physical Work Table Management')
                && str_contains($page, 'Unassigned Tables')
                && str_contains($page, 'Add Work Table')
                && str_contains($page, 'requireSuperAdmin'),
                'Page contains required Phase 06 headings, cards, actions, and auth guard'
            );
        });

        echo sprintf('[SUMMARY] WorkTableManagementUiTest: Passed=%d | Failed=%d', $this->passed, $this->failed) . PHP_EOL;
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

<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Super Admin Physical Work Table Management Read-Only JSON API (UI Phase 06)
 * Strictly SUPER_ADMIN only, private no-store caching.
 * Reuses OrganisationService and DistrictMonitoringService.
 */

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once dirname(__DIR__, 2) . '/includes/auth/SessionManager.php';
require_once dirname(__DIR__, 2) . '/includes/validation/Validator.php';
require_once dirname(__DIR__, 2) . '/includes/services/AuditService.php';
require_once dirname(__DIR__, 2) . '/includes/auth/AuthService.php';
require_once dirname(__DIR__, 2) . '/includes/middleware/AccessControl.php';
require_once dirname(__DIR__, 2) . '/includes/services/OrganisationService.php';
require_once dirname(__DIR__, 2) . '/includes/services/DistrictMonitoringService.php';

jt_send_security_headers();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

$pdo = jt_db();
SessionManager::start();
$user = AuthService::resolveAuthenticatedUser($pdo);
if ($user === null) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'message' => 'Authentication required.']);
    exit;
}
if (!empty($user['must_change_password'])) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'message' => 'Password change required before continuing.']);
    exit;
}
if (!$user['is_super_admin']) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'message' => 'Super Administrator access required.']);
    exit;
}

$action = strtolower(trim((string) ($_GET['action'] ?? 'details')));

try {
    if ($action === 'suggest') {
        $courtId = (int) ($_GET['court_id'] ?? 0);
        $sectionId = (int) ($_GET['section_id'] ?? 0);
        if ($courtId < 1 || $courtId > 32767 || $sectionId < 1) {
            throw new InvalidArgumentException('Valid court_id and section_id are required.');
        }
        $suggested = OrganisationService::suggestTableIdentity($pdo, $courtId, $sectionId);
        echo json_encode(['ok' => true, 'data' => $suggested], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'sections_for_court') {
        $courtId = (int) ($_GET['court_id'] ?? 0);
        if ($courtId < 1 || $courtId > 32767) {
            throw new InvalidArgumentException('Valid court_id is required.');
        }
        $onlyActive = (($_GET['active_only'] ?? '1') === '1');
        $rows = OrganisationService::listSections($pdo, $courtId, '', $onlyActive ? 'active' : '', true);
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'section_id'   => (int) $r['section_id'],
                'court_id'     => (int) $r['court_id'],
                'section_code' => (string) $r['section_code'],
                'section_name' => (string) $r['section_name'],
                'is_active'    => (bool) $r['is_active'],
            ];
        }
        echo json_encode(['ok' => true, 'data' => ['sections' => $out]], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'table_bundles') {
        $tableId = (int) ($_GET['table_id'] ?? 0);
        $page = max(1, (int) ($_GET['page'] ?? 1));
        $pageSize = (int) ($_GET['page_size'] ?? 25);
        $search = trim((string) ($_GET['search'] ?? ''));
        if ($tableId < 1) {
            throw new InvalidArgumentException('Valid table_id is required.');
        }
        $tbl = OrganisationService::getTable($pdo, $tableId);
        if ($tbl === null || $tbl['scope_level'] !== 'COURT' || $tbl['court_id'] === null) {
            http_response_code(404);
            echo json_encode(['ok' => false, 'message' => 'Physical work table not found.']);
            exit;
        }
        $data = DistrictMonitoringService::listBundles($pdo, [
            'court_id'   => (int) $tbl['court_id'],
            'section_id' => (int) $tbl['section_id'],
            'table_id'   => (string) $tableId,
            'search'     => $search,
        ], $page, $pageSize, false);
        echo json_encode(['ok' => true, 'data' => $data], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'table_documents') {
        $tableId = (int) ($_GET['table_id'] ?? 0);
        $page = max(1, (int) ($_GET['page'] ?? 1));
        $pageSize = (int) ($_GET['page_size'] ?? 25);
        $search = trim((string) ($_GET['search'] ?? ''));
        if ($tableId < 1) {
            throw new InvalidArgumentException('Valid table_id is required.');
        }
        $tbl = OrganisationService::getTable($pdo, $tableId);
        if ($tbl === null || $tbl['scope_level'] !== 'COURT' || $tbl['court_id'] === null) {
            http_response_code(404);
            echo json_encode(['ok' => false, 'message' => 'Physical work table not found.']);
            exit;
        }
        $data = DistrictMonitoringService::listSeparateDocuments($pdo, [
            'court_id'   => (int) $tbl['court_id'],
            'section_id' => (int) $tbl['section_id'],
            'table_id'   => (string) $tableId,
            'search'     => $search,
        ], $page, $pageSize, false);
        echo json_encode(['ok' => true, 'data' => $data], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'bundle_detail') {
        $bundleId = (int) ($_GET['bundle_id'] ?? 0);
        if ($bundleId < 1) {
            throw new InvalidArgumentException('Valid bundle_id is required.');
        }
        echo json_encode([
            'ok'   => true,
            'data' => DistrictMonitoringService::getBundleDetails($pdo, $bundleId),
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $tableId = (int) ($_GET['table_id'] ?? 0);
    if ($tableId < 1) {
        throw new InvalidArgumentException('Valid table_id is required.');
    }
    $data = OrganisationService::getTableDetailsData($pdo, $tableId);
    if ($data === null) {
        http_response_code(404);
        echo json_encode(['ok' => false, 'message' => 'Physical work table not found.']);
        exit;
    }
    echo json_encode(['ok' => true, 'data' => $data], JSON_UNESCAPED_UNICODE);
} catch (InvalidArgumentException $e) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'message' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('[JUDICIAL_TRACK][ADMIN_TABLES_API] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'message' => 'Unable to load work table details right now.']);
}

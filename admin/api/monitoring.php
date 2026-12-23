<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Super Admin District-Wide Monitoring JSON API
 * Strictly SUPER_ADMIN only, read-only, private no-store caching.
 */

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once dirname(__DIR__, 2) . '/includes/auth/SessionManager.php';
require_once dirname(__DIR__, 2) . '/includes/validation/Validator.php';
require_once dirname(__DIR__, 2) . '/includes/services/AuditService.php';
require_once dirname(__DIR__, 2) . '/includes/auth/AuthService.php';
require_once dirname(__DIR__, 2) . '/includes/middleware/AccessControl.php';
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
    echo json_encode(['ok' => false, 'message' => 'Password change required before accessing monitoring data.']);
    exit;
}
if (!$user['is_super_admin']) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'message' => 'Super Administrator access required.']);
    exit;
}

$action = strtolower(trim((string) ($_GET['action'] ?? 'snapshot')));

try {
    switch ($action) {
        case 'snapshot':
            echo json_encode(['ok' => true, 'data' => DistrictMonitoringService::getDashboardSnapshot($pdo)], JSON_UNESCAPED_UNICODE);
            break;

        case 'courts':
            $q = (string) ($_GET['q'] ?? '');
            $status = (string) ($_GET['status'] ?? 'all');
            echo json_encode([
                'ok'         => true,
                'courts'     => DistrictMonitoringService::listCourts($pdo, $q, $status),
                'updated_at' => DistrictMonitoringService::nowIstLabel(),
            ], JSON_UNESCAPED_UNICODE);
            break;

        case 'sections':
            $courtId = (int) ($_GET['court_id'] ?? 0);
            if ($courtId <= 0) {
                throw new InvalidArgumentException('Valid court_id is required.');
            }
            echo json_encode([
                'ok'   => true,
                'data' => DistrictMonitoringService::listSectionsForCourt($pdo, $courtId),
            ], JSON_UNESCAPED_UNICODE);
            break;

        case 'tables':
            $sectionId = (int) ($_GET['section_id'] ?? 0);
            $courtId = isset($_GET['court_id']) && $_GET['court_id'] !== '' ? (int) $_GET['court_id'] : null;
            if ($sectionId <= 0) {
                throw new InvalidArgumentException('Valid section_id is required.');
            }
            echo json_encode([
                'ok'   => true,
                'data' => DistrictMonitoringService::listTablesForSection($pdo, $sectionId, $courtId),
            ], JSON_UNESCAPED_UNICODE);
            break;

        case 'search':
            $q = (string) ($_GET['q'] ?? '');
            $page = max(1, (int) ($_GET['page'] ?? 1));
            $pageSize = (int) ($_GET['page_size'] ?? 25);
            echo json_encode([
                'ok'   => true,
                'data' => DistrictMonitoringService::searchCases($pdo, $q, $page, $pageSize),
            ], JSON_UNESCAPED_UNICODE);
            break;

        case 'bundles':
            $filters = [
                'court_id'   => (int) ($_GET['court_id'] ?? 0),
                'section_id' => (int) ($_GET['section_id'] ?? 0),
                'table_id'   => (string) ($_GET['table_id'] ?? ''),
                'state'      => (string) ($_GET['state'] ?? ''),
                'status'     => (string) ($_GET['status'] ?? ''),
                'search'     => (string) ($_GET['q'] ?? ''),
            ];
            $page = max(1, (int) ($_GET['page'] ?? 1));
            $pageSize = (int) ($_GET['page_size'] ?? 25);
            echo json_encode([
                'ok'   => true,
                'data' => DistrictMonitoringService::listBundles($pdo, $filters, $page, $pageSize, false),
            ], JSON_UNESCAPED_UNICODE);
            break;

        case 'documents':
            $filters = [
                'court_id'   => (int) ($_GET['court_id'] ?? 0),
                'section_id' => (int) ($_GET['section_id'] ?? 0),
                'table_id'   => (string) ($_GET['table_id'] ?? ''),
                'search'     => (string) ($_GET['q'] ?? ''),
            ];
            $page = max(1, (int) ($_GET['page'] ?? 1));
            $pageSize = (int) ($_GET['page_size'] ?? 25);
            echo json_encode([
                'ok'   => true,
                'data' => DistrictMonitoringService::listSeparateDocuments($pdo, $filters, $page, $pageSize, false),
            ], JSON_UNESCAPED_UNICODE);
            break;

        case 'bundle_detail':
            $bundleId = (int) ($_GET['bundle_id'] ?? 0);
            if ($bundleId <= 0) {
                throw new InvalidArgumentException('Valid bundle_id is required.');
            }
            echo json_encode([
                'ok'   => true,
                'data' => DistrictMonitoringService::getBundleDetails($pdo, $bundleId),
            ], JSON_UNESCAPED_UNICODE);
            break;

        default:
            http_response_code(400);
            echo json_encode(['ok' => false, 'message' => 'Unsupported monitoring action.']);
    }
} catch (InvalidArgumentException $e) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'message' => $e->getMessage()]);
} catch (Throwable) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'message' => 'Unable to load monitoring data right now.']);
}

<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Super Admin Common Filing Read-Only JSON API (UI Phase 07)
 * Strictly SUPER_ADMIN only, resolves district Common Filing section server-side.
 */

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once dirname(__DIR__, 2) . '/includes/auth/SessionManager.php';
require_once dirname(__DIR__, 2) . '/includes/validation/Validator.php';
require_once dirname(__DIR__, 2) . '/includes/services/AuditService.php';
require_once dirname(__DIR__, 2) . '/includes/auth/AuthService.php';
require_once dirname(__DIR__, 2) . '/includes/middleware/AccessControl.php';
require_once dirname(__DIR__, 2) . '/includes/services/OrganisationService.php';
require_once dirname(__DIR__, 2) . '/includes/services/DistrictMonitoringService.php';
require_once dirname(__DIR__, 2) . '/includes/services/CommonFilingAdminService.php';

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

$cf = OrganisationService::getCommonFilingSection($pdo);
if ($cf === null) {
    http_response_code(404);
    echo json_encode(['ok' => false, 'message' => 'District Common Filing Section not found.']);
    exit;
}
$cfId = (int) $cf['section_id'];

$action = strtolower(trim((string) ($_GET['action'] ?? 'stats')));
$page = max(1, (int) ($_GET['page'] ?? 1));
$pageSize = (int) ($_GET['page_size'] ?? 10);

try {
    switch ($action) {
        case 'stats':
            echo json_encode(['ok' => true, 'data' => CommonFilingAdminService::getStats($pdo, $cfId)], JSON_UNESCAPED_UNICODE);
            break;

        case 'suggest_table':
            echo json_encode(['ok' => true, 'data' => CommonFilingAdminService::suggestTableIdentity($pdo, $cfId)], JSON_UNESCAPED_UNICODE);
            break;

        case 'staff':
            $data = CommonFilingAdminService::listAssignedStaff($pdo, $cfId, [
                'search'   => (string) ($_GET['search'] ?? ''),
                'table_id' => (string) ($_GET['table_id'] ?? ''),
            ], $page, $pageSize);
            echo json_encode(['ok' => true, 'data' => $data], JSON_UNESCAPED_UNICODE);
            break;

        case 'tables':
            $data = CommonFilingAdminService::listWorkTables($pdo, $cfId, [
                'search'     => (string) ($_GET['search'] ?? ''),
                'status'     => (string) ($_GET['status'] ?? ''),
                'assignment' => (string) ($_GET['assignment'] ?? ''),
            ], $page, $pageSize);
            echo json_encode(['ok' => true, 'data' => $data], JSON_UNESCAPED_UNICODE);
            break;

        case 'table_detail':
            $tableId = (int) ($_GET['table_id'] ?? 0);
            if ($tableId < 1) {
                throw new InvalidArgumentException('Valid table_id is required.');
            }
            $det = CommonFilingAdminService::getTableDetails($pdo, $cfId, $tableId);
            if ($det === null) {
                http_response_code(404);
                echo json_encode(['ok' => false, 'message' => 'Common Filing work table not found.']);
                exit;
            }
            echo json_encode(['ok' => true, 'data' => $det], JSON_UNESCAPED_UNICODE);
            break;

        case 'table_bundles':
            $tableId = (int) ($_GET['table_id'] ?? 0);
            if ($tableId < 1) {
                throw new InvalidArgumentException('Valid table_id is required.');
            }
            $chk = $pdo->prepare('SELECT 1 FROM section_tables WHERE table_id = :tid AND section_id = :sid');
            $chk->execute([':tid' => $tableId, ':sid' => $cfId]);
            if ($chk->fetchColumn() === false) {
                http_response_code(404);
                echo json_encode(['ok' => false, 'message' => 'Work table does not belong to Common Filing Section.']);
                exit;
            }
            $data = CommonFilingAdminService::listBundlesInCustody($pdo, $cfId, [
                'table_id' => (string) $tableId,
                'search'   => (string) ($_GET['search'] ?? ''),
            ], $page, $pageSize, false);
            echo json_encode(['ok' => true, 'data' => $data], JSON_UNESCAPED_UNICODE);
            break;

        case 'table_documents':
            $tableId = (int) ($_GET['table_id'] ?? 0);
            if ($tableId < 1) {
                throw new InvalidArgumentException('Valid table_id is required.');
            }
            $chk = $pdo->prepare('SELECT 1 FROM section_tables WHERE table_id = :tid AND section_id = :sid');
            $chk->execute([':tid' => $tableId, ':sid' => $cfId]);
            if ($chk->fetchColumn() === false) {
                http_response_code(404);
                echo json_encode(['ok' => false, 'message' => 'Work table does not belong to Common Filing Section.']);
                exit;
            }
            $data = DistrictMonitoringService::listSeparateDocuments($pdo, [
                'section_id' => $cfId,
                'table_id'   => (string) $tableId,
                'search'     => (string) ($_GET['search'] ?? ''),
            ], $page, $pageSize, false);
            echo json_encode(['ok' => true, 'data' => $data], JSON_UNESCAPED_UNICODE);
            break;

        case 'registered_cases':
            $data = CommonFilingAdminService::listRegisteredCases($pdo, [
                'search'            => (string) ($_GET['search'] ?? ''),
                'original_court_id' => (int) ($_GET['original_court_id'] ?? 0),
                'current_court_id'  => (int) ($_GET['current_court_id'] ?? 0),
                'date_from'         => (string) ($_GET['date_from'] ?? ''),
                'date_to'           => (string) ($_GET['date_to'] ?? ''),
            ], $page, $pageSize, false);
            echo json_encode(['ok' => true, 'data' => $data], JSON_UNESCAPED_UNICODE);
            break;

        case 'custody':
            $data = CommonFilingAdminService::listBundlesInCustody($pdo, $cfId, [
                'search'   => (string) ($_GET['search'] ?? ''),
                'court_id' => (int) ($_GET['court_id'] ?? 0),
                'table_id' => (string) ($_GET['table_id'] ?? ''),
            ], $page, $pageSize, false);
            echo json_encode(['ok' => true, 'data' => $data], JSON_UNESCAPED_UNICODE);
            break;

        case 'dispatches':
            $data = CommonFilingAdminService::listDispatchHistory($pdo, $cfId, [
                'view'          => (string) ($_GET['view'] ?? 'all'),
                'search'        => (string) ($_GET['search'] ?? ''),
                'dest_court_id' => (int) ($_GET['dest_court_id'] ?? 0),
                'date_from'     => (string) ($_GET['date_from'] ?? ''),
                'date_to'       => (string) ($_GET['date_to'] ?? ''),
            ], $page, $pageSize, false);
            echo json_encode(['ok' => true, 'data' => $data], JSON_UNESCAPED_UNICODE);
            break;

        case 'bundle_detail':
            $bundleId = (int) ($_GET['bundle_id'] ?? 0);
            if ($bundleId < 1) {
                throw new InvalidArgumentException('Valid bundle_id is required.');
            }
            echo json_encode([
                'ok'   => true,
                'data' => DistrictMonitoringService::getBundleDetails($pdo, $bundleId),
            ], JSON_UNESCAPED_UNICODE);
            break;

        default:
            throw new InvalidArgumentException('Unsupported API action.');
    }
} catch (InvalidArgumentException $e) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'message' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('[JUDICIAL_TRACK][ADMIN_CF_API] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'message' => 'Unable to load Common Filing data right now.']);
}

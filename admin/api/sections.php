<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Super Admin Section Management Read-Only JSON API (UI Phase 05)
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
        $typeId = (int) ($_GET['section_type_id'] ?? 0);
        if ($courtId < 1 || $courtId > 32767 || $typeId < 1) {
            throw new InvalidArgumentException('Valid court_id and section_type_id are required.');
        }
        $suggested = OrganisationService::suggestSectionIdentity($pdo, $courtId, $typeId);
        echo json_encode(['ok' => true, 'data' => $suggested], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'section_bundles') {
        $courtId = (int) ($_GET['court_id'] ?? 0);
        $sectionId = (int) ($_GET['section_id'] ?? 0);
        $tableId = (string) ($_GET['table_id'] ?? '');
        $page = max(1, (int) ($_GET['page'] ?? 1));
        $pageSize = (int) ($_GET['page_size'] ?? 25);
        if ($courtId < 1 || $courtId > 32767 || $sectionId < 1) {
            throw new InvalidArgumentException('Valid court_id and section_id are required.');
        }
        $data = DistrictMonitoringService::listBundles($pdo, [
            'court_id'   => $courtId,
            'section_id' => $sectionId,
            'table_id'   => $tableId,
        ], $page, $pageSize, false);
        echo json_encode(['ok' => true, 'data' => $data], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'section_documents') {
        $courtId = (int) ($_GET['court_id'] ?? 0);
        $sectionId = (int) ($_GET['section_id'] ?? 0);
        $tableId = (string) ($_GET['table_id'] ?? '');
        $page = max(1, (int) ($_GET['page'] ?? 1));
        $pageSize = (int) ($_GET['page_size'] ?? 25);
        if ($courtId < 1 || $courtId > 32767 || $sectionId < 1) {
            throw new InvalidArgumentException('Valid court_id and section_id are required.');
        }
        $chk = $pdo->prepare("SELECT 1 FROM sections WHERE section_id = :sid AND court_id = :cid AND scope_level = 'COURT'");
        $chk->execute([':sid' => $sectionId, ':cid' => $courtId]);
        if ($chk->fetchColumn() === false) {
            throw new InvalidArgumentException('Section does not belong to the selected court.');
        }
        $data = DistrictMonitoringService::listSeparateDocuments($pdo, [
            'court_id'   => $courtId,
            'section_id' => $sectionId,
            'table_id'   => $tableId,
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

    $sectionId = (int) ($_GET['section_id'] ?? 0);
    if ($sectionId < 1) {
        throw new InvalidArgumentException('Valid section_id is required.');
    }
    $data = OrganisationService::getSectionDetailsData($pdo, $sectionId);
    if ($data === null) {
        http_response_code(404);
        echo json_encode(['ok' => false, 'message' => 'Section not found.']);
        exit;
    }
    echo json_encode(['ok' => true, 'data' => $data], JSON_UNESCAPED_UNICODE);
} catch (InvalidArgumentException $e) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'message' => $e->getMessage()]);
} catch (Throwable) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'message' => 'Unable to load section data right now.']);
}

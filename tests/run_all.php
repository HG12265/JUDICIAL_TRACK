<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Master Automated Test Runner (Phases 01, 02, 03 & 04)
 * CLI-only execution:
 *   php tests/run_all.php [--homepage-only]
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden: CLI execution only.');
}

$options = getopt('', ['homepage-only']);
$homepageOnly = array_key_exists('homepage-only', $options);

$root = dirname(__DIR__);
require_once $root . '/tests/phase02/HomepageRegressionTest.php';
require_once $root . '/tests/database/DatabaseIntegrationTest.php';
require_once $root . '/tests/phase03/Phase03SecurityAndAdminTest.php';
require_once $root . '/tests/phase04/Phase04WorkspacesTest.php';
require_once $root . '/tests/phase05/Phase05CaseRegistrationTest.php';
require_once $root . '/tests/phase06/Phase06QrManagementTest.php';
require_once $root . '/tests/phase07/Phase07MovementTest.php';
require_once $root . '/tests/phase08/Phase08SealingTest.php';
require_once $root . '/tests/phase09/Phase09ScrutinyTest.php';
require_once $root . '/tests/phase10/Phase10BenchClerkTest.php';
require_once $root . '/tests/phase11/Phase11MovementOnlyCorrectionTest.php';
require_once $root . '/tests/phase12/Phase12CopySectionTest.php';
require_once $root . '/tests/phase13/Phase13StenoMovementTest.php';
require_once $root . '/tests/phase14/Phase14CourtTransferTest.php';
require_once $root . '/tests/phase16/Phase16StorageMovementTest.php';
require_once $root . '/tests/auth/StaffQrPinAuthenticationTest.php';
require_once $root . '/tests/phase03/DistrictMonitoringDashboardTest.php';
require_once $root . '/tests/phase04/CourtManagementUiTest.php';
require_once $root . '/tests/phase05/SectionManagementUiTest.php';
require_once $root . '/tests/phase06/WorkTableManagementUiTest.php';
require_once $root . '/tests/phase07/CommonFilingAdminUiTest.php';
require_once $root . '/tests/phase08/StaffManagementUiTest.php';
require_once $root . '/tests/phase09/UserAccountManagementUiTest.php';
require_once $root . '/tests/phase10/RolesPermissionsUiTest.php';

$homeRunner = new HomepageRegressionRunner($root);
$homeExit = $homeRunner->run();

if ($homepageOnly) {
    exit($homeExit);
}

echo PHP_EOL;
$dbRunner = new DatabaseIntegrationTestRunner($root);
$dbExit = $dbRunner->run();

echo PHP_EOL;
$p3Runner = new Phase03SecurityAndAdminTestRunner($root);
$p3Exit = $p3Runner->run();

echo PHP_EOL;
$p4Runner = new Phase04WorkspacesTestRunner($root);
$p4Exit = $p4Runner->run();

echo PHP_EOL;
$p5Runner = new Phase05CaseRegistrationTestRunner($root);
$p5Exit = $p5Runner->run();

echo PHP_EOL;
$p6Runner = new Phase06QrManagementTestRunner($root);
$p6Exit = $p6Runner->run();

echo PHP_EOL;
$p7Runner = new Phase07MovementTestRunner($root);
$p7Exit = $p7Runner->run();

echo PHP_EOL;
$p8Runner = new Phase08SealingTestRunner($root);
$p8Exit = $p8Runner->run();

echo PHP_EOL;
$p9Runner = new Phase09ScrutinyTestRunner($root);
$p9Exit = $p9Runner->run();

echo PHP_EOL;
$p10Runner = new Phase10BenchClerkTestRunner($root);
$p10Exit = $p10Runner->run();

echo PHP_EOL;
$p11Runner = new Phase11MovementOnlyCorrectionTestRunner($root);
$p11Exit = $p11Runner->run();

echo PHP_EOL;
$p12Runner = new Phase12CopySectionTestRunner($root);
$p12Exit = $p12Runner->run();

echo PHP_EOL;
$p13Runner = new Phase13StenoMovementTestRunner($root);
$p13Exit = $p13Runner->run();

echo PHP_EOL;
$p14Runner = new Phase14CourtTransferTestRunner($root);
$p14Exit = $p14Runner->run();

echo PHP_EOL;
$p16Runner = new Phase16StorageMovementTestRunner($root);
$p16Exit = $p16Runner->run();

echo PHP_EOL;
$sqrRunner = new StaffQrPinAuthenticationTestRunner($root);
$sqrExit = $sqrRunner->run();

echo PHP_EOL;
$monRunner = new DistrictMonitoringDashboardTestRunner($root);
$monExit = $monRunner->run();

echo PHP_EOL;
$crtRunner = new CourtManagementUiTestRunner($root);
$crtExit = $crtRunner->run();

echo PHP_EOL;
$secUiRunner = new SectionManagementUiTestRunner($root);
$secUiExit = $secUiRunner->run();

echo PHP_EOL;
$tblUiRunner = new WorkTableManagementUiTestRunner($root);
$tblUiExit = $tblUiRunner->run();

echo PHP_EOL;
$cfUiRunner = new CommonFilingAdminUiTestRunner($root);
$cfUiExit = $cfUiRunner->run();

echo PHP_EOL;
$stfUiRunner = new StaffManagementUiTestRunner($root);
$stfUiExit = $stfUiRunner->run();

echo PHP_EOL;
$usrUiRunner = new UserAccountManagementUiTestRunner($root);
$usrUiExit = $usrUiRunner->run();

echo PHP_EOL;
$rlsUiRunner = new RolesPermissionsUiTestRunner($root);
$rlsUiExit = $rlsUiRunner->run();

exit(($homeExit === 0 && $dbExit === 0 && $p3Exit === 0 && $p4Exit === 0 && $p5Exit === 0 && $p6Exit === 0 && $p7Exit === 0 && $p8Exit === 0 && $p9Exit === 0 && $p10Exit === 0 && $p11Exit === 0 && $p12Exit === 0 && $p13Exit === 0 && $p14Exit === 0 && $p16Exit === 0 && $sqrExit === 0 && $monExit === 0 && $crtExit === 0 && $secUiExit === 0 && $tblUiExit === 0 && $cfUiExit === 0 && $stfUiExit === 0 && $usrUiExit === 0 && $rlsUiExit === 0) ? 0 : 1);

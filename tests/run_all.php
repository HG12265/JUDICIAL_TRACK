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

exit(($homeExit === 0 && $dbExit === 0 && $p3Exit === 0 && $p4Exit === 0) ? 0 : 1);

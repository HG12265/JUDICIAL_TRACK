<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Phase 02 Master Test Runner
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

$homeRunner = new HomepageRegressionRunner($root);
$homeExit = $homeRunner->run();

if ($homepageOnly) {
    exit($homeExit);
}

echo PHP_EOL;
$dbRunner = new DatabaseIntegrationTestRunner($root);
$dbExit = $dbRunner->run();

exit(($homeExit === 0 && $dbExit === 0) ? 0 : 1);

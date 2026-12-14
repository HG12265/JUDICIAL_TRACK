<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — PostgreSQL Connectivity & Schema Verification Script
 * CLI-only execution:
 *   php scripts/check_database.php [--env=dev|test]
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden: CLI execution only.');
}

require_once dirname(__DIR__) . '/config/database.php';

$options = getopt('', ['env::']);
$profile = isset($options['env']) && is_string($options['env']) ? $options['env'] : 'dev';

try {
    $pdo = JudicialTrackDatabase::connect($profile, dirname(__DIR__));

    $info = $pdo->query('SELECT current_database() AS db_name, current_user AS db_user, version() AS pg_version')->fetch();
    $tableCount = (int) $pdo->query(
        "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = 'public' AND table_type = 'BASE TABLE'"
    )->fetchColumn();

    $hasMigrationsTable = (bool) $pdo->query(
        "SELECT to_regclass('public.schema_migrations') IS NOT NULL"
    )->fetchColumn();

    $migrationCount = 0;
    if ($hasMigrationsTable) {
        $migrationCount = (int) $pdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn();
    }

    echo '[OK] PostgreSQL connection verified.' . PHP_EOL;
    echo 'Profile:            ' . $profile . PHP_EOL;
    echo 'Database:           ' . ($info['db_name'] ?? 'unknown') . PHP_EOL;
    echo 'Connected Role:     ' . ($info['db_user'] ?? 'unknown') . PHP_EOL;
    echo 'PostgreSQL Version: ' . ($info['pg_version'] ?? 'unknown') . PHP_EOL;
    echo 'Public Base Tables: ' . $tableCount . PHP_EOL;
    echo 'Applied Migrations: ' . $migrationCount . PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR, '[FAIL] ' . $e->getMessage() . PHP_EOL);
    exit(1);
}

<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Versioned PostgreSQL Migration & Reference Seed Runner
 * CLI-only execution:
 *   php scripts/migrate.php [--env=dev|test] [--no-seed]
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden: CLI execution only.');
}

require_once dirname(__DIR__) . '/config/database.php';

$options = getopt('', ['env::', 'no-seed']);
$profile = isset($options['env']) && is_string($options['env']) ? $options['env'] : 'dev';
$runSeeds = !array_key_exists('no-seed', $options);

$root = dirname(__DIR__);
$migrationsDir = $root . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'migrations';
$seedsDir = $root . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'seeds';

try {
    $pdo = JudicialTrackDatabase::connect($profile, $root);
} catch (Throwable $e) {
    fwrite(STDERR, '[ERROR] ' . $e->getMessage() . PHP_EOL);
    exit(1);
}

$pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS schema_migrations (
    migration_id SMALLSERIAL PRIMARY KEY,
    version      VARCHAR(100) NOT NULL UNIQUE,
    checksum     CHAR(64)     NOT NULL,
    applied_at   TIMESTAMPTZ  NOT NULL DEFAULT NOW()
);
SQL);

$migrationFiles = glob($migrationsDir . DIRECTORY_SEPARATOR . '*.sql');
if ($migrationFiles === false || count($migrationFiles) === 0) {
    fwrite(STDERR, '[ERROR] No migration files found in database/migrations.' . PHP_EOL);
    exit(1);
}
sort($migrationFiles, SORT_STRING);

$appliedStmt = $pdo->query('SELECT version, checksum FROM schema_migrations ORDER BY version');
$appliedMap = [];
foreach ($appliedStmt->fetchAll() as $row) {
    $appliedMap[$row['version']] = $row['checksum'];
}

$insertMigrationStmt = $pdo->prepare(
    'INSERT INTO schema_migrations (version, checksum) VALUES (:version, :checksum)'
);

$appliedCount = 0;
$skippedCount = 0;

foreach ($migrationFiles as $filePath) {
    $version = basename($filePath);
    $sql = file_get_contents($filePath);
    if ($sql === false) {
        fwrite(STDERR, '[ERROR] Unable to read migration: ' . $version . PHP_EOL);
        exit(1);
    }

    $checksum = hash('sha256', str_replace("\r\n", "\n", $sql));

    if (isset($appliedMap[$version])) {
        if (!hash_equals($appliedMap[$version], $checksum)) {
            fwrite(
                STDERR,
                sprintf('[ERROR] Checksum mismatch for already-applied migration %s. Aborting.', $version) . PHP_EOL
            );
            exit(1);
        }
        echo sprintf('[SKIP] %s (already applied)', $version) . PHP_EOL;
        $skippedCount++;
        continue;
    }

    echo sprintf('[APPLY] %s ... ', $version);
    try {
        $pdo->beginTransaction();
        $pdo->exec($sql);
        $insertMigrationStmt->execute([
            ':version'  => $version,
            ':checksum' => $checksum,
        ]);
        $pdo->commit();
        echo 'OK' . PHP_EOL;
        $appliedCount++;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        echo 'FAILED' . PHP_EOL;
        fwrite(STDERR, sprintf('[ERROR] Migration %s failed: %s', $version, $e->getMessage()) . PHP_EOL);
        exit(1);
    }
}

if ($runSeeds) {
    $seedFiles = glob($seedsDir . DIRECTORY_SEPARATOR . '*.sql') ?: [];
    sort($seedFiles, SORT_STRING);

    foreach ($seedFiles as $seedPath) {
        $seedName = basename($seedPath);
        $seedSql = file_get_contents($seedPath);
        if ($seedSql === false) {
            fwrite(STDERR, '[ERROR] Unable to read seed file: ' . $seedName . PHP_EOL);
            exit(1);
        }

        echo sprintf('[SEED] %s ... ', $seedName);
        try {
            $pdo->beginTransaction();
            $pdo->exec($seedSql);
            $pdo->commit();
            echo 'OK' . PHP_EOL;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            echo 'FAILED' . PHP_EOL;
            fwrite(STDERR, sprintf('[ERROR] Seed %s failed: %s', $seedName, $e->getMessage()) . PHP_EOL);
            exit(1);
        }
    }
}

echo sprintf(
    '[SUMMARY] Profile=%s | Applied=%d | Skipped=%d | Status=SUCCESS',
    $profile,
    $appliedCount,
    $skippedCount
) . PHP_EOL;

<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — CLI Conflict Diagnostic & Explicit Super Admin Reconciliation Tool
 * Usage:
 *   php scripts/reconcile_assignments.php [--env=dev|test] [--interactive]
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden: CLI execution only.');
}

$root = dirname(__DIR__);
require_once $root . '/config/database.php';
require_once $root . '/includes/services/AuditService.php';
require_once $root . '/includes/validation/Validator.php';
require_once $root . '/includes/services/UserAdminService.php';

$options = getopt('', ['env::', 'interactive']);
$profile = isset($options['env']) && is_string($options['env']) ? $options['env'] : 'dev';
$interactive = array_key_exists('interactive', $options);

try {
    $pdo = JudicialTrackDatabase::connect($profile, $root);
} catch (Throwable $e) {
    fwrite(STDERR, '[ERROR] ' . $e->getMessage() . PHP_EOL);
    exit(1);
}

$conflicts = UserAdminService::listConflictingUsers($pdo);
$uniqueIndexPresent = $pdo->query(
    "SELECT 1 FROM pg_indexes
     WHERE schemaname = 'public'
       AND tablename = 'user_assignments'
       AND indexname = 'uq_user_assignments_one_active_per_user'
     LIMIT 1"
)->fetchColumn() !== false;

echo "JUDICIAL TRACK Assignment Diagnostic (env={$profile})" . PHP_EOL;
echo 'Unique index uq_user_assignments_one_active_per_user: ' . ($uniqueIndexPresent ? 'PRESENT' : 'MISSING') . PHP_EOL;

if (count($conflicts) === 0) {
    echo '[OK] 0 users hold multiple active assignments.' . PHP_EOL;
    exit(0);
}

echo '[CONFLICT] ' . count($conflicts) . ' user(s) hold multiple active assignments:' . PHP_EOL;
foreach ($conflicts as $c) {
    echo sprintf(
        '  - User #%d | %s (%s, %s) | Status: %s' . PHP_EOL,
        (int) $c['user_id'],
        $c['full_name'],
        $c['username'],
        $c['employee_code'],
        $c['account_status']
    );
    foreach ($c['assignments'] as $a) {
        $scopeParts = [$a['assignment_scope']];
        if (!empty($a['court_name'])) {
            $scopeParts[] = $a['court_name'];
        }
        if (!empty($a['section_name'])) {
            $scopeParts[] = $a['section_name'];
        }
        if (!empty($a['table_name'])) {
            $scopeParts[] = $a['table_name'];
        }
        echo sprintf(
            '      * assignment_id=%d | role=%s (%s) | scope=%s | created=%s' . PHP_EOL,
            (int) $a['assignment_id'],
            $a['role_name'],
            $a['role_code'],
            implode(' -> ', $scopeParts),
            substr((string) $a['created_at'], 0, 19)
        );
    }
}

if (!$interactive) {
    fwrite(
        STDERR,
        '[ACTION REQUIRED] Re-run with --interactive or open /admin/roles/reconcile.php as Super Admin to choose the single assignment to retain for each affected user.' . PHP_EOL
    );
    exit(2);
}

echo PHP_EOL . 'Enter an active Super Admin username to record as the reconciling actor: ';
$actorUsername = trim((string) fgets(STDIN));
if ($actorUsername === '') {
    fwrite(STDERR, '[ABORTED] Super Admin username is required.' . PHP_EOL);
    exit(1);
}

$actorStmt = $pdo->prepare(
    "SELECT u.user_id
     FROM users u
     JOIN staff s ON s.staff_id = u.staff_id
     JOIN user_assignments ua ON ua.user_id = u.user_id AND ua.is_active = TRUE
     JOIN roles r ON r.role_id = ua.role_id
     WHERE u.username = :uname
       AND u.account_status = 'ACTIVE'
       AND s.is_active = TRUE
       AND r.role_code = 'SUPER_ADMIN'
       AND ua.assignment_scope = 'DISTRICT'
     LIMIT 1"
);
$actorStmt->execute([':uname' => $actorUsername]);
$actorUserId = $actorStmt->fetchColumn();
if ($actorUserId === false) {
    fwrite(STDERR, '[ERROR] Active Super Admin user not found for username: ' . $actorUsername . PHP_EOL);
    exit(1);
}
$actorUserId = (int) $actorUserId;

foreach ($conflicts as $c) {
    $validIds = array_map(static fn (array $a): int => (int) $a['assignment_id'], $c['assignments']);
    echo PHP_EOL . sprintf('Enter the exact assignment_id to RETAIN for %s (%s) [%s]: ', $c['full_name'], $c['username'], implode(', ', $validIds));
    $chosenRaw = trim((string) fgets(STDIN));
    $chosenId = ctype_digit($chosenRaw) ? (int) $chosenRaw : 0;
    if (!in_array($chosenId, $validIds, true)) {
        fwrite(STDERR, '[SKIPPED] Invalid assignment_id entered for ' . $c['username'] . '. No changes applied for this user.' . PHP_EOL);
        continue;
    }

    try {
        UserAdminService::reconcileUserAssignments($pdo, (int) $c['user_id'], $chosenId, $actorUserId, '127.0.0.1');
        echo sprintf('[RECONCILED] User %s now retains only assignment_id=%d; remaining assignments archived.' . PHP_EOL, $c['username'], $chosenId);
    } catch (Throwable $e) {
        fwrite(STDERR, '[ERROR] ' . $e->getMessage() . PHP_EOL);
        exit(1);
    }
}

exit(0);

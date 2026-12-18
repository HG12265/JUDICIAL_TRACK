<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Non-Destructive Historical Bench Clerk Responsibility Audit & Reconciliation Tool
 *
 * Usage:
 *   php scripts/reconcile_bench_clerk.php --env=dev
 *   php scripts/reconcile_bench_clerk.php --env=dev --apply
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden: CLI execution only.');
}

$root = dirname(__DIR__);
require_once $root . '/includes/bootstrap.php';
require_once $root . '/includes/services/AuditService.php';

$options = getopt('', ['env:', 'apply']);
$profile = $options['env'] ?? 'dev';
$apply = array_key_exists('apply', $options);

if (!in_array($profile, ['dev', 'test'], true)) {
    fwrite(STDERR, "Invalid --env profile. Use dev or test.\n");
    exit(1);
}

$pdo = JudicialTrackDatabase::connect($profile, $root);

echo sprintf("=== Judicial Track Bench Clerk Responsibility Inspection (Profile: %s, Mode: %s) ===\n", $profile, $apply ? 'APPLY' : 'DRY-RUN');

// Inspect all permanently numbered cases without an active case_bench_assignments row
$stmt = $pdo->query(
    "SELECT c.case_id, c.temporary_case_number, c.permanent_case_number, c.current_court_id,
            cb.bundle_id, cb.tracked_entity_id, cb.current_section_id, cb.current_table_id,
            cb.current_movement_status, cb.scrutiny_status
     FROM cases c
     JOIN case_bundles cb ON cb.case_id = c.case_id
     WHERE c.permanent_case_number IS NOT NULL
       AND NOT EXISTS (
           SELECT 1 FROM case_bench_assignments cba
           WHERE cba.case_id = c.case_id AND cba.is_active = TRUE
       )
     ORDER BY c.case_id ASC"
);
$candidates = $stmt->fetchAll();

if (count($candidates) === 0) {
    echo "No unassigned permanently numbered cases found.\n";
    exit(0);
}

$reconcilable = [];
$ambiguous = [];

foreach ($candidates as $row) {
    $caseId = (int) $row['case_id'];
    $teId = (int) $row['tracked_entity_id'];

    // Look for unambiguous movement_receipts delivered into a BENCH_CLERK section of current_court_id
    $recStmt = $pdo->prepare(
        "SELECT mr.receipt_id, mr.receiving_court_id, mr.receiving_section_id, mr.receiving_table_id,
                mr.receiving_staff_id, mr.acknowledged_by_user_id, mr.received_at,
                s.section_code, s.section_name
         FROM movements m
         JOIN movement_receipts mr ON mr.movement_id = m.movement_id
         JOIN sections s ON s.section_id = mr.receiving_section_id
         JOIN section_types st ON st.section_type_id = s.section_type_id
         WHERE m.tracked_entity_id = :teid
           AND st.type_code = 'BENCH_CLERK'
           AND mr.receiving_court_id = :cid
           AND s.is_active = TRUE
         ORDER BY mr.received_at ASC, mr.receipt_id ASC"
    );
    $recStmt->execute([
        ':teid' => $teId,
        ':cid'  => (int) $row['current_court_id'],
    ]);
    $benchReceipts = $recStmt->fetchAll();

    if (count($benchReceipts) === 0) {
        $ambiguous[] = [
            'case'   => $row,
            'reason' => 'No prior Bench Clerk physical receipt exists yet (case may still be at Scrutiny or in transit to Bench Clerk).',
        ];
        continue;
    }

    // Distinct (section_id, table_id) pairs from receipts
    $pairs = [];
    foreach ($benchReceipts as $br) {
        $key = (int) $br['receiving_section_id'] . ':' . ($br['receiving_table_id'] !== null ? (int) $br['receiving_table_id'] : 'NULL');
        $pairs[$key] = $br;
    }

    if (count($pairs) !== 1) {
        $ambiguous[] = [
            'case'   => $row,
            'reason' => 'Multiple distinct Bench Clerk sections/tables appear in receipt history; manual Super Admin / Court Admin review required.',
        ];
        continue;
    }

    $sole = array_values($pairs)[0];
    $reconcilable[] = [
        'case'    => $row,
        'receipt' => $sole,
    ];
}

echo sprintf("Inspected permanently numbered unassigned cases: %d (Unambiguous: %d, Pending/Ambiguous: %d)\n", count($candidates), count($reconcilable), count($ambiguous));

foreach ($ambiguous as $amb) {
    $c = $amb['case'];
    echo sprintf(
        "  [REVIEW] Case #%d | Perm: %s | Temp: %s | Bundle Status: %s | %s\n",
        $c['case_id'],
        $c['permanent_case_number'],
        $c['temporary_case_number'],
        $c['current_movement_status'],
        $amb['reason']
    );
}

foreach ($reconcilable as $item) {
    $c = $item['case'];
    $r = $item['receipt'];
    echo sprintf(
        "  [RECONCILABLE] Case #%d (%s) -> Section %s (%d), Table %s (Receipt #%d)\n",
        $c['case_id'],
        $c['permanent_case_number'],
        $r['section_name'],
        $r['receiving_section_id'],
        $r['receiving_table_id'] !== null ? (string) $r['receiving_table_id'] : 'SECTION_LEVEL',
        $r['receipt_id']
    );
}

if ($apply && count($reconcilable) > 0) {
    $pdo->beginTransaction();
    try {
        $ins = $pdo->prepare(
            "INSERT INTO case_bench_assignments (
                case_id, bundle_id, court_id, bench_section_id, bench_table_id,
                assignment_reason, source_receipt_id, assigned_by_staff_id, assigned_by_user_id,
                is_active, notes
             ) VALUES (
                :cid, :bid, :courtid, :secid, :tblid,
                'HISTORICAL_RECONCILIATION', :rid, :staffid, :userid,
                TRUE, 'Reconstructed from sole unambiguous historical Bench Clerk receipt'
             )
             RETURNING bench_assignment_id"
        );
        $updCase = $pdo->prepare(
            'UPDATE cases
             SET responsible_bench_section_id = :secid,
                 responsible_bench_table_id = :tblid,
                 latest_bench_assignment_id = :baid
             WHERE case_id = :cid'
        );

        foreach ($reconcilable as $item) {
            $c = $item['case'];
            $r = $item['receipt'];
            $ins->bindValue(':cid', (int) $c['case_id'], PDO::PARAM_INT);
            $ins->bindValue(':bid', (int) $c['bundle_id'], PDO::PARAM_INT);
            $ins->bindValue(':courtid', (int) $r['receiving_court_id'], PDO::PARAM_INT);
            $ins->bindValue(':secid', (int) $r['receiving_section_id'], PDO::PARAM_INT);
            $ins->bindValue(':tblid', $r['receiving_table_id'] !== null ? (int) $r['receiving_table_id'] : null, $r['receiving_table_id'] !== null ? PDO::PARAM_INT : PDO::PARAM_NULL);
            $ins->bindValue(':rid', (int) $r['receipt_id'], PDO::PARAM_INT);
            $ins->bindValue(':staffid', (int) $r['receiving_staff_id'], PDO::PARAM_INT);
            $ins->bindValue(':userid', (int) $r['acknowledged_by_user_id'], PDO::PARAM_INT);
            $ins->execute();
            $baId = (int) $ins->fetchColumn();

            $updCase->bindValue(':secid', (int) $r['receiving_section_id'], PDO::PARAM_INT);
            $updCase->bindValue(':tblid', $r['receiving_table_id'] !== null ? (int) $r['receiving_table_id'] : null, $r['receiving_table_id'] !== null ? PDO::PARAM_INT : PDO::PARAM_NULL);
            $updCase->bindValue(':baid', $baId, PDO::PARAM_INT);
            $updCase->bindValue(':cid', (int) $c['case_id'], PDO::PARAM_INT);
            $updCase->execute();

            AuditService::log(
                $pdo,
                (int) $r['acknowledged_by_user_id'],
                'CASE_REGISTRATION',
                'BENCH_CLERK_RESPONSIBILITY_RECONCILED',
                'case_bench_assignments',
                (string) $baId,
                null,
                [
                    'case_id'          => (int) $c['case_id'],
                    'bench_section_id' => (int) $r['receiving_section_id'],
                    'bench_table_id'   => $r['receiving_table_id'],
                    'receipt_id'       => (int) $r['receipt_id'],
                    'result'           => 'SUCCESS',
                ],
                '127.0.0.1'
            );
        }
        $pdo->commit();
        echo sprintf("Reconciled %d unambiguous Bench Clerk case(s).\n", count($reconcilable));
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        fwrite(STDERR, 'Reconciliation error: ' . $e->getMessage() . "\n");
        exit(1);
    }
}

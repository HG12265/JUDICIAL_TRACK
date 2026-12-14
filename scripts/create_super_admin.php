<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — CLI-Only Initial Super Admin Provisioning Script
 *
 * Usage:
 *   php scripts/create_super_admin.php [--env=dev|test]
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden: CLI execution only.');
}

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/includes/validation/Validator.php';
require_once dirname(__DIR__) . '/includes/services/AuditService.php';

$options = getopt('', ['env::']);
$profile = isset($options['env']) && is_string($options['env']) ? $options['env'] : 'dev';

function readPromptLine(string $prompt, string $default = ''): string
{
    $suffix = $default !== '' ? " [$default]" : '';
    echo $prompt . $suffix . ': ';
    $line = fgets(STDIN);
    $trimmed = $line !== false ? trim($line) : '';
    return $trimmed === '' ? $default : $trimmed;
}

function readHiddenPassword(string $prompt): string
{
    echo $prompt . ': ';
    if (PHP_OS_FAMILY === 'Windows') {
        $cmd = 'powershell -NoProfile -Command "$p = Read-Host -AsSecureString; [Runtime.InteropServices.Marshal]::PtrToStringAuto([Runtime.InteropServices.Marshal]::SecureStringToBSTR($p))"';
        $output = [];
        $code = 0;
        exec($cmd, $output, $code);
        echo PHP_EOL;
        if ($code === 0 && isset($output[0])) {
            return (string) $output[0];
        }
    } else {
        system('stty -echo');
        $line = fgets(STDIN);
        system('stty echo');
        echo PHP_EOL;
        return $line !== false ? rtrim($line, "\r\n") : '';
    }

    fwrite(STDERR, '[ERROR] Unable to securely read password input.' . PHP_EOL);
    exit(1);
}

try {
    $pdo = JudicialTrackDatabase::connect($profile, JT_ROOT);
} catch (Throwable $e) {
    fwrite(STDERR, '[ERROR] ' . $e->getMessage() . PHP_EOL);
    exit(1);
}

// Guard against duplicate bootstrap provisioning
$existingCount = (int) $pdo->query(
    "SELECT COUNT(*)
     FROM users u
     JOIN staff s ON s.staff_id = u.staff_id
     JOIN user_assignments ua ON ua.user_id = u.user_id
     JOIN roles r ON r.role_id = ua.role_id
     WHERE r.role_code = 'SUPER_ADMIN'
       AND u.account_status = 'ACTIVE'
       AND s.is_active = TRUE
       AND ua.is_active = TRUE
       AND (ua.effective_until IS NULL OR ua.effective_until > NOW())"
)->fetchColumn();

if ($existingCount > 0) {
    fwrite(
        STDERR,
        '[NOTICE] An active Super Administrator account already exists in profile "' . $profile . '".' . PHP_EOL
        . 'Bootstrap provisioning aborted to prevent duplicate bootstrap accounts.' . PHP_EOL
    );
    exit(1);
}

echo '=== JUDICIAL TRACK — Initial Super Administrator Provisioning (' . $profile . ') ===' . PHP_EOL;

try {
    $employeeCode = Validator::validateCode(readPromptLine('Employee Code (e.g. EMP-SA-001)'), 'Employee Code', 50);
    $fullName = Validator::requireNonEmpty(readPromptLine('Full Name'), 'Full Name', 150);
    $designation = Validator::requireNonEmpty(readPromptLine('Designation', 'District System Administrator'), 'Designation', 120);
    $officialEmail = Validator::validateOptionalEmail(readPromptLine('Official Email (optional)'));
    $username = Validator::validateUsername(readPromptLine('Username'));

    $password = readHiddenPassword('Password (min 10 chars, upper, lower, digit, special)');
    Validator::validatePasswordPolicy($password);
    $confirmPassword = readHiddenPassword('Confirm Password');

    if ($password !== $confirmPassword) {
        throw new InvalidArgumentException('Password and confirmation do not match.');
    }

    $passwordHash = password_hash($password, PASSWORD_DEFAULT);
    // Clear raw password variables promptly
    $password = '';
    $confirmPassword = '';

    $pdo->beginTransaction();

    $dupUserStmt = $pdo->prepare('SELECT 1 FROM users WHERE username = :uname LIMIT 1');
    $dupUserStmt->execute([':uname' => $username]);
    if ($dupUserStmt->fetchColumn() !== false) {
        throw new RuntimeException('Username already exists.');
    }

    $dupStaffStmt = $pdo->prepare('SELECT 1 FROM staff WHERE employee_code = :ecode LIMIT 1');
    $dupStaffStmt->execute([':ecode' => $employeeCode]);
    if ($dupStaffStmt->fetchColumn() !== false) {
        throw new RuntimeException('Employee code already exists.');
    }

    $superRoleStmt = $pdo->query("SELECT role_id FROM roles WHERE role_code = 'SUPER_ADMIN' AND scope_type = 'DISTRICT' LIMIT 1");
    $superRoleId = $superRoleStmt->fetchColumn();
    if ($superRoleId === false) {
        throw new RuntimeException('SUPER_ADMIN role not found. Run php scripts/migrate.php first.');
    }

    $stmtStaff = $pdo->prepare(
        'INSERT INTO staff (employee_code, full_name, designation, official_email, is_active)
         VALUES (:code, :name, :designation, :email, TRUE)
         RETURNING staff_id'
    );
    $stmtStaff->execute([
        ':code'        => $employeeCode,
        ':name'        => $fullName,
        ':designation' => $designation,
        ':email'       => $officialEmail,
    ]);
    $staffId = (int) $stmtStaff->fetchColumn();

    $stmtUser = $pdo->prepare(
        "INSERT INTO users (staff_id, username, password_hash, account_status, must_change_password)
         VALUES (:staff_id, :username, :password_hash, 'ACTIVE', FALSE)
         RETURNING user_id"
    );
    $stmtUser->execute([
        ':staff_id'      => $staffId,
        ':username'      => $username,
        ':password_hash' => $passwordHash,
    ]);
    $userId = (int) $stmtUser->fetchColumn();

    $stmtAssign = $pdo->prepare(
        "INSERT INTO user_assignments (
            user_id, role_id, assignment_scope, court_id, section_id, table_id,
            is_primary, is_active, assigned_by
         ) VALUES (
            :user_id, :role_id, 'DISTRICT', NULL, NULL, NULL,
            TRUE, TRUE, :assigned_by
         )"
    );
    $stmtAssign->execute([
        ':user_id'     => $userId,
        ':role_id'     => (int) $superRoleId,
        ':assigned_by' => $userId,
    ]);

    AuditService::log(
        $pdo,
        $userId,
        'ADMINISTRATION',
        'SUPER_ADMIN_PROVISIONED',
        'users',
        (string) $userId,
        null,
        [
            'scope'         => 'DISTRICT',
            'result'        => 'SUCCESS',
            'username'      => $username,
            'employee_code' => $employeeCode,
            'provisioned_via' => 'CLI',
        ],
        null
    );

    $pdo->commit();

    echo '[OK] Initial Super Administrator account provisioned successfully.' . PHP_EOL;
    echo 'Username:      ' . $username . PHP_EOL;
    echo 'Employee Code: ' . $employeeCode . PHP_EOL;
    echo 'Scope:         DISTRICT (SUPER_ADMIN)' . PHP_EOL;
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, '[ERROR] ' . $e->getMessage() . PHP_EOL);
    exit(1);
}

<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Super Admin User Account Management Service (UI Phase 09)
 * Provides 6 authoritative account & QR stats, safe username auto-suggestion,
 * filtered paginated directory (zero duplicate joins), on-demand 4-tab details,
 * and account-specific login history. Never exposes hashes, PINs, or tokens.
 */

if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(403);
    exit('Access denied.');
}

final class UserAccountAdminService
{
    public const ALLOWED_PAGE_SIZES = [10, 25, 50, 100];
    public const QR_ELIGIBLE_ROLES = ['COMMON_FILING_STAFF', 'SECTION_STAFF', 'TABLE_STAFF'];

    public static function formatIst(?string $ts): string
    {
        if ($ts === null || trim($ts) === '') {
            return '—';
        }
        try {
            return (new DateTimeImmutable($ts))->setTimezone(new DateTimeZone('Asia/Kolkata'))->format('d M Y, h:i A') . ' IST';
        } catch (Throwable) {
            return substr($ts, 0, 19);
        }
    }

    /**
     * Authoritative 6 statistics cards (account state + overlapping QR metrics).
     *
     * @return array{
     *   total_accounts: int,
     *   active_accounts: int,
     *   locked_accounts: int,
     *   deactivated_accounts: int,
     *   qr_enabled: int,
     *   pin_pending: int
     * }
     */
    public static function getStats(PDO $pdo): array
    {
        $row = $pdo->query(
            "SELECT
                COUNT(*)::INT AS total_accounts,
                COUNT(*) FILTER (WHERE u.account_status = 'ACTIVE')::INT AS active_accounts,
                COUNT(*) FILTER (
                    WHERE u.account_status = 'LOCKED'
                       OR (u.locked_until IS NOT NULL AND u.locked_until > NOW())
                )::INT AS locked_accounts,
                COUNT(*) FILTER (WHERE u.account_status = 'DEACTIVATED')::INT AS deactivated_accounts,
                COUNT(*) FILTER (
                    WHERE u.account_status = 'ACTIVE'
                      AND sf.is_active = TRUE
                      AND cur.role_code IN ('COMMON_FILING_STAFF', 'SECTION_STAFF', 'TABLE_STAFF')
                      AND qr.credential_status = 'ACTIVE'
                      AND qr.pin_is_set = TRUE
                )::INT AS qr_enabled,
                COUNT(*) FILTER (
                    WHERE u.account_status = 'ACTIVE'
                      AND sf.is_active = TRUE
                      AND cur.role_code IN ('COMMON_FILING_STAFF', 'SECTION_STAFF', 'TABLE_STAFF')
                      AND qr.credential_status = 'PENDING_PIN_SETUP'
                )::INT AS pin_pending
             FROM users u
             JOIN staff sf ON sf.staff_id = u.staff_id
             LEFT JOIN LATERAL (
                 SELECT r.role_code
                 FROM user_assignments ua
                 JOIN roles r ON r.role_id = ua.role_id
                 WHERE ua.user_id = u.user_id
                   AND ua.is_active = TRUE
                   AND (ua.effective_until IS NULL OR ua.effective_until > NOW())
                 ORDER BY ua.is_primary DESC, ua.effective_from DESC
                 LIMIT 1
             ) cur ON TRUE
             LEFT JOIN LATERAL (
                 SELECT q.credential_status, (q.pin_hash IS NOT NULL) AS pin_is_set
                 FROM staff_qr_credentials q
                 WHERE q.user_id = u.user_id
                   AND q.credential_status IN ('PENDING_PIN_SETUP', 'ACTIVE', 'DISABLED')
                 ORDER BY q.staff_qr_credential_id DESC
                 LIMIT 1
             ) qr ON TRUE"
        )->fetch() ?: [];

        return [
            'total_accounts'       => (int) ($row['total_accounts'] ?? 0),
            'active_accounts'      => (int) ($row['active_accounts'] ?? 0),
            'locked_accounts'      => (int) ($row['locked_accounts'] ?? 0),
            'deactivated_accounts' => (int) ($row['deactivated_accounts'] ?? 0),
            'qr_enabled'           => (int) ($row['qr_enabled'] ?? 0),
            'pin_pending'          => (int) ($row['pin_pending'] ?? 0),
        ];
    }

    /**
     * Suggest a readable lowercase username (e.g. Gowtham -> gowtham001).
     * Falls back safely to employee code for non-Latin (e.g. Tamil) names.
     *
     * @return array{username: string, base: string, sequence: int}
     */
    public static function suggestUsername(PDO $pdo, int $staffId): array
    {
        $stmt = $pdo->prepare('SELECT full_name, employee_code FROM staff WHERE staff_id = :sid LIMIT 1');
        $stmt->execute([':sid' => $staffId]);
        $sf = $stmt->fetch();
        if ($sf === false) {
            throw new InvalidArgumentException('Selected staff member does not exist.');
        }

        $rawName = strtolower(trim((string) $sf['full_name']));
        $asciiParts = preg_split('/[^a-z]+/', $rawName) ?: [];
        $base = '';
        foreach ($asciiParts as $part) {
            if (strlen($part) >= 2) {
                $base = $part;
                break;
            }
        }
        if ($base === '') {
            $codeClean = strtolower((string) preg_replace('/[^a-z0-9]+/i', '', (string) $sf['employee_code']));
            $base = $codeClean !== '' ? $codeClean : 'staff';
        }
        $base = substr($base, 0, 24);

        $existingRows = $pdo->query('SELECT LOWER(username) FROM users')->fetchAll(PDO::FETCH_COLUMN);
        $taken = [];
        foreach ($existingRows as $u) {
            $taken[(string) $u] = true;
        }

        $seq = 1;
        while (true) {
            $candidate = $base . str_pad((string) $seq, 3, '0', STR_PAD_LEFT);
            if (!isset($taken[$candidate])) {
                return ['username' => $candidate, 'base' => $base, 'sequence' => $seq];
            }
            $seq++;
        }
    }

    /**
     * Derive human-readable QR status code & label for an account.
     *
     * @param array<string, mixed> $r
     * @return array{code: string, label: string}
     */
    public static function resolveQrBadge(array $r): array
    {
        $roleCode = (string) ($r['role_code'] ?? '');
        if ($roleCode === '' || !in_array($roleCode, self::QR_ELIGIBLE_ROLES, true)) {
            return ['code' => 'NOT_ELIGIBLE', 'label' => 'Not Eligible'];
        }
        $credStatus = (string) ($r['qr_status'] ?? '');
        if ($credStatus === '') {
            return ['code' => 'NOT_ISSUED', 'label' => 'Not Issued'];
        }
        if ($credStatus === 'REVOKED') {
            return ['code' => 'REVOKED', 'label' => 'Revoked'];
        }
        if ($credStatus === 'DISABLED') {
            return ['code' => 'DISABLED', 'label' => 'Disabled'];
        }
        $lockedUntil = $r['qr_locked_until'] ?? null;
        if (is_string($lockedUntil) && $lockedUntil !== '' && strtotime($lockedUntil) > time()) {
            return ['code' => 'PIN_LOCKED', 'label' => 'PIN Locked'];
        }
        if ($credStatus === 'PENDING_PIN_SETUP' || empty($r['qr_pin_is_set'])) {
            return ['code' => 'PENDING_PIN_SETUP', 'label' => 'PIN Pending'];
        }
        return ['code' => 'ENABLED', 'label' => 'Enabled'];
    }

    /**
     * Format current role assignment location.
     *
     * @param array<string, mixed> $r
     */
    public static function formatLocation(array $r): string
    {
        $scope = (string) ($r['assignment_scope'] ?? '');
        if ($scope === 'DISTRICT') {
            return 'District-wide';
        }
        if ($scope === 'COMMON_FILING') {
            $t = trim((string) ($r['assign_table_name'] ?? ''));
            return $t !== '' ? ('Common Filing → ' . $t) : 'Common Filing → Section-Wide';
        }
        $parts = [];
        if (!empty($r['assign_court_name'])) { $parts[] = (string) $r['assign_court_name']; }
        if (!empty($r['assign_section_name'])) { $parts[] = (string) $r['assign_section_name']; }
        if (!empty($r['assign_table_name'])) { $parts[] = (string) $r['assign_table_name']; }
        return count($parts) > 0 ? implode(' → ', $parts) : 'District-wide';
    }

    /**
     * Filtered, sorted, paginated User Account Directory (zero duplicate joins).
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, page_size: int, total_pages: int, sort: string}
     */
    public static function listUsersDirectory(PDO $pdo, array $filters = [], int $page = 1, int $pageSize = 10): array
    {
        $allowedSort = [
            'name_asc'     => 'LOWER(sf.full_name) ASC, LOWER(u.username) ASC',
            'name_desc'    => 'LOWER(sf.full_name) DESC, LOWER(u.username) DESC',
            'username_asc' => 'LOWER(u.username) ASC',
            'recent'       => 'u.created_at DESC, u.user_id DESC',
        ];
        $sort = (string) ($filters['sort'] ?? 'name_asc');
        if (!array_key_exists($sort, $allowedSort)) {
            $sort = 'name_asc';
        }
        $orderSql = $allowedSort[$sort];

        if (!in_array($pageSize, self::ALLOWED_PAGE_SIZES, true)) {
            $pageSize = 10;
        }
        $page = max(1, $page);

        $where = [];
        $params = [];

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $where[] = "(LOWER(sf.full_name) LIKE LOWER(:q)
                         OR LOWER(u.username) LIKE LOWER(:q)
                         OR LOWER(sf.employee_code) LIKE LOWER(:q))";
            $params[':q'] = '%' . $search . '%';
        }

        $acctStatus = strtoupper(trim((string) ($filters['account_status'] ?? '')));
        if ($acctStatus === 'LOCKED') {
            $where[] = "(u.account_status = 'LOCKED' OR (u.locked_until IS NOT NULL AND u.locked_until > NOW()))";
        } elseif (in_array($acctStatus, ['ACTIVE', 'DEACTIVATED', 'SUSPENDED', 'PENDING_ACTIVATION'], true)) {
            $where[] = 'u.account_status = :astat';
            $params[':astat'] = $acctStatus;
        }

        $roleCode = trim((string) ($filters['role_code'] ?? ''));
        if ($roleCode !== '') {
            $where[] = 'cur.role_code = :rcode';
            $params[':rcode'] = $roleCode;
        }

        $assignStatus = strtolower(trim((string) ($filters['assignment_status'] ?? '')));
        if ($assignStatus === 'assigned') {
            $where[] = 'cur.assignment_id IS NOT NULL';
        } elseif ($assignStatus === 'unassigned') {
            $where[] = 'cur.assignment_id IS NULL';
        }

        $courtFilter = trim((string) ($filters['court_id'] ?? ''));
        if ($courtFilter === 'DISTRICT') {
            $where[] = "cur.assignment_scope = 'DISTRICT'";
        } elseif ($courtFilter === 'COMMON_FILING') {
            $where[] = "cur.assignment_scope = 'COMMON_FILING'";
        } elseif ($courtFilter === 'UNASSIGNED') {
            $where[] = 'cur.assignment_id IS NULL';
        } elseif ($courtFilter !== '' && ctype_digit($courtFilter) && (int) $courtFilter > 0) {
            $where[] = 'cur.court_id = :cid';
            $params[':cid'] = (int) $courtFilter;
        }

        $sectionId = (int) ($filters['section_id'] ?? 0);
        if ($sectionId > 0) {
            $where[] = 'cur.section_id = :sid';
            $params[':sid'] = $sectionId;
        }

        $tableId = (int) ($filters['table_id'] ?? 0);
        if ($tableId > 0) {
            $where[] = 'cur.table_id = :tid';
            $params[':tid'] = $tableId;
        }

        $qrFilter = strtoupper(trim((string) ($filters['qr_status'] ?? '')));
        if ($qrFilter === 'ENABLED') {
            $where[] = "u.account_status = 'ACTIVE' AND sf.is_active = TRUE
                        AND cur.role_code IN ('COMMON_FILING_STAFF', 'SECTION_STAFF', 'TABLE_STAFF')
                        AND qr.credential_status = 'ACTIVE' AND qr.pin_is_set = TRUE";
        } elseif ($qrFilter === 'PENDING_PIN_SETUP') {
            $where[] = "u.account_status = 'ACTIVE' AND sf.is_active = TRUE
                        AND cur.role_code IN ('COMMON_FILING_STAFF', 'SECTION_STAFF', 'TABLE_STAFF')
                        AND qr.credential_status = 'PENDING_PIN_SETUP'";
        } elseif ($qrFilter === 'DISABLED') {
            $where[] = "qr.credential_status = 'DISABLED'";
        } elseif ($qrFilter === 'NOT_ISSUED') {
            $where[] = "cur.role_code IN ('COMMON_FILING_STAFF', 'SECTION_STAFF', 'TABLE_STAFF')
                        AND qr.credential_status IS NULL";
        } elseif ($qrFilter === 'NOT_ELIGIBLE') {
            $where[] = "(cur.role_code IS NULL OR cur.role_code NOT IN ('COMMON_FILING_STAFF', 'SECTION_STAFF', 'TABLE_STAFF'))";
        } elseif ($qrFilter === 'PIN_LOCKED') {
            $where[] = 'qr.locked_until IS NOT NULL AND qr.locked_until > NOW()';
        }

        $joins = "JOIN staff sf ON sf.staff_id = u.staff_id
                  LEFT JOIN LATERAL (
                      SELECT ua.assignment_id, ua.assignment_scope, ua.court_id, ua.section_id, ua.table_id,
                             r.role_name, r.role_code,
                             c.court_name AS assign_court_name,
                             sec.section_name AS assign_section_name,
                             tbl.table_name AS assign_table_name
                      FROM user_assignments ua
                      JOIN roles r ON r.role_id = ua.role_id
                      LEFT JOIN courts c ON c.court_id = ua.court_id
                      LEFT JOIN sections sec ON sec.section_id = ua.section_id
                      LEFT JOIN section_tables tbl ON tbl.table_id = ua.table_id
                      WHERE ua.user_id = u.user_id
                        AND ua.is_active = TRUE
                        AND (ua.effective_until IS NULL OR ua.effective_until > NOW())
                      ORDER BY ua.is_primary DESC, ua.effective_from DESC
                      LIMIT 1
                  ) cur ON TRUE
                  LEFT JOIN LATERAL (
                      SELECT q.credential_status, (q.pin_hash IS NOT NULL) AS pin_is_set, q.locked_until
                      FROM staff_qr_credentials q
                      WHERE q.user_id = u.user_id
                        AND q.credential_status IN ('PENDING_PIN_SETUP', 'ACTIVE', 'DISABLED')
                      ORDER BY q.staff_qr_credential_id DESC
                      LIMIT 1
                  ) qr ON TRUE";

        $whereSql = count($where) > 0 ? 'WHERE ' . implode(' AND ', $where) : '';

        $cntStmt = $pdo->prepare("SELECT COUNT(*)::INT FROM users u {$joins} {$whereSql}");
        $cntStmt->execute($params);
        $total = (int) $cntStmt->fetchColumn();
        $totalPages = max(1, (int) ceil($total / $pageSize));
        if ($page > $totalPages) { $page = $totalPages; }
        $offset = ($page - 1) * $pageSize;

        $sql = "SELECT u.user_id, u.staff_id, u.username, u.account_status, u.locked_until, u.last_login_at,
                       sf.full_name, sf.employee_code, sf.designation, sf.is_active AS staff_is_active,
                       cur.assignment_id, cur.assignment_scope, cur.role_name, cur.role_code,
                       cur.assign_court_name, cur.assign_section_name, cur.assign_table_name,
                       qr.credential_status AS qr_status, qr.pin_is_set AS qr_pin_is_set, qr.locked_until AS qr_locked_until
                FROM users u
                {$joins}
                {$whereSql}
                ORDER BY {$orderSql}
                LIMIT :lim OFFSET :off";
        $stmt = $pdo->prepare($sql);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        $stmt->bindValue(':lim', $pageSize, PDO::PARAM_INT);
        $stmt->bindValue(':off', $offset, PDO::PARAM_INT);
        $stmt->execute();

        $items = [];
        foreach ($stmt->fetchAll() as $r) {
            $isEffLocked = $r['account_status'] === 'LOCKED'
                || ($r['locked_until'] !== null && strtotime((string) $r['locked_until']) > time());
            $qrBadge = self::resolveQrBadge($r);
            $hasAssign = $r['assignment_id'] !== null;
            $items[] = [
                'user_id'             => (int) $r['user_id'],
                'staff_id'            => (int) $r['staff_id'],
                'full_name'           => (string) $r['full_name'],
                'employee_code'       => (string) $r['employee_code'],
                'username'            => (string) $r['username'],
                'account_status'      => (string) $r['account_status'],
                'is_locked'           => $isEffLocked,
                'last_login_ist'      => $r['last_login_at'] !== null ? self::formatIst((string) $r['last_login_at']) : 'Never signed in',
                'has_assignment'      => $hasAssign,
                'role_name'           => $hasAssign ? (string) $r['role_name'] : '',
                'role_code'           => $hasAssign ? (string) $r['role_code'] : '',
                'assignment_location' => $hasAssign ? self::formatLocation($r) : '',
                'qr_code'             => $qrBadge['code'],
                'qr_label'            => $qrBadge['label'],
                'qr_eligible'         => $hasAssign && in_array((string) $r['role_code'], self::QR_ELIGIBLE_ROLES, true),
            ];
        }

        return [
            'items'       => $items,
            'total'       => $total,
            'page'        => $page,
            'page_size'   => $pageSize,
            'total_pages' => $totalPages,
            'sort'        => $sort,
        ];
    }

    /**
     * On-demand 4-tab User Account Details (strictly zero passwords, hashes, PINs, or QR tokens).
     *
     * @return array<string, mixed>|null
     */
    public static function getAccountDetailsData(PDO $pdo, int $adminUserId, int $userId): ?array
    {
        $stmt = $pdo->prepare(
            "SELECT u.user_id, u.staff_id, u.username, u.account_status, u.must_change_password,
                    u.failed_login_attempts, u.locked_until, u.last_login_at, u.created_at AS user_created_at,
                    sf.full_name, sf.employee_code, sf.designation, sf.is_active AS staff_is_active
             FROM users u
             JOIN staff sf ON sf.staff_id = u.staff_id
             WHERE u.user_id = :uid
             LIMIT 1"
        );
        $stmt->execute([':uid' => $userId]);
        $u = $stmt->fetch();
        if ($u === false) {
            return null;
        }

        $lastMethodStmt = $pdo->prepare(
            "SELECT auth_method FROM login_history
             WHERE user_id = :uid AND event_outcome = 'SUCCESS'
             ORDER BY occurred_at DESC LIMIT 1"
        );
        $lastMethodStmt->execute([':uid' => $userId]);
        $lastMethod = $lastMethodStmt->fetchColumn();

        $qrElig = StaffQrCredentialService::checkUserEligibility($pdo, $userId);
        $qrCred = StaffQrCredentialService::getCredentialForUser($pdo, $userId);
        $hasValidPrint = StaffQrCredentialService::getValidPrintSession($adminUserId, $userId) !== null;

        $aStmt = $pdo->prepare(
            "SELECT ua.assignment_id, ua.assignment_scope, ua.is_active,
                    ua.effective_from, ua.effective_until,
                    r.role_name, r.role_code,
                    c.court_name AS assign_court_name,
                    sec.section_name AS assign_section_name,
                    tbl.table_name AS assign_table_name
             FROM user_assignments ua
             JOIN roles r ON r.role_id = ua.role_id
             LEFT JOIN courts c ON c.court_id = ua.court_id
             LEFT JOIN sections sec ON sec.section_id = ua.section_id
             LEFT JOIN section_tables tbl ON tbl.table_id = ua.table_id
             WHERE ua.user_id = :uid
             ORDER BY ua.is_active DESC, ua.effective_from DESC, ua.assignment_id DESC"
        );
        $aStmt->execute([':uid' => $userId]);
        $currentAssign = null;
        $history = [];
        foreach ($aStmt->fetchAll() as $a) {
            $isAct = (bool) $a['is_active'] && ($a['effective_until'] === null || strtotime((string) $a['effective_until']) > time());
            $item = [
                'role_name'    => (string) $a['role_name'],
                'role_code'    => (string) $a['role_code'],
                'scope'        => (string) $a['assignment_scope'],
                'court_name'   => (string) ($a['assign_court_name'] ?? ($a['assignment_scope'] === 'DISTRICT' ? 'District-wide' : '—')),
                'section_name' => (string) ($a['assign_section_name'] ?? '—'),
                'table_name'   => (string) ($a['assign_table_name'] ?? ($a['assignment_scope'] === 'COMMON_FILING' ? 'Section-Wide' : '—')),
                'assigned_at'  => self::formatIst(isset($a['effective_from']) ? (string) $a['effective_from'] : null),
                'ended_at'     => self::formatIst(isset($a['effective_until']) ? (string) $a['effective_until'] : null),
                'status_label' => $isAct ? 'Active' : 'Ended / Revoked',
            ];
            if ($currentAssign === null && $isAct) {
                $currentAssign = $item;
            } else {
                $history[] = $item;
            }
        }

        $isLocked = $u['account_status'] === 'LOCKED'
            || ($u['locked_until'] !== null && strtotime((string) $u['locked_until']) > time());

        $qrLocked = $qrCred !== null && !empty($qrCred['locked_until']) && strtotime((string) $qrCred['locked_until']) > time();

        return [
            'user' => [
                'user_id'              => $userId,
                'full_name'            => (string) $u['full_name'],
                'employee_code'        => (string) $u['employee_code'],
                'designation'          => (string) $u['designation'],
                'staff_is_active'      => (bool) $u['staff_is_active'],
                'username'             => (string) $u['username'],
                'account_status'       => (string) $u['account_status'],
                'is_locked'            => $isLocked,
                'locked_until_ist'     => $isLocked && $u['locked_until'] !== null ? self::formatIst((string) $u['locked_until']) : '—',
                'must_change_password' => (bool) $u['must_change_password'],
                'created_at_ist'       => self::formatIst(isset($u['user_created_at']) ? (string) $u['user_created_at'] : null),
                'last_login_ist'       => $u['last_login_at'] !== null ? self::formatIst((string) $u['last_login_at']) : 'Never signed in',
                'last_login_method'    => $lastMethod === 'STAFF_QR_PIN' ? 'Staff QR and PIN' : ($lastMethod === 'PASSWORD' ? 'Username and Password' : '—'),
            ],
            'qr' => [
                'eligible'            => (bool) $qrElig['eligible'],
                'ineligible_reason'   => (string) ($qrElig['reason'] ?? ''),
                'credential_status'   => $qrCred !== null ? (string) $qrCred['credential_status'] : 'NOT_ISSUED',
                'has_pin'             => $qrCred !== null ? (bool) $qrCred['has_pin'] : false,
                'issued_at_ist'       => $qrCred !== null ? self::formatIst(isset($qrCred['issued_at']) ? (string) $qrCred['issued_at'] : null) : '—',
                'last_used_ist'       => ($qrCred !== null && !empty($qrCred['last_used_at'])) ? self::formatIst((string) $qrCred['last_used_at']) : 'Never',
                'failed_pin_attempts' => $qrCred !== null ? (int) $qrCred['failed_pin_attempts'] : 0,
                'is_pin_locked'       => $qrLocked,
                'locked_until_ist'    => $qrLocked ? self::formatIst((string) $qrCred['locked_until']) : '—',
                'has_valid_print'     => $hasValidPrint,
            ],
            'current_assignment' => $currentAssign,
            'assignment_history' => $history,
        ];
    }

    /**
     * Tab 04: Account-specific login history (most recent first, zero secrets).
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, page_size: int, total_pages: int}
     */
    public static function listLoginHistory(PDO $pdo, int $userId, array $filters = [], int $page = 1, int $pageSize = 10): array
    {
        $where = ['user_id = :uid'];
        $params = [':uid' => $userId];

        $method = strtoupper(trim((string) ($filters['auth_method'] ?? '')));
        if (in_array($method, ['PASSWORD', 'STAFF_QR_PIN'], true)) {
            $where[] = 'auth_method = :am';
            $params[':am'] = $method;
        }

        $outcome = strtoupper(trim((string) ($filters['outcome'] ?? '')));
        if (in_array($outcome, ['SUCCESS', 'INVALID_CREDENTIALS', 'ACCOUNT_LOCKED', 'ACCOUNT_INACTIVE', 'LOGOUT'], true)) {
            $where[] = 'event_outcome = :eo';
            $params[':eo'] = $outcome;
        }

        $dFrom = trim((string) ($filters['date_from'] ?? ''));
        if ($dFrom !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dFrom)) {
            $where[] = 'occurred_at >= :df::DATE';
            $params[':df'] = $dFrom;
        }
        $dTo = trim((string) ($filters['date_to'] ?? ''));
        if ($dTo !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dTo)) {
            $where[] = "occurred_at < (:dt::DATE + INTERVAL '1 day')";
            $params[':dt'] = $dTo;
        }

        $whereSql = 'WHERE ' . implode(' AND ', $where);
        $cntStmt = $pdo->prepare("SELECT COUNT(*)::INT FROM login_history {$whereSql}");
        $cntStmt->execute($params);
        $total = (int) $cntStmt->fetchColumn();

        if (!in_array($pageSize, self::ALLOWED_PAGE_SIZES, true)) { $pageSize = 10; }
        $totalPages = max(1, (int) ceil($total / $pageSize));
        $page = max(1, min($page, $totalPages));
        $offset = ($page - 1) * $pageSize;

        $sql = "SELECT occurred_at, auth_method, event_outcome
                FROM login_history
                {$whereSql}
                ORDER BY occurred_at DESC
                LIMIT :lim OFFSET :off";
        $stmt = $pdo->prepare($sql);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        $stmt->bindValue(':lim', $pageSize, PDO::PARAM_INT);
        $stmt->bindValue(':off', $offset, PDO::PARAM_INT);
        $stmt->execute();

        $items = [];
        foreach ($stmt->fetchAll() as $r) {
            $items[] = [
                'occurred_at_ist' => self::formatIst((string) $r['occurred_at']),
                'method_label'    => $r['auth_method'] === 'STAFF_QR_PIN' ? 'Staff QR and PIN' : 'Username and Password',
                'outcome'         => (string) $r['event_outcome'],
            ];
        }

        return [
            'items'       => $items,
            'total'       => $total,
            'page'        => $page,
            'page_size'   => $pageSize,
            'total_pages' => $totalPages,
        ];
    }
}

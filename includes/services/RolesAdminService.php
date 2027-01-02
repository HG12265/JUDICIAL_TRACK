<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Super Admin Roles & Permissions Read-Only Service (UI Phase 10)
 * Strictly read-only: never modifies roles, permissions, or role_permissions.
 * Excludes retired Phase 11 legacy hearing permissions from operational summaries.
 */

if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(403);
    exit('Access denied.');
}

final class RolesAdminService
{
    public const RETIRED_PERMISSIONS = ['HEARING_RECORD', 'CASE_FINAL_DISPOSAL_CONFIRM'];
    public const ALLOWED_PAGE_SIZES = [10, 25, 50, 100];

    public static function formatModuleName(string $moduleCode): string
    {
        $map = [
            'ADMINISTRATION'       => 'Organisation & Administration',
            'CASE_REGISTRATION'    => 'Case Registration & Scrutiny',
            'BUNDLE_DOCUMENT'      => 'Bundle & Document Management',
            'QR_IDENTITY'          => 'QR Identity Registry',
            'DISPATCH_RECEIPT'     => 'Dispatch, Receipt & Sealing',
            'INTER_COURT_TRANSFER' => 'Inter-Court Transfer',
            'SPECIAL_WORKFLOWS'    => 'Copy, Steno & Special Workflows',
            'STORAGE_PROPERTY'     => 'Storage & Case Property',
            'RETENTION_AUDIT'      => 'Retention & Audit Reports',
        ];
        $k = strtoupper(trim($moduleCode));
        return $map[$k] ?? ucwords(strtolower(str_replace('_', ' ', $k)));
    }

    public static function formatPermissionName(string $permCode): string
    {
        $map = [
            'ORG_MANAGE_COURTS'          => 'Manage Courts, Sections & Work Tables',
            'USER_MANAGE_ACCOUNTS'       => 'Manage Staff, Accounts & Assignments',
            'CASE_REGISTER_TEMPORARY'    => 'Register New Cases (Temporary Number)',
            'CASE_VERIFY_PERMANENT'      => 'Verify & Assign Permanent Case Number',
            'BUNDLE_MANAGE'              => 'Create & Manage Case Bundles',
            'DOCUMENT_MANAGE'            => 'Register & Manage Individual Documents',
            'QR_ISSUE_AND_PRINT'         => 'Issue & Print QR Labels',
            'MOVEMENT_DISPATCH'          => 'Scan & Dispatch Bundles or Documents',
            'MOVEMENT_RECEIVE'           => 'Scan & Acknowledge Incoming Receipt',
            'BUNDLE_SEAL'                => 'Mark Bundle as Sealed',
            'TRANSFER_INITIATE'          => 'Initiate Inter-Court Transfer',
            'TRANSFER_ACKNOWLEDGE'       => 'Acknowledge Inter-Court Transfer',
            'COPY_WORKFLOW_MANAGE'       => 'Manage Copy Section Document Issues',
            'ADR_WORKFLOW_MANAGE'        => 'Manage ADR / Mediation Referrals',
            'PERUSAL_MANAGE'             => 'Manage Perusal Inspection Requests',
            'REQUISITION_MANAGE'         => 'Manage Send-for-Records Requisitions',
            'ADMIN_REQUEST_DISCIPLINARY' => 'Access Restricted Disciplinary Requests',
            'STORAGE_MANAGE'             => 'Manage Record Section Storage',
            'PROPERTY_MANAGE'            => 'Manage Case Property Custody',
            'RETENTION_REVIEW'           => 'Perform Retention Reviews',
            'DESTRUCTION_APPROVE'        => 'Approve Record Destruction',
            'AUDIT_VIEW_REPORTS'         => 'View Movement History & Audit Reports',
        ];
        $k = strtoupper(trim($permCode));
        return $map[$k] ?? ucwords(strtolower(str_replace('_', ' ', $k)));
    }

    /**
     * Verified operational scope restrictions (read-only informational guidance).
     */
    public static function getConditionalNote(string $permCode): string
    {
        $notes = [
            'BUNDLE_SEAL'             => 'Restricted to an eligible Sealing Section assignment with confirmed custody.',
            'CASE_VERIFY_PERMANENT'   => 'Restricted to the court Scrutiny workflow with confirmed receipt.',
            'CASE_REGISTER_TEMPORARY' => 'Restricted to the district Common Filing Section.',
            'TRANSFER_INITIATE'       => 'Restricted to authorised Scrutiny workflow.',
            'TRANSFER_ACKNOWLEDGE'    => 'Restricted to receiving court Scrutiny workflow.',
            'COPY_WORKFLOW_MANAGE'    => 'Restricted to Copy Section workflow.',
            'STORAGE_MANAGE'          => 'Restricted to Record Section storage workflow.',
        ];
        return $notes[strtoupper(trim($permCode))] ?? '';
    }

    public static function formatRoleScopeLabel(string $scopeType): string
    {
        return match (strtoupper(trim($scopeType))) {
            'DISTRICT'      => 'District-wide',
            'COURT'         => 'Assigned Court',
            'COMMON_FILING' => 'Common Filing Section',
            'SECTION'       => 'Assigned Section',
            'TABLE'         => 'Assigned Work Table',
            default         => ucwords(strtolower(str_replace('_', ' ', $scopeType))),
        };
    }

    public static function getRequiredAssignmentText(string $roleCode): string
    {
        return match (strtoupper(trim($roleCode))) {
            'SUPER_ADMIN'         => 'District-wide administrative access across all courts.',
            'COURT_ADMIN'         => 'Assigned court required.',
            'COMMON_FILING_STAFF' => 'District Common Filing Section (optional physical work table).',
            'SECTION_STAFF'       => 'Assigned court and section required.',
            'TABLE_STAFF'         => 'Assigned court, section and physical work table required.',
            default               => 'Authorised organisational scope required.',
        };
    }

    /**
     * 4 authoritative PostgreSQL statistics cards.
     *
     * @return array{total_roles: int, total_permissions: int, assigned_users: int, total_modules: int}
     */
    public static function getStats(PDO $pdo): array
    {
        $retiredSql = "'" . implode("','", self::RETIRED_PERMISSIONS) . "'";
        $row = $pdo->query(
            "SELECT
                (SELECT COUNT(*)::INT FROM roles WHERE is_active = TRUE) AS total_roles,
                (SELECT COUNT(DISTINCT permission_id)::INT FROM permissions WHERE permission_code NOT IN ({$retiredSql})) AS total_permissions,
                (SELECT COUNT(DISTINCT ua.user_id)::INT
                 FROM user_assignments ua
                 WHERE ua.is_active = TRUE
                   AND (ua.effective_until IS NULL OR ua.effective_until > NOW())
                ) AS assigned_users,
                (SELECT COUNT(DISTINCT module_code)::INT FROM permissions WHERE permission_code NOT IN ({$retiredSql})) AS total_modules"
        )->fetch() ?: [];

        return [
            'total_roles'       => (int) ($row['total_roles'] ?? 0),
            'total_permissions' => (int) ($row['total_permissions'] ?? 0),
            'assigned_users'    => (int) ($row['assigned_users'] ?? 0),
            'total_modules'     => (int) ($row['total_modules'] ?? 0),
        ];
    }

    /**
     * Complete role cards + module-grouped permission matrix in minimal queries (no N+1).
     *
     * @return array{
     *   roles: array<int, array<string, mixed>>,
     *   modules: array<int, array<string, mixed>>
     * }
     */
    public static function getOverviewAndMatrix(PDO $pdo): array
    {
        $retiredSql = "'" . implode("','", self::RETIRED_PERMISSIONS) . "'";

        $roleRows = $pdo->query(
            "SELECT r.role_id, r.role_code, r.role_name, r.hierarchy_level, r.scope_type, r.description, r.is_active,
                    (SELECT COUNT(DISTINCT ua.user_id)::INT
                     FROM user_assignments ua
                     WHERE ua.role_id = r.role_id
                       AND ua.is_active = TRUE
                       AND (ua.effective_until IS NULL OR ua.effective_until > NOW())
                    ) AS assigned_users,
                    (SELECT COUNT(DISTINCT rp.permission_id)::INT
                     FROM role_permissions rp
                     JOIN permissions p ON p.permission_id = rp.permission_id
                     WHERE rp.role_id = r.role_id
                       AND p.permission_code NOT IN ({$retiredSql})
                    ) AS permission_count
             FROM roles r
             WHERE r.is_active = TRUE
             ORDER BY r.hierarchy_level ASC, LOWER(r.role_name) ASC"
        )->fetchAll();

        $roles = [];
        foreach ($roleRows as $rr) {
            $roles[] = [
                'role_id'          => (int) $rr['role_id'],
                'role_code'        => (string) $rr['role_code'],
                'role_name'        => (string) $rr['role_name'],
                'hierarchy_level'  => (int) $rr['hierarchy_level'],
                'scope_type'       => (string) $rr['scope_type'],
                'scope_label'      => self::formatRoleScopeLabel((string) $rr['scope_type']),
                'description'      => (string) ($rr['description'] ?? ''),
                'is_active'        => (bool) $rr['is_active'],
                'assigned_users'   => (int) $rr['assigned_users'],
                'permission_count' => (int) $rr['permission_count'],
            ];
        }

        $permRows = $pdo->query(
            "SELECT p.permission_id, p.permission_code, p.module_code, p.description
             FROM permissions p
             WHERE p.permission_code NOT IN ({$retiredSql})
             ORDER BY p.module_code ASC, p.permission_code ASC"
        )->fetchAll();

        $mapRows = $pdo->query(
            "SELECT rp.role_id, p.permission_code
             FROM role_permissions rp
             JOIN permissions p ON p.permission_id = rp.permission_id
             WHERE p.permission_code NOT IN ({$retiredSql})"
        )->fetchAll();

        $mapped = [];
        foreach ($mapRows as $mr) {
            $mapped[(string) $mr['permission_code']][(int) $mr['role_id']] = true;
        }

        $modBuckets = [];
        foreach ($permRows as $pr) {
            $mCode = (string) $pr['module_code'];
            $pCode = (string) $pr['permission_code'];
            if (!isset($modBuckets[$mCode])) {
                $modBuckets[$mCode] = [
                    'module_code' => $mCode,
                    'module_name' => self::formatModuleName($mCode),
                    'permissions' => [],
                ];
            }
            $roleFlags = [];
            foreach ($roles as $rl) {
                $roleFlags[(string) $rl['role_id']] = !empty($mapped[$pCode][$rl['role_id']]);
            }
            $modBuckets[$mCode]['permissions'][] = [
                'permission_code'  => $pCode,
                'permission_name'  => self::formatPermissionName($pCode),
                'description'      => (string) ($pr['description'] ?? ''),
                'conditional_note' => self::getConditionalNote($pCode),
                'roles'            => $roleFlags,
            ];
        }

        return [
            'roles'   => $roles,
            'modules' => array_values($modBuckets),
        ];
    }

    /**
     * On-demand Role Details payload (Overview + grouped mapped Permissions).
     *
     * @return array<string, mixed>|null
     */
    public static function getRoleDetails(PDO $pdo, int $roleId): ?array
    {
        $all = self::getOverviewAndMatrix($pdo);
        $target = null;
        foreach ($all['roles'] as $r) {
            if ($r['role_id'] === $roleId) {
                $target = $r;
                break;
            }
        }
        if ($target === null) {
            return null;
        }

        $qrEligible = StaffQrCredentialService::isRoleEligible($target['role_code']);
        $authMethods = $qrEligible
            ? ['Username and Password', 'Staff QR and Secret PIN']
            : ['Username and Password'];

        $grouped = [];
        $ridKey = (string) $roleId;
        foreach ($all['modules'] as $mod) {
            $perms = [];
            foreach ($mod['permissions'] as $p) {
                if (!empty($p['roles'][$ridKey])) {
                    $perms[] = [
                        'permission_code'  => $p['permission_code'],
                        'permission_name'  => $p['permission_name'],
                        'description'      => $p['description'],
                        'conditional_note' => $p['conditional_note'],
                    ];
                }
            }
            if (count($perms) > 0) {
                $grouped[] = [
                    'module_code' => $mod['module_code'],
                    'module_name' => $mod['module_name'],
                    'permissions' => $perms,
                ];
            }
        }

        return [
            'role' => array_merge($target, [
                'required_assignment' => self::getRequiredAssignmentText($target['role_code']),
                'qr_eligible'         => $qrEligible,
                'auth_methods'        => $authMethods,
                'module_count'        => count($grouped),
            ]),
            'modules' => $grouped,
        ];
    }

    /**
     * On-demand paginated Assigned Users for a specific role (zero secrets, no duplicates).
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, page_size: int, total_pages: int}
     */
    public static function listAssignedUsersForRole(
        PDO $pdo,
        int $roleId,
        array $filters = [],
        int $page = 1,
        int $pageSize = 10
    ): array {
        $where = [
            'ua.role_id = :rid',
            'ua.is_active = TRUE',
            '(ua.effective_until IS NULL OR ua.effective_until > NOW())',
        ];
        $params = [':rid' => $roleId];

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $where[] = '(LOWER(sf.full_name) LIKE LOWER(:q) OR LOWER(sf.employee_code) LIKE LOWER(:q) OR LOWER(u.username) LIKE LOWER(:q))';
            $params[':q'] = '%' . $search . '%';
        }
        $courtId = (int) ($filters['court_id'] ?? 0);
        if ($courtId > 0) {
            $where[] = 'ua.court_id = :cid';
            $params[':cid'] = $courtId;
        }
        $acctStatus = strtoupper(trim((string) ($filters['account_status'] ?? '')));
        if (in_array($acctStatus, ['ACTIVE', 'LOCKED', 'DEACTIVATED', 'SUSPENDED', 'PENDING_ACTIVATION'], true)) {
            $where[] = 'u.account_status = :ast';
            $params[':ast'] = $acctStatus;
        }

        $whereSql = 'WHERE ' . implode(' AND ', $where);
        $cntStmt = $pdo->prepare(
            "SELECT COUNT(DISTINCT u.user_id)::INT
             FROM user_assignments ua
             JOIN users u ON u.user_id = ua.user_id
             JOIN staff sf ON sf.staff_id = u.staff_id
             {$whereSql}"
        );
        $cntStmt->execute($params);
        $total = (int) $cntStmt->fetchColumn();

        if (!in_array($pageSize, self::ALLOWED_PAGE_SIZES, true)) { $pageSize = 10; }
        $totalPages = max(1, (int) ceil($total / $pageSize));
        $page = max(1, min($page, $totalPages));
        $offset = ($page - 1) * $pageSize;

        $sql = "SELECT DISTINCT ON (u.user_id)
                       u.user_id, u.username, u.account_status,
                       sf.full_name, sf.employee_code,
                       ua.assignment_scope,
                       c.court_name, sec.section_name, tbl.table_name
                FROM user_assignments ua
                JOIN users u ON u.user_id = ua.user_id
                JOIN staff sf ON sf.staff_id = u.staff_id
                LEFT JOIN courts c ON c.court_id = ua.court_id
                LEFT JOIN sections sec ON sec.section_id = ua.section_id
                LEFT JOIN section_tables tbl ON tbl.table_id = ua.table_id
                {$whereSql}
                ORDER BY u.user_id, ua.effective_from DESC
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
            $scope = (string) $r['assignment_scope'];
            $items[] = [
                'user_id'        => (int) $r['user_id'],
                'full_name'      => (string) $r['full_name'],
                'employee_code'  => (string) $r['employee_code'],
                'username'       => (string) $r['username'],
                'account_status' => (string) $r['account_status'],
                'court_label'    => $scope === 'DISTRICT' ? 'District-wide' : ($scope === 'COMMON_FILING' ? 'Common Filing' : (string) ($r['court_name'] ?? '—')),
                'section_label'  => (string) ($r['section_name'] ?? '—'),
                'table_label'    => (string) ($r['table_name'] ?? ($scope === 'COMMON_FILING' ? 'Section-Wide' : '—')),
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

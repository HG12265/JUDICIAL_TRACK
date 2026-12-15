<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Single Active Assignment Resolution & Route Mapping
 * Enforces ONE USER = ONE ROLE = ONE ACTIVE ORGANISATIONAL ASSIGNMENT.
 */

if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(403);
    exit('Access denied.');
}

final class WorkspaceContext
{
    /**
     * Resolve the user's single active assignment.
     * Never silently selects one assignment when 0 or multiple active assignments exist.
     *
     * @param array<int, array<string, mixed>> $assignments
     * @return array<string, mixed>
     */
    public static function resolveSingleActiveAssignment(array $assignments): array
    {
        $count = count($assignments);
        if ($count === 0) {
            throw new RuntimeException('No active organisational assignment exists for this user.');
        }
        if ($count > 1) {
            throw new RuntimeException('Multiple conflicting active assignments exist for this user and must be reconciled.');
        }

        return $assignments[0];
    }

    /**
     * Map an assignment row to its canonical dashboard route.
     *
     * @param array<string, mixed> $assignment
     */
    public static function dashboardUrlForAssignment(array $assignment): string
    {
        $roleCode = (string) ($assignment['role_code'] ?? '');
        $scope = (string) ($assignment['assignment_scope'] ?? '');

        return match (true) {
            $roleCode === 'SUPER_ADMIN' && $scope === 'DISTRICT' => '/admin/dashboard.php',
            $roleCode === 'COURT_ADMIN' && $scope === 'COURT' => '/court/dashboard.php',
            $roleCode === 'SECTION_STAFF' && $scope === 'SECTION' => '/section/dashboard.php',
            $roleCode === 'TABLE_STAFF' && $scope === 'TABLE' => '/table/dashboard.php',
            $roleCode === 'COMMON_FILING_STAFF' && $scope === 'COMMON_FILING' => '/filing/dashboard.php',
            default => '/login.php',
        };
    }

    /**
     * Resolve the dashboard URL for an authenticated user payload.
     *
     * @param array<string, mixed> $authUser
     */
    public static function dashboardUrlForUser(array $authUser): string
    {
        if (!empty($authUser['active_assignment']) && is_array($authUser['active_assignment'])) {
            return self::dashboardUrlForAssignment($authUser['active_assignment']);
        }
        $assignments = $authUser['assignments'] ?? [];
        if (is_array($assignments) && count($assignments) === 1) {
            return self::dashboardUrlForAssignment($assignments[0]);
        }
        return '/login.php';
    }

    /**
     * Format a concise human-readable label for a role/scope assignment.
     *
     * @param array<string, mixed> $assignment
     */
    public static function formatAssignmentSummary(array $assignment): string
    {
        $roleName = (string) ($assignment['role_name'] ?? 'Staff');
        $scope = (string) ($assignment['assignment_scope'] ?? '');

        if ($scope === 'DISTRICT') {
            return $roleName . ' — District Administration';
        }
        if ($scope === 'COMMON_FILING') {
            $suffix = !empty($assignment['table_name']) ? ' (' . $assignment['table_name'] . ')' : '';
            return $roleName . ' — Common Filing Section' . $suffix;
        }
        if ($scope === 'COURT') {
            return $roleName . ' — ' . ($assignment['court_name'] ?? 'Assigned Court');
        }
        if ($scope === 'SECTION') {
            return $roleName . ' — ' . ($assignment['court_name'] ?? '') . ' / ' . ($assignment['section_name'] ?? '');
        }
        if ($scope === 'TABLE') {
            return $roleName . ' — ' . ($assignment['court_name'] ?? '') . ' / ' . ($assignment['section_name'] ?? '') . ' / ' . ($assignment['table_name'] ?? '');
        }
        return $roleName;
    }

    /**
     * Format a single scope identifier string suitable for audit logs.
     *
     * @param array<string, mixed> $assignment
     */
    public static function formatAuditScope(array $assignment): string
    {
        $scope = (string) ($assignment['assignment_scope'] ?? '');
        if ($scope === 'DISTRICT') {
            return 'DISTRICT';
        }
        if ($scope === 'COMMON_FILING') {
            return !empty($assignment['table_code'])
                ? 'COMMON_FILING/TABLE:' . $assignment['table_code']
                : 'COMMON_FILING';
        }
        if ($scope === 'COURT') {
            return 'COURT:' . ($assignment['court_code'] ?? $assignment['court_id']);
        }
        if ($scope === 'SECTION') {
            return 'COURT:' . ($assignment['court_code'] ?? $assignment['court_id'])
                . '/SECTION:' . ($assignment['section_code'] ?? $assignment['section_id']);
        }
        if ($scope === 'TABLE') {
            return 'COURT:' . ($assignment['court_code'] ?? $assignment['court_id'])
                . '/SECTION:' . ($assignment['section_code'] ?? $assignment['section_id'])
                . '/TABLE:' . ($assignment['table_code'] ?? $assignment['table_id']);
        }
        return 'UNKNOWN';
    }
}

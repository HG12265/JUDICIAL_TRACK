<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Active Assignment Resolution, Route Mapping & Workspace Switching
 */

if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(403);
    exit('Access denied.');
}

final class WorkspaceContext
{
    /**
     * Resolve the user's currently active assignment from session state, falling back
     * deterministically to the user's primary (or highest-priority) active assignment.
     *
     * @param array<int, array<string, mixed>> $assignments
     * @return array<string, mixed>
     */
    public static function resolveActiveAssignment(array $assignments): array
    {
        if (count($assignments) === 0) {
            throw new RuntimeException('No active organisational assignments exist for this user.');
        }

        $sessionAssignmentId = isset($_SESSION['jt_active_assignment_id'])
            ? (int) $_SESSION['jt_active_assignment_id']
            : 0;

        if ($sessionAssignmentId > 0) {
            foreach ($assignments as $assignment) {
                if ((int) $assignment['assignment_id'] === $sessionAssignmentId) {
                    return $assignment;
                }
            }
        }

        $defaultAssignment = $assignments[0];
        $_SESSION['jt_active_assignment_id'] = (int) $defaultAssignment['assignment_id'];
        return $defaultAssignment;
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
            default => '/workspace.php',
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
        if (is_array($assignments) && count($assignments) > 0) {
            return self::dashboardUrlForAssignment($assignments[0]);
        }
        return '/login.php';
    }

    /**
     * Format a concise human-readable label for an assignment selector option.
     *
     * @param array<string, mixed> $assignment
     */
    public static function formatAssignmentLabel(array $assignment): string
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

    /**
     * Switch the current authenticated user's active workspace assignment after strict server validation.
     *
     * @param array<string, mixed> $authUser
     * @return array{ok: bool, message: string, redirect: string}
     */
    public static function switchAssignment(
        PDO $pdo,
        array $authUser,
        int $targetAssignmentId,
        ?string $sourceIp = null
    ): array {
        $userId = (int) $authUser['user_id'];
        $freshAssignments = AuthService::fetchActiveAssignments($pdo, $userId);

        $matched = null;
        foreach ($freshAssignments as $candidate) {
            if ((int) $candidate['assignment_id'] === $targetAssignmentId) {
                $matched = $candidate;
                break;
            }
        }

        if ($matched === null) {
            AuditService::log(
                $pdo,
                $userId,
                'AUTHORIZATION',
                'WORKSPACE_SWITCH_DENIED',
                'user_assignments',
                (string) $targetAssignmentId,
                null,
                [
                    'scope'  => self::formatAuditScope($authUser['active_assignment'] ?? $freshAssignments[0]),
                    'result' => 'DENIED_403',
                ],
                $sourceIp
            );
            return [
                'ok'       => false,
                'message'  => 'The selected workspace assignment is unavailable, revoked, or does not belong to your account.',
                'redirect' => self::dashboardUrlForUser($authUser),
            ];
        }

        $previousAssignment = $authUser['active_assignment'] ?? $freshAssignments[0];
        $_SESSION['jt_active_assignment_id'] = (int) $matched['assignment_id'];
        SessionManager::regenerate();

        AuditService::log(
            $pdo,
            $userId,
            'AUTHORIZATION',
            'WORKSPACE_SWITCHED',
            'user_assignments',
            (string) $matched['assignment_id'],
            [
                'assignment_id' => (int) $previousAssignment['assignment_id'],
                'role_code'     => $previousAssignment['role_code'],
                'scope'         => self::formatAuditScope($previousAssignment),
            ],
            [
                'assignment_id' => (int) $matched['assignment_id'],
                'role_code'     => $matched['role_code'],
                'scope'         => self::formatAuditScope($matched),
                'result'        => 'SUCCESS',
            ],
            $sourceIp
        );

        return [
            'ok'       => true,
            'message'  => 'Switched active workspace to ' . self::formatAssignmentLabel($matched) . '.',
            'redirect' => self::dashboardUrlForAssignment($matched),
        ];
    }
}

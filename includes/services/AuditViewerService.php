<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Read-Only Administrative Audit Viewer Service
 */

if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(403);
    exit('Access denied.');
}

final class AuditViewerService
{
    /**
     * @return array{rows: array<int, array<string, mixed>>, total: int, page: int, per_page: int, total_pages: int}
     */
    public static function search(
        PDO $pdo,
        string $search = '',
        string $moduleCode = '',
        string $actionType = '',
        string $dateFrom = '',
        string $dateTo = '',
        int $page = 1,
        int $perPage = 25
    ): array {
        $where = [];
        $params = [];

        if ($search !== '') {
            $where[] = "(COALESCE(u.username, '') ILIKE :search
                         OR COALESCE(s.full_name, '') ILIKE :search
                         OR al.action_type ILIKE :search
                         OR al.target_table ILIKE :search
                         OR al.target_record_id ILIKE :search
                         OR COALESCE(al.after_state::TEXT, '') ILIKE :search)";
            $params[':search'] = '%' . $search . '%';
        }
        if ($moduleCode !== '') {
            $where[] = 'al.module_code = :mod';
            $params[':mod'] = $moduleCode;
        }
        if ($actionType !== '') {
            $where[] = 'al.action_type = :act';
            $params[':act'] = $actionType;
        }
        if ($dateFrom !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
            $where[] = 'al.occurred_at >= CAST(:dfrom AS DATE)';
            $params[':dfrom'] = $dateFrom;
        }
        if ($dateTo !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
            $where[] = "al.occurred_at < (CAST(:dto AS DATE) + INTERVAL '1 day')";
            $params[':dto'] = $dateTo;
        }

        $whereSql = count($where) > 0 ? 'WHERE ' . implode(' AND ', $where) : '';

        $countStmt = $pdo->prepare(
            "SELECT COUNT(*)
             FROM audit_logs al
             LEFT JOIN users u ON u.user_id = al.actor_user_id
             LEFT JOIN staff s ON s.staff_id = u.staff_id
             $whereSql"
        );
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $perPage = max(10, min(100, $perPage));
        $totalPages = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($totalPages, $page));
        $offset = ($page - 1) * $perPage;

        $stmt = $pdo->prepare(
            "SELECT al.audit_log_id, al.actor_user_id, al.module_code, al.action_type,
                    al.target_table, al.target_record_id, al.before_state, al.after_state,
                    al.source_ip, al.occurred_at,
                    u.username AS actor_username, s.full_name AS actor_name
             FROM audit_logs al
             LEFT JOIN users u ON u.user_id = al.actor_user_id
             LEFT JOIN staff s ON s.staff_id = u.staff_id
             $whereSql
             ORDER BY al.occurred_at DESC, al.audit_log_id DESC
             LIMIT :lim OFFSET :off"
        );
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v, PDO::PARAM_STR);
        }
        $stmt->bindValue(':lim', $perPage, PDO::PARAM_INT);
        $stmt->bindValue(':off', $offset, PDO::PARAM_INT);
        $stmt->execute();

        return [
            'rows'        => $stmt->fetchAll(),
            'total'       => $total,
            'page'        => $page,
            'per_page'    => $perPage,
            'total_pages' => $totalPages,
        ];
    }

    /**
     * @return array<int, string>
     */
    public static function listModules(PDO $pdo): array
    {
        return array_map(
            'strval',
            $pdo->query('SELECT DISTINCT module_code FROM audit_logs ORDER BY module_code ASC')->fetchAll(PDO::FETCH_COLUMN)
        );
    }

    /**
     * @return array<int, string>
     */
    public static function listActions(PDO $pdo): array
    {
        return array_map(
            'strval',
            $pdo->query('SELECT DISTINCT action_type FROM audit_logs ORDER BY action_type ASC')->fetchAll(PDO::FETCH_COLUMN)
        );
    }
}

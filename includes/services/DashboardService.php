<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Super Admin Dashboard Live PostgreSQL Query Service
 */

if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(403);
    exit('Access denied.');
}

final class DashboardService
{
    /**
     * @return array<string, int>
     */
    public static function getMetrics(PDO $pdo): array
    {
        $row = $pdo->query(
            "SELECT
                (SELECT COUNT(*) FROM courts) AS configured_courts,
                (SELECT COUNT(*) FROM courts WHERE is_active = TRUE) AS active_courts,
                (SELECT COUNT(*) FROM sections) AS sections_total,
                (SELECT COUNT(*) FROM sections WHERE is_active = TRUE) AS active_sections,
                (SELECT COUNT(*) FROM section_tables) AS tables_total,
                (SELECT COUNT(*) FROM section_tables WHERE is_active = TRUE) AS active_tables,
                (SELECT COUNT(*) FROM staff) AS staff_total,
                (SELECT COUNT(*) FROM staff WHERE is_active = TRUE) AS active_staff,
                (SELECT COUNT(*) FROM users) AS users_total,
                (SELECT COUNT(*) FROM users WHERE account_status = 'ACTIVE') AS active_users"
        )->fetch();

        $metrics = [];
        foreach (($row ?: []) as $k => $v) {
            $metrics[$k] = (int) $v;
        }
        return $metrics;
    }

    /**
     * @return array<string, int>
     */
    public static function getAccountStatusSummary(PDO $pdo): array
    {
        $statuses = [
            'ACTIVE'             => 0,
            'PENDING_ACTIVATION' => 0,
            'LOCKED'             => 0,
            'SUSPENDED'          => 0,
            'DEACTIVATED'        => 0,
        ];

        $rows = $pdo->query(
            'SELECT account_status, COUNT(*) AS total FROM users GROUP BY account_status'
        )->fetchAll();

        foreach ($rows as $r) {
            $statuses[(string) $r['account_status']] = (int) $r['total'];
        }
        return $statuses;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function getCourtOverview(PDO $pdo, int $limit = 10): array
    {
        $stmt = $pdo->prepare(
            "SELECT c.court_id, c.court_code, c.court_name, c.court_category, c.is_active,
                    COUNT(DISTINCT s.section_id) AS section_count,
                    COUNT(DISTINCT st.table_id) AS table_count,
                    COUNT(DISTINCT ua.user_id) FILTER (WHERE ua.is_active = TRUE) AS assigned_users
             FROM courts c
             LEFT JOIN sections s ON s.court_id = c.court_id
             LEFT JOIN section_tables st ON st.court_id = c.court_id
             LEFT JOIN user_assignments ua ON ua.court_id = c.court_id
             GROUP BY c.court_id
             ORDER BY c.display_order ASC, c.court_name ASC
             LIMIT :lim"
        );
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function getRecentAuditLogs(PDO $pdo, int $limit = 10): array
    {
        $stmt = $pdo->prepare(
            "SELECT al.audit_log_id, al.module_code, al.action_type, al.target_table, al.target_record_id,
                    al.after_state, al.source_ip, al.occurred_at,
                    u.username AS actor_username, s.full_name AS actor_name
             FROM audit_logs al
             LEFT JOIN users u ON u.user_id = al.actor_user_id
             LEFT JOIN staff s ON s.staff_id = u.staff_id
             ORDER BY al.occurred_at DESC, al.audit_log_id DESC
             LIMIT :lim"
        );
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }
}

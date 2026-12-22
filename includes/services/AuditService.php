<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Immutable Administrative Audit Logging Service
 */

if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(403);
    exit('Access denied.');
}

final class AuditService
{
    private const REDACTED_KEYS = [
        'password',
        'new_password',
        'current_password',
        'confirm_password',
        'password_hash',
        'csrf_token',
        'session_id',
        'jt_csrf_token',
        'pin',
        'new_pin',
        'current_pin',
        'confirm_pin',
        'pin_hash',
        'secret_pin',
        'qr_token',
        'raw_token',
        'staff_qr_token',
        'credential_digest',
        'challenge_token',
        'pepper',
    ];

    /**
     * Record an append-only audit entry into audit_logs.
     *
     * @param array<string, mixed>|null $beforeState
     * @param array<string, mixed>|null $afterState
     */
    public static function log(
        PDO $pdo,
        ?int $actorUserId,
        string $moduleCode,
        string $actionType,
        string $targetTable,
        string $targetRecordId,
        ?array $beforeState = null,
        ?array $afterState = null,
        ?string $sourceIp = null
    ): void {
        $cleanBefore = $beforeState !== null ? self::sanitizeState($beforeState) : null;
        $cleanAfter = $afterState !== null ? self::sanitizeState($afterState) : null;

        $stmt = $pdo->prepare(
            'INSERT INTO audit_logs (
                actor_user_id, module_code, action_type, target_table, target_record_id,
                before_state, after_state, source_ip
            ) VALUES (
                :actor_user_id, :module_code, :action_type, :target_table, :target_record_id,
                :before_state, :after_state, :source_ip
            )'
        );

        $stmt->execute([
            ':actor_user_id'    => $actorUserId,
            ':module_code'      => substr($moduleCode, 0, 50),
            ':action_type'      => substr($actionType, 0, 60),
            ':target_table'     => substr($targetTable, 0, 80),
            ':target_record_id' => substr($targetRecordId, 0, 80),
            ':before_state'     => $cleanBefore !== null ? json_encode($cleanBefore, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) : null,
            ':after_state'      => $cleanAfter !== null ? json_encode($cleanAfter, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) : null,
            ':source_ip'        => $sourceIp,
        ]);
    }

    /**
     * Strip any sensitive credential keys before JSONB persistence.
     *
     * @param array<string, mixed> $state
     * @return array<string, mixed>
     */
    private static function sanitizeState(array $state): array
    {
        $sanitized = [];
        foreach ($state as $k => $v) {
            $lowerKey = strtolower((string) $k);
            if (in_array($lowerKey, self::REDACTED_KEYS, true)) {
                $sanitized[$k] = '[REDACTED]';
                continue;
            }
            if (is_array($v)) {
                $sanitized[$k] = self::sanitizeState($v);
            } else {
                $sanitized[$k] = $v;
            }
        }
        return $sanitized;
    }
}

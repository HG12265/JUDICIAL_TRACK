<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Hardened Server-Side Session, Timeout & CSRF Manager
 */

if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(403);
    exit('Access denied.');
}

final class SessionManager
{
    public const DEFAULT_IDLE_TIMEOUT_SECONDS = 1800; // 30 minutes

    public static function isHttps(): bool
    {
        if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') {
            return true;
        }
        return isset($_SERVER['SERVER_PORT']) && (int) $_SERVER['SERVER_PORT'] === 443;
    }

    public static function getIdleTimeoutSeconds(): int
    {
        $configured = (int) jt_env('SESSION_IDLE_TIMEOUT', (string) self::DEFAULT_IDLE_TIMEOUT_SECONDS);
        return $configured >= 60 ? $configured : self::DEFAULT_IDLE_TIMEOUT_SECONDS;
    }

    public static function start(): void
    {
        if (PHP_SAPI === 'cli') {
            if (!isset($_SESSION) || !is_array($_SESSION)) {
                $_SESSION = [];
            }
            return;
        }

        if (session_status() === PHP_SESSION_ACTIVE) {
            self::enforceTimeout();
            return;
        }

        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');

        session_name('JT_SESSION');
        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => '/',
            'domain'   => '',
            'secure'   => self::isHttps(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);

        session_start();
        self::enforceTimeout();
    }

    public static function enforceTimeout(?int $now = null): bool
    {
        $currentTime = $now ?? time();
        if (!isset($_SESSION['jt_user_id'])) {
            return false;
        }

        $lastActivity = (int) ($_SESSION['jt_last_activity'] ?? 0);
        $timeout = self::getIdleTimeoutSeconds();

        if ($lastActivity > 0 && ($currentTime - $lastActivity) > $timeout) {
            self::destroy();
            if (PHP_SAPI !== 'cli' && session_status() !== PHP_SESSION_ACTIVE) {
                session_start();
            }
            self::setFlash('warning', 'Your session expired due to inactivity. Please sign in again.');
            return true;
        }

        $_SESSION['jt_last_activity'] = $currentTime;
        return false;
    }

    public static function establishAuthenticatedSession(int $userId, bool $mustChangePassword, int $assignmentId = 0): void
    {
        if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }

        $_SESSION['jt_user_id'] = $userId;
        $_SESSION['jt_must_change_password'] = $mustChangePassword;
        $_SESSION['jt_assignment_id'] = $assignmentId;
        $_SESSION['jt_last_activity'] = time();
        $_SESSION['jt_csrf_token'] = bin2hex(random_bytes(32));
    }

    public static function regenerate(): void
    {
        if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
        $_SESSION['jt_csrf_token'] = bin2hex(random_bytes(32));
    }

    public static function destroy(): void
    {
        $_SESSION = [];

        if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_ACTIVE) {
            $params = session_get_cookie_params();
            setcookie(
                session_name(),
                '',
                [
                    'expires'  => time() - 42000,
                    'path'     => $params['path'],
                    'domain'   => $params['domain'],
                    'secure'   => (bool) $params['secure'],
                    'httponly' => (bool) $params['httponly'],
                    'samesite' => $params['samesite'] ?: 'Lax',
                ]
            );
            session_destroy();
        }
    }

    public static function csrfToken(): string
    {
        if (empty($_SESSION['jt_csrf_token']) || !is_string($_SESSION['jt_csrf_token'])) {
            $_SESSION['jt_csrf_token'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['jt_csrf_token'];
    }

    public static function csrfField(): string
    {
        return '<input type="hidden" name="csrf_token" value="' . e(self::csrfToken()) . '">';
    }

    public static function verifyCsrfToken(?string $submitted): bool
    {
        $sessionToken = $_SESSION['jt_csrf_token'] ?? null;
        if (!is_string($sessionToken) || $sessionToken === '' || !is_string($submitted) || $submitted === '') {
            return false;
        }
        return hash_equals($sessionToken, $submitted);
    }

    public static function setFlash(string $type, string $message): void
    {
        if (!isset($_SESSION['jt_flashes']) || !is_array($_SESSION['jt_flashes'])) {
            $_SESSION['jt_flashes'] = [];
        }
        $_SESSION['jt_flashes'][] = ['type' => $type, 'message' => $message];
    }

    /**
     * @return array<int, array{type: string, message: string}>
     */
    public static function consumeFlashes(): array
    {
        $flashes = $_SESSION['jt_flashes'] ?? [];
        unset($_SESSION['jt_flashes']);
        return is_array($flashes) ? $flashes : [];
    }
}

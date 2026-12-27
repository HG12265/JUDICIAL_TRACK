<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Phase 03 Application Bootstrap
 * Centralizes database connection access, security headers, HTML escaping, and URL helpers.
 */

if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(403);
    exit('Access denied.');
}

require_once dirname(__DIR__) . '/config/database.php';
require_once __DIR__ . '/workspace/WorkspaceContext.php';

if (!defined('JT_ROOT')) {
    define('JT_ROOT', dirname(__DIR__));
}

/**
 * Emit strict HTTP security headers for web responses.
 */
function jt_send_security_headers(bool $noStore = true): void
{
    if (PHP_SAPI === 'cli' || headers_sent()) {
        return;
    }

    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    header('Permissions-Policy: geolocation=(), microphone=(), camera=(self)');
    header("Content-Security-Policy: default-src 'self'; style-src 'self'; script-src 'self'; img-src 'self' data:; form-action 'self'; frame-ancestors 'none'; base-uri 'self'");

    if ($noStore) {
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
    }
}

/**
 * Escape text safely for HTML output.
 */
function e(mixed $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Resolve the shared PDO PostgreSQL instance for the current environment profile.
 */
function jt_db(?string $profile = null): PDO
{
    static $connections = [];

    $resolvedProfile = $profile;
    if ($resolvedProfile === null) {
        $envProfile = getenv('JUDICIAL_TRACK_DB_PROFILE');
        $resolvedProfile = ($envProfile === 'test') ? 'test' : 'dev';
    }

    if (!isset($connections[$resolvedProfile])) {
        $connections[$resolvedProfile] = JudicialTrackDatabase::connect($resolvedProfile, JT_ROOT);
    }

    return $connections[$resolvedProfile];
}

/**
 * Resolve the client IP address safely as a valid IP string or null.
 */
function jt_client_ip(): ?string
{
    $remote = $_SERVER['REMOTE_ADDR'] ?? null;
    if (!is_string($remote) || $remote === '') {
        return null;
    }
    $valid = filter_var($remote, FILTER_VALIDATE_IP);
    return $valid !== false ? $valid : null;
}

/**
 * Resolve truncated client user-agent string.
 */
function jt_user_agent(): ?string
{
    $ua = $_SERVER['HTTP_USER_AGENT'] ?? null;
    if (!is_string($ua) || $ua === '') {
        return null;
    }
    return substr($ua, 0, 500);
}

/**
 * Redirect cleanly and stop execution.
 */
function jt_redirect(string $path): never
{
    header('Location: ' . $path, true, 302);
    exit;
}

/**
 * Safely read an environment setting from process env or .env file.
 */
function jt_env(string $key, string $default = ''): string
{
    static $envCache = null;

    $proc = getenv($key);
    if ($proc !== false && $proc !== '') {
        return (string) $proc;
    }

    if ($envCache === null) {
        $envCache = JudicialTrackDatabase::loadEnv(JT_ROOT . DIRECTORY_SEPARATOR . '.env');
    }

    return $envCache[$key] ?? $default;
}

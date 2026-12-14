<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Server-Side Access Control & CSRF Enforcement Middleware
 */

if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(403);
    exit('Access denied.');
}

final class AccessControl
{
    /**
     * Require a valid authenticated user session verified against PostgreSQL.
     *
     * @return array<string, mixed>
     */
    public static function requireAuth(PDO $pdo, bool $allowPasswordChangePage = false): array
    {
        SessionManager::start();
        $user = AuthService::resolveAuthenticatedUser($pdo);

        if ($user === null) {
            SessionManager::setFlash('error', 'Please sign in with your authorised staff credentials.');
            jt_redirect('/login.php');
        }

        if ($user['must_change_password'] && !$allowPasswordChangePage) {
            SessionManager::setFlash('warning', 'You must change your temporary password before continuing.');
            jt_redirect('/change-password.php');
        }

        return $user;
    }

    /**
     * Require an authenticated District Super Administrator.
     * Non-Super-Admin users receive HTTP 403 Forbidden and an audit log entry.
     *
     * @return array<string, mixed>
     */
    public static function requireSuperAdmin(PDO $pdo): array
    {
        $user = self::requireAuth($pdo);

        if (!$user['is_super_admin']) {
            $requestUri = substr((string) ($_SERVER['REQUEST_URI'] ?? 'unknown'), 0, 200);
            AuditService::log(
                $pdo,
                (int) $user['user_id'],
                'AUTHORIZATION',
                'ACCESS_DENIED_SUPER_ADMIN_ROUTE',
                'routes',
                $requestUri,
                null,
                [
                    'scope'  => AuthService::summarizeScopes($user['assignments']),
                    'roles'  => $user['role_codes'],
                    'result' => 'DENIED_403',
                ],
                jt_client_ip()
            );

            self::renderForbiddenPage($user);
        }

        return $user;
    }

    public static function verifyCsrfOrAbort(): void
    {
        $token = $_POST['csrf_token'] ?? null;
        if (!SessionManager::verifyCsrfToken(is_string($token) ? $token : null)) {
            http_response_code(403);
            exit('Invalid or expired security token. Please refresh the page and try again.');
        }
    }

    public static function hasPermission(array $authUser, string $permissionCode): bool
    {
        return in_array($permissionCode, $authUser['permissions'] ?? [], true);
    }

    /**
     * @param array<string, mixed> $user
     */
    public static function renderForbiddenPage(array $user): never
    {
        http_response_code(403);
        jt_send_security_headers();
        $backHref = $user['is_super_admin'] ? '/admin/dashboard.php' : '/workspace.php';
        ?>
        <!DOCTYPE html>
        <html lang="en">
        <head>
            <meta charset="UTF-8">
            <meta name="viewport" content="width=device-width, initial-scale=1.0">
            <title>403 Access Denied — JUDICIAL TRACK</title>
            <link rel="icon" type="image/svg+xml" href="/assets/icons/brand-mark.svg">
            <link rel="stylesheet" href="/assets/css/homepage.css">
        </head>
        <body class="page-login-notice">
            <main class="login-notice-main">
                <div class="container">
                    <section class="login-notice-card" aria-labelledby="forbidden-title">
                        <div class="login-notice-badge">HTTP 403 &mdash; ACCESS RESTRICTED</div>
                        <h1 class="login-notice-heading" id="forbidden-title">Authorisation Required</h1>
                        <p class="login-notice-lead">
                            Your assigned role does not permit access to this administrative resource.
                        </p>
                        <p class="login-notice-body">
                            This access attempt has been recorded in the administrative audit log.
                        </p>
                        <div class="login-notice-actions">
                            <a class="btn btn-primary" href="<?= e($backHref) ?>">&larr; Return to Authorised Workspace</a>
                        </div>
                    </section>
                </div>
            </main>
        </body>
        </html>
        <?php
        exit;
    }
}

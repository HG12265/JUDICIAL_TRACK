<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Shared Super Admin Layout Chrome (Phase UI 03)
 * Preserves every existing authorised route, CSRF logout, and confirmation modal.
 */

if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(403);
    exit('Access denied.');
}

final class AdminLayout
{
    private static function iconSvg(string $name): string
    {
        return match ($name) {
            'dashboard' => '<svg viewBox="0 0 24 24" width="18" height="18" fill="none"><rect x="3.5" y="3.5" width="7" height="7" rx="1.5" stroke="currentColor" stroke-width="1.75"/><rect x="13.5" y="3.5" width="7" height="7" rx="1.5" stroke="currentColor" stroke-width="1.75"/><rect x="3.5" y="13.5" width="7" height="7" rx="1.5" stroke="currentColor" stroke-width="1.75"/><rect x="13.5" y="13.5" width="7" height="7" rx="1.5" stroke="currentColor" stroke-width="1.75"/></svg>',
            'courts' => '<svg viewBox="0 0 24 24" width="18" height="18" fill="none"><path d="M3 9.5L12 4L21 9.5M5 10V18M9.5 10V18M14.5 10V18M19 10V18M3 19.5H21" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"/></svg>',
            'sections' => '<svg viewBox="0 0 24 24" width="18" height="18" fill="none"><rect x="3.5" y="4.5" width="17" height="15" rx="2" stroke="currentColor" stroke-width="1.75"/><path d="M3.5 9.5H20.5M10 9.5V19.5" stroke="currentColor" stroke-width="1.75"/></svg>',
            'tables' => '<svg viewBox="0 0 24 24" width="18" height="18" fill="none"><rect x="3.5" y="5" width="17" height="14" rx="1.5" stroke="currentColor" stroke-width="1.75"/><path d="M3.5 10H20.5M3.5 14.5H20.5M9.5 10V19" stroke="currentColor" stroke-width="1.75"/></svg>',
            'common_filing' => '<svg viewBox="0 0 24 24" width="18" height="18" fill="none"><path d="M4 7.5A2 2 0 0 1 6 5.5H10L12 8H18A2 2 0 0 1 20 10V17A2 2 0 0 1 18 19H6A2 2 0 0 1 4 17V7.5Z" stroke="currentColor" stroke-width="1.75" stroke-linejoin="round"/></svg>',
            'staff' => '<svg viewBox="0 0 24 24" width="18" height="18" fill="none"><circle cx="9.5" cy="8.5" r="3.2" stroke="currentColor" stroke-width="1.75"/><path d="M3.5 19C4.4 15.8 6.8 14 9.5 14C12.2 14 14.6 15.8 15.5 19M16 11A2.5 2.5 0 1 0 16 6M19.5 19C19 16.6 17.8 15 16 14.3" stroke="currentColor" stroke-width="1.75" stroke-linecap="round"/></svg>',
            'users' => '<svg viewBox="0 0 24 24" width="18" height="18" fill="none"><circle cx="12" cy="8.5" r="3.5" stroke="currentColor" stroke-width="1.75"/><path d="M5 19.5C5.9 16 8.7 14 12 14C15.3 14 18.1 16 19 19.5" stroke="currentColor" stroke-width="1.75" stroke-linecap="round"/></svg>',
            'roles' => '<svg viewBox="0 0 24 24" width="18" height="18" fill="none"><path d="M12 3.5L19 6.5V12C19 16.2 16 19.4 12 20.5C8 19.4 5 16.2 5 12V6.5L12 3.5Z" stroke="currentColor" stroke-width="1.75" stroke-linejoin="round"/><path d="M9 12L11 14L15.2 9.8" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"/></svg>',
            'assignments' => '<svg viewBox="0 0 24 24" width="18" height="18" fill="none"><path d="M4 8.5H17.5M14 5L17.5 8.5L14 12M20 15.5H6.5M10 12L6.5 15.5L10 19" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"/></svg>',
            'mv_incoming' => '<svg viewBox="0 0 24 24" width="18" height="18" fill="none"><path d="M12 4.5V15.5M7.5 11L12 15.5L16.5 11M4.5 19H19.5" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"/></svg>',
            'mv_dispatched' => '<svg viewBox="0 0 24 24" width="18" height="18" fill="none"><path d="M12 15.5V4.5M7.5 9L12 4.5L16.5 9M4.5 19H19.5" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"/></svg>',
            'mv_history' => '<svg viewBox="0 0 24 24" width="18" height="18" fill="none"><path d="M12 7.5V12L15 14" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"/><circle cx="12" cy="12" r="8" stroke="currentColor" stroke-width="1.75"/></svg>',
            'transfers' => '<svg viewBox="0 0 24 24" width="18" height="18" fill="none"><path d="M4 8.5H17.5M14 5L17.5 8.5L14 12M20 15.5H6.5M10 12L6.5 15.5L10 19" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"/></svg>',
            'st_stored' => '<svg viewBox="0 0 24 24" width="18" height="18" fill="none"><rect x="3.5" y="4.5" width="17" height="4.5" rx="1" stroke="currentColor" stroke-width="1.75"/><path d="M5 9V18A1.5 1.5 0 0 0 6.5 19.5H17.5A1.5 1.5 0 0 0 19 18V9M9.5 13H14.5" stroke="currentColor" stroke-width="1.75" stroke-linecap="round"/></svg>',
            'st_locations' => '<svg viewBox="0 0 24 24" width="18" height="18" fill="none"><path d="M12 20.5S6 15.3 6 10.2A6 6 0 1 1 18 10.2C18 15.3 12 20.5 12 20.5Z" stroke="currentColor" stroke-width="1.75"/><circle cx="12" cy="10" r="2.2" stroke="currentColor" stroke-width="1.75"/></svg>',
            'audit' => '<svg viewBox="0 0 24 24" width="18" height="18" fill="none"><path d="M7 4.5H17A1.5 1.5 0 0 1 18.5 6V18A1.5 1.5 0 0 1 17 19.5H7A1.5 1.5 0 0 1 5.5 18V6A1.5 1.5 0 0 1 7 4.5ZM8.5 9H15.5M8.5 12.5H15.5M8.5 16H12.5" stroke="currentColor" stroke-width="1.75" stroke-linecap="round"/></svg>',
            'settings' => '<svg viewBox="0 0 24 24" width="18" height="18" fill="none"><circle cx="12" cy="12" r="3" stroke="currentColor" stroke-width="1.75"/><path d="M12 3.5V6M12 18V20.5M4.5 12H7M17 12H19.5M6.3 6.3L8.1 8.1M15.9 15.9L17.7 17.7M17.7 6.3L15.9 8.1M8.1 15.9L6.3 17.7" stroke="currentColor" stroke-width="1.75" stroke-linecap="round"/></svg>',
            'logout' => '<svg viewBox="0 0 24 24" width="18" height="18" fill="none"><path d="M15.5 16.5L20 12L15.5 7.5M20 12H9M13 4.5H6A1.5 1.5 0 0 0 4.5 6V18A1.5 1.5 0 0 0 6 19.5H13" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"/></svg>',
            default => '<svg viewBox="0 0 24 24" width="18" height="18" fill="none"><circle cx="12" cy="12" r="4" stroke="currentColor" stroke-width="1.75"/></svg>',
        };
    }

    private static function computeInitials(string $fullName): string
    {
        $parts = preg_split('/\s+/', trim($fullName)) ?: [];
        $initials = '';
        foreach (array_slice($parts, 0, 2) as $p) {
            if ($p !== '') {
                $initials .= strtoupper(substr($p, 0, 1));
            }
        }
        return $initials !== '' ? $initials : 'SA';
    }

    /**
     * @param array<string, mixed> $authUser
     * @param array<int, array{label: string, href: ?string}> $breadcrumbs
     */
    public static function begin(
        string $pageTitle,
        string $activeNav,
        array $authUser,
        array $breadcrumbs = []
    ): void {
        $flashes = SessionManager::consumeFlashes();
        $initials = self::computeInitials((string) ($authUser['full_name'] ?? 'Super Admin'));
        $navGroups = [
            'Overview' => [
                ['key' => 'dashboard', 'label' => 'Dashboard', 'href' => '/admin/dashboard.php'],
            ],
            'Organisation' => [
                ['key' => 'courts', 'label' => 'Courts', 'href' => '/admin/courts/index.php'],
                ['key' => 'sections', 'label' => 'Sections', 'href' => '/admin/sections/index.php'],
                ['key' => 'tables', 'label' => 'Physical Work Tables', 'href' => '/admin/tables/index.php'],
                ['key' => 'common_filing', 'label' => 'Common Filing Section', 'href' => '/admin/common-filing/index.php'],
            ],
            'User Management' => [
                ['key' => 'staff', 'label' => 'Staff Management', 'href' => '/admin/staff/index.php'],
                ['key' => 'users', 'label' => 'User Accounts', 'href' => '/admin/users/index.php'],
                ['key' => 'roles', 'label' => 'Roles & Permissions', 'href' => '/admin/roles/index.php'],
                ['key' => 'assignments', 'label' => 'Access Assignments', 'href' => '/admin/roles/assignments.php'],
            ],
            'Monitoring & Storage' => [
                ['key' => 'mv_incoming', 'label' => 'Incoming Files', 'href' => '/movement/incoming.php'],
                ['key' => 'mv_dispatched', 'label' => 'Dispatched Files', 'href' => '/movement/dispatched.php'],
                ['key' => 'mv_history', 'label' => 'Movement History', 'href' => '/movement/history.php'],
                ['key' => 'transfers', 'label' => 'Transfer History', 'href' => '/transfers/index.php'],
                ['key' => 'st_stored', 'label' => 'Stored Bundles', 'href' => '/storage/stored.php'],
                ['key' => 'st_locations', 'label' => 'Storage Locations', 'href' => '/storage/locations.php'],
            ],
            'Administration' => [
                ['key' => 'audit', 'label' => 'Audit Logs', 'href' => '/admin/audit/index.php'],
                ['key' => 'settings', 'label' => 'Account Settings', 'href' => '/change-password.php'],
            ],
        ];
        ?><!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title><?= e($pageTitle) ?> — JUDICIAL TRACK</title>
    <link rel="icon" type="image/png" href="/assets/icons/salem-emblem.png">
    <link rel="stylesheet" href="/assets/css/portal.css">
    <link rel="stylesheet" href="/assets/css/movement.css">
    <link rel="stylesheet" href="/assets/css/admin-shell.css?v=2.0">
</head>
<body>
<div class="admin-shell" id="admin-shell">
    <div class="sidebar-backdrop" id="sidebar-backdrop" aria-hidden="true"></div>

    <aside class="admin-sidebar" id="admin-sidebar" aria-label="Administrative navigation">
        <div class="sidebar-header">
            <img class="sidebar-brand-mark" src="/assets/icons/salem-emblem.png" alt="Salem District Judiciary Emblem" width="38" height="38">
            <div class="sidebar-brand-text">
                <span class="sidebar-brand-name">JUDICIAL TRACK</span>
                <span class="sidebar-brand-sub">Salem District Judiciary</span>
            </div>
            <button type="button" class="sidebar-close-btn" id="sidebar-close" aria-label="Close navigation menu">
                <svg viewBox="0 0 24 24" width="18" height="18" fill="none" aria-hidden="true">
                    <path d="M6 6L18 18M18 6L6 18" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>
                </svg>
            </button>
        </div>

        <nav class="sidebar-nav">
            <?php foreach ($navGroups as $groupLabel => $items): ?>
                <div class="sidebar-group">
                    <div class="sidebar-group-label"><?= e($groupLabel) ?></div>
                    <ul class="sidebar-list">
                        <?php foreach ($items as $item): ?>
                            <?php $isActive = $activeNav === $item['key']; ?>
                            <li>
                                <a class="sidebar-link <?= $isActive ? 'is-active' : '' ?>" href="<?= e($item['href']) ?>" title="<?= e($item['label']) ?>"<?= $isActive ? ' aria-current="page"' : '' ?>>
                                    <span class="sidebar-icon" aria-hidden="true"><?= self::iconSvg($item['key']) ?></span>
                                    <span class="sidebar-link-text"><?= e($item['label']) ?></span>
                                </a>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endforeach; ?>

            <div class="sidebar-group sidebar-logout-group">
                <ul class="sidebar-list">
                    <li>
                        <form method="post" action="/logout.php">
                            <?= SessionManager::csrfField() ?>
                            <button type="submit" class="sidebar-link" title="Logout">
                                <span class="sidebar-icon" aria-hidden="true"><?= self::iconSvg('logout') ?></span>
                                <span class="sidebar-link-text">Logout</span>
                            </button>
                        </form>
                    </li>
                </ul>
            </div>
        </nav>
    </aside>

    <div class="admin-main-wrap">
        <header class="admin-topbar">
            <div class="topbar-left">
                <button
                    type="button"
                    class="sidebar-toggle-btn"
                    id="sidebar-toggle"
                    aria-label="Toggle navigation sidebar"
                    aria-expanded="true"
                    aria-controls="admin-sidebar"
                >
                    <svg viewBox="0 0 24 24" width="18" height="18" fill="none" aria-hidden="true">
                        <path d="M4 7H20M4 12H20M4 17H20" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>
                    </svg>
                </button>

                <nav class="breadcrumbs" aria-label="Breadcrumb">
                    <a href="/admin/dashboard.php">Super Admin</a>
                    <?php foreach ($breadcrumbs as $crumb): ?>
                        <span class="breadcrumb-sep" aria-hidden="true">/</span>
                        <?php if (!empty($crumb['href'])): ?>
                            <a href="<?= e($crumb['href']) ?>"><?= e($crumb['label']) ?></a>
                        <?php else: ?>
                            <span class="breadcrumb-current" aria-current="page"><?= e($crumb['label']) ?></span>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </nav>
            </div>

            <div class="topbar-right">
                <div class="topbar-user-wrap">
                    <span class="topbar-avatar" aria-hidden="true"><?= e($initials) ?></span>
                    <div class="topbar-user">
                        <span class="topbar-user-name"><?= e($authUser['full_name']) ?></span>
                        <span class="topbar-user-role">Super Admin</span>
                    </div>
                </div>
                <form method="post" action="/logout.php">
                    <?= SessionManager::csrfField() ?>
                    <button type="submit" class="btn btn-secondary btn-sm">Sign Out</button>
                </form>
            </div>
        </header>

        <main class="admin-content" id="main-content">
            <?php foreach ($flashes as $flash): ?>
                <?php $cls = $flash['type'] === 'success' ? 'alert-success' : ($flash['type'] === 'warning' ? 'alert-warning' : 'alert-error'); ?>
                <div class="alert <?= e($cls) ?>" role="alert"><?= e($flash['message']) ?></div>
            <?php endforeach; ?>
        <?php
    }

    public static function end(): void
    {
        ?>
        </main>

        <footer class="admin-footer">
            <span><strong>JUDICIAL TRACK</strong> &middot; Salem District Judiciary</span>
            <span>&copy; <?= date('Y') ?> Authorised Personnel Only</span>
        </footer>
    </div>
</div>

<div class="modal-backdrop" id="confirm-modal" role="dialog" aria-modal="true" aria-labelledby="confirm-modal-title" hidden>
    <div class="modal-card">
        <h2 class="modal-title" id="confirm-modal-title">Confirm Administrative Action</h2>
        <p class="modal-message" id="confirm-modal-message"></p>
        <div class="modal-actions">
            <button type="button" class="btn btn-secondary" id="confirm-modal-cancel">Cancel</button>
            <button type="button" class="btn btn-primary" id="confirm-modal-accept">Confirm</button>
        </div>
    </div>
</div>

<script src="/assets/js/admin.js?v=2.0" defer></script>
</body>
</html>
        <?php
    }
}

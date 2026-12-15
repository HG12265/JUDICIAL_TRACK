<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Shared Super Admin Layout Chrome
 */

if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(403);
    exit('Access denied.');
}

final class AdminLayout
{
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
        $navGroups = [
            'Overview' => [
                ['key' => 'dashboard', 'label' => 'Dashboard', 'href' => '/admin/dashboard.php', 'icon' => '&#9638;'],
            ],
            'Organisation Management' => [
                ['key' => 'courts', 'label' => 'Courts', 'href' => '/admin/courts/index.php', 'icon' => '&#9878;'],
                ['key' => 'sections', 'label' => 'Sections', 'href' => '/admin/sections/index.php', 'icon' => '&#9635;'],
                ['key' => 'tables', 'label' => 'Physical Work Tables', 'href' => '/admin/tables/index.php', 'icon' => '&#9707;'],
                ['key' => 'common_filing', 'label' => 'Common Filing Section', 'href' => '/admin/common-filing/index.php', 'icon' => '&#9993;'],
            ],
            'User Management' => [
                ['key' => 'staff', 'label' => 'Staff', 'href' => '/admin/staff/index.php', 'icon' => '&#9823;'],
                ['key' => 'users', 'label' => 'User Accounts', 'href' => '/admin/users/index.php', 'icon' => '&#9919;'],
                ['key' => 'roles', 'label' => 'Roles & Permissions', 'href' => '/admin/roles/index.php', 'icon' => '&#9733;'],
                ['key' => 'assignments', 'label' => 'Access Assignments', 'href' => '/admin/roles/assignments.php', 'icon' => '&#8644;'],
            ],
            'Administration' => [
                ['key' => 'audit', 'label' => 'Audit Logs', 'href' => '/admin/audit/index.php', 'icon' => '&#9776;'],
                ['key' => 'settings', 'label' => 'Account Settings', 'href' => '/change-password.php', 'icon' => '&#9881;'],
            ],
        ];
        ?><!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($pageTitle) ?> — JUDICIAL TRACK</title>
    <link rel="icon" type="image/svg+xml" href="/assets/icons/brand-mark.svg">
    <link rel="stylesheet" href="/assets/css/portal.css">
</head>
<body>
<div class="admin-shell" id="admin-shell">
    <aside class="admin-sidebar" id="admin-sidebar" aria-label="Administrative navigation">
        <div class="sidebar-header">
            <img src="/assets/icons/brand-mark.svg" alt="" width="36" height="36">
            <div class="sidebar-brand-text">
                <span class="sidebar-brand-name">JUDICIAL TRACK</span>
                <span class="sidebar-brand-sub">Super Admin Console</span>
            </div>
        </div>

        <nav class="sidebar-nav">
            <?php if (count($authUser['assignments'] ?? []) > 1): ?>
                <?php $activeAssignId = (int) ($authUser['active_assignment']['assignment_id'] ?? 0); ?>
                <div class="sidebar-group sidebar-switcher-group">
                    <div class="sidebar-group-label">Active Workspace</div>
                    <form method="post" action="/switch-workspace.php" class="workspace-switcher-form">
                        <?= SessionManager::csrfField() ?>
                        <label class="sr-only" for="admin-workspace-select">Switch Active Assignment</label>
                        <select class="workspace-switcher-select" id="admin-workspace-select" name="assignment_id">
                            <?php foreach ($authUser['assignments'] as $cand): ?>
                                <option value="<?= e($cand['assignment_id']) ?>" <?= (int) $cand['assignment_id'] === $activeAssignId ? 'selected' : '' ?>>
                                    <?= e(WorkspaceContext::formatAssignmentLabel($cand)) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <button type="submit" class="btn btn-gold btn-sm workspace-switcher-btn">Switch Workspace</button>
                    </form>
                </div>
            <?php endif; ?>

            <?php foreach ($navGroups as $groupLabel => $items): ?>
                <div class="sidebar-group">
                    <div class="sidebar-group-label"><?= e($groupLabel) ?></div>
                    <ul class="sidebar-list">
                        <?php foreach ($items as $item): ?>
                            <?php $isActive = $activeNav === $item['key']; ?>
                            <li>
                                <a class="sidebar-link <?= $isActive ? 'is-active' : '' ?>" href="<?= e($item['href']) ?>">
                                    <span class="sidebar-icon" aria-hidden="true"><?= $item['icon'] ?></span>
                                    <span class="sidebar-link-text"><?= e($item['label']) ?></span>
                                </a>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endforeach; ?>

            <div class="sidebar-group">
                <ul class="sidebar-list">
                    <li>
                        <form method="post" action="/logout.php">
                            <?= SessionManager::csrfField() ?>
                            <button type="submit" class="sidebar-link">
                                <span class="sidebar-icon" aria-hidden="true">&rarr;</span>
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
                >&#9776;</button>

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
                <div class="topbar-user">
                    <span class="topbar-user-name"><?= e($authUser['full_name']) ?></span>
                    <span class="topbar-user-role">Super Administrator (District-Wide)</span>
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

<script src="/assets/js/admin.js" defer></script>
</body>
</html>
        <?php
    }
}

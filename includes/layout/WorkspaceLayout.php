<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Reusable Shared Workspace Layout
 * Used across Court Admin, Section Staff, Physical Work Table Staff, and Common Filing Staff workspaces.
 */

if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(403);
    exit('Access denied.');
}

final class WorkspaceLayout
{
    /**
     * Render the shared sidebar, header, workspace switcher (if multiple assignments), and breadcrumb chrome.
     *
     * @param array<string, mixed> $authUser
     * @param array<string, array<int, array{key: string, label: string, href: string, icon: string}>> $navGroups
     * @param array<int, array{label: string, href: ?string}> $breadcrumbs
     */
    public static function begin(
        string $pageTitle,
        string $activeNav,
        array $authUser,
        array $navGroups,
        array $breadcrumbs = []
    ): void {
        $flashes = SessionManager::consumeFlashes();
        $active = $authUser['active_assignment'] ?? [];
        $allAssignments = $authUser['assignments'] ?? [];

        $roleName = (string) ($active['role_name'] ?? 'Staff');
        $scope = (string) ($active['assignment_scope'] ?? '');
        $homeHref = WorkspaceContext::dashboardUrlForAssignment($active);

        $scopeSubtitle = match ($scope) {
            'COURT'         => (string) ($active['court_name'] ?? 'Court Administration'),
            'SECTION'       => (string) ($active['section_name'] ?? 'Section Workspace'),
            'TABLE'         => (string) ($active['table_name'] ?? 'Work Table Workspace'),
            'COMMON_FILING' => 'Common Filing Section',
            default         => 'Salem District Judiciary',
        };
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
    <aside class="admin-sidebar" id="admin-sidebar" aria-label="Workspace navigation">
        <div class="sidebar-header">
            <img src="/assets/icons/brand-mark.svg" alt="" width="36" height="36">
            <div class="sidebar-brand-text">
                <span class="sidebar-brand-name">JUDICIAL TRACK</span>
                <span class="sidebar-brand-sub"><?= e($scopeSubtitle) ?></span>
            </div>
        </div>

        <nav class="sidebar-nav">
            <?php if (count($allAssignments) > 1): ?>
                <div class="sidebar-group sidebar-switcher-group">
                    <div class="sidebar-group-label">Active Workspace</div>
                    <form method="post" action="/switch-workspace.php" class="workspace-switcher-form">
                        <?= SessionManager::csrfField() ?>
                        <label class="sr-only" for="sidebar-workspace-select">Switch Active Assignment</label>
                        <select class="workspace-switcher-select" id="sidebar-workspace-select" name="assignment_id">
                            <?php foreach ($allAssignments as $cand): ?>
                                <?php $selected = (int) $cand['assignment_id'] === (int) ($active['assignment_id'] ?? 0); ?>
                                <option value="<?= e($cand['assignment_id']) ?>" <?= $selected ? 'selected' : '' ?>>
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
                <div class="sidebar-group-label">Account</div>
                <ul class="sidebar-list">
                    <li>
                        <a class="sidebar-link <?= $activeNav === 'settings' ? 'is-active' : '' ?>" href="/change-password.php">
                            <span class="sidebar-icon" aria-hidden="true">&#9881;</span>
                            <span class="sidebar-link-text">Account Settings</span>
                        </a>
                    </li>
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
                    <a href="<?= e($homeHref) ?>"><?= e($roleName) ?></a>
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
                    <span class="topbar-user-name"><?= e($authUser['full_name']) ?> &middot; <span class="topbar-role-pill"><?= e($roleName) ?></span></span>
                    <span class="topbar-user-role">
                        <?php if ($scope === 'COMMON_FILING'): ?>
                            District Common Filing Section<?= !empty($active['table_name']) ? ' &middot; ' . e($active['table_name']) : '' ?>
                        <?php elseif ($scope === 'COURT'): ?>
                            <?= e($active['court_name'] ?? '') ?>
                        <?php elseif ($scope === 'SECTION'): ?>
                            <?= e($active['court_name'] ?? '') ?> &middot; <?= e($active['section_name'] ?? '') ?>
                        <?php elseif ($scope === 'TABLE'): ?>
                            <?= e($active['court_name'] ?? '') ?> &middot; <?= e($active['section_name'] ?? '') ?> &middot; <?= e($active['table_name'] ?? '') ?> (<?= e($active['table_code'] ?? '') ?>)
                        <?php endif; ?>
                    </span>
                </div>
                <a class="btn btn-secondary btn-sm" href="/change-password.php">Account Settings</a>
                <form method="post" action="/logout.php">
                    <?= SessionManager::csrfField() ?>
                    <button type="submit" class="btn btn-primary btn-sm">Sign Out</button>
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
        <h2 class="modal-title" id="confirm-modal-title">Confirm Action</h2>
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

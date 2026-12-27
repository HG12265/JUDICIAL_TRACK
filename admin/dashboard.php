<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/includes/auth/SessionManager.php';
require_once dirname(__DIR__) . '/includes/validation/Validator.php';
require_once dirname(__DIR__) . '/includes/services/AuditService.php';
require_once dirname(__DIR__) . '/includes/auth/AuthService.php';
require_once dirname(__DIR__) . '/includes/middleware/AccessControl.php';
require_once dirname(__DIR__) . '/includes/services/DashboardService.php';
require_once dirname(__DIR__) . '/includes/services/DistrictMonitoringService.php';
require_once dirname(__DIR__) . '/includes/layout/AdminLayout.php';

jt_send_security_headers();
$pdo = jt_db();
$authUser = AccessControl::requireSuperAdmin($pdo);

$snapshot = DistrictMonitoringService::getDashboardSnapshot($pdo);
$adminStats = $snapshot['admin'];
$bundleStats = $snapshot['bundles'];
$commonFiling = $snapshot['common_filing'];
$courts = DistrictMonitoringService::listCourts($pdo);
$accountStatusSummary = DashboardService::getAccountStatusSummary($pdo);

AdminLayout::begin('Dashboard', 'dashboard', $authUser, [
    ['label' => 'Dashboard', 'href' => null],
]);
?>
<link rel="stylesheet" href="/assets/css/admin-monitoring.css?v=3.1">

<div class="mon-root" id="mon-dashboard" data-api-url="/admin/api/monitoring.php" data-export-url="/admin/reports/monitoring_export.php">
    <!-- 1. Dashboard Heading -->
    <div class="mon-head">
        <div>
            <p class="mon-eyebrow">Salem District Judiciary &middot; District-Wide Monitoring</p>
            <h1 class="mon-title">District Administration Dashboard</h1>
            <p class="mon-subtitle">Monitor physical case bundles and documents across all configured courts.</p>
        </div>
        <div class="mon-head-meta">
            <span class="mon-updated" id="mon-last-updated">Last updated: <?= e($snapshot['updated_at']) ?></span>
            <button type="button" class="mon-btn mon-btn-primary mon-refresh-btn" id="mon-refresh-btn">
                <svg class="mon-refresh-icon" viewBox="0 0 24 24" width="16" height="16" fill="none" aria-hidden="true">
                    <path d="M20 11A8 8 0 1 0 17.66 17.66M20 5V11H14" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                </svg>
                <span class="mon-refresh-label">Refresh</span>
            </button>
        </div>
    </div>

    <div class="mon-stale-banner" id="mon-stale-banner" role="alert" hidden>
        Unable to refresh live data. Showing last successfully loaded counts.
    </div>

    <?php if (!$bundleStats['reconciled']): ?>
        <div class="alert alert-warning" role="alert">
            <strong>Reconciliation Notice:</strong> Tracking card totals differ from total registered physical bundles by
            <?= e($bundleStats['reconciliation_diff']) ?> record(s). Existing records have not been altered.
        </div>
    <?php endif; ?>

    <!-- 2. Administrative Overview Statistics (6 compact icon cards) -->
    <section aria-label="Administrative Overview Statistics">
        <p class="mon-kicker">Administrative Overview</p>
        <div class="mon-admin-grid">
            <div class="mon-stat">
                <div class="mon-stat-head">
                    <span class="mon-stat-label">Total Registered Cases</span>
                    <span class="mon-stat-ico ico-navy" aria-hidden="true">
                        <svg viewBox="0 0 24 24" width="18" height="18" fill="none"><path d="M3.5 7.5A2 2 0 0 1 5.5 5.5H9.5L11.5 8H18.5A2 2 0 0 1 20.5 10V17A2 2 0 0 1 18.5 19H5.5A2 2 0 0 1 3.5 17V7.5Z" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/></svg>
                    </span>
                </div>
                <span class="mon-stat-val" id="stat-total-cases"><?= e($adminStats['total_cases']) ?></span>
                <span class="mon-stat-note">Distinct registered cases</span>
            </div>

            <a class="mon-stat" href="/admin/courts/index.php">
                <div class="mon-stat-head">
                    <span class="mon-stat-label">Configured Courts</span>
                    <span class="mon-stat-ico ico-gold" aria-hidden="true">
                        <svg viewBox="0 0 24 24" width="18" height="18" fill="none"><path d="M3 10L12 4L21 10H3ZM5 10V18M9.5 10V18M14.5 10V18M19 10V18M3 19.5H21" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
                    </span>
                </div>
                <span class="mon-stat-val" id="stat-configured-courts"><?= e($adminStats['configured_courts']) ?></span>
                <span class="mon-stat-note"><span id="stat-active-courts"><?= e($adminStats['active_courts']) ?></span> active</span>
            </a>

            <a class="mon-stat" href="/admin/sections/index.php">
                <div class="mon-stat-head">
                    <span class="mon-stat-label">Total Sections</span>
                    <span class="mon-stat-ico ico-blue" aria-hidden="true">
                        <svg viewBox="0 0 24 24" width="18" height="18" fill="none"><path d="M4.5 20V5.5A1.5 1.5 0 0 1 6 4H14A1.5 1.5 0 0 1 15.5 5.5V20M15.5 9.5H18A1.5 1.5 0 0 1 19.5 11V20M3 20H21M8 8H12M8 12H12M8 16H12" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
                    </span>
                </div>
                <span class="mon-stat-val" id="stat-sections-total"><?= e($adminStats['sections_total']) ?></span>
                <span class="mon-stat-note"><span id="stat-active-sections"><?= e($adminStats['active_sections']) ?></span> active (incl. Common Filing)</span>
            </a>

            <a class="mon-stat" href="/admin/tables/index.php">
                <div class="mon-stat-head">
                    <span class="mon-stat-label">Physical Work Tables</span>
                    <span class="mon-stat-ico ico-slate" aria-hidden="true">
                        <svg viewBox="0 0 24 24" width="18" height="18" fill="none"><rect x="3.5" y="4.5" width="17" height="15" rx="2" stroke="currentColor" stroke-width="1.8"/><path d="M3.5 9.5H20.5M9.5 9.5V19.5M14.5 9.5V19.5" stroke="currentColor" stroke-width="1.8"/></svg>
                    </span>
                </div>
                <span class="mon-stat-val" id="stat-tables-total"><?= e($adminStats['tables_total']) ?></span>
                <span class="mon-stat-note"><span id="stat-active-tables"><?= e($adminStats['active_tables']) ?></span> active</span>
            </a>

            <a class="mon-stat" href="/admin/staff/index.php">
                <div class="mon-stat-head">
                    <span class="mon-stat-label">Staff Members</span>
                    <span class="mon-stat-ico ico-indigo" aria-hidden="true">
                        <svg viewBox="0 0 24 24" width="18" height="18" fill="none"><circle cx="9" cy="8.5" r="3" stroke="currentColor" stroke-width="1.8"/><path d="M3.5 18.5C4.2 15.6 6.4 14 9 14C11.6 14 13.8 15.6 14.5 18.5M16 7.5A2.5 2.5 0 0 1 16 12.2M17 14.4C18.8 14.9 20 16.3 20.5 18.5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
                    </span>
                </div>
                <span class="mon-stat-val" id="stat-staff-total"><?= e($adminStats['staff_total']) ?></span>
                <span class="mon-stat-note"><span id="stat-active-staff"><?= e($adminStats['active_staff']) ?></span> active</span>
            </a>

            <a class="mon-stat" href="/admin/users/index.php">
                <div class="mon-stat-head">
                    <span class="mon-stat-label">User Accounts</span>
                    <span class="mon-stat-ico ico-teal" aria-hidden="true">
                        <svg viewBox="0 0 24 24" width="18" height="18" fill="none"><path d="M12 3.5L19 6.5V11.8C19 16 16 19.3 12 20.5C8 19.3 5 16 5 11.8V6.5L12 3.5Z" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/><path d="M9.3 12L11.2 13.9L14.8 10.2" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
                    </span>
                </div>
                <span class="mon-stat-val" id="stat-users-total"><?= e($adminStats['users_total']) ?></span>
                <span class="mon-stat-note"><span id="stat-active-users"><?= e($adminStats['active_users']) ?></span> active</span>
            </a>
        </div>
    </section>

    <!-- 3. Physical Bundle Tracking Statistics (4 mutually exclusive interactive cards) -->
    <section aria-label="Physical Bundle Tracking Statistics">
        <p class="mon-kicker">Physical Bundle Tracking &middot; Total: <span id="stat-total-bundles"><?= e($bundleStats['total_bundles']) ?></span></p>
        <div class="mon-track-grid">
            <button type="button" class="mon-track-card" data-open-bundles-state="IN_SECTION_CUSTODY">
                <div class="mon-track-top">
                    <span class="mon-track-title">In Section Custody</span>
                    <span class="mon-track-icon" aria-hidden="true">
                        <svg viewBox="0 0 24 24" width="20" height="20" fill="none"><path d="M4 7.5A2 2 0 0 1 6 5.5H10L12 8H18A2 2 0 0 1 20 10V17A2 2 0 0 1 18 19H6A2 2 0 0 1 4 17V7.5Z" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/></svg>
                    </span>
                </div>
                <span class="mon-track-val" id="stat-in-custody"><?= e($bundleStats['in_section_custody']) ?></span>
                <div class="mon-track-foot">
                    <span class="mon-track-note">Currently held by court sections and desks</span>
                    <span class="mon-track-cta">View Bundles <span aria-hidden="true">&rarr;</span></span>
                </div>
            </button>

            <button type="button" class="mon-track-card is-transit" data-open-bundles-state="IN_TRANSIT">
                <div class="mon-track-top">
                    <span class="mon-track-title">In Transit</span>
                    <span class="mon-track-icon" aria-hidden="true">
                        <svg viewBox="0 0 24 24" width="20" height="20" fill="none"><path d="M4 8.5H17.5M14 5L17.5 8.5L14 12M20 15.5H6.5M10 12L6.5 15.5L10 19" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
                    </span>
                </div>
                <span class="mon-track-val" id="stat-in-transit"><?= e($bundleStats['in_transit']) ?></span>
                <div class="mon-track-foot">
                    <span class="mon-track-note">Dispatched and awaiting receipt</span>
                    <span class="mon-track-cta">View Bundles <span aria-hidden="true">&rarr;</span></span>
                </div>
            </button>

            <button type="button" class="mon-track-card is-stored" data-open-bundles-state="STORED">
                <div class="mon-track-top">
                    <span class="mon-track-title">Stored Bundles</span>
                    <span class="mon-track-icon" aria-hidden="true">
                        <svg viewBox="0 0 24 24" width="20" height="20" fill="none"><rect x="3.5" y="4.5" width="17" height="4.5" rx="1" stroke="currentColor" stroke-width="1.8"/><path d="M5 9V18A1.5 1.5 0 0 0 6.5 19.5H17.5A1.5 1.5 0 0 0 19 18V9M9.5 13H14.5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
                    </span>
                </div>
                <span class="mon-track-val" id="stat-stored"><?= e($bundleStats['stored_bundles']) ?></span>
                <div class="mon-track-foot">
                    <span class="mon-track-note">Confirmed storage placements</span>
                    <span class="mon-track-cta">View Bundles <span aria-hidden="true">&rarr;</span></span>
                </div>
            </button>

            <button type="button" class="mon-track-card is-external" data-open-bundles-state="EXTERNAL_DISPATCH">
                <div class="mon-track-top">
                    <span class="mon-track-title">External Dispatches</span>
                    <span class="mon-track-icon" aria-hidden="true">
                        <svg viewBox="0 0 24 24" width="20" height="20" fill="none"><path d="M14 5H19V10M19 5L11 13M10 7H6.5A1.5 1.5 0 0 0 5 8.5V17.5A1.5 1.5 0 0 0 6.5 19H15.5A1.5 1.5 0 0 0 17 17.5V14" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
                    </span>
                </div>
                <span class="mon-track-val" id="stat-external"><?= e($bundleStats['external_dispatches']) ?></span>
                <div class="mon-track-foot">
                    <span class="mon-track-note">Dispatched to external destinations</span>
                    <span class="mon-track-cta">View Bundles <span aria-hidden="true">&rarr;</span></span>
                </div>
            </button>
        </div>
    </section>

    <!-- 4. Global Case Search -->
    <section class="mon-panel" aria-labelledby="mon-search-heading">
        <div class="mon-panel-head">
            <div>
                <h2 class="mon-panel-title" id="mon-search-heading">Locate a Case Bundle</h2>
                <p class="mon-panel-sub">Search directly across all configured courts without pre-selecting a court.</p>
            </div>
        </div>
        <div class="mon-panel-body">
            <form class="mon-search-form" id="mon-global-search-form" autocomplete="off">
                <div class="mon-input-icon-wrap mon-search-grow">
                    <svg class="mon-input-ico" viewBox="0 0 24 24" width="18" height="18" fill="none" aria-hidden="true">
                        <circle cx="11" cy="11" r="6.5" stroke="currentColor" stroke-width="1.9"/>
                        <path d="M16 16L20.5 20.5" stroke="currentColor" stroke-width="1.9" stroke-linecap="round"/>
                    </svg>
                    <input
                        type="search"
                        id="mon-global-search-input"
                        class="mon-search-input has-ico"
                        placeholder="Temporary case no., permanent case no. or bundle ref."
                        aria-label="Temporary case number, permanent case number or bundle reference"
                    >
                </div>
                <div class="mon-search-btns">
                    <button type="submit" class="mon-btn mon-btn-primary mon-btn-lg">Search</button>
                    <button type="button" class="mon-btn mon-btn-lg" id="mon-global-search-clear">Clear</button>
                </div>
            </form>
            <div id="mon-global-search-results" class="mon-search-results" hidden></div>
        </div>
    </section>

    <!-- 5. District Common Filing Section (single independent component) -->
    <?php if ($commonFiling !== null): ?>
        <section class="mon-panel mon-cf-panel" aria-labelledby="mon-cf-heading" data-cf-section-id="<?= e($commonFiling['section_id']) ?>">
            <div class="mon-panel-body mon-cf-strip">
                <div class="mon-cf-info">
                    <p class="mon-eyebrow">District-Level Central Registry</p>
                    <h2 class="mon-panel-title" id="mon-cf-heading"><?= e($commonFiling['section_name']) ?></h2>
                    <p class="mon-panel-sub">Single district-wide filing unit serving all configured courts.</p>
                </div>
                <div class="mon-cf-metrics">
                    <div class="mon-cf-metric">
                        <span>Work Tables</span>
                        <strong id="cf-tables"><?= e($commonFiling['table_count']) ?></strong>
                    </div>
                    <div class="mon-cf-metric">
                        <span>Physical Bundles</span>
                        <strong id="cf-bundles"><?= e($commonFiling['bundle_count']) ?></strong>
                    </div>
                    <div class="mon-cf-metric">
                        <span>Separate Documents</span>
                        <strong id="cf-docs"><?= e($commonFiling['separate_doc_count']) ?></strong>
                    </div>
                </div>
                <div class="mon-toolbar mon-cf-actions">
                    <button type="button" class="mon-btn mon-btn-sm mon-btn-primary" data-open-section-bundles="<?= e($commonFiling['section_id']) ?>" data-label="District Common Filing">View Bundles</button>
                    <button type="button" class="mon-btn mon-btn-sm" data-open-section-docs="<?= e($commonFiling['section_id']) ?>" data-label="District Common Filing">View Documents</button>
                    <button type="button" class="mon-btn mon-btn-sm" data-open-section-tables="<?= e($commonFiling['section_id']) ?>" data-label="District Common Filing">View Work Tables</button>
                </div>
            </div>
        </section>
    <?php endif; ?>

    <!-- 6. Court & Section Bundle Tracker (Primary Component) -->
    <section class="mon-panel" aria-labelledby="mon-tracker-heading">
        <div class="mon-panel-head mon-tracker-head">
            <div>
                <h2 class="mon-panel-title" id="mon-tracker-heading">Court &amp; Section Bundle Tracker</h2>
                <p class="mon-panel-sub">Expand any court to inspect section-wise and physical work table custody.</p>
            </div>
            <div class="mon-toolbar mon-tracker-toolbar">
                <div class="mon-input-icon-wrap mon-court-search-wrap">
                    <svg class="mon-input-ico" viewBox="0 0 24 24" width="16" height="16" fill="none" aria-hidden="true">
                        <circle cx="11" cy="11" r="6.5" stroke="currentColor" stroke-width="1.9"/>
                        <path d="M16 16L20.5 20.5" stroke="currentColor" stroke-width="1.9" stroke-linecap="round"/>
                    </svg>
                    <input type="search" id="mon-court-search" class="mon-filter-input has-ico" placeholder="Search court name or code" aria-label="Search court name or code">
                </div>
                <select id="mon-court-status" class="mon-filter-select" aria-label="Filter courts by status">
                    <option value="all">All Status</option>
                    <option value="active">Active Only</option>
                    <option value="inactive">Inactive Only</option>
                </select>
                <div class="mon-export-wrap">
                    <button type="button" class="mon-btn mon-btn-sm" id="mon-district-export-btn" aria-expanded="false">
                        <svg viewBox="0 0 24 24" width="15" height="15" fill="none" aria-hidden="true"><path d="M12 4V14.5M8 11L12 15L16 11M4.5 18.5H19.5" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"/></svg>
                        <span>Download Report</span>
                        <span aria-hidden="true">&#9662;</span>
                    </button>
                    <div class="mon-export-menu" id="mon-district-export-menu" hidden>
                        <a class="mon-export-item" id="mon-export-district-xlsx" href="/admin/reports/monitoring_export.php?type=district_summary&amp;format=xlsx">Excel (.xlsx)</a>
                        <a class="mon-export-item" id="mon-export-district-pdf" href="/admin/reports/monitoring_export.php?type=district_summary&amp;format=pdf">PDF (.pdf)</a>
                    </div>
                </div>
            </div>
        </div>
        <div class="mon-panel-body">
            <div class="mon-table-wrap mon-desktop-only">
                <table class="mon-table" id="mon-courts-table">
                    <thead>
                        <tr>
                            <th>Court Name &amp; Code</th>
                            <th>Sections</th>
                            <th>Work Tables</th>
                            <th>Total Cases</th>
                            <th>Bundles in Custody</th>
                            <th>Separate Documents</th>
                            <th>Status</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody id="mon-courts-tbody">
                        <?php if (count($courts) === 0): ?>
                            <tr><td colspan="8" class="mon-empty">No configured courts match the current filter.</td></tr>
                        <?php else: ?>
                            <?php foreach ($courts as $c): ?>
                                <tr class="mon-court-row" data-court-row="<?= e($c['court_id']) ?>">
                                    <td>
                                        <div class="mon-court-cell">
                                            <span class="mon-level-ico" aria-hidden="true">
                                                <svg viewBox="0 0 24 24" width="16" height="16" fill="none"><path d="M3 10L12 4L21 10H3ZM5 10V18M9.5 10V18M14.5 10V18M19 10V18M3 19.5H21" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
                                            </span>
                                            <div>
                                                <strong class="mon-court-name"><?= e($c['court_name']) ?></strong>
                                                <div class="mon-muted-mono"><?= e($c['court_code']) ?> &middot; <?= e($c['assigned_staff']) ?> assigned staff</div>
                                            </div>
                                        </div>
                                    </td>
                                    <td><span class="mon-num-pill"><?= e($c['section_count']) ?></span></td>
                                    <td><span class="mon-num-pill"><?= e($c['table_count']) ?></span></td>
                                    <td><strong><?= e($c['total_cases']) ?></strong></td>
                                    <td>
                                        <button type="button" class="mon-link-count" data-open-court-bundles="<?= e($c['court_id']) ?>" data-label="<?= e($c['court_name']) ?>">
                                            <?= e($c['bundles_in_custody']) ?>
                                        </button>
                                    </td>
                                    <td>
                                        <button type="button" class="mon-link-count" data-open-court-docs="<?= e($c['court_id']) ?>" data-label="<?= e($c['court_name']) ?>">
                                            <?= e($c['separate_documents']) ?>
                                        </button>
                                    </td>
                                    <td>
                                        <span class="mon-badge <?= $c['is_active'] ? 'mon-badge-active' : 'mon-badge-inactive' ?>">
                                            <?= $c['is_active'] ? 'Active' : 'Inactive' ?>
                                        </span>
                                    </td>
                                    <td>
                                        <button type="button" class="mon-btn mon-btn-sm" data-toggle-court="<?= e($c['court_id']) ?>" aria-expanded="false">View Sections</button>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <div class="mon-mobile-cards" id="mon-courts-mobile"></div>
        </div>
    </section>

    <!-- 7. Quick Actions & Account Status Summary -->
    <div class="mon-bottom-grid">
        <section class="mon-panel" aria-label="Quick Actions">
            <div class="mon-panel-head">
                <h2 class="mon-panel-title">Quick Actions</h2>
            </div>
            <div class="mon-panel-body">
                <div class="mon-qa-grid">
                    <a class="mon-qa-tile" href="/admin/courts/index.php">
                        <span class="mon-qa-ico ico-gold" aria-hidden="true">
                            <svg viewBox="0 0 24 24" width="20" height="20" fill="none"><path d="M3 10L12 4L21 10H3ZM5 10V18M9.5 10V18M14.5 10V18M19 10V18M3 19.5H14M18.5 15V21M15.5 18H21.5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
                        </span>
                        <span class="mon-qa-label">Add Court</span>
                    </a>
                    <a class="mon-qa-tile" href="/admin/sections/index.php">
                        <span class="mon-qa-ico ico-blue" aria-hidden="true">
                            <svg viewBox="0 0 24 24" width="20" height="20" fill="none"><path d="M4 20V5.5A1.5 1.5 0 0 1 5.5 4H13.5A1.5 1.5 0 0 1 15 5.5V20M3 20H15M8 8H11M8 12H11M18.5 11V17M15.5 14H21.5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
                        </span>
                        <span class="mon-qa-label">Add Section</span>
                    </a>
                    <a class="mon-qa-tile" href="/admin/tables/index.php">
                        <span class="mon-qa-ico ico-slate" aria-hidden="true">
                            <svg viewBox="0 0 24 24" width="20" height="20" fill="none"><rect x="3.5" y="4.5" width="14" height="14" rx="2" stroke="currentColor" stroke-width="1.8"/><path d="M3.5 9.5H17.5M9.5 9.5V18.5M19 14.5V20.5M16 17.5H22" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
                        </span>
                        <span class="mon-qa-label">Add Work Table</span>
                    </a>
                    <a class="mon-qa-tile" href="/admin/staff/index.php">
                        <span class="mon-qa-ico ico-indigo" aria-hidden="true">
                            <svg viewBox="0 0 24 24" width="20" height="20" fill="none"><circle cx="9.5" cy="8.5" r="3.2" stroke="currentColor" stroke-width="1.8"/><path d="M3.5 19C4.3 15.8 6.7 14 9.5 14C12.3 14 14.7 15.8 15.5 19M18.5 8V14M15.5 11H21.5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
                        </span>
                        <span class="mon-qa-label">Add Staff</span>
                    </a>
                    <a class="mon-qa-tile" href="/admin/users/index.php">
                        <span class="mon-qa-ico ico-navy" aria-hidden="true">
                            <svg viewBox="0 0 24 24" width="20" height="20" fill="none"><circle cx="12" cy="8.5" r="3.5" stroke="currentColor" stroke-width="1.8"/><path d="M5 19.5C5.9 16 8.7 14 12 14C15.3 14 18.1 16 19 19.5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
                        </span>
                        <span class="mon-qa-label">Create User</span>
                    </a>
                    <a class="mon-qa-tile" href="/admin/roles/assignments.php">
                        <span class="mon-qa-ico ico-teal" aria-hidden="true">
                            <svg viewBox="0 0 24 24" width="20" height="20" fill="none"><path d="M12 3.5L19 6.5V11.8C19 16 16 19.3 12 20.5C8 19.3 5 16 5 11.8V6.5L12 3.5Z" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/><path d="M9.3 12L11.2 13.9L14.8 10.2" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
                        </span>
                        <span class="mon-qa-label">Assign Access</span>
                    </a>
                </div>
            </div>
        </section>

        <section class="mon-panel" aria-labelledby="account-summary-title">
            <div class="mon-panel-head">
                <h2 class="mon-panel-title" id="account-summary-title">Account Status Summary</h2>
                <a class="mon-btn mon-btn-sm" href="/admin/users/index.php">User Directory</a>
            </div>
            <div class="mon-panel-body">
                <div class="mon-status-list">
                    <div class="mon-status-row">
                        <span class="mon-badge mon-badge-active">Active</span>
                        <strong><?= e($accountStatusSummary['ACTIVE']) ?></strong>
                    </div>
                    <div class="mon-status-row">
                        <span class="mon-badge mon-badge-amber">Pending Activation</span>
                        <strong><?= e($accountStatusSummary['PENDING_ACTIVATION']) ?></strong>
                    </div>
                    <div class="mon-status-row">
                        <span class="mon-badge mon-badge-amber">Locked</span>
                        <strong><?= e($accountStatusSummary['LOCKED']) ?></strong>
                    </div>
                    <div class="mon-status-row">
                        <span class="mon-badge mon-badge-inactive">Suspended</span>
                        <strong><?= e($accountStatusSummary['SUSPENDED']) ?></strong>
                    </div>
                    <div class="mon-status-row">
                        <span class="mon-badge mon-badge-inactive">Deactivated</span>
                        <strong><?= e($accountStatusSummary['DEACTIVATED']) ?></strong>
                    </div>
                </div>
            </div>
        </section>
    </div>
</div>

<!-- Single Controlled Slide-Over Drawer (Full-Screen on Mobile) -->
<div class="mon-drawer-backdrop" id="mon-drawer-backdrop" hidden>
    <div class="mon-drawer" role="dialog" aria-modal="true" aria-labelledby="mon-drawer-title">
        <div class="mon-drawer-head">
            <div class="mon-drawer-head-left">
                <button type="button" class="mon-btn mon-btn-sm mon-drawer-back" id="mon-drawer-back" hidden>
                    <span aria-hidden="true">&larr;</span>
                    <span id="mon-drawer-back-label">Back to Bundle List</span>
                </button>
                <div class="mon-drawer-title-wrap">
                    <div class="mon-drawer-title-row">
                        <h2 class="mon-drawer-title" id="mon-drawer-title">Details</h2>
                        <span class="mon-badge mon-badge-readonly" id="mon-drawer-readonly" hidden>Read-Only</span>
                    </div>
                    <p class="mon-drawer-context" id="mon-drawer-context"></p>
                </div>
            </div>
            <button type="button" class="mon-drawer-close" id="mon-drawer-close" aria-label="Close panel">&times;</button>
        </div>
        <div class="mon-drawer-toolbar" id="mon-drawer-toolbar" hidden></div>
        <div class="mon-drawer-body" id="mon-drawer-body"></div>
        <div class="mon-drawer-foot" id="mon-drawer-foot" hidden></div>
    </div>
</div>

<script src="/assets/js/admin-monitoring.js?v=3.1" defer></script>
<?php
AdminLayout::end();

<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Super Admin Incoming Files Monitoring View (UI Phase 12)
 * Included only when $authUser['is_super_admin'] is true from /movement/incoming.php.
 * Strictly read-only monitoring: never alters operational receipt workflows.
 */

if (!isset($pdo, $authUser) || empty($authUser['is_super_admin'])) {
    http_response_code(403);
    exit('Access denied.');
}

require_once dirname(__DIR__) . '/includes/services/OrganisationService.php';
require_once dirname(__DIR__) . '/includes/services/IncomingMonitoringService.php';

$stats = IncomingMonitoringService::getStats($pdo);
$breakdown = IncomingMonitoringService::getCourtSectionBreakdown($pdo);
$updatedAt = IncomingMonitoringService::nowIstLabel();

$courts = OrganisationService::listCourts($pdo);
$sections = OrganisationService::listSections($pdo, null, '', '', false);
$tables = OrganisationService::listTables($pdo, null, null, '', '');

$sectionsJson = [];
foreach ($sections as $sc) {
    $sectionsJson[] = [
        'section_id'   => (int) $sc['section_id'],
        'court_id'     => $sc['court_id'] !== null ? (int) $sc['court_id'] : null,
        'scope_level'  => (string) $sc['scope_level'],
        'section_name' => (string) $sc['section_name'],
    ];
}
$tablesJson = [];
foreach ($tables as $tb) {
    $tablesJson[] = [
        'table_id'   => (int) $tb['table_id'],
        'section_id' => (int) $tb['section_id'],
        'table_name' => (string) $tb['table_name'],
    ];
}

AdminLayout::begin('Incoming Files', 'mv_incoming', $authUser, [
    ['label' => 'Incoming Files', 'href' => null],
]);
?>
<link rel="stylesheet" href="/assets/css/admin-incoming.css?v=12.0">

<div class="inc-root"
     id="inc-app"
     data-api-url="/admin/api/incoming.php"
     data-export-url="/admin/reports/incoming_export.php"
     data-sections-json="<?= e(json_encode($sectionsJson, JSON_UNESCAPED_UNICODE)) ?>"
     data-tables-json="<?= e(json_encode($tablesJson, JSON_UNESCAPED_UNICODE)) ?>">

    <!-- Page Header -->
    <div class="inc-head">
        <div>
            <p class="inc-eyebrow">Monitoring &amp; Storage</p>
            <h1 class="inc-title">Incoming Files</h1>
            <p class="inc-subtitle">Monitor physical case bundles and individual documents awaiting receipt across all courts and sections.</p>
        </div>
        <div class="inc-head-actions">
            <span class="inc-updated" id="inc-updated-at">Updated: <?= e($updatedAt) ?></span>
            <button type="button" class="inc-btn" id="inc-refresh-btn">Refresh</button>
            <div class="inc-export-wrap">
                <button type="button" class="inc-btn inc-btn-primary" id="inc-export-toggle" aria-expanded="false">Download Report &#9662;</button>
                <div class="inc-export-menu" id="inc-export-menu" hidden>
                    <a class="inc-export-item" id="inc-export-xlsx" href="/admin/reports/incoming_export.php?format=xlsx">Excel (.xlsx)</a>
                    <a class="inc-export-item" id="inc-export-pdf" href="/admin/reports/incoming_export.php?format=pdf">PDF (.pdf)</a>
                </div>
            </div>
        </div>
    </div>

    <!-- 5 Interactive Summary Cards -->
    <section aria-label="Pending receipt summary">
        <div class="inc-stat-grid">
            <button type="button" class="inc-stat is-selected" data-card-filter="all">
                <span class="inc-stat-label">Total Pending Receipts</span>
                <span class="inc-stat-val" id="inc-stat-total"><?= e($stats['total_pending']) ?></span>
                <span class="inc-stat-note">Awaiting internal receipt</span>
            </button>
            <button type="button" class="inc-stat is-blue" data-card-filter="bundle">
                <span class="inc-stat-label">Case Bundles</span>
                <span class="inc-stat-val" id="inc-stat-bundles"><?= e($stats['case_bundles']) ?></span>
                <span class="inc-stat-note">Physical bundles in transit</span>
            </button>
            <button type="button" class="inc-stat is-teal" data-card-filter="doc">
                <span class="inc-stat-label">Individual Documents</span>
                <span class="inc-stat-val" id="inc-stat-docs"><?= e($stats['individual_documents']) ?></span>
                <span class="inc-stat-note">Separate docs in transit</span>
            </button>
            <button type="button" class="inc-stat is-amber" data-card-filter="over_24">
                <span class="inc-stat-label">Pending Over 24 Hours</span>
                <span class="inc-stat-val" id="inc-stat-24"><?= e($stats['over_24h']) ?></span>
                <span class="inc-stat-note">Cumulative monitoring</span>
            </button>
            <button type="button" class="inc-stat is-red" data-card-filter="over_48">
                <span class="inc-stat-label">Pending Over 48 Hours</span>
                <span class="inc-stat-val" id="inc-stat-48"><?= e($stats['over_48h']) ?></span>
                <span class="inc-stat-note">Subset of over 24 hours</span>
            </button>
        </div>
    </section>

    <!-- Collapsible Court-wise Pending Overview -->
    <section class="inc-panel" aria-labelledby="inc-bk-title">
        <button type="button" class="inc-collapse-head" id="inc-bk-toggle" aria-expanded="<?= count($breakdown) > 0 ? 'true' : 'false' ?>" aria-controls="inc-bk-body">
            <div>
                <h2 class="inc-panel-title" id="inc-bk-title">Court-wise Pending Receipts</h2>
                <p class="inc-panel-sub">Review incoming bundles and documents by destination court and section.</p>
            </div>
            <span class="inc-chev" id="inc-bk-chev"><?= count($breakdown) > 0 ? '&#9650;' : '&#9660;' ?></span>
        </button>
        <div id="inc-bk-body" <?= count($breakdown) === 0 ? 'hidden' : '' ?>>
            <?php if (count($breakdown) === 0): ?>
                <div class="inc-empty-sm">No courts have pending incoming receipts right now.</div>
            <?php else: ?>
                <div class="inc-table-wrap">
                    <table class="inc-table">
                        <thead><tr><th>Destination Court</th><th class="num">Bundles</th><th class="num">Documents</th><th class="num">Total</th><th class="num">Over 24h</th><th class="num">Over 48h</th><th class="actions-col">Action</th></tr></thead>
                        <tbody>
                            <?php foreach ($breakdown as $bk): ?>
                                <tr>
                                    <td><strong><?= e($bk['court_name']) ?></strong></td>
                                    <td class="num"><?= e($bk['bundles']) ?></td>
                                    <td class="num"><?= e($bk['docs']) ?></td>
                                    <td class="num"><strong><?= e($bk['total_pending']) ?></strong></td>
                                    <td class="num"><?= e($bk['over_24h']) ?></td>
                                    <td class="num"><?= e($bk['over_48h']) ?></td>
                                    <td class="actions-col">
                                        <button type="button" class="inc-act-btn" data-expand-court="<?= e($bk['court_filter']) ?>">View Sections</button>
                                    </td>
                                </tr>
                                <tr class="inc-sec-row" data-court-secs="<?= e($bk['court_filter']) ?>" hidden>
                                    <td colspan="7" style="background:#F8FAFC;padding:10px 18px;">
                                        <table class="inc-sub-table">
                                            <thead><tr><th>Section</th><th class="num">Bundles</th><th class="num">Documents</th><th class="num">Total</th><th class="num">Over 24h</th><th class="num">Over 48h</th><th class="actions-col">Action</th></tr></thead>
                                            <tbody>
                                                <?php foreach ($bk['sections'] as $sec): ?>
                                                    <tr>
                                                        <td><?= e($sec['section_name']) ?></td>
                                                        <td class="num"><?= e($sec['bundles']) ?></td>
                                                        <td class="num"><?= e($sec['docs']) ?></td>
                                                        <td class="num"><?= e($sec['total_pending']) ?></td>
                                                        <td class="num"><?= e($sec['over_24h']) ?></td>
                                                        <td class="num"><?= e($sec['over_48h']) ?></td>
                                                        <td class="actions-col">
                                                            <button type="button" class="inc-act-btn" data-filter-dest-court="<?= e($bk['court_filter']) ?>" data-filter-dest-sec="<?= e($sec['section_id']) ?>">View Files</button>
                                                        </td>
                                                    </tr>
                                                <?php endforeach; ?>
                                            </tbody>
                                        </table>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </section>

    <!-- Pending Incoming Directory -->
    <section class="inc-panel" id="inc-dir-panel" aria-label="Pending incoming directory">
        <div class="inc-tabs" role="tablist">
            <button type="button" role="tab" class="inc-tab is-active" data-itype="">All Incoming <span class="inc-tab-cnt" id="inc-cnt-all"><?= e($stats['total_pending']) ?></span></button>
            <button type="button" role="tab" class="inc-tab" data-itype="CASE_BUNDLE">Case Bundles <span class="inc-tab-cnt" id="inc-cnt-bundles"><?= e($stats['case_bundles']) ?></span></button>
            <button type="button" role="tab" class="inc-tab" data-itype="DOCUMENT">Individual Documents <span class="inc-tab-cnt" id="inc-cnt-docs"><?= e($stats['individual_documents']) ?></span></button>
        </div>

        <form class="inc-toolbar" id="inc-filter-form">
            <div class="inc-toolbar-primary">
                <input class="inc-input inc-search" type="search" id="inc-search" placeholder="Search temporary or permanent case number, bundle reference or document">
                <button type="button" class="inc-btn" id="inc-more-btn" aria-expanded="false">More Filters</button>
                <button type="submit" class="inc-btn inc-btn-primary">Apply</button>
                <button type="button" class="inc-btn" id="inc-reset-btn">Reset</button>
            </div>
            <div class="inc-toolbar-extra" id="inc-extra-filters">
                <select class="inc-select" id="inc-src-court" aria-label="Source court">
                    <option value="">All Source Courts</option>
                    <?php foreach ($courts as $c): ?><option value="<?= e($c['court_id']) ?>"><?= e($c['court_name']) ?></option><?php endforeach; ?>
                </select>
                <select class="inc-select" id="inc-dest-court" aria-label="Destination court">
                    <option value="">All Destination Courts</option>
                    <option value="COMMON_FILING">District Common Filing</option>
                    <?php foreach ($courts as $c): ?><option value="<?= e($c['court_id']) ?>"><?= e($c['court_name']) ?></option><?php endforeach; ?>
                </select>
                <select class="inc-select" id="inc-dest-sec" aria-label="Destination section" disabled>
                    <option value="">All Destination Sections</option>
                </select>
                <select class="inc-select" id="inc-dest-tbl" aria-label="Destination work table" disabled>
                    <option value="">All Work Tables</option>
                </select>
                <input class="inc-input" type="date" id="inc-date-from" aria-label="Dispatch date from">
                <input class="inc-input" type="date" id="inc-date-to" aria-label="Dispatch date to">
                <select class="inc-select" id="inc-duration" aria-label="Pending duration">
                    <option value="">All Durations</option>
                    <option value="under_24">Less than 24 hours</option>
                    <option value="24_48">24 to 48 hours</option>
                    <option value="over_24">Over 24 hours</option>
                    <option value="over_48">More than 48 hours</option>
                </select>
                <select class="inc-select" id="inc-sort" aria-label="Sort order">
                    <option value="oldest">Oldest Pending First</option>
                    <option value="newest">Newest Pending First</option>
                </select>
            </div>
        </form>

        <div id="inc-list-body">
            <div class="inc-empty-sm">Loading pending incoming files...</div>
        </div>
    </section>
</div>

<!-- Read-Only 4-Tab Incoming File Details Drawer -->
<div class="inc-backdrop" id="inc-detail-backdrop" hidden>
    <div class="inc-drawer" role="dialog" aria-modal="true" aria-labelledby="inc-detail-title">
        <div class="inc-drawer-head">
            <div>
                <h2 class="inc-drawer-title" id="inc-detail-title">Incoming File Details</h2>
                <p class="inc-drawer-sub">Read-only monitoring view — awaiting destination QR scan</p>
            </div>
            <button type="button" class="inc-close" id="inc-detail-close" aria-label="Close">&times;</button>
        </div>
        <div class="inc-drawer-body" id="inc-detail-body"></div>
        <div class="inc-drawer-foot">
            <button type="button" class="inc-btn" id="inc-detail-close-btn">Close</button>
        </div>
    </div>
</div>

<script src="/assets/js/admin-incoming.js?v=12.0" defer></script>
<?php
AdminLayout::end();

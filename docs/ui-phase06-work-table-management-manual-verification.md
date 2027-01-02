# UI Phase 06 — Physical Work Table Management Manual Verification Checklist

**Target URL:** `/admin/tables/index.php`  
**Role Required:** `SUPER_ADMIN`  
**Read-Only JSON API:** `/admin/api/tables.php`

---

## 1. Access Control & Header
- [ ] Unauthenticated access redirects to `/login.php`.
- [ ] Non-Super Admin access is denied (`403`).
- [ ] Breadcrumb shows `Super Admin / Physical Work Tables`.
- [ ] Eyebrow shows `ORGANISATION MANAGEMENT`.
- [ ] Heading shows `Physical Work Table Management`.
- [ ] Primary action `+ Add Work Table` aligns right on desktop and stacks cleanly on mobile.
- [ ] `Common Filing` button navigates to `/admin/common-filing/index.php`.

## 2. Statistics Cards
- [ ] `Total Work Tables` = `Active Tables` + `Inactive Tables`.
- [ ] `Unassigned Tables` counts only **active** tables with zero active eligible table-level staff assignments (direct section-level staff excluded).
- [ ] Clicking each stat card applies the corresponding status/assignment filter while preserving selected Court and Section.
- [ ] Direct section custody and district Common Filing tables are excluded from all counts.

## 3. Dependent Court & Section Filters
- [ ] Selecting a Court filters Section dropdown to only sections belonging to that court and resets any incompatible section.
- [ ] When `All Courts` is selected, Section dropdown displays `Section Name — Court Name`.
- [ ] Invalid `court_id` + `section_id` query parameters reset the section with a warning notice.
- [ ] Search filters by table name or code (case-insensitive, partial match, whitespace trimmed).
- [ ] Combined filters (Court, Section, Search, Status, Assignment, Sort) and `Reset Filters` work together.
- [ ] On mobile (`<= 860px`), extra filters collapse behind `Filters` toggle showing the active count badge.

## 4. Directory (Desktop & Mobile)
- [ ] Desktop displays 8 columns: Work Table, Court, Section, Assigned Staff, Physical Bundles, Separate Documents, Status, Actions.
- [ ] Zero staff shows subtle `Unassigned` badge.
- [ ] Zero bundles / documents display non-interactive `0`.
- [ ] Non-zero bundles / documents open the Details drawer directly on the `Bundles` / `Documents` tab.
- [ ] Mobile (`<= 860px`) renders structured work table cards with hierarchy, metrics, and actions — no horizontal page scroll.
- [ ] Pagination supports `10`, `25`, `50`, `100` rows per page and preserves all filters.

## 5. Add & Edit Work Table Drawers
- [ ] Add drawer preselects eligible filtered Court & Section when opened.
- [ ] Section dropdown stays disabled until a Court is selected.
- [ ] If a court has no active sections, shows `No active sections are available for this court.`
- [ ] Selecting Court & Section auto-suggests `Table 01` / `SECTION-CODE-T01` (fills numbering gaps).
- [ ] `Regenerate Code` refreshes suggestions; manual edits are preserved on section change.
- [ ] Duplicate code inside the same section is rejected with clear error; drawer stays open with entered values.
- [ ] Edit drawer shows Court & Section as read-only and updates only Name & Code.
- [ ] Closing a dirty form opens `Discard unsaved changes?` confirmation dialog.

## 6. Work Table Details Drawer
- [ ] Compact navy identity panel shows Name, Code, `Court → Section`, and Status badge.
- [ ] 3 compact stat cards (`Assigned Staff`, `Physical Bundles`, `Separate Documents`) match directory counts and tab badges.
- [ ] `Overview` tab displays Name, Code, Court Name/Code, Section Name/Code/Type, Status, Created/Updated dates in IST.
- [ ] `Assigned Staff` tab lists only active direct table-level staff (no passwords/PINs/tokens) and links to `Manage Assignments`.
- [ ] `Bundles` tab supports search, pagination, and `View Details` (with movement timeline and `Back to Bundle List`).
- [ ] `Documents` tab supports search, pagination, and `View History` (with `Back to Document List`).

## 7. Activation & Deactivation
- [ ] Deactivating opens accessible confirmation dialog showing Name, Court, Section, and warnings for active staff/bundles/documents.
- [ ] Deactivation is blocked if active table-level user assignments exist.
- [ ] Activating checks parent court & section are active (no erroneous `MAX_COURTS` check).
- [ ] All changes write audit logs in `audit_logs`.

## 8. Responsive Viewports
- [ ] Verified at `320px`, `360px`, `375px`, `390px`, `412px`, `430px`, `480px`, `768px`, `820px`, `1024px`, `1280px`, `1366px`, `1440px`, `1920px`.
- [ ] No clipped text, overlapping controls, or horizontal overflow.
- [ ] Mobile drawers open full-screen with sticky action footer and >=16px input font size.

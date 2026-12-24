# UI Phase 05 — Section Management Manual Verification Checklist

**Target page:** `/admin/sections/index.php` (Super Admin only)

> Note: Automated headless Chrome screenshot verification is unavailable in this environment (`DevToolsActivePort` missing). Complete the visual checks below in desktop and mobile browsers.

## 1. Header & Statistics Cards
- [ ] Breadcrumb reads `Super Admin / Section Management`.
- [ ] Eyebrow `ORGANISATION MANAGEMENT`, heading `Section Management`, `Common Filing` shortcut, and `+ Add Section` button align cleanly.
- [ ] 4 cards show live PostgreSQL counts (`Total Sections`, `Active Sections`, `Inactive Sections`, `Physical Work Tables`), excluding district Common Filing.
- [ ] Selecting a specific court updates all 4 cards; clicking `Active`/`Inactive` filters directory while preserving selected court.

## 2. Court Selection, Filters, Sort & Pagination
- [ ] Court selector lists configured courts (`Court Name (CODE)`) and defaults to `All Courts`.
- [ ] Search (`Search section name or code`), Section Type, Status, and Sort work together.
- [ ] `Reset Filters` clears all filters cleanly.
- [ ] Page size (`10`, `25`, `50`, `100`) and pagination links preserve filters.
- [ ] Distinct empty states display for: **No sections configured**, **No sections configured for this court**, and **No matching sections found**.

## 3. Add & Edit Section Drawers
- [ ] Selecting a Court & Section Type in **Add Section** automatically suggests standard Section Name and unique Section Code (e.g. `SLM-FMY-001-BC-01`).
- [ ] **Regenerate Code** refreshes suggestion; manually edited values are never overwritten.
- [ ] Common Filing is NOT offered as a court-specific section type; Steno remains unified (no divisions).
- [ ] **Edit Section** displays Court and Section Type as **read-only** and preserves unsaved-changes discard confirmation.

## 4. Section Details Drawer, Tabs & Drill-Down
- [ ] Navy identity panel + 4 compact stat cards + 3 tabs (`Overview`, `Work Tables`, `Assigned Staff`).
- [ ] **Work Tables** shows direct section custody separately as `Section Custody — No Work Table` when applicable.
- [ ] **Assigned Staff** omits passwords, PINs, and QR credentials.
- [ ] Clicking non-zero Bundle or Separate Document counts (in directory or details) opens the read-only list and drills into Bundle Details with working Back navigation (`Escape` steps back before closing).

## 5. Activation / Deactivation Dialog
- [ ] Accessible `alertdialog` displays section name, code, court, and dependency preview (active tables, assignments, bundles).
- [ ] Server-side dependency checks block deactivation if active work tables or assignments remain.

## 6. Responsive Matrix
- [ ] Verify desktop table on `1024px`–`1920px`.
- [ ] Verify mobile section cards and full-screen drawers on `320px`, `360px`, `375px`, `390px`, `412px`, `430px`, `480px`, `768px`, `820px`.
- [ ] Confirm inputs are `>=16px` font and touch targets `>=44px` on mobile, with zero horizontal overflow or console errors.

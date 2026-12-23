# UI Phase 04 — Court Management Manual Verification Checklist

**Target page:** `/admin/courts/index.php` (Super Admin only)

> Note: Automated headless Chrome screenshot verification is unavailable in this environment (`DevToolsActivePort` missing). Complete the visual checks below in desktop and mobile browsers.

## 1. Header & Statistics Cards
- [ ] Breadcrumb reads `Super Admin / Court Management`.
- [ ] Eyebrow `ORGANISATION MANAGEMENT`, heading `Court Management`, and `+ Add Court` button (min 44px height) align cleanly.
- [ ] 4 statistic cards show live PostgreSQL values: `Total Courts (X / 33)`, `Active Courts`, `Inactive Courts`, `Remaining Capacity`.
- [ ] Clicking `Active Courts` / `Inactive Courts` filters directory; clicking `Total Courts` clears status filter.
- [ ] Statistics remain district-wide when search/filter is applied.

## 2. Search, Filter, Sort & Pagination
- [ ] Search placeholder `Search court name or code` is unclipped.
- [ ] Combining Search + Status + Sort (`Court Name A–Z`, `Court Name Z–A`, `Court Code A–Z`, `Display Order`) works smoothly.
- [ ] `Reset Filters` appears when filters are active and restores defaults.
- [ ] Page size selector (`10`, `20`, `33`) and pagination links preserve active filters.
- [ ] Distinct empty states render for **No courts configured** and **No matching courts found**.

## 3. Add / Edit Court Drawer
- [ ] `+ Add Court` opens right-side drawer (desktop ~520px, mobile full-screen).
- [ ] All 4 existing required fields (`Official Court Name`, `Court Code`, `Court Category`, `Display Order`) are editable with clear labels and sticky footer (`Cancel`, `Create Court`).
- [ ] Closing with unsaved edits shows `Discard unsaved changes?` dialog.
- [ ] Server-side validation errors (e.g., duplicate code) reopen the drawer with preserved values and error banner.
- [ ] When 33 active courts exist, `Add Court` is disabled and capacity notice is shown.

## 4. View Court Details Drawer
- [ ] Clicking `View` loads read-only Court Details via `/admin/api/courts.php`.
- [ ] Shows Navy Identity Hero, 6 summary counts (`Total Sections`, `Work Tables`, `Assigned Staff`, `Total Cases`, `Physical Bundles`, `Separate Documents`), Court Information, `View Bundle Tracker` link, and Section-Wise Summary table.
- [ ] District Common Filing Section is excluded from court section counts.
- [ ] Clicking `Edit Court` opens Edit drawer and returning (`Cancel`/`Escape`) returns to Court Details.

## 5. Activation / Deactivation Dialog
- [ ] `More` menu exposes `Deactivate Court` / `Activate Court` with accessible `alertdialog`.
- [ ] Deactivation dialog shows court name, code, and active section/assignment dependency preview.
- [ ] Server blocks deactivation when active sections or assignments exist with a clear error banner.

## 6. Responsive Matrix (Zero Horizontal Overflow)
- [ ] Verify desktop table on `1024px`–`1920px`.
- [ ] Verify mobile court cards and full-screen drawers on `320px`, `360px`, `375px`, `390px`, `412px`, `430px`, `480px`, `768px`, `820px`.
- [ ] Confirm inputs are `>=16px` font and touch targets are `>=44px` on mobile.
- [ ] Confirm zero console errors and zero CSP violations.

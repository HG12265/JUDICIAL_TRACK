# UI Phase 03.1 — Manual Verification Checklist

**Target page:** `/admin/dashboard.php` (Super Admin only)  
**Scope:** Visual refinement, status-specific bundle list drawers, tabbed Bundle Details, vertical movement timeline, state-preserving Back navigation, and responsive mobile layouts.

> Note: Automated Chrome screenshot testing is unavailable in this environment (`DevToolsActivePort` missing). Please verify each visual item below manually in a desktop and mobile browser.

## 1. Header & Refresh
- [ ] Displays `SALEM DISTRICT JUDICIARY · DISTRICT-WIDE MONITORING` and `District Administration Dashboard`.
- [ ] Concise description reads: *"Monitor physical case bundles and documents across all configured courts."*
- [ ] `Last updated` timestamp shows IST format (e.g. `23 Dec 2026, 03:18 PM IST`).
- [ ] Clicking **Refresh** rotates the SVG refresh icon, keeps existing counts visible, and shows **no** amber stale-data banner when authenticated.
- [ ] Heading and Refresh controls stack cleanly on mobile without overlapping.

## 2. Administrative Overview Cards (6)
- [ ] All 6 cards display tinted rounded-square SVG icons (`Total Registered Cases`, `Configured Courts`, `Total Sections`, `Physical Work Tables`, `Staff Members`, `User Accounts`).
- [ ] Grid adapts: 6 columns on large desktop (`>1320px`), 3 columns laptop/tablet, 2 columns mobile (`<=600px`), 1 column ultra-small (`<360px`).
- [ ] Zero clipped titles or numeric values.

## 3. Physical Bundle Tracking Cards (4)
- [ ] Semantic colours preserved: Navy (`In Section Custody`), Blue (`In Transit`), Green (`Stored Bundles`), Amber (`External Dispatches`).
- [ ] Concise descriptions and `View Bundles →` CTA appear cleanly.
- [ ] Keyboard `Tab` + `Enter`/`Space` activates each card with visible focus ring.

## 4. Global Case Search & Common Filing Section
- [ ] Global search input displays search icon, unclipped placeholder (`Temporary case no., permanent case no. or bundle ref.`), and 44px controls.
- [ ] On mobile, input is full-width (`16px` font) with Search & Clear buttons below.
- [ ] District Common Filing Section appears once with subtle gold left border and aligned metrics/buttons.

## 5. Court & Section Tracker
- [ ] Court search input (`Search court name or code`) is wide enough with unclipped placeholder.
- [ ] Expanding a court reveals indented section rows with section icons, work tables, staff, clickable counts, Excel/PDF buttons, and Collapse action.
- [ ] On mobile, court cards replace wide tables with **Bundles / Docs / Sections** buttons.

## 6. Status-Specific Bundle List Drawer
- [ ] Drawer opens at ~82% width (max 1300px) on desktop and full-screen (`100%`, `100dvh`) on mobile/tablet (`<=820px`).
- [ ] **In Section Custody:** shows `#`, `Case Identity` (Perm/Temp/Bundle Ref), `Current Court & Section`, `Work Table` (`Section Custody` when unassigned), `Docs`, `Status`, `Details`.
- [ ] **In Transit:** shows `Source Court & Section`, `Intended Destination`, `Dispatched By / Time`, `Status`, `Details`.
- [ ] **Stored Bundles:** shows `Court & Section`, combined `Storage Location` (`Room / Rack / Shelf / Position`), `Stored Date`, `Details`.
- [ ] **External Dispatches:** shows `Source Court & Section`, `External Destination` (`Other` when NULL), `Dispatched By / Time`, `Status`, `Details`.
- [ ] Mobile drawer renders stacked bundle cards instead of shrunk desktop tables.

## 7. Tabbed Bundle Details & Vertical Movement Timeline
- [ ] Header shows `← Back to Bundle List`, `Bundle Details`, `Read-Only` badge, and `×` Close.
- [ ] Highlighted navy Case Identity card + semantic Current Location card (with pin icon) render accurately for custody, in-transit, stored, and external bundles.
- [ ] 3 accessible tabs (`Overview`, `Documents`, `Movement History`) support click and Left/Right arrow keys.
- [ ] **Overview:** clean 2-column (desktop) / 1-column (mobile) Case Information, Physical Custody, and Storage Information (only when stored).
- [ ] **Documents:** 4 summary cards + human-readable statuses (`Present in Bundle`, `Separately Issued`, `In Transit`, `Pending Reinsertion`).
- [ ] **Movement History:** vertical timeline with Green/Blue/Amber/Grey status dots, newest-first default, `Order: Newest First` / `Oldest First` toggle, inter-court badge, and remarks when present.

## 8. Back Navigation & State Preservation
- [ ] `Bundle List → Bundle Details → Back to Bundle List` restores exact filter, search, status, pagination, page size, and scroll position.
- [ ] Pressing `Escape` goes back from details to the list; pressing `Escape` again closes the drawer and returns focus.
- [ ] Opening details directly from Global Search returns cleanly to search results when closed.

## 9. Quick Actions & Account Status Summary
- [ ] Quick Actions displays a compact 3×2 icon tile grid on desktop (2×3 on mobile).
- [ ] Account Status Summary shows human-readable labels (`Active`, `Pending Activation`, `Locked`, `Suspended`, `Deactivated`) with aligned counts.

## 10. Responsive Matrix (Zero Horizontal Overflow)
- [ ] 320px, 360px, 375px, 390px, 412px, 430px, 480px
- [ ] 768px, 820px, 1024px, 1280px, 1366px, 1440px, 1920px
- [ ] Confirm browser console shows zero errors and zero CSP violations.

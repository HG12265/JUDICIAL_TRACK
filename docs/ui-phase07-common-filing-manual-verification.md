# UI Phase 07 — Common Filing Administration Manual Verification Checklist

**Target URL:** `/admin/common-filing/index.php`  
**Role Required:** `SUPER_ADMIN`  
**Read-Only JSON API:** `/admin/api/common_filing.php`  
**Report Exporter:** `/admin/reports/common_filing_export.php`

---

## 1. Header & Identity Panel
- [ ] Unauthenticated requests redirect to `/login.php`; non-Super Admin requests receive `403`.
- [ ] Breadcrumb displays `Super Admin / Common Filing Administration`.
- [ ] Eyebrow displays `ORGANISATION MANAGEMENT`.
- [ ] Heading displays `Common Filing Administration`.
- [ ] Primary actions: `+ Add Work Table` (outlined) and `+ Assign Staff` (navy primary).
- [ ] Compact navy identity panel shows actual DB name, `DIST-COMMON-FILING`, District-Level scope, and Active/Inactive status badge.
- [ ] No permanently visible creation or assignment forms on the page.

## 2. Six Interactive Statistic Cards
- [ ] `Assigned Staff` opens `Assigned Staff` tab and matches distinct active eligible staff.
- [ ] `Work Tables` opens `Work Tables` tab and shows actual configured CF desks (direct custody excluded).
- [ ] `Registered Cases` opens `Registered Cases` tab (cumulative distinct cases, including after transfers).
- [ ] `Bundles in Custody` opens `In Custody` tab (excludes in-transit and external dispatches).
- [ ] `In Transit` opens `Dispatch History` filtered to `in_transit`.
- [ ] `Received by Sealing` opens `Dispatch History` filtered to `initial_sealing` (cumulative distinct initial handoffs).

## 3. Five Functional Tabs
- [ ] Default active tab is `Assigned Staff` with search, work table / Section-Wide filter, pagination, Revoke confirmation dialog, and Manage link.
- [ ] `Work Tables` tab shows direct custody banner (when non-zero), search, status & assignment filters, View/Edit/Activate/Deactivate.
- [ ] `Registered Cases` tab is read-only, shows `Not Assigned` when permanent number is NULL, supports date range, original/current court filters, and `Download Report` (`.xlsx` / `.pdf`).
- [ ] `In Custody` tab is read-only, matches stat card count, supports destination court & work table filters, and exports `.xlsx` / `.pdf`.
- [ ] `Dispatch History` tab supports `All Dispatches`, `In Transit`, `Received`, `External Dispatches`, `Initial Sealing Receipts`, date range, and exports `.xlsx` / `.pdf`. External `OTHER` dispatches display `other_destination_text` or `Other`.

## 4. Drawers & Server-Side Protections
- [ ] `Add Filing Work Table` drawer auto-suggests `Filing Counter 01` / `CF-DESK-01` (fills numbering gaps) with `Regenerate Code`.
- [ ] `Assign Common Filing Staff` drawer searches unassigned active accounts by name, employee code, or username, lists only active CF work tables (default `Section-Wide Common Filing`), and rejects court-specific table IDs server-side.
- [ ] Work Table Details & Bundle Details drawers are read-only with Escape key handling and Back navigation.
- [ ] No passwords, PINs, QR tokens, or secrets appear in UI, API, or exported reports.

## 5. Responsive Viewports
- [ ] Verified across `320px`–`1920px` with no horizontal page overflow.
- [ ] Mobile renders readable cards instead of compressed tables, full-screen drawers, >=16px inputs, and >=44px touch targets.

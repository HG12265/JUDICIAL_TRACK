# UI Phase 08 — Staff Management Manual Verification Checklist

**Target URL:** `/admin/staff/index.php`  
**Role Required:** `SUPER_ADMIN`  
**Read-Only JSON API:** `/admin/api/staff.php`

---

## 1. Header & Access Control
- [ ] Unauthenticated requests redirect to `/login.php`; non-Super Admin receives `403`.
- [ ] Breadcrumb shows `Super Admin / Staff Management`.
- [ ] Eyebrow shows `USER MANAGEMENT`.
- [ ] Heading shows `Staff Management`.
- [ ] Actions: `Manage User Accounts` (`/admin/users/index.php`) and `+ Add Staff`.
- [ ] Permanent Register Staff Member form is removed; registration opens in right-side drawer.

## 2. Five Interactive Statistic Cards
- [ ] `Total Staff` = `Active Staff` + `Inactive Staff`.
- [ ] `Without User Account` filters to active staff without a linked user account.
- [ ] `Awaiting Assignment` filters to active staff with an eligible user account and no active assignment.
- [ ] Clicking each card applies the matching filter.

## 3. Directory & Filters
- [ ] Desktop displays 6 columns: Staff Member (initials avatar + name + employee code), Designation, User Account, Current Assignment (role + exact location), Staff Status, Actions (`View`, `Edit`, `More Actions`).
- [ ] Permanent red Deactivate button is removed from rows and placed inside `More Actions`.
- [ ] `More Filters` panel supports Court (`District-wide`, `Common Filing`, `Unassigned`, specific courts), dependent Section, Staff Status, Account Status, Assignment Status, and Sort (`name_asc`, `name_desc`, `code_asc`, `recent`).
- [ ] Pagination supports `10`, `25`, `50`, `100` rows per page.
- [ ] Mobile (`<= 860px`) renders structured staff profile cards with zero horizontal scrolling.

## 4. Add & Edit Staff Drawers
- [ ] `Add Staff Member` auto-suggests `EMP-SLM-001` (fills numbering gaps) with `Regenerate Code`.
- [ ] Designation provides searchable `<datalist>` suggestions and allows custom titles.
- [ ] `Contact Details (Optional)` starts collapsed on Add and auto-expands on email/phone validation error or when editing a staff member with contact details.
- [ ] Successful registration shows confirmation banner with `Create User Account` shortcut (`/admin/users/index.php?staff_id=...`) and `Done`.
- [ ] `Edit Staff Member` disables code auto-regeneration and preserves linked user, roles, assignments, and QR credentials.
- [ ] Closing a dirty form opens `Discard unsaved changes?` dialog.

## 5. Staff Profile Drawer (4 Tabs)
- [ ] Navy identity panel shows initials avatar, full name, employee code, designation, and status badge.
- [ ] `Overview`: Employee Code, Full Name, Designation, Email/Phone (`Not Provided` if empty), Status, Created/Updated dates (IST).
- [ ] `User Account`: Username, Account Status, Created Date, Last Login, Password Change Required, QR Status, PIN Setup (`Configured`/`Not Configured`) — zero hashes/tokens/secrets.
- [ ] `Current Assignment`: Role, Scope, Court, Section, Work Table, Assigned Date, Status, and `Manage Assignment` link.
- [ ] `Assignment History`: Historical records ordered most recent to oldest, or `No previous assignments.`

## 6. Activation / Deactivation & Responsive Viewports
- [ ] Deactivate dialog warns about immediate login restriction, preserved history, and final active Super Admin protection.
- [ ] Verified across `320px`–`1920px` with full-screen mobile drawers, >=16px inputs, and >=44px touch targets.

# UI Phase 10 — Roles & Permissions Manual Verification Checklist

**Target URL:** `/admin/roles/index.php`  
**Role Required:** `SUPER_ADMIN`  
**Read-Only JSON API:** `/admin/api/roles.php` (GET only)

---

## 1. Header & Statistics
- [ ] Unauthenticated requests redirect to `/login.php`; non-Super Admin receives `403`.
- [ ] Breadcrumb shows `Super Admin / Roles & Permissions`, heading `Roles & Permissions` with subtle `Read-Only` pill.
- [ ] Primary action: `Manage Access Assignments` (`/admin/roles/assignments.php`).
- [ ] 4 PostgreSQL stat cards: `Total Roles`, `Total Permissions`, `Assigned Users`, `Modules` (excludes retired `HEARING_RECORD` & `CASE_FINAL_DISPOSAL_CONFIRM`).

## 2. Role Overview & Permission Matrix
- [ ] Role Overview displays compact responsive cards for all active system roles with icon, name, description, access scope, assigned users, mapped permissions, and `View Permissions`.
- [ ] Permission Matrix groups permissions by human-readable module names with Expand/Collapse All.
- [ ] Search filters by permission display name, code, or module name; Role filter enables Mapped/Unmapped filtering; Reset clears filters.
- [ ] Legend displays Green check (Mapped), Muted dash (Not mapped), Amber dot (Scope restricted).
- [ ] Zero editable checkboxes or grant/revoke controls exist.
- [ ] Mobile (`<= 860px`) renders clearly labelled Mapped/Not mapped cards instead of a compressed table.

## 3. Role Details Drawer (3 Tabs)
- [ ] Navy identity panel shows role name, role code, scope, and Active badge + 3 stat cards.
- [ ] `Overview`: Role Name, Code, Scope, Required Assignment, Authentication Methods, QR Eligibility (`Eligible` vs `Password-only`).
- [ ] `Permissions`: grouped read-only list of permissions mapped to the selected role with conditional notes.
- [ ] `Assigned Users`: active users only (no duplicates, no historical/revoked assignments, zero credential secrets) with `View Account` shortcut.

## 4. Regression & Security
- [ ] `admin/api/roles.php` rejects non-GET requests with `405`.
- [ ] Existing `role_permissions` mappings remain completely untouched.
- [ ] Verified across `320px`–`1920px` with no horizontal overflow.

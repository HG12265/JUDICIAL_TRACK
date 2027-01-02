# UI Phase 09 — User Account Management Manual Verification Checklist

**Target URL:** `/admin/users/index.php`  
**Role Required:** `SUPER_ADMIN`  
**Read-Only JSON API:** `/admin/api/users.php`  
**Protected QR Print Route:** `/admin/users/print_qr.php`

---

## 1. Header & Statistics
- [ ] Unauthenticated requests redirect to `/login.php`; non-Super Admin receives `403`.
- [ ] Breadcrumb shows `Super Admin / User Accounts`, heading `User Account Management`.
- [ ] Actions: `Manage Access Assignments` + `+ Create User Account`.
- [ ] Permanent creation form removed; directory is primary content.
- [ ] 6 interactive stat cards (`Total Accounts`, `Active Accounts`, `Locked Accounts`, `Deactivated`, `QR Enabled`, `PIN Setup Pending`) filter directory with identical predicates.

## 2. Directory & Filters
- [ ] Desktop shows 6 columns: Staff Member, Username (+ last login), Current Role & Assignment, Staff QR Status, Account Status, Actions (`View`, `More Actions`).
- [ ] Mobile (`<= 860px`) renders structured account cards with zero horizontal scrolling.
- [ ] `More Filters` supports Account Status, Role, Court (`District-wide`, `Common Filing`, `Unassigned`, specific courts), QR Status, Assignment Status, and Sort.

## 3. Two-Step Create User Account Drawer
- [ ] Arriving from Staff Management (`?staff_id=X`) auto-opens drawer, preselects staff, and suggests username (`gowtham001`).
- [ ] Step 1 performs **no** DB writes; supports `Regenerate Username`, manual password + confirmation, `Generate Secure Password` (Web Crypto >=16 chars), Show/Hide, Copy, and `Require password change on first login` checked by default.
- [ ] Step 2 shows dynamic role-dependent fields (`SUPER_ADMIN`, `COURT_ADMIN`, `SECTION_STAFF`, `TABLE_STAFF`, `COMMON_FILING_STAFF`) and strict dependent dropdowns (`Court → Section → Table`).
- [ ] Final submit runs atomic `UserAdminService::createUserWithAssignment()` transaction.
- [ ] Success view offers direct **`Generate Staff QR`** for operational roles or **`View Account`** for privileged password-only roles.

## 4. Account Details Drawer (4 Tabs) & Reset Password
- [ ] `Overview`: identity, status, dates (IST), last login method, lock expiry, `Reset Password`.
- [ ] `Staff QR & PIN`: state-dependent actions (Generate, Print Newly Issued Card, Replace, Disable/Enable, Reset PIN, Unlock PIN, Revoke) with confirmation dialogs. Privileged roles show `QR login is unavailable for this account role.`
- [ ] `Access Assignment`: current role/scope, `Change Role / Assignment` link, collapsible Assignment History.
- [ ] `Login History`: account-specific history with IST timestamps and readable method labels (`Username and Password`, `Staff QR and PIN`).
- [ ] `Reset Password` drawer supports Web Crypto generator, Show/Hide, and `Require password change on next login`.
- [ ] Zero passwords, hashes, PINs, QR digests, or session IDs exposed anywhere.

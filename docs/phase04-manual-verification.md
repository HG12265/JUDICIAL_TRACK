# JUDICIAL TRACK — Phase 04 Manual Verification Guide (Windows)

This Windows-friendly guide covers verifying **Phase 04 — Role-Based Dashboards, Workspace Switching, and Server-Side Data Isolation** without modifying `judicial_track_dev` operational records permanently (synthetic verification should use `judicial_track_test` or be cleaned up/deactivated safely).

---

## 1. Application Startup Command

Open PowerShell in `C:\Users\Nanga 3 Peru\Desktop\JUDICIAL_TRACK`:

```powershell
# Start with development database (judicial_track_dev)
php -S localhost:8000 router.php
```

To run interactive manual testing against the **separate test database** (`judicial_track_test`) so `judicial_track_dev` stays clean:

```powershell
$env:JUDICIAL_TRACK_DB_PROFILE = "test"
php -S localhost:8000 router.php
```
*(In a separate PowerShell window, or reset `$env:JUDICIAL_TRACK_DB_PROFILE = ""` afterwards.)*

- **Expected Result:** PHP built-in server listens on `http://localhost:8000` with protected-route `router.php` active.

---

## 2. Safe Test Environment Setup (`judicial_track_test`)

1. Ensure test migrations and automated tests pass before manual testing:
   ```powershell
   php scripts/migrate.php --env=test
   php tests/run_all.php
   ```
   - **Expected Result:** All Phase 01/02, Phase 03, and Phase 04 automated tests pass with `0 failed`.
2. Provision a synthetic Super Admin inside `judicial_track_test` if one does not exist yet:
   ```powershell
   php scripts/create_super_admin.php --env=test
   ```
   - **Expected Result:** Super Admin account created in `judicial_track_test` (password masked; not printed).

---

## 3. Creating Synthetic Organisational Structures & Test Users (via Super Admin)

Sign in at `http://localhost:8000/login.php` as Super Admin (`http://localhost:8000/admin/dashboard.php`):

1. **Courts (`/admin/courts/index.php`):** Create two synthetic courts (`TEST-CRT-A` and `TEST-CRT-B`).
2. **Sections (`/admin/sections/index.php`):**
   - Under `TEST-CRT-A`, add two sections (`TEST-SEC-A1` Bench Clerk, `TEST-SEC-A2` Copy).
   - Under `TEST-CRT-B`, add one section (`TEST-SEC-B1` Bench Clerk).
3. **Physical Work Tables (`/admin/tables/index.php`):**
   - Under `TEST-CRT-A / TEST-SEC-A1`, add `TEST-TBL-A1`.
   - Under `TEST-CRT-A / TEST-SEC-A2`, add `TEST-TBL-A2`.
   - Under `TEST-CRT-B / TEST-SEC-B1`, add `TEST-TBL-B1`.
4. **Staff (`/admin/staff/index.php`) & Users (`/admin/users/index.php`):**
   - Register 5 synthetic staff members and provision accounts (uncheck `Require password change` only if testing immediate routing, or leave checked to verify forced password change):
     - Court Admin (`COURT_ADMIN` on `TEST-CRT-A`)
     - Section Staff (`SECTION_STAFF` on `TEST-CRT-A / TEST-SEC-A1`)
     - Table Staff (`TABLE_STAFF` on `TEST-CRT-A / TEST-SEC-A1 / TEST-TBL-A1`)
     - Common Filing Staff (`COMMON_FILING_STAFF`)
     - Multi-Assignment Staff (primary `COURT_ADMIN` on `TEST-CRT-A`, secondary `TABLE_STAFF` on `TEST-CRT-B / TEST-SEC-B1 / TEST-TBL-B1` via `/admin/roles/assignments.php`)

- **Expected Result:** All courts, sections, tables, staff, users, and assignments persist in PostgreSQL without exposing password hashes.

---

## 4. Role-Wise Login & Workspace URLs

Sign out (`Sign Out` button) and test each role at `http://localhost:8000/login.php`:

| Role | Expected Redirect URL | Expected Workspace Features |
|---|---|---|
| Super Admin | `http://localhost:8000/admin/dashboard.php` | District-wide Super Admin console |
| Court Admin | `http://localhost:8000/court/dashboard.php` | Sections, Work Tables, Staff, Assignments, Court Activity |
| Section Staff | `http://localhost:8000/section/dashboard.php` | My Section, Section Work Tables, Section Staff, Section Activity |
| Table Staff | `http://localhost:8000/table/dashboard.php` | My Work Table, My Assignment (no unrelated tables) |
| Common Filing Staff | `http://localhost:8000/filing/dashboard.php` | Common Filing Overview, Available Courts, My Assignment |

All implemented workspace URLs:
- `/court/dashboard.php`, `/court/sections/index.php`, `/court/tables/index.php`, `/court/staff/index.php`, `/court/assignments.php`, `/court/activity/index.php`
- `/section/dashboard.php`, `/section/details.php`, `/section/tables.php`, `/section/staff.php`, `/section/activity.php`
- `/table/dashboard.php`, `/table/details.php`, `/table/assignment.php`, `/table/activity.php`
- `/filing/dashboard.php`, `/filing/overview.php`, `/filing/courts.php`, `/filing/assignment.php`, `/filing/activity.php`
- `/switch-workspace.php` (`POST`), `/workspace.php` (routing entry point), `/change-password.php`, `/logout.php` (`POST`)

---

## 5. Isolation, Switching & Deactivation Tests

### A. Court Isolation Testing
1. Sign in as Court Admin (`TEST-CRT-A`).
2. Verify `/court/dashboard.php` shows `2` sections and `2` tables (`TEST-CRT-B` excluded).
3. Attempt to open `/admin/dashboard.php`, `/section/dashboard.php`, `/filing/dashboard.php`, or `/court/sections/index.php?view=<TEST-SEC-B1-ID>`.
   - **Expected Result:** HTTP `403 Forbidden` (`Authorisation Required`) and `ACCESS_DENIED_*` audit log entry recorded.

### B. Section Isolation Testing
1. Sign in as Section Staff (`TEST-CRT-A / TEST-SEC-A1`).
2. Verify `/section/tables.php` lists only `TEST-TBL-A1` (not `TEST-TBL-A2`).
3. Manually change URL to `/section/tables.php?view=<TEST-TBL-A2-ID>` or `/court/dashboard.php`.
   - **Expected Result:** HTTP `403 Forbidden`.

### C. Physical Work Table Isolation Testing
1. Sign in as Table Staff (`TEST-TBL-A1`).
2. Verify `/table/dashboard.php` and `/table/details.php` display `TEST-TBL-A1` and only staff assigned to `TEST-TBL-A1`.
3. Manually visit `/section/dashboard.php`, `/table/activity.php` (if `AUDIT_VIEW_REPORTS` not granted), or `/filing/dashboard.php`.
   - **Expected Result:** HTTP `403 Forbidden`.

### D. Multiple Assignment Workspace Switching
1. Sign in as Multi-Assignment Staff.
   - **Expected Result:** Lands on primary assignment (`/court/dashboard.php` for `TEST-CRT-A`), and sidebar displays the **Active Workspace** switcher.
2. Select the secondary assignment (`TABLE_STAFF — TEST-CRT-B / TEST-SEC-B1 / TEST-TBL-B1`) and click **Switch Workspace**.
   - **Expected Result:** Redirects to `/table/dashboard.php` displaying `TEST-TBL-B1`. Attempting to revisit `/court/dashboard.php` now returns HTTP `403 Forbidden` until switched back.

### E. User Deactivation & Assignment Revocation Testing
1. While a test user has an active session in another browser/tab, sign in as Super Admin in a private window.
2. Deactivate the test user in `/admin/users/index.php` (or revoke an assignment in `/admin/roles/assignments.php`).
3. Refresh the test user's browser tab.
   - **Expected Result:** Session is immediately invalidated and redirected to `/login.php`.

---

## 6. Scoped PostgreSQL & Audit Verification Queries

Run in `psql` or pgAdmin connected to the database used for verification:

```sql
-- 1. Verify active assignments and organisational hierarchy per user
SELECT u.username, u.account_status, r.role_code, ua.assignment_scope,
       c.court_code, s.section_code, st.table_code, ua.is_primary, ua.is_active
FROM user_assignments ua
JOIN users u ON u.user_id = ua.user_id
JOIN roles r ON r.role_id = ua.role_id
LEFT JOIN courts c ON c.court_id = ua.court_id
LEFT JOIN sections s ON s.section_id = ua.section_id
LEFT JOIN section_tables st ON st.table_id = ua.table_id
ORDER BY u.username, ua.is_primary DESC;

-- 2. Verify workspace switch and denied access audit entries
SELECT audit_log_id, actor_user_id, module_code, action_type, target_table, target_record_id,
       after_state->>'scope' AS scope, after_state->>'result' AS result, occurred_at
FROM audit_logs
WHERE action_type IN ('WORKSPACE_SWITCHED', 'WORKSPACE_SWITCH_DENIED', 'ACCESS_DENIED_WORKSPACE_ROUTE', 'ACCESS_DENIED_SUPER_ADMIN_ROUTE')
ORDER BY audit_log_id DESC
LIMIT 20;
```

---

## 7. Automated Regression Testing

```powershell
php tests/run_all.php
```
- **Expected Result:** Phase 01/02 Homepage & Security Checks (`4 passed, 0 failed`), Phase 02 PostgreSQL Tests (`21 passed, 0 failed`), Phase 03 Tests (`37 passed, 0 failed`), and Phase 04 Tests all pass with `0 failed`.

# JUDICIAL TRACK — Phase 03 Manual Verification Guide (Windows)

This guide walks through verifying **Phase 03 — Secure Authentication, Hierarchical Access Control, and Super Admin Management** on Windows.

> **Environment Separation Notice:**
> - Interactive browser verification uses the **development database** (`judicial_track_dev`).
> - Automated integration tests (`php tests/run_all.php`) run exclusively against the separate **test database** (`judicial_track_test`) using synthetic records.

---

## 1. Prerequisites & Automated Baseline Verification

1. Open PowerShell in `C:\Users\Nanga 3 Peru\Desktop\JUDICIAL_TRACK`.
2. Run the full automated test suite (runs against `judicial_track_test` only):
   ```powershell
   php tests/run_all.php
   ```
   - **Expected Result:** Phase 01/02 regression checks (`4 passed, 0 failed`), Phase 02 PostgreSQL tests (`21 passed, 0 failed`), and Phase 03 authentication/RBAC/admin/security tests all pass with `0 failed`.

---

## 2. Provision the Initial Super Administrator (`judicial_track_dev`)

Run the CLI provisioning script (password input is masked):
```powershell
php scripts/create_super_admin.php --env=dev
```
Enter:
- Employee Code (e.g., `EMP-SA-001`)
- Full Name
- Designation (press Enter for `District System Administrator`)
- Official Email (optional)
- Username (e.g., `superadmin`)
- Password (minimum 10 characters with uppercase, lowercase, digit, and special character)
- Confirm Password

- **Expected Result:** `[OK] Initial Super Administrator account provisioned successfully.` Re-running the same command aborts with `[NOTICE] An active Super Administrator account already exists` without creating a duplicate bootstrap user.

---

## 3. Start the Application Server (With Protected-Route Router)

Start PHP's built-in development server using `router.php`:
```powershell
php -S localhost:8000 router.php
```
- **Expected Result:** Server listens on `http://localhost:8000` while blocking direct HTTP access (`403 Forbidden`) to `.env`, `config/`, `database/`, `includes/`, `scripts/`, `tests/`, `docs/`, `.sql`, and `.git/`.

---

## 4. Browser Verification Checklist (`judicial_track_dev`)

### A. Homepage & Sensitive File Protection
1. Open `http://localhost:8000/`
   - **Expected Result:** Phase 01 homepage loads cleanly with Judicial Track branding, SVG assets, and `Staff Login` / `Access Portal` buttons.
2. Attempt to open `http://localhost:8000/.env`, `http://localhost:8000/config/database.php`, and `http://localhost:8000/database/schema.sql`
   - **Expected Result:** Every restricted URL returns HTTP `403 Forbidden`.

### B. Invalid Login & Super Admin Sign-In
1. Open `http://localhost:8000/login.php`.
2. Submit an invalid password or non-existent username.
   - **Expected Result:** Generic error message (`Invalid username or password, or account unavailable...`) is displayed without revealing whether the username exists.
3. Click **Show** on the password field to verify toggle functionality, then sign in with the Super Admin credentials created in Step 2.
   - **Expected Result:** Redirects to `http://localhost:8000/admin/dashboard.php` showing live PostgreSQL counts (`Configured Courts`, `Sections`, `Physical Work Tables`, `Staff Members`, `User Accounts`), Court Overview, Account Status Summary, and Recent Administrative Activities.

### C. Organisation Management (`Courts`, `Sections`, `Work Tables`, `Common Filing`)
1. Open `http://localhost:8000/admin/courts/index.php` and create a court (e.g., `SLM-CRT-01`).
   - **Expected Result:** Court appears in the list; attempting to add the same court code again is rejected cleanly.
2. Open `http://localhost:8000/admin/sections/index.php`, select the court, pick a court-scoped section type (e.g., `Bench Clerk Section`), and add a section.
   - **Expected Result:** Section is created under the selected court; `Common Filing Section` is not offered as a court-scoped type.
3. Open `http://localhost:8000/admin/tables/index.php`, select the court (dependent section dropdown updates), select the section, and create a physical work table (e.g., `TBL-01`).
   - **Expected Result:** Work table is created under the selected section.
4. Open `http://localhost:8000/admin/common-filing/index.php`
   - **Expected Result:** Displays the single district-level `Common Filing Section` (`DIST-COMMON-FILING`) and allows adding Common Filing work tables without duplicating the section per court.

### D. Staff Registration, User Account Creation & Role Assignment
1. Open `http://localhost:8000/admin/staff/index.php` and register a staff member.
   - **Expected Result:** Staff record appears in directory with `No account`.
2. Open `http://localhost:8000/admin/users/index.php`, select the staff member, choose a non-Super-Admin role (e.g., `Court Administrator` or `Table Staff`), select the dependent Court/Section/Table, set an initial password, and submit.
   - **Expected Result:** User account is created (`must_change_password = Yes`), initial assignment is recorded, and no password/hash is displayed anywhere.
3. Open `http://localhost:8000/admin/roles/index.php` and `http://localhost:8000/admin/roles/assignments.php`.
   - **Expected Result:** Permission matrix displays PostgreSQL roles and permissions; assignment page enforces dependent `Role -> Court -> Section -> Work Table` filtering.

### E. Non-Super-Admin Access & Unauthorised Route Rejection
1. Click **Sign Out** in the top bar (or sidebar).
   - **Expected Result:** Redirects to `http://localhost:8000/login.php` with confirmation message.
2. Sign in with the non-Super-Admin user created in Section D.
   - **Expected Result:** Prompted at `http://localhost:8000/change-password.php` to change the initial password, then redirected to `http://localhost:8000/workspace.php` showing their verified assignments and Phase 04 notice.
3. Manually navigate to `http://localhost:8000/admin/dashboard.php`.
   - **Expected Result:** Rejected with HTTP `403 Forbidden` (`Authorisation Required`) and logged in `audit_logs`.

### F. Account Deactivation & Audit Verification
1. Sign out and sign back in as Super Admin (`http://localhost:8000/login.php`).
2. Open `http://localhost:8000/admin/users/index.php` and click **Deactivate** on the test staff user (confirm modal).
   - **Expected Result:** Account status changes to `DEACTIVATED`; attempting to deactivate the final active Super Admin is blocked.
3. Open `http://localhost:8000/admin/audit/index.php`.
   - **Expected Result:** Displays login successes/failures, denied `403` access, court/section/table/staff/user/assignment changes, and password updates with search, module/action filters, pagination, and no edit/delete controls.

---

## 5. PostgreSQL Verification Queries (`judicial_track_dev`)

Connect via `psql` or pgAdmin (`judicial_track_dev`) and run:

```sql
-- Verify users (never selects password_hash) and active role scopes
SELECT u.user_id, u.username, u.account_status, u.must_change_password,
       s.employee_code, s.full_name,
       r.role_code, ua.assignment_scope, ua.court_id, ua.section_id, ua.table_id
FROM users u
JOIN staff s ON s.staff_id = u.staff_id
LEFT JOIN user_assignments ua ON ua.user_id = u.user_id AND ua.is_active = TRUE
LEFT JOIN roles r ON r.role_id = ua.role_id
ORDER BY u.user_id;

-- Verify login history outcomes
SELECT attempted_username, event_outcome, source_ip, occurred_at
FROM login_history
ORDER BY occurred_at DESC
LIMIT 20;

-- Verify immutable administrative audit logs
SELECT audit_log_id, actor_user_id, module_code, action_type, target_table, target_record_id, occurred_at
FROM audit_logs
ORDER BY audit_log_id DESC
LIMIT 20;
```

# JUDICIAL TRACK — Phase 04 Correction Manual Verification Guide

**Scope:** Verify strict enforcement of **ONE USER = ONE ROLE = ONE ACTIVE ORGANISATIONAL ASSIGNMENT**, explicit conflict reconciliation, transactional role replacement, removal of workspace switching, and dashboard isolation.

---

## 1. Prerequisites & Safe Startup Command (Windows)

Start the local application server from the project root using the secure router:

```powershell
php -S localhost:8000 router.php
```

Open in your browser:

- Portal Login: `http://localhost:8000/login.php`

> Do **not** include real passwords in documentation. Use your provisioned Super Admin and test staff credentials interactively.

---

## 2. Identify Existing Multiple-Assignment Users

### Option A — CLI Diagnostic Script (Non-Destructive)

```powershell
php scripts/reconcile_assignments.php --env=dev
```

- **Expected Result:** Displays `Unique index uq_user_assignments_one_active_per_user: PRESENT` and either `[OK] 0 users hold multiple active assignments.` or a `[CONFLICT]` report listing every affected user's `user_id`, username, active roles, scopes, and `assignment_id` values.

### Option B — PostgreSQL Diagnostic Query (`psql`)

```sql
SELECT
    u.user_id,
    u.username,
    s.full_name,
    COUNT(*) AS active_assignment_count
FROM user_assignments ua
JOIN users u ON u.user_id = ua.user_id
JOIN staff s ON s.staff_id = u.staff_id
WHERE ua.is_active = TRUE
GROUP BY u.user_id, u.username, s.full_name
HAVING COUNT(*) > 1;
```

And to inspect `BALA` (`bala2004`) specifically across active and historical rows:

```sql
SELECT
    ua.assignment_id,
    u.username,
    r.role_code,
    ua.assignment_scope,
    c.court_code,
    sec.section_name,
    ua.is_active,
    ua.is_primary,
    ua.effective_until
FROM user_assignments ua
JOIN users u ON u.user_id = ua.user_id
JOIN roles r ON r.role_id = ua.role_id
LEFT JOIN courts c ON c.court_id = ua.court_id
LEFT JOIN sections sec ON sec.section_id = ua.section_id
WHERE u.username = 'bala2004'
ORDER BY ua.assignment_id ASC;
```

- **Expected Result:** Only one row for `bala2004` has `is_active = TRUE` (`assignment_id = 9`, `COURT_ADMIN`, `TEST-COURT-01`); prior assignments (`assignment_id` 3, 7, 8) remain preserved with `is_active = FALSE`.

---

## 3. Resolve Conflicting Roles (If Present) via Explicit Super Admin Selection

If a legacy database contains any user with `>1` active assignments:

1. **Verify Block Before Reconciliation:** Attempt to sign in as that user at `http://localhost:8000/login.php`.
   - **Expected Result:** Authentication blocks operational workspace access with an error instructing the user to contact the Super Administrator for conflict reconciliation.
2. **Web UI Reconciliation:** Sign in as Super Admin and open `http://localhost:8000/admin/roles/reconcile.php`.
   - **Expected Result:** Every conflicted user is listed with radio buttons (`Retain`) and **no option pre-selected**. Select the authorised single assignment to retain and click **Retain Selected Assignment & Archive Others**.
3. **Or Interactive CLI Reconciliation:**

   ```powershell
   php scripts/reconcile_assignments.php --env=dev --interactive
   ```

   Enter the active Super Admin username and the exact `assignment_id` to retain.
   - **Expected Result:** Unselected active assignments become `is_active = FALSE, effective_until = NOW()`, the retained assignment remains active (`is_primary = TRUE`), and `CONFLICTING_ASSIGNMENTS_RECONCILED` is logged in `audit_logs`.

---

## 4. Verify PostgreSQL Unique Index Enforcement

Inspect index definition in `judicial_track_dev`:

```sql
SELECT indexname, indexdef
FROM pg_indexes
WHERE schemaname = 'public'
  AND tablename = 'user_assignments'
  AND indexname = 'uq_user_assignments_one_active_per_user';
```

- **Expected Result:** Returns:
  `CREATE UNIQUE INDEX uq_user_assignments_one_active_per_user ON public.user_assignments USING btree (user_id) WHERE (is_active = true)`

Verify database-level rejection inside a rolled-back test transaction:

```sql
BEGIN;
INSERT INTO user_assignments (user_id, role_id, assignment_scope, court_id, is_primary, is_active, assigned_by)
SELECT ua.user_id, r.role_id, 'COURT', ua.court_id, FALSE, TRUE, ua.assigned_by
FROM user_assignments ua
JOIN roles r ON r.role_code = 'COURT_ADMIN'
WHERE ua.is_active = TRUE
LIMIT 1;
ROLLBACK;
```

- **Expected Result:** PostgreSQL raises `ERROR: duplicate key value violates unique constraint "uq_user_assignments_one_active_per_user"` (`SQLSTATE 23505`).

---

## 5. Create User with One Single Role

1. Sign in as **Super Admin** (`/admin/dashboard.php`).
2. Confirm the sidebar contains **no** workspace switcher dropdown or `Switch Workspace` button.
3. Navigate to **User Management → Staff** (`/admin/staff/index.php`) and register a synthetic test employee.
4. Navigate to **User Management → User Accounts** (`/admin/users/index.php`).
5. Under **Create User Account & Initial Assignment**:
   - Confirm **Authorised Role** is a single-select dropdown.
   - Select `Section Staff (SECTION)` and pick one court and one section belonging to that court.
   - Submit the form.
   - **Expected Result:** User account is created with exactly one active assignment; User Accounts table displays a single **Current Role** badge and single **Current Organisational Scope** (never comma-separated roles).

---

## 6. Attempt to Assign a Second Active Role

1. Navigate to **User Management → Access Assignments** (`/admin/roles/assignments.php`).
2. Inspect the **Grant Initial Access Assignment** panel:
   - **Expected Result:** Users who already hold an active assignment are excluded from the `Unassigned Active User Account` dropdown (if all active users already have roles, a policy notice is shown instead of the form).
3. Repeat the same check at **Common Filing Section** (`/admin/common-filing/index.php`) and (while signed in as a Court Admin) at `/court/assignments.php`:
   - **Expected Result:** Assigned users are excluded from new assignment dropdowns on all pages.
4. *(Tampered request check)* Attempting to POST `action=assign_role` with an already-assigned `user_id` is rejected with `Single-role policy violation` and writes `DUPLICATE_ASSIGNMENT_ATTEMPTED` to `audit_logs`.

---

## 7. Change an Existing User's Role & Verify Previous Role Revocation

1. Open an active user in two browsers/sessions:
   - Session A (Super Admin): `/admin/roles/assignments.php`
   - Session B (Test User): Sign in as the test user created in Step 5 (`/section/dashboard.php`). Verify Section Dashboard loads (`HTTP 200`).
2. In Session A, click **Change Role** next to the test user (`?change_user=<id>`).
   - **Expected Result:** Displays Current Role, Scope, Court, Section/Work Table and the single-role replacement form.
3. Select a different role and scope (e.g., `Table Staff` or `Court Administrator` on an active court) and confirm the modal prompt.
   - **Expected Result:** Flash message confirms atomic replacement and redirects to Assignment History for that user (`?history_user=<id>`).

---

## 8. Verify Obsolete Session Invalidation, Dashboard Redirection & Denied Access

1. Return to **Session B** (which still holds the cookie from the old role) and refresh `/section/dashboard.php`.
   - **Expected Result:** Session is invalidated immediately (`SESSION_INVALIDATED_ROLE_CHANGED`), redirecting Session B to `/login.php`.
2. Sign in again in **Session B** with the test user's credentials.
   - **Expected Result:** User is redirected directly to the **new** role's single dashboard (e.g., `/table/dashboard.php` or `/court/dashboard.php`).
3. Manually navigate in the address bar to the previous role URL (`/section/dashboard.php`) and to `/switch-workspace.php`.
   - **Expected Result:** Previous role dashboard returns `HTTP 403 Forbidden`; `/switch-workspace.php` returns `HTTP 404 Not Found`.

---

## 9. Verify Assignment History & Audit Logs

1. In Session A, open **User Accounts** (`/admin/users/index.php`) and click **Details** on the test user.
   - **Expected Result:** **Current Role / Court / Section / Physical Work Table** shows only the new active assignment; **Assignment History** below lists the prior role as `Historical / Revoked` with its `Effective Until` timestamp.
2. Navigate to **Administration → Audit Logs** (`/admin/audit/index.php`).
   - **Expected Result:** Entries exist for `ROLE_ASSIGNMENT_CREATED`, `ROLE_ASSIGNMENT_REPLACED` (with before/after state), `DUPLICATE_ASSIGNMENT_ATTEMPTED` (if tested), and `SESSION_INVALIDATED_ROLE_CHANGED`, with zero secrets exposed.

---

## 10. Run the Complete Automated Test Suite (Isolated `judicial_track_test` DB)

```powershell
php scripts/migrate.php --env=dev
php scripts/check_database.php --env=dev
php tests/run_all.php
```

- **Expected Result:** All Phase 02 homepage regression tests (4), Phase 02 PostgreSQL tests (21), Phase 03 authentication/RBAC/admin tests (38), and Phase 04 workspace/single-role enforcement tests (40) pass with **0 failures** (`103 passed, 0 failed`).

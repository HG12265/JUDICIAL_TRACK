# JUDICIAL TRACK — Phase 05 Manual Verification Guide

**Scope:** Verify Common Filing Section Case Registration, Destination Court & Sealing Section validation, Automatic Single Physical Bundle Creation (**ONE CASE = ONE PHYSICAL BUNDLE = ONE UNIQUE BUNDLE QR CODE**), Individual Document Registration, Versioned Document Index, Initial Physical Custody retention, Pre-Dispatch Registration Corrections, and Audit Trail.

> Do **not** commit credentials or enter passwords in documentation. Create synthetic test users interactively through the Super Admin Console or in `judicial_track_test`.

---

## 1. Starting the Application (Windows)

From the project root (`JUDICIAL_TRACK`), start the local hardened PHP router:

```powershell
php -S localhost:8000 router.php
```

Open:

- Portal Login: `http://localhost:8000/login.php`

---

## 2. Preparing an Isolated Test Environment

1. Verify migrations on `dev` and `test`:

```powershell
php scripts/migrate.php --env=dev
php scripts/migrate.php --env=test
php scripts/check_database.php --env=dev
```

2. For interactive browser testing against synthetic test data without writing fake records into `judicial_track_dev`, launch a separate test server instance:

```powershell
$env:JUDICIAL_TRACK_DB_PROFILE = "test"
php -S localhost:8010 router.php
```

Clear the environment override when finished:

```powershell
Remove-Item Env:JUDICIAL_TRACK_DB_PROFILE -ErrorAction SilentlyContinue
```

- **Expected Result:** `php scripts/migrate.php --env=dev` and `--env=test` report `Status=SUCCESS` with Migration `013_enforce_single_bundle_per_case.sql` applied.

---

## 3. Configuring a Test Court & Sealing Section

1. Sign in as **Super Admin** (`/admin/dashboard.php`).
2. Open **Organisation Management → Courts** (`/admin/courts/index.php`) and add a synthetic test court (or use an existing active test court).
3. Open **Organisation Management → Sections** (`/admin/sections/index.php`):
   - Select the test court.
   - Select Section Type **Sealing Section (`SEALING`)** and create one active Sealing Section.
   - *(Optional negative test)* Create a second active test court with **no** Sealing Section.
- **Expected Result:** The configured court appears as active with an active `SEALING` section under it; the court without a Sealing Section has 0 `SEALING` sections.

---

## 4. Creating an Authorised Common Filing Staff Account

1. Open **User Management → Staff** (`/admin/staff/index.php`) and create a synthetic Common Filing employee profile.
2. Open **User Management → User Accounts** (`/admin/users/index.php`):
   - Select the new staff member.
   - Choose single role **Common Filing Staff (`COMMON_FILING`)**.
   - Optionally select a Common Filing physical work table.
   - Set an initial password interactively and submit.
- **Expected Result:** User holds strictly one active `COMMON_FILING_STAFF` assignment scoped to `DIST-COMMON-FILING` (single-role enforcement active).

---

## 5. Logging In as Common Filing Staff

1. Sign out from Super Admin.
2. Sign in at `/login.php` using the Common Filing Staff credentials (complete forced password change if prompted).
- **Expected Result:** Automatic redirect to `/filing/dashboard.php`. Sidebar displays:
  - **Overview:** Dashboard, Common Filing Overview
  - **Case Management:** Register New Case (`/filing/cases/create.php`), Registered Cases (`/filing/cases/index.php`), Document Index (`/filing/documents/index.php`)
  - **Organisation:** Available Courts, My Assignment
  - **Common Filing Audit:** Common Filing Activity (`/filing/activity.php`)
  - **Administration:** Account Settings, Logout

---

## 6–12. Registering a Case with Automatic Single Physical Bundle

1. Click **Register New Case** (`/filing/cases/create.php`). Confirm page title is **New Case Registration** and contains sections **A** through **D** only (no manual bundle number, bundle description, or volume fields).
2. **Section A (Basic Case Information):**
   - Enter a unique Temporary Case Number (e.g., `TMP/2026/SYN-001`).
   - Select Case Type (e.g., `Civil Suit / Original Petition`).
   - Keep Filing Date (`Asia/Kolkata` IST).
   - Enter Case Subject / Description and optional Party Summary & Remarks.
3. **Section B (Destination Court Allocation):**
   - Select the configured active Destination Court from Step 3.
   - **Expected Result:** The court's active Sealing Section is automatically retrieved and displayed; custody notice confirms physical custody stays in Common Filing.
4. **Section C (Individual Document Information):**
   - Add multiple documents using **+ Add Document** (e.g., Plaint — 12 pages Order `1`, Notes Paper — 4 pages Order `2`, Vakalatnama — 2 pages Order `3`).
   - Test **Remove Draft** on a newly added 4th draft row before submitting.
5. **Section D (Review & Confirmation):**
   - Click **Preview Review Summary**.
   - Inspect the populated summary table (Temporary Case Number, Court, Sealing Section, `Physical Bundle: Auto-created single bundle (QR Pending)`, Documents, `Pending (Phase 06)` QR indicators).
   - Check the confirmation checkbox and click **Register Case**.
- **Expected Result:** Atomic registration creates the case, **automatically creates its single physical bundle (`JT-BND-...`)**, creates the 3 documents and Index Version `v1`, and redirects to `/filing/cases/view.php?id=<case_id>` with a success banner.

---

## 13–15. Viewing Registered Cases, Case Details & Document Index

1. Open **Registered Cases** (`/filing/cases/index.php`):
   - Search by temporary case number, filter by Destination Court, Filing Date, or Status.
   - **Expected Result:** Displays the newly registered case, its auto-assigned internal Bundle Reference (`JT-BND-...`), document count (`3`), `REGISTERED` status, and no volume labels.
2. Open **Details** (`/filing/cases/view.php?id=<case_id>`):
   - **Expected Result:** Displays `Permanent Case Number Status: Not Assigned (Pending Scrutiny)`, Intended Court & Sealing Section, compact **Physical Case Bundle Summary** (`Internal Bundle Reference`, `Current Physical Custody: Common Filing Section`, `Registered Documents`, `Bundle QR Status: PENDING`), `Operational Dispatch / Receipt Events Recorded: 0`, Individual QR `PENDING`, Index Version `v1`, Custody History (`INITIAL_REGISTRATION`), and Audit Trail.
3. Open **Document Index** (`/filing/documents/index.php`):
   - **Expected Result:** Lists all 3 documents indexed under `v1` with IST registration timestamps, order, page counts, and `PENDING` QR badges.

---

## 16–18. Negative, Validation & Security Tests

1. **Duplicate Temporary Case Number:** Attempt to register a second case with `TMP/2026/SYN-001`.
   - **Expected Result:** Rejected with an inline duplicate error; `DUPLICATE_REGISTRATION_REJECTED` logged in audit trail; zero new rows created.
2. **Invalid Destination Selection:** Select the court from Step 3 that has **no** active Sealing Section.
   - **Expected Result:** UI displays a configuration error banner and disables **Register Case**; server POST tampering also rejects cleanly.
3. **Unauthorised Role Access:** Sign in as Court Admin, Section Staff, or Table Staff and attempt to open `/filing/cases/create.php` (even for the selected destination court).
   - **Expected Result:** Returns `HTTP 403 Forbidden` and logs `ACCESS_DENIED_WORKSPACE_ROUTE`.

---

## 19–20. Pre-Dispatch Registration Corrections & Audit History

1. On `/filing/cases/view.php?id=<case_id>`, click **Correct Pre-Dispatch Registration** (`/filing/cases/edit.php?id=<case_id>`).
2. Confirm `Temporary Case Number` and `Auto-Assigned Bundle Reference` are locked read-only and no volume/manual bundle inputs appear.
3. Enter a **Correction Reason** (e.g., `Added missed annexure and adjusted page count`), update the title or add a 4th document, check the confirmation box, and click **Save Correction & Create New Index Version**.
   - **Expected Result:** Redirects to Case Details showing **Document Index Version History** with `Version v2 (Current Active Index)` and `Version v1 (Historical Snapshot)` preserved intact, and the original `JT-BND-...` bundle reference unchanged.
4. Open **Common Filing Activity** (`/filing/activity.php`) or Super Admin **Audit Logs** (`/admin/audit/index.php`):
   - **Expected Result:** Records `CASE_REGISTERED`, `BUNDLE_REGISTERED`, `DOCUMENT_REGISTERED`, `DOCUMENT_INDEX_CREATED`, `CASE_REGISTRATION_CORRECTED`, `DOCUMENT_INDEX_REVISED`, and `DUPLICATE_REGISTRATION_REJECTED`.

---

## 21–25. PostgreSQL Schema Verification Queries (`psql`)

Run these queries in your target database (`judicial_track_test` or `judicial_track_dev`) replacing `<TEMP_CASE_NO>`:

```sql
-- 1. Verify Case, Permanent Number NULL, Intended Court & Sealing Section, Common Filing Origin
SELECT case_id, temporary_case_number, permanent_case_number, permanent_number_year,
       original_court_id, current_court_id, intended_sealing_section_id,
       registered_section_id, case_status_code
FROM cases
WHERE temporary_case_number = '<TEMP_CASE_NO>';
```
- **Expected:** `permanent_case_number IS NULL`, `permanent_number_year IS NULL`, `case_status_code = 'TEMP_REGISTERED'`, `intended_sealing_section_id` set, `registered_section_id` = `DIST-COMMON-FILING` section ID.

```sql
-- 2. Verify Exactly One Auto-Generated Physical Bundle & Zero Multi-Bundle Conflicts
SELECT cb.bundle_id, cb.bundle_reference_number, cb.responsible_court_id,
       s.section_code AS current_custody_section, cb.current_movement_status,
       cb.last_verified_at AT TIME ZONE 'Asia/Kolkata' AS last_verified_ist
FROM case_bundles cb
JOIN cases c ON c.case_id = cb.case_id
LEFT JOIN sections s ON s.section_id = cb.current_section_id
WHERE c.temporary_case_number = '<TEMP_CASE_NO>';

-- Confirm 1:1 constraint uq_case_bundles_one_bundle_per_case exists and volume_number column is removed
SELECT conname, pg_get_constraintdef(oid)
FROM pg_constraint
WHERE conrelid = 'case_bundles'::regclass
  AND conname = 'uq_case_bundles_one_bundle_per_case';
```
- **Expected:** Returns 1 bundle row with `bundle_reference_number` (`JT-BND-...`), `current_custody_section = 'DIST-COMMON-FILING'`, `current_movement_status = 'REGISTERED'`, and `UNIQUE (case_id)` constraint verified.

```sql
-- 3. Verify Direct Duplicate Bundle Insert Is Rejected (Rolled-Back Test)
BEGIN;
INSERT INTO case_bundles (
    tracked_entity_id, case_id, bundle_reference_number,
    bundle_registration_date, responsible_court_id, created_by
)
SELECT
    (SELECT tracked_entity_id FROM tracked_entities ORDER BY tracked_entity_id DESC LIMIT 1),
    cb.case_id,
    'TEST-DUP-BUNDLE-CHK',
    CURRENT_DATE,
    cb.responsible_court_id,
    cb.created_by
FROM case_bundles cb
LIMIT 1;
ROLLBACK;
```
- **Expected:** Fails with `ERROR: duplicate key value violates unique constraint "uq_case_bundles_one_bundle_per_case"` (`SQLSTATE 23505`).

```sql
-- 4. Verify Zero Dispatch Movements & Zero QR Codes Exist
SELECT
    (SELECT COUNT(*) FROM movements m
     WHERE m.tracked_entity_id IN (
         SELECT cb.tracked_entity_id FROM case_bundles cb JOIN cases c ON c.case_id = cb.case_id WHERE c.temporary_case_number = '<TEMP_CASE_NO>'
         UNION
         SELECT d.tracked_entity_id FROM documents d JOIN cases c ON c.case_id = d.case_id WHERE c.temporary_case_number = '<TEMP_CASE_NO>'
     )) AS movement_count,
    (SELECT COUNT(*) FROM qr_codes q
     WHERE q.tracked_entity_id IN (
         SELECT cb.tracked_entity_id FROM case_bundles cb JOIN cases c ON c.case_id = cb.case_id WHERE c.temporary_case_number = '<TEMP_CASE_NO>'
         UNION
         SELECT d.tracked_entity_id FROM documents d JOIN cases c ON c.case_id = d.case_id WHERE c.temporary_case_number = '<TEMP_CASE_NO>'
     )) AS qr_count;
```
- **Expected:** `movement_count = 0` and `qr_count = 0`.

```sql
-- 5. Verify Document Index Version History Preserved
SELECT div.version_number, div.is_current, div.change_reason, COUNT(die.index_entry_id) AS entry_count
FROM document_index_versions div
JOIN case_bundles cb ON cb.bundle_id = div.bundle_id
JOIN cases c ON c.case_id = cb.case_id
LEFT JOIN document_index_entries die ON die.index_version_id = div.index_version_id
WHERE c.temporary_case_number = '<TEMP_CASE_NO>'
GROUP BY div.index_version_id
ORDER BY div.version_number ASC;
```
- **Expected:** Version `1` has `is_current = false` with original entry count; latest version `2` has `is_current = true` with updated entry count.

---

## 26. Running the Complete Automated Regression Suite

```powershell
php scripts/migrate.php --env=dev
php scripts/check_database.php --env=dev
php scripts/reconcile_assignments.php --env=dev
php tests/run_all.php
```

- **Expected Result:** All Phase 02 homepage/DB tests, Phase 03 authentication/RBAC/admin tests, Phase 04 workspace/single-role tests, and Phase 05 single-bundle Common Filing registration/bundle/document/index/custody/correction/security tests pass with **0 failures**.

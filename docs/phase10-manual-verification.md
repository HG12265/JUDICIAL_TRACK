# JUDICIAL TRACK — Phase 10 Manual Verification & SQL Audit Checklist

This checklist verifies the end-to-end Phase 10 workflow:
`Scrutiny (Sheristadar) -> Concerned Bench Clerk -> Court Hall Temporary Issue -> Concerned Bench Clerk Return`.

> **Environment Note (Windows Development):** Start the local server outside sandbox:
> ```powershell
> php -S localhost:8000 router.php
> ```

---

## 1. End-to-End Windows Setup & Browser Verification

1. **Test Court, Bench Clerk & Court Hall Configuration (Super Admin):**
   - Ensure the target court has active `Sealing`, `Scrutiny`, `Bench Clerk`, and `Court Hall` sections configured (plus optional physical work tables under `Bench Clerk` / `Court Hall`).
   - Provision individual staff accounts under `SECTION_STAFF` or `TABLE_STAFF` mapped strictly (`1 User = 1 Role = 1 Assignment`) to Bench Clerk and Court Hall.
2. **Initial Scrutiny-to-Bench Clerk Receipt:**
   - Sign in as Scrutiny Staff, ensure a bundle has completed physical verification and permanent case number assignment, and dispatch it to same-court Bench Clerk via `/movement/dispatch.php`.
   - Sign in as Bench Clerk Staff, open **Receive** (`/movement/receive.php`), scan the bundle QR token, inspect case/sealing/scrutiny details, and click **Confirm Received**.
   - Verify a new active row is created in `case_bench_assignments` and `cases.responsible_bench_section_id` is populated.
3. **Bench Clerk Workspace (`My Cases`, `In My Custody`, `Temporary Issues`):**
   - Confirm dashboard displays **Active Cases**, **In My Custody**, **Temporarily Issued**, and **Incoming Files** with live PostgreSQL counts.
   - Open **My Cases** (`/bench/cases.php`), confirm the Permanent Case Number appears as the primary identifier alongside Document Count, Current Location, and Details (`/bench/view.php?id=...`).
   - Open **In My Custody** (`/bench/custody.php`), verify the received bundle appears with document presence summary and `Dispatch (QR Scan)` button.
4. **Court Hall Temporary Dispatch:**
   - Click **Dispatch** (`/movement/dispatch.php`), scan the same bundle QR.
   - Confirm `Destination Section` offers ONLY active same-court **Court Hall** section(s) (Copy/Steno/Misc/Record/Store routes are hidden/blocked until later phases) plus the optional **Other** external option.
   - Select the Court Hall (and work table if desk-scoped) and click **Confirm Dispatch**.
   - Confirm the bundle leaves **In My Custody**, stays listed in **My Cases**, and appears in **Temporary Issues** (`/bench/issues.php`) as **Outbound In Transit**.
5. **Court Hall Receipt Acknowledgement:**
   - Sign in as same-court Court Hall Staff, open **Receive** (`/movement/receive.php`), scan the bundle QR, confirm `Responsible Bench Clerk` is displayed, and click **Confirm Received**.
   - Verify **Temporary Issues** under Bench Clerk updates to **Received at Destination**, while `cases.responsible_bench_section_id` stays unchanged.
6. **Return Dispatch & Concerned Bench Clerk Acknowledgement:**
   - As Court Hall Staff, open **Dispatch** (`/movement/dispatch.php`), scan the bundle QR, confirm the concerned Bench Clerk section (and table, if applicable) is pre-filled and enforced, and click **Confirm Dispatch**.
   - Confirm **Temporary Issues** shows **Return In Transit** (NOT auto-completed!).
   - As an unrelated Bench Clerk section/table (negative check): attempt to acknowledge receipt -> confirm **HTTP/runtime denial**.
   - As the concerned Bench Clerk Staff: open **Receive** (`/movement/receive.php`), scan the bundle QR, and click **Confirm Received**.
   - Confirm:
     - **Temporary Issues** updates to **Returned to Bench Clerk** and retains the completed row.
     - Bundle returns to **In My Custody**.
     - `cases.case_status_code` remains `ACTIVE_PENDING`.
     - Independent absent/detached document locations stay preserved on **Case Details** (`/bench/view.php?id=...`).

---

## 2. Historical Bench Clerk Reconciliation Tool

Check unassigned permanently numbered cases safely without modifying records:
```powershell
php scripts/reconcile_bench_clerk.php --env=dev
```
Apply only unambiguous reconstructions when confirmed:
```powershell
php scripts/reconcile_bench_clerk.php --env=dev --apply
```

---

## 3. PostgreSQL Verification Queries (`judicial_track_dev`)

```sql
-- Verify applied migrations (expect 19 applied entries through 019)
SELECT version, applied_at FROM schema_migrations ORDER BY version;

-- Inspect responsible Bench Clerk assignments
SELECT cba.bench_assignment_id, c.permanent_case_number, c.temporary_case_number,
       s.section_name AS bench_section, t.table_name AS bench_table,
       cba.assignment_reason, cba.is_active, cba.assigned_at
FROM case_bench_assignments cba
JOIN cases c ON c.case_id = cba.case_id
JOIN sections s ON s.section_id = cba.bench_section_id
LEFT JOIN section_tables t ON t.table_id = cba.bench_table_id
ORDER BY cba.bench_assignment_id DESC;

-- Inspect temporary issue lifecycle rows
SELECT ti.temporary_issue_id, c.permanent_case_number, cb.bundle_reference_number,
       ti.issue_status, ds.section_name AS destination_section,
       ti.issued_at, ti.destination_received_at, ti.return_dispatched_at, ti.returned_at
FROM temporary_issues ti
JOIN cases c ON c.case_id = ti.case_id
JOIN case_bundles cb ON cb.bundle_id = ti.bundle_id
LEFT JOIN sections ds ON ds.section_id = ti.destination_section_id
ORDER BY ti.temporary_issue_id DESC;

-- Verify Phase 10 audit trail
SELECT audit_log_id, action_type, target_table, target_record_id, occurred_at, after_state
FROM audit_logs
WHERE action_type IN (
    'BENCH_CLERK_RESPONSIBILITY_ASSIGNED',
    'TEMPORARY_BUNDLE_ISSUED',
    'TEMPORARY_DESTINATION_RECEIPT',
    'TEMPORARY_RETURN_DISPATCHED',
    'TEMPORARY_RETURN_RECEIVED',
    'UNAUTHORISED_RETURN_REJECTED',
    'BENCH_CLERK_ACCESS_DENIED'
)
ORDER BY audit_log_id DESC
LIMIT 30;
```

---

## 4. Regression Execution Command

```powershell
php tests/run_all.php
```

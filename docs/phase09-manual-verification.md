# JUDICIAL TRACK — Phase 09 Manual Verification & SQL Audit Checklist

This checklist verifies the end-to-end Phase 09 workflow:
`Common Filing -> Sealing Section -> Scrutiny (Sheristadar) Section -> Bench Clerk Section Receipt`.

> **Environment Note (Windows Development):** Start the local server outside sandbox:
> ```powershell
> php -S localhost:8000 router.php
> ```

---

## 1. End-to-End Browser Verification Checklist

1. **Common Filing Dispatch -> Sealing -> Scrutiny:**
   - Sign in as Common Filing Staff and register a new case (or open an existing registered case with printed/affixed QR labels).
   - Dispatch the case bundle to the target Court's Sealing Section, receive it as Sealing Staff, click **Mark Sealed**, and dispatch the sealed bundle QR to the same court's **Scrutiny (Sheristadar) Section**.
2. **Scrutiny Receipt & Dashboard Validation:**
   - Sign in as Scrutiny Staff (Section Staff or Table Staff assigned to a Scrutiny section/desk).
   - Confirm dashboard displays **Incoming Files**, **Pending Scrutiny**, **Completed Scrutiny**, **Ready for Dispatch**, and **Outgoing In Transit** with prominent **Receive File** and **Dispatch File** controls.
   - Click **Receive File** (`/movement/receive.php`), scan or enter the sealed bundle QR token, verify metadata displays `Sealing Status: Sealed` and `Permanent Case Number: Not Assigned`, and click **Confirm Received**.
3. **Pending Scrutiny & Verify Case Controls:**
   - Open **Pending Scrutiny** (`/scrutiny/pending.php`). Confirm the received bundle appears without duplicating individual document rows.
   - Click **Verify Case** (`/scrutiny/verify.php?bundle_id=...`).
   - Confirm all registered individual physical documents start with **unchecked** verification checkboxes.
   - Confirm submitting with an empty **Permanent Case Number** or with any document unchecked is rejected server-side.
4. **Discrepancy Recording & Resolution (Optional Path):**
   - Submit an issue under **Report Verification Discrepancy** (e.g. `MISSING_DOCUMENT`) -> confirm status becomes `DISCREPANCY_RECORDED` and **Verify & Assign Permanent Case Number** + **Dispatch** remain blocked.
   - Click **Mark Resolved** with resolution notes -> confirm status returns to `PENDING_SCRUTINY`.
5. **Physical Verification & Permanent Number Assignment:**
   - Check every individual document checkbox, enter a unique court permanent case number (e.g., `OS/125/2026`), and click **Verify & Assign Permanent Case Number**.
   - Confirm PRG redirect to **Completed Scrutiny** (`/scrutiny/completed.php`), showing the assigned permanent number, preserved temporary number, verified document count, and status `Verified — Ready for Dispatch`.
6. **Dispatch Blocking & Same-Court Bench Clerk Routing:**
   - Attempt to scan or dispatch an unverified bundle -> confirm error (`Scrutiny verification and permanent case number assignment are required before dispatching`).
   - Click **Dispatch (QR Scan)** on the verified bundle -> confirm same-court **Bench Clerk Section** is selected/available, while non-route sections (Copy, Steno, Store Room, other courts) are rejected.
   - Confirm **Other** destination remains selectable with optional `Specify Destination` remarks.
   - Confirm dispatch to Bench Clerk -> bundle becomes `IN_TRANSIT`.
7. **Bench Clerk Receipt Acknowledgement:**
   - Sign in as same-court Bench Clerk Staff, open **Receive** (`/movement/receive.php`), scan the bundle QR, inspect that both Permanent Case Number and Temporary Case Number + `Scrutiny Status: Verified` appear, and click **Confirm Received**.
   - Confirm **Completed Scrutiny** reflects `Verified — Received by Next Section`.

---

## 2. Read-Only PostgreSQL Audit Queries (`judicial_track_dev`)

Run via `psql` against `judicial_track_dev`:

```sql
-- Verify applied migrations and base tables
SELECT version, applied_at FROM schema_migrations ORDER BY version;

-- Inspect recent scrutiny records and document verification snapshots
SELECT sr.scrutiny_record_id, c.temporary_case_number, c.permanent_case_number,
       sr.verification_status_code, sr.verified_document_count, sr.total_document_count,
       sr.is_initial_numbering, sr.verified_at
FROM scrutiny_records sr
JOIN cases c ON c.case_id = sr.case_id
ORDER BY sr.scrutiny_record_id DESC
LIMIT 20;

-- Inspect any open or resolved scrutiny discrepancies
SELECT sd.discrepancy_id, c.temporary_case_number, sd.discrepancy_type_code,
       sd.status_code, sd.reported_at, sd.resolved_at
FROM scrutiny_discrepancies sd
JOIN cases c ON c.case_id = sd.case_id
ORDER BY sd.discrepancy_id DESC
LIMIT 20;

-- Verify Phase 09 audit events
SELECT audit_log_id, action_type, target_table, target_id, occurred_at, new_values
FROM audit_logs
WHERE category = 'SCRUTINY'
   OR action_type = 'INCOMPLETE_SCRUTINY_DISPATCH_REJECTED'
ORDER BY audit_log_id DESC
LIMIT 30;
```

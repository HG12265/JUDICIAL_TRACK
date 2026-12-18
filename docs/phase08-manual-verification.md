# JUDICIAL TRACK — Phase 08 Manual Verification Guide

**Phase Scope:** Sealing Section Processing (`Receive -> Mark Sealed -> Dispatch to Scrutiny`) and Scrutiny Receipt Acknowledgement.

---

## 1. Windows Application Startup & Database Readiness

```powershell
php scripts/migrate.php --env=dev
php scripts/check_database.php --env=dev
php -S localhost:8000 router.php
```

Before starting manual verification on `judicial_track_dev`:
1. Confirm `17` applied migrations (`017_phase08_sealing_records.sql` applied cleanly).
2. Confirm `51` public base tables including `bundle_sealing_records`.

---

## 2. Step-by-Step Verification Checklist

1. **Configure Test Court, Sealing & Scrutiny Sections:**
   - Sign in as **Super Admin** (`/admin/dashboard.php`).
   - Create or select an active test court (e.g., `TEST COURT`) with one active `SEALING` section and one active `SCRUTINY` section.
2. **Prepare Authorised Staff Accounts (Single Active Role Per User):**
   - One active **Common Filing Staff** user.
   - One active **Sealing Staff** user (`SECTION_STAFF` or `TABLE_STAFF` assigned to the test court's Sealing Section).
   - One active **Scrutiny Staff** user (`SECTION_STAFF` or `TABLE_STAFF` assigned to the same court's Scrutiny Section).
3. **Register & Print Case Bundle QR:**
   - Sign in as Common Filing Staff (`/filing/cases/create.php`), register a test case targeting the test court and Sealing Section, click **Register Case and Create Bundle & Document QR**, then open **QR Print** (`/filing/cases/index.php`).
4. **Common Filing Dispatch to Sealing:**
   - Open `/movement/dispatch.php`, scan the Bundle QR (webcam, local QR image upload, or token entry), verify destination prefills the test court's Sealing Section, and click **Confirm Dispatch**.
   - **Expected:** Status becomes `IN_TRANSIT`; custody stays `Common Filing Section`.
5. **Sealing Dashboard & Incoming Receipt:**
   - Sign in as Sealing Staff (`/section/dashboard.php` or `/table/dashboard.php`). Confirm sidebar dynamically shows `Receive`, `Dispatch`, `Incoming Files`, `Pending Sealing`, `Sealed Bundles`, `Dispatched Files`, and `Movement History`.
   - Confirm `Incoming Files` card shows `1`. Open `/movement/receive.php`, scan the Bundle QR, verify arriving metadata, and click **Confirm Received**.
   - **Expected:** Custody updates to Sealing Section and `Pending Sealing` increments to `1`.
6. **Verify Unsealed Bundle Cannot Dispatch:**
   - Before sealing, open `/movement/dispatch.php` as Sealing Staff and scan the unsealed Bundle QR.
   - **Expected:** Scanner rejects unsealed dispatch (`Pending Sealing`) and blocks both internal Scrutiny dispatch and external `Other` bypass (`UNSEALED_BUNDLE_DISPATCH_REJECTED` audited).
7. **Pending Sealing List (`/sealing/pending.php`):**
   - Open `/sealing/pending.php` and verify the received case bundle appears (without showing individual documents as separate bundles). Search by temporary case number or bundle reference.
8. **Physical Sealing Confirmation (`/sealing/confirm.php`):**
   - Click **Mark Sealed**. Confirm read-only temporary case number, bundle reference, document count, custody, and receipt reference display cleanly without manual staff/timestamp entry fields.
   - Optionally enter sealing remarks and click **Confirm Sealing**.
   - **Expected:** Redirects via PRG to `/sealing/sealed.php?sealed=<id>` showing `Sealing Confirmed` and `Sealed — Ready for Dispatch`.
9. **Sealed Bundles List (`/sealing/sealed.php`) & Duplicate Protection:**
   - Confirm the sealed bundle displays **Sealed By**, **Sealed Date & Time (IST)**, **Current Custody**, and **`Sealed — Ready for Dispatch`**.
   - Attempting to revisit `/sealing/confirm.php?id=<bundle_id>` or resubmit rejects duplicate sealing (`DUPLICATE_SEALING_REJECTED`).
10. **Dispatch Sealed Bundle to Same-Court Scrutiny (`/movement/dispatch.php`):**
    - Click **Dispatch (QR Scan)** from Sealed Bundles (or dashboard) and scan the sealed Bundle QR.
    - **Expected:** `Sent To` pre-fills the same court's active Scrutiny Section (and asks for explicit choice if >1 Scrutiny Sections exist; displays configuration error if none exists). Non-Scrutiny normal destinations (`Bench Clerk`, `Copy`, `Steno`, `Store Room`) and unrelated courts are disallowed.
    - Click **Confirm Dispatch**. **Expected:** Sealed Bundles status becomes **`Sealed — In Transit`**; verified custody remains Sealing Section until Scrutiny acknowledges receipt.
11. **Other Destination Verification:**
    - For a sealed bundle in Sealing custody, select `Other (External / Custom Destination)` on `/movement/dispatch.php` (leave optional `Specify Destination` empty or enter a custom destination note) and confirm dispatch -> records `DISPATCHED_EXTERNAL` without creating fake courts/sections or auto-confirming receipt.
12. **Scrutiny QR Receipt Acknowledgement:**
    - Sign in as the court's Scrutiny Staff, verify bundle appears in **Incoming Files** (`/movement/incoming.php`), scan the physical Bundle QR on `/movement/receive.php`, and click **Confirm Received**.
    - **Expected:** Custody updates to Scrutiny Section, `permanent_case_number` remains unassigned (`Not Assigned`), `Sealed Bundles` updates to **`Sealed — Received by Next Section`**, and **Movement History** preserves the full chronology.
13. **Automated Regression Verification:**
    - Run `php tests/run_all.php` and confirm **0 failed** across Phases 01–08.

---

## 3. PostgreSQL Verification Queries

Run against `judicial_track_dev`:

```sql
-- 1. Inspect immutable sealing completion records
SELECT bsr.sealing_record_id, cb.bundle_reference_number, c.temporary_case_number,
       c.permanent_case_number, cb.sealing_status, cb.current_movement_status,
       s.section_name AS sealed_section, st.full_name AS sealed_by, bsr.sealed_at
FROM bundle_sealing_records bsr
JOIN case_bundles cb ON cb.bundle_id = bsr.bundle_id
JOIN cases c ON c.case_id = bsr.case_id
JOIN sections s ON s.section_id = bsr.sealing_section_id
JOIN staff st ON st.staff_id = bsr.sealed_by_staff_id
ORDER BY bsr.sealing_record_id DESC
LIMIT 20;

-- 2. Verify any legacy received bundles inside Sealing Sections awaiting review (zero fabricated sealing rows)
SELECT cb.bundle_id, cb.bundle_reference_number, c.temporary_case_number,
       cb.sealing_status, cb.current_movement_status
FROM case_bundles cb
JOIN cases c ON c.case_id = cb.case_id
JOIN sections sec ON sec.section_id = cb.current_section_id
JOIN section_types st ON st.section_type_id = sec.section_type_id
WHERE st.type_code = 'SEALING'
  AND cb.sealing_status = 'NOT_APPLICABLE'
  AND cb.current_movement_status = 'RECEIVED';

-- 3. Verify Sealing audit trail and immutability
SELECT audit_log_id, action_type, target_table, target_record_id, occurred_at
FROM audit_logs
WHERE action_type IN (
    'BUNDLE_SEALING_COMPLETED',
    'DUPLICATE_SEALING_REJECTED',
    'UNAUTHORISED_SEALING_DENIED',
    'UNSEALED_BUNDLE_DISPATCH_REJECTED'
)
ORDER BY audit_log_id DESC
LIMIT 30;
```

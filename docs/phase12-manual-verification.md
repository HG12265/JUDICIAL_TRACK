# JUDICIAL TRACK — Phase 12 Manual Verification Guide (Copy Section)

## 1. Environment & Migration Check (Windows PowerShell)
```powershell
php scripts/migrate.php --env=dev
php scripts/migrate.php --env=test
php scripts/check_database.php --env=dev
php -S localhost:8000 router.php
```
Expected: PostgreSQL 16.16, `Public Base Tables: 59`, `Applied Migrations: 22` (`022_phase12_copy_section_document_issues.sql`).

## 2. Configure Copy Section & Staff
1. Sign in as **Super Admin** (`/admin/dashboard.php`).
2. Create a **Copy Section** (`section_type = COPY`) inside your target court and optionally add work tables (e.g., `Copy Desk 1`, `Copy Desk 2`).
3. Create individual staff accounts with strictly one active role/assignment (`SECTION_STAFF` or `TABLE_STAFF` assigned to that Copy Section / Desk).

## 3. Register a 5-Document Case & Advance to Bench Clerk
1. Sign in as **Common Filing Staff**, register a new case with **5 individual documents**, and print the bundle + 5 document QR labels.
2. Complete the standard workflow: **Common Filing → Sealing (`Mark Sealed`) → Scrutiny (Verify & Assign Permanent Case No.) → Bench Clerk (Receive)**.

## 4. Dispatch & Receive Individual Documents (Multiple Simultaneous Issues)
1. Sign in as **Bench Clerk Staff** and click **Dispatch** (`/movement/dispatch.php`).
2. Scan **Document #1 QR**: verify item type is `Individual Document`, case number and document title display, and destination shows only same-court **Copy Section**. Confirm dispatch (`BENCH_TO_COPY_DOCUMENT`).
3. Scan **Document #2 QR** and dispatch independently to **Copy Section** (optionally a different work table).
4. Verify under `/bench/view.php?id=<case_id>`:
   - `Total Registered: 5`, `Present in Bundle: 3`, `Separately Issued: 2`, `Pending Reinsertion: 0`.
   - Parent bundle remains in Bench Clerk custody.
5. Sign in as **Copy Section Staff**: verify dashboard displays **Incoming Documents: 2**, **Documents in Current Custody: 0**, **Dispatched Documents in Transit: 0**.
6. Open **Receive** (`/movement/receive.php`), scan Document #1 and Document #2 QRs, and click **Confirm Received**.
7. Open **In My Custody** (`/movement/custody.php`): verify both documents appear with case number, document reference, type, name, parent bundle reference, received-from location, and IST timestamp.

## 5. Parent Bundle Movement With Detached Documents
1. From **Bench Clerk**, scan the **Bundle QR** and dispatch to same-court **Court Hall**.
2. Verify scanner summary shows `3 in bundle, 2 detached`.
3. Receive bundle at **Court Hall**: confirm Documents #1 and #2 stay at **Copy Section** while the 3 present documents move with the bundle.

## 6. Return Dispatch, Absent-Bundle Pending Reinsertion & Confirmation
1. From **Copy Section**, click **Dispatch**, scan **Document #1 QR**: verify destination prefills the concerned **Bench Clerk** (`COPY_DOCUMENT_TO_BENCH`). Confirm dispatch.
2. From **Bench Clerk** (while parent bundle is still at Court Hall), scan **Document #1 QR** in **Receive**:
   - Confirm `"Document placed back into the original case bundle."` checkbox is disabled with the bundle's Court Hall location notice.
   - Click **Confirm Received**: document status becomes `RETURNED_PENDING_REINSERTION`.
3. Return the parent bundle from **Court Hall** to **Bench Clerk**. Verify Document #1 stays `RETURNED_PENDING_REINSERTION` (never auto-reinserted).
4. Return **Document #2** from Copy Section and scan in **Bench Clerk Receive**: check `"Document placed back into the original case bundle."` and click **Confirm Received** → status becomes `RETURNED_TO_BUNDLE`.
5. Open `/bench/view.php?id=<case_id>` and click **Confirm Reinserted** beside Document #1 → status becomes `RETURNED_TO_BUNDLE`.

## 7. Database Verification SQL
```sql
-- Verify document temporary issue lifecycle
SELECT dti.doc_issue_id, d.document_title, dti.issue_status, dti.reinsertion_status,
       dti.destination_section_type_code, dti.issued_at, dti.destination_received_at,
       dti.return_dispatched_at, dti.returned_at, dti.reinserted_at
FROM document_temporary_issues dti
JOIN documents d ON d.document_id = dti.document_id
ORDER BY dti.doc_issue_id DESC LIMIT 20;

-- Verify document physical presence breakdown per bundle
SELECT cb.bundle_reference_number,
       COUNT(*) AS total_docs,
       COUNT(*) FILTER (WHERE d.physical_presence_status IN ('IN_BUNDLE','RETURNED_TO_BUNDLE')) AS in_bundle,
       COUNT(*) FILTER (WHERE d.physical_presence_status IN ('DETACHED_IN_TRANSIT','DETACHED_AT_SECTION')) AS detached,
       COUNT(*) FILTER (WHERE d.physical_presence_status = 'RETURNED_PENDING_REINSERTION') AS pending_reinsertion
FROM case_bundles cb
JOIN documents d ON d.bundle_id = cb.bundle_id
GROUP BY cb.bundle_reference_number
ORDER BY cb.bundle_reference_number DESC LIMIT 10;

-- Verify Phase 12 audit events
SELECT action_type, target_table, target_id, occurred_at
FROM audit_logs
WHERE action_type IN (
    'DOCUMENT_DISPATCHED_TO_COPY', 'COPY_DOCUMENT_RECEIVED',
    'COPY_DOCUMENT_RETURN_DISPATCHED', 'DOCUMENT_RETURN_RECEIVED',
    'DOCUMENT_REINSERTION_CONFIRMED', 'DOCUMENT_REINSERTION_PENDING',
    'UNAUTHORISED_DOCUMENT_MOVEMENT_DENIED'
)
ORDER BY occurred_at DESC LIMIT 30;
```

## 8. Regression Testing
```powershell
php tests/phase12/Phase12CopySectionTest.php
php tests/run_all.php
```

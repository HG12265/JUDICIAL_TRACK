# JUDICIAL TRACK — Phase 07 Manual Verification Guide

**Phase Scope:** Common QR Scanner, Dispatch, Receive, Mandatory Other Destination, Incoming/Dispatched Queues, Bundle/Document Movement Separation & Physical Custody Tracking Engine.

---

## 1. Windows Application Startup & Camera Deployment Setup

Start the application locally in PowerShell:

```powershell
php -S localhost:8000 router.php
```

Verify migrations and database connectivity before manual testing:

```powershell
php scripts/migrate.php --env=dev
php scripts/check_database.php --env=dev
php tests/run_all.php
```

### Browser Camera Requirements (Desktop, Laptop & Mobile)
- **Desktop / Laptop on `http://localhost:8000`:** Modern Chromium, Edge, and Firefox treat `http://localhost` and `http://127.0.0.1` as secure contexts (`window.isSecureContext === true`). Allow browser camera permission when prompted; select webcam from the camera dropdown.
- **Mobile Phone Accessing a PC Over LAN (`http://<PC-IP>:8000`):** Browsers block `navigator.mediaDevices.getUserMedia()` on non-localhost plain HTTP origins (`window.isSecureContext === false`). Do **not** disable browser security flags. Instead, place Apache/Nginx in front with a trusted local HTTPS certificate (e.g., an internal CA or `mkcert` certificate installed cleanly in the device trust store) and access `https://<host>/`.
- **Camera Fallback:** On workstations without a camera, use **Decode Local QR Image** (`#qr-file-input`, decoded 100% locally via `jsQR`) or a USB keyboard-wedge QR scanner in **Opaque QR Token Entry**.

---

## 2. Step-by-Step Verification Checklist (26 Points)

1. **Start Application:** Open `http://localhost:8000` and verify homepage and `/login.php` work cleanly.
2. **Prepare Test Environment:** Sign in as **Super Admin** (`/admin/dashboard.php`). Keep `judicial_track_dev` clean after testing or use dedicated synthetic manual test records.
3. **Configure Test Court & Sealing Section:** Under **Courts** and **Sections**, configure an active test court (e.g., `TEST COURT`) with an active `SEALING` section (and optionally `SCRUTINY` / `BENCH_CLERK` / `COPY` tables).
4. **Create Authorised Staff Accounts:** Create one active user for **Common Filing Staff** and one active user for the test court's **Sealing Section** (`SECTION_STAFF` or `TABLE_STAFF`), adhering strictly to one active role per user.
5. **Register Synthetic Case:** Sign in as Common Filing Staff, open **Register New Case** (`/filing/cases/create.php`), enter a unique temporary case number, select the test court & Sealing Section, and add 3 individual documents.
6. **Automatic QR Generation:** Click **Register Case and Create Bundle & Document QR**. Confirm redirect to **Registered Cases** (`/filing/cases/index.php`) with flash confirmation and active Bundle + 3 Document QR identities.
7. **Print QR Labels:** Click **QR Print** on Registered Cases to render the 4-label A4 sheet (1 Bundle + 3 Documents). Save as PDF or print cleanly.
8. **Open Dispatch Scanner & Scan Bundle QR:** Open **Dispatch** (`/movement/dispatch.php`) from the sidebar or dashboard; confirm camera scanner initializes automatically. Scan the physical/PDF Bundle QR (or decode saved QR PNG via local upload). Confirm displayed details show `Case Bundle`, prominent temporary case number, `3` documents, `Common Filing Section` verified custody, and **zero confidential party text**.
9. **Dispatch Common Filing → Sealing:** Confirm `Sent To` pre-fills the registered destination court and Sealing Section. Enter optional remarks and click **Confirm Dispatch**. Confirm redirect shows `Dispatch Confirmed`, `Sent From`, `Sent To`, dispatch timestamp, and `Status: IN TRANSIT`.
10. **Verify `IN_TRANSIT` State:** Open **Dispatched Files** (`/movement/dispatched.php`) as Common Filing Staff and confirm the case appears as **`IN TRANSIT`**.
11. **Verify Custody Unchanged Before Receipt:** Open **Case Details** (`/filing/cases/view.php?id=<id>`) while `IN TRANSIT`. Confirm `Current Physical Custody` still displays **Common Filing Section** (never pre-updated to Sealing!).
12. **Sign In as Sealing Staff:** Sign out of Common Filing and sign in as the assigned Sealing Staff user.
13. **Verify Incoming Files Queue:** Open **Incoming Files** (`/movement/incoming.php`) and confirm the dispatched case bundle appears cleanly with **`IN TRANSIT`** status and no one-click bypass button.
14. **Scan Arriving Bundle QR in Receive:** Open **Receive** (`/movement/receive.php`), allow/start camera (or upload local QR image), and scan the Bundle QR. Confirm arriving details show `Sent From: Common Filing Section`, Dispatching Staff, Dispatch Time, and authenticated Receiving Staff/Scope.
15. **Confirm Received:** Click **Confirm Received**. Confirm redirect to receipt confirmation card (`RECEIVED`).
16. **Verify Updated Custody:** Open **Movement Details** (`/movement/view.php?id=<mv_id>`) or **Case Details** and confirm `Current Physical Custody` is now updated to **Sealing Section** with IST timestamp and `movement_bundle_documents` snapshot listing all 3 documents.
17. **Verify Dispatch & Receipt Metadata:** Confirm **Movement History** (`/movement/history.php`) shows distinct Dispatching Staff + Dispatch Time and Receiving Staff + Receipt Time.
18. **Unauthorised Receiving Section Rejection:** Dispatch another registered bundle to Court A Sealing, then sign in as Court B Sealing or Scrutiny Staff and attempt to scan & receive it in `/movement/receive.php`. **Expected:** Denied with authorisation error; audit log records `UNAUTHORISED_MOVEMENT_DENIED`.
19. **Duplicate Dispatch Rejection:** While a bundle is `IN TRANSIT`, attempt to scan and dispatch the same bundle (or one of its attached documents) again. **Expected:** Rejected (`already IN TRANSIT`).
20. **Duplicate Receipt Rejection:** Scan an already-received bundle QR on `/movement/receive.php`. **Expected:** Rejected (`No active IN TRANSIT dispatch` / `ALREADY_RECEIVED`).
21. **Mandatory `Other` Destination:** On `/movement/dispatch.php`, select **Other (External / Custom Destination)**; verify `Specify Destination` textbox appears. Try submitting blank -> **Expected:** rejected. Enter `Forensic Lab Salem` and confirm dispatch -> **Expected:** status `DISPATCHED_EXTERNAL`, displayed clearly under Dispatched Files as `Other: Forensic Lab Salem (Pending acknowledgement)`, no fake court/section created, internal receipt scan rejected.
22. **Invalid QR Rejection:** Scan or submit a non-`JT1-...` string or raw numeric case ID on `/movement/dispatch.php` or `/movement/receive.php`. **Expected:** Clean format error without database exposure.
23. **Independent Document Movement Separation:** For a Bench Clerk case with 3 documents (verified in `test` or `BENCH_CLERK` → `COPY`), dispatch Document 1 individually to Copy Section and acknowledge receipt. **Expected:** Document 1 becomes `DETACHED_AT_SECTION` in Copy Section while the Bundle and Documents 2 & 3 remain in Bench Clerk custody; dispatching the Bundle to Court Hall moves ONLY Documents 2 & 3 (`movement_bundle_documents` snapshot), leaving Document 1 independent.
24. **Movement History Verification:** Open **Movement History** (`/movement/history.php`) and **Case Details** timeline; confirm all historical `IN_TRANSIT`, `DISPATCHED_EXTERNAL`, and `RECEIVED` events persist chronologically without overwriting prior moves.
25. **Browser & Mobile Camera Verification:** Confirm camera dropdown switching works on desktop/laptop webcam, camera tracks stop immediately after scan detection or leaving the page (`pagehide`), and mobile testing uses HTTPS when not on `localhost`.
26. **Run Complete Automated Regression Suite:** Run `php tests/run_all.php` and confirm **0 failed** across Phases 01–07.

---

## 3. PostgreSQL Audit Verification Queries

Run against `judicial_track_dev`:

```sql
-- 1. Active in-transit movements (should have 0 rows in movement_receipts)
SELECT m.movement_id, te.entity_kind, m.movement_status_code,
       m.destination_type, m.other_destination_text, m.dispatched_at
FROM movements m
JOIN tracked_entities te ON te.tracked_entity_id = m.tracked_entity_id
WHERE m.movement_status_code IN ('IN_TRANSIT', 'DISPATCHED_EXTERNAL')
ORDER BY m.dispatched_at DESC;

-- 2. Verify physical bundle snapshot vs detached documents
SELECT m.movement_id, mbd.document_id, mbd.presence_at_dispatch
FROM movement_bundle_documents mbd
JOIN movements m ON m.movement_id = mbd.movement_id
ORDER BY m.movement_id DESC, mbd.document_id ASC
LIMIT 25;

-- 3. Verify custody history and audit records
SELECT custody_event_id, tracked_entity_id, event_type, custody_section_id, custody_table_id, verified_at
FROM custody_history
ORDER BY custody_event_id DESC
LIMIT 20;

SELECT audit_log_id, module_code, action_type, target_table, target_record_id, occurred_at
FROM audit_logs
WHERE module_code IN ('DISPATCH_RECEIPT', 'QR_IDENTITY')
ORDER BY audit_log_id DESC
LIMIT 20;
```

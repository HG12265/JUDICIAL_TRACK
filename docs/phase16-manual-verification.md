# Phase 16 — Record Section & Store Room Manual Verification Guide

**Scope:** QR-based physical case bundle archival storage, Room → Rack → Shelf → Position tracking, relocation, retrieval, and return.  
**On Hold (Untouched):** Phase 15 (Miscellaneous Section) and Staff QR Login.  
**Excluded:** Judicial disposal orders, legal retention period calculations, automatic destruction/deletion.

---

## 1. Configuration
1. Sign in as **Super Admin** → `/admin/sections/index.php` and create a **Record Section** (`RECORD_SECTION`) and/or **Store Room** (`STORE_ROOM`) for the court.
2. Assign individual staff accounts (`SECTION_STAFF` or `TABLE_STAFF`, 1 user = 1 active role = 1 active assignment).
3. Open **Storage Locations** (`/storage/locations.php`) and add:
   - Room (e.g., `RM-01` / `Room 01`)
   - Rack (e.g., `RK-01` / `Rack 01`)
   - Shelf (e.g., `SH-01` / `Shelf 01`)
   - Optional exclusive Position (e.g., `POS-01` / `Position 01`)

## 2. Exact Application URLs
- Storage Locations: `/storage/locations.php`
- Pending Storage Queue: `/storage/pending.php`
- Stored Bundles & Location Search: `/storage/stored.php`
- Retrieved Bundles: `/storage/retrieved.php`
- Assign / Relocate Storage Location: `/storage/assign.php?bundle_id=<id>` (or `&mode=relocate`)
- Dispatch / Receive QR: `/movement/dispatch.php`, `/movement/receive.php`

## 3. End-to-End Storage Workflow
1. **Bench Clerk** opens `/movement/dispatch.php`, scans a complete permanently numbered Bundle QR, selects **Record Section** or **Store Room**, and confirms dispatch.
2. **Storage Staff** opens `/movement/receive.php`, scans Bundle QR, and clicks **Confirm Received**. Status becomes **Received — Pending Storage Location**.
3. Open `/storage/pending.php` → **Assign Storage Location**, select Room → Rack → Shelf (and optional Position), and click **Confirm Storage Location**. Status becomes **Stored**.
4. Search `/storage/stored.php` by Permanent Case No., Temp Case No., Bundle Ref, Room, Rack, Shelf, or Position.
5. Click **Relocate** to move a stored bundle to a different shelf/position (previous location history is preserved; no artificial section-to-section movement is created).
6. Retrieve and dispatch back to the concerned **Bench Clerk** via `/movement/dispatch.php`. On return receipt at storage, status becomes **Returned — Pending Storage Location** and the previous shelf is suggested if still active.

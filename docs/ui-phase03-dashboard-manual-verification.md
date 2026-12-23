# JUDICIAL TRACK — UI Phase 03 Manual Verification Checklist
**Super Admin District-Wide Case Bundle Monitoring Dashboard**

## 1. Access & Layout Verification
1. Sign in as **Super Admin** and open `/admin/dashboard.php`.
2. Confirm the **Recent Administrative Activities** panel is completely removed from `/admin/dashboard.php`.
3. Confirm the dedicated **Audit Logs** page (`/admin/audit/index.php`) remains accessible from the sidebar and intact.
4. Confirm subtitle reads: *"Monitor cases, physical bundles and document movement across all configured courts."*

## 2. Statistics & Reconciliation
1. Check all **6 Administrative Overview** cards display live PostgreSQL values:
   - Total Registered Cases, Configured Courts, Total Sections, Physical Work Tables, Staff Members, User Accounts.
2. Check all **4 Physical Bundle Tracking** cards:
   - `In Section Custody`, `In Transit`, `Stored Bundles`, `External Dispatches`.
   - Confirm `In Section Custody + In Transit + Stored Bundles + External Dispatches = Total Physical Bundles`.
3. Click each tracking card and verify the slide-over drawer opens with the matching filtered bundle list.

## 3. Global Case Search
1. Enter a **Temporary Case Number**, **Permanent Case Number**, or **Bundle Reference** in **Locate a Case Bundle** and press Enter or click **Search**.
2. Verify results show both Temporary and Permanent case numbers (`Not Assigned` badge when NULL), original vs. responsible court, current location/status, and IST timestamp.
3. Click **Details** to confirm the read-only drawer opens with Case Info, Physical Location (plus Room/Rack/Shelf/Position when stored), Document Summary, Document List, and Movement History (IST).

## 4. Common Filing & Court/Section/Table Drill-Down
1. Verify **District Common Filing Section** appears once independently (never duplicated inside individual courts).
2. Click **View Sections** on any court in **Court & Section Bundle Tracker**.
3. Verify zero-count sections appear and the section subtotal matches the court's **Bundles in Custody** count.
4. Click **Work Tables**, **Bundles**, and **Documents** to inspect table-level counts (including **Section Custody — No Work Table** if direct section items exist) and separately held documents.

## 5. Excel (.xlsx) & PDF (.pdf) Exports
1. Click **Download Report → Excel (.xlsx)** and **PDF (.pdf)** from the tracker toolbar and inside the drawer.
2. Verify `.xlsx` opens cleanly in Excel with navy headers, frozen header row, auto-filters, leading zeros preserved, and full matching record count.
3. Verify `.pdf` renders print-ready A4 layout with repeating headers, page numbers, and total record count.
4. **Unicode/Tamil PDF note:** `.xlsx` preserves full UTF-8 Tamil Unicode natively. Standard PDF Type1 Helvetica supports ASCII/Latin-1; if full Tamil glyph embedding in PDF is needed later, install `mpdf/mpdf` via Composer.

## 6. Auto-Refresh & Mobile Responsiveness
1. Wait 30 seconds and confirm **Last updated: ... IST** refreshes smoothly without clearing search text, filters, expanded courts, or open drawer.
2. Switch browser tabs and return to confirm polling pauses while hidden and resumes on return.
3. Check mobile widths (`360px`, `390px`, `412px`) and tablet (`768px`) for zero page-level horizontal scrolling, readable court cards, and full-screen drawer with easy Close button.

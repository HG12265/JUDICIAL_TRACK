# Phase 14 — Court-to-Court Physical Case Bundle Transfer Manual Verification Guide

**Scope:** Unified bidirectional physical case bundle transfer between courts routed strictly through sending and receiving **Scrutiny (Sheristadar)** Sections.  
**Excluded:** Permanent/Temporary transfer radio buttons, approval workflows, hearing management, Steno divisions, or Phase 15+ workflows.

---

## 1. Required Organisational Setup
- At least **two active courts** (e.g., Court A and Court B), each with:
  - Active **Scrutiny (Sheristadar)** Section
  - Active **Bench Clerk** Section
- Individual staff accounts (1 user = 1 active role = 1 active assignment).
- A permanently numbered case bundle held in **Court A Bench Clerk** verified custody with **all registered documents physically inside the bundle**.

## 2. Exact Application URLs
- Dispatch (QR Scan): `/movement/dispatch.php`
- Receive (QR Scan): `/movement/receive.php`
- Scrutiny Transfer Queues: `/scrutiny/transfers.php?queue=READY`, `?queue=PENDING_VERIFICATION`, `?queue=VERIFIED`
- Receiving Document Verification: `/scrutiny/transfer_verify.php?id=<transfer_id>`
- Shared Transfer History: `/transfers/index.php`
- Transfer Timeline Details: `/transfers/view.php?id=<transfer_id>`

## 3. Complete 7-Step Transfer Procedure
1. **Court A Bench Clerk** opens `/movement/dispatch.php`, scans Bundle QR, selects same-court **Scrutiny — Court Transfer**, and confirms dispatch.
2. **Court A Scrutiny** opens `/movement/receive.php`, scans Bundle QR, and clicks **Confirm Received**. Bundle appears under **Ready for Court Transfer**.
3. **Court A Scrutiny** opens `/movement/dispatch.php`, scans Bundle QR, selects **Destination Court (Court B)** and **Destination Scrutiny Section**, enters mandatory **Transfer Reason**, and confirms dispatch.
4. **Court B Scrutiny** opens `/movement/receive.php`, scans Bundle QR, and clicks **Confirm Received**. `current_court_id` updates to Court B while `original_court_id`, `permanent_case_number`, and QR identities stay unchanged.
5. **Court B Scrutiny** opens `/scrutiny/transfers.php?queue=PENDING_VERIFICATION` → **Verify Bundle**, physically checks every document (all checkboxes start unchecked), and clicks **Confirm Document Verification**.
6. **Court B Scrutiny** opens `/movement/dispatch.php`, scans Bundle QR, selects **Court B Bench Clerk**, and confirms dispatch.
7. **Court B Bench Clerk** opens `/movement/receive.php`, scans Bundle QR, and clicks **Confirm Received**. Transfer status becomes **Transfer Completed** and the case appears in Court B Bench Clerk's **My Cases** and **In My Custody**.

## 4. Negative & Edge Checks
- **Incomplete Bundle:** Detach a document to Copy Section or leave `RETURNED_PENDING_REINSERTION` → verify transfer initiation is blocked.
- **Missing Transfer Reason:** Empty or whitespace-only reason during Step 3 → rejected server-side.
- **Direct Cross-Court Bench Transfer:** Court A Bench Clerk attempting to dispatch directly to Court B Bench Clerk → rejected.
- **Discrepancy Handling:** Mark a document missing during Step 5 → onward dispatch blocked until discrepancy is resolved and all documents are verified.
- **Repeated Transfer:** Repeat Court B → Court A (or Court C) → each transfer creates its own unique `TR-YYYY-XXXXXX` record and fresh verification.
- **Other Bypass:** Attempting to use **Other** destination during an active transfer → blocked.

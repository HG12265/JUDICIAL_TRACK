# Phase 13 — Steno Section Manual Verification Guide

**Scope:** QR-Based Physical Case Bundle Movement Tracking between the Bench Clerk Section and same-court **Civil Steno** (`CIVIL`) / **Crime Steno** (`CRIME`) sections.  
**Excluded:** Judgement drafting, typing tasks, questioning logs, hearing management, or individual document QR movements through Steno.

---

## 1. Configure Steno Sections (Super Admin)
1. Log in as **Super Admin** (`/login.php`).
2. Open **Organisation Management → Sections** (`/admin/sections/index.php`).
3. Select a court, choose **Section Type = Steno Section**, and select **Steno Division**:
   - **Civil Steno — Civil Judgement** (`CIVIL`)
   - **Crime Steno — Criminal Questioning / Judgement** (`CRIME`)
4. Optionally add one or more physical work tables under **Tables** (`/admin/tables/index.php`).
5. Create individual staff accounts and assign **exactly one active role & assignment** (`SECTION_STAFF` or `TABLE_STAFF`) to the Civil Steno or Crime Steno section/table.

## 2. Verify Steno Dashboard & Sidebar
1. Sign in as Civil Steno Staff (`/section/dashboard.php`) and Crime Steno Table Staff (`/table/dashboard.php`).
2. Confirm header displays:
   - Assigned Court, Section Name, Division (`Civil Steno — Civil Judgement` / `Crime Steno — Criminal Questioning / Judgement`), and Work Table (for Table Staff).
3. Confirm strictly **3 summary cards**:
   - **Incoming Files**
   - **Files in Current Custody**
   - **Dispatched Files in Transit**
4. Confirm **Receive** and **Dispatch** action buttons are visible and **In My Custody** is in the sidebar.
5. Confirm **zero** judgement, typing, questioning, or hearing menu items/cards exist.

## 3. Bench Clerk → Civil / Crime Steno Round-Trip
1. Sign in as **Bench Clerk Staff** holding a permanently numbered bundle.
2. Open **Dispatch** (`/movement/dispatch.php`) and scan the **Case Bundle QR**.
3. Verify the 4 document counts are shown:
   - **Total Registered Documents**
   - **Present in Bundle**
   - **Separately Issued**
   - **Pending Reinsertion**
4. Verify destination dropdown shows same-court **Civil Steno `[Civil Judgement]`** / **Crime Steno `[Criminal Questioning / Judgement]`** (and never another court's Steno).
5. Dispatch to Civil Steno (or Crime Steno Desk 1). Confirm custody stays at Bench Clerk while status is **IN_TRANSIT**.
6. Sign in as the addressed **Steno Staff**, open **Receive** (`/movement/receive.php`), scan the bundle QR, and click **Confirm Received**.
   - Verify custody updates to Steno, responsible Bench Clerk remains unchanged, and the bundle appears under **In My Custody** (`/movement/custody.php`).
7. Return the bundle from Steno: open **Dispatch** (`/movement/dispatch.php`), scan the bundle QR, confirm destination is pre-filled and locked to the concerned Bench Clerk (and desk, if applicable), and dispatch.
8. Sign in as the concerned **Bench Clerk Staff**, scan the bundle QR in **Receive**, and confirm receipt.
   - Verify the temporary issue closes as `RETURNED_TO_BENCH_CLERK`, custody returns to Bench Clerk, and the permanent case number and QR identity remain unchanged.

## 4. Negative & Coexistence Checks
- Attempt to scan an **individual document QR** as Steno Staff in Dispatch or Receive → verify access is denied and `UNAUTHORISED_STENO_MOVEMENT_DENIED` is audited.
- Attempt to receive a **Civil Steno** dispatch as **Crime Steno** (or another work table/court) → verify access is denied.
- Detach a document to **Copy Section**, send the parent bundle to **Civil Steno**, return the document from **Copy Section** (status `RETURNED_PENDING_REINSERTION`), and return the bundle from **Civil Steno** → confirm document status is preserved and never silently marked reinserted.
- Select **Other** destination from Steno Dispatch → confirm external dispatch completes with `DISPATCHED_EXTERNAL` (destination text optional per Migration 016).

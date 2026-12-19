# JUDICIAL TRACK — Phase 11 Correction Manual Verification Checklist

Start the local server:

```powershell
php -S localhost:8000 router.php
```

Confirm migrations are applied:

```powershell
php scripts/migrate.php --env=dev
php scripts/check_database.php --env=dev
```

## 1. Verify Removed Hearing Features & Routes
1. Sign in as **Bench Clerk Staff**: verify the sidebar has **no** `COURT HEARINGS` group, **no** `Scheduled Hearings`, and **no** `Hearing History`.
2. Sign in as **Court Admin**: verify `Monitoring` shows `Court Activity` only (no hearing links).
3. Visit `/hall/hearings.php`, `/hall/history.php`, `/hall/record.php`, and `/hall/custody.php` directly in the browser: verify each returns **HTTP 404 Not Found**.
4. Open `/bench/cases.php`, `/bench/custody.php`, and `/bench/view.php?id=...`: confirm no hearing dates, outcome columns, disposal confirmation controls, or Panel E2 appear.

## 2. Verify Simplified Court Hall Dashboard & Navigation
1. Sign in as **Court Hall Staff** (`SECTION_STAFF` or `TABLE_STAFF`).
2. Verify dashboard stat cards display only:
   - **Incoming Files**
   - **Files in Current Custody**
   - **Dispatched Files in Transit**
3. Verify primary header buttons are **Receive** and **Dispatch**.
4. Verify sidebar navigation shows:
   - **Overview**: Dashboard, My Section (or My Work Table), Physical Work Tables (section), Staff Directory (section) / My Assignment (table)
   - **File Movement**: Receive, Dispatch, Incoming Files, In My Custody (`/movement/custody.php`), Dispatched Files, Movement History
   - **Account**: Account Settings, Logout

## 3. Verify Physical Round-Trip Without Hearing Entry
1. Sign in as **Bench Clerk Staff**, open **Dispatch** (`/movement/dispatch.php`), scan the bundle QR, select same-court **Court Hall Section**, and confirm dispatch (`BENCH_TO_COURTHALL`).
2. Sign in as **Court Hall Staff**, open **Receive** (`/movement/receive.php`), scan the same bundle QR, and click **Confirm Received**.
3. Open **In My Custody** (`/movement/custody.php`): verify the bundle appears in Court Hall custody.
4. Open **Dispatch** (`/movement/dispatch.php`), scan the same bundle QR, verify the destination prefills the concerned Bench Clerk (and work table if applicable) with **no hearing input required**, and confirm dispatch (`COURTHALL_TO_BENCH`).
5. Sign in as the concerned **Bench Clerk Staff**, open **Receive** (`/movement/receive.php`), scan the bundle QR, and click **Confirm Received**.
6. Verify:
   - Temporary issue status is `RETURNED_TO_BENCH_CLERK`.
   - Bundle returns to **In My Custody** (`/bench/custody.php`).
   - Original QR tokens and permanent case number remain unchanged.
   - `Movement History` records the full timestamped trail.

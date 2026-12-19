# JUDICIAL TRACK — Phase 11 Manual Browser Verification Checklist

Follow these steps after starting the development server:

```powershell
php -S localhost:8000 router.php
```

Ensure both databases have Migration 020 applied:

```powershell
php scripts/migrate.php --env=dev
php scripts/migrate.php --env=test
php scripts/check_database.php --env=dev
```

## 1. Concerned Bench Clerk Dispatches Bundle to Court Hall
1. Sign in as **Bench Clerk Staff** (`SECTION_STAFF` or `TABLE_STAFF` assigned to a court's `BENCH_CLERK` section).
2. Confirm a permanently numbered verified case exists under **My Cases** / **In My Custody** (`/bench/cases.php`, `/bench/custody.php`).
3. Click **Dispatch (QR Scan)** (`/movement/dispatch.php`), scan the bundle QR, select same-court **Court Hall Section**, and confirm dispatch (`BENCH_TO_COURTHALL`).

## 2. Court Hall Receipt & Custody Verification
1. Sign in as **Court Hall Staff** (`SECTION_STAFF` or `TABLE_STAFF` assigned to `COURT_HALL`).
2. Inspect dashboard summary cards (`Incoming Files`, `Cases in Court Hall Custody`, `Today's Hearings`, `Bundles Ready for Return`) and sidebar navigation (`Cases in Custody`, `Today's Hearings`, `Hearing History`).
3. Open **Receive File** (`/movement/receive.php`), scan the arriving bundle QR, and acknowledge physical receipt.
4. Open **Cases in Custody** (`/hall/custody.php`): verify the bundle appears under `Awaiting Proceeding / Ready for Return` and confirm receipt alone did **not** create any synthetic hearing entry.

## 3. Hearing Outcome Recording & Adjournment
1. Click **Record Outcome** (`/hall/record.php?bundle_id=...`).
2. Select **Adjourned**, choose a valid **Next Hearing Date** (or check **Next Hearing Date Pending / To Be Fixed**), enter remarks, and click **Save Hearing Outcome**.
3. Confirm physical custody remains in **Court Hall** and original QR identities / Permanent Case Number remain intact.
4. Open **Today's Hearings** (`/hall/hearings.php`) and **Hearing History** (`/hall/history.php`) to confirm scheduled dates, recorded proceedings, and audit timestamps are clearly separated.

## 4. Court Hall Return Dispatch & Bench Clerk Receipt
1. Open **Dispatch Return (QR Scan)** (`/movement/dispatch.php`) from Court Hall.
2. Scan the bundle QR and verify **Current Visit Hearing** displays the recorded outcome (`Recorded: Adjourned`).
3. Verify the return destination is restricted to the concerned Bench Clerk section (and specific Bench Clerk work table when applicable). Confirm dispatch.
4. Sign back in as the concerned **Bench Clerk Staff**, open **Receive File** (`/movement/receive.php`), scan the returning bundle QR, and confirm receipt.
5. Open **Case Details** (`/bench/view.php?id=...`) and verify Panel **E2. Court Hall Hearing Proceedings & Case Outcome** shows the adjournment date and chronological proceedings alongside Panel **F1** and **F2**.

## 5. Multiple Hearings, Administrative Return & Final Disposal Guardrails
1. Re-issue the same bundle with its original QR token to Court Hall a second time on the same day, receive it, and record **Judgment Reserved** (`JUDGMENT_RESERVED`) — confirm the case remains **Active / Pending** (not auto-disposed).
2. Return another bundle from Court Hall **without** recording any hearing entry (administrative return) and verify no synthetic `case_hearings` row is created.
3. Verify **Table Staff** (`TABLE_STAFF`) in Court Hall sees the notice that **Final Disposal Confirmation requires Section Staff authority** and cannot confirm `FINAL_DISPOSAL`.
4. Sign in as **Court Hall Section Staff** (`SECTION_STAFF`), select **Final Disposal Confirmation**, enter a mandatory **Order / Proceeding Reference**, confirm the disposal date and confirmation checkbox, and save.
5. Return the disposed bundle to the concerned Bench Clerk, confirm receipt, and verify under `/bench/cases.php?case_status=DISPOSED` and `/bench/view.php?id=...` that the case displays **Disposed — Pending Storage** and cannot be re-issued to Court Hall.

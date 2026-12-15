# JUDICIAL TRACK — Phase 06 Manual Verification Guide (Simplified Workflow)

**Phase Scope:** Single-Button Case Registration with Automatic Bundle & Document QR Generation, Simplified Registered Cases (`Details` + `QR Print`), Print/Reprint Sheets, Secondary Preview & Physical Label Verification (Common Filing Section).

> **Important:** Phase 06 ends with QR identity generation, batch label sheet printing, and physical label placement verification. Operational QR scanning, Dispatch, and Receipt Acknowledgement belong to Phase 07.

---

## 1. Local Environment & Preconditions

Start the application server:

```powershell
php -S localhost:8000 router.php
```

Verify migration state, database health, and automated tests:

```powershell
php scripts/migrate.php --env=dev
php scripts/check_database.php --env=dev
php tests/run_all.php
```

1. Confirm `/vendor/autoload.php`, `/composer.json`, and `/composer.lock` return HTTP `403`.
2. Confirm QR generation and label printing work offline with zero third-party API network requests.

---

## 2. Simplified Common Filing Staff Workflow Verification

### A. Single-Button Registration & Automatic QR Generation
1. Sign in as an authorised **Common Filing Staff** user and verify automatic redirect to `/filing/dashboard.php`.
2. Navigate to **Register New Case** (`/filing/cases/create.php`).
3. Confirm there are four clean sections (`A. Basic Case Information`, `B. Destination Court Allocation`, `C. Individual Document Information`, `D. Review & Confirmation`) and **no manual bundle/volume inputs**.
4. Enter a unique Temporary Case Number, Case Subject/Description, select an Active Destination Court and Sealing Section, and add 3 individual documents.
5. Check the accuracy confirmation checkbox and click **Register Case and Create Bundle & Document QR**.
   - **Expected:** The button disables immediately and displays `Registering Case and Creating QR Codes...` to prevent accidental double submission.
   - **Expected:** Upon commit, you are redirected (`HTTP 302`) directly to **Registered Cases** (`/filing/cases/index.php`) showing:
     `Case registered successfully. Bundle and document QR codes have been generated.`
6. Verify back-button / duplicate submission protection: resubmitting a stale form token is rejected with an error and does not create duplicate cases, bundles, documents, or QR codes.

### B. Simplified Registered Cases & One-Click QR Print
7. On **Registered Cases** (`/filing/cases/index.php`), inspect the **Actions** column for the newly registered case:
   - **Expected:** Exactly two primary actions appear: **Details** and **QR Print**.
   - **Expected:** No **Correct** button, manual QR generation buttons, or print history buttons clutter the table.
8. Click **QR Print** for the 3-document case:
   - **Expected:** The printable A4 QR label sheet (`/filing/qr/print.php`) opens immediately containing **4 labels** (`1` Case Bundle label + `3` individual Document labels), all cleanly aligned with crisp black-on-white SVG QR codes and zero clipped/overlapping cards or confidential party text.
9. Click **Print / Save as PDF** (`#trigger-window-print`) to inspect print preview or save as PDF, then click **Back to Case Details**.
   - **Expected:** Opening/printing the sheet records `PRINT_REQUESTED` in history but keeps `label_affixed = FALSE` and keeps physical custody at `Common Filing Section (REGISTERED)`.

### C. Existing / Legacy Cases Without Complete QRs
10. For an older pre-existing Common Filing case that lacks one or more QR identities, click **QR Print** on **Registered Cases** or **Case Details**:
    - **Expected:** Via CSRF-protected POST, missing active QR identities are generated transactionally while preserving all existing QR identities unchanged, and the complete print sheet opens immediately.
    - **Expected:** Direct GET requests to `/filing/qr/print.php` return HTTP `405` and never generate QR identities.

### D. Case Details, Pre-Dispatch Correction & Secondary QR Tools
11. Click **Details** (`/filing/cases/view.php?id=<id>`):
    - **Expected:** Header actions are **Correct Registration**, **QR Print**, and **Back to Registered Cases**.
    - **Expected:** The primary page displays `Case Information`, `Destination & Custody`, `Physical Case Bundle Summary` (QR status `GENERATED` + IST timestamp), and `Registered Individual Documents & Active Index` (`JT-DOC-...`, status `GENERATED`) without cluttered inline generation/selection buttons.
12. Click **Correct Registration** (`/filing/cases/edit.php?id=<id>`):
    - Update the Case Subject / existing document description, add a 4th physical document, enter a Correction Reason, confirm, and save.
    - **Expected:** Existing Bundle QR and original 3 Document QR tokens remain completely unchanged; the newly added 4th document automatically receives its unique QR identity (`GENERATED`) in the same transaction.
13. Click **QR Print** from Case Details after adding the 4th document:
    - **Expected:** The label sheet now outputs **5 labels** (`1` Bundle + `4` Documents), reusing the original tokens for the bundle and first 3 documents.
14. Open the collapsible **QR Previews, Reprinting & Physical Label Verification** section inside Case Details:
    - Open any **Preview / Reprint** link (`/filing/qr/preview.php`) to scan/verify the opaque `JT1-<40 hex>` token with a phone camera or scanner, submit a **Reprint Original QR** with a reason (`>= 3` chars), or click **Confirm All Physical Labels Affixed**.
    - Open **Case QR Print History** (`/filing/qr/history.php?case_id=<id>`) to verify chronological `PRINT_REQUESTED`, `REPRINT_REQUESTED`, and `LABEL_AFFIXED_CONFIRMED` records.

### E. Security & Integrity Verification
15. Confirm Court Admin, Section Staff, Table Staff, Super Admin, and unauthenticated sessions are denied access to Common Filing QR endpoints (`403` / `302`).

---

## 3. PostgreSQL Verification Queries

Run against `judicial_track_dev`:

```sql
-- 1. Verify automatic QR coverage for newly registered cases (each bundle + doc has 1 ACTIVE QR)
SELECT c.case_id, c.temporary_case_number,
       EXISTS (SELECT 1 FROM qr_codes qb WHERE qb.tracked_entity_id = cb.tracked_entity_id AND qb.qr_status = 'ACTIVE') AS bundle_has_qr,
       (SELECT COUNT(*) FROM documents d WHERE d.bundle_id = cb.bundle_id) AS doc_count,
       (SELECT COUNT(*) FROM documents d
        JOIN qr_codes qd ON qd.tracked_entity_id = d.tracked_entity_id AND qd.qr_status = 'ACTIVE'
        WHERE d.bundle_id = cb.bundle_id) AS docs_with_qr
FROM cases c
JOIN case_bundles cb ON cb.case_id = c.case_id
ORDER BY c.case_id DESC
LIMIT 15;

-- 2. Verify strictly one active QR per tracked entity & one bundle per case
SELECT tracked_entity_id, COUNT(*) FROM qr_codes WHERE qr_status = 'ACTIVE' GROUP BY tracked_entity_id HAVING COUNT(*) > 1;
SELECT case_id, COUNT(*) FROM case_bundles GROUP BY case_id HAVING COUNT(*) > 1;

-- 3. Inspect print, reprint, and label affixation history
SELECT qph.print_history_id, qph.qr_id, qph.event_kind, qph.print_reason, u.username, qph.printed_at
FROM qr_print_history qph
JOIN users u ON u.user_id = qph.printed_by
ORDER BY qph.printed_at DESC
LIMIT 20;
```

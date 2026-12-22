# JUDICIAL TRACK — Staff QR Code Scan + Secret PIN Manual Verification Guide

## 1. Overview
This guide verifies the **Staff QR Code Scan + Secret PIN** authentication enhancement alongside the existing **Username & Password** login.

- Eligible roles: `COMMON_FILING_STAFF`, `SECTION_STAFF`, `TABLE_STAFF`.
- Privileged roles (`SUPER_ADMIN`, `COURT_ADMIN`) remain **Username & Password only**.
- QR-only login is strictly prohibited; a valid QR without the correct 6-digit Secret PIN never creates a session.
- **Phase 15 (Miscellaneous Section)** remains **ON HOLD**.

## 2. Deployment Requirements (LAN / Production)
- Serve the application over **HTTPS** on the court LAN so browsers allow `navigator.mediaDevices.getUserMedia()` for webcam/mobile QR scanning and set `Secure` session cookies.
- Optional server-side pepper: set `STAFF_QR_PIN_PEPPER` in `.env` (outside web root). Keep it backed up and unchanged after PIN enrolment.
- **Residual Risk Note:** A printed QR card can be photocopied or photographed. Security relies on keeping the 6-digit Secret PIN confidential, enforcing 5-attempt lockout (15 minutes), single-use challenges, and immediately revoking/reissuing lost cards.

## 3. Manual Test Checklist

### A. Super Admin QR Issuance & Printing
1. Sign in as **Super Admin** using Username & Password.
2. Open **User Management → User Accounts → Details** on an eligible staff member (`COMMON_FILING_STAFF`, `SECTION_STAFF`, or `TABLE_STAFF`).
3. Verify `SUPER_ADMIN` and `COURT_ADMIN` accounts display **Not Eligible for Staff QR Login**.
4. Click **Generate & Enable Staff QR** (confirm Admin password if prompted).
5. Verify status becomes `PENDING_PIN_SETUP`.
6. Click **Print Newly Issued QR Card** (opens `/admin/users/print_qr.php`).
7. Confirm the printable ID card shows **only** brand, QR code, staff name, employee code, and handling note — **no username, password, PIN, or raw token in the URL**.
8. Print the card.

### B. First-Time Secret PIN Enrolment
1. Sign in as the staff member using **Username & Password**.
2. Go to **Account Settings (`change-password.php`) → Staff QR & Secret PIN (`/account/qr-pin.php`)**.
3. Enter current account password, scan the issued Staff QR card (camera or USB scanner), enter a weak PIN like `123456` and confirm it is rejected.
4. Set a valid 6-digit PIN (leading zeros such as `048291` are supported) and submit.
5. Verify status changes to `ACTIVE`.
6. Sign out.

### C. Dual Login Verification
1. Open `/login.php`. Confirm **Username & Password** is the default active tab and the camera does **not** auto-start.
2. Switch to **QR Code & PIN** tab.
3. Click **Start Camera**, scan the printed Staff QR card (or use a USB keyboard scanner in the USB input field).
4. Confirm the neutral message `QR scanned. Enter your secret PIN.` appears without revealing your name/username.
5. Enter an incorrect PIN and confirm generic failure `Unable to sign in. Check your QR code and PIN.`.
6. Scan again and enter the correct 6-digit PIN. Confirm redirect to your assigned dashboard.

### D. QR Type Separation
1. Attempt to scan a **case bundle or document QR (`JT1-...`)** on the login page → confirm rejection.
2. Sign in and attempt to scan the **Staff QR card (`JT-STAFF-...`)** on **Dispatch / Receive / Storage** → confirm rejection.

### E. Lockout, Unlock, Reissue & Revocation
1. Enter the wrong PIN 5 consecutive times → confirm temporary lock (even the correct PIN fails).
2. As Super Admin, click **Unlock QR Login** → confirm staff can sign in again.
3. Click **Revoke QR** while the staff member has an active QR session → confirm their next page load terminates the session immediately.
4. Verify **Username & Password** login continues to work normally at all times.

### F. Automated Testing Status Note
Physical camera hardware scanning and physical USB keyboard-wedge QR scanner testing cannot be automated inside the CLI test runner and must be completed manually on the target court workstation.

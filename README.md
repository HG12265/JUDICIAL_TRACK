# JUDICIAL TRACK

**Judicial Case Bundle & Document Tracking System — Salem District Judiciary**

## Phase 01 — Homepage Presentation Layer

This repository contains the Phase 01 homepage foundation for **JUDICIAL TRACK**, an enterprise judicial administration platform designed for authorised judicial personnel across Salem District Judiciary.

### Scope of Phase 01

- Responsive navigation header (`index.php`)
- Two-column hero section with bespoke schematic SVG illustration (`assets/images/hero-bundle-tracking.svg`)
- System overview project scope strip (`33 Courts`, `9 Core Modules`, `Bundle & Document QR Tracking`)
- Six-card system capabilities grid
- Five-stage workflow diagram (`Register Case` → `Generate QR` → `Scan & Dispatch` → `Scan & Receive` → `Track Custody`)
- Authorised access banner and minimal institutional footer
- Phase 01 staff login placeholder route (`login.php`)

*Authentication, database connectivity (PostgreSQL), and functional modules are intentionally out of scope for Phase 01.*

### Technology Stack

- **Frontend:** HTML5, CSS3, Vanilla JavaScript (zero external CDN dependencies)
- **Backend Entry Layer:** PHP 8+
- **Planned Database:** PostgreSQL (future phases)

### Project Structure

```text
JUDICIAL_TRACK/
├── index.php
├── login.php
├── README.md
└── assets/
    ├── css/
    │   └── homepage.css
    ├── js/
    │   └── homepage.js
    ├── images/
    │   └── hero-bundle-tracking.svg
    └── icons/
        ├── brand-mark.svg
        ├── cap-access.svg
        ├── cap-audit.svg
        ├── cap-bundle.svg
        ├── cap-custody.svg
        ├── cap-document.svg
        ├── cap-records.svg
        ├── scope-courts.svg
        ├── scope-modules.svg
        ├── scope-qr.svg
        ├── step-custody.svg
        ├── step-dispatch.svg
        ├── step-qr.svg
        ├── step-receive.svg
        └── step-register.svg
```

### Local Verification Command

Run locally using the PHP built-in web server from the project root:

```bash
php -S localhost:8000
```

Then open `http://localhost:8000/` in a web browser.

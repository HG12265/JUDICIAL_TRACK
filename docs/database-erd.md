# JUDICIAL TRACK — Entity Relationship Diagram (Phase 02)

This document presents the complete relational Entity Relationship Diagram across all **48 domain tables** (plus `schema_migrations`).

## 1. Organisation, RBAC & User Scoping

```mermaid
erDiagram
    courts ||--o{ sections : "owns court-level"
    section_types ||--o{ sections : "classifies"
    sections ||--o{ section_sub_units : "contains"
    sections ||--o{ section_tables : "contains"
    section_sub_units ||--o{ section_tables : "specialises"

    staff ||--|| users : "has account"
    roles ||--o{ role_permissions : "grants"
    permissions ||--o{ role_permissions : "assigned via"
    users ||--o{ user_assignments : "holds"
    roles ||--o{ user_assignments : "defines scope"
    courts ||--o{ user_assignments : "scoped to court"
    sections ||--o{ user_assignments : "scoped to section"
    section_tables ||--o{ user_assignments : "scoped to table"
    users ||--o{ login_history : "logs"
```

## 2. Cases, Bundles, Documents, Copies & QR Registry

```mermaid
erDiagram
    courts ||--o{ cases : "original/current court"
    case_statuses ||--o{ cases : "status"
    staff ||--o{ cases : "files/verifies"

    tracked_entities ||--o| case_bundles : "CASE_BUNDLE"
    tracked_entities ||--o| documents : "DOCUMENT"
    tracked_entities ||--o| document_copies : "DOCUMENT_COPY"
    tracked_entities ||--o{ qr_codes : "carries token"
    qr_codes ||--o{ qr_print_history : "reprints"

    cases ||--|| case_bundles : "one physical bundle"
    case_bundles ||--o{ documents : "contains ordered"
    document_types ||--o{ documents : "classifies"
    documents ||--o{ document_copies : "copied as"

    case_bundles ||--o{ document_index_versions : "versions"
    document_index_versions ||--o{ document_index_entries : "lists"
    documents ||--o{ document_index_entries : "indexed in"
```

## 3. Dispatch, Receipt, Custody & Inter-Court Transfers

```mermaid
erDiagram
    tracked_entities ||--o{ movements : "dispatched in"
    movement_purposes ||--o{ movements : "purpose"
    movement_statuses ||--o{ movements : "status"
    section_types ||--o{ workflow_rules : "source/destination type"
    movement_purposes ||--o{ workflow_rules : "governs"

    movements ||--o| movement_receipts : "acknowledged by"
    movements ||--o{ custody_history : "records transition"
    movement_receipts ||--o{ custody_history : "verifies"
    tracked_entities ||--o{ custody_history : "custody ledger"

    cases ||--o{ court_transfers : "permanently transferred"
    courts ||--o{ court_transfers : "from/to court"
    movements ||--o| court_transfers : "transit record"
```

## 4. Special Judicial Workflows, Storage, Property, Retention & Audit

```mermaid
erDiagram
    cases ||--o{ adr_referrals : "referred to ADR"
    adr_referrals ||--o{ adr_proceedings : "tracks hearings"
    cases ||--o{ perusal_requests : "inspected via"
    cases ||--o{ records_requisitions : "temporarily requisitioned"
    cases ||--o{ administrative_requests : "PDJ/CJM request"

    sections ||--o{ storage_rooms : "operates"
    storage_rooms ||--o{ storage_racks : "contains"
    storage_racks ||--o{ storage_shelves : "contains"
    storage_shelves ||--o{ storage_locations : "positions"
    tracked_entities ||--o| storage_locations : "STORAGE_LOCATION"
    case_bundles ||--o{ storage_assignments : "placed in"
    storage_locations ||--o{ storage_assignments : "stores"
    storage_rooms ||--o{ inventory_checks : "audited via"

    tracked_entities ||--o| case_properties : "CASE_PROPERTY"
    cases ||--o{ case_properties : "exhibits/property"
    case_properties ||--o{ property_movements : "moves via"
    movements ||--|| property_movements : "tracks seal"

    retention_policies ||--o{ retention_reviews : "evaluates"
    cases ||--o{ retention_reviews : "reviewed for"
    retention_reviews ||--o{ destruction_approvals : "requests approval"
    destruction_approvals ||--o| destruction_records : "executed when APPROVED"
    users ||--o{ audit_logs : "audited actor"
```

# JUDICIAL TRACK — Data Dictionary (Phase 02)

This data dictionary documents all **48 domain tables** and **1 migration metadata table** (`schema_migrations`) defined across `database/migrations/001` through `008`.

---

## 1. Migration Metadata

| Table | Purpose |
|---|---|
| `schema_migrations` | Records applied SQL migration filenames, SHA-256 checksums, and UTC timestamps to prevent duplicate or altered re-execution. |

---

## 2. Organisation Hierarchy (5 Tables)

### `courts`
Represents up to 33 configurable courts under Salem District Judiciary without hardcoding official names prior to supply.
- **PK:** `court_id` (`SMALLSERIAL`)
- **Columns:** `court_code` (`VARCHAR(30)`, UNIQUE, NOT NULL), `court_name` (`VARCHAR(150)`, UNIQUE, NOT NULL), `display_order` (`SMALLINT`, CHECK 1..100, NOT NULL — auto-assigned on insert, preserved on edit), `is_active` (`BOOLEAN`), `created_at`, `updated_at` (`TIMESTAMPTZ`). Legacy `court_category` values are archived read-only in `court_category_archive` (Migration `029_remove_court_category.sql`).

### `section_types`
Catalogs canonical section roles (`COMMON_FILING`, `SEALING`, `SCRUTINY`, `BENCH_CLERK`, `COPY`, `STENO`, `MISCELLANEOUS`, `COURT_HALL`, `RECORD_SECTION`, `STORE_ROOM`).
- **PK:** `section_type_id` (`SMALLSERIAL`)
- **Columns:** `type_code` (`VARCHAR(50)`, UNIQUE), `type_name` (`VARCHAR(100)`, UNIQUE), `scope_level` (`DISTRICT` | `COURT`), `is_central_hub` (`BOOLEAN`), `description` (`TEXT`), `is_active` (`BOOLEAN`).

### `sections`
Stores the single district-level Common Filing Section (`court_id IS NULL`, `scope_level = 'DISTRICT'`) and court-specific sections (`court_id IS NOT NULL`, `scope_level = 'COURT'`).
- **PK:** `section_id` (`BIGSERIAL`)
- **Generated Column:** `scope_court_key` (`COALESCE(court_id::TEXT, 'DISTRICT')`) used in composite foreign keys to avoid `MATCH SIMPLE` NULL-bypass defects.
- **Phase 13 Workflow Rules & Purpose (Updated by Migration 024):** Steno Section is a single plain court-level section type with no further divisions (`steno_division` removed in Migration `024_remove_steno_divisions.sql`). Uses unified same-court `workflow_rules`: `BENCH_TO_STENO` (`STENO_PROCESSING`) and `STENO_TO_BENCH` (`STENO_RETURN`). Division-specific rules (`BENCH_TO_STENO_CIVIL`, `BENCH_TO_STENO_CRIME`, `STENO_CIVIL_TO_BENCH`, `STENO_CRIME_TO_BENCH`) are deactivated. Physical case bundle tracking only; no judgement/typing/questioning/hearing tables exist.
- **Phase 14 Inter-Court Transfer Tables (Migration 025):** Extends `court_transfers` non-destructively with `transfer_reference`, `bundle_id`, `transfer_reason`, full movement/receipt pointers, Bench assignment pointers, and unified transfer statuses (`INITIATED` → `IN_TRANSIT_TO_SOURCE_SCRUTINY` → `READY_FOR_COURT_TRANSFER` → `IN_TRANSIT_TO_DESTINATION_COURT` → `PENDING_TRANSFER_VERIFICATION` / `DISCREPANCY_RECORDED` → `TRANSFER_VERIFIED` → `IN_TRANSIT_TO_BENCH_CLERK` → `COMPLETED`), enforcing one active transfer per bundle (`uq_court_transfers_one_active_per_bundle`). Adds immutable `court_transfer_verifications` (`uq_ctv_one_verified_per_transfer`), immutable `court_transfer_document_checks`, and no-delete `court_transfer_discrepancies`. Adds purposes `COURT_TRANSFER_INIT` and `COURT_TRANSFER_DISPATCH` and rules `BENCH_TO_SCRUTINY_TRANSFER` (same-court) and `SCRUTINY_TO_SCRUTINY_TRANSFER` (cross-court).
- **Phase 16 Record Section & Store Room Storage (Migration 027):** Reuses `storage_rooms`, `storage_racks`, `storage_shelves`, `storage_locations`, and `storage_assignments` from Migration 006. Adds `is_active` on racks/shelves, `position_label` and `is_exclusive` on locations, `RETRIEVED_PENDING_DISPATCH` + `is_exclusive_slot` partial unique index on `storage_assignments`, `case_bundles.storage_status` / `latest_storage_assignment_id`, purposes `STORAGE_RETRIEVAL` / `STORAGE_RETURN`, and same-court rules `RECORD_TO_BENCH` / `STORE_TO_BENCH`. Phase 15 (Miscellaneous) and Staff QR Login remain ON HOLD.
- **Unique Indexes:** `uq_sections_single_district_type` enforces a single district-level Common Filing Section; `uq_sections_court_name` prevents duplicate section names per court.

### `section_sub_units`
Supports configurable section sub-disciplines (such as Steno Section specializations: Civil — Judgement, Crime — Questioning, Crime — Judgement).
- **PK:** `sub_unit_id` (`BIGSERIAL`), **FK:** `section_id -> sections(section_id)`.

### `section_tables`
Represents physical work tables inside sections, bound strictly to `(section_id, scope_court_key)`.
- **PK:** `table_id` (`BIGSERIAL`), **FKs:** `(section_id, scope_court_key) -> sections`, `(sub_unit_id, section_id) -> section_sub_units`.

---

## 3. Staff, Authentication & RBAC (7 Tables)

### `staff`
Master employee directory.
- **PK:** `staff_id` (`BIGSERIAL`), **Unique:** `employee_code`, `official_email`.

### `users`
Individual authentication credentials (one-to-one with `staff`). Stores salted password hashes (`length >= 60`), never plaintext passwords.
- **PK:** `user_id` (`BIGSERIAL`), **FK:** `staff_id -> staff(staff_id)` (UNIQUE, `ON DELETE RESTRICT`).

### `roles`
Defines hierarchical access roles (`SUPER_ADMIN`, `COURT_ADMIN`, `SECTION_STAFF`, `TABLE_STAFF`, `COMMON_FILING_STAFF`) and their permitted `scope_type`.
- **PK:** `role_id` (`SMALLSERIAL`), **Unique:** `role_code`, `(role_id, scope_type)`.

### `permissions`
Atomic capability codes grouped across the 9 core functional modules.
- **PK:** `permission_id` (`SMALLSERIAL`), **Unique:** `permission_code`.

### `role_permissions`
Junction table mapping roles to permissions.
- **PK:** `(role_id, permission_id)`.

### `user_assignments`
Binds users to authorised organisational scopes (`DISTRICT`, `COURT`, `SECTION`, `TABLE`, `COMMON_FILING`). Composite FKs prevent assigning a user to a section or table from an unrelated court or mismatching `role.scope_type`. Partial unique index `uq_user_assignments_one_active_per_user` on `(user_id) WHERE is_active = TRUE` enforces **one active role and one active organisational assignment per user**, while preserving historical inactive/revoked rows (`is_active = FALSE`).
- **PK:** `assignment_id` (`BIGSERIAL`).

### `login_history`
Records authentication attempts (`SUCCESS`, `INVALID_CREDENTIALS`, `ACCOUNT_LOCKED`, `ACCOUNT_INACTIVE`, `LOGOUT`), source IP (`INET`), and timestamps. Indexed by `(attempted_username, occurred_at DESC)` (`idx_login_history_username_time`) and `(source_ip, occurred_at DESC)` (`idx_login_history_ip_time`) for rate-limiting checks.
- **PK:** `login_event_id` (`BIGSERIAL`).

---

## 4. Tracked Entities, Cases, Bundles, Documents & QR Registry (11 Tables)

### `tracked_entities`
Relational supertype assigning a unique `tracked_entity_id` and immutable `entity_kind` (`CASE_BUNDLE`, `DOCUMENT`, `DOCUMENT_COPY`, `CASE_PROPERTY`, `STORAGE_LOCATION`). Eliminates unenforced polymorphic foreign keys.
- **PK:** `tracked_entity_id` (`BIGSERIAL`), **Unique:** `(tracked_entity_id, entity_kind)`.

### `case_statuses`
Reference lifecycle statuses (`TEMP_REGISTERED` through `DESTROYED_CERTIFIED`).

### `cases`
Immutable internal case identity (`case_id`) preserving `temporary_case_number` (Common Filing) and scoped `permanent_case_number` (Scrutiny).
- **Phase 05 Extensions (`012_phase05_case_registration_fields.sql`):** Records `intended_sealing_section_id` (destination Sealing Section), `registered_section_id`, `registered_table_id` (Common Filing origin scope), optional `party_summary`, `registration_remarks`, and `submission_token` (`uq_cases_submission_token`) to prevent duplicate submissions.
- **Unique Index:** `uq_cases_original_court_perm_number` on `(original_court_id, permanent_case_number)` allows permanent numbers to remain unchanged across inter-court transfers while avoiding cross-court collisions.
- **Protection:** `BEFORE DELETE` trigger blocks deletion.

### `case_bundles`
Single physical case bundle per case (`uq_case_bundles_one_bundle_per_case` `UNIQUE (case_id)`) linked to `tracked_entities` (`CASE_BUNDLE`). Automatically created during case registration with an internal bundle reference (`JT-BND-...`), tracking last verified custody (`current_section_id`, `current_table_id`, `current_custodian_staff_id`, `current_movement_status`) and storage summary (`volume_number` was permanently removed in Migration `013`; nullable legacy `bundle_description` is unused by active workflows).
- **Protection:** `BEFORE DELETE` trigger blocks deletion.

### `document_types`
Reference classification of judicial documents (`PLAINT_PETITION`, `NOTES_PAPER`, `ORDER_JUDGEMENT`, etc.).

### `documents`
Individual physical documents inside a bundle, bound by `(bundle_id, case_id) -> case_bundles` so a document cannot reference a mismatched bundle and case. Supports independent detachment/custody tracking via `physical_presence_status` and `tracked_entities` (`DOCUMENT`).
- **Protection:** `BEFORE DELETE` trigger blocks deletion.

### `document_copies`
Physical document copies prepared by Copy Section, referencing `original_document_id` and holding their own distinct `tracked_entity_id` (`DOCUMENT_COPY`) so original QR identities are never reused.

### `document_index_versions` & `document_index_entries`
Versioned index snapshots per bundle (`uq_doc_index_single_current` ensures one active index version while preserving historical index revisions).

### `qr_codes`
Stores opaque CSPRNG QR tokens (`qr_token`, `JT1-` + 40 uppercase hex chars, no confidential case content encoded) linked to `tracked_entities`. Partial unique index `uq_qr_codes_active_entity` allows at most one `ACTIVE` QR token per entity while retaining superseded/revoked history. Phase 06 (`014_phase06_qr_label_management.sql`) adds issuing Common Filing scope (`issued_section_id`, `issued_table_id`) and explicit staff physical-labelling confirmation (`label_affixed`, `label_affixed_by`, `label_affixed_at`, `label_affix_notes`). Protected against `DELETE` by `trg_qr_codes_no_delete`.

### `qr_print_history`
Append-only audit trail of initial QR label print requests, authorised reprints, and explicit physical label affixation confirmations (`UNIQUE (qr_id, print_sequence)`, `event_kind IN ('PRINT_REQUESTED', 'REPRINT_REQUESTED', 'LABEL_AFFIXED_CONFIRMED')`, `scope_label`). Protected against `UPDATE` and `DELETE` by `trg_qr_print_history_immutable`.

---

## 5. Tracking, Movements, Custody & Transfers (7 Tables)

### `movement_statuses` & `movement_purposes`
Reference lookup tables for transit states (`IN_TRANSIT`, `DISPATCHED_EXTERNAL`, `RECEIVED`, `RETURNED`, `CANCELLED`) and movement purposes.

### `workflow_rules`
Configurable routing rules between `section_types` (e.g., `CF_TO_SEALING`, `SEALING_TO_SCRUTINY`, `SCRUTINY_TO_BENCH`, `SCRUTINY_TRANSFER`).

### `movements`
Dispatch event ledger.
- **Constraints:** `chk_movements_destination_type` enforces either valid internal relational references (`destination_section_id IS NOT NULL`, `other_destination_text IS NULL`) or external custom `Other` destinations (`destination_type = 'OTHER'`, internal columns NULL, optional `other_destination_text` allowing `NULL` or non-whitespace text per Migration `016`).
- **Concurrency:** `uq_movements_single_active_per_entity` prevents simultaneous `IN_TRANSIT` / `DISPATCHED_EXTERNAL` movements for the same `tracked_entity_id`.
- **Protection:** `BEFORE DELETE` trigger prohibits deleting movement history.

### `movement_bundle_documents` (Migration `015_phase07_movement_bundle_documents.sql`)
Immutable dispatch-time snapshot of physically present bundle documents (`IN_BUNDLE`, `RETURNED_TO_BUNDLE`) that travel with a `CASE_BUNDLE` movement (`movement_id` + `document_id` unique). Independently detached/absent documents are excluded from bundle snapshots and custody updates.
- **Protection:** `BEFORE UPDATE OR DELETE` trigger (`trg_movement_bundle_documents_immutable`) enforces strict immutability.

### `movement_receipts`
Separate receipt acknowledgement table (`movement_id` is `UNIQUE`), guaranteeing dispatch never auto-acknowledges receipt and duplicate acknowledgements are blocked at the database level.
- **Protection:** `BEFORE DELETE` trigger prohibits deleting receipts.

### `bundle_sealing_records` (Migration `017_phase08_sealing_records.sql`)
Immutable ledger recording authorised Sealing Section completion confirmations for received physical case bundles (`case_bundles.sealing_status` tracks `'NOT_APPLICABLE'`, `'PENDING_SEALING'`, `'SEALED'`, kept strictly separate from `current_movement_status` and `cases.case_status_code`).
- **Constraints:** `receipt_id` is `UNIQUE` to guarantee at most one sealing completion per receipt stage; composite foreign keys enforce valid `bundle_id`/`case_id` and court-scoped section/work-table hierarchy.
- **Protection:** `BEFORE UPDATE OR DELETE` trigger (`trg_bundle_sealing_records_immutable`) enforces strict immutability.

### `scrutiny_records`, `scrutiny_document_verifications`, and `scrutiny_discrepancies` (Migration `018_phase09_scrutiny_records.sql`)
Scrutiny (Sheristadar) verification ledger, immutable per-document physical verification snapshots, and discrepancy tracking (`case_bundles.scrutiny_status` tracks `'NOT_APPLICABLE'`, `'PENDING_SCRUTINY'`, `'DISCREPANCY_RECORDED'`, `'VERIFIED'`).
- **Constraints:** `uq_scrutiny_one_verified_initial_per_case` prevents duplicate `INITIAL_SCRUTINY` completion per case; `uq_cases_original_court_perm_number_ci` enforces case-insensitive permanent number uniqueness scoped to `original_court_id`.
- **Protection:** `BEFORE UPDATE OR DELETE` immutability triggers on `scrutiny_records` and `scrutiny_document_verifications`; `BEFORE DELETE` trigger on `scrutiny_discrepancies`.

### `case_bench_assignments` and `temporary_issues` (Migration `019_phase10_bench_clerk_and_temporary_issues.sql`)
- `case_bench_assignments`: Organisational Bench Clerk responsibility ledger linking active cases (`cases.responsible_bench_section_id`, `responsible_bench_table_id`, `latest_bench_assignment_id`) to their responsible Bench Clerk section and optional physical work table. `uq_case_bench_assignments_one_active_per_case` enforces one active responsibility per case while preserving historical rows via `trg_case_bench_assignments_no_delete`.
- `temporary_issues`: Lifecycle tracker for temporary physical bundle issues (`OUTBOUND_IN_TRANSIT`, `RECEIVED_AT_DESTINATION`, `RETURN_IN_TRANSIT`, `RETURNED_TO_BENCH_CLERK`) linking `outbound_movement_id`, `outbound_receipt_id`, `return_movement_id`, and `return_receipt_id` to `responsible_bench_section_id`/`responsible_bench_table_id`. `uq_temporary_issues_one_open_per_bundle` prevents overlapping open temporary issues per bundle, and `trg_temporary_issues_no_delete` preserves completed return history.
- `movements`: Extended with `expected_return_section_id` and `expected_return_table_id` for validated temporary return routing.

### `hearing_outcomes` and `case_hearings` (Migration `020_phase11_court_hall_hearings.sql` — Deactivated by `021_phase11_corr_deactivate_hearing_features.sql`)
- **Status: `LEGACY_INACTIVE` (Phase 11 Correction).** Judicial hearing management was removed from active application workflows; all tables, rows, and triggers remain preserved non-destructively for historical integrity.
- `hearing_outcomes`: All 5 seeded rows set to `is_active = FALSE` in Migration `021`.
- `case_hearings`: Append-only table preserved intact (`trg_case_hearings_immutable` active); no active code reads or writes this table.
- `cases` columns (`latest_hearing_id`, `latest_hearing_date`, `latest_hearing_outcome_code`, `next_hearing_date`, `next_hearing_date_pending`, `is_pending_storage`): Marked `LEGACY_INACTIVE`; no active code reads or updates them.
- RBAC permissions `HEARING_RECORD` and `CASE_FINAL_DISPOSAL_CONFIRM`: Revoked from all active `role_permissions` entries in Migration `021`.

### `custody_history`
Append-only ledger of verified custody events (`INITIAL_REGISTRATION`, `RECEIPT_ACKNOWLEDGED`, `RETURN_VERIFIED`, `STORAGE_ASSIGNED`, `STORAGE_RETRIEVED`, `INTER_COURT_TRANSFER_ACCEPTED`).
- **Protection:** `BEFORE UPDATE OR DELETE` trigger enforces strict immutability.

### `court_transfers`
Permanent inter-court case transfer log (`from_court_id <> to_court_id`, sending & receiving Scrutiny sections, transfer order reference, authorising authority).
- **Protection:** `BEFORE DELETE` trigger blocks deletion.

---

## 6. Special Judicial Workflows (5 Tables)

| Table | Purpose |
|---|---|
| `adr_referrals` | Mediation and Lok Adalat referrals via Bench Clerk tracking initial petition dispatch, settlement hearing bundle dispatch, and return to Bench Clerk (no confidential mediation discussions stored). |
| `adr_proceedings` | Chronological procedural hearing/outcome milestones linked to `adr_referrals`. |
| `perusal_requests` | Counsel, party-in-person, and third-party inspection requests (`PENDING` via Bench Clerk/Head Ministerial Staff; `DISPOSED` via Record Section), kept separate from physical custody movements. |
| `records_requisitions` | Temporary Send for Records requests (`requesting_court_id <> owning_court_id`); tracks dispatch/return without altering `cases.current_court_id`. |
| `administrative_requests` | PDJ and CJM requests transmitted through Sheristadar (`JUDICIAL_REQUIREMENT`, `ADMINISTRATIVE_REQUIREMENT`, `DAILY_PROCEEDINGS`, `DAY_TO_DAY_PROCEEDINGS`, `DISCIPLINARY_PROCEEDINGS` with computed `is_disciplinary_restricted` flag). |

---

## 7. Physical Inventory, Record Storage & Case Property (8 Tables)

| Table | Purpose |
|---|---|
| `storage_rooms` | Physical record rooms and store rooms operated by a section. |
| `storage_racks` | Numbered racks within a `storage_rooms` unit. |
| `storage_shelves` | Shelves within a `storage_racks` unit. |
| `storage_locations` | QR-identifiable shelf positions (`tracked_entity_id` with `entity_kind = 'STORAGE_LOCATION'`). |
| `storage_assignments` | Bundle placement, retrieval, and relocation history (`uq_storage_assignments_active_bundle` enforces one active `STORED` placement per bundle). |
| `inventory_checks` | Physical verification audit records (`VERIFIED_PRESENT`, `MISSING`, `MISPLACED`, `DAMAGED`). |
| `case_properties` | Physical case properties/exhibits with independent QR identity (`CASE_PROPERTY`), seal number/status, custodian, and release/disposal order reference. |
| `property_movements` | Links `case_properties` to `movements`, recording seal verification at dispatch and receipt. |

---

## 8. Retention, Destruction Governance & Audit Logs (5 Tables)

| Table | Purpose |
|---|---|
| `retention_policies` | Configurable retention policies (nullable `retention_years` avoids inventing unconfirmed statutory periods). |
| `retention_reviews` | Eligibility review records including `legal_hold_flag` and `PRESERVED_PERMANENTLY` / `LEGAL_HOLD` enforcement. |
| `destruction_approvals` | Approval workflow tracking competent authority name, order reference, and decision status. |
| `destruction_records` | Execution certificate records guarded by composite FK `(approval_id, approval_status_guard) -> destruction_approvals(approval_id, approval_status)` requiring `APPROVED` status. |
| `audit_logs` | Immutable JSONB before/after audit log protected against both `UPDATE` and `DELETE` by trigger `trg_audit_logs_immutable`, with partial index `idx_audit_logs_actor_time` on `(actor_user_id, occurred_at DESC)`. |


## Migration 028 — Staff QR Code Scan + Secret PIN Authentication

### `staff_qr_credentials`
Stores one-way SHA-256 digests (`credential_digest`) of opaque `JT-STAFF-<64 hex>` personal login QR credentials and `password_hash()` digests (`pin_hash`) of 6-digit Secret PINs. Protected by a partial unique index allowing at most one non-revoked credential per user and a `BEFORE DELETE` trigger enforcing immutable audit retention.

### `staff_qr_auth_challenges`
Single-use, short-lived, session-bound challenges generated when a Staff QR card is scanned before Secret PIN verification. Tracks `status` (`PENDING`, `CONSUMED`, `EXPIRED`, `REVOKED`), `session_hash`, and `expires_at`.

### `login_history.auth_method`
Extended with `auth_method VARCHAR(20) NOT NULL DEFAULT 'PASSWORD' CHECK (auth_method IN ('PASSWORD', 'STAFF_QR_PIN'))` to distinguish Username/Password sign-ins from Staff QR + Secret PIN sign-ins.

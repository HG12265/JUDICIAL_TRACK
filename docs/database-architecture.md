# JUDICIAL TRACK — Database Architecture & Operations Guide (Phase 02)

## 1. Architecture Overview

JUDICIAL TRACK follows a **Three-Tier Web Architecture**:
1. **Presentation Tier:** HTML5, CSS3, Vanilla JavaScript (`index.php`, `login.php`, `assets/`).
2. **Application Tier:** PHP 8+ using hardened native PostgreSQL PDO prepared statements (`config/database.php`).
3. **Data Tier:** PostgreSQL 16+ relational schema with database-enforced constraints, partial unique indexes, generated hierarchy keys, and immutability triggers (`database/migrations/`).

---

## 2. Key Schema Design Decisions

1. **Common Tracked Entity Supertype (`tracked_entities`):**
   Instead of unenforced polymorphic `(entity_type, entity_id)` columns, every QR-trackable entity (`case_bundles`, `documents`, `document_copies`, `case_properties`, `storage_locations`) holds a composite foreign key `(tracked_entity_id, entity_kind) REFERENCES tracked_entities(tracked_entity_id, entity_kind)`. Both `qr_codes`, `movements`, and `custody_history` enforce genuine foreign keys to `tracked_entities(tracked_entity_id)`.
2. **Safe Hierarchy Enforcement Across `NULL` District Scope (`scope_court_key`):**
   Because the single district-level Common Filing Section has `court_id IS NULL`, standard PostgreSQL `MATCH SIMPLE` composite foreign keys `(section_id, court_id)` would skip validation when `court_id` is `NULL`. A stored generated column `scope_court_key = COALESCE(court_id::TEXT, 'DISTRICT')` ensures non-null hierarchical foreign keys across `sections`, `section_tables`, `user_assignments`, `movements`, and `movement_receipts`.
3. **Scoped Permanent Case Numbers:**
   `cases` separates immutable `case_id`, historical `temporary_case_number`, and `permanent_case_number`. Partial unique index `uq_cases_original_court_perm_number` scopes permanent number uniqueness to `(original_court_id, permanent_case_number)` so permanent numbers never change during inter-court transfers while preventing duplicate issuance within the originating court.
4. **Separated Dispatch & Receipt Acknowledgements:**
   `movements` records dispatch (`IN_TRANSIT` / `DISPATCHED_EXTERNAL`) and `movement_receipts` (`movement_id UNIQUE`) records acknowledgement separately. Partial unique index `uq_movements_single_active_per_entity` prevents concurrent active transit states for the same item.
5. **Mandatory `Other` Destination Validation:**
   `chk_movements_destination_type` allows either an `INTERNAL` registered court/section/table destination (`other_destination_text IS NULL`) or an `OTHER` destination requiring non-empty trimmed `other_destination_text` with all internal destination FKs `NULL`.
6. **Immutability & Deletion Protection:**
   `ON DELETE RESTRICT` across foreign keys combined with `BEFORE DELETE` / `BEFORE UPDATE OR DELETE` triggers protects `cases`, `case_bundles`, `documents`, `movements`, `movement_receipts`, `court_transfers`, `custody_history`, and `audit_logs`.

---

## 3. Business Rules Status

### Supported at Database Level (Phases 02–06 + Corrections)
- Cryptographic opaque QR identities (`qr_codes`) with issuing Common Filing scope, explicit staff label-affixation tracking, deletion protection (`trg_qr_codes_no_delete`), and immutable print/reprint/affixation history (`trg_qr_print_history_immutable`) added in `014_phase06_qr_label_management.sql`.
- Strictly one physical case bundle per case (`uq_case_bundles_one_bundle_per_case` in `013_enforce_single_bundle_per_case.sql`, removing `volume_number` and multi-volume constraints).
- Single active role and single active organisational assignment per user (`uq_user_assignments_one_active_per_user` in `011_enforce_single_active_assignment.sql`), preserving historical revoked rows.
- Common Filing initial case registration links to intended destination court and `intended_sealing_section_id`, registering organisation scope (`registered_section_id`, `registered_table_id`), and `submission_token` duplicate-submission protection (`012_phase05_case_registration_fields.sql`), while physical custody remains at Common Filing (`current_movement_status = 'REGISTERED'`).
- Single district-level Common Filing Section (`uq_sections_single_district_type`).
- Separate Record Section and Store Room section types.
- Strict court -> section -> physical work table assignment integrity.
- Individual 1:1 staff user identities with password hash length check (`>= 60`).
- Unique opaque QR tokens, single active QR per tracked entity, and QR reprint history.
- Independent tracking of individual documents and physical copies without altering bundle custody or reusing original QR identities.
- Permanent inter-court transfer vs. temporary Send for Records requisition separation.
- Restricted `DISCIPLINARY_PROCEEDINGS` flag on PDJ/CJM administrative requests.
- Approval-gated destruction execution (`APPROVED` guard FK) with legal hold flag.

### Pending Confirmation / Application-Layer Enforcement (Future Phases)
- Official list of 33 Salem District courts, exact section layouts per court, and official employee roster.
- Exact external `Other` destination receipt/return confirmation policy (authorising role & verification proof).
- Official statutory retention periods (`retention_policies.retention_years`).
- Application-layer enforcement of `workflow_rules`, user session/RBAC middleware, and login lockout counters.

---

## 4. Windows Environment Setup & Migration Instructions

### Prerequisites
- PHP 8.2+ with `pdo_pgsql` and `pgsql` extensions enabled in `php.ini` (`extension=pdo_pgsql`, `extension=pgsql`).
- PostgreSQL 16+ running locally (default port `5432`).

> **Migration History Note (`009` -> `010`):**
> `009_phase03_auth_security_indexes.sql` was recorded in existing `judicial_track_dev` and `judicial_track_test` `schema_migrations` tables prior to repository commit. To preserve existing migration history and checksums without alteration while keeping fresh installations reproducible, `010_reconcile_auth_security_indexes.sql` idempotently creates the four authentication/security indexes (`idx_login_history_username_time`, `idx_login_history_ip_time`, `idx_audit_logs_actor_time`, and `uq_user_assignments_active_unique`).

### Create Databases and Least-Privilege Roles (Run in `psql` or pgAdmin as `postgres`)

```sql
-- 1. Create least-privilege application roles (replace placeholders with strong local passwords)
CREATE ROLE judicial_track_app WITH LOGIN PASSWORD 'REPLACE_WITH_STRONG_DEV_PASSWORD';
CREATE ROLE judicial_track_test_app WITH LOGIN PASSWORD 'REPLACE_WITH_STRONG_TEST_PASSWORD';

-- 2. Create separate development and test databases
CREATE DATABASE judicial_track_dev OWNER judicial_track_app;
CREATE DATABASE judicial_track_test OWNER judicial_track_test_app;

-- 3. Restrict public schema defaults (run inside each database if PostgreSQL < 15; PG 15+ restricts PUBLIC CREATE by default)
REVOKE ALL ON SCHEMA public FROM PUBLIC;
```

### Configure Environment Files

1. Copy `.env.example` to `.env`:
   ```powershell
   Copy-Item .env.example .env
   ```
2. Update `DB_*` values in `.env` with your `judicial_track_dev` credentials and `TEST_DB_*` values with your `judicial_track_test` credentials (or place `TEST_DB_*` in `.env.test`).
3. Never commit `.env` or `.env.test` (already excluded by `.gitignore`).

### Run Migrations & Reference Seeds

```powershell
# Migrate development database
php scripts/migrate.php --env=dev

# Verify development connectivity and table counts
php scripts/check_database.php --env=dev

# Migrate and run automated tests against the separate test database
php scripts/migrate.php --env=test
php tests/run_all.php
```

---

## 5. Backup & Recovery Recommendations

- **Logical Backups (`pg_dump`):** Schedule daily compressed custom-format backups (`pg_dump -Fc -h 127.0.0.1 -U judicial_track_app -f judicial_track_YYYYMMDD.dump judicial_track_dev`) stored off-host with restricted filesystem permissions.
- **Point-in-Time Recovery (PITR):** Enable PostgreSQL WAL archiving (`archive_mode = on`) in production so judicial custody and audit ledgers can be restored cleanly to a specific timestamp.
- **Restore Verification (`pg_restore`):** Periodically test restoration into an isolated verification database (`pg_restore -d judicial_track_verify ...`) and validate `schema_migrations` and `audit_logs` row counts.

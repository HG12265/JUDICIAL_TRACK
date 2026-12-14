# JUDICIAL TRACK — Database Directory

This directory contains the PostgreSQL 16+ schema, ordered migrations, and baseline reference seed data for Phase 02.

## Contents

- `migrations/` — Versioned, transaction-safe SQL migrations (`001` through `008`) executed in order by `scripts/migrate.php` and recorded in `schema_migrations`.
- `seeds/` — Idempotent reference data (`001_seed_reference_data.sql`) containing roles, permissions across all 9 modules, section types, the single district-level Common Filing Section, document types, statuses, movement purposes, and confirmed workflow rules.
- `schema.sql` — Consolidated schema reference matching migrations `001`–`008`.

## Policy Notes

- Official names for the 33 courts and real employee records are intentionally excluded until supplied.
- Operational databases must never be populated with synthetic judicial cases.
- Synthetic records are created exclusively in the separate test database during automated integration tests (`tests/`).

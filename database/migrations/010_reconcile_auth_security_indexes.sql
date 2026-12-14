-- Migration 010: Reconcile Authentication, Rate-Limiting & Unique Assignment Indexes
--
-- Investigation Context:
--   Both judicial_track_dev and judicial_track_test recorded an external entry
--   `009_phase03_auth_security_indexes.sql` (SHA-256: 875f13a4...) in `schema_migrations`
--   prior to Phase 03 reconciliation, without the corresponding SQL file committed in Git.
--   Schema comparison confirmed that entry introduced four indexes (zero table/column/
--   constraint/trigger drift).
--
-- Reconciliation Policy:
--   Numbered 010 (intentionally skipping 009) so existing `schema_migrations` history and
--   checksums in judicial_track_dev / judicial_track_test are preserved untouched, while any
--   fresh database built strictly from repository migrations reproduces the exact same indexes.

-- 1. Accelerate sliding-window rate-limiting lookups by attempted username
CREATE INDEX IF NOT EXISTS idx_login_history_username_time
    ON login_history (attempted_username, occurred_at DESC);

-- 2. Accelerate sliding-window rate-limiting lookups by client IP address
CREATE INDEX IF NOT EXISTS idx_login_history_ip_time
    ON login_history (source_ip, occurred_at DESC)
    WHERE source_ip IS NOT NULL;

-- 3. Accelerate actor-scoped administrative audit log queries
CREATE INDEX IF NOT EXISTS idx_audit_logs_actor_time
    ON audit_logs (actor_user_id, occurred_at DESC)
    WHERE actor_user_id IS NOT NULL;

-- 4. Enforce uniqueness of active user role/organisational scope assignments at the DB layer
CREATE UNIQUE INDEX IF NOT EXISTS uq_user_assignments_active_unique
    ON user_assignments (
        user_id,
        role_id,
        assignment_scope,
        COALESCE(court_id::INTEGER, 0),
        COALESCE(section_id, 0::BIGINT),
        COALESCE(table_id, 0::BIGINT)
    )
    WHERE is_active = TRUE;

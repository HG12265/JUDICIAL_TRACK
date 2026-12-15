-- Migration 011: Enforce Strict Single Active Role and Single Active Assignment Per User
--
-- Business Rule:
--   ONE USER = ONE ROLE = ONE ACTIVE ORGANISATIONAL ASSIGNMENT.
--   Historical inactive or revoked assignments (is_active = FALSE) are preserved for audit history.
--
-- Pre-condition:
--   Any legacy user holding multiple active assignments must be explicitly reconciled by a
--   Super Administrator before this index is created (via `php scripts/reconcile_assignments.php`
--   or `/admin/roles/reconcile.php`). Never auto-select or delete assignment history.

DO $$
DECLARE
    conflict_count INTEGER;
BEGIN
    SELECT COUNT(*) INTO conflict_count
    FROM (
        SELECT user_id
        FROM user_assignments
        WHERE is_active = TRUE
        GROUP BY user_id
        HAVING COUNT(*) > 1
    ) AS conflicts;

    IF conflict_count > 0 THEN
        RAISE EXCEPTION 'Cannot enforce single active assignment: % user(s) currently hold multiple active assignments. Reconcile conflicts explicitly first.', conflict_count
            USING ERRCODE = '23505';
    END IF;
END;
$$;

CREATE UNIQUE INDEX IF NOT EXISTS uq_user_assignments_one_active_per_user
    ON user_assignments (user_id)
    WHERE is_active = TRUE;

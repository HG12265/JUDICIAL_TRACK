-- ============================================================================
-- Migration: 021_phase11_corr_deactivate_hearing_features.sql
-- Purpose:   Phase 11 Correction — Non-destructively deactivate hearing
--            management permissions and reference outcomes while preserving
--            all historical/legacy records, triggers, and Phase 01-10 integrity.
-- Policy:    - Never modifies previously applied migration 020.
--            - Never drops hearing_outcomes, case_hearings, or cases columns
--              because existing records may be present (e.g., 32 rows in test DB).
--            - Revokes HEARING_RECORD and CASE_FINAL_DISPOSAL_CONFIRM from active
--              role_permissions so no role retains hearing/disposal privileges.
--            - Deactivates all rows in hearing_outcomes.
--            - Documents legacy status via PostgreSQL COMMENT metadata.
-- ============================================================================

-- 1. Revoke hearing management permissions from all roles (keep permissions rows for audit integrity)
DELETE FROM role_permissions rp
USING permissions p
WHERE rp.permission_id = p.permission_id
  AND p.permission_code IN ('HEARING_RECORD', 'CASE_FINAL_DISPOSAL_CONFIRM');

-- 2. Deactivate all hearing outcome reference rows (do not delete)
UPDATE hearing_outcomes
SET is_active = FALSE
WHERE is_active = TRUE;

-- 3. Mark legacy inactive hearing schema objects in PostgreSQL catalog metadata
COMMENT ON TABLE hearing_outcomes IS
    'LEGACY_INACTIVE (Phase 11 Correction): Hearing management removed from active application; rows preserved inactive for historical integrity.';

COMMENT ON TABLE case_hearings IS
    'LEGACY_INACTIVE (Phase 11 Correction): Hearing management removed from active application; append-only table and existing records preserved.';

COMMENT ON COLUMN cases.latest_hearing_id IS
    'LEGACY_INACTIVE (Phase 11 Correction): No longer read or updated by active application.';
COMMENT ON COLUMN cases.latest_hearing_date IS
    'LEGACY_INACTIVE (Phase 11 Correction): No longer read or updated by active application.';
COMMENT ON COLUMN cases.latest_hearing_outcome_code IS
    'LEGACY_INACTIVE (Phase 11 Correction): No longer read or updated by active application.';
COMMENT ON COLUMN cases.next_hearing_date IS
    'LEGACY_INACTIVE (Phase 11 Correction): No longer read or updated by active application.';
COMMENT ON COLUMN cases.next_hearing_date_pending IS
    'LEGACY_INACTIVE (Phase 11 Correction): No longer read or updated by active application.';
COMMENT ON COLUMN cases.is_pending_storage IS
    'LEGACY_INACTIVE (Phase 11 Correction): No longer read or updated by active application.';

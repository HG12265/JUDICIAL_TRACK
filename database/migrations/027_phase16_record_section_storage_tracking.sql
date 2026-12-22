-- ============================================================================
-- Migration: 027_phase16_record_section_storage_tracking.sql
-- Purpose:   Phase 16 — Record Section and Store Room QR-Based Physical Case
--            Bundle Storage, Location Tracking, Relocation, Retrieval & Return.
-- Policy:    - Strictly non-destructive. Never alters previously applied migrations.
--            - Reuses existing storage_rooms, storage_racks, storage_shelves,
--              storage_locations, and storage_assignments tables from Migration 006.
--            - Phase 15 (Miscellaneous) and Staff QR Login remain ON HOLD.
--            - Zero hearing, judgement, disposal, retention, or destruction fields.
-- ============================================================================

-- 1. Support activate/deactivate on racks and shelves
ALTER TABLE storage_racks
    ADD COLUMN IF NOT EXISTS is_active BOOLEAN NOT NULL DEFAULT TRUE;

ALTER TABLE storage_shelves
    ADD COLUMN IF NOT EXISTS is_active BOOLEAN NOT NULL DEFAULT TRUE;

-- 2. Support optional exclusive positions vs shared shelf slots
ALTER TABLE storage_locations
    ADD COLUMN IF NOT EXISTS position_label VARCHAR(120) NULL,
    ADD COLUMN IF NOT EXISTS is_exclusive   BOOLEAN      NOT NULL DEFAULT TRUE;

-- 3. Extend storage_assignments for full lifecycle & relocation/retrieval linkage
ALTER TABLE storage_assignments
    DROP CONSTRAINT IF EXISTS storage_assignments_assignment_status_check;

ALTER TABLE storage_assignments
    ADD CONSTRAINT storage_assignments_assignment_status_check
    CHECK (assignment_status IN (
        'STORED',
        'RETRIEVED_PENDING_DISPATCH',
        'RETRIEVED',
        'RELOCATED'
    ));

ALTER TABLE storage_assignments
    ADD COLUMN IF NOT EXISTS is_exclusive_slot         BOOLEAN     NOT NULL DEFAULT FALSE,
    ADD COLUMN IF NOT EXISTS movement_id               BIGINT      NULL REFERENCES movements(movement_id) ON DELETE RESTRICT,
    ADD COLUMN IF NOT EXISTS return_receipt_id         BIGINT      NULL REFERENCES movement_receipts(receipt_id) ON DELETE RESTRICT,
    ADD COLUMN IF NOT EXISTS previous_location_id      BIGINT      NULL REFERENCES storage_locations(location_id) ON DELETE RESTRICT,
    ADD COLUMN IF NOT EXISTS stored_by_user_id         BIGINT      NULL REFERENCES users(user_id) ON DELETE RESTRICT,
    ADD COLUMN IF NOT EXISTS retrieved_by_user_id      BIGINT      NULL REFERENCES users(user_id) ON DELETE RESTRICT;

-- Only one bundle may occupy an active exclusive position at a time
CREATE UNIQUE INDEX IF NOT EXISTS uq_storage_assignments_exclusive_pos
    ON storage_assignments (location_id)
    WHERE assignment_status IN ('STORED', 'RETRIEVED_PENDING_DISPATCH')
      AND is_exclusive_slot = TRUE;

-- Keep one active storage assignment (STORED or RETRIEVED_PENDING_DISPATCH) per bundle
DROP INDEX IF EXISTS uq_storage_assignments_active_bundle;
CREATE UNIQUE INDEX uq_storage_assignments_active_bundle
    ON storage_assignments (bundle_id)
    WHERE assignment_status IN ('STORED', 'RETRIEVED_PENDING_DISPATCH');

CREATE INDEX IF NOT EXISTS idx_storage_assignments_location_status
    ON storage_assignments (location_id, assignment_status);

-- Protect storage history against deletion
DROP TRIGGER IF EXISTS trg_storage_assignments_no_delete ON storage_assignments;
CREATE TRIGGER trg_storage_assignments_no_delete
    BEFORE DELETE ON storage_assignments
    FOR EACH ROW EXECUTE FUNCTION fn_prevent_record_delete();

-- 4. Add minimal physical storage status on case_bundles (independent of judicial disposal status)
ALTER TABLE case_bundles
    ADD COLUMN IF NOT EXISTS storage_status VARCHAR(40) NOT NULL DEFAULT 'NOT_STORED',
    ADD COLUMN IF NOT EXISTS latest_storage_assignment_id BIGINT NULL REFERENCES storage_assignments(storage_assignment_id) ON DELETE RESTRICT;

ALTER TABLE case_bundles
    DROP CONSTRAINT IF EXISTS chk_case_bundles_storage_status;

ALTER TABLE case_bundles
    ADD CONSTRAINT chk_case_bundles_storage_status
    CHECK (storage_status IN (
        'NOT_STORED',
        'PENDING_STORAGE_LOCATION',
        'STORED',
        'RETRIEVED_PENDING_DISPATCH',
        'RETRIEVAL_IN_TRANSIT',
        'RETURN_IN_TRANSIT',
        'RETURNED_PENDING_STORAGE'
    ));

CREATE INDEX IF NOT EXISTS idx_case_bundles_storage_status
    ON case_bundles (current_section_id, storage_status)
    WHERE current_section_id IS NOT NULL;

-- 5. Add retrieval/return purposes and workflow rules (preserving BENCH_TO_RECORD & BENCH_TO_STORE)
INSERT INTO movement_purposes (purpose_code, purpose_name, requires_expected_return)
VALUES
    ('STORAGE_RETRIEVAL', 'Retrieved from Storage to Bench Clerk', FALSE),
    ('STORAGE_RETURN',    'Return Retrieved Bundle to Storage',    FALSE)
ON CONFLICT (purpose_code) DO NOTHING;

INSERT INTO workflow_rules (
    rule_code, source_section_type_id, destination_section_type_id, purpose_id,
    requires_same_court, requires_authorisation_ref, notes
)
SELECT
    v.rule_code, src.section_type_id, dst.section_type_id, p.purpose_id,
    v.requires_same_court, v.requires_authorisation_ref, v.notes
FROM (
    VALUES
        ('RECORD_TO_BENCH', 'RECORD_SECTION', 'BENCH_CLERK', 'STORAGE_RETRIEVAL', TRUE, FALSE, 'Record Section dispatches a retrieved bundle to the concerned Bench Clerk.'),
        ('STORE_TO_BENCH',  'STORE_ROOM',     'BENCH_CLERK', 'STORAGE_RETRIEVAL', TRUE, FALSE, 'Store Room dispatches a retrieved bundle to the concerned Bench Clerk.')
) AS v(rule_code, src_code, dst_code, purpose_code, requires_same_court, requires_authorisation_ref, notes)
JOIN section_types src ON src.type_code = v.src_code
JOIN section_types dst ON dst.type_code = v.dst_code
JOIN movement_purposes p ON p.purpose_code = v.purpose_code
ON CONFLICT (rule_code) DO NOTHING;

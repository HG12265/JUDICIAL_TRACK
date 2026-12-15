-- Migration 012: Phase 05 Common Filing Case Registration, Intended Sealing Allocation & Submission Protection
-- Non-destructive extension of cases, case_bundles, and COMMON_FILING_STAFF audit view permission.

ALTER TABLE cases
    ADD COLUMN IF NOT EXISTS intended_sealing_section_id BIGINT NULL REFERENCES sections(section_id) ON DELETE RESTRICT,
    ADD COLUMN IF NOT EXISTS registered_section_id       BIGINT NULL REFERENCES sections(section_id) ON DELETE RESTRICT,
    ADD COLUMN IF NOT EXISTS registered_table_id         BIGINT NULL REFERENCES section_tables(table_id) ON DELETE RESTRICT,
    ADD COLUMN IF NOT EXISTS party_summary               VARCHAR(255) NULL,
    ADD COLUMN IF NOT EXISTS registration_remarks        TEXT NULL,
    ADD COLUMN IF NOT EXISTS submission_token            VARCHAR(64) NULL;

DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1
        FROM pg_constraint
        WHERE conname = 'uq_cases_submission_token'
          AND conrelid = 'cases'::regclass
    ) THEN
        ALTER TABLE cases
            ADD CONSTRAINT uq_cases_submission_token UNIQUE (submission_token);
    END IF;
END;
$$;

ALTER TABLE case_bundles
    ADD COLUMN IF NOT EXISTS bundle_description TEXT NULL;

CREATE INDEX IF NOT EXISTS idx_cases_sealing_section
    ON cases (intended_sealing_section_id)
    WHERE intended_sealing_section_id IS NOT NULL;

CREATE INDEX IF NOT EXISTS idx_cases_registered_scope
    ON cases (registered_section_id, registered_table_id, created_at DESC)
    WHERE registered_section_id IS NOT NULL;

-- Ensure COMMON_FILING_STAFF can inspect scoped Common Filing registration & correction activity
INSERT INTO role_permissions (role_id, permission_id)
SELECT r.role_id, p.permission_id
FROM roles r
JOIN permissions p ON p.permission_code = 'AUDIT_VIEW_REPORTS'
WHERE r.role_code = 'COMMON_FILING_STAFF'
ON CONFLICT (role_id, permission_id) DO NOTHING;

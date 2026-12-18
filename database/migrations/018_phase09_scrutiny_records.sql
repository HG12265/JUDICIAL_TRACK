-- Migration 018: Phase 09 Scrutiny (Sheristadar) Document Verification, Discrepancies & Permanent Case Number Assignment
-- Maintains distinct Scrutiny processing state without altering historical records or QR identities.

INSERT INTO role_permissions (role_id, permission_id)
SELECT r.role_id, p.permission_id
FROM roles r
JOIN permissions p ON p.permission_code = 'CASE_VERIFY_PERMANENT'
WHERE r.role_code IN ('SECTION_STAFF', 'TABLE_STAFF')
ON CONFLICT (role_id, permission_id) DO NOTHING;

DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1
        FROM pg_constraint
        WHERE conname = 'uq_documents_id_bundle_case'
          AND conrelid = 'documents'::regclass
    ) THEN
        ALTER TABLE documents
            ADD CONSTRAINT uq_documents_id_bundle_case UNIQUE (document_id, bundle_id, case_id);
    END IF;
END;
$$;

-- Enforce case-insensitive scoped permanent number uniqueness per originating court alongside existing constraint
CREATE UNIQUE INDEX IF NOT EXISTS uq_cases_original_court_perm_number_ci
    ON cases (original_court_id, LOWER(btrim(permanent_case_number)))
    WHERE permanent_case_number IS NOT NULL;

CREATE TABLE IF NOT EXISTS scrutiny_records (
    scrutiny_record_id        BIGSERIAL PRIMARY KEY,
    bundle_id                 BIGINT       NOT NULL,
    case_id                   BIGINT       NOT NULL,
    receipt_id                BIGINT       NOT NULL REFERENCES movement_receipts(receipt_id) ON DELETE RESTRICT,
    index_version_id          BIGINT       NOT NULL REFERENCES document_index_versions(index_version_id) ON DELETE RESTRICT,
    scrutiny_stage            VARCHAR(40)  NOT NULL DEFAULT 'INITIAL_SCRUTINY'
        CHECK (scrutiny_stage IN ('INITIAL_SCRUTINY')),
    verification_result       VARCHAR(30)  NOT NULL
        CHECK (verification_result IN ('VERIFIED', 'DISCREPANCY_RECORDED')),
    assigned_permanent_number VARCHAR(80)  NULL,
    court_id                  SMALLINT     NOT NULL REFERENCES courts(court_id) ON DELETE RESTRICT,
    scrutiny_section_id       BIGINT       NOT NULL,
    scrutiny_table_id         BIGINT       NULL,
    scope_key                 VARCHAR(20)  GENERATED ALWAYS AS (court_id::TEXT) STORED,
    verified_by_staff_id      BIGINT       NOT NULL REFERENCES staff(staff_id) ON DELETE RESTRICT,
    verified_by_user_id       BIGINT       NOT NULL REFERENCES users(user_id) ON DELETE RESTRICT,
    verified_at               TIMESTAMPTZ  NOT NULL DEFAULT NOW(),
    scrutiny_remarks          TEXT         NULL,
    created_at                TIMESTAMPTZ  NOT NULL DEFAULT NOW(),
    CONSTRAINT fk_scrutiny_records_bundle_case
        FOREIGN KEY (bundle_id, case_id)
        REFERENCES case_bundles(bundle_id, case_id)
        ON DELETE RESTRICT,
    CONSTRAINT fk_scrutiny_records_section
        FOREIGN KEY (scrutiny_section_id, scope_key)
        REFERENCES sections(section_id, scope_court_key)
        ON DELETE RESTRICT,
    CONSTRAINT fk_scrutiny_records_table
        FOREIGN KEY (scrutiny_table_id, scrutiny_section_id, scope_key)
        REFERENCES section_tables(table_id, section_id, scope_court_key)
        ON DELETE RESTRICT,
    CONSTRAINT chk_scrutiny_verified_perm_number
        CHECK (
            (verification_result = 'VERIFIED' AND assigned_permanent_number IS NOT NULL AND length(btrim(assigned_permanent_number)) > 0)
            OR (verification_result = 'DISCREPANCY_RECORDED' AND assigned_permanent_number IS NULL)
        )
);

CREATE UNIQUE INDEX IF NOT EXISTS uq_scrutiny_one_verified_initial_per_case
    ON scrutiny_records (case_id, scrutiny_stage)
    WHERE verification_result = 'VERIFIED';

CREATE INDEX IF NOT EXISTS idx_scrutiny_records_case_time
    ON scrutiny_records (case_id, verified_at DESC);

CREATE INDEX IF NOT EXISTS idx_scrutiny_records_section_time
    ON scrutiny_records (scrutiny_section_id, verified_at DESC);

DROP TRIGGER IF EXISTS trg_scrutiny_records_immutable ON scrutiny_records;
CREATE TRIGGER trg_scrutiny_records_immutable
    BEFORE UPDATE OR DELETE ON scrutiny_records
    FOR EACH ROW EXECUTE FUNCTION fn_prevent_immutable_mutation();

CREATE TABLE IF NOT EXISTS scrutiny_document_verifications (
    doc_verification_id    BIGSERIAL PRIMARY KEY,
    scrutiny_record_id     BIGINT      NOT NULL REFERENCES scrutiny_records(scrutiny_record_id) ON DELETE RESTRICT,
    document_id            BIGINT      NOT NULL,
    bundle_id              BIGINT      NOT NULL,
    case_id                BIGINT      NOT NULL,
    index_entry_id         BIGINT      NOT NULL REFERENCES document_index_entries(index_entry_id) ON DELETE RESTRICT,
    is_physically_verified BOOLEAN     NOT NULL DEFAULT FALSE,
    verification_status    VARCHAR(30) NOT NULL
        CHECK (verification_status IN (
            'VERIFIED_PRESENT',
            'MISSING_DOCUMENT',
            'INCORRECT_DOCUMENT',
            'PAGE_COUNT_MISMATCH',
            'UNVERIFIED_DOCUMENT',
            'OTHER_DISCREPANCY'
        )),
    remarks                TEXT        NULL,
    created_at             TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    CONSTRAINT fk_scrutiny_doc_ver_doc
        FOREIGN KEY (document_id, bundle_id, case_id)
        REFERENCES documents(document_id, bundle_id, case_id)
        ON DELETE RESTRICT,
    CONSTRAINT uq_scrutiny_doc_ver_pair UNIQUE (scrutiny_record_id, document_id)
);

CREATE INDEX IF NOT EXISTS idx_scrutiny_doc_ver_record
    ON scrutiny_document_verifications (scrutiny_record_id);

DROP TRIGGER IF EXISTS trg_scrutiny_doc_ver_immutable ON scrutiny_document_verifications;
CREATE TRIGGER trg_scrutiny_doc_ver_immutable
    BEFORE UPDATE OR DELETE ON scrutiny_document_verifications
    FOR EACH ROW EXECUTE FUNCTION fn_prevent_immutable_mutation();

CREATE TABLE IF NOT EXISTS scrutiny_discrepancies (
    discrepancy_id       BIGSERIAL PRIMARY KEY,
    scrutiny_record_id   BIGINT      NOT NULL REFERENCES scrutiny_records(scrutiny_record_id) ON DELETE RESTRICT,
    case_id              BIGINT      NOT NULL REFERENCES cases(case_id) ON DELETE RESTRICT,
    bundle_id            BIGINT      NOT NULL REFERENCES case_bundles(bundle_id) ON DELETE RESTRICT,
    document_id          BIGINT      NULL REFERENCES documents(document_id) ON DELETE RESTRICT,
    discrepancy_category VARCHAR(40) NOT NULL
        CHECK (discrepancy_category IN (
            'MISSING_DOCUMENT',
            'INCORRECT_DOCUMENT',
            'PAGE_COUNT_MISMATCH',
            'UNVERIFIED_DOCUMENT',
            'OTHER_DISCREPANCY'
        )),
    discrepancy_remarks  TEXT        NOT NULL CHECK (length(btrim(discrepancy_remarks)) > 0),
    resolution_status    VARCHAR(30) NOT NULL DEFAULT 'OPEN'
        CHECK (resolution_status IN ('OPEN', 'RESOLVED')),
    recorded_by_staff_id BIGINT      NOT NULL REFERENCES staff(staff_id) ON DELETE RESTRICT,
    recorded_by_user_id  BIGINT      NOT NULL REFERENCES users(user_id) ON DELETE RESTRICT,
    recorded_at          TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    resolved_by_staff_id BIGINT      NULL REFERENCES staff(staff_id) ON DELETE RESTRICT,
    resolved_by_user_id  BIGINT      NULL REFERENCES users(user_id) ON DELETE RESTRICT,
    resolved_at          TIMESTAMPTZ NULL,
    resolution_notes     TEXT        NULL,
    CONSTRAINT chk_scrutiny_disc_resolution
        CHECK (
            (resolution_status = 'OPEN' AND resolved_by_staff_id IS NULL AND resolved_at IS NULL)
            OR (resolution_status = 'RESOLVED' AND resolved_by_staff_id IS NOT NULL AND resolved_at IS NOT NULL)
        )
);

CREATE INDEX IF NOT EXISTS idx_scrutiny_discrepancies_case_status
    ON scrutiny_discrepancies (case_id, resolution_status, recorded_at DESC);

DROP TRIGGER IF EXISTS trg_scrutiny_discrepancies_no_delete ON scrutiny_discrepancies;
CREATE TRIGGER trg_scrutiny_discrepancies_no_delete
    BEFORE DELETE ON scrutiny_discrepancies
    FOR EACH ROW EXECUTE FUNCTION fn_prevent_record_delete();

ALTER TABLE case_bundles
    ADD COLUMN IF NOT EXISTS scrutiny_status VARCHAR(30) NOT NULL DEFAULT 'NOT_APPLICABLE'
        CHECK (scrutiny_status IN ('NOT_APPLICABLE', 'PENDING_SCRUTINY', 'DISCREPANCY_RECORDED', 'VERIFIED')),
    ADD COLUMN IF NOT EXISTS latest_scrutiny_record_id BIGINT NULL REFERENCES scrutiny_records(scrutiny_record_id) ON DELETE RESTRICT;

CREATE INDEX IF NOT EXISTS idx_case_bundles_section_scrutiny_status
    ON case_bundles (current_section_id, scrutiny_status)
    WHERE current_section_id IS NOT NULL;

-- Migration 017: Phase 08 Sealing Section Processing & Immutable Bundle Sealing Records
-- Preserves distinction between Case Registration Status, Sealing Processing Status, Movement Status, and Custody.
-- Prevents duplicate or concurrent sealing confirmations per receipt stage without fabricating legacy sealing rows.

INSERT INTO permissions (permission_code, module_code, description)
VALUES (
    'BUNDLE_SEAL',
    'DISPATCH_RECEIPT',
    'Confirm physical sealing completion for received case bundles inside court Sealing Section.'
)
ON CONFLICT (permission_code) DO NOTHING;

INSERT INTO role_permissions (role_id, permission_id)
SELECT r.role_id, p.permission_id
FROM roles r
JOIN permissions p ON p.permission_code = 'BUNDLE_SEAL'
WHERE r.role_code IN ('SUPER_ADMIN', 'SECTION_STAFF', 'TABLE_STAFF')
ON CONFLICT (role_id, permission_id) DO NOTHING;

CREATE TABLE IF NOT EXISTS bundle_sealing_records (
    sealing_record_id    BIGSERIAL PRIMARY KEY,
    bundle_id            BIGINT       NOT NULL,
    case_id              BIGINT       NOT NULL,
    receipt_id           BIGINT       NOT NULL UNIQUE REFERENCES movement_receipts(receipt_id) ON DELETE RESTRICT,
    sealing_stage        VARCHAR(40)  NOT NULL DEFAULT 'INITIAL_SEALING',
    court_id             SMALLINT     NOT NULL REFERENCES courts(court_id) ON DELETE RESTRICT,
    sealing_section_id   BIGINT       NOT NULL,
    sealing_table_id     BIGINT       NULL,
    scope_key            VARCHAR(20)  GENERATED ALWAYS AS (court_id::TEXT) STORED,
    sealed_by_staff_id   BIGINT       NOT NULL REFERENCES staff(staff_id) ON DELETE RESTRICT,
    sealed_by_user_id    BIGINT       NOT NULL REFERENCES users(user_id) ON DELETE RESTRICT,
    sealed_at            TIMESTAMPTZ  NOT NULL DEFAULT NOW(),
    sealing_remarks      TEXT         NULL,
    created_at           TIMESTAMPTZ  NOT NULL DEFAULT NOW(),
    CONSTRAINT fk_sealing_records_bundle_case
        FOREIGN KEY (bundle_id, case_id)
        REFERENCES case_bundles(bundle_id, case_id)
        ON DELETE RESTRICT,
    CONSTRAINT fk_sealing_records_section
        FOREIGN KEY (sealing_section_id, scope_key)
        REFERENCES sections(section_id, scope_court_key)
        ON DELETE RESTRICT,
    CONSTRAINT fk_sealing_records_table
        FOREIGN KEY (sealing_table_id, sealing_section_id, scope_key)
        REFERENCES section_tables(table_id, section_id, scope_court_key)
        ON DELETE RESTRICT
);

CREATE INDEX IF NOT EXISTS idx_sealing_records_bundle_time
    ON bundle_sealing_records (bundle_id, sealed_at DESC);

CREATE INDEX IF NOT EXISTS idx_sealing_records_section_time
    ON bundle_sealing_records (sealing_section_id, sealed_at DESC);

CREATE INDEX IF NOT EXISTS idx_sealing_records_court_time
    ON bundle_sealing_records (court_id, sealed_at DESC);

DROP TRIGGER IF EXISTS trg_bundle_sealing_records_immutable ON bundle_sealing_records;
CREATE TRIGGER trg_bundle_sealing_records_immutable
    BEFORE UPDATE OR DELETE ON bundle_sealing_records
    FOR EACH ROW EXECUTE FUNCTION fn_prevent_immutable_mutation();

ALTER TABLE case_bundles
    ADD COLUMN IF NOT EXISTS sealing_status VARCHAR(30) NOT NULL DEFAULT 'NOT_APPLICABLE'
        CHECK (sealing_status IN ('NOT_APPLICABLE', 'PENDING_SEALING', 'SEALED')),
    ADD COLUMN IF NOT EXISTS latest_sealing_record_id BIGINT NULL REFERENCES bundle_sealing_records(sealing_record_id) ON DELETE RESTRICT;

CREATE INDEX IF NOT EXISTS idx_case_bundles_section_sealing_status
    ON case_bundles (current_section_id, sealing_status)
    WHERE current_section_id IS NOT NULL;

-- ============================================================================
-- Migration: 025_phase14_intercourt_bundle_transfer.sql
-- Purpose:   Phase 14 — Unified Court-to-Court Physical Case Bundle Transfer
--            Through Scrutiny (Sheristadar).
-- Policy:    - Strictly non-destructive. Never alters previously applied migrations.
--            - Extends existing court_transfers table cleanly (preserves legacy
--              rows and Test 17 compatibility).
--            - Introduces separate immutable court_transfer_verifications,
--              court_transfer_document_checks, and court_transfer_discrepancies
--              so Phase 09 initial scrutiny_records are never overwritten.
--            - Enforces strictly ONE active court transfer per bundle and
--              ONE verified record per transfer.
--            - Neutral unified transfer model (no permanent/temporary radio split).
-- ============================================================================

-- 1. Neutral movement purposes for unified court transfer workflow
INSERT INTO movement_purposes (purpose_code, purpose_name, requires_expected_return)
VALUES
    ('COURT_TRANSFER_INIT',     'Forward to Scrutiny for Court Transfer', FALSE),
    ('COURT_TRANSFER_DISPATCH', 'Court-to-Court Transfer (Scrutiny)',     FALSE)
ON CONFLICT (purpose_code) DO NOTHING;

-- 2. Workflow rules for Bench -> Source Scrutiny and Source Scrutiny -> Destination Scrutiny
INSERT INTO workflow_rules (
    rule_code, source_section_type_id, destination_section_type_id, purpose_id,
    requires_same_court, requires_authorisation_ref, notes
)
SELECT
    v.rule_code, src.section_type_id, dst.section_type_id, p.purpose_id,
    v.requires_same_court, v.requires_authorisation_ref, v.notes
FROM (
    VALUES
        ('BENCH_TO_SCRUTINY_TRANSFER',    'BENCH_CLERK', 'SCRUTINY', 'COURT_TRANSFER_INIT',     TRUE,  FALSE, 'Bench Clerk forwards a complete permanently numbered bundle to same-court Scrutiny to initiate court transfer.'),
        ('SCRUTINY_TO_SCRUTINY_TRANSFER', 'SCRUTINY',    'SCRUTINY', 'COURT_TRANSFER_DISPATCH', FALSE, FALSE, 'Sending court Scrutiny dispatches a complete case bundle to another court Scrutiny section.')
) AS v(rule_code, src_code, dst_code, purpose_code, requires_same_court, requires_authorisation_ref, notes)
JOIN section_types src ON src.type_code = v.src_code
JOIN section_types dst ON dst.type_code = v.dst_code
JOIN movement_purposes p ON p.purpose_code = v.purpose_code
ON CONFLICT (rule_code) DO NOTHING;

-- 3. Sequence for human-readable unique transfer references (TR-YYYY-XXXXXX)
CREATE SEQUENCE IF NOT EXISTS seq_court_transfer_ref START WITH 1 INCREMENT BY 1;

-- 4. Extend existing court_transfers table non-destructively
ALTER TABLE court_transfers
    ALTER COLUMN to_court_id DROP NOT NULL,
    ALTER COLUMN receiving_scrutiny_section_id DROP NOT NULL,
    ALTER COLUMN transfer_order_reference DROP NOT NULL,
    ALTER COLUMN authorising_authority DROP NOT NULL;

ALTER TABLE court_transfers
    DROP CONSTRAINT IF EXISTS chk_court_transfers_distinct_courts;

ALTER TABLE court_transfers
    ADD CONSTRAINT chk_court_transfers_distinct_courts
    CHECK (to_court_id IS NULL OR from_court_id <> to_court_id);

ALTER TABLE court_transfers
    DROP CONSTRAINT IF EXISTS court_transfers_transfer_status_check;

ALTER TABLE court_transfers
    ADD CONSTRAINT court_transfers_transfer_status_check
    CHECK (transfer_status IN (
        'INITIATED',
        'IN_TRANSIT_TO_SOURCE_SCRUTINY',
        'READY_FOR_COURT_TRANSFER',
        'IN_TRANSIT_TO_DESTINATION_COURT',
        'PENDING_TRANSFER_VERIFICATION',
        'DISCREPANCY_RECORDED',
        'TRANSFER_VERIFIED',
        'IN_TRANSIT_TO_BENCH_CLERK',
        'COMPLETED',
        -- Legacy statuses retained for historical compatibility
        'IN_TRANSIT',
        'ACKNOWLEDGED',
        'REJECTED',
        'CANCELLED'
    ));

ALTER TABLE court_transfers
    ADD COLUMN IF NOT EXISTS transfer_reference                VARCHAR(60) NULL UNIQUE,
    ADD COLUMN IF NOT EXISTS bundle_id                         BIGINT NULL,
    ADD COLUMN IF NOT EXISTS source_bench_section_id           BIGINT NULL REFERENCES sections(section_id) ON DELETE RESTRICT,
    ADD COLUMN IF NOT EXISTS source_bench_table_id             BIGINT NULL REFERENCES section_tables(table_id) ON DELETE RESTRICT,
    ADD COLUMN IF NOT EXISTS source_bench_assignment_id        BIGINT NULL REFERENCES case_bench_assignments(bench_assignment_id) ON DELETE RESTRICT,
    ADD COLUMN IF NOT EXISTS sending_scrutiny_table_id         BIGINT NULL REFERENCES section_tables(table_id) ON DELETE RESTRICT,
    ADD COLUMN IF NOT EXISTS receiving_scrutiny_table_id       BIGINT NULL REFERENCES section_tables(table_id) ON DELETE RESTRICT,
    ADD COLUMN IF NOT EXISTS destination_bench_section_id      BIGINT NULL REFERENCES sections(section_id) ON DELETE RESTRICT,
    ADD COLUMN IF NOT EXISTS destination_bench_table_id        BIGINT NULL REFERENCES section_tables(table_id) ON DELETE RESTRICT,
    ADD COLUMN IF NOT EXISTS destination_bench_assignment_id   BIGINT NULL REFERENCES case_bench_assignments(bench_assignment_id) ON DELETE RESTRICT,
    ADD COLUMN IF NOT EXISTS transfer_reason                   TEXT NULL,
    ADD COLUMN IF NOT EXISTS source_dispatch_movement_id       BIGINT NULL UNIQUE REFERENCES movements(movement_id) ON DELETE RESTRICT,
    ADD COLUMN IF NOT EXISTS source_receipt_id                 BIGINT NULL UNIQUE REFERENCES movement_receipts(receipt_id) ON DELETE RESTRICT,
    ADD COLUMN IF NOT EXISTS intercourt_receipt_id             BIGINT NULL UNIQUE REFERENCES movement_receipts(receipt_id) ON DELETE RESTRICT,
    ADD COLUMN IF NOT EXISTS bench_dispatch_movement_id        BIGINT NULL UNIQUE REFERENCES movements(movement_id) ON DELETE RESTRICT,
    ADD COLUMN IF NOT EXISTS bench_receipt_id                  BIGINT NULL UNIQUE REFERENCES movement_receipts(receipt_id) ON DELETE RESTRICT,
    ADD COLUMN IF NOT EXISTS expected_index_version_id         BIGINT NULL REFERENCES document_index_versions(index_version_id) ON DELETE RESTRICT,
    ADD COLUMN IF NOT EXISTS expected_document_count           INTEGER NULL CHECK (expected_document_count IS NULL OR expected_document_count >= 0),
    ADD COLUMN IF NOT EXISTS initiated_by_user_id              BIGINT NULL REFERENCES users(user_id) ON DELETE RESTRICT,
    ADD COLUMN IF NOT EXISTS source_received_at                TIMESTAMPTZ NULL,
    ADD COLUMN IF NOT EXISTS source_received_by_staff_id       BIGINT NULL REFERENCES staff(staff_id) ON DELETE RESTRICT,
    ADD COLUMN IF NOT EXISTS intercourt_dispatched_at          TIMESTAMPTZ NULL,
    ADD COLUMN IF NOT EXISTS intercourt_dispatched_by_staff_id BIGINT NULL REFERENCES staff(staff_id) ON DELETE RESTRICT,
    ADD COLUMN IF NOT EXISTS intercourt_dispatched_by_user_id  BIGINT NULL REFERENCES users(user_id) ON DELETE RESTRICT,
    ADD COLUMN IF NOT EXISTS destination_received_at           TIMESTAMPTZ NULL,
    ADD COLUMN IF NOT EXISTS destination_received_by_staff_id  BIGINT NULL REFERENCES staff(staff_id) ON DELETE RESTRICT,
    ADD COLUMN IF NOT EXISTS destination_received_by_user_id   BIGINT NULL REFERENCES users(user_id) ON DELETE RESTRICT,
    ADD COLUMN IF NOT EXISTS verified_at                       TIMESTAMPTZ NULL,
    ADD COLUMN IF NOT EXISTS verified_by_staff_id              BIGINT NULL REFERENCES staff(staff_id) ON DELETE RESTRICT,
    ADD COLUMN IF NOT EXISTS verified_by_user_id               BIGINT NULL REFERENCES users(user_id) ON DELETE RESTRICT,
    ADD COLUMN IF NOT EXISTS bench_dispatched_at               TIMESTAMPTZ NULL,
    ADD COLUMN IF NOT EXISTS bench_dispatched_by_staff_id      BIGINT NULL REFERENCES staff(staff_id) ON DELETE RESTRICT,
    ADD COLUMN IF NOT EXISTS completed_at                      TIMESTAMPTZ NULL,
    ADD COLUMN IF NOT EXISTS completed_by_staff_id             BIGINT NULL REFERENCES staff(staff_id) ON DELETE RESTRICT,
    ADD COLUMN IF NOT EXISTS updated_at                        TIMESTAMPTZ NOT NULL DEFAULT NOW();

DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM pg_constraint WHERE conname = 'fk_court_transfers_bundle_case'
    ) THEN
        ALTER TABLE court_transfers
            ADD CONSTRAINT fk_court_transfers_bundle_case
            FOREIGN KEY (bundle_id, case_id)
            REFERENCES case_bundles(bundle_id, case_id)
            ON DELETE RESTRICT;
    END IF;
END $$;

-- Strictly ONE active transfer per physical bundle
CREATE UNIQUE INDEX IF NOT EXISTS uq_court_transfers_one_active_per_bundle
    ON court_transfers (bundle_id)
    WHERE bundle_id IS NOT NULL
      AND transfer_status NOT IN ('COMPLETED', 'ACKNOWLEDGED', 'REJECTED', 'CANCELLED');

CREATE INDEX IF NOT EXISTS idx_court_transfers_case_time
    ON court_transfers (case_id, initiated_at DESC);

CREATE INDEX IF NOT EXISTS idx_court_transfers_from_court
    ON court_transfers (from_court_id, transfer_status, initiated_at DESC);

CREATE INDEX IF NOT EXISTS idx_court_transfers_to_court
    ON court_transfers (to_court_id, transfer_status, initiated_at DESC)
    WHERE to_court_id IS NOT NULL;

CREATE INDEX IF NOT EXISTS idx_court_transfers_sending_sec
    ON court_transfers (sending_scrutiny_section_id, transfer_status);

CREATE INDEX IF NOT EXISTS idx_court_transfers_receiving_sec
    ON court_transfers (receiving_scrutiny_section_id, transfer_status)
    WHERE receiving_scrutiny_section_id IS NOT NULL;

-- Protect court transfer history against deletion
DROP TRIGGER IF EXISTS trg_court_transfers_no_delete ON court_transfers;
CREATE TRIGGER trg_court_transfers_no_delete
    BEFORE DELETE ON court_transfers
    FOR EACH ROW EXECUTE FUNCTION fn_prevent_record_delete();

-- 5. Immutable per-transfer receiving Scrutiny verification records
CREATE TABLE IF NOT EXISTS court_transfer_verifications (
    transfer_verification_id BIGSERIAL PRIMARY KEY,
    transfer_id              BIGINT      NOT NULL REFERENCES court_transfers(transfer_id) ON DELETE RESTRICT,
    case_id                  BIGINT      NOT NULL,
    bundle_id                BIGINT      NOT NULL,
    receipt_id               BIGINT      NOT NULL REFERENCES movement_receipts(receipt_id) ON DELETE RESTRICT,
    index_version_id         BIGINT      NOT NULL REFERENCES document_index_versions(index_version_id) ON DELETE RESTRICT,
    court_id                 SMALLINT    NOT NULL REFERENCES courts(court_id) ON DELETE RESTRICT,
    scrutiny_section_id      BIGINT      NOT NULL,
    scrutiny_table_id        BIGINT      NULL,
    scope_key                VARCHAR(20) GENERATED ALWAYS AS (court_id::TEXT) STORED,
    verification_result      VARCHAR(30) NOT NULL
        CHECK (verification_result IN ('VERIFIED', 'DISCREPANCY_RECORDED')),
    verified_by_staff_id     BIGINT      NOT NULL REFERENCES staff(staff_id) ON DELETE RESTRICT,
    verified_by_user_id      BIGINT      NOT NULL REFERENCES users(user_id) ON DELETE RESTRICT,
    verified_at              TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    verification_remarks     TEXT        NULL,
    created_at               TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    CONSTRAINT fk_ctv_bundle_case
        FOREIGN KEY (bundle_id, case_id)
        REFERENCES case_bundles(bundle_id, case_id)
        ON DELETE RESTRICT,
    CONSTRAINT fk_ctv_section
        FOREIGN KEY (scrutiny_section_id, scope_key)
        REFERENCES sections(section_id, scope_court_key)
        ON DELETE RESTRICT,
    CONSTRAINT fk_ctv_table
        FOREIGN KEY (scrutiny_table_id, scrutiny_section_id, scope_key)
        REFERENCES section_tables(table_id, section_id, scope_court_key)
        ON DELETE RESTRICT
);

CREATE UNIQUE INDEX IF NOT EXISTS uq_ctv_one_verified_per_transfer
    ON court_transfer_verifications (transfer_id)
    WHERE verification_result = 'VERIFIED';

CREATE INDEX IF NOT EXISTS idx_ctv_transfer_time
    ON court_transfer_verifications (transfer_id, verified_at DESC);

DROP TRIGGER IF EXISTS trg_ctv_immutable ON court_transfer_verifications;
CREATE TRIGGER trg_ctv_immutable
    BEFORE UPDATE OR DELETE ON court_transfer_verifications
    FOR EACH ROW EXECUTE FUNCTION fn_prevent_immutable_mutation();

-- 6. Immutable individual document verification rows per transfer verification
CREATE TABLE IF NOT EXISTS court_transfer_document_checks (
    transfer_doc_check_id    BIGSERIAL PRIMARY KEY,
    transfer_verification_id BIGINT      NOT NULL REFERENCES court_transfer_verifications(transfer_verification_id) ON DELETE RESTRICT,
    document_id              BIGINT      NOT NULL,
    bundle_id                BIGINT      NOT NULL,
    case_id                  BIGINT      NOT NULL,
    index_entry_id           BIGINT      NOT NULL REFERENCES document_index_entries(index_entry_id) ON DELETE RESTRICT,
    is_physically_verified   BOOLEAN     NOT NULL DEFAULT FALSE,
    verification_status      VARCHAR(30) NOT NULL
        CHECK (verification_status IN (
            'VERIFIED_PRESENT',
            'MISSING_DOCUMENT',
            'INCORRECT_DOCUMENT',
            'PAGE_COUNT_MISMATCH',
            'UNVERIFIED_DOCUMENT',
            'OTHER_DISCREPANCY'
        )),
    remarks                  TEXT        NULL,
    created_at               TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    CONSTRAINT fk_ctdc_doc
        FOREIGN KEY (document_id, bundle_id, case_id)
        REFERENCES documents(document_id, bundle_id, case_id)
        ON DELETE RESTRICT,
    CONSTRAINT uq_ctdc_pair UNIQUE (transfer_verification_id, document_id)
);

CREATE INDEX IF NOT EXISTS idx_ctdc_verification
    ON court_transfer_document_checks (transfer_verification_id);

DROP TRIGGER IF EXISTS trg_ctdc_immutable ON court_transfer_document_checks;
CREATE TRIGGER trg_ctdc_immutable
    BEFORE UPDATE OR DELETE ON court_transfer_document_checks
    FOR EACH ROW EXECUTE FUNCTION fn_prevent_immutable_mutation();

-- 7. Transfer discrepancy records (preserved permanently; resolvable with history)
CREATE TABLE IF NOT EXISTS court_transfer_discrepancies (
    transfer_discrepancy_id  BIGSERIAL PRIMARY KEY,
    transfer_id              BIGINT      NOT NULL REFERENCES court_transfers(transfer_id) ON DELETE RESTRICT,
    transfer_verification_id BIGINT      NOT NULL REFERENCES court_transfer_verifications(transfer_verification_id) ON DELETE RESTRICT,
    case_id                  BIGINT      NOT NULL REFERENCES cases(case_id) ON DELETE RESTRICT,
    bundle_id                BIGINT      NOT NULL REFERENCES case_bundles(bundle_id) ON DELETE RESTRICT,
    document_id              BIGINT      NULL REFERENCES documents(document_id) ON DELETE RESTRICT,
    discrepancy_category     VARCHAR(40) NOT NULL
        CHECK (discrepancy_category IN (
            'MISSING_DOCUMENT',
            'INCORRECT_DOCUMENT',
            'PAGE_COUNT_MISMATCH',
            'UNVERIFIED_DOCUMENT',
            'OTHER_DISCREPANCY'
        )),
    discrepancy_remarks      TEXT        NOT NULL CHECK (length(btrim(discrepancy_remarks)) > 0),
    resolution_status        VARCHAR(30) NOT NULL DEFAULT 'OPEN'
        CHECK (resolution_status IN ('OPEN', 'RESOLVED')),
    recorded_by_staff_id     BIGINT      NOT NULL REFERENCES staff(staff_id) ON DELETE RESTRICT,
    recorded_by_user_id      BIGINT      NOT NULL REFERENCES users(user_id) ON DELETE RESTRICT,
    recorded_at              TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    resolved_by_staff_id     BIGINT      NULL REFERENCES staff(staff_id) ON DELETE RESTRICT,
    resolved_by_user_id      BIGINT      NULL REFERENCES users(user_id) ON DELETE RESTRICT,
    resolved_at              TIMESTAMPTZ NULL,
    resolution_notes         TEXT        NULL,
    CONSTRAINT chk_ctdisc_resolution
        CHECK (
            (resolution_status = 'OPEN' AND resolved_by_staff_id IS NULL AND resolved_at IS NULL)
            OR (resolution_status = 'RESOLVED' AND resolved_by_staff_id IS NOT NULL AND resolved_at IS NOT NULL)
        )
);

CREATE INDEX IF NOT EXISTS idx_ctdisc_transfer_status
    ON court_transfer_discrepancies (transfer_id, resolution_status, recorded_at DESC);

DROP TRIGGER IF EXISTS trg_ctdisc_no_delete ON court_transfer_discrepancies;
CREATE TRIGGER trg_ctdisc_no_delete
    BEFORE DELETE ON court_transfer_discrepancies
    FOR EACH ROW EXECUTE FUNCTION fn_prevent_record_delete();

-- 8. Apply updated_at trigger on court_transfers if helper exists
DROP TRIGGER IF EXISTS trg_court_transfers_updated_at ON court_transfers;
CREATE TRIGGER trg_court_transfers_updated_at
    BEFORE UPDATE ON court_transfers
    FOR EACH ROW EXECUTE FUNCTION fn_set_updated_at();
